<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\TrackTrace\GridCell;
use MyParcelNL\Magento\Service\TrackTrace\LinkResolver;

/**
 * @param array<int, array{number: string, url: string}> $links
 */
function renderGridCell(array $links, ?string $storedValue): ?string
{
    $resolver = Mockery::mock(LinkResolver::class);
    $resolver->shouldReceive('html')->with($links)->andReturn([] === $links ? '' : '<a class="myparcel-barcode-link">3SMYPA111</a>');

    return (new GridCell($resolver))->render($links, $storedValue);
}

it('renders the links, with the script that keeps a click on them from opening the order', function () {
    expect(renderGridCell([['number' => '3SMYPA111', 'url' => 'https://portal.example/track']], '3SMYPA111'))
        ->toStartWith('<a class="myparcel-barcode-link">3SMYPA111</a>')
        ->toContain("unbind('click')");
});

it('shows nothing for a barcode list that gave no link', function () {
    expect(renderGridCell([], '["3SMYPA111","3SMYPA222"]'))->toBeNull()
        ->and(renderGridCell([], '["–"]'))->toBeNull()
        ->and(renderGridCell([], null))->toBeNull();
});

it('escapes any other stored value, as the grid binds the cell as html', function () {
    expect(renderGridCell([], '3SMYPA111'))->toBe('3SMYPA111')
        ->and(renderGridCell([], '<b>'))->toBe('&lt;b&gt;');
});
