<?php

declare(strict_types=1);

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Model\Sales\Repository\DeliveryRepository;

/** The drop-off day the checkout stores with the order. */
function deliveryRepositoryOn(string $storeToday): DeliveryRepository
{
    $storeManager = Mockery::mock(StoreManagerInterface::class);
    $storeManager->shouldReceive('getStore')->andThrow(new RuntimeException("no store"));

    $session = Mockery::mock(Session::class);
    $session->shouldReceive('isLoggedIn')->andReturn(false);

    return new DeliveryRepository(
        Mockery::mock(Context::class)->shouldIgnoreMissing(),
        $storeManager,
        $session,
        Mockery::mock(ModuleListInterface::class),
        datingOn($storeToday)
    );
}

it('drops off a delivery the day before, and two days before a Monday', function (string $date, string $dropOff) {
    expect(deliveryRepositoryOn('2026-12-22')->getDropOffDayFromDeliveryOptions(['date' => $date], createOrder()))
        ->toBe($dropOff);
})->with([
    'Tuesday'  => ['2026-12-29 00:00:00', '2026-12-28'],
    'Saturday' => ['2026-12-26 00:00:00', '2026-12-25'],
    'Monday'   => ['2026-12-28 00:00:00', '2026-12-26'],
]);

it('drops off tomorrow in the store calendar when the checkout chose no date', function () {
    // Far from the server's today, so a server-clock answer fails.
    expect(deliveryRepositoryOn('2030-06-14')->getDropOffDayFromDeliveryOptions(['date' => ''], createOrder()))
        ->toBe('2030-06-15');
});

it('gives no drop-off day when the delivery options hold no date key', function () {
    expect(deliveryRepositoryOn('2026-12-22')->getDropOffDayFromDeliveryOptions([], createOrder()))->toBeNull();
});
