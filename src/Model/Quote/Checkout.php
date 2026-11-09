<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Quote;

use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Magento\Model\Settings\Proposition;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\Capabilities\WeightRange;
use MyParcelNL\Magento\Model\Shipment\Carrier as ShipmentCarrier;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\PackageTypeCandidates;
use MyParcelNL\Magento\Model\Source\PriceDeliveryOptionsView;
use MyParcelNL\Magento\Service\AccountSettings\ContractDefinitions;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Service\CartShippingRules;
use MyParcelNL\Magento\Service\CheckoutCarrierSettings;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DropOffSettings;
use MyParcelNL\Magento\Service\NeedsQuoteProps;
use MyParcelNL\Magento\Service\PackageTypeResolver;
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

    private Config                  $config;
    private CheckoutCarrierSettings $carrierSettings;
    private PackageTypeResolver     $packageTypeResolver;
    private CartShippingRules       $cartRules;
    private Quote                   $quote;
    private StoreManagerInterface   $storeManager;
    private CapabilitiesLookup      $capabilityLookup;
    private ContractDefinitions     $contractDefinitions;
    private StoredAccount           $storedAccount;
    private DropOffSettings         $dropOffSettings;
    private Session                 $checkoutSession;

    /** The quote's store, for the reads of the cart rules, the package type resolver and capabilities. */
    private int $storeId;

    /** @var string[]|null the carriers with delivery or pickup on; getDeliveryOptions() asks more than once */
    private ?array $activeCarriers = null;

    public function __construct(
        Config                  $config,
        CheckoutCarrierSettings $carrierSettings,
        PackageTypeResolver     $packageTypeResolver,
        CartShippingRules       $cartRules,
        StoreManagerInterface   $storeManager,
        CapabilitiesLookup      $capabilityLookup,
        ContractDefinitions     $contractDefinitions,
        StoredAccount           $storedAccount,
        DropOffSettings         $dropOffSettings,
        Session                 $checkoutSession
    )
    {
        $this->config              = $config;
        $this->carrierSettings     = $carrierSettings;
        $this->packageTypeResolver = $packageTypeResolver;
        $this->cartRules           = $cartRules;
        $this->storeManager        = $storeManager;
        $this->capabilityLookup    = $capabilityLookup;
        $this->contractDefinitions = $contractDefinitions;
        $this->storedAccount       = $storedAccount;
        $this->dropOffSettings     = $dropOffSettings;
        $this->checkoutSession     = $checkoutSession;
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

        $packageType = $this->getPackageType($country);

        foreach ($this->getActiveCarriers() as $carrierName) {
            if ($this->carrierSettings->isCarrierOffered($this->quote, $this->storeId, $carrierName, $packageType, $country)) {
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

        $packageType     = $this->getPackageType($country);
        $carrierSettings = $this->carrierSettings->getCarrierSettings($this->quote, $this->storeId, $packageType, $country, $this->getActiveCarriers());

        $data = [
            'carrierCode'     => Carrier::CODE,
            'useFreeShipping' => '1' === $this->config->getGeneralConfig('matrix/use_free_shipping'),
            'config'          => array_merge(
                $this->getGeneralData(),
                ['carrierSettings' => $carrierSettings],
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
        $carrierName    = $activeCarriers[0] ?? null;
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
            'excludeParcelLockers'              => $this->isExcludeParcelLockersActive($carrierName),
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
     * @see CapabilitiesLookup::forRequest() for what a null package type asks, and what it must not be used for.
     *
     * @param string[] $forced the forced keepAtCheckout options, sent as a filter
     */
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
            $this->useQuote($this->checkoutSession->getQuote());
        }
    }

    private function getCapabilities(string $country, ?string $packageType = null, array $forced = []): CapabilitySet
    {
        return $this->capabilityLookup->forRequest($this->storeId, $country, $packageType, null, null, $forced);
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

        $products = $this->quote->getAllItems();

        // The package-type-agnostic question: this method is what decides the package type, so
        // there is none to narrow by yet. The forced options filter it, so a package type that
        // cannot carry them is not in the answer. A permissive answer restricts nothing.
        $capabilities = $this->getCapabilities(
            $country,
            null,
            $this->cartRules->getForcedCheckoutOptions($products, $carrierName, $this->storeId)
        );
        $allowed      = [];
        $weightRanges = [];

        foreach (PackageTypeCandidates::ALL as $packageTypeName) {
            $allowed[$packageTypeName] = $capabilities->hasPackageType($carrierName, $packageTypeName);

            // The weight range needs the answer per package type. Permissive means unreachable: do not ask again.
            $weightRanges[$packageTypeName] = $allowed[$packageTypeName] && ! $capabilities->isPermissive()
                ? $this->getCapabilities($country, $packageTypeName)->getWeightRangeFor($carrierName, $packageTypeName)
                : WeightRange::unbounded();
        }

        $candidates = $this->packageTypeResolver->getCandidates($allowed, $carrierName, $country, $this->storeId);

        return $this->packageTypeResolver->resolve($products, $carrierName, $country, $candidates, $weightRanges, $this->storeId);
    }

    /** With no active carrier there is no carrier age check to ask, only the general and product rules. */
    private function isExcludeParcelLockersActive(?string $carrierName): bool
    {
        $products = $this->quote->getAllItems();

        return $this->cartRules->excludesParcelLockers($products, $carrierName, $this->storeId);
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
