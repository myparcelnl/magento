<?php

declare(strict_types=1);

use Magento\Config\Model\ResourceModel\Config\Data\CollectionFactory;
use Magento\Framework\App\Config\Scope\Converter;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\ScopeInterface;
use MyParcelNL\Magento\App\Config\Source\GeneratedDefaults;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Hash\Fingerprint;
use MyParcelNL\Magento\Tests\Helpers\MyParcelTokenLifecycleHarness;
use Psr\Log\LoggerInterface;

function generatedDefaults(
    MyParcelTokenLifecycleHarness $harness,
    bool $dbAvailable = true,
    ?LoggerInterface $logger = null,
    ?CollectionFactory $collectionFactory = null
): GeneratedDefaults {
    $deploymentConfig = Mockery::mock(DeploymentConfig::class);
    $deploymentConfig->shouldReceive('isDbAvailable')->andReturn($dbAvailable);

    return new GeneratedDefaults(
        $deploymentConfig,
        $collectionFactory ?? $harness->collectionFactory(),
        new Converter(),
        new Fingerprint(),
        $logger ?? Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing()
    );
}

/** Stores an api key at a scope and its account's contract for these carriers at default scope. */
function storeAccount(MyParcelTokenLifecycleHarness $harness, string $apiKey, array $v2Carriers, string $scope = 'default', int $scopeId = 0): void
{
    $harness->save(Config::XML_PATH_API_KEY, $apiKey, $scope, $scopeId);

    foreach (contractRowsFor($v2Carriers, $apiKey) as $path => $row) {
        $harness->save($path, $row, 'default', 0);
    }
}

it('answers the general defaults without an account', function () {
    $source = generatedDefaults(new MyParcelTokenLifecycleHarness());

    expect($source->get('default/myparcelnl_magento_general/print/paper_type'))->toBe('A4')
        ->and($source->get('default/myparcelnl_magento_general/date_settings/deliverydays_window'))->toBe('7')
        ->and($source->get('default/myparcelnl_magento_postnl_settings'))->toBeNull();
});

it('answers the general defaults while the database is not available', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    storeAccount($harness, 'key-a', ['POSTNL']);

    $source = generatedDefaults($harness, false);

    expect($source->get('default/myparcelnl_magento_general/print/paper_type'))->toBe('A4')
        ->and($source->get('default/myparcelnl_magento_postnl_settings'))->toBeNull();
});

it('switches every carrier of every account on the install off', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    storeAccount($harness, 'key-a', ['POSTNL', 'HOOPLA']);
    storeAccount($harness, 'key-b', ['DPD'], ScopeInterface::SCOPE_WEBSITES, 2);

    $source = generatedDefaults($harness);

    expect($source->get('default/myparcelnl_magento_postnl_settings/delivery/active'))->toBe('0')
        ->and($source->get('default/myparcelnl_magento_hoopla_settings/delivery/active'))->toBe('0')
        ->and($source->get('default/myparcelnl_magento_dpd_settings/delivery/active'))->toBe('0')
        ->and($source->get('default/myparcelnl_magento_gls_settings'))->toBeNull();
});

it('gives the Belgian insurance cap a default', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    storeAccount($harness, 'key-a', ['POSTNL']);

    expect(generatedDefaults($harness)->get('default/myparcelnl_magento_postnl_settings/default_options/insurance_belgium_amount'))
        ->toBe('0');
});

it('answers the default scope only, so a saved website or store row always wins', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    storeAccount($harness, 'key-a', ['POSTNL'], ScopeInterface::SCOPE_STORES, 3);

    expect(array_keys(generatedDefaults($harness)->get()))->toBe(['default']);
});

it('skips an account row it cannot read', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(Config::XML_PATH_API_KEY, 'key-a', 'default', 0);
    $harness->save(settingsPathFor('key-a'), '{not json', 'default', 0);
    storeAccount($harness, 'key-b', ['POSTNL'], ScopeInterface::SCOPE_WEBSITES, 2);
    $logger = Mockery::mock(LoggerInterface::class);
    $logger->shouldNotReceive('error');

    $source = generatedDefaults($harness, true, $logger);

    expect($source->get('default/myparcelnl_magento_general/print/paper_type'))->toBe('A4')
        ->and($source->get('default/myparcelnl_magento_postnl_settings/delivery/active'))->toBe('0');
});

it('keeps the general defaults and logs when the rows cannot be read', function () {
    $factory = Mockery::mock(CollectionFactory::class);
    $factory->shouldReceive('create')->andThrow(new RuntimeException('table gone'));
    $logger = Mockery::mock(LoggerInterface::class);
    $logger->shouldReceive('error')->once()->with(Mockery::pattern('/table gone/'));

    $source = generatedDefaults(new MyParcelTokenLifecycleHarness(), true, $logger, $factory);

    expect($source->get('default/myparcelnl_magento_general/print/paper_type'))->toBe('A4');
});

it('keeps the general defaults and logs when a stored contract breaks the generation', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(Config::XML_PATH_API_KEY, 'key-a', 'default', 0);
    $harness->save(settingsPathFor('key-a'), json_encode(['contract_definitions' => [['carrier' => ['name' => []]]]]), 'default', 0);
    $logger = Mockery::mock(LoggerInterface::class);
    $logger->shouldReceive('error')->once()->with(Mockery::pattern('/Array to string conversion/'));
    // Magento's ErrorHandler throws on a warning; Pest does not, so throw here as Magento does.
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    try {
        $paperType = generatedDefaults($harness, true, $logger)->get('default/myparcelnl_magento_general/print/paper_type');
    } finally {
        restore_error_handler();
    }

    expect($paperType)->toBe('A4');
});

it('reads no config while it builds the defaults, which would recurse into the source', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    storeAccount($harness, 'key-a', ['POSTNL']);
    // A mock without expectations fails on any lookup, so a static config read in the graph fails here.
    ObjectManager::setInstance(Mockery::mock(ObjectManagerInterface::class));

    expect(generatedDefaults($harness)->get('default/myparcelnl_magento_postnl_settings/delivery/active'))->toBe('0');
});
