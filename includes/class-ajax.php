<?php
/**
 * Endpoints AJAX públicos (somente leitura do cache local).
 *
 * - wpig_load_more: retorna HTML de cards (com JSON do lightbox embutido) + has_more.
 * - wpig_comments:  retorna comentários do cache de uma mídia visível (fallback
 *   quando os comentários não estão embutidos no card; ver filtro wpig_embed_comments).
 * (O endpoint de estatísticas wpig_track é registrado por WPIG_Analytics.)
 *
 * Nenhum endpoint chama a API do Instagram.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handlers AJAX.
 */
class WPIG_Ajax {

	/**
	 * Registra hooks (usuários logados e visitantes).
	 */
	public static function init() {
		add_action( 'wp_ajax_wpig_load_more', array( __CLASS__, 'load_more' ) );
		add_action( 'wp_ajax_nopriv_wpig_load_more', array( __CLASS__, 'load_more' ) );
		add_action( 'wp_ajax_wpig_comments', array( __CLASS__, 'comments' ) );
		add_action( 'wp_ajax_nopriv_wpig_comments', array( __CLASS__, 'comments' ) );
	}

	/**
	 * Verifica a disponibilidade do repositório.
	 *
	 * Sem nonce de propósito: os endpoints são leitura pública do mesmo cache já
	 * exibido na página, não alteram estado e um nonce embutido em páginas
	 * servidas por cache (Autoptimize/cache de página) expiraria após 12–24h.
	 * Todos os parâmetros são sanitizados e limitados.
	 */
	private static function guard() {
		if ( ! class_exists( 'WPIG_Repository' ) ) {
			wp_send_json_error( array( 'message' => __( 'Feed indisponível.', 'wp-instagram-feed' ) ), 404 );
		}
	}

	/**
	 * Conta enviada pelo feed (parâmetro `account`, ou `conta` dos atributos).
	 *
	 * @param string $fallback Valor do atributo conta.
	 * @return string|null ID resolvido ('' = padrão quando nenhum foi informado; null = desconhecida).
	 */
	private static function posted_account( $fallback = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitizado abaixo.
		$raw      = isset( $_POST['account'] ) && is_string( $_POST['account'] ) && '' !== $_POST['account'] ? wp_unslash( $_POST['account'] ) : (string) $fallback;
		$raw      = substr( (string) preg_replace( '/[^A-Za-z0-9._]/', '', $raw ), 0, 64 );
		$resolved = WPIG_Renderer::resolve_account( $raw );
		if ( '' !== $raw && '' === $resolved ) {
			return null;
		}
		return $resolved;
	}

	/**
	 * Decodifica e normaliza atributos enviados pelo feed.
	 *
	 * @return array
	 */
	private static function posted_atts() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decodificado e normalizado abaixo.
		$raw_atts = isset( $_POST['atts'] ) ? wp_unslash( $_POST['atts'] ) : '';
		$atts     = ( is_string( $raw_atts ) && strlen( $raw_atts ) <= 2048 ) ? json_decode( $raw_atts, true ) : array();
		return WPIG_Shortcode::normalize_atts( is_array( $atts ) ? $atts : array() );
	}

	/**
	 * Valida a assinatura stateless enviada no config do feed.
	 *
	 * @param string $account ID da conta.
	 * @param array  $atts    Atributos normalizados.
	 * @return bool
	 */
	private static function verify_signature( $account, array $atts ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- assinatura HMAC stateless.
		$sig = isset( $_POST['sig'] ) && is_string( $_POST['sig'] ) ? sanitize_text_field( wp_unslash( $_POST['sig'] ) ) : '';
		if ( '' === $sig || ! method_exists( 'WPIG_Renderer', 'sign_feed' ) ) {
			return false;
		}
		return hash_equals( WPIG_Renderer::sign_feed( (string) $account, $atts ), $sig );
	}

	/**
	 * "Carregar mais".
	 */
	public static function load_more() {
		self::guard();

		$atts    = self::posted_atts();
		$account = self::posted_account( $atts['conta'] );
		if ( null === $account ) {
			wp_send_json_error( array( 'message' => __( 'Conta não encontrada.', 'wp-instagram-feed' ) ), 404 );
		}
		if ( empty( $atts['carregar_mais'] ) || ! self::verify_signature( $account, $atts ) ) {
			wp_send_json_error( array( 'message' => __( 'Requisição inválida.', 'wp-instagram-feed' ) ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- assinatura HMAC verificada acima.
		$offset = isset( $_POST['offset'] ) && is_scalar( $_POST['offset'] ) ? min( 1000, max( 0, (int) $_POST['offset'] ) ) : 0;
		$limit  = isset( $_POST['limit'] ) && is_scalar( $_POST['limit'] ) ? (int) $_POST['limit'] : $atts['posts'];
		$limit  = max( 1, min( 50, $limit ) );
		// phpcs:enable

		$items   = WPIG_Repository::get_media( $limit, $offset, $account );
		$items   = is_array( $items ) ? $items : array();
		$profile = WPIG_Renderer::get_profile( $account );

		$html = '';
		foreach ( $items as $item ) {
			$html .= WPIG_Renderer::render_card( $item, $atts, $profile, $account );
		}

		$next  = $offset + count( $items );
		$total = (int) WPIG_Repository::count_media( $account );

		wp_send_json_success(
			array(
				'html'        => $html,
				'count'       => count( $items ),
				'next_offset' => $next,
				'has_more'    => ! empty( $items ) && $next < $total,
			)
		);
	}

	/**
	 * Comentários de uma mídia (somente do cache e somente de mídias não ocultas).
	 */
	public static function comments() {
		self::guard();

		$atts     = self::posted_atts();
		$media_id = self::posted_media_id();
		$account  = self::posted_account( isset( $atts['conta'] ) ? $atts['conta'] : '' );
		if ( null === $account ) {
			wp_send_json_error( array( 'message' => __( 'Conta não encontrada.', 'wp-instagram-feed' ) ), 404 );
		}
		if ( empty( $atts['comentarios'] ) || ! self::verify_signature( $account, $atts ) ) {
			wp_send_json_error( array( 'message' => __( 'Comentários desativados para este feed.', 'wp-instagram-feed' ) ), 403 );
		}
		if ( '' === $media_id || ! self::is_visible( $media_id, $account ) ) {
			wp_send_json_error( array( 'message' => __( 'Publicação não encontrada.', 'wp-instagram-feed' ) ), 404 );
		}

		wp_send_json_success( array( 'comments' => WPIG_Renderer::get_comments_data( $media_id, $account ) ) );
	}

	/**
	 * media_id enviado (sanitizado).
	 *
	 * @return string
	 */
	private static function posted_media_id() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitizado abaixo.
		$raw = isset( $_POST['media_id'] ) && is_string( $_POST['media_id'] ) ? wp_unslash( $_POST['media_id'] ) : '';
		return substr( (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', $raw ), 0, 64 );
	}

	/**
	 * A mídia está no cache da conta e não foi ocultada?
	 *
	 * @param string $media_id ID.
	 * @param string $account  ID da conta.
	 * @return bool
	 */
	private static function is_visible( $media_id, $account = '' ) {
		$total = max( 1, (int) WPIG_Repository::count_media( $account ) );
		$items = WPIG_Repository::get_media( $total, 0, $account );
		if ( ! is_array( $items ) ) {
			return false;
		}
		foreach ( $items as $item ) {
			if ( isset( $item['id'] ) && (string) $item['id'] === $media_id ) {
				return true;
			}
		}
		return false;
	}
}
