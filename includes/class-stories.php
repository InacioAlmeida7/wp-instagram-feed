<?php
/**
 * Stories do Instagram: sincronização própria (a cada 15 min), cópia local das mídias,
 * expiração em 24h, métricas da Meta dos stories (quando disponíveis) e assets do visualizador.
 *
 * Options por conta:
 * - wpig_stories_{id}        = ['fetched_at','error','items'=>[ ['id','media_type','file','thumb','mini','permalink','timestamp','expires_at','no_media','caption'] ]]
 * - wpig_story_insights_{id} = [ story_id => ['reach','views','replies','shares','navigation','timestamp','fetched_at','media_type','mini','permalink'] ]
 *
 * Arquivos: uploads/wp-instagram-feed/{id}/stories/ ({story}.jpg, {story}.mp4, {story}-poster.jpg, {story}-mini.jpg).
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stories ativos (24h) das contas conectadas.
 */
class WPIG_Stories {

	const HOOK            = 'wpig_cron_stories';
	const SCHEDULE        = 'wpig_15min';
	const LOCK            = 'wpig_stories_lock';
	const LOCK_TTL        = 600;
	const OPT_PREFIX      = 'wpig_stories_';
	const INSIGHTS_PREFIX = 'wpig_story_insights_';
	const SUBDIR          = 'stories';
	const LIFETIME        = 86400;
	const MAX_SIZE        = 1080;
	const MINI_SIZE       = 320;
	const QUALITY         = 82;
	const MAX_VIDEO_BYTES = 52428800; // 50 MB.
	const HISTORY_DAYS    = 30;
	const INSIGHTS_TTL    = 1800;
	const MAX_PAGES       = 4;
	const FIELDS          = 'id,media_type,media_url,thumbnail_url,permalink,timestamp,caption';
	const METRICS         = array( 'reach', 'views', 'replies', 'shares', 'navigation' );
	const HANDLE          = 'wpig-stories';

	/** Códigos de limite de uso da API (pausa as métricas por 1 hora). */
	const RATE_CODES = array( 4, 17, 32, 613 );

	/**
	 * Memo de get_active() por requisição.
	 *
	 * @var array
	 */
	private static $memo = array();

	/**
	 * Registra hooks. Chamado no carregamento do plugin (antes de plugins_loaded).
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'cron' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'update_option_' . WPIG_Accounts::OPTION, array( __CLASS__, 'on_accounts_update' ), 10, 2 );
		if ( defined( 'WPIG_FILE' ) ) {
			register_deactivation_hook( WPIG_FILE, array( __CLASS__, 'deactivate' ) );
		}
	}

	/**
	 * Intervalo de 15 minutos (mantido por compatibilidade; o registro é feito por
	 * WPIG_Cron::add_schedules).
	 *
	 * @param array $schedules Intervalos.
	 * @return array
	 */
	public static function add_schedule( $schedules ) {
		if ( ! is_array( $schedules ) ) {
			$schedules = array();
		}
		if ( ! isset( $schedules[ self::SCHEDULE ] ) ) {
			$schedules[ self::SCHEDULE ] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => __( 'A cada 15 minutos (stories do Instagram)', 'wp-instagram-feed' ),
			);
		}
		return $schedules;
	}

	/**
	 * Agenda o cron dos stories conforme a configuração (frequência ou desligado).
	 */
	public static function ensure_scheduled() {
		if ( function_exists( 'wp_installing' ) && wp_installing() ) {
			return;
		}
		if ( class_exists( 'WPIG_Cron' ) && method_exists( 'WPIG_Cron', 'schedule_stories' ) ) {
			WPIG_Cron::schedule_stories();
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}
	}

	/**
	 * Desativação do plugin: remove o agendamento (os dados ficam até a desinstalação).
	 *
	 * @param bool $network_wide Desativação na rede.
	 */
	public static function deactivate( $network_wide = false ) {
		$callback = array( __CLASS__, 'unschedule' );
		if ( function_exists( 'wpig_for_each_site' ) ) {
			wpig_for_each_site( $callback, (bool) $network_wide );
		} else {
			self::unschedule();
		}
	}

	/**
	 * Remove o agendamento e o lock do site atual.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		delete_transient( self::LOCK );
	}

	/**
	 * Execução do cron.
	 */
	public static function cron() {
		if ( empty( WPIG_Accounts::ids() ) || ( class_exists( 'WPIG_Cron' ) && ! WPIG_Cron::stories_enabled() ) ) {
			return;
		}
		self::sync( '' );
	}

	/**
	 * Conta removida (update da option de contas): apaga stories e métricas de stories dela.
	 *
	 * @param mixed $old Valor anterior.
	 * @param mixed $new Valor novo.
	 */
	public static function on_accounts_update( $old, $new ) {
		$old = is_array( $old ) ? array_map( array( 'WPIG_Accounts', 'sanitize_id' ), array_keys( $old ) ) : array();
		$new = is_array( $new ) ? array_map( array( 'WPIG_Accounts', 'sanitize_id' ), array_keys( $new ) ) : array();
		foreach ( array_diff( $old, $new ) as $id ) {
			if ( '' !== $id ) {
				self::clear( $id );
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* API pública                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Stories ativos (não expirados) com URLs locais, do mais antigo para o mais novo.
	 *
	 * @param string $account ID ou @usuário ('' = conta padrão).
	 * @return array[] Lista de ['id','media_type','url','thumb_url','mini_url','permalink','timestamp','expires_at','no_media','caption'].
	 */
	public static function get_active( $account = '' ) {
		$id = self::resolve( $account );
		if ( '' === $id ) {
			return array();
		}
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$key  = $blog . ':' . $id;
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}

		$state = self::get_state( $id );
		$dir   = self::dir( $id );
		$now   = time();
		$out   = array();
		foreach ( $state['items'] as $item ) {
			if ( (int) $item['expires_at'] <= $now ) {
				continue;
			}
			$file  = '' !== $item['file'] && is_file( $dir . $item['file'] ) ? $item['file'] : '';
			$thumb = '' !== $item['thumb'] && is_file( $dir . $item['thumb'] ) ? $item['thumb'] : '';
			if ( '' === $file && '' === $thumb ) {
				continue;
			}
			$no_media = ! empty( $item['no_media'] ) || '' === $file;
			$out[]    = array(
				'id'         => $item['id'],
				'media_type' => $item['media_type'],
				'url'        => '' !== $file ? self::url( $id, $file ) : '',
				'thumb_url'  => '' !== $thumb ? self::url( $id, $thumb ) : self::url( $id, $file ),
				'mini_url'   => '' !== $item['mini'] && is_file( $dir . $item['mini'] ) ? self::url( $id, $item['mini'] ) : '',
				'permalink'  => $item['permalink'],
				'timestamp'  => (int) $item['timestamp'],
				'expires_at' => (int) $item['expires_at'],
				'no_media'   => $no_media,
				'caption'    => $item['caption'],
			);
		}

		self::$memo[ $key ] = $out;
		return $out;
	}

	/**
	 * Há stories ativos?
	 *
	 * @param string $account ID ou @usuário ('' = conta padrão).
	 * @return bool
	 */
	public static function has_active( $account = '' ) {
		return ! empty( self::get_active( $account ) );
	}

	/**
	 * Sincroniza os stories (lista, mídias locais e limpeza).
	 *
	 * @param string $account ID ou @usuário ('' = todas as contas).
	 * @return true|WP_Error
	 */
	public static function sync( $account = '' ) {
		if ( '' === (string) $account ) {
			$ids = WPIG_Accounts::ids();
		} else {
			$one = self::resolve( $account );
			if ( '' === $one ) {
				return new WP_Error( 'wpig_unknown_account', __( 'Conta do Instagram não encontrada.', 'wp-instagram-feed' ) );
			}
			$ids = array( $one );
		}
		if ( empty( $ids ) ) {
			return true;
		}

		if ( ! WPIG_Cron::acquire_lock( 'stories', self::LOCK_TTL ) ) {
			return new WP_Error( 'wpig_stories_locked', __( 'A atualização dos stories já está em andamento.', 'wp-instagram-feed' ) );
		}
		set_transient( self::LOCK, time(), self::LOCK_TTL );

		$started = microtime( true );
		$budget  = (int) apply_filters( 'wpig_stories_time_budget', wp_doing_cron() ? 120 : 45 );
		$errors  = array();
		try {
			foreach ( $ids as $i => $id ) {
				if ( $i > 0 && $budget > 0 && ( microtime( true ) - $started ) > $budget ) {
					break;
				}
				$result = self::sync_account( $id );
				if ( is_wp_error( $result ) ) {
					$errors[] = '@' . self::username( $id ) . ': ' . $result->get_error_message();
				}
			}
		} finally {
			delete_transient( self::LOCK );
			WPIG_Cron::release_lock( 'stories' );
			self::$memo = array();
		}

		return empty( $errors ) ? true : new WP_Error( 'wpig_stories_sync', implode( ' | ', $errors ) );
	}

	/**
	 * Apaga stories, métricas de stories e arquivos de uma conta (ou de todas).
	 *
	 * @param string $account ID ('' = todas, incluindo options órfãs).
	 */
	public static function clear( $account = '' ) {
		global $wpdb;

		if ( '' === (string) $account ) {
			$ids = WPIG_Accounts::ids();
			if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_col' ) ) {
				$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
						$wpdb->esc_like( self::OPT_PREFIX ) . '%',
						$wpdb->esc_like( self::INSIGHTS_PREFIX ) . '%'
					)
				);
				foreach ( (array) $names as $name ) {
					delete_option( $name );
				}
			}
		} else {
			$ids = array( WPIG_Accounts::sanitize_id( $account ) );
		}

		foreach ( $ids as $id ) {
			if ( '' === $id ) {
				continue;
			}
			delete_option( self::OPT_PREFIX . $id );
			delete_option( self::INSIGHTS_PREFIX . $id );
			delete_transient( 'wpig_stories_backoff_' . $id );
			delete_transient( 'wpig_story_bad_metrics_' . $id );
			WPIG_Accounts::rmdir( self::dir( $id ) );
		}
		self::$memo = array();
	}

	/**
	 * Histórico das métricas de stories (guardado porque a Meta só as fornece durante 24h).
	 *
	 * @param string $account ID ou @usuário ('' = conta padrão).
	 * @param int    $days    Período em dias (máx. 30).
	 * @return array[] Do mais novo para o mais antigo: ['id','timestamp','thumb_url','reach','views','replies','shares','navigation','available','permalink','media_type'].
	 */
	public static function get_insights_history( $account = '', $days = 30 ) {
		$id = self::resolve( $account );
		if ( '' === $id ) {
			return array();
		}
		$days   = max( 1, min( self::HISTORY_DAYS, (int) $days ) );
		$cutoff = time() - $days * DAY_IN_SECONDS;
		$dir    = self::dir( $id );
		$out    = array();
		foreach ( self::get_history( $id ) as $story_id => $row ) {
			if ( (int) $row['timestamp'] < $cutoff ) {
				continue;
			}
			$entry = array(
				'id'        => (string) $story_id,
				'timestamp' => (int) $row['timestamp'],
				'thumb_url' => '' !== $row['mini'] && is_file( $dir . $row['mini'] ) ? self::url( $id, $row['mini'] ) : '',
			);
			foreach ( self::METRICS as $metric ) {
				$entry[ $metric ] = (int) $row[ $metric ];
			}
			$entry['available']  = ! empty( $row['available'] );
			$entry['permalink']  = $row['permalink'];
			$entry['media_type'] = $row['media_type'];
			$out[]               = $entry;
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['timestamp'] - $a['timestamp'];
			}
		);
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Front-end                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Registra CSS/JS do visualizador (idempotente).
	 */
	public static function register_assets() {
		$ver = defined( 'WPIG_VERSION' ) ? WPIG_VERSION : '1.4.1';
		if ( ! wp_style_is( self::HANDLE, 'registered' ) ) {
			wp_register_style( self::HANDLE, WPIG_URL . 'assets/css/stories.css', array(), $ver );
		}
		if ( ! wp_script_is( self::HANDLE, 'registered' ) ) {
			wp_register_script( self::HANDLE, WPIG_URL . 'assets/js/stories.js', array(), $ver, true );
		}
	}

	/**
	 * Enfileira o visualizador (só quando há stories no feed renderizado).
	 */
	public static function enqueue_assets() {
		self::register_assets();
		wp_enqueue_style( self::HANDLE );
		wp_enqueue_script( self::HANDLE );
	}

	/**
	 * Textos do stories.js (embutidos no HTML do visualizador).
	 *
	 * @return array
	 */
	public static function i18n() {
		return array(
			'now'      => __( 'agora', 'wp-instagram-feed' ),
			/* translators: %s: minutos. */
			'minutes'  => __( 'há %s min', 'wp-instagram-feed' ),
			/* translators: %s: horas. */
			'hours'    => __( 'há %s h', 'wp-instagram-feed' ),
			'pause'    => __( 'Pausar', 'wp-instagram-feed' ),
			'play'     => __( 'Continuar', 'wp-instagram-feed' ),
			'soundOn'  => __( 'Ativar som', 'wp-instagram-feed' ),
			'soundOff' => __( 'Desativar som', 'wp-instagram-feed' ),
			/* translators: 1: posição, 2: total. */
			'storyOf'  => __( 'Story %1$s de %2$s', 'wp-instagram-feed' ),
			'end'      => __( 'Fim dos stories.', 'wp-instagram-feed' ),
			'paused'   => __( 'Pausado', 'wp-instagram-feed' ),
			'noMedia'  => __( 'Este story tem vídeo ou música que só pode ser reproduzido no Instagram.', 'wp-instagram-feed' ),
			'video'    => __( 'Story em vídeo', 'wp-instagram-feed' ),
			'image'    => __( 'Story em imagem', 'wp-instagram-feed' ),
		);
	}

	/**
	 * Dados do visualizador para o stories.js.
	 *
	 * @param array      $stories Lista de get_active().
	 * @param array|null $profile Perfil.
	 * @return array
	 */
	public static function viewer_data( array $stories, $profile ) {
		$items = array();
		foreach ( $stories as $s ) {
			$is_video = 'VIDEO' === $s['media_type'] && ! $s['no_media'] && '' !== $s['url'];
			$items[]  = array(
				'id'        => (string) $s['id'],
				'type'      => $is_video ? 'VIDEO' : 'IMAGE',
				'src'       => esc_url_raw( $is_video ? $s['url'] : $s['thumb_url'] ),
				'poster'    => esc_url_raw( $s['thumb_url'] ),
				'noMedia'   => (bool) $s['no_media'],
				'permalink' => esc_url_raw( $s['permalink'] ),
				'ts'        => (int) $s['timestamp'],
				'expires'   => (int) $s['expires_at'],
				'alt'       => '' !== $s['caption'] ? WPIG_Renderer::truncate( $s['caption'], 120 ) : '',
			);
		}
		return array(
			'items'    => $items,
			'username' => $profile && isset( $profile['username'] ) ? (string) $profile['username'] : '',
			'i18n'     => self::i18n(),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Sincronização                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Sincroniza uma conta.
	 *
	 * @param string $id ID.
	 * @return true|WP_Error
	 */
	private static function sync_account( $id ) {
		$now   = time();
		$state = self::get_state( $id );

		$token = WPIG_Accounts::get_access_token( $id );
		if ( '' === $token ) {
			$result = new WP_Error( 'wpig_not_connected', __( 'Conta sem token válido.', 'wp-instagram-feed' ) );
		} else {
			$conn = WPIG_API::connection( WPIG_Accounts::connection( $id ) );
			try {
				$result = '' === $conn['node']
					? new WP_Error( 'wpig_no_ig_id', __( 'ID da conta do Instagram não configurado.', 'wp-instagram-feed' ) )
					: self::fetch_and_store( $id, $token, $conn, $state );
			} catch ( Throwable $e ) {
				$result = new WP_Error( 'wpig_exception', $e->getMessage() );
			}
		}

		if ( is_wp_error( $result ) ) {
			// Falha temporária: mantém os stories que ainda não expiraram e limpa o resto.
			$state['items'] = array_values(
				array_filter(
					$state['items'],
					function ( $item ) use ( $now ) {
						return (int) $item['expires_at'] > $now;
					}
				)
			);
			$state['error'] = WPIG_API::mask( $result->get_error_message() );
			self::save_state( $id, $state );
			self::prune_files( $id, $state['items'] );
			return $result;
		}
		return true;
	}

	/**
	 * Busca a lista, baixa as mídias e apaga arquivos órfãos.
	 *
	 * @param string $id    ID.
	 * @param string $token Token.
	 * @param array  $conn  Conexão (WPIG_API::connection()).
	 * @param array  $state Estado anterior.
	 * @return true|WP_Error
	 */
	private static function fetch_and_store( $id, $token, array $conn, array $state ) {
		$raw = self::fetch_list( $token, $conn );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}

		$dir = self::ensure_dir( $id );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		self::require_admin_files();

		$prev = array();
		foreach ( $state['items'] as $item ) {
			$prev[ $item['id'] ] = $item;
		}

		$now   = time();
		$items = array();
		$seen  = array();
		foreach ( $raw as $story ) {
			$sid = is_array( $story ) && isset( $story['id'] ) ? self::sanitize_story_id( $story['id'] ) : '';
			if ( '' === $sid || isset( $seen[ $sid ] ) ) {
				continue;
			}
			$seen[ $sid ] = true;
			$ts           = isset( $story['timestamp'] ) ? strtotime( (string) $story['timestamp'] ) : false;
			$ts           = $ts ? (int) $ts : ( isset( $prev[ $sid ] ) ? (int) $prev[ $sid ]['timestamp'] : $now );
			$expires      = $ts + self::LIFETIME;
			if ( $expires <= $now ) {
				continue;
			}
			$item = self::store_media( $dir, $sid, $story, $ts, $expires, isset( $prev[ $sid ] ) ? $prev[ $sid ] : null );
			if ( $item ) {
				$items[] = $item;
			}
		}

		usort(
			$items,
			function ( $a, $b ) {
				return $a['timestamp'] - $b['timestamp'];
			}
		);

		// Métricas dos stories ativos (a Meta só as fornece durante 24h; o plugin guarda uma cópia por 30 dias).
		self::collect_insights( $id, $token, $items );

		$state = array(
			'fetched_at' => $now,
			'error'      => '',
			'items'      => $items,
		);
		self::save_state( $id, $state );
		self::prune_files( $id, $items );
		return true;
	}

	/**
	 * Métricas da Meta dos stories ativos (reach, views, replies, shares, navigation), no máximo
	 * a cada 30 min por story, guardadas por 30 dias. Erro #10 (valores < 5 ou indisponível) é
	 * ignorado em silêncio; #4/#17/#32/#613 pausam as métricas de stories por 1 hora.
	 *
	 * @param string $id    Conta.
	 * @param string $token Token.
	 * @param array  $items Stories ativos.
	 */
	private static function collect_insights( $id, $token, array $items ) {
		$now     = time();
		$history = self::get_history( $id );
		$changed = false;

		$enabled = (bool) apply_filters( 'wpig_collect_insights', true, $id );
		if ( $enabled && ! empty( $items ) && false === get_transient( 'wpig_stories_backoff_' . $id ) ) {
			$bad  = get_transient( 'wpig_story_bad_metrics_' . $id );
			$bad  = is_array( $bad ) ? $bad : array();
			$conn = WPIG_Accounts::connection( $id );
			$stop = false;

			foreach ( $items as $item ) {
				$sid = $item['id'];
				$row = isset( $history[ $sid ] ) ? $history[ $sid ] : self::history_row( array() );

				$row['timestamp']  = (int) $item['timestamp'];
				$row['media_type'] = $item['media_type'];
				$row['permalink']  = $item['permalink'];
				if ( '' !== $item['mini'] ) {
					$row['mini'] = $item['mini'];
				}
				$history[ $sid ] = $row;
				$changed         = true;

				if ( $stop || $now - (int) $row['fetched_at'] < self::INSIGHTS_TTL ) {
					continue;
				}
				$row['fetched_at'] = $now;

				$groups  = array();
				$metrics = array_values( array_diff( array( 'reach', 'views', 'replies', 'shares' ), $bad ) );
				if ( $metrics ) {
					$groups[] = array( 'metric' => implode( ',', $metrics ) );
				}
				if ( ! in_array( 'navigation', $bad, true ) ) {
					$groups[] = array(
						'metric'      => 'navigation',
						'metric_type' => 'total_value',
						'breakdown'   => 'story_navigation_action_type',
					);
				}

				while ( $groups ) {
					$params = array_shift( $groups );
					$data   = WPIG_API::get_insights( $token, $sid, $params, $conn );
					if ( is_wp_error( $data ) ) {
						$code = self::api_code( $data );
						if ( in_array( $code, self::RATE_CODES, true ) ) {
							set_transient( 'wpig_stories_backoff_' . $id, $now + HOUR_IN_SECONDS, HOUR_IN_SECONDS );
							$stop = true;
							break;
						}
						if ( 100 === $code ) {
							$list = explode( ',', $params['metric'] );
							if ( count( $list ) > 1 ) {
								// Alguma métrica não é aceita: tenta uma por vez.
								foreach ( $list as $one ) {
									$groups[] = array( 'metric' => $one );
								}
							} else {
								$bad[] = $list[0];
							}
						}
						continue;
					}
					foreach ( self::parse_insights( $data ) as $metric => $value ) {
						if ( in_array( $metric, self::METRICS, true ) ) {
							$row[ $metric ]   = $value;
							$row['available'] = true;
						}
					}
				}
				$history[ $sid ] = $row;
			}

			if ( $bad ) {
				set_transient( 'wpig_story_bad_metrics_' . $id, array_values( array_unique( $bad ) ), DAY_IN_SECONDS );
			}
		}

		$cutoff = $now - self::HISTORY_DAYS * DAY_IN_SECONDS;
		foreach ( $history as $sid => $row ) {
			if ( (int) $row['timestamp'] < $cutoff ) {
				unset( $history[ $sid ] );
				$changed = true;
			}
		}
		if ( $changed ) {
			update_option( self::INSIGHTS_PREFIX . $id, $history, false );
		}
	}

	/**
	 * Valores das métricas (values[0].value, total_value.value ou soma do breakdown).
	 *
	 * @param array $data Lista `data`.
	 * @return array métrica => int
	 */
	private static function parse_insights( array $data ) {
		$out = array();
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) || empty( $row['name'] ) ) {
				continue;
			}
			$value = null;
			if ( isset( $row['values'][0]['value'] ) && is_numeric( $row['values'][0]['value'] ) ) {
				$value = (int) $row['values'][0]['value'];
			} elseif ( isset( $row['total_value']['value'] ) && is_numeric( $row['total_value']['value'] ) ) {
				$value = (int) $row['total_value']['value'];
			} elseif ( isset( $row['total_value']['breakdowns'][0]['results'] ) && is_array( $row['total_value']['breakdowns'][0]['results'] ) ) {
				$value = 0;
				foreach ( $row['total_value']['breakdowns'][0]['results'] as $res ) {
					$value += isset( $res['value'] ) ? (int) $res['value'] : 0;
				}
			}
			if ( null !== $value ) {
				$out[ sanitize_key( (string) $row['name'] ) ] = max( 0, $value );
			}
		}
		return $out;
	}

	/**
	 * GET /{nó}/stories (com paginação limitada).
	 *
	 * @param string $token Token.
	 * @param array  $conn  Conexão.
	 * @return array|WP_Error Itens crus.
	 */
	private static function fetch_list( $token, array $conn ) {
		$url = WPIG_API::build_url(
			$conn,
			'/' . rawurlencode( $conn['node'] ) . '/stories',
			array(
				'fields' => rawurlencode( self::FIELDS ),
				'limit'  => 50,
			),
			$token
		);

		$items = array();
		$pages = 0;
		while ( '' !== $url && $pages < self::MAX_PAGES ) {
			$data = WPIG_API::request( $url );
			if ( is_wp_error( $data ) ) {
				if ( 0 === $pages ) {
					return $data;
				}
				break;
			}
			if ( ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
				if ( 0 === $pages ) {
					return new WP_Error( 'wpig_bad_stories', __( 'Resposta inesperada da API ao consultar os stories.', 'wp-instagram-feed' ) );
				}
				break;
			}
			foreach ( $data['data'] as $row ) {
				if ( is_array( $row ) ) {
					$items[] = $row;
				}
			}
			$pages++;
			$url = '';
			if ( ! empty( $data['paging']['next'] ) && is_string( $data['paging']['next'] ) ) {
				$next = WPIG_API::safe_next_url( $data['paging']['next'], $conn );
				if ( '' !== $next ) {
					$url = 'facebook' === $conn['provider'] ? WPIG_API::build_url( $conn, $next, array(), $token ) : $next;
				}
			}
		}
		return $items;
	}

	/**
	 * Garante os arquivos locais de um story e devolve o registro (null se não houver o que exibir).
	 *
	 * @param string     $dir     Pasta dos stories.
	 * @param string     $sid     ID do story.
	 * @param array      $story   Item cru da API.
	 * @param int        $ts      Publicação (Unix).
	 * @param int        $expires Expiração (Unix).
	 * @param array|null $prev    Registro anterior.
	 * @return array|null
	 */
	private static function store_media( $dir, $sid, array $story, $ts, $expires, $prev ) {
		$type      = isset( $story['media_type'] ) && 'VIDEO' === strtoupper( (string) $story['media_type'] ) ? 'VIDEO' : 'IMAGE';
		$media_url = isset( $story['media_url'] ) ? (string) $story['media_url'] : '';
		$thumb_url = isset( $story['thumbnail_url'] ) ? (string) $story['thumbnail_url'] : '';
		$item      = array(
			'id'         => $sid,
			'media_type' => $type,
			'file'       => '',
			'thumb'      => '',
			'mini'       => '',
			'permalink'  => isset( $story['permalink'] ) ? esc_url_raw( (string) $story['permalink'] ) : '',
			'timestamp'  => (int) $ts,
			'expires_at' => (int) $expires,
			'no_media'   => false,
			'caption'    => isset( $story['caption'] ) ? self::clean_text( $story['caption'] ) : '',
			'video_skip' => is_array( $prev ) && ! empty( $prev['video_skip'] ),
		);

		if ( 'IMAGE' === $type ) {
			$file = $sid . '.jpg';
			if ( ! self::has_file( $dir, $file ) && true !== self::download_image( $media_url, $dir . $file, self::MAX_SIZE ) ) {
				return null;
			}
			$item['file']  = $file;
			$item['thumb'] = $file;
		} else {
			$poster = $sid . '-poster.jpg';
			if ( self::has_file( $dir, $poster ) || true === self::download_image( $thumb_url, $dir . $poster, self::MAX_SIZE ) ) {
				$item['thumb'] = $poster;
			}

			$video = $sid . '.mp4';
			if ( self::has_file( $dir, $video ) ) {
				$item['file'] = $video;
			} elseif ( '' !== $media_url && ! $item['video_skip'] ) {
				$result = self::download_video( $media_url, $dir . $video );
				if ( true === $result ) {
					$item['file'] = $video;
				} elseif ( is_wp_error( $result ) && 'wpig_video_too_big' === $result->get_error_code() ) {
					$item['video_skip'] = true;
				}
			}

			if ( '' === $item['file'] ) {
				// Vídeo sem media_url (música licenciada), grande demais ou falha no download: só a capa.
				$item['no_media'] = true;
				if ( '' === $item['thumb'] ) {
					return null;
				}
			}
		}

		$source = '' !== $item['thumb'] ? $item['thumb'] : $item['file'];
		$mini   = $sid . '-mini.jpg';
		if ( self::has_file( $dir, $mini ) || true === self::resize_local( $dir . $source, $dir . $mini, self::MINI_SIZE ) ) {
			$item['mini'] = $mini;
		}

		return $item;
	}

	/* ------------------------------------------------------------------ */
	/* Arquivos                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Apaga da pasta os arquivos de stories que sumiram/expiraram. As miniaturas (-mini.jpg)
	 * ficam enquanto o story estiver no histórico de métricas (30 dias).
	 *
	 * @param string $id    ID da conta.
	 * @param array  $items Stories ativos.
	 */
	private static function prune_files( $id, array $items ) {
		$dir = self::dir( $id );
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$keep = array( 'index.php' => true );
		foreach ( $items as $item ) {
			foreach ( array( 'file', 'thumb', 'mini' ) as $key ) {
				if ( '' !== $item[ $key ] ) {
					$keep[ $item[ $key ] ] = true;
				}
			}
		}
		foreach ( self::get_history( $id ) as $row ) {
			if ( '' !== $row['mini'] ) {
				$keep[ $row['mini'] ] = true;
			}
		}
		$files = scandir( $dir );
		if ( false === $files ) {
			return;
		}
		foreach ( $files as $file ) {
			if ( '.' === $file || '..' === $file || isset( $keep[ $file ] ) || ! is_file( $dir . $file ) ) {
				continue;
			}
			wp_delete_file( $dir . $file );
		}
	}

	/**
	 * Baixa uma imagem e grava JPG com lado máximo $max.
	 *
	 * @param string $url  URL https.
	 * @param string $dest Destino.
	 * @param int    $max  Lado máximo.
	 * @return true|WP_Error
	 */
	private static function download_image( $url, $dest, $max ) {
		$url = esc_url_raw( (string) $url, array( 'https' ) );
		if ( '' === $url || ! WPIG_API::is_allowed_media_url( $url ) ) {
			return new WP_Error( 'wpig_bad_url', __( 'URL de imagem inválida', 'wp-instagram-feed' ) );
		}
		$tmp = function_exists( 'wp_tempnam' ) ? wp_tempnam( 'wpig-st-' ) : tempnam( sys_get_temp_dir(), 'wpig-st-' );
		if ( ! is_string( $tmp ) || '' === $tmp ) {
			return new WP_Error( 'wpig_tmp_failed', __( 'Falha ao criar arquivo temporário', 'wp-instagram-feed' ) );
		}
		$max_bytes = (int) apply_filters( 'wpig_max_image_bytes', 15 * MB_IN_BYTES );
		$resp      = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 30,
				'redirection'         => 3,
				'stream'              => true,
				'filename'            => $tmp,
				'limit_response_size' => $max_bytes,
			)
		);
		if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
			wp_delete_file( $tmp );
			return is_wp_error( $resp ) ? $resp : new WP_Error( 'wpig_image_http', __( 'Falha ao baixar a imagem', 'wp-instagram-feed' ) );
		}
		$mime = function_exists( 'wp_get_image_mime' ) ? wp_get_image_mime( $tmp ) : false;
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'wpig_bad_mime', __( 'Formato de imagem não permitido', 'wp-instagram-feed' ) );
		}
		$result = self::resize_local( $tmp, $dest, $max );
		wp_delete_file( $tmp );
		if ( is_wp_error( $result ) && file_exists( $dest ) ) {
			wp_delete_file( $dest );
		}
		return $result;
	}

	/**
	 * Redimensiona/converte um arquivo local para JPG.
	 *
	 * @param string $src  Origem.
	 * @param string $dest Destino.
	 * @param int    $max  Lado máximo.
	 * @return true|WP_Error
	 */
	private static function resize_local( $src, $dest, $max ) {
		if ( ! is_file( $src ) ) {
			return new WP_Error( 'wpig_no_file', __( 'Arquivo não encontrado', 'wp-instagram-feed' ) );
		}
		add_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
		$result = self::resize_raw( $src, $dest, $max );
		remove_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
		return $result;
	}

	/**
	 * @param string $src  Origem.
	 * @param string $dest Destino.
	 * @param int    $max  Lado máximo.
	 * @return true|WP_Error
	 */
	private static function resize_raw( $src, $dest, $max ) {
		$editor = wp_get_image_editor( $src );
		if ( is_wp_error( $editor ) ) {
			return $editor;
		}
		$size = $editor->get_size();
		if ( ! empty( $size['width'] ) && ( $size['width'] > $max || $size['height'] > $max ) ) {
			$resized = $editor->resize( $max, $max, false );
			if ( is_wp_error( $resized ) ) {
				return $resized;
			}
		}
		$editor->set_quality( self::QUALITY );
		$saved = $editor->save( $dest, 'image/jpeg' );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( is_array( $saved ) && ! empty( $saved['path'] ) && $saved['path'] !== $dest && file_exists( $saved['path'] ) ) {
			@rename( $saved['path'], $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		return file_exists( $dest ) ? true : new WP_Error( 'wpig_save_failed', __( 'Falha ao gravar a imagem', 'wp-instagram-feed' ) );
	}

	/**
	 * Baixa um vídeo MP4 (até 50 MB; filtro wpig_story_max_video_bytes).
	 *
	 * @param string $url  URL https.
	 * @param string $dest Destino.
	 * @return true|WP_Error wpig_video_too_big quando passa do limite.
	 */
	private static function download_video( $url, $dest ) {
		$url = esc_url_raw( (string) $url, array( 'https' ) );
		if ( '' === $url || ! WPIG_API::is_allowed_media_url( $url ) ) {
			return new WP_Error( 'wpig_bad_url', __( 'URL de vídeo inválida', 'wp-instagram-feed' ) );
		}
		$max  = max( 1, (int) apply_filters( 'wpig_story_max_video_bytes', self::MAX_VIDEO_BYTES ) );
		$part = function_exists( 'wp_tempnam' ) ? wp_tempnam( 'wpig-story-' ) : tempnam( sys_get_temp_dir(), 'wpig-story-' );
		if ( ! is_string( $part ) || '' === $part ) {
			return new WP_Error( 'wpig_tmp_failed', __( 'Falha ao criar arquivo temporário', 'wp-instagram-feed' ) );
		}
		$resp = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 120,
				'redirection'         => 3,
				'stream'              => true,
				'filename'            => $part,
				'limit_response_size' => $max + 1,
			)
		);
		if ( is_wp_error( $resp ) ) {
			if ( file_exists( $part ) ) {
				wp_delete_file( $part );
			}
			return $resp;
		}

		$code   = (int) wp_remote_retrieve_response_code( $resp );
		$length = (int) wp_remote_retrieve_header( $resp, 'content-length' );
		$type   = strtolower( (string) wp_remote_retrieve_header( $resp, 'content-type' ) );
		$size   = file_exists( $part ) ? (int) filesize( $part ) : 0;

		if ( 200 !== $code || $size < 12 || '' === $type || ( 0 !== strpos( $type, 'video/' ) && 0 !== strpos( $type, 'application/octet-stream' ) ) ) {
			if ( file_exists( $part ) ) {
				wp_delete_file( $part );
			}
			return new WP_Error( 'wpig_video_failed', __( 'Falha ao baixar o vídeo', 'wp-instagram-feed' ) );
		}
		if ( $size > $max || $length > $max ) {
			wp_delete_file( $part );
			return new WP_Error( 'wpig_video_too_big', __( 'Vídeo maior que o limite', 'wp-instagram-feed' ) );
		}
		$fh   = @fopen( $part, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$head = $fh ? @fread( $fh, 12 ) : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( $fh ) {
			@fclose( $fh ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( ! is_string( $head ) || strlen( $head ) < 12 || 'ftyp' !== substr( $head, 4, 4 ) ) {
			wp_delete_file( $part );
			return new WP_Error( 'wpig_bad_video', __( 'Arquivo de vídeo inválido', 'wp-instagram-feed' ) );
		}
		if ( ! @rename( $part, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$copied = @copy( $part, $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			wp_delete_file( $part );
			if ( ! $copied ) {
				return new WP_Error( 'wpig_save_failed', __( 'Falha ao gravar o vídeo', 'wp-instagram-feed' ) );
			}
		}
		return true;
	}

	/**
	 * Pasta dos stories da conta (com barra final).
	 *
	 * @param string $id ID.
	 * @return string
	 */
	private static function dir( $id ) {
		return WPIG_Sync::get_upload_path( $id ) . self::SUBDIR . '/';
	}

	/**
	 * Cria a pasta (com index.php).
	 *
	 * @param string $id ID.
	 * @return string|WP_Error
	 */
	private static function ensure_dir( $id ) {
		$base = WPIG_Sync::ensure_upload_dir( $id );
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$dir = self::dir( $id );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error(
				'wpig_no_dir',
				/* translators: %s: caminho */
				sprintf( __( 'Não foi possível criar a pasta %s.', 'wp-instagram-feed' ), $dir )
			);
		}
		if ( ! file_exists( $dir . 'index.php' ) ) {
			@file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore
		}
		return $dir;
	}

	/**
	 * URL pública de um arquivo da pasta de stories.
	 *
	 * @param string $id   ID da conta.
	 * @param string $file Arquivo.
	 * @return string
	 */
	private static function url( $id, $file ) {
		$file = basename( (string) $file );
		if ( '' === $file ) {
			return '';
		}
		$upload = wp_upload_dir( null, false );
		if ( ! empty( $upload['error'] ) ) {
			return '';
		}
		return trailingslashit( set_url_scheme( $upload['baseurl'] ) ) . WPIG_Sync::DIR_NAME . '/' . $id . '/' . self::SUBDIR . '/' . rawurlencode( $file );
	}

	/**
	 * @param string $dir  Pasta.
	 * @param string $file Arquivo.
	 * @return bool
	 */
	private static function has_file( $dir, $file ) {
		return is_file( $dir . $file ) && filesize( $dir . $file ) > 0;
	}

	private static function require_admin_files() {
		if ( ! function_exists( 'download_url' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
	}

	/* ------------------------------------------------------------------ */
	/* Estado                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Estado salvo da conta (normalizado).
	 *
	 * @param string $id ID.
	 * @return array
	 */
	private static function get_state( $id ) {
		$raw   = get_option( self::OPT_PREFIX . $id, array() );
		$raw   = is_array( $raw ) ? $raw : array();
		$items = array();
		if ( isset( $raw['items'] ) && is_array( $raw['items'] ) ) {
			foreach ( $raw['items'] as $item ) {
				if ( ! is_array( $item ) || empty( $item['id'] ) ) {
					continue;
				}
				$items[] = array(
					'id'         => self::sanitize_story_id( $item['id'] ),
					'media_type' => isset( $item['media_type'] ) && 'VIDEO' === $item['media_type'] ? 'VIDEO' : 'IMAGE',
					'file'       => isset( $item['file'] ) ? basename( (string) $item['file'] ) : '',
					'thumb'      => isset( $item['thumb'] ) ? basename( (string) $item['thumb'] ) : '',
					'mini'       => isset( $item['mini'] ) ? basename( (string) $item['mini'] ) : '',
					'permalink'  => isset( $item['permalink'] ) ? (string) $item['permalink'] : '',
					'timestamp'  => isset( $item['timestamp'] ) ? (int) $item['timestamp'] : 0,
					'expires_at' => isset( $item['expires_at'] ) ? (int) $item['expires_at'] : 0,
					'no_media'   => ! empty( $item['no_media'] ),
					'caption'    => isset( $item['caption'] ) ? (string) $item['caption'] : '',
					'video_skip' => ! empty( $item['video_skip'] ),
				);
			}
		}
		return array(
			'fetched_at' => isset( $raw['fetched_at'] ) ? (int) $raw['fetched_at'] : 0,
			'error'      => isset( $raw['error'] ) ? (string) $raw['error'] : '',
			'items'      => $items,
		);
	}

	/**
	 * @param string $id    ID.
	 * @param array  $state Estado.
	 */
	private static function save_state( $id, array $state ) {
		update_option( self::OPT_PREFIX . $id, $state, false );
		self::$memo = array();
	}

	/**
	 * Histórico de métricas normalizado.
	 *
	 * @param string $id ID.
	 * @return array story_id => linha.
	 */
	private static function get_history( $id ) {
		$raw = get_option( self::INSIGHTS_PREFIX . $id, array() );
		$out = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $sid => $row ) {
				$sid = self::sanitize_story_id( $sid );
				if ( '' !== $sid && is_array( $row ) ) {
					$out[ $sid ] = self::history_row( $row );
				}
			}
		}
		return $out;
	}

	/**
	 * @param array $row Linha crua.
	 * @return array
	 */
	private static function history_row( array $row ) {
		$out = array(
			'timestamp'  => isset( $row['timestamp'] ) ? (int) $row['timestamp'] : 0,
			'fetched_at' => isset( $row['fetched_at'] ) ? (int) $row['fetched_at'] : 0,
			'available'  => ! empty( $row['available'] ),
			'media_type' => isset( $row['media_type'] ) && 'VIDEO' === $row['media_type'] ? 'VIDEO' : 'IMAGE',
			'mini'       => isset( $row['mini'] ) ? basename( (string) $row['mini'] ) : '',
			'permalink'  => isset( $row['permalink'] ) ? (string) $row['permalink'] : '',
		);
		foreach ( self::METRICS as $metric ) {
			$out[ $metric ] = isset( $row[ $metric ] ) ? max( 0, (int) $row[ $metric ] ) : 0;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Utilitários                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * ID ou @usuário → ID da conta ('' = padrão).
	 *
	 * @param string $account Conta.
	 * @return string
	 */
	private static function resolve( $account ) {
		$account = ltrim( trim( (string) $account ), '@' );
		if ( class_exists( 'WPIG_Repository' ) && method_exists( 'WPIG_Repository', 'resolve_account' ) ) {
			return WPIG_Accounts::sanitize_id( WPIG_Repository::resolve_account( $account ) );
		}
		return '' === $account ? WPIG_Accounts::default_id() : WPIG_Accounts::sanitize_id( $account );
	}

	/**
	 * @param string $id ID.
	 * @return string
	 */
	private static function username( $id ) {
		$acc = WPIG_Accounts::get( $id );
		return $acc && '' !== $acc['username'] ? $acc['username'] : $id;
	}

	/**
	 * @param WP_Error $error Erro.
	 * @return int
	 */
	private static function api_code( $error ) {
		$data = is_wp_error( $error ) ? $error->get_error_data() : null;
		return is_array( $data ) && isset( $data['api_code'] ) ? (int) $data['api_code'] : 0;
	}

	/**
	 * @param mixed $id ID.
	 * @return string
	 */
	private static function sanitize_story_id( $id ) {
		return substr( (string) preg_replace( '/[^0-9A-Za-z_]/', '', (string) $id ), 0, 64 );
	}

	/**
	 * @param mixed $text Texto.
	 * @return string
	 */
	private static function clean_text( $text ) {
		$text = wp_check_invalid_utf8( (string) $text, true );
		$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text );
		return trim( preg_replace( '/\s+/u', ' ', $text ) );
	}
}
