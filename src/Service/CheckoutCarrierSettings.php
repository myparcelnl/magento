<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use Magento\Quote\Model\Quote;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\PriceDeliveryOptionsView;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;

/**
 * The carrierSettings the checkout widget gets per carrier: what it may offer and at which price.
 *
 * Capabilities gate the delivery types and options they report, except standard delivery, which only the
 * carrier setting decides. The carrier settings can only switch them off.
 */
class CheckoutCarrierSettings
{
    private Tax                 $tax;
    private Config              $config;
    private DeliveryCosts       $deliveryCosts;
    private PackageTypeResolver $packageTypeResolver;
    private CartShippingRules   $cartRules;
    private CapabilitiesLookup  $capabilityLookup;

    public function __construct(
        Tax                 $tax,
        Config              $config,
        DeliveryCosts       $deliveryCosts,
        PackageTypeResolver $packageTypeResolver,
        CartShippingRules   $cartRules,
        CapabilitiesLookup  $capabilityLookup
    )
    {
        $this->tax                 = $tax;
        $this->config              = $config;
        $this->deliveryCosts       = $deliveryCosts;
        $this->packageTypeResolver = $packageTypeResolver;
        $this->cartRules           = $cartRules;
        $this->capabilityLookup    = $capabilityLookup;
    }

    /**
     * Get the widget's carrierSettings for each carrier: what it may offer, and at what price.
     *
     * @param string[] $carrierNames
     * @return array<string, array> the settings by carrier name
     */
    public function getCarrierSettings(Quote $quote, int $storeId, string $packageType, string $country, array $carrierNames): array
    {
        $carrierSettings = [];
        $showTotalPrice  = $this->config->getConfigValue(Config::XML_PATH_GENERAL . 'shipping_methods/delivery_options_prices') === PriceDeliveryOptionsView::TOTAL;

        $items           = $quote->getAllItems();
        $capabilities    = $this->capabilityLookup->forRequest($storeId, $country, $packageType);
        $hidesForProduct = $this->cartRules->hidesDeliveryOptions($items);
        // once per request: every delivery type of every carrier compares the same amount
        $orderAmount     = $this->deliveryCosts->getOrderAmount($quote);

        foreach ($carrierNames as $carrierName) {
            $carrierPath = Config::CARRIERS_XML_PATH_MAP[$carrierName];

            $basePrices          = [];
            $canHaveDeliveryType = [];

            // the matrix can price each delivery type differently, the fees come on top of that
            foreach (DeliveryType::pricedPerTypeNames() as $deliveryType) {
                $basePrices[$deliveryType]          = $this->deliveryCosts->getBasePriceForClient($quote, $carrierName, $packageType, $country, $deliveryType, $orderAmount);
                $canHaveDeliveryType[$deliveryType] = DeliveryType::DEFAULT_NAME === $deliveryType
                                                      || $capabilities->hasDeliveryType($carrierName, $packageType, $deliveryType);
            }

            $basePrice = $basePrices[DeliveryType::DEFAULT_NAME];

            $canHaveExpress          = $capabilities->hasDeliveryType($carrierName, $packageType, DeliveryType::EXPRESS_NAME);
            $canHaveSignature        = $capabilities->hasOption($carrierName, $packageType, ShipmentOption::SIGNATURE);
            $canHaveReceiptCode      = $capabilities->hasOption($carrierName, $packageType, ShipmentOption::RECEIPT_CODE);
            $canHavePriorityDelivery = $capabilities->hasOption($carrierName, $packageType, ShipmentOption::PRIORITY_DELIVERY);
            $canHaveOnlyRecipient    = $capabilities->hasOption($carrierName, $packageType, ShipmentOption::ONLY_RECIPIENT);
            $canHaveAgeCheck         = $capabilities->hasOption($carrierName, $packageType, ShipmentOption::AGE_CHECK);

            $addBasePrice        = ($showTotalPrice) ? $basePrice : 0;
            // only PostNL has the Monday settings, and capabilities do not report Monday delivery
            $mondayFee           = $this->tax->shippingPrice($this->config->getFloatConfig($carrierPath, 'delivery/monday_fee'), $quote) + $addBasePrice;
            $forcedOptions       = $this->cartRules->getForcedOptions($items, $carrierName, $storeId);
            $isAgeCheckActive    = $canHaveAgeCheck && in_array(ShipmentOption::AGE_CHECK, $forcedOptions, true);

            $optionPrices = [];
            foreach (ShipmentOption::feePaths() as $option => $feePath) {
                $optionPrices[self::getPriceKeyFromOption($option)] = $capabilities->hasOption($carrierName, $packageType, $option)
                    ? $this->tax->shippingPrice($this->config->getFloatConfig($carrierPath, $feePath), $quote)
                    : 0;
            }

            // the price per delivery type, with the fee of its own config group on top (standard has none)
            $deliveryTypePrices = [];
            foreach (DeliveryType::pricedPerTypeNames() as $deliveryType) {
                $typeFee = DeliveryType::DEFAULT_NAME === $deliveryType
                    ? 0.0
                    : $this->tax->shippingPrice($this->config->getFloatConfig($carrierPath, "$deliveryType/fee"), $quote);

                $deliveryTypePrices[self::getPriceKeyFromDeliveryType($deliveryType)] = $canHaveDeliveryType[$deliveryType]
                    ? self::getDeliveryTypePrice($basePrices, $deliveryType, $typeFee, $showTotalPrice)
                    : 0;
            }

            $allowPickup           = $this->config->getBoolConfig($carrierPath, 'pickup/active');
            $allowStandardDelivery = $this->config->getBoolConfig($carrierPath, 'delivery/active');
            $allowMorningDelivery  = ! $isAgeCheckActive && $canHaveDeliveryType[DeliveryType::MORNING_NAME] && $this->config->getBoolConfig($carrierPath, 'morning/active');
            $allowEveningDelivery  = ! $isAgeCheckActive && $canHaveDeliveryType[DeliveryType::EVENING_NAME] && $this->config->getBoolConfig($carrierPath, 'evening/active');
            $allowExpressDelivery  = $canHaveExpress && $this->config->getBoolConfig($carrierPath, 'express/active');
            // one package type serves the whole checkout, so check that this carrier can carry the forced options on it
            $canCarryForced        = $capabilities->hasEveryOption($carrierName, $packageType, $forcedOptions);
            $allowDeliveryOptions  = $canCarryForced
                                     && ! $hidesForProduct
                                     && ($allowPickup || $allowStandardDelivery || $allowMorningDelivery || $allowEveningDelivery);

            if ($allowDeliveryOptions && $packageType === PackageType::MAILBOX_NAME) {
                $allowDeliveryOptions = $this->packageTypeResolver->fitsMailboxWeight(
                    $items,
                    $carrierName,
                    $capabilities->getWeightRangeFor($carrierName, PackageType::MAILBOX_NAME),
                    $storeId
                );
            }

            $carrierSettings[$carrierName] = [
                'allowDeliveryOptions'  => $allowDeliveryOptions,
                'allowStandardDelivery' => $allowStandardDelivery,
                'allowSignature'        => $canHaveSignature && $this->config->getBoolConfig($carrierPath, 'delivery/signature_active'),
                'allowReceiptCode'      => $canHaveReceiptCode && $this->config->getBoolConfig($carrierPath, 'delivery/receipt_code_active'),
                'allowOnlyRecipient'    => $canHaveOnlyRecipient && $this->config->getBoolConfig($carrierPath, 'delivery/only_recipient_active'),
                'allowPriorityDelivery' => $canHavePriorityDelivery && $this->cartRules->allowsPriorityDelivery($items, $carrierName, $storeId),
                'allowMorningDelivery'  => $allowMorningDelivery,
                'allowEveningDelivery'  => $allowEveningDelivery,
                'allowPickupLocations'  => $canHaveDeliveryType[DeliveryType::PICKUP_NAME] && $allowPickup && ! $hidesForProduct,
                'allowMondayDelivery'   => $this->config->getBoolConfig($carrierPath, 'delivery/monday_active'),
                // @TODO INT-1464: no admin field switches it on and the export has no same day time check.
                'allowSameDayDelivery'  => false,
                'allowExpressDelivery'  => $allowExpressDelivery,

                'dropOffDays' => $this->getDropOffDays($carrierName),

                'priceMondayDelivery'   => $mondayFee,
                // because of how the delivery options work, we need to put the correctly calculated price in separate keys:
                'pricePackageTypeMailbox'      => $basePrice,
                'pricePackageTypeDigitalStamp' => $basePrice,
                'pricePackageTypePackageSmall' => $basePrice,
                // if you want separate package type prices, get them with this: $this->deliveryCosts->getBasePrice($quote, $carrierName, $packageType, $country);
            ] + $deliveryTypePrices + $optionPrices;
        }

        return $carrierSettings;
    }

    /**
     * Get the widget's price key of a delivery type: pricePickup, or price{Name}Delivery for the others.
     *
     * @see https://github.com/myparcelnl/delivery-options/blob/main/libs/shared/src/utils/capabilitiesMapping.ts
     *      toDeliveryPriceKey() builds the same keys in the widget, keep the two the same
     */
    private static function getPriceKeyFromDeliveryType(string $deliveryType): string
    {
        if (DeliveryType::PICKUP_NAME === $deliveryType) {
            return 'pricePickup';
        }

        return self::getPriceKeyFromOption($deliveryType . '_delivery');
    }

    /** Get the widget's price key of an option fee: signature -> priceSignature. */
    private static function getPriceKeyFromOption(string $option): string
    {
        return 'price' . str_replace('_', '', ucwords($option, '_'));
    }

    /**
     * Get the price the widget shows for a delivery type: the total, or the surcharge on standard delivery. Either way
     * standard delivery plus the surcharge comes to the total, which is never negative.
     *
     * @param array<string, float> $basePrices by delivery type name, holding at least standard
     */
    private static function getDeliveryTypePrice(array $basePrices, string $deliveryType, float $fee, bool $showTotalPrice): float
    {
        $standard = $basePrices[DeliveryType::DEFAULT_NAME];

        if ($showTotalPrice) {
            return max(0.0, $basePrices[$deliveryType] + $fee);
        }

        // the difference first, so equal base prices leave the fee exactly as it was
        return max(-$standard, $basePrices[$deliveryType] - $standard + $fee);
    }

    private function getDropOffDays(string $carrierName): array
    {
        $carrierPath = Config::CARRIERS_XML_PATH_MAP[$carrierName];
        $dropOffDays = [];
        for ($weekday = 0; $weekday < 7; $weekday++) {
            if ($this->config->getBoolConfig($carrierPath, "drop_off_days/day_{$weekday}_active")) {
                $dropOffDays[] = (object) [
                    'weekday'    => $weekday,
                    'cutoffTime' => $this->config->getTimeConfig($carrierPath, "drop_off_days/cutoff_time_$weekday"),
                ];
            }
        }

        return $dropOffDays;
    }
}
