<?php
/**
 * Plugin Name:       Darkaa QR Tickets Check-In
 * Plugin URI:        https://blog.darkaa.com/darkaa-qr-tickets-check-in-wordpress-plugin/
 * Description:       Create QR tickets and check-in from Contact Form 7, WPForms, Fluent Forms, Forminator, Formidable Forms, and Ninja Forms. Each form becomes a Trak event with QR-coded PDF tickets, check-in links, and attendee reports.
 * Version:           1.0.4
 * Requires at least: 5.5
 * Requires PHP:      7.2
 * Author:            Darkaa
 * Author URI:        https://blog.darkaa.com/about-darkaa/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       darkaa-qr-tickets-check-in
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPQRT_VERSION', '1.0.4' );
define( 'WPQRT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPQRT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WPQRT_TEXT_DOMAIN', 'darkaa-qr-tickets-check-in' );

// Public browser DSN for error reports. Shipped to wp-admin pages; not a secret.
define( 'WPQRT_BUGSINK_DSN', 'https://cec9ca475bf94aaca10906836d9a3ed2@bugsink.darkaa.com/35' );

$wpqrt_prefixed_autoload = WPQRT_PLUGIN_DIR . 'vendor-prefixed/autoload.php';
// Error tracking needs PHP 8+: the bundled SDK references the native
// \Stringable interface, and the PHP 7 polyfill stubs are not shipped.
if ( PHP_VERSION_ID >= 80000 && file_exists( $wpqrt_prefixed_autoload ) ) {
	require_once $wpqrt_prefixed_autoload;
	require_once WPQRT_PLUGIN_DIR . 'includes/class-wpqrt-sentry-transport.php';
}
require_once WPQRT_PLUGIN_DIR . 'includes/class-wpqrt-error-tracking.php';
add_action( 'plugins_loaded', 'wpqrt_init_error_tracking', 1 );

function wpqrt_plugin() {
	require_once WPQRT_PLUGIN_DIR . 'includes/class-wpqrt-core.php';
	return WPQRT_Core::get_instance();
}
add_action( 'plugins_loaded', 'wpqrt_plugin' );
