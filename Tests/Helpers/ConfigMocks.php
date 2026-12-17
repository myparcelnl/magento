<?php

declare(strict_types=1);

use Magento\Backend\Model\Auth\Session as AdminSession;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Export\ShipmentApiClientFactory;
use MyParcelNL\Magento\Service\Export\ShipmentApiProvider;
use MyParcelNL\Magento\Service\UserAgent;

/**
 * Read a path from a flat map of full paths as Magento does: a path with no value of its own is a
 * group, and answers its children by key.
 *
 * @param array<string,mixed> $values full path => value
 */
function readConfigTree(array $values, string $path)
{
    if (array_key_exists($path, $values)) {
        return $values[$path];
    }

    $children = [];

    foreach ($values as $childPath => $value) {
        if (0 === strpos($childPath, "{$path}/")) {
            $children[substr($childPath, strlen($path) + 1)] = $value;
        }
    }

    return $children ?: null;
}

/**
 * A Config whose getConfigValue(), getGeneralConfig() and getScopedConfig() answer from one lookup by
 * full path. getScopedConfig() passes a null store id for the default scope.
 *
 * @param callable(string, ?int): mixed $lookup full config path and store id => value
 * @return Config|Mockery\MockInterface
 */
function configAnswering(callable $lookup): Config
{
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getConfigValue')
           ->andReturnUsing(static fn(string $path, ?int $storeId = null) => $lookup($path, $storeId));
    $config->shouldReceive('getGeneralConfig')
           ->andReturnUsing(static fn(string $code = '', ?int $storeId = null) => $lookup(Config::XML_PATH_GENERAL . $code, $storeId));
    $config->shouldReceive('getBoolConfig')->passthru();
    $config->shouldReceive('getFloatConfig')->passthru();
    $config->shouldReceive('isPriceShownAsSurcharge')->passthru();
    $config->shouldReceive('getScopedConfig')
           ->andReturnUsing(static fn(string $path, string $scopeName = 'default', $scopeId = null) => $lookup($path, 'default' === $scopeName ? null : (int) $scopeId));

    return $config;
}

/**
 * Mock Config by what a scope resolves to, not where the row lives. Anything unlisted is not configured.
 *
 * @param array $values         paths every store resolves to
 * @param array $carrierValues  [carrier][code] for getCarrierConfig()
 * @param array $perStoreValues [storeId][path] where one store resolves to something else
 * @param array $scopedValues   [scopeName][scopeId][fullPath] for getScopedConfig(), which takes whole paths
 */
function createConfig(
    array $values = [],
    array $carrierValues = [],
    array $perStoreValues = [],
    array $scopedValues = []
): Config
{
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getGeneralConfig')
        ->andReturnUsing(function (string $code, $storeId = null) use ($values, $perStoreValues) {
            if (null !== $storeId && isset($perStoreValues[$storeId][$code])) {
                return $perStoreValues[$storeId][$code];
            }

            return $values[$code] ?? null;
        });
    // As in Config, a full general path reads the same value as its getGeneralConfig() code.
    $config->shouldReceive('getConfigValue')
        ->andReturnUsing(function (string $path, $storeId = null) use ($config) {
            if (0 !== strpos($path, Config::XML_PATH_GENERAL)) {
                return null;
            }

            return $config->getGeneralConfig(substr($path, strlen(Config::XML_PATH_GENERAL)), $storeId);
        })
        ->byDefault();
    $config->shouldReceive('getCarrierConfig')
        ->andReturnUsing(function (string $carrier, string $code = '') use ($carrierValues) {
            return $carrierValues[$carrier][$code] ?? [];
        });
    $config->shouldReceive('getScopedConfig')
        ->andReturnUsing(function (string $path, string $scopeName = 'default', $scopeId = null) use ($config, $scopedValues) {
            // The default scope falls back to $values; $perStoreValues never reach it.
            return $scopedValues[$scopeName][(int) $scopeId][$path]
                ?? ('default' === $scopeName ? $config->getConfigValue($path) : null);
        });
    $config->shouldReceive('getExportChunkSize')->passthru();
    $config->shouldReceive('isPriceShownAsSurcharge')->passthru();

    // The module version, which UserAgent reads. byDefault() so a test can name its own.
    $config->shouldReceive('getVersion')->andReturn('5.9.0')->byDefault();

    return $config;
}

/**
 * The real UserAgent over two stubbed version sources. The two default versions differ on purpose:
 * a test that swaps them must fail.
 */
function createUserAgent(string $magentoVersion = '2.4.6', string $moduleVersion = '5.9.0'): UserAgent
{
    $productMetadata = Mockery::mock(ProductMetadataInterface::class);
    $productMetadata->shouldReceive('getVersion')->andReturn($magentoVersion);

    // Overrides createConfig()'s byDefault() version.
    $config = createConfig();
    $config->shouldReceive('getVersion')->andReturn($moduleVersion);

    return new UserAgent($config, $productMetadata);
}

/** The real ShipmentApiProvider over $config, making real SDK clients. */
function createShipmentApiProvider(Config $config): ShipmentApiProvider
{
    return new ShipmentApiProvider($config, createUserAgent(), new ShipmentApiClientFactory());
}

/**
 * A ScopeConfigInterface answering out of a path map. Anything unlisted is an unset row.
 *
 * $reader replaces the lookup for the rare caller that has to see the scope and scope id too; it
 * receives getValue()'s arguments unchanged.
 *
 * @param array<string,mixed> $rowsByPath
 */
function mockScopeConfig(array $rowsByPath = [], ?callable $reader = null): ScopeConfigInterface
{
    $scopeConfig = Mockery::mock(ScopeConfigInterface::class);
    $scopeConfig->shouldReceive('getValue')->andReturnUsing(
        $reader ?? static fn (string $path) => $rowsByPath[$path] ?? null
    );

    return $scopeConfig;
}

/**
 * A Config that answers every typed getter with a harmless value.
 *
 * Checkout reads a dozen settings per carrier. A test about capabilities wants none of them to be
 * the reason an option disappeared.
 */
function createPermissiveConfig(): Config
{
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getBoolConfig')->andReturn(true)->byDefault();
    $config->shouldReceive('getFloatConfig')->andReturn(0.0)->byDefault();
    $config->shouldReceive('getConfigValue')->andReturn(null)->byDefault();
    $config->shouldReceive('getTimeConfig')->andReturn('')->byDefault();
    $config->shouldReceive('getStringConfig')->andReturn('')->byDefault();
    $config->shouldReceive('getIntegerConfig')->andReturn(0)->byDefault();
    $config->shouldReceive('isPriceShownAsSurcharge')->andReturn(false)->byDefault();

    return $config;
}

/**
 * A real Config over config rows per store id, so the typed getters run as in production.
 *
 * @param array<int,array<string,mixed>> $rowsByStore store id => path => value
 */
function configWithStoreRows(array $rowsByStore, int $currentStoreId = 1): Config
{
    $context = Mockery::mock(Context::class)->shouldIgnoreMissing();
    $context->shouldReceive('getScopeConfig')->andReturn(mockScopeConfig([], static function (string $path, string $scope = 'default', $scopeId = null) use ($rowsByStore) {
        return $rowsByStore[(int) $scopeId][$path] ?? null;
    }));

    $storeManager = Mockery::mock(StoreManagerInterface::class);
    $storeManager->shouldReceive('getStore->getId')->andReturn($currentStoreId);

    return new Config(
        $context,
        $storeManager,
        Mockery::mock(AdminSession::class, ['isLoggedIn' => false]),
        Mockery::mock(ModuleListInterface::class)
    );
}
