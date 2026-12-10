<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\ShipmentOptionsResolver;

it('reads only a stored 1 as on', function ($active, bool $expected) {
    $defaultOptions = null === $active ? [] : ['age_check_active' => $active, 'age_check_from_price' => ''];

    expect(ShipmentOptionsResolver::isDefaultOptionOn($defaultOptions, 'age_check', 10.0))->toBe($expected);
})->with([
    'yes'                  => ['1', true],
    'yes from config.php'  => [1, true],
    'no'                   => ['0', false],
    'empty'                => ['', false],
    'absent'               => [null, false],
    'large format "price"' => ['price', false],
]);

it('switches the option on from its price', function (string $fromPrice, float $orderAmount, bool $expected) {
    $defaultOptions = ['age_check_active' => '1', 'age_check_from_price' => $fromPrice];

    expect(ShipmentOptionsResolver::isDefaultOptionOn($defaultOptions, 'age_check', $orderAmount))->toBe($expected);
})->with([
    'no price set'       => ['', 0.0, true],
    'below the price'    => ['50', 49.99, false],
    'exactly the price'  => ['50', 50.0, true],
    'above the price'    => ['50', 50.01, true],
]);
