<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use MyParcelNL\Magento\Model\Shipment\Capabilities\WeightRange;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\PackageTypeCandidates;
use MyParcelNL\Magento\Service\AccountSettings\PostnlMailboxInternational;
use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;
use MyParcelNL\Sdk\Services\CountryCodes;

/**
 * Resolves the package type one cart ships as with one carrier. Holds no state of its own, so one
 * instance serves every carrier in a checkout.
 */
class PackageTypeResolver
{
    private Config                     $config;
    private ProductAttributes          $attributes;
    private Weight                     $weight;
    private PostnlMailboxInternational $postnlMailboxInternational;

    public function __construct(
        Config                     $config,
        ProductAttributes          $attributes,
        Weight                     $weight,
        PostnlMailboxInternational $postnlMailboxInternational
    )
    {
        $this->config                     = $config;
        $this->attributes                 = $attributes;
        $this->weight                     = $weight;
        $this->postnlMailboxInternational = $postnlMailboxInternational;
    }

    /**
     * Get the package types the carrier may ship the cart as: those $allowed allows, narrowed to the
     * groups the carrier switched on. Abroad the mailbox also needs `mailbox/international_active`,
     * which the settings only show while `mailbox/active` is on.
     *
     * @param array<string,bool> $allowed package type name => what capabilities and forced options allow
     */
    public function getCandidates(array $allowed, string $carrierName, string $country, ?int $storeId): PackageTypeCandidates
    {
        $carrierPath = Config::CARRIERS_XML_PATH_MAP[$carrierName];
        $candidates  = PackageTypeCandidates::createEmpty();

        foreach (PackageTypeCandidates::ALL as $packageTypeName) {
            // Each package type has a config group of the same name.
            $keys = ["{$packageTypeName}/active"];

            if (PackageType::MAILBOX_NAME === $packageTypeName && CountryCodes::CC_NL !== $country) {
                $keys[] = 'mailbox/international_active';
            }

            if (($allowed[$packageTypeName] ?? false) && $this->areAllOn($carrierPath, $keys, $storeId)) {
                $candidates = $candidates->extendWith($packageTypeName);
            }
        }

        return $candidates;
    }

    /**
     * Get the package type the cart ships as. Pass candidates from getCandidates(): this method does
     * not read the digital stamp and package small toggles again.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     * @param array<string,WeightRange>         $weightRanges package type name => capability range;
     *                                                        an absent type has no bounds
     */
    public function resolve(
        array                 $items,
        string                $carrierName,
        string                $country,
        PackageTypeCandidates $candidates,
        array                 $weightRanges,
        ?int                  $storeId
    ): string
    {
        $carrierPath       = Config::CARRIERS_XML_PATH_MAP[$carrierName];
        $digitalStampRange = $weightRanges[PackageType::DIGITAL_STAMP_NAME] ?? WeightRange::unbounded();
        $mailboxRange      = $weightRanges[PackageType::MAILBOX_NAME] ?? WeightRange::unbounded();
        $packageSmallRange = $weightRanges[PackageType::PACKAGE_SMALL_NAME] ?? WeightRange::unbounded();

        $mailboxMaxGrams = $this->getMaxGrams("{$carrierPath}mailbox", $mailboxRange->getMaxGrams(), $storeId);
        // The room the items may fill: the mailbox maximum minus the empty mailbox, in the weight type.
        $mailboxRoom = null === $mailboxMaxGrams ? INF : $this->weight->convertFromGrams(
            max(0, $mailboxMaxGrams - $this->weight->getEmptyPackageWeightInGrams(PackageType::MAILBOX))
        );

        $digitalStamps = $this->attributes->getColumnForItems($items, 'digital_stamp');
        $mailboxQtys   = $this->attributes->getColumnForItems($items, 'fit_in_mailbox');

        $weight       = $this->weight->getItemsWeight($items);
        $percentage   = 0.0;
        $digitalStamp = true;

        foreach ($items as $item) {
            $itemQty    = (float) $item->getQty();
            $itemWeight = (float) $item->getWeight();
            $productId  = (int) $item->getProductId();

            if ($itemQty < 1) {
                continue;
            }

            if ($digitalStamp && ! (int) ($digitalStamps[$productId] ?? 0)) {
                $digitalStamp = false;
            }

            // No row means 0, so the weight decides. A product gets the -1 default only when it is
            // saved in the admin.
            $mailboxQty = (int) ($mailboxQtys[$productId] ?? 0);

            if (-1 === $mailboxQty) {
                $percentage = 101;
                continue;
            }

            // Without a maximum the weight takes no share of the mailbox.
            if (0 === $mailboxQty && 0.0 !== $itemWeight && is_finite($mailboxRoom)) {
                $mailboxQty = (int) ($mailboxRoom / $itemWeight);
            }

            if (0 !== $mailboxQty) {
                $percentage += $itemQty * 100 / $mailboxQty;
            }
        }

        // @TODO: let capabilities decide where a digital stamp may go, as they do for the other types.
        if ($digitalStamp
            && $candidates->has(PackageType::DIGITAL_STAMP_NAME)
            && CountryCodes::CC_NL === $country
            && $this->isWithinBounds(
                $this->weight->getParcelWeightInGrams($weight, PackageType::DIGITAL_STAMP),
                $digitalStampRange->getMaxGrams(),
                $digitalStampRange
            )
        ) {
            return PackageType::DIGITAL_STAMP_NAME;
        }

        if ($this->isMailboxAllowedTo($country, $carrierName, $storeId)
            && $candidates->has(PackageType::MAILBOX_NAME)
            && $this->isWithinBounds(
                $this->weight->getParcelWeightInGrams($weight, PackageType::MAILBOX),
                $mailboxMaxGrams,
                $mailboxRange
            )
            && $percentage <= 100
        ) {
            return PackageType::MAILBOX_NAME;
        }

        if ($candidates->has(PackageType::PACKAGE_SMALL_NAME)
            && $this->isWithinBounds(
                $this->weight->getParcelWeightInGrams($weight, PackageType::PACKAGE_SMALL),
                $this->getMaxGrams("{$carrierPath}package_small", $packageSmallRange->getMaxGrams(), $storeId),
                $packageSmallRange
            )
        ) {
            return PackageType::PACKAGE_SMALL_NAME;
        }

        return PackageType::PACKAGE_NAME;
    }

    /**
     * Check that the cart, as a mailbox shipment, is within the carrier's mailbox bounds. False when
     * the carrier has no mailbox group, or has one that is switched off.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     */
    public function fitsMailboxWeight(array $items, string $carrierName, WeightRange $range, ?int $storeId): bool
    {
        $carrierPath = Config::CARRIERS_XML_PATH_MAP[$carrierName];

        return $this->areAllOn($carrierPath, ['mailbox/active'], $storeId)
            && $this->isWithinBounds(
                $this->weight->getParcelWeightInGrams($this->weight->getItemsWeight($items), PackageType::MAILBOX),
                $this->getMaxGrams("{$carrierPath}mailbox", $range->getMaxGrams(), $storeId),
                $range
            );
    }

    /**
     * Check a shipment weight from Weight::getParcelWeightInGrams(), the one weight every check reads.
     *
     * @param ?int $maxGrams null sets no maximum
     */
    private function isWithinBounds(int $grams, ?int $maxGrams, WeightRange $range): bool
    {
        $minGrams = $range->getMinGrams();

        return (null === $maxGrams || $grams <= $maxGrams) && (null === $minGrams || $grams >= $minGrams);
    }

    /** @param string[] $keys config keys below the carrier path */
    private function areAllOn(string $carrierPath, array $keys, ?int $storeId): bool
    {
        foreach ($keys as $key) {
            if (! $this->config->getBoolConfig($carrierPath, $key, $storeId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the maximum in grams: the group's weight setting, in the weight type, can lower the
     * capability maximum, never raise it. Null when neither sets a limit.
     */
    private function getMaxGrams(string $groupPath, ?int $capabilityMaxGrams, ?int $storeId): ?int
    {
        $settings   = (array) $this->config->getConfigValue($groupPath, $storeId);
        $configured = abs((float) str_replace(',', '.', (string) ($settings['weight'] ?? '')));
        $grams      = $this->weight->isKiloWeightType() ? (int) round($configured * 1000) : (int) $configured;

        if ($grams <= 0) {
            return $capabilityMaxGrams;
        }

        return null === $capabilityMaxGrams ? $grams : min($grams, $capabilityMaxGrams);
    }

    /** Abroad, the account setting decides, not capabilities: only a PostNL account has that setting. */
    private function isMailboxAllowedTo(string $country, string $carrierName, ?int $storeId): bool
    {
        if (CountryCodes::CC_NL === $country) {
            return true;
        }

        return CarrierPostNL::NAME === $carrierName && $this->postnlMailboxInternational->isEnabled($storeId);
    }
}
