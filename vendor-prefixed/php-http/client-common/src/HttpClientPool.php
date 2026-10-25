<?php
/**
 * @license MIT
 *
 * Modified by darkaa on 25-October-2026 using {@see https://github.com/BrianHenryIE/strauss}.
 */

declare(strict_types=1);

namespace Wpqrt_Vendor_\Http\Client\Common;

use Wpqrt_Vendor_\Http\Client\Common\HttpClientPool\HttpClientPoolItem;
use Wpqrt_Vendor_\Http\Client\HttpAsyncClient;
use Wpqrt_Vendor_\Http\Client\HttpClient;
use Wpqrt_Vendor_\Psr\Http\Client\ClientInterface;

/**
 * A http client pool allows to send requests on a pool of different http client using a specific strategy (least used,
 * round robin, ...).
 */
interface HttpClientPool extends HttpAsyncClient, HttpClient
{
    /**
     * Add a client to the pool.
     *
     * @param ClientInterface|HttpAsyncClient|HttpClientPoolItem $client
     */
    public function addHttpClient($client): void;
}
