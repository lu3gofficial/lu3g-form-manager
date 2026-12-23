<?php
/**
 * WPForms (verificato sul codice di WPForms Lite 1.9: includes/class-process.php).
 *
 * - Richiesta, webhook, email LU3G: azione "wpforms_process_complete" (fields, entry, form_data, entry_id).
 * - Email LU3G al posto delle notifiche di WPForms: filtro "wpforms_entry_email" (false = nessuna notifica del modulo;
 *   in WPForms le notifiche sono un unico elenco, quindi si spengono tutte, anche quella a chi compila).
 * - Override: filtro "wpforms_entry_email_atts" sulla prima notifica (destinatari, oggetto, mittente, Rispondi a, Cc).
 * - Thank you page: filtro "wpforms_process_entry_confirmation_redirect_confirmations": la conferma del modulo diventa
 *   un "Vai all'indirizzo" verso la pagina scelta qui (funziona con e senza invio AJAX).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_FM_Source_WPForms {

	const ID = 'wpforms';

	public static function active() {
		return function_exists( 'wpforms' );
	}

	public static function label() {
		return 'WPForms';
	}

	public static function caps() {
		return array( 'replace' => true, 'override' => true, 'redirect' => true );
	}

	public static function forms() {
		$out = array();
		foreach ( get_posts( array( 'post_type' => 'wpforms', 'numberposts' => -1, 'post_status' => 'publish', 'orderby' => 'title', 'order' => 'ASC' ) ) as $p ) {
			$data = json_decode( (string) $p->post_content, true );
			$out[] = self::describe( (int) $p->ID, is_array( $data ) ? $data : array(), $p->post_title );
		}
		return $out;
	}

	private static function describe( $id, array $data, $title = '' ) {
		$fields = array();
		foreach ( (array) ( $data['fields'] ?? array() ) as $f ) {
			$type = (string) ( $f['type'] ?? 'text' );
			if ( ! isset( $f['id'] ) || in_array( $type, array( 'divider', 'html', 'pagebreak', 'captcha', 'content', 'layout', 'entry-preview' ), true ) ) {
				continue;
			}
			$fields[] = array(
				'id'    => (string) $f['id'],
				'label' => '' !== (string) ( $f['label'] ?? '' ) ? wp_strip_all_tags( (string) $f['label'] ) : '#' . $f['id'],
				'type'  => $type,
			);
		}
		$notif = (array) ( $data['settings']['notifications'] ?? array() );
		$first = $notif ? reset( $notif ) : array();
		return LU3G_FM_Sources::make_form(
			self::ID,
			(string) $id,
			(string) ( $data['settings']['form_title'] ?? $title ),
			$fields,
			array(
				'post_id' => (int) $id,
				'edit'    => admin_url( 'admin.php?page=wpforms-builder&view=fields&form_id=' . (int) $id ),
				'to'      => is_array( $first ) ? (string) ( $first['email'] ?? '' ) : '',
			)
		);
	}

	public static function init() {
		add_action( 'wpforms_process_complete', array( __CLASS__, 'done' ), 20, 4 );
		add_filter( 'wpforms_entry_email', array( __CLASS__, 'send_native' ), 20, 4 );
		add_filter( 'wpforms_entry_email_atts', array( __CLASS__, 'atts' ), 20, 5 );
		add_filter( 'wpforms_process_entry_confirmation_redirect_confirmations', array( __CLASS__, 'confirmations' ), 20, 4 );
	}

	private static function key( array $form_data ) {
		return self::ID . ':' . (int) ( $form_data['id'] ?? 0 );
	}

	/** Valori dell'invio: id del campo => valore. */
	private static function values( array $fields ) {
		$v = array();
		foreach ( $fields as $id => $f ) {
			$v[ (string) ( $f['id'] ?? $id ) ] = $f['value'] ?? '';
		}
		return $v;
	}

	public static function done( $fields, $entry, $form_data, $entry_id = 0 ) {
		try {
			$key  = self::key( (array) $form_data );
			$form = LU3G_FM_Scanner::form( $key );
			$form = $form ? $form : self::describe( (int) ( $form_data['id'] ?? 0 ), (array) $form_data );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- dentro l'invio di WPForms, già verificato
			$page = isset( $_POST['page_url'] ) ? esc_url_raw( wp_unslash( $_POST['page_url'] ) ) : '';
			LU3G_FM_Sources::process( $form, LU3G_FM_Sources::fields_from_values( $form, self::values( (array) $fields ) ), array( 'page_url' => $page ) );
		} catch ( \Throwable $e ) {
			LU3G_FM_Sources::log_error( $e );
		}
	}

	public static function send_native( $send, $fields = array(), $entry = array(), $form_data = array() ) {
		if ( $send && is_array( $form_data ) && 'lu3g' === LU3G_FM_Settings::form( self::key( $form_data ) )['admin']['mode'] ) {
			return false;
		}
		return $send;
	}

	public static function atts( $email, $fields = array(), $entry = array(), $form_data = array(), $notification_id = 0 ) {
		try {
			if ( ! is_array( $email ) || ! is_array( $form_data ) ) {
				return $email;
			}
			$notif = (array) ( $form_data['settings']['notifications'] ?? array() );
			if ( $notif && (string) array_key_first( $notif ) !== (string) $notification_id ) {
				return $email; // solo la prima notifica, quella all'amministratore
			}
			$a = LU3G_FM_Settings::form( self::key( $form_data ) )['admin'];
			if ( 'lu3g' === $a['mode'] ) {
				return $email;
			}
			$values = self::values( (array) $fields );
			$fill   = function ( $v ) use ( $values ) {
				return LU3G_FM_Sources::fill( $v, $values );
			};
			if ( '' !== trim( $a['to'] ) ) {
				$email['address'] = array_map( 'trim', explode( ',', $fill( $a['to'] ) ) );
			}
			if ( '' !== trim( $a['subject'] ) ) {
				$email['subject'] = $fill( $a['subject'] );
			}
			if ( '' !== trim( $a['from_email'] ) ) {
				$email['sender_address'] = $fill( $a['from_email'] );
			}
			if ( '' !== trim( $a['from_name'] ) ) {
				$email['sender_name'] = $fill( $a['from_name'] );
			}
			if ( '' !== trim( $a['reply_to'] ) ) {
				$email['replyto'] = $fill( $a['reply_to'] );
			}
			if ( '' !== trim( $a['cc'] ) ) {
				$email['carboncopy'] = $fill( $a['cc'] );
			}
		} catch ( \Throwable $e ) {
			LU3G_FM_Sources::log_error( $e );
		}
		return $email;
	}

	public static function confirmations( $confirmations, $form_data = array(), $fields = array(), $entry_id = 0 ) {
		try {
			$form = LU3G_FM_Scanner::form( self::key( (array) $form_data ) );
			if ( ! $form ) {
				return $confirmations;
			}
			$ctx = LU3G_FM_Emails::context( $form, LU3G_FM_Sources::fields_from_values( $form, self::values( (array) $fields ) ), LU3G_FM_Sources::meta() );
			$url = LU3G_FM_Sources::redirect_for( $form['key'], $ctx );
			if ( '' !== $url ) {
				return array(
					1 => array(
						'type'     => 'redirect',
						'redirect' => $url,
						'message'  => '',
					),
				);
			}
		} catch ( \Throwable $e ) {
			LU3G_FM_Sources::log_error( $e );
		}
		return $confirmations;
	}
}
