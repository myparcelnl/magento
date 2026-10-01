<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\NewShipment\FormData;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Model\Source\DigitalStampWeightOptions;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DigitalStampWeight;
use MyParcelNL\Magento\Service\Weight;

/*
 * The weight buckets the New Shipment form offers, and the admin setting that must offer the
 * same ones.
 */

/** @param int $orderWeightGrams what getDigitalStampWeight() resolves to */
function createFormDataWeighing(int $orderWeightGrams): FormData
{
    // The configured default weight stays at zero, so the weightless case stays weightless.
    return createFormDataWith(CapabilitySet::permissive(), ['getWeight' => (float) $orderWeightGrams], $orderWeightGrams);
}

/** @return int[] values of the selected buckets */
function selectedWeights(FormData $formData): array
{
    return array_column(
        array_filter($formData->getDigitalStampWeightOptions(), static fn (array $option): bool => $option['selected']),
        'value'
    );
}

it('selects exactly one range, and the lightest one for a weightless order', function () {
    // 90g and 300g both send 200: the 50-350 range sends a weight inside itself, not its boundary.
    foreach ([0 => 20, 15 => 20, 20 => 20, 25 => 50, 90 => 200, 300 => 200, 350 => 200, 1500 => 2000] as $grams => $expected) {
        expect(selectedWeights(createFormDataWeighing($grams)))
            ->toBe([$expected], "an order of {$grams}g should send {$expected}g");
    }
});

it('uses the configured default weight for a weightless order', function () {
    $defaults = Mockery::mock(DefaultOptions::class);
    $defaults->shouldReceive('getDigitalStampDefaultWeight')->andReturn(50);

    $weight = Mockery::mock(Weight::class);
    $weight->shouldReceive('convertToGrams')->andReturn(0);

    $formData = new FormData(createOrder(), capabilityLookupWith(CapabilitySet::permissive()), new DigitalStampWeight(), $weight, $defaults, storedContractFor(1, []));

    expect($formData->getDigitalStampWeight())->toBe(50);
});

it('selects nothing above the heaviest range rather than guessing', function () {
    expect(selectedWeights(createFormDataWeighing(5000)))->toBe([]);
});

it('offers the no-standard-weight option first and never selected', function () {
    $options = createFormDataWeighing(25)->getDigitalStampWeightOptions();

    expect($options[0]['value'])->toBe(DigitalStampWeight::NO_STANDARD_WEIGHT)
        ->and($options[0]['selected'])->toBeFalse()
        ->and(array_column($options, 'value'))->toBe([0, 20, 50, 200, 2000])
        ->and(array_column($options, 'value'))->not->toContain(100)
        ->and(array_column($options, 'value'))->not->toContain(350);
});

it('offers the admin setting and the form the identical set of weights', function () {
    $setting = new DigitalStampWeightOptions(Mockery::mock(Config::class), new DigitalStampWeight());

    expect(array_column($setting->toOptionArray(), 'value'))
        ->toBe(array_column(createFormDataWeighing(0)->getDigitalStampWeightOptions(), 'value'));
});
