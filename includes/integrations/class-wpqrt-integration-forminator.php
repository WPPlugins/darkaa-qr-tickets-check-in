<?php
/**
 * Forminator integration.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_Integration_Forminator extends WPQRT_Integration_Base {

	public function slug() {
		return 'forminator';
	}

	public function label() {
		return 'Forminator';
	}

	public function is_available() {
		return class_exists( 'Forminator_API' ) || defined( 'FORMINATOR_VERSION' );
	}

	public function list_forms() {
		$forms = [];
		if ( ! class_exists( 'Forminator_API' ) ) {
			return $forms;
		}
		$models = Forminator_API::get_forms( null, 1, 9999 );
		foreach ( (array) $models as $model ) {
			$id    = is_object( $model ) && isset( $model->id ) ? $model->id : 0;
			$title = '';
			if ( is_object( $model ) ) {
				$title = method_exists( $model, 'get_form_name' ) ? $model->get_form_name() : ( isset( $model->name ) ? $model->name : '' );
				if ( '' === $title && isset( $model->settings['formName'] ) ) {
					$title = $model->settings['formName'];
				}
			}
			$forms[] = [ 'id' => $id, 'title' => $title ];
		}
		return $forms;
	}

	public function get_form_fields( $form_id ) {
		$fields = [];
		if ( ! class_exists( 'Forminator_API' ) ) {
			return $fields;
		}
		$model = Forminator_API::get_form( $form_id );
		if ( ! is_object( $model ) || ! method_exists( $model, 'get_fields' ) ) {
			return $fields;
		}
		foreach ( (array) $model->get_fields() as $f ) {
			$name = '';
			if ( is_object( $f ) && isset( $f->raw ) && is_array( $f->raw ) && ! empty( $f->raw['field_label'] ) ) {
				$name = $f->raw['field_label'];
			} elseif ( is_object( $f ) && method_exists( $f, 'get_label' ) ) {
				$name = (string) $f->get_label();
			}
			if ( $name === '' ) {
				$name = isset( $f->slug ) ? $f->slug : 'field';
			}
			$type = is_object( $f ) && isset( $f->raw['type'] ) ? (string) $f->raw['type'] : '';
			if ( in_array( $type, [ 'submit', 'upload', 'html', 'page-break' ], true ) ) {
				continue;
			}
			$editor = 'line';
			if ( in_array( $type, [ 'select', 'radio', 'checkbox' ], true ) ) {
				$editor = 'select';
			} elseif ( $type === 'textarea' ) {
				$editor = 'text';
			}
			$field = [
				'name'   => $name,
				'editor' => $editor,
			];
			if ( $editor === 'select' && is_object( $f ) && ! empty( $f->raw['options'] ) && is_array( $f->raw['options'] ) ) {
				$vals = [];
				foreach ( $f->raw['options'] as $option ) {
					if ( isset( $option['label'] ) && '' !== trim( $option['label'] ) ) {
						$vals[] = trim( $option['label'] );
					}
				}
				if ( ! empty( $vals ) ) {
					$field['values'] = $vals;
				}
			}
			$fields[] = $field;
		}
		return $fields;
	}

	public function register_hooks( $handler ) {
		add_action( 'forminator_custom_form_submit_before_set_fields', function() use ( $handler ) {
			$args        = func_get_args();
			$entry       = null;
			$form_id     = 0;
			$field_data  = [];
			foreach ( $args as $arg ) {
				if ( is_numeric( $arg ) && ! $form_id ) {
					$form_id = (int) $arg;
				} elseif ( is_object( $arg ) && null === $entry ) {
					$entry = $arg;
				} elseif ( is_array( $arg ) && ! $field_data ) {
					$field_data = $arg;
				}
			}
			$fields_list = $this->extract_submission_fields( $form_id, $field_data );
			$handler->process_submission( 'forminator', $form_id, $fields_list );
		}, 30, 3 );

		add_action( 'forminator_custom_form_mail_before_send_mail', function( $front_mail, $custom_form, $data, $entry ) use ( $handler ) {
			$form_id = (int) $custom_form->id;
			add_filter( 'wp_mail', function( $args ) use ( $handler, $form_id ) {
				if ( ! isset( $args['attachments'] ) || ! is_array( $args['attachments'] ) ) {
					$args['attachments'] = [];
				}
				$args['attachments'] = $handler->add_attachments( $args['attachments'], 'forminator', $form_id );
				return $args;
			} );
		}, 10, 4 );
	}

	public function extract_submission_fields( ...$args ) {
		$form_id = $args[0];
		$field_data = $args[1];
		
		$labels = [];
		if ( class_exists( 'Forminator_API' ) && $form_id ) {
			$model = Forminator_API::get_form( $form_id );
			if ( is_object( $model ) && method_exists( $model, 'get_fields' ) ) {
				foreach ( (array) $model->get_fields() as $field ) {
					$slug  = isset( $field->slug ) ? $field->slug : '';
					$label = '';
					if ( is_object( $field ) && isset( $field->raw ) && is_array( $field->raw ) && ! empty( $field->raw['field_label'] ) ) {
						$label = $field->raw['field_label'];
					} elseif ( is_object( $field ) && method_exists( $field, 'get_label' ) ) {
						$label = (string) $field->get_label();
					}
					if ( '' !== $slug && '' !== $label ) {
						$labels[ $slug ] = $label;
					}
				}
			}
		}

		$list = [];
		foreach ( $field_data as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['name'] ) ) {
				continue;
			}
			$name  = $item['name'];
			$label = isset( $labels[ $name ] ) ? $labels[ $name ] : $name;
			$value = isset( $item['value'] ) ? $item['value'] : '';
			$list[] = [
				'kind' => mb_substr( $label, 0, 100 ),
				'val'  => mb_substr( is_array( $value ) ? implode( ', ', $value ) : (string) $value, 0, 500 ),
			];
		}
		return $list;
	}
}
