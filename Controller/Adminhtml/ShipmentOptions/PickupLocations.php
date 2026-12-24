<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Controller\Adminhtml\ShipmentOptions;

use Magento\Backend\App\Action\Context;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Shipment\CollectionFactory as ShipmentCollectionFactory;
use MyParcelNL\Magento\Service\ShipmentOptions\ModalPickupLocations;
use MyParcelNL\Magento\Service\ShipmentOptions\OrderOptionsWriter;
use MyParcelNL\Magento\Service\ShipmentOptions\ShipmentOptionsFormFactory;

/** The pickup locations near one order's shipping address, for the carrier the modal shows. */
class PickupLocations extends AbstractShipmentOptions
{
    private ModalPickupLocations $pickupLocations;

    public function __construct(
        Context                    $context,
        OrderOptionsWriter         $writer,
        ShipmentOptionsFormFactory $formFactory,
        OrderCollectionFactory     $orderCollectionFactory,
        ShipmentCollectionFactory  $shipmentCollectionFactory,
        ModalPickupLocations       $pickupLocations
    ) {
        parent::__construct($context, $writer, $formFactory, $orderCollectionFactory, $shipmentCollectionFactory);

        $this->pickupLocations = $pickupLocations;
    }

    protected function answer(array $orders): array
    {
        return $this->pickupLocations->answer(
            $orders,
            (string) $this->getRequest()->getParam('carrier'),
            array_values((array) ($this->getRequest()->getParam('options') ?? []))
        );
    }
}
