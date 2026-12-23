<?php
/**
 * JetFormBuilder di Crocoblock (verificato sul codice di JetFormBuilder 3.x: includes/form-handler.php).
 *
 * - Moduli: tipo di contenuto "jet-form-builder"; i campi sono blocchi "jet-forms/…" con gli attributi name e label.
 * - Richiesta, webhook, email LU3G: azione "jet-form-builder/form-handler/after-send" con esito riuscito; i valori
 *   arrivano da jet_fb_request_handler()->get_request().
 * - Thank you page: si aggiunge "redirect" alla risposta del modulo (lo stesso dato che usa l'azione "Redirect to Page"
 *   di JetFormBuilder), quindi funziona con l'invio AJAX e con quello a ricarica di pagina.
 * - Le email di JetFormBuilder (azioni "Send Email") non si possono togliere da qui: l'email LU3G parte in più.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_FM_Source_JFB {

	const ID = 'jfb';

	public static function active() {
		return function_exists( 'jet_form_builder' ) || function_exists( 'jet_fb_request_handler' );
	}

	public static function label() {
		return 'JetFormBuilder';
	}

	public static function caps() {
		return array( 'replace' => false, 'override' => false, 'redirect' => true );
	}

	public static function forms() {
		$out = array();
		foreach ( get_posts( array( 'post_type' => 'jet-form-builder', 'numberposts' => -1, 'post_status' => 'publish', 'orderby' => 'title', 'order' => 'ASC' ) ) as $p ) {
			$out[] = self::describe( $p );
		}
		return $out;
	}

	private static function describe( $p ) {
		$fields = array();
		self::walk( parse_blocks( (string) $p->post_content ), $fields );
		return LU3G_FM_Sources::make_form(
			self::ID,
			(string) $p->ID,
			$p->post_title,
			$fields,
			array(
				'post_id' => (int) $p->ID,
				'edit'    => admin_url( 'post.php?post=' . (int) $p->ID . '&action=edit' ),
			)
		);
	}

	/** Campi dei blocchi (anche dentro colonne, gruppi, ripetitori). */
	private static function walk( array $blocks, array &$fields ) {
		foreach ( $blocks as $b ) {
			$name = (string) ( $b['blockName'] ?? '' );
			$a    = (array) ( $b['attrs'] ?? array() );
			if ( 0 === strpos( $name, 'jet-forms/' ) && ! empty( $a['name'] ) && ! in_array( $name, array( 'jet-forms/submit-field', 'jet-forms/form-break-field', 'jet-forms/form-break-start', 'jet-forms/heading-field', 'jet-forms/group-break-field' ), true ) ) {
				$type = str_replace( array( 'jet-forms/', '-field' ), '', $name );
				if ( 'text' === $type && ! empty( $a['field_type'] ) ) {
					$type = (string) $a['field_type'];
				}
				$id            = sanitize_key( $a['name'] );
				$fields[ $id ] = array(
					'id'    => $id,
					'label' => ! empty( $a['label'] ) ? wp_strip_all_tags( (string) $a['label'] ) : LU3G_FM_Sources::humanize( $a['name'] ),
					'type'  => $type,
				);
			}
			if ( ! empty( $b['innerBlocks'] ) ) {
				self::walk( $b['innerBlocks'], $fields );
			}
		}
	}

	public static function init() {
		add_action( 'jet-form-builder/form-handler/after-send', array( __CLASS__, 'done' ), 20, 2 );
	}

	public static function done( $handler, $is_success = false ) {
		try {
			if ( ! $is_success || ! is_object( $handler ) || ! method_exists( $handler, 'get_form_id' ) ) {
				return;
			}
			$id   = (int) $handler->get_form_id();
			$key  = self::ID . ':' . $id;
			$form = LU3G_FM_Scanner::form( $key );
			$post = get_post( $id );
			$form = $form ? $form : ( $post ? self::describe( $post ) : null );
			if ( ! $form ) {
				return;
			}
			$values = function_exists( 'jet_fb_request_handler' ) ? (array) jet_fb_request_handler()->get_request() : array();
			$page   = isset( $handler->refer ) ? (string) $handler->refer : '';
			$res    = LU3G_FM_Sources::process( $form, LU3G_FM_Sources::fields_from_values( $form, $values ), array( 'page_url' => esc_url_raw( $page ) ) );
			if ( '' !== $res['redirect'] && method_exists( $handler, 'add_response_data' ) ) {
				$handler->add_response_data( array( 'redirect' => $res['redirect'] ) );
			}
		} catch ( \Throwable $e ) {
			LU3G_FM_Sources::log_error( $e );
		}
	}
}
