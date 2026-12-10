<?php

declare(strict_types=1);

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use MyParcelNL\Magento\Cron\UpdateStatus;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Export\ExportErrorRecorder;
use MyParcelNL\Magento\Service\Export\NewShipmentExport;
use MyParcelNL\Magento\Service\Export\ShipmentBuilderFactory;
use MyParcelNL\Magento\Service\Export\ShipmentExportService;
use MyParcelNL\Magento\Service\OrderGridColumns;
use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;

/**
 * Export from the New Shipment page. Magento saves $shipment->getOrder() once more after the
 * observer, so the uuid exportAsOrderV1() stores has to land on that same instance. Exporting a
 * reload of the order puts it on a copy, and the later save writes myparcel_uuid back to null.
 */

/**
 * The service for an account with order v1, with the grid writes recorded. No mock but the grid
 * columns answers, so a label build for a PPS export fails the test.
 *
 * @param array<string,string> $columns what the tracks add up to
 */
function ppsShipmentExport(
    array          &$written,
    array          $columns = ['track_status' => '', 'track_number' => ''],
    ?StoredAccount $storedAccount = null
): NewShipmentExport {
    $storedAccount ??= Mockery::mock(StoredAccount::class, ['hasOrderV1ForExport' => true]);

    $gridColumns = Mockery::mock(OrderGridColumns::class);
    // Every order in this file is order 7: its stored tracks count too, so the id must be the order's.
    $gridColumns->shouldReceive('columnsForOrder')->with(7, Mockery::any())->andReturn($columns);
    $gridColumns->shouldReceive('writeColumns')->andReturnUsing(function (int $orderId, array $values) use (&$written) {
        $written[] = [$orderId, $values];

        return true;
    });

    return new NewShipmentExport(
        $storedAccount,
        $gridColumns,
        Mockery::mock(ShipmentTracks::class),
        Mockery::mock(ShipmentExportService::class),
        Mockery::mock(ShipmentBuilderFactory::class),
        Mockery::mock(ManagerInterface::class),
        Mockery::spy(ExportErrorRecorder::class)
    );
}

/** A collection that exports in PPS mode; $exported receives the orders it was given. */
function ppsOrderCollection(?array &$exported = null): MagentoOrderCollection
{
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOptionsFromParameters')->andReturnSelf();
    $collection->shouldReceive('getOptions')->andReturn(['label_amount' => 2]);
    $collection->shouldReceive('setOrderCollection')
               ->once()
               ->andReturnUsing(function ($orders) use (&$exported, $collection) {
                   $exported = $orders;

                   return $collection;
               });
    $collection->shouldReceive('exportAsOrderV1')->once()->andReturnSelf();

    return $collection;
}

/** An order whose setData() calls land in $set. */
function orderRecordingSetData(array &$set, array $overrides = []): Magento\Sales\Model\Order
{
    $order = createOrder(['getEntityId' => 7] + $overrides);
    $order->shouldReceive('setData')->andReturnUsing(function ($key, $value) use ($order, &$set) {
        $set[$key] = $value;

        return $order;
    });

    return $order;
}

it('exports the order instance the shipment holds, not a reload of it', function () {
    $written = [];
    $order   = createOrder(['getEntityId' => 7]);
    $order->shouldReceive('getData')->with('myparcel_uuid')->andReturn(null);

    ppsShipmentExport($written)->export(createShipment(['getOrder' => $order]), ppsOrderCollection($exported));

    expect($exported)->toBe([$order]);
});

it('writes the two grid columns without saving the order', function () {
    // $order->save() rewrote every column of a possibly stale order and re-synced the grid for it.
    // save() is deliberately left unstubbed: a call to it fails this test.
    $columns = ['track_status' => 'status_3', 'track_number' => '["3SA"]'];
    $set     = [];
    $written = [];
    $order   = orderRecordingSetData($set);

    ppsShipmentExport($written, $columns)
        ->writeGridColumns(createShipment(['getOrder' => $order, 'getTracksCollection' => []]), false);

    // Set as well as written: Magento saves this order again after the observer.
    expect($written)->toBe([[7, $columns]])
        ->and($set)->toBe($columns);
});

it('does not blank a column on the order that the tracks cannot fill', function () {
    $set     = [];
    $written = [];
    $order   = orderRecordingSetData($set);

    ppsShipmentExport($written, ['track_status' => 'status_3', 'track_number' => ''])
        ->writeGridColumns(createShipment(['getOrder' => $order, 'getTracksCollection' => []]), false);

    expect($set)->toBe(['track_status' => 'status_3']);
});

it('marks an Order v1 export exported rather than reading it off the tracks', function () {
    $set     = [];
    $written = [];
    $order   = orderRecordingSetData($set);

    ppsShipmentExport($written)
        ->writeGridColumns(createShipment(['getOrder' => $order, 'getTracksCollection' => []]), true);

    expect($written[0][1]['track_status'])->toBe(UpdateStatus::ORDER_STATUS_EXPORTED);
});

/** Runs the PPS export; the order's uuid goes from $uuidBefore to $uuidAfter. */
function ppsExportGridWrites(?string $uuidBefore, ?string $uuidAfter): array
{
    $set     = [];
    $written = [];
    $order   = orderRecordingSetData($set);
    $order->shouldReceive('getData')->with('myparcel_uuid')->andReturn($uuidBefore, $uuidAfter);

    ppsShipmentExport($written)
        ->export(createShipment(['getOrder' => $order, 'getTracksCollection' => []]), ppsOrderCollection());

    return array_column($written, 1);
}

it('exports a PPS order without building a label shipment and marks it exported', function () {
    $written = ppsExportGridWrites(null, 'uuid-1');

    expect($written)->toHaveCount(1)
        ->and($written[0]['track_status'])->toBe(UpdateStatus::ORDER_STATUS_EXPORTED);
});

it('leaves the grid alone when the PPS export did not confirm the order', function () {
    expect(ppsExportGridWrites(null, null))->toBe([])
        ->and(ppsExportGridWrites('uuid-1', 'uuid-1'))->toBe([]);
});

it('refuses the export with the import error, before it reads the options, when the account has no stored features', function () {
    stubAccountSettingsReader([
        settingsPathFor('old-row-key') => accountSettingsRow([], ['account' => ['id' => 6, 'proposition_id' => 1]]),
    ]);
    $written = [];
    $export  = ppsShipmentExport($written, [], storedAccountForStores([4 => 'old-row-key']));

    // Unstubbed, and the shipment has no order: any step of an export fails this test.
    expect(fn() => $export->export(createShipment(['getStoreId' => 4]), Mockery::mock(MagentoOrderCollection::class)))
        ->toThrow(LocalizedException::class, StoredAccount::ERROR_FEATURES_UNKNOWN);
});
