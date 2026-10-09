<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\OptionSource;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\Config;

/**
 * Which tier switched an option on, which ShipmentOptionsResolver reads to settle an excludes
 * conflict.
 */
function optionSourceFor(
    string $option,
    array  $settings,
    array  $chosen = [],
    string $productAgeCheck = '',
    array  $merchantOptions = [],
    float  $grandTotal = 0.0
): ?int
{
    $config = createConfig([], ['postnl' => ['default_options' => $settings]]);

    mockAttributeValueLookup($productAgeCheck, [Config::class => $config]);

    $order = createOrder([
        'getItems'        => [createOrderItem(['product_id' => '7'])],
        'getGrandTotal'   => $grandTotal,
        'deliveryOptions' => json_encode([
            'carrier'         => 'postnl',
            'deliveryType'    => 'standard',
            'shipmentOptions' => $chosen,
            'merchantOptions' => $merchantOptions,
        ]),
    ]);

    return (new DefaultOptions($order))->getSourceOf($option, 'postnl');
}

it('reads a stored insurance amount as a switch: 0 is off, any other amount is on', function (array $chosen, array $merchantOptions, ?int $tier) {
    expect(optionSourceFor(ShipmentOption::INSURANCE, [], $chosen, '', $merchantOptions))->toBe($tier);
})->with([
    'the merchant saved it'     => [[ShipmentOption::INSURANCE => 250], [ShipmentOption::INSURANCE], OptionSource::MERCHANT],
    'the old checkout chose it' => [[ShipmentOption::INSURANCE => 250], [], OptionSource::CHECKOUT],
    'the merchant switched off' => [[ShipmentOption::INSURANCE => 0], [], null],
    'nothing is stored'         => [[], [], null],
]);

it('names the configuration when only the carrier setting forces the option', function () {
    expect(optionSourceFor(ShipmentOption::SIGNATURE, ['signature_active' => '1']))->toBe(OptionSource::CONFIGURATION);
});

it('names the checkout when the customer chose the option, also when the carrier setting forces it', function () {
    expect(optionSourceFor(ShipmentOption::SIGNATURE, ['signature_active' => '1'], [ShipmentOption::SIGNATURE => true]))
        ->toBe(OptionSource::CHECKOUT);
});

it('names the merchant when the merchant switched the option on', function () {
    expect(optionSourceFor(ShipmentOption::SIGNATURE, [], [ShipmentOption::SIGNATURE => true], '', [ShipmentOption::SIGNATURE]))
        ->toBe(OptionSource::MERCHANT);
});

it('names the product for an 18+ order, even when the merchant switched the age check on', function () {
    expect(optionSourceFor(ShipmentOption::AGE_CHECK, [], [ShipmentOption::AGE_CHECK => true], '1', [ShipmentOption::AGE_CHECK]))
        ->toBe(OptionSource::PRODUCT);
});

it('names the product for an 18+ order, even when the checkout chose the age check too', function () {
    expect(optionSourceFor(ShipmentOption::AGE_CHECK, [], [ShipmentOption::AGE_CHECK => true], '1'))
        ->toBe(OptionSource::PRODUCT);
});

it('switches an option off that is stored off, against the carrier setting', function () {
    expect(optionSourceFor(ShipmentOption::SIGNATURE, ['signature_active' => '1'], [ShipmentOption::SIGNATURE => false]))
        ->toBeNull()
        ->and(optionSourceFor(ShipmentOption::LARGE_FORMAT, [], [ShipmentOption::LARGE_FORMAT => true]))
        ->toBe(OptionSource::CHECKOUT);
});

it('falls to the carrier setting for an option stored as inherit', function () {
    expect(optionSourceFor(ShipmentOption::SIGNATURE, ['signature_active' => '1'], [ShipmentOption::SIGNATURE => null]))
        ->toBe(OptionSource::CONFIGURATION);
});

it('switches off the age check of an 18+ product when the order stores it off: the merchant decides', function () {
    expect(optionSourceFor(ShipmentOption::AGE_CHECK, [], [ShipmentOption::AGE_CHECK => false], '1'))
        ->toBeNull();
});

it('names nothing for an option that is off', function () {
    expect(optionSourceFor(ShipmentOption::SIGNATURE, ['signature_active' => '0']))->toBeNull()
        ->and(optionSourceFor(ShipmentOption::AGE_CHECK, ['age_check_active' => '1'], [], '0'))->toBeNull();
});

it('names the configuration for large format only from its from-price', function (float $grandTotal, ?int $source) {
    $settings = ['large_format_active' => 'price', 'large_format_from_price' => '100'];

    expect(optionSourceFor(ShipmentOption::LARGE_FORMAT, $settings, [], '', [], $grandTotal))->toBe($source);
})->with([
    'at the from-price' => [100.0, OptionSource::CONFIGURATION],
    'below it'          => [99.99, null],
]);
