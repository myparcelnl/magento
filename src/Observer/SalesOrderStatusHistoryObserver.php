<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Observer;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Status\History;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\UserAgent;
use MyParcelNL\Sdk\Collection\Fulfilment\OrderNotesCollection;
use MyParcelNL\Sdk\Model\Fulfilment\OrderNote;

class SalesOrderStatusHistoryObserver implements ObserverInterface
{
    private Config        $config;
    private ObjectManager $objectManager;
    private UserAgent     $userAgent;

    public function __construct()
    {
        $this->objectManager = ObjectManager::getInstance();
        $this->config        = $this->objectManager->get(Config::class);
        $this->userAgent     = $this->objectManager->get(UserAgent::class);
    }

    /**
     * @param \Magento\Framework\Event\Observer $observer
     *
     * @return $this
     */
    public function execute(Observer $observer): self
    {
        /** @var \Magento\Sales\Model\Order\Status\History $history */
        $history = $observer->getData()['status_history'] ?? null;

        if (! is_a($history, History::class)
            || ! $history->getComment()
            || ! $history->getOrder()
        ) {
            return $this;
        }

        /** @var Order $magentoOrder */
        $magentoOrder = $this->objectManager->create(Order::class)
                                            ->loadByIncrementId($history->getOrder()->getIncrementId())
        ;

        $uuid = $magentoOrder->getData(Config::FIELD_MYPARCEL_UUID);

        if (! $uuid) {
            return $this;
        }

        $apiKey = $this->config->getGeneralConfig('api/key', (int) $magentoOrder->getStoreId());

        (new OrderNotesCollection())->setUserAgents($this->userAgent->map())
                                    ->push(
                                        new OrderNote(
                                            [
                                                'orderUuid' => $uuid,
                                                'note'      => $history->getComment(),
                                                'author'    => 'webshop',
                                            ]
                                        )
                                    )
                                    ->save($apiKey)
        ;

        return $this;
    }
}
