<?php
/**
 * DBestWPChatBot — admin UI.
 *
 * v3.0 (2026-05-20): radically simplified. The plugin no longer has UI for
 * theme/color/AI engine/prechat/email/Telegram — those are all configured
 * on the SaaS dashboard at dbestchatbot.com. The plugin's only jobs are:
 *
 *   1. Connect the WP site to a DBestChatBot workspace (OAuth-style flow)
 *   2. Let the admin choose WHICH chatbot to display on WHICH pages
 *
 * Everything else is the same widget script served from dbestchatbot.com.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DBestWP_Admin {

	const OPTION_RULES         = 'dbestwp_display_rules';
	const OPTION_CHATBOTS_CACHE = 'dbestwp_chatbots_cache';

	public static function init() {
		add_action( 'admin_menu',  array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init',  array( __CLASS__, 'handle_actions' ) );
		add_action( 'admin_init',  array( __CLASS__, 'maybe_handle_oauth_callback' ) );

		// Admin JS assets — registered + enqueued on our settings page
		// only so we don't slow down every wp-admin pageload with files
		// that belong to one screen. See enqueue_admin_assets().
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );

		// AJAX endpoints for the Health Check panel — admin-only.
		add_action( 'wp_ajax_dbestwp_run_health',    array( __CLASS__, 'ajax_run_health' ) );
		add_action( 'wp_ajax_dbestwp_purge_caches',  array( __CLASS__, 'ajax_purge_caches' ) );
		add_action( 'wp_ajax_dbestwp_toggle_phone_home', array( __CLASS__, 'ajax_toggle_phone_home' ) );
	}

	/**
	 * Register + enqueue admin JS on the plugin's settings page only.
	 *
	 * Two scripts:
	 *   - admin-rules.js     drives the "Add URL rule" button
	 *   - admin-health.js    powers the Health Check panel (re-run,
	 *                        purge caches, phone-home toggle)
	 *
	 * Dynamic values (chatbot dropdown HTML, AJAX nonce, AJAX URL) are
	 * passed via wp_add_inline_script — required for WP.org plugin
	 * guidelines which disallow inline <script> blocks in PHP-rendered
	 * markup. The inline_script call is a one-line bootstrap that
	 * assigns to a window.* namespace; the actual logic lives in the
	 * static .js files.
	 *
	 * @param string $hook_suffix WordPress's admin page hook (e.g.
	 *                            "toplevel_page_dbestwp-settings").
	 */
	public static function enqueue_admin_assets( $hook_suffix ) {
		// Bail unless we're on our settings screen. add_menu_page() with
		// slug "dbestwp-settings" produces "toplevel_page_dbestwp-settings".
		if ( 'toplevel_page_dbestwp-settings' !== $hook_suffix ) {
			return;
		}

		$base_url = DBESTWP_URL . 'assets/js/';

		// admin-rules.js — depends on the connected screen having rendered
		// the URL-rules table. The chatbot dropdown options must come from
		// PHP at request time (they're per-workspace), so we pre-render the
		// HTML server-side and hand it over via window.DBESTWP_RULES.
		wp_register_script(
			'dbestwp-admin-rules',
			$base_url . 'admin-rules.js',
			array(),
			DBESTWP_VERSION,
			true
		);
		$chatbots = self::get_chatbots_cache();
		$options_html = '<option value="__hidden__">🚫 Hide chatbot</option>';
		if ( is_array( $chatbots ) ) {
			foreach ( $chatbots as $bot ) {
				$options_html .= '<option value="' . esc_attr( $bot['slug'] ) . '">' . esc_html( $bot['name'] ) . '</option>';
			}
		}
		wp_add_inline_script(
			'dbestwp-admin-rules',
			'window.DBESTWP_RULES = ' . wp_json_encode( array( 'optionsHtml' => $options_html ) ) . ';',
			'before'
		);
		wp_enqueue_script( 'dbestwp-admin-rules' );

		// admin-health.js — needs the AJAX nonce + admin-ajax URL. Both
		// are per-request values, so they come via wp_add_inline_script.
		wp_register_script(
			'dbestwp-admin-health',
			$base_url . 'admin-health.js',
			array(),
			DBESTWP_VERSION,
			true
		);
		// Nonce action matches what ajax_run_health / ajax_purge_caches /
		// ajax_toggle_phone_home verify via check_ajax_referer( 'dbestwp_health' ).
		wp_add_inline_script(
			'dbestwp-admin-health',
			'window.DBESTWP_HEALTH = ' . wp_json_encode( array(
				'nonce'   => wp_create_nonce( 'dbestwp_health' ),
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			) ) . ';',
			'before'
		);
		wp_enqueue_script( 'dbestwp-admin-health' );
	}

	/**
	 * AJAX: toggle the dbestwp_phone_home_enabled option (opt-IN). Disclosed
	 * in readme.txt's "External services" section; surfaced as an unchecked-
	 * by-default checkbox at the bottom of the Health Check panel so admins
	 * can opt in without leaving the page.
	 */
	public static function ajax_toggle_phone_home() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		check_ajax_referer( 'dbestwp_health' );
		$enabled = isset( $_POST['enabled'] ) && (string) $_POST['enabled'] === '1';
		update_option( 'dbestwp_phone_home_enabled', $enabled );
		wp_send_json_success( array( 'enabled' => $enabled ) );
	}

	/**
	 * AJAX: run the diagnostic on demand and return JSON.
	 * Wrapped in admin permission + nonce so only logged-in admins can poke it.
	 */
	public static function ajax_run_health() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		check_ajax_referer( 'dbestwp_health' );
		wp_send_json_success( DBestWP_Health::run() );
	}

	/**
	 * AJAX: fire every detected cache plugin's "purge all" API in sequence,
	 * report what got purged. After this, the admin doesn't need to remember
	 * which of their 8 caching layers serves the homepage.
	 */
	public static function ajax_purge_caches() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		check_ajax_referer( 'dbestwp_health' );
		$results = DBestWP_Health::purge_all_caches();
		// Re-run the visibility check after purging — most useful workflow is
		// "purge then verify."
		$health = DBestWP_Health::run();
		wp_send_json_success( array(
			'purged' => $results,
			'health' => $health,
		) );
	}

	public static function register_menu() {
		add_menu_page(
			'DBest ChatBot',
			'DBest ChatBot',
			'manage_options',
			'dbestwp-settings',
			array( __CLASS__, 'render_page' ),
			'dashicons-format-chat',
			80
		);
	}

	public static function handle_actions() {
		if ( ! current_user_can( 'manage_options' ) ) return;
		// $_GET['dbestwp_action'] is a router param that selects WHICH
		// subsequent handler runs. Each handler that actually mutates
		// state then verifies its own nonce via check_admin_referer
		// below. Reading the routing param itself doesn't need a nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_GET['dbestwp_action'] ) ? sanitize_key( wp_unslash( $_GET['dbestwp_action'] ) ) : null;

		if ( $action === 'connect' ) {
			// Add the SaaS host to wp_safe_redirect's allow-list so the
			// OAuth-style redirect to dbestchatbot.com goes through cleanly.
			// Without this allow-list, wp_safe_redirect would refuse the
			// cross-host URL and silently rewrite to /wp-admin/.
			add_filter( 'allowed_redirect_hosts', function ( $hosts ) {
				$saas_host = wp_parse_url( DBestWP_Connection::saas_url(), PHP_URL_HOST );
				if ( $saas_host ) {
					$hosts[] = $saas_host;
				}
				return $hosts;
			} );
			$url = DBestWP_Connection::build_connect_url();
			wp_safe_redirect( $url );
			exit;
		}

		if ( $action === 'disconnect' ) {
			check_admin_referer( 'dbestwp_disconnect' );
			DBestWP_Connection::disconnect();
			delete_option( self::OPTION_RULES );
			delete_option( self::OPTION_CHATBOTS_CACHE );
			wp_safe_redirect( admin_url( 'admin.php?page=dbestwp-settings&dbestwp_msg=disconnected' ) );
			exit;
		}

		if ( $action === 'refresh_chatbots' ) {
			check_admin_referer( 'dbestwp_refresh' );
			// Refresh BOTH the chatbot list AND the account snapshot (which
			// includes the plan badge). Without the second call, an admin
			// upgrade on the SaaS side wouldn't show up here for 6 hours.
			self::refresh_chatbots_cache( true );
			DBestWP_Connection::get_account( true );
			wp_safe_redirect( admin_url( 'admin.php?page=dbestwp-settings&dbestwp_msg=refreshed' ) );
			exit;
		}

		// Nonce is verified by check_admin_referer() on the very next
		// line, BEFORE any state is mutated. PCP can't see across that
		// function boundary, but the actual data flow is protected.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['dbestwp_save_rules'] ) ) {
			check_admin_referer( 'dbestwp_save_rules' );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above
			$rules = self::sanitize_rules( wp_unslash( $_POST ) );
			update_option( self::OPTION_RULES, $rules );
			wp_safe_redirect( admin_url( 'admin.php?page=dbestwp-settings&dbestwp_msg=saved' ) );
			exit;
		}
	}

	public static function maybe_handle_oauth_callback() {
		if ( ! current_user_can( 'manage_options' ) ) return;
		// The wp_token from the OAuth callback IS the auth — it's a
		// one-time signed token we issued. Validating it (in
		// DBestWP_Connection::handle_callback below) replaces the WP
		// nonce role for this specific flow.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['wp_token'] ) ) return;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || $_GET['page'] !== 'dbestwp-settings' ) return;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token IS the nonce
		$token = sanitize_text_field( wp_unslash( $_GET['wp_token'] ) );
		if ( DBestWP_Connection::handle_callback( $token ) ) {
			self::refresh_chatbots_cache( true );
			wp_safe_redirect( admin_url( 'admin.php?page=dbestwp-settings&dbestwp_msg=connected' ) );
		} else {
			wp_safe_redirect( admin_url( 'admin.php?page=dbestwp-settings&dbestwp_msg=connect_failed' ) );
		}
		exit;
	}

	/* ============================================================================
	   Render
	   ============================================================================*/

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'dbest-chatbot' ) );
		}

		// $_GET['dbestwp_msg'] is a read-only flash-message router populated
		// by our own redirect handlers (which DO verify nonces before
		// redirecting). It's used only to choose which notice to render —
		// no state is modified — so no nonce check is needed at this read.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg = isset( $_GET['dbestwp_msg'] ) ? sanitize_key( wp_unslash( $_GET['dbestwp_msg'] ) ) : null;

		echo '<div class="wrap" style="max-width:900px;">';
		echo '<h1 style="display:flex;align-items:center;gap:10px;">';
		echo '<span class="dashicons dashicons-format-chat" style="color:#7c3aed;"></span> DBest ChatBot';
		echo '</h1>';

		self::render_notice( $msg );

		if ( ! DBestWP_Connection::is_connected() ) {
			self::render_connect_screen();
		} else {
			self::render_connected_screen();
		}

		echo '</div>';
	}

	private static function render_notice( $msg ) {
		if ( ! $msg ) return;
		$map = array(
			'connected'      => array( 'success', 'Connected! Now pick which chatbot to display and where.' ),
			'disconnected'   => array( 'info',    'Disconnected from DBestChatBot.' ),
			'saved'          => array( 'success', 'Display rules saved.' ),
			'refreshed'      => array( 'success', 'Chatbot list refreshed from your workspace.' ),
			'connect_failed' => array( 'error',   'Connection failed. Please try again or contact support.' ),
		);
		if ( ! isset( $map[ $msg ] ) ) return;
		list( $kind, $text ) = $map[ $msg ];
		echo '<div class="notice notice-' . esc_attr( $kind ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	private static function render_connect_screen() {
		?>
		<div style="background:linear-gradient(135deg,#7c3aed,#06b6d4);padding:40px;border-radius:14px;color:white;margin-top:24px;text-align:center;">
			<h2 style="color:white;margin:0 0 12px 0;font-size:28px;">Connect this site to your DBestChatBot workspace</h2>
			<p style="opacity:.9;margin:0 0 24px 0;font-size:15px;">One click. We'll redirect you to dbestchatbot.com to approve, then bring you back here automatically.</p>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=dbestwp-settings&dbestwp_action=connect' ) ); ?>"
			   class="button button-hero" style="background:white;color:#7c3aed;font-weight:600;padding:12px 28px;border-radius:8px;">
				🚀 Connect to DBestChatBot
			</a>
		</div>
		<div style="background:#fafafa;padding:20px;border-radius:8px;margin-top:24px;border-left:4px solid #7c3aed;">
			<p style="margin:0;color:#444;"><strong>Don't have an account yet?</strong> <a href="https://dbestchatbot.com/register" target="_blank">Create a free account</a> — 30 seconds, no credit card required.</p>
		</div>
		<?php
	}

	private static function render_connected_screen() {
		$workspace = DBestWP_Connection::get_workspace();
		$account   = DBestWP_Connection::get_account();
		$chatbots  = self::get_chatbots_cache();
		$rules     = get_option( self::OPTION_RULES, self::default_rules() );

		$plan = $workspace['plan'] ?? 'free';
		$plan_colors = array( 'free' => '#9ca3af', 'pro' => '#7c3aed', 'agency' => '#06b6d4' );
		$badge_color = $plan_colors[ $plan ] ?? '#9ca3af';
		?>

		<div style="background:white;border:1px solid #e5e7eb;border-radius:10px;padding:16px 20px;margin-top:20px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
			<div>
				<strong style="font-size:15px;color:#111;">
					<span style="color:#10b981;">●</span>
					Connected to <?php echo esc_html( $workspace['name'] ); ?>
				</strong>
				<span style="display:inline-block;margin-left:10px;padding:2px 10px;border-radius:9999px;background:<?php echo esc_attr( $badge_color ); ?>;color:white;font-size:11px;text-transform:uppercase;font-weight:600;letter-spacing:.5px;">
					<?php echo esc_html( $plan ); ?> plan
				</span>
				<?php if ( ! empty( $account['credit_balance'] ) ) : ?>
					<span style="color:#666;margin-left:10px;font-size:13px;">
						⚡ <?php echo esc_html( number_format( (int) $account['credit_balance'] ) ); ?> credits
					</span>
				<?php endif; ?>
			</div>
			<div style="display:flex;gap:6px;align-items:center;">
				<a href="https://dbestchatbot.com/app" target="_blank" class="button">Open Dashboard ↗</a>
				<form method="get" style="display:inline;margin:0;">
					<input type="hidden" name="page" value="dbestwp-settings">
					<input type="hidden" name="dbestwp_action" value="refresh_chatbots">
					<?php wp_nonce_field( 'dbestwp_refresh' ); ?>
					<button type="submit" class="button">↻ Refresh</button>
				</form>
				<form method="get" style="display:inline;margin:0;">
					<input type="hidden" name="page" value="dbestwp-settings">
					<input type="hidden" name="dbestwp_action" value="disconnect">
					<?php wp_nonce_field( 'dbestwp_disconnect' ); ?>
					<button type="submit" class="button-link" style="color:#dc2626;">Disconnect</button>
				</form>
			</div>
		</div>

		<?php self::render_health_panel(); ?>

		<?php if ( empty( $chatbots ) ) : ?>
			<div style="background:#fef3c7;border-left:4px solid #f59e0b;padding:16px 20px;border-radius:6px;margin-top:20px;">
				<strong>No chatbots in your workspace yet.</strong> <a href="https://dbestchatbot.com/app/chatbots" target="_blank">Create one in the dashboard</a> first, then click ↻ Refresh above.
			</div>
		<?php else : ?>

			<form method="post" style="margin-top:20px;">
				<?php wp_nonce_field( 'dbestwp_save_rules' ); ?>

				<div style="background:white;border:1px solid #e5e7eb;border-radius:10px;padding:24px;">
					<h2 style="margin:0 0 6px 0;">Display Rules</h2>
					<p style="color:#666;margin:0 0 24px 0;">Choose which chatbot shows on which pages. Everything else (colors, AI model, welcome message, prechat form, etc.) is configured on your <a href="https://dbestchatbot.com/app/chatbots" target="_blank">DBestChatBot dashboard</a>.</p>

					<div style="margin-bottom:24px;">
						<label style="font-weight:600;display:block;margin-bottom:6px;">Default chatbot</label>
						<p style="color:#666;margin:0 0 8px 0;font-size:13px;">Shown on every page unless overridden by a rule below.</p>
						<select name="default_chatbot" style="min-width:300px;padding:8px;">
							<option value="">— Hide chatbot by default —</option>
							<?php foreach ( $chatbots as $bot ) : ?>
								<option value="<?php echo esc_attr( $bot['slug'] ); ?>" <?php selected( $rules['default'] ?? '', $bot['slug'] ); ?>>
									<?php echo esc_html( $bot['name'] ); ?>
									<?php if ( ! $bot['is_active'] ) echo ' (inactive)'; ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<hr style="border:none;border-top:1px solid #e5e7eb;margin:16px 0;">

					<h3 style="margin:16px 0 6px 0;">Override by content type</h3>
					<p style="color:#666;margin:0 0 12px 0;font-size:13px;">Use a different chatbot (or hide it) for specific WordPress content types.</p>

					<table class="widefat striped" style="border:1px solid #e5e7eb;">
						<thead>
							<tr>
								<th>Content type</th>
								<th>Chatbot to show</th>
							</tr>
						</thead>
						<tbody>
							<?php
							$post_types = self::get_relevant_post_types();
							foreach ( $post_types as $pt_slug => $pt_label ) :
								$current = $rules['post_types'][ $pt_slug ] ?? '__default__';
							?>
								<tr>
									<td><strong><?php echo esc_html( $pt_label ); ?></strong> <span style="color:#999;font-family:monospace;font-size:11px;">(<?php echo esc_html( $pt_slug ); ?>)</span></td>
									<td>
										<select name="post_type[<?php echo esc_attr( $pt_slug ); ?>]" style="min-width:280px;">
											<option value="__default__" <?php selected( $current, '__default__' ); ?>>— Use default —</option>
											<option value="__hidden__" <?php selected( $current, '__hidden__' ); ?>>🚫 Hide chatbot here</option>
											<?php foreach ( $chatbots as $bot ) : ?>
												<option value="<?php echo esc_attr( $bot['slug'] ); ?>" <?php selected( $current, $bot['slug'] ); ?>>
													<?php echo esc_html( $bot['name'] ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>

					<hr style="border:none;border-top:1px solid #e5e7eb;margin:24px 0;">

					<h3 style="margin:16px 0 6px 0;">Override by URL pattern</h3>
					<p style="color:#666;margin:0 0 12px 0;font-size:13px;">Wildcards: <code>*</code> matches any chars. First match wins. Examples: <code>/checkout*</code>, <code>/pricing</code>, <code>*/contact*</code></p>

					<table class="widefat striped" style="border:1px solid #e5e7eb;" id="dbestwp-url-rules">
						<thead>
							<tr>
								<th style="width:50%;">URL pattern</th>
								<th>Chatbot to show</th>
								<th style="width:60px;">Remove</th>
							</tr>
						</thead>
						<tbody>
							<?php
							$url_rules = $rules['urls'] ?? array();
							if ( empty( $url_rules ) ) $url_rules = array( array( 'pattern' => '', 'chatbot' => '__hidden__' ) );
							foreach ( $url_rules as $r ) :
							?>
								<tr>
									<td><input type="text" name="url_rule_pattern[]" value="<?php echo esc_attr( $r['pattern'] ?? '' ); ?>" placeholder="/checkout*" style="width:100%;"></td>
									<td>
										<select name="url_rule_chatbot[]" style="width:100%;">
											<option value="__hidden__" <?php selected( $r['chatbot'] ?? '', '__hidden__' ); ?>>🚫 Hide chatbot</option>
											<?php foreach ( $chatbots as $bot ) : ?>
												<option value="<?php echo esc_attr( $bot['slug'] ); ?>" <?php selected( $r['chatbot'] ?? '', $bot['slug'] ); ?>>
													<?php echo esc_html( $bot['name'] ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</td>
									<td><button type="button" class="button" onclick="this.closest('tr').remove();">×</button></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<p style="margin-top:8px;">
						<button type="button" class="button" id="dbestwp-add-rule-btn">+ Add URL rule</button>
					</p>

					<hr style="border:none;border-top:1px solid #e5e7eb;margin:24px 0;">

					<p style="text-align:right;">
						<button type="submit" name="dbestwp_save_rules" value="1" class="button button-primary button-hero">Save Display Rules</button>
					</p>
				</div>
			</form>

			<?php
				// Behavior for the "Add URL rule" button lives in
				// assets/js/admin-rules.js, enqueued via
				// enqueue_admin_assets(). Dynamic chatbot dropdown
				// HTML is passed in through window.DBESTWP_RULES.
			?>

		<?php endif; ?>

		<div style="background:#f3f4f6;border-radius:8px;padding:16px 20px;margin-top:24px;font-size:13px;color:#444;">
			<strong>Where do I customize colors, prechat fields, AI engine, Telegram notifications, etc.?</strong><br>
			<span style="color:#666;">All visual + AI + notification configuration lives in your <a href="https://dbestchatbot.com/app/chatbots" target="_blank">DBestChatBot dashboard</a>. Open a chatbot there to change its appearance, welcome message, prechat form, AI model, and more. Changes take effect instantly — no plugin update needed.</span>
		</div>
		<?php
	}

	/* ============================================================================
	   Helpers
	   ============================================================================*/

	public static function default_rules() {
		return array( 'default' => '', 'post_types' => array(), 'urls' => array() );
	}

	private static function get_relevant_post_types() {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		$out = array();
		if ( isset( $types['page'] ) ) $out['page']  = 'Pages';
		if ( isset( $types['post'] ) ) $out['post']  = 'Posts (Blog)';
		foreach ( $types as $slug => $obj ) {
			if ( in_array( $slug, array( 'page', 'post', 'attachment' ), true ) ) continue;
			$out[ $slug ] = $obj->labels->name ?? $slug;
		}
		if ( post_type_exists( 'product' ) && ! isset( $out['product'] ) ) {
			$out['product'] = 'WooCommerce Products';
		}
		return $out;
	}

	private static function sanitize_rules( array $raw ) {
		$out = self::default_rules();
		$out['default'] = isset( $raw['default_chatbot'] ) ? sanitize_text_field( wp_unslash( $raw['default_chatbot'] ) ) : '';
		if ( isset( $raw['post_type'] ) && is_array( $raw['post_type'] ) ) {
			foreach ( $raw['post_type'] as $pt_slug => $bot_slug ) {
				$pt_slug = sanitize_key( $pt_slug );
				$bot_slug = sanitize_text_field( wp_unslash( $bot_slug ) );
				if ( $bot_slug !== '__default__' ) {
					$out['post_types'][ $pt_slug ] = $bot_slug;
				}
			}
		}
		if ( isset( $raw['url_rule_pattern'], $raw['url_rule_chatbot'] )
			&& is_array( $raw['url_rule_pattern'] )
			&& is_array( $raw['url_rule_chatbot'] ) ) {
			$patterns = $raw['url_rule_pattern'];
			$bots     = $raw['url_rule_chatbot'];
			for ( $i = 0; $i < count( $patterns ); $i++ ) {
				$p = trim( sanitize_text_field( wp_unslash( $patterns[ $i ] ) ) );
				$b = trim( sanitize_text_field( wp_unslash( $bots[ $i ] ?? '' ) ) );
				if ( $p === '' ) continue;
				$out['urls'][] = array( 'pattern' => $p, 'chatbot' => $b );
			}
		}
		return $out;
	}

	private static function refresh_chatbots_cache( $force = false ) {
		if ( ! $force ) {
			$cached = get_option( self::OPTION_CHATBOTS_CACHE );
			if ( is_array( $cached ) && ! empty( $cached['fetched_at'] ) ) {
				if ( time() - (int) $cached['fetched_at'] < 6 * HOUR_IN_SECONDS ) {
					return $cached;
				}
			}
		}

		$key = DBestWP_Connection::get_api_key();
		if ( ! $key ) return null;

		$resp = wp_remote_get( DBestWP_Connection::saas_url() . '/api/v1/wp/chatbots?api_key=' . urlencode( $key ), array(
			'timeout' => 15,
			'headers' => array( 'Accept' => 'application/json' ),
		) );

		if ( is_wp_error( $resp ) || wp_remote_retrieve_response_code( $resp ) !== 200 ) {
			return get_option( self::OPTION_CHATBOTS_CACHE );
		}

		$body = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $body ) || ! isset( $body['chatbots'] ) ) {
			return get_option( self::OPTION_CHATBOTS_CACHE );
		}

		$cache = array(
			'fetched_at' => time(),
			'api_key'    => $body['api_key'] ?? $key,
			'chatbots'   => $body['chatbots'],
		);
		update_option( self::OPTION_CHATBOTS_CACHE, $cache );
		return $cache;
	}

	public static function get_chatbots_cache() {
		$cache = get_option( self::OPTION_CHATBOTS_CACHE );
		if ( ! is_array( $cache ) || empty( $cache['chatbots'] ) ) {
			$cache = self::refresh_chatbots_cache();
		}
		return is_array( $cache ) && ! empty( $cache['chatbots'] ) ? $cache['chatbots'] : array();
	}

	public static function get_api_key() {
		$cache = get_option( self::OPTION_CHATBOTS_CACHE );
		return is_array( $cache ) && ! empty( $cache['api_key'] ) ? $cache['api_key'] : DBestWP_Connection::get_api_key();
	}

	public static function get_rules() {
		$rules = get_option( self::OPTION_RULES );
		return is_array( $rules ) ? $rules : self::default_rules();
	}

	/* ============================================================================
	   Health Check panel
	   ============================================================================*/

	/**
	 * Renders the diagnostic panel between the connected-status bar and the
	 * Display Rules section. Runs all five checks on page load so the admin
	 * sees the current state without clicking anything, and provides a
	 * "Re-run" + "Purge all caches" button via AJAX so they can verify fixes
	 * without a full page reload.
	 */
	private static function render_health_panel() {
		$health = DBestWP_Health::run();
		// Nonce for AJAX actions now created + injected via
		// wp_add_inline_script in enqueue_admin_assets(). No local
		// nonce variable needed here anymore.

		// Top-level color/icon based on overall status
		$status_meta = array(
			'pass' => array( 'color' => '#10b981', 'icon' => '✓', 'label' => 'All checks passing' ),
			'warn' => array( 'color' => '#f59e0b', 'icon' => '⚠', 'label' => 'Some checks need attention' ),
			'fail' => array( 'color' => '#dc2626', 'icon' => '✕', 'label' => 'Critical issues detected' ),
			'skip' => array( 'color' => '#9ca3af', 'icon' => '–', 'label' => 'Checks skipped' ),
		);
		$overall = $status_meta[ $health['overall'] ] ?? $status_meta['skip'];
		?>
		<div id="dbestwp-health-panel" style="background:white;border:1px solid #e5e7eb;border-radius:10px;margin-top:20px;overflow:hidden;">
			<div style="padding:14px 20px;display:flex;align-items:center;justify-content:space-between;gap:12px;background:#fafafa;border-bottom:1px solid #e5e7eb;">
				<div style="display:flex;align-items:center;gap:10px;">
					<span style="color:<?php echo esc_attr( $overall['color'] ); ?>;font-size:18px;font-weight:600;line-height:1;">
						<?php echo esc_html( $overall['icon'] ); ?>
					</span>
					<strong style="color:#111;font-size:14px;">Health Check</strong>
					<span style="color:#666;font-size:13px;"><?php echo esc_html( $overall['label'] ); ?></span>
				</div>
				<div style="display:flex;gap:6px;">
					<button type="button" id="dbestwp-purge-btn" class="button"
					        title="Calls every detected cache plugin's purge API in sequence.">
						🧹 Purge all caches
					</button>
					<button type="button" id="dbestwp-recheck-btn" class="button button-primary">
						↻ Re-run checks
					</button>
				</div>
			</div>
			<div id="dbestwp-health-results" style="padding:6px 20px 14px;">
				<?php self::render_health_results( $health ); ?>
			</div>
			<div style="padding:10px 20px;background:#fafafa;border-top:1px solid #f3f4f6;font-size:12.5px;color:#666;">
				<label style="display:flex;align-items:flex-start;gap:8px;cursor:pointer;">
					<input type="checkbox"
					       id="dbestwp-phone-home-toggle"
					       <?php checked( get_option( 'dbestwp_phone_home_enabled', false ) ); ?>>
					<span>
						<strong>Send daily health reports to DBestChatBot support.</strong>
						When enabled, the plugin sends a once-a-day diagnostic report
						(plugin version, WP version, your site URL, results of the five
						checks above — no visitor data, no chat messages) to help our
						support team catch broken installs proactively. Off by default;
						tick to opt in.
						<a href="https://dbestchatbot.com/legal/privacy" target="_blank" rel="noopener noreferrer">Privacy policy</a>.
					</span>
				</label>
			</div>
		</div>

		<?php
		// Health-panel JS lives in assets/js/admin-health.js, enqueued
		// by enqueue_admin_assets(). Nonce + admin-ajax URL reach it
		// via the window.DBESTWP_HEALTH bootstrap object.
	}

	/**
	 * Server-side render of the results list — used on first page load
	 * before the JS has a chance to run. Identical visual structure to the
	 * JS-driven re-render in render_health_panel().
	 */
	private static function render_health_results( array $health ) {
		$borders = array( 'pass' => '#10b981', 'warn' => '#f59e0b', 'fail' => '#dc2626', 'skip' => '#9ca3af' );
		$icons   = array( 'pass' => '✓', 'warn' => '⚠', 'fail' => '✕', 'skip' => '–' );
		foreach ( $health['checks'] as $c ) {
			$color = $borders[ $c['status'] ] ?? '#9ca3af';
			$icon  = $icons[ $c['status'] ] ?? '–';
			?>
			<div style="display:flex;gap:10px;padding:10px 0;border-bottom:1px solid #f3f4f6;">
				<div style="flex:0 0 22px;color:<?php echo esc_attr( $color ); ?>;font-weight:700;font-size:16px;line-height:1.2;"><?php echo esc_html( $icon ); ?></div>
				<div style="flex:1;min-width:0;">
					<div style="font-weight:600;color:#111;font-size:13px;"><?php echo esc_html( $c['label'] ); ?></div>
					<div style="color:#555;font-size:12.5px;margin-top:2px;line-height:1.45;"><?php echo esc_html( $c['message'] ); ?></div>
				</div>
			</div>
			<?php
		}
	}
}

DBestWP_Admin::init();
