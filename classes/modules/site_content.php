<?php
/**
 * Plugin-direct site-content endpoint.
 *
 * Purpose: when a merchant uses the "Generate" feature in the SaaS chatbot
 * editor (which scrapes the site to write an AI system prompt), the
 * external scraper often gets blocked by Cloudflare/Akamai/etc. — even
 * on sites where we ALREADY have an installed plugin with full access.
 *
 * This endpoint flips the script: the SaaS asks US (running INSIDE the
 * WP site, on the merchant's own server) to package up the same content
 * a scraper would extract. We're behind the firewall, we have native
 * access to wp_posts via WP_Query, no bot block applies.
 *
 * Returns the same shape the external WebsiteScraper produces:
 *   {
 *     "ok":    true,
 *     "pages": [
 *       {"url": "...", "title": "...", "text": "...", "word_count": N, "fetched_at": "ISO8601"},
 *       ...
 *     ]
 *   }
 *
 * Security: HMAC-SHA256 signature using the local api_key as secret.
 * Same protocol as the WC product webhook and WC order lookup endpoint.
 *
 * @package DBestWPChatBot
 * @since   3.1.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DBestWP_Modules_Site_Content {

	private static ?DBestWP_Modules_Site_Content $instance = null;
	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	public function register(): void {
		register_rest_route( 'dbestwp/v1', '/site-content', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'handle' ),
			'permission_callback' => '__return_true',  // auth done inside (HMAC over body)
		) );
	}

	public function handle( WP_REST_Request $request ) {
		// --- HMAC verify (same scheme as WC order lookup) ---
		$body      = $request->get_body();
		$site      = (string) $request->get_header( 'x_dbest_site' );
		$timestamp = (string) $request->get_header( 'x_dbest_timestamp' );
		$signature = (string) $request->get_header( 'x_dbest_signature' );

		$api_key = DBestWP_Connection::get_api_key();
		if ( empty( $api_key ) || $site !== $api_key ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'unauthorized' ), 401 );
		}
		if ( ! ctype_digit( $timestamp ) || abs( time() - (int) $timestamp ) > 300 ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'timestamp' ), 401 );
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $body, $api_key );
		if ( ! hash_equals( $expected, strtolower( $signature ) ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'signature' ), 401 );
		}

		// --- Collect content ---
		// 1. Homepage (front page setting → page id, OR the site root URL)
		// 2. About / Contact / Services pages by best-effort slug match
		// 3. Up to 8 most-recent published pages (rounds out the catalog)
		// 4. Site identity: name, tagline, admin email (for context)
		$pages = array();

		// Site identity as a synthetic "homepage" page. WordPress front-
		// page resolution: if "static front page" is set, use that post;
		// otherwise the site root URL renders the latest-posts loop.
		$home_url   = home_url( '/' );
		$front_id   = (int) get_option( 'page_on_front', 0 );
		$front_post = $front_id ? get_post( $front_id ) : null;
		$pages[]    = $this->build_page_payload(
			$home_url,
			$this->compose_home_text(),
			get_bloginfo( 'name' )
		);
		if ( $front_post && $front_post->post_status === 'publish' ) {
			$pages[] = $this->page_to_payload( $front_post );
		}

		// Best-effort "About / Contact / Services / FAQ" lookup by slug.
		// Most WP sites use these standard slugs; we try common variants.
		$key_slugs = array(
			'about', 'about-us', 'our-story',
			'contact', 'contact-us',
			'services', 'what-we-do',
			'faq', 'faqs', 'help',
			'shop', 'products', 'store',
		);
		$seen = array_flip( array_filter( array_column( $pages, 'url' ) ) );
		foreach ( $key_slugs as $slug ) {
			$p = get_page_by_path( $slug );
			if ( ! $p || $p->post_status !== 'publish' ) continue;
			$url = get_permalink( $p );
			if ( isset( $seen[ $url ] ) ) continue;
			$pages[] = $this->page_to_payload( $p );
			$seen[ $url ] = true;
		}

		// Top up with most-recent published pages until we hit a soft cap.
		// Many sites' "About" lives at a non-standard slug — pulling the
		// recent set catches those by chance.
		if ( count( $pages ) < 6 ) {
			$recent = get_posts( array(
				'post_type'      => 'page',
				'posts_per_page' => 10,
				'post_status'    => 'publish',
				'orderby'        => 'modified',
				'order'          => 'DESC',
			) );
			foreach ( $recent as $p ) {
				if ( count( $pages ) >= 8 ) break;
				$url = get_permalink( $p );
				if ( isset( $seen[ $url ] ) ) continue;
				$pages[] = $this->page_to_payload( $p );
				$seen[ $url ] = true;
			}
		}

		return new WP_REST_Response( array(
			'ok'    => true,
			'pages' => array_values( array_filter( $pages ) ),
			'site'  => array(
				'name'        => (string) get_bloginfo( 'name' ),
				'description' => (string) get_bloginfo( 'description' ),
				'admin_email' => (string) get_bloginfo( 'admin_email' ),
				'url'         => $home_url,
			),
		), 200 );
	}

	/**
	 * Compose a synthetic homepage payload from site settings + nav menu
	 * labels. Used when there's no static front page (most blog-style
	 * setups). Gives the AI at minimum a site name + tagline.
	 */
	private function compose_home_text(): string {
		$parts = array();
		$parts[] = 'Summary: ' . get_bloginfo( 'description' );

		// Primary nav labels — best signal for "what does this business do"
		// when the homepage is a generic post loop. Try common menu locations.
		$nav_items = array();
		foreach ( array( 'primary', 'main', 'top', 'header' ) as $loc ) {
			$menu = wp_get_nav_menu_items( get_nav_menu_locations()[ $loc ] ?? 0 );
			if ( ! empty( $menu ) ) {
				foreach ( $menu as $item ) $nav_items[] = $item->title;
				break;
			}
		}
		if ( ! empty( $nav_items ) ) {
			$parts[] = 'Navigation: ' . implode( ' | ', array_slice( array_unique( $nav_items ), 0, 12 ) );
		}

		return implode( "\n\n", $parts );
	}

	/**
	 * WP_Post → scraper-shaped payload. Strips HTML, normalizes
	 * whitespace, caps at 8KB (same as the external scraper) so a
	 * 50KB page-builder layout doesn't explode the AI's prompt budget.
	 */
	private function page_to_payload( $post ): array {
		$content = (string) $post->post_content;
		$content = preg_replace( '/<style\b[^>]*>(.*?)<\/style>/is', ' ', $content );
		$content = preg_replace( '/<script\b[^>]*>(.*?)<\/script>/is', ' ', $content );
		// Strip shortcodes — most page builders (Elementor, Divi, Beaver)
		// hide their real content inside [shortcode] markup that's just
		// noise without the renderer.
		$content = strip_shortcodes( $content );
		$content = wp_strip_all_tags( $content );
		$content = preg_replace( '/\s+/', ' ', $content );

		return $this->build_page_payload( get_permalink( $post ), $content, $post->post_title );
	}

	private function build_page_payload( string $url, string $text, string $title ): array {
		$text = mb_substr( trim( (string) $text ), 0, 8000 );
		return array(
			'url'        => $url,
			'title'      => mb_substr( $title, 0, 200 ),
			'text'       => $text,
			'word_count' => str_word_count( $text ),
			'fetched_at' => gmdate( 'c' ),
		);
	}
}
