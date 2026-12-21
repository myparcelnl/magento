<?php

declare(strict_types=1);

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Export\LabelPositions;
use MyParcelNL\Magento\Ui\Component\Listing\Column\ShippingStatus;
use MyParcelNL\Magento\Ui\Component\Listing\Column\TrackActions;

/**
 * The order grid's row actions, for a store whose account has order v1 (store 1) and one without (store 2).
 *
 * The bootstrap stubs Magento's Column without getData(), so the column is a partial mock.
 */
function trackActionsFor(array $items): array
{
    $storedAccount = Mockery::mock(StoredAccount::class);
    $storedAccount->shouldReceive('hasOrderV1ForStore')->andReturnUsing(static fn(?int $storeId) => 1 === $storeId);

    $urlBuilder = Mockery::mock(UrlInterface::class);
    $urlBuilder->shouldReceive('getUrl')->andReturnUsing(
        static fn(string $route, array $params = []) => $route . '?' . http_build_query($params)
    );

    $labelPositions = Mockery::mock(LabelPositions::class, ['configured' => null, 'encode' => null]);

    $column = Mockery::mock(TrackActions::class, [
        Mockery::mock(ContextInterface::class),
        $storedAccount,
        Mockery::mock(UiComponentFactory::class),
        $urlBuilder,
        $labelPositions,
    ])->makePartial();
    $column->shouldReceive('getData')->with('name')->andReturn(TrackActions::NAME);

    return $column->prepareDataSource(['data' => ['items' => $items]])['data']['items'];
}

it('offers only the concept export for an order of an order v1 account', function () {
    [$row] = trackActionsFor([['entity_id' => 7, 'store_id' => 1, ShippingStatus::NAME => null]]);

    expect(array_keys($row[TrackActions::NAME]))->toBe(['action-create_concept'])
        ->and($row[TrackActions::NAME]['action-create_concept']['href'])->toContain('mypa_request_type=concept');
});

it('offers the label downloads, the concept and the shipment for an order of another account', function () {
    [$row] = trackActionsFor([['entity_id' => 8, 'store_id' => 2, ShippingStatus::NAME => null]]);

    expect($row[TrackActions::NAME])->toHaveKeys(['action-download_package_label', 'action-create_concept', 'action-ship_direct'])
        ->and($row[TrackActions::NAME]['action-create_concept']['href'])->toContain('mypa_request_type=concept');
});

it('hides the label and return mail actions of an exported order only for an order v1 account', function (int $storeId, bool $hidden) {
    [$row] = trackActionsFor([['entity_id' => 9, 'store_id' => $storeId, ShippingStatus::NAME => 'exported']]);

    expect($row[TrackActions::NAME]['action-create_concept']['hidden'])->toBe(! $hidden)
        ->and($row[TrackActions::NAME]['action-download_package_label']['hidden'])->toBe($hidden)
        ->and($row[TrackActions::NAME]['action-myparcel_send_return_mail']['hidden'])->toBe($hidden);
})->with([
    'order v1 account' => [1, true],
    'other account'    => [2, false],
]);
