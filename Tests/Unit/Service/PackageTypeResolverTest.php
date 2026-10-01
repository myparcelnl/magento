<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\Capabilities\WeightRange;
use MyParcelNL\Magento\Model\Source\WeightType;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\AccountSettings\MailboxInternational;
use MyParcelNL\Magento\Service\PackageTypeResolver;

/**
 * A resolver over one config map and one set of product rows. The map may be an ArrayObject, so one
 * resolver can answer case after case.
 *
 * @param array<string,mixed>|ArrayAccess $map
 * @param callable(): bool                $mailboxInternational answers MailboxInternational::isEnabledFor() for PostNL
 */
function packageTypeResolverFor(array|ArrayAccess $map, array $rows, callable $mailboxInternational): PackageTypeResolver
{
    $config = configAnswering(static fn(string $path) => $map[$path] ?? null);

    // The cases name PostNL's flag, so only PostNL answers yes.
    return createPackageTypeResolver(
        $config,
        $rows,
        static fn(string $carrier, ?int $storeId): bool => 'postnl' === $carrier && $mailboxInternational()
    );
}

/** The config map of a PostNL mailbox group, read as a group and as single keys. */
function postnlMailboxConfig(string $active, string $weight): array
{
    return packageTypeConfigMap([
        'carrier'    => 'postnl',
        'groups'     => ['mailbox' => ['active' => $active, 'weight' => $weight]],
        'weightType' => WeightType::GRAM,
    ]);
}

/** Resolve one case of packageTypeCases(), with the candidates built by the resolver itself. */
function resolvePackageTypeCase(PackageTypeResolver $resolver, array $case, int $firstId = 1): string
{
    return $resolver->resolve(
        packageTypeQuoteItems($case['items'], $firstId),
        $case['carrier'],
        $case['country'],
        $resolver->getCandidates(packageTypeAllowed($case), $case['carrier'], $case['country'], 1),
        packageTypeWeightRanges($case),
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
        postnlMailboxConfig('1', '2000'),
        [],
        static fn(): bool => false
    );

    $range = new WeightRange(null, 2000);

    expect($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 2000.0)], 'postnl', $range, 1))->toBeTrue()
        ->and($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 2001.0)], 'postnl', $range, 1))->toBeFalse();
});

it('lets the capability maximum lower the configured mailbox weight', function () {
    $resolver = packageTypeResolverFor(
        postnlMailboxConfig('1', '2000'),
        [],
        static fn(): bool => false
    );

    $range = new WeightRange(null, 1500);

    expect($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 1500.0)], 'postnl', $range, 1))->toBeTrue()
        ->and($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 1501.0)], 'postnl', $range, 1))->toBeFalse();
});

it('sets no mailbox limit without a capability maximum or a configured weight', function () {
    $resolver = packageTypeResolverFor(
        postnlMailboxConfig('1', ''),
        [],
        static fn(): bool => false
    );

    expect($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 50000.0)], 'postnl', WeightRange::unbounded(), 1))->toBeTrue();
});

it('finds a cart below the capability minimum too light for a mailbox', function () {
    $resolver = packageTypeResolverFor(
        postnlMailboxConfig('1', ''),
        [],
        static fn(): bool => false
    );
    $range    = new WeightRange(100, 2000);

    expect($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 99.0)], 'postnl', $range, 1))->toBeFalse()
        ->and($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 100.0)], 'postnl', $range, 1))->toBeTrue();
});

it('counts the empty mailbox against the mailbox maximum, as the export does', function () {
    $resolver = packageTypeResolverFor(
        postnlMailboxConfig('1', '2000') + [Config::XML_PATH_GENERAL . 'empty_package_weight/mailbox' => '20'],
        [],
        static fn(): bool => false
    );

    expect($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 1980.0)], 'postnl', WeightRange::unbounded(), 1))->toBeTrue()
        ->and($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 1981.0)], 'postnl', WeightRange::unbounded(), 1))->toBeFalse();
});

it('finds no cart light enough for a mailbox group that is switched off, not even a weightless one', function () {
    $resolver = packageTypeResolverFor(
        postnlMailboxConfig('0', '2000'),
        [],
        static fn(): bool => false
    );

    expect($resolver->fitsMailboxWeight([quoteItemFor(1, 1.0, 0.0)], 'postnl', new WeightRange(null, 2000), 1))->toBeFalse();
});
