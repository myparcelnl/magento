<?php

declare(strict_types=1);

use Magento\Framework\DataObject;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\CartShippingRules;

/**
 * Create CartShippingRules whose config answers per store, so a read with the wrong store id finds
 * the other store's value.
 *
 * @param array<int, array<string, string>> $configByStore store id => full config path => value
 */
function createScopedCartShippingRules(array $configByStore): CartShippingRules
{
    return new CartShippingRules(
        configAnswering(static fn(string $path, ?int $storeId) => readConfigTree($configByStore[$storeId ?? 0] ?? [], $path)),
        productAttributesFor([])
    );
}

it('reads the default age check of the store it is asked about', function () {
    $rules = createScopedCartShippingRules([
        1 => [CART_RULES_AGE_CHECK_PATH => '0'],
        2 => [CART_RULES_AGE_CHECK_PATH => '1'],
    ]);

    expect($rules->getForcedOptions([], Carrier::POSTNL, 2))->toBe([ShipmentOption::AGE_CHECK])
        ->and($rules->getForcedOptions([], Carrier::POSTNL, 1))->toBe([]);
});

it('reads the age check from price of the store it is asked about', function () {
    $rules = createScopedCartShippingRules([
        1 => [CART_RULES_AGE_CHECK_PATH => '1', CART_RULES_AGE_CHECK_FROM_PRICE_PATH => '50'],
        2 => [CART_RULES_AGE_CHECK_PATH => '1', CART_RULES_AGE_CHECK_FROM_PRICE_PATH => '0'],
    ]);
    $cart  = [quoteItemFor()->setData('quote', new DataObject(['grand_total' => '40.0000']))];

    expect($rules->forcesAgeCheck($cart, Carrier::POSTNL, 2))->toBeTrue()
        ->and($rules->forcesAgeCheck($cart, Carrier::POSTNL, 1))->toBeFalse();
});

it('reads the priority delivery setting of the store it is asked about', function () {
    $rules = createScopedCartShippingRules([1 => [CART_RULES_PRIORITY_PATH => '0'], 2 => [CART_RULES_PRIORITY_PATH => '1']]);

    expect($rules->allowsPriorityDelivery([], Carrier::POSTNL, 2))->toBeTrue()
        ->and($rules->allowsPriorityDelivery([], Carrier::POSTNL, 1))->toBeFalse();
});

it('reads the parcel locker setting of the store it is asked about', function () {
    $rules = createScopedCartShippingRules([1 => [CART_RULES_LOCKERS_PATH => '0'], 2 => [CART_RULES_LOCKERS_PATH => '1']]);

    expect($rules->excludesParcelLockers([], Carrier::POSTNL, 2))->toBeTrue()
        ->and($rules->excludesParcelLockers([], Carrier::POSTNL, 1))->toBeFalse();
});
