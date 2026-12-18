<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use Magento\Quote\Model\Quote;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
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
    private DropOffSettings     $dropOffSettings;

    public function __construct(
        Tax                 $tax,
        Config              $config,
        DeliveryCosts       $deliveryCosts,
        PackageTypeResolver $packageTypeResolver,
        CartShippingRules   $cartRules,
        CapabilitiesLookup  $capabilityLookup,
        DropOffSettings     $dropOffSettings
    )
    {
        $this->tax                 = $tax;
        $this->config              = $config;
        $this->deliveryCosts       = $deliveryCosts;
        $this->packageTypeResolver = $packageTypeResolver;
        $this->cartRules           = $cartRules;
        $this->capabilityLookup    = $capabilityLookup;
        $this->dropOffSettings     = $dropOffSettings;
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
        $showTotalPrice  = ! $this->config->isPriceShownAsSurcharge();

        $items           = $quote->getAllItems();
        // once per request: every delivery type of every carrier compares the same amount
        $orderAmount     = $this->deliveryCosts->getOrderAmount($quote);

        foreach ($carrierNames as $carrierName) {
            if (! $this->isCarrierOffered($quote, $storeId, $carrierName, $packageType, $country)) {
                // Widget v7 ignores allowDeliveryOptions; a carrier missing from carrierSettings is not shown.
                continue;
            }

            $carrierPath  = Config::getCarrierPath($carrierName);
            // Per carrier: the carrier's own default option setting can force an option.
            $capabilities = $this->capabilityLookup->forRequest(
                $storeId,
                $country,
                $packageType,
                null,
                null,
                $this->cartRules->getForcedCheckoutOptions($items, $carrierName, $storeId)
            );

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

            $allowPickup           = $this->config->getBoolConfig($carrierPath, Config::CARRIER_PICKUP_ACTIVE);
            $allowStandardDelivery = $this->config->getBoolConfig($carrierPath, Config::CARRIER_DELIVERY_ACTIVE);
            $allowMorningDelivery  = $canHaveDeliveryType[DeliveryType::MORNING_NAME] && $this->config->getBoolConfig($carrierPath, 'morning/active');
            $allowEveningDelivery  = $canHaveDeliveryType[DeliveryType::EVENING_NAME] && $this->config->getBoolConfig($carrierPath, 'evening/active');
            $allowExpressDelivery  = $canHaveExpress && $this->config->getBoolConfig($carrierPath, 'express/active');
            $carrierSettings[$carrierName] = [
                'allowDeliveryOptions'  => true,
                'allowStandardDelivery' => $allowStandardDelivery,
                'allowSignature'        => $canHaveSignature && $this->config->getBoolConfig($carrierPath, 'delivery/signature_active'),
                'allowReceiptCode'      => $canHaveReceiptCode && $this->config->getBoolConfig($carrierPath, 'delivery/receipt_code_active'),
                'allowOnlyRecipient'    => $canHaveOnlyRecipient && $this->config->getBoolConfig($carrierPath, 'delivery/only_recipient_active'),
                'allowPriorityDelivery' => $canHavePriorityDelivery && $this->cartRules->allowsPriorityDelivery($items, $carrierName, $storeId),
                'allowMorningDelivery'  => $allowMorningDelivery,
                'allowEveningDelivery'  => $allowEveningDelivery,
                'allowPickupLocations'  => $canHaveDeliveryType[DeliveryType::PICKUP_NAME] && $allowPickup,
                // Not a capability the API reports, so never offered, whatever a stored row says.
                'allowMondayDelivery'   => false,
                // @TODO INT-1464: no admin field switches it on and the export has no same day time check.
                'allowSameDayDelivery'  => false,
                'allowExpressDelivery'  => $allowExpressDelivery,

                'dropOffDays' => $this->dropOffSettings->dropOffDays($carrierName),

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
     * Check whether the carrier offers delivery options for this cart: no product hides them, the
     * capabilities filtered by the forced options carry the package type, one delivery type is on,
     * and a mailbox cart fits the carrier's mailbox maximum.
     */
    public function isCarrierOffered(Quote $quote, int $storeId, string $carrierName, string $packageType, string $country): bool
    {
        $items = $quote->getAllItems();

        if ($this->cartRules->hidesDeliveryOptions($items)) {
            return false;
        }

        $carrierPath  = Config::getCarrierPath($carrierName);
        $capabilities = $this->capabilityLookup->forRequest(
            $storeId,
            $country,
            $packageType,
            null,
            null,
            $this->cartRules->getForcedCheckoutOptions($items, $carrierName, $storeId)
        );

        if (! $capabilities->hasPackageType($carrierName, $packageType)) {
            return false;
        }

        $hasDeliveryType = $this->config->getBoolConfig($carrierPath, 'pickup/active')
            || $this->config->getBoolConfig($carrierPath, 'delivery/active')
            || ($capabilities->hasDeliveryType($carrierName, $packageType, DeliveryType::MORNING_NAME)
                && $this->config->getBoolConfig($carrierPath, 'morning/active'))
            || ($capabilities->hasDeliveryType($carrierName, $packageType, DeliveryType::EVENING_NAME)
                && $this->config->getBoolConfig($carrierPath, 'evening/active'));

        if (! $hasDeliveryType) {
            return false;
        }

        return PackageType::MAILBOX_NAME !== $packageType
               || $this->packageTypeResolver->fitsMailboxWeight(
                   $items,
                   $carrierName,
                   $capabilities->getWeightRangeFor($carrierName, PackageType::MAILBOX_NAME),
                   $storeId
               );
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
}
