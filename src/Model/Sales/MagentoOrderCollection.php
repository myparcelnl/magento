<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Sales;

use Exception;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Shipment as ShipmentResource;
use Magento\Shipping\Model\ShipmentNotifier;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Export\FulfilmentExport;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\Export\OrderV1Builder;
use MyParcelNL\Magento\Service\LogContext;
use MyParcelNL\Magento\Service\TrackTrace\TrackNumber;
use Throwable;

/**
 * Class MagentoOrderCollection
 *
 * @package MyParcelNL\Magento\Model\Sales
 */
class MagentoOrderCollection extends MagentoCollection
{
    /**
     * @var null|OrderResource\Collection|Order[]
     */
    private $orders = null;

    /** @var ShipmentResource\Collection|null loaded once; setOrderCollection() drops it */
    private $shipments = null;

    private FulfilmentExport $fulfilmentExport;

    /** @param \Magento\Framework\App\RequestInterface|null $request */
    public function __construct(ObjectManagerInterface $objectManager, $request = null)
    {
        parent::__construct($objectManager, $request);

        $this->fulfilmentExport = $objectManager->get(FulfilmentExport::class);
    }

    /**
     * Get all Magento orders
     *
     * @return OrderResource\Collection|Order[]
     */
    public function getOrders()
    {
        return $this->orders;
    }

    /**
     * Set Magento collection
     *
     * @param OrderResource\Collection|Order[] $orderCollection
     *
     * @return $this
     */
    public function setOrderCollection($orderCollection): self
    {
        // Without it every loaded order counts as changed, and save() rewrites each one in full.
        if ($orderCollection instanceof AbstractCollection) {
            $orderCollection->setResetItemsDataChanged(true);
        }

        $this->orders    = $orderCollection;
        $this->shipments = null;
        $this->forgetTracks();

        return $this;
    }

    /**
     * Re-read the orders, after new Magento shipments were created for them.
     *
     * One filtered collection, not an Order::load() per order.
     *
     * @return $this
     */
    public function reload(): self
    {
        $orders = $this->objectManager->create(OrderResource\Collection::class);
        $orders->addFieldToFilter('entity_id', ['in' => $this->orders->getAllIds()]);

        return $this->setOrderCollection($orders);
    }

    /**
     * Set existing or create new Magento Track and add its MyParcel shipment to the collection
     *
     * @throws Exception
     * @throws LocalizedException
     */
    public function setNewMagentoShipment(bool $notifyClientsByEmail = true): MagentoOrderCollection
    {
        /** @var Order $order */
        foreach ($this->getOrders() as $order) {
            if ($order->canShip() && $this->createMagentoShipment($order, $notifyClientsByEmail)) {
                $order->setIsInProcess(true);
            }
        }

        $this->save();

        return $this;
    }

    /**
     * Add a MyParcel track to each shipment that needs one.
     *
     * @return $this
     * @throws Exception
     */
    public function setMagentoTrack(): MagentoOrderCollection
    {
        $withTrack = $this->shipmentIdsWithAnyTrack();

        /**
         * @var Shipment $shipment
         */
        foreach ($this->getShipmentsCollection() as $shipment) {
            $i = 1;

            if (
                ! isset($withTrack[(int) $shipment->getId()]) ||
                $this->getOption('create_track_if_one_already_exist')
            ) {
                $amount = (new DefaultOptions($shipment->getOrder()))->getLabelAmount();

                while ($i <= $amount) {
                    $this->setNewMagentoTrack($shipment);
                    $i++;
                }
            }
        }

        return $this;
    }

    /**
     * Export every order in the collection as an Order v1 order, grouped by API key and chunked.
     *
     * Do not leave the grouping to OrderCollection::save(): there, an exception on the second account
     * escapes before the first account's orders are marked exported, and the next run creates them again.
     *
     * @return $this
     */
    public function exportAsOrderV1(): self
    {
        $builder   = new OrderV1Builder($this->objectManager);
        $chunkSize = $this->config->getExportChunkSize();
        $sentAgain = [];

        // Sent again on purpose, but said: MyParcel creates a second order for each one.
        foreach ($this->getOrders() as $magentoOrder) {
            if ($magentoOrder->getData('myparcel_uuid')) {
                $sentAgain[] = (string) $magentoOrder->getIncrementId();
            }
        }

        if ($sentAgain) {
            $this->messageManager->addNoticeMessage(
                __('These orders were already sent to MyParcel before, and are sent again: %1', implode(', ', $sentAgain))
            );
        }

        foreach ($this->ordersByApiKey() as $magentoOrders) {
            foreach (array_chunk($magentoOrders, $chunkSize) as $chunk) {
                $this->fulfilmentExport->exportChunk($builder, $chunk);
            }
        }

        return $this;
    }

    /**
     * The orders grouped by their own store's API key. A store with no key is reported and skipped,
     * never lent another store's key.
     *
     * @return array<string,Order[]>
     */
    private function ordersByApiKey(): array
    {
        $grouped = [];

        foreach ($this->getOrders() as $magentoOrder) {
            try {
                $apiKey = $this->apiProvider->apiKeyForStore((int) $magentoOrder->getStoreId());
            } catch (Throwable $e) {
                $this->messageManager->addErrorMessage(
                    sprintf('%s: %s', $magentoOrder->getIncrementId(), $e->getMessage())
                );
                continue;
            }

            $grouped[$apiKey][] = $magentoOrder;
        }

        return $grouped;
    }

    /**
     * Give every shipped Order v1 shipment its own Magento track: the barcode, and the MyParcel
     * shipment id when the response carries one.
     *
     * An Order v1 order has no myparcel_shipment_id until this runs; without one the track keeps its
     * placeholder and never joins the status refresh. A shipment without an id is logged.
     *
     * @param array<string,array<int,array{barcode: string, shipmentId: int|null}>> $orderV1ShipmentsByIncrementId
     */
    public function setOrderV1TrackData(array $orderV1ShipmentsByIncrementId): self
    {
        $tracks = $this->tracksByShipmentId();

        foreach ($this->shipmentsByIncrementId() as $incrementId => $magentoShipments) {
            $orderV1Shipments = $orderV1ShipmentsByIncrementId[$incrementId] ?? null;

            if (null === $orderV1Shipments) {
                continue;
            }

            // One order whose tracks cannot be saved must not stop the orders behind it, run after run.
            try {
                $this->allocateTracks((string) $incrementId, $magentoShipments, $orderV1Shipments, $tracks);
            } catch (Throwable $e) {
                Logger::warning(
                    sprintf('MyParcel: could not save the tracks of order %s', $incrementId),
                    LogContext::of($e)
                );
            }
        }

        return $this;
    }

    /**
     * Get the collection's Magento shipments grouped by their order's increment id.
     *
     * Allocate per order, never per Magento shipment: an order shipped partly by hand before Order v1 ran
     * has two Magento shipments, and only one Order v1 barcode per Order v1 shipment.
     *
     * @return array<string,Shipment[]>
     */
    private function shipmentsByIncrementId(): array
    {
        $incrementIdByOrderId = [];

        foreach ($this->getOrders() as $order) {
            $incrementIdByOrderId[(int) $order->getId()] = (string) $order->getIncrementId();
        }

        $grouped = [];

        foreach ($this->getShipmentsCollection() as $shipment) {
            // getOrder() loads the order through the repository; the collection these shipments were
            // filtered by already holds every increment id. Fall back only for a shipment outside it.
            $incrementId = $incrementIdByOrderId[(int) $shipment->getOrderId()]
                ?? (string) $shipment->getOrder()->getIncrementId();

            $grouped[$incrementId][] = $shipment;
        }

        return $grouped;
    }

    /**
     * One track per Order v1 shipment, for one Magento order.
     *
     * A shipment already on a track is left alone. Otherwise it takes a free placeholder track, and
     * only then a new one. A new track needs an id or a real barcode: without either, the shipment
     * cannot be recognised again and gets another row on every run.
     *
     * @param Shipment[]                                              $magentoShipments all of one order's
     * @param array<int,array{barcode: string, shipmentId: int|null}> $orderV1Shipments
     * @param array<int,\Magento\Sales\Model\Order\Shipment\Track[]> $tracksByShipmentId the whole collection's
     */
    private function allocateTracks(
        string $incrementId,
        array $magentoShipments,
        array $orderV1Shipments,
        array $tracksByShipmentId
    ): void {
        $claimedIds = [];
        $free       = [];
        $host       = null;

        foreach ($magentoShipments as $magentoShipment) {
            foreach ($tracksByShipmentId[(int) $magentoShipment->getId()] ?? [] as $magentoTrack) {
                $host          = $host ?? $magentoShipment;
                $myParcelShipmentId = (int) $magentoTrack->getData(Config::FIELD_MYPARCEL_SHIPMENT_ID);

                if (0 !== $myParcelShipmentId) {
                    $claimedIds[$myParcelShipmentId] = true;
                    continue;
                }

                if (TrackNumber::isPlaceholder($magentoTrack->getTrackNumber())) {
                    $free[] = $magentoTrack;
                }
            }
        }

        $host    = $host ?? end($magentoShipments);
        $written = 0;

        foreach ($orderV1Shipments as $orderV1Shipment) {
            $shipmentId = $orderV1Shipment['shipmentId'];

            if (null !== $shipmentId && isset($claimedIds[$shipmentId])) {
                continue;
            }

            $hasIdentity = null !== $shipmentId
                || TrackNumber::isRealBarcode($orderV1Shipment['barcode']);

            if (! $free && ! $hasIdentity) {
                continue;
            }

            $magentoTrack = $free ? array_shift($free) : $this->shipmentTracks->createTrack($host);

            $magentoTrack->setTrackNumber($orderV1Shipment['barcode']);

            if (null !== $shipmentId) {
                $magentoTrack->setData(Config::FIELD_MYPARCEL_SHIPMENT_ID, $shipmentId);
                $claimedIds[$shipmentId] = true;
            } else {
                // Without the id updateMagentoTrack() can never refresh this track: it keeps this
                // barcode and gets no status. Its link is the fallback that LinkResolver builds.
                Logger::warning(sprintf(
                    'MyParcel: Order v1 order %s came back with no shipment id for barcode %s, so its track gets no status',
                    $incrementId,
                    $orderV1Shipment['barcode']
                ));
            }

            $this->shipmentTracks->saveTrack($magentoTrack);
            $this->forgetTracks();
            $written++;
        }

        if (1 < $written) {
            Logger::notice(sprintf(
                'MyParcel: order %s carries %d shipments, each on its own track',
                $incrementId,
                $written
            ));
        }
    }

    /**
     * Check if there is 1 shipment in all orders
     *
     * @return bool
     */
    public function hasShipment(): bool
    {
        foreach ($this->getOrders() as $order) {
            if ($order->hasShipments()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the shipments of the orders, loaded once per set of orders.
     *
     * Nothing here goes stale within a run: tracks are read through tracksByShipmentId().
     * setOrderCollection(), which reload() calls, drops it.
     */
    protected function getShipmentsCollection(): ShipmentResource\Collection
    {
        if (null !== $this->shipments) {
            return $this->shipments;
        }

        $orderIds = [];
        foreach ($this->getOrders() as $order) {
            $orderIds[] = $order->getEntityId();
        }

        $shipmentsCollection = $this->objectManager->create(MagentoShipmentCollection::PATH_MODEL_SHIPMENT_COLLECTION);
        $shipmentsCollection->addAttributeToFilter('order_id', ['in' => $orderIds]);

        return $this->shipments = $shipmentsCollection;
    }

    /**
     * Save only the orders this pass changed.
     *
     * AbstractDb::save() opens a transaction even for an unmodified model.
     */
    private function save(): void
    {
        $resourceManager = $this->objectManager->get(OrderResource::class);

        foreach ($this->getOrders() as $order) {
            if (! $order->hasDataChanges()) {
                continue;
            }

            $resourceManager->save($order);
        }
    }

    /**
     * @throws AlreadyExistsException|LocalizedException
     */
    public function createMagentoShipment(Order $order, bool $notifyClientByEmail = true): bool
    {
        $convertOrder = $this->objectManager->create('Magento\Sales\Model\Convert\Order');
        /**
         * @var Shipment $shipment
         */
        $shipment = $convertOrder->toShipment($order);

        $shipmentAttributes = $shipment->getExtensionAttributes();

        if ($shipmentAttributes && method_exists($shipmentAttributes, 'setSourceCode')) {
            $shipmentAttributes->setSourceCode($this->sourceItem->getSource($order, $order->getAllItems()));
            $shipment->setExtensionAttributes($shipmentAttributes);
        }

        foreach ($order->getAllItems() as $orderItem) {
            if (! $orderItem->getQtyToShip() || $orderItem->getIsVirtual()) {
                continue;
            }

            $qtyShipped   = $orderItem->getQtyToShip();
            $shipmentItem = $convertOrder->itemToShipmentItem($orderItem)->setQty($qtyShipped);
            $shipment->addItem($shipmentItem);
        }

        $shipment->register(); // here the items are set to shipped in table sales_order_item

        try {
            $this->objectManager->get(ShipmentResource::class)->save($shipment);
        } catch (Throwable $e) {
            if (preg_match('/' . self::DEFAULT_ERROR_ORDER_HAS_NO_SOURCE . '/', $e->getMessage())) {
                $this->messageManager->addErrorMessage(__(self::ERROR_ORDER_HAS_NO_SOURCE));
            } else {
                $this->messageManager->addErrorMessage(__($e->getMessage()));
            }

            /**
             * Prevent not being able to ship an order even though no shipment was saved here:
             * undo the set shipment quantity update that $shipment->register did before the exception
             */
            foreach ($shipment->getAllItems() as $item) {
                $orderItem = $item->getOrderItem();
                $orderItem->setQtyShipped($orderItem->getQtyShipped() - $item->getQty());
            }
            $this->objectManager->get(OrderResource::class)->save($shipment->getOrder());

            Logger::critical('MyParcel: the Magento shipment could not be saved', LogContext::of($e));

            return false; // well that didn’t work
        }

        if ($notifyClientByEmail) {
            $this->objectManager->create(ShipmentNotifier::class)
                                ->notify($shipment)
            ;
        }

        return true;
    }
}
