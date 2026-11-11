<?php
/**
 * Leads admin page — mirrors the SaaS dashboard's /app/leads table inside the
 * WP admin. Calls /api/v1/wp/leads on dbestchatbot.com via the connected
 * publishable key. Includes a "Download CSV" button that proxies the SaaS
 * CSV export.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DBestWP_Admin_Leads {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_submenu' ), 20 );
		add_action( 'admin_init', array( $this, 'maybe_proxy_csv' ) );
	}

	/**
	 * Register the Leads submenu under the main DBest ChatBot top-level menu.
	 * (Top-level menu is registered in DBestWP_Admin::register_menu()).
	 */
	public function register_submenu() {
		if ( ! DBestWP_Connection::is_connected() ) {
			return; // No point showing Leads if not connected
		}

		add_submenu_page(
			'dbestwp-settings',                     // parent slug (the top-level page)
			'Leads — DBestChatBot',
			'Leads',
			'manage_options',
			'dbestwp-leads',
			array( $this, 'render_page' )
		);
	}

	/**
	 * If the user clicked "Download CSV", proxy the request to the SaaS endpoint
	 * and stream the CSV back to the browser. Runs on admin_init BEFORE any
	 * output, so we can set headers cleanly.
	 */
	public function maybe_proxy_csv() {
		if ( ! current_user_can( 'manage_options' ) ) return;
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		if ( $page !== 'dbestwp-leads' ) return;
		if ( empty( $_GET['download_csv'] ) ) return;

		check_admin_referer( 'dbestwp_leads_csv' );

		$key = DBestWP_Connection::get_api_key();
		if ( ! $key ) {
			wp_die( 'Not connected to DBestChatBot.' );
		}

		$url = DBestWP_Connection::saas_url() . '/api/v1/wp/leads?format=csv&api_key=' . urlencode( $key );
		if ( $bot = $this->displayed_chatbot_slug() ) {
			$url .= '&chatbot=' . urlencode( $bot );
		}

		$resp = wp_remote_get( $url, array( 'timeout' => 60 ) );
		if ( is_wp_error( $resp ) ) {
			wp_die( esc_html( 'CSV export failed: ' . $resp->get_error_message() ) );
		}
		$body = wp_remote_retrieve_body( $resp );

		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="leads-' . gmdate( 'Y-m-d' ) . '.csv"' );
		// $body is raw CSV bytes from our authenticated SaaS endpoint.
		// Escaping with esc_html/esc_attr would mangle the CSV (encoding
		// commas, quotes, newlines). The content is trusted (our own SaaS,
		// authenticated via api_key) and goes straight to the browser as a
		// download attachment, not rendered as HTML. PCP can't model this.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $body;
		exit;
	}

	public function render_page() {
		$leads = $this->fetch_leads();
		$csv_url = wp_nonce_url(
			admin_url( 'admin.php?page=dbestwp-leads&download_csv=1' ),
			'dbestwp_leads_csv'
		);
		?>
		<div class="wrap dbestwp-leads">
			<div style="display: flex; justify-content: space-between; align-items: center; margin: 16px 0;">
				<h1 style="margin: 0;">Leads</h1>
				<a href="<?php echo esc_url( $csv_url ); ?>" class="button button-primary">
					⬇ Download CSV
				</a>
			</div>

			<p style="color: #6b7280; font-size: 13px;">
				Visitors who shared contact info via your chatbot — the conversation, pre-chat forms or WhatsApp.
				Data lives on your DBestChatBot account at <a href="<?php echo esc_url( DBestWP_Connection::saas_url() . '/app/leads' ); ?>" target="_blank" rel="noopener">dbestchatbot.com/app/leads ↗</a>.
			</p>

			<?php if ( empty( $leads ) ) : ?>
				<div class="dbestwp-card" style="text-align: center; padding: 40px 20px;">
					<p style="font-size: 16px; color: #6b7280; margin: 0;">No leads captured yet.</p>
					<p style="font-size: 13px; color: #9ca3af; margin-top: 8px;">
						Enable the pre-chat form on a chatbot to start capturing names and emails.
					</p>
				</div>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th>When</th>
							<th>Name</th>
							<th>Email</th>
							<th>Phone</th>
							<th>Source</th>
							<th>Messages</th>
							<th></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $leads as $lead ) : ?>
							<tr>
								<td><?php echo esc_html( $this->format_captured_at( $lead['captured_at'] ?? '' ) ); ?></td>
								<td><strong><?php echo esc_html( $lead['name'] ?: '—' ); ?></strong></td>
								<td>
									<?php if ( ! empty( $lead['email'] ) ) : ?>
										<a href="mailto:<?php echo esc_attr( $lead['email'] ); ?>"><?php echo esc_html( $lead['email'] ); ?></a>
									<?php else : ?>
										<span style="color: #9ca3af;">—</span>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( ! empty( $lead['phone'] ) ) : ?>
										<a href="tel:<?php echo esc_attr( $lead['phone'] ); ?>"><?php echo esc_html( $lead['phone'] ); ?></a>
									<?php else : ?>
										<span style="color: #9ca3af;">—</span>
									<?php endif; ?>
								</td>
								<td style="max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
									<a href="<?php echo esc_url( $lead['source_url'] ?: '#' ); ?>" target="_blank" rel="noopener" style="font-size: 12px;">
										<?php echo esc_html( $this->short_url( $lead['source_url'] ?? '' ) ); ?>
									</a>
								</td>
								<td><?php echo (int) ( $lead['message_count'] ?? 0 ); ?></td>
								<td>
									<a href="<?php echo esc_url( $lead['transcript_url'] ?? '#' ); ?>" target="_blank" rel="noopener" class="button button-small">View chat ↗</a>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<p style="font-size: 12px; color: #6b7280; margin-top: 16px;">
					<?php printf(
						/* translators: %d lead count */
						esc_html__( 'Showing %d most recent leads. For the full list with filters, search, and per-lead history, open the dashboard.', 'dbest-chatbot' ),
						count( $leads )
					); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The chatbot this site actually displays, taken from the Display Rules
	 * default. Passed to the SaaS so the Leads tab shows THIS site's leads
	 * even when the api_key was historically bound to a different chatbot.
	 * Returns '' when no usable default is set (SaaS falls back to the
	 * key's bound chatbot).
	 */
	private function displayed_chatbot_slug(): string {
		if ( ! class_exists( 'DBestWP_Admin' ) ) return '';
		$rules   = DBestWP_Admin::get_rules();
		$default = isset( $rules['default'] ) ? (string) $rules['default'] : '';
		// '__hidden__' / '__default__' / '' are sentinels, not real slugs.
		if ( $default === '' || strpos( $default, '__' ) === 0 ) return '';
		return $default;
	}

	/** Fetch the leads from the SaaS, JSON format. Returns array of lead arrays. */
	private function fetch_leads(): array {
		$key = DBestWP_Connection::get_api_key();
		if ( ! $key ) return array();

		$url = DBestWP_Connection::saas_url() . '/api/v1/wp/leads?api_key=' . urlencode( $key ) . '&per_page=100';
		if ( $bot = $this->displayed_chatbot_slug() ) {
			$url .= '&chatbot=' . urlencode( $bot );
		}

		$resp = wp_remote_get(
			$url,
			array( 'timeout' => 15, 'headers' => array( 'Accept' => 'application/json' ) ),
		);
		if ( is_wp_error( $resp ) || wp_remote_retrieve_response_code( $resp ) !== 200 ) {
			return array();
		}

		$body = json_decode( wp_remote_retrieve_body( $resp ), true );
		return is_array( $body ) && isset( $body['leads'] ) ? $body['leads'] : array();
	}

	private function format_captured_at( string $iso ): string {
		if ( ! $iso ) return '—';
		$ts = strtotime( $iso );
		if ( ! $ts ) return $iso;
		// Use the site's timezone
		return wp_date( get_option( 'date_format' ) . ' \a\t ' . get_option( 'time_format' ), $ts );
	}

	private function short_url( string $url ): string {
		if ( ! $url ) return '—';
		$parts = wp_parse_url( $url );
		$host = $parts['host'] ?? '';
		$path = $parts['path'] ?? '';
		return $host . ( $path && $path !== '/' ? $path : '' );
	}
}
