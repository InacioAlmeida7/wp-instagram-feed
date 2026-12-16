<?php
/**
 * Fachada de compatibilidade (1.2) sobre WPIG_Accounts + fluxo OAuth e credenciais do app.
 * Os métodos sem parâmetro de conta operam na conta padrão.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

class WPIG_Token {

	const OPTION           = 'wpig_token'; // Somente 1.2 (migrado para wpig_accounts).
	const STATE_TRANSIENT  = 'wpig_oauth_state';
	const PENDING_REFRESH  = 'wpig_refresh_pending';
	const WARNING_SECONDS  = 604800;
	const MIN_REFRESH_AGE  = 86400;
	const DEFAULT_LIFETIME = 5184000;

	/**
	 * Dados da conta (formato da 1.2 + campos novos). Token permanece criptografado.
	 *
	 * @param string $account_id ID ('' = padrão).
	 * @return array
	 */
	public static function get_data( $account_id = '' ) {
		$acc = WPIG_Accounts::get( '' === (string) $account_id ? WPIG_Accounts::default_id() : $account_id );
		$acc = $acc ? $acc : WPIG_Accounts::defaults();

		$acc['user_id'] = $acc['id'];
		if ( '' === $acc['token'] && '' === $acc['id'] ) {
			$acc['provider'] = 'instagram';
		}
		return $acc;
	}

	/**
	 * @param string $account_id ID ('' = padrão).
	 * @return string 'facebook'|'instagram'
	 */
	public static function get_provider( $account_id = '' ) {
		$data = self::get_data( $account_id );
		return $data['provider'];
	}

	public static function never_expires( $account_id = '' ) {
		return WPIG_Accounts::never_expires( $account_id );
	}

	public static function get_access_token( $account_id = '' ) {
		return WPIG_Accounts::get_access_token( $account_id );
	}

	/**
	 * Com $account_id '' indica se a conta padrão está conectada.
	 *
	 * @param string $account_id ID.
	 * @return bool
	 */
	public static function is_connected( $account_id = '' ) {
		return WPIG_Accounts::is_connected( $account_id );
	}

	/**
	 * Alguma conta conectada.
	 *
	 * @return bool
	 */
	public static function any_connected() {
		foreach ( WPIG_Accounts::ids() as $id ) {
			if ( WPIG_Accounts::is_connected( $id ) ) {
				return true;
			}
		}
		return false;
	}

	public static function is_unreadable( $account_id = '' ) {
		return WPIG_Accounts::is_unreadable( $account_id );
	}

	public static function is_stored_plain( $account_id = '' ) {
		return WPIG_Accounts::is_stored_plain( $account_id );
	}

	public static function days_left( $account_id = '' ) {
		return WPIG_Accounts::days_left( $account_id );
	}

	public static function is_expiring( $account_id = '' ) {
		return WPIG_Accounts::is_expiring( $account_id );
	}

	/**
	 * Remove a conta (padrão se ''), com seus caches e imagens.
	 *
	 * @param string $account_id ID.
	 */
	public static function disconnect( $account_id = '' ) {
		$id = '' === (string) $account_id ? WPIG_Accounts::default_id() : $account_id;
		if ( '' !== $id ) {
			WPIG_Accounts::remove( $id );
		}
		delete_transient( self::PENDING_REFRESH );
		$uid = get_current_user_id();
		if ( $uid > 0 ) {
			delete_transient( self::state_transient_key( $uid ) );
		}
	}

	public static function get_app_id() {
		if ( defined( 'WPIG_APP_ID' ) && '' !== (string) WPIG_APP_ID ) {
			return trim( (string) WPIG_APP_ID );
		}
		$settings = WPIG_Repository::get_settings();
		return trim( (string) $settings['app_id'] );
	}

	public static function get_app_secret() {
		return defined( 'WPIG_APP_SECRET' ) ? trim( (string) WPIG_APP_SECRET ) : '';
	}

	public static function has_app_credentials() {
		return '' !== self::get_app_id() && '' !== self::get_app_secret();
	}

	public static function get_redirect_uri() {
		return admin_url( 'admin.php?page=wp-instagram-feed' );
	}

	/**
	 * Chave de transient por usuário para o state anti-CSRF.
	 *
	 * @param int $user_id ID do usuário.
	 * @return string
	 */
	private static function state_transient_key( $user_id ) {
		return self::STATE_TRANSIENT . '_' . (int) $user_id;
	}

	/**
	 * Gera o state anti-CSRF e retorna a URL de autorização.
	 *
	 * @return string|WP_Error
	 */
	public static function begin_oauth() {
		if ( ! self::has_app_credentials() ) {
			return new WP_Error( 'wpig_no_app', __( 'Configure o App ID e a constante WPIG_APP_SECRET antes de conectar.', 'wp-instagram-feed' ) );
		}

		$uid = get_current_user_id();
		if ( $uid <= 0 ) {
			return new WP_Error( 'wpig_no_user', __( 'Usuário não autenticado.', 'wp-instagram-feed' ) );
		}

		$state = wp_generate_password( 32, false, false );
		set_transient(
			self::state_transient_key( $uid ),
			array(
				'state' => $state,
				'user'  => $uid,
			),
			10 * MINUTE_IN_SECONDS
		);

		return WPIG_API::get_authorize_url( self::get_app_id(), self::get_redirect_uri(), $state );
	}

	/**
	 * Valida e consome o state anti-CSRF do usuário atual somente se corresponder.
	 *
	 * @param string $state State recebido.
	 * @return bool
	 */
	public static function consume_oauth_state( $state ) {
		$uid = get_current_user_id();
		if ( $uid <= 0 || '' === (string) $state ) {
			return false;
		}
		$key   = self::state_transient_key( $uid );
		$saved = get_transient( $key );
		if ( ! is_array( $saved ) || empty( $saved['state'] ) || (int) $saved['user'] !== $uid || ! hash_equals( (string) $saved['state'], (string) $state ) ) {
			return false;
		}
		delete_transient( $key );
		return true;
	}

	/**
	 * Valida o retorno do OAuth, obtém o token longo e ADICIONA (ou atualiza) a conta.
	 *
	 * @param string $code  Código.
	 * @param string $state State.
	 * @return true|WP_Error
	 */
	public static function handle_oauth_callback( $code, $state ) {
		if ( ! self::consume_oauth_state( $state ) ) {
			return new WP_Error( 'wpig_bad_state', __( 'Falha de validação da autorização (state inválido ou expirado). Tente conectar novamente.', 'wp-instagram-feed' ) );
		}

		if ( ! self::has_app_credentials() ) {
			return new WP_Error( 'wpig_no_app', __( 'App ID ou App Secret não configurados.', 'wp-instagram-feed' ) );
		}

		$code = WPIG_API::clean_code( $code );
		if ( '' === $code ) {
			return new WP_Error( 'wpig_no_code', __( 'Código de autorização ausente.', 'wp-instagram-feed' ) );
		}

		$short = WPIG_API::exchange_code( $code, self::get_app_id(), self::get_app_secret(), self::get_redirect_uri() );
		if ( is_wp_error( $short ) ) {
			return $short;
		}

		$long = WPIG_API::exchange_long_lived( $short['access_token'], self::get_app_secret() );
		if ( is_wp_error( $long ) ) {
			return $long;
		}

		$profile = WPIG_API::get_profile( $long['access_token'], array( 'provider' => 'instagram' ) );
		if ( is_wp_error( $profile ) ) {
			$profile = array();
		}

		$id = WPIG_Accounts::save_instagram_token( $long['access_token'], $long['expires_in'], $profile, $short['user_id'] );
		return is_wp_error( $id ) ? $id : true;
	}

	/**
	 * Compatibilidade 1.2: valida e adiciona a conta do token colado.
	 *
	 * @param string $token      Token.
	 * @param string $provider   'facebook' ou 'instagram'.
	 * @param string $ig_user_id ID da conta (opcional; facebook).
	 * @return true|WP_Error
	 */
	public static function save_manual_token( $token, $provider = 'instagram', $ig_user_id = '' ) {
		$result = WPIG_Accounts::add_from_token( $provider, $token, $ig_user_id );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Renova o token de uma conta (ou de todas, se '').
	 *
	 * @param bool   $force      Ignora a janela de 6 dias.
	 * @param string $account_id ID ('' = todas).
	 * @return true|false|WP_Error Para '' retorna true se alguma renovou, WP_Error se alguma falhou.
	 */
	public static function maybe_refresh( $force = false, $account_id = '' ) {
		if ( '' !== (string) $account_id ) {
			return WPIG_Accounts::maybe_refresh( $account_id, $force );
		}
		if ( ! WPIG_Accounts::ids() ) {
			return new WP_Error( 'wpig_not_connected', __( 'Nenhuma conta do Instagram conectada.', 'wp-instagram-feed' ) );
		}
		$results = WPIG_Accounts::refresh_all( $force );
		$any     = false;
		foreach ( $results as $result ) {
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$any = $any || true === $result;
		}
		return $any;
	}

	/**
	 * Checagem barata ao exibir o feed (sem HTTP): agenda renovação se algum token do Instagram vence em < 7 dias.
	 */
	public static function render_check() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;

		$needs = false;
		foreach ( WPIG_Accounts::all() as $id => $acc ) {
			if ( 'instagram' === $acc['provider'] && WPIG_Accounts::is_connected( $id ) && WPIG_Accounts::is_expiring( $id ) ) {
				$needs = true;
				break;
			}
		}
		if ( ! $needs || false !== get_transient( self::PENDING_REFRESH ) ) {
			return;
		}

		set_transient( self::PENDING_REFRESH, time(), 12 * HOUR_IN_SECONDS );

		$next = wp_next_scheduled( WPIG_Cron::REFRESH_HOOK );
		if ( ! $next || $next > time() + HOUR_IN_SECONDS ) {
			wp_schedule_single_event( time(), WPIG_Cron::REFRESH_HOOK );
		}
	}
}
