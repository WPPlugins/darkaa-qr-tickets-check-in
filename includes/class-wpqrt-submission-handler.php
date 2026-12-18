<?php
/**
 * Generic submission handler for all form integrations.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_Submission_Handler {
	const MAX_ACTIVITY_ENTRIES = 10;
	const MAX_PDF_BYTES        = 10485760; // 10 MB

	private $current_pdf_files    = [];
	private $current_activity_ids = [];
	private $temp_files           = [];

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
		unset( $this->current_pdf_files[ $form_key ], $this->current_activity_ids[ $form_key ] );

		$settings = WPQRT_Settings::get_form_settings( $form_key );
		if ( empty( $settings['enabled'] ) || empty( $settings['event_key'] ) ) {
			return;
		}

		if ( ! $this->matches_create_condition( $settings, $fields_list ) ) {
			$skip_info = $this->record_condition_skip( $form_key, $settings, $fields_list );
			$received  = isset( $skip_info['received'] ) && is_scalar( $skip_info['received'] ) ? (string) $skip_info['received'] : '';
			$this->record_activity(
				$form_key,
				[
					'status'        => 'skipped',
					'pdf_status'    => 'off',
					'mail_attached' => 0,
					'detail'        => 'field_missing' === $skip_info['reason']
						? sprintf(
							/* translators: %s: form field name */
							__( 'Skipped: field "%s" was not in the submission.', 'darkaa-qr-tickets-check-in' ),
							$skip_info['field']
						)
						: sprintf(
							/* translators: 1: form field name, 2: received value, 3: expected value */
							__( 'Skipped: "%1$s" was "%2$s" instead of "%3$s".', 'darkaa-qr-tickets-check-in' ),
							$skip_info['field'],
							$received,
							$skip_info['expected']
						),
				]
			);
			return;
		}

		$client = new WPQRT_API_Client( get_option( 'wpqrt_cf7_api_key', '' ) );
		$result = $client->create_attendee( $settings['event_key'], $fields_list );

		if ( ! $result['success'] ) {
			$raw_error = isset( $result['raw_error'] ) ? $result['raw_error'] : $result['message'];
			$message   = WPQRT_API_Client::humanize_error( $raw_error, 'submission' );
			$this->record_submit_error( $form_key, $settings, $message );
			$this->record_activity(
				$form_key,
				[
					'status'        => 'error',
					'pdf_status'    => 'off',
					'mail_attached' => 0,
					'detail'        => $message,
				]
			);
			return;
		}

		$all_errors = get_option( 'wpqrt_submit_errors', [] );
		if ( ! is_array( $all_errors ) ) {
			$all_errors = [];
		}
		if ( isset( $all_errors[ $form_key ] ) ) {
			unset( $all_errors[ $form_key ] );
			update_option( 'wpqrt_submit_errors', $all_errors );
		}

		$stats = get_option( 'wpqrt_form_stats', [] );
		if ( ! is_array( $stats ) ) {
			$stats = [];
		}
		$prev_total = isset( $stats[ $form_key ]['total_created'] ) ? (int) $stats[ $form_key ]['total_created'] : 0;
		$stats[ $form_key ] = [
			'last_success'  => time(),
			'failure_count' => 0,
			'total_created' => $prev_total + 1,
		];
		update_option( 'wpqrt_form_stats', $stats );

		$pdf_status = 'off';
		$pdf_bytes  = 0;
		$pdf_error  = '';

		if ( ! empty( $settings['send_pdf'] ) ) {
			$pdf_url = ! empty( $result['data']['pdfUrl'] ) && is_scalar( $result['data']['pdfUrl'] )
				? (string) $result['data']['pdfUrl']
				: '';
			if ( '' === $pdf_url ) {
				$pdf_status = 'failed';
				$pdf_error  = __( 'Trak did not return a PDF link for this ticket.', 'darkaa-qr-tickets-check-in' );
				$this->report_pdf_failure( $form_key, 'missing_pdf_url' );
			} else {
				$pdf_result = $this->download_pdf_to_temp( $pdf_url );
				if ( $pdf_result['ok'] ) {
					$this->current_pdf_files[ $form_key ] = $pdf_result['file'];
					$pdf_status = 'ready';
					$pdf_bytes  = (int) $pdf_result['bytes'];
				} else {
					$pdf_status = 'failed';
					$pdf_error  = $pdf_result['error'];
					$this->report_pdf_failure( $form_key, $pdf_result['code'] );
				}
			}

			if ( 'failed' === $pdf_status ) {
				$notice_msg = sprintf(
					/* translators: %s: reason the PDF could not be attached */
					__( 'Ticket was created in Trak, but the ticket PDF could not be attached to the email (%s).', 'darkaa-qr-tickets-check-in' ),
					$pdf_error
				);
				$this->record_submit_error( $form_key, $settings, $notice_msg );
			}
		}

		$activity_id = $this->record_activity(
			$form_key,
			[
				'status'        => 'created',
				'pdf_status'    => $pdf_status,
				'pdf_bytes'     => $pdf_bytes,
				'mail_attached' => 0,
				'detail'        => $pdf_error,
			]
		);
		$this->current_activity_ids[ $form_key ] = $activity_id;
	}

	private function record_submit_error( $form_key, $settings, $message ) {
		$all_errors = get_option( 'wpqrt_submit_errors', [] );
		if ( ! is_array( $all_errors ) ) {
			$all_errors = [];
		}
		$all_errors[ $form_key ] = [
			'message' => $message,
			'time'    => time(),
			'count'   => isset( $all_errors[ $form_key ]['count'] )
				? (int) $all_errors[ $form_key ]['count'] + 1
				: 1,
		];
		update_option( 'wpqrt_submit_errors', $all_errors );
		set_transient( 'wpqrt_admin_notice_' . $form_key, $message, DAY_IN_SECONDS );
		$this->maybe_email_owner( $form_key, $settings, $message );
	}

	private function report_pdf_failure( $form_key, $code ) {
		if ( ! function_exists( 'wpqrt_report_error' ) ) {
			return;
		}
		$parts = explode( ':', (string) $form_key, 2 );
		// Send only the safe machine reason code (never raw transport errors or paths).
		wpqrt_report_error(
			'pdf_attachment_failed',
			sprintf( 'PDF attachment failed (%s)', (string) $code ),
			[
				'integration' => $parts[0] ?? 'unknown',
				'reason_code' => (string) $code,
			]
		);
	}

	public static function get_activity_log( $form_key ) {
		$log = get_option( 'wpqrt_activity_log_' . $form_key, [] );
		return is_array( $log ) ? $log : [];
	}

	private function record_activity( $form_key, array $entry ) {
		$option_name = 'wpqrt_activity_log_' . $form_key;
		$id          = uniqid( 'act_', true );
		$record      = [
			'id'            => $id,
			'time'          => time(),
			'status'        => isset( $entry['status'] ) ? (string) $entry['status'] : 'created',
			'pdf_status'    => isset( $entry['pdf_status'] ) ? (string) $entry['pdf_status'] : 'off',
			'pdf_bytes'     => isset( $entry['pdf_bytes'] ) ? (int) $entry['pdf_bytes'] : 0,
			'mail_attached' => isset( $entry['mail_attached'] ) ? (int) $entry['mail_attached'] : 0,
			'detail'        => isset( $entry['detail'] ) ? mb_substr( (string) $entry['detail'], 0, 300 ) : '',
		];

		$log = self::get_activity_log( $form_key );
		array_unshift( $log, $record );
		$log = array_slice( $log, 0, self::MAX_ACTIVITY_ENTRIES );

		// Non-autoloaded: per-form diagnostics only, removed on uninstall/unlink.
		add_option( $option_name, [], '', false );
		update_option( $option_name, $log );

		return $id;
	}

	private function mark_activity_attached( $form_key ) {
		if ( empty( $this->current_activity_ids[ $form_key ] ) ) {
			return;
		}
		$target_id   = $this->current_activity_ids[ $form_key ];
		$option_name = 'wpqrt_activity_log_' . $form_key;
		$log         = self::get_activity_log( $form_key );
		$updated     = false;

		foreach ( $log as &$entry ) {
			if ( is_array( $entry ) && isset( $entry['id'] ) && $entry['id'] === $target_id ) {
				$entry['mail_attached'] = isset( $entry['mail_attached'] ) ? (int) $entry['mail_attached'] + 1 : 1;
				$entry['pdf_status']    = 'attached';
				$updated                = true;
				break;
			}
		}
		unset( $entry );

		if ( $updated ) {
			update_option( $option_name, $log );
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
		$value     = mb_substr( (string) $value, 0, 500 );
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

		$skip_info = [
			'time'     => time(),
			'field'    => mb_substr( $field, 0, 100 ),
			'expected' => self::normalize_condition_value( $expected ),
			'received' => null !== $mismatch ? $mismatch : $received,
			'reason'   => null === $received ? 'field_missing' : 'value_mismatch',
		];

		$option_name = 'wpqrt_last_skipped_' . $form_key;
		// Non-autoloaded: diagnostics only, cleared when the condition is removed.
		add_option( $option_name, [], '', false );
		update_option( $option_name, $skip_info );

		return $skip_info;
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
			__( "A recent submission to your form \"%1\$s\" had an issue in Darkaa QR Tickets Check-In.\n\nIssue: %2\$s\n\nYou can review and fix the form settings in your WordPress admin under QR Tickets.", 'darkaa-qr-tickets-check-in' ),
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
		if ( ! file_exists( $file ) ) {
			return $attachments;
		}

		if ( ! is_array( $attachments ) ) {
			if ( is_string( $attachments ) ) {
				$lines       = preg_split( '/\r\n|\r|\n/', $attachments );
				$attachments = is_array( $lines ) ? array_values( array_filter( array_map( 'trim', $lines ), 'strlen' ) ) : [];
			} else {
				$attachments = empty( $attachments ) ? [] : [ $attachments ];
			}
		}

		if ( ! in_array( $file, $attachments, true ) ) {
			$attachments[] = $file;
			$this->mark_activity_attached( $form_key );
		}
		return $attachments;
	}

	public function cleanup_temp_files() {
		foreach ( $this->temp_files as $file ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
		$this->temp_files = [];
	}

	/**
	 * Download a Trak ticket PDF into a temporary file scheduled for shutdown cleanup.
	 *
	 * @param string $pdf_url Ticket PDF URL from Trak.
	 * @return array{ok:bool,file:string,bytes:int,code:string,error:string}
	 */
	public function download_pdf_to_temp( $pdf_url ) {
		if ( strpos( (string) $pdf_url, 'https://backend.trak.codes/' ) !== 0 ) {
			return [
				'ok'    => false,
				'file'  => '',
				'bytes' => 0,
				'code'  => 'invalid_pdf_url',
				'error' => __( 'Unexpected PDF link returned by Trak.', 'darkaa-qr-tickets-check-in' ),
			];
		}

		$http_args = [
			'timeout'     => 20,
			'redirection' => 0,
		];
		$response = function_exists( 'wp_safe_remote_get' )
			? wp_safe_remote_get( $pdf_url, $http_args )
			: wp_remote_get( $pdf_url, $http_args );

		if ( is_wp_error( $response ) ) {
			return [
				'ok'    => false,
				'file'  => '',
				'bytes' => 0,
				'code'  => 'http_error',
				'error' => __( 'Could not reach Trak to download the ticket PDF.', 'darkaa-qr-tickets-check-in' ),
			];
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return [
				'ok'    => false,
				'file'  => '',
				'bytes' => 0,
				'code'  => 'http_' . $status,
				'error' => sprintf(
					/* translators: %d: HTTP response code */
					__( 'Trak returned status %d while downloading the PDF.', 'darkaa-qr-tickets-check-in' ),
					$status
				),
			];
		}

		$contents = (string) wp_remote_retrieve_body( $response );
		$bytes    = strlen( $contents );
		if ( 0 === $bytes || 0 !== strpos( $contents, '%PDF-' ) ) {
			return [
				'ok'    => false,
				'file'  => '',
				'bytes' => 0,
				'code'  => 'invalid_pdf_content',
				'error' => __( 'Trak did not return a valid PDF file.', 'darkaa-qr-tickets-check-in' ),
			];
		}

		if ( $bytes > self::MAX_PDF_BYTES ) {
			return [
				'ok'    => false,
				'file'  => '',
				'bytes' => 0,
				'code'  => 'pdf_too_large',
				'error' => __( 'Ticket PDF exceeded the maximum attachment size.', 'darkaa-qr-tickets-check-in' ),
			];
		}

		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) ) {
			return [
				'ok'    => false,
				'file'  => '',
				'bytes' => 0,
				'code'  => 'upload_dir_error',
				'error' => __( 'WordPress uploads folder is not available.', 'darkaa-qr-tickets-check-in' ),
			];
		}

		$dir = trailingslashit( $upload_dir['path'] );
		if ( ! file_exists( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return [
				'ok'    => false,
				'file'  => '',
				'bytes' => 0,
				'code'  => 'mkdir_failed',
				'error' => __( 'WordPress uploads folder is not writable.', 'darkaa-qr-tickets-check-in' ),
			];
		}

		$file_path = $dir . 'qr-ticket-' . wp_generate_uuid4() . '.pdf';
		if ( ! function_exists( 'WP_Filesystem' ) && file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		global $wp_filesystem;
		$chmod   = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
		$written = false;
		if ( function_exists( 'WP_Filesystem' ) && WP_Filesystem() && is_object( $wp_filesystem ) && $wp_filesystem->put_contents( $file_path, $contents, $chmod ) ) {
			$written = true;
		} else {
			if ( ! class_exists( 'WP_Filesystem_Direct' ) && file_exists( ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php' ) && file_exists( ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			}
			if ( class_exists( 'WP_Filesystem_Direct' ) ) {
				$direct_fs = new WP_Filesystem_Direct( null );
				$written   = (bool) $direct_fs->put_contents( $file_path, $contents, $chmod );
			} elseif ( is_writable( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				$written = ( false !== file_put_contents( $file_path, $contents ) );
			}
		}

		if ( ! $written ) {
			return [
				'ok'    => false,
				'file'  => '',
				'bytes' => 0,
				'code'  => 'write_failed',
				'error' => __( 'Could not save the temporary PDF file in the WordPress uploads folder.', 'darkaa-qr-tickets-check-in' ),
			];
		}

		$this->temp_files[] = $file_path;
		return [
			'ok'    => true,
			'file'  => $file_path,
			'bytes' => $bytes,
			'code'  => 'ok',
			'error' => '',
		];
	}
}
