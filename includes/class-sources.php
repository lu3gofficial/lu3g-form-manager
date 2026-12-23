<?php
/**
 * Moduli che non sono di Elementor (dalla 1.8.0): Contact Form 7, JetFormBuilder, WPForms, Gravity Forms, Fluent Forms.
 *
 * Ogni plugin di moduli ha un "adattatore" in includes/sources/ che:
 * - elenca i suoi moduli con i campi (per il pannello, i placeholder delle email e le etichette delle richieste);
 * - si aggancia all'invio riuscito del plugin (il suo hook ufficiale) e passa campi e dati della pagina a process();
 * - dove il plugin lo permette: sostituisce le sue email con quelle LU3G, cambia destinatari/oggetto/mittente,
 *   manda alla thank you page scelta qui.
 *
 * process() è uguale per tutti: salva la richiesta, fa partire il webhook LU3G (generale o del modulo), manda le email
 * LU3G e calcola la thank you page. Qualunque errore viene catturato: l'invio del visitatore non deve mai fallire per
 * colpa di questo plugin.
 *
 * Chiavi dei moduli: "<fonte>:<id del modulo>" (es. "cf7:123"), diverse da quelle di Elementor ("id post:id elemento").
 * Le funzioni disponibili per ogni fonte sono in caps():
 *   replace  = le email del plugin si possono sostituire con quella LU3G (altrimenti l'email LU3G parte in più);
 *   override = destinatari, oggetto, mittente, Cc/Ccn e Rispondi a dell'email del plugin si cambiano da qui;
 *   redirect = la thank you page scelta qui funziona.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_FM_Sources {

	/** @return array<string,string> id della fonte => classe dell'adattatore */
	public static function adapters() {
		return array(
			'cf7'     => 'LU3G_FM_Source_CF7',
			'jfb'     => 'LU3G_FM_Source_JFB',
			'wpforms' => 'LU3G_FM_Source_WPForms',
			'gravity' => 'LU3G_FM_Source_Gravity',
			'fluent'  => 'LU3G_FM_Source_Fluent',
		);
	}

	public static function load() {
		foreach ( array( 'cf7', 'jfb', 'wpforms', 'gravity', 'fluent' ) as $f ) {
			require_once LU3G_FM_PATH . 'includes/sources/class-source-' . $f . '.php';
		}
	}

	/** Adattatori dei plugin di moduli attivi sul sito. */
	public static function active() {
		$out = array();
		foreach ( self::adapters() as $id => $class ) {
			if ( class_exists( $class ) && $class::active() ) {
				$out[ $id ] = $class;
			}
		}
		return $out;
	}

	public static function init() {
		foreach ( self::active() as $class ) {
			$class::init();
		}
	}

	/** Nome del plugin di una fonte ('elementor' compreso). */
	public static function label( $source ) {
		if ( 'elementor' === $source || '' === (string) $source ) {
			return 'Elementor';
		}
		$a = self::adapters();
		return isset( $a[ $source ] ) && class_exists( $a[ $source ] ) ? $a[ $source ]::label() : (string) $source;
	}

	/** Funzioni disponibili per una fonte (vedi l'intestazione del file). Elementor: tutte. */
	public static function caps( $source ) {
		if ( 'elementor' === $source || '' === (string) $source ) {
			return array( 'replace' => true, 'override' => true, 'redirect' => true );
		}
		$a = self::adapters();
		return isset( $a[ $source ] ) && class_exists( $a[ $source ] ) ? $a[ $source ]::caps() : array( 'replace' => false, 'override' => false, 'redirect' => false );
	}

	/** Moduli di tutte le fonti attive, per chiave. */
	public static function forms() {
		$out = array();
		foreach ( self::active() as $class ) {
			try {
				foreach ( (array) $class::forms() as $f ) {
					$out[ $f['key'] ] = $f;
				}
			} catch ( \Throwable $e ) {
				self::log_error( $e );
			}
		}
		return $out;
	}

	/**
	 * Scheda di un modulo nello stesso formato dei form di Elementor (LU3G_FM_Scanner::describe), così pannello, email
	 * e webhook lo trattano allo stesso modo.
	 *
	 * @param string $source  Fonte (cf7, jfb…).
	 * @param string $id      Id del modulo nel suo plugin.
	 * @param string $name    Nome del modulo.
	 * @param array  $fields  [ [ id, label, type ] ].
	 * @param array  $extra   edit (link all'editor del plugin), post_id, to (destinatari impostati nel plugin).
	 */
	public static function make_form( $source, $id, $name, array $fields, array $extra = array() ) {
		return array(
			'key'        => $source . ':' . $id,
			'source'     => $source,
			'post_id'    => (int) ( $extra['post_id'] ?? 0 ),
			'element_id' => (string) $id,
			'name'       => '' !== trim( (string) $name ) ? wp_strip_all_tags( (string) $name ) : '#' . $id,
			'form_id'    => (string) $id,
			'post_title' => self::label( $source ),
			'post_type'  => $source,
			'status'     => 'publish',
			'fields'     => array_values( $fields ),
			'actions'    => array(),
			'edit'       => (string) ( $extra['edit'] ?? '' ),
			// Stessa struttura dei form di Elementor: qui servono solo i destinatari impostati nel plugin.
			'elementor'  => array(
				'to'               => (string) ( $extra['to'] ?? '' ),
				'subject'          => '',
				'from_email'       => '',
				'from_name'        => '',
				'reply_to'         => '',
				'cc'               => '',
				'bcc'              => '',
				'redirect'         => '',
				'redirect_dynamic' => false,
				'webhook'          => '',
				'webhook_dynamic'  => false,
			),
		);
	}

	/** Nome leggibile da un nome tecnico di campo ("your-name" → "Your name"). */
	public static function humanize( $name ) {
		$s = trim( preg_replace( '/[\s_\-]+/', ' ', (string) $name ) );
		return '' !== $s ? ucfirst( $s ) : (string) $name;
	}

	/** Valore di un campo come testo (le scelte multiple diventano "a, b"). */
	public static function value( $v ) {
		if ( is_array( $v ) ) {
			$v = implode( ', ', array_filter( array_map( array( __CLASS__, 'value' ), $v ), 'strlen' ) );
		}
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	/** Campi dell'invio nell'ordine del modulo; i valori arrivati senza campo noto vanno in fondo. */
	public static function fields_from_values( array $form, array $values ) {
		$out  = array();
		$seen = array();
		foreach ( $form['fields'] as $f ) {
			if ( array_key_exists( $f['id'], $values ) ) {
				$out[]               = array( 'id' => $f['id'], 'label' => $f['label'], 'type' => $f['type'], 'value' => self::value( $values[ $f['id'] ] ) );
				$seen[ $f['id'] ] = true;
			}
		}
		foreach ( $values as $k => $v ) {
			$k = (string) $k;
			if ( isset( $seen[ $k ] ) || '' === $k || '_' === $k[0] ) {
				continue;
			}
			$out[] = array( 'id' => $k, 'label' => self::humanize( $k ), 'type' => 'text', 'value' => self::value( $v ) );
		}
		return $out;
	}

	/** Dati della pagina e del visitatore, se l'adattatore non li ha già. */
	public static function meta( array $meta = array() ) {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- solo lettura, ripuliti qui
		$ref = (string) wp_get_referer();
		$out = array_merge(
			array(
				'page_url'   => esc_url_raw( $ref ),
				'page_title' => '',
				'ip'         => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
				'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
				'time'       => time(),
			),
			array_filter( $meta, 'strlen' )
		);
		// phpcs:enable
		if ( '' === $out['page_title'] && '' !== $out['page_url'] ) {
			$pid               = url_to_postid( $out['page_url'] );
			$out['page_title'] = $pid ? get_the_title( $pid ) : (string) wp_parse_url( $out['page_url'], PHP_URL_PATH );
		}
		return $out;
	}

	/** Thank you page impostata qui per un modulo, con i valori dei campi al posto dei {{campo}}; '' se non c'è. */
	public static function redirect_for( $key, array $ctx ) {
		$url = (string) LU3G_FM_Settings::form( $key )['redirect'];
		if ( '' === $url ) {
			return '';
		}
		$url = preg_replace_callback(
			'/\{\{([a-z0-9_\-]+)\}\}/i',
			function ( $m ) use ( $ctx ) {
				return rawurlencode( LU3G_FM_Emails::replace_text( '{{' . $m[1] . '}}', $ctx ) );
			},
			$url
		);
		return ( LU3G_FM_Settings::valid_url( $url ) || 0 === strpos( $url, '/' ) ) ? esc_url_raw( $url ) : '';
	}

	/**
	 * Invio riuscito di un modulo non Elementor: richiesta, webhook, email LU3G, thank you page.
	 *
	 * @param array $form   Scheda del modulo (make_form).
	 * @param array $fields Campi con valore [ [ id, label, type, value ] ].
	 * @param array $meta   page_url, page_title, ip, user_agent.
	 * @return array{id:int,redirect:string,ctx:array}
	 */
	public static function process( array $form, array $fields, array $meta = array() ) {
		$out = array( 'id' => 0, 'redirect' => '', 'ctx' => array() );
		try {
			$key  = $form['key'];
			$cfg  = LU3G_FM_Settings::form( $key );
			$caps = self::caps( $form['source'] );
			$ctx  = LU3G_FM_Emails::context( $form, $fields, self::meta( $meta ) );

			$id = LU3G_FM_DB::insert_submission(
				array(
					'form_key'   => $key,
					'form_name'  => mb_substr( $form['name'], 0, 200 ),
					'post_id'    => (int) $form['post_id'],
					'page_url'   => $ctx['meta']['page_url'],
					'fields'     => wp_json_encode( $ctx['fields'], JSON_UNESCAPED_UNICODE ),
					'ip'         => mb_substr( (string) $ctx['meta']['ip'], 0, 64 ),
					'user_agent' => mb_substr( (string) $ctx['meta']['user_agent'], 0, 500 ),
					'created'    => current_time( 'mysql', true ),
				)
			);
			$out['id']  = (int) $id;
			$out['ctx'] = $ctx;

			// Webhook LU3G: quello del modulo o quello generale (Impostazioni).
			$hook = LU3G_FM_Settings::webhook_for( $key );
			if ( $hook ) {
				LU3G_FM_Webhook::send( $hook['url'], $hook['method'], LU3G_FM_Webhook::payload( $ctx, $id ), $key, $id );
			}

			// Email all'amministratore col template LU3G (al posto di quelle del plugin, o in più se non si possono togliere).
			if ( 'lu3g' === $cfg['admin']['mode'] ) {
				$admin = $cfg['admin'];
				if ( '' === trim( (string) $admin['to'] ) ) {
					$admin['to'] = self::plain_recipients( (string) $form['elementor']['to'] );
				}
				if ( '' === trim( (string) $admin['to'] ) ) {
					$admin['to'] = get_option( 'admin_email' );
				}
				LU3G_FM_Emails::send( $admin, $ctx, 'admin' );
			}

			// Email di conferma a chi compila.
			if ( $cfg['user']['enabled'] ) {
				$user = $cfg['user'];
				$to   = '';
				if ( '' !== $user['to_field'] ) {
					$to = '{{' . $user['to_field'] . '}}';
				} else {
					foreach ( $fields as $f ) {
						if ( 'email' === $f['type'] || is_email( $f['value'] ) ) {
							$to = '{{' . $f['id'] . '}}';
							break;
						}
					}
				}
				if ( '' !== $to ) {
					$user['to'] = $to;
					LU3G_FM_Emails::send( $user, $ctx, 'user' );
				}
			}

			if ( ! empty( $caps['redirect'] ) ) {
				$out['redirect'] = self::redirect_for( $key, $ctx );
			}
		} catch ( \Throwable $e ) {
			self::log_error( $e );
		}
		return $out;
	}

	/** Destinatari del plugin solo se sono indirizzi veri (non tag come [_site_admin_email] o {admin_email}). */
	private static function plain_recipients( $list ) {
		$ok = array();
		foreach ( preg_split( '/[,;]+/', $list ) as $a ) {
			$a = trim( $a );
			if ( preg_match( '/<([^>]+)>/', $a, $m ) ) {
				$a = $m[1];
			}
			if ( is_email( $a ) ) {
				$ok[] = $a;
			}
		}
		return implode( ', ', $ok );
	}

	/** Valori di una richiesta per sostituire {{campo}} negli override delle email dei plugin. */
	public static function fill( $text, array $values ) {
		return preg_replace_callback(
			'/\{\{([a-z0-9_\-]+)\}\}/i',
			function ( $m ) use ( $values ) {
				return isset( $values[ $m[1] ] ) ? self::value( $values[ $m[1] ] ) : '';
			},
			(string) $text
		);
	}

	public static function log_error( \Throwable $e ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'LU3G Form Manager: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
