<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Source\WeightType;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Weight;

// convertToGrams

it('converts kilograms to grams', function () {
    $config = createConfig(['print/weight_indication' => 'kilo']);
    $weight = new Weight($config);

    expect($weight->convertToGrams(2.5))->toBe(2500);
});

it('converts grams to the weight type of the merchant', function (string $weightType, float $expected) {
    $weight = new Weight(createConfig(['print/weight_indication' => $weightType]));

    expect($weight->convertFromGrams(2000))->toBe($expected);
})->with([
    'kilo' => [WeightType::KILO, 2.0],
    'gram' => [WeightType::GRAM, 2000.0],
]);

it('reads the weight type at default scope and ignores a store row', function () {
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getConfigValue')->andReturn(WeightType::KILO);
    $config->shouldReceive('getScopedConfig')
           ->with(Config::XML_PATH_WEIGHT_TYPE, 'default')
           ->andReturn(WeightType::GRAM);

    expect((new Weight($config))->convertToGrams(2.0))->toBe(2);
});

it('rounds to whole grams in both weight types, as every weight check compares grams', function (string $weightType, float $input, int $expected) {
    $weight = new Weight(createConfig(['print/weight_indication' => $weightType]));

    expect($weight->convertToGrams($input))->toBe($expected)
        ->and($weight->convertToGramsOrZero($input))->toBe($expected);
})->with([
    'kilo, 2.01 is 2010 g, not 2009' => [WeightType::KILO, 2.01, 2010],
    'gram, 500.7 is 501 g'           => [WeightType::GRAM, 500.7, 501],
]);

it('gives 0 for no weight without the default weight', function () {
    expect((new Weight(createConfig(['print/weight_indication' => 'kilo'])))->convertToGramsOrZero(0.0))->toBe(0);
});

it('returns weight as-is when the weight type is grams', function () {
    $config = createConfig(['print/weight_indication' => 'gram']);
    $weight = new Weight($config);

    expect($weight->convertToGrams(500.0))->toBe(500);
});

it('returns DEFAULT_WEIGHT when input is null', function () {
    $config = createConfig(['print/weight_indication' => 'gram']);
    $weight = new Weight($config);

    expect($weight->convertToGrams(null))->toBe(Weight::DEFAULT_WEIGHT);
});

it('returns DEFAULT_WEIGHT when input is zero', function () {
    $config = createConfig(['print/weight_indication' => 'gram']);
    $weight = new Weight($config);

    expect($weight->convertToGrams(0.0))->toBe(Weight::DEFAULT_WEIGHT);
});

// getEmptyPackageWeightInGrams

it('returns configured weight for package type', function () {
    $config = createConfig(['empty_package_weight/package' => '200']);
    $weight = new Weight($config);

    expect($weight->getEmptyPackageWeightInGrams(PackageType::PACKAGE))->toBe(200);
});

it('returns configured weight for mailbox type', function () {
    $config = createConfig(['empty_package_weight/mailbox' => '50']);
    $weight = new Weight($config);

    expect($weight->getEmptyPackageWeightInGrams(PackageType::MAILBOX))->toBe(50);
});

it('returns 0 for invalid package type', function () {
    $config = createConfig();
    $weight = new Weight($config);

    expect($weight->getEmptyPackageWeightInGrams(999))->toBe(0);
});

// getItemsParcelWeightInGrams

it('calculates total weight from multiple products in grams', function () {
    $config = createConfig(['print/weight_indication' => 'gram']);
    $weight = new Weight($config);

    $items = [
        quoteItemFor(1, 2.0, 300.0),
        quoteItemFor(1, 1.0, 150.0),
    ];

    expect($weight->getItemsParcelWeightInGrams($items, PackageType::PACKAGE))->toBe(750);
});

it('calculates total weight from products in kilo mode', function () {
    $config = createConfig(['print/weight_indication' => 'kilo']);
    $weight = new Weight($config);

    $items = [
        quoteItemFor(1, 2.0, 1.5),
    ];

    expect($weight->getItemsParcelWeightInGrams($items, PackageType::PACKAGE))->toBe(3000);
});

it('skips products with zero weight', function () {
    $config = createConfig(['print/weight_indication' => 'gram']);
    $weight = new Weight($config);

    $items = [
        quoteItemFor(1, 5.0, 0.0),
        quoteItemFor(1, 1.0, 200.0),
    ];

    expect($weight->getItemsParcelWeightInGrams($items, PackageType::PACKAGE))->toBe(200);
});

it('skips products with qty less than 1', function () {
    $config = createConfig(['print/weight_indication' => 'gram']);
    $weight = new Weight($config);

    $items = [
        quoteItemFor(1, 0.5, 500.0),
        quoteItemFor(1, 2.0, 200.0),
    ];

    expect($weight->getItemsParcelWeightInGrams($items, PackageType::PACKAGE))->toBe(400);
});

it('adds the empty package weight of the package type it is asked about', function () {
    $config = createConfig(['print/weight_indication' => 'gram', 'empty_package_weight/mailbox' => '20']);
    $weight = new Weight($config);

    $items = [quoteItemFor(1, 1.0, 300.0)];

    expect($weight->getItemsParcelWeightInGrams($items, PackageType::MAILBOX))->toBe(320)
        ->and($weight->getItemsParcelWeightInGrams($items, PackageType::PACKAGE))->toBe(300);
});

it('returns DEFAULT_WEIGHT for an empty cart', function () {
    $config = createConfig(['print/weight_indication' => 'gram']);
    $weight = new Weight($config);

    $items = [];

    expect($weight->getItemsParcelWeightInGrams($items, PackageType::PACKAGE))->toBe(Weight::DEFAULT_WEIGHT);
});

/** Pallet and envelope have no empty_package_weight setting, so the answer must stay 0. */
it('returns 0 for package types that have no empty weight configured', function () {
    $config = createConfig(['empty_package_weight/package' => '200']);
    $weight = new Weight($config);

    expect($weight->getEmptyPackageWeightInGrams(PackageType::PALLET))->toBe(0)
        ->and($weight->getEmptyPackageWeightInGrams(PackageType::ENVELOPE))->toBe(0)
        ->and($weight->getEmptyPackageWeightInGrams(PackageType::PACKAGE))->toBe(200);
});

it('sums the items weight in the weight type without reading any setting', function () {
    $config = Mockery::mock(Config::class);
    $config->shouldNotReceive('getConfigValue', 'getGeneralConfig');

    $items = [quoteItemFor(1, 2.0, 1.5), quoteItemFor(1, 0.5, 99.0), quoteItemFor(1, 1.0, 0.0)];

    expect((new Weight($config))->getItemsWeight($items))->toBe(3.0);
});
