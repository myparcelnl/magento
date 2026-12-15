<?php
/**
 * Set MyParcel options to new track
 *
 * If you want to add improvements, please create a fork in our GitHub:
 * https://github.com/myparcelnl
 *
 * @author      Reindert Vetter <info@myparcel.nl>
 * @copyright   2010-2019 MyParcel
 * @license     http://creativecommons.org/licenses/by-nc-nd/3.0/nl/deed.en_US  CC BY-NC-ND 3.0 NL
 * @link        https://github.com/myparcelnl/magento
 * @since       File available since Release v0.1.0
 */

namespace MyParcelNL\Magento\Observer;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollectionFactory;
use MyParcelNL\Magento\Service\Export\NewShipmentExport;

/**
 * Exports a shipment to MyParcel as Magento saves it.
 *
 * Fires on every sales_order_shipment_save_before in the shop, so it guards out the shipments that
 * are none of its business first.
 */
class NewShipment implements ObserverInterface
{
    private ManagerInterface              $messageManager;
    private NewShipmentExport             $newShipmentExport;
    private MagentoOrderCollectionFactory $orderCollectionFactory;
    private RedirectFactory               $redirectFactory;
    private RequestInterface              $request;
    private ?MagentoOrderCollection       $orderCollection = null;

    /** @param NewShipmentExport $newShipmentExport a Proxy in di.xml, so other shipment saves do not build it */
    public function __construct(
        NewShipmentExport             $newShipmentExport,
        RequestInterface              $request,
        RedirectFactory               $redirectFactory,
        ManagerInterface              $messageManager,
        MagentoOrderCollectionFactory $orderCollectionFactory
    ) {
        $this->newShipmentExport      = $newShipmentExport;
        $this->request                = $request;
        $this->redirectFactory        = $redirectFactory;
        $this->messageManager         = $messageManager;
        $this->orderCollectionFactory = $orderCollectionFactory;
    }

    /**
     * Built on first use, not in the constructor.
     *
     * This observer runs on every sales_order_shipment_save_before in the shop, and all but the
     * MyParcel ones return at the guard in execute(). MagentoOrderCollection resolves a dozen
     * services of its own, so constructing it up front costs every other shipment save.
     */
    private function orderCollection(): MagentoOrderCollection
    {
        if (null === $this->orderCollection) {
            $this->orderCollection = $this->orderCollectionFactory->create(['request' => $this->request]);
        }

        return $this->orderCollection;
    }

    /**
     * Create MyParcel concept
     *
     * @param Observer $observer
     *
     * @return void
     * @throws \Exception
     */
    public function execute(Observer $observer): void
    {
        if ($this->request->getParam('mypa_create_from_observer')) {
            $this->request->setParams(['myparcel_track_email' => true]);
            $shipment = $observer->getEvent()->getShipment();

            try {
                $this->newShipmentExport->export($shipment, $this->orderCollection());
            } catch (\Exception $exception) {
                $this->messageManager->addErrorMessage($exception->getMessage());
            }

            if ($this->messageManager->hasMessages()) {
                $this->redirectFactory->create()->setPath('*/*/');
            }
        }
    }
}
