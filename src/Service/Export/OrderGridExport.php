<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Export;

use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Service\Config;

/**
 * The order grid's export of the selected orders: in PPS mode it sends them as whole orders.
 *
 * The collection's constructor defaults are a mass action's, and OrderShipmentOptions reads a carrier
 * in them as the admin's override of the checkout carrier. So the request options are read before
 * setFulfilment(), or the modal's choice is ignored and a default is exported.
 */
class OrderGridExport
{
    private Config                 $config;
    private OrderCollectionFactory $orderCollectionFactory;

    public function __construct(Config $config, OrderCollectionFactory $orderCollectionFactory)
    {
        $this->config                 = $config;
        $this->orderCollectionFactory = $orderCollectionFactory;
    }

    /**
     * Select the orders and read the request options. In PPS mode, send the orders as whole orders.
     *
     * @param string[] $orderIds
     *
     * @return bool true when the orders went out as whole orders; false when the caller must create shipments
     */
    public function export(MagentoOrderCollection $collection, array $orderIds): bool
    {
        $orders = $this->orderCollectionFactory->create();
        $orders->addAttributeToFilter('entity_id', ['in' => $orderIds]);

        $collection->setOrderCollection($orders);
        $collection->setOptionsFromParameters();

        if (Config::EXPORT_MODE_PPS !== $this->config->getExportMode()) {
            return false;
        }

        $collection->setFulfilment();

        return true;
    }
}
