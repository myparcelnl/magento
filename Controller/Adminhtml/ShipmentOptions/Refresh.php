<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Controller\Adminhtml\ShipmentOptions;

use Magento\Backend\App\Action\Context;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Shipment\CollectionFactory as ShipmentCollectionFactory;
use MyParcelNL\Magento\Service\ShipmentOptions\ModalRefresh;
use MyParcelNL\Magento\Service\ShipmentOptions\OrderOptionsWriter;
use MyParcelNL\Magento\Service\ShipmentOptions\ShipmentOptionsFormFactory;

/** What the options modal shows for one order's current selection; see ModalRefresh. */
class Refresh extends AbstractShipmentOptions
{
    private ModalRefresh $refresh;

    public function __construct(
        Context                    $context,
        OrderOptionsWriter         $writer,
        ShipmentOptionsFormFactory $formFactory,
        OrderCollectionFactory     $orderCollectionFactory,
        ShipmentCollectionFactory  $shipmentCollectionFactory,
        ModalRefresh               $refresh
    ) {
        parent::__construct($context, $writer, $formFactory, $orderCollectionFactory, $shipmentCollectionFactory);

        $this->refresh = $refresh;
    }

    protected function answer(array $orders): array
    {
        return $this->refresh->answer($orders, $this->getRequest()->getParams());
    }
}
