<?php
/**
 * Múltiplas contas do Instagram: cadastro, tokens (criptografados), conta padrão,
 * renovação e migração dos dados da versão 1.2.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

class WPIG_Accounts {

	const OPTION       = 'wpig_accounts';
	const OPT_HIDDEN   = 'wpig_hidden';
	const LEGACY_TOKEN = 'wpig_token';

	/** Token Graph do Facebook compartilhado (criptografado, sem autoload). */
	const OPT_SYSTEM_TOKEN = 'wpig_system_token';

	const WARNING_SECONDS  = 604800;  // 7 dias.
	const MIN_REFRESH_AGE  = 86400;   // 24 horas.
	const DEFAULT_LIFETIME = 5184000; // 60 dias.

	/** Tipos de cache por conta (option wpig_{tipo}_{id}). */
	const KINDS = array( 'profile', 'media', 'comments', 'sync_status', 'insights', 'history' );

	/** @var array|null Memo de all() (por site). */
	private static $memo = null;

	/** @var int */
	private static $memo_blog = 0;

	/**
	 * Nome da option de cache de uma conta.
	 *
	 * @param string $kind profile|media|comments|sync_status|insights|history.
	 * @param string $id   ID da conta.
	 * @return string
	 */
	public static function option_name( $kind, $id ) {
		return 'wpig_' . $kind . '_' . self::sanitize_id( $id );
	}

	/**
	 * IDs de conta são numéricos (ID da conta profissional do Instagram).
	 *
	 * @param mixed $id ID.
	 * @return string
	 */
	public static function sanitize_id( $id ) {
		return substr( (string) preg_replace( '/\D+/', '', (string) $id ), 0, 32 );
	}

	/**
	 * Registro de conta com todos os campos.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'id'                 => '',
			'provider'           => 'facebook',
			'token'              => '',
			'ig_user_id'         => '',
			'username'           => '',
			'name'               => '',
			'expires_at'         => 0,
			'obtained_at'        => 0,
			'last_refresh'       => 0,
			'last_refresh_error' => '',
			'label'              => '',
			'scopes'             => array(),
			'legacy_files'       => false,
		);
	}

	/**
	 * Todas as contas (id => registro), na ordem de cadastro.
	 *
	 * @return array
	 */
	public static function all() {
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		if ( null !== self::$memo && $blog === self::$memo_blog ) {
			return self::$memo;
		}

		$raw = get_option( self::OPTION, array() );
		$out = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $key => $acc ) {
				if ( ! is_array( $acc ) ) {
					continue;
				}
				$id = self::sanitize_id( isset( $acc['id'] ) && '' !== (string) $acc['id'] ? $acc['id'] : $key );
				if ( '' === $id ) {
					continue;
				}
				$acc               = array_merge( self::defaults(), $acc );
				$acc['id']         = $id;
				$acc['provider']   = 'instagram' === $acc['provider'] ? 'instagram' : 'facebook';
				$acc['expires_at'] = max( 0, (int) $acc['expires_at'] );
				$acc['scopes']     = is_array( $acc['scopes'] ) ? array_values( array_map( 'strval', $acc['scopes'] ) ) : array();
				if ( '' === (string) $acc['ig_user_id'] ) {
					$acc['ig_user_id'] = $id;
				}
				$out[ $id ] = $acc;
			}
		}

		self::$memo      = $out;
		self::$memo_blog = $blog;
		return $out;
	}

	/**
	 * @return string[]
	 */
	public static function ids() {
		return array_map( 'strval', array_keys( self::all() ) );
	}

	/**
	 * @param string $id ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		$id  = self::sanitize_id( $id );
		$all = self::all();
		return ( '' !== $id && isset( $all[ $id ] ) ) ? $all[ $id ] : null;
	}

	/**
	 * @param string $id ID.
	 * @return bool
	 */
	public static function exists( $id ) {
		return null !== self::get( $id );
	}

	/**
	 * Conta padrão (setting default_account; se inválida, a primeira cadastrada).
	 *
	 * @return string '' se não houver contas.
	 */
	public static function default_id() {
		$all = self::all();
		if ( empty( $all ) ) {
			return '';
		}
		$settings = get_option( WPIG_Repository::OPT_SETTINGS, array() );
		$default  = is_array( $settings ) && isset( $settings['default_account'] ) ? self::sanitize_id( $settings['default_account'] ) : '';
		if ( '' !== $default && isset( $all[ $default ] ) ) {
			return $default;
		}
		$keys = array_keys( $all );
		return (string) $keys[0];
	}

	/**
	 * Define a conta padrão.
	 *
	 * @param string $id ID.
	 * @return bool
	 */
	public static function set_default( $id ) {
		$id = self::sanitize_id( $id );
		if ( '' !== $id && ! self::exists( $id ) ) {
			return false;
		}
		$settings = get_option( WPIG_Repository::OPT_SETTINGS, array() );
		$settings = is_array( $settings ) ? $settings : array();

		$settings['default_account'] = $id;
		update_option( WPIG_Repository::OPT_SETTINGS, $settings );
		WPIG_Repository::flush();
		return true;
	}

	/**
	 * Grava o registro de uma conta (cria ou substitui).
	 *
	 * @param array $data Registro (token já criptografado).
	 * @return string ID.
	 */
	private static function store( array $data ) {
		$id = self::sanitize_id( $data['id'] );
		if ( '' === $id ) {
			return '';
		}
		$all        = self::all();
		$data       = array_intersect_key( array_merge( self::defaults(), $data ), self::defaults() );
		$data['id'] = $id;
		$all[ $id ] = $data;

		update_option( self::OPTION, $all, false );
		self::$memo = null;

		if ( '' === self::stored_default() ) {
			self::set_default( $id );
		}
		WPIG_Repository::flush();
		return $id;
	}

	/**
	 * Conta padrão gravada nas configurações (sem fallback).
	 */
	private static function stored_default() {
		$settings = get_option( WPIG_Repository::OPT_SETTINGS, array() );
		$id       = is_array( $settings ) && isset( $settings['default_account'] ) ? self::sanitize_id( $settings['default_account'] ) : '';
		return ( '' !== $id && self::exists( $id ) ) ? $id : '';
	}

	/**
	 * Atualiza campos de uma conta. `token` é recebido EM TEXTO PURO e criptografado aqui.
	 * Campos aceitos: provider, token, ig_user_id, username, name, expires_at, obtained_at,
	 * last_refresh, last_refresh_error, label, scopes, legacy_files.
	 *
	 * @param string $id     ID.
	 * @param array  $fields Campos.
	 * @return bool
	 */
	public static function update( $id, $fields ) {
		$acc = self::get( $id );
		if ( ! $acc || ! is_array( $fields ) ) {
			return false;
		}
		unset( $fields['id'] );
		if ( array_key_exists( 'token', $fields ) ) {
			$fields['token'] = '' === (string) $fields['token'] ? '' : WPIG_Crypto::encrypt( (string) $fields['token'] );
		}
		if ( isset( $fields['label'] ) ) {
			$fields['label'] = sanitize_text_field( (string) $fields['label'] );
		}
		if ( isset( $fields['provider'] ) ) {
			$fields['provider'] = 'instagram' === $fields['provider'] ? 'instagram' : 'facebook';
		}
		foreach ( array( 'expires_at', 'obtained_at', 'last_refresh' ) as $int ) {
			if ( isset( $fields[ $int ] ) ) {
				$fields[ $int ] = max( 0, (int) $fields[ $int ] );
			}
		}
		self::store( array_merge( $acc, array_intersect_key( $fields, self::defaults() ) ) );
		return true;
	}

	/**
	 * Remove a conta, seus caches, a lista de ocultos e a pasta de imagens.
	 *
	 * @param string $id ID.
	 * @return bool
	 */
	public static function remove( $id ) {
		$id  = self::sanitize_id( $id );
		$all = self::all();
		if ( ! isset( $all[ $id ] ) ) {
			return false;
		}
		$was_default = self::default_id() === $id;

		unset( $all[ $id ] );
		update_option( self::OPTION, $all, false );
		self::$memo = null;

		self::delete_account_data( $id );

		$hidden = get_option( self::OPT_HIDDEN, array() );
		if ( is_array( $hidden ) && isset( $hidden[ $id ] ) ) {
			unset( $hidden[ $id ] );
			update_option( self::OPT_HIDDEN, $hidden, false );
		}

		if ( $was_default ) {
			$keys = array_keys( $all );
			self::set_default( empty( $keys ) ? '' : (string) $keys[0] );
		}

		$has_facebook = false;
		foreach ( $all as $remaining_acc ) {
			if ( is_array( $remaining_acc ) && isset( $remaining_acc['provider'] ) && 'facebook' === $remaining_acc['provider'] ) {
				$has_facebook = true;
				break;
			}
		}
		if ( ! $has_facebook ) {
			delete_option( self::OPT_SYSTEM_TOKEN );
		}

		foreach ( array( 'refresh_failed', 'token_expiring', 'sync_failed' ) as $type ) {
			delete_transient( 'wpig_alert_' . $type . '_' . $id );
		}

		WPIG_Repository::flush();
		return true;
	}

	/**
	 * Apaga os caches (options) e a pasta de imagens de uma conta.
	 *
	 * @param string $id ID.
	 */
	public static function delete_account_data( $id ) {
		$id = self::sanitize_id( $id );
		if ( '' === $id ) {
			return;
		}
		foreach ( self::KINDS as $kind ) {
			delete_option( self::option_name( $kind, $id ) );
		}
		delete_option( self::option_name( 'hidden_comments', $id ) );
		self::rmdir( WPIG_Sync::get_upload_path( $id ) );
	}

	/**
	 * Remove recursivamente um diretório.
	 *
	 * @param string $dir Caminho.
	 */
	public static function rmdir( $dir ) {
		$dir = untrailingslashit( (string) $dir );
		if ( '' === $dir ) {
			return;
		}
		if ( is_link( $dir ) ) {
			@unlink( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return;
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$upload = wp_upload_dir( null, false );
		$base   = ( is_array( $upload ) && ! empty( $upload['basedir'] ) ) ? realpath( $upload['basedir'] ) : false;
		$real   = realpath( $dir );
		if ( false === $base || false === $real || 0 !== strpos( $real, rtrim( $base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
			return;
		}
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $real, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			} else {
				@unlink( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
		@rmdir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/* ------------------------------------------------------------------ */
	/* Token                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Token descriptografado ('' se ausente, expirado ou ilegível).
	 *
	 * @param string $id ID ('' = padrão).
	 * @return string
	 */
	public static function get_access_token( $id = '' ) {
		$acc = self::get( '' === (string) $id ? self::default_id() : $id );
		if ( ! $acc || '' === $acc['token'] || self::expired( $acc ) ) {
			return '';
		}
		$token = WPIG_Crypto::decrypt( $acc['token'] );
		return false === $token ? '' : (string) $token;
	}

	/**
	 * Há token salvo e não expirado (checagem barata, sem descriptografar).
	 *
	 * @param string $id ID ('' = padrão).
	 * @return bool
	 */
	public static function is_connected( $id = '' ) {
		$acc = self::get( '' === (string) $id ? self::default_id() : $id );
		return $acc && '' !== $acc['token'] && ! self::expired( $acc );
	}

	/**
	 * @param string $id ID.
	 * @return bool
	 */
	public static function is_unreadable( $id = '' ) {
		$acc = self::get( '' === (string) $id ? self::default_id() : $id );
		return $acc && '' !== $acc['token'] && false === WPIG_Crypto::decrypt( $acc['token'] );
	}

	/**
	 * @param string $id ID.
	 * @return bool
	 */
	public static function is_stored_plain( $id = '' ) {
		$acc = self::get( '' === (string) $id ? self::default_id() : $id );
		return $acc && '' !== $acc['token'] && ! WPIG_Crypto::is_encrypted( $acc['token'] );
	}

	/**
	 * @param string $id ID.
	 * @return bool
	 */
	public static function never_expires( $id = '' ) {
		$acc = self::get( '' === (string) $id ? self::default_id() : $id );
		return $acc && '' !== $acc['token'] && 0 === (int) $acc['expires_at'];
	}

	/**
	 * Token vence em menos de 7 dias (ou já venceu).
	 *
	 * @param string $id ID.
	 * @return bool
	 */
	public static function is_expiring( $id = '' ) {
		$acc = self::get( '' === (string) $id ? self::default_id() : $id );
		return $acc && '' !== $acc['token'] && (int) $acc['expires_at'] > 0 && ( (int) $acc['expires_at'] - time() ) < self::WARNING_SECONDS;
	}

	/**
	 * Dias restantes de validade (null = sem token ou não expira).
	 *
	 * @param string $id ID.
	 * @return int|null
	 */
	public static function days_left( $id = '' ) {
		$acc = self::get( '' === (string) $id ? self::default_id() : $id );
		if ( ! $acc || '' === $acc['token'] || ! $acc['expires_at'] ) {
			return null;
		}
		return (int) floor( ( (int) $acc['expires_at'] - time() ) / DAY_IN_SECONDS );
	}

	/**
	 * @param array $acc Registro.
	 * @return bool
	 */
	private static function expired( array $acc ) {
		return (int) $acc['expires_at'] > 0 && (int) $acc['expires_at'] <= time();
	}

	/**
	 * Parâmetros de conexão da API para a conta.
	 *
	 * @param string $id ID.
	 * @return array ['provider','ig_user_id']
	 */
	public static function connection( $id ) {
		$acc = self::get( $id );
		if ( ! $acc ) {
			return array(
				'provider'   => 'facebook',
				'ig_user_id' => '',
			);
		}
		return array(
			'provider'   => $acc['provider'],
			'ig_user_id' => 'facebook' === $acc['provider'] ? (string) $acc['ig_user_id'] : '',
		);
	}

	/* ------------------------------------------------------------------ */
	/* Cadastro                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Valida o formato de um token colado.
	 *
	 * @param string $token Token.
	 * @return string|WP_Error Token limpo.
	 */
	public static function clean_token( $token ) {
		$token = (string) preg_replace( '/\s+/', '', (string) $token );
		if ( '' === $token || strlen( $token ) < 20 || ! preg_match( '/^[A-Za-z0-9_\-\.|]+$/', $token ) ) {
			return new WP_Error( 'wpig_bad_token', __( 'Token inválido.', 'wp-instagram-feed' ) );
		}
		return $token;
	}

	/**
	 * Descobre as contas do Instagram acessíveis com o token (para a UI escolher).
	 *
	 * @param string $provider 'facebook' ou 'instagram'.
	 * @param string $token    Token.
	 * @return array|WP_Error Lista de ['id','username','name','page','exists'(bool)].
	 */
	public static function discover( $provider, $token ) {
		$token = self::clean_token( $token );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		if ( 'instagram' === $provider ) {
			$profile = WPIG_API::get_profile( $token, array( 'provider' => 'instagram' ) );
			if ( is_wp_error( $profile ) ) {
				return $profile;
			}
			$id = self::sanitize_id( ! empty( $profile['user_id'] ) ? $profile['user_id'] : ( isset( $profile['id'] ) ? $profile['id'] : '' ) );
			return array(
				array(
					'id'       => $id,
					'username' => (string) $profile['username'],
					'name'     => isset( $profile['name'] ) ? (string) $profile['name'] : '',
					'page'     => '',
					'exists'   => self::exists( $id ),
				),
			);
		}

		$found = WPIG_API::fb_find_ig_accounts( $token );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$out = array();
		foreach ( $found as $acc ) {
			$id    = self::sanitize_id( $acc['id'] );
			$out[] = array(
				'id'       => $id,
				'username' => (string) $acc['username'],
				'name'     => isset( $acc['name'] ) ? (string) $acc['name'] : '',
				'page'     => isset( $acc['page'] ) ? (string) $acc['page'] : '',
				'avatar'   => isset( $acc['avatar'] ) ? (string) $acc['avatar'] : '',
				'exists'   => self::exists( $id ),
			);
		}
		return $out;
	}

	/**
	 * Valida o token na API e adiciona (ou atualiza) a conta.
	 * No provider facebook sem $ig_user_id: se a descoberta achar várias contas, retorna
	 * WP_Error 'wpig_multiple_accounts' com data['accounts'] = discover() — a UI deve
	 * chamar novamente informando o ID escolhido.
	 *
	 * @param string $provider   'facebook' ou 'instagram'.
	 * @param string $token      Token em texto puro.
	 * @param string $ig_user_id ID da conta (opcional).
	 * @return string|WP_Error ID da conta.
	 */
	public static function add_from_token( $provider, $token, $ig_user_id = '' ) {
		$provider = 'instagram' === $provider ? 'instagram' : 'facebook';
		$token    = self::clean_token( $token );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		if ( 'instagram' === $provider ) {
			return self::add_instagram_token( $token );
		}

		$ig_user_id = self::sanitize_id( $ig_user_id );
		if ( '' === $ig_user_id ) {
			$found = self::discover( 'facebook', $token );
			if ( is_wp_error( $found ) ) {
				if ( WPIG_API::is_token_error( $found ) ) {
					return $found;
				}
				$found = array();
			}
			if ( empty( $found ) ) {
				return new WP_Error(
					'wpig_no_ig_account',
					__( 'Não foi possível descobrir automaticamente a conta do Instagram vinculada a este token. Informe o “ID da conta do Instagram” manualmente. Onde encontrar: Meta Business Suite → Configurações → Contas do Instagram (o ID numérico da conta), ou no Graph API Explorer consultando “me/accounts?fields=instagram_business_account”. Se preferir a descoberta automática, gere o token também com as permissões pages_show_list e business_management e atribua a Página do Facebook vinculada ao usuário do sistema.', 'wp-instagram-feed' )
				);
			}
			if ( count( $found ) > 1 ) {
				return new WP_Error(
					'wpig_multiple_accounts',
					__( 'Este token dá acesso a várias contas do Instagram. Escolha quais adicionar.', 'wp-instagram-feed' ),
					array( 'accounts' => $found )
				);
			}
			$ig_user_id = $found[0]['id'];
		}

		$profile = WPIG_API::get_profile(
			$token,
			array(
				'provider'   => 'facebook',
				'ig_user_id' => $ig_user_id,
			)
		);
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}

		$expires_at = 0;
		$scopes     = array();
		if ( WPIG_Token::has_app_credentials() ) {
			$debug = WPIG_API::fb_debug_token( $token, WPIG_Token::get_app_id(), WPIG_Token::get_app_secret() );
			if ( ! is_wp_error( $debug ) ) {
				if ( ! $debug['is_valid'] ) {
					return new WP_Error( 'wpig_bad_token', __( 'A Meta informa que este token não é válido.', 'wp-instagram-feed' ) );
				}
				$expires_at = (int) $debug['expires_at'];
				$scopes     = $debug['scopes'];
			}
		}

		$existing = self::get( $ig_user_id );
		$id       = self::store(
			array_merge(
				$existing ? $existing : self::defaults(),
				array(
					'id'                 => $ig_user_id,
					'provider'           => 'facebook',
					'token'              => WPIG_Crypto::encrypt( $token ),
					'ig_user_id'         => $ig_user_id,
					'username'           => (string) $profile['username'],
					'name'               => isset( $profile['name'] ) ? (string) $profile['name'] : '',
					'expires_at'         => max( 0, $expires_at ),
					'obtained_at'        => time(),
					'last_refresh'       => 0,
					'last_refresh_error' => '',
					'scopes'             => $scopes,
				)
			)
		);
		self::after_token_change( $id );
		self::save_system_token(
			$token,
			array(
				'valid'      => true,
				'expires_at' => max( 0, $expires_at ),
				'scopes'     => $scopes,
			)
		);
		return $id;
	}

	/* ------------------------------------------------------------------ */
	/* Token do sistema (credencial compartilhada Graph do Facebook)       */
	/* ------------------------------------------------------------------ */

	/**
	 * Grava o token Graph do Facebook como credencial compartilhada (criptografado, sem autoload).
	 *
	 * @param string $token Token em texto puro.
	 * @param array  $info  ['valid','expires_at','scopes','error'] (opcional).
	 */
	public static function save_system_token( $token, array $info = array() ) {
		$token = self::clean_token( $token );
		if ( is_wp_error( $token ) ) {
			return;
		}
		$data = array(
			'token'      => WPIG_Crypto::encrypt( $token ),
			'saved_at'   => time(),
			'checked_at' => time(),
			'valid'      => isset( $info['valid'] ) ? (bool) $info['valid'] : true,
			'expires_at' => isset( $info['expires_at'] ) ? max( 0, (int) $info['expires_at'] ) : 0,
			'scopes'     => isset( $info['scopes'] ) && is_array( $info['scopes'] ) ? array_values( array_map( 'strval', $info['scopes'] ) ) : array(),
			'error'      => isset( $info['error'] ) ? (string) $info['error'] : '',
		);
		update_option( self::OPT_SYSTEM_TOKEN, $data, false );
	}

	/**
	 * Dados do token do sistema, sem o token.
	 *
	 * @return array|null ['saved_at','checked_at','valid','expires_at','scopes','error','readable']
	 */
	public static function system_token_info() {
		$data = get_option( self::OPT_SYSTEM_TOKEN, null );
		if ( ! is_array( $data ) || empty( $data['token'] ) ) {
			return null;
		}
		$info             = array_merge(
			array(
				'saved_at'   => 0,
				'checked_at' => 0,
				'valid'      => true,
				'expires_at' => 0,
				'scopes'     => array(),
				'error'      => '',
			),
			$data
		);
		$info['readable'] = '' !== self::get_system_token();
		unset( $info['token'] );
		return $info;
	}

	/**
	 * Token do sistema em texto puro ('' se ausente ou ilegível).
	 *
	 * @return string
	 */
	public static function get_system_token() {
		$data = get_option( self::OPT_SYSTEM_TOKEN, null );
		if ( ! is_array( $data ) || empty( $data['token'] ) ) {
			return '';
		}
		$token = WPIG_Crypto::decrypt( (string) $data['token'] );
		return is_string( $token ) ? $token : '';
	}

	/**
	 * Confere o token do sistema na Meta (debug_token se houver App ID/Secret; senão /me/accounts).
	 *
	 * @return true|WP_Error
	 */
	public static function check_system_token() {
		$token = self::get_system_token();
		if ( '' === $token ) {
			return new WP_Error( 'wpig_no_system_token', __( 'Nenhum token do sistema salvo.', 'wp-instagram-feed' ) );
		}
		$data   = get_option( self::OPT_SYSTEM_TOKEN, array() );
		$data   = is_array( $data ) ? $data : array();
		$result = true;

		if ( WPIG_Token::has_app_credentials() ) {
			$debug = WPIG_API::fb_debug_token( $token, WPIG_Token::get_app_id(), WPIG_Token::get_app_secret() );
			if ( is_wp_error( $debug ) ) {
				$result = $debug;
			} else {
				$data['expires_at'] = (int) $debug['expires_at'];
				$data['scopes']     = $debug['scopes'];
				if ( ! $debug['is_valid'] ) {
					$result = new WP_Error( 'wpig_bad_token', __( 'A Meta informa que este token não é válido.', 'wp-instagram-feed' ), array( 'api_code' => 190 ) );
				}
			}
		} else {
			$found = WPIG_API::fb_find_ig_accounts( $token );
			if ( is_wp_error( $found ) ) {
				$result = $found;
			}
		}

		$data['checked_at'] = time();
		$data['valid']      = ! is_wp_error( $result ) || ! WPIG_API::is_token_error( $result );
		$data['error']      = is_wp_error( $result ) ? self::friendly_error( $result ) : '';
		update_option( self::OPT_SYSTEM_TOKEN, $data, false );
		return $result;
	}

	/**
	 * Registra que o token do sistema acabou de funcionar.
	 */
	public static function check_system_token_ok() {
		$data = get_option( self::OPT_SYSTEM_TOKEN, null );
		if ( ! is_array( $data ) ) {
			return;
		}
		$data['checked_at'] = time();
		$data['valid']      = true;
		$data['error']      = '';
		update_option( self::OPT_SYSTEM_TOKEN, $data, false );
	}

	/**
	 * Marca o token do sistema como inválido (ex.: erro 190 na busca).
	 *
	 * @param WP_Error $error Erro.
	 */
	public static function mark_system_token_error( WP_Error $error ) {
		$data = get_option( self::OPT_SYSTEM_TOKEN, null );
		if ( ! is_array( $data ) ) {
			return;
		}
		$data['checked_at'] = time();
		$data['valid']      = ! WPIG_API::is_token_error( $error );
		$data['error']      = self::friendly_error( $error );
		update_option( self::OPT_SYSTEM_TOKEN, $data, false );
	}

	/**
	 * Tipo de problema de um erro da Meta: token|access|page|''.
	 *
	 * @param WP_Error $error Erro.
	 * @return string
	 */
	public static function error_kind( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return '';
		}
		$code = $error->get_error_code();
		$data = $error->get_error_data();
		$api  = is_array( $data ) && isset( $data['api_code'] ) ? (int) $data['api_code'] : 0;
		$msg  = strtolower( $error->get_error_message() );

		if ( 'wpig_bad_token' === $code || in_array( $api, array( 102, 190 ), true ) ) {
			return 'token';
		}
		if ( 'wpig_no_ig_account' === $code ) {
			return 'page';
		}
		if ( 10 === $api || ( $api >= 200 && $api <= 299 ) || ( 100 === $api && false !== strpos( $msg, 'does not exist' ) ) ) {
			return 'access';
		}
		return '';
	}

	/**
	 * Mensagem amigável (linguagem simples) para erros comuns da Meta.
	 *
	 * @param WP_Error $error Erro.
	 * @return string
	 */
	public static function friendly_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return '';
		}
		switch ( self::error_kind( $error ) ) {
			case 'token':
				return __( 'O token da Meta não é mais válido (pode ter sido revogado ou gerado de novo). Peça à equipe técnica um novo token do usuário do sistema — o passo a passo está na seção técnica da Ajuda — e use “Trocar token”.', 'wp-instagram-feed' );
			case 'access':
				return __( 'O token não tem acesso a esta conta do Instagram. No Meta Business Suite, em Usuários do sistema → wp-instagram-feed-system → Atribuir ativos, atribua a Página do Facebook e a conta do Instagram e tente de novo.', 'wp-instagram-feed' );
			case 'page':
				return __( 'Nenhuma conta do Instagram ligada a uma Página do Facebook foi encontrada. Ligue a conta do Instagram à Página (Business Suite → Configurações → Páginas → Ativos conectados) e atribua as duas ao usuário do sistema.', 'wp-instagram-feed' );
		}
		return $error->get_error_message();
	}

	/**
	 * Token do Instagram (graph.instagram.com).
	 *
	 * @param string $token Token.
	 * @return string|WP_Error
	 */
	private static function add_instagram_token( $token ) {
		$profile = WPIG_API::get_profile( $token, array( 'provider' => 'instagram' ) );
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}

		$expires_in = 0;
		$refreshed  = WPIG_API::refresh_token( $token );
		if ( ! is_wp_error( $refreshed ) ) {
			$token      = $refreshed['access_token'];
			$expires_in = $refreshed['expires_in'];
		}

		return self::save_instagram_token( $token, $expires_in, $profile );
	}

	/**
	 * Grava um token do Instagram (OAuth ou manual) para a conta do perfil informado.
	 *
	 * @param string $token      Token longo.
	 * @param int    $expires_in Segundos até expirar (0 = 60 dias).
	 * @param array  $profile    Resposta de /me.
	 * @param string $fallback_id ID alternativo (ex.: user_id do OAuth).
	 * @return string|WP_Error
	 */
	public static function save_instagram_token( $token, $expires_in, array $profile, $fallback_id = '' ) {
		$id = self::sanitize_id( ! empty( $profile['user_id'] ) ? $profile['user_id'] : $fallback_id );
		if ( '' === $id && ! empty( $profile['id'] ) ) {
			$id = self::sanitize_id( $profile['id'] );
		}
		if ( '' === $id ) {
			return new WP_Error( 'wpig_no_ig_id', __( 'O Instagram não informou o ID da conta.', 'wp-instagram-feed' ) );
		}
		$expires_in = (int) $expires_in > 0 ? (int) $expires_in : self::DEFAULT_LIFETIME;
		$existing   = self::get( $id );

		$id = self::store(
			array_merge(
				$existing ? $existing : self::defaults(),
				array(
					'id'                 => $id,
					'provider'           => 'instagram',
					'token'              => WPIG_Crypto::encrypt( $token ),
					'ig_user_id'         => $id,
					'username'           => isset( $profile['username'] ) ? (string) $profile['username'] : ( $existing ? $existing['username'] : '' ),
					'name'               => isset( $profile['name'] ) ? (string) $profile['name'] : ( $existing ? $existing['name'] : '' ),
					'expires_at'         => time() + $expires_in,
					'obtained_at'        => time(),
					'last_refresh'       => 0,
					'last_refresh_error' => '',
				)
			)
		);
		self::after_token_change( $id );
		return $id;
	}

	/**
	 * Limpa estados que dependem do token antigo (alertas).
	 *
	 * @param string $id ID.
	 */
	private static function after_token_change( $id ) {
		foreach ( array( 'refresh_failed', 'token_expiring' ) as $type ) {
			delete_transient( 'wpig_alert_' . $type . '_' . $id );
		}
		delete_transient( WPIG_Token::PENDING_REFRESH );
	}

	/* ------------------------------------------------------------------ */
	/* Renovação                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Renova o token (somente provider instagram) se tiver mais de 24h e estiver perto de vencer
	 * ou tiver mais de 6 dias (ou se $force).
	 *
	 * @param string $id    ID.
	 * @param bool   $force Ignora a janela de 6 dias.
	 * @return true|false|WP_Error true = renovado, false = não era necessário.
	 */
	public static function maybe_refresh( $id, $force = false ) {
		$acc = self::get( $id );
		if ( ! $acc || '' === $acc['token'] ) {
			return new WP_Error( 'wpig_not_connected', __( 'Nenhuma conta do Instagram conectada.', 'wp-instagram-feed' ) );
		}
		$id = $acc['id'];

		if ( self::expired( $acc ) ) {
			$error = new WP_Error( 'wpig_expired', __( 'O token do Instagram expirou. Reconecte a conta.', 'wp-instagram-feed' ) );
			if ( 'instagram' === $acc['provider'] ) {
				self::record_refresh_error( $id, $error );
			}
			return $error;
		}

		if ( 'facebook' === $acc['provider'] || 0 === (int) $acc['expires_at'] ) {
			return false;
		}

		$token = WPIG_Crypto::decrypt( $acc['token'] );
		if ( false === $token ) {
			$error = new WP_Error( 'wpig_unreadable', __( 'Não foi possível descriptografar o token (as chaves do wp-config podem ter mudado). Reconecte a conta.', 'wp-instagram-feed' ) );
			self::record_refresh_error( $id, $error );
			return $error;
		}

		$issued = max( (int) $acc['obtained_at'], (int) $acc['last_refresh'] );
		if ( time() - $issued < self::MIN_REFRESH_AGE ) {
			return false;
		}
		if ( ! $force && ! self::is_expiring( $id ) && time() - $issued < 6 * DAY_IN_SECONDS ) {
			return false;
		}

		$result = WPIG_API::refresh_token( $token );
		if ( is_wp_error( $result ) ) {
			self::record_refresh_error( $id, $result );
			return $result;
		}

		$expires_in = (int) $result['expires_in'] > 0 ? (int) $result['expires_in'] : self::DEFAULT_LIFETIME;
		self::update(
			$id,
			array(
				'token'              => $result['access_token'],
				'expires_at'         => time() + $expires_in,
				'last_refresh'       => time(),
				'last_refresh_error' => '',
			)
		);
		return true;
	}

	/**
	 * Renova todas as contas e alerta as que seguem perto de expirar.
	 *
	 * @param bool $force Força.
	 * @return array id => resultado de maybe_refresh().
	 */
	public static function refresh_all( $force = false ) {
		$results = array();
		foreach ( self::all() as $id => $acc ) {
			if ( '' === $acc['token'] ) {
				continue;
			}
			$results[ $id ] = self::maybe_refresh( $id, $force );

			if ( ! is_wp_error( $results[ $id ] ) && self::is_expiring( $id ) ) {
				WPIG_Cron::send_alert(
					'token_expiring_' . $id,
					__( 'Token do Instagram perto de expirar', 'wp-instagram-feed' ),
					sprintf(
						/* translators: 1: @usuário, 2: dias restantes */
						__( "O token de acesso da conta @%1\$s expira em %2\$d dia(s) e não pôde ser renovado automaticamente.\n\nAcesse o painel e reconecte a conta.", 'wp-instagram-feed' ),
						$acc['username'],
						max( 0, (int) self::days_left( $id ) )
					)
				);
			}
		}
		return $results;
	}

	/**
	 * @param string   $id    ID.
	 * @param WP_Error $error Erro.
	 */
	private static function record_refresh_error( $id, WP_Error $error ) {
		$acc = self::get( $id );
		if ( ! $acc ) {
			return;
		}
		self::update( $id, array( 'last_refresh_error' => $error->get_error_message() ) );

		WPIG_Cron::send_alert(
			'refresh_failed_' . $id,
			__( 'Falha ao renovar o token do Instagram', 'wp-instagram-feed' ),
			sprintf(
				/* translators: 1: @usuário, 2: mensagem de erro */
				__( "Não foi possível renovar o token de acesso da conta @%1\$s.\n\nErro: %2\$s\n\nAcesse o painel e reconecte a conta se necessário.", 'wp-instagram-feed' ),
				$acc['username'],
				$error->get_error_message()
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Migração 1.2 → 1.3                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Converte o token e os caches da 1.2 (conta única) para o formato de múltiplas contas.
	 * Idempotente: pode rodar várias vezes sem efeito colateral.
	 *
	 * @return string ID da conta migrada ('' se não havia dados).
	 */
	public static function migrate_legacy() {
		$token   = get_option( self::LEGACY_TOKEN, null );
		$profile = get_option( 'wpig_profile', null );
		$token   = is_array( $token ) ? $token : array();
		$profile = is_array( $profile ) ? $profile : array();

		$provider = isset( $token['provider'] ) && 'facebook' === $token['provider'] ? 'facebook' : 'instagram';
		$id       = '';
		foreach ( array(
			isset( $token['ig_user_id'] ) ? $token['ig_user_id'] : '',
			isset( $token['user_id'] ) ? $token['user_id'] : '',
			isset( $profile['user_id'] ) ? $profile['user_id'] : '',
		) as $candidate ) {
			$id = self::sanitize_id( $candidate );
			if ( '' !== $id ) {
				break;
			}
		}

		if ( '' === $id ) {
			// Sem como identificar a conta: nada a migrar (mantém tudo para reconexão manual).
			return '';
		}

		$settings = get_option( WPIG_Repository::OPT_SETTINGS, array() );
		$settings = is_array( $settings ) ? $settings : array();

		if ( ! empty( $token['token'] ) || ! self::exists( $id ) ) {
			$existing = self::get( $id );
			$record   = $existing ? $existing : self::defaults();
			$record   = array_merge(
				$record,
				array(
					'id'         => $id,
					'provider'   => $provider,
					'ig_user_id' => $id,
					'username'   => ! empty( $token['username'] ) ? (string) $token['username'] : ( isset( $profile['username'] ) ? (string) $profile['username'] : $record['username'] ),
					'name'       => isset( $profile['name'] ) ? (string) $profile['name'] : $record['name'],
				)
			);
			if ( ! empty( $token['token'] ) ) {
				$record['token']              = (string) $token['token'];
				$record['expires_at']         = isset( $token['expires_at'] ) ? max( 0, (int) $token['expires_at'] ) : 0;
				$record['obtained_at']        = isset( $token['obtained_at'] ) ? (int) $token['obtained_at'] : 0;
				$record['last_refresh']       = isset( $token['last_refresh'] ) ? (int) $token['last_refresh'] : 0;
				$record['last_refresh_error'] = isset( $token['last_refresh_error'] ) ? (string) $token['last_refresh_error'] : '';
			}
			self::store( $record );
		}

		// Caches: só copia se a conta ainda não tem o cache novo.
		$map = array(
			'wpig_profile'     => 'profile',
			'wpig_media'       => 'media',
			'wpig_comments'    => 'comments',
			'wpig_sync_status' => 'sync_status',
		);
		foreach ( $map as $old => $kind ) {
			$value = get_option( $old, null );
			if ( null === $value ) {
				continue;
			}
			$new = self::option_name( $kind, $id );
			if ( null === get_option( $new, null ) ) {
				update_option( $new, $value, false );
			}
		}

		// Imagens: uploads/wp-instagram-feed/*.jpg → uploads/wp-instagram-feed/{id}/.
		$moved = self::migrate_files( $id );
		if ( ! $moved ) {
			self::update( $id, array( 'legacy_files' => true ) );
		}

		// Ocultos.
		if ( ! empty( $settings['hidden_ids'] ) && is_array( $settings['hidden_ids'] ) ) {
			$hidden = get_option( self::OPT_HIDDEN, array() );
			$hidden = is_array( $hidden ) ? $hidden : array();
			$merged = array_merge( isset( $hidden[ $id ] ) ? (array) $hidden[ $id ] : array(), $settings['hidden_ids'] );

			$hidden[ $id ] = array_values( array_unique( array_filter( array_map( 'strval', $merged ) ) ) );
			update_option( self::OPT_HIDDEN, $hidden, false );
		}

		$settings = get_option( WPIG_Repository::OPT_SETTINGS, array() );
		$settings = is_array( $settings ) ? $settings : array();
		unset( $settings['hidden_ids'] );
		if ( empty( $settings['default_account'] ) || ! self::exists( $settings['default_account'] ) ) {
			$settings['default_account'] = $id;
		}
		if ( ! isset( $settings['site_stats'] ) ) {
			$settings['site_stats'] = true;
		}
		update_option( WPIG_Repository::OPT_SETTINGS, $settings );

		foreach ( array_keys( $map ) as $old ) {
			delete_option( $old );
		}
		delete_option( self::LEGACY_TOKEN );

		self::$memo = null;
		WPIG_Repository::flush();
		return $id;
	}

	/**
	 * Move as imagens da raiz da pasta de cache para a subpasta da conta.
	 *
	 * @param string $id ID.
	 * @return bool false se algum arquivo não pôde ser colocado na subpasta.
	 */
	private static function migrate_files( $id ) {
		$root = WPIG_Sync::get_upload_path();
		if ( ! is_dir( $root ) ) {
			return true;
		}
		$files = @scandir( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $files ) {
			return false;
		}
		$images = array();
		foreach ( $files as $file ) {
			if ( preg_match( '/^[A-Za-z0-9_\-]+\.(jpe?g|webp)$/i', $file ) && is_file( $root . $file ) ) {
				$images[] = $file;
			}
		}
		if ( empty( $images ) ) {
			return true;
		}

		$dest = WPIG_Sync::ensure_upload_dir( $id );
		if ( is_wp_error( $dest ) ) {
			return false;
		}

		$ok = true;
		foreach ( $images as $file ) {
			$from = $root . $file;
			$to   = $dest . $file;
			if ( file_exists( $to ) ) {
				@unlink( $from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				continue;
			}
			if ( @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				continue;
			}
			if ( @copy( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				@unlink( $from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				continue;
			}
			$ok = false;
		}
		return $ok;
	}

	/**
	 * Limpa o memo interno.
	 */
	public static function flush() {
		self::$memo = null;
	}
}
