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
	const TIMEOUT_SECONDS = 0.5;

	private $options;
	private $serializer;

	public function __construct( \Wpqrt_Vendor_\Sentry\Options $options ) {
		$this->options    = $options;
		$this->serializer = new \Wpqrt_Vendor_\Sentry\Serializer\PayloadSerializer( $options );
	}

	public function send( \Wpqrt_Vendor_\Sentry\Event $event ) : \Wpqrt_Vendor_\GuzzleHttp\Promise\PromiseInterface {
		if ( function_exists( 'apply_filters' ) && ! apply_filters( 'wpqrt_bugsink_enabled', true ) ) {
			return new \Wpqrt_Vendor_\GuzzleHttp\Promise\RejectedPromise( 'reporting disabled' );
		}

		if ( ! function_exists( 'wp_remote_post' ) ) {
			return new \Wpqrt_Vendor_\GuzzleHttp\Promise\RejectedPromise( 'wp_remote_post unavailable' );
		}

		$dsn = $this->options->getDsn();
		if ( ! $dsn ) {
			return new \Wpqrt_Vendor_\GuzzleHttp\Promise\RejectedPromise( 'no DSN' );
		}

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

		// Best-effort telemetry: never stall the page on a slow Bugsink.
		$response = wp_remote_post(
			$dsn->getEnvelopeApiEndpointUrl(),
			[
				'timeout'  => self::TIMEOUT_SECONDS,
				'blocking' => false,
				'headers'  => [
					'Content-Type' => 'application/x-sentry-envelope',
					'X-Sentry-Auth' => $auth,
				],
				'body'     => $envelope,
			]
		);

		if ( is_wp_error( $response ) ) {
			return new \Wpqrt_Vendor_\GuzzleHttp\Promise\RejectedPromise( $response->get_error_message() );
		}

		return new \Wpqrt_Vendor_\GuzzleHttp\Promise\FulfilledPromise( $event->getId() );
	}

	public function close( $timeout = null ) : \Wpqrt_Vendor_\GuzzleHttp\Promise\PromiseInterface {
		return new \Wpqrt_Vendor_\GuzzleHttp\Promise\FulfilledPromise( true );
	}
}
