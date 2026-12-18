<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Export;

use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Model\Order\Shipment\Track;
use Magento\Sales\Model\ResourceModel\Order\Shipment\Collection as ShipmentCollection;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\LogContext;
use MyParcelNL\Magento\Service\TrackTrace\ReturnIds;
use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;
use MyParcelNL\Magento\Service\TrackTrace\TrackNumber;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefTypesCarrierReturns;
use Throwable;

/**
 * Mails a return label for exported shipments, and records each return shipment on its parent's track.
 *
 * A message about one shipment names its order when a track of the caller links the two.
 */
class ReturnLabelMails
{
    private ShipmentExportService $exportService;
    private ManagerInterface      $messageManager;
    private ShipmentTracks        $shipmentTracks;

    public function __construct(
        ShipmentExportService $exportService,
        ManagerInterface      $messageManager,
        ShipmentTracks        $shipmentTracks
    )
    {
        $this->exportService  = $exportService;
        $this->messageManager = $messageManager;
        $this->shipmentTracks = $shipmentTracks;
    }

    /**
     * Mail a return label per exported shipment to the customer, against that shipment's own account.
     *
     * @param array<string,int[]>  $idsByApiKey        MyParcel shipment ids by API key
     * @param array<int,Track[]>   $tracksByShipmentId the MyParcel tracks of $shipments
     * @param ShipmentCollection   $shipments          names the order behind each track in a message
     *
     * @return bool whether any account was asked and answered. False is not "nothing to do": a
     *              failed lookup leaves its shipments out of the answer.
     */
    public function send(array $idsByApiKey, array $tracksByShipmentId, ShipmentCollection $shipments): bool
    {
        $trackOf     = self::getFirstTrackByMyParcelId($tracksByShipmentId);
        $lookup      = $this->exportService->fetchLatestWithErrors($idsByApiKey);
        $rows        = [];
        $reported    = false;

        foreach ($lookup['errors'] as $error) {
            $this->messageManager->addErrorMessage($error);
        }

        foreach ($idsByApiKey as $apiKey => $shipmentIds) {
            foreach ($shipmentIds as $shipmentId) {
                $shipment = $lookup['shipments'][$shipmentId] ?? null;

                if (null === $shipment) {
                    // A lookup error already names its account; only a silent miss needs a message.
                    if (! in_array((string) $apiKey, $lookup['failedApiKeys'], true)) {
                        $reported = true;
                        $this->messageManager->addErrorMessage($this->getShipmentMessage(
                            $trackOf,
                            $shipments,
                            (int) $shipmentId,
                            static fn (string $name) => __('MyParcel does not know shipment %1 for the API key of this store.', $name)
                        ));
                    }

                    continue;
                }

                // The SDK throws on a carrier outside this enum, which fails the whole account.
                if (! in_array((int) $shipment->getCarrierId(), RefTypesCarrierReturns::getAllowableEnumValues(), true)) {
                    $reported = true;
                    $this->messageManager->addErrorMessage($this->getShipmentMessage(
                        $trackOf,
                        $shipments,
                        (int) $shipmentId,
                        static fn (string $name) => __('The carrier of shipment %1 does not support return labels.', $name),
                        $shipment->getBarcode()
                    ));

                    continue;
                }

                // getCarrierId(), not getCarrier(): a queried shipment is a ShipmentDefsShipment,
                // which spells it differently from the one the export builds.
                $rows[$apiKey][] = self::createReturnRow(
                    (int) $shipmentId,
                    (int) $shipment->getCarrierId(),
                    $shipment->getRecipient()
                );
            }
        }

        if (! $rows) {
            if (! $lookup['errors'] && ! $reported) {
                $this->messageManager->addErrorMessage(
                    __('No MyParcel shipments were found to make a return label for.')
                );
            }

            return false;
        }

        $failedAccounts = 0;

        // One call per account, so that an error can name the orders of that account.
        foreach ($rows as $apiKey => $accountRows) {
            $answer = $this->exportService->createReturns([$apiKey => $accountRows]);

            foreach ($answer['errors'] as $error) {
                $this->messageManager->addErrorMessage($this->getOrdersMessage($trackOf, $shipments, array_column($accountRows, 'parent'), $error));
            }

            $failedAccounts += $answer['errors'] ? 1 : 0;
            $this->recordReturns($trackOf, array_replace([], ...array_values($answer['returns'])));
        }

        return $failedAccounts < count($rows);
    }

    /**
     * Prefix a message with the increment ids of the orders behind these MyParcel shipments.
     *
     * @param array<int,Track> $trackOf
     * @param int[]            $shipmentIds
     */
    private function getOrdersMessage(array $trackOf, ShipmentCollection $shipments, array $shipmentIds, string $message): string
    {
        $incrementIds = array_unique(array_filter(array_map(
            static fn (int $shipmentId) => self::getIncrementIdOf($trackOf, $shipments, $shipmentId),
            $shipmentIds
        )));

        return $incrementIds ? sprintf('%s: %s', implode(', ', $incrementIds), $message) : $message;
    }

    /**
     * Get the increment id of the order behind a MyParcel shipment, or null when no track names it.
     *
     * @param array<int,Track> $trackOf
     */
    private static function getIncrementIdOf(array $trackOf, ShipmentCollection $shipments, int $shipmentId): ?string
    {
        $track    = $trackOf[$shipmentId] ?? null;
        $shipment = $track ? $shipments->getItemById((int) $track->getData('parent_id')) : null;

        return $shipment ? (string) $shipment->getOrder()->getIncrementId() : null;
    }

    /**
     * Get an error about one MyParcel shipment, prefixed with its order and naming it by barcode.
     *
     * The phrase comes in as a callable so its __() keeps a literal, which i18n:collect-phrases needs.
     *
     * @param array<int,Track>                           $trackOf
     * @param callable(string): \Magento\Framework\Phrase $phrase  receives the barcode, or the id without one
     * @param string|null                                $barcode the API's, when it answered; else the track's
     */
    private function getShipmentMessage(
        array              $trackOf,
        ShipmentCollection $shipments,
        int                $shipmentId,
        callable           $phrase,
        ?string            $barcode = null
    ): string
    {
        $track       = $trackOf[$shipmentId] ?? null;
        $trackNumber = $track ? (string) $track->getData('track_number') : '';
        $message     = (string) $phrase(
            $barcode ?: (TrackNumber::isRealBarcode($trackNumber) ? $trackNumber : (string) $shipmentId)
        );

        return $this->getOrdersMessage($trackOf, $shipments, [$shipmentId], $message);
    }

    /**
     * Get the first track per MyParcel id: colli can share their parent's id until a query names them.
     *
     * @param array<int,Track[]> $tracksByShipmentId
     * @return array<int,Track> keyed by MyParcel shipment id
     */
    private static function getFirstTrackByMyParcelId(array $tracksByShipmentId): array
    {
        $trackOf = [];

        foreach ($tracksByShipmentId as $tracks) {
            foreach ($tracks as $track) {
                $shipmentId           = (int) $track->getData(Config::FIELD_MYPARCEL_SHIPMENT_ID);
                $trackOf[$shipmentId] = $trackOf[$shipmentId] ?? $track;
            }
        }

        return $trackOf;
    }

    /**
     * Get one row for the return-shipments endpoint.
     *
     * The API refuses a row without email and name. They come from the parent's recipient, because
     * the return goes back to that person. The answer echoes only reference_identifier, so it repeats
     * the parent id.
     *
     * @param object|null $recipient any recipient model carrying getEmail() and getPerson(); the
     *                               queried and the built shipment each have their own class
     */
    private static function createReturnRow(int $parentShipmentId, int $carrier, $recipient): array
    {
        return [
            'parent'               => $parentShipmentId,
            'reference_identifier' => $parentShipmentId,
            'carrier'              => $carrier,
            'email'                => null === $recipient ? '' : (string) $recipient->getEmail(),
            'name'                 => null === $recipient ? '' : (string) $recipient->getPerson(),
        ];
    }

    /**
     * Add each return shipment id to the track of the shipment it was made for.
     *
     * @param array<int,Track> $trackOf
     * @param array<int,int>   $returns return shipment id => parent shipment id
     */
    private function recordReturns(array $trackOf, array $returns): void
    {
        if (! $returns) {
            return;
        }

        $changed = [];

        foreach ($returns as $returnId => $parentId) {
            $track = $trackOf[$parentId] ?? null;

            if (null === $track) {
                Logger::warning('MyParcel: no track found for a return shipment', [
                    'return_shipment_id' => $returnId,
                    'parent_shipment_id' => $parentId,
                ]);

                continue;
            }

            ReturnIds::addTo($track, (int) $returnId);
            $changed[$parentId] = $track;
        }

        foreach ($changed as $track) {
            try {
                $this->shipmentTracks->saveTrack($track);
            } catch (Throwable $exception) {
                // The mail is already sent; losing the record is the smaller problem.
                Logger::warning('MyParcel: could not record a return shipment on its track', LogContext::of($exception));
            }
        }
    }
}
