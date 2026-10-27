<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\Export\OrderShipmentOptions;

/** Precedence only: what the order stored, then package. */
function packageTypeOf(array $stored, int $fallbackType = PackageType::PACKAGE): int
{
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getPackageType')->andReturn($fallbackType);

    return createOrderShipmentOptions([], $stored, $defaultOptions)->packageTypeToShip();
}

it('takes the package type the order stored', function () {
    $result = packageTypeOf(['packageType' => 'digital_stamp']);

    expect($result)->toBe(PackageType::DIGITAL_STAMP);
});

it('falls through to package when the order stored none', function () {
    $result = packageTypeOf([]);

    expect($result)->toBe(PackageType::PACKAGE);
});

it('falls through to the default package type when the order stored none', function () {
    expect(packageTypeOf([], PackageType::MAILBOX))->toBe(PackageType::MAILBOX);
});

it('keeps the stored package type when an age check applies', function () {
    // Whether a mailbox can carry an age check is the account's answer, asked at checkout.
    $result = packageTypeOf(['packageType' => 'mailbox']);

    expect($result)->toBe(PackageType::MAILBOX);
});

it('leaves a pickup on the type the precedence resolved, rather than forcing a package', function () {
    $result = packageTypeOf(['packageType' => 'mailbox', 'isPickup' => true]);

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

    $options = new OrderShipmentOptions($objectManager, createOrder(['deliveryOptions' => '']), $defaultOptions);

    expect($options->deliveryOptionsToShip()->getCarrier())->toBe('postnl');
});
