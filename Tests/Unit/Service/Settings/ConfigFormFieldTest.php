<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\Settings\ConfigFormField;

it('names a field the way the settings form posts it', function () {
    $path = 'myparcelnl_magento_postnl_settings/default_options/insurance_local_amount';

    // A template appends [value], as dynamic_settings.phtml does for its own controls.
    expect(ConfigFormField::getName($path))->toBe("config[$path]")
        ->and(ConfigFormField::getHtmlId($path))->toBe('myparcelnl_magento_postnl_settings_default_options_insurance_local_amount');
});
