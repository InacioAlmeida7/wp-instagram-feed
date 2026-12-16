<?php
/**
 * Página "Configurações" (Settings API) + "Limpar cache".
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Configurações técnicas (capability wpig_manage).
 */
class WPIG_Admin_Settings {

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_filter( 'option_page_capability_' . WPIG_Admin::GROUP, array( __CLASS__, 'option_page_capability' ) );
	}

	/**
	 * options.php exige manage_options por padrão; aqui vale a capability do plugin.
	 *
	 * @return string
	 */
	public static function option_page_capability() {
		return WPIG_Admin::menu_cap( WPIG_Admin::CAP_MANAGE );
	}

	public static function register() {
		register_setting(
			WPIG_Admin::GROUP,
			WPIG_Repository::OPT_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => WPIG_Repository::default_settings(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Sanitiza preservando as chaves não enviadas.
	 *
	 * @param mixed $input Entrada.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$current = get_option( WPIG_Repository::OPT_SETTINGS, array() );
		$out     = array_merge( WPIG_Repository::default_settings(), is_array( $current ) ? $current : array() );
		$input   = is_array( $input ) ? $input : array();
		$is_form = ! empty( $input['_wpig_form'] );

		if ( isset( $input['app_id'] ) && is_scalar( $input['app_id'] ) ) {
			$out['app_id'] = preg_replace( '/[^0-9]/', '', (string) $input['app_id'] );
		}
		if ( isset( $input['posts_to_sync'] ) && is_scalar( $input['posts_to_sync'] ) ) {
			$out['posts_to_sync'] = max( 1, min( 50, absint( $input['posts_to_sync'] ) ) );
		}
		if ( isset( $input['sync_interval'] ) && is_scalar( $input['sync_interval'] ) ) {
			$si                   = (string) $input['sync_interval'];
			$out['sync_interval'] = array_key_exists( $si, WPIG_Cron::sync_intervals() ) ? $si : 'hourly';
		}
		if ( isset( $input['stories_interval'] ) && is_scalar( $input['stories_interval'] ) ) {
			$sti                     = (string) $input['stories_interval'];
			$out['stories_interval'] = array_key_exists( $sti, WPIG_Cron::stories_intervals() ) ? $sti : 'wpig_15min';
		}
		if ( isset( $input['cron_mode'] ) && is_scalar( $input['cron_mode'] ) ) {
			$cm               = (string) $input['cron_mode'];
			$out['cron_mode'] = array_key_exists( $cm, WPIG_Cron::modes() ) ? $cm : WPIG_Cron::MODE_VISITS;
		}
		if ( isset( $input['comments_per_post'] ) && is_scalar( $input['comments_per_post'] ) ) {
			$out['comments_per_post'] = max( 0, min( 50, absint( $input['comments_per_post'] ) ) );
		}
		if ( isset( $input['caption_length'] ) && is_scalar( $input['caption_length'] ) ) {
			$out['caption_length'] = max( 20, min( 2200, absint( $input['caption_length'] ) ) );
		}
		if ( isset( $input['alert_email'] ) && is_scalar( $input['alert_email'] ) ) {
			$raw   = trim( (string) $input['alert_email'] );
			$email = sanitize_email( $raw );
			if ( '' !== $raw && ! is_email( $email ) ) {
				add_settings_error( WPIG_Repository::OPT_SETTINGS, 'wpig_email', __( 'E-mail para alertas inválido; o valor anterior foi mantido.', 'wp-instagram-feed' ) );
			} else {
				$out['alert_email'] = $email;
			}
		}
		if ( $is_form ) {
			$out['site_stats'] = ! empty( $input['site_stats'] );
		} elseif ( array_key_exists( 'site_stats', $input ) ) {
			$out['site_stats'] = (bool) $input['site_stats'];
		}
		if ( isset( $input['default_account'] ) && is_scalar( $input['default_account'] ) ) {
			$id = sanitize_text_field( (string) $input['default_account'] );
			if ( WPIG_Admin_UI::account( $id ) ) {
				$out['default_account'] = $id;
			}
		}
		unset( $out['_wpig_form'] );
		return $out;
	}

	public static function action_clear_cache() {
		$id  = isset( $_POST['account'] ) ? sanitize_text_field( wp_unslash( $_POST['account'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$ids = array();
		if ( '' === $id ) {
			foreach ( WPIG_Admin_UI::accounts() as $acc ) {
				$ids[] = $acc['id'];
			}
		} elseif ( WPIG_Admin_UI::account( $id ) ) {
			$ids[] = $id;
		}
		foreach ( $ids as $one ) {
			WPIG_Sync::clear_cache( $one );
		}
		WPIG_Admin::redirect( WPIG_Admin::PAGE_SETTINGS, 'success', __( 'Cache apagado (perfil, publicações, comentários e imagens salvas). Use “Sincronizar agora” para buscar tudo de novo.', 'wp-instagram-feed' ), array( 'secao' => 'manutencao' ) );
	}

	/**
	 * "Executar tarefas agendadas agora" (wpig_moderate ou wpig_manage).
	 */
	public static function action_run_cron_now() {
		$back = isset( $_POST['back'] ) ? sanitize_key( wp_unslash( $_POST['back'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$back = in_array( $back, array( WPIG_Admin::PAGE_SETTINGS, WPIG_Admin::PAGE_MODERATION ), true ) ? $back : WPIG_Admin::PAGE_MODERATION;
		if ( WPIG_Admin::PAGE_SETTINGS === $back && ! WPIG_Admin::can( WPIG_Admin::CAP_MANAGE ) ) {
			$back = WPIG_Admin::PAGE_MODERATION;
		}
		$args = WPIG_Admin::PAGE_SETTINGS === $back ? array( 'secao' => 'atualizacao' ) : array();

		$result = WPIG_Cron::run_all_now();
		$parts  = array();
		$error  = false;

		if ( null === $result['sync'] ) {
			$parts[] = __( 'Publicações: nenhuma conta conectada.', 'wp-instagram-feed' );
		} elseif ( is_wp_error( $result['sync'] ) ) {
			$error   = true;
			$parts[] = __( 'Publicações:', 'wp-instagram-feed' ) . ' ' . $result['sync']->get_error_message();
		} else {
			$count   = count( WPIG_Accounts::ids() );
			/* translators: %d: número de contas */
			$parts[] = sprintf( _n( 'Publicações: %d conta atualizada.', 'Publicações: %d contas atualizadas.', $count, 'wp-instagram-feed' ), $count );
		}

		if ( ! WPIG_Cron::stories_enabled() ) {
			$parts[] = __( 'Stories: desligados.', 'wp-instagram-feed' );
		} elseif ( is_wp_error( $result['stories'] ) ) {
			$error   = true;
			$parts[] = __( 'Stories:', 'wp-instagram-feed' ) . ' ' . $result['stories']->get_error_message();
		} elseif ( true === $result['stories'] ) {
			$parts[] = __( 'Stories: atualizados.', 'wp-instagram-feed' );
		}

		WPIG_Admin::redirect( $back, $error ? 'warning' : 'success', implode( ' ', $parts ), $args );
	}

	/**
	 * Seções da navegação lateral.
	 *
	 * @return array
	 */
	private static function sections() {
		return array(
			'sincronizacao' => __( 'Sincronização', 'wp-instagram-feed' ),
			'atualizacao'   => __( 'Atualização automática', 'wp-instagram-feed' ),
			'exibicao'      => __( 'Exibição', 'wp-instagram-feed' ),
			'estatisticas'  => __( 'Estatísticas do site', 'wp-instagram-feed' ),
			'alertas'       => __( 'Alertas', 'wp-instagram-feed' ),
			'app'           => __( 'App da Meta', 'wp-instagram-feed' ),
			'manutencao'    => __( 'Manutenção', 'wp-instagram-feed' ),
		);
	}

	/**
	 * Linha de formulário.
	 *
	 * @param string $label Rótulo.
	 * @param string $for   ID do campo.
	 * @param string $field HTML do campo (escapado).
	 * @param string $help  Ajuda (texto simples).
	 */
	private static function row( $label, $for, $field, $help = '' ) {
		echo '<div class="wpig-formrow"><label class="wpig-formrow__label" for="' . esc_attr( $for ) . '">' . esc_html( $label ) . '</label><div class="wpig-formrow__field">' . $field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( '' !== $help ) {
			echo '<p class="wpig-formrow__help">' . esc_html( $help ) . '</p>';
		}
		echo '</div></div>';
	}

	public static function render() {
		$settings = WPIG_Repository::get_settings();
		$name     = WPIG_Repository::OPT_SETTINGS;
		$sections = self::sections();
		$current  = isset( $_GET['secao'] ) ? sanitize_key( wp_unslash( $_GET['secao'] ) ) : 'sincronizacao'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $sections[ $current ] ) ) {
			$current = 'sincronizacao';
		}

		WPIG_Admin_UI::open( WPIG_Admin::PAGE_SETTINGS );
		settings_errors( $name );
		if ( isset( $_GET['settings-updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			WPIG_Admin_UI::alert( 'success', esc_html__( 'Configurações salvas.', 'wp-instagram-feed' ), true );
		}

		echo '<div class="wpig-admin__row" data-wpig-sections>';
		echo '<nav class="wpig-sidenav" aria-label="' . esc_attr__( 'Seções de configuração', 'wp-instagram-feed' ) . '">';
		foreach ( $sections as $slug => $label ) {
			printf(
				'<a href="%s" data-section="%s" class="%s"%s>%s</a>',
				esc_url( WPIG_Admin::page_url( WPIG_Admin::PAGE_SETTINGS, array( 'secao' => $slug ) ) ),
				esc_attr( $slug ),
				$slug === $current ? 'is-current' : '',
				$slug === $current ? ' aria-current="true"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		echo '<div class="wpig-admin__main">';
		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '" class="wpig-settings-form" data-wpig-dirty-form>';
		settings_fields( WPIG_Admin::GROUP );
		echo '<input type="hidden" name="' . esc_attr( $name ) . '[_wpig_form]" value="1">';
		echo '<input type="hidden" name="_wp_http_referer" value="' . esc_attr( WPIG_Admin::page_url( WPIG_Admin::PAGE_SETTINGS ) ) . '" data-wpig-referer>';

		// Sincronização.
		self::panel_open( 'sincronizacao', $current, __( 'Sincronização', 'wp-instagram-feed' ), __( 'Quanto conteúdo o site guarda do Instagram (vale para todas as contas). A frequência fica em “Atualização automática”.', 'wp-instagram-feed' ) );
		self::row(
			__( 'Publicações guardadas por conta', 'wp-instagram-feed' ),
			'wpig_posts_to_sync',
			sprintf( '<input type="number" id="wpig_posts_to_sync" name="%s[posts_to_sync]" value="%d" min="1" max="50" class="wpig-input wpig-input--sm">', esc_attr( $name ), (int) $settings['posts_to_sync'] ),
			__( 'Quantidade de publicações mais recentes salvas no site (máximo 50). Os feeds e o “Carregar mais” só mostram o que está salvo.', 'wp-instagram-feed' )
		);
		self::row(
			__( 'Comentários por publicação', 'wp-instagram-feed' ),
			'wpig_comments_per_post',
			sprintf( '<input type="number" id="wpig_comments_per_post" name="%s[comments_per_post]" value="%d" min="0" max="50" class="wpig-input wpig-input--sm">', esc_attr( $name ), (int) $settings['comments_per_post'] ),
			__( 'Quantos comentários aparecem ao abrir uma publicação (0 desliga; máximo 50).', 'wp-instagram-feed' )
		);
		self::panel_close();

		// Atualização automática.
		self::panel_open( 'atualizacao', $current, __( 'Atualização automática', 'wp-instagram-feed' ), __( 'De quanto em quanto tempo o site busca novidades no Instagram (vale para todas as contas).', 'wp-instagram-feed' ) );
		self::row( __( 'Publicações', 'wp-instagram-feed' ), 'wpig_sync_interval', self::select( $name, 'sync_interval', WPIG_Cron::sync_intervals(), $settings['sync_interval'] ), __( 'Busca publicações novas, curtidas e comentários. Padrão: a cada 1 hora. Intervalos curtos consomem mais chamadas da API da Meta.', 'wp-instagram-feed' ) );
		self::row( __( 'Stories', 'wp-instagram-feed' ), 'wpig_stories_interval', self::select( $name, 'stories_interval', WPIG_Cron::stories_intervals(), $settings['stories_interval'] ), __( 'Stories duram 24 horas. Padrão: a cada 15 minutos. “Desligado” para de buscar stories novos; os já baixados somem quando expiram.', 'wp-instagram-feed' ) );
		self::row( __( 'Modo de execução', 'wp-instagram-feed' ), 'wpig_cron_mode', self::select( $name, 'cron_mode', WPIG_Cron::modes(), $settings['cron_mode'] ), __( 'Automático pelas visitas (padrão): quando alguém abre uma página com feed (ou o painel do plugin) e há tarefa vencida, o navegador faz uma chamada leve e em segundo plano ao admin-ajax.php; a tarefa roda no servidor depois da resposta, sem atrasar a página (no máximo 1 vez a cada 5 minutos). Não depende do cron nem do wp-cron.php. Cron do servidor: o servidor chama o WordPress a cada 5 minutos via WP-CLI (comando abaixo) — horários pontuais. Ao acessar o painel: as tarefas vencidas rodam só quando alguém com acesso ao plugin abre o wp-admin.', 'wp-instagram-feed' ) );
		self::panel_close();

		// Exibição.
		self::panel_open( 'exibicao', $current, __( 'Exibição', 'wp-instagram-feed' ), __( 'Padrões usados pelos feeds do site.', 'wp-instagram-feed' ) );
		$accounts = WPIG_Admin_UI::accounts();
		if ( $accounts ) {
			$select = '<select id="wpig_default_account" name="' . esc_attr( $name ) . '[default_account]" class="wpig-input">';
			foreach ( $accounts as $acc ) {
				$select .= '<option value="' . esc_attr( $acc['id'] ) . '"' . selected( $acc['is_default'], true, false ) . '>' . esc_html( WPIG_Admin_UI::account_name( $acc ) ) . '</option>';
			}
			$select .= '</select>';
		} else {
			$select = '<p class="wpig-muted">' . esc_html__( 'Nenhuma conta conectada.', 'wp-instagram-feed' ) . '</p>';
		}
		self::row( __( 'Conta padrão', 'wp-instagram-feed' ), 'wpig_default_account', $select, __( 'Usada por todos os feeds que não indicam uma conta (atributo conta).', 'wp-instagram-feed' ) );
		self::row(
			__( 'Tamanho do texto no card', 'wp-instagram-feed' ),
			'wpig_caption_length',
			sprintf( '<input type="number" id="wpig_caption_length" name="%s[caption_length]" value="%d" min="20" max="2200" class="wpig-input wpig-input--sm"> <span class="wpig-muted">%s</span>', esc_attr( $name ), (int) $settings['caption_length'], esc_html__( 'caracteres', 'wp-instagram-feed' ) ),
			__( 'Quantos caracteres da legenda aparecem antes do “ver mais”. O texto completo aparece ao abrir a publicação.', 'wp-instagram-feed' )
		);
		self::panel_close();

		// Estatísticas.
		self::panel_open( 'estatisticas', $current, __( 'Estatísticas do site', 'wp-instagram-feed' ), __( 'Contagem anônima de como os visitantes usam o feed (exibições, aberturas e cliques).', 'wp-instagram-feed' ) );
		self::row(
			__( 'Contar uso do feed', 'wp-instagram-feed' ),
			'wpig_site_stats',
			sprintf(
				'<label class="wpig-toggle"><input type="checkbox" id="wpig_site_stats" name="%s[site_stats]" value="1"%s><span class="wpig-toggle__track" aria-hidden="true"></span><span class="wpig-toggle__text"><strong>%s</strong></span></label>',
				esc_attr( $name ),
				checked( ! empty( $settings['site_stats'] ), true, false ),
				esc_html__( 'Ativado', 'wp-instagram-feed' )
			),
			__( 'Os dados são somados por dia e por publicação. Não são guardados IP, cookies, nome de usuário ou navegador (LGPD). Desligado, o site para de enviar e de registrar eventos.', 'wp-instagram-feed' )
		);
		self::panel_close();

		// Alertas.
		self::panel_open( 'alertas', $current, __( 'Alertas', 'wp-instagram-feed' ), __( 'Para onde vão os avisos de problemas (token expirando, falhas de atualização).', 'wp-instagram-feed' ) );
		self::row(
			__( 'E-mail para alertas', 'wp-instagram-feed' ),
			'wpig_alert_email',
			sprintf( '<input type="email" id="wpig_alert_email" name="%s[alert_email]" value="%s" class="wpig-input wpig-input--wide">', esc_attr( $name ), esc_attr( $settings['alert_email'] ) ),
			__( 'No máximo um e-mail por tipo de problema a cada 24 horas.', 'wp-instagram-feed' )
		);
		self::panel_close();

		// App.
		self::panel_open( 'app', $current, __( 'App da Meta', 'wp-instagram-feed' ), __( 'Necessário somente para o login do Instagram (apps antigos) e para conferir a validade de tokens.', 'wp-instagram-feed' ) );
		if ( defined( 'WPIG_APP_ID' ) && '' !== (string) WPIG_APP_ID ) {
			$field = sprintf( '<input type="text" id="wpig_app_id" class="wpig-input wpig-mono" value="%s" disabled>', esc_attr( (string) WPIG_APP_ID ) );
			$help  = __( 'Definido pela constante WPIG_APP_ID no wp-config.php.', 'wp-instagram-feed' );
		} else {
			$field = sprintf( '<input type="text" id="wpig_app_id" name="%s[app_id]" class="wpig-input wpig-mono" value="%s" inputmode="numeric" autocomplete="off">', esc_attr( $name ), esc_attr( $settings['app_id'] ) );
			$help  = __( 'O App Secret nunca é salvo no banco: defina-o somente no wp-config.php (WPIG_APP_SECRET).', 'wp-instagram-feed' );
		}
		self::row( __( 'App ID', 'wp-instagram-feed' ), 'wpig_app_id', $field, $help );
		self::panel_close();

		echo '<div class="wpig-savebar" data-wpig-savebar>';
		echo '<span class="wpig-chip wpig-chip--yellow" data-wpig-dirty hidden>' . esc_html__( 'Alterações não salvas', 'wp-instagram-feed' ) . '</span>';
		echo '<button type="submit" class="wpig-btn wpig-btn--primary">' . esc_html__( 'Salvar alterações', 'wp-instagram-feed' ) . '</button>';
		echo '</div>';
		echo '</form>';

		// Situação dos agendamentos (fora do formulário de configurações).
		echo '<div class="wpig-panel" data-section-panel="atualizacao"' . ( 'atualizacao' === $current ? '' : ' hidden' ) . '>';
		WPIG_Admin_UI::card_open( __( 'Situação dos agendamentos', 'wp-instagram-feed' ), __( 'Horários no fuso do site.', 'wp-instagram-feed' ) );
		WPIG_Admin_UI::cron_status( WPIG_Admin::PAGE_SETTINGS );
		if ( WPIG_Cron::MODE_SERVER === WPIG_Cron::mode() ) {
			echo '<h3 class="wpig-subtitle">' . esc_html__( 'Comando do cron do servidor', 'wp-instagram-feed' ) . '</h3>';
			echo WPIG_Admin_UI::cron_command_html( 'wpig-cron-cmd' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado no helper.
		} elseif ( ! WPIG_Cron::is_late() ) {
			echo WPIG_Admin_UI::cron_command_details( 'wpig-cron-cmd' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado no helper.
		}
		WPIG_Admin_UI::card_close();
		echo '</div>';

		// Manutenção (formulário próprio).
		self::panel_open( 'manutencao', $current, __( 'Manutenção', 'wp-instagram-feed' ), __( 'Use somente se as imagens ou publicações estiverem com problema.', 'wp-instagram-feed' ) );
		$select = '<label class="wpig-field"><span>' . esc_html__( 'Conta', 'wp-instagram-feed' ) . '</span><select name="account" class="wpig-input"><option value="">' . esc_html__( 'Todas as contas', 'wp-instagram-feed' ) . '</option>';
		foreach ( $accounts as $acc ) {
			$select .= '<option value="' . esc_attr( $acc['id'] ) . '">' . esc_html( WPIG_Admin_UI::account_name( $acc ) ) . '</option>';
		}
		$select .= '</select></label>';
		echo '<p>' . esc_html__( '“Limpar cache” apaga perfil, publicações, comentários e imagens salvas. O feed fica vazio até a próxima sincronização. As contas e tokens não são removidos.', 'wp-instagram-feed' ) . '</p>';
		WPIG_Admin_UI::action_form( 'clear_cache', __( 'Limpar cache', 'wp-instagram-feed' ), 'wpig-btn wpig-btn--danger', __( 'Apagar o cache? O feed ficará vazio até a próxima sincronização.', 'wp-instagram-feed' ), array(), $select );
		self::panel_close();

		echo '</div></div>';
		WPIG_Admin_UI::close();
	}

	/**
	 * Select de uma configuração.
	 *
	 * @param string $name     Nome da option.
	 * @param string $key      Chave.
	 * @param array  $options  valor => rótulo.
	 * @param string $selected Valor atual.
	 * @return string HTML escapado.
	 */
	private static function select( $name, $key, array $options, $selected ) {
		$html = '<select id="' . esc_attr( 'wpig_' . $key ) . '" name="' . esc_attr( $name . '[' . $key . ']' ) . '" class="wpig-input">';
		foreach ( $options as $value => $label ) {
			$html .= '<option value="' . esc_attr( $value ) . '"' . selected( $selected, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	/**
	 * Abre um painel (cartão) de seção.
	 *
	 * @param string $slug    Seção.
	 * @param string $current Seção atual.
	 * @param string $title   Título.
	 * @param string $desc    Descrição.
	 */
	private static function panel_open( $slug, $current, $title, $desc ) {
		echo '<div class="wpig-panel" id="wpig-section-' . esc_attr( $slug ) . '" data-section-panel="' . esc_attr( $slug ) . '"' . ( $slug === $current ? '' : ' hidden' ) . '>';
		WPIG_Admin_UI::card_open( $title, $desc );
	}

	private static function panel_close() {
		WPIG_Admin_UI::card_close();
		echo '</div>';
	}
}
