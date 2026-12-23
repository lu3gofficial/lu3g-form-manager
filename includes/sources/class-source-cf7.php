<?php
/**
 * Contact Form 7 (verificato sul codice di CF7 6.x: includes/submission.php, mail.php, rest-api.php).
 *
 * Invio: CF7 valida, poi manda le email; a email riuscita lancia "wpcf7_mail_sent" (fallita: "wpcf7_mail_failed").
 * - Richiesta, webhook, email LU3G: su wpcf7_mail_sent / wpcf7_mail_failed, con i dati di WPCF7_Submission.
 * - Email LU3G al posto di quelle di CF7: filtro "wpcf7_skip_mail" (CF7 non manda nulla). Se il modulo ha "Mail (2)"
 *   attiva e l'email di conferma LU3G è spenta, Mail (2) la manda il plugin, così non si perde.
 * - Email di conferma LU3G: toglie "Mail (2)" di CF7 (filtro "wpcf7_additional_mail").
 * - Override di destinatari, oggetto, mittente, Cc, Ccn, Rispondi a: filtro "wpcf7_mail_components" sulla sola "Mail".
 * - Thank you page: CF7 non ne ha una sua. La risposta dell'invio riceve "lu3g_redirect" (filtro
 *   "wpcf7_feedback_response") e un piccolo script, sull'evento "wpcf7mailsent", porta il visitatore alla pagina.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_FM_Source_CF7 {

	const ID = 'cf7';

	/** @var string Thank you page dell'invio in corso. */
	private static $redirect = '';
	/** @var bool Email di CF7 saltate in questo invio. */
	private static $skipped = false;

	public static function active() {
		return defined( 'WPCF7_VERSION' ) && class_exists( 'WPCF7_ContactForm' );
	}

	public static function label() {
		return 'Contact Form 7';
	}

	public static function caps() {
		return array( 'replace' => true, 'override' => true, 'redirect' => true );
	}

	public static function forms() {
		$out = array();
		foreach ( get_posts( array( 'post_type' => 'wpcf7_contact_form', 'numberposts' => -1, 'post_status' => 'publish', 'orderby' => 'title', 'order' => 'ASC' ) ) as $p ) {
			$out[] = self::describe( $p->ID );
		}
		return array_filter( $out );
	}

	private static function describe( $id ) {
		$cf = WPCF7_ContactForm::get_instance( $id );
		if ( ! $cf ) {
			return null;
		}
		$types  = array( 'email' => 'email', 'tel' => 'tel', 'textarea' => 'textarea', 'url' => 'url', 'number' => 'number', 'date' => 'date', 'file' => 'upload', 'select' => 'select', 'checkbox' => 'checkbox', 'radio' => 'radio', 'acceptance' => 'acceptance' );
		$fields = array();
		foreach ( (array) $cf->scan_form_tags() as $tag ) {
			$name = isset( $tag->name ) ? (string) $tag->name : '';
			$base = isset( $tag->basetype ) ? (string) $tag->basetype : '';
			if ( '' === $name || in_array( $base, array( 'submit', 'quiz', 'hidden' ), true ) ) {
				continue;
			}
			$fields[ $name ] = array(
				'id'    => $name,
				'label' => LU3G_FM_Sources::humanize( $name ),
				'type'  => $types[ $base ] ?? 'text',
			);
		}
		$mail = (array) $cf->prop( 'mail' );
		return LU3G_FM_Sources::make_form(
			self::ID,
			(string) $id,
			$cf->title(),
			$fields,
			array(
				'post_id' => (int) $id,
				'edit'    => admin_url( 'admin.php?page=wpcf7&post=' . (int) $id . '&action=edit' ),
				'to'      => (string) ( $mail['recipient'] ?? '' ),
			)
		);
	}

	public static function init() {
		add_filter( 'wpcf7_skip_mail', array( __CLASS__, 'skip_mail' ), 20, 2 );
		add_filter( 'wpcf7_additional_mail', array( __CLASS__, 'additional_mail' ), 20, 2 );
		add_filter( 'wpcf7_mail_components', array( __CLASS__, 'components' ), 20, 3 );
		add_action( 'wpcf7_mail_sent', array( __CLASS__, 'done' ) );
		add_action( 'wpcf7_mail_failed', array( __CLASS__, 'done' ) );
		add_filter( 'wpcf7_feedback_response', array( __CLASS__, 'response' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'script' ), 30 );
	}

	private static function key( $cf ) {
		return self::ID . ':' . (int) $cf->id();
	}

	public static function skip_mail( $skip, $cf ) {
		if ( $cf && ! $skip && 'lu3g' === LU3G_FM_Settings::form( self::key( $cf ) )['admin']['mode'] ) {
			self::$skipped = true;
			return true;
		}
		return $skip;
	}

	public static function additional_mail( $mails, $cf ) {
		if ( $cf && is_array( $mails ) && LU3G_FM_Settings::form( self::key( $cf ) )['user']['enabled'] ) {
			unset( $mails['mail_2'] );
		}
		return $mails;
	}

	/** Override sull'email "Mail" di CF7 (non su Mail (2)). I {{campo}} prendono i valori inviati. */
	public static function components( $c, $cf = null, $mail = null ) {
		try {
			if ( ! $cf || ! is_array( $c ) || ! is_object( $mail ) || ! method_exists( $mail, 'name' ) || 'mail' !== $mail->name() ) {
				return $c;
			}
			$a = LU3G_FM_Settings::form( self::key( $cf ) )['admin'];
			if ( 'lu3g' === $a['mode'] ) {
				return $c;
			}
			$sub    = class_exists( 'WPCF7_Submission' ) ? WPCF7_Submission::get_instance() : null;
			$values = $sub ? (array) $sub->get_posted_data() : array();
			$fill   = function ( $v ) use ( $values ) {
				return LU3G_FM_Sources::fill( $v, $values );
			};
			if ( '' !== trim( $a['to'] ) ) {
				$c['recipient'] = $fill( $a['to'] );
			}
			if ( '' !== trim( $a['subject'] ) ) {
				$c['subject'] = $fill( $a['subject'] );
			}
			if ( '' !== trim( $a['from_email'] ) ) {
				$name        = '' !== trim( $a['from_name'] ) ? $fill( $a['from_name'] ) : get_bloginfo( 'name' );
				$c['sender'] = str_replace( '"', '', $name ) . ' <' . $fill( $a['from_email'] ) . '>';
			}
			$extra = array();
			foreach ( array( 'cc' => 'Cc', 'bcc' => 'Bcc', 'reply_to' => 'Reply-To' ) as $k => $h ) {
				if ( '' !== trim( $a[ $k ] ) ) {
					$extra[] = $h . ': ' . $fill( $a[ $k ] );
				}
			}
			if ( $extra ) {
				$c['additional_headers'] = trim( (string) $c['additional_headers'] . "\n" . implode( "\n", $extra ) );
			}
		} catch ( \Throwable $e ) {
			LU3G_FM_Sources::log_error( $e );
		}
		return $c;
	}

	public static function done( $cf ) {
		try {
			$sub = class_exists( 'WPCF7_Submission' ) ? WPCF7_Submission::get_instance() : null;
			if ( ! $cf || ! $sub ) {
				return;
			}
			$form = LU3G_FM_Scanner::form( self::key( $cf ) );
			$form = $form ? $form : self::describe( $cf->id() );
			if ( ! $form ) {
				return;
			}
			$values = (array) $sub->get_posted_data();
			$res    = LU3G_FM_Sources::process(
				$form,
				LU3G_FM_Sources::fields_from_values( $form, $values ),
				array(
					'page_url'   => (string) $sub->get_meta( 'url' ),
					'ip'         => (string) $sub->get_meta( 'remote_ip' ),
					'user_agent' => (string) $sub->get_meta( 'user_agent' ),
				)
			);
			self::$redirect = $res['redirect'];

			// Email LU3G al posto di quelle di CF7, ma senza conferma LU3G: Mail (2) di CF7 la manda il plugin.
			if ( self::$skipped && class_exists( 'WPCF7_Mail' ) && ! LU3G_FM_Settings::form( self::key( $cf ) )['user']['enabled'] ) {
				$mail_2 = (array) $cf->prop( 'mail_2' );
				if ( ! empty( $mail_2['active'] ) ) {
					WPCF7_Mail::send( $mail_2, 'mail_2' );
				}
			}
		} catch ( \Throwable $e ) {
			LU3G_FM_Sources::log_error( $e );
		}
	}

	public static function response( $response, $result = null ) {
		if ( '' !== self::$redirect && is_array( $response ) ) {
			$response['lu3g_redirect'] = self::$redirect;
		}
		return $response;
	}

	/** Thank you page: dopo l'invio riuscito, se la risposta ne porta una, il visitatore ci va. */
	public static function script() {
		if ( wp_script_is( 'contact-form-7', 'registered' ) ) {
			wp_add_inline_script(
				'contact-form-7',
				'document.addEventListener("wpcf7mailsent",function(e){var r=e.detail&&e.detail.apiResponse&&e.detail.apiResponse.lu3g_redirect;if(r){window.location.href=r;}});'
			);
		}
	}
}
