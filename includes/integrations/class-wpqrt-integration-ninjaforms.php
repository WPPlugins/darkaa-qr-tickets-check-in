<?php
/**
 * Ninja Forms integration.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_Integration_NinjaForms extends WPQRT_Integration_Base {

	/** Form IDs already processed in this request, so email actions and after_submission never ticket twice. */
	private $handled_forms = [];

	public function slug() {
		return 'ninjaforms';
	}

	public function label() {
		return 'Ninja Forms';
	}

	public function is_available() {
		return function_exists( 'Ninja_Forms' ) || class_exists( 'Ninja_Forms' );
	}

	public function list_forms() {
		$forms = [];
		if ( ! function_exists( 'Ninja_Forms' ) ) {
			return $forms;
		}
		foreach ( Ninja_Forms()->form()->get_forms() as $form ) {
			$forms[] = [ 'id' => $form->get_id(), 'title' => $form->get_setting( 'title' ) ];
		}
		return $forms;
	}

	public function get_form_fields( $form_id ) {
		$fields = [];
		if ( ! function_exists( 'Ninja_Forms' ) ) {
			return $fields;
		}
		$form = Ninja_Forms()->form( $form_id )->get();
		if ( ! $form ) {
			return $fields;
		}
		$form_fields = Ninja_Forms()->form( $form_id )->get_fields();
		foreach ( (array) $form_fields as $f ) {
			$name = $f->get_setting( 'label' ) ? trim( $f->get_setting( 'label' ) ) : $f->get_setting( 'key' );
			if ( $name === '' ) {
				$name = 'field_' . $f->get_id();
			}
			$type = $f->get_setting( 'type' );
			if ( in_array( $type, [ 'submit', 'file_upload', 'hr', 'html' ], true ) ) {
				continue;
			}
			$editor = 'line';
			if ( in_array( $type, [ 'select', 'radio', 'checkbox', 'listselect', 'listcheckbox', 'listradio' ], true ) ) {
				$editor = 'select';
			} elseif ( $type === 'textarea' ) {
				$editor = 'text';
			}
			$field = [
				'name'     => $name,
				'editor'   => $editor,
				'is_email' => ( 'email' === $type ),
			];
			if ( $editor === 'select' ) {
				$options = $f->get_setting( 'options' );
				if ( is_array( $options ) ) {
					$vals = [];
					foreach ( $options as $option ) {
						if ( isset( $option['label'] ) && '' !== trim( $option['label'] ) ) {
							$vals[] = trim( $option['label'] );
						}
					}
					if ( ! empty( $vals ) ) {
						$field['values'] = $vals;
					}
				}
			}
			$fields[] = $field;
		}
		return $fields;
	}

	public function register_hooks( $handler ) {
		// Email actions fire BEFORE ninja_forms_after_submission, so create the
		// ticket on the first email attachment filter pass and dedupe by form ID
		// for this request (hook field shapes can differ across Ninja Forms hooks).
		add_filter( 'ninja_forms_action_email_attachments', function( $attachments, $data, $settings ) use ( $handler ) {
			$form_id = isset( $data['form_id'] ) ? (int) $data['form_id'] : ( isset( $data['settings']['form_id'] ) ? (int) $data['settings']['form_id'] : 0 );
			if ( $form_id && ! empty( $data['fields'] ) ) {
				$this->process_once( $handler, $form_id, $data );
			}
			return $handler->add_attachments( $attachments, 'ninjaforms', $form_id );
		}, 10, 3 );

		// Fallback for Ninja Forms with no Email action (or where Email action did not fire).
		add_action( 'ninja_forms_after_submission', function( $form_data ) use ( $handler ) {
			$form_id = isset( $form_data['form_id'] ) ? (int) $form_data['form_id'] : 0;
			if ( ! $form_id ) {
				return;
			}
			$this->process_once( $handler, $form_id, $form_data );
		}, 20, 1 );
	}

	private function process_once( $handler, $form_id, $data ) {
		if ( isset( $this->handled_forms[ $form_id ] ) ) {
			return;
		}
		$this->handled_forms[ $form_id ] = true;
		$fields_list = $this->extract_submission_fields( $data );
		$handler->process_submission( 'ninjaforms', $form_id, $fields_list );
	}

	public function extract_submission_fields( ...$args ) {
		$form_data = $args[0];
		$list = [];
		foreach ( (array) ( isset( $form_data['fields'] ) ? $form_data['fields'] : [] ) as $field ) {
			$label = isset( $field['label'] ) ? $field['label'] : ( isset( $field['key'] ) ? $field['key'] : '' );
			$value = isset( $field['value'] ) ? $field['value'] : '';
			$type  = isset( $field['type'] ) ? $field['type'] : '';
			if ( in_array( $type, [ 'submit', 'file_upload', 'hr', 'html' ], true ) ) {
				continue;
			}
			$list[] = [
				'kind' => mb_substr( $label, 0, 100 ),
				'val'  => mb_substr( is_array( $value ) ? implode( ', ', $value ) : (string) $value, 0, 500 ),
			];
		}
		return $list;
	}
}
