<?php

declare(strict_types=1);

use Magento\Sales\Model\Order;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Export\FulfilmentExport;
use MyParcelNL\Magento\Service\Export\FulfilmentRecipients;
use MyParcelNL\Magento\Service\Export\RecipientFields;
use MyParcelNL\Magento\Service\Export\ShipmentApiProvider;
use MyParcelNL\Magento\Service\Weight;
use MyParcelNL\Sdk\Services\CountryService;

/**
 * The PPS export chunks by print/export_chunk_size, the same setting the shipment export uses.
 *
 * Only the chunking is driven here: FulfilmentExport is a mock, and what reaches it is what these
 * cases assert.
 *
 * @param array<int|string,int> $storeIdsByIncrementId order increment id => store id
 *
 * @return object{collection: MagentoOrderCollection, chunks: array} filled once setFulfilment() runs
 */
function ppsChunkCollection(array $storeIdsByIncrementId, $chunkSize = null, array $sentBefore = []): object
{
    $did = new class { public array $chunks = []; public array $options = []; public $collection = null; public array $notices = []; };

    $config = createConfig(['print/export_chunk_size' => $chunkSize]);

    $apiProvider = Mockery::mock(ShipmentApiProvider::class);
    $apiProvider->shouldReceive('apiKeyForStore')
        ->andReturnUsing(static fn(int $storeId): string => 'key-for-store-' . $storeId);

    $fulfilmentExport = Mockery::mock(FulfilmentExport::class);
    $fulfilmentExport->shouldReceive('exportChunk')->andReturnUsing(
        static function ($builder, array $chunk, array $options) use ($did): void {
            $did->chunks[]  = array_map(static fn($order): string => $order->getIncrementId(), $chunk);
            $did->options[] = $options;
        }
    );

    $orders = [];

    foreach ($storeIdsByIncrementId as $incrementId => $storeId) {
        $order = Mockery::mock(Order::class);
        $order->shouldReceive('getStoreId')->andReturn($storeId);
        $order->shouldReceive('getIncrementId')->andReturn((string) $incrementId);
        $order->shouldReceive('getData')->with('myparcel_uuid')
            ->andReturn(in_array((string) $incrementId, $sentBefore, true) ? 'uuid-' . $incrementId : null);
        $orders[] = $order;
    }

    $messages = Mockery::mock(\Magento\Framework\Message\ManagerInterface::class);
    $messages->shouldReceive('addNoticeMessage')->andReturnUsing(static function ($message) use ($did) {
        $did->notices[] = (string) $message;

        return null;
    });

    $did->collection = orderCollectionOver([], [
        Config::class              => $config,
        ShipmentApiProvider::class => $apiProvider,
        FulfilmentExport::class    => $fulfilmentExport,
        \Magento\Framework\Message\ManagerInterface::class => $messages,
        Weight::class              => new Weight($config),
        FulfilmentRecipients::class => new FulfilmentRecipients(new RecipientFields()),
        CountryService::class      => new CountryService(),
    ], [], $orders);

    return $did;
}

it('sends one request per chunk instead of one per account', function () {
    $did = ppsChunkCollection(['1' => 1, '2' => 1, '3' => 1, '4' => 1, '5' => 1], 2);

    $did->collection->setFulfilment();

    expect($did->chunks)->toBe([['1', '2'], ['3', '4'], ['5']]);
});

it('never mixes two accounts into one request', function () {
    // The grouping is what keeps one account's failure from un-exporting another's, so a chunk that
    // spanned accounts would give that back.
    $did = ppsChunkCollection(['1' => 1, '2' => 2, '3' => 1, '4' => 2], 10);

    $did->collection->setFulfilment();

    expect($did->chunks)->toBe([['1', '3'], ['2', '4']]);
});

it('falls back to twenty per request when the setting is empty', function () {
    $did = ppsChunkCollection(array_fill_keys(range(1, 21), 1));

    $did->collection->setFulfilment();

    expect($did->chunks)->toHaveCount(2)
        ->and($did->chunks[0])->toHaveCount(20)
        ->and($did->chunks[1])->toHaveCount(1);
});

it('sends nothing at all for an empty selection', function () {
    $did = ppsChunkCollection([], 20);

    $did->collection->setFulfilment();

    expect($did->chunks)->toBeEmpty();
});

it('hands the admin options of the collection to every chunk', function () {
    $did = ppsChunkCollection(['1' => 1, '2' => 2], 10);
    $did->collection->setOption('package_type', 'mailbox');

    $did->collection->setFulfilment();

    expect($did->options)->toHaveCount(2)
        ->and($did->options[0])->toBe($did->collection->getOptions())
        ->and($did->options[0]['package_type'])->toBe('mailbox')
        ->and($did->options[1])->toBe($did->collection->getOptions());
});

it('sends an order again, and says which orders were sent before', function () {
    $did = ppsChunkCollection(['1' => 1, '2' => 1], 10, ['2']);

    $did->collection->setFulfilment();

    expect($did->chunks)->toBe([['1', '2']])
        ->and($did->notices)->toHaveCount(1)
        ->and($did->notices[0])->toContain('2')
        ->and($did->notices[0])->not->toContain('1,');
});
