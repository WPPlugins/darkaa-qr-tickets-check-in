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
			return [ 'success' => false, 'message' => $response->get_error_message() ];
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $status < 200 || $status >= 300 ) {
			$message = is_array( $data ) && ! empty( $data['error'] ) ? $data['error'] : 'Please try again.';
			return [ 'success' => false, 'message' => 'Trak could not send the key request. ' . sanitize_text_field( $message ) ];
		}

		return [
			'success' => true,
			'message' => is_array( $data ) && ! empty( $data['message'] ) ? sanitize_text_field( $data['message'] ) : 'Check your email for the Trak Events API key.',
			'data'    => is_array( $data ) ? $data : [],
		];
	}

	private function request( $method, $path, $payload ) {
		if ( ! $this->has_api_key() ) {
			return [ 'success' => false, 'message' => 'Add your Trak API key first.' ];
		}

		$response = wp_remote_request( self::BACKEND_BASE_URL . $path, [
			'method'  => $method,
			'timeout' => 20,
			'headers' => [
				'Content-Type' => 'application/json',
				'x-api-key'    => $this->api_key,
			],
			'body'    => wp_json_encode( $payload ),
		] );

		if ( is_wp_error( $response ) ) {
			return [ 'success' => false, 'message' => $response->get_error_message() ];
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $status < 200 || $status >= 300 ) {
			$message = is_array( $data ) && ! empty( $data['message'] ) ? $data['message'] : '';
			if ( '' === $message ) {
				$message = is_array( $data ) && ! empty( $data['error'] ) ? $data['error'] : 'Please check the setup and try again.';
			}
			return [ 'success' => false, 'message' => 'Trak could not complete the request. ' . sanitize_text_field( $message ) ];
		}

		return [
			'success' => true,
			'message' => 'OK',
			'data'    => is_array( $data ) ? $data : [],
		];
	}
}
