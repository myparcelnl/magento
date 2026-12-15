<?php

declare(strict_types=1);

use Magento\Quote\Model\Quote;
use MyParcelNL\Magento\Service\DeliveryCosts;
use MyParcelNL\Magento\Service\Tax;

/**
 * Get the widget's carrier settings for these base prices per delivery type and these fees.
 *
 * @param array<string, float> $basePrices by delivery type name
 * @param array<string, float> $fees       by config key, such as 'evening/fee'
 */
function carrierSettingsPricedAt(array $basePrices, array $fees, bool $showTotalPrice): array
{
    $deliveryCosts = Mockery::mock(DeliveryCosts::class);
    $deliveryCosts->shouldReceive('getOrderAmount')->andReturn(0.0);
    $deliveryCosts->shouldReceive('getBasePriceForClient')->andReturnUsing(
        static fn ($quote, $carrier, $packageType, $country, string $deliveryType): float => $basePrices[$deliveryType] ?? $basePrices['standard']
    );

    $tax = Mockery::mock(Tax::class);
    $tax->shouldReceive('shippingPrice')->andReturnUsing(static fn ($price) => $price);

    $quote = Mockery::mock(Quote::class)->shouldIgnoreMissing();
    $quote->shouldReceive('getAllItems')->andReturn([]);

    return checkoutCarrierSettings(checkoutPriceConfig($showTotalPrice, $fees), $tax, $deliveryCosts, $quote);
}

it('shows the base price of the delivery type plus its fee as total', function () {
    $settings = carrierSettingsPricedAt(['standard' => 6.95, 'evening' => 1.0], ['evening/fee' => 2.5], true);

    expect($settings['priceEveningDelivery'])->toBe(3.5);
});

it('shows the difference with standard delivery as surcharge', function () {
    $cheaper = carrierSettingsPricedAt(['standard' => 6.95, 'evening' => 1.0], ['evening/fee' => 2.5], false);
    $equal   = carrierSettingsPricedAt(['standard' => 6.95, 'evening' => 6.95], ['evening/fee' => 2.5], false);

    expect($cheaper['priceEveningDelivery'])->toEqualWithDelta(-3.45, 0.0001)
        ->and($equal['priceEveningDelivery'])->toBe(2.5);
});

it('never shows a negative total', function () {
    $total     = carrierSettingsPricedAt(['standard' => 6.95, 'morning' => 1.0], ['morning/fee' => -3.0], true);
    $surcharge = carrierSettingsPricedAt(['standard' => 6.95, 'morning' => 1.0], ['morning/fee' => -3.0], false);

    expect($total['priceMorningDelivery'])->toBe(0.0)
        ->and($surcharge['priceMorningDelivery'])->toBe(-6.95);
});

it('puts the price of each delivery type under its own widget key', function (string $priceKey, float $price) {
    $settings = carrierSettingsPricedAt(
        ['standard' => 6.95, 'morning' => 7.1, 'evening' => 7.2, 'pickup' => 5.3],
        ['morning/fee' => 1.0, 'evening/fee' => 2.0, 'pickup/fee' => 0.5],
        true
    );

    expect($settings[$priceKey])->toEqualWithDelta($price, 0.0001);
})->with([
    ['priceStandardDelivery', 6.95],
    ['priceMorningDelivery', 8.1],
    ['priceEveningDelivery', 9.2],
    ['pricePickup', 5.8],
]);
