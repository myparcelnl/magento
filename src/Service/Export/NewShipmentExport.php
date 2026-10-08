<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Export;

use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Model\Order\Shipment;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Model\Shipment\BuiltShipment;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\OrderGridColumns;
use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;

/**
 * Exports a shipment that the New Shipment page creates: the entire order when the order's account
 * has order v1, label concepts otherwise. Writes the order's two grid columns after a confirmed
 * order export, or after the concepts are created.
 */
class NewShipmentExport
{
    private StoredAccount          $storedAccount;
    private OrderGridColumns       $gridColumns;
    private ShipmentTracks         $shipmentTracks;
    private ShipmentExportService  $exportService;
    private ShipmentBuilderFactory $builderFactory;
    private ManagerInterface       $messageManager;
    private ExportErrorRecorder    $errorRecorder;

    public function __construct(
        StoredAccount          $storedAccount,
        OrderGridColumns       $gridColumns,
        ShipmentTracks         $shipmentTracks,
        ShipmentExportService  $exportService,
        ShipmentBuilderFactory $builderFactory,
        ManagerInterface       $messageManager,
        ExportErrorRecorder    $errorRecorder
    )
    {
        $this->storedAccount  = $storedAccount;
        $this->gridColumns    = $gridColumns;
        $this->shipmentTracks = $shipmentTracks;
        $this->exportService  = $exportService;
        $this->builderFactory = $builderFactory;
        $this->messageManager = $messageManager;
        $this->errorRecorder  = $errorRecorder;
    }

    /**
     * Export the shipment from the New Shipment page: the whole order in PPS mode, else one concept per collo.
     *
     * @throws \Exception
     */
    public function export(Shipment $shipment, MagentoOrderCollection $collection): void
    {
        // First: it refuses an account without stored features, before a track exists.
        $orderV1 = $this->storedAccount->hasOrderV1ForExport((int) $shipment->getStoreId());

        $options = $collection->setOptionsFromParameters()->getOptions();

        // a PPS order needs no label shipment: building one would only call capabilities, and a build
        // error would stop the export
        if ($orderV1) {
            $order      = $shipment->getOrder();
            $uuidBefore = $order->getData(Config::FIELD_MYPARCEL_UUID);

            $this->exportEntireOrder($shipment, $collection);

            // A refused or unconfirmed export gives the order no new uuid and leaves its status as it was.
            if ($order->getData(Config::FIELD_MYPARCEL_UUID) !== $uuidBefore) {
                $this->writeGridColumns($shipment, true);
            }

            return;
        }

        $amount  = (new DefaultOptions($shipment->getOrder()))->getLabelAmount();
        $builder = $this->builderFactory->create(['order' => $shipment->getOrder()]);

        /** @var BuiltShipment[] $builtShipments */
        $builtShipments = [];

        for ($collo = 1; $collo <= $amount; $collo++) {
            $track = $this->shipmentTracks->createTrack($shipment);

            try {
                $builtShipments[] = $builder->build($track, $options, $collo);
            } catch (\Throwable $exception) {
                // The builder says what went wrong; naming the order is the reporting layer's job,
                // here and in MagentoCollection::setNewMyParcelTracks().
                $this->messageManager->addErrorMessage(
                    sprintf('%s: %s', $shipment->getOrder()->getIncrementId(), $exception->getMessage())
                );
                $this->errorRecorder->write($shipment->getOrder(), $exception->getMessage());

                return;
            }

            // One track for the whole multicollo, because parseCreateResponse() drops the response's
            // secondary_shipments and colli 2..N have no id to store here. They are not lost: the
            // query response does carry them, so updateMagentoTrack() adds their tracks.
            if (1 === $collo) {
                $multiCollo = $collection->asMultiCollo($builtShipments[0], $amount);

                if (null !== $multiCollo) {
                    $builtShipments = [$multiCollo];
                    break;
                }
            }
        }

        $report = $this->exportService->createConcepts($builtShipments);

        foreach ($report->failureMessages() as $message) {
            $this->messageManager->addErrorMessage($message);
        }

        $this->errorRecorder->record($report, $builtShipments);

        // Each built shipment carries its own track, so nothing is paired by position.
        foreach ($builtShipments as $built) {
            if (! $built->getTrack()->getData('myparcel_consignment_id')) {
                continue;
            }

            $shipment->addTrack($built->getTrack());
        }

        $this->writeGridColumns($shipment, false);
    }

    /**
     * Write track_status and track_number for the shipment's order, and keep this order instance in step.
     *
     * @param bool $exported a PPS export: the status is "exported", not what the tracks say
     */
    private function writeGridColumns(Shipment $shipment, bool $exported): void
    {
        $order   = $shipment->getOrder();
        $columns = $this->gridColumns->columnsForOrder((int) $order->getEntityId(), $shipment->getTracksCollection());

        if ($exported) {
            $columns[Config::FIELD_TRACK_STATUS] = Config::ORDER_STATUS_EXPORTED;
        }

        // Keep this instance in step with the column write, as Magento saves it again after the
        // NewShipment observer. An empty value is left out, as writeColumns() never blanks a column
        // either.
        foreach (array_filter($columns) as $column => $value) {
            $order->setData($column, $value);
        }

        $this->gridColumns->writeColumns((int) $order->getEntityId(), $columns);
    }

    /**
     * Export the order instance the request already holds, never a fresh load of it.
     *
     * Magento saves $shipment->getOrder() once more after the observer, in
     * Shipment\Save::_saveShipment(). A second instance still carries myparcel_uuid => null, and that
     * save writes the null back over the uuid setFulfilment() just stored.
     *
     * @throws \Exception
     */
    private function exportEntireOrder(Shipment $shipment, MagentoOrderCollection $collection): void
    {
        $collection->setOrderCollection([$shipment->getOrder()]);
        $collection->setFulfilment();
    }
}
