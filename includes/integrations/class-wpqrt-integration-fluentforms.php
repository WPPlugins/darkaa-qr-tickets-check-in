<?php
/**
 * Fluent Forms integration.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_Integration_FluentForms extends WPQRT_Integration_Base {

	public function slug() {
		return 'fluentforms';
	}

	public function label() {
		return 'Fluent Forms';
	}

	public function is_available() {
		return defined( 'FLUENTFORM_VERSION' ) || function_exists( 'wpFluentForm' ) || function_exists( 'wpFluent' );
	}

	public function list_forms() {
		$forms = [];
		if ( ! function_exists( 'wpFluent' ) ) {
			return $forms;
		}
		$rows = wpFluent()->table( 'fluentform_forms' )->select( [ 'id', 'title' ] )->get();
		if ( is_object( $rows ) && method_exists( $rows, 'toArray' ) ) {
			$rows = $rows->toArray();
		}
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$id    = $row['id'] ?? null;
				$title = $row['title'] ?? '';
			} elseif ( is_object( $row ) ) {
				$id    = $row->id ?? null;
				$title = $row->title ?? '';
			} else {
				continue;
			}
			if ( null === $id ) {
				continue;
			}
			$forms[] = [ 'id' => $id, 'title' => $title ];
		}
		return $forms;
	}

	public function get_form_fields( $form_id ) {
		$fields = [];
		if ( ! function_exists( 'wpFluent' ) ) {
			return $fields;
		}
		$form = wpFluent()->table( 'fluentform_forms' )->find( $form_id );
		if ( ! $form ) {
			return $fields;
		}
		$form_fields_raw = is_array( $form ) ? ( $form['form_fields'] ?? '' ) : ( $form->form_fields ?? '' );
		if ( empty( $form_fields_raw ) ) {
			return $fields;
		}
		$form_fields = json_decode( $form_fields_raw, true );
		if ( ! is_array( $form_fields ) ) {
			return $fields;
		}
		
		$raw_fields = isset( $form_fields['fields'] ) ? $form_fields['fields'] : $form_fields;
		$flat_fields = [];
		$this->flatten_fluent_fields( $raw_fields, $flat_fields );

		foreach ( $flat_fields as $f ) {
			$name = '';
			if ( ! empty( $f['settings']['admin_field_label'] ) ) {
				$name = $f['settings']['admin_field_label'];
			} elseif ( ! empty( $f['settings']['label'] ) ) {
				$name = $f['settings']['label'];
			} elseif ( ! empty( $f['editor_options']['title'] ) ) {
				$name = $f['editor_options']['title'];
			}
			if ( $name === '' ) {
				$name = isset( $f['attributes']['name'] ) ? $f['attributes']['name'] : 'field';
			}
			
			$type = isset( $f['element'] ) ? (string) $f['element'] : '';
			if ( in_array( $type, [ 'submit', 'file_upload', 'custom_html', 'section_break', 'input_password', 'recaptcha', 'hcaptcha', 'turnstile' ], true ) ) {
				continue;
			}
			
			$editor = 'line';
			if ( in_array( $type, [ 'select', 'input_radio', 'input_checkbox', 'multi_select' ], true ) ) {
				$editor = 'select';
			} elseif ( $type === 'textarea' ) {
				$editor = 'text';
			}
			
			$field = [
				'name'     => $name,
				'editor'   => $editor,
				'is_email' => ( 'input_email' === $type ),
			];
			
			if ( $editor === 'select' && ! empty( $f['settings']['options'] ) && is_array( $f['settings']['options'] ) ) {
				$vals = [];
				foreach ( $f['settings']['options'] as $option ) {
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

	private function flatten_fluent_fields( $fields, &$flat ) {
		foreach ( (array) $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			if ( ! empty( $field['attributes']['name'] ) ) {
				$flat[] = $field;
			}
			if ( ! empty( $field['fields'] ) ) {
				$this->flatten_fluent_fields( $field['fields'], $flat );
			}
			if ( ! empty( $field['columns'] ) ) {
				foreach ( (array) $field['columns'] as $column ) {
					if ( isset( $column['fields'] ) ) {
						$this->flatten_fluent_fields( $column['fields'], $flat );
					}
				}
			}
		}
	}

	public function register_hooks( $handler ) {
		add_action( 'fluentform/submission_inserted', function( $entry_id, $form_data, $form ) use ( $handler ) {
			$form_id = is_object( $form ) ? $form->id : $form['id'];
			$fields_list = $this->extract_submission_fields( $form_data, $form );
			$handler->process_submission( 'fluentforms', $form_id, $fields_list );
		}, 10, 3 );

		add_filter( 'fluentform/filter_email_attachments', function( $emailAttachments, $notification, $form, $submittedData ) use ( $handler ) {
			$form_id = is_object( $form ) ? ( $form->id ?? 0 ) : ( is_array( $form ) ? ( $form['id'] ?? 0 ) : 0 );
			return $handler->add_attachments( $emailAttachments, 'fluentforms', $form_id );
		}, 10, 4 );
	}

	public function extract_submission_fields( ...$args ) {
		$form_data = $args[0];
		$form = $args[1] ?? null;

		$raw = [];
		if ( is_object( $form ) && isset( $form->form_fields ) ) {
			$raw = $form->form_fields;
		} elseif ( is_array( $form ) && isset( $form['form_fields'] ) ) {
			$raw = $form['form_fields'];
		}
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			$raw = [];
		}
		$labels       = [];
		$ignored_keys = [];
		$this->collect_field_meta( isset( $raw['fields'] ) ? $raw['fields'] : $raw, $labels, $ignored_keys );

		$list = [];
		foreach ( (array) $form_data as $key => $value ) {
			$key_str = (string) $key;
			if ( '' === $key_str || 0 === strpos( $key_str, '_' ) || isset( $ignored_keys[ $key_str ] ) ) {
				continue;
			}
			if ( is_array( $value ) && isset( $value['email'] ) ) {
				$value = $value['email'];
			}
			$flat_val = $this->flatten_submission_value( $value );
			$label    = isset( $labels[ $key_str ] ) ? $labels[ $key_str ] : $key_str;
			$list[]   = [
				'kind' => mb_substr( $label, 0, 100 ),
				'val'  => mb_substr( $flat_val, 0, 500 ),
			];
		}
		return $list;
	}

	private function flatten_submission_value( $value ) {
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		if ( is_object( $value ) ) {
			return method_exists( $value, '__toString' ) ? (string) $value : '';
		}
		if ( ! is_array( $value ) ) {
			return '';
		}
		$parts = [];
		foreach ( $value as $item ) {
			$piece = trim( $this->flatten_submission_value( $item ) );
			if ( '' !== $piece ) {
				$parts[] = $piece;
			}
		}
		return implode( ', ', $parts );
	}

	protected function collect_field_meta( $fields, array &$labels, array &$ignored_keys ) {
		$skip_types = [ 'submit', 'file_upload', 'custom_html', 'section_break', 'input_password', 'recaptcha', 'hcaptcha', 'turnstile' ];
		foreach ( (array) $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$name  = isset( $field['attributes']['name'] ) ? (string) $field['attributes']['name'] : '';
			$type  = isset( $field['element'] ) ? (string) $field['element'] : '';
			if ( '' !== $name && in_array( $type, $skip_types, true ) ) {
				$ignored_keys[ $name ] = true;
			}
			$label = '';
			if ( ! empty( $field['settings']['admin_field_label'] ) ) {
				$label = $field['settings']['admin_field_label'];
			} elseif ( ! empty( $field['settings']['label'] ) ) {
				$label = $field['settings']['label'];
			} elseif ( ! empty( $field['editor_options']['title'] ) ) {
				$label = $field['editor_options']['title'];
			}
			if ( '' !== $name && '' !== $label ) {
				$labels[ $name ] = $label;
			}
			if ( ! empty( $field['fields'] ) ) {
				$this->collect_field_meta( $field['fields'], $labels, $ignored_keys );
			}
			if ( ! empty( $field['columns'] ) ) {
				foreach ( (array) $field['columns'] as $column ) {
					if ( isset( $column['fields'] ) ) {
						$this->collect_field_meta( $column['fields'], $labels, $ignored_keys );
					}
				}
			}
		}
	}
}
