<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

it('translates v2 names to the module vocabulary', function () {
    $set = CapabilitySet::fromApiResults([capabilityResult()]);

    expect($set->carriers())->toBe(['postnl'])
        ->and($set->packageTypesFor('postnl'))->toBe([
            PackageType::PACKAGE_NAME,
            PackageType::MAILBOX_NAME,
            PackageType::DIGITAL_STAMP_NAME,
            PackageType::PACKAGE_SMALL_NAME,
        ])
        ->and($set->deliveryTypesFor('postnl'))->toContain(DeliveryType::EVENING_NAME)
        ->and($set->optionsFor('postnl'))->toContain(ShipmentOption::SIGNATURE);
});

it('narrows an answer to the results matching a package type', function () {
    $set = CapabilitySet::fromApiResults([
        capabilityResult([
            'packageTypes' => ['PACKAGE'],
            'options'      => ['requiresSignature' => [], 'requiresAgeVerification' => []],
        ]),
        capabilityResult([
            'packageTypes' => ['MAILBOX'],
            'options'      => ['priorityDelivery' => []],
        ]),
    ]);

    expect($set->hasOption('postnl', PackageType::PACKAGE_NAME, ShipmentOption::AGE_CHECK))->toBeTrue()
        ->and($set->hasOption('postnl', PackageType::MAILBOX_NAME, ShipmentOption::AGE_CHECK))->toBeFalse()
        ->and($set->hasOption('postnl', PackageType::MAILBOX_NAME, ShipmentOption::PRIORITY_DELIVERY))->toBeTrue()
        ->and($set->hasOption('postnl', null, ShipmentOption::PRIORITY_DELIVERY))->toBeTrue();
});

it('offers a list of options only when the package type has every one of them', function () {
    $set = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE'], 'options' => ['requiresSignature' => [], 'requiresAgeVerification' => []]]),
    ]);

    expect($set->hasEveryOption('postnl', PackageType::PACKAGE_NAME, [ShipmentOption::SIGNATURE, ShipmentOption::AGE_CHECK]))->toBeTrue()
        ->and($set->hasEveryOption('postnl', PackageType::PACKAGE_NAME, [ShipmentOption::SIGNATURE, ShipmentOption::ONLY_RECIPIENT]))->toBeFalse()
        ->and($set->hasEveryOption('postnl', PackageType::PACKAGE_NAME, []))->toBeTrue()
        ->and(CapabilitySet::permissive()->hasEveryOption('dpd', PackageType::MAILBOX_NAME, [ShipmentOption::AGE_CHECK]))->toBeTrue();
});

it('answers nothing for a carrier the account has no contract for', function () {
    $set = CapabilitySet::fromApiResults([capabilityResult()]);

    expect($set->carriers())->not->toContain('dpd')
        ->and($set->packageTypesFor('dpd'))->toBe([])
        ->and($set->hasOption('dpd', null, ShipmentOption::SIGNATURE))->toBeFalse();
});

it('reports a value the SDK does not know, and offers no option the SDK does not know', function () {
    $set = CapabilitySet::fromApiResults([
        capabilityResult([
            'packageTypes'  => ['PACKAGE', 'HOVERCRAFT'],
            'deliveryTypes' => ['STANDARD_DELIVERY', 'TELEPORT_DELIVERY'],
            'options'       => ['requiresSignature' => [], 'aBrandNewOption' => []],
        ]),
        capabilityResult(['carrier' => 'FUTURE_CARRIER']),
    ]);

    $unknown = $set->unknownValues();

    expect($unknown['packageType'])->toBe(['HOVERCRAFT'])
        ->and($unknown['deliveryType'])->toBe(['TELEPORT_DELIVERY'])
        ->and($unknown['carrier'])->toBe(['FUTURE_CARRIER'])
        ->and($set->packageTypesFor('postnl'))->toBe([PackageType::PACKAGE_NAME])
        ->and($set->optionsFor('postnl'))->toBe([ShipmentOption::SIGNATURE]);
});

it('offers only the options a shipment can take, under their shipment names', function () {
    $set = CapabilitySet::fromApiResults([
        capabilityResult([
            'options' => [
                'requiresSignature'         => [],
                'additionalInsurance'       => [],
                'printReturnLabelAtDropOff' => [],
                'requiresCashOnDelivery'    => [],
            ],
        ]),
    ]);

    expect($set->optionsFor('postnl'))->toEqualCanonicalizing([ShipmentOption::SIGNATURE, 'extra_assurance']);
});

it('reports a carrier that the SDK does not know, and lists it as an unknown value', function () {
    $set = CapabilitySet::fromApiResults([capabilityResult(['carrier' => 'HOOPLA'])]);

    expect($set->carriers())->toBe(['hoopla'])
        ->and($set->unknownValues()['carrier'])->toBe(['HOOPLA']);
});

it('reads an option value verbatim, so insurance bounds survive', function () {
    $set = CapabilitySet::fromApiResults([capabilityResult()]);

    $insurance = $set->optionValue('postnl', PackageType::PACKAGE_NAME, ShipmentOption::INSURANCE);

    expect($insurance['min']['amount'])->toBe(0)
        ->and($insurance['max']['amount'])->toBe(500000)
        ->and($insurance['default']['amount'])->toBe(10000);
});

it('reports the collo maximum, taking the highest of the matching results', function () {
    $set = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE'], 'collo' => ['max' => 10]]),
        capabilityResult(['packageTypes' => ['PACKAGE'], 'collo' => ['max' => 4]]),
        capabilityResult(['packageTypes' => ['MAILBOX'], 'collo' => ['max' => 1]]),
    ]);

    expect($set->colloMaxFor('postnl', PackageType::PACKAGE_NAME))->toBe(10)
        ->and($set->colloMaxFor('postnl', PackageType::MAILBOX_NAME))->toBe(1);
});

it('reports the weight maximum in grams, taking the highest of the matching results', function () {
    $maxWeight = static fn(float $value, string $unit): array => [
        'physicalProperties' => ['weight' => ['max' => ['value' => $value, 'unit' => $unit]]],
    ];

    $set = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['MAILBOX']] + $maxWeight(1500, 'g')),
        capabilityResult(['packageTypes' => ['MAILBOX']] + $maxWeight(2000, 'g')),
        capabilityResult(['packageTypes' => ['MAILBOX']] + $maxWeight(1800, 'g')),
        capabilityResult(['packageTypes' => ['PACKAGE']] + $maxWeight(23.5, 'kg')),
        capabilityResult(['packageTypes' => ['SMALL_PACKAGE']] + $maxWeight(30, 'cm')),
        capabilityResult(['packageTypes' => ['DIGITAL_STAMP']]),
    ]);

    $max = static fn(string $carrier, string $packageType): ?int => $set->getWeightRangeFor($carrier, $packageType)->getMaxGrams();

    expect($max('postnl', PackageType::MAILBOX_NAME))->toBe(2000)
        ->and($max('postnl', PackageType::PACKAGE_NAME))->toBe(23500)
        ->and($max('postnl', PackageType::PACKAGE_SMALL_NAME))->toBeNull()
        ->and($max('postnl', PackageType::DIGITAL_STAMP_NAME))->toBeNull()
        ->and($max('dpd', PackageType::MAILBOX_NAME))->toBeNull();
});

it('reports the weight minimum in grams, each bound converted with its own unit', function () {
    // Acceptance answers like this: the minimum in g, the maximum in kg.
    $weight = static fn(array $min): array => [
        'physicalProperties' => ['weight' => ['min' => $min, 'max' => ['value' => 2, 'unit' => 'kg']]],
    ];

    $set = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['MAILBOX']] + $weight(['value' => 50, 'unit' => 'g'])),
        capabilityResult(['packageTypes' => ['MAILBOX']] + $weight(['value' => 0.02, 'unit' => 'kg'])),
        capabilityResult(['packageTypes' => ['MAILBOX']] + $weight(['value' => 30, 'unit' => 'g'])),
        capabilityResult(['packageTypes' => ['SMALL_PACKAGE']] + $weight(['value' => 0.0035, 'unit' => 'kg'])),
    ]);

    $range = $set->getWeightRangeFor('postnl', PackageType::MAILBOX_NAME);

    expect($range->getMinGrams())->toBe(20)
        ->and($range->getMaxGrams())->toBe(2000)
        ->and($set->getWeightRangeFor('postnl', PackageType::PACKAGE_SMALL_NAME)->getMinGrams())->toBe(4);
});

it('reports no weight bounds when permissive or from contract definitions', function () {
    $permissive = CapabilitySet::permissive()->getWeightRangeFor('postnl', PackageType::MAILBOX_NAME);
    $contract   = CapabilitySet::fromContractDefinitionItems([contractDefinitionItem()])
        ->getWeightRangeFor('postnl', PackageType::MAILBOX_NAME);

    expect([$permissive->getMinGrams(), $permissive->getMaxGrams()])->toBe([null, null])
        ->and([$contract->getMinGrams(), $contract->getMaxGrams()])->toBe([null, null]);
});

it('survives a result missing every key it reads', function () {
    $set = CapabilitySet::fromApiResults([[], ['carrier' => 'POSTNL'], ['options' => 'not-an-array']]);

    expect($set->carriers())->toBe(['postnl'])
        ->and($set->packageTypesFor('postnl'))->toBe([])
        ->and($set->colloMaxFor('postnl'))->toBeNull()
        ->and($set->hasOption('postnl', null, ShipmentOption::SIGNATURE))->toBeFalse();
});

it('offers everything when permissive, which is not the same as an empty response', function () {
    $permissive = CapabilitySet::permissive();
    $empty      = CapabilitySet::fromApiResults([]);

    expect($permissive->isPermissive())->toBeTrue()
        ->and($permissive->hasOption('dpd', PackageType::PALLET_NAME, ShipmentOption::AGE_CHECK))->toBeTrue()
        ->and($permissive->colloMaxFor('dpd'))->toBeNull()
        ->and($empty->isPermissive())->toBeFalse()
        ->and($empty->hasOption('dpd', null, ShipmentOption::AGE_CHECK))->toBeFalse();
});

it('skips and logs only the entry that does not read, and keeps the others', function () {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('notice')->once()->with(Mockery::pattern('/entry 0 skipped/'));

    $set = CapabilitySet::fromApiResults([
        capabilityResult(['carrier' => 'DPD', 'packageTypes' => 'PACKAGE']),
        capabilityResult(),
    ]);

    expect($set->carriers())->toBe(['postnl']);
});
