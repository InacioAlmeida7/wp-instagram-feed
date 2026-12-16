<?php
/**
 * Plugin Name:       WP Instagram Feed
 * Description:       Feed do Instagram para WordPress com múltiplas contas, cache local de imagens, lightbox, comentários, stories, métricas, shortcode, bloco e elemento WPBakery.
 * Version:           1.6.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Inácio Almeida
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-instagram-feed
 * Domain Path:       /languages
 * Network:           false
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

define( 'WPIG_VERSION', '1.6.0' );
define( 'WPIG_FILE', __FILE__ );
define( 'WPIG_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPIG_URL', plugin_dir_url( __FILE__ ) );

/** Option com a versão dos dados instalada no site (migrações). */
define( 'WPIG_DB_VERSION_OPTION', 'wpig_db_version' );

$wpig_files = array(
	'class-crypto.php',
	'class-capabilities.php',
	'class-accounts.php',
	'class-api.php',
	'class-repository.php',
	'class-token.php',
	'class-sync.php',
	'class-analytics.php',
	'class-cron.php',
	'class-admin.php',
	'class-renderer.php',
	'class-shortcode.php',
	'class-ajax.php',
	'class-block.php',
	'class-wpbakery.php',
);
$wpig_admin_files = glob( WPIG_DIR . 'includes/class-admin-*.php' );
if ( is_array( $wpig_admin_files ) ) {
	sort( $wpig_admin_files );
	foreach ( $wpig_admin_files as $wpig_admin_file ) {
		$wpig_files[] = basename( $wpig_admin_file );
	}
}
foreach ( $wpig_files as $wpig_file ) {
	if ( file_exists( WPIG_DIR . 'includes/' . $wpig_file ) ) {
		require_once WPIG_DIR . 'includes/' . $wpig_file;
	}
}
unset( $wpig_files, $wpig_admin_files, $wpig_admin_file, $wpig_file );
if ( file_exists( WPIG_DIR . 'includes/class-stories.php' ) ) { require_once WPIG_DIR . 'includes/class-stories.php'; }
if ( class_exists( 'WPIG_Stories' ) ) { WPIG_Stories::init(); }

add_filter( 'cron_schedules', array( 'WPIG_Cron', 'add_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval

/**
 * Inicializa os componentes do plugin.
 */
function wpig_bootstrap() {
	foreach ( array( 'WPIG_Cron', 'WPIG_Analytics', 'WPIG_Admin', 'WPIG_Shortcode', 'WPIG_Ajax', 'WPIG_Block', 'WPIG_WPBakery' ) as $class ) {
		if ( class_exists( $class ) && method_exists( $class, 'init' ) ) {
			call_user_func( array( $class, 'init' ) );
		}
	}
}
add_action( 'plugins_loaded', 'wpig_bootstrap' );

/**
 * Atualização de versão sem reativar: roda as migrações pendentes no primeiro carregamento
 * de cada site (idempotente; protegido por um lock curto).
 */
function wpig_maybe_upgrade() {
	$installed = (string) get_option( WPIG_DB_VERSION_OPTION, '' );
	if ( '' !== $installed && version_compare( $installed, WPIG_VERSION, '>=' ) ) {
		return;
	}
	if ( false !== get_transient( 'wpig_upgrading' ) ) {
		return;
	}
	set_transient( 'wpig_upgrading', time(), MINUTE_IN_SECONDS );
	wpig_run_upgrade( $installed );
	delete_transient( 'wpig_upgrading' );
}
add_action( 'plugins_loaded', 'wpig_maybe_upgrade', 5 );

/**
 * Executa as migrações a partir da versão instalada.
 *
 * @param string $from Versão instalada ('' = 1.2 ou instalação nova).
 */
function wpig_run_upgrade( $from ) {
	if ( '' === $from || version_compare( $from, '1.3.0', '<' ) ) {
		$id = WPIG_Accounts::migrate_legacy();
		if ( '' !== $id ) {
			$acc = WPIG_Accounts::get( $id );
			// Imagens que não puderam ser movidas: sincroniza logo para recriá-las na pasta da conta.
			if ( $acc && ! empty( $acc['legacy_files'] ) && ! wp_next_scheduled( WPIG_Cron::CONTINUE_HOOK ) ) {
				update_option( WPIG_Sync::QUEUE_OPTION, array( $id ), false );
				wp_schedule_single_event( time(), WPIG_Cron::CONTINUE_HOOK );
			}
		}
	}

	WPIG_Capabilities::grant_defaults();
	WPIG_Analytics::maybe_install_table();
	WPIG_Sync::ensure_upload_dir();

	if ( '' !== $from && version_compare( $from, '1.4.4', '<' ) ) {
		WPIG_Cron::maybe_migrate_mode();
	}

	update_option( WPIG_DB_VERSION_OPTION, WPIG_VERSION );
}

/**
 * Carrega as traduções.
 */
function wpig_load_textdomain() {
	load_plugin_textdomain( 'wp-instagram-feed', false, dirname( plugin_basename( WPIG_FILE ) ) . '/languages' );
}
add_action( 'init', 'wpig_load_textdomain' );

/**
 * Executa um callback em cada site da rede (ativação network-wide) ou só no atual.
 *
 * @param callable $callback     Callback por site.
 * @param bool     $network_wide Ativação/desativação na rede inteira.
 */
function wpig_for_each_site( $callback, $network_wide ) {
	if ( is_multisite() && $network_wide ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id );
			call_user_func( $callback );
			restore_current_blog();
		}
		return;
	}
	call_user_func( $callback );
}

/**
 * Ativação em um site: migrações, capabilities, tabela, pasta de cache e agendamentos.
 */
function wpig_activate_site() {
	WPIG_Accounts::flush();
	WPIG_Repository::flush();
	$installed = (string) get_option( WPIG_DB_VERSION_OPTION, '' );
	if ( '' === $installed || version_compare( $installed, WPIG_VERSION, '<' ) ) {
		wpig_run_upgrade( $installed );
	} else {
		WPIG_Capabilities::grant_defaults();
		WPIG_Analytics::maybe_install_table();
		WPIG_Sync::ensure_upload_dir();
	}
	WPIG_Cron::schedule();
}

/**
 * Desativação em um site: remove os eventos (os dados são mantidos).
 */
function wpig_deactivate_site() {
	WPIG_Cron::unschedule();
	delete_transient( WPIG_Sync::LOCK );
}

/**
 * @param bool $network_wide Ativação na rede.
 */
function wpig_activate( $network_wide = false ) {
	wpig_for_each_site( 'wpig_activate_site', (bool) $network_wide );
}

/**
 * @param bool $network_wide Desativação na rede.
 */
function wpig_deactivate( $network_wide = false ) {
	wpig_for_each_site( 'wpig_deactivate_site', (bool) $network_wide );
}

register_activation_hook( __FILE__, 'wpig_activate' );
register_deactivation_hook( __FILE__, 'wpig_deactivate' );
