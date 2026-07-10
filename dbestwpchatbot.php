<?php
/**
 * Plugin Name:       DBest ChatBot
 * Plugin URI:        https://dbestchatbot.com/wordpress
 * Description:       Connect your WordPress site to a DBestChatBot workspace and embed a fully-configured AI chatbot in one click. All chatbot settings (AI model, persona, lead capture, integrations) are managed on dbestchatbot.com.
 * Version:           3.2.0
 * Requires at least: 5.7
 * Requires PHP:      7.4
 * Author:            DBestChatBot
 * Author URI:        https://dbestchatbot.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dbest-chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DBESTWP_VERSION', '3.2.0' );
define( 'DBESTWP_PREFIX', 'dbestwp' );
define( 'DBESTWP_DOMAIN', 'dbest-chatbot' );
define( 'DBESTWP_ENTRY', __FILE__ );
define( 'DBESTWP_PATH', dirname( __FILE__ ) );
define( 'DBESTWP_URL', plugin_dir_url( __FILE__ ) );

require_once DBESTWP_PATH . '/classes/init.php';

// Clean up the daily health cron when the plugin is deactivated so we
// don't leave a dangling event in wp-cron after the customer uninstalls.
register_deactivation_hook( __FILE__, function () {
	if ( class_exists( 'DBestWP_Cron' ) ) {
		DBestWP_Cron::unschedule();
	}
} );
