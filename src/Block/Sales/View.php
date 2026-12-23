<?php
/**
 * Show MyParcel options in order detailpage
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

namespace MyParcelNL\Magento\Block\Sales;

use DateTime;
use Exception;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Registry;
use Magento\Sales\Block\Adminhtml\Order\AbstractOrder;
use Magento\Sales\Helper\Admin;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptionsFactory;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\LogContext;
use MyParcelNL\Magento\Service\TrackTrace\LinkResolver;
use MyParcelNL\Magento\Service\TrackTrace\ReturnIds;
use Throwable;

class View extends AbstractOrder
{
    private LinkResolver  $links;
    private StoredAccount $storedAccount;
    private Registry      $registry;

    public function __construct(
        Context      $context,
        Registry     $registry,
        Admin        $adminHelper,
        LinkResolver  $links,
        StoredAccount $storedAccount,
        array         $data = []
    )
    {
        parent::__construct($context, $registry, $adminHelper, $data);

        $this->links         = $links;
        $this->storedAccount = $storedAccount;
        $this->registry      = $registry;
    }

    /** The page's order; a shipment page registers only the shipment, so its order comes from there. */
    public function getOrder()
    {
        $shipment = $this->registry->registry('current_shipment');

        if ($shipment instanceof Shipment && null === $this->registry->registry('current_order')) {
            return $shipment->getOrder();
        }

        return parent::getOrder();
    }

    /** Order v1 sends the order to MyParcel, which makes the label in its backoffice. */
    public function hasOrderV1(Order $order): bool
    {
        return $this->storedAccount->hasOrderV1ForStore((int) $order->getStoreId());
    }

    /**
     * The order's track & trace links, as the order grid renders them.
     */
    public function getTrackAndTraceLinksHtml(Order $order): string
    {
        return $this->links->htmlForOrder((int) $order->getId());
    }

    /**
     * Get the return shipment ids mailed for this order, per track in mailing order.
     *
     * @return int[]
     */
    public function getReturnShipmentIds(Order $order): array
    {
        return ReturnIds::ofOrder($order);
    }

    /**
     * Render the pickup location or delivery date that the checkout stored.
     *
     * @return string
     * @throws LocalizedException
     * @throws Exception
     */
    public function getCheckoutOptionsHtml(): string
    {
        $order = $this->getOrder();

        /** @var object $data Data from checkout */
        $data = json_decode($order->getData(Config::FIELD_DELIVERY_OPTIONS) ?: '', true);

        if (!is_array($data)) {
            return '';
        }

        $returnString = '';

        // Inside the try: a parse error must not drop the block, which holds the export error and the options button.
        try {
            $deliveryOptions = DeliveryOptionsFactory::create((array) $data);

            if ($deliveryOptions->isPickup()) {
                $returnString = htmlentities($this->getCheckoutOptionsPickupHtml($deliveryOptions));
            }

            if ($deliveryOptions->getDate()) {
                $returnString = htmlentities($this->getCheckoutOptionsDeliveryHtml($deliveryOptions));
            }
        } catch (Throwable $e) {
            Logger::warning('MyParcel: the delivery options could not be rendered', LogContext::of($e));
            $returnString = __('MyParcel options data not found');
        }

        return $returnString;
    }

    /**
     * @param DeliveryOptions $deliveryOptions
     * @return string
     */
    private function getCheckoutOptionsPickupHtml(DeliveryOptions $deliveryOptions): string
    {
        ob_start();

        echo __("{$deliveryOptions->getCarrier()} location:"), ' ';

        if ('pickup' !== $deliveryOptions->getDeliveryType()) {
            echo __($deliveryOptions->getDeliveryType()), ', ';
        }

        $pickupLocation = $deliveryOptions->getPickupLocation();

        if (null !== $pickupLocation) {
            echo $pickupLocation->getLocationName(), ', ';
            echo $pickupLocation->getCity(), ' (', $pickupLocation->getPostalCode(), ')';
        }

        return ob_get_clean();
    }

    /**
     * @param DeliveryOptions $deliveryOptions
     * @return string
     * @throws Exception
     */
    private function getCheckoutOptionsDeliveryHtml(DeliveryOptions $deliveryOptions): string
    {
        ob_start();

        if ($deliveryOptions->getPackageType()) {
            echo __($deliveryOptions->getPackageType()), ' ';
        }

        $date = new DateTime($deliveryOptions->getDate() ?? '');

        echo __('Deliver:'), ' ', $date->format('d-m-Y H:i');

        $shipmentOptions = $deliveryOptions->getShipmentOptions();

        if ($shipmentOptions->option(ShipmentOption::SIGNATURE)) {
            echo ', ', __('Signature on receipt');
        }
        if ($shipmentOptions->option(ShipmentOption::ONLY_RECIPIENT)) {
            echo ', ', __('Only recipient');
        }

        return ob_get_clean();
    }
}
