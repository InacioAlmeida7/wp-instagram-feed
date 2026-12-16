<?php
/**
 * Shortcode [wp_instagram_feed].
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registra o shortcode e normaliza seus atributos.
 */
class WPIG_Shortcode {

	const TAG = 'wp_instagram_feed';

	/**
	 * Registra hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'init', array( 'WPIG_Renderer', 'register_assets' ) );
	}

	/**
	 * Registra o shortcode.
	 */
	public static function register() {
		add_shortcode( self::TAG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Atributos padrão (como aceitos no shortcode).
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'conta'         => '',
			'posts'         => '9',
			'colunas'       => '3',
			'legenda'       => 'sim',
			'curtidas'      => 'sim',
			'comentarios'   => 'sim',
			'layout'        => 'grid',
			'tempo'         => '',
			'cabecalho'     => 'sim',
			'seguir'        => '',
			'carregar_mais' => 'sim',
			'ver_mais'      => 'nao',
			'lightbox'      => 'sim',
			'stories'       => 'sim',
		);
	}

	/**
	 * Callback do shortcode. Os assets são enfileirados aqui (e no Renderer),
	 * para funcionar em WPBakery/Elementor sem depender de has_shortcode().
	 *
	 * @param array|string $atts    Atributos.
	 * @param string       $content Conteúdo (não usado).
	 * @return string
	 */
	public static function render( $atts, $content = '' ) {
		$atts = shortcode_atts( self::defaults(), is_array( $atts ) ? $atts : array(), self::TAG );
		WPIG_Renderer::enqueue_assets();
		return WPIG_Renderer::render( $atts );
	}

	/**
	 * Converte sim/não, yes/no, 1/0, true/false, on/off em booleano.
	 *
	 * @param mixed $value   Valor.
	 * @param bool  $default Padrão quando vazio/desconhecido.
	 * @return bool
	 */
	public static function to_bool( $value, $default = true ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 !== (int) $value;
		}
		// Troca o "ã" antes de strtolower(): no PHP < 8.2 strtolower() depende do locale e corromperia o UTF-8.
		$value = strtolower( str_replace( array( 'ã', 'Ã' ), 'a', trim( (string) $value ) ) );
		if ( in_array( $value, array( 'sim', 's', 'yes', 'y', '1', 'true', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $value, array( 'nao', 'não', 'n', 'no', '0', 'false', 'off' ), true ) ) {
			return false;
		}
		return (bool) $default;
	}

	/**
	 * Normaliza atributos (idempotente): inteiros limitados, booleanos e layout.
	 *
	 * @param array $atts Atributos brutos.
	 * @return array {conta:string, posts:int, colunas:int, layout:'grid'|'carousel', tempo:int, legenda..lightbox,stories,seguir:bool}
	 */
	public static function normalize_atts( $atts ) {
		$atts     = is_array( $atts ) ? $atts : array();
		$defaults = self::defaults();
		$out      = array();

		// ID numérico ou nome de usuário do Instagram ('' = conta padrão).
		$conta        = isset( $atts['conta'] ) && is_scalar( $atts['conta'] ) ? ltrim( trim( (string) $atts['conta'] ), '@' ) : '';
		$out['conta'] = substr( (string) preg_replace( '/[^A-Za-z0-9._]/', '', $conta ), 0, 64 );

		$posts        = isset( $atts['posts'] ) ? absint( $atts['posts'] ) : (int) $defaults['posts'];
		$out['posts'] = max( 1, min( 50, $posts ? $posts : (int) $defaults['posts'] ) );

		$cols           = isset( $atts['colunas'] ) ? absint( $atts['colunas'] ) : (int) $defaults['colunas'];
		$out['colunas'] = max( 1, min( 6, $cols ? $cols : (int) $defaults['colunas'] ) );

		$layout        = isset( $atts['layout'] ) ? strtolower( trim( (string) $atts['layout'] ) ) : 'grid';
		$out['layout'] = in_array( $layout, array( 'carrossel', 'carousel', 'slider' ), true ) ? 'carousel' : 'grid';

		foreach ( array( 'legenda', 'curtidas', 'comentarios', 'cabecalho', 'carregar_mais', 'ver_mais', 'lightbox', 'stories' ) as $key ) {
			$out[ $key ] = isset( $atts[ $key ] ) ? self::to_bool( $atts[ $key ], true ) : true;
		}

		// `seguir` vazio/ausente acompanha `cabecalho` (compatibilidade: cabecalho="nao" esconde os dois).
		$seguir = isset( $atts['seguir'] ) && is_scalar( $atts['seguir'] ) ? $atts['seguir'] : '';
		$seguir = is_string( $seguir ) ? trim( $seguir ) : $seguir;
		$out['seguir'] = '' === $seguir ? $out['cabecalho'] : self::to_bool( $seguir, true );

		// Avanço automático do carrossel em segundos (0 = desligado). Vazio = 5 no carrossel.
		$tempo = isset( $atts['tempo'] ) && is_scalar( $atts['tempo'] ) ? trim( (string) $atts['tempo'] ) : '';
		if ( '' === $tempo || ! is_numeric( $tempo ) ) {
			$out['tempo'] = 'carousel' === $out['layout'] ? 5 : 0;
		} else {
			$out['tempo'] = max( 0, min( 60, (int) round( (float) $tempo ) ) );
		}

		return $out;
	}
}
