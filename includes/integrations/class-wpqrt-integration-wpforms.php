<?php
/**
 * WPForms integration.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_Integration_WPForms extends WPQRT_Integration_Base {

	/** Entry keys already handled by the entry_saved hook, so the older fallback hook does not ticket twice. */
	private $handled_entries = [];

	public function slug() {
		return 'wpforms';
	}

	public function label() {
		return 'WPForms';
	}

	public function is_available() {
		return function_exists( 'wpforms' ) || class_exists( 'WPForms\\WPForms' );
	}

	public function list_forms() {
		$forms = [];
		if ( ! function_exists( 'wpforms' ) ) {
			return $forms;
		}
		$posts = wpforms()->form->get( '' );
		if ( ! is_array( $posts ) ) {
			return $forms;
		}
		foreach ( $posts as $post ) {
			$forms[] = [ 'id' => $post->ID, 'title' => $post->post_title ];
		}
		return $forms;
	}

	public function get_form_fields( $form_id ) {
		$fields = [];
		if ( ! function_exists( 'wpforms' ) ) {
			return $fields;
		}
		$form = wpforms()->form->get( $form_id );
		if ( ! $form ) {
			return $fields;
		}
		$form_data = wpforms_decode( $form->post_content );
		if ( empty( $form_data['fields'] ) || ! is_array( $form_data['fields'] ) ) {
			return $fields;
		}
		foreach ( $form_data['fields'] as $id => $f ) {
			$name = isset( $f['label'] ) ? trim( (string) $f['label'] ) : '';
			if ( $name === '' ) {
				$name = 'field_' . $id;
			}
			$type = isset( $f['type'] ) ? (string) $f['type'] : '';
			if ( in_array( $type, [ 'submit', 'file-upload', 'divider', 'html', 'pagebreak' ], true ) ) {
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
			if ( $editor === 'select' && ! empty( $f['choices'] ) && is_array( $f['choices'] ) ) {
				$vals = [];
				foreach ( $f['choices'] as $choice ) {
					if ( isset( $choice['label'] ) && '' !== trim( $choice['label'] ) ) {
						$vals[] = trim( $choice['label'] );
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
		// entry_saved fires after the entry (and payment, for addons hooked at
		// priority 10) is stored but before the notification email, so both the
		// ticket condition and the PDF attachment see final data. $payment_id
		// only exists from WPForms 1.8.2, hence the default.
		add_action( 'wpforms_process_entry_saved', function( $fields, $entry, $form_data, $entry_id, $payment_id = null ) use ( $handler ) {
			// Stored spam entries also fire this hook, but must not get tickets.
			if ( ! empty( $form_data['spam_reason'] ) ) {
				return;
			}
			$form_id = isset( $form_data['id'] ) ? $form_data['id'] : 0;
			$this->handled_entries[ $form_id . ':' . (int) $entry_id ] = true;
			$fields_list = $this->extract_submission_fields( $fields );
			$handler->process_submission( 'wpforms', $form_id, $fields_list );
		}, 20, 5 );

		// Fallback for WPForms versions before 1.7.7, which have no entry_saved hook.
		add_action( 'wpforms_process_complete', function( $fields, $entry, $form_data, $entry_id ) use ( $handler ) {
			$form_id = isset( $form_data['id'] ) ? $form_data['id'] : 0;
			if ( isset( $this->handled_entries[ $form_id . ':' . (int) $entry_id ] ) ) {
				return;
			}
			$fields_list = $this->extract_submission_fields( $fields );
			$handler->process_submission( 'wpforms', $form_id, $fields_list );
		}, 10, 4 );

		add_filter( 'wpforms_emails_mailer_get_attachments', function( $attachments, $mailer ) use ( $handler ) {
			if ( ! is_object( $mailer ) || ! method_exists( $mailer, 'get' ) ) {
				return $attachments;
			}
			$form_data = $mailer->get( 'form_data' );
			$form_id   = is_array( $form_data ) && isset( $form_data['id'] ) ? $form_data['id'] : 0;
			return $handler->add_attachments( $attachments, 'wpforms', $form_id );
		}, 10, 2 );
	}

	public function extract_submission_fields( ...$args ) {
		$fields = $args[0];
		$list = [];
		foreach ( (array) $fields as $f ) {
			$name = isset( $f['name'] ) ? trim( $f['name'] ) : '';
			$value = isset( $f['value'] ) ? $f['value'] : '';
			if ( $name === '' || in_array( $f['type'], [ 'file-upload', 'divider', 'html', 'pagebreak' ], true ) ) {
				continue;
			}
			$list[] = [
				'kind' => mb_substr( $name, 0, 100 ),
				'val'  => mb_substr( is_array( $value ) ? implode( ', ', $value ) : (string) $value, 0, 500 ),
			];
		}
		return $list;
	}
}
