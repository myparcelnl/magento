<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\Export\LabelPositions;

/**
 * The paper size an export prints on. Only the modal picks one. Every other flow (the grid's direct
 * mass action, a row action) sends no mypa_paper_size and must use the configured paper type.
 */

it('prints a print with no chosen paper size on the configured paper type', function ($paperType, $expected) {
    expect(collectionFromParams([], $paperType)->getOption('positions'))->toBe($expected);
})->with([
    'A4 fills a sheet' => ['A4', LabelPositions::A4_SHEET],
    'A6 stays A6'      => ['A6', null],
    'not configured'   => [null, null],
]);

it('lets the modal override the configured paper type', function () {
    // The modal always sends the radio, so an explicit choice is the one case where the setting
    // must not win.
    expect(collectionFromParams(['mypa_paper_size' => 'A6'], 'A4')->getOption('positions'))->toBeNull();
});

it('keeps the positions the modal ticked', function () {
    $collection = collectionFromParams(
        ['mypa_paper_size' => 'A4', 'mypa_positions' => ['2', '4']],
        'A6'
    );

    expect($collection->getOption('positions'))->toBe(['2', '4']);
});
