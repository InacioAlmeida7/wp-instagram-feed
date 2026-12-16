<?php
/**
 * Desinstalação: em todos os sites, remove options, transients, agendamentos, a tabela de
 * estatísticas, as capabilities dos papéis e as imagens locais (todas as contas).
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove recursivamente um diretório.
 *
 * @param string $dir Caminho.
 */
function wpig_uninstall_rmdir( $dir ) {
	$dir = untrailingslashit( (string) $dir );
	if ( '' === $dir ) {
		return;
	}
	if ( is_link( $dir ) ) {
		@unlink( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return;
	}
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$upload = wp_upload_dir( null, false );
	$base   = ( is_array( $upload ) && ! empty( $upload['basedir'] ) ) ? realpath( $upload['basedir'] ) : false;
	$real   = realpath( $dir );
	if ( false === $base || false === $real || 0 !== strpos( $real, rtrim( $base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
		return;
	}
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $real, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $iterator as $item ) {
		if ( $item->isDir() && ! $item->isLink() ) {
			@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} else {
			@unlink( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}
	@rmdir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
}

/**
 * Limpa os dados do site atual.
 */
function wpig_uninstall_site() {
	global $wpdb;

	foreach ( array( 'wpig_cron_sync', 'wpig_cron_sync_continue', 'wpig_cron_refresh', 'wpig_cron_stories' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	// Option wpig_cron_runs e transient wpig_admin_cron_lock também são cobertos pelos padrões abaixo.
	// Options (wpig_*: contas, caches por conta, ocultos, Insights da Meta wpig_insights_{id},
	// histórico diário wpig_history_{id}, stories wpig_stories_{id} e métricas de stories
	// wpig_story_insights_{id}, mapa de papéis, versão) e transients (locks, pausas por limite da API
	// wpig_insights_backoff_{id} / wpig_stories_backoff_{id}, wpig_story_bad_metrics_{id}, anti-abuso).
	$like_option    = $wpdb->esc_like( 'wpig_' ) . '%';
	$like_transient = $wpdb->esc_like( '_transient_wpig_' ) . '%';
	$like_timeout   = $wpdb->esc_like( '_transient_timeout_wpig_' ) . '%';

	$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$like_option,
			$like_transient,
			$like_timeout
		)
	);

	foreach ( (array) $names as $name ) {
		if ( 0 === strpos( $name, '_transient_timeout_' ) ) {
			continue;
		}
		if ( 0 === strpos( $name, '_transient_' ) ) {
			delete_transient( substr( $name, strlen( '_transient_' ) ) );
		} else {
			delete_option( $name );
		}
	}

	// Token do sistema (credencial compartilhada da Meta).
	delete_option( 'wpig_system_token' );

	foreach ( array( 'wpig_oauth_state', 'wpig_sync_lock', 'wpig_refresh_pending', 'wpig_upgrading', 'wpig_stories_lock', 'wpig_admin_cron_lock', 'wpig_tick_lock' ) as $transient ) {
		delete_transient( $transient );
	}

	// Tabela de estatísticas anônimas do site.
	$table = $wpdb->prefix . 'wpig_stats';
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// Capabilities próprias em todos os papéis do site.
	if ( function_exists( 'wp_roles' ) ) {
		$roles = wp_roles();
		$caps  = array( 'wpig_manage', 'wpig_builder', 'wpig_analytics', 'wpig_moderate' );
		foreach ( array_keys( $roles->roles ) as $role_name ) {
			$role = $roles->get_role( $role_name );
			if ( ! $role ) {
				continue;
			}
			foreach ( $caps as $cap ) {
				if ( $role->has_cap( $cap ) ) {
					$role->remove_cap( $cap );
				}
			}
		}
	}

	// Imagens locais (raiz + subpastas de todas as contas, inclusive {conta}/stories/).
	$upload = wp_upload_dir( null, false );
	if ( empty( $upload['error'] ) && ! empty( $upload['basedir'] ) ) {
		wpig_uninstall_rmdir( trailingslashit( $upload['basedir'] ) . 'wp-instagram-feed' );
	}
}

if ( is_multisite() ) {
	$wpig_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $wpig_sites as $wpig_site_id ) {
		switch_to_blog( $wpig_site_id );
		wpig_uninstall_site();
		restore_current_blog();
	}
} else {
	wpig_uninstall_site();
}
