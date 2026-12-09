<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\Export\OrderShipmentOptions;

/** Precedence only: the explicit option, then what the checkout stored, then package. */
function packageTypeOf(array $options, array $stored, int $fallbackType = PackageType::PACKAGE): int
{
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getPackageType')->andReturn($fallbackType);

    return createOrderShipmentOptions($options, $stored, $defaultOptions)->packageType();
}

it('lets an explicit numeric package type option win', function () {
    $result = packageTypeOf(['package_type' => PackageType::MAILBOX], ['packageType' => 'digital_stamp']);

    expect($result)->toBe(PackageType::MAILBOX);
});

it('resolves an explicit named package type option via the name map', function () {
    $result = packageTypeOf(['package_type' => 'mailbox'], []);

    expect($result)->toBe(PackageType::MAILBOX);
});

it('falls through to the checkout delivery option when no option is explicitly chosen', function () {
    $result = packageTypeOf([], ['packageType' => 'digital_stamp']);

    expect($result)->toBe(PackageType::DIGITAL_STAMP);
});

it('falls through to package when nothing is chosen anywhere', function () {
    $result = packageTypeOf([], []);

    expect($result)->toBe(PackageType::PACKAGE);
});

it('falls through to the default package type when the checkout stored none', function () {
    expect(packageTypeOf([], [], PackageType::MAILBOX))->toBe(PackageType::MAILBOX);
});

it('falls back to package when the explicit option name is unmapped and nothing is stored', function () {
    $result = packageTypeOf(['package_type' => 'not-a-real-type'], []);

    expect($result)->toBe(PackageType::PACKAGE);
});

it('keeps the stored package type when an age check applies', function () {
    // Whether a mailbox can carry an age check is the account's answer, asked at checkout.
    $result = packageTypeOf([ShipmentOption::AGE_CHECK => true], ['packageType' => 'mailbox']);

    expect($result)->toBe(PackageType::MAILBOX);
});

it('leaves a pickup on the type the precedence resolved, rather than forcing a package', function () {
    $result = packageTypeOf([], ['packageType' => 'mailbox', 'isPickup' => true]);

    expect($result)->toBe(PackageType::MAILBOX);
});

it('reads an empty delivery options column as no choice, rather than failing to parse it', function () {
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getCarrierName')->andReturn('postnl');

    $objectManager = Mockery::mock(Magento\Framework\ObjectManagerInterface::class);
    $objectManager->shouldReceive('get')
        ->with(Magento\Framework\Serialize\Serializer\Json::class)
        ->andReturn(new Magento\Framework\Serialize\Serializer\Json());
    $objectManager->shouldReceive('get')->with(\MyParcelNL\Magento\Service\Dating::class)->andReturn(datingOn(date('Y-m-d')));

    $options = new OrderShipmentOptions($objectManager, createOrder(['deliveryOptions' => '']), [], $defaultOptions);

    expect($options->deliveryOptions()->getCarrier())->toBe('postnl');
});
