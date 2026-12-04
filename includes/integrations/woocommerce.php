<?php
/**
 * Flash Cache integration: WooCommerce. The keys are described in includes/integrations.php.
 *
 * @package         etruel\Flash Cache
 * @subpackage      Integrations
 * @author          Esteban Truelsegaard
 */
// Exit if accessed directly
if (!defined('ABSPATH'))
	exit;

return array(
	'label'	  => 'WooCommerce',
	'active'  => defined('WC_VERSION'),
	'options' => array('honor_nocache', 'refresh_dependents'),
	'preset'  => static function () {
		$pages = array();
		foreach (array('cart', 'checkout', 'myaccount') as $page) {
			$pages[] = function_exists('wc_get_page_id') ? (int) wc_get_page_id($page) : 0;
		}
		return array(
			'pages'		 => $pages,
			'shortcodes' => array('woocommerce_cart', 'woocommerce_checkout', 'woocommerce_my_account', 'woocommerce_order_tracking'),
			'blocks'	 => array('woocommerce/cart', 'woocommerce/checkout'),
			'queries'	 => array('add-to-cart=', 'remove_item=', 'removed_item=', 'undo_item=', 'order_again=', 'wc-ajax=', 'wc-api=', 'download_file='),
			'cookies'	 => array('woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_'),
			'personal'	 => array('woocommerce_recently_viewed'),
		);
	},
	'hooks'	  => static function () {
		// WooCommerce renews this code while the page is open.
		add_filter('flash_cache_ignored_codes', static function ($codes) {
			$codes[] = 'wc_store_api';
			return $codes;
		});
		add_filter('flash_cache_dependency_meta_keys', static function ($keys) {
			$keys[] = 'total_sales';
			return $keys;
		});
		add_action('flash_cache_watch_dependencies', static function () {
			$product   = array('flash_cache_dependencies', 'on_product');
			$variation = static function ($variation_id) {
				flash_cache_dependencies::changed(array((int) wp_get_post_parent_id($variation_id)));
			};
			$stock	   = static function ($item) {
				if (is_object($item) && method_exists($item, 'get_id')) {
					flash_cache_dependencies::changed(array((int) ($item->is_type('variation') ? $item->get_parent_id() : $item->get_id())));
				}
			};
			add_action('woocommerce_update_product', $product);
			add_action('woocommerce_product_set_stock_status', $product);
			add_action('woocommerce_update_product_variation', $variation);
			add_action('woocommerce_variation_set_stock_status', $variation);
			add_action('woocommerce_product_set_stock', $stock);
			add_action('woocommerce_variation_set_stock', $stock);
		});
	},
);
