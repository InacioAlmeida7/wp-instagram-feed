<?php
/**
 * Sincronização de perfil, publicações, comentários, imagens locais e (1x por dia) Insights da Meta.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

class WPIG_Sync {

	const LOCK         = 'wpig_sync_lock';
	const LOCK_TTL     = 300;
	const COMMENTS_TTL = 2700; // 45 minutos.
	const DIR_NAME     = 'wp-instagram-feed';
	const MAX_SIZE     = 1080;
	const SMALL_SIZE   = 640;
	const AVATAR_SIZE  = 320;
	const QUALITY      = 82;
	const QUEUE_OPTION = 'wpig_sync_queue';

	/** @var float */
	private static $started = 0.0;

	/** @var int */
	private static $budget = 0;

	/** @var array */
	private static $image_errors = array();

	/** @var int */
	private static $pending = 0;

	/** @var bool|null */
	private static $webp = null;

	/** @var string Conta em processamento. */
	private static $account = '';

	/** @var bool A conta em processamento ainda tem imagens na raiz da pasta (migração 1.2). */
	private static $legacy_files = false;

	/**
	 * Sincroniza uma conta ou todas.
	 *
	 * @param bool   $force_comments Ignora o cache de 45 min dos comentários.
	 * @param string $account_id     ID da conta ('' = todas as contas conectadas).
	 * @return true|WP_Error
	 */
	public static function run( $force_comments = false, $account_id = '' ) {
		$account_id = (string) $account_id;
		if ( '' !== $account_id ) {
			$account_id = WPIG_Accounts::sanitize_id( $account_id );
			if ( ! WPIG_Accounts::exists( $account_id ) ) {
				return new WP_Error( 'wpig_no_account', __( 'Conta do Instagram não encontrada.', 'wp-instagram-feed' ) );
			}
			$queue = array( $account_id );
		} else {
			$queue = self::accounts_by_age();
			if ( empty( $queue ) ) {
				return new WP_Error( 'wpig_not_connected', __( 'Nenhuma conta do Instagram conectada (ou o token expirou).', 'wp-instagram-feed' ) );
			}
		}
		return self::process( $queue, (bool) $force_comments, '' === $account_id );
	}

	/**
	 * Continua uma sincronização interrompida pelo orçamento de tempo (hook wpig_cron_sync_continue).
	 *
	 * @return true|WP_Error
	 */
	public static function run_pending() {
		$queue = get_option( self::QUEUE_OPTION, array() );
		$queue = is_array( $queue ) ? array_values( array_filter( array_map( array( 'WPIG_Accounts', 'sanitize_id' ), $queue ) ) ) : array();
		$queue = array_values( array_filter( $queue, array( 'WPIG_Accounts', 'is_connected' ) ) );
		if ( empty( $queue ) ) {
			delete_option( self::QUEUE_OPTION );
			return true;
		}
		return self::process( $queue, false, true );
	}

	/**
	 * Contas conectadas, as sincronizadas há mais tempo primeiro.
	 *
	 * @return string[]
	 */
	private static function accounts_by_age() {
		$list = array();
		foreach ( WPIG_Accounts::ids() as $id ) {
			if ( ! WPIG_Accounts::is_connected( $id ) ) {
				continue;
			}
			$status      = WPIG_Repository::get_sync_status( $id );
			$list[ $id ] = (int) $status['last_run'];
		}
		asort( $list );
		return array_map( 'strval', array_keys( $list ) );
	}

	/**
	 * Processa a fila de contas com lock e orçamento de tempo.
	 *
	 * @param string[] $queue          IDs.
	 * @param bool     $force_comments Força comentários.
	 * @param bool     $use_queue      Grava as contas não concluídas para continuar depois.
	 * @return true|WP_Error
	 */
	private static function process( array $queue, $force_comments, $use_queue ) {
		if ( ! WPIG_Cron::acquire_lock( 'sync', self::LOCK_TTL ) ) {
			return new WP_Error( 'wpig_locked', __( 'Já existe uma sincronização em andamento. Aguarde alguns minutos.', 'wp-instagram-feed' ) );
		}
		set_transient( self::LOCK, time(), self::LOCK_TTL );

		self::$started = microtime( true );
		self::$budget  = (int) apply_filters( 'wpig_sync_time_budget', wp_doing_cron() ? 240 : 25 );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( max( 60, self::$budget + 60 ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}

		$remaining = array();
		$errors    = array();

		try {
			foreach ( $queue as $i => $id ) {
				if ( $i > 0 && self::over_budget() ) {
					$remaining = array_merge( $remaining, array_slice( $queue, $i ) );
					break;
				}
				$result = self::sync_account( $id, $force_comments );
				if ( is_wp_error( $result ) ) {
					$errors[ $id ] = $result;
				} elseif ( self::$pending > 0 ) {
					$remaining[] = $id;
				}
			}
		} finally {
			delete_transient( self::LOCK );
			WPIG_Cron::release_lock( 'sync' );
			self::$account = '';
			WPIG_Repository::flush();
		}

		if ( $use_queue || ! empty( $remaining ) ) {
			if ( empty( $remaining ) ) {
				delete_option( self::QUEUE_OPTION );
			} else {
				update_option( self::QUEUE_OPTION, array_values( array_unique( $remaining ) ), false );
				if ( ! wp_next_scheduled( WPIG_Cron::CONTINUE_HOOK ) ) {
					wp_schedule_single_event( time() + 30, WPIG_Cron::CONTINUE_HOOK );
				}
			}
		}

		if ( empty( $errors ) ) {
			return true;
		}
		if ( 1 === count( $queue ) ) {
			return reset( $errors );
		}
		$messages = array();
		foreach ( $errors as $id => $error ) {
			$acc        = WPIG_Accounts::get( $id );
			$messages[] = '@' . ( $acc && '' !== $acc['username'] ? $acc['username'] : $id ) . ': ' . $error->get_error_message();
		}
		return new WP_Error( 'wpig_sync_partial', implode( ' | ', $messages ), array( 'errors' => $errors ) );
	}

	/**
	 * Sincroniza uma conta (dentro do lock).
	 *
	 * @param string $id             ID.
	 * @param bool   $force_comments Força comentários.
	 * @return true|WP_Error
	 */
	private static function sync_account( $id, $force_comments ) {
		self::$account      = $id;
		self::$image_errors = array();
		self::$pending      = 0;

		$acc                = WPIG_Accounts::get( $id );
		self::$legacy_files = $acc && ! empty( $acc['legacy_files'] );

		$token = WPIG_Accounts::get_access_token( $id );
		if ( '' === $token ) {
			$result = new WP_Error( 'wpig_not_connected', __( 'Conta do Instagram sem token válido (expirado, ausente ou ilegível). Reconecte a conta.', 'wp-instagram-feed' ) );
		} else {
			try {
				$result = self::do_run( $id, $token, $force_comments );
			} catch ( Throwable $e ) {
				$result = new WP_Error( 'wpig_exception', $e->getMessage() );
			}
		}

		WPIG_Repository::flush();
		self::record_status( $result );

		if ( true === $result && self::$legacy_files && 0 === self::$pending ) {
			WPIG_Accounts::update( $id, array( 'legacy_files' => false ) );
			self::$legacy_files = false;
			self::delete_legacy_root_files();
		}

		return $result;
	}

	/**
	 * Nome da option de cache da conta em processamento.
	 *
	 * @param string $kind Tipo.
	 * @return string
	 */
	private static function opt( $kind ) {
		return WPIG_Accounts::option_name( $kind, self::$account );
	}

	/**
	 * Pasta da conta em processamento.
	 *
	 * @return string
	 */
	private static function dir() {
		return self::get_upload_path( self::$account );
	}

	/**
	 * @param string $id    ID da conta.
	 * @param string $token Token.
	 * @param bool   $force_comments Força comentários.
	 * @return true|WP_Error
	 */
	private static function do_run( $id, $token, $force_comments ) {
		$dir = self::ensure_upload_dir( $id );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$settings = WPIG_Repository::get_settings();
		$conn     = WPIG_Accounts::connection( $id );

		$profile_raw = WPIG_API::get_profile( $token, $conn );
		if ( is_wp_error( $profile_raw ) ) {
			return $profile_raw;
		}

		$items = WPIG_API::get_media( $token, $settings['posts_to_sync'], $conn );
		if ( is_wp_error( $items ) ) {
			return $items;
		}

		self::require_admin_files();

		$profile = self::build_profile( $profile_raw );
		update_option( self::opt( 'profile' ), $profile, false );

		$acc     = WPIG_Accounts::get( $id );
		$changes = array();
		if ( $acc && '' !== $profile['username'] && $acc['username'] !== $profile['username'] ) {
			$changes['username'] = $profile['username'];
		}
		if ( $acc && $acc['name'] !== $profile['name'] ) {
			$changes['name'] = $profile['name'];
		}
		if ( $changes ) {
			WPIG_Accounts::update( $id, $changes );
		}

		$previous = array();
		foreach ( (array) get_option( self::opt( 'media' ), array() ) as $old ) {
			if ( is_array( $old ) && ! empty( $old['id'] ) ) {
				$previous[ (string) $old['id'] ] = $old;
			}
		}

		$posts = array();
		foreach ( $items as $item ) {
			$posts[] = self::normalize_media( $item );
		}

		// Primeiro a imagem principal de todos os posts (o grid fica completo antes), depois os filhos de carrosséis.
		foreach ( $posts as $i => $post ) {
			$prev                 = isset( $previous[ $post['id'] ]['image'] ) ? $previous[ $post['id'] ]['image'] : array();
			$posts[ $i ]['image'] = self::local_image( $post['id'], $post['_sources'], $prev );
		}

		foreach ( $posts as $i => $post ) {
			$prev_children = array();
			if ( ! empty( $previous[ $post['id'] ]['children'] ) ) {
				foreach ( $previous[ $post['id'] ]['children'] as $pc ) {
					if ( ! empty( $pc['id'] ) ) {
						$prev_children[ (string) $pc['id'] ] = isset( $pc['image'] ) ? $pc['image'] : array();
					}
				}
			}
			foreach ( $post['children'] as $c => $child ) {
				$prev = isset( $prev_children[ $child['id'] ] ) ? $prev_children[ $child['id'] ] : array();

				$posts[ $i ]['children'][ $c ]['image'] = self::local_image( $child['id'], $child['_sources'], $prev );
				unset( $posts[ $i ]['children'][ $c ]['_sources'] );
			}
			unset( $posts[ $i ]['_sources'] );
		}

		update_option( self::opt( 'media' ), $posts, false );
		WPIG_Repository::flush();

		self::sync_comments( $token, $posts, $settings, $force_comments, $conn );

		$keep = array( 'avatar' => true );
		foreach ( $posts as $post ) {
			$keep[ $post['id'] ] = true;
			foreach ( $post['children'] as $child ) {
				$keep[ $child['id'] ] = true;
			}
		}
		self::delete_orphans( $keep, $id );

		self::collect_insights( $id, $token, $conn, $profile );

		return true;
	}

	/**
	 * Seguidores do dia (histórico próprio) e Insights da Meta (1x por dia, dentro do orçamento
	 * de tempo restante). Falhas aqui nunca derrubam a sincronização.
	 *
	 * @param string $id      ID.
	 * @param string $token   Token.
	 * @param array  $conn    Conexão da conta.
	 * @param array  $profile Perfil sincronizado.
	 */
	private static function collect_insights( $id, $token, $conn, array $profile ) {
		if ( ! class_exists( 'WPIG_Analytics' ) ) {
			return;
		}
		try {
			WPIG_Analytics::record_followers( $id, isset( $profile['followers_count'] ) ? $profile['followers_count'] : null );
			if ( self::over_budget() ) {
				return;
			}
			$deadline = self::$budget > 0 ? (int) floor( self::$started + self::$budget ) : 0;
			WPIG_Analytics::maybe_collect( $id, $token, $conn, $deadline );
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * Converte um item cru da API para o formato armazenado (sem imagens locais).
	 * Inclui a chave interna `_sources` (URLs remotas candidatas para a imagem).
	 *
	 * @param array $item Item da API.
	 * @return array
	 */
	public static function normalize_media( array $item ) {
		$type = isset( $item['media_type'] ) ? strtoupper( (string) $item['media_type'] ) : 'IMAGE';
		if ( ! in_array( $type, array( 'IMAGE', 'VIDEO', 'CAROUSEL_ALBUM' ), true ) ) {
			$type = 'IMAGE';
		}

		$media_url = isset( $item['media_url'] ) ? (string) $item['media_url'] : '';
		$thumb_url = isset( $item['thumbnail_url'] ) ? (string) $item['thumbnail_url'] : '';
		$id        = self::sanitize_id( $item['id'] );

		$children = array();
		if ( 'CAROUSEL_ALBUM' === $type && ! empty( $item['children']['data'] ) && is_array( $item['children']['data'] ) ) {
			foreach ( array_values( $item['children']['data'] ) as $n => $child ) {
				if ( ! is_array( $child ) ) {
					continue;
				}
				$ctype = isset( $child['media_type'] ) && 'VIDEO' === strtoupper( (string) $child['media_type'] ) ? 'VIDEO' : 'IMAGE';
				$cid   = ! empty( $child['id'] ) ? self::sanitize_id( $child['id'] ) : $id . '-c' . ( $n + 1 );
				$curl  = isset( $child['media_url'] ) ? (string) $child['media_url'] : '';
				$cthumb = isset( $child['thumbnail_url'] ) ? (string) $child['thumbnail_url'] : '';

				$children[] = array(
					'id'         => $cid,
					'media_type' => $ctype,
					'video_url'  => 'VIDEO' === $ctype ? esc_url_raw( $curl, array( 'https' ) ) : '',
					'image'      => array(),
					'_sources'   => self::image_sources( $ctype, $curl, $cthumb ),
				);
			}
		}

		$sources = self::image_sources( $type, $media_url, $thumb_url );
		if ( 'CAROUSEL_ALBUM' === $type && ! empty( $children[0]['_sources'] ) ) {
			$sources = array_values( array_unique( array_merge( $sources, $children[0]['_sources'] ) ) );
		}

		$timestamp = 0;
		if ( ! empty( $item['timestamp'] ) ) {
			$parsed    = strtotime( (string) $item['timestamp'] );
			$timestamp = false === $parsed ? 0 : $parsed;
		}

		return array(
			'id'             => $id,
			'media_type'     => $type,
			'caption'        => isset( $item['caption'] ) ? self::clean_text( $item['caption'] ) : '',
			'permalink'      => isset( $item['permalink'] ) ? esc_url_raw( (string) $item['permalink'], array( 'https' ) ) : '',
			'timestamp'      => (int) $timestamp,
			'like_count'     => isset( $item['like_count'] ) ? (int) $item['like_count'] : null,
			'comments_count' => isset( $item['comments_count'] ) ? (int) $item['comments_count'] : 0,
			'image'          => array(),
			'video_url'      => 'VIDEO' === $type ? esc_url_raw( $media_url, array( 'https' ) ) : '',
			'children'       => $children,
			'_sources'       => $sources,
		);
	}

	/**
	 * URLs candidatas (em ordem) para a imagem de uma mídia.
	 */
	private static function image_sources( $type, $media_url, $thumb_url ) {
		$sources = array();
		if ( 'VIDEO' === $type ) {
			$sources[] = $thumb_url;
		} else {
			$sources[] = $media_url;
			$sources[] = $thumb_url;
		}
		return array_values( array_unique( array_filter( $sources ) ) );
	}

	/**
	 * Normaliza um comentário da API para o formato armazenado.
	 *
	 * @param array $c Comentário cru.
	 * @return array
	 */
	public static function normalize_comment( array $c ) {
		$replies = array();
		if ( ! empty( $c['replies']['data'] ) && is_array( $c['replies']['data'] ) ) {
			foreach ( $c['replies']['data'] as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$replies[] = array(
					'id'        => isset( $r['id'] ) ? self::sanitize_id( $r['id'] ) : '',
					'username'  => isset( $r['username'] ) ? self::clean_text( $r['username'] ) : '',
					'text'      => isset( $r['text'] ) ? self::clean_text( $r['text'] ) : '',
					'timestamp' => ! empty( $r['timestamp'] ) ? (int) strtotime( (string) $r['timestamp'] ) : 0,
				);
			}
			usort(
				$replies,
				function ( $a, $b ) {
					return $a['timestamp'] - $b['timestamp'];
				}
			);
		}

		return array(
			'id'         => isset( $c['id'] ) ? self::sanitize_id( $c['id'] ) : '',
			'username'   => isset( $c['username'] ) ? self::clean_text( $c['username'] ) : '',
			'text'       => isset( $c['text'] ) ? self::clean_text( $c['text'] ) : '',
			'timestamp'  => ! empty( $c['timestamp'] ) ? (int) strtotime( (string) $c['timestamp'] ) : 0,
			'like_count' => isset( $c['like_count'] ) ? (int) $c['like_count'] : 0,
			'replies'    => $replies,
		);
	}

	/**
	 * Atualiza o cache de comentários (45 min por post, só posts com comentários).
	 */
	private static function sync_comments( $token, array $posts, array $settings, $force, $conn ) {
		$cached = get_option( self::opt( 'comments' ), array() );
		$cached = is_array( $cached ) ? $cached : array();
		$limit  = (int) $settings['comments_per_post'];
		$hidden = array_flip( WPIG_Repository::get_hidden_ids( self::$account ) );
		$out    = array();
		$error  = '';
		$stop   = false;

		foreach ( $posts as $post ) {
			$id = $post['id'];
			if ( $limit <= 0 || (int) $post['comments_count'] <= 0 ) {
				continue;
			}

			$entry = isset( $cached[ $id ] ) && is_array( $cached[ $id ] ) ? $cached[ $id ] : null;
			$fresh = $entry && ! $force && ( time() - (int) $entry['fetched_at'] ) < self::COMMENTS_TTL;

			if ( $fresh || $stop || isset( $hidden[ $id ] ) || self::over_budget() ) {
				if ( $entry ) {
					$out[ $id ] = $entry;
				}
				continue;
			}

			$raw = WPIG_API::get_comments( $token, $id, $limit, $conn );
			if ( is_wp_error( $raw ) ) {
				$error = $raw->get_error_message();
				if ( WPIG_API::is_permission_error( $raw ) || WPIG_API::is_token_error( $raw ) ) {
					$stop = true;
				}
				$out[ $id ] = array(
					'fetched_at' => time(),
					'items'      => $entry && ! empty( $entry['items'] ) ? $entry['items'] : array(),
				);
				continue;
			}

			$items = array();
			foreach ( $raw as $c ) {
				if ( is_array( $c ) ) {
					$items[] = self::normalize_comment( $c );
				}
			}

			$out[ $id ] = array(
				'fetched_at' => time(),
				'items'      => array_slice( $items, 0, $limit ),
			);
		}

		update_option( self::opt( 'comments' ), $out, false );

		$status                   = WPIG_Repository::get_sync_status( self::$account );
		$status['comments_error'] = $error;
		update_option( self::opt( 'sync_status' ), $status, false );
	}

	/**
	 * Monta o cache do perfil, baixando o avatar se mudou.
	 */
	private static function build_profile( array $raw ) {
		$old = get_option( self::opt( 'profile' ), array() );
		$old = is_array( $old ) ? $old : array();

		$profile = array(
			'user_id'         => isset( $raw['user_id'] ) ? self::sanitize_id( $raw['user_id'] ) : '',
			'username'        => self::clean_text( $raw['username'] ),
			'name'            => isset( $raw['name'] ) ? self::clean_text( $raw['name'] ) : '',
			'biography'       => isset( $raw['biography'] ) ? self::clean_text( $raw['biography'] ) : '',
			'followers_count' => isset( $raw['followers_count'] ) ? (int) $raw['followers_count'] : null,
			'follows_count'   => isset( $raw['follows_count'] ) ? (int) $raw['follows_count'] : null,
			'media_count'     => isset( $raw['media_count'] ) ? (int) $raw['media_count'] : null,
			'avatar_file'     => '',
			'avatar_ver'      => '',
			'fetched_at'      => time(),
		);

		$pic = isset( $raw['profile_picture_url'] ) ? (string) $raw['profile_picture_url'] : '';
		if ( '' === $pic ) {
			return $profile;
		}

		$ver  = substr( md5( (string) wp_parse_url( $pic, PHP_URL_PATH ) ), 0, 12 );
		$path = self::dir() . 'avatar.jpg';

		if ( ! empty( $old['avatar_ver'] ) && $old['avatar_ver'] === $ver && file_exists( $path ) ) {
			$profile['avatar_file'] = 'avatar.jpg';
			$profile['avatar_ver']  = $ver;
			return $profile;
		}

		$backup = self::dir() . 'avatar-prev.jpg';
		if ( file_exists( $path ) ) {
			@rename( $path, $backup ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		self::require_admin_files();
		$meta = self::local_image( 'avatar', array( $pic ), array(), self::AVATAR_SIZE, false );
		if ( ! empty( $meta['file'] ) ) {
			$profile['avatar_file'] = $meta['file'];
			$profile['avatar_ver']  = $ver;
			if ( file_exists( $backup ) ) {
				wp_delete_file( $backup );
			}
		} elseif ( file_exists( $backup ) && @rename( $backup, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$profile['avatar_file'] = 'avatar.jpg';
			$profile['avatar_ver']  = isset( $old['avatar_ver'] ) ? (string) $old['avatar_ver'] : '';
		}

		return $profile;
	}

	/**
	 * Garante a imagem local {key}.jpg (+ -640.jpg e .webp). Idempotente.
	 *
	 * @param string $key      Identificador (ID da mídia ou 'avatar').
	 * @param array  $sources  URLs remotas candidatas.
	 * @param array  $prev     Metadados anteriores (para evitar releituras).
	 * @param int    $max      Lado máximo.
	 * @param bool   $variants Gera 640px e WebP.
	 * @return array Metadados (vazio se indisponível).
	 */
	private static function local_image( $key, array $sources, $prev = array(), $max = self::MAX_SIZE, $variants = true ) {
		$dir  = self::dir();
		$file = $key . '.jpg';
		$path = $dir . $file;

		if ( self::$legacy_files && ! file_exists( $path ) ) {
			self::adopt_legacy_file( $key );
		}

		if ( file_exists( $path ) && filesize( $path ) > 0 ) {
			$meta = self::meta_from_files( $key, $prev );
			if ( $variants && ! self::over_budget() ) {
				$meta = self::ensure_variants( $key, $meta );
			}
			return $meta;
		}

		if ( empty( $sources ) ) {
			self::image_error( $key, __( 'nenhuma URL de imagem disponível', 'wp-instagram-feed' ) );
			return array();
		}

		if ( self::over_budget() ) {
			self::$pending++;
			return array();
		}

		$last_error = '';
		foreach ( $sources as $url ) {
			$result = self::download_and_convert( $url, $path, $max );
			if ( true === $result ) {
				$meta = self::meta_from_files( $key, array() );
				if ( $variants ) {
					$meta = self::ensure_variants( $key, $meta );
				}
				return $meta;
			}
			$last_error = is_wp_error( $result ) ? $result->get_error_message() : '';
		}

		self::image_error( $key, $last_error );
		return array();
	}

	/**
	 * Baixa uma URL e grava JPG com lado máximo $max.
	 *
	 * @return true|WP_Error
	 */
	private static function download_and_convert( $url, $dest, $max ) {
		$url = esc_url_raw( (string) $url, array( 'https' ) );
		if ( '' === $url || ! WPIG_API::is_allowed_media_url( $url ) ) {
			return new WP_Error( 'wpig_bad_url', __( 'URL de imagem inválida', 'wp-instagram-feed' ) );
		}

		$tmp = function_exists( 'wp_tempnam' ) ? wp_tempnam( 'wpig-' ) : tempnam( sys_get_temp_dir(), 'wpig-' );
		if ( ! is_string( $tmp ) || '' === $tmp ) {
			return new WP_Error( 'wpig_tmp_failed', __( 'Falha ao criar arquivo temporário', 'wp-instagram-feed' ) );
		}

		$max_bytes = (int) apply_filters( 'wpig_max_image_bytes', 15 * MB_IN_BYTES );
		$resp      = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 20,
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
		$ext  = self::extension_for( $mime, $url );
		if ( '' === $ext ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'wpig_bad_mime', __( 'Formato de imagem não permitido', 'wp-instagram-feed' ) );
		}

		$work = $tmp . '.' . $ext;
		if ( ! @rename( $tmp, $work ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$work = $tmp;
		}

		$result = self::convert( $work, $dest, $max );

		wp_delete_file( $work );
		if ( $work !== $tmp ) {
			wp_delete_file( $tmp );
		}

		if ( is_wp_error( $result ) && file_exists( $dest ) ) {
			wp_delete_file( $dest );
		}

		return $result;
	}

	/**
	 * Converte/redimensiona para JPEG.
	 *
	 * @return true|WP_Error
	 */
	private static function convert( $src, $dest, $max, $mime = 'image/jpeg' ) {
		add_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
		$result = self::convert_raw( $src, $dest, $max, $mime );
		remove_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
		return $result;
	}

	/**
	 * @return true|WP_Error
	 */
	private static function convert_raw( $src, $dest, $max, $mime ) {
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
		$saved = $editor->save( $dest, $mime );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		if ( ! empty( $saved['path'] ) && $saved['path'] !== $dest && file_exists( $saved['path'] ) ) {
			@rename( $saved['path'], $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		return file_exists( $dest ) ? true : new WP_Error( 'wpig_save_failed', __( 'Falha ao gravar a imagem', 'wp-instagram-feed' ) );
	}

	/**
	 * Gera as variantes ausentes (640px e WebP) a partir do JPG local.
	 */
	private static function ensure_variants( $key, array $meta ) {
		if ( empty( $meta['file'] ) ) {
			return $meta;
		}
		$dir  = self::dir();
		$main = $dir . $meta['file'];

		if ( empty( $meta['file_640'] ) && (int) $meta['width'] > self::SMALL_SIZE ) {
			$small = $dir . $key . '-640.jpg';
			if ( true === self::convert( $main, $small, self::SMALL_SIZE ) ) {
				$dims = @getimagesize( $small ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( $dims ) {
					$meta['file_640']   = $key . '-640.jpg';
					$meta['width_640']  = (int) $dims[0];
					$meta['height_640'] = (int) $dims[1];
				}
			}
		}

		if ( empty( $meta['webp'] ) && self::supports_webp() ) {
			$webp = $dir . $key . '.webp';
			if ( true === self::convert( $main, $webp, self::MAX_SIZE, 'image/webp' ) ) {
				$meta['webp'] = $key . '.webp';
			}
		}

		return $meta;
	}

	/**
	 * Lê metadados a partir dos arquivos existentes (reaproveitando $prev quando coerente).
	 */
	private static function meta_from_files( $key, $prev ) {
		$dir  = self::dir();
		$meta = array(
			'file'       => $key . '.jpg',
			'width'      => 0,
			'height'     => 0,
			'file_640'   => '',
			'width_640'  => 0,
			'height_640' => 0,
			'webp'       => '',
		);

		if ( is_array( $prev ) && ! empty( $prev['file'] ) && $prev['file'] === $meta['file'] && ! empty( $prev['width'] ) ) {
			$meta['width']  = (int) $prev['width'];
			$meta['height'] = (int) $prev['height'];
		} else {
			$dims = @getimagesize( $dir . $meta['file'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $dims ) {
				$meta['width']  = (int) $dims[0];
				$meta['height'] = (int) $dims[1];
			}
		}

		if ( file_exists( $dir . $key . '-640.jpg' ) ) {
			if ( is_array( $prev ) && ! empty( $prev['file_640'] ) && ! empty( $prev['width_640'] ) ) {
				$meta['width_640']  = (int) $prev['width_640'];
				$meta['height_640'] = (int) $prev['height_640'];
			} else {
				$dims = @getimagesize( $dir . $key . '-640.jpg' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( $dims ) {
					$meta['width_640']  = (int) $dims[0];
					$meta['height_640'] = (int) $dims[1];
				}
			}
			if ( $meta['width_640'] ) {
				$meta['file_640'] = $key . '-640.jpg';
			}
		}

		if ( file_exists( $dir . $key . '.webp' ) ) {
			$meta['webp'] = $key . '.webp';
		}

		return $meta;
	}

	private static function supports_webp() {
		if ( null === self::$webp ) {
			self::$webp = (bool) apply_filters( 'wpig_enable_webp', wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ) );
		}
		return self::$webp;
	}

	private static function extension_for( $mime, $url ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$map = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
		);
		return ( $mime && isset( $map[ $mime ] ) ) ? $map[ $mime ] : '';
	}

	private static function image_error( $key, $message ) {
		if ( count( self::$image_errors ) < 20 ) {
			self::$image_errors[] = $key . ': ' . WPIG_API::mask( $message );
		}
	}

	public static function over_budget() {
		return self::$budget > 0 && ( microtime( true ) - self::$started ) > self::$budget;
	}

	/**
	 * Registra o resultado no status e dispara alerta após 3 falhas seguidas.
	 *
	 * @param true|WP_Error $result Resultado.
	 */
	private static function record_status( $result ) {
		$status             = WPIG_Repository::get_sync_status( self::$account );
		$status['last_run'] = time();

		if ( true === $result ) {
			$status['last_success']   = time();
			$status['last_error']     = '';
			$status['failures']       = 0;
			$status['count']          = WPIG_Repository::count_media( self::$account );
			$status['pending_images'] = self::$pending;
			$status['image_errors']   = self::$image_errors;
		} else {
			$status['last_error'] = WPIG_API::mask( $result->get_error_message() );
			$status['failures']   = (int) $status['failures'] + 1;
		}

		update_option( self::opt( 'sync_status' ), $status, false );

		if ( true !== $result && $status['failures'] >= 3 ) {
			$acc = WPIG_Accounts::get( self::$account );
			WPIG_Cron::send_alert(
				'sync_failed_' . self::$account,
				__( 'Falha na sincronização do feed do Instagram', 'wp-instagram-feed' ),
				sprintf(
					/* translators: 1: @usuário, 2: número de falhas, 3: mensagem de erro */
					__( "A sincronização da conta @%1\$s falhou %2\$d vezes seguidas.\n\nÚltimo erro: %3\$s", 'wp-instagram-feed' ),
					$acc ? $acc['username'] : self::$account,
					$status['failures'],
					$status['last_error']
				)
			);
		}
	}

	/**
	 * Caminho absoluto da pasta de cache (com barra final).
	 *
	 * @param string $account_id ID da conta ('' = raiz da pasta do plugin).
	 * @return string
	 */
	public static function get_upload_path( $account_id = '' ) {
		$upload = wp_upload_dir( null, false );
		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			return '';
		}
		$path = trailingslashit( $upload['basedir'] ) . self::DIR_NAME . '/';
		$id   = WPIG_Accounts::sanitize_id( $account_id );
		return '' === $id ? $path : $path . $id . '/';
	}

	/**
	 * Cria a pasta de cache (raiz e, se informada, a da conta) com index.php.
	 *
	 * @param string $account_id ID da conta ('' = só a raiz).
	 * @return string|WP_Error Caminho.
	 */
	public static function ensure_upload_dir( $account_id = '' ) {
		$root_path = self::get_upload_path();
		if ( '' === $root_path ) {
			return new WP_Error( 'wpig_no_dir', __( 'Pasta de uploads indisponível.', 'wp-instagram-feed' ) );
		}
		$paths = array( $root_path );
		if ( '' !== WPIG_Accounts::sanitize_id( $account_id ) ) {
			$acc_path = self::get_upload_path( $account_id );
			if ( '' === $acc_path ) {
				return new WP_Error( 'wpig_no_dir', __( 'Pasta de uploads indisponível.', 'wp-instagram-feed' ) );
			}
			$paths[] = $acc_path;
		}
		foreach ( $paths as $path ) {
			if ( ! is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
				return new WP_Error( 'wpig_no_dir', __( 'Não foi possível criar a pasta de cache de imagens.', 'wp-instagram-feed' ) );
			}
			if ( ! file_exists( $path . 'index.php' ) ) {
				@file_put_contents( $path . 'index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore
			}
		}
		return end( $paths );
	}

	/**
	 * Remove arquivos da pasta da conta cujos IDs não estão mais no cache.
	 *
	 * @param array  $keep       Mapa key => true.
	 * @param string $account_id ID da conta ('' = conta em processamento).
	 */
	public static function delete_orphans( array $keep, $account_id = '' ) {
		$id = '' === (string) $account_id ? self::$account : $account_id;
		if ( '' === WPIG_Accounts::sanitize_id( $id ) ) {
			return;
		}
		$path = self::get_upload_path( $id );
		if ( ! is_dir( $path ) ) {
			return;
		}
		$files = scandir( $path );
		if ( false === $files ) {
			return;
		}
		foreach ( $files as $file ) {
			if ( ! preg_match( '/^(.+?)(-640)?\.(jpe?g|webp)$/i', $file, $m ) ) {
				continue;
			}
			if ( ! isset( $keep[ $m[1] ] ) && is_file( $path . $file ) ) {
				wp_delete_file( $path . $file );
			}
		}
	}

	/**
	 * Move para a pasta da conta uma imagem que ficou na raiz (migração 1.2 com falha ao mover).
	 *
	 * @param string $key Chave (ID da mídia ou avatar).
	 */
	private static function adopt_legacy_file( $key ) {
		$root = self::get_upload_path();
		$dir  = self::dir();
		foreach ( array( $key . '.jpg', $key . '-640.jpg', $key . '.webp' ) as $file ) {
			if ( is_file( $root . $file ) && ! file_exists( $dir . $file ) ) {
				if ( ! @rename( $root . $file, $dir . $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					@copy( $root . $file, $dir . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
		}
	}

	/**
	 * Apaga as imagens que sobraram na raiz da pasta (formato 1.2).
	 */
	private static function delete_legacy_root_files() {
		$root  = self::get_upload_path();
		$files = is_dir( $root ) ? scandir( $root ) : false;
		if ( false === $files ) {
			return;
		}
		foreach ( $files as $file ) {
			if ( preg_match( '/^[A-Za-z0-9_\-]+\.(jpe?g|webp)$/i', $file ) && is_file( $root . $file ) ) {
				wp_delete_file( $root . $file );
			}
		}
	}

	/**
	 * Apaga perfil, publicações, comentários e os arquivos locais de uma conta (ou de todas).
	 *
	 * @param string $account_id ID ('' = todas).
	 */
	public static function clear_cache( $account_id = '' ) {
		$ids = '' === (string) $account_id ? WPIG_Accounts::ids() : array( WPIG_Accounts::sanitize_id( $account_id ) );
		foreach ( $ids as $id ) {
			if ( '' === $id ) {
				continue;
			}
			delete_option( WPIG_Accounts::option_name( 'media', $id ) );
			delete_option( WPIG_Accounts::option_name( 'comments', $id ) );
			delete_option( WPIG_Accounts::option_name( 'profile', $id ) );

			$status                   = WPIG_Repository::get_sync_status( $id );
			$status['count']          = 0;
			$status['pending_images'] = 0;
			$status['image_errors']   = array();
			update_option( WPIG_Accounts::option_name( 'sync_status', $id ), $status, false );

			self::delete_orphans( array(), $id );
		}
		WPIG_Repository::flush();
	}

	private static function require_admin_files() {
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'wp_get_image_editor' ) ) {
			require_once ABSPATH . WPINC . '/media.php';
		}
	}

	private static function sanitize_id( $id ) {
		return preg_replace( '/[^0-9A-Za-z_\-]/', '', (string) $id );
	}

	/**
	 * Texto puro (sem tags nem caracteres de controle), preservando quebras de linha e emojis.
	 */
	private static function clean_text( $text ) {
		$text = wp_check_invalid_utf8( (string) $text, true );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text );
		return trim( $text );
	}
}
