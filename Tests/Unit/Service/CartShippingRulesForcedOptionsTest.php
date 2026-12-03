<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\Config;

it('finds nothing forced when neither the product nor the default options say so', function () {
    $rules = createCartShippingRules([CART_RULES_AGE_CHECK_PATH => '0'], [1 => []]);

    expect($rules->getForcedCheckoutOptions([quoteItemFor()], Config::getCarrierPath('postnl')))->toBe([]);
});

it('reads a forced option from the carrier\'s default options', function () {
    $rules = createCartShippingRules([CART_RULES_AGE_CHECK_PATH => '1']);

    expect($rules->getForcedCheckoutOptions([], Config::getCarrierPath('postnl')))->toBe([ShipmentOption::AGE_CHECK]);
});

it('reads a forced option from a product, even with the default option off', function () {
    $rules = createCartShippingRules(
        [CART_RULES_AGE_CHECK_PATH => '0'],
        [1 => ['myparcel_age_check' => '1']]
    );

    expect($rules->getForcedCheckoutOptions([quoteItemFor()], Config::getCarrierPath('postnl')))->toBe([ShipmentOption::AGE_CHECK]);
});

it('treats a config path that does not exist as not forced', function () {
    // A future forced option may have no default option for a given carrier. Absent is "no",
    // never an error.
    $rules = createCartShippingRules([]);

    expect($rules->getForcedCheckoutOptions([], Config::getCarrierPath('dpd')))->toBe([]);
});

it('does not read a switched-off default option as on', function () {
    foreach (['0', ''] as $value) {
        $rules = createCartShippingRules([CART_RULES_AGE_CHECK_PATH => $value]);

        expect($rules->getForcedCheckoutOptions([], Config::getCarrierPath('postnl')))
            ->toBe([], sprintf('"%s" was read as forced', $value));
    }
});

it('answers forcesAgeCheck from the default options', function () {
    $forced = createCartShippingRules([CART_RULES_AGE_CHECK_PATH => '1']);
    $unset  = createCartShippingRules([CART_RULES_AGE_CHECK_PATH => '0']);

    expect($forced->forcesAgeCheck([], Config::getCarrierPath('postnl')))->toBeTrue()
        ->and($unset->forcesAgeCheck([], Config::getCarrierPath('postnl')))->toBeFalse();
});

/** Checkout asks this several times per carrier; one product load must serve every call. */
it('loads the product batch once however often it is asked', function () {
    $rules = createCartShippingRules([CART_RULES_AGE_CHECK_PATH => '0'], [1 => [], 2 => []], $loads);

    $products = [quoteItemFor(1), quoteItemFor(2)];

    foreach ([1, 2, 3] as $ignored) {
        $rules->getForcedCheckoutOptions($products, Config::getCarrierPath('postnl'));
    }

    expect($loads)->toHaveCount(1)
        ->and($loads[0])->toBe([1, 2]);
});

it('answers the second cart from its own items, so nothing carries over from the first', function () {
    $rules = createCartShippingRules(
        [CART_RULES_AGE_CHECK_PATH => '0'],
        [1 => ['myparcel_age_check' => '1'], 2 => []]
    );

    expect($rules->getForcedCheckoutOptions([quoteItemFor(1)], Config::getCarrierPath('postnl')))->toBe([ShipmentOption::AGE_CHECK])
        ->and($rules->getForcedCheckoutOptions([quoteItemFor(2)], Config::getCarrierPath('postnl')))->toBe([]);
});

it('lets a product that says no beat the carrier default', function () {
    $rules = createCartShippingRules(
        [CART_RULES_AGE_CHECK_PATH => '1'],
        [1 => ['myparcel_age_check' => '0']]
    );

    expect($rules->forcesAgeCheck([quoteItemFor()], Config::getCarrierPath('postnl')))->toBeFalse();
});

it('applies the carrier default only from its from-price', function () {
    $rules = createCartShippingRules([
        CART_RULES_AGE_CHECK_PATH => '1',
        Config::getCarrierPath('postnl') . 'default_options/age_check_from_price' => '50',
    ], [1 => []]);

    expect($rules->forcesAgeCheck([quoteItemFor(1, 1.0, 0.0, 49.99)], Config::getCarrierPath('postnl')))->toBeFalse()
        ->and($rules->forcesAgeCheck([quoteItemFor(1, 1.0, 0.0, 50.0)], Config::getCarrierPath('postnl')))->toBeTrue();
});

it('gives the checkout the same age check answer as the export', function (string $product, string $active, string $fromPrice, float $total, bool $expected) {
    $checkout = createCartShippingRules(
        [
            CART_RULES_AGE_CHECK_PATH                                              => $active,
            Config::getCarrierPath('postnl') . 'default_options/age_check_from_price' => $fromPrice,
        ],
        [7 => '' === $product ? [] : ['myparcel_age_check' => $product]]
    )->forcesAgeCheck([quoteItemFor(7, 1.0, 0.0, $total)], Config::getCarrierPath('postnl'));

    mockAttributeValueLookup($product, [Config::class => createConfig([], [
        'postnl' => ['default_options' => ['age_check_active' => $active, 'age_check_from_price' => $fromPrice]],
    ])]);
    $order  = createOrder(['getItems' => [createOrderItem(['product_id' => '7'])], 'getGrandTotal' => $total]);
    $export = (new DefaultOptions($order))->hasOptionSet(ShipmentOption::AGE_CHECK, 'postnl');

    expect($checkout)->toBe($expected)
        ->and($export)->toBe($expected);
})->with([
    'product yes, carrier off'          => ['1', '0', '', 10.0, true],
    'product no, carrier on'            => ['0', '1', '', 10.0, false],
    'no product value, carrier on'      => ['', '1', '', 10.0, true],
    'no product value, below the price' => ['', '1', '50', 49.99, false],
    'no product value, from the price'  => ['', '1', '50', 50.0, true],
    'no product value, carrier off'     => ['', '0', '', 10.0, false],
]);
