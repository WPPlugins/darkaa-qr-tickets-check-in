<?php
/**
 * Contact Form 7 integration.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPQRT_Integration_CF7 extends WPQRT_Integration_Base {

	public function slug() {
		return 'cf7';
	}

	public function label() {
		return 'Contact Form 7';
	}

	public function is_available() {
		return defined( 'WPCF7_VERSION' ) || class_exists( 'WPCF7_ContactForm' );
	}

	public function list_forms() {
		$forms = [];
		if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
			return $forms;
		}
		foreach ( WPCF7_ContactForm::find() as $form ) {
			$forms[] = [ 'id' => $form->id(), 'title' => $form->title() ];
		}
		return $forms;
	}

	public function get_form_fields( $form_id ) {
		$fields = [];
		if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
			return $fields;
		}
		$contact_form = WPCF7_ContactForm::get_instance( $form_id );
		if ( ! $contact_form ) {
			return $fields;
		}
		$option_labels = [];
		foreach ( $contact_form->scan_form_tags() as $tag ) {
			$name = isset( $tag->name ) ? trim( (string) $tag->name ) : '';
			if ( $name === '' ) {
				continue;
			}
			$label = $this->get_tag_label( $tag, $contact_form );
			if ( '' !== $label ) {
				$option_labels[ $name ] = $label;
			}
		}

		foreach ( $contact_form->scan_form_tags() as $tag ) {
			$name = isset( $tag->name ) ? trim( (string) $tag->name ) : '';
			$type = isset( $tag->type ) ? (string) $tag->type : '';
			if ( $name === '' || in_array( $type, [ 'submit', 'acceptance', 'quiz', 'file' ], true ) ) {
				continue;
			}
			$editor = 'line';
			if ( strpos( $type, 'select' ) === 0 || strpos( $type, 'radio' ) === 0 ) {
				$editor = 'select';
			} elseif ( strpos( $type, 'textarea' ) === 0 ) {
				$editor = 'text';
			}
			$field = [
				'name'     => $option_labels[ $name ] ?? $name,
				'editor'   => $editor,
				'is_email' => ( 0 === strpos( $type, 'email' ) ),
			];
			if ( $editor === 'select' && ! empty( $tag->values ) && is_array( $tag->values ) ) {
				$field['values'] = array_values( array_map( 'strval', $tag->values ) );
			}
			$fields[] = $field;
		}
		return $fields;
	}

	private function get_tag_label( $tag, $contact_form ) {
		if ( isset( $tag->options ) && is_array( $tag->options ) ) {
			foreach ( $tag->options as $option ) {
				if ( is_string( $option ) && strpos( $option, 'label:' ) === 0 ) {
					return trim( substr( $option, 6 ) );
				}
			}
		}
		if ( ! empty( $tag->labels ) && is_array( $tag->labels ) ) {
			$label = reset( $tag->labels );
			if ( is_string( $label ) ) {
				return trim( $label );
			}
		}
		return '';
	}

	public function register_hooks( $handler ) {
		add_action( 'wpcf7_before_send_mail', function( $contact_form, &$abort, $submission ) use ( $handler ) {
			if ( $abort || ! $submission ) {
				return;
			}
			$form_id = $contact_form->id();
			$posted_data = $submission->get_posted_data();
			$fields_list = $this->extract_submission_fields( $contact_form, $posted_data );
			$handler->process_submission( 'cf7', $form_id, $fields_list );
		}, 10, 3 );

		add_filter( 'wpcf7_mail_components', function( $components, $contact_form, $submission ) use ( $handler ) {
			$form_id     = $contact_form->id();
			$attachments = isset( $components['attachments'] ) ? $components['attachments'] : [];
			$components['attachments'] = $handler->add_attachments( $attachments, 'cf7', $form_id );
			return $components;
		}, 10, 3 );
	}

	public function extract_submission_fields( ...$args ) {
		$contact_form = $args[0];
		$posted_data  = $args[1];
		$labels = [];
		foreach ( $contact_form->scan_form_tags() as $tag ) {
			$name = isset( $tag->name ) ? trim( (string) $tag->name ) : '';
			if ( $name === '' ) {
				continue;
			}
			$label = $this->get_tag_label( $tag, $contact_form );
			if ( '' === $label ) {
				$label = $name;
			}
			$labels[ $name ] = $label;
		}

		$list = [];
		foreach ( $posted_data as $name => $value ) {
			if ( $name === '' || strpos( $name, '_' ) === 0 ) {
				continue;
			}
			$label = isset( $labels[ $name ] ) ? $labels[ $name ] : $name;
			$list[] = [
				'kind' => mb_substr( $label, 0, 100 ),
				'val'  => mb_substr( is_array( $value ) ? implode( ', ', $value ) : (string) $value, 0, 500 ),
			];
		}
		return $list;
	}
}
