<?php

declare(strict_types=1);

/**
 * Copy the delivery options, drop-off day and carrier from the quote to the order.
 *
 * LICENSE: This source file is subject to the Creative Commons License.
 * It is available through the world-wide-web at this URL:
 * http://creativecommons.org/licenses/by-nc-nd/3.0/nl/deed.en_US
 *
 * If you want to add improvements, please create a fork in our GitHub:
 * https://github.com/myparcelnl
 *
 * @author      Reindert Vetter <info@myparcel.nl>
 * @copyright   2010-2019 MyParcel
 * @license     http://creativecommons.org/licenses/by-nc-nd/3.0/nl/deed.en_US  CC BY-NC-ND 3.0 NL
 * @link        https://github.com/myparcelnl/magento
 * @since       File available since Release 0.1.0
 */

namespace MyParcelNL\Magento\Model\Quote;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Magento\Model\Sales\Repository\DeliveryRepository;
use MyParcelNL\Magento\Service\CheckoutChoiceGuard;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\LogContext;
use MyParcelNL\Sdk\Support\Str;

class SaveOrderBeforeSalesModelQuoteObserver implements ObserverInterface
{
    private DeliveryRepository  $delivery;
    private CheckoutChoiceGuard $guard;

    public function __construct(
        DeliveryRepository  $delivery,
        CheckoutChoiceGuard $guard
    )
    {
        $this->delivery = $delivery;
        $this->guard    = $guard;
    }

    /**
     *
     * @param Observer $observer
     *
     * @return $this
     */
    public function execute(Observer $observer)
    {
        /* @var Quote $quote */
        $quote = $observer->getEvent()->getData('quote');

        /* @var Order $order */
        $order = $observer->getEvent()->getData('order');

        if ($order->getShippingAddress() === null) {
            return $this;
        }

        if ($quote->hasData(Config::FIELD_DELIVERY_OPTIONS) && $this->hasMyParcelDeliveryOptions($quote)) {
            $jsonDeliveryOptions = (string) $quote->getData(Config::FIELD_DELIVERY_OPTIONS);

            // An empty column is no choice; copying it would give the order a value no reader can parse.
            if ('' === $jsonDeliveryOptions) {
                return $this;
            }

            // The quote holds what the customer sent, so the order takes only the widget's fields from it.
            $stored              = $jsonDeliveryOptions;
            $jsonDeliveryOptions = DeliveryOptions::normaliseWidgetOutputJson($stored);

            if (null === $jsonDeliveryOptions) {
                Logger::warning(
                    'Quote holds delivery options that cannot be read; the order gets none',
                    ['quote' => $quote->getId(), 'delivery_options' => LogContext::shapeOf($stored)]
                );

                return $this;
            }

            // The address is final here, so this is where a choice that was not offered is left out.
            $deliveryOptions = $this->guard->keepOffered(
                $quote,
                $order->getShippingAddress()->getCountryId(),
                json_decode($jsonDeliveryOptions, true)
            );

            if (null === $deliveryOptions) {
                return $this;
            }

            $order->setData(Config::FIELD_DELIVERY_OPTIONS, json_encode($deliveryOptions, JSON_THROW_ON_ERROR));

            $dropOffDay = $this->delivery->getDropOffDayFromDeliveryOptions($deliveryOptions, $order);
            $order->setData(Config::FIELD_DROP_OFF_DAY, $dropOffDay);

            $selectedCarrier = $this->delivery->getCarrierFromDeliveryOptions($deliveryOptions);
            $order->setData(Config::FIELD_MYPARCEL_CARRIER, $selectedCarrier);
        }

        return $this;
    }

    /**
     * @param Quote $quote
     *
     * @return bool
     */
    private function hasMyParcelDeliveryOptions(Quote $quote): bool
    {
        $shippingMethod = $quote->getShippingAddress()->getShippingMethod();

        if (Str::startswith($shippingMethod, Carrier::CODE)) {
            return true;
        }

        return array_key_exists(Config::FIELD_DELIVERY_OPTIONS, $quote->getData());
    }
}
