<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Quote;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Magento\Model\Settings\Proposition;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\Carrier as ShipmentCarrier;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\PackageTypeCandidates;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\PriceDeliveryOptionsView;
use MyParcelNL\Magento\Service\AccountSettings\ContractDefinitions;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Service\CartShippingRules;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DeliveryCosts;
use MyParcelNL\Magento\Service\DropOffSettings;
use MyParcelNL\Magento\Service\NeedsQuoteProps;
use MyParcelNL\Magento\Service\PackageTypeResolver;
use MyParcelNL\Magento\Service\Tax;
use MyParcelNL\Sdk\Services\CountryCodes;

/**
 * The delivery options the checkout widget is offered for the current quote.
 *
 * The one place a package type is ruled out because an option the order forces cannot ride on it
 * (checkPackageType()); the API stays the validator. A permissive capability set restricts nothing.
 */
class Checkout
{
    use NeedsQuoteProps;

    public const MAGENTO_CARRIER_CODE_FREE_SHIPPING = 'freeshipping';

    private Tax                   $tax;
    private Config                $config;
    private DeliveryCosts         $deliveryCosts;
    private PackageTypeResolver   $packageTypeResolver;
    private CartShippingRules     $cartRules;
    private Quote                 $quote;
    private StoreManagerInterface $storeManager;
    private CapabilitiesLookup    $capabilityLookup;
    private ContractDefinitions   $contractDefinitions;
    private StoredAccount         $storedAccount;
    private DropOffSettings       $dropOffSettings;

    /** The quote's store, for the reads of the cart rules, the package type resolver and capabilities. */
    private int $storeId;

    /** @var string[]|null the carriers with delivery or pickup on; getDeliveryOptions() asks more than once */
    private ?array $activeCarriers = null;

    /**
     * Checkout constructor.
     *
     * @param Tax                   $tax
     * @param Config                $config
     * @param DeliveryCosts         $deliveryCosts
     * @param PackageTypeResolver   $packageTypeResolver
     * @param CartShippingRules     $cartRules
     * @param StoreManagerInterface $storeManager
     * @param CapabilitiesLookup    $capabilityLookup
     * @param ContractDefinitions   $contractDefinitions
     * @param StoredAccount         $storedAccount
     * @param DropOffSettings       $dropOffSettings
     */
    public function __construct(
        Tax                   $tax,
        Config                $config,
        DeliveryCosts         $deliveryCosts,
        PackageTypeResolver   $packageTypeResolver,
        CartShippingRules     $cartRules,
        StoreManagerInterface $storeManager,
        CapabilitiesLookup    $capabilityLookup,
        ContractDefinitions   $contractDefinitions,
        StoredAccount         $storedAccount,
        DropOffSettings       $dropOffSettings
    )
    {
        $this->tax                 = $tax;
        $this->config              = $config;
        $this->deliveryCosts       = $deliveryCosts;
        $this->packageTypeResolver = $packageTypeResolver;
        $this->cartRules           = $cartRules;
        $this->storeManager        = $storeManager;
        $this->capabilityLookup    = $capabilityLookup;
        $this->contractDefinitions = $contractDefinitions;
        $this->storedAccount       = $storedAccount;
        $this->dropOffSettings     = $dropOffSettings;
    }

    /** Get a copy that works on this quote instead of the session's, for a rate request. */
    public function forQuote(Quote $quote): self
    {
        $checkout = clone $this;
        $checkout->useQuote($quote);

        return $checkout;
    }

    /** Check whether at least one carrier offers delivery options for this cart going to $country. */
    public function hasCarrierToOffer(string $country): bool
    {
        $this->loadSessionQuoteIfUnset();

        $packageType     = $this->getPackageType($country);
        $items           = $this->quote->getAllItems();
        $hidesForProduct = $this->cartRules->hidesDeliveryOptions($items);

        foreach ($this->getActiveCarriers() as $carrierName) {
            if ($this->isCarrierOffered($carrierName, $packageType, $country, $items, $hidesForProduct)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get settings for MyParcel delivery options.
     * Warning: as a side effect this method will set the free shipping availability in the session, when an address is provided.
     *
     * @param array $forAddress associative array holding the latest address from the client
     *
     * @return array
     * @throws NoSuchEntityException|LocalizedException
     */
    public function getDeliveryOptions(array $forAddress = []): array
    {
        $this->loadSessionQuoteIfUnset();

        $country = $forAddress['countryId'] ?? null;

        if ($country
            && ! $this->isFakeRequest($forAddress)
            && in_array($country, CountryCodes::ALL, true)
        ) {
            $this->setFreeShippingAvailability($this->quote, $forAddress);
        } else {
            $country = $this->quote->getShippingAddress()->getCountryId() ?? $this->config->getConfigValue('general/country/default') ?? CountryCodes::CC_NL;
        }

        $packageType = $this->getPackageType($country);

        $data = [
            'carrierCode'     => Carrier::CODE,
            'useFreeShipping' => '1' === $this->config->getGeneralConfig('matrix/use_free_shipping'),
            'config'          => array_merge(
                $this->getGeneralData(),
                $this->getDeliveryData($packageType, $country),
                ['packageType' => $packageType]
            ),
            'strings'         => $this->getDeliveryOptionsStrings(),
            'forAddress'      => $forAddress,
        ];

        return [
            'root' => [
                'version' => $this->config->getVersion(),
                'data'    => $data,
            ],
        ];
    }

    /**
     * Get general data
     *
     * @return array
     * @throws NoSuchEntityException|LocalizedException
     */
    private function getGeneralData(): array
    {
        $activeCarriers = $this->getActiveCarriers();
        $carrierPath    = isset($activeCarriers[0]) ? Config::getCarrierPath($activeCarriers[0]) : null;
        $deliveryDaysWindow = $this->dropOffSettings->deliveryDaysWindow();

        return [
            'platform'                          => $this->propositionName(),
            'currency'                          => $this->storeManager->getStore()->getCurrentCurrency()->getCode(),
            'proxyCapabilities'                 => $this->proxyCapabilitiesUrl(),
            'showDeliveryDate'                  => $deliveryDaysWindow > 0,
            'deliveryDaysWindow'                => $deliveryDaysWindow,
            'dropOffDelay'                      => $this->getDropOffDelay(),
            'pickupLocationsDefaultView'        => $this->config->getConfigValue(Config::XML_PATH_GENERAL . 'shipping_methods/pickup_locations_view'),
            'allowPickupLocationsViewSelection' => $this->config->getBoolConfig(Config::XML_PATH_GENERAL, 'shipping_methods/pickup_locations_view_change_allowed'),
            'showPriceSurcharge'                => $this->config->getConfigValue(Config::XML_PATH_GENERAL . 'shipping_methods/delivery_options_prices') === PriceDeliveryOptionsView::SURCHARGE,
            'excludeParcelLockers'              => $this->isExcludeParcelLockersActive($carrierPath),
            'compactView'                       => $this->config->getBoolConfig(Config::XML_PATH_GENERAL, 'shipping_methods/compact_view'),
            'popUpMap'                          => $this->config->getBoolConfig(Config::XML_PATH_GENERAL, 'shipping_methods/pop_up_map'),
        ];
    }

    /** Carries the store in the URL, so the proxy uses this store's api key whatever the store cookie says. */
    private function proxyCapabilitiesUrl(): string
    {
        return $this->storeManager->getStore()->getUrl('', [
            '_direct'       => 'myparcel/proxy/core/shipments/capabilities',
            '_scope_to_url' => true,
            '_nosid'        => true,
        ]);
    }

    /** The widget needs a proposition, so a store without a listed one gets the default. */
    private function propositionName(): string
    {
        return ($this->storedAccount->propositionForStore($this->storeId) ?? Proposition::default())->getName();
    }

    /**
     * Get general data
     *
     * @param string $country
     * @return string
     */
    private function getPackageType(string $country): string
    {
        $packageType    = PackageType::PACKAGE_NAME;
        $activeCarriers = $this->getActiveCarriers();

        foreach ($activeCarriers as $carrier) {
            $tentativePackageType = $this->checkPackageType($carrier, $country);

            switch ($tentativePackageType) {
                case PackageType::DIGITAL_STAMP_NAME:
                    return PackageType::DIGITAL_STAMP_NAME;
                case PackageType::MAILBOX_NAME:
                    $packageType = PackageType::MAILBOX_NAME;
                    break;
                case PackageType::PACKAGE_SMALL_NAME:
                    return PackageType::PACKAGE_SMALL_NAME;
            }
        }

        return $packageType;
    }

    /**
     * Get delivery data
     *
     * @param string $packageType
     * @param string $country
     * @return array
     */
    private function getDeliveryData(string $packageType, string $country): array
    {
        $myParcelConfig = [];
        $activeCarriers = $this->getActiveCarriers();
        $showTotalPrice = $this->config->getConfigValue(Config::XML_PATH_GENERAL . 'shipping_methods/delivery_options_prices') === PriceDeliveryOptionsView::TOTAL;

        $quote           = $this->quote;
        $items           = $quote->getAllItems();
        $hidesForProduct = $this->cartRules->hidesDeliveryOptions($items);
        // once per request: every delivery type of every carrier compares the same amount
        $orderAmount     = $this->deliveryCosts->getOrderAmount($quote);

        foreach ($activeCarriers as $carrierName) {
            if (! $this->isCarrierOffered($carrierName, $packageType, $country, $items, $hidesForProduct)) {
                // Widget v7 ignores allowDeliveryOptions; a carrier missing from carrierSettings is not shown.
                continue;
            }

            $carrierPath  = Config::getCarrierPath($carrierName);
            // Per carrier: the carrier's own default option setting can force an option.
            $capabilities = $this->getCapabilities(
                $country,
                $packageType,
                $this->cartRules->getForcedCheckoutOptions($items, $carrierPath, $this->storeId)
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

            $addBasePrice        = ($showTotalPrice) ? $basePrice : 0;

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
                    ? self::deliveryTypePrice($basePrices, $deliveryType, $typeFee, $showTotalPrice)
                    : 0;
            }

            $allowPickup           = $this->config->getBoolConfig($carrierPath, 'pickup/active');
            $allowStandardDelivery = $this->config->getBoolConfig($carrierPath, 'delivery/active');
            $allowMorningDelivery  = $canHaveDeliveryType[DeliveryType::MORNING_NAME] && $this->config->getBoolConfig($carrierPath, 'morning/active');
            $allowEveningDelivery  = $canHaveDeliveryType[DeliveryType::EVENING_NAME] && $this->config->getBoolConfig($carrierPath, 'evening/active');
            $allowExpressDelivery  = $canHaveExpress && $this->config->getBoolConfig($carrierPath, 'express/active');
            $myParcelConfig['carrierSettings'][$carrierName] = [
                'allowDeliveryOptions'  => true,
                'allowStandardDelivery' => $allowStandardDelivery,
                'allowSignature'        => $canHaveSignature && $this->config->getBoolConfig($carrierPath, 'delivery/signature_active'),
                'allowReceiptCode'      => $canHaveReceiptCode && $this->config->getBoolConfig($carrierPath, 'delivery/receipt_code_active'),
                'allowOnlyRecipient'    => $canHaveOnlyRecipient && $this->config->getBoolConfig($carrierPath, 'delivery/only_recipient_active'),
                'allowPriorityDelivery' => $canHavePriorityDelivery && $this->cartRules->allowsPriorityDelivery($items, $carrierPath, $this->storeId),
                'allowMorningDelivery'  => $allowMorningDelivery,
                'allowEveningDelivery'  => $allowEveningDelivery,
                'allowPickupLocations'  => $canHaveDeliveryType[DeliveryType::PICKUP_NAME] && $allowPickup,
                // Not a capability the API reports, so never offered, whatever a stored row says.
                'allowMondayDelivery'   => false,
                // @TODO INT-1464: no admin field switches it on and the export has no same day time check.
                'allowSameDayDelivery'  => false,
                'allowExpressDelivery'  => $allowExpressDelivery,

                'dropOffDays' => $this->dropOffSettings->dropOffDays($carrierPath),

                // because of how the delivery options work, we need to put the correctly calculated price in separate keys:
                'pricePackageTypeMailbox'      => $basePrice,
                'pricePackageTypeDigitalStamp' => $basePrice,
                'pricePackageTypePackageSmall' => $basePrice,
                // if you want separate package type prices, get them with this: $this->deliveryCosts->getBasePrice($this->quote, $carrierName, $packageType, $country);
            ] + $deliveryTypePrices + $optionPrices;
        }

        return $myParcelConfig;
    }

    /**
     * @see CapabilitiesLookup::forRequest() for what a null package type asks, and what it must not be used for.
     *
     * @param string[] $forced the forced keepAtCheckout options, sent as a filter
     */
    /**
     * Check whether the carrier offers delivery options for this cart: no product hides them, the
     * capabilities filtered by the forced options carry the package type, one delivery type is on,
     * and a mailbox cart fits the carrier's mailbox maximum.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    private function isCarrierOffered(
        string $carrierName,
        string $packageType,
        string $country,
        array  $items,
        bool   $hidesForProduct
    ): bool
    {
        if ($hidesForProduct) {
            return false;
        }

        $carrierPath  = Config::getCarrierPath($carrierName);
        $capabilities = $this->getCapabilities(
            $country,
            $packageType,
            $this->cartRules->getForcedCheckoutOptions($items, $carrierPath, $this->storeId)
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
               || $this->packageTypeResolver->fitsMailboxWeight($items, $carrierPath, $this->storeId);
    }

    private function useQuote(Quote $quote): void
    {
        $this->quote          = $quote;
        // A quote without a store id resolves as store 0, which is not the same as null.
        $this->storeId        = (int) $quote->getStoreId();
        $this->activeCarriers = null;
    }

    /** Use the session's quote unless forQuote() or a test gave one: a rate request may have no session. */
    private function loadSessionQuoteIfUnset(): void
    {
        if (! isset($this->quote)) {
            $this->useQuote($this->getQuoteFromCurrentSession());
        }
    }

    private function getCapabilities(string $country, ?string $packageType = null, array $forced = []): CapabilitySet
    {
        return $this->capabilityLookup->forRequest($this->storeId, $country, $packageType, null, null, $forced);
    }

    /**
     * The widget takes pickup as pricePickup, every other delivery type as price{Name}Delivery.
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

    /** The widget's price key for an option fee: signature -> priceSignature. */
    private static function getPriceKeyFromOption(string $option): string
    {
        return 'price' . str_replace('_', '', ucwords($option, '_'));
    }

    /**
     * The price the widget shows for a delivery type: the total, or the surcharge on standard delivery. Either way
     * standard delivery plus the surcharge comes to the total, which is never negative.
     *
     * @param array<string, float> $basePrices by delivery type name, holding at least standard
     */
    private static function deliveryTypePrice(array $basePrices, string $deliveryType, float $fee, bool $showTotalPrice): float
    {
        $standard = $basePrices[DeliveryType::DEFAULT_NAME];

        if ($showTotalPrice) {
            return max(0.0, $basePrices[$deliveryType] + $fee);
        }

        // the difference first, so equal base prices leave the fee exactly as it was
        return max(-$standard, $basePrices[$deliveryType] - $standard + $fee);
    }

    /**
     * The exportable carriers in this store's contract with delivery or pickup switched on. None when
     * the contract could not be read: a checkout without carriers is the failure we accept, and the
     * settings form says why.
     *
     * @return string[]
     */
    public function getActiveCarriers(): array
    {
        if (! isset($this->storeId)) {
            $this->loadSessionQuoteIfUnset();
        }

        if (null !== $this->activeCarriers) {
            return $this->activeCarriers;
        }

        $contracted = $this->contractDefinitions->forScope(ScopeInterface::SCOPE_STORES, $this->storeId)->carriers();

        $carriers = [];
        foreach (array_filter($contracted, [ShipmentCarrier::class, 'isExportable']) as $carrier) {
            $path = Config::getCarrierPath($carrier);

            if ($this->config->getBoolConfig($path, 'delivery/active') ||
                $this->config->getBoolConfig($path, 'pickup/active')
            ) {
                $carriers[] = $carrier;
            }
        }

        return $this->activeCarriers = $carriers;
    }

    /**
     * Get delivery options strings
     *
     * @return array
     */
    private function getDeliveryOptionsStrings(): array
    {
        return [
            'deliveryTitle'         => $this->config->getGeneralConfig('delivery_titles/delivery_title') ?: __('Delivery Options'),
            'headerDeliveryOptions' => $this->config->getGeneralConfig('delivery_titles/header_delivery_options') ?: __('Delivery options'),

            'deliveryStandardTitle' => $this->config->getGeneralConfig('delivery_titles/standard_delivery_title') ?: __('Standard Delivery'),
            'deliveryMorningTitle'  => $this->config->getGeneralConfig('delivery_titles/morning_title') ?: __('Morning Delivery'),
            'deliveryEveningTitle'  => $this->config->getGeneralConfig('delivery_titles/evening_title') ?: __('Evening Delivery'),
            'deliveryPickupTitle'   => $this->config->getGeneralConfig('delivery_titles/pickup_title') ?: __('Pickup locations'),

            'priorityDeliveryTitle' => $this->config->getGeneralConfig('delivery_titles/priority_delivery_title') ?: __('Priority delivery'),
            'saturdayDeliveryTitle' => $this->config->getGeneralConfig('delivery_titles/saturday_title') ?: __('Saturday delivery'),

            'signatureTitle'     => $this->config->getGeneralConfig('delivery_titles/signature_title') ?: __('Signature'),
            'onlyRecipientTitle' => $this->config->getGeneralConfig('delivery_titles/only_recipient_title') ?: __('Only Recipient'),
            'hideSenderTitle'    => $this->config->getGeneralConfig('delivery_titles/hide_sender_title') ?: __('Hide Sender'),

            'packageTypeMailbox'      => $this->config->getGeneralConfig('delivery_titles/mailbox_title') ?: __('Mailbox'),
            'packageTypeDigitalStamp' => $this->config->getGeneralConfig('delivery_titles/digital_stamp_title') ?: __('Digital Stamp'),
            'packageTypePackageSmall' => $this->config->getGeneralConfig('delivery_titles/package_small_title') ?: __('Packet'),

            'pickupTitle'               => $this->config->getGeneralConfig('delivery_titles/pickup_title') ?: __('Pickup locations'),
            'pickUpFrom'                => __('Pick up from'),
            'pickupLocationsListButton' => $this->config->getGeneralConfig('delivery_titles/pickup_list_button_title') ?: __('List'),
            'pickupLocationsMapButton'  => $this->config->getGeneralConfig('delivery_titles/pickup_map_button_title') ?: __('Map'),
            'list'                      => $this->config->getGeneralConfig('delivery_titles/pickup_list_button_title') ?: __('List'),
            'map'                       => $this->config->getGeneralConfig('delivery_titles/pickup_map_button_title') ?: __('Map'),
            'compactBackToOverview'     => $this->config->getGeneralConfig('delivery_titles/compact_back_to_overview_title') ?: __('Back to overview'),
            'compactDelivery'           => $this->config->getGeneralConfig('delivery_titles/compact_delivery_title') ?: __('Delivery'),
            'compactPickup'             => $this->config->getGeneralConfig('delivery_titles/compact_pickup_title') ?: __('Pickup'),
            'popUpMapTitle'             => $this->config->getGeneralConfig('delivery_titles/pop_up_map_title') ?: __('Pickup location'),
            'popUpMapOpen'              => $this->config->getGeneralConfig('delivery_titles/pop_up_map_open_title') ?: __('Open map'),
            'popUpMapConfirm'           => $this->config->getGeneralConfig('delivery_titles/pop_up_map_confirm_title') ?: __('Confirm'),

            'parcelLocker'      => __('Parcel locker'),
            'openingHours'      => __('Opening hours'),
            'showMoreHours'     => __('Show more opening hours'),
            'showMoreLocations' => __('Show more locations'),
            'loadMore'          => __('Load more'),
            'options'           => __('Options'),

            'ecoFriendly' => __('Most sustainable'),
            'discount'    => __('Discount'),
            'free'        => __('Free'),
            'from'        => __('From'),
            'closed'      => __('Closed'),

            'addressNotFound' => __('Address details are not entered'),
            'postalCode'      => __('Postal code'),
            'street'          => __('Street'),
            'city'            => __('City'),
            'cc'              => __('Country'),

            'deliveryMomentNotPossible'  => __('{deliveryType} (date/time selection not available)'),
            'noDeliveryOptionsAvailable' => __('No delivery options available.'),

            'error3212' => __('error3212'),
            'error3224' => __('error3224'),
            'error3501' => __('error3501'),
            'error3505' => __('error3505'),
            'error3506' => __('error3506'),
            'error3516' => __('error3516'),
            'error3517' => __('error3517'),
            'error3707' => __('error3707'),
            'error3728' => __('error3728'),
        ];
    }

    /**
     * @param string $carrierName
     * @param string $country
     *
     * @return string
     */
    public function checkPackageType(string $carrierName, string $country): string
    {
        $this->loadSessionQuoteIfUnset();

        $carrierPath = Config::getCarrierPath($carrierName);
        $products    = $this->quote->getAllItems();

        // The package-type-agnostic question: this method is what decides the package type, so
        // there is none to narrow by yet. The forced options filter it, so a package type that
        // cannot carry them is not in the answer. A permissive answer restricts nothing.
        $capabilities = $this->getCapabilities(
            $country,
            null,
            $this->cartRules->getForcedCheckoutOptions($products, $carrierPath, $this->storeId)
        );
        $allowed      = [];

        foreach (PackageTypeCandidates::ALL as $packageTypeName) {
            $allowed[$packageTypeName] = $capabilities->hasPackageType($carrierName, $packageTypeName);
        }

        $candidates = $this->packageTypeResolver->getCandidates($allowed, $carrierPath, $country, $this->storeId);

        return $this->packageTypeResolver->resolve($products, $carrierName, $country, $candidates, $this->storeId);
    }

    /** With no active carrier there is no carrier age check to ask, only the general and product rules. */
    private function isExcludeParcelLockersActive(?string $carrierPath): bool
    {
        $products = $this->quote->getAllItems();

        return $this->cartRules->excludesParcelLockers($products, $carrierPath, $this->storeId);
    }

    /** The longest of the configured drop-off delay and the delay a product in the cart sets. */
    private function getDropOffDelay(): int
    {
        $products     = $this->quote->getAllItems();
        $productDelay = (int) $this->cartRules->getDropOffDelay($products);
        $configDelay  = $this->dropOffSettings->dropOffDelay();

        return max($productDelay, $configDelay);
    }

    /**
     * In the checkout Magento sends a first (fake) request where the standard country is ALWAYS US (regardless
     * of other settings). We can detect this because only the country and postcode (with value NULL) are posted,
     * while during the checkout process (when the user is typing) the other fields (eg city) will be posted as well.
     *
     * @param array $forAddress
     * @return bool
     */
    private function isFakeRequest(array $forAddress): bool
    {
        return 'US' === ($forAddress['countryId'] ?? null) && ! array_key_exists('city', $forAddress);
    }
}
