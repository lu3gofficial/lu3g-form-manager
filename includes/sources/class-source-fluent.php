<?php
/**
 * Fluent Forms (verificato sul codice di Fluent Forms 6.x: app/Modules/Form/FormHandler.php).
 *
 * - Moduli: tabella {prefisso}fluentform_forms; i campi sono in form_fields (JSON), anche dentro le colonne.
 * - Richiesta, webhook, email LU3G: azione "fluentform/submission_inserted" ($id, $dati, $modulo).
 * - Thank you page: filtro "fluentform/submission_confirmation", che restituisce redirectUrl (Fluent porta il
 *   visitatore all'indirizzo).
 * - Le notifiche email di Fluent Forms non si possono togliere da qui: l'email LU3G parte in più.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_FM_Source_Fluent {

	const ID = 'fluent';

	/** @var array Valori dell'ultimo invio (la conferma arriva dopo, senza i valori). */
	private static $last = array();

	public static function active() {
		return defined( 'FLUENTFORM' ) || function_exists( 'wpFluentForm' );
	}

	public static function label() {
		return 'Fluent Forms';
	}

	public static function caps() {
		return array( 'replace' => false, 'override' => false, 'redirect' => true );
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'fluentform_forms';
	}

	public static function forms() {
		global $wpdb;
		$t = self::table();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return array();
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT id, title, form_fields FROM {$t} WHERE status = 'published' ORDER BY title ASC" ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out[] = self::describe( (int) $r->id, (string) $r->title, (string) $r->form_fields );
		}
		return $out;
	}

	private static function describe( $id, $title, $json ) {
		$data   = json_decode( $json, true );
		$fields = array();
		self::walk( (array) ( $data['fields'] ?? array() ), $fields );
		return LU3G_FM_Sources::make_form(
			self::ID,
			(string) $id,
			$title,
			$fields,
			array( 'edit' => admin_url( 'admin.php?page=fluent_forms&route=editor&form_id=' . (int) $id ) )
		);
	}

	private static function walk( array $list, array &$fields ) {
		foreach ( $list as $f ) {
			if ( ! is_array( $f ) ) {
				continue;
			}
			if ( ! empty( $f['columns'] ) ) {
				foreach ( (array) $f['columns'] as $col ) {
					self::walk( (array) ( $col['fields'] ?? array() ), $fields );
				}
				continue;
			}
			$name = (string) ( $f['attributes']['name'] ?? '' );
			$el   = (string) ( $f['element'] ?? 'text' );
			if ( '' === $name || in_array( $el, array( 'custom_submit_button', 'section_break', 'custom_html', 'recaptcha', 'hcaptcha', 'turnstile' ), true ) ) {
				continue;
			}
			$label  = (string) ( $f['settings']['label'] ?? $f['settings']['admin_field_label'] ?? '' );
			$types  = array( 'input_email' => 'email', 'input_text' => 'text', 'textarea' => 'textarea', 'phone' => 'tel', 'input_number' => 'number', 'select' => 'select', 'input_checkbox' => 'checkbox', 'input_radio' => 'radio', 'input_name' => 'name', 'input_url' => 'url' );
			$fields[ $name ] = array(
				'id'    => $name,
				'label' => '' !== $label ? wp_strip_all_tags( $label ) : LU3G_FM_Sources::humanize( $name ),
				'type'  => $types[ $el ] ?? $el,
			);
		}
	}

	public static function init() {
		add_action( 'fluentform/submission_inserted', array( __CLASS__, 'done' ), 20, 3 );
		add_filter( 'fluentform/submission_confirmation', array( __CLASS__, 'confirmation' ), 20, 3 );
	}

	public static function done( $insert_id, $data, $form ) {
		try {
			$id   = (int) ( is_object( $form ) ? $form->id : ( $form['id'] ?? 0 ) );
			$key  = self::ID . ':' . $id;
			$info = LU3G_FM_Scanner::form( $key );
			if ( ! $info && is_object( $form ) ) {
				$info = self::describe( $id, (string) $form->title, (string) $form->form_fields );
			}
			if ( ! $info ) {
				return;
			}
			$data = (array) $data;
			// "nomi" (campo Nome) è un gruppo: nome e cognome in un unico valore.
			foreach ( $data as $k => $v ) {
				if ( is_array( $v ) && array_keys( $v ) !== range( 0, count( $v ) - 1 ) ) {
					$data[ $k ] = implode( ' ', array_filter( array_map( 'strval', $v ), 'strlen' ) );
				}
			}
			$page = isset( $data['_wp_http_referer'] ) ? home_url( (string) $data['_wp_http_referer'] ) : '';
			$res  = LU3G_FM_Sources::process( $info, LU3G_FM_Sources::fields_from_values( $info, $data ), array( 'page_url' => esc_url_raw( $page ) ) );
			self::$last[ $id ] = $res['redirect'];
		} catch ( \Throwable $e ) {
			LU3G_FM_Sources::log_error( $e );
		}
	}

	public static function confirmation( $return, $form = null, $confirmation = array() ) {
		$id = (int) ( is_object( $form ) ? $form->id : 0 );
		if ( $id && ! empty( self::$last[ $id ] ) && is_array( $return ) ) {
			$return['redirectUrl'] = self::$last[ $id ];
			$return['message']     = '';
		}
		return $return;
	}
}
