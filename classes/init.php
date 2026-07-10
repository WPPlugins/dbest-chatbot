<?php
/**
 * Autoloader and initialization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PSR-4 Autoloader for DBestWP classes
 */
spl_autoload_register(
	function ( $class ) {
		$prefix = 'DBestWP_';
		if ( strncmp( $prefix, $class, strlen( $prefix ) ) !== 0 ) {
			return;   // not ours
		}

		$relative = substr( $class, strlen( $prefix ) );
		$file = DBESTWP_PATH . '/classes/' . strtolower( str_replace( '_', '/', $relative ) ) . '.php';
		// Fallback for v3.0 flat layout (DBestWP_Admin → classes/admin.php,
		// DBestWP_Connection → classes/connection.php, DBestWP_Admin_Leads →
		// classes/admin_leads.php — keep underscores for these)
		if ( ! file_exists( $file ) ) {
			$file = DBESTWP_PATH . '/classes/' . strtolower( $relative ) . '.php';
		}

		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

/**
 * Add plugin settings link
 */
add_filter(
	'plugin_action_links_' . plugin_basename( DBESTWP_ENTRY ),
	function( $links ) {
		$settings_link = '<a href="' . esc_url( admin_url( 'admin.php?page=dbestwp-settings' ) ) . '">' . esc_html__( 'Settings', 'dbest-chatbot' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}
);

/**
 * Bootstrap the plugin
 */
add_action(
	'plugins_loaded',
	function() {
		if ( class_exists( 'DBestWP_Core' ) ) {
			$GLOBALS['dbestwp_core'] = DBestWP_Core::get_instance();
		}
	}
);
