<?php
namespace ReallyCache\Compat;

use ReallyCache\Config;
use ReallyCache\Engine;

/**
 * WooCommerce safety, active only when WooCommerce is.
 *
 * The request gate already keeps visitors with a cart out of the cache
 * (cart/session cookies in bypass_cookies) and the response gate skips
 * cart/checkout/account pages. What's left is keeping product pages fresh:
 * stock and price changes happen through order processing, not post edits,
 * so they need their own purge hooks — a gap in most file-cache plugins.
 */
class WooCommerce {

	const SIGNATURE = '_reallycache_signature';

	private $engine;

	public function __construct( Engine $engine ) {
		$this->engine = $engine;

		add_action( 'admin_init', [ $this, 'sync_excluded_paths' ] );

		$listen = function () {
			// Stock quantity changes (orders, manual edits, ERP syncs).
			add_action( 'woocommerce_product_set_stock', [ $this, 'on_stock_change' ] );
			add_action( 'woocommerce_variation_set_stock', [ $this, 'on_stock_change' ] );
			// Stock STATUS changes (in-stock ↔ out-of-stock). The variation
			// one is the "size S sold out" case: an ERP sync or a manual
			// "out of stock" flips only the status, firing neither set_stock
			// hook — the exact gap that left product pages showing a size as
			// available while add-to-cart rejected it as sold out.
			add_action( 'woocommerce_product_set_stock_status', [ $this, 'on_stock_status_change' ], 10, 3 );
			add_action( 'woocommerce_variation_set_stock_status', [ $this, 'on_stock_status_change' ], 10, 3 );
			// Belt-and-suspenders: every product in an order whose stock was
			// reduced (purchase) or restored (cancel/refund) is purged once,
			// even if a store's stock path skips the per-product hooks above.
			add_action( 'woocommerce_reduce_order_stock', [ $this, 'on_order_stock' ] );
			add_action( 'woocommerce_restore_order_stock', [ $this, 'on_order_stock' ] );
			add_action( 'woocommerce_update_product', [ $this, 'on_product_update' ] );
		};

		// WooCommerce fires woocommerce_loaded on plugins_loaded at priority -1,
		// before this class is built (priority 10). Waiting for it then means
		// never listening at all, so register right away when it already ran.
		if ( did_action( 'woocommerce_loaded' ) ) {
			$listen();
		} else {
			add_action( 'woocommerce_loaded', $listen );
		}
	}

	/**
	 * Mirrors the cart/checkout/account page URLs — whatever slugs and
	 * language the store configured — into the config file, so the drop-in
	 * can exclude them before WordPress loads. Cheap: only writes on change.
	 */
	public function sync_excluded_paths() {
		// admin_init also fires for anonymous admin-ajax traffic, and with
		// multilingual plugins the permalinks differ per request language —
		// public traffic must never trigger config writes or path flips.
		if ( wp_doing_ajax() || wp_doing_cron() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		$paths = [];
		foreach ( [ 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id' ] as $option ) {
			$page_id = (int) get_option( $option );
			if ( ! $page_id ) {
				continue;
			}
			$link = get_permalink( $page_id );
			$path = $link ? (string) parse_url( $link, PHP_URL_PATH ) : '';
			if ( '' !== $path && '/' !== $path ) {
				$paths[] = rawurldecode( $path );
			}
		}
		// Accumulate rather than replace: with WPML/Polylang each language
		// has its own slugs, and all of them must stay excluded at once.
		$config = Config::load();
		$paths  = array_slice( array_values( array_unique( array_merge( (array) $config['woo_excluded_paths'], $paths ) ) ), 0, 20 );

		if ( $paths !== array_values( (array) $config['woo_excluded_paths'] ) ) {
			Config::save( [ 'woo_excluded_paths' => $paths ] );
		}
	}

	/** @param \WC_Product $product */
	public function on_stock_change( $product ) {
		$this->purge_product( $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id() );
	}

	public function on_stock_status_change( $product_id, $status, $product ) {
		// For a variation the id is the variation's, which has no page of
		// its own — the parent product page is what carries its stock.
		$parent = ( $product instanceof \WC_Product && $product->is_type( 'variation' ) )
			? $product->get_parent_id()
			: (int) $product_id;

		$this->purge_product( $parent );
	}

	/** @param \WC_Order|int $order */
	public function on_order_stock( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order ) : null;
		}
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$seen = [];
		foreach ( $order->get_items() as $item ) {
			// get_product_id() is the PARENT id for a variation line — the
			// product page to refresh.
			$product_id = method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0;
			if ( $product_id && empty( $seen[ $product_id ] ) ) {
				$seen[ $product_id ] = true;
				$this->purge_product( $product_id );
			}
		}
	}

	/**
	 * WooCommerce fires this on every save, also when nothing changed. An
	 * hourly ERP sync that saves the whole catalog must not clear and rebuild
	 * hundreds of pages each time, so the product's data is compared with the
	 * data of the previous save. An edit in wp-admin is purged in any case,
	 * by PurgeManager.
	 */
	public function on_product_update( $product_id ) {
		$product_id = (int) $product_id;
		$known      = (string) get_post_meta( $product_id, self::SIGNATURE, true );
		$now        = $this->signature( $product_id );

		if ( '' !== $now && $known === $now ) {
			return;
		}
		if ( '' !== $now ) {
			update_post_meta( $product_id, self::SIGNATURE, $now );
		}

		// The first save after installing only learns the signature: the page
		// is cleared to be safe, and the next visitor builds it.
		$this->purge_product( $product_id, '' !== $known );
	}

	/** Hash of what a product page shows, without the save time and custom meta. */
	private function signature( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return '';
		}
		$data = $product->get_data();
		unset( $data['date_modified'], $data['meta_data'], $data['total_sales'] );
		if ( $product->is_type( 'variable' ) ) {
			$data['variations'] = $product->get_variation_prices();
		}

		return md5( (string) wp_json_encode( $data ) );
	}

	private function purge_product( $product_id, $warm = true ) {
		if ( ! $product_id ) {
			return;
		}

		$urls   = [];
		$urls[] = get_permalink( $product_id );

		$shop_page = (int) get_option( 'woocommerce_shop_page_id' );
		if ( $shop_page ) {
			$urls[] = get_permalink( $shop_page );
		}

		$this->engine->purge_urls( $urls, $warm );
	}
}
