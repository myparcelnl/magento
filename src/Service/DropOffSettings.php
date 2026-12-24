<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

/**
 * The drop-off settings the checkout sends to the delivery options widget, per store.
 *
 * The options modal sends the same settings to `/delivery_options`, so the merchant gets the dates a
 * customer would get. A null store id reads the current store.
 */
class DropOffSettings
{
    private Config            $config;
    private CartShippingRules $cartRules;

    public function __construct(Config $config, CartShippingRules $cartRules)
    {
        $this->config    = $config;
        $this->cartRules = $cartRules;
    }

    /** @return object[] the active drop-off days, each with its weekday (0 is Sunday) and cutoff time */
    public function getDropOffDays(string $carrierName, ?int $storeId = null): array
    {
        $carrierPath = Config::getCarrierPath($carrierName);
        $dropOffDays = [];

        for ($weekday = 0; $weekday < 7; $weekday++) {
            if (! $this->config->getBoolConfig($carrierPath, "drop_off_days/day_{$weekday}_active", $storeId)) {
                continue;
            }

            $dropOffDays[] = (object) [
                'weekday'    => $weekday,
                'cutoffTime' => $this->config->getTimeConfig($carrierPath, "drop_off_days/cutoff_time_$weekday", $storeId),
            ];
        }

        return $dropOffDays;
    }

    /** The number of days the checkout shows dates for; 0 shows none. */
    public function getDeliveryDaysWindow(?int $storeId = null): int
    {
        return $this->config->getIntegerConfig(Config::XML_PATH_DELIVERY_DAYS_WINDOW, '', $storeId);
    }

    /**
     * The days between order and drop-off: the longer of the configured delay and the delay a product
     * asks for.
     *
     * @param \Magento\Quote\Model\Quote\Item[]|\Magento\Sales\Model\Order\Item[] $items
     */
    public function getDropOffDelay(array $items, ?int $storeId = null): int
    {
        return max(
            $this->cartRules->getDropOffDelay($items),
            $this->config->getIntegerConfig(Config::XML_PATH_DROP_OFF_DELAY, '', $storeId)
        );
    }
}
