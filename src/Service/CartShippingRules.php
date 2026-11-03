<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use Throwable;

/**
 * Tells what a cart's items and the carrier's settings say about how it may ship: forced options,
 * delivery options, drop-off delay.
 *
 * With no active carrier, checkout passes null to excludesParcelLockers(). Holds no state of its own.
 */
class CartShippingRules
{
    private Config            $config;
    private ProductAttributes $attributes;

    public function __construct(Config $config, ProductAttributes $attributes)
    {
        $this->config     = $config;
        $this->attributes = $attributes;
    }

    /**
     * Get the keepAtCheckout options that a product or the carrier's default option setting forces on.
     *
     * @param  \Magento\Quote\Model\Quote\Item[] $items
     * @return string[]
     */
    public function getForcedCheckoutOptions(array $items, string $carrierName, ?int $storeId = null): array
    {
        return array_values(array_filter(
            ShipmentOption::having('keepAtCheckout'),
            fn(string $option): bool => $this->isOptionForcedOn($items, $carrierName, $option, $storeId)
        ));
    }

    /**
     * Check whether a product or the carrier's default option forces the age check on.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    private function forcesAgeCheck(array $items, string $carrierName, ?int $storeId = null): bool
    {
        return $this->isOptionForcedOn($items, $carrierName, ShipmentOption::AGE_CHECK, $storeId);
    }

    /**
     * Check whether parcel lockers are excluded: by the general setting, a product, or a forced age
     * check (on a product or in the carrier's default options). A null carrier skips the age
     * check rule. An error answers "do not exclude", so a failed read never hides pickup locations.
     *
     * @todo INT-1568 capabilities do not give "age check excludes parcel lockers" yet; read it from there when they do.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    public function excludesParcelLockers(array $items, ?string $carrierName, ?int $storeId = null): bool
    {
        try {
            if ($this->config->getBoolConfig(Config::XML_PATH_GENERAL, 'shipping_methods/exclude_parcel_lockers', $storeId)
                || $this->hasAnyItemWith($items, ProductAttributes::EXCLUDE_PARCEL_LOCKERS)
            ) {
                return true;
            }

            return null !== $carrierName && $this->forcesAgeCheck($items, $carrierName, $storeId);
        } catch (Throwable $exception) {
            Logger::warning('MyParcel: could not read whether to exclude parcel lockers', LogContext::of($exception, ['carrier' => $carrierName]));

            return false;
        }
    }

    /**
     * Check whether the carrier's mailbox setting or a product allows priority delivery.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    public function allowsPriorityDelivery(array $items, string $carrierName, ?int $storeId = null): bool
    {
        if ($this->config->getBoolConfig(Config::getCarrierPath($carrierName), 'mailbox/priority_delivery_active', $storeId)) {
            return true;
        }

        return $this->hasAnyItemWith($items, ProductAttributes::PRIORITY_DELIVERY);
    }

    /**
     * Check whether any item in this cart forbids the delivery options widget.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    public function hidesDeliveryOptions(array $items): bool
    {
        return $this->hasAnyItemWith($items, ProductAttributes::DISABLE_CHECKOUT);
    }

    /**
     * Get the longest drop-off delay any item asks for, or 0 when none does.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    public function getDropOffDelay(array $items): int
    {
        $delays = array_map('intval', $this->attributes->getColumnForItems($items, ProductAttributes::DROPOFF_DELAY));

        return max([0, ...$delays]);
    }

    /** @param \Magento\Quote\Model\Quote\Item[] $items */
    private function hasAnyItemWith(array $items, string $column): bool
    {
        return (bool) array_filter($this->attributes->getColumnForItems($items, $column));
    }

    /**
     * Check whether the products, else the carrier's default option, force the option on, as the
     * export does in DefaultOptions::hasOptionSet().
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    private function isOptionForcedOn(array $items, string $carrierName, string $option, ?int $storeId): bool
    {
        $fromProducts = ShipmentOptionsResolver::getOptionFromProducts($items, $this->attributes, $option);

        if (null !== $fromProducts) {
            return $fromProducts;
        }

        $defaultOptions = $this->config->getConfigValue(Config::getCarrierPath($carrierName) . 'default_options', $storeId);
        $quote          = $items ? reset($items)->getQuote() : null;

        return ShipmentOptionsResolver::isDefaultOptionOn(
            (array) $defaultOptions,
            $option,
            $quote ? (float) $quote->getGrandTotal() : 0.0
        );
    }
}
