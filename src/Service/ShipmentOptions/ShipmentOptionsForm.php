<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\ShipmentOptions;

use BadMethodCallException;
use InvalidArgumentException;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptionsFactory;
use MyParcelNL\Magento\Model\Shipment\TypeValue;
use MyParcelNL\Magento\Service\LogContext;
use Throwable;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\Capabilities\InsuranceRange;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesProvider;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Service\DigitalStampWeight;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Model\Source\DefaultOptionsFactory;
use MyParcelNL\Magento\Service\AccountSettings\ContractDefinitions;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Export\ShipmentApiProvider;
use MyParcelNL\Magento\Service\Weight;

/**
 * The shipment options form for one order, or for a bulk selection of one account's orders,
 * resolved from the account's capabilities per carrier and package type.
 *
 * getFormCarriers() is what performs those lookups, so a template must call it before asking
 * hasUnverifiedCapabilities(), which otherwise answers about a render that has not happened.
 * In bulk the order is only a stand-in for its store: no value of it is shown.
 */
class ShipmentOptionsForm
{
    private Order               $order;
    private DefaultOptions      $defaultOptions;
    private CapabilitiesLookup  $capabilityLookup;
    private ContractDefinitions $contractDefinitions;
    private Weight              $weightService;
    private StoredAccount       $storedAccount;

    private DigitalStampWeight $digitalStampWeight;
    private bool                $bulk = false;

    /** Read once, so delivery options that do not build log one warning per form. */
    private ?TypeValue          $storedDeliveryType = null;

    public function __construct(
        Order                  $order,
        CapabilitiesProvider $capabilities,
        ShipmentApiProvider    $apiProvider,
        ContractDefinitions    $contractDefinitions,
        DefaultOptionsFactory  $defaultOptionsFactory,
        Weight                 $weightService,
        StoredAccount          $storedAccount,
        DigitalStampWeight     $digitalStampWeight,
        bool                   $bulk = false
    ) {
        $this->order               = $order;
        // One lookup per form, not the shared one: hasUnverifiedCapabilities() reads its memo.
        $this->capabilityLookup    = new CapabilitiesLookup($capabilities, $apiProvider);
        $this->contractDefinitions = $contractDefinitions;
        $this->defaultOptions      = $defaultOptionsFactory->create(['quote' => $order]);
        $this->weightService       = $weightService;
        $this->storedAccount       = $storedAccount;
        $this->digitalStampWeight  = $digitalStampWeight;
        $this->bulk                = $bulk;
    }

    public function isBulk(): bool
    {
        return $this->bulk;
    }

    /**
     * @param string $option 'signature', 'only_recipient'
     */
    public function hasDefaultOption(string $option, string $carrier): bool
    {
        return $this->defaultOptions->hasOptionSet($option, $carrier);
    }

    /**
     * Checked and not changeable: the contract makes the option compulsory, and the API refuses the
     * shipment without it. Anything else the merchant may switch off, an 18+ age check included.
     */
    public function isLocked(string $option, string $carrier, string $packageType): bool
    {
        $value = $this->getCapabilities($packageType)->optionValue($carrier, $packageType, $option);

        return null !== $value && method_exists($value, 'getIsRequired') && true === $value->getIsRequired();
    }

    /** @throws \Exception */
    private function getDefaultInsurance(string $carrier): int
    {
        return $this->defaultOptions->getDefaultInsurance($carrier);
    }

    public function getLabelAmount(): int
    {
        return $this->defaultOptions->getLabelAmount();
    }

    /** The saved weight, else the order's, else the carrier's configured default. */
    private function getDigitalStampWeight(string $carrierName): int
    {
        $saved = $this->defaultOptions->getSavedDigitalStampWeight();

        if (null !== $saved) {
            return $saved;
        }

        // Not convertToGrams(): it gives DEFAULT_WEIGHT for a weightless order, never 0.
        $weight = $this->weightService->convertToGramsOrZero((float) $this->order->getWeight());

        if (0 === $weight) {
            $weight = $this->defaultOptions->getDigitalStampDefaultWeight($carrierName);
        }

        return $weight;
    }

    /**
     * Unresolved on purpose: an unrecognised value matches no radio, so nothing is pre-selected
     * rather than the form suggesting a package type the customer never chose.
     */
    public function getPackageTypeName(): string
    {
        return $this->defaultOptions->getPackageTypeName() ?? PackageType::DEFAULT_NAME;
    }

    public function getCarrier(): string
    {
        return $this->defaultOptions->getCarrierName();
    }

    private function getCountry(): string
    {
        if (($address = $this->order->getShippingAddress())) {
            return $address->getCountryId();
        }

        return '';
    }

    /** Why the last export of this order failed, or null. */
    public function getExportError(): ?string
    {
        $error = $this->order->getData(Config::FIELD_EXPORT_ERROR);

        return null === $error || '' === $error ? null : (string) $error;
    }

    /** Absent, unparseable or unknown-shape options count as absent; a known shape that fails to build logs a warning. */
    private function readStoredDeliveryType(): TypeValue
    {
        return $this->storedDeliveryType ??= $this->decodeStoredDeliveryType();
    }

    private function decodeStoredDeliveryType(): TypeValue
    {
        try {
            return DeliveryOptionsFactory::create($this->stored())->deliveryTypeValue();
        } catch (BadMethodCallException $exception) {
            return TypeValue::fromStored(null, DeliveryType::class);
        } catch (Throwable $exception) {
            Logger::warning(
                sprintf('Unreadable delivery options on order %s; the form shows standard delivery.', $this->order->getIncrementId()),
                LogContext::of($exception)
            );

            return TypeValue::fromStored(null, DeliveryType::class);
        }
    }

    /** The stored delivery date as Y-m-d, unmoved, or null when the order has none. */
    public function getDeliveryDate(): ?string
    {
        $date      = (string) ($this->stored()['date'] ?? '');
        $timestamp = '' === $date ? false : strtotime($date);

        return false === $timestamp ? null : date('Y-m-d', $timestamp);
    }

    /** @return array<string,int> the length, width and height in cm saved on the order, only the ones set */
    public function getDimensions(): array
    {
        return DeliveryOptions::fromOrderFallback(['physicalProperties' => $this->stored()['physicalProperties'] ?? null])
            ->getDimensions();
    }

    private function stored(): array
    {
        $stored = json_decode((string) $this->order->getData(Config::FIELD_DELIVERY_OPTIONS), true);

        return is_array($stored) ? $stored : [];
    }

    /**
     * @see CapabilitiesLookup::forRequest() for what a null package type asks, and what it must not be used for.
     *
     * In bulk the orders' countries differ, so the account's contract answers instead, and the save
     * checks each order against its own country.
     */
    private function getCapabilities(?string $packageType = null): CapabilitySet
    {
        if ($this->bulk) {
            return $this->contractDefinitions->forScope(ScopeInterface::SCOPE_STORES, (int) $this->order->getStoreId());
        }

        return $this->capabilityLookup->forRequest(
            (int) $this->order->getStoreId(),
            $this->getCountry(),
            $packageType
        );
    }

    /**
     * Carriers to offer: those the account has a contract for that the module can export, so the
     * same rule as the settings form. A shipment on any other carrier would fail at label time.
     *
     * The live lookup answers permissive on any API failure. Then the stored contract of the order's
     * store answers instead, so a blip does not block label creation. With neither there is no
     * carrier, and the form says so.
     *
     * @return string[]
     */
    private function getCarriers(): array
    {
        $capabilities = $this->getCapabilities();
        $carriers     = $capabilities->isPermissive()
            ? $this->contractDefinitions->forScope(ScopeInterface::SCOPE_STORES, (int) $this->order->getStoreId())->carriers()
            : $capabilities->carriers();

        return array_values(array_filter($carriers, [Carrier::class, 'isExportable']));
    }

    /**
     * @return string[] module package type names
     */
    private function getPackageTypes(string $carrier): array
    {
        if ($this->getCapabilities()->isPermissive()) {
            // What this form offered before capabilities existed. Degrading to the old behaviour
            // beats both hiding everything and offering pallets that never appeared here.
            return array_keys(PackageType::TITLES);
        }

        return $this->getCapabilities()->packageTypesFor($carrier);
    }

    /**
     * Options to render as checkboxes. Insurance is excluded: the template renders it as an amount
     * selector of its own.
     *
     * @return string[]
     */
    private function getShipmentOptions(string $carrier, string $packageType): array
    {
        $capabilities = $this->getCapabilities($packageType);

        $options = $capabilities->isPermissive()
            ? ShipmentOption::having('toggle')
            : $capabilities->optionsFor($carrier, $packageType);

        return array_values(array_filter(
            $options,
            function (string $option) use ($carrier, $packageType): bool {
                return ShipmentOption::INSURANCE !== $option
                       && $this->hasShipmentOption($carrier, $packageType, $option);
            }
        ));
    }

    private function hasShipmentOption(string $carrier, string $packageType, string $shipmentOption): bool
    {
        return $this->getCapabilities($packageType)->hasOption($carrier, $packageType, $shipmentOption);
    }

    /**
     * Labels of the options on for this order that the carrier does not offer for the shipment. The
     * export leaves them off (ShipmentOptionsResolver::dropNotOffered()), so the form says so.
     *
     * @return string[]
     */
    public function getDroppedOptions(string $carrier, string $packageType): array
    {
        $capabilities = $this->getCapabilities($packageType);

        if ($capabilities->isPermissive()) {
            return [];
        }

        $offered = $capabilities->optionsFor($carrier, $packageType);
        $dropped = [];

        foreach (ShipmentOption::having('toggle') as $option) {
            if (! in_array($option, $offered, true) && $this->hasDefaultOption($option, $carrier)) {
                $dropped[] = $this->labelFor($option);
            }
        }

        if (! in_array(ShipmentOption::INSURANCE, $offered, true) && 0 < $this->getDefaultInsurance($carrier)) {
            $dropped[] = $this->labelFor(ShipmentOption::INSURANCE);
        }

        return $dropped;
    }

    /**
     * The options of a block that are on: the stored or default ones, and the ones the contract
     * makes compulsory. The modal sends these to capabilities as a filter.
     *
     * @return string[]
     */
    public function getTickedOptions(string $carrier, string $packageType): array
    {
        return array_values(array_filter(
            $this->getShipmentOptions($carrier, $packageType),
            fn(string $option): bool => $this->hasDefaultOption($option, $carrier)
                                        || $this->isLocked($option, $carrier, $packageType)
        ));
    }

    /**
     * Per option of the block: on, changeable, and greyed out when the carrier offers it for the
     * package type but not with this delivery type and these ticked options. When hasEmptyAnswer(),
     * the answer without options decides instead.
     *
     * @param string[] $ticked
     *
     * @return array<string,array{checked:bool,disabled:bool,greyed:bool}>
     */
    public function getOptionStates(string $carrier, string $packageType, string $deliveryType, array $ticked): array
    {
        $answer = $this->getTickedCapabilities($carrier, $packageType, $deliveryType, $ticked);
        $states = [];

        foreach ($this->getShipmentOptions($carrier, $packageType) as $option) {
            $offered = $answer->hasOption($carrier, $packageType, $option);

            $states[$option] = [
                'checked'  => $offered && in_array($option, $ticked, true),
                'disabled' => ! $offered || $this->isLocked($option, $carrier, $packageType),
                'greyed'   => ! $offered,
            ];
        }

        return $states;
    }

    /**
     * The states before the modal's first refresh: on when default or locked, nothing greyed. It
     * asks no capabilities per delivery type, so opening the form costs no extra request per block.
     *
     * @return array<string,array{checked:bool,disabled:bool,greyed:bool}>
     */
    public function getInitialOptionStates(string $carrier, string $packageType): array
    {
        $ticked = $this->getTickedOptions($carrier, $packageType);
        $states = [];

        foreach ($this->getShipmentOptions($carrier, $packageType) as $option) {
            $states[$option] = [
                'checked'  => in_array($option, $ticked, true),
                'disabled' => $this->isLocked($option, $carrier, $packageType),
                'greyed'   => false,
            ];
        }

        return $states;
    }

    /**
     * Whether capabilities have no result for the carrier with these ticked options. The lookup is
     * memoised, so getOptionStates() asking the same question again costs no request.
     *
     * @param string[] $ticked
     */
    public function hasEmptyAnswer(string $carrier, string $packageType, ?string $deliveryType, array $ticked): bool
    {
        $answer = $this->getSelectionCapabilities($packageType, $deliveryType, $ticked);

        return ! $answer->isPermissive() && ! in_array($carrier, $answer->carriers(), true);
    }

    /**
     * The delivery types capabilities allow with the ticked options; when hasEmptyAnswer(), the answer
     * without options decides, as on save. Every type the modal offers while capabilities are unknown.
     *
     * @param string[] $ticked
     *
     * @return string[] module delivery type names
     */
    public function getAllowedDeliveryTypes(string $carrier, string $packageType, array $ticked): array
    {
        $answer = $this->getTickedCapabilities($carrier, $packageType, null, $ticked);

        if ($answer->isPermissive()) {
            return array_merge(DeliveryList::CHOOSABLE, [DeliveryType::PICKUP_NAME]);
        }

        return $answer->deliveryTypesFor($carrier, $packageType);
    }

    /** @return array<string,string[]> per option of the block, the options capabilities say it requires */
    public function getRequiresMap(string $carrier, string $packageType): array
    {
        $requires = [];

        foreach ($this->getShipmentOptions($carrier, $packageType) as $option) {
            $required = $this->getCapabilities($packageType)->requiresFor($carrier, $packageType, $option);

            if ([] !== $required) {
                $requires[$option] = $required;
            }
        }

        return $requires;
    }

    /** The stored delivery as a DeliveryList value; "Standard, no date" when none is stored. */
    public function getStoredDeliveryValue(): string
    {
        return DeliveryList::toValue($this->readStoredDeliveryType()->name(), $this->getDeliveryDate())
               ?? DeliveryList::STANDARD_VALUE;
    }

    /** The stored delivery options; a pickup without a readable location counts as a home delivery. */
    public function getStoredDelivery(): DeliveryOptions
    {
        try {
            return DeliveryOptionsFactory::create($this->stored());
        } catch (InvalidArgumentException $exception) {
            return DeliveryOptions::fromOrderFallback(DeliveryOptions::asHomeDelivery($this->stored()));
        } catch (BadMethodCallException $exception) {
            return DeliveryOptions::fromOrderFallback($this->stored());
        }
    }

    public function getStoredPickupLocationCode(): ?string
    {
        $location = $this->getStoredDelivery()->getPickupLocation();

        return null === $location || '' === $location->getLocationCode() ? null : $location->getLocationCode();
    }

    /** The stored delivery in one line, for the New Shipment summary. */
    public function getDeliverySummary(): string
    {
        $type = $this->readStoredDeliveryType()->name() ?? DeliveryType::STANDARD_NAME;

        if (DeliveryType::PICKUP_NAME === $type) {
            $location = $this->getStoredDelivery()->getPickupLocation();

            return (string) __(DeliveryType::getTitle($type)) . ' · ' . (null === $location ? '' : $location->getLocationName());
        }

        $date = $this->getDeliveryDate();

        return (string) __(DeliveryType::getTitle($type)) . (null === $date ? '' : ' · ' . date('d-m-Y', (int) strtotime($date)));
    }

    /**
     * What capabilities allow for this selection, see CapabilitiesLookup::forTickedOptions(). In bulk
     * the orders differ, so the contract answers.
     *
     * @param string[] $ticked
     */
    private function getTickedCapabilities(string $carrier, string $packageType, ?string $deliveryType, array $ticked): CapabilitySet
    {
        if ($this->bulk) {
            return $this->getCapabilities($packageType);
        }

        return $this->capabilityLookup->forTickedOptions(
            (int) $this->order->getStoreId(),
            $this->getCountry(),
            $packageType,
            $carrier,
            $deliveryType,
            $ticked
        );
    }

    /**
     * What capabilities allow for this selection. In bulk the orders differ, so the contract answers.
     *
     * @param string[] $ticked
     */
    private function getSelectionCapabilities(string $packageType, ?string $deliveryType, array $ticked): CapabilitySet
    {
        if ($this->bulk) {
            return $this->getCapabilities($packageType);
        }

        return $this->capabilityLookup->forRequest(
            (int) $this->order->getStoreId(),
            $this->getCountry(),
            $packageType,
            null,
            $deliveryType,
            $ticked
        );
    }

    /**
     * Whether any answer this render used was a fallback rather than the account's own.
     *
     * Only meaningful once the form data has been resolved, which is why the template asks for
     * getFormCarriers() first.
     */
    public function hasUnverifiedCapabilities(): bool
    {
        return $this->capabilityLookup->answeredPermissively();
    }

    /**
     * Find the highest label maximum of the package types, or the limit for separate shipments in bulk.
     * One order's stored amount stays in the list, also above every maximum, so a save of other fields keeps it.
     *
     * @param array<int,array{packageTypes:array}> $formCarriers
     */
    public function findHighestLabelAmount(array $formCarriers): int
    {
        if ($this->bulk) {
            return LabelAmount::MAX_SEPARATE_LABELS;
        }

        $maxima = [LabelAmount::MAX_SEPARATE_LABELS, $this->getLabelAmount()];

        foreach ($formCarriers as $carrier) {
            foreach ($carrier['packageTypes'] as $packageType) {
                $maxima[] = (int) $packageType['labelAmountMax'];
            }
        }

        return max($maxima);
    }

    /**
     * The whole form, resolved: carriers, their package types, and per package type the options,
     * insurance and digital-stamp weights.
     *
     * @return array<int,array{name:string,human:string,packageTypes:array}>
     */
    public function getFormCarriers(): array
    {
        $carriers = [];

        foreach ($this->getCarriers() as $carrierName) {
            $packageTypes = [];

            foreach ($this->getPackageTypes($carrierName) as $packageTypeName) {
                $packageTypeId = PackageType::toIdOrNull($packageTypeName);

                if (null === $packageTypeId) {
                    // Nothing to submit: the radio's value would resolve to no id on the way out.
                    continue;
                }

                $packageTypes[] = [
                    'name'      => $packageTypeName,
                    'id'        => $packageTypeId,
                    'human'     => self::packageTypeHuman($packageTypeName),
                    'options'   => $this->getShipmentOptions($carrierName, $packageTypeName),
                    'insurance' => $this->hasInsurance($carrierName, $packageTypeName)
                        ? $this->insuranceField($carrierName, $packageTypeName)
                        : null,
                    'weights'   => PackageType::DIGITAL_STAMP === $packageTypeId
                        ? $this->getDigitalStampWeightOptions($carrierName)
                        : null,
                    'labelAmountMax' => LabelAmount::maxFor($this->getCapabilities($packageTypeName), $carrierName, $packageTypeName),
                ];
            }

            $carriers[] = [
                'name'         => $carrierName,
                'human'        => Carrier::humanFor($carrierName),
                'packageTypes' => $packageTypes,
            ];
        }

        return $carriers;
    }

    /**
     * Digital stamp weight ranges, with the one the order falls in pre-selected.
     *
     * The ranges are DigitalStampWeight's, shared with the admin default-weight setting.
     *
     * @return array<int,array{value:int,label:\Magento\Framework\Phrase,selected:bool}>
     */
    private function getDigitalStampWeightOptions(string $carrierName): array
    {
        $selected = $this->digitalStampWeight->valueFor($this->getDigitalStampWeight($carrierName));

        return array_map(
            static function (array $option) use ($selected): array {
                return [
                    'value'    => $option['value'],
                    'label'    => $option['label'],
                    'selected' => $option['value'] === $selected,
                ];
            },
            $this->digitalStampWeight->options()
        );
    }

    private function hasInsurance(string $carrier, string $packageType): bool
    {
        return $this->getCapabilities($packageType)
                    ->hasOption($carrier, $packageType, ShipmentOption::INSURANCE);
    }

    /**
     * Get the bounds and the start value of the amount field, asked per package type. Null bounds
     * give a field without bounds: the export clamps the amount anyway.
     *
     * @return array{default: int, max: int|null, floor: int, note: string|null}
     */
    private function insuranceField(string $carrier, string $packageType): array
    {
        $range = InsuranceRange::fromOptionValue(
            $this->getCapabilities($packageType)
                 ->optionValue($carrier, $packageType, ShipmentOption::INSURANCE)
        );

        return [
            'default' => $this->getDefaultInsurance($carrier),
            'max'     => $range ? $range->max() : null,
            // The floor and the note come from InsuranceRange, so the form and the settings screen agree.
            'floor'   => $range ? $range->lowestAccepted() : 0,
            'note'    => $range ? $range->note() : null,
        ];
    }

    /**
     * Bulk: every package type the account's carriers offer. Which one an order may take is
     * checked per order on save.
     *
     * @param array $formCarriers what getFormCarriers() returned
     *
     * @return array<string,string> name => label
     */
    public function getBulkPackageTypes(array $formCarriers): array
    {
        $types = [];

        foreach ($formCarriers as $carrier) {
            foreach ($carrier['packageTypes'] as $packageType) {
                $types[$packageType['name']] = (string) __($packageType['human']);
            }
        }

        return $types;
    }

    /**
     * Bulk: every option the account offers on any carrier and package type, insurance excluded.
     *
     * @param array $formCarriers what getFormCarriers() returned
     *
     * @return array<string,string> name => label
     */
    public function getBulkOptions(array $formCarriers): array
    {
        $options = [];

        foreach ($formCarriers as $carrier) {
            foreach ($carrier['packageTypes'] as $packageType) {
                foreach ($packageType['options'] as $option) {
                    $options[$option] = $this->labelFor($option);
                }
            }
        }

        return $options;
    }

    /**
     * What the export would send now, as label => value lines for a summary.
     *
     * @return array<string,string>
     */
    public function summary(): array
    {
        $carrier     = $this->getCarrier();
        $packageType = $this->getPackageTypeName();
        $enabled     = [];

        foreach ($this->getShipmentOptions($carrier, $packageType) as $option) {
            if ($this->hasDefaultOption($option, $carrier)) {
                $enabled[] = $this->labelFor($option);
            }
        }

        $summary = [
            (string) __('Carrier')      => Carrier::humanFor($carrier),
            (string) __('Package type') => (string) __(self::packageTypeHuman($packageType)),
            (string) __('Options')      => [] === $enabled ? (string) __('None') : implode(', ', $enabled),
        ];

        if ($this->hasInsurance($carrier, $packageType)) {
            $insurance = $this->getDefaultInsurance($carrier);
            $summary[(string) __('Insured up to:')] = 0 === $insurance ? (string) __('None') : '€ ' . $insurance;
        }

        $summary[(string) __('Label amount:')] = (string) $this->getLabelAmount();

        $summary[(string) __('Delivery')] = $this->getDeliverySummary();

        if ([] !== $this->getDimensions()) {
            $summary[(string) __('Dimensions (cm)')] = implode(' x ', $this->getDimensions());
        }

        return $summary;
    }

    /** The option's translated label. */
    public function labelFor(string $option): string
    {
        return (string) __(ShipmentOption::labelFor($option));
    }

    public function hasOrderV1(): bool
    {
        return $this->storedAccount->hasOrderV1ForStore((int) $this->order->getStoreId());
    }

    /** The untranslated label of a package type name; the name itself when it has none. */
    private static function packageTypeHuman(string $name): string
    {
        return PackageType::TITLES[$name] ?? $name;
    }
}
