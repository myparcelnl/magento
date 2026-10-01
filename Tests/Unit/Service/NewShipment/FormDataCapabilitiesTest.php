<?php

declare(strict_types=1);

use MyParcelNL\Magento\Block\Sales\NewShipmentForm;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

/** @return string[] what the form offers when capabilities could not be reached */
function toggleOptionsWithoutInsurance(): array
{
    return array_values(array_filter(
        ShipmentOption::having('toggle'),
        static fn (string $o): bool => ShipmentOption::INSURANCE !== $o
    ));
}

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
    $formData = createFormDataWith(postnlAndDpdCapabilities());

    expect($formData->getCarriers())->toBe(['postnl', 'dpd'])
        ->and($formData->getCarriers())->not->toContain('trunkrs');
});

it('keeps the carriers in the order capabilities report them', function () {
    $reversed = CapabilitySet::fromApiResults([
        capabilityResult(['carrier' => 'TRUNKRS', 'packageTypes' => ['PACKAGE']]),
        capabilityResult(),
    ]);

    expect(createFormDataWith($reversed)->getCarriers())->toBe(['trunkrs', 'postnl']);
});

it('offers a reported carrier the SDK knows, and ignores one it does not', function () {
    // CHEAP_CARGO and UPS_EXPRESS_SAVER are real: a live account returned both.
    $set = CapabilitySet::fromApiResults([
        capabilityResult(),
        capabilityResult(['carrier' => 'CHEAP_CARGO', 'packageTypes' => ['PALLET']]),
        capabilityResult(['carrier' => 'UPS_EXPRESS_SAVER']),
        capabilityResult(['carrier' => 'HOOPLA']),
    ]);

    expect(createFormDataWith($set)->getCarriers())->toBe(['postnl', 'cheapcargo', 'upsexpresssaver'])
        ->and($set->unknownValues()['carrier'])->toBe(['HOOPLA']);
});

it('falls back to the exportable carriers of the stored contract when capabilities could not be reached', function () {
    // The live lookup answers permissive on any API failure. The stored contract is what the checkout
    // and the settings form read, so the three agree and a blip does not block label creation.
    $formData = createFormDataWith(CapabilitySet::permissive(), [], 0, ['DPD', 'HOOPLA', 'POSTNL']);

    expect($formData->getCarriers())->toBe(['dpd', 'postnl'])
        ->and($formData->hasUnverifiedCapabilities())->toBeTrue();
});

it('offers no carrier when neither capabilities nor the stored contract could be read', function () {
    // The form's own warning says why; the module lists no carrier to fall back on.
    expect(createFormDataWith(CapabilitySet::permissive())->getCarriers())->toBe([]);
});

it('offers the package types the account reports for that carrier', function () {
    $formData = createFormDataWith(postnlAndDpdCapabilities());

    expect($formData->getPackageTypes('postnl'))->toBe([
        PackageType::PACKAGE_NAME,
        PackageType::MAILBOX_NAME,
        PackageType::DIGITAL_STAMP_NAME,
        PackageType::PACKAGE_SMALL_NAME,
    ])
        ->and($formData->getPackageTypes('dpd'))->toBe([PackageType::PACKAGE_NAME]);
});

it('degrades to the package types this form has always offered', function () {
    $formData = createFormDataWith(CapabilitySet::permissive());

    // The types in PACKAGE_TYPE_HUMAN_MAP, not every type the module knows, so pallet and envelope
    // stay off a form they never appeared on.
    expect($formData->getPackageTypes('postnl'))->toBe([
        PackageType::PACKAGE_NAME,
        PackageType::MAILBOX_NAME,
        PackageType::LETTER_NAME,
        PackageType::DIGITAL_STAMP_NAME,
        PackageType::PACKAGE_SMALL_NAME,
    ])
        ->and($formData->getPackageTypes('postnl'))->not->toContain(PackageType::PALLET_NAME);
});

it('every package type it offers has an id, so the form can submit it', function () {
    $set = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE', 'HOVERCRAFT']]),
    ]);

    foreach (createFormDataWith($set)->getPackageTypes('postnl') as $name) {
        expect(PackageType::NAMES_IDS_MAP)->toHaveKey($name);
    }
});

it('renders the options the account reports, insurance excluded', function () {
    $formData = createFormDataWith(postnlAndDpdCapabilities());

    expect($formData->getShipmentOptions('postnl', PackageType::PACKAGE_NAME))
        ->toContain(ShipmentOption::SIGNATURE)
        ->toContain(ShipmentOption::ONLY_RECIPIENT)
        ->not->toContain(ShipmentOption::INSURANCE)
        ->and($formData->getShipmentOptions('dpd', PackageType::PACKAGE_NAME))
        ->toBe([ShipmentOption::SIGNATURE]);
});

it('renders an option only capabilities name, under a label read from its name', function () {
    $formData = createFormDataWith(CapabilitySet::fromApiResults([
        capabilityResult(['options' => ['requiresSignature' => [], 'noTracking' => []]]),
    ]));

    expect($formData->getShipmentOptions('postnl', PackageType::PACKAGE_NAME))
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

    expect($standard->getShipmentOptions('postnl', PackageType::PACKAGE_NAME))
        ->toContain(ShipmentOption::RECEIPT_CODE)
        ->and($evening->getShipmentOptions('postnl', PackageType::PACKAGE_NAME))
        ->not->toContain(ShipmentOption::RECEIPT_CODE)
        ->toContain(ShipmentOption::SIGNATURE);
});

it('offers the form its usual options when capabilities could not be reached', function () {
    $formData = createFormDataWith(CapabilitySet::permissive());

    expect($formData->getShipmentOptions('postnl', PackageType::PACKAGE_NAME))
        ->toBe(toggleOptionsWithoutInsurance());
});

it('shows the insurance selector only where the account has insurance', function () {
    $noInsurance = CapabilitySet::fromApiResults([
        capabilityResult(['options' => ['requiresSignature' => []]]),
    ]);

    expect(createFormDataWith(postnlAndDpdCapabilities())
        ->hasInsurance('postnl', PackageType::PACKAGE_NAME))->toBeTrue()
        ->and(createFormDataWith($noInsurance)
            ->hasInsurance('postnl', PackageType::PACKAGE_NAME))->toBeFalse()
        ->and(createFormDataWith(CapabilitySet::permissive())
            ->hasInsurance('dpd', PackageType::PALLET_NAME))->toBeTrue();
});

it('offers the contract range as the field bounds, not a list of tiers', function () {
    $insurance = packageInsuranceField(createFormDataWith(CapabilitySet::fromApiResults([capabilityResult()])));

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

    expect(packageInsuranceField(createFormDataWith($withoutBounds)))->toBe([
        'default' => 0,
        'max'     => null,
        'floor'   => 0,
        'note'    => null,
    ]);
});

it('floors the form at the minimum when the contract requires insurance', function () {
    $required = CapabilitySet::fromApiResults([
        capabilityResult(['options' => capabilityOptions(['insurance' => insuranceBounds(10000, 250000, true)])]),
    ]);

    $insurance = packageInsuranceField(createFormDataWith($required));

    expect($insurance['floor'])->toBe(100)
        ->and($insurance['note'])->toContain('Insurance is required for this carrier');
});

it('asks nothing for an order with no shipping address rather than inventing a country', function () {
    // Nothing seeded, and the provider behind the lookup refuses every call: an order with a
    // country would reach it and fail, and that is the assertion.
    $formData = createFormDataWith([], ['getShippingAddress' => null]);

    expect($formData->getCountry())->toBe('')
        ->and($formData->getCarriers())->toBe([]);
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

    expect($formData->getShipmentOptions('postnl', PackageType::MAILBOX_NAME))
        ->toBe([ShipmentOption::PRIORITY_DELIVERY])
        ->and($formData->hasInsurance('postnl', PackageType::MAILBOX_NAME))->toBeFalse()
        ->and($formData->getShipmentOptions('postnl', PackageType::PACKAGE_NAME))
        ->toContain(ShipmentOption::LARGE_FORMAT)
        ->and($formData->hasInsurance('postnl', PackageType::PACKAGE_NAME))->toBeTrue();
});

it('still takes the carrier and package type lists from the broad answer', function () {
    // The broad call is the only one that can enumerate; a narrowed response only ever names the
    // package type it was asked about.
    $broad = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE', 'MAILBOX']]),
    ]);

    $formData = createFormDataWith(['' => $broad]);

    expect($formData->getCarriers())->toBe(['postnl'])
        ->and($formData->getPackageTypes('postnl'))
        ->toBe([PackageType::PACKAGE_NAME, PackageType::MAILBOX_NAME]);
});

it('falls back to the permissive set for a package type it cannot express as a v2 name', function () {
    $formData = createFormDataWith(['' => CapabilitySet::fromApiResults([capabilityResult()])]);

    // 'hovercraft' has no v2 name, so no request can be built for it.
    expect($formData->getShipmentOptions('postnl', 'hovercraft'))
        ->toBe(toggleOptionsWithoutInsurance());
});
