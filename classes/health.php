<?php
/**
 * DBest ChatBot — Plugin Health Check
 *
 * Runs five diagnostics that catch the most common reasons a chatbot
 * installation looks "broken" to the customer:
 *
 *   1. Connection      — API key + workspace stored, SaaS /api/v1/wp/account 200
 *   2. Chatbot paired  — default chatbot slug resolvable on SaaS side
 *   3. Frontend visible — fetch home URL anonymously, confirm our <script>
 *                        tag is in the response AND its `data-no-optimize`
 *                        attribute survived (so we know no JS bundler
 *                        rewrote it)
 *   4. Cache plugins   — detect SG Optimizer, WP Rocket, LiteSpeed, W3TC,
 *                        WP Super Cache, Hummingbird, Cloudflare — surface
 *                        which ones are active so the admin knows what to
 *                        purge
 *   5. Cookie consent  — detect Cookie Notice / Iubenda / Cookiebot /
 *                        Complianz / OneTrust — warn that script-blocking
 *                        modes can hide our widget for anonymous visitors
 *
 * Every check returns a normalized array { id, label, status, message, fix_url? }
 * Status is one of: 'pass' | 'warn' | 'fail' | 'skip'
 *
 * The overall status is the worst single-check status (fail > warn > pass).
 *
 * Designed to be safe to call from any context (admin page render, AJAX
 * handler, cron event) — never throws, never echoes, never modifies state.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DBestWP_Health {

	/** Status precedence: fail > warn > pass > skip */
	private const STATUS_RANK = array(
		'fail' => 3,
		'warn' => 2,
		'pass' => 1,
		'skip' => 0,
	);

	/**
	 * Run every check and return a structured report.
	 *
	 * @return array{checks:array<int,array>,overall:string,reported_at:string,domain:string,plugin_version:string,wp_version:string}
	 */
	public static function run(): array {
		$checks = array(
			self::check_connection(),
			self::check_chatbot_paired(),
			self::check_frontend_visible(),
			self::check_cache_plugins(),
			self::check_cookie_consent(),
		);

		$overall = 'pass';
		foreach ( $checks as $c ) {
			if ( ( self::STATUS_RANK[ $c['status'] ] ?? 0 ) > ( self::STATUS_RANK[ $overall ] ?? 0 ) ) {
				$overall = $c['status'];
			}
		}

		return array(
			'checks'         => $checks,
			'overall'        => $overall,
			'reported_at'    => gmdate( 'c' ),
			'domain'         => home_url( '/' ),
			'plugin_version' => defined( 'DBESTWP_VERSION' ) ? DBESTWP_VERSION : 'unknown',
			'wp_version'     => get_bloginfo( 'version' ),
		);
	}

	/* ============================================================================
	   Individual checks
	   ============================================================================*/

	private static function check_connection(): array {
		$id    = 'connection';
		$label = 'Connection to DBestChatBot';

		$api_key      = DBestWP_Connection::get_api_key();
		$workspace_id = (int) get_option( 'dbestwp_workspace_id', 0 );

		if ( ! $api_key || ! $workspace_id ) {
			return self::result( $id, $label, 'fail',
				'Plugin is not connected to DBestChatBot. Click "Connect" on the settings page above.'
			);
		}

		// Server-side ping — verifies the stored API key actually works.
		$resp = wp_remote_get(
			DBestWP_Connection::saas_url() . '/api/v1/wp/account?api_key=' . rawurlencode( $api_key ),
			array( 'timeout' => 8, 'headers' => array( 'Accept' => 'application/json' ) )
		);

		if ( is_wp_error( $resp ) ) {
			return self::result( $id, $label, 'warn',
				'Stored connection looks fine, but we couldn\'t reach dbestchatbot.com from this server: '
				. $resp->get_error_message()
				. '. Could be a firewall or temporary outage — try again in a minute.'
			);
		}

		$code = wp_remote_retrieve_response_code( $resp );
		if ( $code === 401 || $code === 403 ) {
			return self::result( $id, $label, 'fail',
				'Stored API key is no longer valid (SaaS returned ' . $code . '). '
				. 'Disconnect and reconnect to refresh the credentials.'
			);
		}
		if ( $code !== 200 ) {
			return self::result( $id, $label, 'warn',
				'SaaS account endpoint returned HTTP ' . $code . '. '
				. 'Functionality may be limited until this clears.'
			);
		}

		$body = json_decode( wp_remote_retrieve_body( $resp ), true );
		$ws_name = is_array( $body ) ? ( $body['workspace']['name'] ?? '' ) : '';
		$plan    = is_array( $body ) ? ( $body['workspace']['plan'] ?? '' ) : '';
		$details = trim( $ws_name . ( $plan ? ' (' . strtoupper( $plan ) . ')' : '' ) );

		return self::result( $id, $label, 'pass',
			'Connected' . ( $details ? ' to ' . $details : '' ) . '.'
		);
	}

	private static function check_chatbot_paired(): array {
		$id    = 'chatbot_paired';
		$label = 'Default chatbot selected';

		$rules   = DBestWP_Admin::get_rules();
		$default = $rules['default'] ?? '';

		if ( ! $default || $default === '__hidden__' || $default === '__default__' ) {
			return self::result( $id, $label, 'fail',
				'No default chatbot is selected — your visitors won\'t see anything. '
				. 'Pick one in "Display Rules → Default chatbot" below.'
			);
		}

		// Verify the selected slug is still valid + active on the SaaS side
		$api_key = DBestWP_Connection::get_api_key();
		if ( ! $api_key ) {
			return self::result( $id, $label, 'skip',
				'Can\'t verify chatbot on SaaS until connection is fixed.'
			);
		}

		$url = DBestWP_Connection::saas_url() . '/api/v1/chatbots/'
			. rawurlencode( $default ) . '/public-config?key=' . rawurlencode( $api_key );
		$resp = wp_remote_get( $url, array( 'timeout' => 8 ) );

		if ( is_wp_error( $resp ) ) {
			return self::result( $id, $label, 'warn',
				'Couldn\'t verify chatbot on SaaS — network error: ' . $resp->get_error_message()
			);
		}
		$code = wp_remote_retrieve_response_code( $resp );
		if ( $code === 404 ) {
			return self::result( $id, $label, 'fail',
				'The selected chatbot (' . esc_html( $default ) . ') no longer exists on the SaaS. '
				. 'Pick a different chatbot in "Display Rules → Default chatbot" or recreate it on dbestchatbot.com.'
			);
		}
		if ( $code !== 200 ) {
			return self::result( $id, $label, 'warn',
				'SaaS returned HTTP ' . $code . ' verifying the chatbot. May be a temporary outage.'
			);
		}

		$body = json_decode( wp_remote_retrieve_body( $resp ), true );
		$bot_name = is_array( $body ) ? ( $body['name'] ?? $default ) : $default;

		return self::result( $id, $label, 'pass',
			'Default chatbot: ' . esc_html( $bot_name )
		);
	}

	/**
	 * THE big check. Fetches the home URL anonymously (no admin cookies) and
	 * confirms our <script> tag is in the response — which is what an actual
	 * visitor would receive. Catches:
	 *   - HTML caches serving stale pre-connection markup
	 *   - JS bundlers (SG, Autoptimize, Cloudflare RL) stripping our script
	 *   - Cookie-consent plugins stripping third-party scripts
	 *   - Themes missing wp_footer()
	 *   - CSP headers blocking dbestchatbot.com
	 */
	private static function check_frontend_visible(): array {
		$id    = 'frontend_visible';
		$label = 'Widget reaches anonymous visitors';

		$home = home_url( '/' );

		// Cache-buster query so caching layers can't serve a 5-day-old response
		$url  = add_query_arg( '_dbestwp_health', wp_generate_password( 12, false ), $home );

		$resp = wp_remote_get( $url, array(
			'timeout'     => 12,
			'redirection' => 3,
			'sslverify'   => true,
			// User-Agent intentionally generic — we want the SAME response a
			// real visitor would get, not WordPress's HTTP API default UA
			// (which some optimizers/security plugins treat differently).
			'user-agent'  => 'Mozilla/5.0 (DBestChatBot Health Check)',
			// Empty cookie jar — never carry the admin's auth cookie or any
			// "logged_in" cookie that would trick SG / WP Rocket into
			// bypassing optimization.
			'cookies'     => array(),
		) );

		if ( is_wp_error( $resp ) ) {
			return self::result( $id, $label, 'warn',
				'Couldn\'t fetch your home page from this server to check: ' . $resp->get_error_message()
				. '. The visibility check is inconclusive but the rest of the diagnostics still ran.'
			);
		}
		$code = wp_remote_retrieve_response_code( $resp );
		if ( $code !== 200 ) {
			return self::result( $id, $label, 'warn',
				'Home page returned HTTP ' . $code . ' when fetched anonymously. '
				. 'Could be maintenance mode or a redirect; visibility check inconclusive.'
			);
		}

		$body = wp_remote_retrieve_body( $resp );

		// We support TWO embed architectures and the check accepts either:
		//
		//   v3.0.16+ "inline loader" (preferred):
		//     <script id="dbestwp-config" type="application/json">{...}</script>
		//     <script id="dbestwp-loader">...IIFE that injects widget.js...</script>
		//     widget.js is then loaded at runtime via document.createElement('script'),
		//     so the URL is NOT in static HTML — invisible to JS optimizers,
		//     which is the whole point.
		//
		//   ≤v3.0.15 "direct enqueue" (legacy, still supported on hand-rolled
		//   embeds on non-WordPress sites):
		//     <script src="https://dbestchatbot.com/widget.js" data-key=...>
		$has_inline_loader  = stripos( $body, 'dbestwp-loader' ) !== false
		                   || stripos( $body, 'DBESTCHATBOT_CONFIG' ) !== false;
		$has_legacy_script  = stripos( $body, 'dbestchatbot.com/widget.js' ) !== false;
		$has_widget         = $has_inline_loader || $has_legacy_script;

		if ( ! $has_widget ) {
			return self::result( $id, $label, 'fail',
				'Our embed code was NOT found in the home page HTML served to anonymous visitors. '
				. 'Most likely causes (in order): (1) a caching plugin is serving stale HTML — click '
				. '"Purge all caches" above; (2) Cookie Notice / Iubenda / Cookiebot is blocking '
				. 'third-party scripts until consent — exempt our script in your cookie plugin; '
				. '(3) the theme is missing wp_footer() — talk to your theme author.'
			);
		}

		// For the legacy direct-enqueue path, verify the data-no-optimize
		// attribute survived (its absence means a JS optimizer touched the
		// tag — likely to break the widget). The inline-loader path doesn't
		// need this check because the widget.js URL is created at runtime,
		// well after optimizers have finished their static-HTML scan.
		if ( $has_legacy_script && ! $has_inline_loader ) {
			$has_no_optimize = stripos( $body, 'data-no-optimize' ) !== false;
			if ( ! $has_no_optimize ) {
				return self::result( $id, $label, 'warn',
					'Our embed tag is present, but the data-no-optimize attribute was stripped. '
					. 'A JS optimizer is rewriting our tag — upgrade the plugin to v3.0.16+ '
					. 'to switch to the inline-loader architecture (immune to this class of issue).'
				);
			}
		}

		// For the inline-loader path, do a deeper sanity check: parse the
		// config blob to make sure it carries the right keys. If the JSON
		// is malformed (e.g. a security plugin escaped its quotes) the
		// loader can't read it and the widget never initializes.
		if ( $has_inline_loader ) {
			if ( preg_match( '#<script[^>]*id=["\']dbestwp-config["\'][^>]*>(.+?)</script>#is', $body, $m ) ) {
				$cfg = json_decode( trim( $m[1] ), true );
				if ( ! is_array( $cfg ) || empty( $cfg['key'] ) || empty( $cfg['chatbot'] ) || empty( $cfg['saasUrl'] ) ) {
					return self::result( $id, $label, 'warn',
						'Inline config block is present but malformed (key/chatbot/saasUrl missing or unparseable). '
						. 'A security plugin or character-encoding filter may be escaping the JSON. '
						. 'Try disabling Wordfence "Quotes filter" or similar, then re-run.'
					);
				}
			}
		}

		return self::result( $id, $label, 'pass',
			$has_inline_loader
				? 'Embed code (inline-loader architecture) is present in anonymous HTML. Visitors will see the chatbot.'
				: 'Embed code is present in anonymous HTML. Visitors will see the chatbot.'
		);
	}

	private static function check_cache_plugins(): array {
		$id    = 'cache_plugins';
		$label = 'Cache plugins detected';

		$detected = array();

		// Detect via class/function/constant existence — cheaper than reading
		// the active-plugins option, and works even when a plugin is loaded
		// outside the standard plugins folder (must-use, etc).
		$signatures = array(
			'SiteGround Optimizer' => 'siteground-optimizer\\loader',
			'WP Rocket'            => 'WP_Rocket\\Engine\\Container',
			'LiteSpeed Cache'      => 'LiteSpeed\\Core',
			'W3 Total Cache'       => 'w3tc_flush_all',
			'WP Super Cache'       => 'wp_cache_clear_cache',
			'Hummingbird'          => 'Hummingbird\\WP_Hummingbird',
			'Autoptimize'          => 'autoptimizeMain',
			'Cloudflare'           => 'CF\\WordPress\\Hooks',
			'NitroPack'            => 'NitroPack\\Integration\\WordPress',
			'FlyingPress'          => 'FlyingPress\\Init',
			'Swift Performance'    => 'Swift_Performance',
			'WP Optimize'          => 'WP_Optimize',
		);

		foreach ( $signatures as $name => $sig ) {
			if ( class_exists( $sig ) || function_exists( $sig ) ) {
				$detected[] = $name;
			}
		}

		if ( empty( $detected ) ) {
			return self::result( $id, $label, 'pass',
				'No common cache plugins detected. If you have one not on our list, just purge it manually after saving changes.'
			);
		}

		return self::result( $id, $label, 'pass',
			'Detected: ' . implode( ', ', $detected )
			. '. After saving plugin changes, click "Purge all caches" so the new HTML reaches your visitors.'
		);
	}

	private static function check_cookie_consent(): array {
		$id    = 'cookie_consent';
		$label = 'Cookie consent plugins';

		$detected = array();
		$signatures = array(
			'Cookie Notice' => 'Cookie_Notice',
			'Cookiebot'     => 'cybot_cookiebot_load',
			'Iubenda'       => 'iubendaCookieClass',
			'Complianz'     => 'COMPLIANZ',
			'CookieYes'     => 'CookieYes\\Lite\\Plugin',
			'GDPR Cookie Compliance' => 'Moove_GDPR_Controller',
			'OneTrust'      => 'OneTrust',
			'Termly'        => 'Termly\\Container',
			'Real Cookie Banner' => 'DevOwl\\RealCookieBanner\\Core',
		);

		foreach ( $signatures as $name => $sig ) {
			if ( class_exists( $sig ) || function_exists( $sig ) || defined( $sig ) ) {
				$detected[] = $name;
			}
		}

		if ( empty( $detected ) ) {
			return self::result( $id, $label, 'pass',
				'No cookie consent plugins detected.'
			);
		}

		return self::result( $id, $label, 'warn',
			'Detected: ' . implode( ', ', $detected )
			. '. Some consent plugins block third-party scripts until visitors click "Accept." '
			. 'If your widget only appears AFTER accepting cookies, add `dbestchatbot.com/widget.js` '
			. 'to the consent plugin\'s "essential scripts" / "always-allow" list.'
		);
	}

	/* ============================================================================
	   Unified cache purge
	   ============================================================================*/

	/**
	 * Call every detected cache plugin's "purge all" API in sequence. Each
	 * call is wrapped in a try/catch — one failed purger never blocks the
	 * others. Returns an array of attempted purges with success/failure per.
	 */
	public static function purge_all_caches(): array {
		$results = array();

		$purgers = array(
			'SiteGround Optimizer' => function () {
				if ( class_exists( 'SiteGround_Optimizer\\Supercacher\\Supercacher' ) ) {
					\SiteGround_Optimizer\Supercacher\Supercacher::purge_cache();
					return true;
				}
				// Hook owned by SG Optimizer, not us — we're TRIGGERING
				// their published hook to integrate with their plugin.
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				do_action( 'siteground_optimizer_flush_cache' );
				return null; // unknown — fired the hook, can't confirm
			},
			'WP Rocket' => function () {
				if ( function_exists( 'rocket_clean_domain' ) ) {
					rocket_clean_domain();
					return true;
				}
				return null;
			},
			'LiteSpeed Cache' => function () {
				if ( defined( 'LSCWP_V' ) || class_exists( 'LiteSpeed\\Purge' ) ) {
					// LiteSpeed's own published hook for "purge all" — not ours.
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					do_action( 'litespeed_purge_all' );
					return true;
				}
				return null;
			},
			'W3 Total Cache' => function () {
				if ( function_exists( 'w3tc_flush_all' ) ) {
					w3tc_flush_all();
					return true;
				}
				return null;
			},
			'WP Super Cache' => function () {
				if ( function_exists( 'wp_cache_clear_cache' ) ) {
					wp_cache_clear_cache();
					return true;
				}
				return null;
			},
			'Hummingbird' => function () {
				if ( class_exists( 'Hummingbird\\Core\\Modules\\Page_Cache' ) ) {
					// Hummingbird's published "clear page cache" hook — not ours.
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					do_action( 'wphb_clear_page_cache' );
					return true;
				}
				return null;
			},
			'Autoptimize' => function () {
				if ( class_exists( 'autoptimizeCache' ) ) {
					\autoptimizeCache::clearall();
					return true;
				}
				return null;
			},
			'Cloudflare' => function () {
				// CF WordPress plugin
				if ( class_exists( 'CF\\WordPress\\Hooks' ) ) {
					// Cloudflare WP plugin's own "purge everything" hook — not ours.
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					do_action( 'cloudflare_purge_everything' );
					return true;
				}
				return null;
			},
			'WP Object Cache' => function () {
				wp_cache_flush();
				return true;
			},
		);

		foreach ( $purgers as $name => $fn ) {
			try {
				$r = $fn();
				if ( $r === true ) {
					$results[] = array( 'name' => $name, 'status' => 'purged' );
				} elseif ( $r === null ) {
					$results[] = array( 'name' => $name, 'status' => 'skipped' );
				}
			} catch ( \Throwable $e ) {
				$results[] = array(
					'name'   => $name,
					'status' => 'error',
					'error'  => $e->getMessage(),
				);
			}
		}

		return $results;
	}

	/* ============================================================================
	   Internal
	   ============================================================================*/

	private static function result( string $id, string $label, string $status, string $message ): array {
		return array(
			'id'      => $id,
			'label'   => $label,
			'status'  => $status,
			'message' => $message,
		);
	}
}
