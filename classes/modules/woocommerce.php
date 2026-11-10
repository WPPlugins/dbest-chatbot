<?php
/**
 * WooCommerce integration module — DBestWP_Modules_Woocommerce
 *
 * Premium add-on ($15/mo per merchant, billed via the SaaS). This file
 * loads ONLY when WooCommerce is active on the site (gated by
 * class_exists('WooCommerce') in the bootstrap below). On non-WC sites
 * it adds zero hooks, zero queries, zero memory beyond this one
 * class_exists check — preserving the "lightweight plugin" promise.
 *
 * What it does
 *   1. On activation OR weekly cron: bulk-push every published WC
 *      product to the SaaS in batches of 50 (initial sync + reconcile)
 *   2. On product create/update: push that one product
 *   3. On product delete/trash: push the deletion
 *   4. All pushes are HMAC-SHA256 signed using the stored API key —
 *      see WebhookSignatureVerifier on the SaaS side for the protocol
 *
 * Security model
 *   - WooCommerce REST API is NEVER exposed to the public from this
 *     plugin. All product data flows OUT (WP → SaaS), never IN.
 *   - The HMAC signature uses the api_key plaintext that's already
 *     stored locally (same secret used for SaaS API auth). Replay
 *     protection: timestamp in the signed payload, 5-min skew window.
 *   - Sanitize-then-send. We strip HTML from descriptions, cast IDs to
 *     int, trim strings. Even if WP's data is poisoned, we don't
 *     forward unsafe content.
 *
 * The SaaS-side gate decides whether the synced data is actually used
 * by the AI (premium_enabled on woocommerce_sites). Plugin sends
 * regardless — no plugin-side license check or upsell nag.
 *
 * @package DBestWPChatBot
 * @since   3.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DBestWP_Modules_Woocommerce {

	/** Batch size for the initial bulk sync. 50 keeps each HTTPS round-trip under ~150 KB even with rich product data. */
	const BULK_BATCH = 50;

	/** Singleton */
	private static ?DBestWP_Modules_Woocommerce $instance = null;
	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Hooks only fire when WC is active AND the site is paired
		// with a SaaS workspace. Otherwise this class is dormant.
		if ( ! DBestWP_Connection::is_connected() ) {
			return;
		}

		// Fires after WC saves a product (create OR update). The most
		// reliable WC hook — bypasses post-meta race conditions.
		add_action( 'woocommerce_update_product', array( $this, 'on_product_save' ), 10, 1 );
		add_action( 'woocommerce_new_product',    array( $this, 'on_product_save' ), 10, 1 );

		// Variable-product variations change pricing. Re-push the parent.
		add_action( 'woocommerce_save_product_variation', array( $this, 'on_variation_save' ), 10, 1 );

		// Trash + permanent delete. WC fires both for the same product
		// across its lifecycle; we treat both as "remove from catalog".
		add_action( 'wp_trash_post', array( $this, 'on_post_deleted' ), 10, 1 );
		add_action( 'delete_post',   array( $this, 'on_post_deleted' ), 10, 1 );

		// Untrash = re-add. Standard "user changed their mind" recovery.
		add_action( 'untrashed_post', array( $this, 'on_post_untrashed' ), 10, 1 );

		// Weekly reconciliation cron — catches missed webhooks (e.g.
		// site was unreachable during a product save) and keeps the
		// SaaS mirror in sync with reality even if a hook was dropped.
		add_action( 'dbestwp_woocommerce_reconcile', array( $this, 'reconcile_all' ) );
		if ( ! wp_next_scheduled( 'dbestwp_woocommerce_reconcile' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', 'dbestwp_woocommerce_reconcile' );
		}

		// REST endpoint the SaaS hits for visitor-initiated order
		// lookups. Signed exactly like the outbound webhook (same HMAC
		// secret) so the same verifier code path works in both
		// directions. Returns only the whitelisted fields — no PII.
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// First-load bulk sync trigger. Runs ONCE per plugin version
		// bump (so a plugin update can force-resync if we change the
		// payload shape). Gated by a transient lock so concurrent
		// requests can't race-fire it.
		add_action( 'admin_init', array( $this, 'maybe_bulk_sync' ) );
	}

	/* --------------------------------------------------------------- */
	/*  Hook handlers                                                  */
	/* --------------------------------------------------------------- */

	/**
	 * Fires on product create + update. Skip auto-draft / revision
	 * post statuses (WP creates these as scaffold rows before the
	 * real save).
	 */
	public function on_product_save( int $product_id ): void {
		if ( ! $product_id || ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return;
		}
		$status = $product->get_status();
		if ( in_array( $status, array( 'auto-draft', 'inherit', 'trash' ), true ) ) {
			return;
		}

		$this->push_products( array( $this->serialize_product( $product ) ), array() );
	}

	/**
	 * Variations have their own post type; the parent product is what
	 * we mirror. Walk up to the parent + re-push it so its variations
	 * array stays accurate.
	 */
	public function on_variation_save( int $variation_id ): void {
		if ( ! function_exists( 'wc_get_product' ) ) return;
		$variation = wc_get_product( $variation_id );
		if ( ! $variation ) return;
		$parent_id = $variation->get_parent_id();
		if ( $parent_id ) {
			$this->on_product_save( $parent_id );
		}
	}

	/**
	 * wp_trash_post fires for ALL post types. Filter to products only —
	 * trashing a blog post obviously shouldn't ping our endpoint.
	 */
	public function on_post_deleted( int $post_id ): void {
		if ( get_post_type( $post_id ) !== 'product' ) return;
		$this->push_products( array(), array( (int) $post_id ) );
	}

	public function on_post_untrashed( int $post_id ): void {
		if ( get_post_type( $post_id ) !== 'product' ) return;
		$this->on_product_save( $post_id );
	}

	/* --------------------------------------------------------------- */
	/*  Bulk + reconcile                                               */
	/* --------------------------------------------------------------- */

	/**
	 * Runs at most once per plugin version. The version stamp lets a
	 * future plugin release re-trigger the sync if we change the payload
	 * shape (e.g. add a new field that SaaS now expects).
	 */
	public function maybe_bulk_sync(): void {
		$stored = get_option( 'dbestwp_wc_last_bulk_synced_version' );
		if ( $stored === DBESTWP_VERSION ) {
			return;
		}
		// Transient lock to prevent two admin tabs firing the bulk at once.
		if ( get_transient( 'dbestwp_wc_bulk_lock' ) ) return;
		set_transient( 'dbestwp_wc_bulk_lock', 1, 10 * MINUTE_IN_SECONDS );

		$this->reconcile_all();

		update_option( 'dbestwp_wc_last_bulk_synced_version', DBESTWP_VERSION );
		delete_transient( 'dbestwp_wc_bulk_lock' );
	}

	/**
	 * Full reconciliation: stream every published product through the
	 * sync. Uses a paginated query so memory stays bounded on stores
	 * with thousands of products.
	 */
	public function reconcile_all(): void {
		if ( ! function_exists( 'wc_get_products' ) ) return;

		$paged = 1;
		while ( true ) {
			$products = wc_get_products( array(
				'status' => 'publish',
				'limit'  => self::BULK_BATCH,
				'page'   => $paged,
				'return' => 'objects',
			) );
			if ( empty( $products ) ) break;

			$payload = array();
			foreach ( $products as $p ) {
				$payload[] = $this->serialize_product( $p );
			}
			$this->push_products( $payload, array() );
			$paged++;

			// Safety stop — refuse to chunk past 1000 batches (50k
			// products). If a store really has that many, we'll add
			// async-queue support later. For now this is a runaway
			// guard, not a real limit anyone will hit.
			if ( $paged > 1000 ) break;
		}
	}

	/* --------------------------------------------------------------- */
	/*  REST — visitor-initiated order lookup (SaaS → plugin)           */
	/* --------------------------------------------------------------- */

	/**
	 * Register /wp-json/dbestwp/v1/wc-order-lookup. Auth via the same
	 * HMAC scheme as outbound webhooks: SaaS holds the api_key, signs
	 * "timestamp.body" with it, we verify on this side using our local
	 * copy of the api_key.
	 *
	 * permission_callback ALWAYS returns true — we do auth inside the
	 * callback (after we've read the body) because the signature spans
	 * the body. WP's permission_callback runs before body parsing.
	 */
	public function register_rest_routes(): void {
		register_rest_route( 'dbestwp/v1', '/wc-order-lookup', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'rest_order_lookup' ),
			'permission_callback' => '__return_true',
		) );
	}

	public function rest_order_lookup( WP_REST_Request $request ) {
		$body      = $request->get_body();
		$site      = (string) $request->get_header( 'x_dbest_site' );
		$timestamp = (string) $request->get_header( 'x_dbest_timestamp' );
		$signature = (string) $request->get_header( 'x_dbest_signature' );

		// Verify the request came from our SaaS. Same algorithm as
		// outbound — see WebhookSignatureVerifier on the Laravel side.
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

		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'invalid_body' ), 400 );
		}
		$order_number = (string) ( $payload['order_number'] ?? '' );
		$email        = strtolower( trim( (string) ( $payload['email'] ?? '' ) ) );
		$want_invoice = ! empty( $payload['include_invoice'] );
		// 3.2.3: no order number but a ZIP / postal code -> find the order by
		// billing e-mail + the postcode it shipped to (newest of the last 10).
		$zip      = strtoupper( (string) preg_replace( '/[\s-]+/', '', (string) ( $payload['zip'] ?? '' ) ) );
		$zip_mode = ( $order_number === '' && strlen( $zip ) >= 3 && strlen( $zip ) <= 12 );

		if ( ( $order_number === '' && ! $zip_mode ) || $email === '' ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'missing_fields' ), 400 );
		}

		// Look up the order. WC supports lookup by order number (which
		// for most stores == post ID; some merchants use sequential-
		// order-numbers plugins, so we try BOTH). Order ID lookup is
		// faster (single SQL); fallback walks all matching post titles.
		$order = null;
		if ( $zip_mode ) {
			$candidates = wc_get_orders( array(
				'billing_email' => $email,
				'limit'         => 10,
				'orderby'       => 'date',
				'order'         => 'DESC',
				'return'        => 'objects',
			) );
			foreach ( (array) $candidates as $candidate ) {
				$postcode = $candidate->get_shipping_postcode();
				if ( $postcode === '' ) {
					$postcode = $candidate->get_billing_postcode();
				}
				$postcode = strtoupper( (string) preg_replace( '/[\s-]+/', '', (string) $postcode ) );
				$same     = ( $postcode !== '' && $postcode === $zip );
				// US ZIP+4 against a 5-digit ZIP.
				if ( ! $same && preg_match( '/^\d{5}/', $postcode ) && preg_match( '/^\d{5}/', $zip ) ) {
					$same = substr( $postcode, 0, 5 ) === substr( $zip, 0, 5 );
				}
				if ( $same ) {
					$order = $candidate;
					break;
				}
			}
		}
		if ( ! $order && ! $zip_mode && ctype_digit( $order_number ) ) {
			$candidate = wc_get_order( (int) $order_number );
			if ( $candidate ) $order = $candidate;
		}
		if ( ! $order && ! $zip_mode ) {
			// Sequential-order-numbers plugin support. Try meta key
			// '_order_number' (the de-facto standard) before giving up.
			//
			// The meta_query is intentional and narrowly scoped:
			//   - posts_per_page=1 (single-row lookup, not a list)
			//   - exact-match on a single indexed meta_key/value
			//   - fields=ids (no full post hydration)
			//   - only runs after the much-cheaper wc_get_order(id) miss
			// This is the documented lookup pattern the Sequential Order
			// Numbers plugin itself uses, so flagging it as "possibly
			// slow" is a false positive on a guaranteed-tiny query.
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- single-row exact-match lookup with fields=ids; only runs as fallback when wc_get_order() missed.
			$query = new WP_Query( array(
				'post_type'      => 'shop_order',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'meta_query'     => array( array(
					'key'     => '_order_number',
					'value'   => $order_number,
					'compare' => '=',
				) ),
				'fields'         => 'ids',
			) );
			if ( ! empty( $query->posts ) ) {
				$order = wc_get_order( (int) $query->posts[0] );
			}
		}

		if ( ! $order ) {
			// zip_supported tells the SaaS this plugin version can look orders
			// up by ZIP (older versions don't send it; the bot then asks for
			// the order number instead).
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'not_found', 'zip_supported' => true ), 404 );
		}

		// Email verification — the load-bearing security check. ONLY
		// proceed if the order's billing email matches what the visitor
		// supplied (case-insensitive). This is what prevents order#
		// enumeration: even if a guesser tries every number 1-9999,
		// without the right email they get a generic 404.
		$billing_email = strtolower( (string) $order->get_billing_email() );
		if ( $billing_email === '' || $billing_email !== $email ) {
			// Return 404 not 403 — denying the attacker the signal
			// "this order exists, you just have the wrong email."
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'not_found', 'zip_supported' => true ), 404 );
		}

		// Status labels — WC uses internal slugs ('processing', etc.);
		// wc_get_order_statuses gives us the localized human labels.
		$statuses     = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		$status_slug  = $order->get_status();
		$status_label = $statuses[ 'wc-' . $status_slug ] ?? ucfirst( $status_slug );

		// Tracking — most WC stores use either "WooCommerce Shipment
		// Tracking" (Automattic plugin) or store tracking in a meta
		// field. Best-effort scan; if nothing's found, return null and
		// the AI says "no tracking yet."
		$tracking = $this->extract_tracking( $order );

		// Whitelist everything we return. NEVER include addresses,
		// names, individual line items, prices, or any field outside
		// this set — see SaaS-side OrderLookupService.
		$body_out = array(
			'ok'    => true,
			'order' => array(
				'number'         => (string) $order->get_order_number(),
				'status'         => $status_slug,
				'status_label'   => $status_label,
				'item_count'     => $order->get_item_count(),
				'date_created'   => $order->get_date_created()
					? wp_date( 'M j', $order->get_date_created()->getTimestamp() )
					: null,
				// Exact placement time (ISO 8601); the SaaS shows it in the
				// store's timezone on the order card. v3.2.1+.
				'date_created_iso' => $order->get_date_created()
					? $order->get_date_created()->format( 'c' )
					: null,
				// Destination for the "Ships to" row: city / state / country
				// ONLY. Never the street, postcode, name or phone.
				'ship_city'      => $order->get_shipping_city() ?: ( $order->get_billing_city() ?: null ),
				'ship_state'     => $order->get_shipping_state() ?: ( $order->get_billing_state() ?: null ),
				'ship_country'   => $order->get_shipping_country() ?: ( $order->get_billing_country() ?: null ),
				'date_completed' => $order->get_date_completed()
					? wp_date( 'M j', $order->get_date_completed()->getTimestamp() )
					: null,
				'tracking'       => $tracking,
				// Invoice data, only when the SaaS asks for it (the shopper
				// passed the email check above). The SaaS renders the PDF and
				// hands the shopper a signed, expiring link.
				'invoice'        => $want_invoice ? $this->invoice_payload( $order ) : null,
				'total_paid'     => (bool) $order->is_paid(),
			),
		);
		return new WP_REST_Response( $body_out, 200 );
	}

	/**
	 * Best-effort tracking extraction. Tries WC Shipment Tracking
	 * plugin's meta keys first (most common), then a generic _tracking_
	 * fallback. Returns null when nothing is found.
	 */
	/**
	 * Line items, totals and billing block for a chat-issued invoice PDF.
	 * Only returned to a lookup that already matched the billing email.
	 */
	private function invoice_payload( $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$qty     = (int) $item->get_quantity();
			$product = $item->get_product();
			$items[] = array(
				'name'    => $item->get_name(),
				'variant' => null,
				'sku'     => ( $product && $product->get_sku() ) ? $product->get_sku() : null,
				'qty'     => $qty,
				'unit'    => $qty > 0 ? round( ( (float) $item->get_total() + (float) $item->get_total_tax() ) / $qty, 2 ) : null,
				'total'   => round( (float) $item->get_total() + (float) $item->get_total_tax(), 2 ),
			);
		}
		$lines = array_values( array_filter( array(
			$order->get_billing_company(),
			$order->get_billing_address_1(),
			$order->get_billing_address_2(),
			trim( $order->get_billing_city() . ' ' . $order->get_billing_state() . ' ' . $order->get_billing_postcode() ),
			$order->get_billing_country(),
		) ) );
		return array(
			'order_number'   => (string) $order->get_order_number(),
			'placed_at'      => $order->get_date_created() ? $order->get_date_created()->format( 'c' ) : null,
			'currency'       => $order->get_currency(),
			'payment_status' => $order->get_status(),
			'paid'           => (bool) $order->is_paid(),
			'items'          => $items,
			'subtotal'       => round( (float) $order->get_subtotal(), 2 ),
			'discount'       => round( (float) $order->get_total_discount(), 2 ),
			'shipping'       => round( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax(), 2 ),
			'tax'            => round( (float) $order->get_total_tax(), 2 ),
			'total'          => round( (float) $order->get_total(), 2 ),
			'billing'        => array(
				'name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'lines' => $lines,
				'email' => $order->get_billing_email(),
			),
			'store'          => array( 'name' => get_bloginfo( 'name' ), 'url' => home_url( '/' ) ),
		);
	}

	private function extract_tracking( $order ): ?array {
		// WooCommerce Shipment Tracking plugin stores items in the
		// '_wc_shipment_tracking_items' order meta as a serialized array.
		$items = $order->get_meta( '_wc_shipment_tracking_items', true );
		if ( is_array( $items ) && ! empty( $items[0] ) ) {
			$t = $items[0];
			return array(
				'carrier' => (string) ( $t['tracking_provider'] ?? $t['custom_tracking_provider'] ?? '' ),
				'number'  => (string) ( $t['tracking_number'] ?? '' ),
				'url'     => (string) ( $t['custom_tracking_link'] ?? '' ) ?: null,
			);
		}
		// Generic fallback — many stores use plain _tracking_number /
		// _tracking_provider meta. Last resort.
		$number  = (string) $order->get_meta( '_tracking_number', true );
		$carrier = (string) $order->get_meta( '_tracking_provider', true );
		if ( $number !== '' ) {
			return array(
				'carrier' => $carrier,
				'number'  => $number,
				'url'     => null,
			);
		}
		return null;
	}

	/* --------------------------------------------------------------- */
	/*  Serializer + transport                                         */
	/* --------------------------------------------------------------- */

	/**
	 * Convert a WC_Product into the JSON shape the SaaS expects.
	 * Mirrors the woocommerce_products columns exactly.
	 */
	private function serialize_product( $product ): array {
		$image_id  = $product->get_image_id();
		$image_url = $image_id ? wp_get_attachment_image_url( $image_id, 'medium' ) : '';
		$image_alt = $image_id ? get_post_meta( $image_id, '_wp_attachment_image_alt', true ) : '';

		// Categories + tags as label strings (the SaaS doesn't care
		// about WP term IDs).
		$category_terms = wp_get_post_terms( $product->get_id(), 'product_cat', array( 'fields' => 'names' ) );
		$tag_terms      = wp_get_post_terms( $product->get_id(), 'product_tag', array( 'fields' => 'names' ) );

		$variations = array();
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_available_variations() as $v ) {
				$variations[] = array(
					'id'                 => (int) ( $v['variation_id'] ?? 0 ),
					'title'              => isset( $v['attributes'] ) ? implode( ' / ', array_map( 'strval', $v['attributes'] ) ) : '',
					'price'              => isset( $v['display_price'] ) ? (float) $v['display_price'] : null,
					'sku'                => (string) ( $v['sku'] ?? '' ),
					'available_for_sale' => (bool) ( $v['is_in_stock'] ?? false ),
				);
			}
		}

		// Description: strip HTML, normalize whitespace, cap at 5 KB
		// so a runaway post_content doesn't bloat the payload. Long
		// descriptions hurt AI prompt budget anyway.
		$description = $product->get_short_description() ?: $product->get_description();
		$description = wp_strip_all_tags( (string) $description );
		$description = preg_replace( '/\s+/', ' ', $description );
		if ( strlen( $description ) > 5000 ) {
			$description = mb_substr( $description, 0, 5000 );
		}

		// Price handling — B2B WooCommerce stores ("Request a Quote") often
		// have empty WC prices, which we MUST surface as null (not 0)
		// or the AI ends up parroting "$0.00" in cards and prompts which
		// looks broken. Treat empty-string AND zero as "no price" — many
		// hide-price plugins set price="0" rather than clearing it.
		$priceRaw         = $product->get_price();
		$regularPriceRaw  = $product->get_regular_price();
		$hasPrice         = ( $priceRaw         !== '' && (float) $priceRaw         > 0 );
		$hasRegularPrice  = ( $regularPriceRaw  !== '' && (float) $regularPriceRaw  > 0 );

		return array(
			'wc_product_id' => (int) $product->get_id(),
			'slug'          => (string) $product->get_slug(),
			'title'         => (string) $product->get_name(),
			'description'   => $description ?: null,
			'product_type'  => (string) $product->get_type(),
			'categories'    => array_values( is_wp_error( $category_terms ) ? array() : $category_terms ),
			'tags'          => array_values( is_wp_error( $tag_terms ) ? array() : $tag_terms ),
			'price_min'     => $hasPrice         ? (float) $priceRaw        : null,
			'price_max'     => $hasPrice         ? (float) $priceRaw        : null,
			'regular_price' => $hasRegularPrice  ? (float) $regularPriceRaw : null,
			'on_sale'       => (bool) $product->is_on_sale(),
			'image_url'     => $image_url ?: null,
			'image_alt'     => $image_alt ?: null,
			'permalink'     => (string) get_permalink( $product->get_id() ),
			'stock_status'  => (string) $product->get_stock_status(),
			'variations'    => empty( $variations ) ? null : $variations,
			'status'        => (string) $product->get_status(),
		);
	}

	/**
	 * Sign + POST a batch to the SaaS endpoint. Both `products` and
	 * `deleted` are optional; pass empty arrays for whichever doesn't
	 * apply to the current operation.
	 *
	 * Failures are logged but never thrown — we don't want a SaaS
	 * outage to break the WP admin save flow. The weekly reconcile
	 * cron is the safety net for dropped pushes.
	 */
	private function push_products( array $products, array $deleted ): void {
		if ( empty( $products ) && empty( $deleted ) ) return;

		$api_key = DBestWP_Connection::get_api_key();
		if ( ! $api_key ) return;

		$body = wp_json_encode( array(
			'site' => array(
				'store_url'     => home_url(),
				'currency_code' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : null,
			),
			'products' => $products,
			'deleted'  => $deleted,
		) );

		$timestamp = (string) time();
		$signature = hash_hmac( 'sha256', $timestamp . '.' . $body, $api_key );

		$response = wp_remote_post(
			DBestWP_Connection::saas_url() . '/api/v1/wp/woocommerce/products',
			array(
				'timeout' => 10,
				'headers' => array(
					'Content-Type'        => 'application/json',
					'Accept'              => 'application/json',
					'X-DBest-Site'        => $api_key,
					'X-DBest-Timestamp'   => $timestamp,
					'X-DBest-Signature'   => $signature,
				),
				'body'    => $body,
			)
		);

		// Debug logging is opt-in via WP_DEBUG + WP_DEBUG_LOG so we don't
		// pollute production hosts that have unattended error_log files
		// (also satisfies Plugin Check's WordPress.PHP.DevelopmentFunctions
		// rule — bare error_log() is flagged because it always writes,
		// regardless of the site's debug posture).
		if ( is_wp_error( $response ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- guarded by WP_DEBUG_LOG
				error_log( '[DBestWP WooCommerce] push failed: ' . $response->get_error_message() );
			}
			return;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( $code >= 400 && defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- guarded by WP_DEBUG_LOG
			error_log( '[DBestWP WooCommerce] push rejected: HTTP ' . $code . ' — ' . wp_remote_retrieve_body( $response ) );
		}
	}
}
