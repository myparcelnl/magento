<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Shipment\Capabilities;

use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefTypesValueWithUnit;

/**
 * The weight bounds of a package type, in grams, as capabilities report them. Null is no bound.
 *
 * Convert each bound with its own unit: one answer can give the minimum in g and the maximum in kg.
 */
class WeightRange
{
    private ?int $minGrams;
    private ?int $maxGrams;

    public function __construct(?int $minGrams, ?int $maxGrams)
    {
        $this->minGrams = $minGrams;
        $this->maxGrams = $maxGrams;
    }

    public static function unbounded(): self
    {
        return new self(null, null);
    }

    /** Get the value in grams, or null when it is absent or not a weight. */
    public static function gramsOf(?RefTypesValueWithUnit $value): ?int
    {
        if (null === $value || null === $value->getValue()) {
            return null;
        }

        switch ($value->getUnit()) {
            case RefTypesValueWithUnit::UNIT_KG:
                return (int) round($value->getValue() * 1000);
            case RefTypesValueWithUnit::UNIT_G:
                return (int) round($value->getValue());
            default:
                return null;
        }
    }

    public function getMinGrams(): ?int
    {
        return $this->minGrams;
    }

    public function getMaxGrams(): ?int
    {
        return $this->maxGrams;
    }
}
