<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\ShipmentOptions\ShipmentOptionsForm;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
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

/** @return string[] the options the form renders for a PostNL package; receipt code is offered for standard delivery only */
function postnlPackageOptions(ShipmentOptionsForm $form): array
{
    return formPackageType($form, 'postnl', PackageType::PACKAGE_NAME)['options'];
}

it('resolves a known delivery type without logging', function () {
    $logger = mockLoggerFacade();
    $logger->shouldNotReceive('warning');

    expect(postnlPackageOptions(createNewShipmentBlockFor('evening')))
        ->not->toContain(ShipmentOption::RECEIPT_CODE)
        ->toContain(ShipmentOption::SIGNATURE);
});

it('resolves early morning rather than silently substituting standard', function () {
    $logger = mockLoggerFacade();
    $logger->shouldNotReceive('warning');

    expect(postnlPackageOptions(createNewShipmentBlockFor('early_morning')))->not->toContain(ShipmentOption::RECEIPT_CODE);
});

it('returns null rather than standard when the stored delivery type is unrecognised', function () {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('warning')
        ->once()
        ->withArgs(function (string $message): bool {
            return false !== strpos($message, 'teleport')
                && false !== strpos($message, '100000042');
        });

    // Real capabilities, so the form asks the delivery type for each package type and option.
    $block = createShipmentOptionsFormWith(CapabilitySet::fromApiResults([capabilityResult()]), [
        'getIncrementId'  => '100000042',
        'deliveryOptions' => json_encode(['deliveryType' => 'teleport']),
    ]);

    expect($block->getFormCarriers())->not->toBe([]);
});

it('withholds the receipt code option when the delivery type is unrecognised', function () {
    mockLoggerFacade()->shouldReceive('warning');

    // A false here is the module's own standard-only rule beating the permissive answer.
    $block = createNewShipmentBlockFor('teleport');

    expect(postnlPackageOptions($block))
        ->not->toContain(ShipmentOption::RECEIPT_CODE)
        ->toContain(ShipmentOption::SIGNATURE);
});

it('defaults silently when the order carries no delivery type', function () {
    $logger = mockLoggerFacade();
    $logger->shouldNotReceive('warning');

    expect(postnlPackageOptions(createNewShipmentBlockFor(null)))->toContain(ShipmentOption::RECEIPT_CODE);
});

it('logs delivery options that do not build once per form', function () {
    mockLoggerFacade()->shouldReceive('warning')->once()->withArgs(static function (string $message): bool {
        return false !== strpos($message, 'Unreadable delivery options');
    });

    // A delivery type that is no name: the known shape fails to build, and the form reads it as standard.
    $block = createShipmentOptionsFormWith(CapabilitySet::permissive(), [
        'deliveryOptions' => json_encode(['deliveryType' => ['standard'], 'carrier' => 'postnl']),
    ], ['POSTNL']);

    expect(postnlPackageOptions($block))->toContain(ShipmentOption::RECEIPT_CODE);
});

it('reads the delivery type of the legacy time shape', function () {
    mockLoggerFacade()->shouldNotReceive('warning');

    $block = createShipmentOptionsFormWith(CapabilitySet::permissive(), [
        'deliveryOptions' => json_encode(['carrier' => 'postnl', 'time' => [['type' => DeliveryType::EVENING]]]),
    ], ['POSTNL']);

    // A standard read would offer receipt code.
    expect(postnlPackageOptions($block))->not->toContain(ShipmentOption::RECEIPT_CODE);
});

it('logs a pickup without a pickup location and shows standard delivery', function () {
    mockLoggerFacade()->shouldReceive('warning')->once()
        ->with(Mockery::pattern('/order 100000042/'), Mockery::hasKey('error'));

    $block = createNewShipmentBlockFor('pickup');

    expect(postnlPackageOptions($block))->toContain(ShipmentOption::RECEIPT_CODE);
});
