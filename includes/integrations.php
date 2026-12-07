<?php

/**
 * @package         etruel\Flash Cache
 * @subpackage      Integrations
 * @author          Esteban Truelsegaard
 */
// Exit if accessed directly
if (!defined('ABSPATH'))
	exit;

/**
 * Recommended settings for other plugins, such as online stores. Each file of includes/integrations/
 * describes one plugin, and flash_cache_integrations lets other code add its own with the same keys,
 * all optional but the first two:
 *
 *   'label'   => 'My Plugin',
 *   'active'  => defined('MY_PLUGIN_VERSION'),
 *   'options' => array('honor_nocache', 'refresh_dependents'), // Advanced options it needs on.
 *   'preset'  => callable returning any of: 'pages' (IDs), 'shortcodes' and 'blocks' (published pages
 *                that use them), 'queries' (texts of addresses), 'cookies' (visitors who carry them
 *                get the live site), 'personal' (pages built for visitors who carry them are not
 *                stored). Everything in the first four goes to a "Don't cache" pattern, first in the list.
 *   'hooks'   => callable run on every request while the plugin is active, such as to tell which
 *                changes refresh pages (add the actions inside flash_cache_watch_dependencies).
 *
 * A preset is offered by an admin notice and restored from its own screen. A front-end visit only
 * loads the files and runs 'hooks'.
 */
class flash_cache_integrations {

	const OPTION = 'flash_cache_integrations';
	const FILES	 = 'flash_cache_integration_files';

	public static function hooks() {
		add_filter('flash_cache_default_advanced_options', array(__CLASS__, 'default_options'));
		// Before flash_cache_dependencies registers its own hooks.
		add_action('init', array(__CLASS__, 'run_hooks'), 5);
		if (!is_admin()) {
			return;
		}
		add_action('admin_menu', array(__CLASS__, 'admin_menu'), 20);
		add_action('admin_notices', array(__CLASS__, 'notice'));
		add_filter('flash_cache_menu_after_general', array(__CLASS__, 'menu_link'), 20, 2);
		add_action('admin_post_flash_cache_integrations_apply', array(__CLASS__, 'handle_apply'));
		add_action('admin_post_flash_cache_integrations_dismiss', array(__CLASS__, 'handle_dismiss'));
		add_action('admin_post_flash_cache_integrations_remove', array(__CLASS__, 'handle_remove'));
	}

	/** Names of the files in includes/integrations/. The folder is read in the admin and once per version. */
	private static function files() {
		$stored = get_option(self::FILES, array());
		if (!is_admin() && isset($stored['version']) && FLASH_CACHE_VERSION === $stored['version']) {
			return (array) $stored['ids'];
		}
		$ids = array();
		foreach ((array) glob(FLASH_CACHE_PLUGIN_DIR . 'includes/integrations/*.php') as $file) {
			$ids[] = basename($file, '.php');
		}
		$now = array('version' => FLASH_CACHE_VERSION, 'ids' => $ids);
		if ($stored !== $now) {
			update_option(self::FILES, $now);
		}
		return $ids;
	}

	private static function bundled() {
		static $bundled = null;
		if (null === $bundled) {
			$bundled = array();
			foreach (self::files() as $id) {
				$file = FLASH_CACHE_PLUGIN_DIR . 'includes/integrations/' . $id . '.php';
				if (is_file($file)) {
					$bundled[$id] = require $file;
				}
			}
		}
		return $bundled;
	}

	/** The integrations of the plugins that are active, id => definition. */
	public static function active() {
		static $found = null;
		if (null !== $found) {
			return $found;
		}
		$active = array();
		foreach ((array) apply_filters('flash_cache_integrations', self::bundled()) as $id => $integration) {
			if (!empty($integration['active'])) {
				$active[$id] = $integration;
			}
		}
		// Until "init" some plugin or its filter may still be on the way.
		if (did_action('init')) {
			$found = $active;
		}
		return $active;
	}

	/** The active ones that have settings to recommend. */
	public static function offered() {
		return array_filter(self::active(), static function ($integration) {
			return !empty($integration['preset']);
		});
	}

	public static function detected() {
		return (bool) self::offered();
	}

	public static function run_hooks() {
		foreach (self::active() as $integration) {
			if (!empty($integration['hooks'])) {
				call_user_func($integration['hooks']);
			}
		}
	}

	/** The Advanced options the active integrations need. */
	private static function needed_options() {
		$needed = array();
		foreach (self::active() as $integration) {
			$needed = array_merge($needed, (array) ($integration['options'] ?? array()));
		}
		return array_values(array_unique($needed));
	}

	/** Those options start on while their plugin is active. */
	public static function default_options($options) {
		foreach (self::needed_options() as $option) {
			$options[$option] = true;
		}
		return $options;
	}

	public static function state() {
		return wp_parse_args(get_option(self::OPTION, array()), array('applied' => array(), 'dismissed' => array(), 'pattern' => 0, 'options' => array()));
	}

	/* --------------------------------------------------------------- the recommended setup */

	/**
	 * What one integration recommends, with 'urls': the addresses and query texts for the pattern.
	 * Only admin code calls this: it reads pages from the database.
	 */
	public static function preset($id) {
		$preset  = array('pages' => array(), 'shortcodes' => array(), 'blocks' => array(), 'queries' => array(), 'cookies' => array(), 'personal' => array());
		$offered = self::offered();
		if (isset($offered[$id])) {
			$preset = array_merge($preset, (array) call_user_func($offered[$id]['preset']));
		}
		$preset = apply_filters('flash_cache_integration_preset', $preset, $id);
		$ids	= array_map('intval', (array) $preset['pages']);
		$ids	= array_merge($ids, self::pages_with($preset['shortcodes'], $preset['blocks']));
		$urls	= array();
		foreach (array_unique($ids) as $post_id) {
			$path = self::path_of($post_id);
			if ('' !== $path) {
				$urls[] = $path;
			}
		}
		$preset['urls'] = array_values(array_unique(array_merge($urls, array_map('strval', (array) $preset['queries']))));
		return $preset;
	}

	/** The address of a published page as a path, or '' for the home page or a page that is not published. */
	private static function path_of($post_id) {
		if ($post_id <= 0 || 'publish' !== get_post_status($post_id)) {
			return '';
		}
		$path = (string) wp_parse_url(get_permalink($post_id), PHP_URL_PATH);
		$home = trailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH));
		return (strlen($path) > 1 && trailingslashit($path) !== $home) ? trailingslashit($path) : '';
	}

	/** Published pages whose content has one of the shortcodes or blocks, for accounts built with them. */
	private static function pages_with(array $shortcodes, array $blocks) {
		global $wpdb;
		$like = array();
		foreach ($shortcodes as $shortcode) {
			$like[] = $wpdb->prepare('post_content LIKE %s', '%[' . $wpdb->esc_like($shortcode) . '%');
		}
		foreach ($blocks as $block) {
			$like[] = $wpdb->prepare('post_content LIKE %s', '%<!-- wp:' . $wpdb->esc_like($block) . '%');
		}
		if (!$like) {
			return array();
		}
		return array_map('intval', $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('page', 'post') AND (" . implode(' OR ', $like) . ') LIMIT 100'));
	}

	/**
	 * Applies the recommended setup of every active integration. Run again, what an earlier run added
	 * is removed first, so a page that moved or a name that changed is corrected. Names and lines the
	 * lists already held before are never recorded, so they are never removed; only $reset drops the
	 * lines added to the pattern and the other changes made to it.
	 */
	public static function apply($reset = false) {
		$state	   = self::state();
		$settings  = flash_cache_get_advanced_settings(true);
		$providers = self::offered();
		$recorded  = array();
		foreach ($state['applied'] as $applied) {
			$recorded = array_merge($recorded, (array) $applied['urls']);
		}
		$own = $reset ? array() : array_diff(self::pattern_lines((int) $state['pattern']), $recorded);
		// A plugin that is gone takes what it added with it, and is offered again if it returns.
		foreach (array_diff_key($state['applied'], $providers) as $id => $applied) {
			$settings['dont_cache_cookie'] = array_values(array_diff((array) $settings['dont_cache_cookie'], $applied['cookies']));
			$settings['personal_cookie']   = array_values(array_diff((array) $settings['personal_cookie'], $applied['personal']));
			unset($state['applied'][$id]);
		}
		$lines = array();
		foreach ($providers as $id => $provider) {
			$preset = self::preset($id);
			$before = $state['applied'][$id] ?? array('cookies' => array(), 'personal' => array());
			$settings['dont_cache_cookie'] = array_values(array_diff((array) $settings['dont_cache_cookie'], $before['cookies']));
			$settings['personal_cookie']   = array_values(array_diff((array) $settings['personal_cookie'], $before['personal']));
			$added = array('cookies' => array(), 'personal' => array());
			foreach (array('cookies' => 'dont_cache_cookie', 'personal' => 'personal_cookie') as $key => $option) {
				foreach ($preset[$key] as $name) {
					if (!in_array($name, $settings[$option], true)) {
						$settings[$option][] = $name;
						$added[$key][]		 = $name;
					}
				}
			}
			$lines					= array_merge($lines, $preset['urls']);
			$state['applied'][$id]	= array('time' => time(), 'cookies' => $added['cookies'], 'personal' => $added['personal'], 'urls' => $preset['urls']);
			unset($state['dismissed'][$id]);
		}
		foreach (self::needed_options() as $option) {
			if (empty($settings[$option])) {
				$settings[$option]	= true;
				$state['options'][] = $option;
			}
		}
		$state['options'] = array_values(array_unique($state['options']));
		$lines			  = array_values(array_unique(array_merge($lines, $own)));
		$state['pattern'] = self::save_pattern($lines, (int) $state['pattern'], $reset);
		update_option('flash_cache_advanced_settings', $settings);
		update_option(self::OPTION, $state);
		flash_cache_dependencies::create_tables();
		self::refresh();
	}

	/** Takes out everything apply() added and the pattern, whichever plugins are still active. */
	public static function remove() {
		$state	  = self::state();
		$settings = flash_cache_get_advanced_settings(true);
		foreach ($state['applied'] as $applied) {
			$settings['dont_cache_cookie'] = array_values(array_diff((array) $settings['dont_cache_cookie'], $applied['cookies']));
			$settings['personal_cookie']   = array_values(array_diff((array) $settings['personal_cookie'], $applied['personal']));
		}
		// The options turned on by apply() go off again unless an active plugin still needs them.
		foreach (array_diff($state['options'], self::needed_options()) as $option) {
			$settings[$option] = false;
		}
		if ($state['pattern'] && 'flash_cache_patterns' === get_post_type($state['pattern'])) {
			wp_delete_post($state['pattern'], true);
		}
		update_option('flash_cache_advanced_settings', $settings);
		delete_option(self::OPTION);
		self::refresh();
	}

	private static function refresh() {
		flash_cache_patterns::flush();
		flash_cache_get_advanced_settings(true);
		flash_cache_update_htaccess();
		flash_cache_purge_all();
	}

	private static function has_pattern($pattern_id) {
		return $pattern_id && 'flash_cache_patterns' === get_post_type($pattern_id) && 'publish' === get_post_status($pattern_id);
	}

	private static function pattern_lines($pattern_id) {
		if (!self::has_pattern($pattern_id)) {
			return array();
		}
		return array_filter(array_map('trim', explode("\n", (string) get_post_meta($pattern_id, 'url_must_contain', true))), 'strlen');
	}

	/**
	 * The "Don't cache" pattern placed before every other one, with the addresses in "any of these"
	 * mode. It is a normal pattern: the user can see it, edit it and drag it, and an existing one only
	 * gets its addresses updated unless $reset.
	 */
	private static function save_pattern(array $lines, $pattern_id, $reset) {
		global $wpdb;
		$exists = self::has_pattern($pattern_id);
		if ($exists && !$reset) {
			update_post_meta($pattern_id, 'url_must_contain', wp_slash(implode("\n", $lines)));
			update_post_meta($pattern_id, 'url_must_mode', 'any');
			return (int) $pattern_id;
		}
		if (!$exists) {
			$first = (int) $wpdb->get_var($wpdb->prepare("SELECT MIN(menu_order) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'", 'flash_cache_patterns'));
			// The pattern's own save handler reads the form; this one is written from data.
			remove_action('save_post', array('flash_cache_patterns', 'save'), 99);
			$pattern_id = wp_insert_post(array(
				'post_title'  => __('Integrations: never cached', 'flash-cache'),
				'post_status' => 'publish',
				'post_type'	  => 'flash_cache_patterns',
				'menu_order'  => min(0, $first) - 1,
			));
			add_action('save_post', array('flash_cache_patterns', 'save'), 99, 2);
		}
		$fields = flash_cache_patterns::default_fields_array();
		$fields['cache_type']					 = 'none';
		$fields['url_must_contain']				 = implode("\n", $lines);
		$fields['url_must_mode']				 = 'any';
		$fields['url_not_contain']				 = '';
		$fields['update_on_comment']			 = 0;
		$fields['create_cache_on_insert_update'] = 0;
		$fields['update_home_on_insert_post']	 = 0;
		$fields['update_categories_on_post']	 = 0;
		$fields = apply_filters('flash_cache_patterns_fields_clean', $fields);
		foreach ($fields as $field => $value) {
			update_post_meta($pattern_id, $field, wp_slash($value));
		}
		return (int) $pattern_id;
	}

	/* ------------------------------------------------------------------------- the notice */

	public static function notice() {
		if (!current_user_can('manage_options')) {
			return;
		}
		$screen = get_current_screen();
		if (!$screen || !(in_array($screen->id, array('dashboard', 'plugins'), true) || false !== strpos($screen->id, 'flash'))) {
			return;
		}
		$state	   = self::state();
		$providers = self::offered();
		$labels	   = array();
		foreach ($providers as $id => $provider) {
			if (!isset($state['applied'][$id]) && !isset($state['dismissed'][$id])) {
				$labels[] = $provider['label'];
			}
		}
		if ($labels) {
			$apply	 = wp_nonce_url(admin_url('admin-post.php?action=flash_cache_integrations_apply'), 'flash_cache_integrations_apply');
			$dismiss = wp_nonce_url(admin_url('admin-post.php?action=flash_cache_integrations_dismiss'), 'flash_cache_integrations_dismiss');
			echo '<div class="notice notice-info"><p><strong>' . esc_html(sprintf(__('Flash Cache found %s.', 'flash-cache'), implode(', ', $labels))) . '</strong> '
			. esc_html__('Keep personal pages, such as carts, checkouts, accounts and referral links, out of the cache, send visitors with a cart to the live site and stop storing pages that ask not to be cached, while the rest of the site stays cached.', 'flash-cache') . '</p>'
			. '<p style="display:flex;flex-wrap:wrap;align-items:center;gap:12px"><a class="button button-primary" href="' . esc_url($apply) . '">' . esc_html__('Apply recommended settings', 'flash-cache') . '</a> '
			. '<a class="button" href="' . esc_url(admin_url('admin.php?page=flash_cache_integrations')) . '">' . esc_html__('Review first', 'flash-cache') . '</a> '
			. '<a class="button-link" href="' . esc_url($dismiss) . '">' . esc_html__('Not now', 'flash-cache') . '</a></p></div>';
			return;
		}
		$gone = array_diff_key($state['applied'], $providers);
		if ($gone && !$providers) {
			$remove = wp_nonce_url(admin_url('admin-post.php?action=flash_cache_integrations_remove'), 'flash_cache_integrations_remove');
			echo '<div class="notice notice-info"><p>' . esc_html__('The plugin Flash Cache was set up for is no longer active.', 'flash-cache') . ' '
			. '<a class="button" href="' . esc_url($remove) . '">' . esc_html__('Remove its settings', 'flash-cache') . '</a></p></div>';
		}
	}

	public static function handle_apply() {
		flash_cache_verify_admin_request('flash_cache_integrations_apply');
		self::apply(!empty($_GET['reset']));
		flash_cache_notices::add(__('Recommended settings applied. The cache was emptied and fills again as visitors arrive.', 'flash-cache'));
		wp_safe_redirect(admin_url('admin.php?page=flash_cache_integrations'));
		exit;
	}

	public static function handle_dismiss() {
		flash_cache_verify_admin_request('flash_cache_integrations_dismiss');
		$state = self::state();
		foreach (self::offered() as $id => $provider) {
			$state['dismissed'][$id] = time();
		}
		update_option(self::OPTION, $state);
		flash_cache_redirect_back(admin_url('admin.php?page=flash_cache_setting'));
	}

	public static function handle_remove() {
		flash_cache_verify_admin_request('flash_cache_integrations_remove');
		self::remove();
		flash_cache_notices::add(__('The integration settings were removed.', 'flash-cache'));
		wp_safe_redirect(admin_url('admin.php?page=flash_cache_setting'));
		exit;
	}

	/* -------------------------------------------------------------------------- the screen */

	public static function admin_menu() {
		if (self::detected() || self::state()['applied']) {
			add_submenu_page('flash_cache_setting', __('Integrations', 'flash-cache'), __('Integrations', 'flash-cache'), 'manage_options', 'flash_cache_integrations', array(__CLASS__, 'page'), 1);
		}
	}

	public static function menu_link($html, $icons) {
		if (!self::detected() && !self::state()['applied']) {
			return $html;
		}
		$screen = get_current_screen();
		$active = $screen && 'flash-cache_page_flash_cache_integrations' === $screen->id ? ' active' : '';
		$icon	= '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M20.5 11H19V7a2 2 0 0 0-2-2h-4V3.5a2.5 2.5 0 0 0-5 0V5H4a2 2 0 0 0-2 2v3.8h1.5a2.7 2.7 0 0 1 0 5.4H2V20a2 2 0 0 0 2 2h3.8v-1.5a2.7 2.7 0 0 1 5.4 0V22H17a2 2 0 0 0 2-2v-4h1.5a2.5 2.5 0 0 0 0-5z"/></svg>';
		return $html . '<a class="wpm_menu_link' . $active . '" href="admin.php?page=flash_cache_integrations"><span class="wpm_link_icon">' . $icon . '</span> <span class="wpm_link_text">' . esc_html__('Integrations', 'flash-cache') . '</span></a>';
	}

	public static function page() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('You are not allowed to do this.', 'flash-cache'));
		}
		$state	   = self::state();
		$providers = self::offered();
		$settings  = flash_cache_get_advanced_settings(true);
		$apply	   = wp_nonce_url(admin_url('admin-post.php?action=flash_cache_integrations_apply'), 'flash_cache_integrations_apply');
		$remove	   = wp_nonce_url(admin_url('admin-post.php?action=flash_cache_integrations_remove'), 'flash_cache_integrations_remove');
		// A store not set up yet is added to what is there; resetting is offered once all of them are.
		$reset	   = $state['applied'] && !array_diff_key($providers, $state['applied']);

		$buttons = '';
		if ($providers) {
			$href	  = $reset ? wp_nonce_url(admin_url('admin-post.php?action=flash_cache_integrations_apply&reset=1'), 'flash_cache_integrations_apply') : $apply;
			$buttons .= '<a class="button button-primary" href="' . esc_url($href) . '">' . esc_html($reset ? __('Reset to recommended', 'flash-cache') : __('Apply recommended settings', 'flash-cache')) . '</a>';
			if ($state['applied']) {
				$buttons .= '<a class="button" href="' . esc_url($remove) . '">' . esc_html__('Remove these settings', 'flash-cache') . '</a>';
			}
		}

		echo '<div class="wrap wpm_container show_menu"><div class="flash-wrap-notices"></div>' . flash_cache_get_header(__('Integrations', 'flash-cache')) . '<div class="postbox">';
		flash_cache_settings::get_changes_httacess();
		echo '<div class="wpm_flex">';
		echo flash_cache_get_menus();
		echo '<div class="wpm_main"><form onsubmit="return false"><div class="wpm_head"><div class="wpm_buttons">' . $buttons . '</div></div><table class="form-table">';

		echo '<tr valign="top" class="wrap-row"><th scope="row">' . esc_html__('Detected', 'flash-cache') . '</th><td>';
		if (!$providers) {
			echo '<p>' . esc_html__('No supported plugin is active.', 'flash-cache') . '</p>';
		}
		$stale = false;
		foreach ($providers as $id => $provider) {
			$applied = $state['applied'][$id] ?? null;
			echo '<p><strong>' . esc_html($provider['label']) . '</strong> — ';
			if ($applied) {
				echo esc_html(sprintf(__('recommended settings applied on %s', 'flash-cache'), wp_date(get_option('date_format'), $applied['time'])));
				$preset = self::preset($id);
				$stale	= $stale || array_diff($preset['urls'], (array) $applied['urls']) || array_diff((array) $applied['urls'], $preset['urls']);
			} else {
				echo esc_html__('recommended settings not applied', 'flash-cache');
			}
			echo '</p>';
		}
		echo '<p class="description">' . esc_html__('Personal pages, such as carts, checkouts and accounts, change from one visitor to the next, so they must never be stored. Everything else, such as your shop, products and categories, stays cached.', 'flash-cache') . '</p>';
		if ($stale) {
			echo '<p><strong>' . esc_html__('A page changed since these settings were applied.', 'flash-cache') . '</strong> <a href="' . esc_url($apply) . '">' . esc_html__('Update the addresses', 'flash-cache') . '</a></p>';
		}
		echo '</td></tr>';

		if ($state['applied']) {
			$urls = array();
			foreach ($state['applied'] as $applied) {
				$urls = array_merge($urls, (array) $applied['urls']);
			}
			echo '<tr valign="top" class="wrap-row"><th scope="row">' . esc_html__('Never cached', 'flash-cache') . '</th><td>';
			foreach (array_unique($urls) as $url) {
				echo '<code>' . esc_html($url) . '</code> ';
			}
			if ($state['pattern'] && 'flash_cache_patterns' === get_post_type($state['pattern'])) {
				echo '<p class="description">' . sprintf(esc_html__('They live in the pattern “%s”, first in the list. You can edit it like any other pattern.', 'flash-cache'), '<a href="' . esc_url(get_edit_post_link($state['pattern'])) . '">' . esc_html(get_the_title($state['pattern'])) . '</a>') . ' ' . esc_html__('Lines you add to it stay until you use “Reset to recommended”.', 'flash-cache') . '</p>';
			}
			echo '</td></tr>';
		}

		echo '<tr valign="top" class="wrap-row"><th scope="row">' . esc_html__('Visitors sent to the live site', 'flash-cache') . '</th><td>';
		foreach ((array) $settings['dont_cache_cookie'] as $name) {
			echo '<code>' . esc_html($name) . '</code> ';
		}
		echo '<p class="description">' . esc_html__('A visitor with one of these cookies, such as a cart, always gets the live page. Edit the list in Advanced options.', 'flash-cache') . '</p></td></tr>';

		echo '<tr valign="top" class="wrap-row"><th scope="row">' . esc_html__('Respect no-cache requests', 'flash-cache') . '</th><td>';
		echo !empty($settings['honor_nocache']) ? esc_html__('On: pages that ask not to be cached are not stored.', 'flash-cache') : esc_html__('Off.', 'flash-cache');
		echo ' <a href="' . esc_url(admin_url('admin.php?page=flash_cache_advanced_setting')) . '">' . esc_html__('Change in Advanced options', 'flash-cache') . '</a></td></tr>';

		echo '<tr valign="top" class="wrap-row"><th scope="row">' . esc_html__('Is your plugin not here?', 'flash-cache') . '</th><td>';
		echo '<p>' . esc_html__('Ask its developer to add Flash Cache support: a few lines with the flash_cache_integrations filter describe the pages and cookies of their plugin.', 'flash-cache') . ' <a href="' . esc_url('https://wordpress.org/plugins/flash-cache/#faq') . '" target="_blank" rel="noopener">' . esc_html__('Developer guide', 'flash-cache') . '</a></p>';
		echo '<p class="description">' . esc_html__('If that is not possible, tell us which plugin you use and which of its pages or cookies are personal, and we will look at adding it.', 'flash-cache') . ' <a href="' . esc_url(defined('FLASH_CACHE_PRO_VERSION') ? 'https://etruel.com/my-account/support/' : 'https://wordpress.org/support/plugin/flash-cache/') . '" target="_blank" rel="noopener">' . esc_html__('Ask us', 'flash-cache') . '</a></p></td></tr>';

		echo '</table><div class="wpm_footer">' . flash_cache_get_menus_social_footer() . '<div class="wpm_buttons">' . $buttons . '</div></div></form></div></div></div></div>';
	}
}

flash_cache_integrations::hooks();
