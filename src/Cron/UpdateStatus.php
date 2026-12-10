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
use MyParcelNL\Magento\Service\TrackTrace\PpsBarcodeUpdate;
use MyParcelNL\Magento\Service\TrackTrace\StatusOrderSelection;

/**
 * Brings MyParcel shipment status, barcode and track & trace back into Magento.
 *
 * It never creates a shipment at MyParcel.
 */
class UpdateStatus
{
    public const ORDER_STATUS_EXPORTED = 'Exported';

    private StatusOrderSelection          $orderSelection;
    private PpsBarcodeUpdate              $ppsBarcodeUpdate;
    private MagentoOrderCollectionFactory $orderCollectionFactory;

    public function __construct(
        StatusOrderSelection          $orderSelection,
        PpsBarcodeUpdate              $ppsBarcodeUpdate,
        MagentoOrderCollectionFactory $orderCollectionFactory
    )
    {
        $this->orderSelection         = $orderSelection;
        $this->ppsBarcodeUpdate       = $ppsBarcodeUpdate;
        $this->orderCollectionFactory = $orderCollectionFactory;
    }

    /**
     * @throws LocalizedException
     * @throws Exception
     */
    public function execute(): self
    {
        // One collection for both passes: the option the PPS pass sets must hold for the poll too.
        $collection = $this->orderCollectionFactory->create();

        // Not gated on the account's current mode: the Order v1 pass selects only orders an Order v1 export
        // marked, so an account that moved off order v1 still gets its in-flight orders. Order v1 only
        // acquires barcodes, and the poll below carries a shipment on from there, for either mode.
        $this->ppsBarcodeUpdate->update($collection);

        // Carry every exported shipment on to its next status, whatever export mode made it. Do not
        // call setNewMyParcelTracks(): this cron creates no shipments.
        $this->orderSelection->loadRecentOrders($collection, $this->orderSelection->getOrderIdsToPoll());
        $collection->updateMagentoTrack();

        return $this;
    }
}
