<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Export;

use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Status\History\CollectionFactory as OrderStatusHistoryCollectionFactory;
use MyParcelNL\Magento\Cron\UpdateStatus;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\LogContext;
use MyParcelNL\Magento\Service\UserAgent;
use MyParcelNL\Sdk\Collection\Fulfilment\OrderCollection;
use MyParcelNL\Sdk\Collection\Fulfilment\OrderNotesCollection;
use MyParcelNL\Sdk\Model\Fulfilment\Order as FulfilmentOrder;
use MyParcelNL\Sdk\Model\Fulfilment\OrderNote;
use MyParcelNL\Sdk\Support\Str;
use Throwable;

/**
 * Sends one chunk of Magento orders to the Order v1 API ("Export entire order"), marks the orders
 * the answer confirms as exported, and sends their status-history comments as order notes.
 */
class FulfilmentExport
{
    private UserAgent                           $userAgent;
    private ManagerInterface                    $messageManager;
    private OrderResource                       $orderResource;
    private OrderStatusHistoryCollectionFactory $historyCollectionFactory;
    private ExportErrorRecorder                 $errorRecorder;

    public function __construct(
        UserAgent                           $userAgent,
        ManagerInterface                    $messageManager,
        OrderResource                       $orderResource,
        OrderStatusHistoryCollectionFactory $historyCollectionFactory,
        ExportErrorRecorder                 $errorRecorder
    )
    {
        $this->userAgent                = $userAgent;
        $this->messageManager           = $messageManager;
        $this->orderResource            = $orderResource;
        $this->historyCollectionFactory = $historyCollectionFactory;
        $this->errorRecorder            = $errorRecorder;
    }

    /**
     * One request, whose orders are marked exported before the next request goes out.
     *
     * A chunk that fails is reported and skipped rather than abandoning the account: the remaining
     * chunks are still worth sending, the same way one order failing to build does not stop the
     * others in its chunk.
     *
     * @param Order[] $magentoOrders
     */
    public function exportChunk(FulfilmentOrderBuilder $builder, array $magentoOrders, array $options): void
    {
        $orderCollection = (new OrderCollection())->setUserAgents($this->userAgent->map());
        $sent            = [];

        foreach ($magentoOrders as $magentoOrder) {
            try {
                $orderCollection->push($builder->build($magentoOrder, $options));
                $sent[] = $magentoOrder;
            } catch (Throwable $e) {
                $this->messageManager->addErrorMessage(
                    sprintf('%s: %s', $magentoOrder->getIncrementId(), $e->getMessage())
                );
                $this->errorRecorder->write($magentoOrder, $e->getMessage());
            }
        }

        if ($orderCollection->isEmpty()) {
            return;
        }

        try {
            $savedOrders = $orderCollection->save(Config::API_FEATURE_FLAGS);
        } catch (Throwable $e) {
            // A timeout and an API error are the same exception here, so a refusal cannot be told apart.
            $this->reportUnconfirmed($sent, $e->getMessage());

            return;
        }

        // Before the next request is made, so the grid shows which orders MyParcel has.
        $unconfirmed = $this->markOrdersExported($sent, $savedOrders);

        foreach ($sent as $magentoOrder) {
            if (! in_array($magentoOrder, $unconfirmed, true)) {
                $this->errorRecorder->write($magentoOrder, null);
            }
        }

        if ($unconfirmed) {
            $this->reportUnconfirmed($unconfirmed, '');
        }

        try {
            $this->saveOrderNotes($sent, $savedOrders);
        } catch (Throwable $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }
    }

    /**
     * Send each order's status-history comments as order notes. The SDK swallows a failed note, so
     * the notes it hands back are counted against the notes sent.
     *
     * @param Order[] $magentoOrders the orders this chunk carried
     */
    private function saveOrderNotes(array $magentoOrders, OrderCollection $savedOrders): void
    {
        $confirmed = [];

        $savedOrders->each(function (FulfilmentOrder $order) use (&$confirmed) {
            $confirmed[(string) $order->getExternalIdentifier()] = true;
        });

        $commentsByIncrementId = $this->getOrderComments(array_filter(
            $magentoOrders,
            static fn($magentoOrder): bool => isset($confirmed[(string) $magentoOrder->getIncrementId()])
        ));

        $savedOrders->each(function (FulfilmentOrder $order) use ($commentsByIncrementId) {
            $incrementId = (string) $order->getExternalIdentifier();
            $notes       = (new OrderNotesCollection())->setUserAgents($this->userAgent->map());

            foreach ($commentsByIncrementId[$incrementId] ?? [] as $comment) {
                $note = new OrderNote([
                    'orderUuid' => $order->getUuid(),
                    'note'      => $comment,
                    'author'    => 'webshop',
                ]);

                try {
                    $note->validate();
                    $notes->push($note);
                } catch (Throwable $e) {
                    $this->messageManager->addWarningMessage(
                        sprintf(
                            'Note `%s` not exported. %s',
                            Str::limit($note->getNote(), 30),
                            $e->getMessage()
                        )
                    );
                }
            }

            if ($notes->isEmpty()) {
                return;
            }

            $saved = $notes->save($order->getApiKey())->count();

            if ($saved < $notes->count()) {
                $this->messageManager->addWarningMessage((string) __(
                    '%1: %2 of %3 order notes were not exported to MyParcel.',
                    $incrementId,
                    $notes->count() - $saved,
                    $notes->count()
                ));
            }
        });
    }

    /**
     * Every order's status-history comments, newest first, in one query for the whole chunk.
     *
     * @param Order[] $magentoOrders
     *
     * @return array<string,string[]> increment id => comments
     */
    public function getOrderComments(array $magentoOrders): array
    {
        $incrementIdByEntityId = [];

        foreach ($magentoOrders as $magentoOrder) {
            $incrementIdByEntityId[(int) $magentoOrder->getEntityId()] = (string) $magentoOrder->getIncrementId();
        }

        if (! $incrementIdByEntityId) {
            return [];
        }

        $history = $this->historyCollectionFactory->create();
        $history->addFieldToFilter('parent_id', ['in' => array_keys($incrementIdByEntityId)]);
        $history->setOrder('created_at', 'DESC');
        $history->setOrder('entity_id', 'DESC');

        $comments = [];

        foreach ($history as $status) {
            $comment = $status->getComment();

            if (! $comment) {
                continue;
            }

            $comments[$incrementIdByEntityId[(int) $status->getParentId()]][] = (string) $comment;
        }

        return $comments;
    }

    /**
     * Marks the orders the answer confirms as exported, with their MyParcel uuid.
     *
     * @param Order[] $magentoOrders the orders this account's call actually carried
     *
     * @return Order[] the orders the answer left out, which stay unmarked
     */
    public function markOrdersExported(array $magentoOrders, OrderCollection $savedOrders): array
    {
        $byExternalIdentifier = [];
        $unconfirmed          = [];
        $unrecorded           = [];

        foreach ($savedOrders as $savedOrder) {
            $byExternalIdentifier[(string) $savedOrder->getExternalIdentifier()] = $savedOrder;
        }

        foreach ($magentoOrders as $magentoOrder) {
            $fulfilmentOrder = $byExternalIdentifier[(string) $magentoOrder->getIncrementId()] ?? null;

            if (! $fulfilmentOrder) {
                $unconfirmed[] = $magentoOrder;
                continue;
            }

            $magentoOrder->setData('track_status', UpdateStatus::ORDER_STATUS_EXPORTED);
            $magentoOrder->setData('myparcel_uuid', $fulfilmentOrder->getUuid());
            $magentoOrder->setIsInProcess(true);

            try {
                $this->orderResource->save($magentoOrder);
            } catch (Throwable $e) {
                Logger::warning(
                    sprintf('MyParcel export: order %s created but not marked exported', $magentoOrder->getIncrementId()),
                    LogContext::of($e)
                );
                $unrecorded[] = $magentoOrder;
            }
        }

        if ($unrecorded) {
            $this->messageManager->addErrorMessage(__(
                'MyParcel created these orders, but they could not be marked as exported: %1. Do not export them again. Please check the log.',
                implode(', ', array_map(static fn (Order $order): string => (string) $order->getIncrementId(), $unrecorded))
            ));
        }

        return $unconfirmed;
    }

    /**
     * Tells the admin to check orders in the backoffice: the API deduplicates nothing, so exporting
     * an order it did create makes a second billable order.
     *
     * @param Order[] $magentoOrders
     */
    private function reportUnconfirmed(array $magentoOrders, string $reason): void
    {
        $message = __(
            'MyParcel did not confirm these orders, so it is unknown whether it created them: %1. Check them in the MyParcel backoffice before you export them again.',
            implode(', ', array_map(static fn (Order $order): string => (string) $order->getIncrementId(), $magentoOrders))
        );

        // The reason is the API's or the SDK's own text, so it stays untranslated.
        $text = trim($message . ' ' . $reason);
        $this->messageManager->addErrorMessage($text);

        foreach ($magentoOrders as $magentoOrder) {
            $this->errorRecorder->write($magentoOrder, $text);
        }
    }
}
