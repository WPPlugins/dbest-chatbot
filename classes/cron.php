<?php
/**
 * Daily phone-home cron.
 *
 * Once a day, runs DBestWP_Health::run() and POSTs the report to
 * dbestchatbot.com/api/v1/wp/health-report. This lets super-admins on the
 * SaaS side see broken installs BEFORE the customer notices and complains.
 *
 * We schedule the event on the first admin request after the plugin loads
 * (rather than on activation alone) so existing installs of older plugin
 * versions pick up the cron without needing a re-activation. The event is
 * a no-op when the plugin isn't connected — nothing to report.
 *
 * Phone home is BEST-EFFORT. Network failures are logged but never block
 * any other plugin functionality.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DBestWP_Cron {

	const HOOK_DAILY = 'dbestwp_daily_health';

	public static function init() {
		// Schedule the event if it isn't already.
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
		// Actually run when WP-Cron fires it.
		add_action( self::HOOK_DAILY, array( __CLASS__, 'run_phone_home' ) );
		// Clean up on plugin deactivation — handled in dbestwpchatbot.php
		// register_deactivation_hook for full lifecycle, but we expose a
		// static method here for that to call.
	}

	public static function maybe_schedule() {
		if ( ! wp_next_scheduled( self::HOOK_DAILY ) ) {
			// Slight random offset (0-3600s) so we don't pound the SaaS at
			// 00:00:00 UTC when every plugin everywhere fires at once.
			$offset = wp_rand( 0, 3600 );
			wp_schedule_event( time() + $offset, 'daily', self::HOOK_DAILY );
		}
	}

	public static function unschedule() {
		$ts = wp_next_scheduled( self::HOOK_DAILY );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::HOOK_DAILY );
		}
	}

	/**
	 * The actual cron handler. Builds the report and POSTs it. Never throws.
	 */
	public static function run_phone_home() {
		// No point reporting if we're not even connected — nothing meaningful
		// for the SaaS side to associate the report with.
		if ( ! DBestWP_Connection::is_connected() ) {
			return;
		}

		// Opt-IN only. WordPress.org guidelines 7 & 9 require explicit prior
		// consent before any data leaves the site — no opt-out-by-default.
		// The option defaults to FALSE (reports do NOT send); the user must
		// tick the checkbox on the Health Check panel to enable it. Disclosed
		// in readme.txt "External services".
		if ( ! get_option( 'dbestwp_phone_home_enabled', false ) ) {
			return;
		}

		$api_key = DBestWP_Connection::get_api_key();
		if ( ! $api_key ) return;

		$report = DBestWP_Health::run();

		// Phone home is fire-and-forget — we don't want a slow SaaS response
		// to keep wp-cron.php hanging. 10s budget is generous; 99% of
		// reports POST in under 1s.
		$resp = wp_remote_post(
			DBestWP_Connection::saas_url() . '/api/v1/wp/health-report',
			array(
				'timeout' => 10,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => wp_json_encode( array(
					'api_key' => $api_key,
					'report'  => $report,
				) ),
				// Block redirects — if the SaaS endpoint is wrong, fail loud
				// in the local log rather than chasing whatever redirect
				// nginx is serving.
				'redirection' => 0,
			)
		);

		if ( is_wp_error( $resp ) ) {
			self::debug_log( 'phone-home failed: ' . $resp->get_error_message() );
			return;
		}

		$code = wp_remote_retrieve_response_code( $resp );
		if ( $code >= 400 ) {
			self::debug_log( 'phone-home got HTTP ' . $code . ': '
				. wp_remote_retrieve_body( $resp ) );
		}
	}

	/**
	 * Guarded debug logger — only writes when WP_DEBUG_LOG is enabled, so
	 * we don't dump diagnostic breadcrumbs into a production PHP error log
	 * the site owner didn't ask for. The WP-recommended pattern for
	 * developer-only logging.
	 */
	private static function debug_log( string $msg ): void {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[DBestChatBot] ' . $msg );
		}
	}
}

DBestWP_Cron::init();
