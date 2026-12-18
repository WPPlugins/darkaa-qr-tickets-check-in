<?php
/**
 * Server-side error reports to self-hosted Bugsink.
 *
 * Uses the Sentry PHP SDK with Strauss-prefixed namespaces
 * (Wpqrt_Vendor_*) so bundled copies never collide with other plugins.
 * Public DSN only; no visitor data or form submission values are attached
 * (send_default_pii off, max_request_body_size none, request stripped).
 *
 * Automatic PHP errors are strictly scoped to errors thrown directly from
 * this plugin's own files so unrelated WordPress core, theme, or third-party
 * plugin notices are dropped.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Determine whether a Sentry event originated from this plugin.
 *
 * Events manually reported via wpqrt_report_error() carry the
 * wpqrt_origin=plugin tag. Automatic PHP errors/exceptions are kept only
 * when the topmost stack frame (throw site) belongs to this plugin's own
 * PHP files (excluding bundled vendor-prefixed SDK and Sentry transport code).
 *
 * @param \Wpqrt_Vendor_\Sentry\Event $event Sentry event.
 * @return bool
 */
function wpqrt_is_plugin_sentry_event( $event ) {
	$tags = method_exists( $event, 'getTags' ) ? (array) $event->getTags() : [];
	if ( isset( $tags['wpqrt_origin'] ) && 'plugin' === $tags['wpqrt_origin'] ) {
		return true;
	}

	if ( ! defined( 'WPQRT_PLUGIN_DIR' ) || ! method_exists( $event, 'getExceptions' ) ) {
		return false;
	}

	$plugin_dirs = [ rtrim( str_replace( '\\', '/', WPQRT_PLUGIN_DIR ), '/' ) . '/' ];
	$real_dir    = realpath( WPQRT_PLUGIN_DIR );
	if ( false !== $real_dir ) {
		$normalized_real = rtrim( str_replace( '\\', '/', $real_dir ), '/' ) . '/';
		if ( ! in_array( $normalized_real, $plugin_dirs, true ) ) {
			$plugin_dirs[] = $normalized_real;
		}
	}

	foreach ( (array) $event->getExceptions() as $exception ) {
		if ( ! is_object( $exception ) || ! method_exists( $exception, 'getStacktrace' ) ) {
			continue;
		}
		$stacktrace = $exception->getStacktrace();
		if ( ! is_object( $stacktrace ) || ! method_exists( $stacktrace, 'getFrames' ) ) {
			continue;
		}
		$frames = (array) $stacktrace->getFrames();
		if ( empty( $frames ) ) {
			continue;
		}
		// Sentry stores stack frames oldest-first, so the last frame is the throw site.
		// Checking the throw site avoids capturing third-party errors thrown inside
		// WordPress hooks invoked by this plugin (wp_mail, wp_remote_request, etc.).
		$top_frame = end( $frames );
		if ( ! is_object( $top_frame ) ) {
			continue;
		}
		$candidates = [];
		if ( method_exists( $top_frame, 'getAbsoluteFilePath' ) && $top_frame->getAbsoluteFilePath() ) {
			$candidates[] = str_replace( '\\', '/', (string) $top_frame->getAbsoluteFilePath() );
		}
		if ( method_exists( $top_frame, 'getFile' ) && $top_frame->getFile() ) {
			$candidates[] = str_replace( '\\', '/', (string) $top_frame->getFile() );
		}
		foreach ( $candidates as $file ) {
			if ( '' === $file ) {
				continue;
			}
			foreach ( $plugin_dirs as $dir ) {
				if ( 0 === strpos( $file, $dir ) ) {
					$rel = substr( $file, strlen( $dir ) );
					if ( 0 === strpos( $rel, 'vendor-prefixed/' ) || 'includes/class-wpqrt-sentry-transport.php' === $rel ) {
						return false;
					}
					return true;
				}
			}
		}
	}

	return false;
}

/**
 * Redact URLs, email addresses, and server paths from telemetry strings.
 *
 * @param string $text Raw text.
 * @param int    $max_len Maximum character length.
 * @return string
 */
function wpqrt_scrub_telemetry_text( $text, $max_len = 300 ) {
	$text = (string) $text;
	$text = preg_replace( '#https?://\S+#i', '[url]', $text );
	$text = preg_replace( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', (string) $text );
	// Scrub server filesystem paths while preserving relative API routes like /events-partners/verify.
	$text = preg_replace( '#/(?:var|home|srv|usr|tmp|etc|opt|mnt|root|app|Users|Library)/[^\s]+#', '[path]', (string) $text );
	$text = preg_replace( '#(?:/[^\s]+)?/wp-(?:content|includes|admin)/[^\s]*#i', '[path]', (string) $text );
	$text = preg_replace( '#[A-Za-z]:\\\\[^\s]+#', '[path]', (string) $text );
	$text = trim( (string) $text );
	if ( function_exists( 'mb_substr' ) ) {
		return mb_substr( $text, 0, $max_len );
	}
	return substr( $text, 0, $max_len );
}

function wpqrt_init_error_tracking() {
	if ( ! apply_filters( 'wpqrt_bugsink_enabled', true ) ) {
		return;
	}

	if ( ! defined( 'WPQRT_BUGSINK_DSN' ) || ! WPQRT_BUGSINK_DSN ) {
		return;
	}

	if ( ! class_exists( 'Wpqrt_Vendor_\\Sentry\\Client' ) ) {
		return;
	}

	$options = new \Wpqrt_Vendor_\Sentry\Options(
		[
			'dsn'                   => WPQRT_BUGSINK_DSN,
			'environment'           => 'production',
			'release'               => defined( 'WPQRT_VERSION' ) ? WPQRT_VERSION : null,
			'send_default_pii'      => false,
			'max_request_body_size' => 'none',
			'before_send'           => function ( \Wpqrt_Vendor_\Sentry\Event $event ) {
				if ( ! wpqrt_is_plugin_sentry_event( $event ) ) {
					return null;
				}
				// Strip HTTP request metadata/POST bodies so visitor form values
				// can never be sent to Bugsink by Sentry's RequestIntegration.
				if ( method_exists( $event, 'setRequest' ) ) {
					$event->setRequest( [] );
				}
				return $event;
			},
		]
	);
	$builder = new \Wpqrt_Vendor_\Sentry\ClientBuilder( $options );
	// WP HTTP transport: php-http/discovery cannot see prefixed clients.
	$builder->setTransportFactory( new WPQRT_Sentry_Transport_Factory() );

	\Wpqrt_Vendor_\Sentry\SentrySdk::getCurrentHub()->bindClient( $builder->getClient() );

	$hub = \Wpqrt_Vendor_\Sentry\SentrySdk::getCurrentHub();
	$hub->configureScope(
		function ( \Wpqrt_Vendor_\Sentry\State\Scope $scope ) {
			$scope->setTag( 'app', 'ct-wp-event-tickets' );
		}
	);
}

/**
 * Report a plugin operational error (API failure, PDF failure, etc.) to Bugsink.
 *
 * Strips sensitive keys, scrubs URLs/emails/paths, caps reports per PHP request,
 * and never throws.
 *
 * @param string $category Short machine-readable category (e.g. api_error, pdf_attachment_failed).
 * @param string $message  Error summary (scrubbed before sending).
 * @param array  $context  Safe non-PII diagnostic context.
 * @param string $level    'error' or 'warning'.
 */
function wpqrt_report_error( $category, $message, array $context = [], $level = 'error' ) {
	static $reported_count = 0;

	if ( $reported_count >= 3 ) {
		return;
	}

	if ( function_exists( 'apply_filters' ) && ! apply_filters( 'wpqrt_bugsink_enabled', true ) ) {
		return;
	}

	if ( ! class_exists( 'Wpqrt_Vendor_\\Sentry\\SentrySdk' ) ) {
		return;
	}

	$hub = \Wpqrt_Vendor_\Sentry\SentrySdk::getCurrentHub();
	if ( ! method_exists( $hub, 'getClient' ) || null === $hub->getClient() ) {
		return;
	}

	$blocked_substrings = [ 'key', 'email', 'mail', 'token', 'secret', 'pass', 'auth', 'body', 'attach', 'url', 'raw_error' ];
	$safe_context       = [];
	foreach ( $context as $key => $value ) {
		$lower   = strtolower( (string) $key );
		$blocked = false;
		foreach ( $blocked_substrings as $needle ) {
			if ( false !== strpos( $lower, $needle ) ) {
				$blocked = true;
				break;
			}
		}
		if ( $blocked ) {
			continue;
		}
		if ( is_scalar( $value ) || null === $value ) {
			$safe_context[ (string) $key ] = is_string( $value ) ? wpqrt_scrub_telemetry_text( $value, 200 ) : $value;
		}
	}

	$safe_message  = wpqrt_scrub_telemetry_text( $message, 300 );
	$safe_category = wpqrt_scrub_telemetry_text( $category, 64 );
	$reported_count++;

	try {
		$hub->withScope(
			function ( \Wpqrt_Vendor_\Sentry\State\Scope $scope ) use ( $safe_category, $safe_message, $safe_context, $level ) {
				$scope->setTag( 'wpqrt_origin', 'plugin' );
				$scope->setTag( 'category', $safe_category );
				$scope->setTag( 'php_version', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION );
				if ( function_exists( 'get_bloginfo' ) ) {
					$scope->setTag( 'wp_version', (string) get_bloginfo( 'version' ) );
				}
				if ( ! empty( $safe_context ) ) {
					$scope->setExtras( $safe_context );
				}
				$severity = 'warning' === $level
					? \Wpqrt_Vendor_\Sentry\Severity::warning()
					: \Wpqrt_Vendor_\Sentry\Severity::error();
				\Wpqrt_Vendor_\Sentry\SentrySdk::getCurrentHub()->captureMessage( $safe_message, $severity );
			}
		);
	} catch ( \Throwable $e ) {
		// Telemetry must never break site requests.
	}
}
