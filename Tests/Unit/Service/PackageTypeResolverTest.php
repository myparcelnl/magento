<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\PackageTypeResolver;

/**
 * A resolver over one config map and one set of product rows. The map may be an ArrayObject, so one
 * resolver can answer case after case.
 *
 * @param array<string,mixed>|ArrayAccess $map
 * @param callable(): bool                $mailboxInternational answers PostnlMailboxInternational::isEnabled()
 */
function packageTypeResolverFor(array|ArrayAccess $map, array $rows, callable $mailboxInternational): PackageTypeResolver
{
    $config = configAnswering(static fn(string $path) => $map[$path] ?? null);

    return createPackageTypeResolver($config, $rows, static fn(?int $storeId): bool => $mailboxInternational());
}

/** Resolve one case of packageTypeCases(), with the candidates built by the resolver itself. */
function resolvePackageTypeCase(PackageTypeResolver $resolver, array $case, int $firstId = 1): string
{
    $carrierPath = packageTypeCarrierPath($case['carrier']);

    return $resolver->resolve(
        packageTypeQuoteItems($case['items'], $firstId),
        $case['carrier'],
        $case['country'],
        $resolver->getCandidates(packageTypeAllowed($case), $carrierPath, $case['country'], 1),
        packageTypeMaxWeights($case),
        1
    );
}

it('decides the package type', function (array $case) {
    $resolver = packageTypeResolverFor(
        packageTypeConfigMap($case),
        packageTypeProductRows($case['items']),
        static fn(): bool => (bool) ($case['account']['postnl_mailbox_international'] ?? false)
    );

    expect(resolvePackageTypeCase($resolver, $case))->toBe($case['expected']);
})->with(packageTypeDataset());

it('decides every case on one shared resolver, in both orders, so no call leaves state behind', function () {
    $cases   = packageTypeCases();
    $map     = new ArrayObject();
    $account = new ArrayObject();
    $rows    = [];
    $firstId = [];
    $nextId  = 1;

    foreach ($cases as $name => $case) {
        $firstId[$name] = $nextId;
        $rows          += packageTypeProductRows($case['items'], $nextId);
        $nextId        += count($case['items']);
    }

    $resolver = packageTypeResolverFor(
        $map,
        $rows,
        static fn(): bool => (bool) ($account['postnl_mailbox_international'] ?? false)
    );

    foreach ([$cases, array_reverse($cases, true)] as $order) {
        $actual = [];

        foreach ($order as $name => $case) {
            $map->exchangeArray(packageTypeConfigMap($case));
            $account->exchangeArray($case['account'] ?? []);

            $actual[$name] = resolvePackageTypeCase($resolver, $case, $firstId[$name]);
        }

        expect($actual)->toBe(array_map(static fn(array $case): string => $case['expected'], $order));
    }
});

it('finds a cart within the mailbox maximum light enough, and one above it too heavy', function () {
    $resolver = packageTypeResolverFor(
        [Config::XML_PATH_POSTNL_SETTINGS . 'mailbox' => ['active' => '1', 'weight' => '2000']],
        [],
        static fn(): bool => false
    );

    expect($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 2000.0)], Config::XML_PATH_POSTNL_SETTINGS, 2000, 1))->toBeTrue()
        ->and($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 2001.0)], Config::XML_PATH_POSTNL_SETTINGS, 2000, 1))->toBeFalse();
});

it('lets the capability maximum lower the configured mailbox weight, and sets no limit without either', function () {
    $resolver = packageTypeResolverFor(
        [Config::XML_PATH_POSTNL_SETTINGS . 'mailbox' => ['active' => '1', 'weight' => '']],
        [],
        static fn(): bool => false
    );

    expect($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 1501.0)], Config::XML_PATH_POSTNL_SETTINGS, 1500, 1))->toBeFalse()
        ->and($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 50000.0)], Config::XML_PATH_POSTNL_SETTINGS, null, 1))->toBeTrue();
});

it('finds no cart light enough for a mailbox group that is switched off, not even a weightless one', function () {
    $resolver = packageTypeResolverFor(
        [Config::XML_PATH_POSTNL_SETTINGS . 'mailbox' => ['active' => '0', 'weight' => '2000']],
        [],
        static fn(): bool => false
    );

    expect($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 0.0)], Config::XML_PATH_POSTNL_SETTINGS, 2000, 1))->toBeFalse();
});
