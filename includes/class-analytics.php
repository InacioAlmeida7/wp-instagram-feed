<?php
/**
 * Métricas:
 * - Portal: contagem anônima de impressões e cliques no feed do site (tabela {prefix}wpig_stats).
 * - Instagram: Insights agregados da Meta (Graph), coletados 1x por dia durante a sincronização e
 *   acumulados num histórico diário próprio (wpig_history_{id}, até 400 dias).
 * - Unificado: combinação das duas fontes.
 * Exportação CSV por aba.
 *
 * Options por conta:
 * - wpig_insights_{id} = estado da coleta (status, mensagens, pausa, métricas por publicação, público).
 * - wpig_history_{id}  = [ 'Y-m-d' => ['followers','reach','views','accounts_engaged','total_interactions',
 *                             'likes','comments','shares','saves','profile_links_taps','follows','unfollows',
 *                             '_r','_tv','_f' (marcadores de dia já consultado)] ].
 * Transient wpig_insights_backoff_{id} = pausa por limite de uso da API.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

class WPIG_Analytics {

	const TABLE        = 'wpig_stats';
	const DB_OPTION    = 'wpig_stats_db';
	const DB_VERSION   = '1';
	const TRACK_ACTION = 'wpig_track';
	const RATE_PREFIX  = 'wpig_rl_';
	const HISTORY_DAYS = 400;

	/**
	 * Eventos aceitos pelo endpoint de estatísticas. "impression" = o feed apareceu na tela
	 * do visitante (rolagem); os demais são cliques. O antigo "view" continua rejeitado.
	 */
	const EVENTS = array( 'impression', 'story', 'open', 'follow', 'instagram', 'more' );

	/** Eventos que contam como clique. */
	const CLICK_EVENTS = array( 'story', 'open', 'follow', 'instagram', 'more' );

	/** Publicações listadas em "Publicações mais ampliadas". */
	const TOP_LIMIT = 10;

	/* Insights da Meta. */
	const BACKOFF_PREFIX  = 'wpig_insights_backoff_';
	const BACKFILL_DAYS   = 90;
	const REFRESH_DAYS    = 3;
	const MAX_DAY_CALLS   = 30;
	const MAX_WINDOW      = 30;
	const MIN_AUDIENCE    = 100;
	const RATE_CODES      = array( 4, 17, 32, 613 );
	const BACKOFF_STEPS   = array( 3600, 10800, 21600, 86400 );
	const ACCOUNT_METRICS = array( 'views', 'accounts_engaged', 'total_interactions', 'likes', 'comments', 'shares', 'saves', 'profile_links_taps' );
	const MEDIA_METRICS   = array( 'reach', 'views', 'saved', 'shares', 'total_interactions', 'likes', 'comments' );
	const MEDIA_FALLBACK  = array( 'reach', 'views', 'saved', 'shares', 'total_interactions' );
	const IG_KEYS         = array( 'reach', 'views', 'accounts_engaged', 'total_interactions', 'likes', 'comments', 'shares', 'saves', 'profile_links_taps', 'follows', 'unfollows' );
	const META_TZ         = 'America/Los_Angeles';

	public static function init() {
		add_action( 'wp_ajax_' . self::TRACK_ACTION, array( __CLASS__, 'ajax_track' ) );
		add_action( 'wp_ajax_nopriv_' . self::TRACK_ACTION, array( __CLASS__, 'ajax_track' ) );
		add_action( 'admin_post_wpig_metrics_export', array( __CLASS__, 'admin_post_export' ) );
		add_action( 'admin_post_wpig_insights_refresh', array( __CLASS__, 'admin_post_refresh' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Tabela                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * @return string Nome da tabela do site atual.
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Cria/atualiza a tabela (dbDelta) no site atual.
	 */
	public static function install_table() {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
  day date NOT NULL,
  account_id varchar(32) NOT NULL DEFAULT '',
  media_id varchar(64) NOT NULL DEFAULT '',
  event varchar(20) NOT NULL DEFAULT '',
  hits int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,account_id,media_id,event),
  KEY account_day (account_id,day)
) {$charset};";
		dbDelta( $sql );
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Cria a tabela se ainda não existir para esta versão.
	 */
	public static function maybe_install_table() {
		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			self::install_table();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Endpoint público wpig_track                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * admin-ajax.php?action=wpig_track (priv e nopriv, sem nonce, sem cookies).
	 * Parâmetros: event, account (ID ou username), media (opcional).
	 */
	public static function ajax_track() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			nocache_headers();
			wp_send_json( array( 'ok' => false ), 405 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing
		$event   = isset( $_POST['event'] ) ? sanitize_key( wp_unslash( $_POST['event'] ) ) : '';
		$account = isset( $_POST['account'] ) ? sanitize_text_field( wp_unslash( $_POST['account'] ) ) : '';
		$media   = isset( $_POST['media'] ) ? sanitize_text_field( wp_unslash( $_POST['media'] ) ) : '';
		if ( '' === $media && isset( $_POST['media_id'] ) ) {
			$media = sanitize_text_field( wp_unslash( $_POST['media_id'] ) );
		}
		// phpcs:enable

		nocache_headers();
		$result = self::track( $event, $account, $media, self::client_fingerprint() );
		if ( is_wp_error( $result ) ) {
			$code = 'wpig_rate_limited' === $result->get_error_code() ? 429 : ( 'wpig_stats_disabled' === $result->get_error_code() ? 200 : 400 );
			wp_send_json( array( 'ok' => false ), $code );
		}
		wp_send_json( array( 'ok' => true ), 200 );
	}

	/**
	 * Valida e registra um evento. Nada que identifique o visitante é gravado.
	 *
	 * @param string $event       Evento (whitelist EVENTS).
	 * @param string $account     ID ou username da conta ('' = padrão).
	 * @param string $media_id    ID da publicação/story ('' = evento do feed).
	 * @param string $fingerprint Valor efêmero para o limite anti-abuso ('' desativa o limite).
	 * @return true|WP_Error
	 */
	public static function track( $event, $account, $media_id = '', $fingerprint = '' ) {
		$settings = WPIG_Repository::get_settings();
		if ( empty( $settings['site_stats'] ) ) {
			return new WP_Error( 'wpig_stats_disabled', 'disabled' );
		}

		$event = sanitize_key( (string) $event );
		if ( ! in_array( $event, self::EVENTS, true ) ) {
			return new WP_Error( 'wpig_bad_event', 'event' );
		}

		$id = WPIG_Repository::resolve_account( (string) $account );
		if ( '' === $id || ! WPIG_Accounts::exists( $id ) ) {
			return new WP_Error( 'wpig_bad_account', 'account' );
		}

		$media_id = (string) $media_id;
		if ( 'impression' === $event ) {
			// Impressão é sempre do feed inteiro.
			$media_id = '';
		} elseif ( 'story' === $event ) {
			// Story: guarda o ID só se for um story conhecido da conta; senão conta como evento do feed.
			if ( '' !== $media_id && ( ! preg_match( '/^[0-9A-Za-z_\-]{1,64}$/', $media_id ) || ! self::is_known_story( $id, $media_id ) ) ) {
				$media_id = '';
			}
		} elseif ( '' !== $media_id ) {
			$visible_ids = array_diff(
				WPIG_Repository::get_media_ids( $id ),
				WPIG_Repository::get_hidden_ids( $id )
			);
			if ( ! preg_match( '/^[0-9A-Za-z_\-]{1,64}$/', $media_id ) || ! in_array( $media_id, $visible_ids, true ) ) {
				return new WP_Error( 'wpig_bad_media', 'media' );
			}
		} elseif ( 'open' === $event ) {
			return new WP_Error( 'wpig_bad_media', 'media' );
		}

		if ( '' !== $fingerprint && ! self::rate_limit_ok( $fingerprint ) ) {
			return new WP_Error( 'wpig_rate_limited', 'limit' );
		}

		return self::record_hit( $id, $media_id, $event ) ? true : new WP_Error( 'wpig_db_error', 'db' );
	}

	/**
	 * O ID é de um story em cache (ativo) da conta?
	 *
	 * @param string $id       Conta.
	 * @param string $story_id Story.
	 * @return bool
	 */
	private static function is_known_story( $id, $story_id ) {
		$cache = get_option( 'wpig_stories_' . $id, array() );
		if ( is_array( $cache ) && ! empty( $cache['items'] ) && is_array( $cache['items'] ) ) {
			foreach ( $cache['items'] as $item ) {
				if ( is_array( $item ) && isset( $item['id'] ) && (string) $item['id'] === $story_id ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Hash efêmero (IP + dia) usado só como chave do transient anti-abuso.
	 * Não inclui User-Agent para impedir bypass de limite e exaustão de wp_options.
	 *
	 * @return string
	 */
	private static function client_fingerprint() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return hash_hmac( 'sha256', $ip . '|' . gmdate( 'Y-m-d' ), wp_salt( 'nonce' ) );
	}

	/**
	 * Limite diário de eventos por cliente (filtro wpig_track_daily_limit, padrão 300).
	 *
	 * @param string $fingerprint Hash.
	 * @return bool
	 */
	private static function rate_limit_ok( $fingerprint ) {
		$limit = (int) apply_filters( 'wpig_track_daily_limit', 300 );
		if ( $limit <= 0 ) {
			return true;
		}
		$key   = self::RATE_PREFIX . substr( hash( 'sha256', (string) $fingerprint ), 0, 24 );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		$ttl = max( 60, DAY_IN_SECONDS - ( time() % DAY_IN_SECONDS ) );
		set_transient( $key, $count + 1, $ttl );
		return true;
	}

	/**
	 * Upsert do contador diário.
	 *
	 * @return bool
	 */
	private static function record_hit( $account_id, $media_id, $event ) {
		global $wpdb;
		$table  = self::table_name();
		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$table} (day, account_id, media_id, event, hits) VALUES (%s, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				current_time( 'Y-m-d' ),
				(string) $account_id,
				(string) $media_id,
				(string) $event
			)
		);
		return false !== $result;
	}

	/* ------------------------------------------------------------------ */
	/* Portal: consultas                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Totais por dia e evento entre duas datas (inclusive).
	 *
	 * @param string $id   Conta.
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array[] Linhas day/event/hits.
	 */
	private static function query_rows( $id, $from, $to ) {
		global $wpdb;
		$table  = self::table_name();
		$events = "'" . implode( "','", self::EVENTS ) . "'";
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT day, event, SUM(hits) AS hits FROM {$table} WHERE account_id = %s AND day >= %s AND day <= %s AND event IN ({$events}) GROUP BY day, event", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$id,
				$from,
				$to
			),
			ARRAY_A
		);
	}

	/**
	 * Contagens do portal por publicação (aberturas e "Ver no Instagram").
	 *
	 * @param string $id   Conta.
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array media_id => [evento => hits]
	 */
	public static function site_media_stats( $id, $from, $to ) {
		global $wpdb;
		$table = self::table_name();
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT media_id, event, SUM(hits) AS hits FROM {$table} WHERE account_id = %s AND day >= %s AND day <= %s AND media_id <> '' AND event IN ('open','instagram') GROUP BY media_id, event", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$id,
				$from,
				$to
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$mid = (string) $row['media_id'];
			if ( ! isset( $out[ $mid ] ) ) {
				$out[ $mid ] = array(
					'open'      => 0,
					'instagram' => 0,
				);
			}
			$out[ $mid ][ (string) $row['event'] ] = (int) $row['hits'];
		}
		return $out;
	}

	/**
	 * Impressões e cliques no feed do site para a conta, com comparação ao período anterior.
	 *
	 * @param string $account Conta (ID/username; '' = padrão).
	 * @param int    $days    Período em dias (1–400).
	 * @return array ['enabled','account','from','to','totals','prev','delta'=>[evento=>float|null],'clicks','prev_clicks',
	 *               'clicks_delta','ctr','prev_ctr','series'=>[['date',evento=>int...]],'top_posts'=>[...]]
	 */
	public static function site_stats( $account = '', $days = 30 ) {
		global $wpdb;
		$id       = WPIG_Repository::resolve_account( $account );
		$days     = max( 1, min( self::HISTORY_DAYS, (int) $days ) );
		$dates    = self::date_range( $days );
		$prev     = self::date_range( $days, $days );
		$settings = WPIG_Repository::get_settings();
		$zero     = array_fill_keys( self::EVENTS, 0 );

		$out = array(
			'enabled'      => ! empty( $settings['site_stats'] ),
			'account'      => $id,
			'from'         => $dates[0],
			'to'           => end( $dates ),
			'totals'       => $zero,
			'prev'         => $zero,
			'delta'        => array_fill_keys( self::EVENTS, null ),
			'clicks'       => 0,
			'prev_clicks'  => 0,
			'clicks_delta' => null,
			'ctr'          => null,
			'prev_ctr'     => null,
			'series'       => array(),
			'top_posts'    => array(),
		);

		$by_day = array();
		foreach ( $dates as $date ) {
			$by_day[ $date ] = array_merge( array( 'date' => $date ), $zero );
		}

		if ( '' !== $id ) {
			foreach ( self::query_rows( $id, $out['from'], $out['to'] ) as $row ) {
				$day   = (string) $row['day'];
				$event = (string) $row['event'];
				if ( isset( $by_day[ $day ] ) && isset( $zero[ $event ] ) ) {
					$by_day[ $day ][ $event ] += (int) $row['hits'];
					$out['totals'][ $event ]  += (int) $row['hits'];
				}
			}
			foreach ( self::query_rows( $id, $prev[0], end( $prev ) ) as $row ) {
				$event = (string) $row['event'];
				if ( isset( $zero[ $event ] ) ) {
					$out['prev'][ $event ] += (int) $row['hits'];
				}
			}
			foreach ( self::EVENTS as $event ) {
				$out['delta'][ $event ] = self::delta( $out['totals'][ $event ], $out['prev'][ $event ] );
			}

			$table = self::table_name();
			$top   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT media_id, SUM(hits) AS hits FROM {$table} WHERE account_id = %s AND day >= %s AND day <= %s AND event = %s AND media_id <> '' GROUP BY media_id ORDER BY hits DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$id,
					$out['from'],
					$out['to'],
					'open',
					self::TOP_LIMIT
				),
				ARRAY_A
			);
			$index = self::media_index( $id );
			foreach ( (array) $top as $row ) {
				$media_id = (string) $row['media_id'];
				$post     = isset( $index[ $media_id ] ) ? $index[ $media_id ] : null;

				$out['top_posts'][] = array(
					'id'        => $media_id,
					'opens'     => (int) $row['hits'],
					'permalink' => $post && isset( $post['permalink'] ) ? (string) $post['permalink'] : '',
					'thumb'     => $post ? self::thumb_url( $post, $id ) : '',
					'caption'   => $post ? self::short_caption( $post ) : '',
				);
			}
		}

		foreach ( self::CLICK_EVENTS as $event ) {
			$out['clicks']      += $out['totals'][ $event ];
			$out['prev_clicks'] += $out['prev'][ $event ];
		}
		$out['clicks_delta'] = self::delta( $out['clicks'], $out['prev_clicks'] );
		$out['ctr']          = self::ratio( $out['clicks'], $out['totals']['impression'] );
		$out['prev_ctr']     = self::ratio( $out['prev_clicks'], $out['prev']['impression'] );

		foreach ( $by_day as $date => $row ) {
			$clicks = 0;
			foreach ( self::CLICK_EVENTS as $event ) {
				$clicks += $row[ $event ];
			}
			$by_day[ $date ]['clicks'] = $clicks;
		}
		$out['series'] = array_values( $by_day );
		return $out;
	}

	/**
	 * Variação percentual (null quando o período anterior é zero/indisponível).
	 *
	 * @param int|float|null $value Atual.
	 * @param int|float|null $prev  Anterior.
	 * @return float|null
	 */
	public static function delta( $value, $prev ) {
		if ( null === $value || null === $prev || (float) $prev <= 0 ) {
			return null;
		}
		return round( ( (float) $value - (float) $prev ) / (float) $prev * 100, 1 );
	}

	/**
	 * Percentual a ÷ b (null quando b é zero).
	 *
	 * @param int|float|null $a Numerador.
	 * @param int|float|null $b Denominador.
	 * @return float|null
	 */
	public static function ratio( $a, $b ) {
		if ( null === $a || null === $b || (float) $b <= 0 ) {
			return null;
		}
		return round( (float) $a / (float) $b * 100, 1 );
	}

	/* ------------------------------------------------------------------ */
	/* Instagram: estado e histórico                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Estado da coleta de Insights (normalizado).
	 *
	 * @param string $id Conta.
	 * @return array
	 */
	public static function get_state( $id ) {
		$raw = get_option( WPIG_Accounts::option_name( 'insights', $id ), array() );
		$raw = is_array( $raw ) ? $raw : array();
		$out = array(
			'fetched_at'    => isset( $raw['fetched_at'] ) ? (int) $raw['fetched_at'] : 0,
			'attempt_at'    => isset( $raw['attempt_at'] ) ? (int) $raw['attempt_at'] : 0,
			'complete'      => ! empty( $raw['complete'] ),
			'status'        => isset( $raw['status'] ) && in_array( $raw['status'], array( 'ok', 'unavailable', 'backoff', 'error' ), true ) ? $raw['status'] : '',
			'message'       => isset( $raw['message'] ) ? (string) $raw['message'] : '',
			'code'          => isset( $raw['code'] ) ? (int) $raw['code'] : 0,
			'notes'         => isset( $raw['notes'] ) && is_array( $raw['notes'] ) ? array_map( 'strval', $raw['notes'] ) : array(),
			'backoff_level' => isset( $raw['backoff_level'] ) ? max( 0, (int) $raw['backoff_level'] ) : 0,
			'backoff_until' => isset( $raw['backoff_until'] ) ? (int) $raw['backoff_until'] : 0,
			'media'         => array(),
			'audience'      => isset( $raw['audience'] ) && is_array( $raw['audience'] ) ? $raw['audience'] : array(),
		);
		if ( isset( $raw['media'] ) && is_array( $raw['media'] ) ) {
			foreach ( $raw['media'] as $mid => $row ) {
				if ( is_array( $row ) ) {
					$out['media'][ (string) $mid ] = $row;
				}
			}
		}
		return $out;
	}

	/**
	 * @param string $id    Conta.
	 * @param array  $state Estado.
	 */
	private static function save_state( $id, array $state ) {
		update_option( WPIG_Accounts::option_name( 'insights', $id ), $state, false );
	}

	/**
	 * Histórico diário próprio (seguidores + Insights por dia).
	 *
	 * @param string $id Conta.
	 * @return array 'Y-m-d' => linha
	 */
	public static function get_history( $id ) {
		$raw = get_option( WPIG_Accounts::option_name( 'history', $id ), array() );
		$out = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $date => $row ) {
				if ( is_array( $row ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ) {
					$out[ (string) $date ] = $row;
				}
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Grava o histórico mantendo no máximo HISTORY_DAYS dias (merge por data feito pelo chamador).
	 *
	 * @param string $id      Conta.
	 * @param array  $history Histórico.
	 */
	private static function save_history( $id, array $history ) {
		$cutoff = self::shift_date( current_time( 'Y-m-d' ), -self::HISTORY_DAYS );
		foreach ( array_keys( $history ) as $date ) {
			if ( $date < $cutoff ) {
				unset( $history[ $date ] );
			}
		}
		ksort( $history );
		update_option( WPIG_Accounts::option_name( 'history', $id ), $history, false );
	}

	/**
	 * Guarda o número de seguidores do dia (chamado a cada sincronização; não usa Insights).
	 *
	 * @param string   $id    Conta.
	 * @param int|null $count Seguidores.
	 */
	public static function record_followers( $id, $count ) {
		$id = WPIG_Accounts::sanitize_id( $id );
		if ( '' === $id || null === $count ) {
			return;
		}
		$history = self::get_history( $id );
		$today   = current_time( 'Y-m-d' );
		if ( isset( $history[ $today ]['followers'] ) && (int) $history[ $today ]['followers'] === (int) $count ) {
			return;
		}
		$history[ $today ]['followers'] = max( 0, (int) $count );
		self::save_history( $id, $history );
	}

	/**
	 * Seguidores atuais (cache do perfil).
	 *
	 * @param string $id Conta.
	 * @return int|null
	 */
	private static function current_followers( $id ) {
		$profile = get_option( WPIG_Accounts::option_name( 'profile', $id ), array() );
		return is_array( $profile ) && isset( $profile['followers_count'] ) && null !== $profile['followers_count'] ? (int) $profile['followers_count'] : null;
	}

	/**
	 * Fim da pausa por limite de uso (0 = sem pausa).
	 *
	 * @param string $id Conta.
	 * @return int
	 */
	public static function backoff_until( $id ) {
		$until = (int) get_transient( self::BACKOFF_PREFIX . $id );
		return $until > time() ? $until : 0;
	}

	/* ------------------------------------------------------------------ */
	/* Instagram: coleta                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Coleta durante a sincronização, no máximo 1x por dia (ou continua uma coleta parcial,
	 * no máximo 1x por hora). Não faz nada durante a pausa por limite de uso.
	 *
	 * @param string $id       Conta.
	 * @param string $token    Token.
	 * @param mixed  $conn     Conexão da conta (WPIG_Accounts::connection()).
	 * @param int    $deadline Horário-limite (Unix; 0 = orçamento padrão).
	 * @return true|WP_Error|null null quando não era hora de coletar.
	 */
	public static function maybe_collect( $id, $token = '', $conn = null, $deadline = 0 ) {
		if ( ! apply_filters( 'wpig_collect_insights', true, $id ) ) {
			return null;
		}
		$id = WPIG_Accounts::sanitize_id( $id );
		if ( '' === $id || self::backoff_until( $id ) ) {
			return null;
		}
		if ( ! self::should_collect( self::get_state( $id ) ) ) {
			return null;
		}
		return self::collect( $id, $token, $conn, $deadline );
	}

	/**
	 * É hora de coletar?
	 *
	 * @param array $state Estado.
	 * @return bool
	 */
	private static function should_collect( array $state ) {
		if ( ! $state['fetched_at'] && ! $state['attempt_at'] ) {
			return true;
		}
		if ( ! $state['complete'] ) {
			return time() - $state['attempt_at'] >= HOUR_IN_SECONDS;
		}
		return wp_date( 'Y-m-d', $state['fetched_at'] ) !== current_time( 'Y-m-d' );
	}

	/**
	 * Coleta os Insights da conta (respeita a pausa por limite de uso).
	 *
	 * @param string $id       Conta.
	 * @param string $token    Token ('' = token da conta).
	 * @param mixed  $conn     Conexão da conta (null = da conta).
	 * @param int    $deadline Horário-limite (Unix; 0 = orçamento padrão).
	 * @return true|WP_Error
	 */
	public static function collect( $id, $token = '', $conn = null, $deadline = 0 ) {
		$id = WPIG_Accounts::sanitize_id( $id );
		if ( '' === $id || ! WPIG_Accounts::exists( $id ) ) {
			return new WP_Error( 'wpig_no_account', __( 'Conta do Instagram não encontrada.', 'wp-instagram-feed' ) );
		}
		$until = self::backoff_until( $id );
		if ( $until ) {
			return new WP_Error(
				'wpig_insights_backoff',
				/* translators: %s: data e hora */
				sprintf( __( 'A Meta limitou temporariamente as consultas desta conta. Nova tentativa a partir de %s.', 'wp-instagram-feed' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $until ) ),
				array( 'until' => $until )
			);
		}
		if ( '' === (string) $token ) {
			$token = WPIG_Accounts::get_access_token( $id );
		}
		if ( '' === (string) $token ) {
			return new WP_Error( 'wpig_not_connected', __( 'Conta do Instagram sem token válido (expirado, ausente ou ilegível). Reconecte a conta.', 'wp-instagram-feed' ) );
		}
		if ( null === $conn ) {
			$conn = WPIG_Accounts::connection( $id );
		}
		$norm = WPIG_API::connection( $conn );
		if ( '' === $norm['node'] ) {
			return new WP_Error( 'wpig_no_ig_id', __( 'ID da conta do Instagram não configurado.', 'wp-instagram-feed' ) );
		}
		if ( $deadline <= 0 ) {
			$deadline = time() + (int) apply_filters( 'wpig_insights_time_budget', wp_doing_cron() ? 120 : 20 );
		}

		$ctx = array(
			'id'       => $id,
			'token'    => (string) $token,
			'conn'     => $conn,
			'node'     => $norm['node'],
			'deadline' => (int) $deadline,
			'calls'    => 0,
		);

		$state               = self::get_state( $id );
		$state['attempt_at'] = time();
		$state['notes']      = array();
		$history             = self::get_history( $id );
		$followers           = self::current_followers( $id );
		if ( null !== $followers ) {
			$history[ current_time( 'Y-m-d' ) ]['followers'] = $followers;
		}

		try {
			$result = self::run_collection( $ctx, $state, $history, $followers );
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'wpig_exception', $e->getMessage() );
		}

		self::save_history( $id, $history );

		if ( is_wp_error( $result ) ) {
			$kind = self::error_kind( $result );
			$code = self::api_code( $result );
			if ( 'rate' === $kind ) {
				$steps                  = self::BACKOFF_STEPS;
				$level                  = min( count( $steps ) - 1, $state['backoff_level'] );
				$ttl                    = (int) $steps[ $level ];
				$state['backoff_level'] = $level + 1;
				$state['backoff_until'] = time() + $ttl;
				$state['status']        = 'backoff';
				$state['code']          = $code;
				/* translators: 1: código do erro, 2: data e hora */
				$state['message'] = sprintf( __( 'A Meta limitou temporariamente as consultas (código %1$d). A coleta foi pausada e volta a partir de %2$s.', 'wp-instagram-feed' ), $code, wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $state['backoff_until'] ) );
				set_transient( self::BACKOFF_PREFIX . $id, $state['backoff_until'], $ttl );
			} elseif ( 'unavailable' === $kind ) {
				$state['status']     = 'unavailable';
				$state['code']       = $code;
				$state['message']    = self::unavailable_message( $code );
				$state['fetched_at'] = time();
				$state['complete']   = true;
			} else {
				$state['status']   = 'error';
				$state['code']     = $code;
				$state['message']  = WPIG_API::mask( $result->get_error_message() );
				$state['complete'] = false;
			}
			self::save_state( $id, $state );
			return $result;
		}

		$state['status']        = 'ok';
		$state['code']          = 0;
		$state['message']       = '';
		$state['backoff_level'] = 0;
		$state['backoff_until'] = 0;
		$state['complete']      = true === $result;
		if ( true === $result ) {
			$state['fetched_at'] = time();
			if ( class_exists( 'WPIG_Cron' ) ) {
				WPIG_Cron::record_run( 'insights' );
			}
		}
		self::save_state( $id, $state );
		return true;
	}

	/**
	 * Mensagem para #10/#200 (métricas indisponíveis para a conta/token).
	 *
	 * @param int $code Código.
	 * @return string
	 */
	private static function unavailable_message( $code ) {
		/* translators: %d: código do erro da API */
		return sprintf( __( 'A Meta não liberou as métricas desta conta (código %d). Verifique se o token tem a permissão instagram_manage_insights e se a conta do Instagram é Profissional. O plugin tenta de novo amanhã.', 'wp-instagram-feed' ), (int) $code );
	}

	/**
	 * Executa as etapas da coleta.
	 *
	 * @param array    $ctx       Contexto (token, conexão, prazo).
	 * @param array    $state     Estado (por referência).
	 * @param array    $history   Histórico (por referência).
	 * @param int|null $followers Seguidores atuais.
	 * @return bool|WP_Error true = concluída, false = parcial (prazo), WP_Error = interrompida.
	 */
	private static function run_collection( array &$ctx, array &$state, array &$history, $followers ) {
		$big   = null !== $followers && $followers >= self::MIN_AUDIENCE;
		$plan  = self::days_to_fetch( $history, $big );
		$fatal = array( 'rate', 'token', 'unavailable' );

		// 1) Alcance: série diária (period=day), em janelas de até 30 dias.
		foreach ( self::windows( $plan['reach'] ) as $window ) {
			if ( self::out_of_time( $ctx ) ) {
				return false;
			}
			$first = self::meta_day_bounds( $window[0] );
			$last  = self::meta_day_bounds( end( $window ) );
			$data  = self::api(
				$ctx,
				$ctx['node'],
				array(
					'metric' => 'reach',
					'period' => 'day',
					'since'  => $first[0],
					'until'  => $last[1],
				)
			);
			if ( is_wp_error( $data ) ) {
				if ( in_array( self::error_kind( $data ), $fatal, true ) ) {
					return $data;
				}
				$state['notes']['reach'] = WPIG_API::mask( $data->get_error_message() );
			} else {
				foreach ( self::parse_series( $data, 'reach' ) as $date => $value ) {
					$history[ $date ]['reach'] = $value;
				}
			}
			foreach ( $window as $date ) {
				$history[ $date ]['_r'] = 1;
			}
		}

		// 2) Totais por dia (metric_type=total_value, um dia por chamada).
		foreach ( $plan['tv'] as $date ) {
			if ( self::out_of_time( $ctx ) ) {
				return false;
			}
			$bounds = self::meta_day_bounds( $date );
			$data   = self::api(
				$ctx,
				$ctx['node'],
				array(
					'metric'      => implode( ',', self::ACCOUNT_METRICS ),
					'period'      => 'day',
					'metric_type' => 'total_value',
					'since'       => $bounds[0],
					'until'       => $bounds[1],
				)
			);
			if ( is_wp_error( $data ) ) {
				if ( in_array( self::error_kind( $data ), $fatal, true ) ) {
					return $data;
				}
				$state['notes']['total_value'] = WPIG_API::mask( $data->get_error_message() );
			} else {
				foreach ( self::parse_total_values( $data ) as $metric => $value ) {
					$history[ $date ][ $metric ] = $value;
				}
			}
			$history[ $date ]['_tv'] = 1;
		}

		// 3) Novos seguidores / deixaram de seguir (somente contas com 100+ seguidores).
		foreach ( $plan['follows'] as $date ) {
			if ( self::out_of_time( $ctx ) ) {
				return false;
			}
			$bounds = self::meta_day_bounds( $date );
			$data   = self::api(
				$ctx,
				$ctx['node'],
				array(
					'metric'      => 'follows_and_unfollows',
					'period'      => 'day',
					'metric_type' => 'total_value',
					'breakdown'   => 'follow_type',
					'since'       => $bounds[0],
					'until'       => $bounds[1],
				)
			);
			if ( is_wp_error( $data ) ) {
				if ( in_array( self::error_kind( $data ), array( 'rate', 'token' ), true ) ) {
					return $data;
				}
				$state['notes']['follows'] = WPIG_API::mask( $data->get_error_message() );
			} else {
				$parsed = self::parse_follows( $data );
				if ( null !== $parsed ) {
					$history[ $date ]['follows']   = $parsed[0];
					$history[ $date ]['unfollows'] = $parsed[1];
				}
			}
			$history[ $date ]['_f'] = 1;
		}

		// 4) Métricas por publicação.
		$result = self::collect_media( $ctx, $state );
		if ( true !== $result ) {
			return $result;
		}

		// 5) Público (semanal; somente contas com 100+ seguidores).
		return self::collect_audience( $ctx, $state, $big );
	}

	/**
	 * Métricas de todas as publicações em cache: diárias nos primeiros 7 dias, semanais depois.
	 *
	 * @param array $ctx   Contexto.
	 * @param array $state Estado (por referência).
	 * @return bool|WP_Error
	 */
	private static function collect_media( array &$ctx, array &$state ) {
		$now   = time();
		$today = current_time( 'Y-m-d' );
		$keep  = array();
		$done  = true;
		foreach ( WPIG_Repository::raw_media( $ctx['id'] ) as $post ) {
			if ( ! is_array( $post ) || empty( $post['id'] ) ) {
				continue;
			}
			$mid          = (string) $post['id'];
			$keep[ $mid ] = true;
			if ( ! preg_match( '/^[0-9A-Za-z_]{1,64}$/', $mid ) ) {
				continue;
			}
			$prev = isset( $state['media'][ $mid ] ) ? $state['media'][ $mid ] : array();
			$last = isset( $prev['fetched_at'] ) ? (int) $prev['fetched_at'] : 0;
			$age  = $now - ( isset( $post['timestamp'] ) ? (int) $post['timestamp'] : 0 );
			$due  = $age < WEEK_IN_SECONDS ? ( ! $last || wp_date( 'Y-m-d', $last ) !== $today ) : ( $now - $last >= WEEK_IN_SECONDS - HOUR_IN_SECONDS );
			if ( ! $due ) {
				continue;
			}
			if ( self::out_of_time( $ctx ) ) {
				$done = false;
				break;
			}
			$data = self::api( $ctx, $mid, array( 'metric' => implode( ',', self::MEDIA_METRICS ) ) );
			if ( is_wp_error( $data ) && 100 === self::api_code( $data ) ) {
				$data = self::api( $ctx, $mid, array( 'metric' => implode( ',', self::MEDIA_FALLBACK ) ) );
			}
			if ( is_wp_error( $data ) ) {
				if ( in_array( self::error_kind( $data ), array( 'rate', 'token' ), true ) ) {
					self::prune_media( $state, $keep, false );
					return $data;
				}
				$state['media'][ $mid ] = array_merge(
					$prev,
					array(
						'fetched_at'  => $now,
						'unavailable' => true,
					)
				);
				continue;
			}
			$row = array(
				'fetched_at'  => $now,
				'unavailable' => false,
			);
			foreach ( self::parse_total_values( $data ) as $metric => $value ) {
				$row[ $metric ] = $value;
			}
			$state['media'][ $mid ] = $row;
		}
		self::prune_media( $state, $keep, $done );
		return $done;
	}

	/**
	 * Remove do estado as publicações que saíram do cache.
	 *
	 * @param array $state    Estado (por referência).
	 * @param array $keep     IDs vistos.
	 * @param bool  $complete A lista foi percorrida inteira.
	 */
	private static function prune_media( array &$state, array $keep, $complete ) {
		if ( ! $complete ) {
			return;
		}
		foreach ( array_keys( $state['media'] ) as $mid ) {
			if ( ! isset( $keep[ $mid ] ) ) {
				unset( $state['media'][ $mid ] );
			}
		}
	}

	/**
	 * Demografia de seguidores e de quem interagiu + melhor horário (semanal, 100+ seguidores).
	 *
	 * @param array $ctx   Contexto.
	 * @param array $state Estado (por referência).
	 * @param bool  $big   Conta com 100+ seguidores.
	 * @return bool|WP_Error
	 */
	private static function collect_audience( array &$ctx, array &$state, $big ) {
		$now  = time();
		$prev = $state['audience'];
		if ( ! $big ) {
			$state['audience'] = array(
				'fetched_at' => $now,
				'below'      => true,
			);
			return true;
		}
		if ( empty( $prev['below'] ) && ! empty( $prev['fetched_at'] ) && $now - (int) $prev['fetched_at'] < WEEK_IN_SECONDS - HOUR_IN_SECONDS ) {
			return true;
		}

		$audience = array(
			'fetched_at' => $now,
			'below'      => false,
			'follower'   => array(),
			'engaged'    => array(),
			'online'     => array(),
		);
		$jobs     = array(
			array( 'follower', 'follower_demographics', 'age' ),
			array( 'follower', 'follower_demographics', 'gender' ),
			array( 'follower', 'follower_demographics', 'city' ),
			array( 'follower', 'follower_demographics', 'country' ),
			array( 'engaged', 'engaged_audience_demographics', 'age' ),
			array( 'engaged', 'engaged_audience_demographics', 'gender' ),
			array( 'engaged', 'engaged_audience_demographics', 'country' ),
		);
		foreach ( $jobs as $job ) {
			if ( self::out_of_time( $ctx ) ) {
				return false;
			}
			$data = self::api(
				$ctx,
				$ctx['node'],
				array(
					'metric'      => $job[1],
					'period'      => 'lifetime',
					'timeframe'   => 'this_month',
					'metric_type' => 'total_value',
					'breakdown'   => $job[2],
				)
			);
			if ( is_wp_error( $data ) ) {
				if ( in_array( self::error_kind( $data ), array( 'rate', 'token' ), true ) ) {
					return $data;
				}
				$state['notes'][ $job[1] ] = WPIG_API::mask( $data->get_error_message() );
				continue;
			}
			$values = self::parse_breakdown( $data );
			if ( $values ) {
				$audience[ $job[0] ][ $job[2] ] = $values;
			}
		}

		if ( self::out_of_time( $ctx ) ) {
			return false;
		}
		$data = self::api(
			$ctx,
			$ctx['node'],
			array(
				'metric' => 'online_followers',
				'period' => 'lifetime',
			)
		);
		if ( is_wp_error( $data ) ) {
			if ( in_array( self::error_kind( $data ), array( 'rate', 'token' ), true ) ) {
				return $data;
			}
		} else {
			$audience['online'] = self::parse_online( $data );
		}

		$state['audience'] = $audience;
		return true;
	}

	/**
	 * Dias a consultar (do mais recente para o mais antigo): os 3 últimos sempre (atraso de
	 * até 48h da Meta) e os que faltam nos últimos 90, limitado por execução.
	 *
	 * @param array $history Histórico.
	 * @param bool  $follows Consultar follows_and_unfollows.
	 * @return array ['reach'=>[datas crescentes],'tv'=>[datas],'follows'=>[datas]]
	 */
	private static function days_to_fetch( array $history, $follows ) {
		$yesterday = self::meta_yesterday();
		$cap       = max( 1, (int) apply_filters( 'wpig_insights_max_day_calls', self::MAX_DAY_CALLS ) );
		$backfill  = max( self::REFRESH_DAYS, min( self::HISTORY_DAYS, (int) apply_filters( 'wpig_insights_backfill_days', self::BACKFILL_DAYS ) ) );
		$plan      = array(
			'reach'   => array(),
			'tv'      => array(),
			'follows' => array(),
		);
		for ( $i = 0; $i < $backfill; $i++ ) {
			$date   = self::shift_date( $yesterday, -$i );
			$recent = $i < self::REFRESH_DAYS;
			$row    = isset( $history[ $date ] ) ? $history[ $date ] : array();
			if ( $recent || empty( $row['_r'] ) ) {
				$plan['reach'][] = $date;
			}
			if ( count( $plan['tv'] ) < $cap && ( $recent || empty( $row['_tv'] ) ) ) {
				$plan['tv'][] = $date;
			}
			if ( $follows && count( $plan['follows'] ) < $cap && ( $recent || empty( $row['_f'] ) ) ) {
				$plan['follows'][] = $date;
			}
		}
		sort( $plan['reach'] );
		return $plan;
	}

	/**
	 * Agrupa datas crescentes em janelas contínuas de até 30 dias.
	 *
	 * @param string[] $dates Datas.
	 * @return array[]
	 */
	private static function windows( array $dates ) {
		$out = array();
		$cur = array();
		foreach ( $dates as $date ) {
			if ( $cur && ( count( $cur ) >= self::MAX_WINDOW || self::shift_date( end( $cur ), 1 ) !== $date ) ) {
				$out[] = $cur;
				$cur   = array();
			}
			$cur[] = $date;
		}
		if ( $cur ) {
			$out[] = $cur;
		}
		return $out;
	}

	/**
	 * @param array  $ctx    Contexto (por referência: conta chamadas).
	 * @param string $node   Nó (conta ou mídia).
	 * @param array  $params Parâmetros.
	 * @return array|WP_Error
	 */
	private static function api( array &$ctx, $node, array $params ) {
		$ctx['calls']++;
		return WPIG_API::get_insights( $ctx['token'], $node, $params, $ctx['conn'] );
	}

	/**
	 * @param array $ctx Contexto.
	 * @return bool
	 */
	private static function out_of_time( array $ctx ) {
		return time() >= (int) $ctx['deadline'];
	}

	/**
	 * rate (#4/#17/#32/#613), token (#190/#102), unavailable (#10/#200–299/#3) ou other.
	 *
	 * @param WP_Error $error Erro.
	 * @return string
	 */
	public static function error_kind( $error ) {
		$code = self::api_code( $error );
		if ( in_array( $code, self::RATE_CODES, true ) ) {
			return 'rate';
		}
		if ( WPIG_API::is_token_error( $error ) ) {
			return 'token';
		}
		if ( WPIG_API::is_permission_error( $error ) ) {
			return 'unavailable';
		}
		return 'other';
	}

	/**
	 * @param WP_Error $error Erro.
	 * @return int
	 */
	private static function api_code( $error ) {
		$data = is_wp_error( $error ) ? $error->get_error_data() : null;
		return is_array( $data ) && isset( $data['api_code'] ) ? (int) $data['api_code'] : 0;
	}

	/* ------------------------------------------------------------------ */
	/* Instagram: leitura das respostas                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Série diária (values[] com end_time) → 'Y-m-d' (dia da Meta) => valor.
	 *
	 * @param array  $data   Lista `data`.
	 * @param string $metric Métrica.
	 * @return array
	 */
	public static function parse_series( array $data, $metric ) {
		$out = array();
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['name'] ) || $metric !== $row['name'] || empty( $row['values'] ) || ! is_array( $row['values'] ) ) {
				continue;
			}
			foreach ( $row['values'] as $point ) {
				if ( ! is_array( $point ) || ! isset( $point['end_time'] ) || ! isset( $point['value'] ) || ! is_numeric( $point['value'] ) ) {
					continue;
				}
				$date = self::end_time_date( (string) $point['end_time'] );
				if ( '' !== $date ) {
					$out[ $date ] = max( 0, (int) $point['value'] );
				}
			}
		}
		return $out;
	}

	/**
	 * Valores únicos por métrica (total_value.value ou values[0].value).
	 *
	 * @param array $data Lista `data`.
	 * @return array métrica => int
	 */
	public static function parse_total_values( array $data ) {
		$out = array();
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) || empty( $row['name'] ) ) {
				continue;
			}
			$name  = sanitize_key( (string) $row['name'] );
			$value = null;
			if ( isset( $row['total_value']['value'] ) && is_numeric( $row['total_value']['value'] ) ) {
				$value = (int) $row['total_value']['value'];
			} elseif ( isset( $row['values'][0]['value'] ) && is_numeric( $row['values'][0]['value'] ) ) {
				$value = (int) $row['values'][0]['value'];
			}
			if ( null !== $value ) {
				$out[ $name ] = max( 0, $value );
			}
		}
		return $out;
	}

	/**
	 * follows_and_unfollows com breakdown follow_type → [novos, deixaram de seguir].
	 *
	 * @param array $data Lista `data`.
	 * @return int[]|null
	 */
	public static function parse_follows( array $data ) {
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['name'] ) || 'follows_and_unfollows' !== $row['name'] ) {
				continue;
			}
			$results = isset( $row['total_value']['breakdowns'][0]['results'] ) && is_array( $row['total_value']['breakdowns'][0]['results'] ) ? $row['total_value']['breakdowns'][0]['results'] : array();
			if ( empty( $results ) ) {
				return null;
			}
			$follows   = 0;
			$unfollows = 0;
			foreach ( $results as $res ) {
				$key   = isset( $res['dimension_values'][0] ) ? strtoupper( (string) $res['dimension_values'][0] ) : '';
				$value = isset( $res['value'] ) ? max( 0, (int) $res['value'] ) : 0;
				if ( in_array( $key, array( 'FOLLOWER', 'FOLLOWS', 'FOLLOW' ), true ) ) {
					$follows += $value;
				} elseif ( in_array( $key, array( 'NON_FOLLOWER', 'UNFOLLOWS', 'UNFOLLOW' ), true ) ) {
					$unfollows += $value;
				}
			}
			return array( $follows, $unfollows );
		}
		return null;
	}

	/**
	 * Demografia (total_value.breakdowns) → rótulo => valor (maiores primeiro, até 10).
	 *
	 * @param array $data Lista `data`.
	 * @return array
	 */
	public static function parse_breakdown( array $data ) {
		$out = array();
		foreach ( $data as $row ) {
			$results = is_array( $row ) && isset( $row['total_value']['breakdowns'][0]['results'] ) && is_array( $row['total_value']['breakdowns'][0]['results'] ) ? $row['total_value']['breakdowns'][0]['results'] : array();
			foreach ( $results as $res ) {
				if ( ! isset( $res['dimension_values'][0] ) || ! isset( $res['value'] ) ) {
					continue;
				}
				$label = sanitize_text_field( (string) $res['dimension_values'][0] );
				if ( '' !== $label ) {
					$out[ $label ] = ( isset( $out[ $label ] ) ? $out[ $label ] : 0 ) + max( 0, (int) $res['value'] );
				}
			}
		}
		arsort( $out );
		return array_slice( $out, 0, 10, true );
	}

	/**
	 * online_followers → hora (0–23) => média de seguidores online.
	 *
	 * @param array $data Lista `data`.
	 * @return array
	 */
	public static function parse_online( array $data ) {
		$sum = array_fill( 0, 24, 0 );
		$cnt = 0;
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) || empty( $row['values'] ) || ! is_array( $row['values'] ) ) {
				continue;
			}
			foreach ( $row['values'] as $point ) {
				if ( ! isset( $point['value'] ) || ! is_array( $point['value'] ) || empty( $point['value'] ) ) {
					continue;
				}
				$cnt++;
				foreach ( $point['value'] as $hour => $value ) {
					$hour = (int) $hour;
					if ( $hour >= 0 && $hour < 24 ) {
						$sum[ $hour ] += max( 0, (int) $value );
					}
				}
			}
		}
		if ( ! $cnt || ! array_sum( $sum ) ) {
			return array();
		}
		return array_map(
			function ( $v ) use ( $cnt ) {
				return (int) round( $v / $cnt );
			},
			$sum
		);
	}

	/* ------------------------------------------------------------------ */
	/* Instagram: estatísticas para a página                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Totais do Graph no período (histórico próprio), comparação, séries, publicações, stories e público.
	 *
	 * @param string $account Conta.
	 * @param int    $days    Período.
	 * @param string $end     Último dia (Y-m-d; '' = "dados até" ou ontem).
	 * @return array
	 */
	public static function instagram_stats( $account = '', $days = 30, $end = '' ) {
		$id      = WPIG_Repository::resolve_account( $account );
		$days    = max( 1, min( self::HISTORY_DAYS, (int) $days ) );
		$state   = self::get_state( $id );
		$history = '' === $id ? array() : self::get_history( $id );

		$data_until = '';
		foreach ( $history as $date => $row ) {
			if ( isset( $row['reach'] ) || ! empty( $row['_tv'] ) ) {
				$data_until = $date;
			}
		}
		if ( '' === $end ) {
			$end = '' !== $data_until ? $data_until : self::meta_yesterday();
		}
		$dates = self::date_range( $days, 0, $end );
		$prev  = self::date_range( $days, $days, $end );

		$out = array(
			'account'         => $id,
			'from'            => $dates[0],
			'to'              => end( $dates ),
			'status'          => $state['status'],
			'message'         => $state['message'],
			'notes'           => $state['notes'],
			'fetched_at'      => $state['fetched_at'],
			'attempt_at'      => $state['attempt_at'],
			'complete'        => $state['complete'],
			'backoff_until'   => '' === $id ? 0 : self::backoff_until( $id ),
			'data_until'      => $data_until,
			'has_data'        => '' !== $data_until,
			'followers'       => '' === $id ? null : self::current_followers( $id ),
			'followers_delta' => null,
			'followers_prev'  => null,
			'totals'          => self::sum_window( $history, $dates ),
			'prev'            => self::sum_window( $history, $prev ),
			'delta'           => array(),
			'rate'            => null,
			'prev_rate'       => null,
			'series'          => array(),
			'posts'           => array(),
			'stories'         => array(),
			'audience'        => $state['audience'],
		);
		foreach ( self::IG_KEYS as $key ) {
			$out['delta'][ $key ] = self::delta( $out['totals'][ $key ], $out['prev'][ $key ] );
		}
		$out['rate']      = self::paired_rate( $history, $dates );
		$out['prev_rate'] = self::paired_rate( $history, $prev );

		$first = null;
		$last  = null;
		foreach ( $dates as $date ) {
			$row   = isset( $history[ $date ] ) ? $history[ $date ] : array();
			$point = array( 'date' => $date );
			foreach ( array_merge( array( 'followers' ), self::IG_KEYS ) as $key ) {
				$point[ $key ] = isset( $row[ $key ] ) ? (int) $row[ $key ] : null;
			}
			if ( null !== $point['followers'] ) {
				$first = null === $first ? $point['followers'] : $first;
				$last  = $point['followers'];
			}
			$out['series'][] = $point;
		}
		// Variação de seguidores: até hoje (o número de seguidores não tem o atraso dos Insights).
		$today_followers = isset( $history[ current_time( 'Y-m-d' ) ]['followers'] ) ? (int) $history[ current_time( 'Y-m-d' ) ]['followers'] : $last;
		if ( null !== $first && null !== $today_followers ) {
			$out['followers_delta'] = $today_followers - $first;
		}
		if ( null === $out['followers'] && null !== $today_followers ) {
			$out['followers'] = $today_followers;
		}

		if ( '' !== $id ) {
			$out['posts'] = self::posts_with_insights( $id, $state );
			if ( class_exists( 'WPIG_Stories' ) && method_exists( 'WPIG_Stories', 'get_insights_history' ) ) {
				$out['stories'] = WPIG_Stories::get_insights_history( $id, min( 30, $days ) );
			}
		}
		return $out;
	}

	/**
	 * Soma das métricas do Graph em uma janela (null quando não há nenhum dia com a métrica).
	 *
	 * @param array    $history Histórico.
	 * @param string[] $dates   Datas.
	 * @return array
	 */
	private static function sum_window( array $history, array $dates ) {
		$out = array_fill_keys( self::IG_KEYS, null );
		foreach ( $dates as $date ) {
			if ( ! isset( $history[ $date ] ) ) {
				continue;
			}
			foreach ( self::IG_KEYS as $key ) {
				if ( isset( $history[ $date ][ $key ] ) ) {
					$out[ $key ] = (int) $out[ $key ] + (int) $history[ $date ][ $key ];
				}
			}
		}
		return $out;
	}

	/**
	 * Taxa de engajamento (interações ÷ alcance) só com os dias que têm as duas métricas.
	 *
	 * @param array    $history Histórico.
	 * @param string[] $dates   Datas.
	 * @return float|null
	 */
	private static function paired_rate( array $history, array $dates ) {
		$reach = 0;
		$inter = 0;
		foreach ( $dates as $date ) {
			if ( isset( $history[ $date ]['reach'], $history[ $date ]['total_interactions'] ) ) {
				$reach += (int) $history[ $date ]['reach'];
				$inter += (int) $history[ $date ]['total_interactions'];
			}
		}
		return self::ratio( $inter, $reach );
	}

	/**
	 * Publicações em cache com as métricas da Meta.
	 *
	 * @param string $id    Conta.
	 * @param array  $state Estado.
	 * @return array[]
	 */
	private static function posts_with_insights( $id, array $state ) {
		$out = array();
		foreach ( WPIG_Repository::raw_media( $id ) as $post ) {
			if ( ! is_array( $post ) || empty( $post['id'] ) ) {
				continue;
			}
			$mid = (string) $post['id'];
			$m   = isset( $state['media'][ $mid ] ) ? $state['media'][ $mid ] : array();
			$get = function ( $key ) use ( $m ) {
				return isset( $m[ $key ] ) ? (int) $m[ $key ] : null;
			};
			$likes    = $get( 'likes' );
			$comments = $get( 'comments' );
			if ( null === $likes && isset( $post['like_count'] ) && null !== $post['like_count'] ) {
				$likes = (int) $post['like_count'];
			}
			if ( null === $comments && isset( $post['comments_count'] ) ) {
				$comments = (int) $post['comments_count'];
			}
			$row          = array(
				'id'           => $mid,
				'timestamp'    => isset( $post['timestamp'] ) ? (int) $post['timestamp'] : 0,
				'type'         => isset( $post['media_type'] ) ? (string) $post['media_type'] : 'IMAGE',
				'permalink'    => isset( $post['permalink'] ) ? (string) $post['permalink'] : '',
				'thumb'        => self::thumb_url( $post, $id ),
				'caption'      => self::short_caption( $post ),
				'reach'        => $get( 'reach' ),
				'views'        => $get( 'views' ),
				'likes'        => $likes,
				'comments'     => $comments,
				'saved'        => $get( 'saved' ),
				'shares'       => $get( 'shares' ),
				'interactions' => $get( 'total_interactions' ),
				'fetched_at'   => isset( $m['fetched_at'] ) ? (int) $m['fetched_at'] : 0,
				'unavailable'  => ! empty( $m['unavailable'] ),
			);
			$row['rate']  = self::ratio( $row['interactions'], $row['reach'] );
			$out[]        = $row;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Unificado                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Portal × Instagram no mesmo período (dias do site, terminando hoje).
	 *
	 * @param string $account Conta.
	 * @param int    $days    Período.
	 * @return array
	 */
	public static function unified_stats( $account = '', $days = 30 ) {
		$id   = WPIG_Repository::resolve_account( $account );
		$site = self::site_stats( $id, $days );
		$ig   = self::instagram_stats( $id, $days, $site['to'] );

		$t   = $ig['totals'];
		$out = array(
			'account'              => $id,
			'from'                 => $site['from'],
			'to'                   => $site['to'],
			'site'                 => $site,
			'ig'                   => $ig,
			'impressions'          => (int) $site['totals']['impression'],
			'clicks'               => (int) $site['clicks'],
			'opens'                => (int) $site['totals']['open'],
			'follow'               => (int) $site['totals']['follow'],
			'views'                => $t['views'],
			'interactions'         => $t['total_interactions'],
			'new_followers'        => null !== $t['follows'] ? $t['follows'] : ( null !== $ig['followers_delta'] && $ig['followers_delta'] > 0 ? $ig['followers_delta'] : null ),
			'new_followers_source' => null !== $t['follows'] ? 'follows' : 'delta',
			'share_exposure'       => null,
			'share_engagement'     => null,
			'opens_vs_views'       => null,
			'follow_vs_new'        => null,
			'series'               => array(),
			'posts'                => array(),
		);
		if ( null !== $t['views'] ) {
			$out['share_exposure'] = self::ratio( $out['impressions'], $out['impressions'] + (int) $t['views'] );
			$out['opens_vs_views'] = self::ratio( $out['opens'], $t['views'] );
		}
		if ( null !== $t['total_interactions'] ) {
			$out['share_engagement'] = self::ratio( $out['clicks'], $out['clicks'] + (int) $t['total_interactions'] );
		}
		if ( null !== $out['new_followers'] ) {
			$out['follow_vs_new'] = self::ratio( $out['follow'], $out['new_followers'] );
		}

		$ig_by_day = array();
		foreach ( $ig['series'] as $point ) {
			$ig_by_day[ $point['date'] ] = $point;
		}
		foreach ( $site['series'] as $point ) {
			$igp             = isset( $ig_by_day[ $point['date'] ] ) ? $ig_by_day[ $point['date'] ] : array();
			$out['series'][] = array(
				'date'         => $point['date'],
				'impressions'  => (int) $point['impression'],
				'clicks'       => (int) $point['clicks'],
				'views'        => isset( $igp['views'] ) ? $igp['views'] : null,
				'interactions' => isset( $igp['total_interactions'] ) ? $igp['total_interactions'] : null,
			);
		}

		if ( '' !== $id ) {
			$portal = self::site_media_stats( $id, $site['from'], $site['to'] );
			foreach ( $ig['posts'] as $post ) {
				$p                 = isset( $portal[ $post['id'] ] ) ? $portal[ $post['id'] ] : array( 'open' => 0, 'instagram' => 0 );
				$post['opens']     = (int) $p['open'];
				$post['ig_clicks'] = (int) $p['instagram'];
				$post['share']     = self::ratio( $post['opens'], $post['views'] );
				$out['posts'][]    = $post;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Ações do painel (admin-post)                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * O usuário atual pode ver as métricas?
	 *
	 * @param string $cap Capability do plugin.
	 * @return bool
	 */
	private static function user_can( $cap ) {
		if ( class_exists( 'WPIG_Admin' ) ) {
			return WPIG_Admin::can( $cap );
		}
		return current_user_can( $cap ) || current_user_can( 'manage_options' );
	}

	/**
	 * admin-post.php?action=wpig_insights_refresh (nonce + wpig_analytics):
	 * "Atualizar dados do Instagram" (respeita a pausa por limite de uso).
	 */
	public static function admin_post_refresh() {
		if ( ! self::user_can( 'wpig_analytics' ) ) {
			wp_die( esc_html__( 'Você não tem permissão para executar esta ação.', 'wp-instagram-feed' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wpig_insights_refresh' );
		$account = isset( $_POST['conta'] ) ? sanitize_text_field( wp_unslash( $_POST['conta'] ) ) : '';
		$days    = isset( $_POST['periodo'] ) ? absint( $_POST['periodo'] ) : 30;
		$days    = in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;
		$id      = WPIG_Repository::resolve_account( $account );
		$args    = array(
			'conta'   => $id,
			'periodo' => $days,
			'aba'     => 'instagram',
		);
		$page    = class_exists( 'WPIG_Admin' ) ? WPIG_Admin::PAGE_METRICS : 'wp-instagram-feed-metricas';

		if ( '' === $id ) {
			WPIG_Admin::redirect( $page, 'error', __( 'Conta do Instagram não encontrada.', 'wp-instagram-feed' ), $args );
		}
		$result = self::collect( $id );
		if ( is_wp_error( $result ) ) {
			WPIG_Admin::redirect( $page, 'backoff' === self::get_state( $id )['status'] || 'wpig_insights_backoff' === $result->get_error_code() ? 'warning' : 'error', $result->get_error_message(), $args );
		}
		$state = self::get_state( $id );
		if ( ! $state['complete'] ) {
			WPIG_Admin::redirect( $page, 'info', __( 'Parte dos dados do Instagram foi atualizada; o restante será buscado na próxima sincronização.', 'wp-instagram-feed' ), $args );
		}
		WPIG_Admin::redirect( $page, 'success', __( 'Dados do Instagram atualizados. Lembre-se: a Meta pode levar até 48h para consolidar os números.', 'wp-instagram-feed' ), $args );
	}

	/**
	 * Tipos de exportação: chave do formulário => [aba, rótulo do arquivo].
	 *
	 * @return array
	 */
	public static function export_types() {
		return array(
			'diario'          => array( 'portal', 'portal-diario' ),
			'publicacoes'     => array( 'portal', 'portal-publicacoes' ),
			'ig_diario'       => array( 'instagram', 'instagram-diario' ),
			'ig_publicacoes'  => array( 'instagram', 'instagram-publicacoes' ),
			'ig_stories'      => array( 'instagram', 'instagram-stories' ),
			'uni_diario'      => array( 'unificado', 'unificado-diario' ),
			'uni_publicacoes' => array( 'unificado', 'unificado-publicacoes' ),
		);
	}

	/**
	 * admin-post.php?action=wpig_metrics_export (nonce + wpig_analytics).
	 */
	public static function admin_post_export() {
		if ( ! self::user_can( 'wpig_analytics' ) ) {
			wp_die( esc_html__( 'Você não tem permissão para executar esta ação.', 'wp-instagram-feed' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wpig_metrics_export' );
		$account = isset( $_POST['conta'] ) ? sanitize_text_field( wp_unslash( $_POST['conta'] ) ) : '';
		$days    = isset( $_POST['periodo'] ) ? absint( $_POST['periodo'] ) : 30;
		$days    = in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;
		$type    = isset( $_POST['tipo'] ) ? sanitize_key( wp_unslash( $_POST['tipo'] ) ) : 'diario';
		$types   = self::export_types();
		$type    = isset( $types[ $type ] ) ? $type : 'diario';
		$id      = WPIG_Repository::resolve_account( $account );
		if ( '' === $id ) {
			wp_die( esc_html__( 'Conta do Instagram não encontrada.', 'wp-instagram-feed' ), '', array( 'response' => 404 ) );
		}
		$acc  = WPIG_Accounts::get( $id );
		$name = sanitize_file_name( 'metricas-' . $types[ $type ][1] . '-' . ( $acc && '' !== $acc['username'] ? $acc['username'] : $id ) . '-' . $days . 'd-' . current_time( 'Y-m-d' ) . '.csv' );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo self::csv( self::export_rows( $id, $days, $type ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV.
		exit;
	}

	/**
	 * Linhas do CSV (cabeçalho + dados). Somente números agregados, sem dados pessoais.
	 *
	 * @param string $id   Conta.
	 * @param int    $days Período.
	 * @param string $type Chave de export_types() (aceita também 'daily'/'posts' antigos).
	 * @return array[]
	 */
	public static function export_rows( $id, $days, $type ) {
		$legacy = array(
			'daily' => 'diario',
			'posts' => 'publicacoes',
		);
		$type   = isset( $legacy[ $type ] ) ? $legacy[ $type ] : (string) $type;
		$rate   = function ( $v ) {
			return null === $v ? '' : number_format( (float) $v, 1, ',', '' );
		};
		$date   = function ( $ts ) {
			return $ts ? wp_date( 'Y-m-d H:i', (int) $ts ) : '';
		};

		switch ( $type ) {
			case 'publicacoes':
				$site = self::site_stats( $id, $days );
				$rows = array( array( 'id', 'legenda', 'link', 'cliques_ampliar' ) );
				foreach ( $site['top_posts'] as $p ) {
					$rows[] = array( $p['id'], $p['caption'], $p['permalink'], $p['opens'] );
				}
				return $rows;

			case 'ig_diario':
				$ig   = self::instagram_stats( $id, $days );
				$rows = array( array( 'data', 'seguidores', 'alcance', 'visualizacoes', 'contas_com_engajamento', 'interacoes', 'curtidas', 'comentarios', 'compartilhamentos', 'salvamentos', 'cliques_link_perfil', 'novos_seguidores', 'deixaram_de_seguir' ) );
				foreach ( $ig['series'] as $p ) {
					$rows[] = array( $p['date'], $p['followers'], $p['reach'], $p['views'], $p['accounts_engaged'], $p['total_interactions'], $p['likes'], $p['comments'], $p['shares'], $p['saves'], $p['profile_links_taps'], $p['follows'], $p['unfollows'] );
				}
				return $rows;

			case 'ig_publicacoes':
				$ig   = self::instagram_stats( $id, $days );
				$rows = array( array( 'id', 'data', 'tipo', 'legenda', 'link', 'alcance', 'visualizacoes', 'curtidas', 'comentarios', 'salvos', 'compartilhamentos', 'interacoes', 'taxa_engajamento_pct' ) );
				foreach ( $ig['posts'] as $p ) {
					$rows[] = array( $p['id'], $date( $p['timestamp'] ), $p['type'], $p['caption'], $p['permalink'], $p['reach'], $p['views'], $p['likes'], $p['comments'], $p['saved'], $p['shares'], $p['interactions'], $rate( $p['rate'] ) );
				}
				return $rows;

			case 'ig_stories':
				$ig   = self::instagram_stats( $id, $days );
				$rows = array( array( 'id', 'data', 'tipo', 'alcance', 'visualizacoes', 'respostas', 'compartilhamentos', 'navegacao', 'link' ) );
				foreach ( $ig['stories'] as $s ) {
					$rows[] = array( $s['id'], $date( $s['timestamp'] ), isset( $s['media_type'] ) ? $s['media_type'] : '', $s['reach'], $s['views'], $s['replies'], $s['shares'], $s['navigation'], isset( $s['permalink'] ) ? $s['permalink'] : '' );
				}
				return $rows;

			case 'uni_diario':
				$uni  = self::unified_stats( $id, $days );
				$rows = array( array( 'data', 'impressoes_portal', 'cliques_portal', 'visualizacoes_instagram', 'interacoes_instagram' ) );
				foreach ( $uni['series'] as $p ) {
					$rows[] = array( $p['date'], $p['impressions'], $p['clicks'], $p['views'], $p['interactions'] );
				}
				return $rows;

			case 'uni_publicacoes':
				$uni  = self::unified_stats( $id, $days );
				$rows = array( array( 'id', 'data', 'legenda', 'link', 'visualizacoes_instagram', 'alcance_instagram', 'interacoes_instagram', 'ampliacoes_portal', 'cliques_ver_no_instagram_portal', 'ampliacoes_portal_por_visualizacoes_pct' ) );
				foreach ( $uni['posts'] as $p ) {
					$rows[] = array( $p['id'], $date( $p['timestamp'] ), $p['caption'], $p['permalink'], $p['views'], $p['reach'], $p['interactions'], $p['opens'], $p['ig_clicks'], $rate( $p['share'] ) );
				}
				return $rows;

			default:
				$site = self::site_stats( $id, $days );
				$rows = array( array( 'data', 'impressoes', 'stories_abertos', 'publicacoes_ampliadas', 'cliques_seguir', 'cliques_ver_no_instagram', 'carregar_mais', 'total_cliques' ) );
				foreach ( $site['series'] as $p ) {
					$rows[] = array( $p['date'], $p['impression'], $p['story'], $p['open'], $p['follow'], $p['instagram'], $p['more'], $p['clicks'] );
				}
				return $rows;
		}
	}

	/**
	 * Gera o CSV (UTF-8 com BOM, separador ";", para abrir direto no Excel), protegido contra
	 * injeção de fórmulas.
	 *
	 * @param array[] $rows Linhas.
	 * @return string
	 */
	public static function csv( array $rows ) {
		$out = "\xEF\xBB\xBF";
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( $row as $cell ) {
				if ( null === $cell ) {
					$cell = '';
				}
				$cell = (string) $cell;
				if ( '' !== $cell && ! is_numeric( $cell ) && preg_match( '/^[\s]*[=+\-@|\t\r\n]/', $cell ) ) {
					$cell = "'" . $cell;
				}
				if ( preg_match( '/[;,"\r\n]/', $cell ) ) {
					$cell = '"' . str_replace( '"', '""', $cell ) . '"';
				}
				$cells[] = $cell;
			}
			$out .= implode( ';', $cells ) . "\r\n";
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Utilitários                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * $days dias terminando em $end (padrão: hoje no fuso do site), recuados $offset dias.
	 *
	 * @param int    $days   Dias.
	 * @param int    $offset Dias a recuar (0 = termina em $end).
	 * @param string $end    Último dia (Y-m-d; '' = hoje).
	 * @return string[] Y-m-d em ordem crescente.
	 */
	private static function date_range( $days, $offset = 0, $end = '' ) {
		$end  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $end ) ? (string) $end : current_time( 'Y-m-d' );
		$base = (int) strtotime( $end . ' 12:00:00 UTC' ) - (int) $offset * DAY_IN_SECONDS;
		$out  = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$out[] = gmdate( 'Y-m-d', $base - $i * DAY_IN_SECONDS );
		}
		return $out;
	}

	/**
	 * Data deslocada em dias.
	 *
	 * @param string $ymd  Y-m-d.
	 * @param int    $days Dias (+/-).
	 * @return string
	 */
	private static function shift_date( $ymd, $days ) {
		return gmdate( 'Y-m-d', (int) strtotime( $ymd . ' 12:00:00 UTC' ) + (int) $days * DAY_IN_SECONDS );
	}

	/**
	 * @return DateTimeZone Fuso usado pela Meta nos dias dos Insights (horário do Pacífico).
	 */
	private static function meta_tz() {
		return new DateTimeZone( self::META_TZ );
	}

	/**
	 * Início e fim (Unix) de um dia da Meta.
	 *
	 * @param string $ymd Y-m-d.
	 * @return int[]
	 */
	public static function meta_day_bounds( $ymd ) {
		$day   = new DateTime( $ymd . ' 00:00:00', self::meta_tz() );
		$since = $day->getTimestamp();
		$day->modify( '+1 day' );
		return array( $since, $day->getTimestamp() );
	}

	/**
	 * Último dia completo da Meta (ontem no horário do Pacífico).
	 *
	 * @return string
	 */
	public static function meta_yesterday() {
		$day = new DateTime( '@' . time() );
		$day->setTimezone( self::meta_tz() );
		$day->modify( '-1 day' );
		return $day->format( 'Y-m-d' );
	}

	/**
	 * end_time da série diária → dia a que o valor se refere.
	 *
	 * @param string $iso Data ISO.
	 * @return string
	 */
	private static function end_time_date( $iso ) {
		$ts = strtotime( $iso );
		if ( ! $ts ) {
			return '';
		}
		$day = new DateTime( '@' . ( $ts - 1 ) );
		$day->setTimezone( self::meta_tz() );
		return $day->format( 'Y-m-d' );
	}

	/**
	 * @param string $id ID.
	 * @return array media_id => post armazenado
	 */
	private static function media_index( $id ) {
		$index = array();
		foreach ( WPIG_Repository::raw_media( $id ) as $post ) {
			if ( is_array( $post ) && ! empty( $post['id'] ) ) {
				$index[ (string) $post['id'] ] = $post;
			}
		}
		return $index;
	}

	/**
	 * URL da miniatura local (640px quando existir).
	 */
	private static function thumb_url( array $post, $id ) {
		$meta = isset( $post['image'] ) && is_array( $post['image'] ) ? $post['image'] : array();
		if ( ! empty( $meta['file_640'] ) ) {
			return WPIG_Repository::file_url( $meta['file_640'], $id );
		}
		return empty( $meta['file'] ) ? '' : WPIG_Repository::file_url( $meta['file'], $id );
	}

	/**
	 * Legenda curta (texto puro, 80 caracteres).
	 */
	private static function short_caption( array $post ) {
		$caption = isset( $post['caption'] ) ? trim( preg_replace( '/\s+/u', ' ', (string) $post['caption'] ) ) : '';
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $caption ) > 80 ) {
			return rtrim( mb_substr( $caption, 0, 79 ) ) . '…';
		}
		return strlen( $caption ) > 80 ? rtrim( substr( $caption, 0, 79 ) ) . '…' : $caption;
	}
}
