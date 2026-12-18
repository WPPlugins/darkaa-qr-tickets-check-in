<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_API_Client {
	const BACKEND_BASE_URL = 'https://backend.trak.codes/api/v0';

	private $api_key;

	public function __construct( $api_key = '' ) {
		$this->api_key = trim( (string) $api_key );
	}

	public function has_api_key() {
		return $this->api_key !== '';
	}

	public function verify_api_key() {
		return $this->request( 'GET', '/events-partners/verify', null );
	}

	public function create_event( $payload ) {
		return $this->request( 'POST', '/events', $payload );
	}

	public function update_event( $event_key, $payload ) {
		return $this->request( 'PATCH', '/events/' . rawurlencode( $event_key ), $payload );
	}

	public function create_attendee( $event_key, $attachments ) {
		return $this->request( 'POST', '/events/' . rawurlencode( $event_key ) . '/attendees', [
			'attachments' => $attachments,
		] );
	}

	public function request_partner_key( $email, $brand, $description ) {
		$response = wp_remote_post( self::BACKEND_BASE_URL . '/events-partners', [
			'timeout' => 20,
			'headers' => [
				'Content-Type' => 'application/json',
			],
			'body'    => wp_json_encode( [
				'email'       => $email,
				'brand'       => $brand,
				'description' => $description,
			] ),
		] );

		if ( is_wp_error( $response ) ) {
			$raw = $response->get_error_message();
			$this->report_api_error( 'POST', '/events-partners', 0, $raw );
			return [
				'success'   => false,
				'status'    => 0,
				'raw_error' => $raw,
				'message'   => self::humanize_error( $raw, 'key_request' ),
			];
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );
		$data   = json_decode( $body, true );

		if ( $status < 200 || $status >= 300 ) {
			$raw = is_array( $data ) && isset( $data['error'] ) && is_scalar( $data['error'] ) && '' !== (string) $data['error']
				? (string) $data['error']
				: 'HTTP ' . $status;
			if ( $status >= 500 || 0 === $status ) {
				$this->report_api_error( 'POST', '/events-partners', $status, $raw );
			}
			return [
				'success'   => false,
				'status'    => $status,
				'raw_error' => $raw,
				'message'   => self::humanize_error( $raw, 'key_request' ),
			];
		}

		$ok_message = is_array( $data ) && isset( $data['message'] ) && is_scalar( $data['message'] ) && '' !== trim( (string) $data['message'] )
			? sanitize_text_field( (string) $data['message'] )
			: __( 'Check your email for the Trak API key.', 'darkaa-qr-tickets-check-in' );

		return [
			'success' => true,
			'status'  => $status,
			'message' => $ok_message,
			'data'    => is_array( $data ) ? $data : [],
		];
	}

	/**
	 * Convert raw Trak / WordPress HTTP errors into plain everyday language.
	 *
	 * @param string $message Raw error text.
	 * @param string $context 'submission' | 'event' | 'key_request' | 'verify'.
	 * @return string
	 */
	public static function humanize_error( $message, $context = 'submission' ) {
		$message = is_scalar( $message ) ? trim( (string) $message ) : '';

		if ( false !== stripos( $message, 'OutOfSurfaceScope' ) ) {
			return __( 'Trak rejected a settings update because of an unsupported field. Please try saving again, or contact support if this keeps happening.', 'darkaa-qr-tickets-check-in' );
		}
		if ( false !== stripos( $message, 'BlockedTransition' ) ) {
			return __( 'Trak rejected the ticket because a form field value is missing or changed. Open QR Tickets settings for this form, check the Ticket Caption Format, and save again.', 'darkaa-qr-tickets-check-in' );
		}
		if ( false !== stripos( $message, 'Add your Trak API key first' ) ) {
			return __( 'Your Trak API key is missing. Add it on the QR Tickets setup page first.', 'darkaa-qr-tickets-check-in' );
		}
		if ( false !== stripos( $message, 'CaseLimitOnFreeProcessReached' ) ) {
			return __( 'This event reached its free ticket limit. Open the Billing & Capacity link to upgrade.', 'darkaa-qr-tickets-check-in' );
		}
		if ( false !== stripos( $message, 'CreateCaseListDuplicatedExtIds' ) ) {
			return __( 'A duplicate registration was detected. Try again with a different email address.', 'darkaa-qr-tickets-check-in' );
		}
		if ( false !== stripos( $message, 'Invalid API key' ) || false !== stripos( $message, 'Unauthorized' ) || false !== stripos( $message, 'HTTP 401' ) || false !== stripos( $message, 'HTTP 403' ) ) {
			return __( 'Your Trak API key was rejected. Double-check the key on the QR Tickets setup page.', 'darkaa-qr-tickets-check-in' );
		}
		if ( false !== stripos( $message, 'HTTP 404' ) ) {
			return __( 'This event could not be found in Trak. If it was removed, use Start Fresh below to reconnect.', 'darkaa-qr-tickets-check-in' );
		}
		if ( false !== stripos( $message, 'HTTP 429' ) ) {
			return __( 'Too many requests were sent to Trak at once. Wait a moment and try again.', 'darkaa-qr-tickets-check-in' );
		}
		if (
			false !== stripos( $message, 'cURL' )
			|| false !== stripos( $message, 'timed out' )
			|| false !== stripos( $message, 'Could not resolve host' )
			|| false !== stripos( $message, 'Operation timed out' )
			|| false !== stripos( $message, 'HTTP ' )
		) {
			return __( 'Could not reach Trak right now. Check your site connection and try again in a moment.', 'darkaa-qr-tickets-check-in' );
		}

		if ( 'event' === $context ) {
			return __( 'Trak could not save this event setup. Please try again or contact Darkaa support.', 'darkaa-qr-tickets-check-in' );
		}
		if ( 'verify' === $context ) {
			return __( 'Could not verify the API key with Trak right now. Please try again in a moment.', 'darkaa-qr-tickets-check-in' );
		}
		if ( 'key_request' === $context ) {
			return __( 'Trak could not send the API key email right now. Please check the email address and try again.', 'darkaa-qr-tickets-check-in' );
		}

		return __( 'Trak could not create the ticket. Please check your form setup or contact Darkaa support.', 'darkaa-qr-tickets-check-in' );
	}

	/**
	 * Map a raw API/transport error to a safe, PII-free machine code for Bugsink.
	 * Never returns raw error strings (which may include URLs, event keys, or form values).
	 *
	 * @param int    $status    HTTP status (0 for transport errors).
	 * @param string $raw_error Raw error string.
	 * @return string
	 */
	public static function classify_error_for_telemetry( $status, $raw_error ) {
		$raw = is_scalar( $raw_error ) ? (string) $raw_error : '';
		$known_codes = [
			'OutOfSurfaceScope',
			'BlockedTransition',
			'ProcessConfigChanged',
			'CaseLimitOnFreeProcessReached',
			'CreateCaseListDuplicatedExtIds',
			'Invalid API key',
		];
		foreach ( $known_codes as $code ) {
			if ( false !== stripos( $raw, $code ) ) {
				return $code;
			}
		}
		if ( 0 === (int) $status ) {
			if ( false !== stripos( $raw, 'timed out' ) ) {
				return 'transport_timeout';
			}
			if ( false !== stripos( $raw, 'resolve host' ) ) {
				return 'transport_dns';
			}
			if ( false !== stripos( $raw, 'SSL' ) || false !== stripos( $raw, 'certificate' ) ) {
				return 'transport_ssl';
			}
			return 'transport_error';
		}
		return 'http_' . (int) $status;
	}

	private function request( $method, $path, $payload = null ) {
		if ( ! $this->has_api_key() ) {
			return [
				'success'   => false,
				'status'    => 0,
				'raw_error' => 'Add your Trak API key first.',
				'message'   => __( 'Add your Trak API key first.', 'darkaa-qr-tickets-check-in' ),
			];
		}

		$headers = [
			'x-api-key' => $this->api_key,
		];
		$args = [
			'method'  => $method,
			'timeout' => 20,
			'headers' => $headers,
		];
		if ( null !== $payload ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $payload );
		}

		$response = wp_remote_request( self::BACKEND_BASE_URL . $path, $args );

		if ( is_wp_error( $response ) ) {
			$raw = $response->get_error_message();
			$this->report_api_error( $method, $path, 0, $raw );
			return [
				'success'   => false,
				'status'    => 0,
				'raw_error' => $raw,
				'message'   => self::humanize_error( $raw, 'submission' ),
			];
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );
		$data   = json_decode( $body, true );

		if ( $status < 200 || $status >= 300 ) {
			$raw = '';
			if ( is_array( $data ) && isset( $data['message'] ) && is_scalar( $data['message'] ) ) {
				$raw = trim( (string) $data['message'] );
			}
			if ( '' === $raw && is_array( $data ) && isset( $data['error'] ) && is_scalar( $data['error'] ) ) {
				$raw = trim( (string) $data['error'] );
			}
			if ( '' === $raw ) {
				$raw = 'HTTP ' . $status;
			}

			$is_expected_user_error =
				401 === $status
				|| 403 === $status
				|| false !== stripos( $raw, 'CaseLimitOnFreeProcessReached' )
				|| false !== stripos( $raw, 'CreateCaseListDuplicatedExtIds' );

			if ( ! $is_expected_user_error ) {
				$this->report_api_error( $method, $path, $status, $raw );
			}

			return [
				'success'   => false,
				'status'    => $status,
				'raw_error' => $raw,
				'message'   => self::humanize_error( $raw, 'submission' ),
			];
		}

		return [
			'success' => true,
			'status'  => $status,
			'message' => 'OK',
			'data'    => is_array( $data ) ? $data : [],
		];
	}

	private function report_api_error( $method, $path, $status, $raw_error ) {
		if ( ! function_exists( 'wpqrt_report_error' ) ) {
			return;
		}
		$normalized_path = preg_replace( '#/events/[^/]+#', '/events/:eventKey', (string) $path );
		$error_code      = self::classify_error_for_telemetry( $status, $raw_error );
		wpqrt_report_error(
			'api_error',
			sprintf( 'Trak API %s %s failed (%s)', $method, $normalized_path, $error_code ),
			[
				'method'      => (string) $method,
				'endpoint'    => (string) $normalized_path,
				'http_status' => (int) $status,
				'error_code'  => $error_code,
			]
		);
	}
}
