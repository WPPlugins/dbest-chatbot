<?php
/**
 * Chatbot module — auto-injects the SaaS widget on each page following the
 * Display Rules configured in WP-Admin → DBest ChatBot.
 *
 * v3.0 (2026-05-20): rule-based per-page chatbot selection. v2.x always
 * showed the "connected chatbot" everywhere. Now admins can:
 *   - Pick a default chatbot
 *   - Override per content type (Pages, Posts, Products, custom types)
 *   - Override per URL pattern (e.g. /checkout-wildcard, contains /contact, etc.)
 *   - Hide the chatbot entirely on specific pages
 *
 * The actual widget code is still served from dbestchatbot.com/widget.js —
 * this module just decides WHICH chatbot's slug to pass in the script tag.
 *
 * Shortcode is kept as a backward-compat path but admins should prefer the
 * Display Rules UI.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DBestWP_Modules_Chatbot {
	private $core = null;

	/** Tracks chatbot slugs we've already emitted a tag for on this page (dedup). */
	private static $rendered = array();

	public function __construct( $core ) {
		$this->core = $core;
		add_shortcode( 'dbestwp_chatbot',  array( $this, 'render_shortcode' ) );
		add_shortcode( 'dbestwpchatbot',   array( $this, 'render_shortcode' ) ); // legacy alias

		// Print the inline loader on wp_footer. The loader is a small
		// inline <script> — no external src — that bootstraps the real
		// widget.js dynamically at runtime. Reasons we moved away from
		// wp_enqueue_script for the widget:
		//
		// 1. JS optimizers (WP Rocket "Delay JavaScript Execution",
		//    SG Optimizer "Combine JS", Autoptimize, Cloudflare Rocket
		//    Loader) target STATIC <script src=> tags in the HTML.
		//    They scan the HTML output, find external scripts, and
		//    defer / combine / lazy-load them. The widget breaks when
		//    its initialization gets postponed past first paint.
		// 2. A <script> element created at runtime via
		//    document.createElement('script') is NOT in the static
		//    HTML — by the time JS runs, the optimizer has already
		//    finished its scan. Battle-tested pattern (Intercom, Drift,
		//    Crisp, HubSpot all do this).
		// 3. The inline loader carries data-no-optimize / data-cfasync
		//    attributes so the few optimizers that DO touch inline
		//    scripts also leave us alone.
		add_action( 'wp_footer', array( $this, 'auto_inject' ), 100 );
	}

	/**
	 * Footer hook — resolve the right chatbot for the current page via the
	 * Display Rules, then emit its widget <script>. Skipped on admin + login
	 * pages (no point showing a sales chatbot to logged-in admins editing
	 * pages).
	 */
	public function auto_inject() {
		if ( is_admin() ) return;
		if ( ! DBestWP_Connection::is_connected() ) return;
		if ( ! empty( self::$rendered ) ) return;     // shortcode already rendered one

		$slug = $this->resolve_chatbot_for_current_request();
		if ( ! $slug ) return;                         // explicitly hidden or no default

		$this->print_loader( $slug );
		self::$rendered[ $slug ] = true;
	}

	/**
	 * Print the inline config + inline loader pair that bootstraps the
	 * SaaS widget.js dynamically.
	 *
	 * The pattern (same as Intercom / Drift / Crisp / HubSpot):
	 *
	 *   1. A <script type="application/json"> block carrying the config
	 *      the loader needs (api key, chatbot slug, SaaS base URL).
	 *      Using type="application/json" parks the payload outside JS
	 *      optimization scope — most optimizers ignore non-JS script
	 *      tags entirely.
	 *
	 *   2. A tiny inline <script> that reads the JSON, sets the global
	 *      window.DBESTCHATBOT_CONFIG, then creates a NEW <script>
	 *      element at runtime pointing at /widget.js. The dynamically
	 *      created script tag is invisible to static HTML scanners
	 *      (WP Rocket / SG Optimizer / Autoptimize / Cloudflare RL all
	 *      analyze the static HTML output — by the time JS runs, their
	 *      scan is done).
	 *
	 * Both inline blocks carry data-no-optimize / data-noptimize /
	 * data-cfasync attrs so the rare optimizer that DOES touch inline
	 * scripts (some WP Rocket configs) leaves us alone.
	 *
	 * wp_print_inline_script_tag is the WP API-blessed way to emit
	 * inline <script> tags — Plugin Check accepts this where it would
	 * flag a raw `echo "<script>"`.
	 */
	private function print_loader( string $slug ): void {
		$api_key = DBestWP_Admin::get_api_key();
		if ( ! $api_key ) return;

		$saas_url = DBestWP_Connection::saas_url();
		$version  = defined( 'DBESTWP_VERSION' ) ? DBESTWP_VERSION : '0';

		$config_json = wp_json_encode( array(
			'key'      => $api_key,
			'chatbot'  => $slug,
			'saasUrl'  => $saas_url,
			'v'        => $version,
		) );

		$opt_out_attrs = array(
			'data-no-optimize' => '1',
			'data-noptimize'   => '1',
			'data-cfasync'     => 'false',
		);

		// 1) Config blob — JSON, not JS, so most optimizers leave it alone.
		// wp_print_inline_script_tag is unconditionally available because
		// the plugin's "Requires at least" is now 5.7+, where the function
		// shipped. (Previously the function_exists() guard wrapped a
		// hand-rolled <script> echo fallback; Plugin Check correctly
		// flagged that fallback for unescaped output + the function-vs-
		// requires-wp mismatch. Lifting the floor to 5.7 deletes the
		// dead code path entirely.)
		wp_print_inline_script_tag(
			$config_json,
			array_merge( $opt_out_attrs, array(
				'id'   => 'dbestwp-config',
				'type' => 'application/json',
			) )
		);

		// 2) Loader — runtime-injects the real <script src=widget.js> tag.
		//    Designed to be small + boring so minifiers can't break it.
		//    Carries the opt-out attributes onto the dynamically-created
		//    script element too (in case WP Rocket "Delay JS" walks the
		//    DOM looking for new scripts to defer).
		//
		// Built via string concatenation rather than heredoc — Plugin
		// Check's PluginCheck.CodeAnalysis.Heredoc.NotAllowed flagged
		// heredoc syntax as a hard error during automated upload scan,
		// so we use single-quoted concatenated strings here. No PHP
		// interpolation happens in this block anyway (all PHP-supplied
		// values come from the $config_json JSON above, read at
		// runtime by document.getElementById('dbestwp-config')).
		$loader_js = '(function(){'
			. 'if (window.__dbestwp_loaded) return;'
			. 'window.__dbestwp_loaded = true;'
			. 'try {'
			. '  var el = document.getElementById(\'dbestwp-config\');'
			. '  if (!el) return;'
			. '  var cfg = JSON.parse(el.textContent || \'{}\');'
			. '  if (!cfg.saasUrl || !cfg.key || !cfg.chatbot) return;'
			. '  window.DBESTCHATBOT_CONFIG = cfg;'
			. '  var s = document.createElement(\'script\');'
			. '  s.async = true;'
			. '  s.setAttribute(\'data-no-optimize\', \'1\');'
			. '  s.setAttribute(\'data-noptimize\', \'1\');'
			. '  s.setAttribute(\'data-cfasync\', \'false\');'
			. '  s.setAttribute(\'data-key\', cfg.key);'
			. '  s.setAttribute(\'data-chatbot\', cfg.chatbot);'
			. '  s.src = cfg.saasUrl + \'/widget.js?v=\' + encodeURIComponent(cfg.v || \'\');'
			. '  (document.head || document.body || document.documentElement).appendChild(s);'
			. '} catch (e) { /* never break the page */ }'
			. '})();';

		// Same WP 5.7+ guarantee as above — fallback echo branch was
		// removed (it triggered EscapeOutput.OutputNotEscaped on
		// $loader_js + wp_function_not_compatible_with_requires_wp).
		wp_print_inline_script_tag(
			$loader_js,
			array_merge( $opt_out_attrs, array(
				'id' => 'dbestwp-loader',
			) )
		);
	}

	/**
	 * [dbestwp_chatbot] shortcode — overrides the auto-resolution. If a shortcode
	 * runs, the footer auto_inject() skips. Lets admins pin a specific chatbot
	 * inline in page content via Gutenberg.
	 */
	public function render_shortcode( $atts ) {
		if ( ! DBestWP_Connection::is_connected() ) {
			return '<!-- DBestChatBot: plugin not connected -->';
		}

		$atts = shortcode_atts( array(
			'chatbot' => '',   // optional override slug
		), $atts, 'dbestwp_chatbot' );

		$slug = $atts['chatbot'] ?: $this->resolve_chatbot_for_current_request();
		if ( ! $slug ) {
			return '<!-- DBestChatBot: chatbot hidden by Display Rules for this URL -->';
		}
		if ( isset( self::$rendered[ $slug ] ) ) {
			return '';   // already on this page
		}
		self::$rendered[ $slug ] = true;

		// Same loader path as auto_inject() — but for shortcodes we need
		// to RETURN the HTML, not echo it, so the_content() can place it
		// at the shortcode's position in the post. Buffer the loader
		// print and return the captured HTML.
		ob_start();
		$this->print_loader( $slug );
		return (string) ob_get_clean();
	}

	/* ============================================================================
	   Rule resolution
	   ============================================================================*/

	/**
	 * Resolve which chatbot to display for the current request, given the
	 * configured Display Rules. Returns the chatbot slug, or null when the
	 * chatbot should be hidden (explicit '__hidden__' rule, or no default set).
	 *
	 * Order of precedence (highest wins):
	 *   1. URL-pattern rules (top-down, first match wins)
	 *   2. Post-type rules
	 *   3. Default chatbot
	 */
	private function resolve_chatbot_for_current_request(): ?string {
		$rules = DBestWP_Admin::get_rules();

		// 1. URL-pattern rules first — most specific
		$request_uri = isset( $_SERVER['REQUEST_URI'] )
			? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '/';
		$url_path = wp_parse_url( $request_uri, PHP_URL_PATH ) ?: '/';
		foreach ( $rules['urls'] ?? array() as $rule ) {
			$pattern = $rule['pattern'] ?? '';
			if ( $pattern === '' ) continue;
			if ( self::url_matches( $url_path, $pattern ) ) {
				$choice = $rule['chatbot'] ?? '';
				return $choice === '__hidden__' ? null : $choice;
			}
		}

		// 2. Post-type rules.
		// '__default__' or empty means "fall through to the default chatbot" — it's
		// the UI's "— Use default —" option. We MUST NOT return that literal value
		// as if it were a slug. Earlier versions of the resolver did, with the
		// effect that customers who left the override dropdowns at their initial
		// state saw NO chatbot on their site, even when a default was set — a
		// silent breakage. Treat '__default__'/'' the same as "no rule exists".
		if ( ! empty( $rules['post_types'] ) ) {
			$current_pt = self::detect_current_post_type();
			if ( $current_pt && isset( $rules['post_types'][ $current_pt ] ) ) {
				$choice = $rules['post_types'][ $current_pt ];
				if ( $choice === '__hidden__' ) return null;
				if ( $choice !== '' && $choice !== '__default__' ) {
					return $choice;
				}
				// else: fall through to the default
			}
		}

		// 3. Default chatbot (or null if hidden by default)
		$default = $rules['default'] ?? '';
		return $default === '' ? null : $default;
	}

	/**
	 * Detect the post type of the page being viewed.
	 *   - is_singular() — pages, posts, products, custom types → use get_post_type()
	 *   - is_post_type_archive() — archive listing for a post type
	 *   - is_home() / is_front_page() — treat as 'page' (for default rule scope)
	 *   - WooCommerce shop / cart / checkout → 'product' post type contextually
	 */
	private static function detect_current_post_type(): ?string {
		if ( is_singular() ) {
			$pt = get_post_type();
			return $pt ? $pt : null;
		}
		if ( is_post_type_archive() ) {
			global $wp_query;
			$qv = $wp_query->get( 'post_type' );
			if ( is_array( $qv ) ) return $qv[0] ?? null;
			return is_string( $qv ) && $qv !== '' ? $qv : null;
		}
		if ( is_home() || is_front_page() ) {
			return 'page';   // Treat home as a page so the page rule applies
		}
		if ( function_exists( 'is_woocommerce' ) && is_woocommerce() ) {
			return 'product';
		}
		return null;
	}

	/**
	 * Wildcard match: '*' matches any sequence of chars (greedy). Patterns
	 * starting with '/' are anchored to the path start; otherwise they can
	 * match anywhere in the path.
	 *
	 * Examples:
	 *   '/checkout*'    matches '/checkout', '/checkout/cart', '/checkout?ref=x' (we feed path only)
	 *   '/pricing'      matches '/pricing' exactly (and '/pricing/' via trailing-slash normalize)
	 *   '*\/contact*'   matches anything containing '/contact'
	 *   'foo'           matches anywhere
	 */
	private static function url_matches( string $path, string $pattern ): bool {
		// Normalize trailing slash
		$path    = '/' . ltrim( rtrim( $path, '/' ), '/' );
		$pattern = trim( $pattern );

		// Escape regex special chars, then convert wildcard '*' to '.*'
		$regex = preg_quote( $pattern, '/' );
		$regex = str_replace( '\*', '.*', $regex );

		// Anchor if pattern starts with '/'
		// (strpos === 0 instead of str_starts_with() so we work on PHP 7.4 hosts)
		if ( strpos( $pattern, '/' ) === 0 ) {
			$regex = '^' . $regex;
		}
		// Always allow trailing match (no $) so '/pricing' matches '/pricing/' too

		return (bool) preg_match( '/' . $regex . '/i', $path );
	}

	/*
	 * Note on script delivery (current as of v3.0.16): both the auto-
	 * footer path (auto_inject) and the shortcode path call
	 * print_loader() above, which emits a small inline config blob +
	 * inline loader script. The loader creates the real widget.js
	 * <script> element at runtime via document.createElement('script'),
	 * which makes the external resource invisible to static-HTML JS
	 * optimizers (WP Rocket Delay JS, SG Optimizer Combine JS,
	 * Cloudflare Rocket Loader, Autoptimize). Pattern shipped by
	 * Intercom, Drift, Crisp, HubSpot for the same reason.
	 */
}
