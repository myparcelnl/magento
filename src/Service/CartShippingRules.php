<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use Throwable;

/**
 * Tells what a cart's items and the carrier's settings say about how it may ship: forced options,
 * delivery options, drop-off delay.
 *
 * Methods that read config take a carrier config path. With no active carrier, checkout passes the
 * PostNL path, so the path can belong to a carrier that is switched off. Holds no state of its own.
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
    public function getForcedCheckoutOptions(array $items, string $carrierPath, ?int $storeId = null): array
    {
        return array_values(array_filter(
            ShipmentOption::having('keepAtCheckout'),
            fn(string $option): bool => $this->isOptionForcedOn($items, $carrierPath, $option, $storeId)
        ));
    }

    /**
     * Check whether a product or the carrier's default option forces the age check on.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    public function forcesAgeCheck(array $items, string $carrierPath, ?int $storeId = null): bool
    {
        return $this->isOptionForcedOn($items, $carrierPath, ShipmentOption::AGE_CHECK, $storeId);
    }

    /**
     * Check whether parcel lockers are excluded: by the general setting, a product, or a forced age
     * check (on a product or in the carrier's default options). A null carrier path skips the age
     * check rule. An error answers "do not exclude", so a failed read never hides pickup locations.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    public function excludesParcelLockers(array $items, ?string $carrierPath, ?int $storeId = null): bool
    {
        try {
            $this->attributes->preloadItems($items);

            if ($this->config->getBoolConfig(Config::XML_PATH_GENERAL, 'shipping_methods/exclude_parcel_lockers', $storeId)) {
                return true;
            }

            foreach ($items as $item) {
                if ((bool) $this->attributes->getItemValue($item, ProductAttributes::EXCLUDE_PARCEL_LOCKERS)) {
                    return true;
                }
            }

            return null !== $carrierPath && $this->forcesAgeCheck($items, $carrierPath, $storeId);
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * Check whether the carrier's mailbox setting or a product allows priority delivery.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    public function allowsPriorityDelivery(array $items, string $carrierPath, ?int $storeId = null): bool
    {
        if ($this->config->getBoolConfig($carrierPath, 'mailbox/priority_delivery_active', $storeId)) {
            return true;
        }

        $this->attributes->preloadItems($items);

        foreach ($items as $item) {
            if ((bool) $this->attributes->getItemValue($item, ProductAttributes::PRIORITY_DELIVERY)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether any item in this cart forbids the delivery options widget.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    public function hidesDeliveryOptions(array $items): bool
    {
        $this->attributes->preloadItems($items);

        foreach ($items as $item) {
            if ((bool) $this->attributes->getItemValue($item, ProductAttributes::DISABLE_CHECKOUT)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the longest drop-off delay any item asks for, or null when none does.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    public function getDropOffDelay(array $items): ?int
    {
        $this->attributes->preloadItems($items);

        $highest = null;

        foreach ($items as $item) {
            $delay = $this->attributes->getItemValue($item, ProductAttributes::DROPOFF_DELAY);

            if ($delay > $highest) {
                $highest = $delay;
            }
        }

        return $highest > 0 ? $highest : null;
    }

    /**
     * Check whether the products, else the carrier's default option, force the option on, as the
     * export does in DefaultOptions::hasOptionSet().
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    private function isOptionForcedOn(array $items, string $carrierPath, string $option, ?int $storeId): bool
    {
        $fromProducts = ShipmentOptionsResolver::getOptionFromProducts($items, $this->attributes, $option);

        if (null !== $fromProducts) {
            return $fromProducts;
        }

        $defaultOption = $carrierPath . 'default_options/' . $option;
        $quote         = $items ? reset($items)->getQuote() : null;

        return ShipmentOptionsResolver::isDefaultOptionOn(
            $this->config->getConfigValue($defaultOption . '_active', $storeId),
            $this->config->getConfigValue($defaultOption . '_from_price', $storeId),
            $quote ? (float) $quote->getGrandTotal() : 0.0
        );
    }
}
