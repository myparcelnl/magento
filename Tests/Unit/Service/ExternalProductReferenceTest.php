<?php

declare(strict_types=1);

it('reads the reference of a simple product', function () {
    expect(externalProductReferenceReading([7 => 'zonos-7'])->getForOrderItem(mockOrderRow(7)))->toBe('zonos-7');
});

it('gives null when there is no reference', function ($storedValue) {
    expect(externalProductReferenceReading([7 => $storedValue])->getForOrderItem(mockOrderRow(7)))->toBeNull();
})->with([
    'no product or stored value' => [[]],
    'no product id'              => [false],
    'empty stored text'          => [''],
]);

it('gives null when the order row does not exist', function () {
    expect(externalProductReferenceReading([])->getForOrderItem(null))->toBeNull();
});

it('takes the variant before the parent, from either row of a configurable', function (array $stored, string $expected) {
    $reader = externalProductReferenceReading($stored);

    $parentRow  = mockOrderRow(4, 'configurable', ['getChildrenItems' => [mockOrderRow(9)]]);
    $variantRow = mockOrderRow(9, 'simple', ['getParentItem' => mockOrderRow(4, 'configurable')]);

    expect($reader->getForOrderItem($parentRow))->toBe($expected)
        ->and($reader->getForOrderItem($variantRow))->toBe($expected);
})->with([
    'both have one'        => [[4 => 'zonos-parent', 9 => 'zonos-variant'], 'zonos-variant'],
    'only the parent'      => [[4 => 'zonos-parent'], 'zonos-parent'],
    'the variant is empty' => [[4 => 'zonos-parent', 9 => ''], 'zonos-parent'],
]);

it('keeps the references of a bundle and its children apart', function () {
    $reader = externalProductReferenceReading([4 => 'zonos-bundle', 9 => 'zonos-child']);

    $bundleRow = mockOrderRow(4, 'bundle', ['getChildrenItems' => [mockOrderRow(9), mockOrderRow(10)]]);
    $childRow  = mockOrderRow(10, 'simple', ['getParentItem' => mockOrderRow(4, 'bundle')]);

    expect($reader->getForOrderItem($bundleRow))->toBe('zonos-bundle')
        ->and($reader->getForOrderItem($childRow))->toBeNull();
});
