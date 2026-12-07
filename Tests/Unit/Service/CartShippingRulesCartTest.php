<?php

declare(strict_types=1);


it('offers priority delivery when the carrier setting is on', function () {
    $rules = createCartShippingRules([CART_RULES_PRIORITY_PATH => '1'], [1 => [], 2 => []]);

    expect($rules->allowsPriorityDelivery([quoteItemFor(1), quoteItemFor(2)], 'postnl'))->toBeTrue();
});

it('offers priority delivery on an empty cart when the carrier setting is on', function () {
    $rules = createCartShippingRules([CART_RULES_PRIORITY_PATH => '1']);

    expect($rules->allowsPriorityDelivery([], 'postnl'))->toBeTrue();
});

it('offers priority delivery when one product asks for it and the setting is off', function () {
    $rules = createCartShippingRules(
        [CART_RULES_PRIORITY_PATH => '0'],
        [1 => [], 2 => ['myparcel_priority_delivery' => '1']]
    );

    expect($rules->allowsPriorityDelivery([quoteItemFor(1), quoteItemFor(2)], 'postnl'))->toBeTrue();
});

it('refuses priority delivery when neither the setting nor any product asks for it', function () {
    $rules = createCartShippingRules(
        [CART_RULES_PRIORITY_PATH => '0'],
        [1 => [], 2 => ['myparcel_priority_delivery' => '0']]
    );

    expect($rules->allowsPriorityDelivery([quoteItemFor(1), quoteItemFor(2)], 'postnl'))->toBeFalse();
});

it('refuses priority delivery on an empty cart with the setting off', function () {
    $rules = createCartShippingRules([CART_RULES_PRIORITY_PATH => '0']);

    expect($rules->allowsPriorityDelivery([], 'postnl'))->toBeFalse();
});

it('hides delivery options when a product says so', function () {
    $rules = createCartShippingRules([], [1 => [], 2 => ['myparcel_disable_checkout' => '1']]);

    expect($rules->hidesDeliveryOptions([quoteItemFor(1), quoteItemFor(2)]))->toBeTrue();
});

it('does not let one cart that hides delivery options silence the next', function () {
    $rules = createCartShippingRules([], [1 => ['myparcel_disable_checkout' => '1'], 2 => []]);

    expect($rules->hidesDeliveryOptions([quoteItemFor(1)]))->toBeTrue()
        ->and($rules->hidesDeliveryOptions([quoteItemFor(2)]))->toBeFalse();
});

it('takes the longest drop off delay in the cart, in either order', function (string $first, string $second) {
    $rules = createCartShippingRules([], [
        1 => ['myparcel_dropoff_delay' => $first],
        2 => ['myparcel_dropoff_delay' => $second],
    ]);

    expect($rules->getDropOffDelay([quoteItemFor(1), quoteItemFor(2)]))->toBe(5);
})->with([
    'longest first' => ['5', '2'],
    'longest last'  => ['2', '5'],
]);

it('answers 0 when no product asks for a drop off delay', function () {
    $rules = createCartShippingRules([], [1 => ['myparcel_dropoff_delay' => '0']]);

    expect($rules->getDropOffDelay([quoteItemFor(1)]))->toBe(0)
        ->and($rules->getDropOffDelay([]))->toBe(0);
});

it('excludes parcel lockers on the general setting alone', function () {
    $rules = createCartShippingRules([CART_RULES_LOCKERS_PATH => '1']);

    expect($rules->excludesParcelLockers([], 'postnl'))->toBeTrue();
});

it('excludes parcel lockers when a product says so', function () {
    $rules = createCartShippingRules(
        [CART_RULES_LOCKERS_PATH => '0', CART_RULES_AGE_CHECK_PATH => '0'],
        [1 => ['myparcel_exclude_parcel_lockers' => '1']]
    );

    expect($rules->excludesParcelLockers([quoteItemFor(1)], 'postnl'))->toBeTrue();
});

it('excludes parcel lockers when the carrier forces the age check', function () {
    $rules = createCartShippingRules(
        [CART_RULES_LOCKERS_PATH => '0', CART_RULES_AGE_CHECK_PATH => '1'],
        [1 => []]
    );

    expect($rules->excludesParcelLockers([quoteItemFor(1)], 'postnl'))->toBeTrue();
});

it('allows parcel lockers when nothing excludes them', function () {
    $rules = createCartShippingRules(
        [CART_RULES_LOCKERS_PATH => '0', CART_RULES_AGE_CHECK_PATH => '0'],
        [1 => []]
    );

    expect($rules->excludesParcelLockers([quoteItemFor(1)], 'postnl'))->toBeFalse();
});

it('does not exclude parcel lockers for a carrier age check when there is no carrier', function () {
    // The checkout passes null with no active carrier: only the general and product rules apply.
    $rules = createCartShippingRules([CART_RULES_LOCKERS_PATH => '0', CART_RULES_AGE_CHECK_PATH => '1'], [1 => []]);

    expect($rules->excludesParcelLockers([quoteItemFor(1)], null))->toBeFalse();
});

it('keeps the general setting and the product rule with no carrier', function () {
    $general = createCartShippingRules([CART_RULES_LOCKERS_PATH => '1']);
    $product = createCartShippingRules([CART_RULES_LOCKERS_PATH => '0'], [1 => ['myparcel_exclude_parcel_lockers' => '1']]);

    expect($general->excludesParcelLockers([], null))->toBeTrue()
        ->and($product->excludesParcelLockers([quoteItemFor(1)], null))->toBeTrue();
});

it('allows parcel lockers, and logs why, when reading the cart throws', function () {
    mockLoggerFacade()->shouldReceive('warning')->once()->with(
        Mockery::pattern('/exclude parcel lockers/'),
        Mockery::on(static fn(array $context): bool => $context['error'] instanceof Throwable && 'postnl' === $context['carrier'])
    );

    $rules = createCartShippingRules([], [1 => []]);

    expect($rules->excludesParcelLockers([Mockery::mock()], 'postnl'))->toBeFalse();
});
