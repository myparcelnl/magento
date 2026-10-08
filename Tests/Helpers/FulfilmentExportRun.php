<?php

declare(strict_types=1);

use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Status\History\CollectionFactory as OrderStatusHistoryCollectionFactory;
use MyParcelNL\Magento\Service\Export\ExportErrorRecorder;
use MyParcelNL\Magento\Service\Export\FulfilmentExport;
use MyParcelNL\Magento\Service\Export\FulfilmentOrderBuilder;
use MyParcelNL\Magento\Service\UserAgent;
use MyParcelNL\Sdk\Helper\MyParcelCurl;
use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;
use MyParcelNL\Sdk\Model\Fulfilment\Order as FulfilmentOrder;
use MyParcelNL\Sdk\Model\MyParcelRequest;

/**
 * Runs FulfilmentExport::exportChunk() against a fake cURL from MyParcelRequest::setCurlFactory(), so a
 * chunk goes through the SDK's own request and error handling. Reset the factory in afterEach().
 */

/** Build an order with the real builder, with the given increment id as its external identifier. */
function buildPpsOrder(string $incrementId): FulfilmentOrder
{
    return createFulfilmentOrderBuilder()->build(
        createFulfilmentMagentoOrder(
            ['carrier' => CarrierPostNL::NAME, 'deliveryType' => 'standard'],
            ['getIncrementId' => $incrementId]
        ),
        []
    );
}

/** Create the answer of the Order v1 API that confirms these increment ids, each with uuid "uuid-<increment id>". */
function createOrdersAnswer(array $incrementIds): array
{
    $orders = array_map(
        static fn (string $incrementId): array => ['uuid' => "uuid-$incrementId", 'external_identifier' => $incrementId],
        $incrementIds
    );

    return ['response' => json_encode(['data' => ['orders' => $orders]]), 'code' => 200];
}

/** Create a status-history collection that iterates $rows and records its filters. */
function createHistoryRows(array $rows): object
{
    return new class($rows) implements IteratorAggregate {
        private array $rows;
        public array  $filters = [];

        public function __construct(array $rows)
        {
            $this->rows = $rows;
        }

        public function addFieldToFilter($field, $condition = null): self
        {
            $this->filters[$field] = $condition;

            return $this;
        }

        public function setOrder($field, $direction = 'DESC'): self
        {
            return $this;
        }

        public function getIterator(): Iterator
        {
            return new ArrayIterator($this->rows);
        }
    };
}

/**
 * Create a FulfilmentExport and one Magento order per increment id (entity id 11, 12, ...). Order saves
 * go to $save; errors and warnings land in $did->errors and $did->warnings, export errors in $did->rows.
 *
 * @param string[] $incrementIds
 *
 * @return array{0: FulfilmentExport, 1: Order[]}
 */
function createPpsExport(array $incrementIds, object $did, callable $save, ?object $history = null): array
{
    $orderResource = Mockery::mock(OrderResource::class);
    $orderResource->shouldReceive('save')->andReturnUsing($save);

    $userAgent = Mockery::mock(UserAgent::class);
    $userAgent->shouldReceive('map')->andReturn([]);

    $messageManager = Mockery::mock(ManagerInterface::class);
    $messageManager->shouldReceive('addErrorMessage')->andReturnUsing(static function ($message) use ($did) {
        $did->errors[] = (string) $message;
    });
    $messageManager->shouldReceive('addWarningMessage')->andReturnUsing(static function ($message) use ($did) {
        $did->warnings[] = (string) $message;
    });

    $historyFactory = Mockery::mock(OrderStatusHistoryCollectionFactory::class);
    $historyFactory->shouldReceive('create')->andReturn($history ?? createHistoryRows([]));

    $errorRecorder = Mockery::mock(ExportErrorRecorder::class);
    $errorRecorder->shouldReceive('write')->andReturnUsing(
        static function (Order $order, ?string $error) use ($did): void {
            $did->rows[$order->getIncrementId()] = $error;
        }
    );

    $magentoOrders = [];

    foreach (array_values($incrementIds) as $index => $incrementId) {
        $order = Mockery::mock(Order::class);
        $order->shouldReceive('getIncrementId')->andReturn((string) $incrementId);
        // As the database gives it: a string.
        $order->shouldReceive('getEntityId')->andReturn((string) (11 + $index));
        $order->shouldReceive('setData')->andReturnSelf();
        $order->shouldReceive('setIsInProcess')->andReturnSelf();
        $magentoOrders[] = $order;
    }

    $export = new FulfilmentExport($userAgent, $messageManager, $orderResource, $historyFactory, $errorRecorder);

    return [$export, $magentoOrders];
}

/**
 * Run exportChunk() for one chunk. $answer answers the order request, $noteAnswer every order-note request.
 *
 * @param array<string,FulfilmentOrder>                           $builtByIncrementId what the builder returns per order
 * @param array{response?: string, code?: int, timeout?: string} $answer
 * @param array{response: string, code: int}|null                $noteAnswer
 *
 * @return array{errors: string[], warnings: string[], exported: string[], sent: array<string, string[]>, headers: array<string, array<string, string>[]>, rows: array<string, string|null>}
 */
function runPpsChunk(
    array    $builtByIncrementId,
    array    $answer,
    ?object  $history = null,
    ?array   $noteAnswer = null,
    ?callable $save = null
): array
{
    $did = new class {
        public array $errors   = [];
        public array $warnings = [];
        public array $exported = [];
        public array $sent     = [];
        public array $headers  = [];
        public array $rows     = [];
    };

    MyParcelRequest::setCurlFactory(static function () use ($answer, $noteAnswer, $did): MyParcelCurl {
        $curl   = Mockery::mock(MyParcelCurl::class);
        $isNote = false;

        $curl->shouldReceive('write')->andReturnUsing(
            static function ($method, $url, $headers = [], $body = '') use ($curl, $did, &$isNote) {
                $isNote = false !== strpos((string) $url, '/notes');
                $did->sent[$isNote ? 'notes' : 'orders'][] = (string) $body;
                $did->headers[$isNote ? 'notes' : 'orders'][] = (array) $headers;

                return $curl;
            }
        );

        $curl->shouldReceive('getResponse')->andReturnUsing(static function () use ($answer, $noteAnswer, &$isNote) {
            $current = $isNote ? ($noteAnswer ?? ['response' => '{"data":{"order_notes":[]}}', 'code' => 200]) : $answer;

            // MyParcelCurl::getResponse() throws the cURL error itself when curl_exec() fails.
            if (isset($current['timeout'])) {
                throw new Exception($current['timeout'], 28);
            }

            return ['response' => $current['response'], 'headers' => [], 'code' => $current['code']];
        });
        $curl->shouldReceive('close')->andReturnSelf();

        return $curl;
    });

    [$export, $magentoOrders] = createPpsExport(
        array_keys($builtByIncrementId),
        $did,
        static function (Order $order) use ($save, $did): void {
            // A custom $save throws for an order whose save fails; it records nothing itself.
            if ($save) {
                $save($order);
            }

            $did->exported[] = $order->getIncrementId();
        },
        $history
    );

    $builder = Mockery::mock(FulfilmentOrderBuilder::class);

    foreach ($magentoOrders as $order) {
        $builder->shouldReceive('build')->with($order, Mockery::any())
            ->andReturn($builtByIncrementId[$order->getIncrementId()]);
    }

    $export->exportChunk($builder, $magentoOrders, []);

    return [
        'errors'   => $did->errors,
        'warnings' => $did->warnings,
        'exported' => $did->exported,
        'sent'     => $did->sent,
        'headers'  => $did->headers,
        'rows'     => $did->rows,
    ];
}
