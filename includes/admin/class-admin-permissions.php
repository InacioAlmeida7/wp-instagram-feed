<?php
/**
 * Página "Permissões": papéis × capabilities do plugin.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Permissões (capability wpig_manage).
 */
class WPIG_Admin_Permissions {

	/**
	 * Capabilities com rótulo e descrição.
	 *
	 * @return array
	 */
	private static function caps() {
		if ( class_exists( 'WPIG_Capabilities' ) ) {
			return WPIG_Capabilities::all();
		}
		return array();
	}

	public static function action_save_permissions() {
		if ( ! class_exists( 'WPIG_Capabilities' ) ) {
			WPIG_Admin::redirect( WPIG_Admin::PAGE_PERMISSIONS, 'error', __( 'Recurso indisponível.', 'wp-instagram-feed' ) );
		}
		$posted = isset( $_POST['wpig_map'] ) && is_array( $_POST['wpig_map'] ) ? wp_unslash( $_POST['wpig_map'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitizado abaixo.
		$roles  = array_keys( wp_roles()->roles );
		$map    = array();
		foreach ( array_keys( self::caps() ) as $cap ) {
			$list = isset( $posted[ $cap ] ) ? array_map( 'sanitize_key', (array) $posted[ $cap ] ) : array();
			$list = array_values( array_intersect( $list, $roles ) );
			$list[] = WPIG_Capabilities::LOCKED_ROLE;
			$map[ $cap ] = array_values( array_unique( $list ) );
		}
		WPIG_Capabilities::apply_map( $map );
		WPIG_Admin::redirect( WPIG_Admin::PAGE_PERMISSIONS, 'success', __( 'Permissões salvas. As mudanças valem a partir do próximo carregamento de página de cada usuário.', 'wp-instagram-feed' ) );
	}

	public static function render() {
		WPIG_Admin_UI::open( WPIG_Admin::PAGE_PERMISSIONS );

		$caps = self::caps();
		if ( empty( $caps ) ) {
			WPIG_Admin_UI::alert( 'error', esc_html__( 'O controle de permissões não está disponível nesta instalação.', 'wp-instagram-feed' ) );
			WPIG_Admin_UI::close();
			return;
		}

		$map    = WPIG_Capabilities::get_map();
		$locked = WPIG_Capabilities::LOCKED_ROLE;
		$roles  = wp_roles()->roles;

		WPIG_Admin_UI::alert(
			'info',
			esc_html__( 'Marque o que cada papel de usuário pode fazer no plugin. O papel Administrador sempre tem acesso total e não pode ser alterado aqui. Super administradores da rede também têm acesso total.', 'wp-instagram-feed' )
		);

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-wpig-dirty-form>';
		echo '<input type="hidden" name="action" value="wpig_save_permissions">';
		wp_nonce_field( 'wpig_save_permissions' );

		WPIG_Admin_UI::card_open( __( 'Papéis e permissões', 'wp-instagram-feed' ), __( 'Padrão: Administrador gerencia tudo; Editor usa o gerador, as métricas e a moderação.', 'wp-instagram-feed' ) );
		echo '<div class="wpig-tablewrap"><table class="wpig-table wpig-table--matrix"><thead><tr><th scope="col">' . esc_html__( 'Papel', 'wp-instagram-feed' ) . '</th>';
		foreach ( $caps as $cap => $def ) {
			echo '<th scope="col" class="wpig-center"><span class="wpig-th">' . esc_html( $def['label'] ) . '</span><span class="wpig-th__desc">' . esc_html( $def['description'] ) . '</span></th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $roles as $slug => $role ) {
			$is_locked = $slug === $locked;
			$label     = translate_user_role( isset( $role['name'] ) ? $role['name'] : $slug );
			echo '<tr' . ( $is_locked ? ' class="is-locked"' : '' ) . '><th scope="row"><strong>' . esc_html( $label ) . '</strong><br><span class="wpig-small wpig-muted wpig-mono">' . esc_html( $slug ) . '</span></th>';
			foreach ( array_keys( $caps ) as $cap ) {
				$on    = $is_locked || in_array( $slug, isset( $map[ $cap ] ) ? (array) $map[ $cap ] : array(), true );
				$id    = 'wpig-perm-' . $slug . '-' . $cap;
				$title = sprintf( '%s — %s', $label, $caps[ $cap ]['label'] );
				echo '<td class="wpig-center">';
				if ( $is_locked ) {
					echo '<span class="wpig-lock" title="' . esc_attr__( 'Sempre permitido', 'wp-instagram-feed' ) . '">' . WPIG_Admin_UI::icon( 'lock', 14 ) . '<input type="checkbox" checked disabled aria-label="' . esc_attr( $title ) . '"></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				} else {
					printf(
						'<input type="checkbox" id="%1$s" name="wpig_map[%2$s][]" value="%3$s"%4$s aria-label="%5$s">',
						esc_attr( $id ),
						esc_attr( $cap ),
						esc_attr( $slug ),
						checked( $on, true, false ),
						esc_attr( $title )
					);
				}
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
		WPIG_Admin_UI::card_close();

		echo '<div class="wpig-savebar">';
		echo '<span class="wpig-chip wpig-chip--yellow" data-wpig-dirty hidden>' . esc_html__( 'Alterações não salvas', 'wp-instagram-feed' ) . '</span>';
		echo '<button type="submit" class="wpig-btn wpig-btn--primary">' . esc_html__( 'Salvar alterações', 'wp-instagram-feed' ) . '</button>';
		echo '</div></form>';

		WPIG_Admin_UI::close();
	}
}
