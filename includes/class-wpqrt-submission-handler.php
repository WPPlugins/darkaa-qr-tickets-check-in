<?php
/**
 * Generic submission handler for all form integrations.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_Submission_Handler {
	private $current_pdf_files = [];
	private $temp_files = [];

	public function __construct() {
		add_action( 'shutdown', [ $this, 'cleanup_temp_files' ] );
	}

	public function register_hooks( $integrations = null ) {
		if ( $integrations === null ) {
			$integrations = WPQRT_Core::get_instance()->get_integrations();
		}
		foreach ( $integrations as $integration ) {
			if ( $integration->is_available() ) {
				$integration->register_hooks( $this );
			}
		}
	}

	public function process_submission( $slug, $form_id, $fields_list ) {
		$form_key = $slug . ':' . $form_id;
		$settings = WPQRT_Settings::get_form_settings( $form_key );
		if ( empty( $settings['enabled'] ) || empty( $settings['event_key'] ) ) {
			return;
		}

		if ( ! $this->matches_create_condition( $settings, $fields_list ) ) {
			$this->record_condition_skip( $form_key, $settings, $fields_list );
			return;
		}

		$client   = new WPQRT_API_Client( get_option( 'wpqrt_cf7_api_key', '' ) );
		$result   = $client->create_attendee( $settings['event_key'], $fields_list );

		$all_errors = get_option( 'wpqrt_submit_errors', [] );
		$had_error  = isset( $all_errors[ $form_key ] );

		if ( ! $result['success'] ) {
			$message = $this->humanize_error( $result['message'] );
			$all_errors[ $form_key ] = [
				'message'   => $message,
				'time'      => time(),
				'count'     => isset( $all_errors[ $form_key ]['count'] )
					? $all_errors[ $form_key ]['count'] + 1
					: 1,
			];
			update_option( 'wpqrt_submit_errors', $all_errors );
			set_transient( 'wpqrt_admin_notice_' . $form_key, $message, DAY_IN_SECONDS );
			$this->maybe_email_owner( $form_key, $settings, $message );
			return;
		}

		if ( $had_error ) {
			unset( $all_errors[ $form_key ] );
			update_option( 'wpqrt_submit_errors', $all_errors );
		}

		$stats = get_option( 'wpqrt_form_stats', [] );
		$stats[ $form_key ] = [
			'last_success' => time(),
			'failure_count' => 0,
		];
		update_option( 'wpqrt_form_stats', $stats );

		if ( ! empty( $settings['send_pdf'] ) && ! empty( $result['data']['pdfUrl'] ) ) {
			$this->prepare_pdf_attachment( $form_key, $result['data']['pdfUrl'] );
		}
	}

	private function matches_create_condition( $settings, $fields_list ) {
		$field    = isset( $settings['create_when_field'] ) ? trim( (string) $settings['create_when_field'] ) : '';
		$expected = isset( $settings['create_when_value'] ) ? trim( (string) $settings['create_when_value'] ) : '';

		// No condition configured: every submission gets a ticket.
		if ( $field === '' && $expected === '' ) {
			return true;
		}

		// Half a condition is a configuration mistake: fail closed so unpaid or
		// unconfirmed registrations never get a ticket by accident.
		if ( $field === '' || $expected === '' ) {
			return false;
		}

		$field    = mb_substr( $field, 0, 100 );
		$expected = self::normalize_condition_value( $expected );

		// A form can contain several fields with the same label. Require every
		// one of them to match, so an ambiguous label can never ticket by luck.
		$matched = false;
		foreach ( $fields_list as $submitted ) {
			if ( isset( $submitted['kind'], $submitted['val'] ) && mb_substr( trim( $submitted['kind'] ), 0, 100 ) === $field ) {
				$matched = true;
				if ( self::normalize_condition_value( $submitted['val'] ) !== $expected ) {
					return false;
				}
			}
		}

		return $matched;
	}

	/**
	 * Normalize a value the same way for the configured value and the submitted
	 * value. Multi-value fields arrive joined by newlines or ", ", and both the
	 * admin input and the submission carry surrounding whitespace, so collapse
	 * whitespace before comparing. Values are capped like the submission payload;
	 * the cap is applied before collapsing so both sides follow the same order.
	 */
	public static function normalize_condition_value( $value ) {
		$value    = mb_substr( (string) $value, 0, 500 );
		$collapsed = preg_replace( '/\s+/u', ' ', $value );
		if ( null === $collapsed ) {
			// Invalid UTF-8: fall back to byte-wise whitespace collapsing.
			$collapsed = preg_replace( '/\s+/', ' ', $value );
		}
		return mb_substr( trim( (string) $collapsed ), 0, 500 );
	}

	private function record_condition_skip( $form_key, $settings, $fields_list ) {
		$field    = isset( $settings['create_when_field'] ) ? trim( (string) $settings['create_when_field'] ) : '';
		$expected = isset( $settings['create_when_value'] ) ? trim( (string) $settings['create_when_value'] ) : '';
		$received = null;
		$mismatch = null;

		if ( $field !== '' ) {
			$normalized_expected = self::normalize_condition_value( $expected );
			foreach ( $fields_list as $submitted ) {
				if ( isset( $submitted['kind'], $submitted['val'] ) && mb_substr( trim( $submitted['kind'] ), 0, 100 ) === mb_substr( $field, 0, 100 ) ) {
					$value = self::normalize_condition_value( $submitted['val'] );
					if ( null === $received ) {
						$received = $value;
					}
					if ( null === $mismatch && $value !== $normalized_expected ) {
						$mismatch = $value;
					}
				}
			}
		}

		$option_name = 'wpqrt_last_skipped_' . $form_key;
		// Non-autoloaded: diagnostics only, cleared when the condition is removed.
		add_option( $option_name, [], '', false );
		update_option( $option_name, [
			'time'     => time(),
			'field'    => mb_substr( $field, 0, 100 ),
			'expected' => self::normalize_condition_value( $expected ),
			'received' => null !== $mismatch ? $mismatch : $received,
			'reason'   => null === $received ? 'field_missing' : 'value_mismatch',
		] );
	}

	private function humanize_error( $message ) {
		if ( false !== stripos( $message, 'BlockedTransition' ) ) {
			return __( 'Trak rejected the ticket. This usually means a form field value is missing or has changed. Try editing and re-saving the QR Tickets settings for this form, or check the Ticket Display Caption Format field.', 'darkaa-qr-tickets-check-in' );
		}
		if ( false !== stripos( $message, 'Add your Trak API key first' ) ) {
			return __( 'The Trak Events API key is missing. Add it on the QR Tickets setup page.', 'darkaa-qr-tickets-check-in' );
		}
		if ( false !== stripos( $message, 'CaseLimitOnFreeProcessReached' ) ) {
			return __( 'This Trak event has reached its free ticket limit. Open the Billing & Capacity link to upgrade.', 'darkaa-qr-tickets-check-in' );
		}
		if ( false !== stripos( $message, 'CreateCaseListDuplicatedExtIds' ) ) {
			return __( 'A duplicate registration was detected. Please try again with a different email address.', 'darkaa-qr-tickets-check-in' );
		}
		if ( false !== stripos( $message, 'Invalid API key' ) || false !== stripos( $message, 'Unauthorized' ) ) {
			return __( 'The Trak Events API key is invalid. Check the key on the QR Tickets setup page.', 'darkaa-qr-tickets-check-in' );
		}
		if ( false !== stripos( $message, 'HTTP' ) || false !== stripos( $message, 'cURL' ) || false !== stripos( $message, 'timed out' ) ) {
			return __( 'Could not reach Trak. Please check your site connection and try again.', 'darkaa-qr-tickets-check-in' );
		}
		return __( 'Trak could not create the ticket. The full error was: ', 'darkaa-qr-tickets-check-in' ) . $message;
	}

	private function maybe_email_owner( $form_key, $settings, $message ) {
		$option_key = 'wpqrt_last_error_email_' . $form_key;
		$last_sent  = (int) get_option( $option_key, 0 );
		if ( time() - $last_sent < DAY_IN_SECONDS ) {
			return;
		}

		$to = get_option( 'admin_email', '' );
		if ( ! is_email( $to ) ) {
			return;
		}

		$form_title = ! empty( $settings['title'] ) ? $settings['title'] : $form_key;
		$subject    = sprintf(
			/* translators: %s: event form title */
			__( 'QR Tickets issue for "%s"', 'darkaa-qr-tickets-check-in' ),
			$form_title
		);
		$body = sprintf(
			/* translators: 1: event form title, 2: error message */
			__( "A recent submission to your form \"%1\$s\" could not create a ticket in Trak.\n\nIssue: %2\$s\n\nYou can review and fix the form settings in your WordPress admin under QR Tickets.", 'darkaa-qr-tickets-check-in' ),
			$form_title,
			$message
		);

		wp_mail( $to, $subject, $body );
		update_option( $option_key, time() );
	}

	public function add_attachments( $attachments, $slug, $form_id ) {
		$form_key = $slug . ':' . $form_id;
		if ( ! isset( $this->current_pdf_files[ $form_key ] ) ) {
			return $attachments;
		}

		$file = $this->current_pdf_files[ $form_key ];
		if ( ! in_array( $file, $attachments, true ) ) {
			$attachments[] = $file;
		}
		return $attachments;
	}

	public function cleanup_temp_files() {
		foreach ( $this->temp_files as $file ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	private function prepare_pdf_attachment( $form_key, $pdf_url ) {
		if ( strpos( $pdf_url, 'https://backend.trak.codes/' ) !== 0 ) {
			return;
		}

		$response = wp_remote_get( $pdf_url, [ 'timeout' => 20 ] );
		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return;
		}

		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) ) {
			return;
		}

		$dir = trailingslashit( $upload_dir['path'] );
		if ( ! file_exists( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return;
		}

		$file_path = $dir . 'qr-ticket-' . wp_generate_uuid4() . '.pdf';
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		global $wp_filesystem;
		$contents = wp_remote_retrieve_body( $response );
		if ( WP_Filesystem() && $wp_filesystem->put_contents( $file_path, $contents, FS_CHMOD_FILE ) ) {
			// Written via WP_Filesystem.
		} elseif ( false !== @file_put_contents( $file_path, $contents ) ) {
			// Fallback to direct filesystem write.
		} else {
			return;
		}

		$this->temp_files[] = $file_path;
		$this->current_pdf_files[ $form_key ] = $file_path;
	}
}
