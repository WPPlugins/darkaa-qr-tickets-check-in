<?php
/**
 * Core plugin class.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WPQRT_Core {
	private static $instance = null;
	private $integrations = [];

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		$this->includes();
		$this->load_integrations();
		$this->init_hooks();
	}

	private function includes() {
		require_once WPQRT_PLUGIN_DIR . 'includes/class-wpqrt-settings.php';
		require_once WPQRT_PLUGIN_DIR . 'includes/class-wpqrt-api-client.php';
		require_once WPQRT_PLUGIN_DIR . 'includes/class-wpqrt-admin-settings.php';
		require_once WPQRT_PLUGIN_DIR . 'includes/class-wpqrt-submission-handler.php';

		// Load Integrations
		require_once WPQRT_PLUGIN_DIR . 'includes/integrations/class-wpqrt-integration-base.php';
		foreach ( glob( WPQRT_PLUGIN_DIR . 'includes/integrations/class-wpqrt-integration-*.php' ) as $file ) {
			if ( false === strpos( $file, 'integration-base' ) ) {
				require_once $file;
			}
		}
	}

	private function load_integrations() {
		$classes = [
			'WPQRT_Integration_CF7',
			'WPQRT_Integration_WPForms',
			'WPQRT_Integration_FluentForms',
			'WPQRT_Integration_Forminator',
			'WPQRT_Integration_Formidable',
			'WPQRT_Integration_NinjaForms',
		];
		foreach ( $classes as $class ) {
			if ( class_exists( $class ) ) {
				$this->integrations[] = new $class();
			}
		}
	}

	public function get_integrations() {
		return $this->integrations;
	}

	public function get_integration_by_slug( $slug ) {
		foreach ( $this->integrations as $integration ) {
			if ( $integration->slug() === $slug ) {
				return $integration;
			}
		}
		return null;
	}

	private function init_hooks() {
		new WPQRT_Admin_Settings();
		$handler = new WPQRT_Submission_Handler();
		$handler->register_hooks( $this->integrations );
	}
}
