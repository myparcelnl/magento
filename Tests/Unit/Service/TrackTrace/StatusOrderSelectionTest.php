<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\TrackTrace\StatusOrderSelection;
use MyParcelNL\Magento\Service\TrackTrace\TrackNumber;

/**
 * Capture the conditions the selection puts on the cron's query. The selection decides which
 * orders the cron can see. Assert which facts it keys on, not its SQL text.
 *
 * @return array{filters: array, wheres: string[], bindings: array, subBindings: array, subSelects: array<string,array>}
 */
function capturedSelection(): array
{
    $captured = new class {
        public array $filters = [];
        public array $wheres  = [];
        /** @var array<int,array{0: string, 1: mixed}> every where() of the outer select, with its bound value */
        public array $bindings = [];
        /** @var array<int,array{0: string, 1: mixed}> the same for the EXISTS subselects */
        public array $subBindings = [];
        /** @var array<string,array<int,array{0: string, 1: mixed}>> the where()s of each subselect, by its rendered name */
        public array $subSelects = [];
    };

    $select = Mockery::mock(Magento\Framework\DB\Select::class);
    $select->shouldReceive('where')->andReturnUsing(static function (...$args) use ($select, $captured) {
        $captured->wheres[]   = (string) $args[0];
        $captured->bindings[] = [(string) $args[0], $args[1] ?? null];

        return $select;
    });

    // Each subselect renders as its own name, so an outer condition shows which one it wraps.
    $newSubSelect = static function () use ($captured) {
        $name                        = 'SUBSELECT_' . count($captured->subSelects);
        $captured->subSelects[$name] = [];

        $subSelect = Mockery::mock(Magento\Framework\DB\Select::class);
        $subSelect->shouldReceive('from')->andReturnSelf();
        $subSelect->shouldReceive('where')->andReturnUsing(static function (...$args) use ($subSelect, $captured, $name) {
            $binding                       = [(string) $args[0], $args[1] ?? null];
            $captured->subBindings[]       = $binding;
            $captured->subSelects[$name][] = $binding;

            return $subSelect;
        });
        $subSelect->shouldReceive('__toString')->andReturn($name);

        return $subSelect;
    };

    $connection = Mockery::mock(Magento\Framework\DB\Adapter\AdapterInterface::class);
    $connection->shouldReceive('select')->andReturnUsing($newSubSelect);

    $orders = Mockery::mock(Magento\Sales\Model\ResourceModel\Order\Collection::class);
    foreach (['addFieldToSelect', 'setPageSize', 'setOrder'] as $fluent) {
        $orders->shouldReceive($fluent)->andReturnSelf();
    }
    $orders->shouldReceive('addFieldToFilter')->andReturnUsing(
        static function (string $field, $condition) use ($orders, $captured) {
            $captured->filters[$field] = $condition;

            return $orders;
        }
    );
    $orders->shouldReceive('getConnection')->andReturn($connection);
    $orders->shouldReceive('getTable')->andReturnUsing(static fn(string $tableName): string => $tableName);
    $orders->shouldReceive('getSelect')->andReturn($select);
    $orders->shouldReceive('getData')->andReturn([]);

    $orderCollectionFactory = Mockery::mock(Magento\Sales\Model\ResourceModel\Order\CollectionFactory::class);
    $orderCollectionFactory->shouldReceive('create')->andReturn($orders);

    (new StatusOrderSelection(
        $orderCollectionFactory,
        Mockery::mock(Magento\Sales\Model\ResourceModel\Order\Shipment\Track\CollectionFactory::class)
    ))->getOrdersAwaitingBarcode();

    return [
        'filters'     => $captured->filters,
        'wheres'      => $captured->wheres,
        'bindings'    => $captured->bindings,
        'subBindings' => $captured->subBindings,
        'subSelects'  => $captured->subSelects,
    ];
}

/**
 * Get the where()s of the subselect that the outer condition starting with $prefix wraps.
 *
 * @return array<int,array{0: string, 1: mixed}>|null null when no outer condition starts so
 */
function subSelectWrappedBy(array $selection, string $prefix): ?array
{
    foreach ($selection['wheres'] as $where) {
        if (0 === strpos($where, $prefix) && preg_match('/^\((SUBSELECT_\d+)\)/', substr($where, strlen($prefix)), $match)) {
            return $selection['subSelects'][$match[1]];
        }
    }

    return null;
}

it('selects on the export marker, not on a grid display column', function () {
    // myparcel_uuid says the order reached MyParcel. track_status is a translated display value.
    expect(capturedSelection()['filters'])->toHaveKey(Config::FIELD_MYPARCEL_UUID)
        ->and(capturedSelection()['filters'][Config::FIELD_MYPARCEL_UUID])->toBe(['notnull' => true]);
});

it('bounds the window from below by created_at, as loadRecentOrders does', function () {
    // Selecting orders the second query then drops by created_at would poll them forever.
    expect(capturedSelection()['filters'])->toHaveKey('created_at')
        ->and(array_keys(capturedSelection()['filters']['created_at']))->toBe(['gteq']);
});

it('excludes an order with a track that already has a real barcode', function () {
    $realBarcode = subSelectWrappedBy(capturedSelection(), 'NOT EXISTS ');

    expect($realBarcode)->not->toBeNull()
        ->and($realBarcode)->toContain(['t.track_number NOT IN (?)', TrackNumber::PLACEHOLDERS]);
});

it('still selects an order whose grid column holds only a placeholder', function () {
    // Existing order rows can hold a placeholder as a JSON list, as toOrderRow() writes it. They
    // must still be selected, without a data fix.
    $selection     = capturedSelection();
    $placeholderIn = array_values(array_filter(
        $selection['bindings'],
        static fn(array $binding): bool => false !== strpos($binding[0], 'main_table.track_number IN (?)')
    ));

    expect(implode(' ', $selection['wheres']))->toContain('main_table.track_number IS NULL')
        ->and($placeholderIn)->toHaveCount(1)
        ->and($placeholderIn[0][1])->toBe(array_map(
            static fn(string $placeholder): string => TrackNumber::toOrderRow([$placeholder]),
            TrackNumber::PLACEHOLDERS
        ));
});

it('lets a barcode on the order row settle it only for an order with no track', function () {
    // An order shipped in Magento can have a real barcode on the order row and a placeholder on the
    // track. The order row alone must not settle it.
    $anyTrack = subSelectWrappedBy(capturedSelection(), 'EXISTS ');

    expect($anyTrack)->not->toBeNull()
        ->and(array_filter(array_column($anyTrack, 1), 'is_array'))->toBe([]);
});

it('treats printed as still waiting, because no barcode arrived', function () {
    // Asserted through the query, not by restating the constant: a selector that stopped binding
    // the placeholders would call a printed-but-barcodeless order done and never look again.
    $bound = array_merge(capturedSelection()['bindings'], capturedSelection()['subBindings']);
    $values = array_filter(array_column($bound, 1), 'is_array');

    expect($values)->toContain(TrackNumber::PLACEHOLDERS);
});

it('only counts this module carrier tracks', function () {
    // Another carrier's barcode on the same order says nothing about the MyParcel shipment.
    $bound = array_merge(capturedSelection()['bindings'], capturedSelection()['subBindings']);

    expect(array_column($bound, 1))->toContain(Carrier::CODE);
});

it('polls only tracks with a MyParcel shipment id whose status is not final', function () {
    $filters = [];

    $tracks = Mockery::mock(Magento\Sales\Model\ResourceModel\Order\Shipment\Track\Collection::class);
    foreach (['addFieldToSelect', 'setPageSize', 'setOrder'] as $fluent) {
        $tracks->shouldReceive($fluent)->andReturnSelf();
    }
    $tracks->shouldReceive('addAttributeToFilter')->andReturnUsing(
        static function (string $field, $condition) use ($tracks, &$filters) {
            $filters[$field] = $condition;

            return $tracks;
        }
    );
    $tracks->shouldReceive('getData')->andReturn([['order_id' => 7], ['order_id' => 7], ['order_id' => 9]]);

    $trackCollectionFactory = Mockery::mock(Magento\Sales\Model\ResourceModel\Order\Shipment\Track\CollectionFactory::class);
    $trackCollectionFactory->shouldReceive('create')->andReturn($tracks);

    $orderIds = (new StatusOrderSelection(
        Mockery::mock(Magento\Sales\Model\ResourceModel\Order\CollectionFactory::class),
        $trackCollectionFactory
    ))->getOrderIdsToPoll();

    expect(array_values($orderIds))->toBe([7, 9])
        ->and($filters)->toHaveKey('myparcel_shipment_id')
        ->and($filters['myparcel_shipment_id'])->toBe(['notnull' => true])
        ->and($filters['myparcel_status'])->toBe([1, 2, 3, 4, 5, 6, 8])
        ->and($filters['carrier_code'])->toBe(Carrier::CODE);
});
