<?php

declare(strict_types=1);

use Magento\Framework\Exception\LocalizedException;
use MyParcelNL\Magento\Service\ShipmentOptions\ModalPickupLocations;
use MyParcelNL\Magento\Service\ShipmentOptions\PickupLocations as PickupLocationsService;

function pickupLocationsAnswer(PickupLocationsService $service, int $orderCount = 1, array $ticked = ['signature']): array
{
    return (new ModalPickupLocations($service))->answer(array_fill(0, $orderCount, createOrder()), 'postnl', $ticked);
}

it('answers the locations near the shipping address of the order', function () {
    $service = Mockery::mock(PickupLocationsService::class);
    $service->shouldReceive('fetchNear')->with(Mockery::any(), 'postnl', false)->andReturn([['location_code' => '176227']]);

    expect(pickupLocationsAnswer($service))->toBe(['locations' => [['location_code' => '176227']]]);
});

it('asks without parcel lockers when the modal shows the age check ticked', function () {
    $service = Mockery::mock(PickupLocationsService::class);
    $service->shouldReceive('fetchNear')->with(Mockery::any(), 'postnl', true)->once()->andReturn([]);

    expect(pickupLocationsAnswer($service, 1, ['signature', 'age_check']))->toBe(['locations' => []]);
});

it('answers an error the merchant can read when the locations cannot be loaded', function () {
    mockLoggerFacade()->shouldReceive('notice');
    $service = Mockery::mock(PickupLocationsService::class);
    $service->shouldReceive('fetchNear')->andThrow(new RuntimeException('the pickup locations request was refused'));

    pickupLocationsAnswer($service);
})->throws(LocalizedException::class, 'MyParcel could not load the pickup locations');

it('refuses more than one order', function () {
    pickupLocationsAnswer(Mockery::mock(PickupLocationsService::class), 2);
})->throws(LocalizedException::class);
