<?php

declare(strict_types=1);
/**
 * @author      Reindert Vetter <info@myparcel.nl>
 * @copyright   2010-2019 MyParcel
 * @license     http://creativecommons.org/licenses/by-nc-nd/3.0/nl/deed.en_US  CC BY-NC-ND 3.0 NL
 * @link        https://github.com/myparcelnl/magento
 * @since       File available since Release v0.1.0
 */

namespace MyParcelNL\Magento\Cron;

use Exception;
use Magento\Framework\Exception\LocalizedException;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollectionFactory;
use MyParcelNL\Magento\Service\TrackTrace\OrderV1BarcodeUpdate;
use MyParcelNL\Magento\Service\TrackTrace\StatusOrderSelection;

/**
 * Brings MyParcel shipment status, barcode and track & trace back into Magento.
 *
 * It never creates a shipment at MyParcel.
 */
class UpdateStatus
{
    private StatusOrderSelection          $orderSelection;
    private OrderV1BarcodeUpdate          $orderV1BarcodeUpdate;
    private MagentoOrderCollectionFactory $orderCollectionFactory;

    public function __construct(
        StatusOrderSelection          $orderSelection,
        OrderV1BarcodeUpdate          $orderV1BarcodeUpdate,
        MagentoOrderCollectionFactory $orderCollectionFactory
    )
    {
        $this->orderSelection         = $orderSelection;
        $this->orderV1BarcodeUpdate   = $orderV1BarcodeUpdate;
        $this->orderCollectionFactory = $orderCollectionFactory;
    }

    /**
     * Run the cron job: update the status and the barcode of the recent MyParcel orders.
     *
     * @throws LocalizedException
     * @throws Exception
     */
    public function execute(): self
    {
        // One collection per run: loadRecentOrders() replaces the orders the Order v1 pass loaded.
        $collection = $this->orderCollectionFactory->create();

        // Not gated on the account's current mode: the Order v1 pass selects only orders an Order v1 export
        // marked, so an account that moved off order v1 still gets its in-flight orders. Order v1 only
        // acquires barcodes, and the poll below carries a shipment on from there, for either mode.
        $this->orderV1BarcodeUpdate->update($collection);

        // Carry every exported shipment on to its next status, whatever export mode made it. Do not
        // call setNewMyParcelTracks(): this cron creates no shipments.
        $this->orderSelection->loadRecentOrders($collection, $this->orderSelection->getOrderIdsToPoll());
        $collection->updateMagentoTrack();

        return $this;
    }
}
