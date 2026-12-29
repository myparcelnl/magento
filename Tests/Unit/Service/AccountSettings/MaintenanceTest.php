<?php

declare(strict_types=1);

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Store\Model\ScopeInterface;
use MyParcelNL\Magento\Service\Capabilities\StoredAnswers;
use MyParcelNL\Magento\Service\AccountSettings\Maintenance;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Hash\Fingerprint;
use MyParcelNL\Magento\Tests\Helpers\MyParcelTokenLifecycleHarness;
use Psr\Log\LoggerInterface;

function countingCacheTypeList(?int &$cleanCalls): TypeListInterface
{
    $cleanCalls ??= 0;

    $cache = Mockery::mock(TypeListInterface::class);
    $cache->shouldReceive('cleanType')->andReturnUsing(function () use (&$cleanCalls): void {
        $cleanCalls++;
    });

    return $cache;
}

/**
 * Every row here is already fingerprinted: Setup\Migrations\FingerprintAccountSettingsPaths runs
 * first and guarantees no plaintext-suffixed row survives, so reconcile() only ever deletes.
 */
function accountSettingsMaintenance(
    MyParcelTokenLifecycleHarness $harness,
    ?TypeListInterface            $cacheTypeList = null,
    ?StoredAnswers                $storedAnswers = null
): Maintenance {
    return new Maintenance(
        $harness->collectionFactory(),
        $harness->writer(),
        $cacheTypeList ?? $harness->cacheTypeList(),
        new Fingerprint(),
        Mockery::spy(LoggerInterface::class),
        $storedAnswers ?? Mockery::spy(StoredAnswers::class)
    );
}

it('keeps a row whose api key is configured only at store-view scope', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $apiKey  = 'store-only-key';

    $harness->save(Config::XML_PATH_API_KEY, $apiKey, ScopeInterface::SCOPE_STORES, 2);
    $harness->save(settingsPathFor($apiKey), '{"shop":2}', 'default', 0);

    accountSettingsMaintenance($harness)->reconcile();

    expect(array_column($harness->rows, 'path'))->toContain(settingsPathFor($apiKey));
});

it('deletes the row of a key that has no config row, as one only app/etc/env.php holds', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $live    = 'saved-key';
    $locked  = 'env-locked-key';

    $harness->save(Config::XML_PATH_API_KEY, $live, 'default', 0);
    $harness->save(settingsPathFor($live), '{"shop":1}', 'default', 0);
    $harness->save(settingsPathFor($locked), '{"shop":3}', 'default', 0);

    accountSettingsMaintenance($harness)->reconcile();

    expect(array_column($harness->rows, 'path'))->not->toContain(settingsPathFor($locked));
});

it('keeps the row of a key stored with spaces, which the importer fingerprints as stored', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $apiKey  = ' padded-key ';

    $harness->save(Config::XML_PATH_API_KEY, $apiKey, 'default', 0);
    $harness->save(settingsPathFor($apiKey), '{"shop":4}', 'default', 0);

    accountSettingsMaintenance($harness)->reconcile();

    expect(array_column($harness->rows, 'path'))->toContain(settingsPathFor($apiKey));
});

it('deletes a row whose api key is not configured anywhere', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $live    = 'still-configured';
    $dead    = 'long-gone';

    $harness->save(Config::XML_PATH_API_KEY, $live, 'default', 0);
    $harness->save(settingsPathFor($live), '{"shop":1}', 'default', 0);
    $harness->save(settingsPathFor($dead), '{"shop":9}', 'default', 0);

    accountSettingsMaintenance($harness)->reconcile();

    $paths = array_column($harness->rows, 'path');

    expect($paths)->toContain(settingsPathFor($live))
        ->and($paths)->not->toContain(settingsPathFor($dead));
});

it('deletes nothing when no api key is configured anywhere', function () {
    $harness = new MyParcelTokenLifecycleHarness();

    $harness->save(settingsPathFor('some-key'), '{"shop":1}', 'default', 0);
    $harness->save(settingsPathFor('another-key'), '{"shop":2}', 'default', 0);

    accountSettingsMaintenance($harness)->reconcile();

    expect($harness->rows)->toHaveCount(2);
});

it('changes nothing on a second pass', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $live    = 'idempotent-key';
    $dead    = 'removed-key';

    $harness->save(Config::XML_PATH_API_KEY, $live, 'default', 0);
    $harness->save(settingsPathFor($live), '{"shop":1}', 'default', 0);
    $harness->save(settingsPathFor($dead), '{"shop":9}', 'default', 0);

    accountSettingsMaintenance($harness)->reconcile();
    $afterFirstPass = $harness->rows;

    accountSettingsMaintenance($harness)->reconcile();

    expect($harness->rows)->toEqual($afterFirstPass);
});

it('flushes the config cache when something changed', function () {
    $harness    = new MyParcelTokenLifecycleHarness();
    $cleanCalls = null;

    $harness->save(Config::XML_PATH_API_KEY, 'a-key', 'default', 0);
    $harness->save(settingsPathFor('vanished-key'), '{"shop":9}', 'default', 0);

    accountSettingsMaintenance($harness, countingCacheTypeList($cleanCalls))
        ->reconcile();

    expect($cleanCalls)->toBe(1);
});

it('does not flush the config cache when nothing changed', function () {
    $harness    = new MyParcelTokenLifecycleHarness();
    $cleanCalls = null;

    $harness->save(Config::XML_PATH_API_KEY, 'a-key', 'default', 0);
    $harness->save(settingsPathFor('a-key'), '{"shop":1}', 'default', 0);

    accountSettingsMaintenance($harness, countingCacheTypeList($cleanCalls))
        ->reconcile();

    expect($cleanCalls)->toBe(0);
});

it('ignores config rows belonging to other settings', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $apiKey  = 'a-key';

    $harness->save(Config::XML_PATH_API_KEY, $apiKey, 'default', 0);
    $harness->save('myparcelnl_magento_general/print/paper_type', 'A4', 'default', 0);
    $harness->save(settingsPathFor($apiKey), '{"shop":1}', 'default', 0);

    accountSettingsMaintenance($harness)->reconcile();

    expect(array_column($harness->rows, 'path'))->toContain('myparcelnl_magento_general/print/paper_type');
});

it('keeps the stored capabilities answers of every live api key only', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $stored  = Mockery::spy(StoredAnswers::class);

    $harness->save(Config::XML_PATH_API_KEY, 'live-key', 'default', 0);
    $harness->save(Config::XML_PATH_API_KEY, 'store-key', ScopeInterface::SCOPE_STORES, 2);

    accountSettingsMaintenance($harness, null, $stored)->reconcile();

    $stored->shouldHaveReceived('deleteExcept')->once()->with(Mockery::on(static function (array $fingerprints): bool {
        sort($fingerprints);
        $expected = [(new Fingerprint())->of('live-key'), (new Fingerprint())->of('store-key')];
        sort($expected);

        return $fingerprints === $expected;
    }));
});

it('keeps every stored capabilities answer when no api key is configured anywhere', function () {
    $stored = Mockery::spy(StoredAnswers::class);

    accountSettingsMaintenance(new MyParcelTokenLifecycleHarness(), null, $stored)->reconcile();

    $stored->shouldNotHaveReceived('deleteExcept');
});
