<?php

declare(strict_types=1);

use Magento\Framework\App\RequestInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Model\AbstractModel;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use MyParcelNL\Magento\Model\Sales\MagentoCollection;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Observer\CreateConceptAfterInvoice;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Config;

it('skips the export after an invoice and logs why when the account features are unknown', function () {
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getGeneralConfig')->with('print/create_concept_after_invoice')->andReturn('1');

    $logger = stubAccountSettingsReader(
        [settingsPathFor('old-row-key') => accountSettingsRow([], ['account' => ['id' => 6, 'proposition_id' => 1]])],
        null,
        [
            RequestInterface::class => Mockery::mock(RequestInterface::class),
            Config::class           => $config,
            StoredAccount::class    => storedAccountForStores([3 => 'old-row-key']),
        ]
    );
    $logger->shouldReceive('warning')->once()->with(
        'Order 5 was not exported after its invoice: ' . StoredAccount::ERROR_FEATURES_UNKNOWN
    );

    // AbstractModel, not createOrder(): the observer checks instanceof, and the Order test stub is no AbstractModel.
    $order = Mockery::mock(AbstractModel::class, ['getId' => 5, 'getStoreId' => 3, 'getState' => 'processing']);
    $event = Mockery::mock(Observer::class);
    $event->shouldReceive('getEvent')->andReturn(new DataObject(['invoice' => new DataObject(['order' => $order])]));

    // Unstubbed: creating the Magento shipment, the first step of an export, fails this test.
    $observer = new CreateConceptAfterInvoice(Mockery::mock(MagentoOrderCollection::class));

    expect($observer->execute($event))->toBe($observer);
});

/** An invoice event for order 5 of store 3, with the concept export after an invoice switched on. */
function invoicedOrderEvent(bool $orderV1): Observer
{
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getGeneralConfig')->with('print/create_concept_after_invoice')->andReturn('1');

    $storedAccount = Mockery::mock(StoredAccount::class);
    $storedAccount->shouldReceive('hasOrderV1ForExport')->with(3)->andReturn($orderV1);

    $orders = Mockery::mock(OrderCollection::class);
    $orders->shouldReceive('addAttributeToFilter')->with('entity_id', ['in' => 5])->once();

    mockLoggerFacade([
        RequestInterface::class                         => Mockery::mock(RequestInterface::class),
        Config::class                                   => $config,
        StoredAccount::class                            => $storedAccount,
        MagentoCollection::PATH_MODEL_ORDER_COLLECTION => $orders,
    ]);

    $order = Mockery::mock(AbstractModel::class, ['getId' => 5, 'getStoreId' => 3, 'getState' => 'processing']);
    $event = Mockery::mock(Observer::class);
    $event->shouldReceive('getEvent')->andReturn(new DataObject(['invoice' => new DataObject(['order' => $order])]));

    return $event;
}

/** A collection that expects the first export steps, which both modes share. */
function invoiceExportCollection(): MagentoOrderCollection
{
    $collection = Mockery::mock(MagentoOrderCollection::class);
    $collection->shouldReceive('setOrderCollection')->once();
    $collection->shouldReceive('setOptionsFromParameters')->once()->andReturnSelf();
    $collection->shouldReceive('setNewMagentoShipment')->once()->andReturnSelf();

    return $collection;
}

it('exports the entire order after an invoice for an order v1 account', function () {
    $collection = invoiceExportCollection();
    $collection->shouldReceive('setFulfilment')->once()->andReturnSelf();
    // Unstubbed: setMagentoTrack(), where the shipment export branches off, fails this test.

    $event = invoicedOrderEvent(true); // first: it binds what the observer's constructor reads

    (new CreateConceptAfterInvoice($collection))->execute($event);
});

it('creates a concept shipment after an invoice for another account', function () {
    $collection = invoiceExportCollection();
    // Unstubbed: setFulfilment() fails this test.
    foreach (['setMagentoTrack', 'setNewMyParcelTracks', 'createMyParcelConcepts', 'updateMagentoTrack'] as $step) {
        $collection->shouldReceive($step)->once()->andReturnSelf();
    }

    $event = invoicedOrderEvent(false); // first: it binds what the observer's constructor reads

    (new CreateConceptAfterInvoice($collection))->execute($event);
});
