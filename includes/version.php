<?php

/**
 * @package         etruel\Flash Cache
 * @subpackage 	   Version
 * @author          Sebastian Robles
 * @author          Esteban Truelsegaard
 * @copyright       Copyright (c) 2017
 */
// Exit if accessed directly
if (!defined('ABSPATH'))
	exit;

class flash_cache_version {

	public static function hooks() {
		add_action('admin_init', array(__CLASS__, 'init'), 11);
	}

	public static function init() {
		$current_version = get_option('flash_cache_version', 0.0);
		if (version_compare($current_version, FLASH_CACHE_VERSION, '<')) {
			// Update

			update_option('flash_cache_version', FLASH_CACHE_VERSION);
			if (version_compare($current_version, 0.0, '=')) {
				//first time
				self::install_patterns_default();
			}

			/**
			 * If updated to 3.2 and not executed before 
			 */
			if(version_compare($current_version, '3.2', '<') && get_option('flash_cache_updated_3_2') != 1){
				$advanced_settings	 = flash_cache_get_advanced_settings();
				if(isset($advanced_settings['lock_type']) && $advanced_settings['lock_type'] == 'db'){
					//Method for delete the cache in the database
					self::update_to_3_2();
					//call to function for delete the cache
					$cache_dir = flash_cache_get_cache_root();
					flash_cache_delete_dir($cache_dir, true);
				}
			}


		}

		if (get_option('flash_cache_updated_4_0') != 1) {
			self::update_to_4_0();
		}

		if (get_option('flash_cache_updated_4_0_1') != 1) {
			self::update_to_4_0_1();
		}

		if (get_option('flash_cache_updated_4_0_2') != 1) {
			self::update_to_4_0_2();
		}

		if (get_option('flash_cache_updated_4_1') != 1) {
			self::update_to_4_1();
		}
	}

	/**
	 * The cache starts clean: stored pages serve both protocols, and a store keeps no personal page.
	 * A "News site" gets its rules written again, with the current browser cache headers.
	 */
	private static function update_to_4_1() {
		if (flash_cache_get_general_settings()['activate'] && 'news' === (flash_cache_get_advanced_settings()['site_type'] ?? '') && !flash_cache_enviroment::is_nginx()) {
			flash_cache_update_htaccess();
		}
		flash_cache_purge_all();
		update_option('flash_cache_updated_4_1', 1);
	}

	/**
	 * The cache starts clean: a post's folder holds only the post itself.
	 */
	private static function update_to_4_0_2() {
		flash_cache_purge_all();
		update_option('flash_cache_updated_4_0_2', 1);
	}

	/**
	 * The HTTPS header has its own time (hsts_max_age), taken from the site's browser cache time.
	 * A site on the default of one day moves to 5 minutes, one with its own value keeps it. The
	 * rules are written again and the cache starts clean.
	 */
	private static function update_to_4_0_1() {
		$advanced_settings = get_option('flash_cache_advanced_settings', array());
		if (is_array($advanced_settings) && isset($advanced_settings['ttl_default'])) {
			$ttl = absint($advanced_settings['ttl_default']);
			$advanced_settings['hsts_max_age'] = $ttl;
			if (86400 === $ttl) {
				$advanced_settings['ttl_default'] = 300;
			}
			update_option('flash_cache_advanced_settings', $advanced_settings);
			flash_cache_get_advanced_settings(true);
		}
		if (flash_cache_get_general_settings()['activate']) {
			flash_cache_update_htaccess();
		}
		flash_cache_purge_all();
		update_option('flash_cache_updated_4_0_1', 1);
	}

	/**
	 * Cache folders are named after the site host and the stored folder is validated, so the
	 * existing cache files are dropped, the rules block of the first releases (marker
	 * "FlashCache") is removed, and the current rules are written once.
	 */
	private static function update_to_4_0() {
		global $wpdb;
		$advanced_settings = get_option('flash_cache_advanced_settings', array());
		if (is_array($advanced_settings) && isset($advanced_settings['cache_dir']) && false === flash_cache_sanitize_cache_dir($advanced_settings['cache_dir'])) {
			$advanced_settings['cache_dir'] = flash_cache_settings::default_advanced_options()['cache_dir'];
			update_option('flash_cache_advanced_settings', $advanced_settings);
		}
		flash_cache_delete_dir(flash_cache_get_cache_root(), true);
		$server_file = flash_cache_enviroment::is_nginx() ? 'nginx.conf' : '.htaccess';
		flash_cache_remove_marker(get_home_path() . $server_file, 'FlashCache');
		if (flash_cache_get_general_settings()['activate']) {
			flash_cache_update_htaccess();
		}
		$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'flash_lock');

		// A pattern keeps only its own fields as meta, plus WordPress's internal keys.
		$pattern_fields = array_keys(flash_cache_patterns::default_fields_array());
		foreach (get_posts(array('post_type' => 'flash_cache_patterns', 'post_status' => 'any', 'numberposts' => -1)) as $pattern) {
			foreach (array_keys(get_post_custom($pattern->ID)) as $meta_key) {
				$form_field = in_array($meta_key, array('_wpnonce', '_wp_http_referer', '_wp_original_http_referer'), true);
				if (($form_field || $meta_key[0] !== '_') && !in_array($meta_key, $pattern_fields, true)) {
					delete_post_meta($pattern->ID, $meta_key);
				}
			}
		}
		flash_cache_patterns::flush();
		foreach (array('can_create_cache.txt', 'can_cron.txt') as $legacy_lock) {
			if (file_exists(FLASH_CACHE_PLUGIN_DIR . $legacy_lock)) {
				@unlink(FLASH_CACHE_PLUGIN_DIR . $legacy_lock);
			}
		}
		update_option('flash_cache_updated_4_0', 1);
	}

	/**
	 * Function to delete on 3.2 all old records from options db with prefix flash_cache_{hash}
	 */	
	private static function update_to_3_2(){
		global $wpdb;

		try {
			$wpdb->query('START TRANSACTION');
	
			// Your existing code
			$origin_url = get_site_url(null, '/');
			$origin_url = flash_cache_sanitize_origin_url($origin_url);
	
			$advanced_settings = flash_cache_get_advanced_settings();
			$cache_dir = flash_cache_get_cache_root();
	
			// Delete initial path
			$cache_path = trailingslashit($cache_dir . flash_cache_get_server_name());
			$base64_cache_path = base64_encode($cache_path);
			$characters_to_delete = substr($base64_cache_path, 0, 5);
			$option_delete = "flash_cache_" . $wpdb->esc_like($characters_to_delete) . "%";
	
			$beforeQuery = $wpdb->query(
				$wpdb->prepare(
					"SELECT * FROM $wpdb->options WHERE option_name LIKE %s",
					$option_delete
				)
			);
	
			if ($beforeQuery !== false) {
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM $wpdb->options WHERE option_name LIKE %s",
						$option_delete
					)
				);
	
				$wpdb->query('COMMIT');
				//update option for know if the delete of those registers in the database is already erased
				update_option('flash_cache_updated_3_2', 1);
			} else {
				throw new Exception('Skipping: Database query missing old format records');
			}
		} catch (Exception $e) {
			// Handle the exception (e.g., log the error)
			$wpdb->query('ROLLBACK');
		}
	}

	public static function install_patterns_default() {
		$default_html = array(
			'post_title'	 => 'Default',
			'post_status'	 => 'publish',
			'post_type'		 => 'flash_cache_patterns',
		);

		$pattern_id	 = wp_insert_post($default_html);
		update_option('flash_cache_fallback_pattern', $pattern_id, true);
		$fields		 = flash_cache_patterns::default_fields_array();

		$fields['page_type']['feed']	 = 0;
		$fields['page_type']['search']	 = 0;
		foreach ($fields as $field => $value) {
			if (!is_null($value)) {
				$new = apply_filters('flash_cache_pattern_save_' . $field, $value);
				update_post_meta($pattern_id, $field, $new);
			}
		}

		$default_html = array(
			'post_title'	 => 'Feed & Search',
			'post_status'	 => 'publish',
			'menu_order'	 => 1,
			'post_type'		 => 'flash_cache_patterns',
		);

		$pattern_id								 = wp_insert_post($default_html);
		$fields									 = flash_cache_patterns::default_fields_array();
		$fields['page_type']['single']			 = 0;
		$fields['page_type']['frontpage']		 = 0;
		$fields['page_type']['home']			 = 0;
		$fields['page_type']['archives']		 = 0;
		$fields['page_type']['tag']				 = 0;
		$fields['page_type']['category']		 = 0;
		$fields['page_type']['author']			 = 0;
		$fields['update_on_comment']			 = 0;
		$fields['create_cache_on_insert_update'] = 0;
		$fields['update_home_on_insert_post']	 = 0;
		$fields['cache_type']					 = 'php';

		foreach ($fields as $field => $value) {
			if (!is_null($value)) {
				$new = apply_filters('flash_cache_pattern_save_' . $field, $value);
				update_post_meta($pattern_id, $field, $new);
			}
		}
	}

	public static function delete_all_patterns() {
		$patterns = get_posts(array('post_type' => 'flash_cache_patterns', 'post_status' => 'any', 'numberposts' => -1));

		foreach ($patterns as $pattern) {
			wp_delete_post($pattern->ID, true);
		}
	}

}

flash_cache_version::hooks();
?>