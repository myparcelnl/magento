<?php

declare(strict_types=1);

use Magento\Quote\Model\Quote;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\Config;

/** The default digital stamp weight comes from the settings of the carrier asked for. */
function defaultOptionsWithStampWeights(array $weightByPath): DefaultOptions
{
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getConfigValue')->andReturnUsing(
        static fn (string $path, $storeId = null) => $weightByPath[$path] ?? null
    );
    mockLoggerFacade([Config::class => $config]);

    $quote = Mockery::mock(Quote::class);
    $quote->shouldReceive('getData')->andReturn(null);
    $quote->shouldReceive('getStoreId')->andReturn(1);

    return new DefaultOptions($quote);
}

it('reads the default digital stamp weight of the carrier it is asked for', function () {
    $defaults = defaultOptionsWithStampWeights([
        'myparcelnl_magento_postnl_settings/digital_stamp/default_weight' => '20',
        'myparcelnl_magento_dpd_settings/digital_stamp/default_weight'    => '50',
    ]);

    expect($defaults->getDigitalStampDefaultWeight('dpd'))->toBe(50)
        ->and($defaults->getDigitalStampDefaultWeight('postnl'))->toBe(20);
});

it('answers 0 when the carrier has no default digital stamp weight', function () {
    expect(defaultOptionsWithStampWeights([])->getDigitalStampDefaultWeight('dpd'))->toBe(0);
});
