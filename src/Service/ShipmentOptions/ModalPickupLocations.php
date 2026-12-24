<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\ShipmentOptions;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\LogContext;
use RuntimeException;

/** The pickup locations near one order's shipping address, for the carrier the options modal shows. */
class ModalPickupLocations
{
    private PickupLocations $pickupLocations;

    public function __construct(PickupLocations $pickupLocations)
    {
        $this->pickupLocations = $pickupLocations;
    }

    /**
     * @param Order[]  $orders
     * @param string[] $ticked the options the modal shows ticked, saved or not
     * @throws LocalizedException
     */
    public function answer(array $orders, string $carrier, array $ticked): array
    {
        $order = SingleOrder::getOnly($orders);

        try {
            return ['locations' => $this->pickupLocations->fetchNear($order, $carrier, in_array(ShipmentOption::AGE_CHECK, $ticked, true))];
        } catch (RuntimeException $exception) {
            Logger::notice('MyParcel pickup locations for the options modal could not be read', LogContext::of($exception));

            throw new LocalizedException(__('MyParcel could not load the pickup locations. Try again.'));
        }
    }
}
