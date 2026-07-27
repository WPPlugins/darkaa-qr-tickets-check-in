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
			if ( in_array( $type, [ 'submit', 'file_upload', 'custom_html', 'section_break' ], true ) ) {
				continue;
			}
			
			$editor = 'line';
			if ( in_array( $type, [ 'select', 'input_radio', 'input_checkbox', 'multi_select' ], true ) ) {
				$editor = 'select';
			} elseif ( $type === 'textarea' ) {
				$editor = 'text';
			}
			
			$field = [
				'name'   => $name,
				'editor' => $editor,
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
			$form_id = is_object( $form ) ? $form->id : $form['id'];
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
		$labels = [];
		$this->collect_field_labels( isset( $raw['fields'] ) ? $raw['fields'] : $raw, $labels );

		$list = [];
		foreach ( (array) $form_data as $key => $value ) {
			if ( is_array( $value ) && isset( $value['email'] ) ) {
				$value = $value['email'];
			}
			if ( is_array( $value ) ) {
				$value = array_values( $value );
			}
			$label = isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
			$list[] = [
				'kind' => mb_substr( $label, 0, 100 ),
				'val'  => mb_substr( is_array( $value ) ? implode( ', ', $value ) : (string) $value, 0, 500 ),
			];
		}
		return $list;
	}

	protected function collect_field_labels( $fields, array &$labels ) {
		foreach ( (array) $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$name  = isset( $field['attributes']['name'] ) ? $field['attributes']['name'] : '';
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
				$this->collect_field_labels( $field['fields'], $labels );
			}
			if ( ! empty( $field['columns'] ) ) {
				foreach ( (array) $field['columns'] as $column ) {
					if ( isset( $column['fields'] ) ) {
						$this->collect_field_labels( $column['fields'], $labels );
					}
				}
			}
		}
	}
}
