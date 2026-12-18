<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\NewShipment;

use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptionsFactory;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\Capabilities\InsuranceRange;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Shipment\TypeValue;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\AccountSettings\ContractDefinitions;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DigitalStampWeight;
use MyParcelNL\Magento\Service\LogContext;
use MyParcelNL\Magento\Service\Weight;
use BadMethodCallException;
use JsonException;
use Throwable;

/**
 * The data of the admin New Shipment form of one order, resolved from the account's capabilities per
 * carrier and package type. One instance per order: it remembers the delivery type it read.
 *
 * getFormCarriers() is what performs those lookups, so the template must call it before asking
 * hasUnverifiedCapabilities(), which otherwise answers about a render that has not happened.
 */
class FormData
{
    private Order $order;

    private CapabilitiesLookup $capabilityLookup;

    private DigitalStampWeight $digitalStampWeight;

    private Weight $weightService;

    private DefaultOptions $defaultOptions;

    private ContractDefinitions $contractDefinitions;

    private bool $deliveryTypeRead = false;

    private ?int $deliveryType = null;

    public function __construct(
        Order               $order,
        CapabilitiesLookup  $capabilityLookup,
        DigitalStampWeight  $digitalStampWeight,
        Weight              $weightService,
        DefaultOptions      $defaultOptions,
        ContractDefinitions $contractDefinitions
    ) {
        $this->order               = $order;
        $this->capabilityLookup    = $capabilityLookup;
        $this->digitalStampWeight  = $digitalStampWeight;
        $this->weightService       = $weightService;
        $this->defaultOptions      = $defaultOptions;
        $this->contractDefinitions = $contractDefinitions;
    }

    /** Check whether the carrier's settings turn this option ('signature', 'only_recipient') on by default. */
    public function hasDefaultOption(string $option, string $carrier): bool
    {
        return $this->defaultOptions->hasOptionSet($option, $carrier);
    }

    /** Get the order weight in grams, or the digital stamp default weight for a weightless order. */
    public function getDigitalStampWeight(string $carrierName): int
    {
        // Not convertToGrams(): it gives DEFAULT_WEIGHT for a weightless order, never 0.
        $weight = $this->weightService->convertToGramsOrZero((float) $this->order->getWeight());

        if (0 === $weight) {
            $weight = $this->defaultOptions->getDigitalStampDefaultWeight($carrierName);
        }

        return $weight;
    }

    /**
     * Get the package type name to pre-select. Unresolved on purpose: an unrecognised value matches no
     * radio, so the form suggests no package type the customer never chose.
     */
    public function getPackageTypeName(): string
    {
        return $this->defaultOptions->getPackageTypeName() ?? PackageType::DEFAULT_NAME;
    }

    /** Get the carrier name to pre-select. */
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

    /**
     * Get the stored delivery type id: standard when none is stored, null when it is unknown, so that
     * callers withhold what depends on it.
     */
    private function getDeliveryType(): ?int
    {
        // Read once: the form asks per carrier, package type and option, and an unknown type logs.
        if ($this->deliveryTypeRead) {
            return $this->deliveryType;
        }

        $this->deliveryTypeRead = true;

        $stored = $this->readStoredDeliveryType();

        if ($stored->isAbsent()) {
            return $this->deliveryType = DeliveryType::DEFAULT;
        }

        $deliveryType = $this->deliveryType = $stored->id();

        if (null === $deliveryType) {
            Logger::warning(sprintf(
                'Unrecognised delivery type "%s" on order %s; shipment options that depend on the '
                . 'delivery type are withheld rather than guessed.',
                (string) $stored->name(),
                (string) $this->order->getIncrementId()
            ));
        }

        return $deliveryType;
    }

    /** Absent, unparseable or unknown-shape options count as absent; a known shape that fails to build logs a warning. */
    private function readStoredDeliveryType(): TypeValue
    {
        try {
            $stored = json_decode(
                (string) $this->order->getData(Config::FIELD_DELIVERY_OPTIONS),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            return DeliveryOptionsFactory::create((array) $stored)->deliveryTypeValue();
        } catch (JsonException|BadMethodCallException $exception) {
            return TypeValue::fromStored(null, DeliveryType::class);
        } catch (Throwable $exception) {
            Logger::warning(
                sprintf('Unreadable delivery options on order %s; the form shows standard delivery.', $this->order->getIncrementId()),
                LogContext::of($exception)
            );

            return TypeValue::fromStored(null, DeliveryType::class);
        }
    }

    /** @see CapabilitiesLookup::forRequest() for what a null package type asks, and what it must not be used for. */
    private function getCapabilities(?string $packageType = null): CapabilitySet
    {
        return $this->capabilityLookup->forRequest(
            (int) $this->order->getStoreId(),
            $this->getCountry(),
            $packageType
        );
    }

    /**
     * Get the carriers to offer: those the account has a contract for that the module can export. The
     * settings form lists every contracted carrier; a shipment on a carrier the module cannot export
     * would fail at label time.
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
     * Get the package type names the account offers for the carrier. Without capabilities, those of
     * PackageType::TITLES: hiding everything is worse, and pallet and envelope do not belong on this form.
     *
     * @return string[]
     */
    private function getPackageTypes(string $carrier): array
    {
        if ($this->getCapabilities()->isPermissive()) {
            return array_keys(PackageType::TITLES);
        }

        return $this->getCapabilities()->packageTypesFor($carrier);
    }

    /**
     * Get the options to render as checkboxes. Insurance is not one: the template renders its own amount field.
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

    /** Check whether the account has this option for the carrier and package type, and the delivery type allows it. */
    private function hasShipmentOption(string $carrier, string $packageType, string $shipmentOption): bool
    {
        $deliveryTypeId = $this->getDeliveryType();

        // An unknown stored type allows no option that only some delivery types take.
        if (null === $deliveryTypeId && isset(ShipmentOption::LIMIT_DELIVERY_TYPE[$shipmentOption])) {
            return false;
        }

        $deliveryType = DeliveryType::nameFromIdOrNull($deliveryTypeId);

        if (! ShipmentOption::allowedForDeliveryType($shipmentOption, $deliveryType)) {
            return false;
        }

        return $this->getCapabilities($packageType)->hasOption($carrier, $packageType, $shipmentOption);
    }

    /** Check whether an answer of this render was a fallback, not the account's own. Call getFormCarriers() first. */
    public function hasUnverifiedCapabilities(): bool
    {
        return $this->capabilityLookup->answeredPermissively();
    }

    /**
     * Get the whole form: the carriers, their package types, and per package type the options, the
     * insurance field and the digital stamp weights.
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
                    'human'     => PackageType::TITLES[$packageTypeName] ?? $packageTypeName,
                    'options'   => $this->getShipmentOptions($carrierName, $packageTypeName),
                    'insurance' => $this->hasInsurance($carrierName, $packageTypeName)
                        ? $this->getInsuranceField($carrierName, $packageTypeName)
                        : null,
                    'weights'   => PackageType::DIGITAL_STAMP === $packageTypeId
                        ? $this->getDigitalStampWeightOptions($carrierName)
                        : null,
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
     * Get the digital stamp weight ranges, with the range of the order weight selected. A weightless order
     * with no standard weight gets "No standard weight": the export then weighs the items, which gives
     * Weight::DEFAULT_WEIGHT plus the empty package weight.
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
     * Get the bounds and the start value of the insurance amount field, for this package type only.
     *
     * @return array{default: int, max: int|null, floor: int, note: string|null}
     */
    private function getInsuranceField(string $carrier, string $packageType): array
    {
        // No range gives an unbounded field: the export clamps the amount, and a failed lookup must not hide insurance.
        $range = InsuranceRange::fromOptionValue(
            $this->getCapabilities($packageType)
                 ->optionValue($carrier, $packageType, ShipmentOption::INSURANCE)
        );

        return [
            'default' => $this->defaultOptions->getDefaultInsurance($carrier),
            'max'     => $range ? $range->max() : null,
            // Zero is enterable unless the contract makes insurance compulsory.
            'floor'   => $range ? $range->lowestAccepted() : 0,
            'note'    => $range ? $range->note() : null,
        ];
    }
}
