<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Controller\Proxy;

use Magento\Framework\App\Action\HttpDeleteActionInterface;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpOptionsActionInterface;
use Magento\Framework\App\Action\HttpPatchActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Action\HttpPutActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use MyParcelNL\Magento\Service\Proxy\CorsHandler;
use MyParcelNL\Magento\Service\Proxy\Forwarder;
use MyParcelNL\Magento\Service\Proxy\NotCacheableResponse;

/**
 * Storefront entry point for the MyParcel API proxy.
 *
 * Pure orchestration: delegates CORS lifecycle (preflight, origin allow-list,
 * 403 problem+json construction) to {@see CorsHandler} and upstream
 * forwarding to {@see Forwarder}. Keeps an explicit pre-forward origin gate
 * so disallowed origins never reach the upstream API — `applyCorsHeaders`
 * also validates internally as defense in depth.
 *
 * The proxy is storefront-only and anonymous — `validateForCsrf` is
 * intentionally permissive because CORS is the real authorization policy;
 * the `CsrfAwareActionInterface` is implemented only because Magento
 * requires it for non-form-key state-changing requests.
 */
class Forward implements
    CsrfAwareActionInterface,
    HttpGetActionInterface,
    HttpPostActionInterface,
    HttpPutActionInterface,
    HttpDeleteActionInterface,
    HttpPatchActionInterface,
    HttpOptionsActionInterface
{
    private RequestInterface $request;
    private NotCacheableResponse $response;
    private Forwarder $forwarder;
    private CorsHandler $cors;

    public function __construct(
        RequestInterface $request,
        NotCacheableResponse $response,
        Forwarder $forwarder,
        CorsHandler $cors
    ) {
        $this->request   = $request;
        $this->response  = $response;
        $this->forwarder = $forwarder;
        $this->cors      = $cors;
    }

    public function execute(): ResponseInterface
    {
        // Before the render, so that an upstream Cache-Control wins. The front controller sets these headers on
        // Magento's own response only, and the page cache of Magento 2.4.6 and older fails without Cache-Control.
        $this->response->setNoCacheHeaders();
        $this->buildResult()->renderResult($this->response);

        return $this->response;
    }

    private function buildResult(): ResultInterface
    {
        $origin = $this->cors->getRequestOrigin($this->request);

        if ($this->cors->isPreflight($this->request)) {
            return $this->cors->buildPreflightResponse($this->request, $origin);
        }

        if (!$this->cors->isAllowedOrigin($origin)) {
            return $this->cors->buildForbidden();
        }

        $response = $this->forwarder->forward($this->request);
        return $this->cors->applyCorsHeaders($response, $origin);
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }
}
