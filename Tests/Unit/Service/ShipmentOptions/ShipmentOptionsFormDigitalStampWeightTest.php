<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\ShipmentOptions\ShipmentOptionsForm;
use MyParcelNL\Magento\Service\DigitalStampWeight;
use MyParcelNL\Magento\Model\Source\DigitalStampWeightOptions;
use MyParcelNL\Magento\Model\Shipment\PackageType;

/*
 * The weight buckets the shipment options form offers, and the admin setting that must offer the
 * same ones.
 */

/**
 * @param int                    $orderWeightGrams what the order weighs
 * @param int|array<string, int> $defaultWeight    the configured default digital stamp weight, one for
 *                                                 every carrier or one per carrier name; 0 is not set
 */
function createOptionsFormWeighing(int $orderWeightGrams, $defaultWeight = 0): ShipmentOptionsForm
{
    $weight = Mockery::mock(\MyParcelNL\Magento\Service\Weight::class);
    $weight->shouldReceive('convertToGramsOrZero')->andReturn($orderWeightGrams);

    $defaults = Mockery::mock(\MyParcelNL\Magento\Model\Source\DefaultOptions::class);
    $defaults->shouldReceive('getDigitalStampDefaultWeight')->andReturnUsing(
        static fn (string $carrierName): int => is_array($defaultWeight) ? $defaultWeight[$carrierName] ?? 0 : $defaultWeight
    );
    $defaults->shouldReceive('getSavedDigitalStampWeight')->andReturn(null);
    // getFormCarriers() also renders insurance and the label amount.
    $defaults->shouldReceive('getDefaultInsurance')->andReturn(0);
    $defaults->shouldReceive('getLabelAmount')->andReturn(1);

    return createShipmentOptionsFormWith(
        \MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet::permissive(),
        ['getWeight' => (float) $orderWeightGrams],
        ['POSTNL', 'DPD'],
        $defaults,
        $weight
    );
}

/** @return array[] the weight buckets the form renders for the carrier's digital stamp */
function stampWeightOptions(ShipmentOptionsForm $block, string $carrier = 'postnl'): array
{
    return formPackageType($block, $carrier, PackageType::DIGITAL_STAMP_NAME)['weights'];
}

/** @return int[] values of the selected buckets */
function selectedWeights(ShipmentOptionsForm $block, string $carrier = 'postnl'): array
{
    return array_column(
        array_filter(stampWeightOptions($block, $carrier), static fn (array $o): bool => $o['selected']),
        'value'
    );
}

it('selects exactly one option, and "No standard weight" for a weightless order', function () {
    // 90g and 300g both send 200: the 50-350 range sends a weight inside itself, not its boundary.
    foreach ([0 => DigitalStampWeight::NO_STANDARD_WEIGHT, 15 => 20, 20 => 20, 25 => 50, 90 => 200, 300 => 200, 350 => 200, 1500 => 2000] as $grams => $expected) {
        expect(selectedWeights(createOptionsFormWeighing($grams)))
            ->toBe([$expected], "an order of {$grams}g should send {$expected}g");
    }
});

it('uses the configured default weight for a weightless order', function () {
    $block = createOptionsFormWeighing(0, 50);

    expect(selectedWeights($block))->toBe([50]);
});

it('uses the configured default weight of the asked carrier', function () {
    $block = createOptionsFormWeighing(0, ['dpd' => 50, 'postnl' => 20]);

    expect(selectedWeights($block, 'dpd'))->toBe([50])
        ->and(selectedWeights($block, 'postnl'))->toBe([20]);
});

it('uses the order weight, not the configured default weight, for an order with a weight', function () {
    // 300 g sends the 200 bucket; the default of 50 g would select 50.
    expect(selectedWeights(createOptionsFormWeighing(300, 50)))->toBe([200]);
});

it('selects nothing above the heaviest range rather than guessing', function () {
    expect(selectedWeights(createOptionsFormWeighing(5000)))->toBe([]);
});

it('offers the no-standard-weight option first, unselected for an order with a weight', function () {
    $options = stampWeightOptions(createOptionsFormWeighing(25));

    expect($options[0]['value'])->toBe(DigitalStampWeight::NO_STANDARD_WEIGHT)
        ->and($options[0]['selected'])->toBeFalse()
        ->and(array_column($options, 'value'))->toBe([0, 20, 50, 200, 2000])
        ->and(array_column($options, 'value'))->not->toContain(100)
        ->and(array_column($options, 'value'))->not->toContain(350);
});

it('offers the admin setting and the form the identical set of weights', function () {
    $setting = new DigitalStampWeightOptions(new DigitalStampWeight());

    expect(array_column($setting->toOptionArray(), 'value'))
        ->toBe(array_column(stampWeightOptions(createOptionsFormWeighing(0)), 'value'));
});
