<?php

declare(strict_types=1);

use MyParcelNL\Magento\Block\Sales\NewShipmentForm;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\Config;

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

    expect(getFormCarrierNames($formData))->toBe([Carrier::POSTNL, Carrier::DPD]);
});

it('keeps the carriers in configuration order, not response order', function () {
    $reversed = CapabilitySet::fromApiResults([
        capabilityResult(['carrier' => 'TRUNKRS', 'packageTypes' => ['PACKAGE']]),
        capabilityResult(),
    ]);

    $configured = array_keys(Config::CARRIERS_XML_PATH_MAP);

    $carrierNames = getFormCarrierNames(createFormDataWith($reversed));

    expect(array_search(Carrier::POSTNL, $carrierNames, true))
        ->toBeLessThan(array_search(Carrier::TRUNKRS, $carrierNames, true))
        ->and(array_search(Carrier::POSTNL, $configured, true))
        ->toBeLessThan(array_search(Carrier::TRUNKRS, $configured, true));
});

it('ignores a reported carrier the module has no settings for', function () {
    // CHEAP_CARGO and UPS_EXPRESS_SAVER are real: a live account returned both.
    $set = CapabilitySet::fromApiResults([
        capabilityResult(),
        capabilityResult(['carrier' => 'CHEAP_CARGO', 'packageTypes' => ['PALLET']]),
        capabilityResult(['carrier' => 'UPS_EXPRESS_SAVER']),
    ]);

    // The SDK knows both, so neither is an unknown value: the module only has no settings for them.
    expect(getFormCarrierNames(createFormDataWith($set)))->toBe([Carrier::POSTNL])
        ->and($set->unknownValues()['carrier'])->toBe([]);
});

it('offers every configured carrier when capabilities could not be reached', function () {
    $formData = createFormDataWith(CapabilitySet::permissive());

    expect(getFormCarrierNames($formData))->toBe(array_keys(Config::CARRIERS_XML_PATH_MAP));
});

it('offers the package types the account reports for that carrier', function () {
    $formData = createFormDataWith(createPostnlAndDpdCapabilities());

    expect(getFormPackageTypeNames($formData, Carrier::POSTNL))->toBe([
        PackageType::PACKAGE_NAME,
        PackageType::MAILBOX_NAME,
        PackageType::DIGITAL_STAMP_NAME,
        PackageType::PACKAGE_SMALL_NAME,
    ])
        ->and(getFormPackageTypeNames($formData, Carrier::DPD))->toBe([PackageType::PACKAGE_NAME]);
});

it('offers the package types that have a title when capabilities could not be reached', function () {
    $formData = createFormDataWith(CapabilitySet::permissive());

    // Pallet and envelope stay off this form without capabilities.
    expect(getFormPackageTypeNames($formData, Carrier::POSTNL))->toBe([
        PackageType::PACKAGE_NAME,
        PackageType::MAILBOX_NAME,
        PackageType::LETTER_NAME,
        PackageType::DIGITAL_STAMP_NAME,
        PackageType::PACKAGE_SMALL_NAME,
    ])
        ->and(getFormPackageTypeNames($formData, Carrier::POSTNL))->not->toContain(PackageType::PALLET_NAME);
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

    expect(getFormOptions($formData, Carrier::POSTNL, PackageType::PACKAGE_NAME))
        ->toContain(ShipmentOption::SIGNATURE)
        ->toContain(ShipmentOption::ONLY_RECIPIENT)
        ->not->toContain(ShipmentOption::INSURANCE)
        ->and(getFormOptions($formData, Carrier::DPD, PackageType::PACKAGE_NAME))
        ->toBe([ShipmentOption::SIGNATURE]);
});

it('renders an option only capabilities name, under a label read from its name', function () {
    $formData = createFormDataWith(CapabilitySet::fromApiResults([
        capabilityResult(['options' => ['requiresSignature' => [], 'noTracking' => []]]),
    ]));

    expect(getFormOptions($formData, Carrier::POSTNL, PackageType::PACKAGE_NAME))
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

    expect(getFormOptions($standard, Carrier::POSTNL, PackageType::PACKAGE_NAME))
        ->toContain(ShipmentOption::RECEIPT_CODE)
        ->and(getFormOptions($evening, Carrier::POSTNL, PackageType::PACKAGE_NAME))
        ->not->toContain(ShipmentOption::RECEIPT_CODE)
        ->toContain(ShipmentOption::SIGNATURE);
});

it('offers the form its usual options when capabilities could not be reached', function () {
    $formData = createFormDataWith(CapabilitySet::permissive());

    expect(getFormOptions($formData, Carrier::POSTNL, PackageType::PACKAGE_NAME))
        ->toBe(getToggleOptionsWithoutInsurance());
});

it('shows the insurance selector only where the account has insurance', function () {
    $noInsurance = CapabilitySet::fromApiResults([
        capabilityResult(['options' => ['requiresSignature' => []]]),
    ]);

    $permissive = getFormPackageType(createFormDataWith(CapabilitySet::permissive()), Carrier::DPD, PackageType::PACKAGE_NAME);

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

    expect(getFormCarrierNames($formData))->toBe(array_keys(Config::CARRIERS_XML_PATH_MAP));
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

    expect(getFormOptions($formData, Carrier::POSTNL, PackageType::MAILBOX_NAME))
        ->toBe([ShipmentOption::PRIORITY_DELIVERY])
        ->and(getFormPackageType($formData, Carrier::POSTNL, PackageType::MAILBOX_NAME)['insurance'])->toBeNull()
        ->and(getFormOptions($formData, Carrier::POSTNL, PackageType::PACKAGE_NAME))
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

    expect(getFormCarrierNames($formData))->toBe([Carrier::POSTNL])
        ->and(getFormPackageTypeNames($formData, Carrier::POSTNL))
        ->toBe([PackageType::PACKAGE_NAME, PackageType::MAILBOX_NAME]);
});
