<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\ShipmentOptions\ShipmentOptionsForm;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\ShipmentOptions\LabelAmount;

// capabilityResult() lives in Tests/Helpers/CapabilitiesFixtures.php,
// createShipmentOptionsFormWith() in Tests/Helpers/ShipmentOptionsFormMocks.php.

function postnlAndDpdCapabilities(): CapabilitySet
{
    return CapabilitySet::fromApiResults([
        capabilityResult(),
        capabilityResult([
            'carrier'      => 'DPD',
            'packageTypes' => ['PACKAGE'],
            'options'      => ['requiresSignature' => []],
            'collo'        => ['max' => 1],
        ]),
    ]);
}

it('offers only the carriers the account has a contract for', function () {
    $block = createShipmentOptionsFormWith(postnlAndDpdCapabilities());

    expect(formCarrierNames($block))->toBe(['postnl', 'dpd'])
        ->and(formCarrierNames($block))->not->toContain('trunkrs');
});

it('keeps the carriers in the order capabilities report them', function () {
    $reversed = CapabilitySet::fromApiResults([
        capabilityResult(['carrier' => 'TRUNKRS', 'packageTypes' => ['PACKAGE']]),
        capabilityResult(),
    ]);

    expect(formCarrierNames(createShipmentOptionsFormWith($reversed)))->toBe(['trunkrs', 'postnl']);
});

it('offers a reported carrier the SDK knows, and ignores one it does not', function () {
    // CHEAP_CARGO and UPS_EXPRESS_SAVER are real: a live account returned both.
    $set = CapabilitySet::fromApiResults([
        capabilityResult(),
        capabilityResult(['carrier' => 'CHEAP_CARGO', 'packageTypes' => ['PALLET']]),
        capabilityResult(['carrier' => 'UPS_EXPRESS_SAVER']),
        capabilityResult(['carrier' => 'HOOPLA']),
    ]);

    expect(formCarrierNames(createShipmentOptionsFormWith($set)))->toBe(['postnl', 'cheapcargo', 'upsexpresssaver'])
        ->and($set->unknownValues()['carrier'])->toBe(['HOOPLA']);
});

it('falls back to the exportable carriers of the stored contract when capabilities could not be reached', function () {
    // The live lookup answers permissive on any API failure. The settings form reads the same stored
    // contract, so the two forms agree and a blip does not block label creation. The checkout has no
    // such fallback: it offers no carrier until capabilities answer.
    $block = createShipmentOptionsFormWith(CapabilitySet::permissive(), [], ['DPD', 'HOOPLA', 'POSTNL']);

    expect(formCarrierNames($block))->toBe(['dpd', 'postnl'])
        ->and($block->hasUnverifiedCapabilities())->toBeTrue();
});

it('offers no carrier when neither capabilities nor the stored contract could be read', function () {
    // The form's own warning says why; the module lists no carrier to fall back on.
    expect(createShipmentOptionsFormWith(CapabilitySet::permissive())->getFormCarriers())->toBe([]);
});

it('offers the package types the account reports for that carrier', function () {
    $block = createShipmentOptionsFormWith(postnlAndDpdCapabilities());

    expect(formPackageTypeNames($block, 'postnl'))->toBe([
        PackageType::PACKAGE_NAME,
        PackageType::MAILBOX_NAME,
        PackageType::DIGITAL_STAMP_NAME,
        PackageType::PACKAGE_SMALL_NAME,
    ])
        ->and(formPackageTypeNames($block, 'dpd'))->toBe([PackageType::PACKAGE_NAME]);
});

it('offers the package types that have a title when capabilities could not be reached', function () {
    $block = createShipmentOptionsFormWith(CapabilitySet::permissive(), [], ['POSTNL']);

    // The types in PackageType::TITLES, not every type the module knows, so pallet and envelope
    // stay off a form they never appeared on.
    expect(formPackageTypeNames($block, 'postnl'))->toBe([
        PackageType::PACKAGE_NAME,
        PackageType::MAILBOX_NAME,
        PackageType::LETTER_NAME,
        PackageType::DIGITAL_STAMP_NAME,
        PackageType::PACKAGE_SMALL_NAME,
    ])
        ->and(formPackageTypeNames($block, 'postnl'))->not->toContain(PackageType::PALLET_NAME);
});

it('renders only package types with an id, so the form can submit each one', function () {
    $set = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE', 'HOVERCRAFT']]),
    ]);

    expect(formPackageTypeNames(createShipmentOptionsFormWith($set), 'postnl'))->toBe([PackageType::PACKAGE_NAME]);
});

it('renders the options the account reports, insurance excluded', function () {
    $block = createShipmentOptionsFormWith(postnlAndDpdCapabilities());

    expect(formPackageType($block, 'postnl', PackageType::PACKAGE_NAME)['options'])
        ->toContain(ShipmentOption::SIGNATURE)
        ->toContain(ShipmentOption::ONLY_RECIPIENT)
        ->not->toContain(ShipmentOption::INSURANCE)
        ->and(formPackageType($block, 'dpd', PackageType::PACKAGE_NAME)['options'])
        ->toBe([ShipmentOption::SIGNATURE]);
});

it('renders an option only capabilities name, under a label read from its name', function () {
    $block = createShipmentOptionsFormWith(CapabilitySet::fromApiResults([
        capabilityResult(['options' => ['requiresSignature' => [], 'noTracking' => []]]),
    ]));

    expect(formPackageType($block, 'postnl', PackageType::PACKAGE_NAME)['options'])
        ->toBe([ShipmentOption::SIGNATURE, 'no_tracking'])
        ->and($block->labelFor('no_tracking'))->toBe('No tracking')
        ->and($block->labelFor(ShipmentOption::SIGNATURE))->toBe('Signature on receipt');
});

it('drops receipt code from a non-standard delivery even when the account has it', function () {
    $withReceiptCode = CapabilitySet::fromApiResults([
        capabilityResult(['options' => ['requiresReceiptCode' => [], 'requiresSignature' => []]]),
    ]);

    $standard = createShipmentOptionsFormWith($withReceiptCode);
    $evening  = createShipmentOptionsFormWith($withReceiptCode, [
        'deliveryOptions' => json_encode(['deliveryType' => 'evening']),
    ]);

    expect(formPackageType($standard, 'postnl', PackageType::PACKAGE_NAME)['options'])
        ->toContain(ShipmentOption::RECEIPT_CODE)
        ->and(formPackageType($evening, 'postnl', PackageType::PACKAGE_NAME)['options'])
        ->not->toContain(ShipmentOption::RECEIPT_CODE)
        ->toContain(ShipmentOption::SIGNATURE);
});

it('offers the form its usual options when capabilities could not be reached', function () {
    $block = createShipmentOptionsFormWith(CapabilitySet::permissive(), [], ['POSTNL']);

    expect(formPackageType($block, 'postnl', PackageType::PACKAGE_NAME)['options'])
        ->toBe(array_values(array_filter(
            ShipmentOption::having('toggle'),
            static fn (string $o): bool => ShipmentOption::INSURANCE !== $o
        )));
});

it('shows the insurance selector only where the account has insurance', function () {
    $noInsurance = CapabilitySet::fromApiResults([
        capabilityResult(['options' => ['requiresSignature' => []]]),
    ]);

    $permissive = createShipmentOptionsFormWith(CapabilitySet::permissive(), [], ['DPD']);

    expect(formPackageType(createShipmentOptionsFormWith(postnlAndDpdCapabilities()), 'postnl', PackageType::PACKAGE_NAME)['insurance'])
        ->not->toBeNull()
        ->and(formPackageType(createShipmentOptionsFormWith($noInsurance), 'postnl', PackageType::PACKAGE_NAME)['insurance'])
        ->toBeNull()
        ->and(formPackageType($permissive, 'dpd', PackageType::PACKAGE_NAME)['insurance'])->not->toBeNull();
});

it('offers the contract range as the field bounds, not a list of tiers', function () {
    $block = createShipmentOptionsFormWith(CapabilitySet::fromApiResults([capabilityResult()]));

    $insurance = null;

    foreach ($block->getFormCarriers() as $carrier) {
        foreach ($carrier['packageTypes'] as $packageType) {
            if (PackageType::PACKAGE_NAME === $packageType['name']) {
                $insurance = $packageType['insurance'];
            }
        }
    }

    expect($insurance)->toBe([
        'default' => 0,
        'max'     => 5000,
        'floor'   => 0,
        'note'    => 'Your contract allows € 0 to € 5000. Enter 0 to switch insurance off.',
    ]);
});

it('leaves the field unbounded when the account named no insurance bounds', function () {
    $withoutBounds = CapabilitySet::fromApiResults([
        capabilityResult(['options' => ['insurance' => ['isRequired' => false]]]),
    ]);

    $block     = createShipmentOptionsFormWith($withoutBounds);
    $insurance = null;

    foreach ($block->getFormCarriers() as $carrier) {
        foreach ($carrier['packageTypes'] as $packageType) {
            if (PackageType::PACKAGE_NAME === $packageType['name']) {
                $insurance = $packageType['insurance'];
            }
        }
    }

    expect($insurance)->toBe([
        'default' => 0,
        'max'     => null,
        'floor'   => 0,
        'note'    => null,
    ]);
});

it('floors the form at the minimum when the contract requires insurance', function () {
    $required = CapabilitySet::fromApiResults([
        capabilityResult(['options' => capabilityOptions(['insurance' => [
            'isRequired' => true,
            'min'        => ['amount' => 10000],
            'max'        => ['amount' => 250000],
        ]])]),
    ]);

    $block     = createShipmentOptionsFormWith($required);
    $insurance = null;

    foreach ($block->getFormCarriers() as $carrier) {
        foreach ($carrier['packageTypes'] as $packageType) {
            if (PackageType::PACKAGE_NAME === $packageType['name']) {
                $insurance = $packageType['insurance'];
            }
        }
    }

    expect($insurance['floor'])->toBe(100)
        ->and($insurance['note'])->toContain('Insurance is required for this carrier');
});

it('asks nothing for an order with no shipping address rather than inventing a country', function () {
    // Nothing seeded, and the provider behind the lookup refuses every call: an order with a
    // country would reach it and fail, and that is the assertion.
    $block = createShipmentOptionsFormWith([], ['getShippingAddress' => null]);

    expect($block->getFormCarriers())->toBe([]);
});

it('asks per package type, so a mailbox does not inherit a package\'s options', function () {
    // The bug this pins: a package-type-agnostic response groups every package type of a carrier
    // into one result carrying the union of their options. Read as a matrix it says a mailbox may
    // be oversized and insured. It must be asked about on its own.
    $broadSuperset = CapabilitySet::fromApiResults([
        capabilityResult([
            'packageTypes' => ['PACKAGE', 'MAILBOX'],
            'options'      => [
                'requiresSignature'     => [],
                'recipientOnlyDelivery' => [],
                'oversizedPackage'      => [],
                'insurance'             => [],
            ],
            'collo'        => ['max' => 20],
        ]),
    ]);

    $mailboxOnly = CapabilitySet::fromApiResults([
        capabilityResult([
            'packageTypes' => ['MAILBOX'],
            'options'      => ['priorityDelivery' => []],
            'collo'        => ['max' => 1],
        ]),
    ]);

    $block = createShipmentOptionsFormWith([
        ''                            => $broadSuperset,
        PackageType::PACKAGE_NAME     => $broadSuperset,
        PackageType::MAILBOX_NAME     => $mailboxOnly,
    ]);

    $mailbox = formPackageType($block, 'postnl', PackageType::MAILBOX_NAME);
    $package = formPackageType($block, 'postnl', PackageType::PACKAGE_NAME);

    expect($mailbox['options'])->toBe([ShipmentOption::PRIORITY_DELIVERY])
        ->and($mailbox['insurance'])->toBeNull()
        ->and($package['options'])->toContain(ShipmentOption::LARGE_FORMAT)
        ->and($package['insurance'])->not->toBeNull();
});

it('still takes the carrier and package type lists from the broad answer', function () {
    // The broad call is the only one that can enumerate; a narrowed response only ever names the
    // package type it was asked about.
    $broad = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE', 'MAILBOX']]),
    ]);

    $block = createShipmentOptionsFormWith([
        ''                        => $broad,
        PackageType::PACKAGE_NAME => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE']])]),
        PackageType::MAILBOX_NAME => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['MAILBOX']])]),
    ]);

    expect(formCarrierNames($block))->toBe(['postnl'])
        ->and(formPackageTypeNames($block, 'postnl'))
        ->toBe([PackageType::PACKAGE_NAME, PackageType::MAILBOX_NAME]);
});

it('gives every package type the label maximum of its carrier', function () {
    $block  = createShipmentOptionsFormWith(CapabilitySet::fromApiResults([
        capabilityResult(['collo' => ['max' => 20]]),
        capabilityResult(['carrier' => 'DPD', 'packageTypes' => ['PACKAGE'], 'collo' => ['max' => 1]]),
    ]));
    $maxima = [];

    foreach ($block->getFormCarriers() as $carrier) {
        foreach ($carrier['packageTypes'] as $packageType) {
            $maxima[$carrier['name'] . '|' . $packageType['name']] = $packageType['labelAmountMax'];
        }
    }

    expect($maxima['postnl|' . PackageType::PACKAGE_NAME])->toBe(20)
        ->and($maxima['dpd|' . PackageType::PACKAGE_NAME])->toBe(LabelAmount::MAX_SEPARATE_LABELS);
});

it('lists label amounts up to the highest maximum of any package type', function () {
    $block = createShipmentOptionsFormWith(CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE', 'MAILBOX'], 'collo' => ['max' => 20]]),
    ]));

    // The first package type has the highest maximum: an array union would drop it.
    expect($block->findHighestLabelAmount([
        ['packageTypes' => [['labelAmountMax' => 30], ['labelAmountMax' => 5]]],
    ]))->toBe(30)
        ->and($block->findHighestLabelAmount($block->getFormCarriers()))->toBe(20);
});

it('keeps the stored label amount in the list when it is above every maximum', function () {
    $block = createShipmentOptionsFormWith(CapabilitySet::permissive(), [
        'deliveryOptions' => json_encode(['carrier' => 'postnl', 'deliveryType' => 'standard', 'labelAmount' => 15]),
    ]);

    expect($block->findHighestLabelAmount($block->getFormCarriers()))->toBe(15);
});

it('lists label amounts up to the limit for separate shipments in bulk', function () {
    $block = createShipmentOptionsFormWith(CapabilitySet::fromApiResults([capabilityResult(['collo' => ['max' => 20]])]), [], [], null, null, true);

    expect($block->findHighestLabelAmount([['packageTypes' => [['labelAmountMax' => 20]]]]))
        ->toBe(LabelAmount::MAX_SEPARATE_LABELS);
});

it('lists the package types and options of the contract for the bulk form', function () {
    $block    = createShipmentOptionsFormWith(CapabilitySet::permissive(), [], ['POSTNL'], null, null, true);
    $carriers = $block->getFormCarriers();

    expect(array_keys($block->getBulkPackageTypes($carriers)))->toBe([
        PackageType::PACKAGE_NAME,
        PackageType::MAILBOX_NAME,
        PackageType::DIGITAL_STAMP_NAME,
        PackageType::PACKAGE_SMALL_NAME,
    ])
        ->and($block->getBulkPackageTypes($carriers)[PackageType::PACKAGE_NAME])->toBe('Package')
        ->and($block->getBulkOptions($carriers))->toHaveKey(ShipmentOption::SIGNATURE)
        ->and($block->getBulkOptions($carriers))->not->toHaveKey(ShipmentOption::INSURANCE)
        ->and($block->getBulkOptions($carriers)[ShipmentOption::SIGNATURE])->toBe('Signature on receipt');
});
