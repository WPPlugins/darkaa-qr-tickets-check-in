<?php
/**
 * Settings manager for form configs.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_Settings {
	const FORMS_OPTION = 'wpqrt_forms';

	public static function get_all_forms() {
		$saved = get_option( self::FORMS_OPTION, [] );
		return is_array( $saved ) ? $saved : [];
	}

	public static function get_form_settings( $form_key ) {
		$all = self::get_all_forms();
		if ( isset( $all[ $form_key ] ) && is_array( $all[ $form_key ] ) ) {
			return $all[ $form_key ];
		}

		return [];
	}

	public static function save_form_settings( $form_key, array $settings ) {
		$all = self::get_all_forms();
		$all[ $form_key ] = $settings;
		update_option( self::FORMS_OPTION, $all );
	}
}
