<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Sdk\Model\Carrier\CarrierDPD;
use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;

/**
 * The weight a digital stamp export sends, built from items of 2 x 120 g.
 *
 * @param array              $options        what the export posts
 * @param array<string, int> $defaultWeights the configured default digital stamp weight per carrier name
 * @param string             $carrier        the carrier of the shipment
 */
function builtDigitalStampWeight(array $options, array $defaultWeights = [], string $carrier = CarrierPostNL::NAME): int
{
    $config = createExportConfig('test-api-key', null, ['print/weight_indication' => 'gram']);
    $config->shouldReceive('getConfigValue')->andReturnUsing(
        static function (string $path, $storeId = null) use ($config, $defaultWeights) {
            foreach ($defaultWeights as $carrierName => $weight) {
                if (Config::getCarrierPath($carrierName) . 'digital_stamp/default_weight' === $path) {
                    // Magento config is a string; a setting saved empty is ''.
                    return $weight ? (string) $weight : '';
                }
            }

            return 0 === strpos($path, Config::XML_PATH_GENERAL)
                ? $config->getGeneralConfig(substr($path, strlen(Config::XML_PATH_GENERAL)), $storeId)
                : null;
        }
    );

    [$builder, $track] = createConvertibleShipmentBuilder(
        ['carrier' => $carrier, 'deliveryType' => 'standard', 'packageType' => 'digital_stamp'],
        'test-api-key',
        1,
        null,
        ['items' => [createShipmentItem(['weight' => 120.0, 'qty' => 2])]],
        $config
    );

    $shipment = $builder->build(
        $track,
        ['carrier' => $carrier, 'package_type' => 'digital_stamp', 'insurance' => 0] + $options,
        1
    );

    return $shipment->getShipment()->getPhysicalProperties()->getWeight();
}

it('weighs a digital stamp at the weight posted with the export', function () {
    expect(builtDigitalStampWeight(['digital_stamp_weight' => '500'], [CarrierPostNL::NAME => 300]))->toBe(500);
});

it('weighs a digital stamp at the configured default when the export posts no weight', function () {
    expect(builtDigitalStampWeight([], [CarrierPostNL::NAME => 300]))->toBe(300);
});

it('weighs a digital stamp at the configured default of the shipment\'s carrier', function () {
    expect(builtDigitalStampWeight([], [CarrierPostNL::NAME => 300, CarrierDPD::NAME => 50], CarrierDPD::NAME))->toBe(50);
});

it('weighs a digital stamp by its items when neither a posted nor a default weight is set', function () {
    expect(builtDigitalStampWeight([]))->toBe(240);
});
