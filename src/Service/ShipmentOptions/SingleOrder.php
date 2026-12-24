<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\ShipmentOptions;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;

/** The one order a delivery change of the options modal is for; the modal changes no delivery in bulk. */
class SingleOrder
{
    /**
     * @param Order[] $orders
     * @throws LocalizedException when there is not exactly one order
     */
    public static function getOnly(array $orders): Order
    {
        if (1 !== count($orders)) {
            throw new LocalizedException(__('Change the delivery of one order at a time.'));
        }

        return reset($orders);
    }
}
