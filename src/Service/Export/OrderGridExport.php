<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Export;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use MyParcelNL\Magento\Model\Sales\MagentoCollection;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Service\Config;

/**
 * The order grid's export of the selected orders: whole orders in PPS mode, else shipments and concepts.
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
     * Export the selected orders: in PPS mode as whole orders, else as shipments with MyParcel concepts.
     *
     * @param string[] $orderIds
     *
     * @return bool true when the caller must fetch the labels; false after a PPS export or a concept request
     * @throws LocalizedException when no selected order has a shipment
     */
    public function export(MagentoOrderCollection $collection, array $orderIds): bool
    {
        $orders = $this->orderCollectionFactory->create();
        $orders->addAttributeToFilter('entity_id', ['in' => $orderIds]);

        $collection->setOrderCollection($orders);
        $collection->setOptionsFromParameters();

        if (Config::EXPORT_MODE_PPS === $this->config->getExportMode()) {
            $collection->setFulfilment();

            return false;
        }

        // The ShipmentIdentity plugin turns off Magento's shipment mail for this request.
        $collection->setNewMagentoShipment(false);

        $collection->reload();

        if (! $collection->hasShipment()) {
            throw new LocalizedException(__(MagentoCollection::ERROR_ORDER_HAS_NO_SHIPMENT));
        }

        $collection->setMagentoTrack()
                   ->setNewMyParcelTracks()
                   ->createMyParcelConcepts()
                   ->updateMagentoTrack()
        ;

        // A concept request makes no labels.
        return Config::REQUEST_TYPE_CONCEPT !== $collection->getOption('request_type');
    }
}
