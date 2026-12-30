<?php
/**
 * Optional contact form integrations: Contact Form 7, WPForms, Gravity Forms,
 * and Elementor Pro Forms. Zero overhead when those plugins aren't active.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Forms {

	public static function init() {
		add_action( 'wpcf7_mail_sent', array( __CLASS__, 'on_cf7' ), 10, 1 );
		add_action( 'wpforms_process_complete', array( __CLASS__, 'on_wpforms' ), 10, 4 );
		add_action( 'gform_after_submission', array( __CLASS__, 'on_gravity' ), 10, 2 );
		add_action( 'elementor_pro/forms/new_record', array( __CLASS__, 'on_elementor' ), 10, 2 );
	}

	private static function enabled() {
		$cfg = Uniom_Connect_Settings::get_event( 'form_submitted' );
		return ! empty( $cfg['enabled'] ) && 'off' !== $cfg['mode'];
	}

	private static function format_fields( $pairs ) {
		$lines = array();
		foreach ( $pairs as $label => $val ) {
			if ( is_array( $val ) ) {
				$val = implode( ', ', array_map( 'strval', $val ) );
			}
			$v = trim( wp_strip_all_tags( (string) $val ) );
			if ( '' === $v ) {
				continue;
			}
			$lines[] = sanitize_text_field( (string) $label ) . ': ' . Uniom_Connect_Logger::substr( $v, 0, 400 );
		}
		return implode( "\n", array_slice( $lines, 0, 20 ) );
	}

	public static function on_cf7( $contact_form ) {
		if ( ! self::enabled() || ! class_exists( 'WPCF7_Submission' ) ) {
			return;
		}
		$sub = WPCF7_Submission::get_instance();
		if ( ! $sub ) {
			return;
		}
		$posted = $sub->get_posted_data();
		$name   = method_exists( $contact_form, 'title' ) ? $contact_form->title() : 'Contact Form 7';
		Uniom_Connect_Events::dispatch(
			'form_submitted',
			array(
				'form_name'    => $name,
				'form_fields'  => self::format_fields( is_array( $posted ) ? $posted : array() ),
				'sender_name'  => isset( $posted['your-name'] ) ? (string) $posted['your-name'] : '',
				'sender_email' => isset( $posted['your-email'] ) ? (string) $posted['your-email'] : '',
				'sender_phone' => isset( $posted['your-phone'] ) ? (string) $posted['your-phone'] : ( isset( $posted['tel'] ) ? (string) $posted['tel'] : '' ),
			)
		);
	}

	public static function on_wpforms( $fields, $entry, $form_data, $entry_id ) {
		if ( ! self::enabled() ) {
			return;
		}
		$pairs = array();
		$email = '';
		$phone = '';
		$name  = '';
		foreach ( (array) $fields as $f ) {
			$lbl           = isset( $f['name'] ) ? $f['name'] : '';
			$val           = isset( $f['value'] ) ? $f['value'] : '';
			$pairs[ $lbl ] = $val;
			if ( isset( $f['type'] ) && 'email' === $f['type'] ) {
				$email = (string) $val;
			} elseif ( isset( $f['type'] ) && 'phone' === $f['type'] ) {
				$phone = (string) $val;
			} elseif ( isset( $f['type'] ) && 'name' === $f['type'] ) {
				$name = (string) $val;
			}
		}
		Uniom_Connect_Events::dispatch(
			'form_submitted',
			array(
				'form_name'    => isset( $form_data['settings']['form_title'] ) ? (string) $form_data['settings']['form_title'] : 'WPForms',
				'form_fields'  => self::format_fields( $pairs ),
				'sender_name'  => $name,
				'sender_email' => $email,
				'sender_phone' => $phone,
			),
			array( 'dedupe' => 'wpf_' . $entry_id )
		);
	}

	public static function on_gravity( $entry, $form ) {
		if ( ! self::enabled() || ! is_array( $form ) || empty( $form['fields'] ) ) {
			return;
		}
		$pairs = array();
		$email = '';
		$phone = '';
		foreach ( $form['fields'] as $field ) {
			$fid   = isset( $field->id ) ? $field->id : 0;
			$label = isset( $field->label ) ? $field->label : '#' . $fid;
			$val   = isset( $entry[ $fid ] ) ? $entry[ $fid ] : '';
			if ( '' !== $val ) {
				$pairs[ $label ] = $val;
			}
			if ( isset( $field->type ) && 'email' === $field->type ) {
				$email = (string) $val;
			} elseif ( isset( $field->type ) && 'phone' === $field->type ) {
				$phone = (string) $val;
			}
		}
		Uniom_Connect_Events::dispatch(
			'form_submitted',
			array(
				'form_name'    => isset( $form['title'] ) ? (string) $form['title'] : 'Gravity Forms',
				'form_fields'  => self::format_fields( $pairs ),
				'sender_name'  => '',
				'sender_email' => $email,
				'sender_phone' => $phone,
			),
			array( 'dedupe' => 'gf_' . ( isset( $entry['id'] ) ? $entry['id'] : uniqid() ) )
		);
	}

	public static function on_elementor( $record, $handler ) {
		if ( ! self::enabled() || ! is_object( $record ) || ! method_exists( $record, 'get' ) ) {
			return;
		}
		$raw_fields = (array) $record->get( 'fields' );
		$pairs      = array();
		$email      = '';
		$phone      = '';
		$name       = '';
		foreach ( $raw_fields as $f ) {
			$lbl           = isset( $f['title'] ) && '' !== $f['title'] ? $f['title'] : ( isset( $f['id'] ) ? $f['id'] : '' );
			$val           = isset( $f['value'] ) ? $f['value'] : '';
			$pairs[ $lbl ] = $val;
			if ( isset( $f['type'] ) && 'email' === $f['type'] ) {
				$email = (string) $val;
			} elseif ( isset( $f['type'] ) && 'tel' === $f['type'] ) {
				$phone = (string) $val;
			} elseif ( isset( $f['id'] ) && 'name' === $f['id'] ) {
				$name = (string) $val;
			}
		}
		$settings = (array) $record->get( 'form_settings' );
		Uniom_Connect_Events::dispatch(
			'form_submitted',
			array(
				'form_name'    => isset( $settings['form_name'] ) ? (string) $settings['form_name'] : 'Elementor Form',
				'form_fields'  => self::format_fields( $pairs ),
				'sender_name'  => $name,
				'sender_email' => $email,
				'sender_phone' => $phone,
			)
		);
	}
}
