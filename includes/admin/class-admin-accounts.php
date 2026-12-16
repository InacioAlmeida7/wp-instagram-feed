<?php
/**
 * Página "Contas" (slug wp-instagram-feed): lista, adicionar (com descoberta), remover,
 * conta padrão, apelido, renovação, OAuth e status do agendamento.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Contas do Instagram (capability wpig_manage).
 */
class WPIG_Admin_Accounts {

	const DISCOVERY_TTL = 900; // 15 minutos.

	/**
	 * @return string
	 */
	private static function discovery_key() {
		return 'wpig_discovery_' . get_current_user_id();
	}

	/**
	 * Descoberta pendente (várias contas encontradas para o token colado).
	 *
	 * @return array|null ['provider','token'(criptografado),'accounts'=>[...]]
	 */
	private static function pending_discovery() {
		$data = get_transient( self::discovery_key() );
		return is_array( $data ) && ! empty( $data['accounts'] ) ? $data : null;
	}

	/* ------------------------------------------------------------------ */
	/* Ações                                                               */
	/* ------------------------------------------------------------------ */

	public static function action_oauth_start() {
		$url = WPIG_Token::begin_oauth();
		if ( is_wp_error( $url ) ) {
			WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'error', $url->get_error_message() );
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- domínio externo do Instagram.
		exit;
	}

	/**
	 * Primeiro passo de "Adicionar conta": valida o token e descobre as contas.
	 */
	public static function action_discover() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verificado em WPIG_Admin::dispatch_action().
		$token    = isset( $_POST['wpig_token'] ) ? trim( (string) wp_unslash( $_POST['wpig_token'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validado por WPIG_Accounts.
		$provider = isset( $_POST['wpig_provider'] ) && 'instagram' === sanitize_key( wp_unslash( $_POST['wpig_provider'] ) ) ? 'instagram' : 'facebook';
		$ig_id    = isset( $_POST['wpig_user_id'] ) ? preg_replace( '/\D+/', '', sanitize_text_field( wp_unslash( $_POST['wpig_user_id'] ) ) ) : '';
		// phpcs:enable

		if ( '' === $token ) {
			WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'error', __( 'Cole o token de acesso antes de continuar.', 'wp-instagram-feed' ) );
		}

		if ( 'instagram' === $provider || '' !== $ig_id ) {
			self::add_and_redirect( $provider, $token, array( $ig_id ) );
		}

		$found = WPIG_Accounts::discover( $provider, $token );
		if ( is_wp_error( $found ) ) {
			if ( '' !== WPIG_Accounts::error_kind( $found ) ) {
				self::error_redirect( $found );
			}
			WPIG_Admin::redirect(
				WPIG_Admin::PAGE_ACCOUNTS,
				'error',
				$found->get_error_message() . ' ' . __( 'Se o token estiver correto, informe o ID numérico da conta do Instagram no campo opcional e tente de novo.', 'wp-instagram-feed' )
			);
		}
		$found = is_array( $found ) ? array_values( $found ) : array();

		if ( empty( $found ) ) {
			WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'error', __( 'O token é válido, mas nenhuma conta do Instagram foi encontrada pelas Páginas do Facebook. Informe o ID numérico da conta no campo opcional e tente de novo.', 'wp-instagram-feed' ) );
		}
		if ( 1 === count( $found ) ) {
			self::add_and_redirect( $provider, $token, array( (string) $found[0]['id'] ) );
		}

		set_transient(
			self::discovery_key(),
			array(
				'provider' => $provider,
				'token'    => WPIG_Crypto::encrypt( $token ),
				'accounts' => $found,
			),
			self::DISCOVERY_TTL
		);
		WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'info', __( 'Encontramos mais de uma conta do Instagram para este token. Marque quais devem ser adicionadas.', 'wp-instagram-feed' ), array( 'escolher' => 1 ) );
	}

	/**
	 * Segundo passo: adiciona as contas escolhidas.
	 */
	public static function action_add_accounts() {
		$pending = self::pending_discovery();
		if ( ! $pending ) {
			WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'error', __( 'A escolha expirou. Clique em “Procurar contas novas” de novo.', 'wp-instagram-feed' ) );
		}
		$allowed = array();
		foreach ( $pending['accounts'] as $acc ) {
			$allowed[ (string) $acc['id'] ] = true;
		}
		$chosen = isset( $_POST['wpig_accounts'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['wpig_accounts'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$chosen = array_values( array_filter( $chosen, function ( $id ) use ( $allowed ) {
			return isset( $allowed[ $id ] );
		} ) );
		if ( empty( $chosen ) ) {
			WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'error', __( 'Marque pelo menos uma conta.', 'wp-instagram-feed' ), array( 'escolher' => 1 ) );
		}
		$token = ! empty( $pending['system'] ) ? WPIG_Accounts::get_system_token() : WPIG_Crypto::decrypt( $pending['token'] );
		delete_transient( self::discovery_key() );
		if ( ! is_string( $token ) || '' === $token ) {
			WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'error', __( 'Não foi possível recuperar o token. Cole-o novamente.', 'wp-instagram-feed' ) );
		}
		self::add_and_redirect( $pending['provider'], $token, $chosen );
	}

	/**
	 * "Procurar contas novas" com o token do sistema já salvo.
	 */
	public static function action_scan_accounts() {
		$token = WPIG_Accounts::get_system_token();
		if ( '' === $token ) {
			WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'error', __( 'Ainda não há um token da Meta salvo. Cole o token do usuário do sistema no cartão “Conexão com a Meta”.', 'wp-instagram-feed' ), array( 'ajuda' => 'token' ) );
		}
		$found = WPIG_Accounts::discover( 'facebook', $token );
		if ( is_wp_error( $found ) ) {
			WPIG_Accounts::mark_system_token_error( $found );
			self::error_redirect( $found );
		}
		WPIG_Accounts::check_system_token_ok();
		self::show_scan_results( $found );
	}

	/**
	 * "Trocar token": valida, salva como token do sistema, atualiza as contas já conectadas
	 * que o novo token alcança e mostra as contas encontradas.
	 */
	public static function action_save_system_token() {
		$token = isset( $_POST['wpig_token'] ) ? (string) wp_unslash( $_POST['wpig_token'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validado por clean_token().
		$token = WPIG_Accounts::clean_token( $token );
		if ( is_wp_error( $token ) ) {
			WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'error', __( 'O texto colado não parece um token. Copie o token inteiro (começa normalmente com “EAA”) e tente de novo.', 'wp-instagram-feed' ), array( 'ajuda' => 'token' ) );
		}
		$found = WPIG_Accounts::discover( 'facebook', $token );
		if ( is_wp_error( $found ) ) {
			self::error_redirect( $found );
		}
		WPIG_Accounts::save_system_token( $token );
		WPIG_Accounts::check_system_token();

		$updated = 0;
		foreach ( $found as $acc ) {
			$current = WPIG_Accounts::get( $acc['id'] );
			if ( $current && 'facebook' === $current['provider'] ) {
				WPIG_Accounts::update(
					$acc['id'],
					array(
						'token'              => $token,
						'obtained_at'        => time(),
						'last_refresh_error' => '',
					)
				);
				++$updated;
			}
		}
		$msg = __( 'Token da Meta salvo.', 'wp-instagram-feed' );
		if ( $updated ) {
			/* translators: %d: número de contas */
			$msg .= ' ' . sprintf( _n( '%d conta já conectada passou a usar o novo token.', '%d contas já conectadas passaram a usar o novo token.', $updated, 'wp-instagram-feed' ), $updated );
		}
		self::show_scan_results( $found, $msg );
	}

	/**
	 * Confere o token do sistema e volta.
	 */
	public static function action_check_system_token() {
		$result = WPIG_Accounts::check_system_token();
		if ( is_wp_error( $result ) ) {
			self::error_redirect( $result );
		}
		WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'success', __( 'O token da Meta está funcionando.', 'wp-instagram-feed' ) );
	}

	/**
	 * Redireciona com a mensagem amigável do erro (e link para a ajuda se for problema de token).
	 *
	 * @param WP_Error $error Erro.
	 */
	private static function error_redirect( WP_Error $error ) {
		$kind = WPIG_Accounts::error_kind( $error );
		$args = array();
		if ( 'token' === $kind ) {
			$args['ajuda'] = 'token';
		} elseif ( '' !== $kind ) {
			$args['assistente'] = 1;
		}
		WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'error', WPIG_Accounts::friendly_error( $error ), $args );
	}

	/**
	 * Guarda a lista encontrada (sem token: usa o token do sistema) e mostra a escolha.
	 *
	 * @param array  $found  Resultado de discover().
	 * @param string $prefix Mensagem anterior.
	 */
	private static function show_scan_results( $found, $prefix = '' ) {
		$found = is_array( $found ) ? array_values( $found ) : array();
		$new   = 0;
		foreach ( $found as $acc ) {
			$new += empty( $acc['exists'] ) ? 1 : 0;
		}
		$prefix = '' !== $prefix ? $prefix . ' ' : '';

		if ( empty( $found ) || 0 === $new ) {
			if ( $found ) {
				set_transient(
					self::discovery_key(),
					array(
						'provider' => 'facebook',
						'system'   => true,
						'token'    => '',
						'accounts' => $found,
					),
					self::DISCOVERY_TTL
				);
			}
			WPIG_Admin::redirect(
				WPIG_Admin::PAGE_ACCOUNTS,
				'info',
				$prefix . __( 'Nenhuma conta nova foi encontrada. Se a conta que você quer ainda não aparece, siga o passo a passo “Como conectar uma nova conta” abaixo: a conta precisa ser Profissional, estar ligada a uma Página do Facebook e ter sido atribuída (junto com a Página) ao usuário do sistema wp-instagram-feed-system.', 'wp-instagram-feed' ),
				$found ? array(
					'escolher'   => 1,
					'assistente' => 1,
				) : array( 'assistente' => 1 )
			);
		}

		set_transient(
			self::discovery_key(),
			array(
				'provider' => 'facebook',
				'system'   => true,
				'token'    => '',
				'accounts' => $found,
			),
			self::DISCOVERY_TTL
		);
		WPIG_Admin::redirect(
			WPIG_Admin::PAGE_ACCOUNTS,
			'info',
			/* translators: %d: número de contas novas */
			$prefix . sprintf( _n( 'Encontramos %d conta nova. Marque e clique em “Adicionar selecionadas”.', 'Encontramos %d contas novas. Marque as que devem ser adicionadas e clique em “Adicionar selecionadas”.', $new, 'wp-instagram-feed' ), $new ),
			array( 'escolher' => 1 )
		);
	}

	public static function action_cancel_discovery() {
		delete_transient( self::discovery_key() );
		WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'info', __( 'Adição de contas cancelada.', 'wp-instagram-feed' ) );
	}

	/**
	 * Adiciona contas, faz a primeira sincronização e redireciona.
	 *
	 * @param string   $provider facebook|instagram.
	 * @param string   $token    Token em texto puro.
	 * @param string[] $ids      IDs ('' = descobrir/instagram).
	 */
	private static function add_and_redirect( $provider, $token, array $ids ) {
		$added      = array();
		$errors     = array();
		$last_error = null;
		$had_any    = count( WPIG_Accounts::ids() ) > 0;
		foreach ( $ids as $id ) {
			$result = WPIG_Accounts::add_from_token( $provider, $token, (string) $id );
			if ( is_wp_error( $result ) ) {
				if ( 'wpig_multiple_accounts' === $result->get_error_code() ) {
					$data = $result->get_error_data();
					if ( is_array( $data ) && ! empty( $data['accounts'] ) ) {
						set_transient(
							self::discovery_key(),
							array(
								'provider' => $provider,
								'token'    => WPIG_Crypto::encrypt( $token ),
								'accounts' => array_values( $data['accounts'] ),
							),
							self::DISCOVERY_TTL
						);
						WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'info', __( 'Encontramos mais de uma conta do Instagram para este token. Marque quais devem ser adicionadas.', 'wp-instagram-feed' ), array( 'escolher' => 1 ) );
					}
				}
				$errors[]   = WPIG_Accounts::friendly_error( $result );
				$last_error = $result;
				continue;
			}
			$added[] = (string) $result;
		}

		if ( empty( $added ) ) {
			if ( $last_error && 1 === count( array_unique( $errors ) ) ) {
				self::error_redirect( $last_error );
			}
			WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'error', implode( ' ', array_unique( $errors ) ) );
		}

		$names = array();
		foreach ( $added as $id ) {
			$acc     = WPIG_Accounts::get( $id );
			$names[] = $acc && '' !== $acc['username'] ? '@' . $acc['username'] : $id;
		}
		$msg = sprintf(
			/* translators: %s: lista de contas */
			_n( 'Conta %s conectada com sucesso.', 'Contas %s conectadas com sucesso.', count( $names ), 'wp-instagram-feed' ),
			implode( ', ', $names )
		);
		$msg .= ' ' . self::after_add( $added );
		if ( ! $had_any ) {
			$msg .= ' ' . __( 'A primeira conta foi definida como padrão.', 'wp-instagram-feed' );
		}
		if ( $errors ) {
			/* translators: %s: erros */
			$msg .= ' ' . sprintf( __( 'Algumas contas não foram adicionadas: %s', 'wp-instagram-feed' ), implode( ' ', array_unique( $errors ) ) );
		}
		WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, $errors ? 'warning' : 'success', $msg );
	}

	/**
	 * Agenda os crons e faz a primeira sincronização das contas adicionadas.
	 *
	 * @param string[] $ids IDs.
	 * @return string Resumo.
	 */
	public static function after_add( array $ids ) {
		if ( class_exists( 'WPIG_Cron' ) ) {
			WPIG_Cron::schedule();
		}
		$parts = array();
		foreach ( array_filter( $ids ) as $id ) {
			$result = WPIG_Sync::run( true, $id );
			if ( ! is_wp_error( $result ) && class_exists( 'WPIG_Stories' ) ) {
				WPIG_Stories::sync( $id );
			}
			if ( is_wp_error( $result ) ) {
				/* translators: %s: erro */
				$parts[] = sprintf( __( 'A primeira atualização falhou: %s', 'wp-instagram-feed' ), $result->get_error_message() );
			} else {
				$parts[] = self::sync_summary( $id );
			}
		}
		return implode( ' ', $parts );
	}

	/**
	 * Resumo do último sync da conta.
	 *
	 * @param string $id ID.
	 * @return string
	 */
	public static function sync_summary( $id ) {
		$status = WPIG_Admin_UI::sync_status( $id );
		$count  = (int) $status['count'];
		/* translators: %d: número de publicações */
		$msg = sprintf( _n( 'Atualização concluída: %d publicação disponível.', 'Atualização concluída: %d publicações disponíveis.', $count, 'wp-instagram-feed' ), $count );
		if ( ! empty( $status['pending_images'] ) ) {
			/* translators: %d: número de imagens */
			$msg .= ' ' . sprintf( __( '%d imagem(ns) ainda serão processadas em segundo plano.', 'wp-instagram-feed' ), (int) $status['pending_images'] );
		}
		return $msg;
	}

	/**
	 * ID da conta enviada no POST (validado).
	 *
	 * @return string
	 */
	private static function posted_account() {
		$id = isset( $_POST['account'] ) ? sanitize_text_field( wp_unslash( $_POST['account'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $id || ! WPIG_Accounts::exists( $id ) ) {
			WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'error', __( 'Conta não encontrada.', 'wp-instagram-feed' ) );
		}
		return $id;
	}

	public static function action_remove_account() {
		$id   = self::posted_account();
		$acc  = WPIG_Accounts::get( $id );
		$name = $acc && '' !== $acc['username'] ? '@' . $acc['username'] : $id;
		WPIG_Accounts::remove( $id );
		/* translators: %s: conta */
		WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'success', sprintf( __( 'Conta %s removida. As publicações e imagens salvas dela foram apagadas. Feeds que usavam esta conta passam a mostrar a conta padrão somente se não indicarem a conta no código.', 'wp-instagram-feed' ), $name ) );
	}

	public static function action_set_default() {
		$id = self::posted_account();
		WPIG_Accounts::set_default( $id );
		WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'success', __( 'Conta padrão alterada. Todos os feeds sem conta indicada passam a usar esta conta.', 'wp-instagram-feed' ) );
	}

	public static function action_update_account() {
		$id    = self::posted_account();
		$label = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		WPIG_Accounts::update( $id, array( 'label' => substr( $label, 0, 60 ) ) );
		WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'success', __( 'Apelido salvo.', 'wp-instagram-feed' ) );
	}

	public static function action_refresh_token() {
		$id     = self::posted_account();
		$result = WPIG_Accounts::maybe_refresh( $id, true );
		if ( is_wp_error( $result ) ) {
			WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'error', $result->get_error_message() );
		}
		if ( false === $result ) {
			WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'info', __( 'Este token não precisa (ou ainda não pode) ser renovado. O Instagram só permite renovar tokens emitidos há mais de 24 horas.', 'wp-instagram-feed' ) );
		}
		WPIG_Admin::redirect( WPIG_Admin::PAGE_ACCOUNTS, 'success', __( 'Token renovado com sucesso.', 'wp-instagram-feed' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Página                                                              */
	/* ------------------------------------------------------------------ */

	public static function render() {
		$accounts = WPIG_Admin_UI::accounts();
		WPIG_Admin_UI::open(
			WPIG_Admin::PAGE_ACCOUNTS,
			array(
				array(
					'label'   => __( 'Adicionar conta', 'wp-instagram-feed' ),
					'url'     => '#wpig-meta',
					'primary' => true,
				),
			)
		);

		foreach ( WPIG_Admin::get_problems() as $problem ) {
			WPIG_Admin_UI::alert( $problem['type'], esc_html( $problem['text'] ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só exibição.
		if ( isset( $_GET['ajuda'] ) && 'token' === sanitize_key( wp_unslash( $_GET['ajuda'] ) ) ) {
			WPIG_Admin_UI::alert( 'warning', esc_html__( 'Como gerar um novo token do usuário do sistema:', 'wp-instagram-feed' ) . ' <a href="' . esc_url( WPIG_Admin::page_url( WPIG_Admin::PAGE_HELP ) . '#tecnico' ) . '">' . esc_html__( 'abrir a seção técnica da Ajuda', 'wp-instagram-feed' ) . '</a>.' );
		}

		$pending = self::pending_discovery();
		if ( $pending ) {
			self::render_discovery( $pending );
		}

		self::render_meta( $accounts );
		self::render_wizard( $accounts );
		self::render_list( $accounts );
		echo '<div class="wpig-admin__row">';
		echo '<div class="wpig-admin__main">';
		self::render_add();
		echo '</div><div class="wpig-admin__side">';
		self::render_cron( $accounts );
		self::render_oauth();
		echo '</div></div>';

		WPIG_Admin_UI::close();
	}

	/**
	 * Escolha das contas encontradas.
	 *
	 * @param array $pending Descoberta pendente.
	 */
	private static function render_discovery( $pending ) {
		$system = ! empty( $pending['system'] );
		WPIG_Admin_UI::card_open(
			__( 'Contas encontradas', 'wp-instagram-feed' ),
			$system
				? __( 'Contas do Instagram que o token da Meta alcança. Marque as novas que o site deve usar.', 'wp-instagram-feed' )
				: __( 'O token dá acesso a várias contas do Instagram. Marque as que o site deve usar.', 'wp-instagram-feed' ),
			'wpig-discovery'
		);
		ob_start();
		echo '<ul class="wpig-checklist">';
		foreach ( $pending['accounts'] as $acc ) {
			$id     = (string) $acc['id'];
			$exists = ! empty( $acc['exists'] ) || WPIG_Accounts::exists( $id );
			$avatar = WPIG_Admin_UI::avatar(
				array(
					'avatar_url' => isset( $acc['avatar'] ) ? (string) $acc['avatar'] : '',
					'username'   => (string) $acc['username'],
					'name'       => isset( $acc['name'] ) ? (string) $acc['name'] : '',
				),
				32
			);
			printf(
				'<li><label class="wpig-acc"><input type="checkbox" name="wpig_accounts[]" value="%1$s"%2$s> %3$s<span><strong>@%4$s</strong> <span class="wpig-muted">%5$s</span> %6$s</span></label></li>',
				esc_attr( $id ),
				checked( ! $exists, true, false ),
				$avatar, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado em avatar().
				esc_html( (string) $acc['username'] ),
				esc_html( trim( ( isset( $acc['name'] ) ? $acc['name'] : '' ) . ( ! empty( $acc['page'] ) ? ' · ' . sprintf( /* translators: %s: página do Facebook */ __( 'Página: %s', 'wp-instagram-feed' ), $acc['page'] ) : '' ) ) ),
				$exists
					? '<span class="wpig-chip wpig-chip--blue">' . esc_html__( 'Já adicionada', 'wp-instagram-feed' ) . '</span>'
					: '<span class="wpig-chip wpig-chip--green">' . esc_html__( 'Nova', 'wp-instagram-feed' ) . '</span>'
			);
		}
		echo '</ul>';
		echo WPIG_Admin_UI::help( __( 'Contas já adicionadas vêm desmarcadas. Marcá-las apenas atualiza o token delas.', 'wp-instagram-feed' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$list = ob_get_clean();
		echo '<div class="wpig-actions">';
		WPIG_Admin_UI::action_form( 'add_accounts', __( 'Adicionar selecionadas', 'wp-instagram-feed' ), 'wpig-btn wpig-btn--primary', '', array(), $list );
		WPIG_Admin_UI::action_form( 'cancel_discovery', __( 'Fechar', 'wp-instagram-feed' ), 'wpig-btn wpig-btn--ghost' );
		echo '</div>';
		WPIG_Admin_UI::card_close();
	}

	/**
	 * Cartão "Conexão com a Meta" (token do sistema).
	 *
	 * @param array $accounts Contas.
	 */
	private static function render_meta( $accounts ) {
		$info = WPIG_Accounts::system_token_info();
		WPIG_Admin_UI::card_open( __( 'Conexão com a Meta', 'wp-instagram-feed' ), __( 'O token do usuário do sistema fica salvo (criptografado) e é usado para encontrar e conectar as contas do Instagram, sem precisar colá-lo de novo.', 'wp-instagram-feed' ), 'wpig-meta' );

		$token_field = '<label class="wpig-field"><span>' . esc_html__( 'Token do usuário do sistema', 'wp-instagram-feed' ) . '</span><textarea name="wpig_token" rows="3" class="wpig-mono" autocomplete="off" spellcheck="false" required></textarea></label>';

		if ( ! $info ) {
			echo '<p><span class="wpig-chip wpig-chip--orange">' . esc_html__( 'Nenhum token salvo', 'wp-instagram-feed' ) . '</span></p>';
			echo '<p>' . esc_html__( 'Cole aqui, uma única vez, o token do usuário do sistema wp-instagram-feed-system (fornecido pela equipe técnica). Depois disso, novas contas são conectadas só com o botão “Procurar contas novas”.', 'wp-instagram-feed' ) . '</p>';
			WPIG_Admin_UI::action_form( 'save_system_token', __( 'Salvar token e procurar contas', 'wp-instagram-feed' ), 'wpig-btn wpig-btn--primary', '', array(), $token_field );
			echo '<p class="wpig-small wpig-muted"><a href="' . esc_url( WPIG_Admin::page_url( WPIG_Admin::PAGE_HELP ) . '#tecnico' ) . '">' . esc_html__( 'Como gerar o token (seção técnica da Ajuda)', 'wp-instagram-feed' ) . '</a></p>';
			WPIG_Admin_UI::card_close();
			return;
		}

		$valid = $info['valid'] && $info['readable'];
		echo '<dl class="wpig-dl">';
		echo '<dt>' . esc_html__( 'Situação', 'wp-instagram-feed' ) . '</dt><dd>';
		echo $valid
			? '<span class="wpig-chip wpig-chip--green">' . esc_html__( 'Token válido', 'wp-instagram-feed' ) . '</span>'
			: '<span class="wpig-chip wpig-chip--red">' . esc_html( $info['readable'] ? __( 'Token inválido', 'wp-instagram-feed' ) : __( 'Token ilegível (as chaves do wp-config mudaram)', 'wp-instagram-feed' ) ) . '</span>';
		if ( '' !== (string) $info['error'] ) {
			echo '<br><span class="wpig-small wpig-error">' . esc_html( (string) $info['error'] ) . '</span>';
		}
		echo '</dd>';
		echo '<dt>' . esc_html__( 'Validade', 'wp-instagram-feed' ) . '</dt><dd>' . esc_html( (int) $info['expires_at'] > 0 ? wp_date( get_option( 'date_format' ), (int) $info['expires_at'] ) : __( 'Não expira', 'wp-instagram-feed' ) ) . '</dd>';
		if ( WPIG_Token::has_app_credentials() ) {
			$required = array( 'instagram_basic', 'instagram_manage_comments', 'instagram_manage_insights', 'pages_show_list', 'pages_read_engagement' );
			$missing  = $info['scopes'] ? array_diff( $required, $info['scopes'] ) : array();
			echo '<dt>' . esc_html__( 'Permissões', 'wp-instagram-feed' ) . '</dt><dd>' . esc_html( $info['scopes'] ? implode( ', ', $info['scopes'] ) : '—' );
			if ( $missing ) {
				/* translators: %s: permissões */
				echo '<br><span class="wpig-small wpig-error">' . esc_html( sprintf( __( 'Faltam: %s. Gere um novo token com essas permissões.', 'wp-instagram-feed' ), implode( ', ', $missing ) ) ) . '</span>';
			}
			echo '</dd>';
		}
		echo '<dt>' . esc_html__( 'Última verificação', 'wp-instagram-feed' ) . '</dt><dd>' . esc_html( WPIG_Admin_UI::format_time( (int) $info['checked_at'] ) ) . '</dd>';
		echo '</dl>';

		echo '<div class="wpig-actions">';
		WPIG_Admin_UI::action_form( 'scan_accounts', __( 'Procurar contas novas', 'wp-instagram-feed' ), 'wpig-btn wpig-btn--primary' );
		WPIG_Admin_UI::action_form( 'check_system_token', __( 'Verificar agora', 'wp-instagram-feed' ), 'wpig-btn' );
		echo '</div>';

		echo '<details class="wpig-details"' . ( $valid ? '' : ' open' ) . '><summary>' . esc_html__( 'Trocar token', 'wp-instagram-feed' ) . '</summary>';
		echo '<p class="wpig-small">' . esc_html__( 'Cole o novo token do usuário do sistema. As contas já conectadas que ele alcança passam a usá-lo automaticamente.', 'wp-instagram-feed' ) . ' <a href="' . esc_url( WPIG_Admin::page_url( WPIG_Admin::PAGE_HELP ) . '#tecnico' ) . '">' . esc_html__( 'Como gerar o token', 'wp-instagram-feed' ) . '</a></p>';
		WPIG_Admin_UI::action_form( 'save_system_token', __( 'Salvar novo token', 'wp-instagram-feed' ), 'wpig-btn wpig-btn--primary', '', array(), $token_field );
		echo '</details>';
		WPIG_Admin_UI::card_close();
	}

	/**
	 * Assistente "Como conectar uma nova conta".
	 *
	 * @param array $accounts Contas.
	 */
	private static function render_wizard( $accounts ) {
		$open = empty( $accounts ) || isset( $_GET['assistente'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só exibição.
		$link = function ( $url, $text ) {
			return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text ) . '</a>';
		};
		WPIG_Admin_UI::card_open( '', '', 'wpig-assistente' );
		echo '<details class="wpig-details"' . ( $open ? ' open' : '' ) . '><summary><strong>' . esc_html__( 'Como conectar uma nova conta (passo a passo)', 'wp-instagram-feed' ) . '</strong></summary>';
		echo '<ol class="wpig-steps">';
		echo '<li><strong>' . esc_html__( 'Conta Profissional.', 'wp-instagram-feed' ) . '</strong> ' . esc_html__( 'No aplicativo do Instagram, abra o perfil → Configurações → Tipo de conta e ferramentas e confirme que é uma conta Profissional (Empresa ou Criador de conteúdo).', 'wp-instagram-feed' ) . '</li>';
		echo '<li><strong>' . esc_html__( 'Ligar à Página do Facebook.', 'wp-instagram-feed' ) . '</strong> ' . esc_html__( 'No Meta Business Suite, abra Configurações → Páginas → escolha a Página → Ativos conectados → Conectar → Conta do Instagram e faça login na conta.', 'wp-instagram-feed' ) . ' ' . $link( 'https://business.facebook.com/latest/settings/pages', __( 'Abrir Páginas no Business Suite', 'wp-instagram-feed' ) ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<li><strong>' . esc_html__( 'Dar acesso ao site.', 'wp-instagram-feed' ) . '</strong> ' . esc_html__( 'Ainda nas Configurações, abra Usuários do sistema → wp-instagram-feed-system → Atribuir ativos. Marque a Página e a conta do Instagram (acesso total ou pelo menos de conteúdo e comentários) e salve.', 'wp-instagram-feed' ) . ' ' . $link( 'https://business.facebook.com/latest/settings/system_users', __( 'Abrir Usuários do sistema', 'wp-instagram-feed' ) ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<li><strong>' . esc_html__( 'Procurar e adicionar.', 'wp-instagram-feed' ) . '</strong> ' . esc_html__( 'Volte a esta página, clique em “Procurar contas novas” no cartão “Conexão com a Meta”, marque a conta e clique em “Adicionar selecionadas”. Não é preciso gerar outro token.', 'wp-instagram-feed' ) . '</li>';
		echo '</ol>';
		echo '<p class="wpig-small wpig-muted">' . esc_html__( 'Se a conta ainda não aparecer, aguarde alguns minutos e procure de novo. Se aparecer um aviso de token inválido, peça à equipe técnica um novo token e use “Trocar token”.', 'wp-instagram-feed' ) . '</p>';
		echo '</details>';
		WPIG_Admin_UI::card_close();
	}

	/**
	 * Tabela de contas.
	 *
	 * @param array $accounts Contas.
	 */
	private static function render_list( $accounts ) {
		WPIG_Admin_UI::card_open( __( 'Contas conectadas', 'wp-instagram-feed' ), __( 'A conta padrão (★) é usada por todos os feeds que não indicam uma conta no código.', 'wp-instagram-feed' ) );

		if ( empty( $accounts ) ) {
			echo '<p class="wpig-empty">' . esc_html__( 'Nenhuma conta conectada ainda. Siga o passo a passo acima e use “Procurar contas novas”.', 'wp-instagram-feed' ) . '</p>';
			WPIG_Admin_UI::card_close();
			return;
		}

		echo '<div class="wpig-tablewrap"><table class="wpig-table">';
		echo '<thead><tr><th>' . esc_html__( 'Conta', 'wp-instagram-feed' ) . '</th><th>' . esc_html__( 'Conexão', 'wp-instagram-feed' ) . '</th><th>' . esc_html__( 'Validade do token', 'wp-instagram-feed' ) . '</th><th>' . esc_html__( 'Última atualização', 'wp-instagram-feed' ) . '</th><th class="wpig-num">' . esc_html__( 'Publicações', 'wp-instagram-feed' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Ações', 'wp-instagram-feed' ) . '</span></th></tr></thead><tbody>';

		foreach ( $accounts as $acc ) {
			$details = WPIG_Admin_UI::account_details( $acc['id'] );
			$status  = WPIG_Admin_UI::sync_status( $acc['id'] );
			$hidden  = array( 'account' => $acc['id'] );

			if ( (int) $acc['expires_at'] <= 0 ) {
				$validity = '<span class="wpig-chip wpig-chip--green">' . esc_html__( 'Não expira', 'wp-instagram-feed' ) . '</span>';
			} else {
				$days     = (int) floor( ( (int) $acc['expires_at'] - time() ) / DAY_IN_SECONDS );
				$class    = $days < 0 ? 'red' : ( $days < 7 ? 'orange' : 'green' );
				$validity = '<span class="wpig-chip wpig-chip--' . $class . '">' . esc_html(
					$days < 0
						? __( 'Expirado', 'wp-instagram-feed' )
						/* translators: %d: dias */
						: sprintf( _n( '%d dia', '%d dias', $days, 'wp-instagram-feed' ), $days )
				) . '</span><br><span class="wpig-small wpig-muted">' . esc_html( wp_date( get_option( 'date_format' ), (int) $acc['expires_at'] ) ) . '</span>';
			}

			echo '<tr' . ( $acc['connected'] ? '' : ' class="is-alert"' ) . '>';

			echo '<td><div class="wpig-acc">' . WPIG_Admin_UI::avatar( $acc, 40 ) . '<div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<strong>' . esc_html( '' !== $acc['label'] ? $acc['label'] : ( '' !== $acc['username'] ? '@' . $acc['username'] : $acc['id'] ) ) . '</strong>';
			if ( $acc['is_default'] ) {
				echo ' <span class="wpig-chip wpig-chip--blue" title="' . esc_attr__( 'Conta padrão', 'wp-instagram-feed' ) . '">★ ' . esc_html__( 'Padrão', 'wp-instagram-feed' ) . '</span>';
			}
			$sub = array();
			if ( '' !== $acc['label'] && '' !== $acc['username'] ) {
				$sub[] = '@' . $acc['username'];
			}
			if ( '' !== $acc['name'] ) {
				$sub[] = $acc['name'];
			}
			$sub[] = 'ID ' . $acc['id'];
			echo '<br><span class="wpig-small wpig-muted">' . esc_html( implode( ' · ', $sub ) ) . '</span>';
			echo '</div></div></td>';

			echo '<td>' . esc_html( WPIG_Admin_UI::provider_label( $acc['provider'] ) ) . '<br>';
			echo $acc['connected']
				? '<span class="wpig-status wpig-status--on">' . esc_html__( 'Conectada', 'wp-instagram-feed' ) . '</span>'
				: '<span class="wpig-status wpig-status--off">' . esc_html__( 'Desconectada', 'wp-instagram-feed' ) . '</span>';
			echo '</td>';

			echo '<td>' . $validity; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado acima.
			if ( '' !== (string) $details['last_refresh_error'] ) {
				echo '<br><span class="wpig-small wpig-error">' . esc_html( (string) $details['last_refresh_error'] ) . '</span>';
			}
			echo '</td>';

			echo '<td>' . esc_html( WPIG_Admin_UI::ago( $acc['last_sync'] ) );
			if ( '' !== (string) $status['last_error'] ) {
				echo '<br><span class="wpig-small wpig-error">' . esc_html( (string) $status['last_error'] ) . '</span>';
			}
			echo '</td>';

			echo '<td class="wpig-num">' . esc_html( number_format_i18n( (int) $acc['media_count_cached'] ) ) . '</td>';

			echo '<td class="wpig-rowactions"><div class="wpig-actions wpig-actions--end">';
			if ( ! $acc['is_default'] ) {
				WPIG_Admin_UI::action_form( 'set_default', __( '★ Tornar padrão', 'wp-instagram-feed' ), 'wpig-btn wpig-btn--sm', '', $hidden );
			}
			WPIG_Admin_UI::action_form( 'sync_now', __( 'Sincronizar', 'wp-instagram-feed' ), 'wpig-btn wpig-btn--sm', '', $hidden + array( 'back' => WPIG_Admin::PAGE_ACCOUNTS ) );
			if ( 'instagram' === $acc['provider'] && (int) $acc['expires_at'] > 0 ) {
				WPIG_Admin_UI::action_form( 'refresh_token', __( 'Renovar token', 'wp-instagram-feed' ), 'wpig-btn wpig-btn--sm', '', $hidden );
			}
			echo '<details class="wpig-more"><summary class="wpig-btn wpig-btn--sm wpig-btn--ghost">' . esc_html__( 'Mais', 'wp-instagram-feed' ) . '</summary><div class="wpig-more__panel">';
			$label_field = '<label class="wpig-field"><span>' . esc_html__( 'Apelido (opcional)', 'wp-instagram-feed' ) . '</span><input type="text" name="label" maxlength="60" value="' . esc_attr( $acc['label'] ) . '" placeholder="' . esc_attr__( 'Ex.: Perfil institucional', 'wp-instagram-feed' ) . '"></label>';
			WPIG_Admin_UI::action_form( 'update_account', __( 'Salvar apelido', 'wp-instagram-feed' ), 'wpig-btn wpig-btn--sm', '', $hidden, $label_field );
			WPIG_Admin_UI::action_form(
				'remove_account',
				__( 'Remover conta', 'wp-instagram-feed' ),
				'wpig-btn wpig-btn--sm wpig-btn--danger',
				/* translators: %s: conta */
				sprintf( __( 'Remover a conta %s? As publicações e imagens salvas dela serão apagadas e os feeds que usam esta conta ficarão vazios.', 'wp-instagram-feed' ), WPIG_Admin_UI::account_name( $acc ) ),
				$hidden
			);
			echo '</div></details>';
			echo '</div></td>';

			echo '</tr>';
		}
		echo '</tbody></table></div>';
		WPIG_Admin_UI::card_close();
	}

	/**
	 * Formulário "Adicionar conta".
	 */
	private static function render_add() {
		WPIG_Admin_UI::card_open( __( 'Outras formas de conectar (avançado)', 'wp-instagram-feed' ), __( 'Para a equipe técnica: conectar com um token diferente do token do sistema, informar o ID da conta manualmente ou usar um token do Instagram (apps antigos). Tokens do tipo Graph do Facebook adicionados aqui passam a ser o token do sistema.', 'wp-instagram-feed' ), 'wpig-add' );
		echo '<details class="wpig-details"><summary>' . esc_html__( 'Mostrar formulário', 'wp-instagram-feed' ) . '</summary>';

		ob_start();
		?>
		<fieldset class="wpig-choice">
			<legend><?php esc_html_e( 'Tipo de token', 'wp-instagram-feed' ); ?></legend>
			<div class="wpig-choice__grid">
				<label class="wpig-choice__card wpig-choice__card--text">
					<input type="radio" name="wpig_provider" value="facebook" checked>
					<span class="wpig-choice__label"><?php esc_html_e( 'Graph do Facebook (recomendado)', 'wp-instagram-feed' ); ?></span>
					<span class="wpig-choice__desc"><?php esc_html_e( 'Token de usuário do sistema do Gerenciador de Negócios, com expiração “Nunca”. Pode dar acesso a várias contas.', 'wp-instagram-feed' ); ?></span>
				</label>
				<label class="wpig-choice__card wpig-choice__card--text">
					<input type="radio" name="wpig_provider" value="instagram">
					<span class="wpig-choice__label"><?php esc_html_e( 'Instagram (apps antigos)', 'wp-instagram-feed' ); ?></span>
					<span class="wpig-choice__desc"><?php esc_html_e( 'Token do graph.instagram.com. Vale 60 dias e é renovado automaticamente.', 'wp-instagram-feed' ); ?></span>
				</label>
			</div>
		</fieldset>
		<label class="wpig-field">
			<span><?php esc_html_e( 'Token de acesso', 'wp-instagram-feed' ); ?></span>
			<textarea name="wpig_token" rows="3" class="wpig-mono" autocomplete="off" spellcheck="false" required></textarea>
		</label>
		<label class="wpig-field">
			<span><?php esc_html_e( 'ID da conta do Instagram (opcional)', 'wp-instagram-feed' ); ?></span>
			<input type="text" name="wpig_user_id" class="wpig-mono" inputmode="numeric" pattern="[0-9]*" autocomplete="off">
		</label>
		<?php
		echo WPIG_Admin_UI::help( __( 'Deixe o ID em branco para o plugin procurar as contas automaticamente. Preencha apenas se a busca falhar (o ID numérico aparece no Meta Business Suite → Configurações → Contas do Instagram).', 'wp-instagram-feed' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$fields = ob_get_clean();

		WPIG_Admin_UI::action_form( 'discover', __( 'Procurar contas e adicionar', 'wp-instagram-feed' ), 'wpig-btn wpig-btn--primary', '', array(), $fields );
		echo '<p class="wpig-small wpig-muted">' . esc_html__( 'Como gerar o token: veja a seção técnica da página Ajuda.', 'wp-instagram-feed' ) . ' <a href="' . esc_url( WPIG_Admin::page_url( WPIG_Admin::PAGE_HELP ) . '#tecnico' ) . '">' . esc_html__( 'Abrir ajuda técnica', 'wp-instagram-feed' ) . '</a></p>';
				echo '</details>';
		WPIG_Admin_UI::card_close();
	}

	/**
	 * Status do agendamento.
	 *
	 * @param array $accounts Contas.
	 */
	private static function render_cron( $accounts ) {
		WPIG_Admin_UI::card_open( __( 'Atualização automática', 'wp-instagram-feed' ) );
		$next_sync    = class_exists( 'WPIG_Cron' ) ? wp_next_scheduled( WPIG_Cron::SYNC_HOOK ) : false;
		$next_refresh = class_exists( 'WPIG_Cron' ) ? wp_next_scheduled( WPIG_Cron::REFRESH_HOOK ) : false;
		$last         = 0;
		foreach ( $accounts as $acc ) {
			$last = max( $last, (int) $acc['last_sync'] );
		}
		echo '<dl class="wpig-dl">';
		echo '<dt>' . esc_html__( 'Próxima sincronização', 'wp-instagram-feed' ) . '</dt><dd>' . esc_html( $next_sync ? WPIG_Admin_UI::format_time( $next_sync ) : __( 'não agendada', 'wp-instagram-feed' ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Última sincronização (qualquer conta)', 'wp-instagram-feed' ) . '</dt><dd>' . esc_html( WPIG_Admin_UI::format_time( $last ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Próxima renovação de tokens', 'wp-instagram-feed' ) . '</dt><dd>' . esc_html( $next_refresh ? WPIG_Admin_UI::format_time( $next_refresh ) : '—' ) . '</dd>';
		echo '</dl>';
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			echo '<p class="wpig-small wpig-muted">' . esc_html(
				sprintf(
					/* translators: %s: URL */
					__( 'DISABLE_WP_CRON está ativo: as tarefas dependem do cron do servidor chamando %s (recomendado a cada 15 minutos).', 'wp-instagram-feed' ),
					site_url( 'wp-cron.php?doing_wp_cron' )
				)
			) . '</p>';
		}
		WPIG_Admin_UI::card_close();
	}

	/**
	 * Conexão via login do Instagram (apps antigos).
	 */
	private static function render_oauth() {
		WPIG_Admin_UI::card_open( __( 'Login do Instagram (apps antigos)', 'wp-instagram-feed' ), __( 'Somente para apps da Meta configurados com a “API com login do Instagram”.', 'wp-instagram-feed' ) );
		if ( WPIG_Token::has_app_credentials() ) {
			WPIG_Admin_UI::action_form( 'oauth_start', __( 'Conectar com o Instagram', 'wp-instagram-feed' ), 'wpig-btn wpig-btn--outline' );
		} else {
			echo '<p class="wpig-small">' . esc_html__( 'Para usar o botão, defina no wp-config.php:', 'wp-instagram-feed' ) . '</p>';
			echo '<pre class="wpig-pre">define( \'WPIG_APP_ID\', \'000000000000000\' );' . "\n" . 'define( \'WPIG_APP_SECRET\', \'seu-app-secret\' );</pre>';
		}
		echo '<p class="wpig-small wpig-muted">' . esc_html__( 'URI de redirecionamento a cadastrar na Meta:', 'wp-instagram-feed' ) . '</p>';
		echo '<p><code class="wpig-code">' . esc_html( WPIG_Token::get_redirect_uri() ) . '</code></p>';
		WPIG_Admin_UI::card_close();
	}
}
