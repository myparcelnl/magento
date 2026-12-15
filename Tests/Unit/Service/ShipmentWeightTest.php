<?php

declare(strict_types=1);

use Magento\Sales\Model\Order\Shipment\Track;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Service\Weight;

function weightFor(array $configValues = []): Weight
{
    return new Weight(createConfig($configValues));
}

it('uses the preset weight and never touches the shipment', function () {
    // No getShipment() expectation: a call here would mean the preset stopped short-circuiting.
    $track = Mockery::mock(Track::class);

    $weight = weightFor()->getShipmentWeightInGrams($track, PackageType::DIGITAL_STAMP, 500);

    expect($weight)->toBe(500);
});

it('falls back to the item weights when no digital stamp weight is preset anywhere', function () {
    // Nothing posted and no default configured gives a preset of 0, and the API refuses a zero weight.
    $shipment = createShipment(['getItems' => [
        createShipmentItem(['weight' => 120.0, 'qty' => 2]),
    ]]);
    $track = createShipmentTrack(['getShipment' => $shipment]);

    $weight = weightFor(['print/weight_indication' => 'gram'])->getShipmentWeightInGrams($track, PackageType::DIGITAL_STAMP, 0);

    expect($weight)->toBe(240);
});

it('ignores a digital stamp preset for any other package type', function () {
    // The export passes the preset for every package type; only a digital stamp may use it.
    $shipment = createShipment(['getItems' => [
        createShipmentItem(['weight' => 120.0, 'qty' => 2]),
    ]]);
    $track = createShipmentTrack(['getShipment' => $shipment]);

    $weight = weightFor(['print/weight_indication' => 'gram'])->getShipmentWeightInGrams($track, PackageType::PACKAGE, 500);

    expect($weight)->toBe(240);
});

it('sums item weight times quantity plus the empty package weight, in grams', function () {
    $weight   = weightFor(['print/weight_indication' => 'gram', 'empty_package_weight/package' => '50']);
    $shipment = createShipment(['getItems' => [
        createShipmentItem(['weight' => 300.0, 'qty' => 2]),
        createShipmentItem(['weight' => 150.0, 'qty' => 1]),
    ]]);
    $track = createShipmentTrack(['getShipment' => $shipment]);

    $grams = $weight->getShipmentWeightInGrams($track, PackageType::PACKAGE);

    expect($grams)->toBe(2 * 300 + 150 + 50);
});

it('sums item weight times quantity plus the empty package weight, in kilo mode', function () {
    $weight   = weightFor(['print/weight_indication' => 'kilo', 'empty_package_weight/mailbox' => '20']);
    $shipment = createShipment(['getItems' => [
        createShipmentItem(['weight' => 1.5, 'qty' => 2]),
    ]]);
    $track = createShipmentTrack(['getShipment' => $shipment]);

    $grams = $weight->getShipmentWeightInGrams($track, PackageType::MAILBOX);

    expect($grams)->toBe((int) (1.5 * 2 * 1000) + 20);
});

it('floors a zero-weight shipment at Weight::DEFAULT_WEIGHT', function () {
    $weight   = weightFor(['print/weight_indication' => 'gram']);
    $shipment = createShipment(['getItems' => [
        createShipmentItem(['weight' => 0.0, 'qty' => 1]),
    ]]);
    $track = createShipmentTrack(['getShipment' => $shipment]);

    $grams = $weight->getShipmentWeightInGrams($track, PackageType::PACKAGE);

    expect($grams)->toBe(Weight::DEFAULT_WEIGHT);
});
