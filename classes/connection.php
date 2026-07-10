<?php
/**
 * DBestChatBot SaaS connection — stores + validates the plugin's link to
 * dbestchatbot.com (api_key + workspace info), and handles the OAuth-style flow.
 *
 * All paid features check is_connected() before functioning. If the plugin isn't
 * connected, it shows the "Connect your DBestChatBot account" screen instead of
 * the normal settings UI.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DBestWP_Connection {

	/**
	 * Where the SaaS lives. Override with `define('DBESTWP_SAAS_URL', 'http://localhost:8000');`
	 * in wp-config.php for local dev against a Laravel `php artisan serve`.
	 */
	public static function saas_url(): string {
		if ( defined( 'DBESTWP_SAAS_URL' ) && DBESTWP_SAAS_URL ) {
			return rtrim( DBESTWP_SAAS_URL, '/' );
		}
		return 'https://dbestchatbot.com';
	}

	public static function is_connected(): bool {
		return ! empty( get_option( 'dbestwp_api_key' ) )
			&& ! empty( get_option( 'dbestwp_workspace_id' ) );
	}

	public static function get_api_key(): ?string {
		$k = get_option( 'dbestwp_api_key' );
		return $k ?: null;
	}

	public static function get_workspace(): array {
		$id   = (int) get_option( 'dbestwp_workspace_id', 0 );
		$name = (string) get_option( 'dbestwp_workspace_name', '' );
		$plan = (string) get_option( 'dbestwp_workspace_plan', 'free' );
		return compact( 'id', 'name', 'plan' );
	}

	public static function get_chatbot(): array {
		$id   = (int) get_option( 'dbestwp_chatbot_id', 0 );
		$slug = (string) get_option( 'dbestwp_chatbot_slug', '' );
		$name = (string) get_option( 'dbestwp_chatbot_name', '' );
		return compact( 'id', 'slug', 'name' );
	}

	/**
	 * Cached snapshot of /api/v1/wp/account — refreshed every 6 hours (or on demand).
	 * Returns the full server response so callers can read plan / credits / features.
	 *
	 * Side effect: every successful fetch syncs the stored workspace options
	 * (plan + name) so the badge in get_workspace() stays accurate after a
	 * user upgrades / downgrades on the SaaS side. Without this sync, the
	 * stored plan stays frozen at whatever it was on the day they connected.
	 */
	public static function get_account( bool $force_refresh = false ): array {
		$cache_key = 'dbestwp_account_snapshot';
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$key = self::get_api_key();
		if ( ! $key ) return array();

		$resp = wp_remote_get( self::saas_url() . '/api/v1/wp/account?api_key=' . urlencode( $key ), array(
			'timeout' => 12,
			'headers' => array( 'Accept' => 'application/json' ),
		) );

		if ( is_wp_error( $resp ) || wp_remote_retrieve_response_code( $resp ) !== 200 ) {
			return array(); // Don't kill the page if SaaS is down — return empty, plugin falls back to safe defaults
		}

		$body = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $body ) ) return array();

		// Self-heal the stored workspace options from the freshly-fetched data.
		// This is the only way the local plan badge updates when an admin
		// upgrades / downgrades the user on the SaaS side — we never get a
		// push notification, so on every read we treat the server as truth.
		if ( ! empty( $body['workspace']['plan'] ) ) {
			update_option( 'dbestwp_workspace_plan', (string) $body['workspace']['plan'] );
		}
		if ( ! empty( $body['workspace']['name'] ) ) {
			update_option( 'dbestwp_workspace_name', (string) $body['workspace']['name'] );
		}

		set_transient( $cache_key, $body, 6 * HOUR_IN_SECONDS );
		return $body;
	}

	/**
	 * Generate a fresh link_token and build the URL to redirect the user to on the
	 * SaaS for consent. Token is stored in a 5-min transient so we can verify the
	 * callback when they come back.
	 */
	public static function build_connect_url(): string {
		$token = wp_generate_password( 56, false, false );
		set_transient( 'dbestwp_pending_link_token', $token, 5 * MINUTE_IN_SECONDS );

		$return_url = admin_url( 'admin.php?page=dbestwp-settings' );

		$params = array(
			'link_token' => $token,
			'site'       => site_url(),
			'site_name'  => get_bloginfo( 'name' ),
			'return'     => $return_url,
		);

		return self::saas_url() . '/wp-connect?' . http_build_query( $params );
	}

	/**
	 * Called when the SaaS redirects back with ?wp_token=...
	 * Validates against our stored transient + exchanges via /api/v1/wp/claim.
	 * Returns true on success, false on failure (and sets an admin notice).
	 */
	public static function handle_callback( string $wp_token ): bool {
		$expected = get_transient( 'dbestwp_pending_link_token' );
		if ( ! $expected || ! hash_equals( $expected, $wp_token ) ) {
			set_transient( 'dbestwp_connect_error', 'Invalid or expired connection token. Try connecting again.', 60 );
			return false;
		}

		// One-time use — kill the transient before the HTTP call so a replay can't happen
		delete_transient( 'dbestwp_pending_link_token' );

		$resp = wp_remote_post( self::saas_url() . '/api/v1/wp/claim', array(
			'timeout' => 12,
			'headers' => array( 'Accept' => 'application/json' ),
			'body'    => array( 'link_token' => $wp_token ),
		) );

		if ( is_wp_error( $resp ) ) {
			set_transient( 'dbestwp_connect_error', 'Could not reach DBestChatBot: ' . $resp->get_error_message(), 60 );
			return false;
		}

		$status = wp_remote_retrieve_response_code( $resp );
		$body   = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( $status !== 200 || empty( $body['api_key'] ) ) {
			$msg = is_array( $body ) && ! empty( $body['message'] ) ? $body['message'] : "Claim failed with HTTP $status.";
			set_transient( 'dbestwp_connect_error', $msg, 60 );
			return false;
		}

		// Persist the credentials
		update_option( 'dbestwp_api_key',          $body['api_key'] );
		update_option( 'dbestwp_workspace_id',     (int) ( $body['workspace']['id']   ?? 0 ) );
		update_option( 'dbestwp_workspace_name',   (string) ( $body['workspace']['name'] ?? '' ) );
		update_option( 'dbestwp_workspace_plan',   (string) ( $body['workspace']['plan'] ?? 'free' ) );
		update_option( 'dbestwp_chatbot_id',       (int) ( $body['chatbot']['id']   ?? 0 ) );
		update_option( 'dbestwp_chatbot_slug',     (string) ( $body['chatbot']['slug'] ?? '' ) );
		update_option( 'dbestwp_chatbot_name',     (string) ( $body['chatbot']['name'] ?? '' ) );
		update_option( 'dbestwp_connected_at',     time() );

		// Prime the account cache so the plan badge renders immediately on the next page load
		delete_transient( 'dbestwp_account_snapshot' );

		set_transient( 'dbestwp_connect_success', "Connected to DBestChatBot as " . ( $body['workspace']['name'] ?? 'workspace' ), 60 );
		return true;
	}

	/** Wipe local credentials. Does NOT revoke on the SaaS side (user does that via dashboard). */
	public static function disconnect(): void {
		delete_option( 'dbestwp_api_key' );
		delete_option( 'dbestwp_workspace_id' );
		delete_option( 'dbestwp_workspace_name' );
		delete_option( 'dbestwp_workspace_plan' );
		delete_option( 'dbestwp_chatbot_id' );
		delete_option( 'dbestwp_chatbot_slug' );
		delete_option( 'dbestwp_chatbot_name' );
		delete_option( 'dbestwp_connected_at' );
		delete_transient( 'dbestwp_account_snapshot' );
	}
}
