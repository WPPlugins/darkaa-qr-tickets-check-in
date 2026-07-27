<?php
/**
 * Base class for form integrations.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class WPQRT_Integration_Base {

	/** Stable slug of the form integration. */
	abstract public function slug();

	/** Human readable label. */
	abstract public function label();

	/** Whether the form plugin is installed and active. */
	abstract public function is_available();

	/** List all forms from the form plugin. */
	abstract public function list_forms();

	/** Get fields of a specific form. */
	abstract public function get_form_fields( $form_id );

	/** Register hooks to intercept submission and attachment filtering. */
	abstract public function register_hooks( $handler );

	/** Extract field submissions in standard [kind => field_name, val => value] structure. */
	abstract public function extract_submission_fields( ...$args );

	/** Build form settings option key. */
	public function form_key( $form_id ) {
		return $this->slug() . ':' . $form_id;
	}
}
