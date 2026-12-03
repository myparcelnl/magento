<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

it('translates v2 names to the module vocabulary', function () {
    $set = CapabilitySet::fromApiResults([capabilityResult()]);

    expect($set->carriers())->toBe([Carrier::POSTNL])
        ->and($set->packageTypesFor(Carrier::POSTNL))->toBe([
            PackageType::PACKAGE_NAME,
            PackageType::MAILBOX_NAME,
            PackageType::DIGITAL_STAMP_NAME,
            PackageType::PACKAGE_SMALL_NAME,
        ])
        ->and($set->deliveryTypesFor(Carrier::POSTNL))->toContain(DeliveryType::EVENING_NAME)
        ->and($set->optionsFor(Carrier::POSTNL))->toContain(ShipmentOption::SIGNATURE);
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

    expect($set->hasOption(Carrier::POSTNL, PackageType::PACKAGE_NAME, ShipmentOption::AGE_CHECK))->toBeTrue()
        ->and($set->hasOption(Carrier::POSTNL, PackageType::MAILBOX_NAME, ShipmentOption::AGE_CHECK))->toBeFalse()
        ->and($set->hasOption(Carrier::POSTNL, PackageType::MAILBOX_NAME, ShipmentOption::PRIORITY_DELIVERY))->toBeTrue()
        ->and($set->hasOption(Carrier::POSTNL, null, ShipmentOption::PRIORITY_DELIVERY))->toBeTrue();
});

it('offers a list of options only when the package type has every one of them', function () {
    $set = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE'], 'options' => ['requiresSignature' => [], 'requiresAgeVerification' => []]]),
    ]);

    expect($set->hasEveryOption(Carrier::POSTNL, PackageType::PACKAGE_NAME, [ShipmentOption::SIGNATURE, ShipmentOption::AGE_CHECK]))->toBeTrue()
        ->and($set->hasEveryOption(Carrier::POSTNL, PackageType::PACKAGE_NAME, [ShipmentOption::SIGNATURE, ShipmentOption::ONLY_RECIPIENT]))->toBeFalse()
        ->and($set->hasEveryOption(Carrier::POSTNL, PackageType::PACKAGE_NAME, []))->toBeTrue()
        ->and(CapabilitySet::permissive()->hasEveryOption(Carrier::DPD, PackageType::MAILBOX_NAME, [ShipmentOption::AGE_CHECK]))->toBeTrue();
});

it('answers nothing for a carrier the account has no contract for', function () {
    $set = CapabilitySet::fromApiResults([capabilityResult()]);

    expect($set->carriers())->not->toContain(Carrier::DPD)
        ->and($set->packageTypesFor(Carrier::DPD))->toBe([])
        ->and($set->hasOption(Carrier::DPD, null, ShipmentOption::SIGNATURE))->toBeFalse();
});

it('keeps a contracted carrier without module settings out of the configured carriers', function () {
    $set = CapabilitySet::fromApiResults([capabilityResult(), capabilityResult(['carrier' => 'FUTURE_CARRIER'])]);

    expect($set->carriers())->toBe([Carrier::POSTNL, 'futurecarrier'])
        ->and($set->configuredCarriers())->toBe([Carrier::POSTNL]);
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
        ->and($set->packageTypesFor(Carrier::POSTNL))->toBe([PackageType::PACKAGE_NAME])
        ->and($set->optionsFor(Carrier::POSTNL))->toBe([ShipmentOption::SIGNATURE]);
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

    expect($set->optionsFor(Carrier::POSTNL))->toEqualCanonicalizing([ShipmentOption::SIGNATURE, 'extra_assurance']);
});

it('names a carrier it has no settings for, and still reports it', function () {
    $set = CapabilitySet::fromApiResults([capabilityResult(['carrier' => 'HOOPLA'])]);

    expect($set->carriers())->toBe(['hoopla'])
        ->and($set->unknownValues()['carrier'])->toBe(['HOOPLA']);
});

it('reads an option value verbatim, so insurance bounds survive', function () {
    $set = CapabilitySet::fromApiResults([capabilityResult()]);

    $insurance = $set->optionValue(Carrier::POSTNL, PackageType::PACKAGE_NAME, ShipmentOption::INSURANCE);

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

    expect($set->colloMaxFor(Carrier::POSTNL, PackageType::PACKAGE_NAME))->toBe(10)
        ->and($set->colloMaxFor(Carrier::POSTNL, PackageType::MAILBOX_NAME))->toBe(1);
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

    expect($max(Carrier::POSTNL, PackageType::MAILBOX_NAME))->toBe(2000)
        ->and($max(Carrier::POSTNL, PackageType::PACKAGE_NAME))->toBe(23500)
        ->and($max(Carrier::POSTNL, PackageType::PACKAGE_SMALL_NAME))->toBeNull()
        ->and($max(Carrier::POSTNL, PackageType::DIGITAL_STAMP_NAME))->toBeNull()
        ->and($max(Carrier::DPD, PackageType::MAILBOX_NAME))->toBeNull();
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

    $range = $set->getWeightRangeFor(Carrier::POSTNL, PackageType::MAILBOX_NAME);

    expect($range->getMinGrams())->toBe(20)
        ->and($range->getMaxGrams())->toBe(2000)
        ->and($set->getWeightRangeFor(Carrier::POSTNL, PackageType::PACKAGE_SMALL_NAME)->getMinGrams())->toBe(4);
});

it('reports no weight bounds when permissive or from contract definitions', function () {
    $permissive = CapabilitySet::permissive()->getWeightRangeFor(Carrier::POSTNL, PackageType::MAILBOX_NAME);
    $contract   = CapabilitySet::fromContractDefinitionItems([contractDefinitionItem()])
        ->getWeightRangeFor(Carrier::POSTNL, PackageType::MAILBOX_NAME);

    expect([$permissive->getMinGrams(), $permissive->getMaxGrams()])->toBe([null, null])
        ->and([$contract->getMinGrams(), $contract->getMaxGrams()])->toBe([null, null]);
});

it('survives a result missing every key it reads', function () {
    $set = CapabilitySet::fromApiResults([[], ['carrier' => 'POSTNL'], ['options' => 'not-an-array']]);

    expect($set->carriers())->toBe([Carrier::POSTNL])
        ->and($set->packageTypesFor(Carrier::POSTNL))->toBe([])
        ->and($set->colloMaxFor(Carrier::POSTNL))->toBeNull()
        ->and($set->hasOption(Carrier::POSTNL, null, ShipmentOption::SIGNATURE))->toBeFalse();
});

it('offers everything when permissive, which is not the same as an empty response', function () {
    $permissive = CapabilitySet::permissive();
    $empty      = CapabilitySet::fromApiResults([]);

    expect($permissive->isPermissive())->toBeTrue()
        ->and($permissive->hasOption(Carrier::DPD, PackageType::PALLET_NAME, ShipmentOption::AGE_CHECK))->toBeTrue()
        ->and($permissive->colloMaxFor(Carrier::DPD))->toBeNull()
        ->and($empty->isPermissive())->toBeFalse()
        ->and($empty->hasOption(Carrier::DPD, null, ShipmentOption::AGE_CHECK))->toBeFalse();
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
