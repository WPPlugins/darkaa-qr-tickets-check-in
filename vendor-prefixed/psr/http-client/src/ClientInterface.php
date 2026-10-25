<?php
/**
 * @license MIT
 *
 * Modified by darkaa on 25-October-2026 using {@see https://github.com/BrianHenryIE/strauss}.
 */

namespace Wpqrt_Vendor_\Psr\Http\Client;

use Wpqrt_Vendor_\Psr\Http\Message\RequestInterface;
use Wpqrt_Vendor_\Psr\Http\Message\ResponseInterface;

interface ClientInterface
{
    /**
     * Sends a PSR-7 request and returns a PSR-7 response.
     *
     * @param RequestInterface $request
     *
     * @return ResponseInterface
     *
     * @throws \Wpqrt_Vendor_\Psr\Http\Client\ClientExceptionInterface If an error happens while processing the request.
     */
    public function sendRequest(RequestInterface $request): ResponseInterface;
}
