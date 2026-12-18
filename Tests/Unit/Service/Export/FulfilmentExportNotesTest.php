<?php

declare(strict_types=1);

use Magento\Framework\DataObject;
use MyParcelNL\Sdk\Model\MyParcelRequest;

/**
 * The status-history comments an Order v1 export sends as order notes: one status-history query per chunk,
 * not one per order, and one note request per confirmed order.
 */
afterEach(function () {
    MyParcelRequest::setCurlFactory(null);
});

/** Get the note texts of each note request, in request order. */
function getSentNotes(array $run): array
{
    return array_map(
        static fn (string $body): array => array_column(json_decode($body, true)['data']['order_notes'], 'note'),
        $run['sent']['notes'] ?? []
    );
}

it('groups every order\'s comments in one query, from the orders the chunk already holds', function () {
    // No order lookup by increment id: two stores can share one, and the chunk has the orders.
    $history = createHistoryRows([
        new DataObject(['parent_id' => '11', 'comment' => 'first']),
        new DataObject(['parent_id' => '12', 'comment' => 'second']),
        new DataObject(['parent_id' => '11', 'comment' => 'third']),
    ]);

    $run = runOrderV1Chunk(
        ['100000001' => buildOrderV1Order('100000001'), '100000002' => buildOrderV1Order('100000002')],
        createOrdersAnswer(['100000001', '100000002']),
        $history
    );

    expect(getSentNotes($run))->toBe([['first', 'third'], ['second']])
        ->and($history->filters)->toBe(['parent_id' => ['in' => [11, 12]]]);
});

it('skips a history row that carries no comment', function () {
    $history = createHistoryRows([
        new DataObject(['parent_id' => '11', 'comment' => null]),
        new DataObject(['parent_id' => '11', 'comment' => 'kept']),
    ]);

    $run = runOrderV1Chunk(['100000001' => buildOrderV1Order('100000001')], createOrdersAnswer(['100000001']), $history);

    expect(getSentNotes($run))->toBe([['kept']]);
});

it('asks for no comments when MyParcel confirms no order', function () {
    $history = createHistoryRows([new DataObject(['parent_id' => '11', 'comment' => 'never sent'])]);

    $run = runOrderV1Chunk(['100000001' => buildOrderV1Order('100000001')], createOrdersAnswer([]), $history);

    expect($history->filters)->toBe([])
        ->and($run['sent'])->not->toHaveKey('notes');
});

it('warns when MyParcel saves fewer notes than were sent', function () {
    $history = createHistoryRows([
        new DataObject(['parent_id' => '11', 'comment' => 'one']),
        new DataObject(['parent_id' => '11', 'comment' => 'two']),
    ]);

    $run = runOrderV1Chunk(
        ['100000001' => buildOrderV1Order('100000001')],
        createOrdersAnswer(['100000001']),
        $history,
        ['response' => json_encode(['data' => ['order_notes' => [['note' => 'one', 'author' => 'webshop']]]]), 'code' => 200]
    );

    expect($run['warnings'])->toBe(['100000001: 1 of 2 order notes were not exported to MyParcel.']);
});
