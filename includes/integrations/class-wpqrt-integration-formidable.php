<?php
/**
 * Formidable Forms integration.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_Integration_Formidable extends WPQRT_Integration_Base {

	public function slug() {
		return 'formidable';
	}

	public function label() {
		return 'Formidable Forms';
	}

	public function is_available() {
		return class_exists( 'FrmEntry' ) && class_exists( 'FrmField' );
	}

	public function list_forms() {
		$forms = [];
		if ( ! class_exists( 'FrmForm' ) ) {
			return $forms;
		}
		$rows = method_exists( 'FrmForm', 'get_published_forms' ) ? FrmForm::get_published_forms() : FrmForm::getAll();
		foreach ( (array) $rows as $form ) {
			$forms[] = [ 'id' => $form->id, 'title' => $form->name ? $form->name : ( 'Form ' . $form->id ) ];
		}
		return $forms;
	}

	public function get_form_fields( $form_id ) {
		$fields = [];
		if ( ! class_exists( 'FrmField' ) ) {
			return $fields;
		}
		$raw_fields = FrmField::get_all_for_form( $form_id );
		foreach ( (array) $raw_fields as $f ) {
			$name = $f->name ? trim( $f->name ) : 'field_' . $f->id;
			$type = $f->type;
			if ( in_array( $type, [ 'submit', 'file', 'html', 'divider', 'break' ], true ) ) {
				continue;
			}
			$editor = 'line';
			if ( in_array( $type, [ 'select', 'radio', 'checkbox' ], true ) ) {
				$editor = 'select';
			} elseif ( $type === 'textarea' ) {
				$editor = 'text';
			}
			$field = [
				'name'     => $name,
				'editor'   => $editor,
				'is_email' => ( 'email' === $type ),
			];
			if ( $editor === 'select' && ! empty( $f->options ) ) {
				$vals = [];
				$options = is_string( $f->options ) ? maybe_unserialize( $f->options ) : $f->options;
				if ( is_array( $options ) ) {
					foreach ( $options as $option ) {
						$val = is_array( $option ) ? ( $option['label'] ?? '' ) : $option;
						if ( '' !== trim( (string) $val ) ) {
							$vals[] = trim( (string) $val );
						}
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
		// Priority 19 runs after priority 10-18 payment/meta hooks and just before
		// Formidable's FrmFormActionsController (priority 20), so the ticket and PDF
		// see final entry meta and exist before notification emails are built.
		add_action( 'frm_after_create_entry', function( $entry_id, $form_id ) use ( $handler ) {
			$fields_list = $this->extract_submission_fields( $entry_id, $form_id );
			$handler->process_submission( 'formidable', $form_id, $fields_list );
		}, 19, 2 );

		add_filter( 'frm_notification_attachment', function( $attachments, $form, $args ) use ( $handler ) {
			$form_id = is_object( $form ) && isset( $form->id ) ? $form->id : ( is_array( $form ) && isset( $form['id'] ) ? $form['id'] : 0 );
			return $handler->add_attachments( $attachments, 'formidable', $form_id );
		}, 10, 3 );
	}

	public function extract_submission_fields( ...$args ) {
		$entry_id = $args[0];
		$form_id = $args[1];
		$entry = FrmEntry::getOne( $entry_id, true );
		if ( ! $entry || empty( $entry->metas ) ) {
			return [];
		}
		$fields = FrmField::get_all_for_form( $form_id );
		$by_id  = [];
		foreach ( (array) $fields as $field ) {
			$by_id[ $field->id ] = $field;
		}

		$list = [];
		foreach ( (array) $entry->metas as $field_id => $value ) {
			$field = isset( $by_id[ $field_id ] ) ? $by_id[ $field_id ] : null;
			$label = $field ? $field->name : (string) $field_id;
			$list[] = [
				'kind' => mb_substr( $label, 0, 100 ),
				'val'  => mb_substr( is_array( $value ) ? implode( ', ', $value ) : (string) $value, 0, 500 ),
			];
		}
		return $list;
	}
}
