<?php
/**
 * Flash Cache integration: AffiliateWP. The keys are described in includes/integrations.php.
 *
 * @package         etruel\Flash Cache
 * @subpackage      Integrations
 * @author          Esteban Truelsegaard
 */
// Exit if accessed directly
if (!defined('ABSPATH'))
	exit;

return array(
	'label'	 => 'AffiliateWP',
	'active' => defined('AFFILIATEWP_VERSION') && function_exists('affiliate_wp'),
	'preset' => static function () {
		// Referral links set the affiliate's cookies while WordPress builds the page: they must reach WordPress.
		$referral = (string) affiliate_wp()->tracking->get_referral_var();
		return array(
			'queries'	 => array(('' !== $referral ? $referral : 'ref') . '='),
			'shortcodes' => array('affiliate_area', 'affiliate_login', 'affiliate_registration'),
			'blocks'	 => array('affiliatewp/'),
		);
	},
);
