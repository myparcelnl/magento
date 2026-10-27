<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Export;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;

/**
 * The order grid's export of the selected orders: when their accounts have order v1, it sends them
 * as whole orders.
 *
 * The collection's constructor defaults are a mass action's, and OrderShipmentOptions reads a carrier
 * in them as the admin's override of the checkout carrier. So the request options are read before
 * exportAsOrderV1(), or the modal's choice is ignored and a default is exported.
 */
class OrderGridExport
{
    public const ERROR_MIXED_ORDER_V1 = 'This selection has orders of accounts that export the entire order and orders of other accounts. Select one kind of order and try again.';

    private StoredAccount          $storedAccount;
    private OrderCollectionFactory $orderCollectionFactory;

    public function __construct(StoredAccount $storedAccount, OrderCollectionFactory $orderCollectionFactory)
    {
        $this->storedAccount          = $storedAccount;
        $this->orderCollectionFactory = $orderCollectionFactory;
    }

    /**
     * Select the orders and read the request options. When their accounts have order v1, send the
     * orders as whole orders.
     *
     * @param string[] $orderIds
     *
     * @return bool true when the orders went out as whole orders; false when the caller must create shipments
     * @throws LocalizedException when the selection mixes order v1 accounts and others, or an account has no stored features
     */
    public function export(MagentoOrderCollection $collection, array $orderIds): bool
    {
        $orders = $this->orderCollectionFactory->create();
        $orders->addAttributeToFilter('entity_id', ['in' => $orderIds]);

        $collection->setOrderCollection($orders);

        $orderV1 = $this->hasOrderV1($orders);

        $collection->setOptionsFromParameters();

        if (! $orderV1) {
            return false;
        }

        $collection->exportAsOrderV1();

        return true;
    }

    /** @throws LocalizedException when some selected orders' accounts have order v1 and others do not, or one has no stored features */
    private function hasOrderV1(OrderCollection $orders): bool
    {
        $modes = array_unique(array_map(
            fn($storeId): bool => $this->storedAccount->hasOrderV1ForExport((int) $storeId),
            array_unique($orders->getColumnValues('store_id'))
        ));

        if (1 < count($modes)) {
            throw new LocalizedException(__(self::ERROR_MIXED_ORDER_V1));
        }

        return (bool) reset($modes);
    }
}
