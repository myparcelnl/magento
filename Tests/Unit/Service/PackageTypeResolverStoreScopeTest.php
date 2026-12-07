<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\Capabilities\WeightRange;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\PackageTypeCandidates;
use MyParcelNL\Magento\Model\Source\WeightType;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\PackageTypeResolver;

/**
 * A resolver whose config answers per store, so a read with the wrong store id finds other groups.
 *
 * @param array<int|string, array<string, array<string, string>>> $groupsByStore store id => PostNL group => children
 * @param array<int, bool> $internationalByStore store id => what the store's PostNL account allows abroad
 */
function createScopedResolver(array $groupsByStore, array $internationalByStore = []): PackageTypeResolver
{
    $mapByStore = array_map(
        static fn(array $groups): array => packageTypeConfigMap(['carrier' => Carrier::POSTNL, 'groups' => $groups, 'weightType' => WeightType::GRAM]),
        $groupsByStore
    );
    $config = configAnswering(static fn(string $path, ?int $storeId) => $mapByStore[$storeId ?? ''][$path] ?? null);

    return createPackageTypeResolver($config, [], static fn(?int $storeId): bool => $internationalByStore[$storeId] ?? false);
}

$everything = [
    PackageType::DIGITAL_STAMP_NAME => true,
    PackageType::MAILBOX_NAME       => true,
    PackageType::PACKAGE_SMALL_NAME => true,
];

it('reads the carrier toggles of the store it is asked about', function () use ($everything) {
    $resolver = createScopedResolver([
        1 => ['digital_stamp' => ['active' => '0'], 'package_small' => ['active' => '0']],
        2 => ['digital_stamp' => ['active' => '1'], 'package_small' => ['active' => '1']],
    ]);

    $inStore2 = $resolver->getCandidates($everything, Config::XML_PATH_POSTNL_SETTINGS, 'NL', 2);
    $inStore1 = $resolver->getCandidates($everything, Config::XML_PATH_POSTNL_SETTINGS, 'NL', 1);

    expect($inStore2->has(PackageType::DIGITAL_STAMP_NAME))->toBeTrue()
        ->and($inStore2->has(PackageType::PACKAGE_SMALL_NAME))->toBeTrue()
        ->and($inStore1->has(PackageType::DIGITAL_STAMP_NAME))->toBeFalse()
        ->and($inStore1->has(PackageType::PACKAGE_SMALL_NAME))->toBeFalse();
});

it('reads the mailbox group per store, and keeps no maximum from the store before', function () {
    $resolver = createScopedResolver([
        1 => ['mailbox' => ['active' => '1', 'weight' => '500']],
        2 => ['mailbox' => ['active' => '1', 'weight' => '1500']],
    ]);
    $cart     = [quoteItemFor(1, 1.0, 1000.0)];

    expect($resolver->fitsMailboxWeight($cart, Config::XML_PATH_POSTNL_SETTINGS, new WeightRange(null, 2000), 2))->toBeTrue()
        ->and($resolver->fitsMailboxWeight($cart, Config::XML_PATH_POSTNL_SETTINGS, new WeightRange(null, 2000), 1))->toBeFalse()
        ->and($resolver->fitsMailboxWeight($cart, Config::XML_PATH_POSTNL_SETTINGS, new WeightRange(null, 2000), 2))->toBeTrue();
});

it('reads the package small maximum of the store it is asked about', function () {
    $resolver   = createScopedResolver([
        1 => ['package_small' => ['active' => '1', 'weight' => '500']],
        2 => ['package_small' => ['active' => '1', 'weight' => '800']],
    ]);
    $candidates = PackageTypeCandidates::createEmpty()->extendWith(PackageType::PACKAGE_SMALL_NAME);
    $cart       = [quoteItemFor(1, 1.0, 700.0)];

    expect($resolver->resolve($cart, Carrier::POSTNL, 'NL', $candidates, [], 2))->toBe(PackageType::PACKAGE_SMALL_NAME)
        ->and($resolver->resolve($cart, Carrier::POSTNL, 'NL', $candidates, [], 1))->toBe(PackageType::PACKAGE_NAME);
});

it('passes null through when no store was named, so Magento resolves the store', function () {
    $resolver = createScopedResolver(['' => ['mailbox' => ['active' => '1', 'weight' => '1500']]]);

    expect($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 1000.0)], Config::XML_PATH_POSTNL_SETTINGS, new WeightRange(null, 2000), null))->toBeTrue();
});

it('asks the PostNL account of the store it is asked about for a mailbox abroad', function () {
    $mailbox    = ['mailbox' => ['active' => '1', 'international_active' => '1', 'weight' => '2000']];
    $resolver   = createScopedResolver([1 => $mailbox, 2 => $mailbox], [1 => false, 2 => true]);
    $candidates = PackageTypeCandidates::createEmpty()->extendWith(PackageType::MAILBOX_NAME);
    $cart       = [quoteItemFor(1, 1.0, 100.0)];

    expect($resolver->resolve($cart, Carrier::POSTNL, 'DE', $candidates, [], 2))->toBe(PackageType::MAILBOX_NAME)
        ->and($resolver->resolve($cart, Carrier::POSTNL, 'DE', $candidates, [], 1))->toBe(PackageType::PACKAGE_NAME);
});
