<?php
/**
 * Bloco Gutenberg dinâmico wpig/instagram-feed (sem build).
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registra o bloco e renderiza via WPIG_Renderer.
 */
class WPIG_Block {

	const EDITOR_HANDLE = 'wpig-block-editor';

	/**
	 * Registra hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_editor_data' ) );
	}

	/**
	 * Registra scripts do editor e o tipo de bloco.
	 */
	public static function register() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		WPIG_Renderer::register_assets();

		wp_register_script(
			self::EDITOR_HANDLE,
			WPIG_URL . 'blocks/feed/editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-i18n' ),
			defined( 'WPIG_VERSION' ) ? WPIG_VERSION : '1.1.0',
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( self::EDITOR_HANDLE, 'wp-instagram-feed', WPIG_DIR . 'languages' );
		}

		register_block_type(
			WPIG_DIR . 'blocks/feed',
			array(
				'render_callback' => array( __CLASS__, 'render' ),
			)
		);
	}

	/**
	 * Injeta lista de contas apenas quando o editor de blocos é carregado por usuário autorizado.
	 */
	public static function enqueue_editor_data() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		wp_add_inline_script( self::EDITOR_HANDLE, 'window.wpigBlock = ' . wp_json_encode( array( 'accounts' => self::account_options() ) ) . ';', 'before' );
	}

	/**
	 * Contas para o seletor do bloco (somente nome público; nunca tokens).
	 *
	 * @return array[] value/label.
	 */
	public static function account_options() {
		$out = array();
		if ( ! class_exists( 'WPIG_Accounts' ) || ! is_admin() || wp_doing_ajax() || ! current_user_can( 'edit_posts' ) ) {
			return $out;
		}
		foreach ( (array) WPIG_Accounts::all() as $acc ) {
			if ( ! is_array( $acc ) || empty( $acc['id'] ) ) {
				continue;
			}
			$user  = isset( $acc['username'] ) ? (string) $acc['username'] : '';
			$label = ! empty( $acc['label'] ) ? $acc['label'] . ( '' !== $user ? ' (@' . $user . ')' : '' ) : ( '' !== $user ? '@' . $user : (string) $acc['id'] );
			$out[] = array(
				'value' => '' !== $user ? $user : (string) $acc['id'],
				'label' => $label,
			);
		}
		return $out;
	}

	/**
	 * Render callback: converte atributos do bloco (camelCase/booleanos) para o formato do shortcode.
	 *
	 * @param array $attributes Atributos do bloco.
	 * @return string
	 */
	public static function render( $attributes ) {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$map        = array(
			'conta'        => 'conta',
			'posts'        => 'posts',
			'colunas'      => 'colunas',
			'layout'       => 'layout',
			'tempo'        => 'tempo',
			'legenda'      => 'legenda',
			'curtidas'     => 'curtidas',
			'comentarios'  => 'comentarios',
			'cabecalho'    => 'cabecalho',
			'seguir'       => 'seguir', // Ausente em blocos antigos: acompanha `cabecalho`.
			'carregarMais' => 'carregar_mais',
			'verMais'      => 'ver_mais',
			'lightbox'     => 'lightbox',
			'stories'      => 'stories',
		);
		$atts       = array();
		foreach ( $map as $from => $to ) {
			if ( array_key_exists( $from, $attributes ) ) {
				$atts[ $to ] = $attributes[ $from ];
			}
		}

		WPIG_Renderer::enqueue_assets();
		$html = WPIG_Renderer::render( $atts );

		if ( '' === $html ) {
			return '';
		}

		$wrapper = function_exists( 'get_block_wrapper_attributes' ) ? get_block_wrapper_attributes( array( 'class' => 'wpig-block' ) ) : 'class="wpig-block"';
		return '<div ' . $wrapper . '>' . $html . '</div>';
	}
}
