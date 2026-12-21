<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Sales;

use BadMethodCallException;
use DateTime;
use DateTimeZone;
use Exception;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Item\Collection as OrderItemCollection;
use Magento\Sales\Model\ResourceModel\Order\Shipment as ShipmentResource;
use Magento\Store\Model\ScopeInterface;
use MyParcelNL\Magento\Model\Settings\AccountSettings;
use MyParcelNL\Magento\Adapter\OrderLineOptionsFromOrderAdapter;
use MyParcelNL\Magento\Cron\UpdateStatus;
use MyParcelNL\Magento\Helper\CustomsDeclarationFromOrder;
use MyParcelNL\Magento\Helper\ShipmentOptions;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Sdk\Collection\Fulfilment\OrderCollection;
use MyParcelNL\Sdk\Collection\Fulfilment\OrderNotesCollection;
use MyParcelNL\Sdk\Exception\AccountNotActiveException;
use MyParcelNL\Sdk\Exception\ApiException;
use MyParcelNL\Sdk\Exception\MissingFieldException;
use MyParcelNL\Sdk\Factory\ConsignmentFactory;
use MyParcelNL\Sdk\Factory\DeliveryOptionsAdapterFactory;
use MyParcelNL\Sdk\Helper\SplitStreet;
use MyParcelNL\Sdk\Model\Carrier\CarrierFactory;
use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;
use MyParcelNL\Sdk\Model\Consignment\AbstractConsignment;
use MyParcelNL\Sdk\Model\Fulfilment\Order as FulfilmentOrder;
use MyParcelNL\Sdk\Model\Fulfilment\OrderNote;
use MyParcelNL\Sdk\Model\PickupLocation;
use MyParcelNL\Sdk\Model\Recipient;
use MyParcelNL\Sdk\Support\Collection;
use MyParcelNL\Sdk\Support\Str;
use Throwable;
use Psr\Log\LoggerInterface;
use Magento\Shipping\Model\ShipmentNotifier;

/**
 * Class MagentoOrderCollection
 *
 * @package MyParcelNL\Magento\Model\Sales
 */
class MagentoOrderCollection extends MagentoCollection
{
    /**
     * @var null|OrderResource\Collection|Order[]
     */
    private $orders = null;
    /** @var Shipment[] */
    private array $pendingShipments = [];
    private array $unfinalizedConsignments = [];
    private bool $deferShipments = false;
    private bool $notifyClientsByEmail = true;
    private Order $order;
    private Recipient $billingRecipient;
    private Recipient $shippingRecipient;
    private Ordercollection $fulfilmentCollection;

    /**
     * Get all Magento orders
     *
     * @return OrderResource\Collection|Order[]
     */
    public function getOrders()
    {
        return $this->orders;
    }

    /**
     * Set Magento collection
     *
     * @param OrderResource\Collection|Order[] $orderCollection
     *
     * @return $this
     */
    public function setOrderCollection($orderCollection): self
    {
        $this->orders = $orderCollection;

        return $this;
    }

    /**
     * Set Magento collection
     *
     * @return $this
     */
    public function reload(): self
    {
        $ids = $this->orders->getAllIds();

        $orders = [];
        foreach ($ids as $orderId) {
            $objectManager = ObjectManager::getInstance();
            $orders[]      = $objectManager->create(Order::class)->load($orderId);
        }

        $this->setOrderCollection($orders);

        return $this;
    }

    /**
     * Set existing or create new Magento Track and set API consignment to collection
     *
     * @throws Exception
     * @throws LocalizedException
     */
    public function setNewMagentoShipment(bool $notifyClientsByEmail = true, bool $defer = false): MagentoOrderCollection
    {
        $this->deferShipments = $defer;
        $this->notifyClientsByEmail = $notifyClientsByEmail;

        /** @var Order $order */
        foreach ($this->getOrders() as $order) {
            if ($defer && $order->canShip()) {
                $this->pendingShipments[] = $this->prepareMagentoShipment($order);
                continue;
            }
            if ($order->canShip() && $this->createMagentoShipment($order, $notifyClientsByEmail)) {
                $order->setIsInProcess(true);
            }
        }

        if (! $defer) {
            $this->save();
        }

        return $this;
    }

    public function createMyParcelConcepts(): MagentoCollection
    {
        parent::createMyParcelConcepts();

        foreach ($this->pendingShipments as $shipment) {
            $reference = $this->getShipmentReference($shipment);
            $consignments = $this->myParcelCollection->getConsignmentsByReferenceId($reference);
            $mainOnly = $consignments->count() === 1 && $consignments->first()->isPartOfMultiCollo();
            if ($consignments->count() !== (int) $this->getOption('label_amount') && ! $mainOnly) {
                $this->excludeUnfinalizedConsignments($reference, $shipment->getOrderId());
                continue;
            }
            foreach ($consignments as $consignment) {
                if (! $consignment->getConsignmentId()) {
                    $this->excludeUnfinalizedConsignments($reference, $shipment->getOrderId());
                    continue 2;
                }
            }

            $tracks = $shipment->getAllTracks();
            $linkedTracks = [];
            foreach ($consignments as $consignment) {
                $track = array_pop($tracks);
                if ($track) {
                    $linkedTracks[] = $track;
                    $track->setData('myparcel_consignment_id', $consignment->getConsignmentId());
                    $track->setData('myparcel_status', $consignment->getStatus());
                    if ($consignment->getBarcode()) {
                        $track->setTrackNumber($consignment->getBarcode());
                    }
                }
            }

            if ($mainOnly) {
                $shipment->setTracks($linkedTracks);
                $shipment->getTracksCollection()->removeAllItems();
                foreach ($linkedTracks as $track) {
                    $shipment->getTracksCollection()->addItem($track);
                }
            }

            if ($this->saveMagentoShipment($shipment, $this->notifyClientsByEmail)) {
                foreach ($consignments as $consignment) {
                    $consignment->setReferenceIdentifier((string) $shipment->getEntityId());
                }
            } else {
                $this->excludeUnfinalizedConsignments($reference, $shipment->getOrderId());
            }
        }
        $this->pendingShipments = [];

        return $this;
    }

    public function getUnfinalizedConsignments(): array
    {
        return $this->unfinalizedConsignments;
    }

    private function excludeUnfinalizedConsignments(string $reference, $orderId): void
    {
        $ids = [];
        foreach ($this->myParcelCollection->getConsignmentsByReferenceId($reference) as $consignment) {
            if ($consignment->getConsignmentId()) {
                $ids[] = $consignment->getConsignmentId();
            }
        }
        $userAgents = $this->myParcelCollection->getUserAgent();
        $this->myParcelCollection = $this->myParcelCollection->reject(static function ($consignment) use ($reference) {
            return (string) $consignment->getReferenceIdentifier() === $reference;
        });
        $this->myParcelCollection->setUserAgents($userAgents);
        if ($ids) {
            $context = ['order_id' => $orderId, 'consignment_ids' => $ids];
            $this->unfinalizedConsignments[$reference] = $context;
            $this->objectManager->get(LoggerInterface::class)->error(
                'MyParcel concepts could not be linked to a Magento shipment.',
                $context
            );
            $this->messageManager->addErrorMessage(__(
                'MyParcel concepts %1 for order %2 were created but could not be linked to a shipment. Review these concepts before exporting again.',
                implode(', ', $ids),
                $orderId
            ));
        }
    }

    /**
     * Create new Magento Track and save order
     *
     * @return $this
     * @throws Exception
     */
    public function setMagentoTrack(): MagentoOrderCollection
    {
        /**
         * @var Shipment $shipment
         */
        foreach ($this->getShipmentsCollection() as $shipment) {
            $i = 1;

            if (
                $this->shipmentHasTrack($shipment) === false ||
                $this->getOption('create_track_if_one_already_exist')
            ) {
                while ($i <= $this->getOption('label_amount')) {
                    $this->setNewMagentoTrack($shipment);
                    $i++;
                }
            }
        }

        if (! $this->deferShipments) {
            $this->save();
        }

        return $this;
    }

    /**
     * @return $this
     * @throws Exception
     *
     */
    public function setFulfilment(): self
    {
        $orderCollection = new OrderCollection();
        $orderLines      = new Collection();

        foreach ($this->getOrders() as $magentoOrder) {
            $defaultOptions          = new DefaultOptions($magentoOrder);
            $myparcelDeliveryOptions = $magentoOrder[Config::FIELD_DELIVERY_OPTIONS] ?? '';
            $deliveryOptions         = json_decode($myparcelDeliveryOptions, true);
            $selectedCarrier         = $deliveryOptions['carrier'] ?? $this->options['carrier'] ?? CarrierPostNL::NAME;
            $shipmentOptionsHelper   = new ShipmentOptions(
                $defaultOptions,
                $magentoOrder,
                $this->objectManager,
                $selectedCarrier,
                $this->options
            );

            if ($deliveryOptions && $deliveryOptions['isPickup']) {
                $deliveryOptions['packageType'] = AbstractConsignment::PACKAGE_TYPE_PACKAGE_NAME;
            }

            $deliveryOptions['shipmentOptions'] = $shipmentOptionsHelper->getShipmentOptions();
            $deliveryOptions['carrier']         = $selectedCarrier;

            try {
                // create new instance from known json
                $deliveryOptionsAdapter = DeliveryOptionsAdapterFactory::create((array) $deliveryOptions);
            } catch (BadMethodCallException $e) {
                // create new instance from unknown json data
                $deliveryOptions['packageType']  = $deliveryOptions['packageType'] ?? AbstractConsignment::PACKAGE_TYPE_PACKAGE_NAME;
                $deliveryOptions['deliveryType'] = $deliveryOptions['deliveryType'] ?? AbstractConsignment::DELIVERY_TYPE_STANDARD_NAME;
                $deliveryOptionsAdapter          = DeliveryOptionsAdapterFactory::create($deliveryOptions);
            }

            $this->order = $magentoOrder;

            $this->setBillingRecipient();
            $this->setShippingRecipient();

            $apiKey = $this->config->getGeneralConfig('api/key', (int) $magentoOrder->getStoreId());

            $order = (new FulfilmentOrder())
                ->setApiKey($apiKey)
                ->setStatus($this->order->getStatus())
                ->setDeliveryOptions($deliveryOptionsAdapter)
                ->setInvoiceAddress($this->getBillingRecipient())
                ->setRecipient($this->getShippingRecipient())
                ->setOrderDate($this->getLocalCreatedAtDate())
                ->setExternalIdentifier($this->order->getIncrementId())
            ;

            if ($deliveryOptionsAdapter->isPickup()
                && ($pickupData = $deliveryOptionsAdapter->getPickupLocation())
            ) {
                $pickupLocation = new PickupLocation(
                    [
                        'cc'                => $pickupData->getCountry(),
                        'city'              => $pickupData->getCity(),
                        'postal_code'       => $pickupData->getPostalCode(),
                        'street'            => $pickupData->getStreet(),
                        'number'            => $pickupData->getNumber(),
                        'location_name'     => $pickupData->getLocationName(),
                        'location_code'     => $pickupData->getLocationCode(),
                        'retail_network_id' => $pickupData->getRetailNetworkId(),
                    ]
                );
                $order->setPickupLocation($pickupLocation);
            }

            foreach ($this->order->getItems() as $magentoOrderItem) {
                $orderLine = new OrderLineOptionsFromOrderAdapter($magentoOrderItem);

                $orderLines->push($orderLine);
            }

            $order->setOrderLines($orderLines);

            if (! in_array($this->shippingRecipient->getCc(), AbstractConsignment::EURO_COUNTRIES, true)) {
                $customsDeclarationAdapter = new CustomsDeclarationFromOrder($this->order);
                $customsDeclaration        = $customsDeclarationAdapter->createCustomsDeclaration();
                $order->setCustomsDeclaration($customsDeclaration);
            }

            $order->setWeight($this->getTotalWeight());
            $orderCollection->push($order);
        }

        try {
            $this->fulfilmentCollection = $orderCollection->save();
            $this->setMagentoOrdersAsExported();
        } catch (Throwable $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }

        try {
            $this->saveOrderNotes();
        } catch (Throwable $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }

        return $this;
    }

    private function saveOrderNotes(): void
    {
        $this->fulfilmentCollection->each(function (FulfilmentOrder $order) {

            $notes = new OrderNotesCollection();

            $this->getAllNotesForOrder($order)->each(function (OrderNote $note) use ($notes) {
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
            });

            $notes->save($order->getApiKey());
        });
    }

    private function getAllNotesForOrder(FulfilmentOrder $fulfilmentOrder): OrderNotesCollection
    {
        $notes        = new OrderNotesCollection();
        $orderUuid    = $fulfilmentOrder->getUuid();
        $magentoOrder = $this->objectManager->create(Order::class)
                                            ->loadByIncrementId($fulfilmentOrder->getExternalIdentifier())
        ;

        foreach ($magentoOrder->getStatusHistoryCollection() as $status) {
            if (! $status->getComment()) {
                continue;
            }

            $notes->push(
                new OrderNote(
                    [
                        'orderUuid' => $orderUuid,
                        'note'      => $status->getComment(),
                        'author'    => 'webshop',
                    ]
                )
            );
        }

        return $notes;
    }

    private function setMagentoOrdersAsExported(): void
    {
        foreach ($this->getOrders() as $magentoOrder) {
            $magentoOrder->setData('track_status', UpdateStatus::ORDER_STATUS_EXPORTED);

            $fulfilmentOrder = $this->fulfilmentCollection->first(function (FulfilmentOrder $order) use ($magentoOrder) {
                return $order->getExternalIdentifier() === $magentoOrder->getIncrementId();
            });

            if ($fulfilmentOrder) {
                $magentoOrder->setData('myparcel_uuid', $fulfilmentOrder->getUuid());
            }

            $magentoOrder->setIsInProcess(true);
            $this->objectManager->get(OrderResource::class)->save($magentoOrder);
        }
    }

    /**
     * @return int weight in grams
     */
    private function getTotalWeight(): int
    {
        $totalWeight = 0;

        foreach ($this->order->getItems() as $item) {
            $product = $item->getProduct();

            if (! $product) {
                continue;
            }

            $totalWeight += $product->getWeight() * $item->getQtyOrdered();
        }

        return $this->weight->convertToGrams($totalWeight);
    }

    /**
     * @param string $format
     *
     * @return string
     */
    public function getLocalCreatedAtDate(string $format = 'Y-m-d H:i:s'): string
    {
        $scopeConfig = $this->objectManager->create(ScopeConfigInterface::class);
        $datetime    = DateTime::createFromFormat('Y-m-d H:i:s', $this->order->getCreatedAt());
        $timezone    = $scopeConfig->getValue(
            'general/locale/timezone',
            ScopeInterface::SCOPE_STORES,
            $this->order->getStoreId()
        );

        if ($timezone) {
            $storeTime = new DateTimeZone($timezone);
            $datetime->setTimezone($storeTime);
        }

        return $datetime->format($format);
    }

    /**
     * @return self
     */
    public function setBillingRecipient(): self
    {
        $billingAddress = $this->order->getBillingAddress();

        if (! $billingAddress) {
            return $this;
        }

        $this->billingRecipient = (new Recipient())
            ->setCc($billingAddress->getCountryId())
            ->setCity($billingAddress->getCity())
            ->setCompany($billingAddress->getCompany())
            ->setEmail($billingAddress->getEmail())
            ->setPerson($this->getFullCustomerName())
            ->setPhone($billingAddress->getTelephone())
            ->setPostalCode($billingAddress->getPostcode())
            ->setStreet(implode(' ', $billingAddress->getStreet() ?? []))
        ;

        return $this;
    }

    /**
     * @return Recipient|null
     */
    public function getBillingRecipient(): ?Recipient
    {
        return $this->billingRecipient;
    }

    /**
     * @return self
     * @throws Exception
     */
    public function setShippingRecipient(): self
    {
        $shippingAddress = $this->order->getShippingAddress();

        if (! $shippingAddress) {
            return $this;
        }

        $carrier = ConsignmentFactory::createByCarrierName(CarrierPostNL::NAME);
        $street  = implode(
            ' ',
            $shippingAddress->getStreet() ?? []
        );

        $country     = $shippingAddress->getCountryId();
        $streetParts = SplitStreet::splitStreet($street, $carrier->getLocalCountryCode(), $country);

        $this->shippingRecipient = (new Recipient())
            ->setCc($country)
            ->setCity($shippingAddress->getCity())
            ->setCompany($shippingAddress->getCompany())
            ->setEmail($shippingAddress->getEmail())
            ->setPerson($this->getFullCustomerName())
            ->setPostalCode($shippingAddress->getPostcode())
            ->setStreet($streetParts->getStreet())
            ->setNumber((string) $streetParts->getNumber())
            ->setNumberSuffix((string) $streetParts->getNumberSuffix())
            ->setBoxNumber((string) $streetParts->getBoxNumber())
            ->setPhone($shippingAddress->getTelephone())
        ;

        return $this;
    }

    /**
     * @return Recipient|null
     */
    public function getShippingRecipient(): ?Recipient
    {
        return $this->shippingRecipient;
    }

    /**
     * @return string
     */
    public function getFullCustomerName(): string
    {
        $billingAddress = $this->order->getBillingAddress();

        if (! $billingAddress) {
            return '';
        }

        $firstName  = $billingAddress->getFirstname();
        $middleName = $billingAddress->getMiddlename();
        $lastName   = $billingAddress->getLastname();

        return "$firstName $middleName $lastName";
    }

    /**
     * Set PDF content and convert status 'Concept' to 'Registered'
     *
     * @return $this
     * @throws Exception
     */
    public function setPdfOfLabels(): self
    {
        $this->myParcelCollection->setPdfOfLabels($this->options['positions']);

        return $this;
    }

    /**
     * Download PDF directly
     *
     * @return $this
     * @throws Exception
     */
    public function downloadPdfOfLabels(): self
    {
        $inlineDownload = 'open_new_tab' === $this->options['request_type'];
        $this->myParcelCollection->downloadPdfOfLabels($inlineDownload);

        return $this;
    }

    /**
     * Update MyParcel collection
     *
     * @return $this
     * @throws Exception
     */
    public function setLatestData(): self
    {
        if ($this->myParcelCollection->isEmpty()) {
            return $this;
        }

        $this->myParcelCollection->setLatestData();

        return $this;
    }

    /**
     * @return $this
     * @throws ApiException
     * @throws MissingFieldException|AccountNotActiveException
     */
    public function sendReturnLabelMails()
    {
        $this->myParcelCollection->generateReturnConsignments(true);

        return $this;
    }

    /**
     * Send multiple shipment emails with Track and trace variable
     *
     * @return $this
     */
    public function sendTrackEmails()
    {
        if ($this->deferShipments) {
            if (! $this->trackSender->isEnabled()) {
                return $this;
            }
            foreach ($this->getShipmentsCollection() as $shipment) {
                if ($shipment->getEmailSent() != null) {
                    continue;
                }
                foreach ($shipment->getAllTracks() as $track) {
                    $consignmentId = $track->getData('myparcel_consignment_id');
                    if ($consignmentId && $this->myParcelCollection->getConsignmentByApiId($consignmentId)) {
                        $this->trackSender->send($shipment);
                        break;
                    }
                }
            }
            return $this;
        }

        foreach ($this->getOrders() as $order) {
            $this->sendTrackEmailFromOrder($order);
        }

        return $this;
    }

    /**
     * Check if there is 1 shipment in all orders
     *
     * @return bool
     */
    public function hasShipment(): bool
    {
        if ($this->pendingShipments) {
            return true;
        }
        foreach ($this->getOrders() as $order) {
            if ($order->hasShipments()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return ShipmentResource\Collection
     */
    protected function getShipmentsCollection(): ShipmentResource\Collection
    {
        $orderIds = [];
        foreach ($this->getOrders() as $order) {
            $orderIds[] = $order->getEntityId();
        }

        $shipmentsCollection = $this->objectManager->create(MagentoShipmentCollection::PATH_MODEL_SHIPMENT_COLLECTION);
        $shipmentsCollection->addAttributeToFilter('order_id', ['in' => $orderIds]);

        $shipmentsCollection->load();
        foreach ($this->pendingShipments as $shipment) {
            $shipmentsCollection->addItem($shipment);
        }

        return $shipmentsCollection;
    }

    /**
     * return void
     */
    private function save(): void
    {
        $resourceManager = $this->objectManager->get(OrderResource::class);

        foreach ($this->getOrders() as $order) {
            $resourceManager->save($order);
        }
    }

    /**
     * Send shipment email with Track and trace variable
     *
     * @param Order $order
     *
     * @return $this
     */
    private function sendTrackEmailFromOrder(Order $order): self
    {
        /**
         * @var Shipment $shipment
         */
        if (! $this->trackSender->isEnabled()) {
            return $this;
        }

        foreach ($order->getShipmentsCollection() as $shipment) {
            if ($shipment->getEmailSent() == null) {
                $this->trackSender->send($shipment);
            }
        }

        return $this;
    }

    /**
     * @throws AlreadyExistsException|LocalizedException
     */
    public function createMagentoShipment(Order $order, bool $notifyClientByEmail = true): bool
    {
        return $this->saveMagentoShipment($this->prepareMagentoShipment($order), $notifyClientByEmail);
    }

    protected function prepareMagentoShipment(Order $order): Shipment
    {
        $convertOrder = $this->objectManager->create('Magento\Sales\Model\Convert\Order');
        /** @var Shipment $shipment */
        $shipment = $convertOrder->toShipment($order);

        $shipmentAttributes = $shipment->getExtensionAttributes();

        if ($shipmentAttributes && method_exists($shipmentAttributes, 'setSourceCode')) {
            $shipmentAttributes->setSourceCode($this->sourceItem->getSource($order, $order->getAllItems()));
            $shipment->setExtensionAttributes($shipmentAttributes);
        }

        $totalQty = 0;
        foreach ($order->getAllItems() as $orderItem) {
            if (! $orderItem->getQtyToShip() || $orderItem->getIsVirtual()) {
                continue;
            }

            $qtyShipped   = $orderItem->getQtyToShip();
            $shipmentItem = $convertOrder->itemToShipmentItem($orderItem)->setQty($qtyShipped);
            $shipment->addItem($shipmentItem);
            if (! $orderItem->isDummy(true)) {
                $totalQty += $qtyShipped;
            }
        }
        $shipment->setTotalQty($totalQty);

        return $shipment;
    }

    protected function saveMagentoShipment(Shipment $shipment, bool $notifyClientByEmail): bool
    {
        $resource = $this->objectManager->get(ShipmentResource::class);
        $connection = $resource->getConnection();
        $order = $shipment->getOrder();
        $orderData = null;
        $itemData = [];
        $shipmentData = (array) $shipment->getData();
        $entryLevel = $connection->getTransactionLevel();
        $connection->beginTransaction();
        try {
            $orderResource = $this->objectManager->get(OrderResource::class);
            if ($orderResource->getConnection() !== $connection) {
                throw new LocalizedException(__('The order and shipment must use the same database connection.'));
            }
            if ($this->deferShipments) {
                $this->refreshShipmentOrder($shipment);
                $order = $shipment->getOrder();
            }
            $orderData = (array) $order->getData();
            foreach ($order->getAllItems() as $item) {
                $itemData[] = [$item, (array) $item->getData()];
            }
            $shipment->register();
            $order->setIsInProcess(true);
            $resource->save($shipment);
            $orderResource->save($order);
            if ($notifyClientByEmail) {
                $resource->addCommitCallback(function () use ($shipment) {
                    $this->objectManager->create(ShipmentNotifier::class)->notify($shipment);
                });
            }
            $connection->commit();
        } catch (Throwable $e) {
            $cleanupFailed = false;
            try {
                for ($level = $connection->getTransactionLevel(); $level > $entryLevel; --$level) {
                    $connection->rollBack();
                    if ($connection->getTransactionLevel() !== $level - 1) {
                        $cleanupFailed = true;
                        break;
                    }
                }
            } catch (Throwable $rollbackError) {
                $cleanupFailed = true;
                $this->objectManager->get(LoggerInterface::class)->critical($rollbackError);
            }
            if ($orderData !== null) {
                $order->setData($orderData);
                foreach ($itemData as [$item, $data]) {
                    $item->setData($data);
                }
            }
            $shipment->setData($shipmentData);
            if (preg_match('/' . self::DEFAULT_ERROR_ORDER_HAS_NO_SOURCE . '/', $e->getMessage())) {
                $this->messageManager->addErrorMessage(__(self::ERROR_ORDER_HAS_NO_SOURCE));
            } else {
                $this->messageManager->addErrorMessage(__($e->getMessage()));
            }
            $this->objectManager->get(LoggerInterface::class)->critical($e);
            if ($cleanupFailed || $connection->getTransactionLevel() !== $entryLevel
                || $entryLevel > 0 || ! ($e instanceof Exception)) {
                throw $e;
            }

            return false;
        }

        return true;
    }

    protected function refreshShipmentOrder(Shipment $shipment): void
    {
        $resource = $this->objectManager->get(OrderResource::class);
        $connection = $resource->getConnection();
        $row = $connection->fetchRow($connection->select()
            ->from($resource->getMainTable())
            ->where('entity_id = ?', $shipment->getOrderId())
            ->forUpdate(true));
        if (! $row) {
            throw new LocalizedException(__('The order no longer exists.'));
        }

        $order = $this->objectManager->create(Order::class);
        $resource->load($order, $shipment->getOrderId());
        $order->addData($row);
        $items = $this->objectManager->create(OrderItemCollection::class);
        $items->setOrderFilter($order);
        $items->setOrder('item_id', 'ASC');
        $items->getSelect()->forUpdate(true);
        $items->load();
        foreach ($items as $item) {
            $item->setOrder($order);
        }
        $order->setItems($items->getItems());

        $prepared = [];
        foreach ($shipment->getAllItems() as $item) {
            $prepared[$item->getOrderItem()->getId()] = (float) $item->getQty();
        }
        $remaining = [];
        foreach ($items as $item) {
            if (! $item->getIsVirtual() && $item->getQtyToShip() > 0) {
                $remaining[$item->getId()] = (float) $item->getQtyToShip();
            }
        }
        ksort($prepared);
        ksort($remaining);
        if (! $order->canShip() || $prepared !== $remaining) {
            throw new LocalizedException(__('The order changed during MyParcel export. No new shipment was saved.'));
        }
        $shipment->setOrder($order);
        foreach ($shipment->getAllItems() as $item) {
            $item->setOrderItem($items->getItemById($item->getOrderItem()->getId()));
        }
    }
}
