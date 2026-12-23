<?php
/**
 * Gravity Forms (plugin a pagamento: scritto sulla documentazione ufficiale degli hook, non provato su un sito).
 *
 * - Moduli: GFAPI::get_forms(); campi da $form['fields'] (id, label, type).
 * - Richiesta, webhook, email LU3G: azione "gform_after_submission" ($entry, $form); i valori con get_value_export().
 * - Email LU3G al posto delle notifiche: filtro "gform_disable_notification" (true = notifica non inviata).
 * - Thank you page: filtro "gform_confirmation", che restituisce array( 'redirect' => indirizzo ).
 * - Override dei destinatari: non da qui (si cambiano nelle notifiche di Gravity Forms).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_FM_Source_Gravity {

	const ID = 'gravity';

	public static function active() {
		return class_exists( 'GFAPI' );
	}

	public static function label() {
		return 'Gravity Forms';
	}

	public static function caps() {
		return array( 'replace' => true, 'override' => false, 'redirect' => true );
	}

	public static function forms() {
		$out = array();
		foreach ( (array) GFAPI::get_forms( true, false ) as $f ) {
			$out[] = self::describe( (array) $f );
		}
		return $out;
	}

	private static function describe( array $f ) {
		$fields = array();
		foreach ( (array) ( $f['fields'] ?? array() ) as $field ) {
			$type = (string) ( is_object( $field ) ? $field->type : ( $field['type'] ?? 'text' ) );
			$id   = (string) ( is_object( $field ) ? $field->id : ( $field['id'] ?? '' ) );
			if ( '' === $id || in_array( $type, array( 'html', 'section', 'page', 'captcha' ), true ) ) {
				continue;
			}
			$label    = (string) ( is_object( $field ) ? $field->label : ( $field['label'] ?? '' ) );
			$fields[] = array( 'id' => $id, 'label' => '' !== $label ? wp_strip_all_tags( $label ) : '#' . $id, 'type' => $type );
		}
		$notif = (array) ( $f['notifications'] ?? array() );
		$first = $notif ? (array) reset( $notif ) : array();
		return LU3G_FM_Sources::make_form(
			self::ID,
			(string) ( $f['id'] ?? '' ),
			(string) ( $f['title'] ?? '' ),
			$fields,
			array(
				'edit' => admin_url( 'admin.php?page=gf_edit_forms&id=' . (int) ( $f['id'] ?? 0 ) ),
				'to'   => (string) ( $first['to'] ?? '' ),
			)
		);
	}

	public static function init() {
		add_action( 'gform_after_submission', array( __CLASS__, 'done' ), 20, 2 );
		add_filter( 'gform_disable_notification', array( __CLASS__, 'disable' ), 20, 4 );
		add_filter( 'gform_confirmation', array( __CLASS__, 'confirmation' ), 20, 4 );
	}

	private static function values( array $entry, array $form ) {
		$v = array();
		foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
			if ( ! is_object( $field ) ) {
				continue;
			}
			$v[ (string) $field->id ] = method_exists( $field, 'get_value_export' ) ? $field->get_value_export( $entry ) : ( $entry[ (string) $field->id ] ?? '' );
		}
		return $v;
	}

	public static function done( $entry, $form ) {
		try {
			$entry = (array) $entry;
			$form  = (array) $form;
			$key   = self::ID . ':' . (int) ( $form['id'] ?? 0 );
			$info  = LU3G_FM_Scanner::form( $key );
			$info  = $info ? $info : self::describe( $form );
			LU3G_FM_Sources::process(
				$info,
				LU3G_FM_Sources::fields_from_values( $info, self::values( $entry, $form ) ),
				array(
					'page_url'   => (string) ( $entry['source_url'] ?? '' ),
					'ip'         => (string) ( $entry['ip'] ?? '' ),
					'user_agent' => (string) ( $entry['user_agent'] ?? '' ),
				)
			);
		} catch ( \Throwable $e ) {
			LU3G_FM_Sources::log_error( $e );
		}
	}

	public static function disable( $disabled, $notification = array(), $form = array(), $entry = array() ) {
		$form = (array) $form;
		if ( ! $disabled && isset( $form['id'] ) && 'lu3g' === LU3G_FM_Settings::form( self::ID . ':' . (int) $form['id'] )['admin']['mode'] ) {
			return true;
		}
		return $disabled;
	}

	public static function confirmation( $confirmation, $form = array(), $entry = array(), $ajax = false ) {
		try {
			$form = (array) $form;
			$info = LU3G_FM_Scanner::form( self::ID . ':' . (int) ( $form['id'] ?? 0 ) );
			if ( ! $info ) {
				return $confirmation;
			}
			$ctx = LU3G_FM_Emails::context( $info, LU3G_FM_Sources::fields_from_values( $info, self::values( (array) $entry, $form ) ), LU3G_FM_Sources::meta() );
			$url = LU3G_FM_Sources::redirect_for( $info['key'], $ctx );
			if ( '' !== $url ) {
				return array( 'redirect' => $url );
			}
		} catch ( \Throwable $e ) {
			LU3G_FM_Sources::log_error( $e );
		}
		return $confirmation;
	}
}
