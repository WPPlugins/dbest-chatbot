<?php
/**
 * v3.0 — minimal core. The plugin's entire purpose is now:
 *   1. Connect this WP site to a DBestChatBot workspace (OAuth-style flow)
 *   2. Decide which chatbot to display on which page (Display Rules)
 *   3. Emit the SaaS widget <script> tag in the footer
 *
 * Everything else (AI completions, settings, theming, prechat forms,
 * notifications, lead capture, Telegram, etc.) is handled by the SaaS at
 * dbestchatbot.com. The plugin holds NO chat data, NO API keys for AI
 * providers, NO database tables — it's a thin shim.
 *
 * If you're upgrading from v2.x: there are no orphaned tables to clean up
 * — the v2.x tables (wp_dbestwp_*) are left on disk untouched. They're
 * harmless and let v2.x rollback work in case of emergency.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DBestWP_Core {
	private static $instance = null;
	private $chatbot_module  = null;

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Bootstrap. Catches every Throwable so a defect in this plugin can
	 * never take down the whole WordPress site — at worst we log + skip,
	 * never WSOD.
	 */
	private function __construct() {
		try {
			// Frontend widget injector — registers wp_footer hook on construct.
			require_once DBESTWP_PATH . '/classes/modules/chatbot.php';
			$this->chatbot_module = new DBestWP_Modules_Chatbot( $this );

			// Site-content endpoint — exposes a HMAC-signed REST route the
			// SaaS hits during the AI "Generate" flow to scrape THIS site
			// from the inside (bypassing Cloudflare/Akamai/etc. that
			// otherwise block our external scraper). Loaded for all
			// connected sites, not just WC ones — every WP install has
			// pages worth scraping.
			require_once DBESTWP_PATH . '/classes/modules/site_content.php';
			DBestWP_Modules_Site_Content::get_instance();

			// WooCommerce integration — loads ONLY if WooCommerce is active.
			// Without WC: zero hooks, zero queries, zero overhead beyond
			// this class_exists check. With WC: registers product save +
			// delete hooks that fire HMAC-signed payloads to the SaaS for
			// AI catalog / order lookup features. The premium gate lives
			// server-side (woocommerce_sites.premium_enabled) so the
			// plugin never needs to know about licensing.
			if ( class_exists( 'WooCommerce' ) ) {
				require_once DBESTWP_PATH . '/classes/modules/woocommerce.php';
				DBestWP_Modules_Woocommerce::get_instance();
			}

			// Daily phone-home cron — registers its own init + WP-Cron hook.
			// Loaded on every request (admin + frontend + WP-Cron context)
			// because the cron callback fires from wp-cron.php which runs
			// outside is_admin().
			require_once DBESTWP_PATH . '/classes/cron.php';

			// Updates flow through the WordPress.org directory (this plugin
			// is hosted at wordpress.org/plugins/dbest-chatbot). We do NOT
			// ship a self-hosted updater — Plugin Directory Guideline 8
			// forbids custom update routines for directory-hosted plugins.

			// Admin UI — only loaded inside wp-admin to keep frontend lean.
			if ( is_admin() ) {
				require_once DBESTWP_PATH . '/classes/admin.php';
				// admin.php auto-runs DBestWP_Admin::init() at the bottom of the file,
				// which registers admin_menu + admin_init hooks. No instantiation needed.

				// Health check class — used by admin panel + cron. Load on
				// admin context since the panel and AJAX endpoints live here.
				require_once DBESTWP_PATH . '/classes/health.php';

				require_once DBESTWP_PATH . '/classes/admin_leads.php';
				new DBestWP_Admin_Leads();
			}

			// Also load health.php in WP-Cron context so the cron callback
			// can call DBestWP_Health::run() without depending on admin load.
			if ( wp_doing_cron() && ! class_exists( 'DBestWP_Health' ) ) {
				require_once DBESTWP_PATH . '/classes/health.php';
			}
		} catch ( \Throwable $e ) {
			// Last-resort safety net. Without this, any fatal in a loaded
			// module turns into a WSOD on the customer's site. Only log
			// when WP_DEBUG_LOG is on so we don't litter production
			// error logs the site owner didn't opt into.
			if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'DBestChatBot bootstrap failed: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() );
			}
		}
	}

	public function get_chatbot_module() {
		return $this->chatbot_module;
	}
}
