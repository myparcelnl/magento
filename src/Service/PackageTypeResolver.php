<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\PackageTypeCandidates;
use MyParcelNL\Magento\Service\AccountSettings\PostnlMailboxInternational;
use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;
use MyParcelNL\Sdk\Services\CountryCodes;

/**
 * Resolves the package type one cart ships as with one carrier.
 *
 * resolve() takes a carrier **name**, because the PostNL international check needs it; the other
 * methods take a carrier config path, as CartShippingRules does. Holds no state of its own, so one
 * instance serves every carrier in a checkout.
 */
class PackageTypeResolver
{
    /** Below this a configured kilo weight counts as unset. */
    private const KILO_EPSILON = 0.00001;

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
    public function getCandidates(array $allowed, string $carrierPath, string $country, ?int $storeId): PackageTypeCandidates
    {
        $mailboxToggles = CountryCodes::CC_NL === $country
            ? ['mailbox/active']
            : ['mailbox/active', 'mailbox/international_active'];

        /** @var array<string, string[]> $toggles package type name => config keys that must all be on */
        $toggles = [
            PackageType::DIGITAL_STAMP_NAME => ['digital_stamp/active'],
            PackageType::MAILBOX_NAME       => $mailboxToggles,
            PackageType::PACKAGE_SMALL_NAME => ['package_small/active'],
        ];

        $candidates = PackageTypeCandidates::createEmpty();

        foreach ($toggles as $packageTypeName => $keys) {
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
     * @param array<string,int|null>            $maxWeights package type name => capability maximum in
     *                                                      grams; null or absent sets no limit
     */
    public function resolve(
        array                 $items,
        string                $carrierName,
        string                $country,
        PackageTypeCandidates $candidates,
        array                 $maxWeights,
        ?int                  $storeId
    ): string
    {
        $carrierPath = Config::CARRIERS_XML_PATH_MAP[$carrierName];

        $maxMailboxWeight = $this->getMaxMailboxWeight($carrierPath, $maxWeights[PackageType::MAILBOX_NAME] ?? null, $storeId);

        $this->attributes->preloadItems($items);

        $weight       = $this->weight->getItemsWeight($items);
        $percentage   = 0.0;
        $digitalStamp = true;

        foreach ($items as $item) {
            $itemQty    = (float) $item->getQty();
            $itemWeight = (float) $item->getWeight();

            if ($itemQty < 1) {
                continue;
            }

            if ($digitalStamp && ! $this->attributes->getItemValue($item, 'digital_stamp')) {
                $digitalStamp = false;
            }

            // No row means 0, so the weight decides. A product gets the -1 default only when it is
            // saved in the admin.
            $mailboxQty = $this->attributes->getItemValue($item, 'fit_in_mailbox') ?? 0;

            if (-1 === $mailboxQty) {
                $percentage = 101;
                continue;
            }

            // Without a maximum the weight takes no share of the mailbox.
            if (0 === $mailboxQty && 0.0 !== $itemWeight && is_finite($maxMailboxWeight)) {
                $mailboxQty = (int) ($maxMailboxWeight / $itemWeight);
            }

            if (0 !== $mailboxQty) {
                $percentage += $itemQty * 100 / $mailboxQty;
            }
        }

        $maxDigitalStampGrams = $maxWeights[PackageType::DIGITAL_STAMP_NAME] ?? null;

        // @TODO: let capabilities decide where a digital stamp may go, as they do for the other types.
        if ($digitalStamp
            && $candidates->has(PackageType::DIGITAL_STAMP_NAME)
            && CountryCodes::CC_NL === $country
            && (null === $maxDigitalStampGrams || $this->weight->convertToGrams($weight) <= $maxDigitalStampGrams)
        ) {
            return PackageType::DIGITAL_STAMP_NAME;
        }

        if ($this->isMailboxAllowedTo($country, $carrierName, $storeId)
            && $candidates->has(PackageType::MAILBOX_NAME)
            && $weight <= $maxMailboxWeight
            && $percentage <= 100
        ) {
            return PackageType::MAILBOX_NAME;
        }

        if ($candidates->has(PackageType::PACKAGE_SMALL_NAME)
            && $weight <= $this->getMaxPackageSmallWeight($carrierPath, $maxWeights[PackageType::PACKAGE_SMALL_NAME] ?? null, $storeId)
        ) {
            return PackageType::PACKAGE_SMALL_NAME;
        }

        return PackageType::PACKAGE_NAME;
    }

    /**
     * Check that the cart is not heavier than the carrier's mailbox maximum. False when the carrier
     * has no mailbox group, or has one that is switched off.
     *
     * @param \Magento\Quote\Model\Quote\Item[] $items
     * @param int|null                          $capabilityMaxGrams null sets no limit
     */
    public function fitsMailboxWeight(array $items, string $carrierPath, ?int $capabilityMaxGrams, ?int $storeId): bool
    {
        $maxMailboxWeight = $this->getMaxMailboxWeight($carrierPath, $capabilityMaxGrams, $storeId);

        return $maxMailboxWeight > 0.0 && $this->weight->getItemsWeight($items) <= $maxMailboxWeight;
    }

    /** Zero when the carrier has no mailbox group, or has one that is switched off. */
    private function getMaxMailboxWeight(string $carrierPath, ?int $capabilityMaxGrams, ?int $storeId): float
    {
        $settings = $this->getGroupIfActive("{$carrierPath}mailbox", $storeId);

        if (null === $settings) {
            return 0.0;
        }

        return $this->getConfiguredWeight($settings['weight'] ?? '', $capabilityMaxGrams);
    }

    /** Get the package small maximum; getCandidates() already checked that the group is on. */
    private function getMaxPackageSmallWeight(string $carrierPath, ?int $capabilityMaxGrams, ?int $storeId): float
    {
        $settings = (array) $this->config->getConfigValue("{$carrierPath}package_small", $storeId);

        return $this->getConfiguredWeight($settings['weight'] ?? '', $capabilityMaxGrams);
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

    /** Get the group when its own `active` is on. */
    private function getGroupIfActive(string $path, ?int $storeId): ?array
    {
        $settings = $this->config->getConfigValue($path, $storeId);

        if (! is_array($settings) || ! array_key_exists('active', $settings) || '1' !== $settings['active']) {
            return null;
        }

        return $settings;
    }

    /**
     * Get the maximum in the merchant's own unit: the configured weight can lower the capability
     * maximum, never raise it. INF when neither sets a limit.
     *
     * @param mixed $configured the group's `weight` value, in the merchant's own unit
     */
    private function getConfiguredWeight($configured, ?int $capabilityMaxGrams): float
    {
        $limit  = null === $capabilityMaxGrams ? INF : $this->weight->convertFromGrams($capabilityMaxGrams);
        $weight = abs((float) str_replace(',', '.', (string) $configured));

        if (! $this->weight->isKiloWeightType()) {
            $weight = (float) (int) $weight;
        }

        return $weight < self::KILO_EPSILON ? $limit : min($weight, $limit);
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
