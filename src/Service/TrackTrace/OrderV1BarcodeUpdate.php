<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\TrackTrace;

use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Shipment\Track\CollectionFactory as TrackCollectionFactory;
use MyParcelNL\Magento\Api\ShipmentStatus;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Service\Export\ShipmentApiProvider;
use MyParcelNL\Magento\Service\LogContext;
use MyParcelNL\Sdk\Model\Fulfilment\Order as SdkOrderV1;
use Throwable;

/**
 * Adds a Magento shipment for each order exported as a whole order (Order v1) that the API says has shipped.
 *
 * Polls once per API key, grouped by each order's own store, and skips a store that has none: it
 * never lends one store another store's key.
 */
class OrderV1BarcodeUpdate
{
    private StatusOrderSelection   $orderSelection;
    private ShipmentApiProvider    $apiProvider;
    private OrderV1Client          $orderV1Client;
    private OrderResource          $orderResource;
    private OrderCollectionFactory $orderCollectionFactory;
    private TrackCollectionFactory $trackCollectionFactory;

    public function __construct(
        StatusOrderSelection   $orderSelection,
        ShipmentApiProvider    $apiProvider,
        OrderV1Client          $orderV1Client,
        OrderResource          $orderResource,
        OrderCollectionFactory $orderCollectionFactory,
        TrackCollectionFactory $trackCollectionFactory
    )
    {
        $this->orderSelection         = $orderSelection;
        $this->apiProvider            = $apiProvider;
        $this->orderV1Client          = $orderV1Client;
        $this->orderResource          = $orderResource;
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->trackCollectionFactory = $trackCollectionFactory;
    }

    /**
     * Select the Order v1 orders that await a barcode, load the shipped ones into the collection in place
     * of its orders, and add their barcodes to their tracks or order rows.
     *
     * Each order_shipments entry gets its own track; updateMagentoTrack() expands a multicollo entry
     * from the shipment API. The API's reference is the increment_id, the track table holds entity_id.
     * An order whose MyParcel tracks carry no real barcode gets its barcode on the order row, decided
     * by outcome and not by canShip(): a failed shipment rolls back, so canShip() stays true.
     *
     * @throws AlreadyExistsException
     * @throws \Exception
     */
    public function update(MagentoOrderCollection $collection): void
    {
        $orderRows  = $this->orderSelection->getOrdersAwaitingBarcode();
        $shipmentsByOrder = [];
        $tally = ['awaiting' => count($orderRows), 'accounts' => 0, 'returned' => 0, 'matched' => 0,
                  'shipped'  => 0, 'shipments' => 0, 'without_id' => 0, 'order_row' => 0];

        foreach ($this->getIncrementIdsByApiKey($orderRows) as $apiKey => $orderIdsToCheck) {
            try {
                $apiOrders = $this->orderV1Client->query($apiKey);
            } catch (Throwable $exception) {
                // One unreachable account must not cost the other accounts their update.
                Logger::warning('Order v1: could not poll one account', LogContext::of($exception));
                continue;
            }

            $tally['accounts']++;
            $tally['returned'] += count($apiOrders);

            foreach ($apiOrders->getIterator() as $apiOrder) {
                $incrementId = $apiOrder->getExternalIdentifier();

                if (! $incrementId
                    || isset($shipmentsByOrder[$incrementId])
                    || ! isset($orderIdsToCheck[$incrementId])) {
                    continue;
                }

                $tally['matched']++;
                $shipments = $this->getShippedShipments($apiOrder);

                // Count it only after it shipped: an order that is still a concept gets no Magento shipment.
                if (! $shipments) {
                    continue;
                }

                $tally['shipped']++;
                $tally['shipments'] += count($shipments);

                foreach ($shipments as $shipment) {
                    if (null === $shipment['shipmentId']) {
                        $tally['without_id']++;
                    }
                }

                $shipmentsByOrder[$incrementId] = $shipments;
            }
        }

        // Every run logs this; the notices below log only a change.
        Logger::debug(sprintf(
            'Order v1: %d order(s) awaiting a barcode over %d account(s); the API returned %d, of which '
            . '%d matched and %d shipped, carrying %d shipment(s)',
            $tally['awaiting'],
            $tally['accounts'],
            $tally['returned'],
            $tally['matched'],
            $tally['shipped'],
            $tally['shipments']
        ));

        if (! $shipmentsByOrder) {
            return;
        }

        $orderIncrementIds     = array_keys($shipmentsByOrder);
        $entityIdByIncrementId = [];

        foreach ($orderRows as $arrayWithIds) {
            if (! isset($shipmentsByOrder[$arrayWithIds['increment_id']])) {
                continue;
            }
            $entityIdByIncrementId[(string) $arrayWithIds['increment_id']] = (int) $arrayWithIds['entity_id'];
        }

        if (! $entityIdByIncrementId) {
            return;
        }

        Logger::notice(sprintf('Order v1: update orders %s', implode(', ', $orderIncrementIds)));
        $this->orderSelection->loadRecentOrders($collection, array_values($entityIdByIncrementId));

        // Do not call setNewMyParcelTracks(): it builds a v11 Shipment per track for a create this
        // cron never issues. An order that already has a track reaches setMagentoTrack(), so turn
        // off create_track_if_one_already_exist, or every run adds another track.
        $collection->setOption('create_track_if_one_already_exist', false)
                   ->setNewMagentoShipment(false)
                   ->setMagentoTrack()
                   ->setOrderV1TrackData($shipmentsByOrder)
                   ->updateMagentoTrack();

        $tally['order_row'] = $this->writeBarcodeWhereNoTrack($shipmentsByOrder, $entityIdByIncrementId);

        if ($tally['order_row'] || $tally['without_id']) {
            Logger::notice(sprintf(
                'Order v1: %d order(s) got their barcode on the order row, as no MyParcel track carries a real barcode; '
                . '%d shipment(s) came back with no id, so they get no status',
                $tally['order_row'],
                $tally['without_id']
            ));
        }
    }

    /**
     * Get every shipped shipment of one Order v1 order, in the order the API listed them.
     *
     * order_shipments passes through the SDK as a raw array with no model behind it, so each key is
     * read defensively. The shipped check is per entry: an Order v1 order can hold a concept or a
     * cancelled shipment beside shipped ones, in any position.
     *
     * @return array<int,array{barcode: string, shipmentId: int|null}>
     */
    private function getShippedShipments(SdkOrderV1 $apiOrder): array
    {
        $shipments = [];
        $seenIds   = [];

        foreach ($apiOrder->getOrderShipments() as $orderShipment) {
            $shipment = is_array($orderShipment) ? ($orderShipment['shipment'] ?? null) : null;

            if (! is_array($shipment) || ! $this->isApiShipmentShipped($shipment)) {
                continue;
            }

            $shipmentId = isset($shipment['id']) ? (int) $shipment['id'] : null;

            // A repeated id in one response would otherwise earn a second track.
            if (null !== $shipmentId) {
                if (isset($seenIds[$shipmentId])) {
                    continue;
                }

                $seenIds[$shipmentId] = true;
            }

            $shipments[] = [
                // ?: not ??: an empty identifier is no barcode either, and the selector must poll it again.
                'barcode'    => (string) ($shipment['external_identifier'] ?? '') ?: TrackNumber::PRINTED,
                'shipmentId' => $shipmentId,
            ];
        }

        return $shipments;
    }

    /**
     * Write the barcode to the order row for an order whose MyParcel tracks carry no real barcode.
     *
     * No track holds a stored link for it, so LinkResolver::forOrders() builds one from the barcode.
     *
     * @param array<string,array<int,array{barcode: string, shipmentId: int|null}>> $shipmentsByOrder
     * @param array<string,int>                                                    $entityIdByIncrementId
     *
     * @return int how many orders were written
     */
    private function writeBarcodeWhereNoTrack(array $shipmentsByOrder, array $entityIdByIncrementId): int
    {
        $barcodesByIncrementId = [];

        foreach ($shipmentsByOrder as $incrementId => $shipments) {
            $barcodes = array_values(array_unique(array_filter(
                array_column($shipments, 'barcode'),
                static function (string $barcode): bool {
                    return TrackNumber::isRealBarcode($barcode);
                }
            )));

            if ($barcodes && isset($entityIdByIncrementId[(string) $incrementId])) {
                $barcodesByIncrementId[(string) $incrementId] = $barcodes;
            }
        }

        if (! $barcodesByIncrementId) {
            return 0;
        }

        $orders  = $this->getOrdersByEntityId(
            array_values(array_intersect_key($entityIdByIncrementId, $barcodesByIncrementId))
        );
        $onTrack = $this->getOrdersWithABarcodeOnTrack($orders);
        $written = 0;

        foreach ($orders as $incrementId => $magentoOrder) {
            $barcodes = $barcodesByIncrementId[$incrementId] ?? null;

            if (null === $barcodes || isset($onTrack[(int) $magentoOrder->getId()])) {
                continue;
            }

            $this->setShippedWithoutShipment($magentoOrder, $barcodes);
            $written++;
        }

        return $written;
    }

    /**
     * Load the orders in one collection, not a loadByIncrementId() each.
     *
     * By entity id: a numeric increment id becomes an int, and MySQL then matches '100000001-1' too.
     *
     * @param int[] $entityIds
     *
     * @return array<string,Order> keyed by increment id
     */
    private function getOrdersByEntityId(array $entityIds): array
    {
        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('entity_id', ['in' => $entityIds]);

        $orders = [];

        foreach ($collection as $magentoOrder) {
            $orders[(string) $magentoOrder->getIncrementId()] = $magentoOrder;
        }

        return $orders;
    }

    /**
     * Get the orders whose MyParcel track carries a real barcode, in one query.
     *
     * @param array<string,Order> $orders
     *
     * @return array<int,true> keyed by order id
     */
    private function getOrdersWithABarcodeOnTrack(array $orders): array
    {
        $orderIds = [];

        foreach ($orders as $magentoOrder) {
            $orderIds[] = (int) $magentoOrder->getId();
        }

        if (! $orderIds) {
            return [];
        }

        $trackCollection = $this->trackCollectionFactory->create();
        $trackCollection->addAttributeToFilter('order_id', ['in' => $orderIds]);
        MyParcelTracks::scopeCollection($trackCollection);

        $found = [];

        foreach ($trackCollection as $track) {
            $number = (string) $track->getTrackNumber();

            if (TrackNumber::isRealBarcode($number)) {
                $found[(int) $track->getOrderId()] = true;
            }
        }

        return $found;
    }

    /**
     * Group the increment ids to poll by their own store's API key; skip a store without a key.
     *
     * @param array[] $orderRows sales_order rows carrying increment_id and store_id
     *
     * @return array<string,string[]>
     */
    private function getIncrementIdsByApiKey(array $orderRows): array
    {
        $grouped = [];

        foreach ($orderRows as $orderRow) {
            $apiKey = $this->apiProvider->apiKeyForStoreOrNull(
                isset($orderRow['store_id']) ? (int) $orderRow['store_id'] : null
            );

            if (null === $apiKey) {
                continue;
            }

            $incrementId = (string) $orderRow['increment_id'];
            // Keyed by value: the same increment id can appear twice in the row set.
            $grouped[$apiKey][$incrementId] = $incrementId;
        }

        return $grouped;
    }

    /**
     * Overwrite the order's barcode list; every run recomputes the full list, so no merge is needed.
     *
     * @param string[] $barcodes
     * @throws AlreadyExistsException
     */
    private function setShippedWithoutShipment(Order $magentoOrder, array $barcodes): void
    {
        Logger::notice(
            sprintf(
                'Order %s set to shipped without shipment, carrying %d barcode(s)',
                $magentoOrder->getIncrementId(),
                count($barcodes)
            )
        );

        $magentoOrder->setData('track_number', TrackNumber::toOrderRow($barcodes));
        $this->orderResource->save($magentoOrder);
    }

    private function isApiShipmentShipped(array $shipment): bool
    {
        $status = $shipment['status'] ?? null;

        return $status >= ShipmentStatus::PRINTED_MINIMUM
            && (! in_array($status, [ShipmentStatus::CREDITED, ShipmentStatus::CANCELLED], true));
    }
}
