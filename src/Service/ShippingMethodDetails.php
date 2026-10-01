<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use Magento\Quote\Model\Quote;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Adapter\DeliveryOptions\ShipmentOptions;
use MyParcelNL\Magento\Model\Shipment\Carrier as ShipmentCarrier;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

/** The price and the title of the myparcel shipping method for the delivery options the shopper chose. */
class ShippingMethodDetails
{
    /** Checkout wording, so package_small is 'Packet' as in the widget, not the admin's PackageType::TITLES. */
    private const PACKAGE_TYPE_TITLES = [
        'package'       => 'Package',
        'mailbox'       => 'Mailbox',
        'digital_stamp' => 'Digital stamp',
        'package_small' => 'Packet',
    ];

    private Config        $config;
    private DeliveryCosts $deliveryCosts;

    public function __construct(Config $config, DeliveryCosts $deliveryCosts)
    {
        $this->config        = $config;
        $this->deliveryCosts = $deliveryCosts;
    }

    /** Get the price of the myparcel shipping method for the delivery options the shopper chose. */
    public function getAmount(Quote $quote, DeliveryOptions $deliveryOptions): float
    {
        $carrier         = $deliveryOptions->getCarrier();
        $configPath      = null === $carrier ? '' : Config::getCarrierPath($carrier);
        $shipmentOptions = $deliveryOptions->getShipmentOptions();
        $deliveryType    = $deliveryOptions->getDeliveryType();

        // the nulls take carrier, package type and country from the quote
        $amount = $this->deliveryCosts->getBasePrice($quote, null, null, null, $deliveryType);
        // the delivery type is never below 0 before the option fees, as the widget shows it (CheckoutCarrierSettings)
        $amount = max(0.0, $amount + $this->config->getFloatConfig($configPath, "$deliveryType/fee"));

        foreach (ShipmentOption::feePaths() as $option => $feePath) {
            if (! $shipmentOptions->option($option)) {
                continue;
            }
            $amount += $this->config->getFloatConfig($configPath, $feePath);
        }

        // the method should never give a discount on the order, so we return 0 if the amount is negative
        return max(0, $amount);
    }

    /** Get the title of the myparcel shipping method: the carrier name, or the chosen delivery details. */
    public function getTitle(DeliveryOptions $deliveryOptions): string
    {
        $shipmentOptions = $deliveryOptions->getShipmentOptions();
        $carrierName     = $deliveryOptions->getCarrier();

        if (null === $carrierName || '0' === $this->config->getGeneralConfig('shipping_methods/show_details_in_summary')) {
            return $this->config->getMagentoCarrierConfig('name');
        }

        $carrierHuman = ShipmentCarrier::humanFor($carrierName);

        $deliveryTypeTitle = DeliveryType::TITLES[$deliveryOptions->getDeliveryType()] ?? $deliveryOptions->getDeliveryType();
        $packageTypeTitle  = self::PACKAGE_TYPE_TITLES[$deliveryOptions->getPackageType()] ?? $deliveryOptions->getPackageType();

        $parts = [$carrierHuman . ' ' . __($deliveryTypeTitle), (string) __($packageTypeTitle)];

        foreach (ShipmentOptions::optionKeys() as $option) {
            // insurance is an amount, not an option that is on or off
            if (ShipmentOption::INSURANCE !== $option && $shipmentOptions->option($option)) {
                $parts[] = (string) __(ShipmentOption::labelFor($option));
            }
        }

        return implode(', ', $parts);
    }
}
