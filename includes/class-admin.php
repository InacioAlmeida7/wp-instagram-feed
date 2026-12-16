<?php
/**
 * Roteador do painel administrativo: menus por capability, assets, avisos,
 * alertas por e-mail e despacho das ações (admin-post).
 *
 * As páginas ficam em includes/admin/class-admin-*.php.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

foreach ( array( 'ui', 'builder', 'metrics', 'moderation', 'accounts', 'settings', 'permissions', 'help' ) as $wpig_admin_part ) {
	if ( file_exists( __DIR__ . '/admin/class-admin-' . $wpig_admin_part . '.php' ) ) {
		require_once __DIR__ . '/admin/class-admin-' . $wpig_admin_part . '.php';
	}
}
unset( $wpig_admin_part );

/**
 * Menus, permissões e utilidades comuns do painel.
 */
class WPIG_Admin {

	/** Página "Contas" (slug mantido por causa do redirect OAuth cadastrado na Meta). */
	const SLUG = 'wp-instagram-feed';

	const PAGE_BUILDER     = 'wp-instagram-feed-gerador';
	const PAGE_METRICS     = 'wp-instagram-feed-metricas';
	const PAGE_MODERATION  = 'wp-instagram-feed-moderacao';
	const PAGE_ACCOUNTS    = 'wp-instagram-feed';
	const PAGE_SETTINGS    = 'wp-instagram-feed-configuracoes';
	const PAGE_PERMISSIONS = 'wp-instagram-feed-permissoes';
	const PAGE_HELP        = 'wp-instagram-feed-ajuda';

	const CAP_MANAGE    = 'wpig_manage';
	const CAP_BUILDER   = 'wpig_builder';
	const CAP_ANALYTICS = 'wpig_analytics';
	const CAP_MODERATE  = 'wpig_moderate';

	/** Compatibilidade com 1.2 (antes era manage_options). */
	const CAPABILITY = 'wpig_manage';

	const GROUP      = 'wpig_settings_group';
	const STALE_SYNC = 10800; // 3 horas.

	/** @var array<string,string> slug => hook suffix. */
	private static $hooks = array();

	/**
	 * Ações admin-post: ação => array( classe, capability ).
	 *
	 * @return array
	 */
	private static function actions() {
		return array(
			'oauth_start'       => array( 'WPIG_Admin_Accounts', self::CAP_MANAGE ),
			'discover'          => array( 'WPIG_Admin_Accounts', self::CAP_MANAGE ),
			'add_accounts'      => array( 'WPIG_Admin_Accounts', self::CAP_MANAGE ),
			'cancel_discovery'  => array( 'WPIG_Admin_Accounts', self::CAP_MANAGE ),
			'scan_accounts'     => array( 'WPIG_Admin_Accounts', self::CAP_MANAGE ),
			'save_system_token' => array( 'WPIG_Admin_Accounts', self::CAP_MANAGE ),
			'check_system_token' => array( 'WPIG_Admin_Accounts', self::CAP_MANAGE ),
			'remove_account'    => array( 'WPIG_Admin_Accounts', self::CAP_MANAGE ),
			'set_default'       => array( 'WPIG_Admin_Accounts', self::CAP_MANAGE ),
			'update_account'    => array( 'WPIG_Admin_Accounts', self::CAP_MANAGE ),
			'refresh_token'     => array( 'WPIG_Admin_Accounts', self::CAP_MANAGE ),
			'clear_cache'       => array( 'WPIG_Admin_Settings', self::CAP_MANAGE ),
			'sync_now'          => array( 'WPIG_Admin_Moderation', self::CAP_MODERATE ),
			'save_hidden'       => array( 'WPIG_Admin_Moderation', self::CAP_MODERATE ),
			'run_cron_now'      => array( 'WPIG_Admin_Settings', array( self::CAP_MODERATE, self::CAP_MANAGE ) ),
			'save_permissions'  => array( 'WPIG_Admin_Permissions', 'manage_options' ),
		);
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_handle_oauth_callback' ), 5 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WPIG_FILE ), array( __CLASS__, 'action_links' ) );

		foreach ( self::actions() as $action => $def ) {
			add_action( 'admin_post_wpig_' . $action, array( __CLASS__, 'dispatch_action' ) );
		}

		if ( class_exists( 'WPIG_Admin_Settings' ) ) {
			WPIG_Admin_Settings::init();
		}
		if ( class_exists( 'WPIG_Admin_Builder' ) ) {
			WPIG_Admin_Builder::init();
		}
		if ( class_exists( 'WPIG_Admin_Moderation' ) ) {
			WPIG_Admin_Moderation::init();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Permissões                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * O usuário atual tem a capability? Enquanto a classe de capabilities não
	 * existir (atualização incompleta), administradores mantêm o acesso.
	 *
	 * @param string $cap Capability do plugin.
	 * @return bool
	 */
	public static function can( $cap ) {
		if ( class_exists( 'WPIG_Capabilities' ) ) {
			return WPIG_Capabilities::current_user_can( $cap );
		}
		return current_user_can( $cap ) || current_user_can( 'manage_options' );
	}

	/**
	 * Capability usada ao registrar menus.
	 *
	 * @param string $cap Capability do plugin.
	 * @return string
	 */
	public static function menu_cap( $cap ) {
		return class_exists( 'WPIG_Capabilities' ) ? $cap : 'manage_options';
	}

	/**
	 * Tem alguma das capabilities do plugin?
	 *
	 * @return bool
	 */
	public static function can_any() {
		foreach ( array( self::CAP_BUILDER, self::CAP_ANALYTICS, self::CAP_MODERATE, self::CAP_MANAGE ) as $cap ) {
			if ( self::can( $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Páginas do plugin, na ordem do menu.
	 *
	 * @return array slug => array( title, menu, cap|'' (qualquer), class, subtitle )
	 */
	public static function pages() {
		return array(
			self::PAGE_BUILDER     => array(
				'title'    => __( 'Gerador de shortcode', 'wp-instagram-feed' ),
				'menu'     => __( 'Gerador de shortcode', 'wp-instagram-feed' ),
				'tab'      => __( 'Gerador', 'wp-instagram-feed' ),
				'cap'      => self::CAP_BUILDER,
				'class'    => 'WPIG_Admin_Builder',
				'subtitle' => __( 'Monte o feed, veja como fica e copie o código para colar na página', 'wp-instagram-feed' ),
			),
			self::PAGE_METRICS     => array(
				'title'    => __( 'Métricas', 'wp-instagram-feed' ),
				'menu'     => __( 'Métricas', 'wp-instagram-feed' ),
				'tab'      => __( 'Métricas', 'wp-instagram-feed' ),
				'cap'      => self::CAP_ANALYTICS,
				'class'    => 'WPIG_Admin_Metrics',
				'subtitle' => __( 'Como as publicações e o feed estão se saindo', 'wp-instagram-feed' ),
			),
			self::PAGE_MODERATION  => array(
				'title'    => __( 'Moderação', 'wp-instagram-feed' ),
				'menu'     => __( 'Moderação', 'wp-instagram-feed' ),
				'tab'      => __( 'Moderação', 'wp-instagram-feed' ),
				'cap'      => self::CAP_MODERATE,
				'class'    => 'WPIG_Admin_Moderation',
				'subtitle' => __( 'Escolha quais publicações aparecem no site', 'wp-instagram-feed' ),
			),
			self::PAGE_ACCOUNTS    => array(
				'title'    => __( 'Contas do Instagram', 'wp-instagram-feed' ),
				'menu'     => __( 'Contas', 'wp-instagram-feed' ),
				'tab'      => __( 'Contas', 'wp-instagram-feed' ),
				'cap'      => self::CAP_MANAGE,
				'class'    => 'WPIG_Admin_Accounts',
				'subtitle' => __( 'Contas conectadas, tokens de acesso e sincronização', 'wp-instagram-feed' ),
			),
			self::PAGE_SETTINGS    => array(
				'title'    => __( 'Configurações', 'wp-instagram-feed' ),
				'menu'     => __( 'Configurações', 'wp-instagram-feed' ),
				'tab'      => __( 'Configurações', 'wp-instagram-feed' ),
				'cap'      => self::CAP_MANAGE,
				'class'    => 'WPIG_Admin_Settings',
				'subtitle' => __( 'Sincronização, exibição, alertas e estatísticas', 'wp-instagram-feed' ),
			),
			self::PAGE_PERMISSIONS => array(
				'title'    => __( 'Permissões', 'wp-instagram-feed' ),
				'menu'     => __( 'Permissões', 'wp-instagram-feed' ),
				'tab'      => __( 'Permissões', 'wp-instagram-feed' ),
				'cap'      => 'manage_options',
				'class'    => 'WPIG_Admin_Permissions',
				'subtitle' => __( 'Quem pode usar cada parte do plugin', 'wp-instagram-feed' ),
			),
			self::PAGE_HELP        => array(
				'title'    => __( 'Ajuda', 'wp-instagram-feed' ),
				'menu'     => __( 'Ajuda', 'wp-instagram-feed' ),
				'tab'      => __( 'Ajuda', 'wp-instagram-feed' ),
				'cap'      => '',
				'class'    => 'WPIG_Admin_Help',
				'subtitle' => __( 'Passo a passo para usar o feed do Instagram', 'wp-instagram-feed' ),
			),
		);
	}

	/**
	 * Páginas que o usuário atual pode abrir.
	 *
	 * @return array
	 */
	public static function visible_pages() {
		if ( ! self::can_any() ) {
			return array();
		}
		$out = array();
		foreach ( self::pages() as $slug => $page ) {
			if ( ( '' === $page['cap'] || self::can( $page['cap'] ) ) && class_exists( $page['class'] ) ) {
				$out[ $slug ] = $page;
			}
		}
		return $out;
	}

	/**
	 * Página inicial do usuário (primeira página visível).
	 *
	 * @return string
	 */
	public static function home_slug() {
		$pages = self::visible_pages();
		return $pages ? (string) key( $pages ) : self::PAGE_HELP;
	}

	/* ------------------------------------------------------------------ */
	/* Menus e assets                                                      */
	/* ------------------------------------------------------------------ */

	public static function add_menu() {
		$pages = self::visible_pages();
		if ( empty( $pages ) ) {
			return;
		}

		$parent     = (string) key( $pages );
		$first      = reset( $pages );
		$parent_cap = self::menu_cap( '' !== $first['cap'] ? $first['cap'] : self::CAP_BUILDER );

		add_menu_page(
			__( 'Feed do Instagram', 'wp-instagram-feed' ),
			__( 'Instagram', 'wp-instagram-feed' ),
			$parent_cap,
			$parent,
			array( __CLASS__, 'render_page' ),
			'dashicons-instagram',
			81
		);

		foreach ( $pages as $slug => $page ) {
			self::$hooks[ $slug ] = (string) add_submenu_page(
				$parent,
				$page['title'],
				$page['menu'],
				'' !== $page['cap'] ? self::menu_cap( $page['cap'] ) : $parent_cap,
				$slug,
				array( __CLASS__, 'render_page' )
			);
		}
	}

	/**
	 * Slug da página do plugin em exibição ('' fora do plugin).
	 *
	 * @param string $hook Hook suffix (opcional).
	 * @return string
	 */
	public static function current_page( $hook = '' ) {
		if ( '' !== $hook ) {
			$slug = array_search( $hook, self::$hooks, true );
			return false === $slug ? '' : (string) $slug;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$all  = self::pages();
		return isset( $all[ $page ] ) ? $page : '';
	}

	public static function enqueue( $hook ) {
		$slug = self::current_page( (string) $hook );
		if ( '' === $slug ) {
			return;
		}
		$ver = defined( 'WPIG_VERSION' ) ? WPIG_VERSION : '1.3.0';
		wp_enqueue_style( 'wpig-admin', WPIG_URL . 'assets/css/admin.css', array(), $ver );
		wp_enqueue_script( 'wpig-admin', WPIG_URL . 'assets/js/admin.js', array(), $ver, true );
		wp_localize_script(
			'wpig-admin',
			'wpigAdmin',
			array(
				'i18n' => array(
					'copied'     => __( 'Copiado!', 'wp-instagram-feed' ),
					'copyFail'   => __( 'Não foi possível copiar. Selecione o texto e use Ctrl+C.', 'wp-instagram-feed' ),
					'unsaved'    => __( 'Alterações não salvas', 'wp-instagram-feed' ),
					'noData'     => __( 'Ainda não há dados suficientes para o gráfico.', 'wp-instagram-feed' ),
					'chartLabel' => __( 'Gráfico de linha', 'wp-instagram-feed' ),
					'cMin'       => __( 'Digite ao menos 2 caracteres para buscar.', 'wp-instagram-feed' ),
					'cSearching' => __( 'Buscando…', 'wp-instagram-feed' ),
					'cNone'      => __( 'Nenhum comentário encontrado.', 'wp-instagram-feed' ),
					/* translators: %d: quantidade */
					'cFound'     => __( '%d comentário(s) encontrado(s).', 'wp-instagram-feed' ),
					/* translators: %d: quantidade total */
					'cMore'      => __( 'Mostrando os 50 primeiros de %d. Refine a busca.', 'wp-instagram-feed' ),
					'cError'     => __( 'Não foi possível concluir. Tente novamente.', 'wp-instagram-feed' ),
					'cHide'      => __( 'Ocultar', 'wp-instagram-feed' ),
					'cShow'      => __( 'Mostrar', 'wp-instagram-feed' ),
				),
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'tick'    => class_exists( 'WPIG_Cron' ) && WPIG_Cron::wants_tick(),
			)
		);

		if ( self::PAGE_BUILDER === $slug && class_exists( 'WPIG_Admin_Builder' ) ) {
			WPIG_Admin_Builder::enqueue();
		}
	}

	public static function action_links( $links ) {
		if ( self::can_any() ) {
			array_unshift(
				$links,
				'<a href="' . esc_url( self::page_url( self::home_slug() ) ) . '">' . esc_html__( 'Abrir', 'wp-instagram-feed' ) . '</a>'
			);
		}
		return $links;
	}

	/* ------------------------------------------------------------------ */
	/* Páginas                                                             */
	/* ------------------------------------------------------------------ */

	public static function render_page() {
		$slug  = self::current_page();
		$pages = self::pages();
		if ( '' === $slug ) {
			return;
		}
		$page = $pages[ $slug ];
		$ok   = '' === $page['cap'] ? self::can_any() : self::can( $page['cap'] );
		if ( ! $ok || ! class_exists( $page['class'] ) ) {
			wp_die( esc_html__( 'Você não tem permissão para acessar esta página.', 'wp-instagram-feed' ), '', array( 'response' => 403 ) );
		}
		call_user_func( array( $page['class'], 'render' ) );
	}

	/**
	 * URL de uma página do plugin.
	 *
	 * @param string $page Slug (padrão: Contas). Aceita nomes antigos de aba como 2º parâmetro.
	 * @param array  $args Query args extras.
	 * @return string
	 */
	public static function page_url( $page = '', $args = array() ) {
		$legacy = array(
			'connection' => self::PAGE_ACCOUNTS,
			'settings'   => self::PAGE_SETTINGS,
			'sync'       => self::PAGE_ACCOUNTS,
			'moderation' => self::PAGE_MODERATION,
			'help'       => self::PAGE_HELP,
		);
		if ( isset( $legacy[ $page ] ) ) {
			$page = $legacy[ $page ];
		}
		if ( '' === $page ) {
			$page = self::PAGE_ACCOUNTS;
		}
		$url = admin_url( 'admin.php?page=' . $page );
		return $args ? add_query_arg( $args, $url ) : $url;
	}

	/* ------------------------------------------------------------------ */
	/* Ações                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Despacha admin-post.php?action=wpig_* verificando capability e nonce.
	 */
	public static function dispatch_action() {
		$hook    = (string) current_action();
		$action  = (string) preg_replace( '/^admin_post_wpig_/', '', $hook );
		$actions = self::actions();
		if ( ! isset( $actions[ $action ] ) ) {
			wp_die( esc_html__( 'Ação desconhecida.', 'wp-instagram-feed' ), '', array( 'response' => 400 ) );
		}
		list( $class, $cap ) = $actions[ $action ];
		self::verify( $action, $cap );

		$method = 'action_' . $action;
		if ( ! class_exists( $class ) || ! method_exists( $class, $method ) ) {
			wp_die( esc_html__( 'Ação indisponível.', 'wp-instagram-feed' ), '', array( 'response' => 500 ) );
		}
		call_user_func( array( $class, $method ) );
		exit;
	}

	/**
	 * Verifica capability + nonce.
	 *
	 * @param string $action Ação (sem prefixo).
	 * @param string|string[] $cap Capability exigida (lista = qualquer uma delas).
	 */
	public static function verify( $action, $cap ) {
		$allowed = false;
		foreach ( (array) $cap as $one ) {
			$allowed = $allowed || self::can( $one );
		}
		if ( ! $allowed ) {
			wp_die( esc_html__( 'Você não tem permissão para executar esta ação.', 'wp-instagram-feed' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wpig_' . $action );
	}

	/**
	 * Grava aviso para a próxima tela e redireciona.
	 *
	 * @param string $page    Slug da página (ou nome de aba antigo).
	 * @param string $type    success|error|warning|info.
	 * @param string $message Mensagem.
	 * @param array  $args    Query args extras.
	 */
	public static function redirect( $page, $type, $message, $args = array() ) {
		if ( '' !== (string) $message ) {
			set_transient(
				'wpig_notice_' . get_current_user_id(),
				array(
					'type' => $type,
					'text' => $message,
				),
				MINUTE_IN_SECONDS * 5
			);
		}
		wp_safe_redirect( self::page_url( $page, $args ) );
		exit;
	}

	/**
	 * Aviso pendente (exibido uma vez).
	 *
	 * @return array|null
	 */
	public static function pop_flash() {
		$key    = 'wpig_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || empty( $notice['text'] ) ) {
			return null;
		}
		delete_transient( $key );
		$notice['type'] = in_array( $notice['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $notice['type'] : 'info';
		return $notice;
	}

	/**
	 * Retorno do OAuth (provider instagram) em admin.php?page=wp-instagram-feed&code=...&state=...
	 */
	public static function maybe_handle_oauth_callback() {
		global $pagenow;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- validado pelo parâmetro state.
		if ( 'admin.php' !== $pagenow || wp_doing_ajax() || ! isset( $_GET['page'] ) || self::SLUG !== $_GET['page'] ) {
			return;
		}
		if ( ! isset( $_GET['code'] ) && ! isset( $_GET['error'] ) && ! isset( $_GET['error_reason'] ) ) {
			return;
		}
		if ( ! self::can( self::CAP_MANAGE ) || ! class_exists( 'WPIG_Token' ) ) {
			return;
		}

		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';

		if ( isset( $_GET['error'] ) || isset( $_GET['error_reason'] ) ) {
			if ( ! WPIG_Token::consume_oauth_state( $state ) ) {
				self::redirect( self::PAGE_ACCOUNTS, 'error', __( 'Falha de validação da autorização (state inválido ou expirado). Tente conectar novamente.', 'wp-instagram-feed' ) );
			}
			$desc = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : '';
			$msg  = __( 'A autorização no Instagram foi cancelada ou recusada.', 'wp-instagram-feed' );
			if ( '' !== $desc ) {
				$msg .= ' ' . $desc;
			}
			self::redirect( self::PAGE_ACCOUNTS, 'error', $msg );
		}

		$code = sanitize_text_field( wp_unslash( $_GET['code'] ) );
		// phpcs:enable

		$before = class_exists( 'WPIG_Accounts' ) ? WPIG_Accounts::ids() : array();
		$result = WPIG_Token::handle_oauth_callback( $code, $state );
		if ( is_wp_error( $result ) ) {
			self::redirect( self::PAGE_ACCOUNTS, 'error', $result->get_error_message() );
		}

		$added = is_string( $result ) ? array( $result ) : array();
		if ( class_exists( 'WPIG_Accounts' ) ) {
			$added = array_values( array_diff( WPIG_Accounts::ids(), $before ) );
		}
		$msg = __( 'Conta conectada com sucesso.', 'wp-instagram-feed' );
		if ( class_exists( 'WPIG_Admin_Accounts' ) ) {
			$msg .= ' ' . WPIG_Admin_Accounts::after_add( $added );
		}
		self::redirect( self::PAGE_ACCOUNTS, 'success', trim( $msg ) );
	}

	/* ------------------------------------------------------------------ */
	/* Alertas                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Envia e-mail de alerta, no máximo uma vez a cada 24h por tipo.
	 *
	 * @param string $type    Tipo (chave do limite).
	 * @param string $subject Assunto.
	 * @param string $message Mensagem.
	 * @return bool
	 */
	public static function send_alert( $type, $subject, $message ) {
		$key = 'wpig_alert_' . sanitize_key( $type );
		if ( false !== get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, time(), DAY_IN_SECONDS );

		$settings = WPIG_Repository::get_settings();
		$to       = ! empty( $settings['alert_email'] ) && is_email( $settings['alert_email'] ) ? $settings['alert_email'] : get_option( 'admin_email' );
		$site     = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		$body = $message . "\n\n" . sprintf(
			/* translators: %s: URL do painel */
			__( 'Painel do plugin: %s', 'wp-instagram-feed' ),
			self::page_url( self::PAGE_ACCOUNTS )
		);

		return (bool) wp_mail( $to, sprintf( '[%s] %s', $site, $subject ), $body );
	}

	/**
	 * Problemas atuais (por conta) para os administradores técnicos.
	 *
	 * @return array Lista de ['type'=>'error'|'warning','text'=>string].
	 */
	public static function get_problems() {
		$problems = array();
		if ( ! class_exists( 'WPIG_Admin_UI' ) ) {
			return $problems;
		}

		$stale = false;
		foreach ( WPIG_Admin_UI::accounts() as $account ) {
			$name    = WPIG_Admin_UI::account_name( $account );
			$details = WPIG_Admin_UI::account_details( $account['id'] );
			$status  = WPIG_Admin_UI::sync_status( $account['id'] );

			if ( class_exists( 'WPIG_Accounts' ) && WPIG_Accounts::is_unreadable( $account['id'] ) ) {
				$problems[] = array(
					'type' => 'error',
					/* translators: %s: conta */
					'text' => sprintf( __( 'O token da conta %s não pôde ser lido (as chaves AUTH_KEY/SECURE_AUTH_SALT do wp-config.php podem ter mudado). Cole o token novamente em Contas.', 'wp-instagram-feed' ), $name ),
				);
				continue;
			}

			if ( ! $account['connected'] ) {
				$problems[] = array(
					'type' => 'error',
					/* translators: %s: conta */
					'text' => sprintf( __( 'A conta %s está desconectada ou o token expirou. Gere um novo token e adicione a conta novamente.', 'wp-instagram-feed' ), $name ),
				);
				continue;
			}

			$expires = (int) $account['expires_at'];
			if ( $expires > 0 && $expires - time() < WEEK_IN_SECONDS ) {
				$problems[] = array(
					'type' => 'warning',
					/* translators: 1: conta, 2: dias */
					'text' => sprintf( __( 'O token da conta %1$s expira em %2$d dia(s). Gere um novo token (de preferência com expiração “Nunca”).', 'wp-instagram-feed' ), $name, max( 0, (int) floor( ( $expires - time() ) / DAY_IN_SECONDS ) ) ),
				);
			}

			if ( ! empty( $details['last_refresh_error'] ) ) {
				$problems[] = array(
					'type' => 'warning',
					/* translators: 1: conta, 2: erro */
					'text' => sprintf( __( 'A última renovação do token da conta %1$s falhou: %2$s', 'wp-instagram-feed' ), $name, $details['last_refresh_error'] ),
				);
			}

			if ( (int) $status['failures'] >= 3 ) {
				$problems[] = array(
					'type' => 'error',
					/* translators: 1: conta, 2: falhas, 3: erro */
					'text' => sprintf( __( 'A sincronização da conta %1$s falhou %2$d vezes seguidas. Último erro: %3$s', 'wp-instagram-feed' ), $name, (int) $status['failures'], $status['last_error'] ),
				);
			}

			$last = (int) $account['last_sync'];
			if ( $last && time() - $last > self::STALE_SYNC ) {
				$stale = true;
			}
		}

		if ( class_exists( 'WPIG_Crypto' ) && method_exists( 'WPIG_Crypto', 'is_available' ) && ! WPIG_Crypto::is_available() ) {
			$problems[] = array(
				'type' => 'warning',
				'text' => __( 'A extensão OpenSSL do PHP não está disponível: os tokens ficam armazenados sem criptografia no banco de dados.', 'wp-instagram-feed' ),
			);
		}

		if ( $stale && defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON && class_exists( 'WPIG_Cron' ) && WPIG_Cron::MODE_SERVER === WPIG_Cron::mode() ) {
			$problems[] = array(
				'type' => 'warning',
				'text' => sprintf(
					/* translators: %s: caminho no menu */
					__( 'A sincronização automática não roda há mais de 3 horas. Como DISABLE_WP_CRON está ativo, o cron do servidor precisa chamar o WordPress: veja o comando pronto em %s.', 'wp-instagram-feed' ),
					__( 'Instagram → Configurações → Atualização automática', 'wp-instagram-feed' )
				),
			);
		}

		return $problems;
	}

	public static function admin_notices() {
		if ( ! self::can( self::CAP_MANAGE ) ) {
			return;
		}
		$on_page = '' !== self::current_page();

		foreach ( self::get_problems() as $problem ) {
			if ( $on_page ) {
				$text = esc_html( $problem['text'] );
			} else {
				$text = sprintf(
					'<strong>%s</strong> %s <a href="%s">%s</a>',
					esc_html__( 'Feed do Instagram:', 'wp-instagram-feed' ),
					esc_html( $problem['text'] ),
					esc_url( self::page_url( self::PAGE_ACCOUNTS ) ),
					esc_html__( 'Abrir contas', 'wp-instagram-feed' )
				);
			}
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $problem['type'] ), $text ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado acima.
		}
	}
}
