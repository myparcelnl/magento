<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\CartShippingRules;
use MyParcelNL\Magento\Service\Config;

/**
 * Create CartShippingRules whose config answers per store, so a read with the wrong store id finds
 * the other store's value.
 *
 * @param array<int, array<string, string>> $configByStore store id => full config path => value
 */
function createScopedCartShippingRules(array $configByStore): CartShippingRules
{
    return new CartShippingRules(
        configAnswering(static fn(string $path, ?int $storeId) => $configByStore[$storeId ?? 0][$path] ?? null),
        productAttributesFor([])
    );
}

it('reads the default age check of the store it is asked about', function () {
    $rules = createScopedCartShippingRules([
        1 => [CART_RULES_AGE_CHECK_PATH => '0'],
        2 => [CART_RULES_AGE_CHECK_PATH => '1'],
    ]);

    expect($rules->getForcedCheckoutOptions([], Config::getCarrierPath('postnl'), 2))->toBe([ShipmentOption::AGE_CHECK])
        ->and($rules->getForcedCheckoutOptions([], Config::getCarrierPath('postnl'), 1))->toBe([]);
});

it('reads the priority delivery setting of the store it is asked about', function () {
    $rules = createScopedCartShippingRules([1 => [CART_RULES_PRIORITY_PATH => '0'], 2 => [CART_RULES_PRIORITY_PATH => '1']]);

    expect($rules->allowsPriorityDelivery([], Config::getCarrierPath('postnl'), 2))->toBeTrue()
        ->and($rules->allowsPriorityDelivery([], Config::getCarrierPath('postnl'), 1))->toBeFalse();
});

it('reads the parcel locker setting of the store it is asked about', function () {
    $rules = createScopedCartShippingRules([1 => [CART_RULES_LOCKERS_PATH => '0'], 2 => [CART_RULES_LOCKERS_PATH => '1']]);

    expect($rules->excludesParcelLockers([], Config::getCarrierPath('postnl'), 2))->toBeTrue()
        ->and($rules->excludesParcelLockers([], Config::getCarrierPath('postnl'), 1))->toBeFalse();
});
