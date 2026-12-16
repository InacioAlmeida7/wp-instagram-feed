<?php
/**
 * Cliente HTTP da API do Instagram: modo "instagram" (graph.instagram.com, login do Instagram)
 * e modo "facebook" (graph.facebook.com, login unificado / token de usuário do sistema).
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

class WPIG_API {

	const GRAPH_HOST    = 'graph.instagram.com';
	const FB_GRAPH_HOST = 'graph.facebook.com';
	const FB_VERSION    = 'v23.0';
	const AUTHORIZE_URL = 'https://www.instagram.com/oauth/authorize';
	const TOKEN_URL     = 'https://api.instagram.com/oauth/access_token';
	const SCOPES        = 'instagram_business_basic,instagram_business_manage_comments';
	const TIMEOUT       = 15;

	const PROFILE_FIELDS    = 'user_id,username,name,profile_picture_url,followers_count,follows_count,media_count,biography';
	const FB_PROFILE_FIELDS = 'id,username,name,profile_picture_url,followers_count,follows_count,media_count,biography';
	const MEDIA_FIELDS    = 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp,like_count,comments_count,children{id,media_type,media_url,thumbnail_url}';
	const COMMENT_FIELDS  = 'id,text,username,timestamp,like_count,replies{id,text,username,timestamp}';

	/**
	 * URL base do Graph (versão opcional via filtro `wpig_api_version`, ex.: 'v23.0').
	 *
	 * @return string
	 */
	public static function graph_base() {
		$version = trim( (string) apply_filters( 'wpig_api_version', '' ), '/' );
		return 'https://' . self::GRAPH_HOST . ( '' !== $version ? '/' . $version : '' );
	}

	/**
	 * Parâmetros de conexão: URL base e "nó do usuário" ('me' no modo instagram, ID da conta IG no modo facebook).
	 *
	 * @param array|string|null $conn Conexão explícita (provider, ig_user_id), ID de conta, ou null/'' para a conta padrão.
	 * @return array ['provider'=>string,'base'=>string,'node'=>string]
	 */
	public static function connection( $conn = null ) {
		if ( ! is_array( $conn ) ) {
			$id   = null === $conn || '' === (string) $conn ? WPIG_Accounts::default_id() : (string) $conn;
			$conn = WPIG_Accounts::connection( $id );
		}
		$provider = isset( $conn['provider'] ) && 'facebook' === $conn['provider'] ? 'facebook' : 'instagram';

		if ( 'facebook' === $provider ) {
			return array(
				'provider' => 'facebook',
				'base'     => 'https://' . self::FB_GRAPH_HOST . '/' . self::FB_VERSION,
				'node'     => isset( $conn['ig_user_id'] ) ? (string) $conn['ig_user_id'] : '',
			);
		}

		return array(
			'provider' => 'instagram',
			'base'     => self::graph_base(),
			'node'     => 'me',
		);
	}

	/**
	 * Monta a URL de uma chamada ao Graph, com token e (modo facebook) appsecret_proof.
	 *
	 * @param array  $conn  Resultado de connection().
	 * @param string $path  Caminho relativo (ex.: '/me/media') ou URL absoluta.
	 * @param array  $query Parâmetros (já codificados).
	 * @param string $token Token de acesso.
	 * @return string
	 */
	public static function build_url( array $conn, $path, array $query, $token ) {
		$url = 0 === strpos( $path, 'https://' ) ? $path : $conn['base'] . $path;
		if ( false === strpos( $url, 'access_token=' ) ) {
			$query['access_token'] = rawurlencode( $token );
		}
		if ( 'facebook' === $conn['provider'] ) {
			$proof = self::appsecret_proof( $token );
			if ( '' !== $proof ) {
				$query['appsecret_proof'] = $proof;
			}
		}
		return empty( $query ) ? $url : add_query_arg( $query, $url );
	}

	/**
	 * HMAC-SHA256 do token com o App Secret ('' se o secret não estiver definido).
	 */
	public static function appsecret_proof( $token ) {
		$secret = WPIG_Token::get_app_secret();
		return '' === $secret ? '' : hash_hmac( 'sha256', (string) $token, $secret );
	}

	/**
	 * Lista as Páginas do usuário e retorna as contas do Instagram vinculadas (modo facebook).
	 *
	 * @return array|WP_Error Lista de ['id','username','page'].
	 */
	public static function fb_find_ig_accounts( $token ) {
		$conn = self::connection( array( 'provider' => 'facebook' ) );
		$url  = self::build_url(
			$conn,
			'/me/accounts',
			array(
				'fields' => rawurlencode( 'name,instagram_business_account{id,username,name,profile_picture_url}' ),
				'limit'  => 100,
			),
			$token
		);
		$data = self::request( $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$accounts = array();
		if ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
			foreach ( $data['data'] as $page ) {
				if ( is_array( $page ) && ! empty( $page['instagram_business_account']['id'] ) ) {
					$accounts[] = array(
						'id'       => (string) $page['instagram_business_account']['id'],
						'username' => isset( $page['instagram_business_account']['username'] ) ? (string) $page['instagram_business_account']['username'] : '',
						'name'     => isset( $page['instagram_business_account']['name'] ) ? (string) $page['instagram_business_account']['name'] : '',
						'avatar'   => isset( $page['instagram_business_account']['profile_picture_url'] ) ? (string) $page['instagram_business_account']['profile_picture_url'] : '',
						'page'     => isset( $page['name'] ) ? (string) $page['name'] : '',
					);
				}
			}
		}
		return $accounts;
	}

	/**
	 * Consulta /debug_token (modo facebook). Requer App ID e App Secret.
	 *
	 * @return array|WP_Error ['expires_at'=>int (0 = nunca),'scopes'=>array,'is_valid'=>bool]
	 */
	public static function fb_debug_token( $token, $app_id, $app_secret ) {
		$url  = add_query_arg(
			array(
				'input_token'  => rawurlencode( $token ),
				'access_token' => rawurlencode( $app_id . '|' . $app_secret ),
			),
			'https://' . self::FB_GRAPH_HOST . '/' . self::FB_VERSION . '/debug_token'
		);
		$data = self::request( $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
			return new WP_Error( 'wpig_bad_debug', __( 'Resposta inesperada ao inspecionar o token.', 'wp-instagram-feed' ) );
		}
		$d = $data['data'];
		return array(
			'expires_at' => isset( $d['expires_at'] ) ? (int) $d['expires_at'] : 0,
			'scopes'     => isset( $d['scopes'] ) && is_array( $d['scopes'] ) ? array_map( 'strval', $d['scopes'] ) : array(),
			'is_valid'   => ! isset( $d['is_valid'] ) || (bool) $d['is_valid'],
		);
	}

	/**
	 * URL de autorização OAuth.
	 *
	 * @param string $app_id       ID do app Instagram.
	 * @param string $redirect_uri URI de redirecionamento cadastrada na Meta.
	 * @param string $state        Valor anti-CSRF.
	 * @return string
	 */
	public static function get_authorize_url( $app_id, $redirect_uri, $state ) {
		return add_query_arg(
			array(
				'client_id'     => rawurlencode( $app_id ),
				'redirect_uri'  => rawurlencode( $redirect_uri ),
				'response_type' => 'code',
				'scope'         => rawurlencode( (string) apply_filters( 'wpig_oauth_scopes', self::SCOPES ) ),
				'state'         => rawurlencode( $state ),
			),
			self::AUTHORIZE_URL
		);
	}

	/**
	 * Troca o código de autorização por um token de curta duração.
	 *
	 * @return array|WP_Error ['access_token'=>string,'user_id'=>string]
	 */
	public static function exchange_code( $code, $app_id, $app_secret, $redirect_uri ) {
		$code = self::clean_code( $code );

		$data = self::request(
			self::TOKEN_URL,
			'POST',
			array(
				'client_id'     => $app_id,
				'client_secret' => $app_secret,
				'grant_type'    => 'authorization_code',
				'redirect_uri'  => $redirect_uri,
				'code'          => $code,
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( isset( $data['data'][0] ) && is_array( $data['data'][0] ) ) {
			$data = $data['data'][0];
		}

		if ( empty( $data['access_token'] ) ) {
			return new WP_Error( 'wpig_no_token', __( 'O Instagram não retornou um token de acesso.', 'wp-instagram-feed' ) );
		}

		return array(
			'access_token' => (string) $data['access_token'],
			'user_id'      => isset( $data['user_id'] ) ? (string) $data['user_id'] : '',
		);
	}

	/**
	 * Troca o token curto por um de longa duração (60 dias).
	 *
	 * @return array|WP_Error ['access_token'=>string,'expires_in'=>int]
	 */
	public static function exchange_long_lived( $short_token, $app_secret ) {
		$url  = add_query_arg(
			array(
				'grant_type'    => 'ig_exchange_token',
				'client_secret' => rawurlencode( $app_secret ),
				'access_token'  => rawurlencode( $short_token ),
			),
			'https://' . self::GRAPH_HOST . '/access_token'
		);
		$data = self::request( $url );

		return self::parse_token_response( $data );
	}

	/**
	 * Renova um token de longa duração (precisa ter mais de 24h).
	 *
	 * @return array|WP_Error ['access_token'=>string,'expires_in'=>int]
	 */
	public static function refresh_token( $token ) {
		$url  = add_query_arg(
			array(
				'grant_type'   => 'ig_refresh_token',
				'access_token' => rawurlencode( $token ),
			),
			'https://' . self::GRAPH_HOST . '/refresh_access_token'
		);
		$data = self::request( $url );

		return self::parse_token_response( $data );
	}

	/**
	 * Perfil da conta conectada.
	 *
	 * @return array|WP_Error
	 */
	public static function get_profile( $token, $conn = null ) {
		$conn = self::connection( $conn );
		if ( '' === $conn['node'] ) {
			return new WP_Error( 'wpig_no_ig_id', __( 'ID da conta do Instagram não configurado.', 'wp-instagram-feed' ) );
		}
		$fields = 'facebook' === $conn['provider'] ? self::FB_PROFILE_FIELDS : self::PROFILE_FIELDS;
		$url    = self::build_url( $conn, '/' . rawurlencode( $conn['node'] ), array( 'fields' => rawurlencode( $fields ) ), $token );

		$data = self::request( $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['username'] ) ) {
			return new WP_Error( 'wpig_bad_profile', __( 'Resposta inesperada da API ao consultar o perfil.', 'wp-instagram-feed' ) );
		}
		if ( 'facebook' === $conn['provider'] && empty( $data['user_id'] ) && ! empty( $data['id'] ) ) {
			$data['user_id'] = (string) $data['id'];
		}

		return $data;
	}

	/**
	 * Lista de mídias, seguindo a paginação até atingir $limit itens.
	 *
	 * @param string     $token Token de acesso.
	 * @param int        $limit Quantidade desejada.
	 * @param array|null $conn  Conexão (null = salva).
	 * @return array|WP_Error Lista de itens crus da API.
	 */
	public static function get_media( $token, $limit, $conn = null ) {
		$conn  = self::connection( $conn );
		if ( '' === $conn['node'] ) {
			return new WP_Error( 'wpig_no_ig_id', __( 'ID da conta do Instagram não configurado.', 'wp-instagram-feed' ) );
		}
		$limit = max( 1, (int) $limit );
		$url   = self::build_url(
			$conn,
			'/' . rawurlencode( $conn['node'] ) . '/media',
			array(
				'fields' => rawurlencode( self::MEDIA_FIELDS ),
				'limit'  => min( 25, $limit ),
			),
			$token
		);

		$items = array();
		$pages = 0;

		while ( $url && count( $items ) < $limit && $pages < 10 ) {
			$data = self::request( $url );
			if ( is_wp_error( $data ) ) {
				if ( empty( $items ) ) {
					return $data;
				}
				break;
			}

			if ( ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
				if ( empty( $items ) ) {
					return new WP_Error( 'wpig_bad_media', __( 'Resposta inesperada da API ao consultar as publicações.', 'wp-instagram-feed' ) );
				}
				break;
			}

			foreach ( $data['data'] as $item ) {
				if ( is_array( $item ) && ! empty( $item['id'] ) ) {
					$items[] = $item;
				}
			}

			$pages++;
			$url = '';
			if ( ! empty( $data['paging']['next'] ) ) {
				$url = self::safe_next_url( $data['paging']['next'], $conn );
				if ( '' !== $url && 'facebook' === $conn['provider'] ) {
					$url = self::build_url( $conn, $url, array(), $token );
				}
			}
		}

		return array_slice( $items, 0, $limit );
	}

	/**
	 * Comentários de uma mídia.
	 *
	 * @return array|WP_Error Lista de comentários crus da API.
	 */
	public static function get_comments( $token, $media_id, $limit, $conn = null ) {
		$conn = self::connection( $conn );
		$url  = self::build_url(
			$conn,
			'/' . rawurlencode( (string) $media_id ) . '/comments',
			array(
				'fields' => rawurlencode( self::COMMENT_FIELDS ),
				'limit'  => max( 1, min( 50, (int) $limit ) ),
			),
			$token
		);

		$data = self::request( $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		return ( isset( $data['data'] ) && is_array( $data['data'] ) ) ? $data['data'] : array();
	}

	/**
	 * Consulta /{nó}/insights (conta ou mídia). Parâmetros já em formato de query (não codificados).
	 *
	 * @param string            $token  Token.
	 * @param string            $node   ID da conta IG (modo facebook), 'me' (modo instagram) ou ID da mídia.
	 * @param array             $params metric, period, metric_type, breakdown, timeframe, since, until.
	 * @param array|string|null $conn   Conexão.
	 * @return array|WP_Error Lista `data` da resposta.
	 */
	public static function get_insights( $token, $node, array $params, $conn = null ) {
		$conn  = self::connection( $conn );
		$node  = (string) $node;
		$query = array();
		foreach ( $params as $key => $value ) {
			$query[ $key ] = rawurlencode( (string) $value );
		}
		if ( '' === $node ) {
			$node = $conn['node'];
		}
		if ( '' === $node ) {
			return new WP_Error( 'wpig_no_ig_id', __( 'ID da conta do Instagram não configurado.', 'wp-instagram-feed' ) );
		}
		$url  = self::build_url( $conn, '/' . rawurlencode( $node ) . '/insights', $query, $token );
		$data = self::request( $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return ( isset( $data['data'] ) && is_array( $data['data'] ) ) ? $data['data'] : array();
	}

	/**
	 * Indica se o erro é de permissão (escopo não concedido, recurso indisponível etc.).
	 *
	 * @param WP_Error $error Erro.
	 * @return bool
	 */
	public static function is_permission_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$data = $error->get_error_data();
		$code = is_array( $data ) && isset( $data['api_code'] ) ? (int) $data['api_code'] : 0;
		return in_array( $code, array( 3, 10 ), true ) || ( $code >= 200 && $code <= 299 );
	}

	/**
	 * Indica se o erro é de token inválido/expirado.
	 *
	 * @param WP_Error $error Erro.
	 * @return bool
	 */
	public static function is_token_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['api_code'] ) && in_array( (int) $data['api_code'], array( 102, 190 ), true );
	}

	/**
	 * Requisição HTTP com tratamento uniforme de erros.
	 *
	 * @param string $url    URL completa.
	 * @param string $method GET|POST.
	 * @param array  $body   Corpo (POST).
	 * @return array|WP_Error JSON decodificado.
	 */
	public static function request( $url, $method = 'GET', $body = array() ) {
		$args = array(
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'user-agent'  => 'WP-Instagram-Feed/' . ( defined( 'WPIG_VERSION' ) ? WPIG_VERSION : '1' ) . '; ' . home_url( '/' ),
			'headers'     => array( 'Accept' => 'application/json' ),
		);

		if ( 'POST' === $method ) {
			$args['body'] = $body;
			$response     = wp_safe_remote_post( $url, $args );
		} else {
			$response = wp_safe_remote_get( $url, $args );
		}

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'wpig_http_error',
				/* translators: %s: mensagem de erro HTTP */
				sprintf( __( 'Falha de comunicação com o Instagram: %s', 'wp-instagram-feed' ), self::mask( $response->get_error_message() ) )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true, 512, JSON_BIGINT_AS_STRING );

		if ( is_array( $data ) ) {
			$error = self::extract_error( $data, $status );
			if ( $error ) {
				return $error;
			}
		}

		if ( 200 !== $status ) {
			return new WP_Error(
				'wpig_http_status',
				/* translators: %d: código HTTP */
				sprintf( __( 'O Instagram respondeu com o código HTTP %d.', 'wp-instagram-feed' ), $status ),
				array( 'status' => $status )
			);
		}

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'wpig_bad_json', __( 'Resposta inválida (JSON) recebida do Instagram.', 'wp-instagram-feed' ) );
		}

		return $data;
	}

	/**
	 * Converte o JSON de erro da API (formatos Graph e OAuth antigo) em WP_Error.
	 *
	 * @return WP_Error|null
	 */
	private static function extract_error( array $data, $status ) {
		if ( isset( $data['error'] ) ) {
			$err = is_array( $data['error'] ) ? $data['error'] : array( 'message' => (string) $data['error'] );
			$msg = isset( $err['message'] ) ? (string) $err['message'] : '';
			if ( '' === $msg && isset( $data['error_description'] ) ) {
				$msg = (string) $data['error_description'];
			}
			return self::api_error( $msg, isset( $err['code'] ) ? (int) $err['code'] : 0, isset( $err['type'] ) ? (string) $err['type'] : '', $status );
		}

		if ( isset( $data['error_type'] ) || isset( $data['error_message'] ) ) {
			return self::api_error(
				isset( $data['error_message'] ) ? (string) $data['error_message'] : '',
				isset( $data['code'] ) ? (int) $data['code'] : 0,
				isset( $data['error_type'] ) ? (string) $data['error_type'] : '',
				$status
			);
		}

		return null;
	}

	private static function api_error( $message, $code, $type, $status ) {
		if ( '' === $message ) {
			$message = __( 'Erro desconhecido.', 'wp-instagram-feed' );
		}
		return new WP_Error(
			'wpig_api_error',
			/* translators: 1: mensagem do Instagram, 2: código do erro */
			sprintf( __( 'Erro da API do Instagram: %1$s (código %2$d)', 'wp-instagram-feed' ), self::mask( $message ), $code ),
			array(
				'api_code' => $code,
				'type'     => $type,
				'status'   => (int) $status,
			)
		);
	}

	/**
	 * @param array|WP_Error $data Resposta.
	 * @return array|WP_Error
	 */
	private static function parse_token_response( $data ) {
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['access_token'] ) ) {
			return new WP_Error( 'wpig_no_token', __( 'O Instagram não retornou um token de acesso.', 'wp-instagram-feed' ) );
		}
		return array(
			'access_token' => (string) $data['access_token'],
			'expires_in'   => isset( $data['expires_in'] ) ? (int) $data['expires_in'] : 0,
		);
	}

	/**
	 * Remove o sufixo "#_" que o Instagram anexa ao código.
	 */
	public static function clean_code( $code ) {
		$code = trim( (string) $code );
		$pos  = strpos( $code, '#' );
		if ( false !== $pos ) {
			$code = substr( $code, 0, $pos );
		}
		return $code;
	}

	/**
	 * Só segue URLs de paginação HTTPS do próprio host do Graph, sem userinfo nem porta não padrão.
	 *
	 * @param string $url  URL de paginação.
	 * @param array  $conn Conexão.
	 * @return string
	 */
	public static function safe_next_url( $url, array $conn ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$scheme   = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		$host     = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		$expected = isset( $conn['provider'] ) && 'facebook' === $conn['provider'] ? self::FB_GRAPH_HOST : self::GRAPH_HOST;
		if ( 'https' !== $scheme || $expected !== $host || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			return '';
		}
		return (string) $url;
	}

	/**
	 * Valida se a URL de mídia aponta para HTTPS em um host oficial da CDN da Meta/Instagram.
	 *
	 * @param string $url URL de mídia.
	 * @return bool
	 */
	public static function is_allowed_media_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		if ( 'https' !== $scheme || '' === $host || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			return false;
		}
		$allowed = (array) apply_filters( 'wpig_allowed_media_hosts', array( 'cdninstagram.com', 'fbcdn.net', 'instagram.com' ) );
		foreach ( $allowed as $domain ) {
			$domain = strtolower( ltrim( (string) $domain, '.' ) );
			if ( '' === $domain ) {
				continue;
			}
			if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Oculta tokens que eventualmente apareçam em mensagens de erro.
	 */
	public static function mask( $text ) {
		return (string) preg_replace( '/(access_token=|client_secret=|input_token=|appsecret_proof=)[^&\s"]+/i', '$1***', (string) $text );
	}
}
