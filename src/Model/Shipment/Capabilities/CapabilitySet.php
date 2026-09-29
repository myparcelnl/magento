<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Shipment\Capabilities;

use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\ModelInterface;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefCapabilitiesContractDefinitionsResponseContractDefinitionsV2;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefCapabilitiesResponseCapabilityV2;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefCapabilitiesSharedCarrierV2;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefShipmentPackageTypeV2;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefTypesDeliveryTypeV2;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefTypesValueWithUnit;
use MyParcelNL\Sdk\Client\Generated\CoreApi\ObjectSerializer;
use Throwable;

/**
 * A parsed capabilities response: what one MyParcel account may do for one request.
 *
 * Reads the SDK's generated models, so the SDK decides which options exist. Never serialize a
 * result: a model with an enum value the SDK does not know throws on json_encode(). permissive()
 * is the fail-open state, not an empty response: never use it to mean that an account has nothing.
 */
class CapabilitySet
{
    /** @var RefCapabilitiesResponseCapabilityV2[]|RefCapabilitiesContractDefinitionsResponseContractDefinitionsV2[] */
    private array $results;

    private bool $permissive;

    private function __construct(array $results, bool $permissive)
    {
        $this->results    = $results;
        $this->permissive = $permissive;
    }

    /** Make the set from the raw `results` of a capabilities response. A bad entry is logged and skipped. */
    public static function fromApiResults(array $results): self
    {
        return self::deserialize($results, RefCapabilitiesResponseCapabilityV2::class);
    }

    /**
     * Make the set from the raw `items` of a contract-definitions response.
     *
     * Contract definitions carry no country and no requires or excludes, so do not read this set as
     * a shipment answer.
     */
    public static function fromContractDefinitionItems(array $items): self
    {
        return self::deserialize($items, RefCapabilitiesContractDefinitionsResponseContractDefinitionsV2::class);
    }

    /** Make the set that allows everything, for when no answer is available. */
    public static function permissive(): self
    {
        return new self([], true);
    }

    /** Check whether this set allows everything because no answer was available. */
    public function isPermissive(): bool
    {
        return $this->permissive;
    }

    /**
     * Get the carriers this module has settings for that the account offers; all of them when permissive.
     *
     * @return string[]
     */
    public function configuredCarriers(): array
    {
        $configured = array_keys(Config::CARRIERS_XML_PATH_MAP);

        if ($this->permissive) {
            return $configured;
        }

        return array_values(array_intersect($configured, $this->carriers()));
    }

    /**
     * Get the module names of every carrier the account has a contract for, also one without settings;
     * configuredCarriers() keeps only the carriers the module has settings for. Empty when permissive.
     *
     * @return string[]
     */
    public function carriers(): array
    {
        $carriers = [];

        foreach ($this->results as $result) {
            $carrier = self::carrierOf($result);

            if (null !== $carrier && ! in_array($carrier, $carriers, true)) {
                $carriers[] = $carrier;
            }
        }

        return $carriers;
    }

    /**
     * Get the module package type names the account offers for this carrier.
     *
     * @return string[]
     */
    public function packageTypesFor(string $carrier): array
    {
        return $this->union($carrier, null, static function (ModelInterface $result): array {
            return self::packageTypesOf($result);
        });
    }

    /**
     * Get the module delivery type names the account offers for this carrier and package type.
     *
     * @return string[]
     */
    public function deliveryTypesFor(string $carrier, ?string $packageType = null): array
    {
        return $this->union($carrier, $packageType, static function (ModelInterface $result): array {
            return self::translate($result->getDeliveryTypes(), [DeliveryType::class, 'fromV2Name']);
        });
    }

    /**
     * Get every option offered that the SDK and the module know, in the order of ShipmentOption::DEFINITIONS.
     *
     * @return string[] module option names
     */
    public function optionsFor(string $carrier, ?string $packageType = null): array
    {
        return ShipmentOption::ordered($this->union($carrier, $packageType, static function (ModelInterface $result): array {
            $options = $result->getOptions();
            $names   = [];

            foreach (null === $options ? [] : $options::getters() as $property => $getter) {
                $v2Name = $options::attributeMap()[$property];

                if (null !== $options->$getter() && ShipmentOption::knowsV2Name($v2Name)) {
                    $names[] = ShipmentOption::fromV2Name($v2Name);
                }
            }

            return $names;
        }));
    }

    /**
     * optionsFor(), plus the options the module only derives a name for. The export reads this, so a
     * newly offered option reaches the shipment without a module change.
     *
     * @return string[] module option names
     */
    public function allOptionsFor(string $carrier, ?string $packageType = null): array
    {
        return $this->union($carrier, $packageType, static function (ModelInterface $result): array {
            $options = $result->getOptions();
            $names   = [];

            foreach (null === $options ? [] : $options::getters() as $property => $getter) {
                if (null !== $options->$getter()) {
                    $names[] = ShipmentOption::fromV2Name($options::attributeMap()[$property]);
                }
            }

            return $names;
        });
    }

    /**
     * Single level: the caller must not follow a companion's own requires, see
     * docs/design/capability-option-dependencies.md.
     * Empty when permissive: an account we could not read forces no companion on.
     *
     * @return string[] module option names
     */
    public function requiresFor(string $carrier, ?string $packageType, string $option): array
    {
        return $this->dependencies($carrier, $packageType, $option, 'getRequires');
    }

    /**
     * Empty when permissive, for the same reason requiresFor() is.
     *
     * @return string[] module option names
     */
    public function excludesFor(string $carrier, ?string $packageType, string $option): array
    {
        return $this->dependencies($carrier, $packageType, $option, 'getExcludes');
    }

    /** Check whether the account offers this package type. Permissive answers yes, as hasOption() does. */
    public function hasPackageType(string $carrier, string $packageType): bool
    {
        return $this->permissive || in_array($packageType, $this->packageTypesFor($carrier), true);
    }

    /** Check whether the account offers this delivery type. Permissive answers yes, as hasOption() does. */
    public function hasDeliveryType(string $carrier, ?string $packageType, string $deliveryType): bool
    {
        return $this->permissive
               || in_array($deliveryType, $this->deliveryTypesFor($carrier, $packageType), true);
    }

    /** Check whether the account offers this option. Permissive answers yes: offer it and let the API decide. */
    public function hasOption(string $carrier, ?string $packageType, string $option): bool
    {
        return $this->permissive || null !== $this->optionValue($carrier, $packageType, $option);
    }

    /**
     * Check whether the account offers all these options on one package type. Not optionsFor(): it has
     * no permissive guard, so an unreachable service would read as "supports nothing".
     *
     * @param string[] $options
     */
    public function hasEveryOption(string $carrier, ?string $packageType, array $options): bool
    {
        foreach ($options as $option) {
            if (! $this->hasOption($carrier, $packageType, $option)) {
                return false;
            }
        }

        return true;
    }

    /** Get the option's generated model from the first matching result that carries it. */
    public function optionValue(string $carrier, ?string $packageType, string $option): ?ModelInterface
    {
        foreach ($this->matching($carrier, $packageType) as $result) {
            $value = self::optionOf($result, $option);

            if (null !== $value) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Get the highest collo count for this carrier and package type, or null when unknown (also when
     * permissive). A caller that must choose picks the safe branch.
     */
    public function colloMaxFor(string $carrier, ?string $packageType = null): ?int
    {
        $max = null;

        foreach ($this->matching($carrier, $packageType) as $result) {
            $collo = $result->getCollo();
            $max   = self::pickHigher($max, null === $collo ? null : $collo->getMax());
        }

        return $max;
    }

    /**
     * Get the weight range for this carrier and package type: the lowest minimum and the highest
     * maximum the results report. A bound no result reports is null (all of them when permissive):
     * then the module sets no limit. Read it from an answer asked per package type; an answer
     * without one merges the package types.
     */
    public function getWeightRangeFor(string $carrier, string $packageType): WeightRange
    {
        $min = null;
        $max = null;

        foreach ($this->matching($carrier, $packageType) as $result) {
            // Contract definitions carry no physical properties.
            $properties = $result instanceof RefCapabilitiesResponseCapabilityV2 ? $result->getPhysicalProperties() : null;
            $weight     = null === $properties ? null : $properties->getWeight();

            if (null === $weight) {
                continue;
            }

            $min = self::pickLower($min, self::convertValueToGrams($weight->getMin()));
            $max = self::pickHigher($max, self::convertValueToGrams($weight->getMax()));
        }

        return new WeightRange($min, $max);
    }

    /** Pick the higher of two bounds; a null bound was not reported and loses. */
    private static function pickHigher(?int $bound, ?int $other): ?int
    {
        return null === $bound || null === $other ? $bound ?? $other : max($bound, $other);
    }

    /** Pick the lower of two bounds; a null bound was not reported and loses. */
    private static function pickLower(?int $bound, ?int $other): ?int
    {
        return null === $bound || null === $other ? $bound ?? $other : min($bound, $other);
    }

    /**
     * Convert with the value's own unit: one answer can give the minimum in g and the maximum in kg.
     * Null is no bound.
     */
    private static function convertValueToGrams(?RefTypesValueWithUnit $value): ?int
    {
        if (null === $value) {
            return null;
        }

        /** @var float|null $amount the SDK says float, but an answer without a value leaves it null */
        $amount = $value->getValue();

        if (null === $amount) {
            return null;
        }

        switch ($value->getUnit()) {
            case RefTypesValueWithUnit::UNIT_KG:
                return (int) round($amount * 1000);
            case RefTypesValueWithUnit::UNIT_G:
                return (int) round($amount);
            default:
                return null;
        }
    }

    /**
     * Get every v2 value the SDK does not know, deduplicated by kind: a sign that the SDK needs an update.
     *
     * @return array<string,string[]>
     */
    public function unknownValues(): array
    {
        $unknown = ['carrier' => [], 'packageType' => [], 'deliveryType' => []];

        foreach ($this->results as $result) {
            $unknown['carrier'][]      = self::notIn([$result->getCarrier()], RefCapabilitiesSharedCarrierV2::getAllowableEnumValues());
            $unknown['packageType'][]  = self::notIn($result->getPackageTypes(), RefShipmentPackageTypeV2::getAllowableEnumValues());
            $unknown['deliveryType'][] = self::notIn($result->getDeliveryTypes(), RefTypesDeliveryTypeV2::getAllowableEnumValues());
        }

        return array_map([self::class, 'flattenUnique'], $unknown);
    }

    /** @param class-string<ModelInterface> $class */
    private static function deserialize(array $entries, string $class): self
    {
        $results = [];

        foreach ($entries as $index => $entry) {
            if (! is_array($entry)) {
                self::logSkipped($index, sprintf('a %s, not an object', gettype($entry)));
                continue;
            }

            try {
                $results[] = ObjectSerializer::deserialize($entry, $class);
            } catch (Throwable $e) {
                self::logSkipped($index, $e->getMessage());
            }
        }

        return new self($results, false);
    }

    /** Logged, so a changed API answer does not look like a lost carrier. */
    private static function logSkipped($index, string $reason): void
    {
        Logger::notice(sprintf('MyParcel capabilities: entry %s skipped: %s', (string) $index, $reason));
    }

    /** @return string[] module option names, without a name the SDK does not know */
    private function dependencies(string $carrier, ?string $packageType, string $option, string $getter): array
    {
        return $this->union($carrier, $packageType, static function (ModelInterface $result) use ($option, $getter): array {
            $value   = self::optionOf($result, $option);
            $options = $result->getOptions();

            if (null === $value || ! method_exists($value, $getter)) {
                return [];
            }

            $known = array_values($options::attributeMap());
            $names = [];

            foreach ($value->$getter() ?? [] as $v2Name) {
                if (is_string($v2Name) && in_array($v2Name, $known, true)) {
                    $names[] = ShipmentOption::fromV2Name($v2Name);
                }
            }

            return $names;
        });
    }

    private static function optionOf(ModelInterface $result, string $option): ?ModelInterface
    {
        $options  = $result->getOptions();
        $property = null === $options
            ? false
            : array_search(ShipmentOption::toV2Name($option), $options::attributeMap(), true);

        if (false === $property) {
            return null;
        }

        $getter = $options::getters()[$property];

        return $options->$getter();
    }

    private static function carrierOf(ModelInterface $result): ?string
    {
        $v2Carrier = (string) $result->getCarrier();

        return '' === $v2Carrier ? null : Carrier::fromV2Name($v2Carrier);
    }

    /** @return string[] */
    private static function packageTypesOf(ModelInterface $result): array
    {
        return self::translate($result->getPackageTypes(), [PackageType::class, 'fromV2Name']);
    }

    /**
     * @param  callable(string):?string $resolve
     * @return string[] the module names; a value the module cannot translate is left out
     */
    private static function translate(?array $values, callable $resolve): array
    {
        $names = [];

        foreach ($values ?? [] as $value) {
            $name = is_string($value) ? $resolve($value) : null;

            if (null !== $name) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** @return string[] */
    private static function notIn(?array $values, array $allowed): array
    {
        return array_values(array_filter($values ?? [], static function ($value) use ($allowed): bool {
            return is_string($value) && '' !== $value && ! in_array($value, $allowed, true);
        }));
    }

    /**
     * @param  callable(ModelInterface):string[] $extract
     * @return string[]
     */
    private function union(string $carrier, ?string $packageType, callable $extract): array
    {
        return self::flattenUnique(array_map($extract, $this->matching($carrier, $packageType)));
    }

    /**
     * @param  string[][] $lists
     * @return string[] every value once, in first-seen order
     */
    private static function flattenUnique(array $lists): array
    {
        return array_values(array_unique(array_merge([], ...$lists)));
    }

    /** @return ModelInterface[] */
    private function matching(string $carrier, ?string $packageType): array
    {
        $matching = [];

        foreach ($this->results as $result) {
            if ($carrier !== self::carrierOf($result)) {
                continue;
            }

            if (null !== $packageType && ! in_array($packageType, self::packageTypesOf($result), true)) {
                continue;
            }

            $matching[] = $result;
        }

        return $matching;
    }
}
