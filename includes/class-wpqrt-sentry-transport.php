<?php
/**
 * Sentry transport that sends envelopes through WordPress HTTP API.
 *
 * Avoids php-http/discovery (its hardcoded client class list cannot match
 * Strauss-prefixed names) and respects WP proxy/SSL settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_Sentry_Transport_Factory implements \Wpqrt_Vendor_\Sentry\Transport\TransportFactoryInterface {
	public function create( \Wpqrt_Vendor_\Sentry\Options $options ) : \Wpqrt_Vendor_\Sentry\Transport\TransportInterface {
		return new WPQRT_Sentry_Transport( $options );
	}
}

class WPQRT_Sentry_Transport implements \Wpqrt_Vendor_\Sentry\Transport\TransportInterface {
	const TIMEOUT_SECONDS        = 1.5;
	const MAX_EVENTS_PER_REQUEST = 3;

	private static $sent_count   = 0;
	private static $in_flight    = false;
	private static $circuit_open = false;

	private $options;
	private $serializer;

	public function __construct( \Wpqrt_Vendor_\Sentry\Options $options ) {
		$this->options    = $options;
		$this->serializer = new \Wpqrt_Vendor_\Sentry\Serializer\PayloadSerializer( $options );
	}

	public function send( \Wpqrt_Vendor_\Sentry\Event $event ) : \Wpqrt_Vendor_\GuzzleHttp\Promise\PromiseInterface {
		if ( self::$in_flight ) {
			return new \Wpqrt_Vendor_\GuzzleHttp\Promise\RejectedPromise( 're-entrant send suppressed' );
		}

		if ( self::$circuit_open ) {
			return new \Wpqrt_Vendor_\GuzzleHttp\Promise\RejectedPromise( 'circuit breaker open' );
		}

		if ( function_exists( 'apply_filters' ) && ! apply_filters( 'wpqrt_bugsink_enabled', true ) ) {
			return new \Wpqrt_Vendor_\GuzzleHttp\Promise\RejectedPromise( 'reporting disabled' );
		}

		if ( self::$sent_count >= self::MAX_EVENTS_PER_REQUEST ) {
			return new \Wpqrt_Vendor_\GuzzleHttp\Promise\RejectedPromise( 'per-request limit reached' );
		}

		if ( ! function_exists( 'wp_remote_post' ) ) {
			return new \Wpqrt_Vendor_\GuzzleHttp\Promise\RejectedPromise( 'wp_remote_post unavailable' );
		}

		$dsn = $this->options->getDsn();
		if ( ! $dsn ) {
			return new \Wpqrt_Vendor_\GuzzleHttp\Promise\RejectedPromise( 'no DSN' );
		}

		self::$sent_count++;
		self::$in_flight = true;

		try {
			$payload  = $this->serializer->serialize( $event );
			$envelope =
				json_encode(
					[
						'event_id' => (string) $event->getId(),
						'sent_at'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
					]
				) . "\n"
				. json_encode( [ 'type' => 'event' ] ) . "\n"
				. $payload;

			// Same auth the SDK sends (php-http/discovery is bypassed, so add it here).
			$auth = 'Sentry sentry_version=' . \Wpqrt_Vendor_\Sentry\Client::PROTOCOL_VERSION
				. ', sentry_client=' . \Wpqrt_Vendor_\Sentry\Client::SDK_IDENTIFIER . '/' . \Wpqrt_Vendor_\Sentry\Client::SDK_VERSION
				. ', sentry_key=' . $dsn->getPublicKey();

			// Blocking with a short timeout ensures TLS handshakes finish (WP's
			// non-blocking cURL mode uses a 10ms timeout that drops HTTPS reports).
			// Circuit breaker opens after the first failure so an unreachable Bugsink
			// can never add more than TIMEOUT_SECONDS to a single PHP request.
			$response = wp_remote_post(
				$dsn->getEnvelopeApiEndpointUrl(),
				[
					'timeout'     => self::TIMEOUT_SECONDS,
					'redirection' => 0,
					'blocking'    => true,
					'headers'     => [
						'Content-Type'  => 'application/x-sentry-envelope',
						'X-Sentry-Auth' => $auth,
					],
					'body'        => $envelope,
				]
			);

			if ( is_wp_error( $response ) ) {
				self::$circuit_open = true;
				return new \Wpqrt_Vendor_\GuzzleHttp\Promise\RejectedPromise( $response->get_error_message() );
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( $status < 200 || $status >= 300 ) {
				self::$circuit_open = true;
			}

			return new \Wpqrt_Vendor_\GuzzleHttp\Promise\FulfilledPromise( $event->getId() );
		} catch ( \Throwable $e ) {
			self::$circuit_open = true;
			return new \Wpqrt_Vendor_\GuzzleHttp\Promise\RejectedPromise( $e->getMessage() );
		} finally {
			self::$in_flight = false;
		}
	}

	public function close( $timeout = null ) : \Wpqrt_Vendor_\GuzzleHttp\Promise\PromiseInterface {
		return new \Wpqrt_Vendor_\GuzzleHttp\Promise\FulfilledPromise( true );
	}
}
