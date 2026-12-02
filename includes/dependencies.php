<?php

/**
 * @package         etruel\Flash Cache
 * @subpackage      Dependencies
 * @author          Esteban Truelsegaard
 */
// Exit if accessed directly
if (!defined('ABSPATH'))
	exit;

/**
 * "Refresh the pages that show a post": while a page is stored, the posts it showed are written once
 * to a small index; when one of them changes, only the pages that show it are marked and refreshed,
 * a batch at a time by the same rules as "After design changes". Nothing runs on a cache hit; a
 * stored page costs one batched insert. Off unless the option is on (on while a store plugin is
 * active), and its two tables exist only after the option was first turned on.
 */
class flash_cache_dependencies {

	const READY = 'flash_cache_deps_ready';
	const JOB	= 'flash_cache_refresh_dependents';

	/** Most posts remembered for one page; a longer list also makes the page depend on its post types. */
	const MAX_POSTS = 300;

	/** Posts shown while this page is built: id => post type. */
	private static $seen = array();

	/** Posts reported by the request that rebuilt this page over HTTP: array('l' => 0|1, 'p' => type => ids). */
	public static $loopback = null;

	public static function hooks() {
		add_action('init', array(__CLASS__, 'register'), 20);
		add_action(self::JOB, array(__CLASS__, 'run'));
	}

	public static function enabled() {
		return !empty(flash_cache_get_advanced_settings()['refresh_dependents']);
	}

	public static function register() {
		if (!self::enabled()) {
			return;
		}
		if (is_admin() && !get_option(self::READY)) {
			self::create_tables();
		}
		add_action('transition_post_status', array(__CLASS__, 'on_transition'), 20, 3);
		foreach (array('updated_post_meta', 'added_post_meta') as $hook) {
			add_action($hook, array(__CLASS__, 'on_meta'), 10, 4);
		}
		add_action('transition_comment_status', array(__CLASS__, 'on_comment_status'), 10, 3);
		add_action('woocommerce_update_product', array(__CLASS__, 'on_product'));
		add_action('woocommerce_update_product_variation', array(__CLASS__, 'on_variation'));
		add_action('woocommerce_product_set_stock', array(__CLASS__, 'on_stock'));
		add_action('woocommerce_variation_set_stock', array(__CLASS__, 'on_stock'));
		add_action('edd_complete_purchase', array(__CLASS__, 'on_edd_sale'));
		add_action('woocommerce_product_set_stock_status', array(__CLASS__, 'on_product'));
		add_action('woocommerce_variation_set_stock_status', array(__CLASS__, 'on_variation'));
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = $wpdb->get_charset_collate();
		dbDelta("CREATE TABLE {$wpdb->prefix}flash_pages (
			id int(10) unsigned NOT NULL AUTO_INCREMENT,
			url_hash char(32) NOT NULL,
			url varchar(500) NOT NULL,
			stale tinyint(1) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash),
			KEY stale (stale)
		) $collate;");
		dbDelta("CREATE TABLE {$wpdb->prefix}flash_deps (
			post_id bigint(20) NOT NULL,
			page_id int(10) unsigned NOT NULL,
			PRIMARY KEY  (post_id,page_id)
		) $collate;");
		if ($wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}flash_deps'")) {
			update_option(self::READY, 1);
		}
	}

	/** The cache was emptied: nothing is stored, so nothing depends on anything. */
	public static function reset() {
		global $wpdb;
		if (get_option(self::READY)) {
			$wpdb->query("TRUNCATE TABLE {$wpdb->prefix}flash_deps");
			$wpdb->query("TRUNCATE TABLE {$wpdb->prefix}flash_pages");
		}
	}

	/* ------------------------------------------------------------------ what a page shows */

	/** Starts listening to the posts shown by the page being built. */
	public static function start() {
		global $wp_query;
		self::$seen = array();
		if (!empty($wp_query->posts)) {
			self::see($wp_query->posts);
		}
		add_filter('the_posts', array(__CLASS__, 'see'), 99);
	}

	public static function see($posts) {
		foreach ((array) $posts as $post) {
			if (is_object($post) && isset($post->ID) && count(self::$seen) < self::MAX_POSTS + 1) {
				self::$seen[(int) $post->ID] = (string) $post->post_type;
			}
		}
		return $posts;
	}

	/**
	 * Request that rebuilds a page over HTTP (the plugin's own loopback): reports what it showed in a
	 * header, because the process that stores the page did not render it.
	 */
	public static function report() {
		self::start();
		ob_start(array(__CLASS__, 'send_report'));
	}

	public static function send_report($buffer) {
		if (!headers_sent()) {
			$by_type = array();
			foreach (self::$seen as $id => $type) {
				$by_type[$type][] = $id;
			}
			header('X-Flash-Cache-Deps: ' . wp_json_encode(array('l' => is_singular() ? 0 : 1, 'p' => $by_type)));
		}
		return $buffer;
	}

	public static function read_report($header) {
		$data = json_decode((string) $header, true);
		self::$loopback = is_array($data) && isset($data['p']) ? $data : null;
	}

	/**
	 * Writes what the stored page showed: one row for the page and one per post. Called once the
	 * page is on disk. A page that shows more than MAX_POSTS posts, or a list, also depends on the
	 * kinds of post it shows, so a new or removed post refreshes it.
	 */
	public static function record($url) {
		global $wpdb;
		if (!self::enabled() || !get_option(self::READY)) {
			return;
		}
		$types	 = array();
		$listing = 0;
		if (null !== self::$loopback) {
			foreach (self::$loopback['p'] as $type => $ids) {
				foreach ((array) $ids as $id) {
					$types[(int) $id] = (string) $type;
				}
			}
			$listing = (int) self::$loopback['l'];
		} else {
			$types	 = self::$seen;
			$listing = is_singular() ? 0 : 1;
		}
		self::$loopback = null;
		self::$seen		= array();
		if (!$types) {
			return;
		}
		$keys = array();
		if (count($types) > self::MAX_POSTS || $listing) {
			foreach (array_unique($types) as $type) {
				$keys[] = self::type_key($type);
			}
		}
		$keys = array_merge($keys, array_slice(array_keys($types), 0, self::MAX_POSTS));
		$wpdb->query($wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}flash_pages (url_hash, url, stale) VALUES (%s, %s, 0) ON DUPLICATE KEY UPDATE stale = 0, id = LAST_INSERT_ID(id)",
				md5($url), substr($url, 0, 500)
		));
		$page_id = (int) $wpdb->insert_id;
		if ($page_id) {
			$rows = array();
			foreach ($keys as $key) {
				$rows[] = '(' . (int) $key . ',' . $page_id . ')';
			}
			$wpdb->query("INSERT IGNORE INTO {$wpdb->prefix}flash_deps (post_id, page_id) VALUES " . implode(',', $rows));
		}
	}

	/** The pages that list posts of a type depend on this number (always negative, so it never meets a post ID). */
	private static function type_key($type) {
		return -1 - (int) sprintf('%u', crc32((string) $type)) % 2000000000;
	}

	/* --------------------------------------------------------------------- what changed */

	/**
	 * Marks the pages that show these posts, and, when $listing, the lists of their post types, and
	 * schedules the refresh. Several changes close together share one run.
	 */
	public static function changed(array $post_ids, array $post_types = array()) {
		global $wpdb;
		if (!get_option(self::READY)) {
			return;
		}
		$keys = array_map('intval', $post_ids);
		foreach ($post_types as $type) {
			$keys[] = self::type_key($type);
		}
		$keys = array_filter(array_unique($keys));
		if (!$keys) {
			return;
		}
		$wpdb->query("UPDATE {$wpdb->prefix}flash_pages p INNER JOIN {$wpdb->prefix}flash_deps d ON d.page_id = p.id SET p.stale = 1 WHERE d.post_id IN (" . implode(',', $keys) . ')');
		if (!wp_next_scheduled(self::JOB)) {
			wp_schedule_single_event(time() + 10, self::JOB);
		}
	}

	public static function on_transition($new_status, $old_status, $post) {
		if (('publish' !== $new_status && 'publish' !== $old_status) || !is_post_type_viewable($post->post_type)) {
			return;
		}
		// A post that appears, disappears or changes visibility also changes every list of its kind.
		self::changed(array($post->ID), $new_status !== $old_status ? array($post->post_type) : array());
	}

	public static function on_meta($meta_id, $post_id, $key, $value) {
		static $keys = null;
		if (null === $keys) {
			$keys = array_flip((array) apply_filters('flash_cache_dependency_meta_keys', array('edd_price', 'edd_variable_prices', '_edd_sl_version', '_edd_sl_changelog', 'total_sales')));
		}
		if (isset($keys[$key])) {
			self::changed(array((int) $post_id));
		}
	}

	public static function on_comment_status($new_status, $old_status, $comment) {
		if (('approved' === $new_status) !== ('approved' === $old_status)) {
			self::changed(array((int) $comment->comment_post_ID));
		}
	}

	/** A completed Easy Digital Downloads order changes the sales shown for each download it holds. */
	public static function on_edd_sale($order_id) {
		if (!function_exists('edd_get_order_items')) {
			return;
		}
		$ids = array();
		foreach (edd_get_order_items(array('order_id' => (int) $order_id, 'number' => 100)) as $item) {
			$ids[] = (int) $item->product_id;
		}
		self::changed($ids);
	}

	public static function on_product($product_id) {
		self::changed(array((int) $product_id));
	}

	public static function on_variation($variation_id) {
		self::changed(array((int) wp_get_post_parent_id($variation_id)));
	}

	public static function on_stock($product) {
		if (is_object($product) && method_exists($product, 'get_id')) {
			$id = (int) $product->get_id();
			self::changed(array($product->is_type('variation') ? (int) $product->get_parent_id() : $id));
		}
	}

	/**
	 * Removes the files of one page and leaves the pages stored below its address alone: the list
	 * of /downloads/ and the page of each download share a folder tree.
	 */
	private static function delete_page($url) {
		$path = realpath(flash_cache_get_cache_root() . flash_cache_get_server_name() . '/' . flash_cache_url_to_path($url));
		if (false === $path) {
			return;
		}
		$path = trailingslashit($path);
		foreach (array('index-cache.html', 'index-cache.html.gz', 'index-cache.php') as $name) {
			flash_cache_delete_file($path . $name);
		}
		if (is_dir($path . 'requests')) {
			flash_cache_delete_dir($path . 'requests/');
		}
		@rmdir($path);
	}

	/**
	 * Removes the stored copy of each marked page, a batch per run on large sites (the setting and
	 * the size rule of "After design changes") and all of them on small ones. The page is stored
	 * again by its next visit or by the preload, and joins the index again then.
	 */
	public static function run() {
		global $wpdb;
		if (!get_option(self::READY)) {
			return;
		}
		$gradual  = 'gradual' === flash_cache_design::mode();
		$batch	  = $gradual ? max(1, (int) apply_filters('flash_cache_gradual_refresh_batch', 200)) : 1000;
		$deadline = microtime(true) + 20;
		$pages	  = $wpdb->get_results($wpdb->prepare("SELECT id, url FROM {$wpdb->prefix}flash_pages WHERE stale = 1 LIMIT %d", $batch));
		$done	  = array();
		foreach ($pages as $page) {
			self::delete_page($page->url);
			$done[] = (int) $page->id;
			if (microtime(true) > $deadline) {
				break;
			}
		}
		if ($done) {
			$list = implode(',', $done);
			$wpdb->query("DELETE FROM {$wpdb->prefix}flash_deps WHERE page_id IN ($list)");
			$wpdb->query("DELETE FROM {$wpdb->prefix}flash_pages WHERE id IN ($list)");
		}
		if ($wpdb->get_var("SELECT 1 FROM {$wpdb->prefix}flash_pages WHERE stale = 1 LIMIT 1")) {
			wp_schedule_single_event(time() + ($gradual ? 60 : 5), self::JOB);
		}
	}
}

flash_cache_dependencies::hooks();
