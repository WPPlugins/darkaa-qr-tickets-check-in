<?php
/**
 * @license MIT
 *
 * Modified by darkaa on 25-October-2026 using {@see https://github.com/BrianHenryIE/strauss}.
 */

declare(strict_types=1);

namespace Wpqrt_Vendor_\Http\Client\Common\Plugin;

use Wpqrt_Vendor_\Http\Client\Common\Plugin;
use Wpqrt_Vendor_\Http\Message\Authentication;
use Wpqrt_Vendor_\Http\Promise\Promise;
use Wpqrt_Vendor_\Psr\Http\Message\RequestInterface;

/**
 * Send an authenticated request.
 *
 * @author Joel Wurtz <joel.wurtz@gmail.com>
 */
final class AuthenticationPlugin implements Plugin
{
    /**
     * @var Authentication An authentication system
     */
    private $authentication;

    public function __construct(Authentication $authentication)
    {
        $this->authentication = $authentication;
    }

    public function handleRequest(RequestInterface $request, callable $next, callable $first): Promise
    {
        $request = $this->authentication->authenticate($request);

        return $next($request);
    }
}
