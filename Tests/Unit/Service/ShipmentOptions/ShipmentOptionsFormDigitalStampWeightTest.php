<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\ShipmentOptions\ShipmentOptionsForm;
use MyParcelNL\Magento\Service\DigitalStampWeight;
use MyParcelNL\Magento\Model\Source\DigitalStampWeightOptions;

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

    return createShipmentOptionsFormWith(
        \MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet::permissive(),
        ['getWeight' => (float) $orderWeightGrams],
        [],
        $defaults,
        $weight
    );
}

/** @return int[] values of the selected buckets */
function selectedWeights(ShipmentOptionsForm $block, string $carrier = 'postnl'): array
{
    return array_column(
        array_filter($block->getDigitalStampWeightOptions($carrier), static fn (array $o): bool => $o['selected']),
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

    expect($block->getDigitalStampWeight('postnl'))->toBe(50)
        ->and(selectedWeights($block))->toBe([50]);
});

it('uses the configured default weight of the asked carrier', function () {
    $block = createOptionsFormWeighing(0, ['dpd' => 50, 'postnl' => 20]);

    expect([$block->getDigitalStampWeight('dpd'), $block->getDigitalStampWeight('postnl')])->toBe([50, 20])
        ->and(selectedWeights($block, 'dpd'))->toBe([50]);
});

it('uses the order weight, not the configured default weight, for an order with a weight', function () {
    expect(createOptionsFormWeighing(300, 50)->getDigitalStampWeight('postnl'))->toBe(300);
});

it('selects nothing above the heaviest range rather than guessing', function () {
    expect(selectedWeights(createOptionsFormWeighing(5000)))->toBe([]);
});

it('offers the no-standard-weight option first, unselected for an order with a weight', function () {
    $options = createOptionsFormWeighing(25)->getDigitalStampWeightOptions('postnl');

    expect($options[0]['value'])->toBe(DigitalStampWeight::NO_STANDARD_WEIGHT)
        ->and($options[0]['selected'])->toBeFalse()
        ->and(array_column($options, 'value'))->toBe([0, 20, 50, 200, 2000])
        ->and(array_column($options, 'value'))->not->toContain(100)
        ->and(array_column($options, 'value'))->not->toContain(350);
});

it('offers the admin setting and the form the identical set of weights', function () {
    $setting = new DigitalStampWeightOptions(new DigitalStampWeight());

    expect(array_column($setting->toOptionArray(), 'value'))
        ->toBe(array_column(createOptionsFormWeighing(0)->getDigitalStampWeightOptions('postnl'), 'value'));
});
