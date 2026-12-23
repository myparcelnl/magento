<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\TrackTrace;

use DateTime;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Shipment\Track\CollectionFactory as TrackCollectionFactory;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Service\Config;

/**
 * Selects the orders the status cron works on: Order v1 orders that wait for a barcode, and orders with
 * a shipment whose status is not final yet. Both stay inside the same window of recent orders.
 */
class StatusOrderSelection
{
    /** Matches loadRecentOrders()'s window: an order it will not load is not worth polling. */
    private const POLL_WINDOW_DAYS = 14;

    private const PAGE_SIZE = 300;

    private OrderCollectionFactory $orderCollectionFactory;
    private TrackCollectionFactory $trackCollectionFactory;

    public function __construct(
        OrderCollectionFactory $orderCollectionFactory,
        TrackCollectionFactory $trackCollectionFactory
    )
    {
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->trackCollectionFactory = $trackCollectionFactory;
    }

    /**
     * Get the Order v1 orders still waiting for a barcode.
     *
     * Keyed on the export marker and on the absence of a real barcode, on a track or on the order
     * row. Do not key on sales_order.track_number being null: a placeholder there is not a barcode.
     *
     * @return array[] sales_order rows carrying increment_id, entity_id and store_id
     */
    public function getOrdersAwaitingBarcode(): array
    {
        $orders = $this->orderCollectionFactory->create();

        $orders
            ->addFieldToSelect('increment_id')
            ->addFieldToSelect('entity_id')
            ->addFieldToSelect('store_id')
            ->addFieldToFilter(Config::FIELD_MYPARCEL_UUID, ['notnull' => true])
            ->addFieldToFilter('created_at', ['gteq' => $this->getWindowStart()])
            ->setPageSize(self::PAGE_SIZE)
            ->setOrder('entity_id', 'DESC');

        $connection = $orders->getConnection();

        $track = $orders->getTable('sales_shipment_track');

        $withRealBarcode = $connection->select()
            ->from(['t' => $track], [new \Zend_Db_Expr('1')])
            ->where('t.order_id = main_table.entity_id')
            ->where('t.track_number IS NOT NULL')
            ->where('t.track_number NOT IN (?)', TrackNumber::PLACEHOLDERS);

        $withAnyTrack = $connection->select()
            ->from(['a' => $track], [new \Zend_Db_Expr('1')])
            ->where('a.order_id = main_table.entity_id');

        MyParcelTracks::scopeSelect($withRealBarcode, 't');
        MyParcelTracks::scopeSelect($withAnyTrack, 'a');

        $placeholderOnOrder = array_map(
            static function (string $placeholder): string {
                return TrackNumber::toOrderRow([$placeholder]);
            },
            TrackNumber::PLACEHOLDERS
        );

        // Done means a real barcode on a track. The order row only settles it for an order that has
        // no track at all: a barcode there is the fallback's, and must not mask a track still
        // holding a placeholder.
        $orders->getSelect()
               ->where(sprintf('NOT EXISTS (%s)', $withRealBarcode))
               ->where(
                   sprintf(
                       'EXISTS (%s) OR main_table.track_number IS NULL OR main_table.track_number IN (?)',
                       $withAnyTrack
                   ),
                   $placeholderOnOrder
               );

        return $orders->getData();
    }

    /**
     * Get the ids of the orders with a MyParcel shipment whose status is not final yet.
     *
     * @return array<int|string> order ids
     */
    public function getOrderIdsToPoll(): array
    {
        $trackCollection = $this->trackCollectionFactory->create();
        $trackCollection
            ->addFieldToSelect('order_id')
            ->addAttributeToFilter('myparcel_status', [1, 2, 3, 4, 5, 6, 8])
            ->addAttributeToFilter(Config::FIELD_MYPARCEL_SHIPMENT_ID, ['notnull' => true])
            ->setPageSize(self::PAGE_SIZE)
            ->setOrder('order_id', 'DESC');
        MyParcelTracks::scopeCollection($trackCollection);

        return array_unique(array_column($trackCollection->getData(), 'order_id'));
    }

    /**
     * Load the orders inside the poll window into the collection; it replaces the orders it held.
     *
     * @param array<int|string> $orderIds
     */
    public function loadRecentOrders(MagentoOrderCollection $collection, array $orderIds): void
    {
        $orders = $this->orderCollectionFactory->create();
        $orders
            ->addAttributeToFilter('entity_id', ['in' => $orderIds])
            ->addFieldToFilter('created_at', ['gteq' => $this->getWindowStart()]);

        $collection->setOrderCollection($orders);
    }

    private function getWindowStart(): string
    {
        return (new DateTime(sprintf('now -%d day', self::POLL_WINDOW_DAYS)))->format('Y-m-d H:i:s');
    }
}
