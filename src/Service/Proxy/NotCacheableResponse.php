<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Proxy;

use Magento\Framework\App\PageCache\NotCacheableInterface;
use Magento\Framework\App\Response\Http;

/**
 * The HTTP response of the proxy, marked as something other than a page.
 *
 * Without the marker, Magento deletes the X-Magento-Vary cookie on a proxy call, and cached pages
 * fall back to the default store view. The `NotCacheable` response metadata does the same, but only
 * from Magento 2.4.7.
 */
class NotCacheableResponse extends Http implements NotCacheableInterface
{
}
