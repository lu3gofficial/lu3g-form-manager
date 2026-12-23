<?php
/**
 * Scansione dei form di Elementor Pro.
 *
 * Legge _elementor_data di pagine, post, template e popup (tutti i tipi di contenuto non nel cestino) e trova i widget
 * "form". Ogni form ha una chiave "id post:id elemento", la stessa che Elementor Pro usa all'invio: per un form dentro
 * un template globale (widget globale, popup, header...) il post è il template, e la chiave coincide con quella che
 * l'invio porta in form_post_id.
 *
 * Il risultato resta in cache nell'opzione "lu3g_fm_forms" e si rifà con "Riscansiona" (o dal cron di rete).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_FM_Scanner {

	const CACHE = 'lu3g_fm_forms';

	/** @var array Form già letti in questa richiesta, per sito. */
	private static $memo = array();

	/**
	 * Tutti i form del sito: quelli di Elementor (in cache) e, dalla 1.8.0, quelli degli altri plugin di moduli
	 * (letti ogni volta dai loro dati, vedi LU3G_FM_Sources). Ogni form ha "source": elementor, cf7, jfb…
	 */
	public static function forms() {
		$blog = get_current_blog_id();
		if ( isset( self::$memo[ $blog ] ) ) {
			return self::$memo[ $blog ];
		}
		$c = get_option( self::CACHE );
		if ( ! is_array( $c ) || ! isset( $c['forms'] ) ) {
			$c = self::scan();
		}
		$forms = array();
		foreach ( (array) $c['forms'] as $k => $f ) {
			$f['source'] = 'elementor';
			$forms[ $k ] = $f;
		}
		if ( class_exists( 'LU3G_FM_Sources' ) ) {
			$forms += LU3G_FM_Sources::forms();
		}
		self::$memo[ $blog ] = $forms;
		return $forms;
	}

	public static function last_scan() {
		$c = get_option( self::CACHE );
		return is_array( $c ) && isset( $c['time'] ) ? (int) $c['time'] : 0;
	}

	public static function form( $key ) {
		$forms = self::forms();
		return isset( $forms[ $key ] ) ? $forms[ $key ] : null;
	}

	/** Scansiona il sito corrente e salva la cache. */
	public static function scan() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			"SELECT p.ID, p.post_title, p.post_type, p.post_status, m.meta_value
			FROM {$wpdb->postmeta} m
			INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
			WHERE m.meta_key = '_elementor_data'
			AND m.meta_value LIKE '%\"widgetType\":\"form\"%'
			AND p.post_type NOT IN ('revision','nav_menu_item')
			AND p.post_status NOT IN ('trash','auto-draft','inherit')",
			ARRAY_A
		);

		$forms = array();
		foreach ( (array) $rows as $row ) {
			$data = json_decode( $row['meta_value'], true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			$found = array();
			self::walk( $data, $found );
			foreach ( $found as $el ) {
				$key           = (int) $row['ID'] . ':' . $el['id'];
				$forms[ $key ] = self::describe( $el, $row, $key );
			}
		}

		uasort(
			$forms,
			function ( $a, $b ) {
				return strcasecmp( $a['post_title'] . $a['name'], $b['post_title'] . $b['name'] );
			}
		);

		$cache = array(
			'time'  => time(),
			'forms' => $forms,
		);
		update_option( self::CACHE, $cache, false );
		unset( self::$memo[ get_current_blog_id() ] );
		return $cache;
	}

	/** Cerca i widget form in profondità (sezioni, colonne, contenitori annidati). */
	private static function walk( array $elements, array &$found ) {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			if ( isset( $el['elType'], $el['widgetType'], $el['id'] ) && 'widget' === $el['elType'] && 'form' === $el['widgetType'] ) {
				$found[] = $el;
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				self::walk( $el['elements'], $found );
			}
		}
	}

	private static function describe( array $el, array $row, $key ) {
		$s = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();

		// Campi del form; un form mai modificato non salva i campi e usa quelli di Elementor (nome, email, messaggio).
		$fields = array();
		$list   = ! empty( $s['form_fields'] ) && is_array( $s['form_fields'] ) ? $s['form_fields'] : array(
			array( 'custom_id' => 'name', 'field_label' => 'Name', 'field_type' => 'text' ),
			array( 'custom_id' => 'email', 'field_label' => 'Email', 'field_type' => 'email' ),
			array( 'custom_id' => 'message', 'field_label' => 'Message', 'field_type' => 'textarea' ),
		);
		foreach ( $list as $f ) {
			$type = isset( $f['field_type'] ) ? $f['field_type'] : 'text';
			if ( in_array( $type, array( 'html', 'step' ), true ) || empty( $f['custom_id'] ) ) {
				continue;
			}
			$fields[] = array(
				'id'    => sanitize_key( $f['custom_id'] ),
				'label' => isset( $f['field_label'] ) && '' !== $f['field_label'] ? wp_strip_all_tags( $f['field_label'] ) : $f['custom_id'],
				'type'  => $type,
			);
		}

		$type = 'elementor_library' === $row['post_type'] ? (string) get_post_meta( $row['ID'], '_elementor_template_type', true ) : $row['post_type'];

		return array(
			'key'        => $key,
			'post_id'    => (int) $row['ID'],
			'element_id' => (string) $el['id'],
			'name'       => isset( $s['form_name'] ) && '' !== $s['form_name'] ? wp_strip_all_tags( $s['form_name'] ) : 'New Form',
			'form_id'    => isset( $s['form_id'] ) ? sanitize_text_field( $s['form_id'] ) : '',
			'post_title' => '' !== $row['post_title'] ? $row['post_title'] : '#' . $row['ID'],
			'post_type'  => $type,
			'status'     => $row['post_status'],
			'fields'     => $fields,
			'actions'    => isset( $s['submit_actions'] ) && is_array( $s['submit_actions'] ) ? array_values( $s['submit_actions'] ) : array( 'email' ),
			// Valori impostati in Elementor: si mostrano come segnaposto quando l'override è vuoto.
			'elementor'  => array(
				'to'         => $s['email_to'] ?? '',
				'subject'    => $s['email_subject'] ?? '',
				'from_email' => $s['email_from'] ?? '',
				'from_name'  => $s['email_from_name'] ?? '',
				'reply_to'   => $s['email_reply_to'] ?? '',
				'cc'         => $s['email_to_cc'] ?? '',
				'bcc'        => $s['email_to_bcc'] ?? '',
				'redirect'   => $s['redirect_to'] ?? '',
				// Redirect con un tag dinamico di Elementor (es. "URL del post"): l'indirizzo si conosce solo all'invio.
				'redirect_dynamic' => ! empty( $s['__dynamic__']['redirect_to'] ),
				// Webhook di Elementor (azione "Webhook"): URL e Dati avanzati.
				'webhook'          => $s['webhooks'] ?? '',
				'webhook_dynamic'  => ! empty( $s['__dynamic__']['webhooks'] ),
			),
		);
	}

	/**
	 * Campi di un form atomico (Elementor v4, elemento "e-form"), nell'ordine in cui compaiono:
	 * [ id elemento => [ 'label' =>, 'type' => ] ]. Vuoto se quel post non ha un form atomico con quell'id.
	 *
	 * Nei form atomici ogni campo è un elemento a sé e l'archivio di Elementor salva le risposte con l'id dell'elemento
	 * (es. "1e667af7"). Il nome è nell'elemento etichetta ("e-form-label") collegato al campo: il suo "input-id" è il
	 * "_cssid" del campo; se il collegamento manca vale l'etichetta nello stesso contenitore.
	 *
	 * Questi form non entrano in forms(): le impostazioni sono salvate in un altro formato e da qui non si modificano.
	 */
	public static function atomic_fields( $post_id, $element_id ) {
		static $cache = array();
		$key = get_current_blog_id() . ':' . (int) $post_id . ':' . $element_id;
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}
		$cache[ $key ] = array();

		$data = get_post_meta( (int) $post_id, '_elementor_data', true );
		if ( is_string( $data ) ) {
			$data = false !== strpos( $data, '"e-form"' ) ? json_decode( $data, true ) : null;
		}
		$form = is_array( $data ) ? self::find_atomic_form( $data, (string) $element_id ) : null;
		if ( ! $form ) {
			return array();
		}

		$labels = array();
		$found  = array();
		self::walk_atomic( array( $form ), $labels, $found );

		$used = array();
		foreach ( $found as $id => $f ) {
			$label = '' !== $f['cssid'] && isset( $labels[ $f['cssid'] ] ) ? $labels[ $f['cssid'] ] : $f['near'];
			// Etichetta troppo lunga per fare da nome (es. il testo della privacy): meglio il "name" del campo, se c'è.
			if ( '' === $label || mb_strlen( $label ) > 60 ) {
				$name  = ucfirst( trim( str_replace( array( '-', '_' ), ' ', $f['name'] ) ) );
				$label = '' !== $name ? $name : wp_html_excerpt( $label, 60, '…' );
			}
			if ( '' === $label ) {
				$label = '' !== $f['cssid'] ? $f['cssid'] : $id;
			}
			// Due campi con lo stesso nome finirebbero nella stessa colonna del CSV.
			$used[ $label ] = ( $used[ $label ] ?? 0 ) + 1;
			$cache[ $key ][ $id ] = array(
				'label' => $used[ $label ] > 1 ? $label . ' (' . $used[ $label ] . ')' : $label,
				'type'  => $f['type'],
			);
		}
		return $cache[ $key ];
	}

	private static function find_atomic_form( array $elements, $id ) {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			if ( isset( $el['id'] ) && (string) $el['id'] === $id && 'e-form' === ( $el['elType'] ?? '' ) ) {
				return $el;
			}
			$in = ! empty( $el['elements'] ) && is_array( $el['elements'] ) ? self::find_atomic_form( $el['elements'], $id ) : null;
			if ( $in ) {
				return $in;
			}
		}
		return null;
	}

	/** Raccoglie le etichette (per id del campo collegato) e i campi di un form atomico. */
	private static function walk_atomic( array $elements, array &$labels, array &$found ) {
		static $types = array(
			'e-form-textarea'    => 'textarea',
			'e-form-select'      => 'select',
			'e-form-checkbox'    => 'checkbox',
			'e-form-file-upload' => 'upload',
		);
		static $skip = array( 'e-form-label', 'e-form-submit-button', 'e-form-honeypot' );

		$free = array(); // etichette di questo contenitore senza campo collegato
		$mine = array(); // campi di questo contenitore
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$w = (string) ( $el['widgetType'] ?? '' );
			$s = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
			if ( 'e-form-label' === $w ) {
				$text = self::atomic_label( self::atomic_value( $s['text'] ?? '' ) );
				$for  = self::atomic_value( $s['input-id'] ?? '' );
				if ( '' !== $for ) {
					$labels[ $for ] = $text;
				} else {
					$free[] = $text;
				}
			} elseif ( 0 === strpos( $w, 'e-form-' ) && ! in_array( $w, $skip, true ) && isset( $el['id'] ) ) {
				$type = self::atomic_value( $s['type'] ?? '' );
				$id   = (string) $el['id'];
				$mine[]       = $id;
				$found[ $id ] = array(
					'cssid' => self::atomic_value( $s['_cssid'] ?? '' ),
					'name'  => sanitize_text_field( self::atomic_value( $s['name'] ?? '' ) ),
					'type'  => $types[ $w ] ?? ( '' !== $type ? sanitize_key( $type ) : 'text' ),
					'near'  => '',
				);
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				self::walk_atomic( $el['elements'], $labels, $found );
			}
		}
		if ( 1 === count( $free ) && 1 === count( $mine ) ) {
			$found[ $mine[0] ]['near'] = $free[0];
		}
	}

	/** Valore di un'impostazione atomica: { "$$type": ..., "value": ... }, anche annidata (testo con "content"). */
	private static function atomic_value( $v ) {
		for ( $i = 0; $i < 6 && is_array( $v ); $i++ ) {
			$v = $v['value'] ?? ( $v['content'] ?? '' );
		}
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	/** Testo dell'etichetta senza HTML e senza l'asterisco dei campi obbligatori. */
	private static function atomic_label( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( $text, true ), ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( '/\s*\*$/', '', $text ) );
	}

	/** Etichetta leggibile del tipo di contenuto. */
	public static function type_label( $type ) {
		$map = array(
			'page'    => __( 'Pagina', 'lu3g-form-manager' ),
			'post'    => __( 'Articolo', 'lu3g-form-manager' ),
			'popup'   => __( 'Popup', 'lu3g-form-manager' ),
			'header'  => __( 'Header', 'lu3g-form-manager' ),
			'footer'  => __( 'Footer', 'lu3g-form-manager' ),
			'section' => __( 'Template sezione', 'lu3g-form-manager' ),
			'widget'  => __( 'Widget globale', 'lu3g-form-manager' ),
			'single'  => __( 'Template singolo', 'lu3g-form-manager' ),
		);
		if ( isset( $map[ $type ] ) ) {
			return $map[ $type ];
		}
		$obj = get_post_type_object( $type );
		return $obj ? $obj->labels->singular_name : ucfirst( (string) $type );
	}

	public static function edit_url( $post_id ) {
		return admin_url( 'post.php?post=' . (int) $post_id . '&action=elementor' );
	}
}
