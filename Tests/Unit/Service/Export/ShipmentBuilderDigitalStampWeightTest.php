<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;

const DIGITAL_STAMP_DEFAULT_WEIGHT_PATH = 'myparcelnl_magento_postnl_settings/digital_stamp/default_weight';

/**
 * The weight a digital stamp export sends, built from items of 2 x 120 g.
 *
 * @param array $options        what the export posts
 * @param int   $defaultWeight  the configured default digital stamp weight; 0 is not set
 */
function builtDigitalStampWeight(array $options, int $defaultWeight = 0): int
{
    $config = createExportConfig('test-api-key', null, ['print/weight_indication' => 'gram']);
    $config->shouldReceive('getConfigValue')->andReturnUsing(
        static function (string $path, $storeId = null) use ($config, $defaultWeight) {
            if (DIGITAL_STAMP_DEFAULT_WEIGHT_PATH === $path) {
                // Magento config is a string; a setting saved empty is ''.
                return $defaultWeight ? (string) $defaultWeight : '';
            }

            return 0 === strpos($path, Config::XML_PATH_GENERAL)
                ? $config->getGeneralConfig(substr($path, strlen(Config::XML_PATH_GENERAL)), $storeId)
                : null;
        }
    );

    [$builder, $track] = createConvertibleShipmentBuilder(
        ['carrier' => CarrierPostNL::NAME, 'deliveryType' => 'standard', 'packageType' => 'digital_stamp'],
        'test-api-key',
        1,
        null,
        ['items' => [createShipmentItem(['weight' => 120.0, 'qty' => 2])]],
        $config
    );

    $shipment = $builder->build(
        $track,
        ['carrier' => CarrierPostNL::NAME, 'package_type' => 'digital_stamp', 'insurance' => 0] + $options,
        1
    );

    return $shipment->getShipment()->getPhysicalProperties()->getWeight();
}

it('weighs a digital stamp at the weight posted with the export', function () {
    expect(builtDigitalStampWeight(['digital_stamp_weight' => '500'], 300))->toBe(500);
});

it('weighs a digital stamp at the configured default when the export posts no weight', function () {
    expect(builtDigitalStampWeight([], 300))->toBe(300);
});

it('weighs a digital stamp by its items when neither a posted nor a default weight is set', function () {
    expect(builtDigitalStampWeight([]))->toBe(240);
});
