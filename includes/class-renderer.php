<?php
/**
 * Renderização do feed (usado por shortcode, bloco, WPBakery e AJAX).
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Monta o HTML do feed a partir do cache (WPIG_Repository).
 */
class WPIG_Renderer {

	const HANDLE = 'wpig-feed';

	/**
	 * Evita localizar o script mais de uma vez.
	 *
	 * @var bool
	 */
	private static $localized = false;

	/**
	 * Os hooks deste helper são registrados por WPIG_Shortcode::init().
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
	}

	/**
	 * Registra CSS/JS do feed (idempotente).
	 */
	public static function register_assets() {
		$ver = defined( 'WPIG_VERSION' ) ? WPIG_VERSION : '1.1.0';
		if ( ! wp_style_is( self::HANDLE, 'registered' ) ) {
			wp_register_style( self::HANDLE, WPIG_URL . 'assets/css/feed.css', array(), $ver );
		}
		if ( ! wp_script_is( self::HANDLE, 'registered' ) ) {
			wp_register_script( self::HANDLE, WPIG_URL . 'assets/js/feed.js', array(), $ver, true );
		}
	}

	/**
	 * Enfileira CSS/JS e dados localizados. Pode ser chamado tarde (dentro do
	 * shortcode); o WordPress imprime os assets no rodapé.
	 */
	public static function enqueue_assets() {
		self::register_assets();
		wp_enqueue_style( self::HANDLE );
		wp_enqueue_script( self::HANDLE );

		if ( self::$localized ) {
			return;
		}
		self::$localized = true;

		wp_localize_script(
			self::HANDLE,
			'wpigFeed',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'i18n'    => self::i18n(),
			)
		);
	}

	/**
	 * Textos do feed.js (também usados pela pré-visualização do Gerador).
	 *
	 * @return array
	 */
	public static function i18n() {
		return array(
					'close'         => __( 'Fechar', 'wp-instagram-feed' ),
					'prevPost'      => __( 'Publicação anterior', 'wp-instagram-feed' ),
					'nextPost'      => __( 'Próxima publicação', 'wp-instagram-feed' ),
					'prevImage'     => __( 'Imagem anterior', 'wp-instagram-feed' ),
					'nextImage'     => __( 'Próxima imagem', 'wp-instagram-feed' ),
					/* translators: 1: posição atual, 2: total. */
					'postOf'        => __( 'Publicação %1$s de %2$s', 'wp-instagram-feed' ),
					/* translators: 1: posição atual, 2: total. */
					'imageOf'       => __( 'Imagem %1$s de %2$s', 'wp-instagram-feed' ),
					'seeMore'       => __( 'ver mais', 'wp-instagram-feed' ),
					'seeLess'       => __( 'ver menos', 'wp-instagram-feed' ),
					'loading'       => __( 'Carregando…', 'wp-instagram-feed' ),
					'loadMore'      => __( 'Carregar mais', 'wp-instagram-feed' ),
					'loadError'     => __( 'Não foi possível carregar. Tente novamente mais tarde.', 'wp-instagram-feed' ),
					/* translators: %s: quantidade de publicações carregadas. */
					'loaded'        => __( '%s publicações carregadas.', 'wp-instagram-feed' ),
					'comments'      => __( 'Comentários', 'wp-instagram-feed' ),
					'noComments'    => __( 'Nenhum comentário disponível.', 'wp-instagram-feed' ),
					'commentsError' => __( 'Não foi possível carregar os comentários.', 'wp-instagram-feed' ),
					/* translators: %s: quantidade de curtidas. */
					'likes'         => __( '%s curtidas', 'wp-instagram-feed' ),
					'oneLike'       => __( '1 curtida', 'wp-instagram-feed' ),
					/* translators: %s: quantidade de comentários. */
					'commentsCount' => __( '%s comentários', 'wp-instagram-feed' ),
					'oneComment'    => __( '1 comentário', 'wp-instagram-feed' ),
					'watch'         => __( 'Assistir no Instagram', 'wp-instagram-feed' ),
					'video'         => __( 'Vídeo', 'wp-instagram-feed' ),
					/* translators: %s: nome de usuário. */
					'imageAlt'      => __( 'Publicação do Instagram de @%s', 'wp-instagram-feed' ),
		);
	}

	/**
	 * Conta a exibir: atributo `conta` (ID ou @usuário) → ID; '' = padrão.
	 *
	 * @param string $conta Valor do atributo.
	 * @return string ID da conta ('' se nenhuma/compatibilidade 1.2).
	 */
	public static function resolve_account( $conta ) {
		$conta = ltrim( trim( (string) $conta ), '@' );
		if ( ! class_exists( 'WPIG_Repository' ) || ! method_exists( 'WPIG_Repository', 'resolve_account' ) ) {
					return '';
		}
		return (string) WPIG_Repository::resolve_account( $conta );
	}

	/**
	 * Assinatura HMAC stateless dos atributos de visibilidade do feed para os endpoints AJAX públicos.
	 *
	 * @param string $account ID resolvido da conta.
	 * @param array  $atts    Atributos normalizados.
	 * @return string
	 */
	public static function sign_feed( $account, array $atts ) {
		$payload = array(
			'account'       => (string) $account,
			'legenda'       => ! empty( $atts['legenda'] ),
			'curtidas'      => ! empty( $atts['curtidas'] ),
			'comentarios'   => ! empty( $atts['comentarios'] ),
			'carregar_mais' => ! empty( $atts['carregar_mais'] ),
			'lightbox'      => ! empty( $atts['lightbox'] ),
			'stories'       => ! empty( $atts['stories'] ),
		);
		return hash_hmac( 'sha256', (string) wp_json_encode( $payload ), wp_salt( 'nonce' ) );
	}

	/**
	 * Estatísticas anônimas do site estão ligadas?
	 *
	 * @return bool
	 */
	public static function site_stats_enabled() {
		$settings = method_exists( 'WPIG_Repository', 'get_settings' ) ? WPIG_Repository::get_settings() : get_option( 'wpig_settings', array() );
		if ( ! is_array( $settings ) || ! array_key_exists( 'site_stats', $settings ) ) {
					return true;
		}
		return (bool) $settings['site_stats'];
	}

	/**
	 * Renderiza o feed.
	 *
	 * @param array $atts    Atributos (brutos ou normalizados).
	 * @param array $options Opções internas: preview (bool) desliga as estatísticas.
	 * @return string HTML.
	 */
	public static function render( array $atts, array $options = array() ) {
		do_action( 'wpig_render_check' );

		$atts    = WPIG_Shortcode::normalize_atts( $atts );
		$atts    = WPIG_Shortcode::normalize_atts( apply_filters( 'wpig_shortcode_atts', $atts ) );
		$preview = ! empty( $options['preview'] );

		self::enqueue_assets();

		if ( ! class_exists( 'WPIG_Repository' ) ) {
			return self::empty_state( 'not_connected' );
		}

		$account = self::resolve_account( $atts['conta'] );
		if ( '' !== $atts['conta'] && '' === $account && method_exists( 'WPIG_Repository', 'resolve_account' ) ) {
					return self::empty_state( 'unknown_account' );
		}

		// O cache local continua sendo exibido mesmo se o token expirar (alertas avisam o admin).
		$items = WPIG_Repository::get_media( $atts['posts'], 0, $account );
		if ( empty( $items ) || ! is_array( $items ) ) {
					return self::empty_state( WPIG_Repository::is_connected( $account ) ? 'no_posts' : 'not_connected' );
		}

		$profile = self::get_profile( $account );
		$feed_id = function_exists( 'wp_unique_id' ) ? wp_unique_id( 'wpig-' ) : uniqid( 'wpig-' );
		$total   = (int) WPIG_Repository::count_media( $account );
		$count   = count( $items );

		$cards_html = '';
		foreach ( $items as $item ) {
					$cards_html .= self::render_card( $item, $atts, $profile, $account );
		}

		$config = array(
			'atts'       => $atts,
			'account'    => $account,
			'sig'        => self::sign_feed( $account, $atts ),
			'offset'     => $count,
			'limit'      => $atts['posts'],
			'lightbox'   => $atts['lightbox'],
			'lightboxId' => $feed_id . '-lightbox',
			'username'   => $profile ? $profile['username'] : '',
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'stats'      => ! $preview && '' !== $account && self::site_stats_enabled(),
			'tick'       => ! $preview && class_exists( 'WPIG_Cron' ) && WPIG_Cron::wants_tick(),
			'autoplay'   => 'carousel' === $atts['layout'] ? (int) $atts['tempo'] : 0,
			'preview'    => $preview,
		);

		$classes = array(
			'wpig',
			'wpig-feed',
			'wpig--' . $atts['layout'],
			'wpig--cols-' . $atts['colunas'],
		);
		if ( ! $atts['legenda'] ) {
			$classes[] = 'wpig--no-caption';
		}

		$stories = array();
		if ( $atts['cabecalho'] && $atts['stories'] && $profile && class_exists( 'WPIG_Stories' ) ) {
			$stories = WPIG_Stories::get_active( $account );
		}
		$stories_id = $feed_id . '-stories';

		$header_html = ( $atts['cabecalho'] || $atts['seguir'] ) && $profile
			? self::load_template(
				'header.php',
				array(
					'profile'    => $profile,
					'atts'       => $atts,
					'stories'    => $stories,
					'stories_id' => $stories_id,
				)
			)
			: '';

		if ( ! empty( $stories ) && '' !== $header_html ) {
			WPIG_Stories::enqueue_assets();
			$header_html .= self::load_template(
				'stories.php',
				array(
					'stories_id' => $stories_id,
					'profile'    => $profile,
					'atts'       => $atts,
					'data'       => WPIG_Stories::viewer_data( $stories, $profile ),
				)
			);
		}

		$lightbox_html = $atts['lightbox']
			? self::load_template(
				'lightbox.php',
				array(
					'lightbox_id' => $feed_id . '-lightbox',
					'profile'     => $profile,
					'atts'        => $atts,
				)
			)
			: '';

		return self::load_template(
			'feed.php',
			array(
				'feed_id'       => $feed_id,
				'classes'       => implode( ' ', $classes ),
				'atts'          => $atts,
				'profile'       => $profile,
				'header_html'   => $header_html,
				'cards_html'    => $cards_html,
				'lightbox_html' => $lightbox_html,
				'has_more'      => $atts['carregar_mais'] && $total > $count,
				'config_json'   => wp_json_encode( $config ),
			)
		);
	}

	/**
	 * Perfil com valores padrão seguros.
	 *
	 * @param string $account ID da conta ('' = padrão).
	 * @return array|null
	 */
	public static function get_profile( $account = '' ) {
		if ( ! class_exists( 'WPIG_Repository' ) ) {
			return null;
		}
		$profile = WPIG_Repository::get_profile( $account );
		if ( ! is_array( $profile ) || empty( $profile['username'] ) ) {
			return null;
		}
		$profile = wp_parse_args(
			$profile,
			array(
				'username'        => '',
				'name'            => '',
				'avatar_url'      => '',
				'followers_count' => null,
				'follows_count'   => null,
				'media_count'     => null,
				'biography'       => '',
				'profile_url'     => '',
			)
		);
		if ( empty( $profile['profile_url'] ) ) {
			$profile['profile_url'] = 'https://www.instagram.com/' . rawurlencode( $profile['username'] ) . '/';
		}
		return $profile;
	}

	/**
	 * Renderiza um card (também usado pelo "Carregar mais").
	 *
	 * @param array      $item    Post do Repository.
	 * @param array      $atts    Atributos normalizados.
	 * @param array|null $profile Perfil.
	 * @param string     $account ID da conta.
	 * @return string
	 */
	public static function render_card( $item, $atts, $profile, $account = '' ) {
		if ( ! is_array( $item ) || empty( $item['id'] ) ) {
			return '';
		}
		$card = self::prepare_card( $item, $atts, $profile, $account );
		$html = self::load_template(
			'card.php',
			array(
				'card' => $card,
				'atts' => $atts,
				'item' => $item,
			)
		);
		return (string) apply_filters( 'wpig_card_html', $html, $item, $atts );
	}

	/**
	 * Prepara o "view model" do card e o JSON do lightbox.
	 *
	 * @param array      $item    Post.
	 * @param array      $atts    Atributos.
	 * @param array|null $profile Perfil.
	 * @param string     $account ID da conta.
	 * @return array
	 */
	public static function prepare_card( $item, $atts, $profile, $account = '' ) {
		$username = $profile ? $profile['username'] : '';
		$caption  = isset( $item['caption'] ) ? (string) $item['caption'] : '';
		$type     = isset( $item['media_type'] ) ? strtoupper( (string) $item['media_type'] ) : 'IMAGE';
		$ts       = isset( $item['timestamp'] ) ? (int) $item['timestamp'] : 0;
		$likes    = ( isset( $item['like_count'] ) && null !== $item['like_count'] ) ? (int) $item['like_count'] : null;
		$comments = isset( $item['comments_count'] ) ? (int) $item['comments_count'] : 0;
		$image    = self::normalize_image( isset( $item['image'] ) ? $item['image'] : array() );

		$settings    = method_exists( 'WPIG_Repository', 'get_settings' ) ? WPIG_Repository::get_settings() : get_option( 'wpig_settings', array() );
		$caption_len = ( is_array( $settings ) && isset( $settings['caption_length'] ) ) ? absint( $settings['caption_length'] ) : 120;
		if ( $caption_len < 1 ) {
			$caption_len = 120;
		}

		$short = self::truncate( $caption, $caption_len );

		$alt_text = trim( preg_replace( '/\s+/u', ' ', $caption ) );
		if ( '' === $alt_text ) {
			/* translators: %s: nome de usuário. */
			$alt = $username ? sprintf( __( 'Publicação do Instagram de @%s', 'wp-instagram-feed' ), $username ) : __( 'Publicação do Instagram', 'wp-instagram-feed' );
		} else {
			$alt = self::truncate( $alt_text, 100 );
		}

		$media = array();
		if ( 'CAROUSEL_ALBUM' === $type && ! empty( $item['children'] ) && is_array( $item['children'] ) ) {
			foreach ( $item['children'] as $child ) {
				if ( ! is_array( $child ) ) {
					continue;
				}
				$child_img = self::normalize_image( isset( $child['image'] ) ? $child['image'] : array() );
				if ( '' === $child_img['url'] ) {
					continue;
				}
				$media[] = self::media_json( isset( $child['media_type'] ) ? $child['media_type'] : 'IMAGE', $child_img );
			}
		}
		if ( empty( $media ) && '' !== $image['url'] ) {
			$media[] = self::media_json( $type, $image );
		}

		$time_ago = self::time_ago( $ts );
		$datetime = $ts ? gmdate( 'c', $ts ) : '';
		$permalink = isset( $item['permalink'] ) ? esc_url_raw( $item['permalink'] ) : '';

		$data = array(
			'id'             => (string) $item['id'],
			'type'           => $type,
			'permalink'      => $permalink,
			'caption'        => $caption,
			'time'           => $time_ago,
			'datetime'       => $datetime,
			'likes'          => $atts['curtidas'] ? $likes : null,
			'comments_count' => $comments,
			'media'          => $media,
		);

		if ( $atts['comentarios'] && apply_filters( 'wpig_embed_comments', true, $item ) ) {
			$data['comments'] = $comments > 0 ? self::get_comments_data( (string) $item['id'], $account ) : array();
		}

		$cols  = max( 1, (int) $atts['colunas'] );
		$sizes = sprintf(
			'(max-width: 768px) %1$dvw, (max-width: 1024px) %2$dvw, %3$dvw',
			$cols > 1 ? 50 : 100,
			(int) ceil( 100 / min( $cols, 3 ) ),
			(int) ceil( 100 / $cols )
		);

		return array(
			'id'             => (string) $item['id'],
			'type'           => $type,
			'permalink'      => $permalink,
			'caption'        => $caption,
			'caption_short'  => $short,
			'is_truncated'   => $short !== $caption,
			'alt'            => $alt,
			'image'          => $image,
			'sizes'          => $sizes,
			'likes'          => $likes,
			'comments'       => $comments,
			'time_ago'       => $time_ago,
			'datetime'       => $datetime,
			'date_title'     => $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '',
			'username'       => $username,
			'children_count' => count( $media ),
			'json'           => self::json_for_script( $data ),
		);
	}

	/**
	 * Comentários do cache já formatados para o lightbox.
	 *
	 * @param string $media_id ID da mídia.
	 * @param string $account  ID da conta.
	 * @return array
	 */
	public static function get_comments_data( $media_id, $account = '' ) {
		if ( ! class_exists( 'WPIG_Repository' ) || ! method_exists( 'WPIG_Repository', 'get_comments' ) ) {
			return array();
		}
		$list = WPIG_Repository::get_comments( $media_id, $account );
		if ( ! is_array( $list ) ) {
			return array();
		}
		$out = array();
		foreach ( $list as $comment ) {
			if ( ! is_array( $comment ) ) {
				continue;
			}
			$replies = array();
			if ( ! empty( $comment['replies'] ) && is_array( $comment['replies'] ) ) {
				foreach ( $comment['replies'] as $reply ) {
					if ( is_array( $reply ) ) {
						$replies[] = self::comment_json( $reply );
					}
				}
			}
			$row            = self::comment_json( $comment );
			$row['likes']   = isset( $comment['like_count'] ) ? (int) $comment['like_count'] : 0;
			$row['replies'] = $replies;
			$out[]          = $row;
		}
		return $out;
	}

	/**
	 * Um comentário/resposta em formato de saída.
	 *
	 * @param array $comment Comentário.
	 * @return array
	 */
	private static function comment_json( $comment ) {
		$ts = isset( $comment['timestamp'] ) ? (int) $comment['timestamp'] : 0;
		return array(
			'username' => isset( $comment['username'] ) ? sanitize_text_field( (string) $comment['username'] ) : '',
			'text'     => isset( $comment['text'] ) ? (string) $comment['text'] : '',
			'time'     => self::time_ago( $ts ),
			'datetime' => $ts ? gmdate( 'c', $ts ) : '',
		);
	}

	/**
	 * Dados de uma mídia para o lightbox.
	 *
	 * @param string $type  Tipo.
	 * @param array  $image Imagem normalizada.
	 * @return array
	 */
	private static function media_json( $type, $image ) {
		return array(
			'type'   => strtoupper( (string) $type ),
			'src'    => esc_url_raw( $image['url'] ),
			'srcset' => $image['srcset'],
			'webp'   => esc_url_raw( $image['webp'] ),
			'width'  => $image['width'],
			'height' => $image['height'],
		);
	}

	/**
	 * Garante chaves da imagem.
	 *
	 * @param mixed $image Imagem.
	 * @return array
	 */
	public static function normalize_image( $image ) {
		$image = is_array( $image ) ? $image : array();
		return array(
			'url'    => isset( $image['url'] ) ? (string) $image['url'] : '',
			'width'  => isset( $image['width'] ) ? absint( $image['width'] ) : 0,
			'height' => isset( $image['height'] ) ? absint( $image['height'] ) : 0,
			'srcset' => isset( $image['srcset'] ) ? (string) $image['srcset'] : '',
			'webp'   => isset( $image['webp'] ) ? (string) $image['webp'] : '',
		);
	}

	/**
	 * JSON seguro para <script type="application/json"> (escapa < > & ' ").
	 *
	 * @param mixed $data Dados.
	 * @return string
	 */
	public static function json_for_script( $data ) {
		$json = wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return $json ? $json : '{}';
	}

	/**
	 * "há 2 horas".
	 *
	 * @param int $ts Unix timestamp.
	 * @return string
	 */
	public static function time_ago( $ts ) {
		$ts = (int) $ts;
		if ( $ts <= 0 ) {
			return '';
		}
		$now = time();
		if ( $ts > $now ) {
			$ts = $now;
		}
		/* translators: %s: intervalo de tempo, ex.: "2 horas". */
		return sprintf( __( 'há %s', 'wp-instagram-feed' ), human_time_diff( $ts, $now ) );
	}

	/**
	 * Trunca texto (multibyte) no limite de palavra mais próximo, com reticências.
	 *
	 * @param string $text  Texto.
	 * @param int    $limit Máximo de caracteres.
	 * @return string
	 */
	public static function truncate( $text, $limit ) {
		$text  = (string) $text;
		$limit = (int) $limit;
		if ( $limit < 1 || (int) preg_match_all( '/./su', $text ) <= $limit ) {
			return $text;
		}
		if ( ! preg_match( '/^.{0,' . min( $limit, 60000 ) . '}/su', $text, $m ) ) {
			return $text;
		}
		$cut   = $m[0];
		$space = strrpos( $cut, ' ' );
		if ( false !== $space && $space > strlen( $cut ) * 0.6 ) {
			$cut = substr( $cut, 0, $space );
		}
		return rtrim( $cut, " \t\n\r\0\x0B.,;:!?-" ) . '…';
	}

	/**
	 * Primeira letra (maiúscula) de um texto, para avatar sem imagem.
	 *
	 * @param string $text Texto.
	 * @return string
	 */
	public static function initial( $text ) {
		if ( ! preg_match( '/^./su', (string) $text, $m ) ) {
			return '';
		}
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $m[0], 'UTF-8' ) : strtoupper( $m[0] );
	}

	/**
	 * Ícone SVG (markup estático e confiável, aria-hidden).
	 *
	 * @param string $name instagram|heart|comment|carousel|video|play|close|prev|next.
	 * @param int    $size Tamanho em px.
	 * @return string
	 */
	public static function icon( $name, $size = 16 ) {
		$paths = array(
			'instagram' => '<rect x="3" y="3" width="18" height="18" rx="5" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="12" r="4" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="17.5" cy="6.5" r="1.2" fill="currentColor"/>',
			'heart'     => '<path fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" d="M12 20.5s-7.5-4.6-9.3-9.1C1.5 8.3 3.5 4.5 7.2 4.5c2 0 3.6 1.1 4.8 2.8 1.2-1.7 2.8-2.8 4.8-2.8 3.7 0 5.7 3.8 4.5 6.9-1.8 4.5-9.3 9.1-9.3 9.1z"/>',
			'comment'   => '<path fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" d="M20.7 16.6A9 9 0 1 0 17 20.3l4 1.2-1.3-4.9z"/>',
			'carousel'  => '<rect x="7" y="7" width="14" height="14" rx="2" fill="currentColor"/><path fill="none" stroke="currentColor" stroke-width="2" d="M4 16V5a1 1 0 0 1 1-1h11"/>',
			'video'     => '<path fill="currentColor" d="M8 5.5v13a1 1 0 0 0 1.5.9l10.4-6.5a1 1 0 0 0 0-1.8L9.5 4.6A1 1 0 0 0 8 5.5z"/>',
			'close'     => '<path fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" d="M5 5l14 14M19 5L5 19"/>',
			'prev'      => '<path fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" d="M15.5 5L8.5 12l7 7"/>',
			'next'      => '<path fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" d="M8.5 5l7 7-7 7"/>',
		);
		if ( ! isset( $paths[ $name ] ) ) {
			return '';
		}
		$size = (int) $size;
		return '<svg class="wpig-icon wpig-icon--' . esc_attr( $name ) . '" viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" aria-hidden="true" focusable="false">' . $paths[ $name ] . '</svg>';
	}

	/**
	 * Formata número para exibição.
	 *
	 * @param int|null $n Número.
	 * @return string
	 */
	public static function number( $n ) {
		return null === $n ? '' : number_format_i18n( (int) $n );
	}

	/**
	 * Estado vazio: aviso para administradores, nada para visitantes.
	 *
	 * @param string $reason not_connected|no_posts|unknown_account.
	 * @return string
	 */
	public static function empty_state( $reason ) {
		$caps = array( 'wpig_manage', 'wpig_builder', 'wpig_moderate', 'manage_options' );
		$can  = false;
		foreach ( $caps as $cap ) {
			if ( current_user_can( $cap ) ) {
				$can = true;
				break;
			}
		}
		if ( ! $can ) {
			return '';
		}
		if ( 'not_connected' === $reason ) {
			$msg = __( 'Feed do Instagram: nenhuma conta conectada. Este aviso aparece apenas para quem administra o site.', 'wp-instagram-feed' );
		} elseif ( 'unknown_account' === $reason ) {
			$msg = __( 'Feed do Instagram: a conta informada no atributo “conta” não está conectada. Confira o código no Gerador de shortcode. Este aviso aparece apenas para quem administra o site.', 'wp-instagram-feed' );
		} else {
			$msg = __( 'Feed do Instagram: ainda não há publicações salvas para esta conta. Execute uma sincronização. Este aviso aparece apenas para quem administra o site.', 'wp-instagram-feed' );
		}
		$url = class_exists( 'WPIG_Admin' ) && method_exists( 'WPIG_Admin', 'home_slug' )
			? WPIG_Admin::page_url( WPIG_Admin::home_slug() )
			: admin_url( 'admin.php?page=wp-instagram-feed' );
		return sprintf(
			'<div class="wpig wpig-notice" role="note"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html( $msg ),
			esc_url( $url ),
			esc_html__( 'Abrir o painel do Instagram', 'wp-instagram-feed' )
		);
	}

	/**
	 * Localiza template: tema ({tema}/wp-instagram-feed/{arquivo}) ou plugin.
	 *
	 * @param string $name Arquivo.
	 * @return string
	 */
	public static function locate_template( $name ) {
		$name  = basename( $name );
		$theme = locate_template( array( 'wp-instagram-feed/' . $name ) );
		$path  = $theme ? $theme : WPIG_DIR . 'templates/' . $name;
		return (string) apply_filters( 'wpig_template_path', $path, $name );
	}

	/**
	 * Carrega um template com variáveis locais e retorna o HTML.
	 *
	 * @param string $name Arquivo do template.
	 * @param array  $vars Variáveis disponíveis no template.
	 * @return string
	 */
	public static function load_template( $name, array $vars ) {
		$path = self::locate_template( $name );
		if ( '' === $path || ! is_readable( $path ) ) {
			return '';
		}
		ob_start();
		( static function ( $wpig_template, $wpig_vars ) {
			extract( $wpig_vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
			include $wpig_template;
		} )( $path, $vars );
		return (string) ob_get_clean();
	}
}
