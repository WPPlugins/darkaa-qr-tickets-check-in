<?php
/**
 * Server-side error reports to self-hosted Bugsink.
 *
 * Uses the Sentry PHP SDK with Strauss-prefixed namespaces
 * (Wpqrt_Vendor_*) so bundled copies never collide with other plugins.
 * Public DSN only; no visitor data is attached (send_default_pii off).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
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
			'dsn'              => WPQRT_BUGSINK_DSN,
			'environment'      => 'production',
			'release'          => defined( 'WPQRT_VERSION' ) ? WPQRT_VERSION : null,
			'send_default_pii' => false,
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
