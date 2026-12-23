<?php

declare(strict_types=1);

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Sales\Model\Order\Shipment\Track;
use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Magento\Model\Settings\Proposition;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\TrackTrace\LinkResolver;
use MyParcelNL\Magento\Service\TrackTrace\TrackTraceUrl;

/**
 * The link an admin sees: the one the API issued where it is stored, a constructed one where it is
 * not, and no link at all where nothing can be constructed honestly.
 */
/** @param array $orderRows what the order-row query answers, for orders without a real barcode on a MyParcel track */
function makeLinkResolver(array $rows, ?int $propositionId = 1, array &$wheres = [], array $orderRows = []): LinkResolver
{
    $select = Mockery::mock(Select::class);
    $select->shouldReceive('from', 'joinLeft', 'order')->andReturnSelf();
    $select->shouldReceive('where')->andReturnUsing(function (string $condition, $value = null) use ($select, &$wheres) {
        $wheres[] = [$condition, $value];

        return $select;
    });

    $connection = Mockery::mock(AdapterInterface::class);
    $connection->shouldReceive('select')->andReturn($select);
    $connection->shouldReceive('quoteInto')->andReturn('');
    $connection->shouldReceive('fetchAll')->andReturn($rows, $orderRows);
    // orderContext() reads the store and shipping address off the order itself; the fixture rows
    // carry those same columns.
    $connection->shouldReceive('fetchRow')->andReturn($rows[0] ?? false);

    $resource = Mockery::mock(ResourceConnection::class);
    $resource->shouldReceive('getConnection')->andReturn($connection);
    $resource->shouldReceive('getTableName')->andReturnUsing(static fn(string $table): string => $table);

    $proposition = Mockery::mock(StoredAccount::class);
    $proposition->shouldReceive('propositionForStore')->andReturn(Proposition::forId($propositionId));
    $proposition->shouldReceive('homeCountryForStore')
        ->andReturn((Proposition::forId($propositionId) ?? Proposition::default())->getCountryCode());

    return new LinkResolver(
        $resource,
        $proposition,
        new TrackTraceUrl()
    );
}

/** @return array<string, mixed> */
function trackRow(array $overrides = []): array
{
    return array_merge([
        'order_id'                => 7,
        'track_number'            => '3STBJG123456789',
        'myparcel_tracktrace_url' => null,
        'store_id'                => 1,
        'postcode'                => '2131 BC',
        'country_id'              => 'NL',
    ], $overrides);
}

it('uses the stored link the API issued', function () {
    $links = makeLinkResolver([trackRow(['myparcel_tracktrace_url' => 'https://myparcel.me/track-trace/abc'])]);

    expect($links->forOrders([7])[7][0]['url'])->toBe('https://myparcel.me/track-trace/abc');
});

it('constructs the link when none is stored', function () {
    $links = makeLinkResolver([trackRow()]);

    expect($links->forOrders([7])[7][0]['url'])
        ->toBe('https://myparcel.me/track-trace/3STBJG123456789/2131BC/NL');
});

it('constructs the belgian host from the store proposition', function () {
    $links = makeLinkResolver([trackRow(['postcode' => '2000', 'country_id' => 'BE'])], 3);

    expect($links->forOrders([7])[7][0]['url'])
        ->toBe('https://sendmyparcel.me/track-trace/3STBJG123456789/2000/BE');
});

it('links to the default portal when the store has no proposition the module lists', function () {
    $links = makeLinkResolver([trackRow()], null);

    expect($links->forOrders([7])[7][0]['url'])->toBe('https://myparcel.me/track-trace/3STBJG123456789/2131BC/NL');
});

it('constructs no link for a proposition without a portal host', function () {
    $links = makeLinkResolver([trackRow()], 6);

    expect($links->forOrders([7])[7][0]['url'])->toBe('');
});

it('reads an order with no country as one in the home country of the account', function (int $propositionId, string $url) {
    $links = makeLinkResolver([trackRow(['country_id' => null])], $propositionId);

    expect($links->forOrders([7])[7][0]['url'])->toBe($url);
})->with([
    'NL account' => [1, 'https://myparcel.me/track-trace/3STBJG123456789/2131BC/NL'],
    'BE account' => [3, 'https://sendmyparcel.me/track-trace/3STBJG123456789/2131BC/BE'],
]);

it('still lists the barcode when no url can be constructed', function () {
    $links = makeLinkResolver([trackRow(['postcode' => ''])]);
    $row   = $links->forOrders([7])[7][0];

    expect($row['url'])->toBe('')
        ->and($row['number'])->toBe('3STBJG123456789')
        ->and($links->html([$row]))->toBe('3STBJG123456789<br/>');
});

it('never links a barcode that is only a placeholder', function () {
    $links = makeLinkResolver([trackRow(['track_number' => 'printed']), trackRow(['track_number' => '–'])]);
    $rows  = $links->forOrders([7])[7];

    expect($rows[0]['url'])->toBe('')
        ->and($rows[1]['url'])->toBe('')
        ->and($links->html($rows))->toBe('printed<br/>-<br/>');
});

it('renders a real barcode as a link', function () {
    $links = makeLinkResolver([trackRow()]);

    expect($links->htmlForOrder(7))->toBe(
        '<a class="myparcel-barcode-link" target="_blank" rel="noopener"'
        . ' href="https://myparcel.me/track-trace/3STBJG123456789/2131BC/NL">3STBJG123456789</a><br/>'
    );
});

it('does not link a stored url whose scheme is not http, but the built one', function () {
    // The column is written verbatim from the api response, and the grid renders this string
    // through a `html:` binding. htmlspecialchars alone would keep a javascript: href clickable.
    $links = makeLinkResolver([trackRow(['myparcel_tracktrace_url' => 'javascript:alert(1)'])]);

    expect($links->htmlForOrder(7))->toBe(
        '<a class="myparcel-barcode-link" target="_blank" rel="noopener"'
        . ' href="https://myparcel.me/track-trace/3STBJG123456789/2131BC/NL">3STBJG123456789</a><br/>'
    );
});

it('links a stored https url from the api', function () {
    $links = makeLinkResolver([trackRow(['myparcel_tracktrace_url' => 'https://portal.myparcel.nl/t/abc'])]);

    expect($links->htmlForOrder(7))->toBe(
        '<a class="myparcel-barcode-link" target="_blank" rel="noopener"'
        . ' href="https://portal.myparcel.nl/t/abc">3STBJG123456789</a><br/>'
    );
});

it('gives no html for an order with no tracks', function () {
    expect(makeLinkResolver([])->htmlForOrder(7))->toBe('');
});

it('keeps every track of an order, in the order they were read', function () {
    $links = makeLinkResolver([
        trackRow(['myparcel_tracktrace_url' => 'https://myparcel.me/track-trace/one']),
        trackRow(['myparcel_tracktrace_url' => 'https://myparcel.me/track-trace/two']),
    ]);

    expect(array_column($links->forOrders([7])[7], 'url'))
        ->toBe(['https://myparcel.me/track-trace/one', 'https://myparcel.me/track-trace/two']);
});

it('takes a single track its own stored link without touching the database', function () {
    $track = Mockery::mock(Track::class);
    $track->shouldReceive('getData')->with('myparcel_tracktrace_url')->andReturn('https://myparcel.me/track-trace/stored');

    expect(makeLinkResolver([])->forTrack($track))->toBe('https://myparcel.me/track-trace/stored');
});

/**
 * The customer email takes forTrack() straight into an href, where html() would have run the same
 * value through safeHref(). One allow-list, both readers.
 */
it('refuses a stored link whose scheme we do not follow, and falls back', function () {
    $track = Mockery::mock(Track::class);
    $track->shouldReceive('getData')->with('myparcel_tracktrace_url')->andReturn('javascript:alert(1)');
    $track->shouldReceive('getOrderId')->andReturn(7);
    $track->shouldReceive('getNumber')->andReturn('3STBJG999999999');

    expect(makeLinkResolver([trackRow()])->forTrack($track))
        ->toBe('https://myparcel.me/track-trace/3STBJG999999999/2131BC/NL');
});

it('answers nothing rather than a bad scheme when there is no fallback either', function () {
    $track = Mockery::mock(Track::class);
    $track->shouldReceive('getData')->with('myparcel_tracktrace_url')->andReturn('data:text/html,<script>');
    $track->shouldReceive('getOrderId')->andReturn(7);

    expect(makeLinkResolver([])->forTrack($track))->toBe('');
});

it('builds a single track its link from its own barcode', function () {
    $track = Mockery::mock(Track::class);
    $track->shouldReceive('getData')->with('myparcel_tracktrace_url')->andReturn(null);
    $track->shouldReceive('getOrderId')->andReturn(7);
    $track->shouldReceive('getNumber')->andReturn('3STBJG999999999');

    // The row carries an older barcode; the track's own must win.
    expect(makeLinkResolver([trackRow()])->forTrack($track))
        ->toBe('https://myparcel.me/track-trace/3STBJG999999999/2131BC/NL');
});

/*
 * The html() contract: it is echoed unescaped by the grid and by order_view.phtml, so nothing that
 * came out of the database may reach the page as markup.
 */

it('escapes a barcode payload in both the href and the link text', function () {
    $links = makeLinkResolver([trackRow(['track_number' => '<img src=x onerror=alert(1)>'])]);

    expect($links->htmlForOrder(7))
        ->not->toContain('<img')
        ->toContain('&lt;img src=x onerror=alert(1)&gt;');
});

it('escapes a stored link before it reaches the href', function () {
    $links = makeLinkResolver([
        trackRow(['myparcel_tracktrace_url' => 'https://myparcel.me/"><svg/onload=alert(1)>']),
    ]);

    expect($links->htmlForOrder(7))
        ->not->toContain('<svg')
        ->not->toContain('"><');
});

/*
 * An order can carry tracks this module never made, such as a manual one or another carrier's.
 * They belong to no MyParcel portal, so they must not reach this block.
 */

it('asks the database for myparcel tracks only', function () {
    $wheres = [];

    makeLinkResolver([trackRow()], 1, $wheres)->forOrders([7]);

    expect($wheres)->toContain(['track.carrier_code = ?', Carrier::CODE]);
});

it('builds a single track its link without reading any track row', function () {
    $track = Mockery::mock(Track::class);
    $track->shouldReceive('getData')->with('myparcel_tracktrace_url')->andReturn(null);
    $track->shouldReceive('getOrderId')->andReturn(7);
    $track->shouldReceive('getNumber')->andReturn('3STBJG999999999');

    $wheres = [];
    $link   = makeLinkResolver([trackRow()], 1, $wheres)->forTrack($track);

    expect($link)->toBe('https://myparcel.me/track-trace/3STBJG999999999/2131BC/NL')
        ->and($wheres)->toBe([['sales_order.entity_id = ?', 7]]);
});

/**
 * The status cron writes the barcodes of an order that it ships without a shipment to the order row
 * only, as a JSON list. The grid and the order view link them, as they do a track.
 */
function linkOrderRow(array $overrides = []): array
{
    return array_merge([
        'order_id'     => 7,
        'track_number' => '["3SMYPA111","3SMYPA222"]',
        'store_id'     => 1,
        'postcode'     => '2131 BC',
        'country_id'   => 'NL',
    ], $overrides);
}

it('links the barcodes on the order row of an order with no track', function () {
    $wheres = [];
    $links  = makeLinkResolver([], 1, $wheres, [linkOrderRow()]);

    expect($links->forOrders([7])[7])->toBe([
        ['number' => '3SMYPA111', 'url' => 'https://myparcel.me/track-trace/3SMYPA111/2131BC/NL'],
        ['number' => '3SMYPA222', 'url' => 'https://myparcel.me/track-trace/3SMYPA222/2131BC/NL'],
    ]);
});

it('shows the order row barcodes on the order view', function () {
    $wheres = [];

    expect(makeLinkResolver([], 1, $wheres, [linkOrderRow()])->htmlForOrder(7))
        ->toContain('href="https://myparcel.me/track-trace/3SMYPA111/2131BC/NL"');
});

it('links the order row barcodes in place of a track that holds only a placeholder', function () {
    $wheres = [];
    $links  = makeLinkResolver([trackRow(['track_number' => '–'])], null, $wheres, [linkOrderRow()]);

    expect(array_column($links->forOrders([7])[7], 'number'))->toBe(['3SMYPA111', '3SMYPA222']);
});

it('reads the order row only for an order without a real barcode on its tracks', function () {
    $wheres = [];

    makeLinkResolver([trackRow()], null, $wheres, [linkOrderRow()])->forOrders([7]);

    expect(array_column($wheres, 0))->not->toContain('sales_order.entity_id IN (?)');
});
