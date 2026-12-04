<?php
/**
 * Flash Cache integration: Easy Digital Downloads. The keys are described in includes/integrations.php.
 *
 * @package         etruel\Flash Cache
 * @subpackage      Integrations
 * @author          Esteban Truelsegaard
 */
// Exit if accessed directly
if (!defined('ABSPATH'))
	exit;

return array(
	'label'	  => 'Easy Digital Downloads',
	'active'  => defined('EDD_VERSION') || class_exists('Easy_Digital_Downloads', false),
	'options' => array('honor_nocache', 'refresh_dependents'),
	'preset'  => static function () {
		$pages = array();
		foreach (array('purchase_page', 'success_page', 'failure_page', 'confirmation_page', 'purchase_history_page', 'login_redirect_page') as $option) {
			$pages[] = function_exists('edd_get_option') ? (int) edd_get_option($option, 0) : 0;
		}
		return array(
			'pages'		 => $pages,
			'shortcodes' => array('download_checkout', 'edd_login', 'edd_register', 'download_history', 'purchase_history', 'edd_profile_editor', 'edd_receipt', 'edd_license_keys', 'edd_subscriptions', 'edd_invoices'),
			'blocks'	 => array('edd/checkout', 'edd/confirmation', 'edd/receipt', 'edd/order-history', 'edd/user-downloads', 'edd/profile-editor', 'edd/login', 'edd/register'),
			'queries'	 => array('edd_action=', 'edd-listener=', 'eddfile=', 'payment_key='),
			'cookies'	 => array('edd_items_in_cart', 'edd_session_'),
		);
	},
	'hooks'	  => static function () {
		// Buy buttons are also signed with a token that does not expire, so they work without the
		// code. "Buy Now" buttons do need it.
		add_filter('flash_cache_expiring_codes', static function ($found, $html) {
			foreach ($found as $action => $code) {
				if (!str_starts_with((string) $action, 'edd-add-to-cart-') || !preg_match_all('#<button\b[^<>]*\sdata-nonce="' . $code . '"[^<>]*>#', $html, $buttons)) {
					continue;
				}
				$signed = preg_grep('#^(?!.*edds-buy-now)(?=.*\sdata-token=")#s', $buttons[0]);
				// Every place the code is printed is one of those buttons.
				if (count($signed) === substr_count($html, $code)) {
					unset($found[$action]);
				}
			}
			return $found;
		}, 10, 2);
		add_filter('flash_cache_dependency_meta_keys', static function ($keys) {
			return array_merge($keys, array('edd_price', 'edd_variable_prices', '_edd_sl_version', '_edd_sl_changelog'));
		});
		add_action('flash_cache_watch_dependencies', static function () {
			// A completed order changes the sales shown for each download it holds.
			add_action('edd_complete_purchase', static function ($order_id) {
				if (!function_exists('edd_get_order_items')) {
					return;
				}
				$ids = array();
				foreach (edd_get_order_items(array('order_id' => (int) $order_id, 'number' => 100)) as $item) {
					$ids[] = (int) $item->product_id;
				}
				flash_cache_dependencies::changed($ids);
			});
		});
	},
);
