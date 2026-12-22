<?php

declare(strict_types=1);

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Model\Shipment\BuiltShipment;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Export\ExportErrorRecorder;
use MyParcelNL\Magento\Service\Export\ExportReport;
use MyParcelNL\Magento\Service\Export\NewShipmentExport;
use MyParcelNL\Magento\Service\Export\ShipmentBuilder;
use MyParcelNL\Magento\Service\Export\ShipmentBuilderFactory;
use MyParcelNL\Magento\Service\Export\ShipmentExportService;
use MyParcelNL\Magento\Service\OrderGridColumns;
use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;

// Export from the New Shipment page. Magento saves $shipment->getOrder() once more after the
// observer, so the uuid setFulfilment() stores has to land on that same instance. Exporting a
// reload of the order puts it on a copy, and the later save writes myparcel_uuid back to null.

/**
 * The service for an account with order v1, with the grid writes recorded. Only the stored account
 * and the grid columns answer, so a label build for a PPS export fails the test.
 *
 * @param array<string,string> $columns what the tracks add up to
 * @param mixed                $tracks  the shipment's unsaved tracks the grid columns must get
 */
function ppsShipmentExport(
    array          &$written,
    array          $columns = ['track_status' => '', 'track_number' => ''],
    ?StoredAccount $storedAccount = null,
    $tracks = null
): NewShipmentExport {
    $storedAccount ??= Mockery::mock(StoredAccount::class, ['hasOrderV1ForExport' => true]);

    $gridColumns = Mockery::mock(OrderGridColumns::class);
    // Every order in this file is order 7: its stored tracks count too, so the id must be the order's.
    $gridColumns->shouldReceive('columnsForOrder')->with(7, $tracks ?? Mockery::any())->andReturn($columns);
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
    $collection->shouldReceive('setFulfilment')->once()->andReturnSelf();

    return $collection;
}

/** An order whose setData() calls land in $set. */
function orderRecordingSetData(array &$set, array $overrides = []): Magento\Sales\Model\Order
{
    $order = createOrder(['getEntityId' => '7'] + $overrides);
    $order->shouldReceive('setData')->andReturnUsing(function ($key, $value) use ($order, &$set) {
        $set[$key] = $value;

        return $order;
    });

    return $order;
}

it('exports the order instance the shipment holds, not a reload of it', function () {
    $written = [];
    $order   = createOrder(['getEntityId' => '7']);
    $order->shouldReceive('getData')->with(Config::FIELD_MYPARCEL_UUID)->andReturn(null);

    ppsShipmentExport($written)->export(createShipment(['getOrder' => $order]), ppsOrderCollection($exported));

    expect($exported)->toBe([$order]);
});

/** Runs the PPS export; the order's uuid goes from $uuidBefore to $uuidAfter. */
function ppsExportGridWrites(?string $uuidBefore, ?string $uuidAfter): array
{
    $set     = [];
    $written = [];
    $order   = orderRecordingSetData($set);
    $order->shouldReceive('getData')->with(Config::FIELD_MYPARCEL_UUID)->andReturn($uuidBefore, $uuidAfter);
    // A part shipment: the grid columns need this shipment's tracks, which are not saved yet.
    $tracks = [createShipmentTrack()];

    ppsShipmentExport($written, ['track_status' => '', 'track_number' => ''], null, $tracks)
        ->export(createShipment(['getOrder' => $order, 'getTracksCollection' => $tracks]), ppsOrderCollection());

    return array_column($written, 1);
}

it('exports a PPS order without building a label shipment and marks it exported', function () {
    $written = ppsExportGridWrites(null, 'uuid-1');

    expect($written)->toHaveCount(1)
        ->and($written[0]['track_status'])->toBe(Config::ORDER_STATUS_EXPORTED);
});

it('leaves the grid alone when the PPS export did not confirm the order', function () {
    expect(ppsExportGridWrites(null, null))->toBe([])
        ->and(ppsExportGridWrites('uuid-1', 'uuid-1'))->toBe([]);
});

/**
 * Runs a shipments-mode export with these collection options and records what reaches each seam.
 *
 * A new track has no consignment id; createConcepts() stores one per built shipment, from
 * $run['storedIds'] by position (null: the API refused it), else 11, 12, ...
 *
 * @param int|null $labelAmount the label amount in the order's delivery options; null stores none
 * @param array{storedIds?: array<int,int|null>, multiCollo?: bool, failAtCollo?: int} $run
 *
 * @return object{factoryArguments: array, builds: array, concepts: array, addedTracks: array, written: array, errors: array, multiColloArguments: array, order: object, recorder: object, report: ?ExportReport}
 */
function labelExportRun(
    array $options,
    array $columns = ['track_status' => '', 'track_number' => ''],
    ?int  $labelAmount = null,
    array $run = []
): object
{
    // DefaultOptions reads the label amount, and takes Config from the object manager.
    mockLoggerFacade([Config::class => createConfig()]);

    $did = new class {
        public array $factoryArguments = [];
        public array $builds = [];
        public array $concepts = [];
        public array $addedTracks = [];
        public array $written = [];
        public array $errors = [];
        public array $multiColloArguments = [];
        public array $set = [];
        public $order = null;
        public $recorder = null;
        public ?ExportReport $report = null;
    };
    $did->recorder = Mockery::spy(ExportErrorRecorder::class);
    $consignmentIdOf = new SplObjectStorage();

    $storedAccount = Mockery::mock(StoredAccount::class);
    $storedAccount->shouldReceive('hasOrderV1ForExport')->andReturn(false);

    $gridColumns = Mockery::mock(OrderGridColumns::class);
    $gridColumns->shouldReceive('columnsForOrder')->andReturn($columns);
    $gridColumns->shouldReceive('writeColumns')->andReturnUsing(static function (int $orderId, array $values) use ($did) {
        $did->written[] = [$orderId, $values];

        return true;
    });

    $did->order = orderRecordingSetData(
        $did->set,
        ['getIncrementId' => '100000007']
        + (null === $labelAmount ? [] : ['deliveryOptions' => json_encode(['deliveryType' => 'standard', 'labelAmount' => $labelAmount])])
    );
    $shipment   = createShipment(['getOrder' => $did->order, 'getTracksCollection' => []]);
    $shipment->shouldReceive('addTrack')->andReturnUsing(static function ($track) use ($did, $shipment) {
        $did->addedTracks[] = $track;

        return $shipment;
    });

    $shipmentTracks = Mockery::mock(ShipmentTracks::class);
    $shipmentTracks->shouldReceive('createTrack')->with($shipment)->andReturnUsing(
        static function () use ($consignmentIdOf) {
            $track = createShipmentTrack();
            $track->shouldReceive('getData')
                  ->with('myparcel_consignment_id')
                  ->andReturnUsing(static fn() => $consignmentIdOf[$track] ?? null);

            return $track;
        }
    );

    $builder = Mockery::mock(ShipmentBuilder::class);
    $builder->shouldReceive('build')->andReturnUsing(static function ($track, array $buildOptions, int $collo) use ($did, $run) {
        $did->builds[] = ['options' => $buildOptions, 'collo' => $collo];

        if ($collo === ($run['failAtCollo'] ?? null)) {
            throw new RuntimeException('Weight is missing');
        }

        $built = Mockery::mock(BuiltShipment::class);
        $built->shouldReceive('getTrack')->andReturn($track);

        return $built;
    });

    $builderFactory = Mockery::mock(ShipmentBuilderFactory::class);
    $builderFactory->shouldReceive('create')->andReturnUsing(static function (array $arguments) use ($did, $builder) {
        $did->factoryArguments[] = $arguments;

        return $builder;
    });

    $exportService = Mockery::mock(ShipmentExportService::class);
    $exportService->shouldReceive('createConcepts')->andReturnUsing(
        static function (array $builtShipments) use ($did, $run, $consignmentIdOf) {
            $did->concepts[] = $builtShipments;

            foreach (array_values($builtShipments) as $index => $built) {
                $consignmentIdOf[$built->getTrack()] = array_key_exists($index, $run['storedIds'] ?? [])
                    ? $run['storedIds'][$index]
                    : 11 + $index;
            }

            return $did->report = new ExportReport();
        }
    );

    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOptionsFromParameters')->andReturnSelf();
    $collection->shouldReceive('getOptions')->andReturn($options);
    $collection->shouldReceive('asMultiCollo')->andReturnUsing(
        static function (BuiltShipment $first, int $amount) use ($did, $run) {
            $did->multiColloArguments = [$first, $amount];

            if (! ($run['multiCollo'] ?? false)) {
                return null;
            }

            $multiCollo = Mockery::mock(BuiltShipment::class);
            $multiCollo->shouldReceive('getTrack')->andReturn($first->getTrack());

            return $multiCollo;
        }
    );

    $messageManager = Mockery::mock(ManagerInterface::class);
    $messageManager->shouldReceive('addErrorMessage')->andReturnUsing(static function ($message) use ($did, $messageManager) {
        $did->errors[] = (string) $message;

        return $messageManager;
    });

    (new NewShipmentExport(
        $storedAccount,
        $gridColumns,
        $shipmentTracks,
        $exportService,
        $builderFactory,
        $messageManager,
        $did->recorder
    ))->export($shipment, $collection);

    return $did;
}

it('builds one label per collo for the order', function () {
    $did = labelExportRun(['package_type' => 'package'], ['track_status' => '', 'track_number' => ''], 2);

    expect($did->factoryArguments)->toBe([['order' => $did->order]])
        ->and(array_column($did->builds, 'collo'))->toBe([1, 2])
        ->and($did->builds[0]['options'])->toBe(['package_type' => 'package'])
        ->and($did->concepts)->toHaveCount(1)
        ->and($did->concepts[0])->toHaveCount(2)
        ->and($did->addedTracks)->toHaveCount(2)
        ->and(array_column($did->written, 0))->toBe([7]);

    $did->recorder->shouldHaveReceived('record')->once()->with($did->report, $did->concepts[0]);
});

it('adds a track only for the shipments the API gave a consignment id', function () {
    $did = labelExportRun([], ['track_status' => '', 'track_number' => ''], 3, ['storedIds' => [11, null, 13]]);

    $tracks = array_map(static fn($built) => $built->getTrack(), $did->concepts[0]);

    expect($did->addedTracks)->toBe([$tracks[0], $tracks[2]]);
});

it('sends one multicollo shipment instead of a shipment per collo when the carrier takes one', function () {
    $did = labelExportRun([], ['track_status' => '', 'track_number' => ''], 3, ['multiCollo' => true]);

    expect(array_column($did->builds, 'collo'))->toBe([1])
        ->and($did->multiColloArguments[1])->toBe(3)
        ->and($did->concepts)->toHaveCount(1)
        ->and($did->concepts[0])->toHaveCount(1)
        ->and($did->concepts[0][0])->not->toBe($did->multiColloArguments[0])
        ->and($did->addedTracks)->toBe([$did->multiColloArguments[0]->getTrack()]);
});

it('names the order and sends nothing when a collo cannot be built', function () {
    $did = labelExportRun([], ['track_status' => '', 'track_number' => ''], 2, ['failAtCollo' => 2]);

    expect($did->errors)->toBe(['100000007: Weight is missing'])
        ->and($did->concepts)->toBe([])
        ->and($did->addedTracks)->toBe([])
        ->and($did->written)->toBe([]);

    $did->recorder->shouldHaveReceived('write')->once()->with($did->order, 'Weight is missing');
    $did->recorder->shouldNotHaveReceived('record');
});

it('builds one label when the order carries no label amount', function () {
    $did = labelExportRun(['carrier' => 'postnl']);

    expect(array_column($did->builds, 'collo'))->toBe([1])
        ->and($did->builds[0]['options'])->toBe(['carrier' => 'postnl']);
});

it('writes the two grid columns without saving the order', function () {
    // $order->save() rewrote every column of a possibly stale order and re-synced the grid for it.
    // save() is deliberately left unstubbed: a call to it fails this test.
    $columns = ['track_status' => 'status_3', 'track_number' => '["3SA"]'];
    $did     = labelExportRun([], $columns);

    // Set as well as written: Magento saves this order again after the observer.
    expect($did->written)->toBe([[7, $columns]])
        ->and($did->set)->toBe($columns);
});

it('does not blank a column on the order that the tracks cannot fill', function () {
    $did = labelExportRun([], ['track_status' => 'status_3', 'track_number' => '']);

    expect($did->set)->toBe(['track_status' => 'status_3']);
});

it('refuses the export with the import error, before it reads the options, when the account has no stored features', function () {
    stubAccountSettingsReader([
        settingsPathFor('old-row-key') => accountSettingsRow([], ['account' => ['id' => 6, 'proposition_id' => 1]]),
    ]);
    $written = [];
    $export  = ppsShipmentExport($written, [], storedAccountForStores([4 => 'old-row-key']));

    // Unstubbed: reading the options, the first step of an export, fails this test.
    expect(fn() => $export->export(createShipment(['getStoreId' => 4]), Mockery::mock(MagentoOrderCollection::class)))
        ->toThrow(LocalizedException::class, StoredAccount::ERROR_FEATURES_UNKNOWN);
});
