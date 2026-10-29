<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\ShipmentOptions\ShipmentOptionsForm;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

function createNewShipmentBlockFor(?string $deliveryTypeName, string $incrementId = '100000042'): ShipmentOptionsForm
{
    // Permissive says yes to everything, so a refused option is the module's own rule.
    return createShipmentOptionsFormWith(CapabilitySet::permissive(), [
        'getIncrementId'  => $incrementId,
        'deliveryOptions' => json_encode(
            null === $deliveryTypeName ? [] : ['deliveryType' => $deliveryTypeName]
        ),
    ], ['POSTNL']);
}

it('leaves receipt code to capabilities whatever the delivery type', function (string $deliveryType) {
    mockLoggerFacade()->shouldReceive('warning');

    // Permissive says yes to everything, so a missing option here would be a module rule of its own.
    $block = createNewShipmentBlockFor($deliveryType);

    expect(formPackageType($block, 'postnl', PackageType::PACKAGE_NAME)['options'])->toContain(ShipmentOption::RECEIPT_CODE);
})->with(['evening', 'teleport']);

it('defaults silently when the order carries no delivery type', function () {
    mockLoggerFacade()->shouldNotReceive('warning');

    expect(createNewShipmentBlockFor(null)->storedDeliveryValue())->toBe('standard|');
});

it('logs delivery options that do not build once per form', function () {
    mockLoggerFacade()->shouldReceive('warning')->once()->withArgs(static function (string $message): bool {
        return false !== strpos($message, 'Unreadable delivery options');
    });

    // A delivery type that is no name: the known shape fails to build.
    $block = createShipmentOptionsFormWith(CapabilitySet::permissive(), [
        'deliveryOptions' => json_encode(['deliveryType' => ['standard'], 'carrier' => 'postnl']),
    ]);

    expect($block->storedDeliveryValue())->toBe('standard|')
        ->and($block->storedDeliveryValue())->toBe('standard|');
});

it('logs a pickup without a pickup location and shows standard delivery', function () {
    mockLoggerFacade()->shouldReceive('warning')->once()
        ->with(Mockery::pattern('/order 100000042/'), Mockery::hasKey('error'));

    expect(createNewShipmentBlockFor('pickup')->storedDeliveryValue())->toBe('standard|');
});
