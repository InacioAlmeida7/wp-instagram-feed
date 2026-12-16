<?php
/**
 * Capabilities próprias do plugin e mapa papéis × capabilities.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

class WPIG_Capabilities {

	const MANAGE    = 'wpig_manage';
	const BUILDER   = 'wpig_builder';
	const ANALYTICS = 'wpig_analytics';
	const MODERATE  = 'wpig_moderate';

	const OPTION = 'wpig_roles_map';

	/** Papel que nunca perde as capabilities. */
	const LOCKED_ROLE = 'administrator';

	/**
	 * Capabilities do plugin com rótulo e descrição.
	 *
	 * @return array cap => ['label'=>string,'description'=>string]
	 */
	public static function all() {
		return array(
			self::MANAGE    => array(
				'label'       => __( 'Gerenciar', 'wp-instagram-feed' ),
				'description' => __( 'Contas, tokens, configurações técnicas, limpeza de cache, permissões e ajuda técnica.', 'wp-instagram-feed' ),
			),
			self::BUILDER   => array(
				'label'       => __( 'Gerador de shortcode', 'wp-instagram-feed' ),
				'description' => __( 'Montar o feed com pré-visualização e copiar o shortcode.', 'wp-instagram-feed' ),
			),
			self::ANALYTICS => array(
				'label'       => __( 'Métricas', 'wp-instagram-feed' ),
				'description' => __( 'Ver a página de métricas (cliques no feed do site).', 'wp-instagram-feed' ),
			),
			self::MODERATE  => array(
				'label'       => __( 'Moderação', 'wp-instagram-feed' ),
				'description' => __( 'Ocultar publicações e sincronizar agora.', 'wp-instagram-feed' ),
			),
		);
	}

	/**
	 * Lista simples de capabilities.
	 *
	 * @return string[]
	 */
	public static function caps() {
		return array_keys( self::all() );
	}

	/**
	 * Mapa padrão cap => [papéis]. Editores = publicação/comunicação.
	 *
	 * @return array
	 */
	public static function default_map() {
		$map = array(
			self::MANAGE    => array( 'administrator' ),
			self::BUILDER   => array( 'administrator', 'editor' ),
			self::ANALYTICS => array( 'administrator', 'editor' ),
			self::MODERATE  => array( 'administrator', 'editor' ),
		);
		return (array) apply_filters( 'wpig_default_roles_map', $map );
	}

	/**
	 * Mapa salvo (ou o padrão, se nunca foi salvo).
	 *
	 * @return array cap => [roles]
	 */
	public static function get_map() {
		$saved = get_option( self::OPTION, null );
		$map   = is_array( $saved ) ? $saved : self::default_map();
		return self::normalize_map( $map, false );
	}

	/**
	 * Concede as capabilities do mapa (salvo ou padrão) aos papéis existentes. Nunca remove nada.
	 * Executado na ativação e na atualização de versão, por site.
	 */
	public static function grant_defaults() {
		if ( ! function_exists( 'wp_roles' ) ) {
			return;
		}
		$saved = get_option( self::OPTION, null );
		$map   = is_array( $saved ) ? self::normalize_map( $saved, false ) : self::default_map();

		$roles = wp_roles();
		foreach ( $map as $cap => $role_names ) {
			foreach ( (array) $role_names as $role_name ) {
				$role = $roles->get_role( $role_name );
				if ( $role && ! $role->has_cap( $cap ) ) {
					$role->add_cap( $cap );
				}
			}
		}
		$admin = $roles->get_role( self::LOCKED_ROLE );
		if ( $admin ) {
			foreach ( self::caps() as $cap ) {
				if ( ! $admin->has_cap( $cap ) ) {
					$admin->add_cap( $cap );
				}
			}
		}

		if ( ! is_array( $saved ) ) {
			update_option( self::OPTION, self::normalize_map( $map, false ), false );
		}
	}

	/**
	 * Aplica um mapa cap => [roles]: adiciona/remove as capabilities em todos os papéis do site.
	 * O papel administrator mantém sempre todas as capabilities.
	 *
	 * @param array $map Mapa cap => [roles] (papéis inexistentes são ignorados).
	 * @return array Mapa efetivamente salvo.
	 */
	public static function apply_map( $map ) {
		$map   = self::normalize_map( is_array( $map ) ? $map : array(), true );
		$roles = wp_roles();

		foreach ( array_keys( $roles->roles ) as $role_name ) {
			$role = $roles->get_role( $role_name );
			if ( ! $role ) {
				continue;
			}
			foreach ( self::caps() as $cap ) {
				$want = in_array( $role_name, $map[ $cap ], true );
				$has  = $role->has_cap( $cap );
				if ( $want && ! $has ) {
					$role->add_cap( $cap );
				} elseif ( ! $want && $has ) {
					$role->remove_cap( $cap );
				}
			}
		}

		update_option( self::OPTION, $map, false );
		return $map;
	}

	/**
	 * Remove as capabilities de todos os papéis e apaga o mapa (desinstalação).
	 */
	public static function remove_all() {
		if ( function_exists( 'wp_roles' ) ) {
			$roles = wp_roles();
			foreach ( array_keys( $roles->roles ) as $role_name ) {
				$role = $roles->get_role( $role_name );
				if ( ! $role ) {
					continue;
				}
				foreach ( self::caps() as $cap ) {
					if ( $role->has_cap( $cap ) ) {
						$role->remove_cap( $cap );
					}
				}
			}
		}
		delete_option( self::OPTION );
	}

	/**
	 * O usuário atual tem a capability (super admin sempre tem).
	 *
	 * @param string $cap Capability.
	 * @return bool
	 */
	public static function current_user_can( $cap ) {
		if ( is_multisite() && is_super_admin() ) {
			return true;
		}
		return current_user_can( $cap );
	}

	/**
	 * O usuário atual tem ao menos uma das capabilities do plugin.
	 *
	 * @return bool
	 */
	public static function current_user_can_any() {
		foreach ( self::caps() as $cap ) {
			if ( self::current_user_can( $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Normaliza o mapa: só capabilities conhecidas, só papéis existentes (se $strict), administrator sempre incluso.
	 *
	 * @param array $map    Mapa.
	 * @param bool  $strict Remove papéis que não existem no site.
	 * @return array
	 */
	private static function normalize_map( array $map, $strict ) {
		$existing = array();
		if ( $strict && function_exists( 'wp_roles' ) ) {
			$existing = array_keys( wp_roles()->roles );
		}

		$out = array();
		foreach ( self::caps() as $cap ) {
			$list = isset( $map[ $cap ] ) ? (array) $map[ $cap ] : array();
			$list = array_map( 'sanitize_key', array_map( 'strval', $list ) );
			if ( $strict ) {
				$list = array_intersect( $list, $existing );
			}
			$list[]      = self::LOCKED_ROLE;
			$out[ $cap ] = array_values( array_unique( array_filter( $list ) ) );
		}
		return $out;
	}
}
