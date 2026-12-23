<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\Config;

/** DefaultOptions for an order whose checkout stored $chosenOptions, on top of a standard delivery. */
function createDefaultOptionsWithChosen(array $chosenOptions): DefaultOptions
{
    $stored = $chosenOptions + ['carrier' => 'postnl', 'deliveryType' => 'standard'];

    return new DefaultOptions(createOrder(['deliveryOptions' => json_encode($stored)]));
}

it('resolves a known package type name without logging', function () {
    $logger = mockLoggerFacade([Config::class => createConfig()]);
    $logger->shouldNotReceive('warning');

    $options = createDefaultOptionsWithChosen(['packageType' => 'digital_stamp']);

    expect($options->getPackageType())->toBe(PackageType::DIGITAL_STAMP);
});

it('resolves pallet and envelope', function () {
    mockLoggerFacade([Config::class => createConfig()]);

    expect(createDefaultOptionsWithChosen(['packageType' => 'pallet'])->getPackageType())
        ->toBe(PackageType::PALLET)
        ->and(createDefaultOptionsWithChosen(['packageType' => 'envelope'])->getPackageType())
        ->toBe(PackageType::ENVELOPE);
});

it('falls back to package and logs when the stored name is unknown', function () {
    $logger = mockLoggerFacade([Config::class => createConfig()]);
    $logger->shouldReceive('warning')
        ->once()
        ->withArgs(function (string $message): bool {
            return false !== strpos($message, 'pallet_xl')
                && false !== strpos($message, PackageType::DEFAULT_NAME);
        });

    $options = createDefaultOptionsWithChosen(['packageType' => 'pallet_xl']);

    expect($options->getPackageType())->toBe(PackageType::PACKAGE);
});

it('defaults silently when no package type was stored at all', function () {
    $logger = mockLoggerFacade([Config::class => createConfig()]);
    $logger->shouldNotReceive('warning');

    expect(createDefaultOptionsWithChosen([])->getPackageType())->toBe(PackageType::PACKAGE);
});

it('returns an unrecognised package type name verbatim, without logging', function () {
    $logger = mockLoggerFacade([Config::class => createConfig()]);
    $logger->shouldNotReceive('warning');

    expect(createDefaultOptionsWithChosen(['packageType' => 'pallet_xl'])->getPackageTypeName())
        ->toBe('pallet_xl')
        ->not->toBe(PackageType::PACKAGE_NAME);
});

it('returns a recognised package type name verbatim too', function () {
    mockLoggerFacade([Config::class => createConfig()]);

    expect(createDefaultOptionsWithChosen(['packageType' => 'digital_stamp'])->getPackageTypeName())
        ->toBe('digital_stamp');
});

it('returns null when the order stores no package type', function () {
    mockLoggerFacade([Config::class => createConfig()]);

    expect(createDefaultOptionsWithChosen([])->getPackageTypeName())->toBeNull();
});
