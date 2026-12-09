<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\ShipmentOptions;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\LogContext;
use MyParcelNL\Magento\ViewModel\ShipmentOptionsForm;
use MyParcelNL\Magento\ViewModel\ShipmentOptionsFormFactory;
use RuntimeException;

/**
 * What the options modal shows for one order's current selection: the delivery types capabilities
 * allow with the ticked options, the option block of the carrier and package type, and with
 * `with_dates` the delivery list from /delivery_options.
 *
 * The dates are asked only on open and on a carrier or package type change: a checkbox click
 * changes what capabilities allow, not what /delivery_options offers.
 */
class ModalRefresh
{
    private ShipmentOptionsFormFactory $formFactory;
    private DeliveryDates              $deliveryDates;
    private OptionsBlock               $optionsBlock;

    public function __construct(
        ShipmentOptionsFormFactory $formFactory,
        DeliveryDates              $deliveryDates,
        OptionsBlock               $optionsBlock
    ) {
        $this->formFactory   = $formFactory;
        $this->deliveryDates = $deliveryDates;
        $this->optionsBlock  = $optionsBlock;
    }

    /**
     * @param Order[]             $orders
     * @param array<string,mixed> $params the request parameters
     * @throws LocalizedException
     */
    public function answer(array $orders, array $params): array
    {
        $order        = SingleOrder::of($orders);
        $carrier      = (string) ($params['carrier'] ?? '');
        $packageType  = (string) ($params['package_type'] ?? '');
        $deliveryType = (string) (($params['delivery_type'] ?? null) ?: DeliveryType::STANDARD_NAME);
        $ticked       = array_values(array_filter((array) ($params['options'] ?? []), [ShipmentOption::class, 'isOptionName']));
        $form         = $this->formFactory->create(['order' => $order]);
        $allowed      = $form->allowedDeliveryTypes($carrier, $packageType, $ticked);
        $deliveries   = null;

        if ('1' === (string) ($params['with_dates'] ?? '')) {
            // Every type the carrier offers: the modal can hide an entry, not add one it never got.
            $deliveries = $this->deliveries($form, $order, $carrier, $packageType, $form->allowedDeliveryTypes($carrier, $packageType, []));
            // The list may preselect another type than posted; the modal falls back to standard when the ticked options exclude it.
            $selected     = DeliveryList::selectedType($deliveries) ?? $deliveryType;
            $deliveryType = in_array($selected, $allowed, true) ? $selected : DeliveryType::STANDARD_NAME;
        }

        $states = $form->optionStates($carrier, $packageType, $deliveryType, $ticked);
        $empty  = $form->emptyAnswer($carrier, $packageType, $deliveryType, $ticked);
        $answer = [
            'allowedDeliveryTypes' => $allowed,
            'optionsHtml'          => [] === $states ? '' : $this->optionsBlock->render($form, $carrier, $packageType, $states, $empty),
            'emptyAnswer'          => $empty,
        ];

        if (null !== $deliveries) {
            $answer['deliveries'] = $deliveries;
        }

        return $answer;
    }

    /** @param string[] $allowedDeliveryTypes */
    private function deliveries(ShipmentOptionsForm $form, Order $order, string $carrier, string $packageType, array $allowedDeliveryTypes): array
    {
        try {
            $dated  = $this->deliveryDates->forOrder($order, $carrier, $packageType);
            $failed = false;
        } catch (RuntimeException $e) {
            Logger::notice('MyParcel delivery options for the options modal could not be read', LogContext::of($e));
            $dated  = [];
            $failed = true;
        }

        return DeliveryList::build($dated, $allowedDeliveryTypes, $form->storedDelivery(), $carrier, $failed);
    }
}
