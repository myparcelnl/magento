<?php

namespace MyParcelNL\Magento\Model\Checkout;

use Magento\Checkout\Api\Data\ShippingInformationInterface;
use Magento\Checkout\Model\ShippingInformationManagement;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\QuoteRepository;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Service\LogContext;

class ShippingInformationManagementPlugin
{

    protected $quoteRepository;

    public function __construct(
        QuoteRepository $quoteRepository
    ) {
        $this->quoteRepository = $quoteRepository;
    }

    /**
     * @param \Magento\Checkout\Model\ShippingInformationManagement   $subject
     * @param                                                         $cartId
     * @param \Magento\Checkout\Api\Data\ShippingInformationInterface $addressInformation
     *
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     * @throws \Magento\Framework\Exception\LocalizedException when the delivery options cannot be read
     */
    public function beforeSaveAddressInformation(
        ShippingInformationManagement $subject,
        $cartId,
        ShippingInformationInterface $addressInformation
    ) {
        $extAttributes = $addressInformation->getExtensionAttributes();
        // @todo check delivery options from field (step 1)
        if (! empty($extAttributes) &&
            ! empty($extAttributes->getMyparcelDeliveryOptions()) &&
            $extAttributes->getMyparcelDeliveryOptions() != '{}'
        ) {

            $sent            = (string) $extAttributes->getMyparcelDeliveryOptions();
            $deliveryOptions = DeliveryOptions::normaliseWidgetOutputJson($sent);

            if (null === $deliveryOptions) {
                Logger::warning(
                    'Checkout sent delivery options that cannot be read',
                    ['cart' => $cartId, 'delivery_options' => LogContext::shapeOf($sent)]
                );

                throw new LocalizedException(__('The delivery options cannot be read. Choose them again.'));
            }

            $quote = $this->quoteRepository->getActive($cartId);
            $quote->setMyparcelDeliveryOptions($deliveryOptions);
        }
    }
}
