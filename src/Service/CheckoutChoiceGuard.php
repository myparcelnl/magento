<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use Magento\Quote\Model\Quote;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Model\Quote\Checkout;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use Throwable;

/**
 * Leaves out of a checkout choice (the delivery options the customer chose in the widget) what the widget offer
 * does not allow, so a forged request cannot ship it.
 * It reads only the allow flags of Checkout::getWidgetOffer(), which the widget reads too.
 * When the check itself fails, it keeps the choice.
 */
class CheckoutChoiceGuard
{
    /** An option passes only when its flag is on, and an option without a flag is left out. Widget v7 does not show receipt code yet. */
    public const OPTION_FLAGS = [
        ShipmentOption::SIGNATURE         => 'allowSignature',
        ShipmentOption::ONLY_RECIPIENT    => 'allowOnlyRecipient',
        ShipmentOption::PRIORITY_DELIVERY => 'allowPriorityDelivery',
        ShipmentOption::RECEIPT_CODE      => 'allowReceiptCode',
        ShipmentOption::SAME_DAY_DELIVERY => 'allowSameDayDelivery',
    ];

    /** The widget sends "standard" for an express or Monday moment too, so keep those two flags here. */
    public const DELIVERY_TYPE_FLAGS = [
        DeliveryType::STANDARD_NAME => ['allowStandardDelivery', 'allowExpressDelivery', 'allowMondayDelivery'],
        DeliveryType::MORNING_NAME  => ['allowMorningDelivery'],
        DeliveryType::EVENING_NAME  => ['allowEveningDelivery'],
        DeliveryType::SAME_DAY_NAME => ['allowSameDayDelivery'],
        DeliveryType::PICKUP_NAME   => ['allowPickupLocations'],
    ];

    private Checkout $checkout;

    public function __construct(Checkout $checkout)
    {
        $this->checkout = $checkout;
    }

    /**
     * Return $choice without what the widget offer for $quote and $country does not allow, or null to drop it all.
     *
     * @param array $choice a DeliveryOptions::toArray() of the widget output
     */
    public function keepOffered(Quote $quote, ?string $country, array $choice): ?array
    {
        try {
            $offer = $this->checkout->forQuote($quote)->getWidgetOffer($country);
        } catch (Throwable $e) {
            Logger::error('MyParcel checkout choice could not be checked; it is kept', LogContext::of($e));

            return $choice;
        }

        [$kept, $leftOut] = self::offeredPart($choice, $offer);

        if ([] !== $leftOut) {
            Logger::warning(
                'MyParcel checkout choice held what the checkout did not offer; it is left out',
                ['quote' => $quote->getId(), 'left_out' => $leftOut]
            );
        }

        return $kept;
    }

    /** @return array{0: ?array, 1: string[]} the kept choice, and the names of what was left out */
    private static function offeredPart(array $choice, array $offer): array
    {
        $carrier  = $choice['carrier'] ?? null;
        $settings = is_string($carrier) ? ($offer['carrierSettings'][$carrier] ?? null) : null;

        if (null === $settings) {
            return [null, ['carrier']];
        }

        if (! self::anyOn($settings, self::DELIVERY_TYPE_FLAGS[$choice['deliveryType'] ?? ''] ?? [])) {
            return [null, ['deliveryType']];
        }

        // No package type is no request: the export resolves one for the order.
        if (null !== ($choice['packageType'] ?? null) && $choice['packageType'] !== $offer['packageType']) {
            return [null, ['packageType']];
        }

        $leftOut = [];

        foreach ((array) ($choice['shipmentOptions'] ?? []) as $option => $value) {
            $flag = self::OPTION_FLAGS[$option] ?? null;

            if (true !== $value || (null !== $flag && self::anyOn($settings, [$flag]))) {
                continue;
            }

            $choice['shipmentOptions'][$option] = null;
            $leftOut[]                           = 'shipmentOptions.' . $option;
        }

        return [$choice, $leftOut];
    }

    private static function anyOn(array $settings, array $flags): bool
    {
        foreach ($flags as $flag) {
            if (true === ($settings[$flag] ?? false)) {
                return true;
            }
        }

        return false;
    }
}
