<?php

declare(strict_types=1);

use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Setup\Migrations\UnscopeWeightIndication;
use MyParcelNL\Magento\Tests\Helpers\MyParcelTokenLifecycleHarness;
use Psr\Log\LoggerInterface;

const WEIGHT_TYPE_PATH = 'myparcelnl_magento_general/print/weight_indication';

/** @param array<int, int> $stores the install's store views, store id => website id */
function createUnscopeWeightIndication(
    MyParcelTokenLifecycleHarness $harness,
    ?LoggerInterface $logger = null,
    array $stores = [1 => 1]
): UnscopeWeightIndication {
    $storeViews = [];

    foreach ($stores as $storeId => $websiteId) {
        $store = Mockery::mock(StoreInterface::class);
        $store->shouldReceive('getId')->andReturn($storeId);
        $store->shouldReceive('getWebsiteId')->andReturn($websiteId);
        $storeViews[$storeId] = $store;
    }

    $storeManager = Mockery::mock(StoreManagerInterface::class);
    $storeManager->shouldReceive('getStores')->andReturn($storeViews);

    return new UnscopeWeightIndication(
        $harness->collectionFactory(),
        $harness->writer(),
        $logger ?? Mockery::spy(LoggerInterface::class),
        $storeManager
    );
}

/** @return array<int, array{scope: string, scope_id: int, value: string}> */
function getWeightIndicationRows(MyParcelTokenLifecycleHarness $harness): array
{
    $rows = [];

    foreach ($harness->rows as $row) {
        if (WEIGHT_TYPE_PATH === $row['path']) {
            $rows[] = ['scope' => $row['scope'], 'scope_id' => $row['scope_id'], 'value' => $row['value']];
        }
    }

    return $rows;
}

it('promotes the weight type every store view reads', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(WEIGHT_TYPE_PATH, 'gram', 'default', 0);
    $harness->save(WEIGHT_TYPE_PATH, 'kilo', ScopeInterface::SCOPE_WEBSITES, 1);
    $harness->save(WEIGHT_TYPE_PATH, 'kilo', ScopeInterface::SCOPE_WEBSITES, 2);

    createUnscopeWeightIndication($harness, null, [1 => 1, 2 => 2])->run();

    expect(getWeightIndicationRows($harness))->toBe([
        ['scope' => 'default', 'scope_id' => 0, 'value' => 'kilo'],
    ]);
});

it('promotes the value of the only store view when there is no default row at all', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(WEIGHT_TYPE_PATH, 'kilo', ScopeInterface::SCOPE_STORES, 4);

    createUnscopeWeightIndication($harness, null, [4 => 1])->run();

    expect(getWeightIndicationRows($harness))->toBe([
        ['scope' => 'default', 'scope_id' => 0, 'value' => 'kilo'],
    ]);
});

it('keeps the default when the scopes disagree', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(WEIGHT_TYPE_PATH, 'gram', 'default', 0);
    $harness->save(WEIGHT_TYPE_PATH, 'kilo', ScopeInterface::SCOPE_WEBSITES, 1);
    $harness->save(WEIGHT_TYPE_PATH, 'gram', ScopeInterface::SCOPE_STORES, 7);

    createUnscopeWeightIndication($harness, null, [1 => 1, 7 => 1])->run();

    expect(getWeightIndicationRows($harness))->toBe([
        ['scope' => 'default', 'scope_id' => 0, 'value' => 'gram'],
    ]);
});

it('names every row it removed when the scopes disagree', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $logger  = Mockery::spy(LoggerInterface::class);
    $harness->save(WEIGHT_TYPE_PATH, 'gram', 'default', 0);
    $harness->save(WEIGHT_TYPE_PATH, 'kilo', ScopeInterface::SCOPE_WEBSITES, 1);
    $harness->save(WEIGHT_TYPE_PATH, 'gram', ScopeInterface::SCOPE_STORES, 7);

    createUnscopeWeightIndication($harness, $logger, [1 => 1, 7 => 1])->run();

    $logger->shouldHaveReceived('notice')->with(Mockery::on(static fn(string $message): bool => str_contains($message, 'Removed "kilo" from websites 1;')))->once();
    $logger->shouldHaveReceived('notice')->with(Mockery::on(static fn(string $message): bool => str_contains($message, 'Removed "gram" from stores 7;')))->once();
});

it('keeps the default when another website inherits it', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $logger  = Mockery::spy(LoggerInterface::class);
    $harness->save(WEIGHT_TYPE_PATH, 'gram', 'default', 0);
    $harness->save(WEIGHT_TYPE_PATH, 'kilo', ScopeInterface::SCOPE_WEBSITES, 1);

    createUnscopeWeightIndication($harness, $logger, [1 => 1, 2 => 2])->run();

    expect(getWeightIndicationRows($harness))->toBe([
        ['scope' => 'default', 'scope_id' => 0, 'value' => 'gram'],
    ]);
    $logger->shouldHaveReceived('notice')->once();
});

it('promotes nothing when another store view inherits the absent default', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(WEIGHT_TYPE_PATH, 'kilo', ScopeInterface::SCOPE_STORES, 4);

    createUnscopeWeightIndication($harness, null, [4 => 1, 5 => 1])->run();

    expect(getWeightIndicationRows($harness))->toBe([]);
});

it('ignores a row of a website that no longer exists, and still removes it', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(WEIGHT_TYPE_PATH, 'gram', 'default', 0);
    $harness->save(WEIGHT_TYPE_PATH, 'kilo', ScopeInterface::SCOPE_WEBSITES, 9);

    createUnscopeWeightIndication($harness)->run();

    expect(getWeightIndicationRows($harness))->toBe([
        ['scope' => 'default', 'scope_id' => 0, 'value' => 'gram'],
    ]);
});

it('changes no value when the scopes only repeat the default', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $logger  = Mockery::spy(LoggerInterface::class);
    $harness->save(WEIGHT_TYPE_PATH, 'gram', 'default', 0);
    $harness->save(WEIGHT_TYPE_PATH, 'gram', ScopeInterface::SCOPE_WEBSITES, 1);

    createUnscopeWeightIndication($harness, $logger)->run();

    expect(getWeightIndicationRows($harness))->toBe([
        ['scope' => 'default', 'scope_id' => 0, 'value' => 'gram'],
    ]);
    $logger->shouldNotHaveReceived('notice');
});

it('writes no default when the scopes only repeat the absent default', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $logger  = Mockery::spy(LoggerInterface::class);
    $harness->save(WEIGHT_TYPE_PATH, 'gram', ScopeInterface::SCOPE_WEBSITES, 1);
    $harness->save(WEIGHT_TYPE_PATH, 'gram', ScopeInterface::SCOPE_STORES, 2);

    createUnscopeWeightIndication($harness, $logger, [1 => 1, 2 => 1])->run();

    expect(getWeightIndicationRows($harness))->toBe([]);
    $logger->shouldNotHaveReceived('notice');
});

it('promotes the weight type of the only website over the default, and a second run changes nothing', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(WEIGHT_TYPE_PATH, 'kilo', 'default', 0);
    $harness->save(WEIGHT_TYPE_PATH, 'gram', ScopeInterface::SCOPE_WEBSITES, 1);

    createUnscopeWeightIndication($harness)->run();
    $afterFirst = getWeightIndicationRows($harness);
    createUnscopeWeightIndication($harness)->run();

    expect(getWeightIndicationRows($harness))->toBe($afterFirst)
        ->and($afterFirst)->toBe([['scope' => 'default', 'scope_id' => 0, 'value' => 'gram']]);
});

it('touches no other setting', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(WEIGHT_TYPE_PATH, 'kilo', ScopeInterface::SCOPE_WEBSITES, 1);
    $harness->save('myparcelnl_magento_general/print/paper_type', 'A4', ScopeInterface::SCOPE_WEBSITES, 1);

    createUnscopeWeightIndication($harness)->run();

    expect($harness->rowAt('myparcelnl_magento_general/print/paper_type'))->not->toBeNull();
});
