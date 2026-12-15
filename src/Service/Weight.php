<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use Magento\Framework\App\Config\ScopeConfigInterface;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Source\WeightType;

class Weight
{
    public const DEFAULT_WEIGHT = 1000;

    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /** Convert a weight in the weight type to grams; no weight gives self::DEFAULT_WEIGHT. */
    public function convertToGrams(?float $weight): int
    {
        return $this->convertToGramsOrZero((float) $weight) ?: self::DEFAULT_WEIGHT;
    }

    /** Convert a weight in the weight type to whole grams, rounded; no weight gives 0. */
    public function convertToGramsOrZero(float $weight): int
    {
        return (int) round($this->isKiloWeightType() ? $weight * 1000 : $weight);
    }

    /** Convert grams to the configured weight type (grams or kilos). */
    public function convertFromGrams(int $grams): float
    {
        return $this->isKiloWeightType() ? $grams / 1000.0 : (float) $grams;
    }

    /** Check whether the merchant weighs products in kilos; the setting exists at default scope only. */
    private function isKiloWeightType(): bool
    {
        return WeightType::KILO === $this->config->getScopedConfig(
            Config::XML_PATH_WEIGHT_TYPE,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT
        );
    }

    /**
     * Get the weight of the items in the configured weight type (grams or kilos). Skips items with qty < 1 or no weight.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    public function getItemsWeight(array $items): float
    {
        $weight = 0.0;

        foreach ($items as $item) {
            $itemQty    = (float) $item->getQty();
            $itemWeight = (float) $item->getWeight();

            if ($itemQty < 1 || $itemWeight <= 0) {
                continue;
            }

            $weight += $itemWeight * $itemQty;
        }

        return $weight;
    }

    /**
     * Returns configured empty weight in grams, defaults to 0 when not found or not set
     *
     * @param int $packageType
     * @return int
     */
    public function getEmptyPackageWeightInGrams(int $packageType): int
    {
        // A type with no name has no config path either, so it weighs nothing extra.
        $packageTypeName = PackageType::nameFromIdOrNull($packageType);

        if (null === $packageTypeName) {
            return 0;
        }

        return (int) $this->config->getGeneralConfig("empty_package_weight/$packageTypeName");
    }

    /**
     * Get the parcel weight for this package type, the one weight every check and both exports read:
     * the items in grams plus the empty package. The shipment export sends a digital stamp's preset
     * weight instead, when one is set.
     *
     * @param float $weight the items, in the weight type; no weight gives self::DEFAULT_WEIGHT
     */
    public function getParcelWeightInGrams(float $weight, int $packageType): int
    {
        return $this->convertToGrams($weight) + $this->getEmptyPackageWeightInGrams($packageType);
    }

    /**
     * Get the parcel weight of these cart items for this package type; see getParcelWeightInGrams().
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    public function getItemsParcelWeightInGrams(array $items, int $packageType): int
    {
        return $this->getParcelWeightInGrams($this->getItemsWeight($items), $packageType);
    }
}
