<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;

/**
 * Receipt code is standard delivery only. The country and carrier are the API's business.
 */
function receiptCodeFor(string $deliveryType, string $countryId = 'NL', string $carrier = CarrierPostNL::NAME): bool
{
    return createShipmentOptions(
        $countryId,
        $carrier,
        [ShipmentOption::RECEIPT_CODE => true],
        false,
        ['deliveryType' => $deliveryType]
    )->resolve()->option(ShipmentOption::RECEIPT_CODE);
}

it('allows receipt code on standard delivery', function () {
    expect(receiptCodeFor(DeliveryType::STANDARD_NAME))->toBeTrue();
});

it('refuses receipt code on every non-standard delivery type', function (string $deliveryType) {
    expect(receiptCodeFor($deliveryType))->toBeFalse();
})->with([
    DeliveryType::MORNING_NAME,
    DeliveryType::EVENING_NAME,
    DeliveryType::PICKUP_NAME,
    DeliveryType::SAME_DAY_NAME,
    DeliveryType::EXPRESS_NAME,
    DeliveryType::EARLY_MORNING_NAME,
]);

it('treats an order without stored delivery options as standard', function () {
    // The admin New Shipment form creates shipments for orders that never passed the widget.
    $shipmentOptions = createShipmentOptions('NL', CarrierPostNL::NAME, [
        ShipmentOption::RECEIPT_CODE => true,
    ]);

    expect($shipmentOptions->resolve()->option(ShipmentOption::RECEIPT_CODE))->toBeTrue();
});

/**
 * The API validates country and carrier. The module does not ask capabilities per delivery type, so
 * that rule is the module's.
 */
it('leaves country and carrier to the api, and keeps only the delivery-type rule', function () {
    expect(receiptCodeFor(DeliveryType::STANDARD_NAME, 'BE'))->toBeTrue()
        ->and(receiptCodeFor(DeliveryType::STANDARD_NAME, 'NL', 'dhlforyou'))->toBeTrue()
        ->and(receiptCodeFor(DeliveryType::EVENING_NAME, 'BE'))->toBeFalse();
});

it('refuses receipt code when it was explicitly declined', function () {
    // The fallback is forced to true, so false here can only come from the explicit choice.
    $shipmentOptions = createShipmentOptions('NL', CarrierPostNL::NAME, [
        ShipmentOption::RECEIPT_CODE => false,
    ], true, ['deliveryType' => DeliveryType::STANDARD_NAME]);

    expect($shipmentOptions->resolve()->option(ShipmentOption::RECEIPT_CODE))->toBeFalse();
});

it('falls back to the configured default when the live options carry no choice', function () {
    $shipmentOptions = createShipmentOptions(
        'NL',
        CarrierPostNL::NAME,
        [],
        true,
        ['deliveryType' => DeliveryType::STANDARD_NAME]
    );

    expect($shipmentOptions->resolve()->option(ShipmentOption::RECEIPT_CODE))->toBeTrue();
});

it('refuses receipt code without a choice anywhere', function () {
    $shipmentOptions = createShipmentOptions(
        'NL',
        CarrierPostNL::NAME,
        [],
        false,
        ['deliveryType' => DeliveryType::STANDARD_NAME]
    );

    expect($shipmentOptions->resolve()->option(ShipmentOption::RECEIPT_CODE))->toBeFalse();
});
