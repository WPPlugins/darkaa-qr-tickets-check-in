<?php
/**
 * Admin settings page and unified form configuration screen.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_Admin_Settings {
	private const EVENT_SOURCE            = 'wp-event-tickets';
	private const RESYNC_RETRY_COOLDOWN_S = 300; // 5 minutes

	/** Result of the current request's global API key save + verification, if any. */
	private $last_global_save_result = null;

	/** Per-request cache of form titles keyed by form_key. */
	private $form_titles_cache = [];

	public function __construct() {
		add_filter( 'wpcf7_editor_panels', [ $this, 'add_panel' ], 5 );
		add_action( 'wpcf7_save_contact_form', [ $this, 'save_form_settings' ] );
		add_action( 'admin_menu', [ $this, 'add_settings_page' ] );
		add_action( 'admin_init', [ $this, 'save_global_settings' ] );
		add_action( 'admin_init', [ $this, 'handle_form_page_actions' ] );
		add_action( 'admin_init', [ $this, 'show_admin_notices' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
		add_action( 'wpforms_builder_save_form', [ $this, 'wpforms_form_saved' ], 10, 2 );
		add_action( 'fluentform/form_updated', [ $this, 'fluentforms_form_saved' ], 10, 1 );
		add_action( 'forminator_form_update', [ $this, 'forminator_form_saved' ], 10, 1 );
		add_action( 'frm_after_update_form', [ $this, 'formidable_form_saved' ], 10, 1 );
		add_action( 'ninja_forms_update_form', [ $this, 'ninjaforms_form_saved' ], 10, 1 );
	}

	public function wpforms_form_saved( $form_id, $form_data = null ) {
		$this->maybe_resync_form( 'wpforms', $form_id );
	}

	public function fluentforms_form_saved( $form_id ) {
		$this->maybe_resync_form( 'fluentforms', $form_id );
	}

	public function forminator_form_saved( $form_id ) {
		$this->maybe_resync_form( 'forminator', $form_id );
	}

	public function formidable_form_saved( $form_id ) {
		$this->maybe_resync_form( 'formidable', $form_id );
	}

	public function ninjaforms_form_saved( $form_id ) {
		$this->maybe_resync_form( 'ninjaforms', $form_id );
	}

	private function maybe_resync_form( $slug, $form_id ) {
		$form_key = $slug . ':' . $form_id;
		$settings = WPQRT_Settings::get_form_settings( $form_key );
		if ( empty( $settings['enabled'] ) || empty( $settings['event_key'] ) ) {
			return;
		}

		$integration = WPQRT_Core::get_instance()->get_integration_by_slug( $slug );
		if ( ! $integration ) {
			return;
		}

		$form_fields         = $integration->get_form_fields( $form_id );
		$trak_fields         = self::sanitize_trak_form_fields( $form_fields );
		$field_signature     = md5( (string) wp_json_encode( $trak_fields ) );
		$signature_changed   = empty( $settings['field_signature'] ) || $settings['field_signature'] !== $field_signature;
		$metadata_needs_sync = empty( $settings['metadata_version'] ) || version_compare( $settings['metadata_version'], WPQRT_VERSION, '<' );
		$has_pending_error   = ! empty( $settings['last_error'] );

		if ( ! $signature_changed && ! $metadata_needs_sync && ! $has_pending_error ) {
			return;
		}

		// Throttle repeated retries for the exact same failing field signature so a
		// persistent API/validation error never hammers Trak on every form save.
		if ( $has_pending_error && get_transient( 'wpqrt_resync_retry_' . $form_key ) === $field_signature ) {
			return;
		}

		$field_names       = array_column( $form_fields, 'name' );
		$title_format_tags = [];
		$title_format      = isset( $settings['title_format'] ) ? (string) $settings['title_format'] : '';
		if ( preg_match_all( '/\{([^}]+)\}/', $title_format, $matches ) ) {
			$title_format_tags = $matches[1];
		}

		if ( ! empty( $settings['email_field'] ) && ! in_array( $settings['email_field'], $field_names, true ) ) {
			$msg = __( 'Form fields changed. Open QR Tickets settings and choose the current Attendee Email Field.', 'darkaa-qr-tickets-check-in' );
			$this->save_resync_error( $form_key, $settings, $msg, 'validation', $field_signature );
			return;
		}

		if ( ! empty( $settings['create_when_field'] ) && ! in_array( $settings['create_when_field'], $field_names, true ) ) {
			$settings['create_when_field'] = '';
			$settings['create_when_value'] = '';
			delete_option( 'wpqrt_last_skipped_' . $form_key );
			$msg = __( 'Form fields changed. The ticket condition was cleared because its field no longer exists. Open QR Tickets settings to set it again.', 'darkaa-qr-tickets-check-in' );
			$this->save_resync_error( $form_key, $settings, $msg, 'validation', $field_signature, true );
			return;
		}

		$missing_tags = array_diff( $title_format_tags, $field_names );
		if ( ! empty( $missing_tags ) ) {
			$msg = sprintf(
				/* translators: %s: comma-separated list of missing tag names */
				__( 'Form fields changed. Update the Ticket Caption Format; these tags no longer match current fields: %s.', 'darkaa-qr-tickets-check-in' ),
				implode( ', ', $missing_tags )
			);
			$this->save_resync_error( $form_key, $settings, $msg, 'validation', $field_signature );
			return;
		}

		$patch  = self::build_event_update_payload( $settings, $trak_fields );
		$client = new WPQRT_API_Client( get_option( 'wpqrt_cf7_api_key', '' ) );
		$result = $client->update_event( $settings['event_key'], $patch );

		if ( $result['success'] ) {
			// Only advance field_signature after Trak confirms the update so
			// transient network/API errors retry after the cooldown window.
			$settings['field_signature']  = $field_signature;
			$settings['metadata_version'] = WPQRT_VERSION;
			$settings['last_error']       = '';
			$settings['last_error_kind']  = '';
			delete_transient( 'wpqrt_resync_retry_' . $form_key );
			WPQRT_Settings::save_form_settings( $form_key, $settings );
		} else {
			$raw_error = isset( $result['raw_error'] ) ? $result['raw_error'] : $result['message'];
			$msg       = WPQRT_API_Client::humanize_error( $raw_error, 'event' );
			$this->save_resync_error( $form_key, $settings, $msg, 'update', $field_signature );
		}
	}

	private function save_resync_error( $form_key, array $settings, $message, $kind, $field_signature, $force_save = false ) {
		set_transient( 'wpqrt_resync_retry_' . $form_key, $field_signature, self::RESYNC_RETRY_COOLDOWN_S );
		$prev_msg  = isset( $settings['last_error'] ) ? (string) $settings['last_error'] : '';
		$prev_kind = isset( $settings['last_error_kind'] ) ? (string) $settings['last_error_kind'] : '';
		if ( ! $force_save && $prev_msg === $message && $prev_kind === $kind ) {
			return;
		}
		$settings['last_error']      = $message;
		$settings['last_error_kind'] = $kind;
		WPQRT_Settings::save_form_settings( $form_key, $settings );
	}

	private function get_form_title( $form_key ) {
		if ( isset( $this->form_titles_cache[ $form_key ] ) ) {
			return $this->form_titles_cache[ $form_key ];
		}

		// Prefer the already-saved title to avoid querying form plugins on admin_init.
		$settings = WPQRT_Settings::get_form_settings( $form_key );
		if ( ! empty( $settings['title'] ) ) {
			$this->form_titles_cache[ $form_key ] = (string) $settings['title'];
			return $this->form_titles_cache[ $form_key ];
		}

		$parts = explode( ':', (string) $form_key, 2 );
		$slug  = $parts[0] ?? '';
		$id    = $parts[1] ?? '';

		$integration = WPQRT_Core::get_instance()->get_integration_by_slug( $slug );
		if ( $integration && $integration->is_available() ) {
			foreach ( $integration->list_forms() as $form ) {
				if ( (string) $form['id'] === (string) $id && ! empty( $form['title'] ) ) {
					$this->form_titles_cache[ $form_key ] = (string) $form['title'];
					return $this->form_titles_cache[ $form_key ];
				}
			}
			$this->form_titles_cache[ $form_key ] = sprintf(
				/* translators: 1: form plugin label, 2: form ID */
				__( '%1$s Form %2$s', 'darkaa-qr-tickets-check-in' ),
				$integration->label(),
				$id
			);
			return $this->form_titles_cache[ $form_key ];
		}

		$this->form_titles_cache[ $form_key ] = sprintf(
			/* translators: %s: form ID */
			__( 'Form %s', 'darkaa-qr-tickets-check-in' ),
			$id
		);
		return $this->form_titles_cache[ $form_key ];
	}

	public function show_admin_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$notices      = [];
		$notified_for = [];

		// 1. Submission / PDF attachment errors (transient-gated for 24h).
		$errors = get_option( 'wpqrt_submit_errors', [] );
		if ( ! is_array( $errors ) ) {
			$errors = [];
		}
		foreach ( $errors as $form_key => $info ) {
			if ( ! is_array( $info ) || empty( $info['message'] ) ) {
				continue;
			}
			$transient = get_transient( 'wpqrt_admin_notice_' . $form_key );
			if ( false === $transient ) {
				continue;
			}
			$url   = add_query_arg( [ 'page' => 'wpqrt-settings', 'form' => $form_key ], admin_url( 'admin.php' ) );
			$label = $this->get_form_title( $form_key );
			$notices[] = sprintf(
				/* translators: 1: form label, 2: issue count, 3: error message, 4: settings URL */
				__( 'QR Tickets issue on <strong>%1$s</strong>%2$s: %3$s <a href="%4$s">Review settings</a>.', 'darkaa-qr-tickets-check-in' ),
				esc_html( $label ),
				! empty( $info['count'] ) ? ' (' . sprintf( /* translators: %s: number of submission failures */ _n( '%s failure', '%s failures', (int) $info['count'], 'darkaa-qr-tickets-check-in' ), (int) $info['count'] ) . ')' : '',
				esc_html( $info['message'] ),
				esc_url( $url )
			);
			$notified_for[ $form_key ] = true;
		}

		// 2. Setup / form-resync errors on enabled forms.
		foreach ( WPQRT_Settings::get_all_forms() as $form_key => $settings ) {
			if ( isset( $notified_for[ $form_key ] ) || ! is_array( $settings ) ) {
				continue;
			}
			if ( empty( $settings['enabled'] ) || empty( $settings['last_error'] ) ) {
				continue;
			}
			$url   = add_query_arg( [ 'page' => 'wpqrt-settings', 'form' => $form_key ], admin_url( 'admin.php' ) );
			$label = $this->get_form_title( $form_key );
			$notices[] = sprintf(
				/* translators: 1: form label, 2: error message, 3: settings URL */
				__( 'QR Tickets setup needs attention on <strong>%1$s</strong>: %2$s <a href="%3$s">Fix settings</a>.', 'darkaa-qr-tickets-check-in' ),
				esc_html( $label ),
				esc_html( $settings['last_error'] ),
				esc_url( $url )
			);
		}

		foreach ( $notices as $text ) {
			add_action( 'admin_notices', function() use ( $text ) {
				echo '<div class="notice notice-error is-dismissible"><p>' . wp_kses_post( $text ) . '</p></div>';
			} );
		}
	}

	public function enqueue_admin_assets( $hook ) {
		$is_settings_page = false !== strpos( (string) $hook, 'wpqrt-settings' );
		$is_cf7_page      = ( 'toplevel_page_wpcf7' === $hook || strpos( (string) $hook, 'wpcf7' ) !== false );

		if ( $is_settings_page || $is_cf7_page ) {
			wp_enqueue_style(
				'wpqrt-admin-style',
				WPQRT_PLUGIN_URL . 'assets/css/admin-style.css',
				[],
				WPQRT_VERSION
			);
			wp_enqueue_script(
				'wpqrt-admin-script',
				WPQRT_PLUGIN_URL . 'assets/js/admin-script.js',
				[],
				WPQRT_VERSION,
				true
			);
			if ( apply_filters( 'wpqrt_bugsink_enabled', true ) ) {
				wp_localize_script(
					'wpqrt-admin-script',
					'wpqrtErrorTracking',
					[
						'dsn'         => defined( 'WPQRT_BUGSINK_DSN' ) ? WPQRT_BUGSINK_DSN : '',
						'environment' => 'production',
						'release'     => WPQRT_VERSION,
						'pluginUrl'   => WPQRT_PLUGIN_URL,
					]
				);
			}
		}
	}

	public function add_panel( $panels ) {
		if ( current_user_can( 'wpcf7_edit_contact_forms' ) ) {
			$panels['wpqrt-panel'] = [
				'title'    => __( 'QR Tickets', 'darkaa-qr-tickets-check-in' ),
				'callback' => [ $this, 'render_panel' ],
			];
		}

		return $panels;
	}

	public function render_panel( $post ) {
		$form_key    = 'cf7:' . $post->id();
		$integration = WPQRT_Core::get_instance()->get_integration_by_slug( 'cf7' );
		$this->render_settings_layout( $form_key, $integration, $post->title(), 'wpcf7' );
	}

	public function add_settings_page() {
		add_menu_page(
			__( 'QR Tickets', 'darkaa-qr-tickets-check-in' ),
			__( 'QR Tickets', 'darkaa-qr-tickets-check-in' ),
			'manage_options',
			'wpqrt-settings',
			[ $this, 'render_settings_page' ],
			'dashicons-tickets-alt',
			80
		);
	}

	/**
	 * Handle side-effecting standalone form-page POST actions (Send Test Ticket,
	 * Disconnect & Start Fresh) via Post/Redirect/Get so page reloads never
	 * duplicate test attendees or re-run resets.
	 */
	public function handle_form_page_actions() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! isset( $_GET['page'], $_GET['form'] ) || 'wpqrt-settings' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$is_test   = isset( $_POST['wpqrt_test_ticket_nonce'] );
		$is_unlink = isset( $_POST['wpqrt_unlink_event_nonce'] );
		if ( ! $is_test && ! $is_unlink ) {
			return;
		}

		$form_key = sanitize_text_field( wp_unslash( $_GET['form'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$parts    = explode( ':', $form_key );
		if ( count( $parts ) !== 2 ) {
			return;
		}
		list( $slug, $form_id ) = $parts;
		$integration = WPQRT_Core::get_instance()->get_integration_by_slug( $slug );
		if ( ! $integration ) {
			return;
		}

		$flash = null;
		if ( $is_test && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpqrt_test_ticket_nonce'] ) ), 'wpqrt_test_ticket_action_' . $form_key ) ) {
			$flash = [
				'type'   => 'test_ticket',
				'result' => $this->run_test_ticket_action( $form_key, $integration, $form_id ),
			];
		} elseif ( $is_unlink && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpqrt_unlink_event_nonce'] ) ), 'wpqrt_unlink_event_action_' . $form_key ) ) {
			$flash = [
				'type' => 'unlinked',
				'ok'   => $this->unlink_form_event_action( $form_key ),
			];
		}

		if ( null === $flash ) {
			return;
		}

		set_transient( $this->flash_transient_key( $form_key ), $flash, 60 );
		$redirect_url = add_query_arg(
			[
				'page' => 'wpqrt-settings',
				'form' => $form_key,
			],
			admin_url( 'admin.php' )
		);
		if ( function_exists( 'wp_safe_redirect' ) ) {
			wp_safe_redirect( $redirect_url );
			exit;
		}
	}

	private function flash_transient_key( $form_key ) {
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'wpqrt_flash_' . $uid . '_' . substr( md5( (string) $form_key ), 0, 12 );
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this setup.', 'darkaa-qr-tickets-check-in' ) );
		}

		$form_key = isset( $_GET['form'] ) ? sanitize_text_field( wp_unslash( $_GET['form'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $form_key ) {
			$this->render_form_page( $form_key );
		} else {
			$this->render_overview_page();
		}
	}

	private function render_overview_page() {
		$api_key            = trim( (string) get_option( 'wpqrt_cf7_api_key', '' ) );
		$key_status         = get_option( 'wpqrt_api_key_status', [] );
		$key_status         = is_array( $key_status ) ? $key_status : [];
		$key_state          = isset( $key_status['state'] ) ? (string) $key_status['state'] : '';
		$key_request_result = null;
		$key_request_email  = get_option( 'admin_email', '' );

		if (
			current_user_can( 'manage_options' )
			&& isset( $_POST['wpqrt_key_request_nonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpqrt_key_request_nonce'] ) ), 'wpqrt_request_key' )
		) {
			$key_request_email  = isset( $_POST['wpqrt_key_request_email'] ) ? sanitize_email( wp_unslash( $_POST['wpqrt_key_request_email'] ) ) : '';
			$key_request_result = $this->request_partner_key( $key_request_email );
		}

		// Determine connection badge state (consistent with diagnostics).
		if ( '' === $api_key ) {
			$badge_class    = 'wpqrt-status-disconnected';
			$badge_label    = __( 'No API Key', 'darkaa-qr-tickets-check-in' );
			$is_connected   = false;
			$has_usable_key = false;
		} elseif ( 'invalid' === $key_state ) {
			$badge_class    = 'wpqrt-status-disconnected';
			$badge_label    = __( 'Invalid API Key', 'darkaa-qr-tickets-check-in' );
			$is_connected   = false;
			$has_usable_key = false;
		} elseif ( 'valid' === $key_state ) {
			$badge_class    = 'wpqrt-status-connected';
			$badge_label    = __( 'Connected', 'darkaa-qr-tickets-check-in' );
			$is_connected   = true;
			$has_usable_key = true;
		} else {
			// Either 'unverified' or a legacy key saved before verification existed.
			$badge_class    = 'wpqrt-status-pending';
			$badge_label    = __( 'Not Yet Verified', 'darkaa-qr-tickets-check-in' );
			$is_connected   = false;
			$has_usable_key = true;
		}

		$credentials_open  = ! $is_connected || null !== $this->last_global_save_result || null !== $key_request_result;
		$all_submit_errors = get_option( 'wpqrt_submit_errors', [] );
		if ( ! is_array( $all_submit_errors ) ) {
			$all_submit_errors = [];
		}
		$all_stats = get_option( 'wpqrt_form_stats', [] );
		if ( ! is_array( $all_stats ) ) {
			$all_stats = [];
		}
		?>
		<div class="wrap wpqrt-admin-wrap">
			<?php if ( null !== $this->last_global_save_result ) : ?>
				<?php
				$save_type   = $this->last_global_save_result['type'];
				$alert_class = 'success' === $save_type
					? 'wpqrt-alert-success'
					: ( 'warning' === $save_type ? 'wpqrt-alert-warning' : 'wpqrt-alert-error' );
				?>
				<div class="wpqrt-alert <?php echo esc_attr( $alert_class ); ?>">
					<div class="wpqrt-alert-content">
						<strong><?php echo esc_html( $this->last_global_save_result['title'] ); ?></strong>
						<p><?php echo esc_html( $this->last_global_save_result['message'] ); ?></p>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( $key_request_result ) : ?>
				<div class="wpqrt-alert <?php echo ! empty( $key_request_result['success'] ) ? 'wpqrt-alert-success' : 'wpqrt-alert-error'; ?>">
					<div class="wpqrt-alert-content">
						<strong><?php echo ! empty( $key_request_result['success'] ) ? esc_html__( 'Check your email for the API key.', 'darkaa-qr-tickets-check-in' ) : esc_html__( 'Could not request an API key.', 'darkaa-qr-tickets-check-in' ); ?></strong>
						<p><?php echo esc_html( $key_request_result['message'] ); ?></p>
					</div>
				</div>
			<?php endif; ?>

			<div class="wpqrt-header">
				<div class="wpqrt-header-title">
					<div class="wpqrt-logo">
						<svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
							<path d="M4 4.5A2.5 2.5 0 0 1 6.5 2h11A2.5 2.5 0 0 1 20 4.5v15a2.5 2.5 0 0 1-2.5 2.5h-11A2.5 2.5 0 0 1 4 19.5v-15ZM6.5 3.5a1 1 0 0 0-1 1v5.05a2.5 2.5 0 0 1 0 4.9v5.05a1 1 0 0 0 1 1h11a1 1 0 0 0 1-1v-5.05a2.5 2.5 0 0 1 0-4.9V4.5a1 1 0 0 0-1-1h-11Z" fill="none" />
							<path d="M9 7h2v2H9z" fill="currentColor" />
							<path d="M13 7h2v2h-2z" fill="currentColor" />
							<path d="M9 11h2v2H9z" fill="currentColor" />
							<path d="M13 11h1v1h-1zM14 12h1v1h-1z" fill="currentColor" />
						</svg>
					</div>
					<div class="wpqrt-brand-text">
						<h1><?php esc_html_e( 'Darkaa QR Tickets Check-In', 'darkaa-qr-tickets-check-in' ); ?></h1>
						<p><?php esc_html_e( 'Create QR tickets and check-in links from your WordPress forms', 'darkaa-qr-tickets-check-in' ); ?></p>
					</div>
				</div>
				<div class="wpqrt-header-badge">
					<span class="wpqrt-status <?php echo esc_attr( $badge_class ); ?>">
						<?php echo esc_html( $badge_label ); ?>
					</span>
				</div>
			</div>

			<details class="wpqrt-card wpqrt-card-no-top-radius wpqrt-details-card" <?php echo $credentials_open ? 'open' : ''; ?>>
				<summary>
					<span>
						<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" style="width:18px;height:18px;vertical-align:middle;margin-right:8px;color:var(--wpqrt-primary);">
							<path stroke-linecap="round" stroke-linejoin="round" d="M15.75 5.25a3 3 0 0 1 3 3m3 0a6 6 0 0 1-7.029 5.912c-.563-.097-1.159.026-1.563.43L10.5 17.25H8.25v2.25H6v2.25H2.25v-2.818c0-.597.237-1.17.659-1.591l6.499-6.499c.404-.404.527-1 .43-1.563A6 6 0 1 1 21.75 8.25Z" />
						</svg>
						<?php esc_html_e( 'Trak API Connection', 'darkaa-qr-tickets-check-in' ); ?>
					</span>
					<span class="wpqrt-details-summary-hint">
						<?php
						if ( $is_connected ) {
							esc_html_e( 'Connected - click to change key', 'darkaa-qr-tickets-check-in' );
						} elseif ( $has_usable_key ) {
							esc_html_e( 'Click Save & Verify to confirm key', 'darkaa-qr-tickets-check-in' );
						} else {
							esc_html_e( 'Setup required', 'darkaa-qr-tickets-check-in' );
						}
						?>
					</span>
				</summary>

				<div class="wpqrt-details-body">
					<div class="wpqrt-guide-box">
						<h4 style="margin-top:0;">
							<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" style="width:16px;height:16px;color:var(--wpqrt-primary);vertical-align:middle;margin-right:6px;"><path stroke-linecap="round" stroke-linejoin="round" d="M9.879 7.519c1.171-1.025 3.071-1.025 4.242 0 1.172 1.025 1.172 2.687 0 3.712-.203.179-.43.326-.67.442-.745.361-1.45.999-1.45 1.827v.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 5.25h.008v.008H12v-.008Z" /></svg>
							<?php esc_html_e( 'How to get started:', 'darkaa-qr-tickets-check-in' ); ?>
						</h4>
						<ol class="wpqrt-guide-steps">
							<li><?php esc_html_e( 'Enter your email and request a free Trak API key.', 'darkaa-qr-tickets-check-in' ); ?></li>
							<li><?php esc_html_e( 'Open the email from Trak and copy the API key.', 'darkaa-qr-tickets-check-in' ); ?></li>
							<li><?php esc_html_e( 'Paste the API key below and click Save & Verify Key.', 'darkaa-qr-tickets-check-in' ); ?></li>
							<li><?php esc_html_e( 'Pick a form below to turn on QR tickets.', 'darkaa-qr-tickets-check-in' ); ?></li>
						</ol>
					</div>

					<form method="post" style="margin-bottom: 28px;">
						<?php wp_nonce_field( 'wpqrt_request_key', 'wpqrt_key_request_nonce' ); ?>

						<div class="wpqrt-form-group">
							<label for="wpqrt-key-request-email"><?php esc_html_e( 'Email for your API key', 'darkaa-qr-tickets-check-in' ); ?></label>
							<input type="email" id="wpqrt-key-request-email" name="wpqrt_key_request_email" class="wpqrt-input-text regular-text" value="<?php echo esc_attr( $key_request_email ); ?>" placeholder="<?php esc_attr_e( 'you@example.com', 'darkaa-qr-tickets-check-in' ); ?>" autocomplete="email">
						</div>

						<button type="submit" class="wpqrt-btn wpqrt-btn-secondary">
							<?php esc_html_e( 'Email me an API key', 'darkaa-qr-tickets-check-in' ); ?>
						</button>
					</form>

					<form method="post">
						<?php wp_nonce_field( 'wpqrt_save_global_settings', 'wpqrt_global_nonce' ); ?>

						<div class="wpqrt-form-group">
							<label for="wpqrt-api-key"><?php esc_html_e( 'Trak API Key', 'darkaa-qr-tickets-check-in' ); ?></label>
							<div class="wpqrt-input-wrapper">
								<input type="password" id="wpqrt-api-key" name="wpqrt_api_key" class="wpqrt-input-text regular-text" value="<?php echo esc_attr( $api_key ); ?>" placeholder="<?php esc_attr_e( 'Paste your Trak API key...', 'darkaa-qr-tickets-check-in' ); ?>" autocomplete="off">
								<button type="button" class="wpqrt-password-toggle" data-toggle="wpqrt-api-key" aria-label="<?php esc_attr_e( 'Toggle API key visibility', 'darkaa-qr-tickets-check-in' ); ?>">
									<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 0 1 0-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" /></svg>
								</button>
							</div>
						</div>

						<div style="margin-top: 20px;">
							<button type="submit" class="wpqrt-btn wpqrt-btn-primary">
								<?php esc_html_e( 'Save & Verify Key', 'darkaa-qr-tickets-check-in' ); ?>
							</button>
						</div>
					</form>
				</div>
			</details>

			<div class="wpqrt-card">
				<h2 class="wpqrt-card-title" style="margin-top: 0;">
					<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" style="width:20px;height:20px;vertical-align:middle;margin-right:8px;">
						<path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5.586a1 1 0 0 1 .707.293l5.414 5.414a1 1 0 0 1 .293.707V19a2 2 0 0 1-2 2Z" />
					</svg>
					<?php esc_html_e( 'Your Forms', 'darkaa-qr-tickets-check-in' ); ?>
				</h2>

				<?php
				$any_active   = false;
				$integrations = WPQRT_Core::get_instance()->get_integrations();
				foreach ( $integrations as $integration ) {
					if ( ! $integration->is_available() ) {
						continue;
					}
					$any_active = true;
					$forms      = $integration->list_forms();
					$form_count = count( $forms );
					?>
					<div style="background: #f6f7f7; padding: 14px 20px; border: 1px solid var(--wpqrt-border-color); border-bottom: none; display: flex; justify-content: space-between; align-items: center; margin-top: 20px;">
						<span style="font-weight: 700; font-size: 15px; color: var(--wpqrt-text-dark);"><?php echo esc_html( $integration->label() ); ?></span>
						<span class="wpqrt-status wpqrt-status-pending" style="padding: 4px 10px; font-size: 11px;">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of forms found */
									_n( '%d form found', '%d forms found', $form_count, 'darkaa-qr-tickets-check-in' ),
									$form_count
								)
							);
							?>
						</span>
					</div>
					<?php if ( empty( $forms ) ) : ?>
						<div style="padding: 24px; text-align: center; border: 1px solid var(--wpqrt-border-color);">
							<p class="description" style="margin: 0; font-size: 13px;">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: form plugin name */
										__( 'No forms found yet in %s.', 'darkaa-qr-tickets-check-in' ),
										$integration->label()
									)
								);
								?>
							</p>
						</div>
						<?php continue; ?>
					<?php endif; ?>

					<table class="wpqrt-table" style="width:100%; border-collapse: collapse; border: 1px solid var(--wpqrt-border-color); margin-bottom: 20px;">
						<thead>
							<tr style="background:#ffffff; border-bottom:1px solid var(--wpqrt-border-color);">
								<th style="padding:12px; text-align:left; font-size:12px; text-transform:uppercase; color:var(--wpqrt-text-muted);"><?php esc_html_e( 'Form Name', 'darkaa-qr-tickets-check-in' ); ?></th>
								<th style="padding:12px; text-align:left; font-size:12px; text-transform:uppercase; color:var(--wpqrt-text-muted); width: 170px;"><?php esc_html_e( 'Status', 'darkaa-qr-tickets-check-in' ); ?></th>
								<th style="padding:12px; text-align:right; font-size:12px; text-transform:uppercase; color:var(--wpqrt-text-muted);"><?php esc_html_e( 'Actions', 'darkaa-qr-tickets-check-in' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $forms as $form ) : ?>
								<?php
								$form_key   = $integration->form_key( $form['id'] );
								$settings   = WPQRT_Settings::get_form_settings( $form_key );
								$form_error = isset( $all_submit_errors[ $form_key ] ) ? $all_submit_errors[ $form_key ] : '';
								$form_stats = isset( $all_stats[ $form_key ] ) && is_array( $all_stats[ $form_key ] ) ? $all_stats[ $form_key ] : [];
								$urls       = ! empty( $settings['urls'] ) && is_array( $settings['urls'] ) ? $settings['urls'] : [];
								$total_tix  = ! empty( $form_stats['total_created'] ) ? (int) $form_stats['total_created'] : 0;

								if ( empty( $settings ) || empty( $settings['enabled'] ) ) {
									$st_class = 'wpqrt-status-disconnected';
									$st_label = __( 'Off', 'darkaa-qr-tickets-check-in' );
									$st_title = __( 'QR tickets are not enabled for this form', 'darkaa-qr-tickets-check-in' );
								} elseif ( ! $has_usable_key ) {
									$st_class = 'wpqrt-status-disconnected';
									$st_label = __( 'Needs API Key', 'darkaa-qr-tickets-check-in' );
									$st_title = __( 'Add a valid Trak API key above so this form can create tickets', 'darkaa-qr-tickets-check-in' );
								} elseif ( ! empty( $settings['last_error'] ) ) {
									$st_class = 'wpqrt-status-disconnected';
									$st_label = __( 'Setup Error', 'darkaa-qr-tickets-check-in' );
									$st_title = (string) $settings['last_error'];
								} elseif ( ! empty( $form_error ) ) {
									$failure_count = is_array( $form_error ) && ! empty( $form_error['count'] ) ? (int) $form_error['count'] : 0;
									$st_class      = 'wpqrt-status-disconnected';
									$st_label      = $failure_count
										? sprintf( /* translators: %d: failure count */ __( 'Error (%d)', 'darkaa-qr-tickets-check-in' ), $failure_count )
										: __( 'Error', 'darkaa-qr-tickets-check-in' );
									$st_title      = is_array( $form_error ) && ! empty( $form_error['message'] )
										? (string) $form_error['message']
										: __( 'Recent ticket creation failures detected', 'darkaa-qr-tickets-check-in' );
								} elseif ( empty( $settings['event_key'] ) ) {
									$st_class = 'wpqrt-status-pending';
									$st_label = __( 'Needs Save', 'darkaa-qr-tickets-check-in' );
									$st_title = __( 'Open settings and click Save to connect this form to Trak', 'darkaa-qr-tickets-check-in' );
								} else {
									$last_success = ! empty( $form_stats['last_success'] ) ? (int) $form_stats['last_success'] : 0;
									$st_class     = 'wpqrt-status-connected';
									if ( $last_success && ( time() - $last_success ) <= DAY_IN_SECONDS ) {
										$st_label = $total_tix > 0
											? sprintf( /* translators: %d: ticket count */ __( 'Active (%d)', 'darkaa-qr-tickets-check-in' ), $total_tix )
											: __( 'Active', 'darkaa-qr-tickets-check-in' );
										$st_title = __( 'Tickets created recently', 'darkaa-qr-tickets-check-in' );
									} else {
										$st_label = $total_tix > 0
											? sprintf( /* translators: %d: ticket count */ __( 'Ready (%d)', 'darkaa-qr-tickets-check-in' ), $total_tix )
											: __( 'Ready', 'darkaa-qr-tickets-check-in' );
										$st_title = __( 'Connected to Trak and ready for registrations', 'darkaa-qr-tickets-check-in' );
									}
								}

								$url          = add_query_arg( [ 'page' => 'wpqrt-settings', 'form' => $form_key ], admin_url( 'admin.php' ) );
								$display_name = ! empty( $form['title'] )
									? $form['title']
									: sprintf( /* translators: %s: form ID */ __( 'Form %s', 'darkaa-qr-tickets-check-in' ), $form['id'] );
								?>
								<tr style="border-bottom: 1px solid var(--wpqrt-border-color);">
									<td style="padding:12px; font-weight: 500; font-size: 13.5px;"><?php echo esc_html( $display_name ); ?></td>
									<td>
										<span class="wpqrt-status <?php echo esc_attr( $st_class ); ?>" style="padding: 3px 8px; font-size:11px;" title="<?php echo esc_attr( $st_title ); ?>">
											<?php echo esc_html( $st_label ); ?>
										</span>
									</td>
									<td style="padding:12px; text-align: right;">
										<div class="wpqrt-row-actions">
											<?php if ( ! empty( $settings['enabled'] ) && ! empty( $urls['checkIn'] ) ) : ?>
												<a class="wpqrt-btn wpqrt-btn-secondary wpqrt-btn-sm" href="<?php echo esc_url( $urls['checkIn'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Check-In', 'darkaa-qr-tickets-check-in' ); ?></a>
											<?php endif; ?>
											<?php if ( ! empty( $settings['enabled'] ) && ! empty( $urls['allReport'] ) ) : ?>
												<a class="wpqrt-btn wpqrt-btn-secondary wpqrt-btn-sm" href="<?php echo esc_url( $urls['allReport'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Attendees', 'darkaa-qr-tickets-check-in' ); ?></a>
											<?php endif; ?>
											<a class="wpqrt-btn wpqrt-btn-secondary wpqrt-btn-sm" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Configure', 'darkaa-qr-tickets-check-in' ); ?></a>
										</div>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php } ?>

				<?php if ( ! $any_active ) : ?>
					<div style="padding: 32px; text-align: center;">
						<h3 style="margin: 0 0 8px 0; font-size:16px;"><?php esc_html_e( 'No supported form plugins are active', 'darkaa-qr-tickets-check-in' ); ?></h3>
						<p style="margin: 0 auto; color: var(--wpqrt-text-muted); font-size:13.5px; max-width: 500px;"><?php esc_html_e( 'Activate Contact Form 7, WPForms, Fluent Forms, Forminator, Formidable Forms, or Ninja Forms to begin.', 'darkaa-qr-tickets-check-in' ); ?></p>
					</div>
				<?php endif; ?>
			</div>

			<?php $this->render_diagnostics_card(); ?>
		</div>
		<?php
	}

	private function render_form_page( $form_key ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this setup.', 'darkaa-qr-tickets-check-in' ) );
		}

		$parts = explode( ':', $form_key );
		if ( count( $parts ) !== 2 ) {
			wp_die( esc_html__( 'Invalid form key format.', 'darkaa-qr-tickets-check-in' ) );
		}
		list( $slug, $form_id ) = $parts;

		$integration = WPQRT_Core::get_instance()->get_integration_by_slug( $slug );
		if ( ! $integration ) {
			wp_die( esc_html__( 'Form integration not found.', 'darkaa-qr-tickets-check-in' ) );
		}

		$form_title = '';
		foreach ( $integration->list_forms() as $form ) {
			if ( (string) $form['id'] === (string) $form_id ) {
				$form_title = $form['title'];
				break;
			}
		}
		if ( ! $form_title ) {
			$form_title = sprintf( /* translators: %s: form ID */ __( 'Form %s', 'darkaa-qr-tickets-check-in' ), $form_id );
		}

		$saved_success    = false;
		$test_result      = null;
		$unlinked_success = false;

		if (
			isset( $_POST['wpqrt_save_form_nonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpqrt_save_form_nonce'] ) ), 'wpqrt_save_form_action_' . $form_key )
		) {
			$raw_input = [];
			if ( isset( $_POST['wpqrt'] ) && is_array( $_POST['wpqrt'] ) ) {
				$raw_input = wp_unslash( $_POST['wpqrt'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
			$input         = map_deep( $raw_input, 'sanitize_text_field' );
			$saved_success = $this->save_form_settings_action( $form_key, $input );
		}

		// Consume PRG flash from Send Test Ticket or Disconnect & Start Fresh.
		$flash_key = $this->flash_transient_key( $form_key );
		$flash     = get_transient( $flash_key );
		if ( is_array( $flash ) ) {
			delete_transient( $flash_key );
			if ( 'test_ticket' === ( $flash['type'] ?? '' ) && is_array( $flash['result'] ?? null ) ) {
				$test_result = $flash['result'];
			} elseif ( 'unlinked' === ( $flash['type'] ?? '' ) && ! empty( $flash['ok'] ) ) {
				$unlinked_success = true;
			}
		}

		$settings  = WPQRT_Settings::get_form_settings( $form_key );
		$event_key = ! empty( $settings['event_key'] ) ? $settings['event_key'] : '';
		?>
		<div class="wrap wpqrt-admin-wrap">
			<div style="margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center;">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpqrt-settings' ) ); ?>" class="wpqrt-btn wpqrt-btn-secondary" style="height:36px; padding:0 16px;">
					&larr; <?php esc_html_e( 'Back to Overview', 'darkaa-qr-tickets-check-in' ); ?>
				</a>
				<h3 style="margin: 0; color: var(--wpqrt-text-muted); font-weight: 500; font-size:14px;">
					<?php echo esc_html( $integration->label() ); ?> / <strong><?php echo esc_html( $form_title ); ?></strong>
				</h3>
			</div>

			<?php if ( $saved_success ) : ?>
				<div class="wpqrt-alert wpqrt-alert-success">
					<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor">
						<path fill-rule="evenodd" d="M2.25 12c0-5.385 4.365-9.75 9.75-9.75s9.75 4.365 9.75 9.75-4.365 9.75-9.75 9.75S2.25 17.385 2.25 12Zm13.36-1.814a.75.75 0 1 0-1.22-.872l-3.236 4.53L9.53 12.22a.75.75 0 0 0-1.06 1.06l2.25 2.25a.75.75 0 0 0 1.14-.094l3.74-5.249Z" clip-rule="evenodd" />
					</svg>
					<div class="wpqrt-alert-content">
						<strong><?php esc_html_e( 'Form settings saved!', 'darkaa-qr-tickets-check-in' ); ?></strong>
						<p><?php esc_html_e( 'Your QR ticket setup has been updated.', 'darkaa-qr-tickets-check-in' ); ?></p>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( $unlinked_success ) : ?>
				<div class="wpqrt-alert wpqrt-alert-info">
					<div class="wpqrt-alert-content">
						<strong><?php esc_html_e( 'Disconnected from the previous Trak event.', 'darkaa-qr-tickets-check-in' ); ?></strong>
						<p><?php esc_html_e( 'Your past attendees remain safe in Trak. Turn on QR tickets and click Save Form Setup whenever you are ready to create a fresh event.', 'darkaa-qr-tickets-check-in' ); ?></p>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( null !== $test_result ) : ?>
				<?php
				$test_alert_class = ! empty( $test_result['ok'] )
					? 'wpqrt-alert-success'
					: ( ! empty( $test_result['warning'] ) ? 'wpqrt-alert-warning' : 'wpqrt-alert-error' );
				?>
				<div class="wpqrt-alert <?php echo esc_attr( $test_alert_class ); ?>">
					<div class="wpqrt-alert-content">
						<strong><?php echo esc_html( $test_result['title'] ); ?></strong>
						<?php if ( ! empty( $test_result['steps'] ) ) : ?>
							<ul style="margin: 6px 0 0 18px; list-style: disc;">
								<?php foreach ( $test_result['steps'] as $step ) : ?>
									<li><?php echo esc_html( $step ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<?php if ( ! empty( $test_result['pdf_url'] ) ) : ?>
							<p style="margin-top: 8px;">
								<a href="<?php echo esc_url( $test_result['pdf_url'] ); ?>" target="_blank" rel="noopener noreferrer"><strong><?php esc_html_e( 'Open generated test ticket PDF', 'darkaa-qr-tickets-check-in' ); ?> &rarr;</strong></a>
							</p>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( 'wpqrt_save_form_action_' . $form_key, 'wpqrt_save_form_nonce' ); ?>
				<?php $this->render_settings_layout( $form_key, $integration, $form_title, 'wpqrt' ); ?>

				<div style="margin-top: 24px; display: flex; justify-content: flex-end;">
					<button type="submit" class="wpqrt-btn wpqrt-btn-primary" style="height:44px; padding:0 32px;">
						<?php esc_html_e( 'Save Form Setup', 'darkaa-qr-tickets-check-in' ); ?>
					</button>
				</div>
			</form>

			<?php if ( $event_key ) : ?>
				<!-- Standalone un-nested form referenced by the sidebar Send Test Ticket button -->
				<form id="wpqrt-test-ticket-form" method="post" style="display:none;">
					<?php wp_nonce_field( 'wpqrt_test_ticket_action_' . $form_key, 'wpqrt_test_ticket_nonce' ); ?>
				</form>

				<details class="wpqrt-card wpqrt-details-card" style="margin-top: 24px;">
					<summary>
						<span><?php esc_html_e( 'Start Fresh with a New Trak Event', 'darkaa-qr-tickets-check-in' ); ?></span>
						<span class="wpqrt-details-summary-hint"><?php esc_html_e( 'For reusing this form on a new event', 'darkaa-qr-tickets-check-in' ); ?></span>
					</summary>
					<div class="wpqrt-details-body">
						<p style="margin-top: 0; font-size: 13px; color: var(--wpqrt-text-muted);">
							<?php esc_html_e( 'Disconnect this form from its current Trak event so you can start a brand-new event (for example, next year\'s edition) with a clean attendee list. Past attendees stay untouched in Trak.', 'darkaa-qr-tickets-check-in' ); ?>
						</p>
						<form method="post">
							<?php wp_nonce_field( 'wpqrt_unlink_event_action_' . $form_key, 'wpqrt_unlink_event_nonce' ); ?>
							<button
								type="submit"
								class="wpqrt-btn wpqrt-btn-danger wpqrt-btn-sm"
								data-wpqrt-confirm="<?php echo esc_attr__( 'Disconnect this form from its current Trak event? Your existing attendees stay safe in Trak, and the next time you enable and save this form it will create a brand-new event.', 'darkaa-qr-tickets-check-in' ); ?>"
							>
								<?php esc_html_e( 'Disconnect & Start Fresh', 'darkaa-qr-tickets-check-in' ); ?>
							</button>
						</form>
					</div>
				</details>
			<?php endif; ?>

			<?php $this->render_diagnostics_card( $form_key ); ?>
		</div>
		<?php
	}

	private function render_settings_layout( $form_key, $integration, $form_title, $context = 'wpcf7' ) {
		$field_prefix      = ( 'wpcf7' === $context ) ? 'wpqrt-cf7' : 'wpqrt';
		$save_button_label = ( 'wpcf7' === $context )
			? __( 'Save', 'darkaa-qr-tickets-check-in' )
			: __( 'Save Form Setup', 'darkaa-qr-tickets-check-in' );

		$settings          = WPQRT_Settings::get_form_settings( $form_key );
		$is_new_form       = empty( $settings );
		$enabled           = ! empty( $settings['enabled'] );
		$title             = ! empty( $settings['title'] ) ? $settings['title'] : $form_title;
		$send_pdf          = $is_new_form ? true : ! empty( $settings['send_pdf'] );
		$title_format      = ! empty( $settings['title_format'] ) ? $settings['title_format'] : '';
		$create_when_field = ! empty( $settings['create_when_field'] ) ? $settings['create_when_field'] : '';
		$create_when_value = ! empty( $settings['create_when_value'] ) ? $settings['create_when_value'] : '';

		$form_id     = explode( ':', $form_key, 2 )[1] ?? '';
		$form_fields = $integration->get_form_fields( $form_id );
		$field_names = array_column( $form_fields, 'name' );

		if ( array_key_exists( 'email_field', $settings ) ) {
			$email_field = (string) $settings['email_field'];
		} else {
			$email_field = self::detect_default_email_field( $form_fields );
		}

		if ( empty( $title_format ) ) {
			$names = array_slice( $field_names, 0, 2 );
			if ( empty( $names ) ) {
				$title_format = $email_field ? '{' . $email_field . '}' : '{Email}';
			} else {
				$title_format = implode( ' ', array_map( function ( $name ) {
					return '{' . $name . '}';
				}, $names ) );
			}
		}

		$event_key       = ! empty( $settings['event_key'] ) ? $settings['event_key'] : '';
		$last_error      = ! empty( $settings['last_error'] ) ? $settings['last_error'] : '';
		$last_error_kind = ! empty( $settings['last_error_kind'] ) ? (string) $settings['last_error_kind'] : '';

		$all_submit_errors = get_option( 'wpqrt_submit_errors', [] );
		if ( ! is_array( $all_submit_errors ) ) {
			$all_submit_errors = [];
		}
		$raw_submit_error  = isset( $all_submit_errors[ $form_key ] ) ? $all_submit_errors[ $form_key ] : '';
		$last_submit_error = is_array( $raw_submit_error ) && ! empty( $raw_submit_error['message'] )
			? $raw_submit_error['message']
			: ( is_string( $raw_submit_error ) ? $raw_submit_error : '' );
		$urls       = ! empty( $settings['urls'] ) && is_array( $settings['urls'] ) ? $settings['urls'] : [];
		$api_key    = trim( (string) get_option( 'wpqrt_cf7_api_key', '' ) );
		$key_status = get_option( 'wpqrt_api_key_status', [] );
		$key_state  = is_array( $key_status ) && ! empty( $key_status['state'] ) ? (string) $key_status['state'] : '';

		$field_tags_json = wp_json_encode( array_map( function( $n ) {
			return '{' . $n . '}';
		}, $field_names ) );

		$field_values = [];
		foreach ( $form_fields as $f ) {
			if ( ! empty( $f['values'] ) && is_array( $f['values'] ) ) {
				$field_values[ $f['name'] ] = array_values( $f['values'] );
			}
		}

		wp_localize_script( 'wpqrt-admin-script', 'wpqrtFormFields', [
			'names'  => $field_names,
			'tags'   => json_decode( (string) $field_tags_json, true ),
			'values' => $field_values,
		] );

		$last_skipped                 = $create_when_field !== '' ? get_option( 'wpqrt_last_skipped_' . $form_key, [] ) : [];
		$last_skipped                 = is_array( $last_skipped ) ? $last_skipped : [];
		$email_field_is_current       = '' === $email_field || in_array( $email_field, $field_names, true );
		$create_when_field_is_current = '' === $create_when_field || in_array( $create_when_field, $field_names, true );
		$duplicate_field_names        = array_keys( array_filter( array_count_values( $field_names ), function( $count ) {
			return $count > 1;
		} ) );
		$activity_log                 = WPQRT_Submission_Handler::get_activity_log( $form_key );
		$stats_all                    = get_option( 'wpqrt_form_stats', [] );
		$total_created                = is_array( $stats_all ) && ! empty( $stats_all[ $form_key ]['total_created'] )
			? (int) $stats_all[ $form_key ]['total_created']
			: 0;
		$admin_email                  = (string) get_option( 'admin_email', '' );
		?>
		<div class="wpcdt-cf7-panel-container">
			<?php if ( 'wpcf7' === $context ) : ?>
				<?php wp_nonce_field( 'wpqrt_cf7_save_settings', 'wpqrt_cf7_nonce' ); ?>
			<?php endif; ?>
			<h2><?php esc_html_e( 'QR Tickets Setup', 'darkaa-qr-tickets-check-in' ); ?></h2>
			<p class="intro-desc"><?php esc_html_e( 'Turn form submissions into scannable QR code tickets and attach the PDF ticket to your form\'s confirmation email.', 'darkaa-qr-tickets-check-in' ); ?></p>

			<?php if ( '' === $api_key || 'invalid' === $key_state ) : ?>
				<div class="wpqrt-alert wpqrt-alert-error">
					<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:20px;height:20px;vertical-align:middle;margin-right:8px;">
						<path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
					</svg>
					<div class="wpqrt-alert-content">
						<strong>
							<?php
							if ( '' === $api_key ) {
								esc_html_e( 'Trak API Key is missing!', 'darkaa-qr-tickets-check-in' );
							} else {
								esc_html_e( 'Trak API Key is invalid!', 'darkaa-qr-tickets-check-in' );
							}
							?>
						</strong>
						<p><?php echo sprintf(
							wp_kses(
								/* translators: %s: URL to the QR Tickets Setup page. */
								__( 'Add a valid Trak API key before turning on tickets for this form. <a href="%s">Go to QR Tickets setup</a>.', 'darkaa-qr-tickets-check-in' ),
								[ 'a' => [ 'href' => [] ] ]
							),
							esc_url( admin_url( 'admin.php?page=wpqrt-settings' ) )
						); ?></p>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( $last_error ) : ?>
				<div class="wpqrt-alert wpqrt-alert-error">
					<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:20px;height:20px;vertical-align:middle;margin-right:8px;">
						<path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
					</svg>
					<div class="wpqrt-alert-content">
						<strong>
							<?php
							if ( 'validation' === $last_error_kind ) {
								esc_html_e( 'Settings Issue:', 'darkaa-qr-tickets-check-in' );
							} elseif ( ! empty( $event_key ) || 'update' === $last_error_kind ) {
								esc_html_e( 'Event Update Error:', 'darkaa-qr-tickets-check-in' );
							} else {
								esc_html_e( 'Event Creation Error:', 'darkaa-qr-tickets-check-in' );
							}
							?>
						</strong>
						<p><?php echo esc_html( $last_error ); ?></p>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( $last_submit_error ) : ?>
				<div class="wpqrt-alert wpqrt-alert-error">
					<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:20px;height:20px;vertical-align:middle;margin-right:8px;">
						<path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
					</svg>
					<div class="wpqrt-alert-content">
						<strong><?php esc_html_e( 'Last Ticket Submission Issue:', 'darkaa-qr-tickets-check-in' ); ?></strong>
						<p><?php echo esc_html( $last_submit_error ); ?></p>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $last_skipped ) ) : ?>
				<div class="wpqrt-alert wpqrt-alert-info">
					<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:20px;height:20px;vertical-align:middle;margin-right:8px;">
						<path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
					</svg>
					<div class="wpqrt-alert-content">
						<strong><?php esc_html_e( 'Last registration did not get a ticket', 'darkaa-qr-tickets-check-in' ); ?></strong>
						<p>
							<?php
							$skip_time = ! empty( $last_skipped['time'] ) ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last_skipped['time'] ) : '';
							if ( 'field_missing' === ( $last_skipped['reason'] ?? '' ) ) {
								printf(
									/* translators: 1: form field name, 2: date */
									esc_html__( 'The field "%1$s" was not part of the submission, so the ticket condition could not be checked (%2$s).', 'darkaa-qr-tickets-check-in' ),
									esc_html( $last_skipped['field'] ?? '' ),
									esc_html( $skip_time )
								);
							} else {
								printf(
									/* translators: 1: form field name, 2: received value, 3: expected value, 4: date */
									esc_html__( 'The field "%1$s" had "%2$s" instead of "%3$s" (%4$s).', 'darkaa-qr-tickets-check-in' ),
									esc_html( $last_skipped['field'] ?? '' ),
									esc_html( $last_skipped['received'] ?? '' ),
									esc_html( $last_skipped['expected'] ?? '' ),
									esc_html( $skip_time )
								);
							}
							?>
						</p>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( $enabled && empty( $event_key ) ) : ?>
				<div class="wpqrt-alert wpqrt-alert-info">
					<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:20px;height:20px;vertical-align:middle;margin-right:8px;">
						<path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
					</svg>
					<div class="wpqrt-alert-content">
						<strong><?php esc_html_e( 'Almost ready:', 'darkaa-qr-tickets-check-in' ); ?></strong>
						<p>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: save button label */
									__( 'Click %s to create this event in Trak.', 'darkaa-qr-tickets-check-in' ),
									$save_button_label
								)
							);
							?>
						</p>
					</div>
				</div>
			<?php endif; ?>

			<div class="wpqrt-editor-grid">
				<!-- Left Column: Main Settings Cards -->
				<div class="wpqrt-editor-left">

					<!-- Card 1: Integration Toggle & Details -->
					<div class="wpqrt-section-card">
						<h3 class="wpqrt-section-title" style="margin-top:0;">
							<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:18px;height:18px;vertical-align:middle;margin-right:6px;">
								<path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 0 0 2.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 0 0 1.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 0 0-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 0 0-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 0 0-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 0 0-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 0 0 1.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
								<path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z" />
							</svg>
							<?php esc_html_e( 'Event Settings', 'darkaa-qr-tickets-check-in' ); ?>
						</h3>

						<div class="wpqrt-form-group" style="margin-bottom: 24px;">
							<label class="wpqrt-switch-wrapper">
								<span class="wpqrt-switch-control">
									<input type="checkbox" id="wpqrt-enabled-toggle" name="<?php echo esc_attr( $field_prefix ); ?>[enabled]" value="1" <?php checked( $enabled ); ?> />
									<span class="wpqrt-switch-slider"></span>
								</span>
								<span class="wpqrt-switch-label-group">
									<span class="wpqrt-switch-title"><?php esc_html_e( 'Create QR tickets for this form', 'darkaa-qr-tickets-check-in' ); ?></span>
									<span class="wpqrt-switch-desc"><?php esc_html_e( 'Automatically create a QR code ticket whenever someone submits this form.', 'darkaa-qr-tickets-check-in' ); ?></span>
								</span>
							</label>
						</div>

						<div class="wpqrt-dim-when-disabled">
							<div class="wpqrt-fields-row">
								<div class="wpqrt-field">
									<label for="wpqrt-title"><?php esc_html_e( 'Event Name', 'darkaa-qr-tickets-check-in' ); ?></label>
									<input type="text" id="wpqrt-title" name="<?php echo esc_attr( $field_prefix ); ?>[title]" value="<?php echo esc_attr( $title ); ?>" placeholder="<?php esc_attr_e( 'e.g. Annual Conference 2026', 'darkaa-qr-tickets-check-in' ); ?>">
								</div>

								<div class="wpqrt-field">
									<label for="wpqrt-email-field"><?php esc_html_e( 'Attendee Email Field', 'darkaa-qr-tickets-check-in' ); ?></label>
									<select id="wpqrt-email-field" name="<?php echo esc_attr( $field_prefix ); ?>[email_field]">
										<option value="" <?php selected( $email_field, '' ); ?>><?php esc_html_e( '- Select a field -', 'darkaa-qr-tickets-check-in' ); ?></option>
										<?php if ( ! $email_field_is_current ) : ?>
											<option value="<?php echo esc_attr( $email_field ); ?>" selected><?php echo esc_html( sprintf( /* translators: %s: form field name that no longer exists */ __( '%s (no longer in this form)', 'darkaa-qr-tickets-check-in' ), $email_field ) ); ?></option>
										<?php endif; ?>
										<?php foreach ( $field_names as $name ) : ?>
											<option value="<?php echo esc_attr( $name ); ?>" <?php selected( $email_field, $name ); ?>><?php echo esc_html( $name ); ?></option>
										<?php endforeach; ?>
									</select>
									<span class="description"><?php esc_html_e( 'Pick the field that holds the attendee\'s email address.', 'darkaa-qr-tickets-check-in' ); ?></span>
								</div>
							</div>

							<div class="wpqrt-fields-row">
								<div class="wpqrt-field">
									<label for="wpqrt-create-when-field"><?php esc_html_e( 'Only Create Ticket When', 'darkaa-qr-tickets-check-in' ); ?></label>
									<select id="wpqrt-create-when-field" name="<?php echo esc_attr( $field_prefix ); ?>[create_when_field]">
										<option value="" <?php selected( $create_when_field, '' ); ?>><?php esc_html_e( '- Every submission (no condition) -', 'darkaa-qr-tickets-check-in' ); ?></option>
										<?php if ( ! $create_when_field_is_current ) : ?>
											<option value="<?php echo esc_attr( $create_when_field ); ?>" selected><?php echo esc_html( sprintf( /* translators: %s: form field name that no longer exists */ __( '%s (no longer in this form)', 'darkaa-qr-tickets-check-in' ), $create_when_field ) ); ?></option>
										<?php endif; ?>
										<?php foreach ( $field_names as $name ) : ?>
											<option value="<?php echo esc_attr( $name ); ?>" <?php selected( $create_when_field, $name ); ?>><?php echo esc_html( $name ); ?></option>
										<?php endforeach; ?>
									</select>
									<?php if ( ! empty( $duplicate_field_names ) ) : ?>
										<span class="description"><?php esc_html_e( 'Some field names appear more than once in this form. A condition on one of them only matches when every field with that name has the value.', 'darkaa-qr-tickets-check-in' ); ?></span>
									<?php endif; ?>
								</div>

								<div class="wpqrt-field">
									<label for="wpqrt-create-when-value"><?php esc_html_e( 'Equals This Value', 'darkaa-qr-tickets-check-in' ); ?></label>
									<input type="text" id="wpqrt-create-when-value" name="<?php echo esc_attr( $field_prefix ); ?>[create_when_value]" value="<?php echo esc_attr( $create_when_value ); ?>" placeholder="<?php esc_attr_e( 'e.g. Completed', 'darkaa-qr-tickets-check-in' ); ?>" list="wpqrt-create-when-values">
									<datalist id="wpqrt-create-when-values"></datalist>
									<span class="description"><?php esc_html_e( 'If the value does not match, no ticket or PDF is created. The form still sends its usual email. Type the value exactly as the form stores it, including capital letters.', 'darkaa-qr-tickets-check-in' ); ?></span>
								</div>
							</div>
						</div>
					</div>

					<!-- Card 2: Ticket Customizations -->
					<div class="wpqrt-section-card wpqrt-dim-when-disabled">
						<h3 class="wpqrt-section-title" style="margin-top:0;">
							<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:18px;height:18px;vertical-align:middle;margin-right:6px;">
								<path stroke-linecap="round" stroke-linejoin="round" d="M15 5v2m0 4v2m0 4v2M5 5a2 2 0 0 0-2 2v3a2 2 0 1 1 0 4v3a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-3a2 2 0 1 1 0-4V7a2 2 0 0 0-2-2H5z" />
							</svg>
							<?php esc_html_e( 'Ticket Caption & Email PDF', 'darkaa-qr-tickets-check-in' ); ?>
						</h3>

						<div class="wpqrt-field" style="margin-bottom: 24px;">
							<label for="wpqrt-title-format"><?php esc_html_e( 'Ticket Caption Format', 'darkaa-qr-tickets-check-in' ); ?></label>
							<input type="text" id="wpqrt-title-format" name="<?php echo esc_attr( $field_prefix ); ?>[title_format]" value="<?php echo esc_attr( $title_format ); ?>">
							<span class="description"><?php esc_html_e( 'Shown as the attendee\'s headline on the QR ticket. Click a field button below to insert it.', 'darkaa-qr-tickets-check-in' ); ?></span>
							<div class="wpqrt-caption-preview">
								<?php esc_html_e( 'Preview:', 'darkaa-qr-tickets-check-in' ); ?>
								<strong id="wpqrt-title-preview-text"><?php echo esc_html( $title_format ); ?></strong>
							</div>
							<div class="wpqrt-tags-picker">
								<?php foreach ( $field_names as $name ) : ?>
									<button type="button" class="button button-small wpqrt-insert-tag" data-tag="<?php echo esc_attr( '{' . $name . '}' ); ?>">
										<?php echo esc_html( $name ); ?>
									</button>
								<?php endforeach; ?>
							</div>
						</div>

						<div class="wpqrt-form-group" style="margin-bottom: 16px;">
							<label class="wpqrt-switch-wrapper">
								<span class="wpqrt-switch-control">
									<input type="checkbox" name="<?php echo esc_attr( $field_prefix ); ?>[send_pdf]" value="1" <?php checked( $send_pdf ); ?> />
									<span class="wpqrt-switch-slider"></span>
								</span>
								<span class="wpqrt-switch-label-group">
									<span class="wpqrt-switch-title"><?php esc_html_e( 'Attach ticket PDF to form emails', 'darkaa-qr-tickets-check-in' ); ?></span>
									<span class="wpqrt-switch-desc">
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: form plugin name, 2: form plugin name */
												__( '%1$s sends the confirmation email; this plugin attaches the QR ticket PDF to it. Make sure email notifications are turned on inside %2$s.', 'darkaa-qr-tickets-check-in' ),
												$integration->label(),
												$integration->label()
											)
										);
										?>
									</span>
								</span>
							</label>
						</div>
					</div>

					<!-- Card 3: Recent Activity -->
					<?php if ( ! empty( $activity_log ) || $event_key ) : ?>
						<div class="wpqrt-section-card">
							<h3 class="wpqrt-section-title" style="margin-top:0;">
								<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:18px;height:18px;vertical-align:middle;margin-right:6px;">
									<path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
								</svg>
								<?php esc_html_e( 'Recent Ticket Activity', 'darkaa-qr-tickets-check-in' ); ?>
							</h3>

							<?php if ( empty( $activity_log ) ) : ?>
								<p style="margin: 0; font-size: 13px; color: var(--wpqrt-text-muted);">
									<?php esc_html_e( 'No form submissions recorded yet. Once someone submits this form, you will see here whether the ticket was created, the PDF was downloaded, and your form plugin attached it to an email.', 'darkaa-qr-tickets-check-in' ); ?>
								</p>
							<?php else : ?>
								<ul class="wpqrt-activity-list">
									<?php foreach ( $activity_log as $entry ) : ?>
										<?php
										if ( ! is_array( $entry ) ) {
											continue;
										}
										$a_status = $entry['status'] ?? 'created';
										$a_pdf    = $entry['pdf_status'] ?? 'off';
										$a_bytes  = (int) ( $entry['pdf_bytes'] ?? 0 );
										$a_mails  = (int) ( $entry['mail_attached'] ?? 0 );
										$a_detail = (string) ( $entry['detail'] ?? '' );
										$a_time   = ! empty( $entry['time'] )
											? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['time'] )
											: '';

										if ( 'created' === $a_status ) {
											$pill_class = ( 'failed' === $a_pdf ) ? 'wpqrt-status-pending' : 'wpqrt-status-connected';
											$pill_text  = __( 'Ticket created', 'darkaa-qr-tickets-check-in' );
										} elseif ( 'skipped' === $a_status ) {
											$pill_class = 'wpqrt-status-pending';
											$pill_text  = __( 'Skipped', 'darkaa-qr-tickets-check-in' );
										} else {
											$pill_class = 'wpqrt-status-disconnected';
											$pill_text  = __( 'Failed', 'darkaa-qr-tickets-check-in' );
										}
										?>
										<li class="wpqrt-activity-item">
											<div class="wpqrt-activity-head">
												<span class="wpqrt-status <?php echo esc_attr( $pill_class ); ?>" style="padding: 2px 8px; font-size: 11px;">
													<?php echo esc_html( $pill_text ); ?>
												</span>
												<span class="wpqrt-activity-time"><?php echo esc_html( $a_time ); ?></span>
											</div>
											<?php if ( 'created' === $a_status ) : ?>
												<div>
													<?php
													$size_kb = $a_bytes > 0 ? max( 1, (int) round( $a_bytes / 1024 ) ) : 0;
													if ( 'attached' === $a_pdf ) {
														if ( $size_kb > 0 ) {
															echo esc_html(
																sprintf(
																	/* translators: 1: PDF size in KB, 2: number of emails */
																	_n( 'PDF ready (%1$d KB) - Attached to %2$d form email.', 'PDF ready (%1$d KB) - Attached to %2$d form emails.', $a_mails, 'darkaa-qr-tickets-check-in' ),
																	$size_kb,
																	$a_mails
																)
															);
														} else {
															echo esc_html(
																sprintf(
																	/* translators: %d: number of emails */
																	_n( 'PDF ready - Attached to %d form email.', 'PDF ready - Attached to %d form emails.', $a_mails, 'darkaa-qr-tickets-check-in' ),
																	$a_mails
																)
															);
														}
													} elseif ( 'ready' === $a_pdf ) {
														if ( $size_kb > 0 ) {
															echo esc_html(
																sprintf(
																	/* translators: %d: PDF size in KB */
																	__( 'PDF ready (%d KB) - No confirmation email was sent by your form.', 'darkaa-qr-tickets-check-in' ),
																	$size_kb
																)
															);
														} else {
															esc_html_e( 'PDF ready - No confirmation email was sent by your form.', 'darkaa-qr-tickets-check-in' );
														}
														?>
														<div class="wpqrt-activity-note">
															<?php
															echo esc_html(
																sprintf(
																	/* translators: 1: form plugin name, 2: form plugin name */
																	__( '%1$s did not send an email during this submission (email notifications may be turned off, or waiting for payment confirmation). Check your %2$s notification settings.', 'darkaa-qr-tickets-check-in' ),
																	$integration->label(),
																	$integration->label()
																)
															);
															?>
														</div>
														<?php
													} elseif ( 'failed' === $a_pdf ) {
														echo esc_html(
															sprintf(
																/* translators: %s: PDF failure reason */
																__( 'PDF download failed: %s', 'darkaa-qr-tickets-check-in' ),
																$a_detail
															)
														);
													} else {
														esc_html_e( 'PDF attachment is turned off for this form.', 'darkaa-qr-tickets-check-in' );
													}
													?>
												</div>
											<?php elseif ( '' !== $a_detail ) : ?>
												<div><?php echo esc_html( $a_detail ); ?></div>
											<?php endif; ?>
										</li>
									<?php endforeach; ?>
								</ul>
							<?php endif; ?>
						</div>
					<?php endif; ?>

				</div>

				<!-- Right Column: Portal Dashboard -->
				<div class="wpqrt-admin-sidebar">
					<div class="wpqrt-section-card">
						<h3 class="wpqrt-section-title" style="margin-top:0;">
							<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:18px;height:18px;vertical-align:middle;margin-right:6px;">
								<path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z" />
							</svg>
							<?php esc_html_e( 'Event Links', 'darkaa-qr-tickets-check-in' ); ?>
						</h3>

						<div style="margin-bottom: 20px;">
							<span style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--wpqrt-text-muted); display: block; margin-bottom: 8px;"><?php esc_html_e( 'Status', 'darkaa-qr-tickets-check-in' ); ?></span>
							<?php if ( $event_key && $enabled ) : ?>
								<span class="wpqrt-status wpqrt-status-connected" style="width: 100%; box-sizing: border-box; justify-content: center;">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" style="margin: 0 6px 0 0;"><polyline points="20 6 9 17 4 12"></polyline></svg>
									<?php
									if ( $total_created > 0 ) {
										echo esc_html(
											sprintf(
												/* translators: %d: total tickets created */
												_n( 'Connected (%d ticket)', 'Connected (%d tickets)', $total_created, 'darkaa-qr-tickets-check-in' ),
												$total_created
											)
										);
									} else {
										esc_html_e( 'Connected to Trak', 'darkaa-qr-tickets-check-in' );
									}
									?>
								</span>
							<?php elseif ( $enabled ) : ?>
								<span class="wpqrt-status wpqrt-status-pending" style="width: 100%; box-sizing: border-box; justify-content: center;">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="margin: 0 6px 0 0;"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
									<?php esc_html_e( 'Save to connect', 'darkaa-qr-tickets-check-in' ); ?>
								</span>
							<?php else : ?>
								<span class="wpqrt-status wpqrt-status-disconnected" style="width: 100%; box-sizing: border-box; justify-content: center;">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="margin: 0 6px 0 0;"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
									<?php esc_html_e( 'Off', 'darkaa-qr-tickets-check-in' ); ?>
								</span>
							<?php endif; ?>
						</div>

						<?php if ( $event_key ) : ?>
							<p style="font-size: 12.5px; line-height: 1.45; color: var(--wpqrt-text-muted); margin: 0 0 16px 0;">
								<?php esc_html_e( 'Open Trak to scan tickets at the door, view attendees, customize your PDF ticket design, or manage capacity.', 'darkaa-qr-tickets-check-in' ); ?>
							</p>
							<div class="wpqrt-dashboard-links">
								<?php $this->render_project_links( $urls ); ?>
							</div>

							<?php if ( 'wpqrt' === $context ) : ?>
								<div style="margin-top: 18px; padding-top: 16px; border-top: 1px solid #f0f0f1;">
									<button type="submit" form="wpqrt-test-ticket-form" class="wpqrt-btn wpqrt-btn-secondary" style="width: 100%; height: 38px; font-size: 13px;">
										<?php esc_html_e( 'Send Test Ticket to My Email', 'darkaa-qr-tickets-check-in' ); ?>
									</button>
									<p style="margin: 8px 0 0 0; font-size: 11.5px; color: var(--wpqrt-text-muted); line-height: 1.4;">
										<?php
										if ( is_email( $admin_email ) ) {
											echo esc_html(
												sprintf(
													/* translators: %s: WordPress admin email address */
													__( 'Adds 1 test attendee in Trak, downloads the PDF, and emails it to %s via WordPress (using your saved settings).', 'darkaa-qr-tickets-check-in' ),
													$admin_email
												)
											);
										} else {
											esc_html_e( 'Adds 1 test attendee in Trak and downloads the PDF to verify your saved settings.', 'darkaa-qr-tickets-check-in' );
										}
										?>
									</p>
								</div>
							<?php else : ?>
								<div style="margin-top: 18px; padding-top: 16px; border-top: 1px solid #f0f0f1;">
									<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'wpqrt-settings', 'form' => $form_key ], admin_url( 'admin.php' ) ) ); ?>" class="wpqrt-btn wpqrt-btn-secondary" style="width: 100%; box-sizing: border-box; height: 36px; font-size: 12.5px;">
										<?php esc_html_e( 'Test Ticket, Start Fresh & Support Tools', 'darkaa-qr-tickets-check-in' ); ?>
									</a>
								</div>
							<?php endif; ?>
						<?php else : ?>
							<div class="wpqrt-guide-box" style="padding: 14px; border-left-width: 3px; font-size: 12.5px; line-height: 1.4; color: var(--wpqrt-text-muted); margin: 0;">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: save button label */
										__( 'Turn on QR tickets, choose the attendee email field, and click %s to get your check-in and ticket design links.', 'darkaa-qr-tickets-check-in' ),
										$save_button_label
									)
								);
								?>
							</div>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	private function build_unique_test_email( $admin_email ) {
		$stamp = gmdate( 'YmdHis' ) . wp_rand( 100, 999 );
		if ( is_email( $admin_email ) && false !== strpos( $admin_email, '@' ) ) {
			list( $local, $domain ) = explode( '@', $admin_email, 2 );
			$base_local = explode( '+', $local, 2 )[0];
			$candidate  = $base_local . '+qrtest' . $stamp . '@' . $domain;
			if ( is_email( $candidate ) ) {
				return $candidate;
			}
		}
		return 'qrtest-' . $stamp . '@example.com';
	}

	private function run_test_ticket_action( $form_key, $integration, $form_id ) {
		$settings = WPQRT_Settings::get_form_settings( $form_key );
		if ( empty( $settings['event_key'] ) ) {
			return [
				'ok'    => false,
				'title' => __( 'Save the form first before sending a test ticket.', 'darkaa-qr-tickets-check-in' ),
				'steps' => [],
			];
		}

		$admin_email = (string) get_option( 'admin_email', '' );
		$test_email  = $this->build_unique_test_email( $admin_email );
		$form_fields = $integration->get_form_fields( $form_id );
		$email_field = ! empty( $settings['email_field'] ) ? (string) $settings['email_field'] : '';
		$cond_field  = ! empty( $settings['create_when_field'] ) ? (string) $settings['create_when_field'] : '';
		$cond_value  = ! empty( $settings['create_when_value'] ) ? (string) $settings['create_when_value'] : '';

		$sample_attachments = [];
		foreach ( $form_fields as $field ) {
			$name = isset( $field['name'] ) ? (string) $field['name'] : '';
			if ( '' === $name ) {
				continue;
			}
			if ( '' !== $cond_field && $name === $cond_field && '' !== $cond_value ) {
				$val = $cond_value;
			} elseif ( $name === $email_field || ! empty( $field['is_email'] ) ) {
				$val = $test_email;
			} elseif ( ! empty( $field['values'] ) && is_array( $field['values'] ) ) {
				$val = (string) reset( $field['values'] );
			} else {
				$val = 'Test ' . $name;
			}
			$sample_attachments[] = [
				'kind' => mb_substr( $name, 0, 100 ),
				'val'  => mb_substr( $val, 0, 500 ),
			];
		}

		$steps  = [];
		$client = new WPQRT_API_Client( get_option( 'wpqrt_cf7_api_key', '' ) );
		$result = $client->create_attendee( $settings['event_key'], $sample_attachments );

		if ( ! $result['success'] ) {
			$raw_error = isset( $result['raw_error'] ) ? $result['raw_error'] : $result['message'];
			$steps[]   = WPQRT_API_Client::humanize_error( $raw_error, 'submission' );
			return [
				'ok'    => false,
				'title' => __( 'Test ticket failed at Trak.', 'darkaa-qr-tickets-check-in' ),
				'steps' => $steps,
			];
		}

		$steps[] = __( 'Trak connection OK: test attendee created.', 'darkaa-qr-tickets-check-in' );

		$pdf_url = ! empty( $result['data']['pdfUrl'] ) && is_scalar( $result['data']['pdfUrl'] )
			? (string) $result['data']['pdfUrl']
			: '';
		$handler = new WPQRT_Submission_Handler();
		$pdf_res = '' !== $pdf_url
			? $handler->download_pdf_to_temp( $pdf_url )
			: [ 'ok' => false, 'file' => '', 'bytes' => 0, 'error' => __( 'No PDF link returned.', 'darkaa-qr-tickets-check-in' ) ];

		if ( ! $pdf_res['ok'] ) {
			$steps[] = sprintf(
				/* translators: %s: error reason */
				__( 'PDF download failed: %s', 'darkaa-qr-tickets-check-in' ),
				$pdf_res['error']
			);
			return [
				'ok'      => false,
				'title'   => __( 'Ticket created in Trak, but PDF download failed.', 'darkaa-qr-tickets-check-in' ),
				'steps'   => $steps,
				'pdf_url' => $pdf_url,
			];
		}

		$size_kb = max( 1, (int) round( $pdf_res['bytes'] / 1024 ) );
		$steps[] = sprintf(
			/* translators: %d: PDF size in KB */
			__( 'Ticket PDF downloaded (%d KB).', 'darkaa-qr-tickets-check-in' ),
			$size_kb
		);

		$has_valid_admin_email = is_email( $admin_email );
		$mail_ok               = false;

		if ( $has_valid_admin_email ) {
			$subject = sprintf(
				/* translators: %s: event title */
				__( 'Test QR Ticket for "%s"', 'darkaa-qr-tickets-check-in' ),
				! empty( $settings['title'] ) ? $settings['title'] : $form_key
			);
			$body = __( 'This is a test email from Darkaa QR Tickets Check-In. Your test QR ticket PDF is attached. If you received this email with the PDF attached, both Trak and WordPress email delivery are working.', 'darkaa-qr-tickets-check-in' );
			try {
				$mail_ok = (bool) wp_mail( $admin_email, $subject, $body, [], [ $pdf_res['file'] ] );
			} finally {
				// Always remove the temporary PDF even if a mail plugin throws.
				$handler->cleanup_temp_files();
			}

			if ( $mail_ok ) {
				$steps[] = sprintf(
					/* translators: %s: email address */
					__( 'WordPress handed the test email with PDF to your mail server for %s (check spam if you do not see it).', 'darkaa-qr-tickets-check-in' ),
					$admin_email
				);
				$steps[] = sprintf(
					/* translators: %s: form plugin name */
					__( 'To verify %s notifications too, submit one real test entry on your live form and check Recent Ticket Activity below.', 'darkaa-qr-tickets-check-in' ),
					$integration->label()
				);
			} else {
				$steps[] = sprintf(
					/* translators: %s: email address */
					__( 'WordPress could not send the test email to %s. Check your site email plugin or hosting mail settings.', 'darkaa-qr-tickets-check-in' ),
					$admin_email
				);
			}
		} else {
			$handler->cleanup_temp_files();
			$steps[] = __( 'Email test was skipped because your WordPress site admin email is missing or invalid.', 'darkaa-qr-tickets-check-in' );
		}

		if ( ! $has_valid_admin_email ) {
			return [
				'ok'      => false,
				'warning' => true,
				'title'   => __( 'Trak ticket & PDF worked, but no valid site admin email was available to test email delivery.', 'darkaa-qr-tickets-check-in' ),
				'steps'   => $steps,
				'pdf_url' => $pdf_url,
			];
		}

		return [
			'ok'      => $mail_ok,
			'title'   => $mail_ok
				? __( 'Test ticket succeeded!', 'darkaa-qr-tickets-check-in' )
				: __( 'Trak ticket & PDF worked, but WordPress email failed.', 'darkaa-qr-tickets-check-in' ),
			'steps'   => $steps,
			'pdf_url' => $pdf_url,
		];
	}

	private function unlink_form_event_action( $form_key ) {
		$settings = WPQRT_Settings::get_form_settings( $form_key );
		if ( empty( $settings ) ) {
			return false;
		}

		$settings['enabled']         = false;
		$settings['event_key']       = '';
		$settings['urls']            = [];
		$settings['last_error']      = '';
		$settings['last_error_kind'] = '';
		$settings['field_signature'] = '';
		// Rotate event_instance so the next event creation gets a fresh eventId in Trak.
		$settings['event_instance']  = wp_generate_uuid4();
		WPQRT_Settings::save_form_settings( $form_key, $settings );

		$all_errors = get_option( 'wpqrt_submit_errors', [] );
		if ( is_array( $all_errors ) && isset( $all_errors[ $form_key ] ) ) {
			unset( $all_errors[ $form_key ] );
			update_option( 'wpqrt_submit_errors', $all_errors );
		}

		$all_stats = get_option( 'wpqrt_form_stats', [] );
		if ( is_array( $all_stats ) && isset( $all_stats[ $form_key ] ) ) {
			unset( $all_stats[ $form_key ] );
			update_option( 'wpqrt_form_stats', $all_stats );
		}

		delete_transient( 'wpqrt_admin_notice_' . $form_key );
		delete_transient( 'wpqrt_resync_retry_' . $form_key );
		delete_option( 'wpqrt_last_skipped_' . $form_key );
		delete_option( 'wpqrt_activity_log_' . $form_key );
		delete_option( 'wpqrt_last_error_email_' . $form_key );

		return true;
	}

	private function render_diagnostics_card( $form_key = '' ) {
		$diag_id = 'wpqrt-diag-' . ( $form_key ? sanitize_html_class( $form_key ) : 'overview' );
		$payload = $this->build_support_diagnostics( $form_key );
		?>
		<details class="wpqrt-card wpqrt-details-card" style="margin-top: 24px;">
			<summary>
				<span><?php esc_html_e( 'Need Help? Copy Support Details', 'darkaa-qr-tickets-check-in' ); ?></span>
				<span class="wpqrt-details-summary-hint"><?php esc_html_e( 'No API keys or attendee data included', 'darkaa-qr-tickets-check-in' ); ?></span>
			</summary>
			<div class="wpqrt-details-body">
				<p style="margin-top: 0; font-size: 13px; color: var(--wpqrt-text-muted);">
					<?php esc_html_e( 'If you contact Darkaa support, copy and paste the details below so we can pinpoint the issue quickly.', 'darkaa-qr-tickets-check-in' ); ?>
				</p>
				<textarea id="<?php echo esc_attr( $diag_id ); ?>" class="wpqrt-diagnostics-textarea" readonly><?php echo esc_textarea( $payload ); ?></textarea>
				<div style="margin-top: 10px;">
					<button
						type="button"
						class="wpqrt-btn wpqrt-btn-secondary wpqrt-btn-sm wpqrt-copy-diagnostics"
						data-target="<?php echo esc_attr( $diag_id ); ?>"
						data-copied-label="<?php echo esc_attr__( 'Copied!', 'darkaa-qr-tickets-check-in' ); ?>"
					>
						<?php esc_html_e( 'Copy Support Details', 'darkaa-qr-tickets-check-in' ); ?>
					</button>
				</div>
			</div>
		</details>
		<?php
	}

	/**
	 * Build a sanitized, PII-free, secret-free support diagnostics summary.
	 *
	 * @param string $form_key Optional form key to include specific form setup & activity.
	 * @return string
	 */
	public function build_support_diagnostics( $form_key = '' ) {
		$api_key    = trim( (string) get_option( 'wpqrt_cf7_api_key', '' ) );
		$key_status = get_option( 'wpqrt_api_key_status', [] );
		$key_state  = '' === $api_key
			? 'missing'
			: ( is_array( $key_status ) && ! empty( $key_status['state'] ) ? (string) $key_status['state'] : 'set_unverified' );

		$active_integrations = [];
		foreach ( WPQRT_Core::get_instance()->get_integrations() as $integration ) {
			if ( $integration->is_available() ) {
				$active_integrations[] = $integration->slug();
			}
		}

		$data = [
			'plugin_version'      => defined( 'WPQRT_VERSION' ) ? WPQRT_VERSION : 'unknown',
			'wp_version'          => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : 'unknown',
			'php_version'         => PHP_VERSION,
			'api_key_state'       => $key_state,
			'active_integrations' => $active_integrations,
		];

		if ( '' !== $form_key ) {
			$settings = WPQRT_Settings::get_form_settings( $form_key );
			$errors   = get_option( 'wpqrt_submit_errors', [] );
			$stats    = get_option( 'wpqrt_form_stats', [] );
			$log      = WPQRT_Submission_Handler::get_activity_log( $form_key );

			$safe_log = [];
			foreach ( array_slice( $log, 0, 5 ) as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$safe_log[] = [
					'time'          => ! empty( $item['time'] ) ? gmdate( 'c', (int) $item['time'] ) : '',
					'status'        => $item['status'] ?? '',
					'pdf_status'    => $item['pdf_status'] ?? '',
					'mail_attached' => (int) ( $item['mail_attached'] ?? 0 ),
				];
			}

			$raw_last_err   = ! empty( $settings['last_error'] ) ? (string) $settings['last_error'] : '';
			$raw_submit_err = is_array( $errors ) && isset( $errors[ $form_key ]['message'] ) ? (string) $errors[ $form_key ]['message'] : '';
			$scrub          = function( $text ) {
				if ( '' === $text ) {
					return '';
				}
				return function_exists( 'wpqrt_scrub_telemetry_text' ) ? wpqrt_scrub_telemetry_text( $text, 200 ) : mb_substr( $text, 0, 200 );
			};

			$data['form'] = [
				'form_key'          => $form_key,
				'enabled'           => ! empty( $settings['enabled'] ),
				'has_event_key'     => ! empty( $settings['event_key'] ),
				'send_pdf'          => ! empty( $settings['send_pdf'] ),
				'has_email_field'   => ! empty( $settings['email_field'] ),
				'has_condition'     => ! empty( $settings['create_when_field'] ),
				'last_error'        => $scrub( $raw_last_err ),
				'last_submit_error' => $scrub( $raw_submit_err ),
				'total_created'     => is_array( $stats ) && isset( $stats[ $form_key ]['total_created'] ) ? (int) $stats[ $form_key ]['total_created'] : 0,
				'recent_activity'   => $safe_log,
			];
		}

		return (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	}

	public function save_global_settings() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['wpqrt_global_nonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpqrt_global_nonce'] ) ), 'wpqrt_save_global_settings' ) ) {
			return;
		}

		$existing_key = trim( (string) get_option( 'wpqrt_cf7_api_key', '' ) );
		$api_key      = isset( $_POST['wpqrt_api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['wpqrt_api_key'] ) ) ) : '';

		if ( '' === $api_key ) {
			update_option( 'wpqrt_cf7_api_key', '', false );
			delete_option( 'wpqrt_api_key_status' );
			$this->last_global_save_result = [
				'type'    => 'success',
				'title'   => __( 'API key cleared.', 'darkaa-qr-tickets-check-in' ),
				'message' => __( 'Enter a Trak API key to connect your forms.', 'darkaa-qr-tickets-check-in' ),
			];
			return;
		}

		// Verify BEFORE overwriting an existing working/legacy key so a typo or outage never breaks live forms.
		$existing_status = get_option( 'wpqrt_api_key_status', [] );
		$existing_state  = is_array( $existing_status ) ? (string) ( $existing_status['state'] ?? '' ) : '';
		$keep_existing   = '' !== $existing_key && $existing_key !== $api_key && 'invalid' !== $existing_state;

		$client = new WPQRT_API_Client( $api_key );
		$verify = $client->verify_api_key();

		if ( $verify['success'] ) {
			update_option( 'wpqrt_cf7_api_key', $api_key, false );
			update_option(
				'wpqrt_api_key_status',
				[
					'state'      => 'valid',
					'checked_at' => time(),
				],
				false
			);
			$this->last_global_save_result = [
				'type'    => 'success',
				'title'   => __( 'Connected to Trak!', 'darkaa-qr-tickets-check-in' ),
				'message' => __( 'Your API key was verified. Pick a form below to set up QR tickets.', 'darkaa-qr-tickets-check-in' ),
			];
		} elseif ( in_array( (int) ( $verify['status'] ?? 0 ), [ 401, 403 ], true ) ) {
			if ( $keep_existing ) {
				$this->last_global_save_result = [
					'type'    => 'error',
					'title'   => __( 'The new API key was rejected by Trak.', 'darkaa-qr-tickets-check-in' ),
					'message' => __( 'Your previous API key was kept so active forms are not disrupted. Double-check the new key and try again.', 'darkaa-qr-tickets-check-in' ),
				];
				return;
			}

			update_option( 'wpqrt_cf7_api_key', $api_key, false );
			update_option(
				'wpqrt_api_key_status',
				[
					'state'      => 'invalid',
					'checked_at' => time(),
				],
				false
			);
			$this->last_global_save_result = [
				'type'    => 'error',
				'title'   => __( 'That API key was rejected by Trak.', 'darkaa-qr-tickets-check-in' ),
				'message' => __( 'Double-check that you pasted the full key from your Trak email, or request a new key above.', 'darkaa-qr-tickets-check-in' ),
			];
		} else {
			$raw_error = isset( $verify['raw_error'] ) ? $verify['raw_error'] : $verify['message'];
			if ( $keep_existing ) {
				$this->last_global_save_result = [
					'type'    => 'warning',
					'title'   => __( 'Could not verify the new API key right now.', 'darkaa-qr-tickets-check-in' ),
					'message' => WPQRT_API_Client::humanize_error( $raw_error, 'verify' ) . ' ' . __( 'Your previous API key was kept.', 'darkaa-qr-tickets-check-in' ),
				];
				return;
			}

			update_option( 'wpqrt_cf7_api_key', $api_key, false );
			update_option(
				'wpqrt_api_key_status',
				[
					'state'      => 'unverified',
					'checked_at' => time(),
				],
				false
			);
			$this->last_global_save_result = [
				'type'    => 'warning',
				'title'   => __( 'API key saved, but Trak could not be reached right now.', 'darkaa-qr-tickets-check-in' ),
				'message' => WPQRT_API_Client::humanize_error( $raw_error, 'verify' ),
			];
		}
	}

	private function request_partner_key( $email ) {
		if ( ! is_email( $email ) ) {
			return [
				'success' => false,
				'message' => __( 'Enter a valid email address.', 'darkaa-qr-tickets-check-in' ),
			];
		}

		$site_name = wp_strip_all_tags( get_bloginfo( 'name' ) );
		if ( $site_name === '' ) {
			$site_name = wp_parse_url( home_url(), PHP_URL_HOST );
		}

		$client = new WPQRT_API_Client();
		return $client->request_partner_key(
			$email,
			$site_name . ' via Darkaa QR Tickets Check-In',
			'WordPress contact form event ticketing integration for ' . home_url()
		);
	}

	public function save_form_settings( $contact_form ) {
		if ( ! current_user_can( 'wpcf7_edit_contact_forms' ) ) {
			return;
		}

		if ( ! isset( $_POST['wpqrt_cf7_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpqrt_cf7_nonce'] ) ), 'wpqrt_cf7_save_settings' ) ) {
			return;
		}

		$form_id  = $contact_form->id();
		$form_key = 'cf7:' . $form_id;

		$raw_input = [];
		if ( isset( $_POST['wpqrt-cf7'] ) && is_array( $_POST['wpqrt-cf7'] ) ) {
			$raw_input = wp_unslash( $_POST['wpqrt-cf7'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		} elseif ( isset( $_POST['wpqrt'] ) && is_array( $_POST['wpqrt'] ) ) {
			$raw_input = wp_unslash( $_POST['wpqrt'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		$input = map_deep( $raw_input, 'sanitize_text_field' );
		$this->save_form_settings_action( $form_key, $input );
	}

	private function save_form_settings_action( $form_key, $input ) {
		$save_ok = false;
		$parts   = explode( ':', $form_key );
		if ( count( $parts ) !== 2 ) {
			return $save_ok;
		}
		list( $slug, $form_id ) = $parts;

		$integration = WPQRT_Core::get_instance()->get_integration_by_slug( $slug );
		if ( ! $integration ) {
			return $save_ok;
		}

		$existing    = WPQRT_Settings::get_form_settings( $form_key );
		$is_new_form = empty( $existing );
		$enabled     = isset( $input['enabled'] );

		$settings = [
			'enabled'           => $enabled,
			'title'             => isset( $input['title'] ) ? sanitize_text_field( $input['title'] ) : '',
			'email_field'       => isset( $input['email_field'] ) ? sanitize_text_field( $input['email_field'] ) : '',
			'title_format'      => isset( $input['title_format'] ) ? sanitize_text_field( $input['title_format'] ) : '',
			'send_pdf'          => isset( $input['send_pdf'] ),
			'create_when_field' => isset( $input['create_when_field'] ) ? sanitize_text_field( $input['create_when_field'] ) : '',
			'create_when_value' => isset( $input['create_when_value'] ) ? sanitize_text_field( $input['create_when_value'] ) : '',
			'event_key'         => ! empty( $existing['event_key'] ) ? $existing['event_key'] : '',
			'event_instance'    => ! empty( $existing['event_instance'] ) ? $existing['event_instance'] : '',
			'urls'              => ! empty( $existing['urls'] ) && is_array( $existing['urls'] ) ? $existing['urls'] : [],
			'metadata_version'  => ! empty( $existing['metadata_version'] ) ? $existing['metadata_version'] : '',
			'last_error'        => '',
			'last_error_kind'   => '',
			'field_signature'   => ! empty( $existing['field_signature'] ) ? $existing['field_signature'] : '',
		];

		if ( $settings['create_when_field'] === '' ) {
			delete_option( 'wpqrt_last_skipped_' . $form_key );
		}

		if ( ! $enabled ) {
			$save_ok = true;
			WPQRT_Settings::save_form_settings( $form_key, $settings );
			return $save_ok;
		}

		$form_fields = $integration->get_form_fields( $form_id );
		$trak_fields = self::sanitize_trak_form_fields( $form_fields );
		$new_sig     = md5( (string) wp_json_encode( $trak_fields ) );

		if ( empty( $settings['title'] ) ) {
			$title = '';
			foreach ( $integration->list_forms() as $f ) {
				if ( (string) $f['id'] === (string) $form_id ) {
					$title = $f['title'];
					break;
				}
			}
			$settings['title'] = $title ? $title : sprintf( /* translators: %s: form ID */ __( 'Form %s', 'darkaa-qr-tickets-check-in' ), $form_id );
		}

		$field_names = array_column( $form_fields, 'name' );

		// Only auto-detect email_field on first-time setup; never override an intentional blank choice later.
		if ( $is_new_form && '' === $settings['email_field'] ) {
			$settings['email_field'] = self::detect_default_email_field( $form_fields );
		}

		if ( empty( $settings['title_format'] ) ) {
			$names = array_slice( $field_names, 0, 2 );
			if ( empty( $names ) ) {
				$settings['title_format'] = $settings['email_field'] ? '{' . $settings['email_field'] . '}' : '{Email}';
			} else {
				$settings['title_format'] = implode( ' ', array_map( function ( $name ) {
					return '{' . $name . '}';
				}, $names ) );
			}
		}

		$title_format_tags = [];
		if ( preg_match_all( '/\{([^}]+)\}/', $settings['title_format'], $matches ) ) {
			$title_format_tags = $matches[1];
		}
		$missing_tags = array_diff( $title_format_tags, $field_names );

		// Validate the ticket condition before any branch that persists settings,
		// so a half or stale condition can never be saved.
		if ( ( $settings['create_when_field'] === '' ) !== ( $settings['create_when_value'] === '' ) ) {
			$settings['last_error']      = __( 'Choose both a field and a value for the ticket condition, or clear both.', 'darkaa-qr-tickets-check-in' );
			$settings['last_error_kind'] = 'validation';
			WPQRT_Settings::save_form_settings( $form_key, $settings );
			return $save_ok;
		}
		if ( ! empty( $settings['create_when_field'] ) && ! in_array( $settings['create_when_field'], $field_names, true ) ) {
			$settings['create_when_field'] = '';
			$settings['create_when_value'] = '';
			$settings['last_error']        = __( 'The selected ticket condition field does not match any current form field, so the condition was cleared.', 'darkaa-qr-tickets-check-in' );
			$settings['last_error_kind']   = 'validation';
			WPQRT_Settings::save_form_settings( $form_key, $settings );
			return $save_ok;
		}

		if ( ! empty( $settings['email_field'] ) && ! in_array( $settings['email_field'], $field_names, true ) ) {
			$settings['last_error']      = __( 'The selected Attendee Email Field does not match any current form field.', 'darkaa-qr-tickets-check-in' );
			$settings['last_error_kind'] = 'validation';
			WPQRT_Settings::save_form_settings( $form_key, $settings );
			return $save_ok;
		}
		if ( ! empty( $missing_tags ) ) {
			$settings['last_error']      = sprintf(
				/* translators: %s: comma-separated list of missing tag names */
				__( 'The Ticket Caption Format uses tags that are not current form fields: %s. Update or remove these tags before saving.', 'darkaa-qr-tickets-check-in' ),
				implode( ', ', $missing_tags )
			);
			$settings['last_error_kind'] = 'validation';
			WPQRT_Settings::save_form_settings( $form_key, $settings );
			return $save_ok;
		}

		$payload = self::build_event_payload_generic( $form_key, $settings, $trak_fields );
		$client  = new WPQRT_API_Client( get_option( 'wpqrt_cf7_api_key', '' ) );

		if ( empty( $settings['event_key'] ) ) {
			$result = $client->create_event( $payload );
			if ( $result['success'] ) {
				$settings['event_key']        = $result['data']['eventKey'] ?? '';
				$settings['urls']             = isset( $result['data']['urls'] ) && is_array( $result['data']['urls'] ) ? $result['data']['urls'] : [];
				$settings['metadata_version'] = WPQRT_VERSION;
				$settings['field_signature']  = $new_sig;
				delete_transient( 'wpqrt_resync_retry_' . $form_key );
			} else {
				$raw_error                   = isset( $result['raw_error'] ) ? $result['raw_error'] : $result['message'];
				$settings['last_error']      = WPQRT_API_Client::humanize_error( $raw_error, 'event' );
				$settings['last_error_kind'] = 'create';
			}
		} else {
			$patch  = self::build_event_update_payload( $settings, $trak_fields );
			$result = $client->update_event( $settings['event_key'], $patch );
			if ( $result['success'] ) {
				$settings['metadata_version'] = WPQRT_VERSION;
				$settings['field_signature']  = $new_sig;
				delete_transient( 'wpqrt_resync_retry_' . $form_key );
			} else {
				// Preserve the user's edited form inputs while keeping the previous
				// field_signature so the next save retries syncing to Trak.
				$raw_error                   = isset( $result['raw_error'] ) ? $result['raw_error'] : $result['message'];
				$settings['last_error']      = WPQRT_API_Client::humanize_error( $raw_error, 'event' ) . ' ' . __( 'Your changes were kept below but have not synced to Trak yet.', 'darkaa-qr-tickets-check-in' );
				$settings['last_error_kind'] = 'update';
			}
		}

		$save_ok = empty( $settings['last_error'] );
		WPQRT_Settings::save_form_settings( $form_key, $settings );
		return $save_ok;
	}

	/**
	 * Auto-detect the most likely email field from an integration's field list.
	 * Prefers fields explicitly marked is_email, then falls back to localized names
	 * on single-line text fields (never matching checkboxes or dropdowns like email_opt_in).
	 *
	 * @param array $form_fields Fields from integration->get_form_fields().
	 * @return string
	 */
	public static function detect_default_email_field( array $form_fields ) {
		foreach ( $form_fields as $field ) {
			if ( ! empty( $field['is_email'] ) && isset( $field['name'] ) && '' !== (string) $field['name'] ) {
				return (string) $field['name'];
			}
		}
		foreach ( $form_fields as $field ) {
			$editor = isset( $field['editor'] ) ? (string) $field['editor'] : 'line';
			if ( 'line' !== $editor || ! empty( $field['values'] ) ) {
				continue;
			}
			if ( isset( $field['name'] ) && '' !== (string) $field['name'] && preg_match( '/e-?mail|courriel|correo/i', (string) $field['name'] ) ) {
				return (string) $field['name'];
			}
		}
		return '';
	}

	/**
	 * Strip plugin-only metadata (like is_email) before sending formFields to Trak.
	 *
	 * @param array $form_fields Fields from integration->get_form_fields().
	 * @return array
	 */
	public static function sanitize_trak_form_fields( array $form_fields ) {
		$clean = [];
		foreach ( $form_fields as $field ) {
			if ( ! is_array( $field ) || ! isset( $field['name'] ) || '' === (string) $field['name'] ) {
				continue;
			}
			$item = [
				'name'   => (string) $field['name'],
				'editor' => isset( $field['editor'] ) ? (string) $field['editor'] : 'line',
			];
			if ( ! empty( $field['values'] ) && is_array( $field['values'] ) ) {
				$item['values'] = array_values( $field['values'] );
			}
			$clean[] = $item;
		}
		return $clean;
	}

	private static function build_event_payload_generic( $form_key, $settings, $form_fields ) {
		$title    = $settings['title'];
		$event_id = home_url( '/?wpqrt_form=' . $form_key );
		if ( ! empty( $settings['event_instance'] ) ) {
			$event_id = add_query_arg( 'run', $settings['event_instance'], $event_id );
		}
		return [
			'title'       => $title,
			'eventId'     => $event_id,
			'source'      => self::EVENT_SOURCE,
			'creatorInfo' => [
				'email'          => get_option( 'admin_email' ),
				'emailSubject'   => 'Your ticket for ' . $title,
				'emailBody'      => 'Thanks for registering. Your ticket is attached.',
				'emailFieldName' => $settings['email_field'],
				'ip'             => self::get_request_ip(),
				'wpFormPlugin'   => self::get_form_plugin_slug( $form_key ),
			],
			'formFields'  => $form_fields,
			'titleFormat' => $settings['title_format'],
		];
	}

	private static function build_event_update_payload( $settings, $form_fields ) {
		return [
			'title'          => $settings['title'],
			'emailFieldName' => $settings['email_field'],
			'titleFormat'    => $settings['title_format'],
			'formFields'     => $form_fields,
		];
	}

	private static function get_form_plugin_slug( $form_key ) {
		$parts = explode( ':', $form_key, 2 );
		return sanitize_key( $parts[0] );
	}

	private static function get_request_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	private function render_project_links( $urls ) {
		$links_data = [
			'checkIn' => [
				'label' => __( 'Live Check-In Portal', 'darkaa-qr-tickets-check-in' ),
				'sub'   => __( 'Open the staff scanner and check-in console.', 'darkaa-qr-tickets-check-in' ),
				'svg'   => '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 4.875c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5A1.125 1.125 0 0 1 3.75 9.375v-4.875ZM3.75 14.625c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.499A1.125 1.125 0 0 1 3.75 18.375v-4.875ZM13.5 4.875c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5A1.125 1.125 0 0 1 13.5 9.375v-4.875Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M17.25 12v1.5m0 3v2.249m-3-1.499h.008v.008h-.008v-.008Zm0-3h.008v.008h-.008v-.008Zm1.498-3h.007v.008h-.007v-.008Zm0 3h.007v.008h-.007v-.008Zm0 3h.007v.008h-.007v-.008Zm3-6h.007v.008h-.007V12Zm0 3h.008v.008h-.008v-.008Zm0 3h.008v.008h-.008v-.008Z" /></svg>',
			],
			'allReport' => [
				'label' => __( 'Manage Attendees', 'darkaa-qr-tickets-check-in' ),
				'sub'   => __( 'View and export issued tickets and attendance.', 'darkaa-qr-tickets-check-in' ),
				'svg'   => '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M18 18.72a9.094 9.094 0 0 0 3.741-.479 3 3 0 0 0-4.682-2.72m.94 3.198.001.031c0 .225-.012.447-.037.666A11.944 11.944 0 0 1 12 21c-2.17 0-4.207-.576-5.963-1.584A6.062 6.062 0 0 1 6 18.719m12 0a5.971 5.971 0 0 0-.941-3.197m0 0A5.995 5.995 0 0 0 12 12.75a5.995 5.995 0 0 0-5.058 2.772m0 0a3 3 0 0 0-4.681 2.72 8.986 8.986 0 0 0 3.74.477m.94-3.197a5.971 5.971 0 0 0-.94 3.197M15 6.75a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm6 3a2.25 2.25 0 1 1-4.5 0 2.25 2.25 0 0 1 4.5 0Zm-13.5 0a2.25 2.25 0 1 1-4.5 0 2.25 2.25 0 0 1 4.5 0Z" /></svg>',
			],
			'designer' => [
				'label' => __( 'Ticket Canvas Designer', 'darkaa-qr-tickets-check-in' ),
				'sub'   => __( 'Customize graphics, layouts, and PDF badges.', 'darkaa-qr-tickets-check-in' ),
				'svg'   => '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9.53 16.122a3 3 0 0 0-5.78 1.128 2.25 2.25 0 0 1-2.4 2.245 4.5 4.5 0 0 0 8.4-2.245c0-.399-.078-.78-.22-1.127Zm0 0a15.998 15.998 0 0 0 3.388-1.62m-5.043-.025a15.994 15.994 0 0 1-1.622-3.395m3.02 0a15.998 15.998 0 0 0 3.388-1.62m0 0L20.512 3.48a1.275 1.275 0 1 1 1.803 1.803L13.887 13.71m-3.388 1.62a15.994 15.994 0 0 1-1.622-3.395m0 0 3.388-1.62" /></svg>',
			],
			'pay' => [
				'label' => __( 'Billing & Capacity', 'darkaa-qr-tickets-check-in' ),
				'sub'   => __( 'Manage plan, review ticket credits, and quota.', 'darkaa-qr-tickets-check-in' ),
				'svg'   => '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 0 0 2.25-2.25V6.75A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25v10.5A2.25 2.25 0 0 0 4.5 19.5Z" /></svg>',
			],
		];

		foreach ( $links_data as $key => $info ) {
			if ( empty( $urls[ $key ] ) ) {
				continue;
			}
			?>
			<a href="<?php echo esc_url( $urls[ $key ] ); ?>" class="wpqrt-link-card" target="_blank" rel="noopener noreferrer">
				<div class="wpqrt-link-card-left">
					<div class="wpqrt-link-icon-container">
						<?php echo $info['svg']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>
					<div class="wpqrt-link-details">
						<span class="wpqrt-link-label"><?php echo esc_html( $info['label'] ); ?></span>
						<span class="wpqrt-link-sub"><?php echo esc_html( $info['sub'] ); ?></span>
					</div>
				</div>
				<div class="wpqrt-link-chevron">
					<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
						<path stroke-linecap="round" stroke-linejoin="round" d="M8.25 4.5l7.5 7.5-7.5 7.5" />
					</svg>
				</div>
			</a>
			<?php
		}
	}
}
