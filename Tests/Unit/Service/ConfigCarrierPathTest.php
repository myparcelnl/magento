<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\Config;

it('derives every legacy carrier path from the carrier name', function () {
    foreach (legacyCarriers() as $carrier) {
        $path = Config::getCarrierPath($carrier);

        expect($path)->toBe("myparcelnl_magento_{$carrier}_settings/")
            ->and(Config::getCarrierFromPath($path . 'delivery/active'))->toBe($carrier);
    }
});

it('derives a path for a carrier the module has no settings for', function () {
    expect(Config::getCarrierPath('hoopla'))->toBe('myparcelnl_magento_hoopla_settings/')
        ->and(Config::getCarrierFromPath('myparcelnl_magento_hoopla_settings/delivery/active'))->toBe('hoopla');
});

it('names any settings section, also one that is not a carrier', function () {
    expect(Config::getCarrierFromPath('myparcelnl_magento_dynamic_settings/x/insurance_local_amount'))->toBe('dynamic');
});

it('names no carrier for a path outside a carrier section', function (string $path) {
    expect(Config::getCarrierFromPath($path))->toBeNull();
})->with([
    'general'        => 'myparcelnl_magento_general/print/export_mode',
    'another module' => 'carriers/flatrate/active',
    'not a prefix'   => 'x_myparcelnl_magento_postnl_settings/delivery/active',
]);
