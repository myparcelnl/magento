<?php

declare(strict_types=1);

use Magento\Sales\Model\Order;
use MyParcelNL\Magento\Service\Export\FulfilmentOrderBuilder;
use MyParcelNL\Sdk\Model\MyParcelRequest;

/**
 * What the admin is told when MyParcel does not confirm the orders of a PPS chunk.
 *
 * The real OrderCollection::save() runs against a fake cURL, so these cases go through the SDK's own
 * error handling, where a timeout and an error body are the same exception.
 */
afterEach(function () {
    MyParcelRequest::setCurlFactory(null);
});

it('tells the admin that a chunk MyParcel did not answer may have been created', function () {
    $run = runPpsChunk(
        ['100000001' => buildPpsOrder('100000001'), '100000002' => buildPpsOrder('100000002')],
        ['timeout' => 'Operation timed out after 10000 milliseconds']
    );

    expect($run['exported'])->toBe([])
        ->and($run['errors'])->toHaveCount(1)
        ->and($run['errors'][0])->toContain('MyParcel did not confirm these orders, so it is unknown whether it created them: 100000001, 100000002.')
        ->and($run['rows'])->toBe(['100000001' => $run['errors'][0], '100000002' => $run['errors'][0]])
        ->and($run['errors'][0])->toContain('Operation timed out');
});

it('does not mark an order exported when the answer leaves it out', function () {
    // A 5xx without a body throws nothing in the SDK: save() returns an empty collection.
    $run = runPpsChunk(
        ['100000001' => buildPpsOrder('100000001'), '100000002' => buildPpsOrder('100000002')],
        ['response' => '', 'code' => 502]
    );

    expect($run['exported'])->toBe([])
        ->and($run['errors'])->toHaveCount(1)
        ->and($run['errors'][0])->toContain('MyParcel did not confirm these orders, so it is unknown whether it created them: 100000001, 100000002.')
        ->and($run['rows'])->toBe(['100000001' => $run['errors'][0], '100000002' => $run['errors'][0]]);
});

it('marks only the orders the answer confirms, and names the others', function () {
    $run = runPpsChunk(
        ['100000001' => buildPpsOrder('100000001'), '100000002' => buildPpsOrder('100000002')],
        createOrdersAnswer(['100000002'])
    );

    expect($run['exported'])->toBe(['100000002'])
        ->and($run['errors'])->toHaveCount(1)
        ->and($run['errors'][0])->toContain('it is unknown whether it created them: 100000001.')
        ->and($run['rows'])->toBe(['100000002' => null, '100000001' => $run['errors'][0]]);
});

it('marks the other orders exported and names the one whose save failed', function () {
    // Built before the logger mock: the builder sets up its own object manager.
    $built = ['100000001' => buildPpsOrder('100000001'), '100000002' => buildPpsOrder('100000002')];

    $logger = mockLoggerFacade();
    $logger->shouldReceive('warning')->once()
        ->with('MyParcel export: order 100000001 created but not marked exported', Mockery::any());

    $run = runPpsChunk(
        $built,
        createOrdersAnswer(['100000001', '100000002']),
        null,
        null,
        static function (Order $order): void {
            if ('100000001' === $order->getIncrementId()) {
                throw new RuntimeException('Deadlock found');
            }
        }
    );

    expect($run['exported'])->toBe(['100000002'])
        ->and($run['errors'])->toBe([
            'MyParcel created these orders, but they could not be marked as exported: 100000001. Do not export them again. Please check the log.',
        ]);
});

it('builds every order with the options that the chunk was given', function () {
    $did     = new class { public array $errors = []; public array $warnings = []; public array $rows = []; };
    $options = ['package_type' => 'mailbox', 'label_amount' => 2];

    [$export, $magentoOrders] = createPpsExport(['100000001'], $did, static function (): void {
    });

    // The only order fails to build, so the chunk is empty and no request goes out.
    $builder = Mockery::mock(FulfilmentOrderBuilder::class);
    $builder->shouldReceive('build')->once()->with($magentoOrders[0], $options)
        ->andThrow(new RuntimeException('stopped before the request'));

    $export->exportChunk($builder, $magentoOrders, $options);

    expect($did->errors)->toBe(['100000001: stopped before the request'])
        ->and($did->rows)->toBe(['100000001' => 'stopped before the request']);
});
