<?php

/**
 * @package         etruel\Flash Cache
 * @subpackage 	    Expiring codes
 * @author          Esteban Truelsegaard
 */
// Exit if accessed directly
if (!defined('ABSPATH'))
	exit;

/**
 * WordPress security codes (nonces) printed for visitors who are not logged in last 12 to 24
 * hours, so a page cached longer may stop working. They are noted while a page is generated, and
 * "Cache updates" names the plugin or theme behind each. Nothing runs on a cache hit.
 */
class flash_cache_codes {

	const OPTION	  = 'flash_cache_codes';
	const HEADER	  = 'X-Flash-Cache-Codes';
	const MAX_OWNERS  = 30;
	const MAX_ACTIONS = 20;

	/** Codes asked for by this request, or by the one that rendered the page: action => owner. */
	private static $created = array();

	/** Codes printed in the last page generated: action => code. */
	private static $page = array();

	public static function hooks() {
		add_filter('nonce_user_logged_out', array(__CLASS__, 'note'), PHP_INT_MAX, 2);
		// Before the scripts are combined, and after extensions set apart what is not stored (priority 0).
		add_filter('flash_cache_response_html', array(__CLASS__, 'scan'), 1, 2);
		add_action('deactivated_plugin', array(__CLASS__, 'forget'));
		add_action('switch_theme', array(__CLASS__, 'forget'));
		add_filter('flash_cache_expiring_codes', array(__CLASS__, 'without_edd_tokens'), 10, 2);
	}

	/** WordPress runs this filter each time it makes a code for a visitor who is not logged in. */
	public static function note($uid, $action) {
		$action = (string) $action;
		if (!isset(self::$created[$action])) {
			$known					= self::known();
			self::$created[$action] = $known[$action] ?? self::caller();
		}
		return $uid;
	}

	/** The first plugin or theme file in the call stack: 'plugin:<folder>', 'theme:<folder>' or 'wordpress'. */
	private static function caller() {
		$themes = trailingslashit(wp_normalize_path(get_theme_root()));
		$core	= wp_normalize_path(ABSPATH . WPINC) . '/';
		foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
			$file = isset($frame['file']) ? wp_normalize_path($frame['file']) : '';
			if ('' === $file || __FILE__ === $frame['file'] || str_starts_with($file, $core)) {
				continue;
			}
			if (str_starts_with($file, $themes)) {
				return 'theme:' . strtok(substr($file, strlen($themes)), '/');
			}
			// plugin_basename() shortens only paths inside the plugin folders, linked ones included.
			$relative = plugin_basename($file);
			if ($relative !== trim($file, '/')) {
				return 'plugin:' . strtok($relative, '/');
			}
		}
		return 'wordpress';
	}

	/** The code a visitor with no user and no session gets for an action right now, as wp_create_nonce() makes it. */
	public static function current($action) {
		return substr(wp_hash(wp_nonce_tick($action) . '|' . $action . '|0|', 'nonce'), -12, 10);
	}

	/** The codes printed in a page: action => code. */
	public static function find($html) {
		// Codes visitors do not depend on: WooCommerce renews its own while the page is open, and
		// nothing checks the one Cookie Notice prints.
		$ignored = (array) apply_filters('flash_cache_ignored_codes', array('wc_store_api', 'cn_save_cases'));
		$found	 = array();
		foreach (array_keys(self::$created + self::known()) as $action) {
			$action = (string) $action;
			if (in_array($action, $ignored, true)) {
				continue;
			}
			$code = self::current($action);
			if (false !== strpos($html, $code)) {
				$found[$action] = $code;
			}
		}
		/** Lets an extension leave out codes a page does not depend on. */
		return $found ? (array) apply_filters('flash_cache_expiring_codes', $found, $html) : $found;
	}

	/**
	 * Easy Digital Downloads also signs its buy buttons with a token that does not expire, so they
	 * work without the code. Its "Buy Now" buttons do need it.
	 */
	public static function without_edd_tokens($found, $html) {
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
	}

	public static function scan($html, $url_to_cache = '') {
		self::$page = array();
		if (!flash_cache_assets::is_html_document($html)) {
			return $html;
		}
		self::$page = self::find($html);
		if (!self::$page) {
			return $html;
		}
		self::remember(self::$page, (string) $url_to_cache);
		/** Lets an extension act on a page that prints expiring codes (action => code). */
		return apply_filters('flash_cache_expiring_codes_html', $html, self::$page, $url_to_cache);
	}

	/** The codes of the page being stored: action => code. */
	public static function page_codes() {
		return self::$page;
	}

	private static function stored() {
		$list = get_option(self::OPTION, array());
		return is_array($list) ? $list : array();
	}

	/** Every remembered action: action => owner. */
	private static function known() {
		$actions = array();
		foreach (self::stored() as $owner => $entry) {
			foreach (array_keys((array) $entry['actions']) as $action) {
				$actions[$action] = $owner;
			}
		}
		return $actions;
	}

	/** Writes only a new code, or once a day to note that its owner is still printing one. */
	private static function remember(array $found, $url) {
		$list	 = self::stored();
		$known	 = self::known();
		$changed = false;
		foreach (array_keys($found) as $action) {
			$owner = self::$created[$action] ?? ($known[$action] ?? 'wordpress');
			if (!isset($list[$owner])) {
				if (count($list) >= self::MAX_OWNERS) {
					continue;
				}
				$list[$owner] = array('url' => $url, 'actions' => array(), 'seen' => 0);
			}
			if (!isset($list[$owner]['actions'][$action]) && count($list[$owner]['actions']) < self::MAX_ACTIONS) {
				$list[$owner]['actions'][$action] = 1;
				$changed						  = true;
			}
			if (time() - $list[$owner]['seen'] > DAY_IN_SECONDS) {
				$list[$owner]['url']  = $url;
				$list[$owner]['seen'] = time();
				$changed			  = true;
			}
		}
		if ($changed) {
			update_option(self::OPTION, $list, true);
		}
	}

	/** A plugin or theme that is gone is listed again only if its codes are still printed. */
	public static function forget() {
		delete_option(self::OPTION);
	}

	/* ------------------------------------------------- pages rendered by the plugin's own request */

	/** The process that stores such a page did not render it: tells it which codes were asked for. */
	public static function report() {
		ob_start(array(__CLASS__, 'send_report'));
	}

	public static function send_report($buffer) {
		if (self::$created && !headers_sent()) {
			// Kept short: servers refuse a response whose headers do not fit their buffer.
			$send = array();
			foreach (self::$created as $action => $owner) {
				if (strlen(wp_json_encode($send + array($action => $owner))) > 1000) {
					break;
				}
				$send[$action] = $owner;
			}
			header(self::HEADER . ': ' . wp_json_encode($send));
		}
		return $buffer;
	}

	public static function read_report($header) {
		foreach ((array) json_decode((string) $header, true) as $action => $owner) {
			if (is_string($owner) && '' !== $owner) {
				self::$created[(string) $action] = sanitize_text_field($owner);
			}
		}
	}

	/* ------------------------------------------------------------------------ Cache updates */

	private static function owner_name($owner) {
		list($type, $folder) = explode(':', $owner . ':');
		if ('theme' === $type) {
			$theme = wp_get_theme($folder);
			return $theme->exists() ? $theme->get('Name') : $folder;
		}
		if ('plugin' === $type) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			foreach (get_plugins() + get_mu_plugins() as $file => $data) {
				if (strtok($file, '/') === $folder) {
					return $data['Name'];
				}
			}
			return $folder;
		}
		return 'WordPress';
	}

	/** The row of "Cache updates", shown once a cached page printed such a code in the last month. */
	public static function row($values) {
		$list = array_filter(self::stored(), function ($entry) {
			return time() - (int) $entry['seen'] < MONTH_IN_SECONDS;
		});
		/** Extensions return their choices for these pages. */
		$choices = (string) apply_filters('flash_cache_expiring_codes_option', '', $values);
		$in_use	 = !empty($values['expiring_codes']) && 'leave' !== $values['expiring_codes'];
		if (!$list && !('' !== $choices && $in_use)) {
			return;
		}
		echo '<tr valign="top" class="wrap-row">
					<th scope="row"' . ('' !== $choices ? ' class="flash-cache-pro-option"' : '') . '>' . esc_html__('Expiring codes', 'flash-cache') . '</th>
					<td>';
		foreach ($list as $owner => $entry) {
			$path = (string) wp_parse_url($entry['url'], PHP_URL_PATH);
			echo '<p>' . sprintf(
					/* translators: 1: plugin or theme name, 2: link to a page */
					esc_html__('%1$s, seen on %2$s', 'flash-cache'),
					'<strong>' . esc_html(self::owner_name($owner)) . '</strong>',
					'<a href="' . esc_url($entry['url']) . '" target="_blank" rel="noopener">' . esc_html('' !== $path ? $path : $entry['url']) . '</a>'
			) . '</p>';
		}
		if (!$list) {
			echo '<p>' . esc_html__('No expiring codes in the pages cached lately.', 'flash-cache') . '</p>';
		}
		$help = apply_filters('flash_cache_expiring_codes_help_url', 'https://etruel.com/question/flash-cache-expiring-codes/');
		echo '<p class="description">' . esc_html__('These codes last 12 to 24 hours. A page cached longer may stop working.', 'flash-cache') . ' <a href="' . esc_url($help) . '" target="_blank" rel="noopener">' . esc_html__('How to avoid it', 'flash-cache') . '</a></p>';
		if ('' !== $choices) {
			echo $choices;
		} else {
			echo '<p class="description">' . esc_html__('Flash Cache PRO offers better ways to handle it.', 'flash-cache') . ' <span class="flash-cache-pro-badge">PRO</span></p>';
		}
		echo '</td>
				</tr>';
	}
}

flash_cache_codes::hooks();
