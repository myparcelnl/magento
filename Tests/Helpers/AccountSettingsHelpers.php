<?php

declare(strict_types=1);

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\DataObject;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Model\Settings\AccountSettings;
use MyParcelNL\Magento\Model\Settings\AccountSettingsFactory;
use MyParcelNL\Magento\Service\AccountSettings\AccountLookup;
use MyParcelNL\Magento\Service\AccountSettings\AccountFeatures;
use MyParcelNL\Magento\Service\AccountSettings\ContractDefinitions;
use MyParcelNL\Magento\Service\AccountSettings\Importer;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Capabilities\Client;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Export\ShipmentApiProvider;
use MyParcelNL\Magento\Service\Hash\Fingerprint;
use MyParcelNL\Sdk\Model\Account\Account;
use Psr\Log\LoggerInterface;

/**
 * The config path an api key's account settings belong at. Uses the real Fingerprint, so a test
 * expressing an expectation cannot drift from the algorithm production code uses.
 */
function settingsPathFor(string $apiKey): string
{
    return Config::XML_PATH_ACCOUNT_SETTINGS . (new Fingerprint())->of($apiKey);
}

/**
 * The pre-fingerprint path, with the plaintext api key in the path itself. Only
 * FingerprintAccountSettingsPaths reads one.
 */
function legacySettingsPathFor(string $apiKey): string
{
    return Config::XML_PATH_ACCOUNT_SETTINGS . $apiKey;
}

/**
 * A ContractDefinitions reading the given stored rows, with the api key resolved from $scopedValues.
 *
 * @param array<string, string> $rowsByPath
 */
function contractDefinitionsFor(array $rowsByPath, array $scopedValues = []): ContractDefinitions
{
    $scopeConfig = mockScopeConfig($rowsByPath);

    return new ContractDefinitions($scopeConfig, new Fingerprint(), createConfig([], [], [], $scopedValues));
}

/**
 * An Importer over the given stored rows. importFor() reads account 7 with shop 42 from a mocked AccountLookup.
 *
 * @param array<string, string> $rowsByPath
 */
function importerFor(
    array            $rowsByPath,
    ?Client          $client = null,
    ?AccountFeatures $features = null,
    ?LoggerInterface $logger = null,
    ?WriterInterface $configWriter = null
): Importer {
    $accountLookup = Mockery::mock(AccountLookup::class);
    $accountLookup->shouldReceive('getAccount')->andReturn(new Account([
        'id'               => 7,
        'proposition_id'   => 1,
        'shops'            => [['id' => 42, 'name' => 'Test Shop']],
        'general_settings' => [],
    ]));

    return new Importer(
        $configWriter ?? Mockery::spy(WriterInterface::class),
        mockScopeConfig($rowsByPath),
        new Fingerprint(),
        $logger ?? Mockery::spy(LoggerInterface::class),
        $client ?? Mockery::spy(Client::class),
        $accountLookup,
        contractDefinitionsFor($rowsByPath),
        $features ?? Mockery::mock(AccountFeatures::class, ['forApiKey' => []])
    );
}

/** Create a config writer that puts each saved value in $saved, keyed by path. */
function createCapturingConfigWriter(array &$saved): WriterInterface
{
    $writer = Mockery::mock(WriterInterface::class);
    $writer->shouldReceive('save')->andReturnUsing(static function (string $path, string $value) use (&$saved): void {
        $saved[$path] = $value;
    });

    return $writer;
}

/**
 * Imports 'live-key' for account 7 with shop 42, and returns the row the import saved, decoded.
 *
 * @param array<string, string> $rowsByPath the rows stored before the import
 */
function importedRow(
    array            $rowsByPath,
    ?Client          $client = null,
    ?LoggerInterface $logger = null,
    ?AccountFeatures $features = null
): array {
    $saved = [];

    importerFor($rowsByPath, $client, $features, $logger, createCapturingConfigWriter($saved))->importFor('live-key');

    return json_decode($saved[settingsPathFor('live-key')], true);
}

/**
 * The stored row of $apiKey, keyed by path: the default fixture item once per carrier, with only the
 * carrier replaced. An empty list is no row at all, which reads permissive: "could not find out",
 * not "no carriers".
 *
 * @param  string[] $v2Names
 * @return array<string, string>
 */
function contractRowsFor(array $v2Names, string $apiKey = 'live-key'): array
{
    if ([] === $v2Names) {
        return [];
    }

    return [settingsPathFor($apiKey) => accountSettingsRow(array_map(static function (string $v2Name): array {
        return contractDefinitionItem(['carrier' => $v2Name]);
    }, $v2Names))];
}

/**
 * A ContractDefinitions whose stored contract for one store names these carriers.
 *
 * @param string[] $v2Names
 */
function storedContractFor(int $storeId, array $v2Names, string $apiKey = 'live-key'): ContractDefinitions
{
    return contractDefinitionsFor(
        contractRowsFor($v2Names, $apiKey),
        ['stores' => [$storeId => [Config::XML_PATH_API_KEY => $apiKey]]]
    );
}

/**
 * The stored account settings row for 'live-key', carrying one PostNL contract whose insurance
 * option has the given bounds in cents.
 *
 * @return array<string, string>
 */
function contractRow(int $maxCents = 500000, int $minCents = 0, bool $required = false): array
{
    return [settingsPathFor('live-key') => accountSettingsRow([
        contractDefinitionItem([
            'options' => capabilityOptions(['insurance' => insuranceBounds($minCents, $maxCents, $required)]),
        ]),
    ])];
}

/**
 * Stubs the collaborators AccountSettings resolves from the static ObjectManager, and returns the
 * logger it alerts through. Pass a $reader that throws to stand for anything in the read failing.
 *
 * The ObjectManager instance is global, so call this inside the test that needs it.
 *
 * @param array<string, string> $rowsByPath
 * @param array<string, object> $alsoBind   more services the static ObjectManager answers
 */
function stubAccountSettingsReader(array $rowsByPath, ?callable $reader = null, array $alsoBind = []): LoggerInterface
{
    $scopeConfig = mockScopeConfig($rowsByPath, $reader);

    $logger = mockLoggerFacade([
        ScopeConfigInterface::class => $scopeConfig,
        Fingerprint::class          => new Fingerprint(),
    ] + $alsoBind);
    $logger->shouldIgnoreMissing();

    return $logger;
}

/**
 * An AccountSettings over those stubs, with the logger beside it: a row it cannot use is an alert,
 * and that is half the behaviour.
 *
 * @param array<string, string> $rowsByPath
 *
 * @return array{settings: AccountSettings, logger: LoggerInterface}
 */
function accountSettingsFor(string $apiKey, array $rowsByPath, ?callable $reader = null): array
{
    $logger = stubAccountSettingsReader($rowsByPath, $reader);

    return ['settings' => new AccountSettings($apiKey), 'logger' => $logger];
}

/**
 * A real StoredAccount over a mocked store-to-key lookup; pair it with stubAccountSettingsReader().
 *
 * @param array<int, string|null> $keysByStore store id => its api key; also the store views the store manager lists
 * @param int|null                $keyLookups  the store key lookups to expect; null for any number
 * @param array<int, string>      $storeDefaultCountries store id => its general/country/default
 */
function storedAccountForStores(array $keysByStore, ?int $keyLookups = null, array $storeDefaultCountries = []): StoredAccount
{
    $provider = Mockery::mock(ShipmentApiProvider::class);
    $lookup   = $provider->shouldReceive('apiKeyForStoreOrNull')
        ->andReturnUsing(static fn(int $storeId) => $keysByStore[$storeId]);

    if (null !== $keyLookups) {
        $lookup->times($keyLookups);
    }

    $stores = array_map(static fn(int $id) => new DataObject(['id' => $id]), array_keys($keysByStore));

    $scopeConfig = Mockery::mock(ScopeConfigInterface::class);
    $scopeConfig->shouldReceive('getValue')
        ->with(Config::XML_PATH_MAGENTO_DEFAULT_COUNTRY, 'stores', Mockery::any())
        ->andReturnUsing(static fn(string $path, string $scope, ?int $storeId) => $storeDefaultCountries[$storeId] ?? null);

    $factory = Mockery::mock(AccountSettingsFactory::class);
    $factory->shouldReceive('create')
        ->andReturnUsing(static fn(array $data) => new AccountSettings($data['apiKey']));

    return new StoredAccount(
        $provider,
        Mockery::mock(StoreManagerInterface::class, ['getStores' => $stores]),
        $scopeConfig,
        $factory
    );
}
