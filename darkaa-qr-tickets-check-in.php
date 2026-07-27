<?php
/**
 * Plugin Name:       Darkaa QR Tickets Check-In
 * Plugin URI:        https://blog.darkaa.com/darkaa-qr-tickets-check-in-wordpress-plugin/
 * Description:       Create QR tickets and check-in from Contact Form 7, WPForms, Fluent Forms, Forminator, Formidable Forms, and Ninja Forms. Each form becomes a Trak event with QR-coded PDF tickets, check-in links, and attendee reports.
 * Version:           1.0.0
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

define( 'WPQRT_VERSION', '1.0.0' );
define( 'WPQRT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPQRT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WPQRT_TEXT_DOMAIN', 'darkaa-qr-tickets-check-in' );

function wpqrt_plugin() {
	require_once WPQRT_PLUGIN_DIR . 'includes/class-wpqrt-core.php';
	return WPQRT_Core::get_instance();
}
add_action( 'plugins_loaded', 'wpqrt_plugin' );
