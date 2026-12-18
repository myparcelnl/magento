<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\NewShipment\FormData;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Source\DigitalStampWeightOptions;
use MyParcelNL\Magento\Service\DigitalStampWeight;

/*
 * The weight buckets the New Shipment form offers, and the admin setting that must offer the
 * same ones.
 */

/** @param int $orderWeightGrams what getDigitalStampWeight() resolves to */
function createFormDataWeighing(int $orderWeightGrams): FormData
{
    // The configured default weight stays at zero, so the weightless case stays weightless.
    return createFormDataWith(
        CapabilitySet::permissive(),
        ['getWeight' => (float) $orderWeightGrams],
        $orderWeightGrams,
        0,
        0,
        ['POSTNL']
    );
}

/** Get the weight options of the carrier's digital stamp on the form. */
function getFormStampWeights(FormData $formData, string $carrier = 'postnl'): array
{
    return getFormPackageType($formData, $carrier, PackageType::DIGITAL_STAMP_NAME)['weights'];
}

/** @return int[] values of the selected buckets */
function getSelectedWeights(FormData $formData, string $carrier = 'postnl'): array
{
    return array_column(
        array_filter(getFormStampWeights($formData, $carrier), static fn (array $option): bool => $option['selected']),
        'value'
    );
}

it('selects exactly one option, and "No standard weight" for a weightless order', function () {
    // 90g and 300g both send 200: the 50-350 range sends a weight inside itself, not its boundary.
    foreach ([0 => DigitalStampWeight::NO_STANDARD_WEIGHT, 15 => 20, 20 => 20, 25 => 50, 90 => 200, 300 => 200, 350 => 200, 1500 => 2000] as $grams => $expected) {
        expect(getSelectedWeights(createFormDataWeighing($grams)))
            ->toBe([$expected], "an order of {$grams}g should send {$expected}g");
    }
});

it('uses the configured default weight for a weightless order', function () {
    $formData = createFormDataWith(CapabilitySet::permissive(), [], 0, 50, 0, ['POSTNL']);

    expect($formData->getDigitalStampWeight('postnl'))->toBe(50)
        ->and(getSelectedWeights($formData))->toBe([50]);
});

it('uses the configured default weight of the asked carrier', function () {
    $formData = createFormDataWith(
        CapabilitySet::permissive(),
        [],
        0,
        ['dpd' => 50, 'postnl' => 20],
        0,
        ['DPD', 'POSTNL']
    );

    expect([$formData->getDigitalStampWeight('dpd'), $formData->getDigitalStampWeight('postnl')])->toBe([50, 20])
        ->and(getSelectedWeights($formData, 'dpd'))->toBe([50]);
});

it('uses the order weight, not the configured default weight, for an order with a weight', function () {
    $formData = createFormDataWith(CapabilitySet::permissive(), ['getWeight' => 0.3], 300, 50);

    expect($formData->getDigitalStampWeight('postnl'))->toBe(300);
});

it('selects nothing above the heaviest range rather than guessing', function () {
    expect(getSelectedWeights(createFormDataWeighing(5000)))->toBe([]);
});

it('offers the no-standard-weight option first, unselected for an order with a weight', function () {
    $options = getFormStampWeights(createFormDataWeighing(25));

    expect($options[0]['value'])->toBe(DigitalStampWeight::NO_STANDARD_WEIGHT)
        ->and($options[0]['selected'])->toBeFalse()
        ->and(array_column($options, 'value'))->toBe([0, 20, 50, 200, 2000])
        ->and(array_column($options, 'value'))->not->toContain(100)
        ->and(array_column($options, 'value'))->not->toContain(350);
});

it('offers the admin setting and the form the identical set of weights', function () {
    $setting = new DigitalStampWeightOptions(new DigitalStampWeight());

    expect(array_column($setting->toOptionArray(), 'value'))
        ->toBe(array_column(getFormStampWeights(createFormDataWeighing(0)), 'value'));
});
