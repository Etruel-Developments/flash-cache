<?php

/**
 * @package         etruel\Flash Cache
 * @subpackage 	   Process
 * @author          Sebastian Robles
 * @author          Esteban Truelsegaard
 * @copyright       Copyright (c) 2017
 */
// Exit if accessed directly
if (!defined('ABSPATH'))
	exit;

class flash_cache_process {

	public static $origin_url		  = null;
	public static $template_redirect  = false;
	public static $optional_post_id	  = 0;
	public static $current_query	  = array();
	public static $url_to_cache		  = '';
	public static $pattern			  = null;
	public static $cache_type		  = 'html';
	public static $first_ob_output	  = true;
	public static $current_buffer	  = '';
	public static $force_process_type = null;
	public static $force_permalink	  = false;
	public static $advanced_settings  = null;

	/** Why the page built for this visit is served but not stored ('' when it can be stored). */
	public static $skip_store		  = '';

	/** Option with the last pages that asked not to be cached. */
	const NOCACHE_SEEN = 'flash_cache_nocache_seen';

	/** Locks held by this request, newest last: key => file handle, or true for a DB lock. */
	private static $held_locks = array();

	/* Added for validation in optimize process. */
	public static $current_pattern = array();

	public static function hooks() {
		add_action('template_redirect', array(__CLASS__, 'process_patterns'));
		add_action('admin_post_nopriv_onload_flash_cache', array(__CLASS__, 'onload_cache'));
		add_action('admin_post_onload_flash_cache', array(__CLASS__, 'onload_cache'));
		add_filter('flash_cache_response_html', array(__CLASS__, 'cache_response_html'), 100, 2);
		add_filter('flash_cache_response_html', array(__CLASS__, 'form_session_script'), 100);
		add_action('wp_ajax_flash_cache_form_session', array(__CLASS__, 'form_session'));
		add_action('wp_ajax_nopriv_flash_cache_form_session', array(__CLASS__, 'form_session'));
	}

	/**
	 * Takes the generation lock for a page (or any named job) without waiting. Returns false
	 * when another request holds it or the lock cannot be taken; the caller then skips the work.
	 * Every successful call must be paired with end_create_cache() on every return path.
	 */
	public static function start_create_cache($key) {
		$key = md5(wp_normalize_path((string) $key));
		if (isset(self::$held_locks[$key])) {
			return false;
		}
		$taken = flash_cache_get_advanced_settings()['lock_type'] === 'db' ? self::get_db_lock($key) : self::get_file_lock($key);
		if (false === $taken) {
			return false;
		}
		self::$held_locks[$key] = $taken;
		return true;
	}

	/**
	 * Releases the lock taken for $key, or the newest one when no key is given.
	 */
	public static function end_create_cache($key = null) {
		if (null === $key) {
			end(self::$held_locks);
			$key = key(self::$held_locks);
		} else {
			$key = md5(wp_normalize_path((string) $key));
		}
		if (null === $key || !isset(self::$held_locks[$key])) {
			return false;
		}
		$lock = self::$held_locks[$key];
		unset(self::$held_locks[$key]);
		if (true === $lock) {
			global $wpdb;
			$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::db_lock_name($key)));
		} elseif (is_resource($lock)) {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
		return true;
	}

	/**
	 * A non-blocking flock() on a file under the cache folder's locks/ directory. Returns the
	 * handle, or false when the folder is not writable or the lock is taken.
	 */
	private static function get_file_lock($key) {
		$locks_dir = flash_cache_get_cache_root() . 'locks/';
		if (!is_dir($locks_dir) && !@mkdir($locks_dir, 0777, true) && !is_dir($locks_dir)) {
			return false;
		}
		$handle = @fopen($locks_dir . $key . '.lock', 'c');
		if (false === $handle) {
			return false;
		}
		if (!flock($handle, LOCK_EX | LOCK_NB)) {
			fclose($handle);
			return false;
		}
		return $handle;
	}

	/**
	 * A MySQL named lock: atomic, released with the connection, and independent of the
	 * transaction isolation level.
	 */
	private static function get_db_lock($key) {
		global $wpdb;
		return '1' === (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::db_lock_name($key))) ? true : false;
	}

	private static function db_lock_name($key) {
		global $wpdb;
		return 'flash_cache_' . md5($wpdb->prefix . $key);
	}

	/**
	 * Writes to the PHP error log only when FLASH_CACHE_DEBUG is true, so a production request
	 * costs nothing and no log file sits in a web-readable folder.
	 */
	public static function debug($message) {
		if (!defined('FLASH_CACHE_DEBUG') || !FLASH_CACHE_DEBUG) {
			return;
		}
		if (is_array($message) || is_object($message)) {
			$message = print_r($message, true);
		}
		$request_uri = isset($_SERVER['REQUEST_URI']) ? sanitize_url(wp_unslash($_SERVER['REQUEST_URI'])) : '';
		error_log('Flash Cache [' . getmypid() . '] ' . $request_uri . ' ' . $message);
	}

	/**
	 * Static function cache_response_html
	 * @access public
	 * @return String $response with source code of a html object
	 * @since 1.0.0
	 */
	/**
	 * Adds the refresh script to a cached HTML page. The browser compares the generation time
	 * with the pattern's minimum TTL and calls the server only once the page has expired.
	 * onload_cache() reads pattern_minimum, current_query and flash_cache_optional_post_id
	 * back from this markup, so their "name = value;" form must stay as it is.
	 */
	public static function cache_response_html($response, $url_to_cache) {
		// PHP mode hands expired pages to WordPress itself (cache.tpl).
		if ('php' === self::$cache_type || flash_cache_get_advanced_settings()['refresh_mode'] === 'cron') {
			return $response;
		}
		$p			 = base64_encode(self::$url_to_cache);
		$refresh_url = admin_url('admin-post.php?action=onload_flash_cache&p=' . rawurlencode($p) . '&token=' . hash('sha256', $p . wp_salt('nonce')));

		$script = '<script>(function () {
var flash_cache_generated = ' . time() . ';
var pattern_minimum = ' . absint(self::$pattern['ttl_minimum'] ?? 0) . ';
var current_query = "' . base64_encode(wp_json_encode(self::$current_query)) . '";
var flash_cache_optional_post_id = ' . absint(self::$optional_post_id) . ';
if (Date.now() / 1000 - flash_cache_generated < pattern_minimum) { return; }
window.addEventListener("load", function () { var s = document.createElement("script"); s.async = true; s.src = ' . wp_json_encode($refresh_url) . '; document.body.appendChild(s); });
})();</script>';
		return str_replace('</body>', $script . '</body>', $response);
	}

	/**
	 * A stored page sends no cookies, and anti-spam and other protections expect the ones WordPress
	 * sends with its responses. A page with a form that posts asks WordPress for them when a
	 * visitor starts filling it.
	 */
	public static function form_session_script($html) {
		if (!flash_cache_assets::is_html_document($html) || !preg_match('#<form\b[^>]*\smethod\s*=\s*["\']?post\b#i', $html)) {
			return $html;
		}
		// Cookies belong to a host: the request goes to the one the page is on, or nowhere.
		if (wp_parse_url(home_url(), PHP_URL_HOST) !== wp_parse_url(admin_url(), PHP_URL_HOST) || !apply_filters('flash_cache_form_session', true, $html)) {
			return $html;
		}
		$url	= wp_parse_url(admin_url('admin-ajax.php'), PHP_URL_PATH) . '?action=flash_cache_form_session';
		$script = '<script>(function () {
function start(event) {
var field = event.target, form = field && field.form;
if (!form || /^(button|submit|reset|image)$/i.test(field.type) || String(form.getAttribute("method")).toLowerCase() !== "post") { return; }
document.removeEventListener("focusin", start, true);
fetch(' . wp_json_encode($url) . ', {credentials: "same-origin", cache: "no-store"});
}
document.addEventListener("focusin", start, true);
})();</script>';
		$end = strripos($html, '</body>');
		return false === $end ? $html : substr_replace($html, $script, $end, 0);
	}

	/** Answers the request of form_session_script(): the cookies travel with any response. */
	public static function form_session() {
		nocache_headers();
		status_header(204);
		exit;
	}

	public static function create_cache_html() {
		if (is_null(self::$origin_url)) {
			self::$origin_url = get_site_url(null, '/');
		}
		self::$origin_url = flash_cache_sanitize_origin_url(self::$origin_url);

		$cache_dir	 = flash_cache_get_cache_root();
		$server_name = flash_cache_get_server_name();
		$path		 = flash_cache_url_to_path(self::$url_to_cache);
		$cache_path = trailingslashit($cache_dir . $server_name . '/' . $path);
		if (!file_exists($cache_path)) {
			@mkdir($cache_path, 0777, true);
		}

		// Another request is building this page; it will write the same content.
		if (!self::start_create_cache($cache_path)) {
			return false;
		}
		$response = flash_cache_get_content(self::$url_to_cache);
		if (!empty($response['response'])) {
			self::debug('Creating HTML cache file path:' . $path . ' - URL:' . self::$url_to_cache);
			self::write_html_cache($cache_path, apply_filters('flash_cache_response_html', $response['response'], self::$url_to_cache));
		}
		self::end_create_cache($cache_path);
	}

	/**
	 * Writes a page as static HTML, or in PHP mode when an extension needs PHP to serve it
	 * (flash_cache_page_needs_php), so one page can leave HTML mode without changing its pattern.
	 */
	public static function write_html_cache($cache_path, $html) {
		if (apply_filters('flash_cache_page_needs_php', false, $html)) {
			// The server rules prefer a static copy, so none stays behind.
			flash_cache_delete_file($cache_path . 'index-cache.html');
			flash_cache_delete_file($cache_path . 'index-cache.html.gz');
			return self::write_php_cache($cache_path, $html, 'text/html; charset=UTF-8', self::request_key(array()));
		}
		flash_cache_write_file($cache_path . 'index-cache.html', $html);
		if (self::writes_gzip_copy()) {
			flash_cache_write_file($cache_path . 'index-cache.html.gz', gzencode($html));
		}
		flash_cache_dependencies::record(self::$url_to_cache);
	}

	/**
	 * OpenLiteSpeed serves a .gz file without its Content-Encoding and reads .htaccess changes
	 * only on restart, so it gets no .gz copy: a gzip rule still loaded falls through to the plain file.
	 */
	public static function writes_gzip_copy() {
		return !flash_cache_enviroment::is_openlitespeed();
	}

	public static function create_cache_php() {
		if (is_null(self::$origin_url)) {
			self::$origin_url = get_site_url(null, '/');
		}
		self::$origin_url = flash_cache_sanitize_origin_url(self::$origin_url);
		$cache_dir		  = flash_cache_get_cache_root();

		$path		= flash_cache_url_to_path(self::$url_to_cache);
		$cache_path = trailingslashit($cache_dir . flash_cache_get_server_name() . '/' . $path);

		if (!file_exists($cache_path)) {
			@mkdir($cache_path, 0777, true);
		}
		if (!self::start_create_cache($cache_path)) {
			return false;
		}

		self::debug('Creating PHP cache file path:' . $path . ' - URL:' . self::$url_to_cache);
		$response = flash_cache_get_content_to_php(self::$url_to_cache);
		if (!empty($response['response'])) {
			self::write_php_cache($cache_path, apply_filters('flash_cache_response_html', $response['response'], self::$url_to_cache), $response['content_type']);
		}
		self::end_create_cache($cache_path);
	}

	/**
	 * The generated index-cache.php. Every value is written as a PHP literal, never as raw text.
	 */
	public static function php_cache_template() {
		$cache_template = apply_filters('flash_cache_template_file', FLASH_CACHE_PLUGIN_DIR . 'includes/cache.tpl', flash_cache_get_advanced_settings());
		return strtr((string) file_get_contents($cache_template), array(
			'{home_path}'	=> var_export((string) flash_cache_get_home_path(), true),
			'{url_path}'	=> var_export((string) self::$url_to_cache, true),
			'{cache_control}' => var_export(flash_cache_page_cache_control((array) self::$current_query), true),
			'{minimum_ttl}' => (string) absint(apply_filters('flash_cache_php_minimum_ttl', self::$pattern['ttl_minimum'])),
			'{maximum_ttl}' => (string) absint(self::$pattern['ttl_maximum']),
		));
	}

	private static function is_tracking_name($name) {
		return (bool) preg_match('/^(utm_[a-z]+|fbclid|gclid|gclsrc|dclid|msclkid|mc_cid|mc_eid|_ga|_gl)$/i', (string) $name);
	}

	/**
	 * The query string as the URL rules read it: tracking parameters go last, so a text such as
	 * "?s=" decides alike for every address that shares a cache key.
	 */
	private static function rules_query($query) {
		$own  = array();
		$tags = array();
		foreach (explode('&', (string) $query) as $pair) {
			$name = explode('=', $pair, 2);
			if (self::is_tracking_name(urldecode($name[0]))) {
				$tags[] = $pair;
			} else {
				$own[] = $pair;
			}
		}
		return implode('&', array_merge($own, $tags));
	}

	/**
	 * Cache key of a request in PHP mode: the query string without tracking parameters, in a
	 * stable order. includes/cache.tpl computes the same key; both must change together.
	 */
	public static function request_key(array $query) {
		foreach (array_keys($query) as $name) {
			if (self::is_tracking_name($name)) {
				unset($query[$name]);
			}
		}
		ksort($query);
		return hash('sha256', http_build_query($query));
	}

	/**
	 * Writes the PHP-mode files of one page: index-cache.php once, and the response of this
	 * request under requests/. A page keeps at most flash_cache_max_request_files variants.
	 * $key defaults to this request's query string.
	 */
	public static function write_php_cache($cache_path, $html, $content_type, $key = null) {
		global $wp_query;
		if (is_search() && (empty($wp_query) || $wp_query->post_count == 0)) {
			return false;
		}

		$template_file = $cache_path . 'index-cache.php';
		// An extension asks for a new file when this page needs a shorter time to live than a stored one has.
		if (!file_exists($template_file) || apply_filters('flash_cache_php_template_outdated', false, $template_file)) {
			flash_cache_write_file($template_file, self::php_cache_template());
			if (function_exists('opcache_invalidate')) {
				@opcache_invalidate($template_file, true);
			}
		}

		$requests_path = $cache_path . 'requests/';
		if (!file_exists($requests_path)) {
			@mkdir($requests_path, 0777, true);
		}
		$key		  = $key ?? (defined('FLASH_CACHE_NOT_USE_THIS_REQUEST') ? self::request_key(array()) : self::request_key(wp_unslash($_GET)));
		$request_file = $requests_path . $key . '.html';
		if (!file_exists($request_file)) {
			$max_files = (int) apply_filters('flash_cache_max_request_files', 100, $cache_path);
			$existing  = glob($requests_path . '*.html');
			if (is_array($existing) && count($existing) >= $max_files) {
				return false;
			}
		}

		/**
		 * Lets an extension serve this response through a handler: 'handler' is the PHP code of
		 * requests/<key>.php, which index-cache.php includes instead of sending the stored HTML.
		 */
		$response	  = apply_filters('flash_cache_php_response', array('html' => $html, 'handler' => ''), $requests_path . $key);
		$html		  = (string) $response['html'];
		$handler_file = $requests_path . $key . '.php';
		if ('' !== (string) $response['handler']) {
			flash_cache_write_file($handler_file, $response['handler']);
			if (function_exists('opcache_invalidate')) {
				@opcache_invalidate($handler_file, true);
			}
		} elseif (is_file($handler_file)) {
			flash_cache_delete_file($handler_file);
		}

		flash_cache_write_file($request_file, $html);
		flash_cache_write_file($requests_path . $key . '.header', $content_type);
		flash_cache_dependencies::record(self::$url_to_cache);
		return true;
	}

	public static function process_cache_from_query($current_query, $opcional_url = '') {

		$current_url	   = '';
		$advanced_settings = flash_cache_get_advanced_settings();

		self::$cache_type = 'html';
		$create_cache	  = false;
		$patterns		  = flash_cache_patterns::get_all();
		$is_post		  = false;
		$post			  = null;

		// A rebuild names its post in $optional_post_id (one process may rebuild many); a visit uses the queried post.
		// A post's comments feed is not the post: it is stored under its own URL.
		if (($current_query['is_single'] || $current_query['is_page']) && !$current_query['is_feed']) {
			$post = self::$optional_post_id ? get_post(self::$optional_post_id) : get_post();
			if ($post) {
				self::$optional_post_id = $post->ID;
			}
			$is_post = true;
		}


		if (!empty($opcional_url)) {
			$current_url = $opcional_url;
		}

		if ($is_post && empty($current_url) && $post) {
			$current_url = get_permalink($post->ID);
		}

		// A visit is matched on the address the visitor asked for, query string included.
		$match_url = $current_url;
		if (self::$template_redirect && !empty($_SERVER['QUERY_STRING'])) {
			$match_url .= '?' . self::rules_query(wp_unslash($_SERVER['QUERY_STRING']));
		}

		$kind = flash_cache_patterns::page_kind($current_query);
		foreach ($patterns as $pattern) {
			if (flash_cache_patterns::applies($pattern, $kind, $post ? $post->post_type : '', $match_url)) {
				$create_cache	  = true;
				self::$cache_type = $pattern['cache_type'];
				break;
			}
		}

		// The first pattern that applies decides, and "Don't cache" stops here.
		if ($create_cache && self::$cache_type === 'none') {
			$create_cache = false;
		}

		// A visit stores nothing the page itself asked not to keep, nor a page built for one visitor.
		if ($create_cache && self::$template_redirect) {
			$reason = '' !== self::$skip_store ? self::$skip_store : self::nocache_reason();
			if ('' !== $reason) {
				self::note_nocache($match_url, $reason);
				$create_cache = false;
			}
		}

		// A static HTML copy is served for the bare URL, so it must come from a request without a
		// query string (tracking parameters aside); PHP mode keeps one copy per query instead.
		if ($create_cache && self::$cache_type === 'html' && self::$template_redirect && self::request_key(wp_unslash($_GET)) !== self::request_key(array())) {
			$create_cache = false;
		}

		if ($create_cache) {

			if (self::$template_redirect && flash_cache_dependencies::enabled()) {
				flash_cache_dependencies::start();
			}
			self::$current_query = $current_query;
			self::$url_to_cache	 = $current_url;
			self::$pattern		 = $pattern;

			$process_type = $advanced_settings['process_type'];
			if (!empty(self::$force_process_type)) {
				$process_type = self::$force_process_type;
			}

			if ($create_cache) {

				if ($process_type == 'ob_with_curl_request') {

					ob_start(array(__CLASS__, 'ob_callback'));
				} else {
					if (self::$cache_type == 'html') {
						self::create_cache_html();
					} else {
						self::create_cache_php();
					}
				}
			}
		}
	}

	/**
	 * Why a response must not be stored, from what the page itself asks: the DONOTCACHEPAGE
	 * constant, a Cache-Control of no-store, no-cache or private, or a cookie named in "Skip visitors
	 * with cookies". '' when it can be stored or when "Respect no-cache requests" is off. Only cookies
	 * of that list count: one that every page sets must not switch the cache off.
	 */
	public static function signal_in($cache_control, array $cookie_names) {
		$advanced_settings = flash_cache_get_advanced_settings();
		if (empty($advanced_settings['honor_nocache'])) {
			return '';
		}
		if (preg_match('/(?:^|[\s,])(no-store|no-cache|private)(?=$|[\s,=;])/i', (string) $cache_control, $found)) {
			return 'Cache-Control: ' . strtolower($found[1]);
		}
		foreach ($cookie_names as $name) {
			foreach ($advanced_settings['dont_cache_cookie'] as $listed) {
				if ('' !== $name && '' !== $listed && false !== strpos($name, $listed)) {
					return 'Set-Cookie: ' . $name;
				}
			}
		}
		return '';
	}

	/** The signal of the response this request is sending. */
	public static function nocache_reason() {
		if (empty(flash_cache_get_advanced_settings()['honor_nocache'])) {
			return '';
		}
		if (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) {
			return 'DONOTCACHEPAGE';
		}
		$control = '';
		$cookies = array();
		foreach (headers_list() as $line) {
			$pos = strpos($line, ':');
			if (false === $pos) {
				continue;
			}
			$name  = strtolower(substr($line, 0, $pos));
			$value = trim(substr($line, $pos + 1));
			if ('cache-control' === $name) {
				$control .= ',' . $value;
			} elseif ('set-cookie' === $name) {
				$cookies[] = trim(substr($value, 0, (int) strpos($value, '=')));
			}
		}
		return self::signal_in($control, $cookies);
	}

	/**
	 * DONOTCACHEPAGE lives in the process that renders the page, so the plugin's own request
	 * sends its reason in a header.
	 */
	public static function send_nocache_report($buffer) {
		$reason = self::nocache_reason();
		if ('' !== $reason && !headers_sent()) {
			header('X-Flash-Cache-Nocache: ' . $reason);
		}
		return $buffer;
	}

	/** Removes the stored response of an address that asks not to be cached. */
	public static function drop_copy($url) {
		$parts = explode('?', (string) $url, 2);
		$query = array();
		if (isset($parts[1])) {
			parse_str($parts[1], $query);
		}
		$path  = trailingslashit(flash_cache_get_cache_root() . flash_cache_get_server_name() . '/' . flash_cache_url_to_path($parts[0]));
		$key   = self::request_key($query);
		$names = array('requests/' . $key . '.html', 'requests/' . $key . '.header', 'requests/' . $key . '.php');
		if (self::request_key(array()) === $key) {
			array_push($names, 'index-cache.html', 'index-cache.html.gz');
		}
		foreach ($names as $name) {
			if (is_file($path . $name)) {
				flash_cache_delete_file($path . $name);
			}
		}
	}

	/**
	 * Remembers the last pages that asked not to be cached, for the settings screen. It writes only
	 * when a page or its reason is new, so a busy page costs nothing after the first visit.
	 */
	public static function note_nocache($url, $reason) {
		$path = (string) wp_parse_url((string) $url, PHP_URL_PATH);
		$seen = get_option(self::NOCACHE_SEEN, array());
		if (!is_array($seen)) {
			$seen = array();
		}
		if (isset($seen[$path]) && $seen[$path]['reason'] === $reason) {
			return;
		}
		unset($seen[$path]);
		$seen[$path] = array('reason' => $reason, 'time' => time());
		update_option(self::NOCACHE_SEEN, array_slice($seen, -10, null, true), false);
	}

	public static function process_patterns() {

		if (isset($_COOKIE["flash_cache"]) || isset($_COOKIE["flash_cache_backend"])) {
			// The plugin's own request for a page tells the process that stores it whether the page
			// asks not to be cached, which codes it asked for and which posts it shows.
			if (isset($_COOKIE["flash_cache"])) {
				ob_start(array(__CLASS__, 'send_nocache_report'));
				flash_cache_codes::report();
				if (flash_cache_dependencies::enabled()) {
					flash_cache_dependencies::report();
				}
			}
			return true;
		}
		if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', array('GET', 'HEAD'), true)) {
			return true;
		}
		if (isset($_GET['preview'])) {
			return true;
		}

		$general_settings  = flash_cache_get_general_settings();
		$advanced_settings = flash_cache_get_advanced_settings();
		if (!$general_settings['activate']) {
			return true;
		}
		if (is_user_logged_in()) {
			return true;
		}
		reset($_COOKIE);
		foreach ($_COOKIE as $cookie => $val) {
			foreach ($advanced_settings['dont_cache_cookie'] as $key) {
				if (strpos($cookie, $key) !== FALSE) {
					return true;
				}
			}
		}

		// A page built for a visitor with one of these cookies may hold their own content: it is served, never stored.
		self::$skip_store = '';
		if (!empty($advanced_settings['personal_cookie'])) {
			foreach ($_COOKIE as $cookie => $val) {
				foreach ($advanced_settings['personal_cookie'] as $key) {
					if ('' !== $key && strpos($cookie, $key) !== false) {
						self::$skip_store = 'Cookie: ' . $cookie;
						break 2;
					}
				}
			}
		}

		// A post's embed card, its later pages and its comment pages have their own addresses: only the post itself is stored under the post's path.
		if (is_embed() || (int) get_query_var('page') > 1 || '' !== (string) get_query_var('cpage')) {
			return true;
		}

		self::$template_redirect = true;
		$default_query			 = flash_cache_default_query();
		$current_query			 = array();
		if (is_search()) {
			$current_query['is_search'] = 1;
		}
		if (is_page()) {
			$current_query['is_page'] = 1;
		}
		if (is_archive()) {
			$current_query['is_archive'] = 1;
		}
		if (is_tag()) {
			$current_query['is_tag'] = 1;
		}
		if (is_single()) {
			$current_query['is_single'] = 1;
		}
		if (is_category()) {
			$current_query['is_category'] = 1;
		}
		if (is_front_page()) {
			$current_query['is_front_page'] = 1;
		}
		if (is_home()) {
			$current_query['is_home'] = 1;
		}
		if (is_author()) {
			$current_query['is_author'] = 1;
		}
		if (is_feed()) {
			$current_query['is_feed'] = 1;
		}

		self::debug(array('Processing a new pattern from template_redirect' => $current_query));
		$current_query = wp_parse_args($current_query, $default_query);

		self::process_cache_from_query($current_query, flash_cache_get_current_url());
	}

	public static function onload_cache() {
		nocache_headers();
		header('Content-Type: application/javascript; charset=UTF-8');
		if (empty($_GET['p'])) {
			exit;
		}
		if (empty($_GET['token'])) {
			exit;
		}
		if (is_null(self::$origin_url)) {
			self::$origin_url = get_site_url(null, '/');
		}

		$p	   = sanitize_text_field($_GET['p']);
		$token = sanitize_text_field($_GET['token']);

		$checksum = hash('sha256', $p . wp_salt('nonce'));
		// Validates token is valid
		if ($checksum != $token) {
			exit;
		}

		$url = base64_decode($p);
		$url = sanitize_url($url);

		if (filter_var($url, FILTER_VALIDATE_URL) === FALSE) {
			exit;
		}

		$url_parse	  = parse_url($url);
		$origin_parse = parse_url(self::$origin_url);
		if ($url_parse['host'] != $origin_parse['host']) {
			exit;
		}

		do_action('onload_cache_file', $url);
		$advanced_settings = flash_cache_get_advanced_settings();
		$cache_dir		   = flash_cache_get_cache_root();
		$path			   = flash_cache_url_to_path($url);
		$cache_path		   = trailingslashit($cache_dir . flash_cache_get_server_name() . '/' . $path);
		$cache_file		   = $cache_path . 'index-cache.html';
		if (file_exists($cache_file)) {
			$cache_response = file_get_contents($cache_file);
		} else {
			exit;
		}

		$minimum_ttl = flash_cache_get_var_javascript('pattern_minimum', $cache_response);

		if (!is_numeric($minimum_ttl)) {
			exit;
		}
		if (time() - filemtime($cache_file) < (int) $minimum_ttl) {
			exit;
		} else {
			if (!self::claim_refresh($url, min(300, max(30, (int) $minimum_ttl)))) {
				exit;
			}
			if (function_exists('fastcgi_finish_request')) {
				fastcgi_finish_request();
			}

			$opcional_url			  = $url;
			$current_query			  = flash_cache_get_var_javascript('current_query', $cache_response);
			$current_query			  = json_decode(base64_decode($current_query), true);
			self::debug(array('Processing a new pattern from onload_cache' => $current_query));
			self::$force_process_type = 'curl';
			self::$optional_post_id	  = flash_cache_get_var_javascript('flash_cache_optional_post_id', $cache_response);
			self::process_cache_from_query($current_query, $opcional_url);
		}
	}

	/**
	 * One refresh per page at a time: the first request inserts the claim row with INSERT
	 * IGNORE (add_option() upserts, so it cannot arbitrate), later ones give up until the
	 * claim is $window seconds old.
	 */
	public static function claim_refresh($url, $window) {
		global $wpdb;
		$name = 'flash_cache_refresh_' . md5($url);
		if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, time())) === 1) {
			return true;
		}
		$claimed_at = (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
		if (time() - $claimed_at < $window) {
			return false;
		}
		$taken = $wpdb->update($wpdb->options, array('option_value' => time()), array('option_name' => $name, 'option_value' => $claimed_at));
		wp_cache_delete($name, 'options');
		return $taken === 1;
	}

	public static function ob_callback($buffer) {
		if (self::$template_redirect) {
			$use_curl = false;
		} else {
			$use_curl = true;
		}
		self::create_cache_from_ob($buffer, $use_curl);
		return $buffer;
	}

	/**
	 * Static function create_cache_from_ob
	 * @access public
	 * @return void
	 * @since 1.0.0
	 */
	public static function create_cache_from_ob($buffer, $use_curl) {
		self::$current_buffer .= $buffer;
		$new_cache			  = true;
		if (!preg_match(apply_filters('flash_cache_end_of_tags', '/(<\/html>|<\/rss>|<\/feed>|<\/urlset|<\?xml)/i'), self::$current_buffer)) {
			// No closing html tag. Not caching.
			$new_cache = false;
		}

		if (strpos($_SERVER['REQUEST_URI'], 'robots.txt') !== false) {
			$new_cache = false;
		}
		// Error pages, redirects and other non-200 responses are never stored.
		$status = http_response_code();
		if (false !== $status && 200 !== $status) {
			$new_cache = false;
		}
		// Neither is a page that, by now, has asked not to be cached.
		if ($new_cache && '' !== ($reason = self::nocache_reason())) {
			self::note_nocache(self::$url_to_cache, $reason);
			$new_cache = false;
		}

		if ($new_cache) {

			if (self::$cache_type == 'html') {
				self::create_cache_ob_html(self::$current_buffer, $use_curl);
			} else {
				self::create_cache_ob_php(self::$current_buffer, $use_curl);
			}
		}
	}

	/**
	 * Static function create_cache_file_html
	 * @access public
	 * @return void
	 * @since 1.0.0
	 */
	public static function create_cache_ob_html($response, $use_curl) {
		if (is_null(self::$origin_url)) {
			self::$origin_url = get_site_url(null, '/');
		}
		$path		= self::get_path(self::$optional_post_id);
		$cache_path = trailingslashit(flash_cache_get_cache_root() . flash_cache_get_server_name() . '/' . $path);
		if (file_exists($cache_path . 'index-cache.html') && (!self::writes_gzip_copy() || file_exists($cache_path . 'index-cache.html.gz'))) {
			return false;
		}
		if (!file_exists($cache_path)) {
			@mkdir($cache_path, 0777, true);
		}
		if (!self::start_create_cache($cache_path)) {
			return false;
		}

		if ($use_curl) {
			$response = flash_cache_get_content(self::$url_to_cache);
			$response = $response['response'] ?? '';
		}
		if (!empty($response)) {
			self::debug('Creating OB HTML cache file path:' . $path . ' - URL:' . self::$url_to_cache);
			self::write_html_cache($cache_path, apply_filters('flash_cache_response_html', $response, self::$url_to_cache));
		}
		self::end_create_cache($cache_path);
	}

	public static function create_cache_ob_php($response, $use_curl) {
		if (is_null(self::$origin_url)) {
			self::$origin_url = get_site_url(null, '/');
		}
		self::$origin_url = flash_cache_sanitize_origin_url(self::$origin_url);
		$path			  = self::get_path(self::$optional_post_id);
		$cache_path		  = trailingslashit(flash_cache_get_cache_root() . flash_cache_get_server_name() . '/' . $path);

		if (!file_exists($cache_path)) {
			@mkdir($cache_path, 0777, true);
		}
		if (!self::start_create_cache($cache_path)) {
			return false;
		}

		self::debug('Creating OB PHP cache file path:' . $path . ' - URL:' . self::$url_to_cache);
		if ($use_curl) {
			$response = flash_cache_get_content(self::$url_to_cache);
			$response = $response['response'] ?? '';
		}

		$content_type = 'text/html; charset=UTF-8';
		foreach (headers_list() as $header) {
			if (stripos($header, 'Content-Type:') === 0) {
				$content_type = trim(substr($header, strlen('Content-Type:')));
				break;
			}
		}
		if (!empty($response)) {
			self::write_php_cache($cache_path, apply_filters('flash_cache_response_html', $response, self::$url_to_cache), $content_type);
		}
		self::end_create_cache($cache_path);
	}

	/**
	 * The cache folder of the page being cached, relative to the host folder: the post's
	 * permalink when a post is given, the URL being cached otherwise.
	 */
	public static function get_path($post_id = 0, $process_type = 'ob_with_curl_request') {
		if ($post_id != 0) {
			return flash_cache_url_to_path(get_permalink($post_id));
		}
		if (self::$url_to_cache !== '') {
			return flash_cache_url_to_path(self::$url_to_cache);
		}
		return flash_cache_url_to_path(isset($_SERVER['REQUEST_URI']) ? sanitize_url(wp_unslash($_SERVER['REQUEST_URI'])) : '/');
	}
}

flash_cache_process::hooks();
