<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DropOffSettings;

const DROP_OFF_POSTNL = 'myparcelnl_magento_postnl_settings/';

/** @param array<int,array<string,string>> $productRows product id => myparcel_* attribute => value */
function dropOffSettingsFor(array $rowsByStore, array $productRows = []): DropOffSettings
{
    return new DropOffSettings(configWithStoreRows($rowsByStore), createCartShippingRules([], $productRows));
}

it('lists the active drop-off days of the store with their cutoff times, without same day', function () {
    $settings = dropOffSettingsFor([5 => [
        DROP_OFF_POSTNL . 'drop_off_days/day_1_active'           => '1',
        DROP_OFF_POSTNL . 'drop_off_days/cutoff_time_1'          => '17,00,00',
        DROP_OFF_POSTNL . 'drop_off_days/day_2_active'           => '1',
        DROP_OFF_POSTNL . 'drop_off_days/cutoff_time_2'          => '16,30,00',
        DROP_OFF_POSTNL . 'drop_off_days/cutoff_time_same_day_2' => '10,00,00',
        DROP_OFF_POSTNL . 'drop_off_days/day_3_active'           => '0',
    ]]);

    expect($settings->getDropOffDays('postnl', 5))->toEqual([
        (object) ['weekday' => 1, 'cutoffTime' => '17:00'],
        (object) ['weekday' => 2, 'cutoffTime' => '16:30'],
    ]);
});

it('reads the delivery days window and the drop-off delay of the store', function () {
    $settings = dropOffSettingsFor([5 => [
        Config::XML_PATH_DELIVERY_DAYS_WINDOW => '3',
        Config::XML_PATH_DROP_OFF_DELAY       => '2',
    ]]);

    expect($settings->getDeliveryDaysWindow(5))->toBe(3)
        ->and($settings->getDropOffDelay([], 5))->toBe(2);
});

it('takes the longer of the configured and the product drop-off delay', function (string $productDelay, int $expected) {
    $settings = dropOffSettingsFor([5 => [Config::XML_PATH_DROP_OFF_DELAY => '2']], [1 => ['myparcel_dropoff_delay' => $productDelay]]);

    expect($settings->getDropOffDelay([quoteItemFor(1)], 5))->toBe($expected);
})->with([
    'a product needs longer' => ['4', 4],
    'the setting is longer'  => ['1', 2],
]);

it('reads the current store when no store is given', function () {
    $settings = dropOffSettingsFor([1 => [Config::XML_PATH_DELIVERY_DAYS_WINDOW => '4']]);

    expect($settings->getDeliveryDaysWindow())->toBe(4);
});
