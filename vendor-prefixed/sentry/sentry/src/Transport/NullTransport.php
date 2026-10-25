<?php
/**
 * @license MIT
 *
 * Modified by darkaa on 25-October-2026 using {@see https://github.com/BrianHenryIE/strauss}.
 */

declare(strict_types=1);

namespace Wpqrt_Vendor_\Sentry\Transport;

use Wpqrt_Vendor_\GuzzleHttp\Promise\FulfilledPromise;
use Wpqrt_Vendor_\GuzzleHttp\Promise\PromiseInterface;
use Wpqrt_Vendor_\Sentry\Event;
use Wpqrt_Vendor_\Sentry\Response;
use Wpqrt_Vendor_\Sentry\ResponseStatus;

/**
 * This transport fakes the sending of events by just ignoring them.
 *
 * @author Stefano Arlandini <sarlandini@alice.it>
 */
final class NullTransport implements TransportInterface
{
    /**
     * {@inheritdoc}
     */
    public function send(Event $event): PromiseInterface
    {
        return new FulfilledPromise(new Response(ResponseStatus::skipped(), $event));
    }

    /**
     * {@inheritdoc}
     */
    public function close(?int $timeout = null): PromiseInterface
    {
        return new FulfilledPromise(true);
    }
}
