<?php

declare(strict_types=1);

/**
 * Set MyParcel Shipping methods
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

namespace MyParcelNL\Magento\Model\Carrier;

use InvalidArgumentException;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory;
use Magento\Quote\Model\Quote\Address\RateResult\MethodFactory;
use Magento\Shipping\Model\Carrier\AbstractCarrier;
use Magento\Shipping\Model\Carrier\CarrierInterface;
use Magento\Shipping\Model\Rate\ResultFactory;
use MyParcelNL\Magento\Model\Quote\Checkout;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\NeedsQuoteProps;
use MyParcelNL\Magento\Service\ShippingMethodDetails;
use MyParcelNL\Magento\Service\Tax;
use Psr\Log\LoggerInterface;

class Carrier extends AbstractCarrier implements CarrierInterface
{
    use NeedsQuoteProps;

    public const CODE = 'myparcel'; // same as in /etc/config.xml and the carrier group in system.xml

    protected $_code = self::CODE; // $_code is a mandatory property for a Magento carrier
    protected $_name;
    protected $_title;

    private Tax                   $tax;
    private ShippingMethodDetails $methodDetails;
    private ResultFactory         $rateResultFactory;
    private MethodFactory         $rateMethodFactory;
    private Checkout              $checkout;

    public function __construct(
        ScopeConfigInterface  $scopeConfig,
        ErrorFactory          $rateErrorFactory,
        LoggerInterface       $logger,
        Tax                   $tax,
        Config                $config,
        ShippingMethodDetails $methodDetails,
        ResultFactory         $rateFactory,
        MethodFactory         $rateMethodFactory,
        Checkout              $checkout,
        array                 $data = []
    )
    {
        parent::__construct(
            $scopeConfig,
            $rateErrorFactory,
            $logger,
            $data,
        );

        $this->_name  = $config->getMagentoCarrierConfig('name') ?: self::CODE;
        $this->_title = $config->getMagentoCarrierConfig('title') ?: self::CODE;

        $this->tax               = $tax;
        $this->methodDetails     = $methodDetails;
        $this->rateResultFactory = $rateFactory;
        $this->rateMethodFactory = $rateMethodFactory;
        $this->checkout          = $checkout;
    }

    public function collectRates(RateRequest $request)
    {
        if (! $this->getConfigFlag('active')) {
            return false;
        }

        $quote = $this->getQuoteFromRateRequest($request);

        if (null === $quote) {
            throw new InvalidArgumentException('No quote found in request');
        }

        // Where the delivery options are off, the merchant does not want MyParcel to ship this cart.
        $country = (string) $request->getDestCountryId();

        if ('' !== $country && ! $this->checkout->forQuote($quote)->hasCarrierToOffer($country)) {
            return false;
        }

        $result = $this->rateResultFactory->create();
        $method = $this->rateMethodFactory->create();

        $method->setCarrier($this->_code);
        $method->setCarrierTitle($this->_title);
        $method->setMethod($this->_code);
        $method->setMethodTitle($this->getMethodTitle($quote));
        $method->setPrice((string) $this->getMethodAmount($quote));

        $result->append($method);

        return $result;
    }

    public function getMethodForFrontend(Quote $quote): array
    {
        $amount = $this->getMethodAmount($quote);

        return [
            'amount'         => $amount,
            'available'      => true,
            'base_amount'    => $amount,
            'carrier_code'   => $this->_code,
            'carrier_title'  => $this->_title,
            'error_message'  => '',
            'method_code'    => $this->_code,
            'method_title'   => $this->getMethodTitle($quote),
            'price_excl_tax' => $this->tax->excludingVat($amount, $quote),
            'price_incl_tax' => $this->tax->includingVat($amount, $quote),
        ];
    }

    private function getMethodAmount(Quote $quote): float
    {
        return $this->methodDetails->getAmount($quote, $this->getDeliveryOptionsFromQuote($quote));
    }

    private function getMethodTitle(Quote $quote): string
    {
        return $this->methodDetails->getTitle($this->getDeliveryOptionsFromQuote($quote));
    }

    public function processAdditionalValidation(DataObject $request): bool
    {
        return true;
    }

    /**
     * Get allowed shipping methods
     *
     * @return array
     */
    public function getAllowedMethods(): array
    {
        return [$this->_code => $this->_name];
    }

    public function isTrackingAvailable(): bool
    {
        // TODO: Implement isTrackingAvailable() method.
        return true;
    }
}
