<?php

declare(strict_types=1);

use MyParcelNL\Sdk\Model\Carrier\CarrierDHLForYou;
use MyParcelNL\Sdk\Model\Shipment\Carrier as SdkCarrier;

/** Give the stored delivery options of a DHL For You pickup in Germany. */
function pickupCheckoutOptions(): array
{
    return [
        'carrier'        => CarrierDHLForYou::NAME,
        'deliveryType'   => 'pickup',
        'isPickup'       => true,
        'date'           => '2026-08-20',
        'pickupLocation' => [
            'location_name' => 'Shop',
            'location_code' => 'X1',
            'street'        => 'Main',
            'number'        => '1',
            'postal_code'   => '1000AA',
            'city'          => 'Berlin',
            'cc'            => 'DE',
        ],
    ];
}

it('keeps the pickup location of the stored carrier', function () {
    [$builder, $track] = createConvertibleShipmentBuilder(pickupCheckoutOptions());

    $shipment = $builder->build($track)->getShipment();

    expect(builtShipmentIsPickup($shipment))->toBeTrue();
    expect(builtShipmentPickupPostalCode($shipment))->toBe('1000AA');
});

it('sends the carrier the order stored, not the default carrier', function () {
    [$builder, $track] = createConvertibleShipmentBuilder(['carrier' => CarrierDHLForYou::NAME, 'deliveryType' => 'standard']);

    expect($builder->build($track)->getShipment()->getCarrier())->toBe(SdkCarrier::toId('DHL_FOR_YOU'));
});

it('refuses a stored pickup without a location, never ships it home under the default carrier', function () {
    // Not the default carrier: an export that put the default carrier in its place would ship it home.
    [$builder, $track] = createConvertibleShipmentBuilder([
        'carrier'      => CarrierDHLForYou::NAME,
        'deliveryType' => 'pickup',
        'isPickup'     => true,
        'date'         => '2026-08-20',
    ]);

    $build = fn () => $builder->build($track);

    // Both catch sites prefix the increment id, so the builder adds no order prefix of its own.
    expect($build)->toThrow(RuntimeException::class, 'pickup location cannot be read')
        ->and($build)->toThrow(function (RuntimeException $e) {
            expect($e->getMessage())->not->toContain('Order ');
        });
});
