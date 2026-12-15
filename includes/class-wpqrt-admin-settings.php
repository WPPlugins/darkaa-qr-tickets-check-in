<?php
/**
 * Admin settings page and unified form configuration screen.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_Admin_Settings {
	private const EVENT_SOURCE = 'wp-event-tickets';

	public function __construct() {
		add_filter( 'wpcf7_editor_panels', [ $this, 'add_panel' ], 5 );
		add_action( 'wpcf7_save_contact_form', [ $this, 'save_form_settings' ] );
		add_action( 'admin_menu', [ $this, 'add_settings_page' ] );
		add_action( 'admin_init', [ $this, 'save_global_settings' ] );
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

		$form_fields = $integration->get_form_fields( $form_id );
		$field_signature = md5( wp_json_encode( $form_fields ) );
		$metadata_needs_sync = empty( $settings['metadata_version'] ) || version_compare( $settings['metadata_version'], WPQRT_VERSION, '<' );
		if ( ! empty( $settings['field_signature'] ) && $settings['field_signature'] === $field_signature && ! $metadata_needs_sync ) {
			return;
		}

		$settings['field_signature'] = $field_signature;

		$field_names = array_column( $form_fields, 'name' );
		$title_format_tags = [];
		$title_format = isset( $settings['title_format'] ) ? (string) $settings['title_format'] : '';
		if ( preg_match_all( '/\{([^}]+)\}/', $title_format, $matches ) ) {
			$title_format_tags = $matches[1];
		}

		if ( ! empty( $settings['email_field'] ) && ! in_array( $settings['email_field'], $field_names, true ) ) {
			$settings['last_error'] = __( 'Form fields changed. Re-open QR Tickets settings and update the Email Field Name to a current field.', 'darkaa-qr-tickets-check-in' );
			WPQRT_Settings::save_form_settings( $form_key, $settings );
			return;
		}

		if ( ! empty( $settings['create_when_field'] ) && ! in_array( $settings['create_when_field'], $field_names, true ) ) {
			$settings['create_when_field'] = '';
			$settings['create_when_value'] = '';
			$settings['last_error'] = __( 'Form fields changed. The ticket condition was cleared because its field no longer exists. Re-open QR Tickets settings to set it again.', 'darkaa-qr-tickets-check-in' );
			WPQRT_Settings::save_form_settings( $form_key, $settings );
			return;
		}

		$missing_tags = array_diff( $title_format_tags, $field_names );
		if ( ! empty( $missing_tags ) ) {
			$settings['last_error'] = sprintf(
				/* translators: %s: comma-separated list of missing tag names */
				__( 'Form fields changed. Update the Ticket Display Caption Format; these tags no longer match current fields: %s.', 'darkaa-qr-tickets-check-in' ),
				esc_html( implode( ', ', $missing_tags ) )
			);
			WPQRT_Settings::save_form_settings( $form_key, $settings );
			return;
		}

		$patch = self::build_event_update_payload( $form_key, $settings, $form_fields );

		$client = new WPQRT_API_Client( get_option( 'wpqrt_cf7_api_key', '' ) );
		$result = $client->update_event( $settings['event_key'], $patch );
		if ( $result['success'] ) {
			$settings['metadata_version'] = WPQRT_VERSION;
		} else {
			$settings['last_error'] = $result['message'];
		}

		WPQRT_Settings::save_form_settings( $form_key, $settings );
	}

	public function show_admin_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$errors   = get_option( 'wpqrt_submit_errors', [] );
		$notices  = [];
		foreach ( $errors as $form_key => $info ) {
			if ( ! is_array( $info ) || empty( $info['message'] ) ) {
				continue;
			}
			$transient = get_transient( 'wpqrt_admin_notice_' . $form_key );
			if ( false === $transient ) {
				continue;
			}
			$parts = explode( ':', $form_key );
			$url   = add_query_arg( [ 'page' => 'wpqrt-settings', 'form' => $form_key ], admin_url( 'admin.php' ) );
			$label = ucfirst( $parts[0] ) . ' Form ' . ( $parts[1] ?? '' );
			$notices[] = sprintf(
				/* translators: 1: form label, 2: issue count, 3: error message, 4: settings URL */
				__( 'QR Tickets issue on <strong>%1$s</strong>%2$s: %3$s <a href="%4$s">Fix settings</a>.', 'darkaa-qr-tickets-check-in' ),
				esc_html( $label ),
				! empty( $info['count'] ) ? ' (' . sprintf( /* translators: %s: number of submission failures */ _n( '%s failure', '%s failures', (int) $info['count'], 'darkaa-qr-tickets-check-in' ), (int) $info['count'] ) . ')' : '',
				esc_html( $info['message'] ),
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
		$is_cf7_page = ( 'toplevel_page_wpcf7' === $hook || strpos( $hook, 'wpcf7' ) !== false );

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
					]
				);
			}
		}
	}

	public function add_panel( $panels ) {
		if ( current_user_can( 'wpcf7_edit_contact_forms' ) ) {
			$panels['wpqrt-panel'] = [
				'title'    => __( 'QR tracking', 'darkaa-qr-tickets-check-in' ),
				'callback' => [ $this, 'render_panel' ],
			];
		}

		return $panels;
	}

	public function render_panel( $post ) {
		$form_key = 'cf7:' . $post->id();
		$integration = WPQRT_Core::get_instance()->get_integration_by_slug( 'cf7' );
		$this->render_settings_layout( $form_key, $integration, $post->title() );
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
		$api_key = get_option( 'wpqrt_cf7_api_key', '' );
		$saved = false;
		$key_request_result = null;
		$key_request_email = get_option( 'admin_email', '' );

		if ( isset( $_POST['wpqrt_global_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpqrt_global_nonce'] ) ), 'wpqrt_save_global_settings' ) ) {
			$saved = true;
		}
		if ( isset( $_POST['wpqrt_key_request_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpqrt_key_request_nonce'] ) ), 'wpqrt_request_key' ) ) {
			$key_request_email = isset( $_POST['wpqrt_key_request_email'] ) ? sanitize_email( wp_unslash( $_POST['wpqrt_key_request_email'] ) ) : '';
			$key_request_result = $this->request_partner_key( $key_request_email );
		}
		?>
		<div class="wrap wpqrt-admin-wrap">
			<?php if ( $saved ) : ?>
				<div class="wpqrt-alert wpqrt-alert-success">
					<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor">
						<path fill-rule="evenodd" d="M2.25 12c0-5.385 4.365-9.75 9.75-9.75s9.75 4.365 9.75 9.75-4.365 9.75-9.75 9.75S2.25 17.385 2.25 12Zm13.36-1.814a.75.75 0 1 0-1.22-.872l-3.236 4.53L9.53 12.22a.75.75 0 0 0-1.06 1.06l2.25 2.25a.75.75 0 0 0 1.14-.094l3.74-5.249Z" clip-rule="evenodd" />
					</svg>
					<div class="wpqrt-alert-content">
						<strong><?php esc_html_e( 'Settings saved successfully!', 'darkaa-qr-tickets-check-in' ); ?></strong>
						<p><?php esc_html_e( 'Your configuration has been updated.', 'darkaa-qr-tickets-check-in' ); ?></p>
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
						<p><?php esc_html_e( 'WordPress Contact Form QR Tickets Integration', 'darkaa-qr-tickets-check-in' ); ?></p>
					</div>
				</div>
				<div class="wpqrt-header-badge">
					<?php if ( ! empty( $api_key ) ) : ?>
						<span class="wpqrt-status wpqrt-status-connected">
							<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" style="margin: 0 4px 0 0;"><polyline points="20 6 9 17 4 12"></polyline></svg>
							<?php esc_html_e( 'Connected', 'darkaa-qr-tickets-check-in' ); ?>
						</span>
					<?php else : ?>
						<span class="wpqrt-status wpqrt-status-disconnected">
							<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" style="margin: 0 4px 0 0;"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
							<?php esc_html_e( 'No API Key', 'darkaa-qr-tickets-check-in' ); ?>
						</span>
					<?php endif; ?>
				</div>
			</div>

			<div class="wpqrt-card wpqrt-card-no-top-radius">
				<h2 class="wpqrt-card-title" style="margin-top: 0;">
					<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" style="width:20px;height:20px;vertical-align:middle;margin-right:8px;">
						<path stroke-linecap="round" stroke-linejoin="round" d="M15.75 5.25a3 3 0 0 1 3 3m3 0a6 6 0 0 1-7.029 5.912c-.563-.097-1.159.026-1.563.43L10.5 17.25H8.25v2.25H6v2.25H2.25v-2.818c0-.597.237-1.17.659-1.591l6.499-6.499c.404-.404.527-1 .43-1.563A6 6 0 1 1 21.75 8.25Z" />
					</svg>
					<?php esc_html_e( 'API Credentials', 'darkaa-qr-tickets-check-in' ); ?>
				</h2>

				<div class="wpqrt-guide-box">
					<h4 style="margin-top:0;">
						<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" style="width:16px;height:16px;color:var(--wpqrt-primary);vertical-align:middle;margin-right:6px;"><path stroke-linecap="round" stroke-linejoin="round" d="M9.879 7.519c1.171-1.025 3.071-1.025 4.242 0 1.172 1.025 1.172 2.687 0 3.712-.203.179-.43.326-.67.442-.745.361-1.45.999-1.45 1.827v.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 5.25h.008v.008H12v-.008Z" /></svg>
						<?php esc_html_e( 'How to get started:', 'darkaa-qr-tickets-check-in' ); ?>
					</h4>
					<ol class="wpqrt-guide-steps">
						<li><?php esc_html_e( 'Enter your email and request a Trak Events API key.', 'darkaa-qr-tickets-check-in' ); ?></li>
						<li><?php esc_html_e( 'Open the email from Trak and copy the API key.', 'darkaa-qr-tickets-check-in' ); ?></li>
						<li><?php esc_html_e( 'Paste the API key below and save setup.', 'darkaa-qr-tickets-check-in' ); ?></li>
						<li><?php esc_html_e( 'Scroll down to the Form List, choose a form, and enable electronic ticketing!', 'darkaa-qr-tickets-check-in' ); ?></li>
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
						<label for="wpqrt-api-key"><?php esc_html_e( 'Trak Events API Key', 'darkaa-qr-tickets-check-in' ); ?></label>
						<div class="wpqrt-input-wrapper">
							<input type="password" id="wpqrt-api-key" name="wpqrt_api_key" class="wpqrt-input-text regular-text" value="<?php echo esc_attr( $api_key ); ?>" placeholder="<?php esc_attr_e( 'Enter your Trak API key...', 'darkaa-qr-tickets-check-in' ); ?>" autocomplete="off">
							<button type="button" class="wpqrt-password-toggle" data-toggle="wpqrt-api-key" aria-label="<?php esc_attr_e( 'Toggle password visibility', 'darkaa-qr-tickets-check-in' ); ?>">
								<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 0 1 0-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" /></svg>
							</button>
						</div>
					</div>

					<div style="margin-top: 24px;">
						<button type="submit" class="wpqrt-btn wpqrt-btn-primary">
							<?php esc_html_e( 'Save setup', 'darkaa-qr-tickets-check-in' ); ?>
						</button>
					</div>
				</form>
			</div>

			<div class="wpqrt-card">
				<h2 class="wpqrt-card-title" style="margin-top: 0;">
					<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" style="width:20px;height:20px;vertical-align:middle;margin-right:8px;">
						<path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5.586a1 1 0 0 1 .707.293l5.414 5.414a1 1 0 0 1 .293.707V19a2 2 0 0 1-2 2Z" />
					</svg>
					<?php esc_html_e( 'Choose a Form to Configure', 'darkaa-qr-tickets-check-in' ); ?>
				</h2>

				<?php
				$any_active = false;
				$integrations = WPQRT_Core::get_instance()->get_integrations();
				foreach ( $integrations as $integration ) {
					if ( ! $integration->is_available() ) {
						continue;
					}
					$any_active = true;
					$forms = $integration->list_forms();

					echo '<div style="background: #f6f7f7; padding: 14px 20px; border: 1px solid var(--wpqrt-border-color); border-bottom: none; display: flex; justify-content: space-between; align-items: center; margin-top: 20px;">';
					echo '<span style="font-weight: 700; font-size: 15px; color: var(--wpqrt-text-dark);">' . esc_html( $integration->label() ) . '</span>';
					echo '<span class="wpqrt-status wpqrt-status-pending" style="padding: 4px 10px; font-size: 11px;">' . count($forms) . ' ' . ( count($forms) === 1 ? 'form' : 'forms' ) . ' found</span>';
					echo '</div>';

					if ( empty( $forms ) ) {
						echo '<div style="padding: 24px; text-align: center; border: 1px solid var(--wpqrt-border-color);">';
						echo '<p class="description" style="margin: 0; font-size: 13px;">No forms found yet in ' . esc_html( $integration->label() ) . '.</p>';
						echo '</div>';
						continue;
					}

					echo '<table class="wpqrt-table" style="width:100%; border-collapse: collapse; border: 1px solid var(--wpqrt-border-color); margin-bottom: 20px;">';
					echo '<thead><tr style="background:#ffffff; border-bottom:1px solid var(--wpqrt-border-color);"><th style="padding:12px; text-align:left; font-size:12px; text-transform:uppercase; color:var(--wpqrt-text-muted);">Form Name</th><th style="padding:12px; text-align:left; font-size:12px; text-transform:uppercase; color:var(--wpqrt-text-muted); width: 180px;">Tracking Status</th><th style="padding:12px; text-align:right; font-size:12px; text-transform:uppercase; color:var(--wpqrt-text-muted); width: 120px;">Action</th></tr></thead>';
					echo '<tbody>';
					foreach ( $forms as $form ) {
						$form_key = $integration->form_key( $form['id'] );
						$settings = WPQRT_Settings::get_form_settings( $form_key );
						$last_submit_error = get_option( 'wpqrt_submit_errors', [] );
						$form_error = isset( $last_submit_error[ $form_key ] ) ? $last_submit_error[ $form_key ] : '';

							$status = "";
							if ( empty( $settings ) || empty( $settings["enabled"] ) ) {
								$status = "<span class=\"wpqrt-status wpqrt-status-disconnected\" style=\"padding: 3px 8px; font-size:11px;\">Disabled</span>";
							} elseif ( ! empty( $form_error ) ) {
								$failure_count = is_array( $form_error ) && ! empty( $form_error["count"] ) ? (int) $form_error["count"] : 0;
								$status = "<span class=\"wpqrt-status wpqrt-status-disconnected\" style=\"padding: 3px 8px; font-size:11px;\" title=\"" . esc_attr__( "Recent ticket creation failures detected", "darkaa-qr-tickets-check-in" ) . "\">Error" . ( $failure_count ? " (" . $failure_count . ")" : "" ) . "</span>";
							} else {
								$last_success = 0;
								$stats = get_option( "wpqrt_form_stats", [] );
								if ( ! empty( $stats[ $form_key ]["last_success"] ) ) {
									$last_success = (int) $stats[ $form_key ]["last_success"];
								}
								if ( ! $last_success || ( time() - $last_success ) > DAY_IN_SECONDS ) {
									$status = "<span class=\"wpqrt-status wpqrt-status-pending\" style=\"padding: 3px 8px; font-size:11px;\" title=\"" . esc_attr__( "No successful ticket created in the last 24 hours", "darkaa-qr-tickets-check-in" ) . "\">Idle</span>";
								} else {
									$status = "<span class=\"wpqrt-status wpqrt-status-connected\" style=\"padding: 3px 8px; font-size:11px;\" title=\"" . esc_attr__( "Ticket created successfully recently", "darkaa-qr-tickets-check-in" ) . "\">Active</span>";
								}
							}

						$url = add_query_arg( [ 'page' => 'wpqrt-settings', 'form' => $form_key ], admin_url( 'admin.php' ) );
						echo '<tr style="border-bottom: 1px solid var(--wpqrt-border-color);">';
						echo '<td style="padding:12px; font-weight: 500; font-size: 13.5px;">' . esc_html( $form['title'] ? $form['title'] : ( 'Form ' . $form['id'] ) ) . '</td>';
						echo '<td>' . wp_kses(
							$status,
							[
								'span' => [
									'class' => [],
									'style' => [],
									'title' => [],
								],
							]
						) . '</td>';
						echo '<td style="padding:12px; text-align: right;"><a class="wpqrt-btn wpqrt-btn-secondary" href="' . esc_url( $url ) . '" style="height:30px; padding:0 12px; font-size:12px;">Configure</a></td>';
						echo '</tr>';
					}
					echo '</tbody></table>';
				}

				if ( ! $any_active ) {
					echo '<div style="padding: 32px; text-align: center;">';
					echo '<h3 style="margin: 0 0 8px 0; font-size:16px;">No supported form plugins are active</h3>';
					echo '<p style="margin: 0; color: var(--wpqrt-text-muted); font-size:13.5px; max-width: 500px; margin: 0 auto;">Activate Contact Form 7, WPForms, Fluent Forms, Forminator, Formidable Forms, or Ninja Forms to begin.</p>';
					echo '</div>';
				}
				?>
			</div>
		</div>
		<?php
	}

	private function render_form_page( $form_key ) {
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
			$form_title = 'Form ' . $form_id;
		}

		$saved_success = false;
		if ( isset( $_POST['wpqrt_save_form_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpqrt_save_form_nonce'] ) ), 'wpqrt_save_form_action' ) ) {
			$raw_input = [];
			if ( isset( $_POST['wpqrt'] ) && is_array( $_POST['wpqrt'] ) ) {
				$raw_input = wp_unslash( $_POST['wpqrt'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
			$input = map_deep( $raw_input, 'sanitize_text_field' );
			$saved_success = $this->save_form_settings_action( $form_key, $input );
		}

		$settings = WPQRT_Settings::get_form_settings( $form_key );
		$enabled = ! empty( $settings['enabled'] );
		$title = ! empty( $settings['title'] ) ? $settings['title'] : $form_title;
		$email_field = ! empty( $settings['email_field'] ) ? $settings['email_field'] : 'Email';
		$title_format = ! empty( $settings['title_format'] ) ? $settings['title_format'] : '';
		
		if ( empty( $title_format ) ) {
			$fields = $integration->get_form_fields( $form_id );
			$names = array_slice( array_column( $fields, 'name' ), 0, 2 );
			if ( empty( $names ) ) {
				$title_format = '{Email}';
			} else {
				$title_format = implode( ' ', array_map( function ( $name ) {
					return '{' . $name . '}';
				}, $names ) );
			}
		}

		$event_key = ! empty( $settings['event_key'] ) ? $settings['event_key'] : '';
		$last_error = ! empty( $settings['last_error'] ) ? $settings['last_error'] : '';
		
		$all_submit_errors = get_option( 'wpqrt_submit_errors', [] );
		$last_submit_error = isset( $all_submit_errors[ $form_key ] ) ? $all_submit_errors[ $form_key ] : '';
		$urls = ! empty( $settings['urls'] ) && is_array( $settings['urls'] ) ? $settings['urls'] : [];
		$api_key = get_option( 'wpqrt_cf7_api_key', '' );

		?>
		<div class="wrap wpqrt-admin-wrap">
			<div style="margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center;">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpqrt-settings' ) ); ?>" class="wpqrt-btn wpqrt-btn-secondary" style="height:36px; padding:0 16px;">
					← <?php esc_html_e( 'Back to Overview', 'darkaa-qr-tickets-check-in' ); ?>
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
						<strong><?php esc_html_e( 'Form settings saved successfully!', 'darkaa-qr-tickets-check-in' ); ?></strong>
						<p><?php esc_html_e( 'Your event ticketing config has been updated.', 'darkaa-qr-tickets-check-in' ); ?></p>
					</div>
				</div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( 'wpqrt_save_form_action', 'wpqrt_save_form_nonce' ); ?>
				<?php $this->render_settings_layout( $form_key, $integration, $form_title, 'wpqrt' ); ?>
				
				<div style="margin-top: 24px; display: flex; justify-content: flex-end;">
					<button type="submit" class="wpqrt-btn wpqrt-btn-primary" style="height:44px; padding:0 32px;">
						<?php esc_html_e( 'Save Form Setup', 'darkaa-qr-tickets-check-in' ); ?>
					</button>
				</div>
			</form>
		</div>
		<?php
	}

	private function render_settings_layout( $form_key, $integration, $form_title, $context = 'wpcf7' ) {
		$field_prefix = ( 'wpcf7' === $context ) ? 'wpqrt-cf7' : 'wpqrt';
		$settings = WPQRT_Settings::get_form_settings( $form_key );
		$enabled = ! empty( $settings['enabled'] );
		$title = ! empty( $settings['title'] ) ? $settings['title'] : $form_title;
		$email_field = ! empty( $settings['email_field'] ) ? $settings['email_field'] : 'Email';
		$title_format = ! empty( $settings['title_format'] ) ? $settings['title_format'] : '';
		$create_when_field = ! empty( $settings['create_when_field'] ) ? $settings['create_when_field'] : '';
		$create_when_value = ! empty( $settings['create_when_value'] ) ? $settings['create_when_value'] : '';
		
		if ( empty( $title_format ) ) {
			$fields = $integration->get_form_fields( explode( ':', $form_key )[1] );
			$names = array_slice( array_column( $fields, 'name' ), 0, 2 );
			if ( empty( $names ) ) {
				$title_format = '{Email}';
			} else {
				$title_format = implode( ' ', array_map( function ( $name ) {
					return '{' . $name . '}';
				}, $names ) );
			}
		}

		$event_key = ! empty( $settings['event_key'] ) ? $settings['event_key'] : '';
		$last_error = ! empty( $settings['last_error'] ) ? $settings['last_error'] : '';

		$all_submit_errors = get_option( 'wpqrt_submit_errors', [] );
		$raw_submit_error  = isset( $all_submit_errors[ $form_key ] ) ? $all_submit_errors[ $form_key ] : '';
		$last_submit_error = is_array( $raw_submit_error ) && ! empty( $raw_submit_error['message'] )
			? $raw_submit_error['message']
			: ( is_string( $raw_submit_error ) ? $raw_submit_error : '' );
		$failure_count = is_array( $raw_submit_error ) && ! empty( $raw_submit_error['count'] )
			? (int) $raw_submit_error['count']
			: 0;

		$stats        = get_option( 'wpqrt_form_stats', [] );
		$last_success = ! empty( $stats[ $form_key ]['last_success'] ) ? (int) $stats[ $form_key ]['last_success'] : 0;

		$urls    = ! empty( $settings['urls'] ) && is_array( $settings['urls'] ) ? $settings['urls'] : [];
		$api_key = get_option( 'wpqrt_cf7_api_key', '' );

		$fields_list = $integration->get_form_fields( explode( ':', $form_key )[1] );
		$field_names = array_column( $fields_list, 'name' );
		$field_tags_json = wp_json_encode( array_map( function( $name ) { return '{' . $name . '}'; }, $field_names ) );

		$field_values = [];
		foreach ( $fields_list as $f ) {
			if ( ! empty( $f['values'] ) && is_array( $f['values'] ) ) {
				$field_values[ $f['name'] ] = array_values( $f['values'] );
			}
		}

		wp_localize_script( 'wpqrt-admin-script', 'wpqrtFormFields', [
			'names' => $field_names,
			'tags'  => json_decode( $field_tags_json, true ),
			'values' => $field_values,
		] );

		$last_skipped = $create_when_field !== '' ? get_option( 'wpqrt_last_skipped_' . $form_key, [] ) : [];
		$last_skipped = is_array( $last_skipped ) ? $last_skipped : [];
		$create_when_field_is_current = $create_when_field === '' || in_array( $create_when_field, $field_names, true );
		$duplicate_field_names = array_keys( array_filter( array_count_values( $field_names ), function( $count ) {
			return $count > 1;
		} ) );

		?>
		<div class="wpcdt-cf7-panel-container">
			<?php if ( 'wpcf7' === $context ) : ?>
				<?php wp_nonce_field( 'wpqrt_cf7_save_settings', 'wpqrt_cf7_nonce' ); ?>
			<?php endif; ?>
			<h2><?php esc_html_e( 'QR Ticket Tracking', 'darkaa-qr-tickets-check-in' ); ?></h2>
			<p class="intro-desc"><?php esc_html_e( 'Configure electronic ticketing for your event registrations. Tickets are automatically generated from submissions and optionally emailed to attendees.', 'darkaa-qr-tickets-check-in' ); ?></p>

			<?php if ( empty( $api_key ) ) : ?>
				<div class="wpqrt-alert wpqrt-alert-error">
					<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:20px;height:20px;vertical-align:middle;margin-right:8px;">
						<path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
					</svg>
					<div class="wpqrt-alert-content">
						<strong><?php esc_html_e( 'Trak Events API Key is missing!', 'darkaa-qr-tickets-check-in' ); ?></strong>
						<p><?php echo sprintf(
							wp_kses(
								/* translators: %s: URL to the QR Tracking Setup page. */
								__( 'You must configure your Trak API credentials before you can start issuing tickets. <a href="%s">Go to Settings page</a>.', 'darkaa-qr-tickets-check-in' ),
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
						<strong><?php esc_html_e( 'Event Creation Error:', 'darkaa-qr-tickets-check-in' ); ?></strong>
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
						<strong><?php esc_html_e( 'Action Required:', 'darkaa-qr-tickets-check-in' ); ?></strong>
						<p><?php esc_html_e( 'Save this form to finalize establishing the event registry on Trak.', 'darkaa-qr-tickets-check-in' ); ?></p>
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
							<?php esc_html_e( 'Integration Settings', 'darkaa-qr-tickets-check-in' ); ?>
						</h3>

						<div class="wpqrt-form-group" style="margin-bottom: 24px;">
							<label class="wpqrt-switch-wrapper">
								<span class="wpqrt-switch-control">
									<input type="checkbox" name="<?php echo esc_attr( $field_prefix ); ?>[enabled]" value="1" <?php checked( $enabled ); ?> />
									<span class="wpqrt-switch-slider"></span>
								</span>
								<span class="wpqrt-switch-label-group">
									<span class="wpqrt-switch-title"><?php esc_html_e( 'Enable Electronic Ticketing', 'darkaa-qr-tickets-check-in' ); ?></span>
									<span class="wpqrt-switch-desc"><?php esc_html_e( 'Create secure QR-coded PDF cards for submissions originating from this form.', 'darkaa-qr-tickets-check-in' ); ?></span>
								</span>
							</label>
						</div>

						<div class="wpqrt-fields-row">
							<div class="wpqrt-field">
								<label for="wpqrt-title"><?php esc_html_e( 'Project / Event Title', 'darkaa-qr-tickets-check-in' ); ?></label>
								<input type="text" id="wpqrt-title" name="<?php echo esc_attr( $field_prefix ); ?>[title]" value="<?php echo esc_attr( $title ); ?>" placeholder="<?php esc_attr_e( 'e.g. Annual Conference 2026', 'darkaa-qr-tickets-check-in' ); ?>">
							</div>

							<div class="wpqrt-field">
								<label for="wpqrt-email-field"><?php esc_html_e( 'Email Field Name', 'darkaa-qr-tickets-check-in' ); ?></label>
								<select id="wpqrt-email-field" name="<?php echo esc_attr( $field_prefix ); ?>[email_field]">
									<option value="" <?php selected( $email_field, '' ); ?>><?php esc_html_e( '— Select a field —', 'darkaa-qr-tickets-check-in' ); ?></option>
									<?php foreach ( $field_names as $name ) : ?>
										<option value="<?php echo esc_attr( $name ); ?>" <?php selected( $email_field, $name ); ?>><?php echo esc_html( $name ); ?></option>
									<?php endforeach; ?>
								</select>
								<span class="description"><?php esc_html_e( 'Choose the field that contains the attendee email address.', 'darkaa-qr-tickets-check-in' ); ?></span>
							</div>
						</div>

						<div class="wpqrt-fields-row">
							<div class="wpqrt-field">
								<label for="wpqrt-create-when-field"><?php esc_html_e( 'Only Create Ticket When', 'darkaa-qr-tickets-check-in' ); ?></label>
								<select id="wpqrt-create-when-field" name="<?php echo esc_attr( $field_prefix ); ?>[create_when_field]">
									<option value="" <?php selected( $create_when_field, '' ); ?>><?php esc_html_e( '— Every submission (no condition) —', 'darkaa-qr-tickets-check-in' ); ?></option>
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

					<!-- Card 2: Ticket Customizations -->
					<div class="wpqrt-section-card">
						<h3 class="wpqrt-section-title" style="margin-top:0;">
							<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:18px;height:18px;vertical-align:middle;margin-right:6px;">
								<path stroke-linecap="round" stroke-linejoin="round" d="M15 5v2m0 4v2m0 4v2M5 5a2 2 0 0 0-2 2v3a2 2 0 1 1 0 4v3a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-3a2 2 0 1 1 0-4V7a2 2 0 0 0-2-2H5z" />
							</svg>
							<?php esc_html_e( 'Ticket Personalization', 'darkaa-qr-tickets-check-in' ); ?>
						</h3>

						<div class="wpqrt-field" style="margin-bottom: 24px;">
							<label for="wpqrt-title-format"><?php esc_html_e( 'Ticket Display Caption Format', 'darkaa-qr-tickets-check-in' ); ?></label>
							<input type="text" id="wpqrt-title-format" name="<?php echo esc_attr( $field_prefix ); ?>[title_format]" value="<?php echo esc_attr( $title_format ); ?>">
							<span class="description"><?php esc_html_e( 'Mix text and tags to build the ticket caption. Use the buttons below to insert a field tag at the cursor position.', 'darkaa-qr-tickets-check-in' ); ?></span>
							<div class="wpqrt-tags-picker">
								<?php foreach ( $field_names as $i => $name ) : ?>
									<button type="button" class="button button-small wpqrt-insert-tag" data-tag="<?php echo esc_attr( '{' . $name . '}' ); ?>">
										<?php echo esc_html( $name ); ?>
									</button>
								<?php endforeach; ?>
							</div>
						</div>

						<div class="wpqrt-form-group" style="margin-bottom: 16px;">
							<label class="wpqrt-switch-wrapper">
								<span class="wpqrt-switch-control">
									<input type="checkbox" name="<?php echo esc_attr( $field_prefix ); ?>[send_pdf]" value="1" <?php checked( ! empty( $settings['send_pdf'] ) ); ?> />
									<span class="wpqrt-switch-slider"></span>
								</span>
								<span class="wpqrt-switch-label-group">
									<span class="wpqrt-switch-title"><?php esc_html_e( 'Email PDF Attachment', 'darkaa-qr-tickets-check-in' ); ?></span>
									<span class="wpqrt-switch-desc"><?php esc_html_e( 'Automatically include the issued PDF ticket inside transactional mail layouts.', 'darkaa-qr-tickets-check-in' ); ?></span>
								</span>
							</label>
						</div>

					</div>

				</div>

				<!-- Right Column: Portal Dashboard -->
				<div class="wpqrt-admin-sidebar">
					<div class="wpqrt-section-card">
						<h3 class="wpqrt-section-title" style="margin-top:0;">
							<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:18px;height:18px;vertical-align:middle;margin-right:6px;">
								<path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z" />
							</svg>
							<?php esc_html_e( 'Live Event Dashboard', 'darkaa-qr-tickets-check-in' ); ?>
						</h3>

						<div style="margin-bottom: 20px;">
							<span style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--wpqrt-text-muted); display: block; margin-bottom: 8px;"><?php esc_html_e( 'Tracking Status', 'darkaa-qr-tickets-check-in' ); ?></span>
							<?php if ( $event_key ) : ?>
								<span class="wpqrt-status wpqrt-status-connected" style="width: 100%; box-sizing: border-box; justify-content: center;">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" style="margin: 0 6px 0 0;"><polyline points="20 6 9 17 4 12"></polyline></svg>
									<?php esc_html_e( 'Registry Active', 'darkaa-qr-tickets-check-in' ); ?>
								</span>
							<?php elseif ( $enabled ) : ?>
								<span class="wpqrt-status wpqrt-status-pending" style="width: 100%; box-sizing: border-box; justify-content: center;">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="margin: 0 6px 0 0;"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
									<?php esc_html_e( 'Pending Form Save', 'darkaa-qr-tickets-check-in' ); ?>
								</span>
							<?php else : ?>
								<span class="wpqrt-status wpqrt-status-disconnected" style="width: 100%; box-sizing: border-box; justify-content: center;">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="margin: 0 6px 0 0;"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
									<?php esc_html_e( 'Tracking Disabled', 'darkaa-qr-tickets-check-in' ); ?>
								</span>
							<?php endif; ?>
						</div>

						<?php if ( $event_key ) : ?>
							<p style="font-size: 12.5px; line-height: 1.45; color: var(--wpqrt-text-muted); margin: 0 0 16px 0;">
								<?php esc_html_e( 'Use the links below to design your tickets, monitor registrations in real-time, configure staff scanners, and manage billing limits.', 'darkaa-qr-tickets-check-in' ); ?>
							</p>
							<div class="wpqrt-dashboard-links">
								<?php $this->render_project_links( $urls ); ?>
							</div>
						<?php else : ?>
							<div class="wpqrt-guide-box" style="padding: 14px; border-left-width: 3px; font-size: 12.5px; line-height: 1.4; color: var(--wpqrt-text-muted); margin: 0;">
								<?php esc_html_e( 'Connect this form to Trak QR Code tracking by enabling electronic ticketing, supplying configuration elements, and saving this form.', 'darkaa-qr-tickets-check-in' ); ?>
							</div>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	public function save_global_settings() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['wpqrt_global_nonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpqrt_global_nonce'] ) ), 'wpqrt_save_global_settings' ) ) {
			return;
		}

		$api_key = isset( $_POST['wpqrt_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['wpqrt_api_key'] ) ) : '';
		update_option( 'wpqrt_cf7_api_key', $api_key, false );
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

		$form_id = $contact_form->id();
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
		$parts = explode( ':', $form_key );
		if ( count( $parts ) !== 2 ) {
			return $save_ok;
		}
		list( $slug, $form_id ) = $parts;

		$integration = WPQRT_Core::get_instance()->get_integration_by_slug( $slug );
		if ( ! $integration ) {
			return $save_ok;
		}

		$existing = WPQRT_Settings::get_form_settings( $form_key );
		$enabled = isset( $input['enabled'] );

		$settings = [
			'enabled'        => $enabled,
			'title'          => isset( $input['title'] ) ? sanitize_text_field( $input['title'] ) : '',
			'email_field'    => isset( $input['email_field'] ) ? sanitize_text_field( $input['email_field'] ) : 'Email',
			'title_format'   => isset( $input['title_format'] ) ? sanitize_text_field( $input['title_format'] ) : '',
			'send_pdf'       => isset( $input['send_pdf'] ),
			'create_when_field' => isset( $input['create_when_field'] ) ? sanitize_text_field( $input['create_when_field'] ) : '',
			'create_when_value' => isset( $input['create_when_value'] ) ? sanitize_text_field( $input['create_when_value'] ) : '',
			'event_key'      => ! empty( $existing['event_key'] ) ? $existing['event_key'] : '',
			'urls'           => ! empty( $existing['urls'] ) && is_array( $existing['urls'] ) ? $existing['urls'] : [],
			'last_error'     => '',
			'field_signature'=> '',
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
		$settings['field_signature'] = md5( wp_json_encode( $form_fields ) );

		if ( empty( $settings['title'] ) ) {
			$title = '';
			foreach ( $integration->list_forms() as $f ) {
				if ( (string) $f['id'] === (string) $form_id ) {
					$title = $f['title'];
					break;
				}
			}
			$settings['title'] = $title ? $title : 'Form ' . $form_id;
		}

		if ( empty( $settings['title_format'] ) ) {
			$names = array_slice( array_column( $form_fields, 'name' ), 0, 2 );
			if ( empty( $names ) ) {
				$settings['title_format'] = '{Email}';
			} else {
				$settings['title_format'] = implode( ' ', array_map( function ( $name ) {
					return '{' . $name . '}';
				}, $names ) );
			}
		}

		$field_names = array_column( $form_fields, 'name' );
		$title_format_tags = [];
		if ( preg_match_all( '/\{([^}]+)\}/', $settings['title_format'], $matches ) ) {
			$title_format_tags = $matches[1];
		}
		$missing_tags = array_diff( $title_format_tags, $field_names );

		// Validate the ticket condition before any branch that persists settings,
		// so a half or stale condition can never be saved.
		if ( ( $settings['create_when_field'] === '' ) !== ( $settings['create_when_value'] === '' ) ) {
			$settings['last_error'] = __( 'Choose both a field and a value for the ticket condition, or clear both.', 'darkaa-qr-tickets-check-in' );
			WPQRT_Settings::save_form_settings( $form_key, $settings );
			return $save_ok;
		}
		if ( ! empty( $settings['create_when_field'] ) && ! in_array( $settings['create_when_field'], $field_names, true ) ) {
			$settings['create_when_field'] = '';
			$settings['create_when_value'] = '';
			$settings['last_error'] = __( 'The selected ticket condition field does not match any current form field, so the condition was cleared.', 'darkaa-qr-tickets-check-in' );
			WPQRT_Settings::save_form_settings( $form_key, $settings );
			return $save_ok;
		}

		if ( ! empty( $settings['email_field'] ) && ! in_array( $settings['email_field'], $field_names, true ) ) {
			$settings['last_error'] = __( 'The selected Email Field Name does not match any current form field.', 'darkaa-qr-tickets-check-in' );
			WPQRT_Settings::save_form_settings( $form_key, $settings );
			return $save_ok;
		}
		if ( ! empty( $missing_tags ) ) {
			$settings['last_error'] = sprintf(
				/* translators: %s: comma-separated list of missing tag names */
				__( 'The Ticket Display Caption Format uses tags that are not current form fields: %s. Update or remove these tags before saving.', 'darkaa-qr-tickets-check-in' ),
				esc_html( implode( ', ', $missing_tags ) )
			);
			WPQRT_Settings::save_form_settings( $form_key, $settings );
			return $save_ok;
		}

		$payload = self::build_event_payload_generic( $form_key, $settings, $form_fields );
		$client = new WPQRT_API_Client( get_option( 'wpqrt_cf7_api_key', '' ) );

		if ( empty( $settings['event_key'] ) ) {
			$result = $client->create_event( $payload );
			if ( $result['success'] ) {
				$settings['event_key'] = $result['data']['eventKey'] ?? '';
				$settings['urls'] = isset( $result['data']['urls'] ) && is_array( $result['data']['urls'] ) ? $result['data']['urls'] : [];
				$settings['metadata_version'] = WPQRT_VERSION;
			} else {
				$settings['last_error'] = $result['message'];
			}
		} else {
			$patch = self::build_event_update_payload( $form_key, $settings, $form_fields );
			$result = $client->update_event( $settings['event_key'], $patch );
			if ( $result['success'] ) {
				$settings['metadata_version'] = WPQRT_VERSION;
			} else {
				$settings = array_merge( $existing, [
					'enabled'           => true,
					'create_when_field' => $settings['create_when_field'],
					'create_when_value' => $settings['create_when_value'],
					'last_error'        => $result['message'],
				] );
			}
		}

		$save_ok = empty( $settings['last_error'] );
		WPQRT_Settings::save_form_settings( $form_key, $settings );
		return $save_ok;
	}

	private static function build_event_payload_generic( $form_key, $settings, $form_fields ) {
		$title = $settings['title'];
		return [
			'title'         => $title,
			'eventId'       => home_url( '/?wpqrt_form=' . $form_key ),
			'source'        => self::EVENT_SOURCE,
			'creatorInfo'   => [
				'email'          => get_option( 'admin_email' ),
				'emailSubject'   => 'Your ticket for ' . $title,
				'emailBody'      => 'Thanks for registering. Your ticket is attached.',
				'emailFieldName' => $settings['email_field'],
				'ip'             => self::get_request_ip(),
				'wpFormPlugin'   => self::get_form_plugin_slug( $form_key ),
			],
			'formFields'    => $form_fields,
			'titleFormat'   => $settings['title_format'],
		];
	}

	private static function build_event_update_payload( $form_key, $settings, $form_fields ) {
		return [
			'source'         => self::EVENT_SOURCE,
			'wpFormPlugin'   => self::get_form_plugin_slug( $form_key ),
			'ip'             => self::get_request_ip(),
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
			<a href="<?php echo esc_url( $urls[ $key ] ); ?>" class="wpqrt-link-card" target="_blank" rel="noopener">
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
