<?php
/**
 * Componentes visuais compartilhados das páginas administrativas
 * (cabeçalho com abas, cartões, alertas, seletor de conta, formulários de ação).
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Helpers de interface.
 */
class WPIG_Admin_UI {

	/** @var array|null */
	private static $accounts = null;

	/* ------------------------------------------------------------------ */
	/* Contas (leitura via API CORE)                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Contas conectadas, normalizadas.
	 *
	 * @param bool $fresh Ignora o memo.
	 * @return array[] Cada item: id, username, name, label, avatar_url, provider, connected, expires_at, last_sync, media_count_cached, is_default.
	 */
	public static function accounts( $fresh = false ) {
		if ( null !== self::$accounts && ! $fresh ) {
			return self::$accounts;
		}
		$list = array();
		if ( class_exists( 'WPIG_Repository' ) && method_exists( 'WPIG_Repository', 'get_accounts' ) ) {
			$raw = WPIG_Repository::get_accounts();
			foreach ( is_array( $raw ) ? $raw : array() as $key => $acc ) {
				if ( ! is_array( $acc ) ) {
					continue;
				}
				if ( empty( $acc['id'] ) && is_string( $key ) ) {
					$acc['id'] = $key;
				}
				if ( empty( $acc['id'] ) ) {
					continue;
				}
				$list[] = self::normalize_account( $acc );
			}
		} elseif ( class_exists( 'WPIG_Repository' ) ) {
			// Compatibilidade com 1.2 (uma única conta).
			$profile = WPIG_Repository::get_profile();
			if ( $profile ) {
				$status = WPIG_Repository::get_sync_status();
				$list[] = self::normalize_account(
					array(
						'id'                 => 'default',
						'username'           => $profile['username'],
						'name'               => $profile['name'],
						'avatar_url'         => $profile['avatar_url'],
						'provider'           => class_exists( 'WPIG_Token' ) ? WPIG_Token::get_provider() : '',
						'connected'          => WPIG_Repository::is_connected(),
						'last_sync'          => isset( $status['last_success'] ) ? $status['last_success'] : 0,
						'media_count_cached' => WPIG_Repository::count_media(),
						'is_default'         => true,
					)
				);
			}
		}
		self::$accounts = $list;
		return $list;
	}

	/**
	 * @param array $acc Conta crua.
	 * @return array
	 */
	private static function normalize_account( array $acc ) {
		return array(
			'id'                 => (string) $acc['id'],
			'username'           => isset( $acc['username'] ) ? (string) $acc['username'] : '',
			'name'               => isset( $acc['name'] ) ? (string) $acc['name'] : '',
			'label'              => isset( $acc['label'] ) ? (string) $acc['label'] : '',
			'avatar_url'         => isset( $acc['avatar_url'] ) ? (string) $acc['avatar_url'] : '',
			'provider'           => isset( $acc['provider'] ) ? (string) $acc['provider'] : '',
			'connected'          => ! empty( $acc['connected'] ),
			'expires_at'         => isset( $acc['expires_at'] ) ? (int) $acc['expires_at'] : 0,
			'last_sync'          => isset( $acc['last_sync'] ) ? (int) $acc['last_sync'] : 0,
			'media_count_cached' => isset( $acc['media_count_cached'] ) ? (int) $acc['media_count_cached'] : 0,
			'is_default'         => ! empty( $acc['is_default'] ),
		);
	}

	/**
	 * Conta pelo ID.
	 *
	 * @param string $id ID.
	 * @return array|null
	 */
	public static function account( $id ) {
		foreach ( self::accounts() as $acc ) {
			if ( $acc['id'] === (string) $id ) {
				return $acc;
			}
		}
		return null;
	}

	/**
	 * ID da conta padrão.
	 *
	 * @return string
	 */
	public static function default_account_id() {
		foreach ( self::accounts() as $acc ) {
			if ( $acc['is_default'] ) {
				return $acc['id'];
			}
		}
		$list = self::accounts();
		return $list ? $list[0]['id'] : '';
	}

	/**
	 * Conta escolhida na URL (?conta=) validada; padrão se ausente/inválida.
	 *
	 * @param string $param Nome do parâmetro.
	 * @return string
	 */
	public static function requested_account( $param = 'conta' ) {
		$raw = isset( $_GET[ $param ] ) ? sanitize_text_field( wp_unslash( $_GET[ $param ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $raw && self::account( $raw ) ) {
			return $raw;
		}
		return self::default_account_id();
	}

	/**
	 * Nome amigável: apelido, senão @usuário, senão nome.
	 *
	 * @param array $acc Conta.
	 * @return string
	 */
	public static function account_name( $acc ) {
		if ( ! is_array( $acc ) ) {
			return '';
		}
		if ( '' !== $acc['label'] ) {
			return $acc['label'] . ( '' !== $acc['username'] ? ' (@' . $acc['username'] . ')' : '' );
		}
		if ( '' !== $acc['username'] ) {
			return '@' . $acc['username'];
		}
		return '' !== $acc['name'] ? $acc['name'] : $acc['id'];
	}

	/**
	 * Detalhes técnicos da conta (sem o token).
	 *
	 * @param string $id ID.
	 * @return array
	 */
	public static function account_details( $id ) {
		$out = array(
			'obtained_at'        => 0,
			'last_refresh'       => 0,
			'last_refresh_error' => '',
			'ig_user_id'         => (string) $id,
			'provider'           => '',
		);
		if ( class_exists( 'WPIG_Accounts' ) && method_exists( 'WPIG_Accounts', 'get' ) ) {
			$raw = WPIG_Accounts::get( $id );
			if ( is_array( $raw ) ) {
				unset( $raw['token'] );
				$out = array_merge( $out, $raw );
			}
		}
		return $out;
	}

	/**
	 * Status de sincronização da conta.
	 *
	 * @param string $id ID.
	 * @return array
	 */
	public static function sync_status( $id ) {
		$status = class_exists( 'WPIG_Repository' ) ? WPIG_Repository::get_sync_status( $id ) : array();
		return array_merge(
			array(
				'last_run'       => 0,
				'last_success'   => 0,
				'last_error'     => '',
				'count'          => 0,
				'failures'       => 0,
				'pending_images' => 0,
				'image_errors'   => array(),
				'comments_error' => '',
			),
			is_array( $status ) ? $status : array()
		);
	}

	/* ------------------------------------------------------------------ */
	/* Estrutura da página                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Abre a página: cabeçalho com ícone, título, subtítulo, ações e abas.
	 *
	 * @param string $current Slug da página atual.
	 * @param array  $actions Botões do cabeçalho: label, url, primary.
	 * @param string $extra   Classe extra no contêiner.
	 */
	public static function open( $current, $actions = array(), $extra = '' ) {
		$pages = WPIG_Admin::pages();
		$page  = isset( $pages[ $current ] ) ? $pages[ $current ] : array( 'title' => '', 'subtitle' => '' );
		?>
		<div class="wrap wpig-admin <?php echo esc_attr( $extra ); ?>">
			<header class="wpig-admin__header">
				<div class="wpig-admin__head-row">
					<div class="wpig-admin__brand">
						<span class="wpig-admin__logo" aria-hidden="true"><?php echo self::icon( 'instagram', 20, '#fff' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
						<div>
							<h1 class="wpig-admin__title"><?php echo esc_html( $page['title'] ); ?></h1>
							<?php if ( '' !== $page['subtitle'] ) : ?>
								<p class="wpig-admin__subtitle"><?php echo esc_html( $page['subtitle'] ); ?></p>
							<?php endif; ?>
						</div>
					</div>
					<?php if ( $actions ) : ?>
						<div class="wpig-admin__actions">
							<?php foreach ( $actions as $action ) : ?>
								<a class="wpig-btn<?php echo ! empty( $action['primary'] ) ? ' wpig-btn--primary' : ''; ?>" href="<?php echo esc_url( $action['url'] ); ?>"<?php echo ! empty( $action['external'] ) ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>><?php echo esc_html( $action['label'] ); ?></a>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				</div>
				<nav class="wpig-admin__tabs" aria-label="<?php esc_attr_e( 'Seções do feed do Instagram', 'wp-instagram-feed' ); ?>">
					<?php foreach ( WPIG_Admin::visible_pages() as $slug => $tab ) : ?>
						<a href="<?php echo esc_url( WPIG_Admin::page_url( $slug ) ); ?>" class="wpig-admin__tab<?php echo $slug === $current ? ' is-current' : ''; ?>"<?php echo $slug === $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $tab['tab'] ); ?></a>
					<?php endforeach; ?>
				</nav>
			</header>
			<div class="wpig-admin__body">
				<hr class="wp-header-end">
				<?php
				$flash = WPIG_Admin::pop_flash();
				if ( $flash ) {
					self::alert( $flash['type'], esc_html( $flash['text'] ), true );
				}
	}

	/**
	 * Fecha a página.
	 */
	public static function close() {
		echo '</div></div>';
	}

	/**
	 * Alerta colorido.
	 *
	 * @param string $type    success|error|warning|info.
	 * @param string $html    Conteúdo JÁ escapado.
	 * @param bool   $live    role=status/alert.
	 */
	public static function alert( $type, $html, $live = false ) {
		$type = in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info';
		$role = $live ? ( 'error' === $type ? ' role="alert"' : ' role="status"' ) : '';
		echo '<div class="wpig-alert wpig-alert--' . esc_attr( $type ) . '"' . $role . '><div class="wpig-alert__text">' . $html . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $html escapado pelo chamador.
	}

	/**
	 * Abre um cartão com cabeçalho.
	 *
	 * @param string $title Título.
	 * @param string $desc  Descrição (opcional).
	 * @param string $id    ID HTML (opcional).
	 * @param string $head_extra HTML extra no cabeçalho (já escapado).
	 */
	public static function card_open( $title, $desc = '', $id = '', $head_extra = '' ) {
		echo '<section class="wpig-card"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>';
		if ( '' !== $title || '' !== $head_extra ) {
			echo '<div class="wpig-card__head"><div>';
			if ( '' !== $title ) {
				echo '<h2 class="wpig-card__title">' . esc_html( $title ) . '</h2>';
			}
			if ( '' !== $desc ) {
				echo '<p class="wpig-card__desc">' . esc_html( $desc ) . '</p>';
			}
			echo '</div>' . $head_extra . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '<div class="wpig-card__body">';
	}

	public static function card_close() {
		echo '</div></section>';
	}

	/**
	 * Formulário de ação (admin-post) com nonce.
	 *
	 * @param string $action  Ação sem prefixo.
	 * @param string $label   Rótulo do botão.
	 * @param string $class   Classes do botão.
	 * @param string $confirm Texto de confirmação (opcional).
	 * @param array  $hidden  Campos ocultos extras.
	 * @param string $extra   HTML extra antes do botão (já escapado).
	 */
	public static function action_form( $action, $label, $class = 'wpig-btn', $confirm = '', $hidden = array(), $extra = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpig-inline-form"' . ( '' !== $confirm ? ' data-wpig-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="' . esc_attr( 'wpig_' . $action ) . '">';
		wp_nonce_field( 'wpig_' . $action );
		foreach ( $hidden as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML interno escapado.
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * Seletor de conta (GET) que recarrega a página.
	 *
	 * @param string $page     Slug da página.
	 * @param string $selected Conta atual.
	 * @param array  $keep     Outros parâmetros a manter.
	 */
	public static function account_switcher( $page, $selected, $keep = array() ) {
		$accounts = self::accounts();
		if ( count( $accounts ) < 2 ) {
			return;
		}
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="wpig-switcher" data-wpig-autosubmit>';
		echo '<input type="hidden" name="page" value="' . esc_attr( $page ) . '">';
		foreach ( $keep as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<label class="wpig-field wpig-field--inline"><span>' . esc_html__( 'Conta', 'wp-instagram-feed' ) . '</span><select name="conta">';
		foreach ( $accounts as $acc ) {
			printf(
				'<option value="%s"%s>%s%s</option>',
				esc_attr( $acc['id'] ),
				selected( $acc['id'], $selected, false ),
				esc_html( self::account_name( $acc ) ),
				$acc['is_default'] ? ' ★' : ''
			);
		}
		echo '</select></label>';
		echo '<noscript><button type="submit" class="wpig-btn wpig-btn--sm">' . esc_html__( 'Trocar', 'wp-instagram-feed' ) . '</button></noscript>';
		echo '</form>';
	}

	/**
	 * Avatar da conta (imagem ou inicial).
	 *
	 * @param array $acc  Conta.
	 * @param int   $size Tamanho.
	 * @return string HTML.
	 */
	public static function avatar( $acc, $size = 40 ) {
		$size = (int) $size;
		if ( ! empty( $acc['avatar_url'] ) ) {
			return '<img class="wpig-avatar" src="' . esc_url( $acc['avatar_url'] ) . '" alt="" width="' . $size . '" height="' . $size . '" loading="lazy">';
		}
		$base = '' !== $acc['username'] ? $acc['username'] : $acc['name'];
		$ini  = preg_match( '/^./su', (string) $base, $m ) ? $m[0] : '?';
		$ini  = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $ini, 'UTF-8' ) : strtoupper( $ini );
		return '<span class="wpig-avatar wpig-avatar--empty" style="width:' . $size . 'px;height:' . $size . 'px" aria-hidden="true">' . esc_html( $ini ) . '</span>';
	}

	/**
	 * Data e hora + tempo relativo.
	 *
	 * @param int $timestamp Unix.
	 * @return string
	 */
	public static function format_time( $timestamp ) {
		$timestamp = (int) $timestamp;
		if ( ! $timestamp ) {
			return '—';
		}
		$date = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
		$diff = human_time_diff( $timestamp, time() );
		/* translators: 1: data, 2: tempo relativo */
		return sprintf( $timestamp <= time() ? __( '%1$s (há %2$s)', 'wp-instagram-feed' ) : __( '%1$s (em %2$s)', 'wp-instagram-feed' ), $date, $diff );
	}

	/**
	 * Bloco "Situação dos agendamentos" (tabela, alerta de atraso com o comando do cron
	 * e botão "Executar tarefas agendadas agora").
	 *
	 * @param string $back    Página de retorno do botão.
	 * @param bool   $compact Versão resumida (sem a tabela completa quando tudo está OK).
	 */
	public static function cron_status( $back, $compact = false ) {
		if ( ! class_exists( 'WPIG_Cron' ) ) {
			return;
		}
		$rows   = WPIG_Cron::status_rows();
		$late   = WPIG_Cron::is_late( $rows );
		$manage = WPIG_Admin::can( WPIG_Admin::CAP_MANAGE );
		$fmt    = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$chips  = array(
			'ok'   => array( 'green', __( 'OK', 'wp-instagram-feed' ) ),
			'late' => array( 'red', __( 'Atrasado', 'wp-instagram-feed' ) ),
			'off'  => array( 'blue', __( 'Desligado', 'wp-instagram-feed' ) ),
			'none' => array( 'orange', __( 'Não agendado', 'wp-instagram-feed' ) ),
		);

		echo '<div class="wpig-cronstatus' . ( $compact ? ' wpig-cronstatus--compact' : '' ) . '">';
		$mode = WPIG_Cron::mode();
		if ( $late ) {
			if ( WPIG_Cron::MODE_VISITS === $mode ) {
				$explain = __( 'Modo atual: “Automático pelas visitas”. As tarefas vencidas rodam quando alguém abre uma página com feed ou o painel do plugin; com poucas visitas elas podem demorar. Use “Executar tarefas agendadas agora” para atualizar já.', 'wp-instagram-feed' );
			} elseif ( WPIG_Cron::MODE_ADMIN === $mode ) {
				$explain = __( 'Modo atual: “Ao acessar o painel”. As tarefas vencidas só rodam quando alguém com acesso ao plugin abre o wp-admin. Use “Executar tarefas agendadas agora” ou troque para “Automático pelas visitas” em Configurações → Atualização automática.', 'wp-instagram-feed' );
			} else {
				$explain = __( 'Modo atual: “Cron do servidor”, mas o servidor não está chamando o WordPress (DISABLE_WP_CRON está ativo e o wp-cron.php não pode ser chamado de fora por causa do login do site). Use “Executar tarefas agendadas agora” ou troque para “Automático pelas visitas” em Configurações → Atualização automática.', 'wp-instagram-feed' );
			}
			$msg = '<p><strong>' . esc_html__( 'As atualizações automáticas estão atrasadas.', 'wp-instagram-feed' ) . '</strong> ' . esc_html( $explain ) . '</p>';
			if ( WPIG_Cron::MODE_SERVER === $mode ) {
				if ( $manage ) {
					$msg .= self::cron_command_html( 'wpig-cron-cmd-' . sanitize_key( $back ) );
				} else {
					$msg .= '<p>' . esc_html__( 'Avise o administrador: o comando para a equipe de infraestrutura está em Instagram → Configurações → Atualização automática.', 'wp-instagram-feed' ) . '</p>';
				}
			} elseif ( $manage ) {
				$msg .= self::cron_command_details( 'wpig-cron-cmd-' . sanitize_key( $back ) );
			}
			self::alert( 'warning', $msg );
		}

		if ( ! $compact || $late ) {
			echo '<div class="wpig-tablewrap"><table class="wpig-table wpig-table--cron"><thead><tr>';
			foreach ( array( __( 'Tarefa', 'wp-instagram-feed' ), __( 'Frequência', 'wp-instagram-feed' ), __( 'Última execução', 'wp-instagram-feed' ), __( 'Próxima execução', 'wp-instagram-feed' ), __( 'Situação', 'wp-instagram-feed' ) ) as $th ) {
				echo '<th scope="col">' . esc_html( $th ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $rows as $row ) {
				$chip = $chips[ $row['status'] ];
				printf(
					'<tr><th scope="row">%s</th><td>%s</td><td>%s</td><td>%s</td><td><span class="wpig-chip wpig-chip--%s">%s</span></td></tr>',
					esc_html( $row['label'] ),
					esc_html( $row['frequency'] ),
					esc_html( $row['last'] ? wp_date( $fmt, $row['last'] ) : __( 'nunca', 'wp-instagram-feed' ) ),
					esc_html( $row['next'] ? wp_date( $fmt, $row['next'] ) : '—' ),
					esc_attr( $chip[0] ),
					esc_html( $chip[1] )
				);
			}
			echo '</tbody></table></div>';
		} else {
			$sync = $rows[0];
			echo '<p class="wpig-muted">' . esc_html(
				sprintf(
					/* translators: 1: frequência, 2: última execução, 3: próxima execução */
					__( 'Atualização automática: %1$s · última %2$s · próxima %3$s.', 'wp-instagram-feed' ),
					function_exists( 'mb_strtolower' ) ? mb_strtolower( $sync['frequency'] ) : strtolower( $sync['frequency'] ),
					$sync['last'] ? wp_date( $fmt, $sync['last'] ) : __( 'nunca', 'wp-instagram-feed' ),
					$sync['next'] ? wp_date( $fmt, $sync['next'] ) : '—'
				)
			) . '</p>';
		}

		self::action_form(
			'run_cron_now',
			__( 'Executar tarefas agendadas agora', 'wp-instagram-feed' ),
			'wpig-btn',
			'',
			array( 'back' => $back )
		);
		echo '</div>';
	}

	/**
	 * Comando de crontab recolhido em "Para a equipe de infraestrutura (opcional)".
	 *
	 * @param string $id ID do campo.
	 * @return string HTML escapado.
	 */
	public static function cron_command_details( $id ) {
		return '<details class="wpig-details"><summary>' . esc_html__( 'Para a equipe de infraestrutura (opcional)', 'wp-instagram-feed' ) . '</summary>'
			. '<p>' . esc_html__( 'Não é necessário no modo “Automático pelas visitas”. Se quiserem horários pontuais, configurem o cron abaixo e mudem o modo para “Cron do servidor”.', 'wp-instagram-feed' ) . '</p>'
			. self::cron_command_html( $id ) . '</details>';
	}

	/**
	 * Comando de crontab (WP-CLI) com botão copiar.
	 *
	 * @param string $id ID do campo.
	 * @return string HTML escapado.
	 */
	public static function cron_command_html( $id ) {
		$html  = '<p>' . esc_html__( 'Peça à equipe de infraestrutura para adicionar ao crontab do servidor web (usuário do PHP, ex.: www-data):', 'wp-instagram-feed' ) . '</p>';
		$html .= '<div class="wpig-codebox"><input type="text" readonly id="' . esc_attr( $id ) . '" class="wpig-codebox__input" value="' . esc_attr( WPIG_Cron::crontab_line() ) . '" aria-label="' . esc_attr__( 'Comando do cron', 'wp-instagram-feed' ) . '">';
		$html .= '<button type="button" class="wpig-btn" data-wpig-copy="#' . esc_attr( $id ) . '">' . self::icon( 'copy', 16 ) . '<span data-wpig-copy-label>' . esc_html__( 'Copiar', 'wp-instagram-feed' ) . '</span></button></div>';
		if ( is_multisite() ) {
			$html .= '<p class="wpig-small">' . esc_html__( 'Multisite: é preciso uma linha por site que usa o plugin (troque o --url), ou uma linha para a rede inteira:', 'wp-instagram-feed' ) . '</p>';
			$html .= '<p><code class="wpig-code">' . esc_html( WPIG_Cron::crontab_network_line() ) . '</code></p>';
		}
		return $html;
	}

	/**
	 * Tempo relativo curto ("há 2 horas").
	 *
	 * @param int $timestamp Unix.
	 * @return string
	 */
	public static function ago( $timestamp ) {
		$timestamp = (int) $timestamp;
		if ( ! $timestamp ) {
			return __( 'nunca', 'wp-instagram-feed' );
		}
		/* translators: %s: intervalo */
		return sprintf( __( 'há %s', 'wp-instagram-feed' ), human_time_diff( $timestamp, time() ) );
	}

	/**
	 * Ícone SVG de interface (markup fixo).
	 *
	 * @param string $name  Nome.
	 * @param int    $size  Tamanho.
	 * @param string $color Cor do traço.
	 * @return string
	 */
	public static function icon( $name, $size = 16, $color = 'currentColor' ) {
		$paths = array(
			'instagram' => '<rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="0.8" fill="currentColor"/>',
			'star'      => '<path d="M12 3l2.8 5.7 6.2.9-4.5 4.4 1 6.2L12 17.3 6.5 20.2l1-6.2L3 9.6l6.2-.9z"/>',
			'help'      => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.7.3-1 .9-1 1.7v.5"/><path d="M12 17h.01"/>',
			'copy'      => '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h8"/>',
			'eye'       => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
			'eye-off'   => '<path d="M3 3l18 18"/><path d="M10.6 5.1A10 10 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3.2 4.1M6.1 6.1C3.6 7.8 2 12 2 12s3.5 7 10 7a9.7 9.7 0 0 0 4.2-.9"/>',
			'refresh'   => '<path d="M20 11a8 8 0 0 0-14.3-4.9L4 8"/><path d="M4 3v5h5"/><path d="M4 13a8 8 0 0 0 14.3 4.9L20 16"/><path d="M20 21v-5h-5"/>',
			'lock'      => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
			'shield'    => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/><path d="M9 12l2 2 4-4"/>',
			'desktop'   => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
			'phone'     => '<rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/>',
		);
		if ( ! isset( $paths[ $name ] ) ) {
			return '';
		}
		$size = (int) $size;
		return '<svg class="wpig-ico" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="' . esc_attr( $color ) . '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths[ $name ] . '</svg>';
	}

	/**
	 * Texto de ajuda contextual (ícone "?" + explicação).
	 *
	 * @param string $text Texto simples.
	 * @return string HTML.
	 */
	public static function help( $text ) {
		return '<p class="wpig-help">' . self::icon( 'help', 14 ) . '<span>' . esc_html( $text ) . '</span></p>';
	}

	/**
	 * Tipo de conexão em linguagem simples.
	 *
	 * @param string $provider facebook|instagram.
	 * @return string
	 */
	public static function provider_label( $provider ) {
		return 'instagram' === $provider
			? __( 'Login do Instagram', 'wp-instagram-feed' )
			: __( 'Graph do Facebook', 'wp-instagram-feed' );
	}
}
