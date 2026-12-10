<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Magento\Service\TrackTrace\StatusOrderSelection;
use MyParcelNL\Magento\Service\TrackTrace\TrackNumber;

/**
 * Capture the conditions the selection puts on the cron's query. The selection decides which
 * orders the cron can see. Assert which facts it keys on, not its SQL text.
 *
 * @return array{filters: array, wheres: string[], bindings: array, subBindings: array}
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
    };

    $select = Mockery::mock(Magento\Framework\DB\Select::class);
    $select->shouldReceive('where')->andReturnUsing(static function (...$args) use ($select, $captured) {
        $captured->wheres[]   = (string) $args[0];
        $captured->bindings[] = [(string) $args[0], $args[1] ?? null];

        return $select;
    });

    $subSelect = Mockery::mock(Magento\Framework\DB\Select::class);
    $subSelect->shouldReceive('from')->andReturnSelf();
    $subSelect->shouldReceive('where')->andReturnUsing(static function (...$args) use ($subSelect, $captured) {
        $captured->subBindings[] = [(string) $args[0], $args[1] ?? null];

        return $subSelect;
    });
    $subSelect->shouldReceive('__toString')->andReturn('SELECT 1');

    $connection = Mockery::mock(Magento\Framework\DB\Adapter\AdapterInterface::class);
    $connection->shouldReceive('select')->andReturn($subSelect);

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
    $orders->shouldReceive('getTable')->andReturnUsing(static fn(string $t): string => $t);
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
    ];
}

it('selects on the export marker, not on a grid display column', function () {
    // myparcel_uuid says the order reached MyParcel. track_status is a translated display value.
    expect(capturedSelection()['filters'])->toHaveKey('myparcel_uuid')
        ->and(capturedSelection()['filters']['myparcel_uuid'])->toBe(['notnull' => true]);
});

it('bounds the window from below by created_at, as loadRecentOrders does', function () {
    // Selecting orders the second query then drops by created_at would poll them forever.
    expect(capturedSelection()['filters'])->toHaveKey('created_at')
        ->and(array_keys(capturedSelection()['filters']['created_at']))->toBe(['gteq']);
});

it('adds a NOT EXISTS condition for a track that already has a real barcode', function () {
    $wheres = implode(' ', capturedSelection()['wheres']);

    expect($wheres)->toContain('NOT EXISTS');
});

it('still selects an order whose grid column holds only a placeholder', function () {
    // Existing rows can hold '-' in track_number. They must still be selected, without a data fix.
    $wheres = implode(' ', capturedSelection()['wheres']);

    expect($wheres)->toContain('main_table.track_number IS NULL')
        ->and($wheres)->toContain('main_table.track_number IN');
});

it('lets a barcode on the order row settle it only for an order with no track', function () {
    // An order shipped in Magento can have a real barcode on the order row and a placeholder on the
    // track. The order row alone must not settle it.
    $wheres = implode(' ', capturedSelection()['wheres']);

    expect($wheres)->toContain('EXISTS')
        ->and(substr_count($wheres, 'EXISTS'))->toBeGreaterThanOrEqual(2);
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
