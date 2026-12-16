<?php
/**
 * Agendamentos (publicações, stories, renovação do token), registro das execuções,
 * situação dos agendamentos e modo alternativo "ao acessar o painel".
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

class WPIG_Cron {

	const SYNC_HOOK     = 'wpig_cron_sync';
	const CONTINUE_HOOK = 'wpig_cron_sync_continue';
	const REFRESH_HOOK  = 'wpig_cron_refresh';
	const STORIES_HOOK  = 'wpig_cron_stories';

	/** Option com o horário da última execução de cada tarefa. */
	const OPT_RUNS = 'wpig_cron_runs';

	/** Lock do modo "ao acessar o painel" (no máximo 1x a cada 5 min). */
	const ADMIN_LOCK     = 'wpig_admin_cron_lock';
	const ADMIN_LOCK_TTL = 300;

	/** Tolerância antes de considerar uma tarefa atrasada. */
	const LATE_AFTER = 600;

	/** Tolerância no modo "pelas visitas" (acessos esporádicos). */
	const LATE_AFTER_VISITS = 1800;

	/** Lock do modo "pelas visitas" (no máximo 1x a cada 5 min). */
	const TICK_LOCK   = 'wpig_tick_lock';
	const TICK_ACTION = 'wpig_tick';

	/** Migração única para o modo "pelas visitas". */
	const OPT_VISITS_MIGRATED = 'wpig_visits_migrated';

	const MODE_SERVER = 'server';
	const MODE_ADMIN  = 'admin';
	const MODE_VISITS = 'visits';

	/**
	 * Execução adiada para o shutdown já registrada nesta requisição.
	 *
	 * @var bool
	 */
	private static $deferred = false;

	public static function init() {
		add_action( self::SYNC_HOOK, array( __CLASS__, 'do_sync' ) );
		add_action( self::CONTINUE_HOOK, array( __CLASS__, 'do_continue' ) );
		add_action( self::REFRESH_HOOK, array( __CLASS__, 'do_refresh' ) );
		add_action( self::STORIES_HOOK, array( __CLASS__, 'record_stories' ), 99 );
		add_action( 'wpig_render_check', array( 'WPIG_Token', 'render_check' ) );
		add_action( 'update_option_' . WPIG_Repository::OPT_SETTINGS, array( __CLASS__, 'on_settings_update' ), 10, 2 );
		add_action( 'add_option_' . WPIG_Repository::OPT_SETTINGS, array( __CLASS__, 'on_settings_add' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'ensure_scheduled' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_run_on_admin' ), 20 );
		add_action( 'wp_ajax_' . self::TICK_ACTION, array( __CLASS__, 'ajax_tick' ) );
		add_action( 'wp_ajax_nopriv_' . self::TICK_ACTION, array( __CLASS__, 'ajax_tick' ) );
	}

	/**
	 * Intervalos usados pelo plugin (semanal, 15 e 30 minutos).
	 *
	 * @param array $schedules Intervalos.
	 * @return array
	 */
	public static function add_schedules( $schedules ) {
		if ( ! is_array( $schedules ) ) {
			$schedules = array();
		}
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => WEEK_IN_SECONDS,
				'display'  => __( 'Uma vez por semana', 'wp-instagram-feed' ),
			);
		}
		if ( ! isset( $schedules['wpig_15min'] ) ) {
			$schedules['wpig_15min'] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => __( 'A cada 15 minutos (Instagram)', 'wp-instagram-feed' ),
			);
		}
		if ( ! isset( $schedules['wpig_30min'] ) ) {
			$schedules['wpig_30min'] = array(
				'interval' => 30 * MINUTE_IN_SECONDS,
				'display'  => __( 'A cada 30 minutos (Instagram)', 'wp-instagram-feed' ),
			);
		}
		return $schedules;
	}

	/**
	 * Frequências aceitas para as publicações (valor => rótulo).
	 *
	 * @return array
	 */
	public static function sync_intervals() {
		return array(
			'wpig_15min' => __( 'A cada 15 minutos', 'wp-instagram-feed' ),
			'wpig_30min' => __( 'A cada 30 minutos', 'wp-instagram-feed' ),
			'hourly'         => __( 'A cada 1 hora', 'wp-instagram-feed' ),
			'twicedaily'     => __( 'Duas vezes ao dia', 'wp-instagram-feed' ),
			'daily'          => __( 'Uma vez ao dia', 'wp-instagram-feed' ),
		);
	}

	/**
	 * Frequências aceitas para os stories (valor => rótulo).
	 *
	 * @return array
	 */
	public static function stories_intervals() {
		return array(
			'wpig_15min' => __( 'A cada 15 minutos', 'wp-instagram-feed' ),
			'wpig_30min' => __( 'A cada 30 minutos', 'wp-instagram-feed' ),
			'hourly'         => __( 'A cada 1 hora', 'wp-instagram-feed' ),
			'off'            => __( 'Desligado', 'wp-instagram-feed' ),
		);
	}

	/**
	 * Valores aceitos para o modo de execução (valor => rótulo).
	 *
	 * @return array
	 */
	public static function modes() {
		return array(
			self::MODE_VISITS => __( 'Automático pelas visitas (recomendado neste servidor)', 'wp-instagram-feed' ),
			self::MODE_SERVER => __( 'Cron do servidor', 'wp-instagram-feed' ),
			self::MODE_ADMIN  => __( 'Ao acessar o painel (alternativa)', 'wp-instagram-feed' ),
		);
	}

	/**
	 * Stories desligados nas configurações?
	 *
	 * @return bool
	 */
	public static function stories_enabled() {
		$settings = WPIG_Repository::get_settings();
		return 'off' !== $settings['stories_interval'];
	}

	/**
	 * Agenda os eventos do site atual.
	 */
	public static function schedule() {
		$settings = WPIG_Repository::get_settings();

		if ( ! wp_next_scheduled( self::SYNC_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, $settings['sync_interval'], self::SYNC_HOOK );
		}
		if ( ! wp_next_scheduled( self::REFRESH_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::REFRESH_HOOK );
		}
		self::schedule_stories();
	}

	/**
	 * Agenda (ou desagenda) os stories conforme a configuração. Reagenda se a frequência mudou.
	 */
	public static function schedule_stories() {
		if ( function_exists( 'wp_installing' ) && wp_installing() ) {
			return;
		}
		$settings = WPIG_Repository::get_settings();
		$interval = $settings['stories_interval'];
		if ( 'off' === $interval ) {
			if ( wp_next_scheduled( self::STORIES_HOOK ) ) {
				wp_clear_scheduled_hook( self::STORIES_HOOK );
			}
			return;
		}
		$next = wp_next_scheduled( self::STORIES_HOOK );
		if ( $next && wp_get_schedule( self::STORIES_HOOK ) === $interval ) {
			return;
		}
		if ( $next ) {
			wp_clear_scheduled_hook( self::STORIES_HOOK );
		}
		wp_schedule_event( time() + MINUTE_IN_SECONDS, $interval, self::STORIES_HOOK );
	}

	/**
	 * Remove os eventos do site atual.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::SYNC_HOOK );
		wp_clear_scheduled_hook( self::CONTINUE_HOOK );
		wp_clear_scheduled_hook( self::REFRESH_HOOK );
		wp_clear_scheduled_hook( self::STORIES_HOOK );
		delete_transient( self::ADMIN_LOCK );
		delete_transient( self::TICK_LOCK );
	}

	/**
	 * Reagenda caso eventos tenham sumido (ex.: atualização sem reativar) ou a frequência
	 * salva seja diferente da agendada.
	 */
	public static function ensure_scheduled() {
		$settings = WPIG_Repository::get_settings();
		if ( wp_next_scheduled( self::SYNC_HOOK ) && wp_get_schedule( self::SYNC_HOOK ) !== $settings['sync_interval'] ) {
			wp_clear_scheduled_hook( self::SYNC_HOOK );
		}
		if ( ! wp_next_scheduled( self::SYNC_HOOK ) || ! wp_next_scheduled( self::REFRESH_HOOK ) ) {
			self::schedule();
		}
		self::schedule_stories();
	}

	/**
	 * Reagenda quando a frequência das publicações ou dos stories muda.
	 *
	 * @param mixed $old Valor anterior.
	 * @param mixed $new Valor novo.
	 */
	public static function on_settings_update( $old, $new ) {
		$old_interval = is_array( $old ) && isset( $old['sync_interval'] ) ? $old['sync_interval'] : 'hourly';
		$new_interval = is_array( $new ) && isset( $new['sync_interval'] ) ? $new['sync_interval'] : 'hourly';

		if ( $old_interval !== $new_interval ) {
			wp_clear_scheduled_hook( self::SYNC_HOOK );
			self::schedule();
		}

		$old_stories = is_array( $old ) && isset( $old['stories_interval'] ) ? $old['stories_interval'] : 'wpig_15min';
		$new_stories = is_array( $new ) && isset( $new['stories_interval'] ) ? $new['stories_interval'] : 'wpig_15min';
		if ( $old_stories !== $new_stories ) {
			wp_clear_scheduled_hook( self::STORIES_HOOK );
			self::schedule_stories();
		}
	}

	public static function on_settings_add( $option, $value ) {
		self::on_settings_update( array(), $value );
	}

	public static function do_sync() {
		self::record_run( 'sync' );
		if ( ! WPIG_Token::any_connected() ) {
			return;
		}
		WPIG_Sync::run();
	}

	public static function do_continue() {
		self::record_run( 'continue' );
		WPIG_Sync::run_pending();
	}

	public static function do_refresh() {
		self::record_run( 'refresh' );
		delete_transient( WPIG_Token::PENDING_REFRESH );
		WPIG_Accounts::refresh_all();
	}

	public static function record_stories() {
		self::record_run( 'stories' );
	}

	/**
	 * Registra o horário de execução de uma tarefa.
	 *
	 * @param string $task sync|continue|refresh|stories|insights|manual.
	 */
	public static function record_run( $task ) {
		$runs = self::runs();
		$runs[ sanitize_key( $task ) ] = time();
		if ( 'manual' !== $task && ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			$runs['server'] = time();
		}
		update_option( self::OPT_RUNS, $runs, false );
	}

	/**
	 * Últimas execuções registradas.
	 *
	 * @return array tarefa => timestamp.
	 */
	public static function runs() {
		$runs = get_option( self::OPT_RUNS, array() );
		return is_array( $runs ) ? array_map( 'intval', $runs ) : array();
	}

	/* ------------------------------------------------------------------ */
	/* Execução dos eventos do plugin                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Hooks agendados pelo plugin.
	 *
	 * @return string[]
	 */
	public static function hooks() {
		return array( self::SYNC_HOOK, self::CONTINUE_HOOK, self::REFRESH_HOOK, self::STORIES_HOOK );
	}

	/**
	 * Há evento do plugin vencido?
	 *
	 * @param int $now Horário de referência.
	 * @return bool
	 */
	public static function has_due( $now = 0 ) {
		$now = $now ? (int) $now : time();
		foreach ( self::hooks() as $hook ) {
			$next = wp_next_scheduled( $hook );
			if ( $next && $next <= $now ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Executa os eventos vencidos do plugin como o wp-cron faria (reagenda os recorrentes
	 * antes de executar).
	 *
	 * @return string[] Hooks executados.
	 */
	public static function run_due() {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		$hooks = array_flip( self::hooks() );
		$now   = time();
		$ran   = array();
		if ( ! is_array( $crons ) ) {
			return $ran;
		}
		foreach ( $crons as $timestamp => $cronhooks ) {
			if ( (int) $timestamp > $now ) {
				break;
			}
			foreach ( (array) $cronhooks as $hook => $events ) {
				if ( ! isset( $hooks[ $hook ] ) ) {
					continue;
				}
				foreach ( (array) $events as $event ) {
					$args = isset( $event['args'] ) ? (array) $event['args'] : array();
					if ( ! empty( $event['schedule'] ) ) {
						wp_reschedule_event( $timestamp, $event['schedule'], $hook, $args );
					}
					wp_unschedule_event( $timestamp, $hook, $args );
					do_action_ref_array( $hook, $args );
					$ran[] = $hook;
				}
			}
		}
		return $ran;
	}

	/**
	 * Adquire lock atômico por nome e TTL. Usa object cache externo quando disponível
	 * ou INSERT IGNORE atômico em wp_options.
	 *
	 * @param string $name Nome lógico do lock.
	 * @param int    $ttl  Tempo de vida em segundos.
	 * @return bool
	 */
	public static function acquire_lock( $name, $ttl ) {
		$name = sanitize_key( (string) $name );
		$ttl  = max( 1, (int) $ttl );
		$key  = 'wpig_lock_' . $name;

		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_add' ) ) {
			return (bool) wp_cache_add( $key, time(), 'wpig_locks', $ttl );
		}

		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) ) {
			if ( false !== get_transient( $key ) ) {
				return false;
			}
			set_transient( $key, time(), $ttl );
			return true;
		}

		$now     = time();
		$expired = $now - $ttl;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
				$key,
				$expired
			)
		);
		$inserted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$key,
				(string) $now
			)
		);
		return 1 === (int) $inserted;
	}

	/**
	 * Libera lock adquirido por acquire_lock().
	 *
	 * @param string $name Nome lógico do lock.
	 */
	public static function release_lock( $name ) {
		$name = sanitize_key( (string) $name );
		$key  = 'wpig_lock_' . $name;
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $key, 'wpig_locks' );
			return;
		}
		delete_option( $key );
		delete_transient( $key );
	}

	/**
	 * Modo "ao acessar o painel": com evento vencido, agenda a execução para o fim da
	 * requisição (somente wp-admin e usuários com alguma capability do plugin).
	 */
	public static function maybe_run_on_admin() {
		if ( self::$deferred || ! is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$settings = WPIG_Repository::get_settings();
		if ( self::MODE_ADMIN !== $settings['cron_mode'] || ! class_exists( 'WPIG_Admin' ) || ! WPIG_Admin::can_any() ) {
			return;
		}
		if ( ! self::has_due() || ! self::acquire_lock( 'admin_cron', self::ADMIN_LOCK_TTL ) ) {
			return;
		}
		set_transient( self::ADMIN_LOCK, time(), self::ADMIN_LOCK_TTL );
		self::$deferred = true;
		add_action( 'shutdown', array( __CLASS__, 'run_on_shutdown' ), 1000 );
	}

	/**
	 * Modo atual de execução.
	 *
	 * @return string
	 */
	public static function mode() {
		$settings = WPIG_Repository::get_settings();
		return isset( $settings['cron_mode'] ) ? (string) $settings['cron_mode'] : self::MODE_VISITS;
	}

	/**
	 * Os feeds devem disparar o tick? (modo "pelas visitas", evento vencido e sem lock).
	 * Barato: só lê opções, sem HTTP.
	 *
	 * @return bool
	 */
	public static function wants_tick() {
		return self::MODE_VISITS === self::mode() && false === get_transient( self::TICK_LOCK ) && self::has_due();
	}

	/**
	 * Endpoint público admin-ajax.php?action=wpig_tick (priv e nopriv, sem nonce, sem
	 * entrada): responde na hora e, havendo evento vencido, executa-o depois da resposta.
	 */
	public static function ajax_tick() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_send_json_error( array( 'message' => 'Method not allowed' ), 405 );
			return;
		}
		if ( self::MODE_VISITS !== self::mode() || false !== get_transient( self::TICK_LOCK ) || ! self::has_due() ) {
			wp_send_json_success( array( 'ran' => 0 ) );
			return;
		}
		if ( ! self::acquire_lock( 'tick', self::ADMIN_LOCK_TTL ) ) {
			wp_send_json_success( array( 'ran' => 0 ) );
			return;
		}
		set_transient( self::TICK_LOCK, time(), self::ADMIN_LOCK_TTL );
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Connection: close' );
			nocache_headers();
		}
		echo wp_json_encode( array( 'success' => true, 'data' => array( 'ran' => 1 ) ) );
		if ( ob_get_level() > 0 ) {
			@ob_end_flush(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		flush();
		self::run_on_shutdown();
		if ( ! ( defined( 'WPIG_TESTING' ) && WPIG_TESTING ) ) {
			exit;
		}
	}

	/**
	 * Migração única (1.4.4): instalações em "server" que nunca rodaram pelo cron do
	 * servidor (wp-cron/WP-CLI) passam para "pelas visitas".
	 */
	public static function maybe_migrate_mode() {
		if ( get_option( self::OPT_VISITS_MIGRATED ) ) {
			return;
		}
		update_option( self::OPT_VISITS_MIGRATED, 1, false );
		$raw = get_option( WPIG_Repository::OPT_SETTINGS, array() );
		if ( ! is_array( $raw ) || ! isset( $raw['cron_mode'] ) || self::MODE_SERVER !== $raw['cron_mode'] ) {
			return;
		}
		$runs = self::runs();
		if ( ! empty( $runs['server'] ) ) {
			return;
		}
		$raw['cron_mode'] = self::MODE_VISITS;
		update_option( WPIG_Repository::OPT_SETTINGS, $raw );
		WPIG_Repository::flush();
	}

	/**
	 * Executa os eventos vencidos depois de entregar a página ao navegador.
	 */
	public static function run_on_shutdown() {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		self::run_due();
	}

	/**
	 * "Executar tarefas agendadas agora": publicações de todas as contas, imagens
	 * pendentes e stories.
	 *
	 * @return array ['sync' => true|WP_Error|null, 'stories' => true|WP_Error|null].
	 */
	public static function run_all_now() {
		$out = array(
			'sync'    => null,
			'stories' => null,
		);

		if ( WPIG_Token::any_connected() ) {
			self::record_run( 'sync' );
			$out['sync'] = WPIG_Sync::run();
			if ( ! is_wp_error( $out['sync'] ) ) {
				WPIG_Sync::run_pending();
			}
		}
		if ( self::stories_enabled() && class_exists( 'WPIG_Stories' ) && ! empty( WPIG_Accounts::ids() ) ) {
			$out['stories'] = WPIG_Stories::sync( '' );
			self::record_run( 'stories' );
		}
		self::record_run( 'manual' );
		self::push_overdue();
		return $out;
	}

	/**
	 * Depois de uma execução manual, move os eventos recorrentes vencidos para o próximo
	 * intervalo a partir de agora (senão continuariam aparecendo como atrasados).
	 */
	private static function push_overdue() {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		if ( ! is_array( $crons ) ) {
			return;
		}
		$hooks     = array_flip( self::hooks() );
		$schedules = wp_get_schedules();
		$now       = time();
		foreach ( $crons as $timestamp => $cronhooks ) {
			if ( (int) $timestamp > $now ) {
				break;
			}
			foreach ( (array) $cronhooks as $hook => $events ) {
				if ( ! isset( $hooks[ $hook ] ) ) {
					continue;
				}
				foreach ( (array) $events as $event ) {
					$args = isset( $event['args'] ) ? (array) $event['args'] : array();
					wp_unschedule_event( $timestamp, $hook, $args );
					if ( ! empty( $event['schedule'] ) && isset( $schedules[ $event['schedule'] ] ) ) {
						wp_schedule_event( $now + (int) $schedules[ $event['schedule'] ]['interval'], $event['schedule'], $hook, $args );
					}
				}
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Situação dos agendamentos                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Linhas da tabela "Situação dos agendamentos".
	 *
	 * @param int $now Horário de referência.
	 * @return array[] ['key','label','frequency','last','next','status' (ok|late|off|none)].
	 */
	public static function status_rows( $now = 0 ) {
		$now      = $now ? (int) $now : time();
		$settings = WPIG_Repository::get_settings();
		$runs     = self::runs();
		$sync_lbl = self::sync_intervals();
		$st_lbl   = self::stories_intervals();

		$late_after = self::MODE_VISITS === $settings['cron_mode'] ? self::LATE_AFTER_VISITS : self::LATE_AFTER;
		$state      = function ( $next ) use ( $now, $late_after ) {
			if ( ! $next ) {
				return 'none';
			}
			return $next < $now - $late_after ? 'late' : 'ok';
		};

		$sync_next = (int) wp_next_scheduled( self::SYNC_HOOK );
		$st_next   = (int) wp_next_scheduled( self::STORIES_HOOK );
		$ref_next  = (int) wp_next_scheduled( self::REFRESH_HOOK );
		$stories_off = 'off' === $settings['stories_interval'];

		return array(
			array(
				'key'       => 'sync',
				'label'     => __( 'Publicações', 'wp-instagram-feed' ),
				'frequency' => $sync_lbl[ $settings['sync_interval'] ],
				'last'      => isset( $runs['sync'] ) ? $runs['sync'] : 0,
				'next'      => $sync_next,
				'status'    => $state( $sync_next ),
			),
			array(
				'key'       => 'stories',
				'label'     => __( 'Stories', 'wp-instagram-feed' ),
				'frequency' => $st_lbl[ $settings['stories_interval'] ],
				'last'      => isset( $runs['stories'] ) ? $runs['stories'] : 0,
				'next'      => $stories_off ? 0 : $st_next,
				'status'    => $stories_off ? 'off' : $state( $st_next ),
			),
			array(
				'key'       => 'insights',
				'label'     => __( 'Métricas do Instagram', 'wp-instagram-feed' ),
				'frequency' => __( 'Uma vez por dia (junto com a sincronização das publicações)', 'wp-instagram-feed' ),
				'last'      => isset( $runs['insights'] ) ? $runs['insights'] : 0,
				'next'      => $sync_next,
				'status'    => $state( $sync_next ),
			),
			array(
				'key'       => 'refresh',
				'label'     => __( 'Renovação de token', 'wp-instagram-feed' ),
				'frequency' => __( 'Uma vez por semana', 'wp-instagram-feed' ),
				'last'      => isset( $runs['refresh'] ) ? $runs['refresh'] : 0,
				'next'      => $ref_next,
				'status'    => $state( $ref_next ),
			),
		);
	}

	/**
	 * Alguma tarefa atrasada?
	 *
	 * @param array|null $rows Linhas de status_rows().
	 * @return bool
	 */
	public static function is_late( $rows = null ) {
		foreach ( null === $rows ? self::status_rows() : $rows as $row ) {
			if ( 'late' === $row['status'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Linha de crontab (WP-CLI) para este site.
	 *
	 * @return string
	 */
	public static function crontab_line() {
		return sprintf(
			'*/5 * * * * /usr/local/bin/wp cron event run --due-now --url=%s --path=%s --quiet',
			home_url( '/' ),
			untrailingslashit( ABSPATH )
		);
	}

	/**
	 * Linha de crontab para todos os sites da rede.
	 *
	 * @return string
	 */
	public static function crontab_network_line() {
		$path = untrailingslashit( ABSPATH );
		return sprintf(
			'*/5 * * * * /usr/local/bin/wp site list --field=url --path=%1$s | xargs -I{} /usr/local/bin/wp cron event run --due-now --url={} --path=%1$s --quiet',
			$path
		);
	}

	/**
	 * Envia um alerta por e-mail no máximo 1x a cada 24h por tipo.
	 *
	 * @param string $type    Tipo (ex.: 'sync_failed_{id}').
	 * @param string $subject Assunto.
	 * @param string $message Corpo.
	 * @return bool Enviado.
	 */
	public static function send_alert( $type, $subject, $message ) {
		$key = 'wpig_alert_' . sanitize_key( $type );
		if ( false !== get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, time(), DAY_IN_SECONDS );

		$settings = WPIG_Repository::get_settings();
		$to       = is_email( $settings['alert_email'] ) ? $settings['alert_email'] : get_option( 'admin_email' );
		$site     = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		$body = $message . "\n\n" . sprintf(
			/* translators: %s: URL do painel */
			__( 'Painel do plugin: %s', 'wp-instagram-feed' ),
			admin_url( 'admin.php?page=wp-instagram-feed' )
		);

		return (bool) wp_mail( $to, sprintf( '[%s] %s', $site, $subject ), $body );
	}
}
