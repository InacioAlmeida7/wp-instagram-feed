<?php
/**
 * Integração com WPBakery (js_composer).
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Mapeia o shortcode [wp_instagram_feed] como elemento do WPBakery.
 */
class WPIG_WPBakery {

	/**
	 * Registra hooks.
	 */
	public static function init() {
		add_action( 'vc_before_init', array( __CLASS__, 'map' ) );
	}

	/**
	 * Opções Sim/Não (dropdown, pois checkbox desmarcado não sobrescreve o padrão "sim").
	 *
	 * @return array
	 */
	private static function yes_no() {
		return array(
			__( 'Sim', 'wp-instagram-feed' ) => 'sim',
			__( 'Não', 'wp-instagram-feed' ) => 'nao',
		);
	}

	/**
	 * Contas para o dropdown (rótulo => valor; '' = conta padrão).
	 *
	 * @return array
	 */
	private static function accounts() {
		$out = array( __( 'Conta padrão', 'wp-instagram-feed' ) => '' );
		if ( ! class_exists( 'WPIG_Repository' ) || ! method_exists( 'WPIG_Repository', 'get_accounts' ) ) {
			return $out;
		}
		foreach ( (array) WPIG_Repository::get_accounts() as $acc ) {
			if ( ! is_array( $acc ) || empty( $acc['id'] ) ) {
				continue;
			}
			$user  = isset( $acc['username'] ) ? (string) $acc['username'] : '';
			$label = '' !== $user ? '@' . $user : (string) $acc['id'];
			if ( ! empty( $acc['label'] ) ) {
				$label = $acc['label'] . ' (' . $label . ')';
			}
			$out[ $label ] = '' !== $user ? $user : (string) $acc['id'];
		}
		return $out;
	}

	/**
	 * Chama vc_map.
	 */
	public static function map() {
		if ( ! function_exists( 'vc_map' ) ) {
			return;
		}

		$group = __( 'Exibição', 'wp-instagram-feed' );
		$bools = array(
			'legenda'       => __( 'Mostrar legenda', 'wp-instagram-feed' ),
			'curtidas'      => __( 'Mostrar curtidas', 'wp-instagram-feed' ),
			'comentarios'   => __( 'Mostrar comentários', 'wp-instagram-feed' ),
			'cabecalho'     => __( 'Mostrar cabeçalho do perfil (foto, nome e números)', 'wp-instagram-feed' ),
			'carregar_mais' => __( 'Botão "Carregar mais"', 'wp-instagram-feed' ),
			'ver_mais'      => __( 'Link "Ver mais no Instagram"', 'wp-instagram-feed' ),
			'lightbox'      => __( 'Abrir publicações em lightbox', 'wp-instagram-feed' ),
			'stories'       => __( 'Mostrar stories (quando houver)', 'wp-instagram-feed' ),
		);

		$params = array(
			array(
				'type'        => 'dropdown',
				'heading'     => __( 'Conta do Instagram', 'wp-instagram-feed' ),
				'param_name'  => 'conta',
				'value'       => self::accounts(),
				'settings'         => array( 'default' => '' ),
				'admin_label' => true,
				'description' => __( 'Use “Conta padrão” na maioria dos casos.', 'wp-instagram-feed' ),
			),
			array(
				'type'        => 'textfield',
				'heading'     => __( 'Quantidade de publicações', 'wp-instagram-feed' ),
				'param_name'  => 'posts',
				'value'       => '9',
				'admin_label' => true,
				'description' => __( 'Entre 1 e 50.', 'wp-instagram-feed' ),
			),
			array(
				'type'       => 'dropdown',
				'heading'    => __( 'Colunas', 'wp-instagram-feed' ),
				'param_name' => 'colunas',
				'value'      => array( '1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', '6' => '6' ),
				'settings'        => array( 'default' => '3' ),
			),
			array(
				'type'        => 'dropdown',
				'heading'     => __( 'Layout', 'wp-instagram-feed' ),
				'param_name'  => 'layout',
				'value'       => array(
					__( 'Grade', 'wp-instagram-feed' )     => 'grid',
					__( 'Carrossel', 'wp-instagram-feed' ) => 'carrossel',
				),
				'settings'         => array( 'default' => 'grid' ),
				'admin_label' => true,
			),
			array(
				'type'        => 'textfield',
				'heading'     => __( 'Tempo do carrossel (segundos)', 'wp-instagram-feed' ),
				'param_name'  => 'tempo',
				'value'       => '5',
				'description' => __( 'Intervalo do avanço automático, de 0 a 60. 0 = não avança sozinho.', 'wp-instagram-feed' ),
				'dependency'  => array(
					'element' => 'layout',
					'value'   => array( 'carrossel' ),
				),
			),
		);

		foreach ( $bools as $name => $label ) {
			$params[] = array(
				'type'       => 'dropdown',
				'heading'    => $label,
				'param_name' => $name,
				'value'      => self::yes_no(),
				'settings'        => array( 'default' => 'ver_mais' === $name ? 'nao' : 'sim' ),
				'group'      => $group,
			);
		}

		$params[] = array(
			'type'        => 'dropdown',
			'heading'     => __( 'Botão “Seguir no Instagram”', 'wp-instagram-feed' ),
			'param_name'  => 'seguir',
			'value'       => array(
				__( 'Igual ao cabeçalho do perfil', 'wp-instagram-feed' ) => '',
				__( 'Sim', 'wp-instagram-feed' )                         => 'sim',
				__( 'Não', 'wp-instagram-feed' )                         => 'nao',
			),
			'settings'    => array( 'default' => '' ),
			'description' => __( 'Independente do cabeçalho do perfil.', 'wp-instagram-feed' ),
			'group'       => $group,
		);

		vc_map(
			array(
				'name'        => __( 'Feed do Instagram (WPIG)', 'wp-instagram-feed' ),
				'base'        => WPIG_Shortcode::TAG,
				'category'    => __( 'Conteúdo', 'wp-instagram-feed' ),
				'description' => __( 'Publicações do Instagram a partir do cache local.', 'wp-instagram-feed' ),
				'icon'        => 'icon-wpb-images-stack',
				'params'      => $params,
			)
		);
	}
}
