<?php

declare(strict_types=1);

use MyParcelNL\Magento\Block\Sales\NewShipmentForm;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

/** @return string[] what the form offers when capabilities could not be reached */
function getToggleOptionsWithoutInsurance(): array
{
    return array_values(array_filter(
        ShipmentOption::having('toggle'),
        static fn (string $option): bool => ShipmentOption::INSURANCE !== $option
    ));
}

function createPostnlAndDpdCapabilities(): CapabilitySet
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
    $formData = createFormDataWith(createPostnlAndDpdCapabilities());

    expect(getFormCarrierNames($formData))->toBe(['postnl', 'dpd']);
});

it('keeps the carriers in the order capabilities report them', function () {
    $reversed = CapabilitySet::fromApiResults([
        capabilityResult(['carrier' => 'TRUNKRS', 'packageTypes' => ['PACKAGE']]),
        capabilityResult(),
    ]);

    expect(getFormCarrierNames(createFormDataWith($reversed)))->toBe(['trunkrs', 'postnl']);
});

it('offers a reported carrier the SDK knows, and ignores one it does not', function () {
    // CHEAP_CARGO and UPS_EXPRESS_SAVER are real: a live account returned both.
    $set = CapabilitySet::fromApiResults([
        capabilityResult(),
        capabilityResult(['carrier' => 'CHEAP_CARGO', 'packageTypes' => ['PALLET']]),
        capabilityResult(['carrier' => 'UPS_EXPRESS_SAVER']),
        capabilityResult(['carrier' => 'HOOPLA']),
    ]);

    expect(getFormCarrierNames(createFormDataWith($set)))->toBe(['postnl', 'cheapcargo', 'upsexpresssaver'])
        ->and($set->unknownValues()['carrier'])->toBe(['HOOPLA']);
});

it('falls back to the exportable carriers of the stored contract when capabilities could not be reached', function () {
    // The live lookup answers permissive on any API failure. The settings form reads the same stored
    // contract, so the two forms agree and a blip does not block label creation. The checkout has no
    // such fallback: it offers no carrier until capabilities answer.
    $formData = createFormDataWith(CapabilitySet::permissive(), [], 0, 0, 0, ['DPD', 'HOOPLA', 'POSTNL']);

    expect(getFormCarrierNames($formData))->toBe(['dpd', 'postnl'])
        ->and($formData->hasUnverifiedCapabilities())->toBeTrue();
});

it('offers no carrier when neither capabilities nor the stored contract could be read', function () {
    // The form's own warning says why; the module lists no carrier to fall back on.
    expect(getFormCarrierNames(createFormDataWith(CapabilitySet::permissive())))->toBe([]);
});

it('offers the package types the account reports for that carrier', function () {
    $formData = createFormDataWith(createPostnlAndDpdCapabilities());

    expect(getFormPackageTypeNames($formData, 'postnl'))->toBe([
        PackageType::PACKAGE_NAME,
        PackageType::MAILBOX_NAME,
        PackageType::DIGITAL_STAMP_NAME,
        PackageType::PACKAGE_SMALL_NAME,
    ])
        ->and(getFormPackageTypeNames($formData, 'dpd'))->toBe([PackageType::PACKAGE_NAME]);
});

it('offers the package types that have a title when capabilities could not be reached', function () {
    $formData = createFormDataWith(CapabilitySet::permissive(), [], 0, 0, 0, ['POSTNL']);

    // Pallet and envelope stay off this form without capabilities.
    expect(getFormPackageTypeNames($formData, 'postnl'))->toBe([
        PackageType::PACKAGE_NAME,
        PackageType::MAILBOX_NAME,
        PackageType::LETTER_NAME,
        PackageType::DIGITAL_STAMP_NAME,
        PackageType::PACKAGE_SMALL_NAME,
    ])
        ->and(getFormPackageTypeNames($formData, 'postnl'))->not->toContain(PackageType::PALLET_NAME);
});

it('offers every known package type the account reports, each with its id', function () {
    $set = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE', 'PALLET', 'HOVERCRAFT']]),
    ]);

    $packageTypes = createFormDataWith($set)->getFormCarriers()[0]['packageTypes'];

    expect(array_column($packageTypes, 'name'))->toBe([PackageType::PACKAGE_NAME, PackageType::PALLET_NAME])
        ->and(array_column($packageTypes, 'id'))->toBe([PackageType::PACKAGE, PackageType::PALLET]);
});

it('renders the options the account reports, insurance excluded', function () {
    $formData = createFormDataWith(createPostnlAndDpdCapabilities());

    expect(getFormOptions($formData, 'postnl', PackageType::PACKAGE_NAME))
        ->toContain(ShipmentOption::SIGNATURE)
        ->toContain(ShipmentOption::ONLY_RECIPIENT)
        ->not->toContain(ShipmentOption::INSURANCE)
        ->and(getFormOptions($formData, 'dpd', PackageType::PACKAGE_NAME))
        ->toBe([ShipmentOption::SIGNATURE]);
});

it('renders an option only capabilities name, under a label read from its name', function () {
    $formData = createFormDataWith(CapabilitySet::fromApiResults([
        capabilityResult(['options' => ['requiresSignature' => [], 'noTracking' => []]]),
    ]));

    expect(getFormOptions($formData, 'postnl', PackageType::PACKAGE_NAME))
        ->toBe([ShipmentOption::SIGNATURE, 'no_tracking'])
        ->and((new NewShipmentForm())->labelFor('no_tracking'))->toBe('No tracking')
        ->and((new NewShipmentForm())->labelFor(ShipmentOption::SIGNATURE))->toBe('Signature on receipt');
});

it('drops receipt code from a non-standard delivery even when the account has it', function () {
    $withReceiptCode = CapabilitySet::fromApiResults([
        capabilityResult(['options' => ['requiresReceiptCode' => [], 'requiresSignature' => []]]),
    ]);

    $standard = createFormDataWith($withReceiptCode);
    $evening  = createFormDataWith($withReceiptCode, [
        'deliveryOptions' => json_encode(['deliveryType' => 'evening']),
    ]);

    expect(getFormOptions($standard, 'postnl', PackageType::PACKAGE_NAME))
        ->toContain(ShipmentOption::RECEIPT_CODE)
        ->and(getFormOptions($evening, 'postnl', PackageType::PACKAGE_NAME))
        ->not->toContain(ShipmentOption::RECEIPT_CODE)
        ->toContain(ShipmentOption::SIGNATURE);
});

it('offers the form its usual options when capabilities could not be reached', function () {
    $formData = createFormDataWith(CapabilitySet::permissive(), [], 0, 0, 0, ['POSTNL']);

    expect(getFormOptions($formData, 'postnl', PackageType::PACKAGE_NAME))
        ->toBe(getToggleOptionsWithoutInsurance());
});

it('shows the insurance selector only where the account has insurance', function () {
    $noInsurance = CapabilitySet::fromApiResults([
        capabilityResult(['options' => ['requiresSignature' => []]]),
    ]);

    $permissive = getFormPackageType(
        createFormDataWith(CapabilitySet::permissive(), [], 0, 0, 0, ['DPD']),
        'dpd',
        PackageType::PACKAGE_NAME
    );

    expect(getPackageInsuranceField(createFormDataWith(createPostnlAndDpdCapabilities())))->not->toBeNull()
        ->and(getPackageInsuranceField(createFormDataWith($noInsurance)))->toBeNull()
        ->and($permissive['insurance'])->not->toBeNull();
});

it('offers the contract range as the field bounds, not a list of tiers', function () {
    $insurance = getPackageInsuranceField(createFormDataWith(CapabilitySet::fromApiResults([capabilityResult()]), [], 0, 0, 250));

    expect($insurance)->toBe([
        'default' => 250,
        'max'     => 5000,
        'floor'   => 0,
        'note'    => 'Your contract allows € 0 to € 5000. Enter 0 to switch insurance off.',
    ]);
});

it('leaves the field unbounded when the account named no insurance bounds', function () {
    $withoutBounds = CapabilitySet::fromApiResults([
        capabilityResult(['options' => ['insurance' => ['isRequired' => false]]]),
    ]);

    expect(getPackageInsuranceField(createFormDataWith($withoutBounds, [], 0, 0, 250)))->toBe([
        'default' => 250,
        'max'     => null,
        'floor'   => 0,
        'note'    => null,
    ]);
});

it('floors the form at the minimum when the contract requires insurance', function () {
    $required = CapabilitySet::fromApiResults([
        capabilityResult(['options' => capabilityOptions(['insurance' => insuranceBounds(10000, 250000, true)])]),
    ]);

    $insurance = getPackageInsuranceField(createFormDataWith($required));

    expect($insurance['floor'])->toBe(100)
        ->and($insurance['note'])->toContain('Insurance is required for this carrier');
});

it('asks nothing for an order with no shipping address rather than inventing a country', function () {
    // Nothing seeded, and the provider behind the lookup refuses every call: an order with a
    // country would reach it and fail, and that is the assertion.
    $formData = createFormDataWith([], ['getShippingAddress' => null]);

    expect(getFormCarrierNames($formData))->toBe([]);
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

    $formData = createFormDataWith([
        ''                            => $broadSuperset,
        PackageType::PACKAGE_NAME     => $broadSuperset,
        PackageType::MAILBOX_NAME     => $mailboxOnly,
    ]);

    expect(getFormOptions($formData, 'postnl', PackageType::MAILBOX_NAME))
        ->toBe([ShipmentOption::PRIORITY_DELIVERY])
        ->and(getFormPackageType($formData, 'postnl', PackageType::MAILBOX_NAME)['insurance'])->toBeNull()
        ->and(getFormOptions($formData, 'postnl', PackageType::PACKAGE_NAME))
        ->toContain(ShipmentOption::LARGE_FORMAT)
        ->and(getPackageInsuranceField($formData))->not->toBeNull();
});

it('still takes the carrier and package type lists from the broad answer', function () {
    // The broad call is the only one that can enumerate; a narrowed response only ever names the
    // package type it was asked about.
    $broad = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE', 'MAILBOX']]),
    ]);

    $mailboxOnly = CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['MAILBOX']])]);

    $formData = createFormDataWith([
        ''                        => $broad,
        PackageType::PACKAGE_NAME => $mailboxOnly,
        PackageType::MAILBOX_NAME => $mailboxOnly,
    ]);

    expect(getFormCarrierNames($formData))->toBe(['postnl'])
        ->and(getFormPackageTypeNames($formData, 'postnl'))
        ->toBe([PackageType::PACKAGE_NAME, PackageType::MAILBOX_NAME]);
});
