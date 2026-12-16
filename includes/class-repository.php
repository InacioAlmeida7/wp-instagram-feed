<?php
/**
 * Leitura do cache local para o frontend e o painel. Nunca faz chamadas HTTP.
 * Todos os métodos de leitura aceitam `$account` = ID numérico OU @username ('' = conta padrão).
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

class WPIG_Repository {

	const OPT_SETTINGS = 'wpig_settings';

	/** Prefixos 1.2 (por conta, o nome real é {prefixo}_{id}; ver WPIG_Accounts::option_name()). */
	const OPT_PROFILE  = 'wpig_profile';
	const OPT_MEDIA    = 'wpig_media';
	const OPT_COMMENTS = 'wpig_comments';
	const OPT_STATUS   = 'wpig_sync_status';

	/** @var array id => lista visível */
	private static $visible = array();

	/** @var string|null */
	private static $base_url = null;

	/** @var array Memo de resolve_account(). */
	private static $resolved = array();

	/** @var int Site ao qual os memos pertencem (multisite + switch_to_blog). */
	private static $memo_blog = 0;

	/**
	 * Configurações com valores padrão.
	 * `hidden_ids` é mantido por compatibilidade (ocultos da conta padrão; somente leitura).
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::OPT_SETTINGS, array() );
		$saved = is_array( $saved ) ? $saved : array();

		$settings = array_merge( self::default_settings(), $saved );

		$settings['posts_to_sync']     = max( 1, min( 50, (int) $settings['posts_to_sync'] ) );
		$settings['comments_per_post'] = max( 0, min( 50, (int) $settings['comments_per_post'] ) );
		$settings['caption_length']    = max( 20, min( 2200, (int) $settings['caption_length'] ) );
		$settings['site_stats']        = ! empty( $settings['site_stats'] ) && 'no' !== $settings['site_stats'];
		if ( ! in_array( $settings['sync_interval'], array( 'wpig_15min', 'wpig_30min', 'hourly', 'twicedaily', 'daily' ), true ) ) {
			$settings['sync_interval'] = 'hourly';
		}
		if ( ! in_array( $settings['stories_interval'], array( 'wpig_15min', 'wpig_30min', 'hourly', 'off' ), true ) ) {
			$settings['stories_interval'] = 'wpig_15min';
		}
		if ( ! in_array( $settings['cron_mode'], array( 'server', 'admin', 'visits' ), true ) ) {
			$settings['cron_mode'] = 'visits';
		}
		if ( '' === (string) $settings['alert_email'] ) {
			$settings['alert_email'] = (string) get_option( 'admin_email' );
		}
		$settings['default_account'] = WPIG_Accounts::default_id();
		$settings['hidden_ids']      = self::get_hidden_ids( $settings['default_account'] );

		return $settings;
	}

	/**
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'app_id'            => '',
			'posts_to_sync'     => 24,
			'sync_interval'     => 'hourly',
			'stories_interval'  => 'wpig_15min',
			'cron_mode'         => 'visits',
			'comments_per_post' => 20,
			'hidden_ids'        => array(),
			'alert_email'       => '',
			'caption_length'    => 120,
			'default_account'   => '',
			'site_stats'        => true,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Contas                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Contas cadastradas, no formato para a UI.
	 *
	 * @return array Lista de ['id','username','name','label','avatar_url','provider','connected','expires_at','last_sync','media_count_cached','is_default'].
	 */
	public static function get_accounts() {
		$default = WPIG_Accounts::default_id();
		$out     = array();
		foreach ( WPIG_Accounts::all() as $id => $acc ) {
			$profile = self::get_profile( $id );
			$status  = self::get_sync_status( $id );
			$out[]   = array(
				'id'                 => (string) $id,
				'username'           => '' !== $acc['username'] ? $acc['username'] : ( $profile ? $profile['username'] : '' ),
				'name'               => '' !== $acc['name'] ? $acc['name'] : ( $profile ? $profile['name'] : '' ),
				'label'              => (string) $acc['label'],
				'avatar_url'         => $profile ? $profile['avatar_url'] : '',
				'provider'           => $acc['provider'],
				'connected'          => WPIG_Accounts::is_connected( $id ),
				'expires_at'         => (int) $acc['expires_at'],
				'last_sync'          => (int) $status['last_success'],
				'media_count_cached' => count( self::raw_media( $id ) ),
				'is_default'         => (string) $id === $default,
			);
		}
		return $out;
	}

	/**
	 * Resolve ID ou @username para o ID da conta.
	 *
	 * @param string $account ID, username (com ou sem @) ou '' (padrão).
	 * @return string ID ou '' se não encontrada.
	 */
	public static function resolve_account( $account = '' ) {
		$account = trim( (string) $account );
		if ( '' === $account ) {
			return WPIG_Accounts::default_id();
		}
		self::check_blog();
		if ( isset( self::$resolved[ $account ] ) ) {
			return self::$resolved[ $account ];
		}

		$found = '';
		if ( preg_match( '/^\d+$/', $account ) && WPIG_Accounts::exists( $account ) ) {
			$found = $account;
		} else {
			$name = strtolower( ltrim( $account, '@' ) );
			foreach ( WPIG_Accounts::all() as $id => $acc ) {
				$username = strtolower( (string) $acc['username'] );
				if ( '' === $username ) {
					$profile  = get_option( WPIG_Accounts::option_name( 'profile', $id ), array() );
					$username = is_array( $profile ) && isset( $profile['username'] ) ? strtolower( (string) $profile['username'] ) : '';
				}
				if ( '' !== $name && $username === $name ) {
					$found = (string) $id;
					break;
				}
			}
		}
		self::$resolved[ $account ] = $found;
		return $found;
	}

	/**
	 * @return string ID da conta padrão ('' se não houver contas).
	 */
	public static function get_default_account() {
		return WPIG_Accounts::default_id();
	}

	/**
	 * @param string $account Conta ('' = padrão).
	 * @return bool
	 */
	public static function is_connected( $account = '' ) {
		$id = self::resolve_account( $account );
		return '' !== $id && WPIG_Accounts::is_connected( $id );
	}

	/* ------------------------------------------------------------------ */
	/* Ocultos                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * @param string $account Conta ('' = padrão).
	 * @return string[]
	 */
	public static function get_hidden_ids( $account = '' ) {
		$id = self::resolve_account( $account );
		if ( '' === $id ) {
			return array();
		}
		$all = get_option( WPIG_Accounts::OPT_HIDDEN, array() );
		if ( ! is_array( $all ) || empty( $all[ $id ] ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( array_map( 'strval', (array) $all[ $id ] ) ) ) );
	}

	/**
	 * Define a lista de publicações ocultas da conta.
	 *
	 * @param string $account Conta (ID ou username; '' = padrão).
	 * @param array  $ids     IDs de mídia.
	 * @return bool
	 */
	public static function set_hidden_ids( $account, $ids ) {
		$id = self::resolve_account( $account );
		if ( '' === $id ) {
			return false;
		}
		$clean = array();
		foreach ( (array) $ids as $media_id ) {
			$media_id = preg_replace( '/[^0-9A-Za-z_\-]/', '', (string) $media_id );
			if ( '' !== $media_id ) {
				$clean[ $media_id ] = true;
			}
		}
		$all = get_option( WPIG_Accounts::OPT_HIDDEN, array() );
		$all = is_array( $all ) ? $all : array();
		if ( empty( $clean ) ) {
			unset( $all[ $id ] );
		} else {
			$all[ $id ] = array_map( 'strval', array_keys( $clean ) );
		}
		update_option( WPIG_Accounts::OPT_HIDDEN, $all, false );
		self::flush();
		return true;
	}

	/**
	 * Comentários ocultos da conta (option wpig_hidden_comments_{conta}).
	 *
	 * @param string $account Conta ('' = padrão).
	 * @return array comment_id => true
	 */
	public static function get_hidden_comments( $account = '' ) {
		$id = self::resolve_account( $account );
		if ( '' === $id ) {
			return array();
		}
		$raw = get_option( WPIG_Accounts::option_name( 'hidden_comments', $id ), array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $cid => $on ) {
			if ( $on ) {
				$out[ (string) $cid ] = true;
			}
		}
		return $out;
	}

	/**
	 * Define os comentários ocultos da conta.
	 *
	 * @param string $account Conta.
	 * @param array  $ids     IDs de comentários/respostas.
	 * @return bool
	 */
	public static function set_hidden_comments( $account, $ids ) {
		$id = self::resolve_account( $account );
		if ( '' === $id ) {
			return false;
		}
		$clean = array();
		foreach ( (array) $ids as $cid ) {
			$cid = self::clean_comment_id( $cid );
			if ( '' !== $cid ) {
				$clean[ $cid ] = true;
			}
		}
		$name = WPIG_Accounts::option_name( 'hidden_comments', $id );
		if ( empty( $clean ) ) {
			delete_option( $name );
		} else {
			update_option( $name, $clean, false );
		}
		self::flush();
		return true;
	}

	/**
	 * @param mixed $cid ID de comentário.
	 * @return string
	 */
	public static function clean_comment_id( $cid ) {
		return substr( preg_replace( '/[^0-9A-Za-z_\-]/', '', (string) $cid ), 0, 80 );
	}

	/**
	 * ID de uma resposta (caches antigos não guardavam o ID: usa um hash estável).
	 *
	 * @param string $parent_id ID do comentário pai.
	 * @param array  $reply     Resposta.
	 * @return string
	 */
	public static function reply_id( $parent_id, array $reply ) {
		if ( ! empty( $reply['id'] ) ) {
			return self::clean_comment_id( $reply['id'] );
		}
		$ts   = isset( $reply['timestamp'] ) ? (int) $reply['timestamp'] : 0;
		$user = isset( $reply['username'] ) ? (string) $reply['username'] : '';
		$text = isset( $reply['text'] ) ? (string) $reply['text'] : '';
		return self::clean_comment_id( $parent_id ) . '-r' . substr( md5( $ts . '|' . $user . '|' . $text ), 0, 12 );
	}

	/* ------------------------------------------------------------------ */
	/* Perfil, mídias, comentários                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Perfil em cache.
	 *
	 * @param string $account Conta ('' = padrão).
	 * @return array|null
	 */
	public static function get_profile( $account = '' ) {
		$id = self::resolve_account( $account );
		if ( '' === $id ) {
			return null;
		}
		$raw = get_option( WPIG_Accounts::option_name( 'profile', $id ), array() );
		if ( ! is_array( $raw ) || empty( $raw['username'] ) ) {
			return null;
		}

		$avatar = '';
		if ( ! empty( $raw['avatar_file'] ) ) {
			$avatar = self::file_url( $raw['avatar_file'], $id );
			if ( '' !== $avatar && ! empty( $raw['avatar_ver'] ) ) {
				$avatar = add_query_arg( 'v', rawurlencode( (string) $raw['avatar_ver'] ), $avatar );
			}
		}

		return array(
			'account_id'      => $id,
			'username'        => (string) $raw['username'],
			'name'            => isset( $raw['name'] ) ? (string) $raw['name'] : '',
			'avatar_url'      => $avatar,
			'followers_count' => isset( $raw['followers_count'] ) ? (int) $raw['followers_count'] : null,
			'follows_count'   => isset( $raw['follows_count'] ) ? (int) $raw['follows_count'] : null,
			'media_count'     => isset( $raw['media_count'] ) ? (int) $raw['media_count'] : null,
			'biography'       => isset( $raw['biography'] ) ? (string) $raw['biography'] : '',
			'profile_url'     => 'https://www.instagram.com/' . rawurlencode( (string) $raw['username'] ) . '/',
		);
	}

	/**
	 * Publicações visíveis (sem as ocultas), no formato do contrato.
	 *
	 * @param int    $limit   Quantidade (0 = todas).
	 * @param int    $offset  Deslocamento.
	 * @param string $account Conta ('' = padrão).
	 * @return array
	 */
	public static function get_media( $limit = 9, $offset = 0, $account = '' ) {
		$all    = self::visible_media( self::resolve_account( $account ) );
		$offset = max( 0, (int) $offset );
		$limit  = (int) $limit;

		return array_slice( $all, $offset, $limit > 0 ? $limit : null );
	}

	/**
	 * @param string $account Conta ('' = padrão).
	 * @return int
	 */
	public static function count_media( $account = '' ) {
		return count( self::visible_media( self::resolve_account( $account ) ) );
	}

	/**
	 * Todas as publicações em cache, inclusive ocultas (uso administrativo).
	 *
	 * @param string $account Conta ('' = padrão).
	 * @return array
	 */
	public static function get_all_media( $account = '' ) {
		$id    = self::resolve_account( $account );
		$items = array();
		foreach ( self::raw_media( $id ) as $raw ) {
			$post = self::format_post( $raw, $id );
			if ( $post ) {
				$items[] = $post;
			}
		}
		return $items;
	}

	/**
	 * IDs das publicações em cache (inclusive ocultas), sem formatar.
	 *
	 * @param string $account Conta ('' = padrão).
	 * @return string[]
	 */
	public static function get_media_ids( $account = '' ) {
		$ids = array();
		foreach ( self::raw_media( self::resolve_account( $account ) ) as $raw ) {
			if ( is_array( $raw ) && ! empty( $raw['id'] ) ) {
				$ids[] = (string) $raw['id'];
			}
		}
		return $ids;
	}

	/**
	 * Comentários em cache de uma publicação.
	 *
	 * @param string $media_id ID da mídia.
	 * @param string $account        Conta ('' = padrão).
	 * @param bool   $include_hidden Incluir comentários ocultos pela moderação (uso administrativo).
	 * @return array
	 */
	public static function get_comments( $media_id, $account = '', $include_hidden = false ) {
		$id       = self::resolve_account( $account );
		$media_id = (string) $media_id;
		if ( '' === $id ) {
			return array();
		}
		$all = get_option( WPIG_Accounts::option_name( 'comments', $id ), array() );

		if ( ! is_array( $all ) || empty( $all[ $media_id ]['items'] ) || ! is_array( $all[ $media_id ]['items'] ) ) {
			return array();
		}
		if ( in_array( $media_id, self::get_hidden_ids( $id ), true ) ) {
			return array();
		}

		$hidden = $include_hidden ? array() : self::get_hidden_comments( $id );

		$out = array();
		foreach ( $all[ $media_id ]['items'] as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$cid = isset( $c['id'] ) ? (string) $c['id'] : '';
			if ( '' !== $cid && isset( $hidden[ $cid ] ) ) {
				continue;
			}
			$replies = array();
			if ( ! empty( $c['replies'] ) && is_array( $c['replies'] ) ) {
				foreach ( $c['replies'] as $r ) {
					if ( ! is_array( $r ) ) {
						continue;
					}
					$rid = self::reply_id( $cid, $r );
					if ( '' !== $rid && isset( $hidden[ $rid ] ) ) {
						continue;
					}
					$replies[] = array(
						'id'        => $rid,
						'username'  => isset( $r['username'] ) ? (string) $r['username'] : '',
						'text'      => isset( $r['text'] ) ? (string) $r['text'] : '',
						'timestamp' => isset( $r['timestamp'] ) ? (int) $r['timestamp'] : 0,
					);
				}
			}
			$out[] = array(
				'id'         => $cid,
				'username'   => isset( $c['username'] ) ? (string) $c['username'] : '',
				'text'       => isset( $c['text'] ) ? (string) $c['text'] : '',
				'timestamp'  => isset( $c['timestamp'] ) ? (int) $c['timestamp'] : 0,
				'like_count' => isset( $c['like_count'] ) ? (int) $c['like_count'] : 0,
				'replies'    => $replies,
			);
		}

		return $out;
	}

	/**
	 * Status da última sincronização da conta.
	 *
	 * @param string $account Conta ('' = padrão).
	 * @return array
	 */
	public static function get_sync_status( $account = '' ) {
		$id     = self::resolve_account( $account );
		$status = '' === $id ? array() : get_option( WPIG_Accounts::option_name( 'sync_status', $id ), array() );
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

	/**
	 * Limpa os memos internos (após sincronizar, ocultar ou limpar cache).
	 */
	public static function flush() {
		self::$visible  = array();
		self::$base_url = null;
		self::$resolved = array();
		if ( class_exists( 'WPIG_Accounts' ) ) {
			WPIG_Accounts::flush();
		}
	}

	/**
	 * Descarta os memos se o site atual mudou (switch_to_blog).
	 */
	private static function check_blog() {
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		if ( $blog !== self::$memo_blog ) {
			self::flush();
			self::$memo_blog = $blog;
		}
	}

	/**
	 * URL pública de um arquivo da pasta de cache da conta.
	 *
	 * @param string $file    Nome do arquivo.
	 * @param string $account ID da conta ('' = conta padrão).
	 * @return string
	 */
	public static function file_url( $file, $account = '' ) {
		$file = basename( (string) $file );
		if ( '' === $file ) {
			return '';
		}
		self::check_blog();
		if ( null === self::$base_url ) {
			$upload         = wp_upload_dir( null, false );
			self::$base_url = empty( $upload['error'] ) ? trailingslashit( set_url_scheme( $upload['baseurl'] ) ) . 'wp-instagram-feed/' : '';
		}
		if ( '' === self::$base_url ) {
			return '';
		}
		$id  = '' === (string) $account ? WPIG_Accounts::default_id() : WPIG_Accounts::sanitize_id( $account );
		$acc = '' === $id ? null : WPIG_Accounts::get( $id );
		// Imagens que não puderam ser movidas na migração 1.2 continuam na raiz até o próximo sync.
		$sub = ( $acc && empty( $acc['legacy_files'] ) ) ? $id . '/' : '';
		return self::$base_url . $sub . rawurlencode( $file );
	}

	/**
	 * Converte metadados de imagem armazenados no formato do contrato.
	 *
	 * @param array  $meta    Metadados internos.
	 * @param string $account ID da conta ('' = padrão).
	 * @return array ['url','width','height','srcset','webp']
	 */
	public static function format_image( $meta, $account = '' ) {
		$empty = array(
			'url'    => '',
			'width'  => 0,
			'height' => 0,
			'srcset' => '',
			'webp'   => '',
		);
		if ( ! is_array( $meta ) || empty( $meta['file'] ) ) {
			return $empty;
		}

		$url    = self::file_url( $meta['file'], $account );
		$width  = isset( $meta['width'] ) ? (int) $meta['width'] : 0;
		$srcset = '';

		if ( ! empty( $meta['file_640'] ) && ! empty( $meta['width_640'] ) && $width > (int) $meta['width_640'] ) {
			$srcset = self::file_url( $meta['file_640'], $account ) . ' ' . (int) $meta['width_640'] . 'w, ' . $url . ' ' . $width . 'w';
		}

		return array(
			'url'    => $url,
			'width'  => $width,
			'height' => isset( $meta['height'] ) ? (int) $meta['height'] : 0,
			'srcset' => $srcset,
			'webp'   => ! empty( $meta['webp'] ) ? self::file_url( $meta['webp'], $account ) : '',
		);
	}

	/**
	 * Converte um post armazenado no formato do contrato (null se não tiver imagem local).
	 *
	 * @param array  $raw     Post armazenado.
	 * @param string $account ID da conta ('' = padrão).
	 * @return array|null
	 */
	public static function format_post( $raw, $account = '' ) {
		if ( ! is_array( $raw ) || empty( $raw['id'] ) ) {
			return null;
		}

		$image = self::format_image( isset( $raw['image'] ) ? $raw['image'] : array(), $account );
		if ( '' === $image['url'] ) {
			return null;
		}

		$children = array();
		if ( ! empty( $raw['children'] ) && is_array( $raw['children'] ) ) {
			foreach ( $raw['children'] as $child ) {
				$child_image = self::format_image( isset( $child['image'] ) ? $child['image'] : array(), $account );
				if ( '' === $child_image['url'] ) {
					continue;
				}
				$children[] = array(
					'media_type' => isset( $child['media_type'] ) ? (string) $child['media_type'] : 'IMAGE',
					'image'      => $child_image,
					'video_url'  => isset( $child['video_url'] ) ? (string) $child['video_url'] : '',
				);
			}
		}

		return array(
			'id'             => (string) $raw['id'],
			'media_type'     => isset( $raw['media_type'] ) ? (string) $raw['media_type'] : 'IMAGE',
			'caption'        => isset( $raw['caption'] ) ? (string) $raw['caption'] : '',
			'permalink'      => isset( $raw['permalink'] ) ? (string) $raw['permalink'] : '',
			'timestamp'      => isset( $raw['timestamp'] ) ? (int) $raw['timestamp'] : 0,
			'like_count'     => isset( $raw['like_count'] ) && null !== $raw['like_count'] ? (int) $raw['like_count'] : null,
			'comments_count' => isset( $raw['comments_count'] ) ? (int) $raw['comments_count'] : 0,
			'image'          => $image,
			'video_url'      => isset( $raw['video_url'] ) ? (string) $raw['video_url'] : '',
			'children'       => $children,
		);
	}

	/**
	 * Publicações cruas em cache da conta.
	 *
	 * @param string $id ID (já resolvido).
	 * @return array
	 */
	public static function raw_media( $id ) {
		if ( '' === (string) $id ) {
			return array();
		}
		$media = get_option( WPIG_Accounts::option_name( 'media', $id ), array() );
		return is_array( $media ) ? $media : array();
	}

	/**
	 * @param string $id ID (já resolvido).
	 * @return array
	 */
	private static function visible_media( $id ) {
		self::check_blog();
		if ( '' === $id ) {
			return array();
		}
		if ( isset( self::$visible[ $id ] ) ) {
			return self::$visible[ $id ];
		}

		$hidden = array_flip( self::get_hidden_ids( $id ) );
		$items  = array();

		foreach ( self::raw_media( $id ) as $raw ) {
			if ( ! is_array( $raw ) || empty( $raw['id'] ) || isset( $hidden[ (string) $raw['id'] ] ) ) {
				continue;
			}
			$post = self::format_post( $raw, $id );
			if ( $post ) {
				$items[] = $post;
			}
		}

		self::$visible[ $id ] = $items;
		return $items;
	}
}
