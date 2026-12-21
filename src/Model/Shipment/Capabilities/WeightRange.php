<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Shipment\Capabilities;

/**
 * The weight bounds of a package type, in grams, as capabilities report them. Null is no bound.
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

    public function getMinGrams(): ?int
    {
        return $this->minGrams;
    }

    public function getMaxGrams(): ?int
    {
        return $this->maxGrams;
    }
}
