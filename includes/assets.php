<?php

/**
 * @package         etruel\Flash Cache
 * @subpackage 	    Assets
 * @author          Esteban Truelsegaard
 */
// Exit if accessed directly
if (!defined('ABSPATH'))
	exit;

/**
 * Shared ground of the style and script optimizers: which documents they touch, where an asset
 * is read from, and where the combined files are written.
 */
class flash_cache_assets {

	public static function hooks() {
		// After every optimization and every script added to the page.
		add_filter('flash_cache_response_html', array(__CLASS__, 'neutral_page'), 200);
	}

	/**
	 * Only full HTML documents are optimized; feeds, sitemaps and fragments pass through.
	 */
	public static function is_html_document($html) {
		$start = ltrim(substr((string) $html, 0, 200));
		if (stripos($start, '<?xml') === 0 || stripos($start, '<rss') === 0 || stripos($start, '<feed') === 0) {
			return false;
		}
		return stripos($html, '<head') !== false && stripos($html, '</head>') !== false;
	}

	/**
	 * Replaces the parts no tag must be read from (HTML comments, including conditional ones,
	 * noscript and template blocks, and optionally scripts) with placeholders, so nothing
	 * inside them is optimized. unmask() puts them back.
	 */
	public static function mask($html, $mask_scripts = false) {
		$map	  = array();
		$patterns = array('#<!--.*?-->#s', '#<noscript\b.*?</noscript>#is', '#<template\b.*?</template>#is');
		if ($mask_scripts) {
			$patterns[] = '#<script\b.*?</script>#is';
		}
		foreach ($patterns as $pattern) {
			$html = preg_replace_callback($pattern, function ($match) use (&$map) {
				$key	   = "\x01FC" . count($map) . "\x01";
				$map[$key] = $match[0];
				return $key;
			}, $html);
		}
		return array($html, $map);
	}

	public static function unmask($html, $map) {
		return strtr($html, $map);
	}

	public static function get_attribute($tag, $name) {
		if (preg_match('/\s' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $match)) {
			return html_entity_decode($match[1] !== '' ? $match[1] : ($match[2] ?? '') . ($match[3] ?? ''), ENT_QUOTES);
		}
		return null;
	}

	public static function has_attribute($tag, $name) {
		return (bool) preg_match('/\s' . preg_quote($name, '/') . '(?:\s|=|>|\/)/i', $tag);
	}

	/**
	 * An absolute URL for a src or href found in the page.
	 */
	public static function absolute_url($url) {
		$url = trim((string) $url);
		if (str_starts_with($url, '//')) {
			return (is_ssl() ? 'https:' : 'http:') . $url;
		}
		if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
			return WP_Http::make_absolute_url($url, home_url('/'));
		}
		return $url;
	}

	public static function is_local_url($url) {
		return strtolower((string) wp_parse_url($url, PHP_URL_HOST)) === strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
	}

	/**
	 * The file on disk behind a URL of this site, or false. Only .css and .js files under one of
	 * the WordPress URL bases qualify, and a path with "." or ".." segments never does; symbolic
	 * links (a plugin folder linked from elsewhere) are followed as the web server would.
	 */
	public static function local_path($url) {
		if (!self::is_local_url($url)) {
			return false;
		}
		$path = (string) wp_parse_url($url, PHP_URL_PATH);
		if (!preg_match('/\.(css|js)$/i', $path)) {
			return false;
		}
		$bases = array(
			array(content_url('/'), WP_CONTENT_DIR . '/'),
			array(includes_url('/'), ABSPATH . WPINC . '/'),
			array(site_url('/'), ABSPATH),
			array(home_url('/'), flash_cache_get_home_path()),
		);
		foreach ($bases as $base) {
			$base_path = (string) wp_parse_url($base[0], PHP_URL_PATH);
			if ($base_path !== '' && str_starts_with($path, $base_path)) {
				$relative = rawurldecode(substr($path, strlen($base_path)));
				if (preg_match('#(^|/)\.\.?(/|$)#', $relative) || str_contains($relative, "\0")) {
					return false;
				}
				$file = wp_normalize_path($base[1] . $relative);
				return is_file($file) ? $file : false;
			}
		}
		return false;
	}

	/**
	 * The content of an asset and an id that changes when the content does. Local files are read
	 * from disk; other URLs over HTTP, with certificate checks, and only once per request.
	 */
	public static function read($url) {
		static $remote = array();
		$file = self::local_path($url);
		if (false !== $file) {
			$code = file_get_contents($file);
			return false === $code ? false : array('code' => $code, 'id' => $file . '@' . filemtime($file));
		}
		if (!isset($remote[$url])) {
			$response	  = wp_safe_remote_get($url, array('timeout' => 10));
			$remote[$url] = (!is_wp_error($response) && 200 === wp_remote_retrieve_response_code($response)) ? wp_remote_retrieve_body($response) : false;
		}
		return false === $remote[$url] ? false : array('code' => $remote[$url], 'id' => $url . '@' . md5($remote[$url]));
	}

	/**
	 * Relative url() references of a stylesheet made absolute, so the rules keep working once
	 * the code moves into a combined file.
	 */
	public static function absolutize_css_urls($css, $base_url) {
		return preg_replace_callback('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', function ($match) use ($base_url) {
			$reference = trim($match[2]);
			if (preg_match('#^(data:|[a-z][a-z0-9+.-]*:|//|\#)#i', $reference)) {
				return $match[0];
			}
			return 'url("' . WP_Http::make_absolute_url($reference, $base_url) . '")';
		}, $css);
	}

	public static function dir($type) {
		return flash_cache_get_cache_root() . 'assets/' . flash_cache_get_server_name() . '/' . $type . '/';
	}

	public static function url($file) {
		return str_replace(wp_normalize_path(flash_cache_get_home_path()), home_url('/'), wp_normalize_path($file));
	}

	/**
	 * Writes a combined file once: files are named after their sources, so an existing file
	 * already holds this content. $build runs only when the file has to be written.
	 */
	public static function write_once($type, array $source_ids, $extension, callable $build) {
		$dir  = self::dir($type);
		$file = $dir . md5(implode('|', $source_ids)) . '.' . $extension;
		if (!is_file($file)) {
			if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
				return false;
			}
			$content = (string) $build($file);
			$content = 'css' === $extension ? self::neutral_css($content) : self::neutral_js($content);
			if (!flash_cache_write_file($file, $content)) {
				return false;
			}
		}
		return $file;
	}

	/* ------------------------------------------------------------- one copy for both protocols */

	/**
	 * Whether stored files name this site's own resources without a protocol, so one copy serves
	 * HTTP and HTTPS visitors alike. With "Redirect HTTP to HTTPS" every visitor is on HTTPS.
	 */
	public static function scheme_neutral() {
		return (bool) apply_filters('flash_cache_scheme_neutral_urls', 'redirect_http_to_https' !== flash_cache_get_advanced_settings()['viewer_protocol_policy']);
	}

	/**
	 * Lookahead matching "//host" of this site, plain or escaped as in JSON ("\/\/host").
	 */
	private static function own_host_ahead() {
		static $ahead = null;
		if (null === $ahead) {
			$hosts = array();
			foreach (array(get_option('home'), get_option('siteurl')) as $url) {
				$host = (string) wp_parse_url($url, PHP_URL_HOST);
				$port = wp_parse_url($url, PHP_URL_PORT);
				if ('' !== $host) {
					$hosts[$host . ($port ? ':' . $port : '')] = preg_quote($host . ($port ? ':' . $port : ''), '#');
				}
			}
			$ahead = $hosts ? '(?=(?:\\\\?/){2}(?:' . implode('|', $hosts) . ')(?![a-z0-9.:_-]))' : '';
		}
		return $ahead;
	}

	/**
	 * url() and @import of this site's own files, without their protocol.
	 */
	public static function neutral_css($css) {
		$ahead = self::own_host_ahead();
		if ('' === $ahead || !self::scheme_neutral()) {
			return $css;
		}
		$result = preg_replace('#((?:url\(|@import)\s*(?:["\']|&quot;|&\#039;)?)https?:' . $ahead . '#i', '$1', $css);
		return null === $result ? $css : $result;
	}

	/**
	 * This site's own addresses inside scripts and their data. A site on HTTPS keeps them whole,
	 * on HTTPS; a site on HTTP names them without a protocol.
	 */
	public static function neutral_js($code) {
		$ahead = self::own_host_ahead();
		if ('' === $ahead || !self::scheme_neutral()) {
			return $code;
		}
		$https	= 'https' === wp_parse_url(get_option('home'), PHP_URL_SCHEME);
		$result = preg_replace('#(["\'`]|&quot;)' . ($https ? 'http:' : 'https?:') . $ahead . '#i', $https ? '$1https:' : '$1', $code);
		return null === $result ? $code : $result;
	}

	/**
	 * A piece of markup with its own styles, scripts, media and form targets without a protocol.
	 * Links, canonical, social and structured data keep their full addresses, as does any text.
	 */
	public static function neutral_markup($html) {
		if ('' === self::own_host_ahead() || !self::scheme_neutral()) {
			return $html;
		}
		// Possessive, so the size of a script never exhausts the regex engine.
		$parts = preg_split('#(<script\b[^>]*+>(?:[^<]++|<(?!/script\s*>))*+</script\s*>|<style\b[^>]*+>(?:[^<]++|<(?!/style\s*>))*+</style\s*>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
		if (false === $parts) {
			return $html;
		}
		foreach ($parts as $index => $part) {
			// Odd parts are the script and style elements.
			if ($index % 2 && preg_match('#^<(script|style)\b[^>]*+>#i', $part, $open)) {
				$close = strrpos($part, '</');
				$body  = substr($part, strlen($open[0]), $close - strlen($open[0]));
				if ('style' === strtolower($open[1])) {
					$body = self::neutral_css($body);
				} elseif (stripos($open[0], 'ld+json') === false) {
					$body = self::neutral_js($body);
				}
				$parts[$index] = self::neutral_tag($open[0]) . $body . substr($part, $close);
				continue;
			}
			$result		   = preg_replace_callback('#<[a-z](?:[^"\'>]++|"[^"]*+"|\'[^\']*+\')*+>#i', function ($match) {
				return self::neutral_tag($match[0]);
			}, $part);
			$parts[$index] = null === $result ? $part : $result;
		}
		return implode('', $parts);
	}

	/**
	 * The resource attributes of one opening tag.
	 */
	private static function neutral_tag($tag) {
		if (stripos($tag, '//') === false && stripos($tag, '\\/\\/') === false) {
			return $tag;
		}
		$name  = strtolower((string) strtok(substr($tag, 1), " \t\r\n/>"));
		$names = 'src|srcset|poster|action|formaction|data-[\w-]*?(?:src|bg|background|image|thumb|poster)[\w-]*';
		if ('object' === $name) {
			$names .= '|data';
		}
		if ('use' === $name || 'image' === $name || ('link' === $name && preg_match('#\srel\s*=\s*["\']?[^"\'>]*\b(?:stylesheet|preload|modulepreload|prefetch|preconnect|dns-prefetch|icon|apple-touch-icon|mask-icon|manifest)\b#i', $tag))) {
			$names .= '|href|xlink:href|imagesrcset';
		}
		$result = preg_replace_callback('#(\s(?:' . $names . ')\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s"\'>]+)#i', function ($match) {
			$value = preg_replace('#https?:' . self::own_host_ahead() . '#i', '', $match[2]);
			return $match[1] . (null === $value ? $match[2] : $value);
		}, $tag);
		$result = null === $result ? $tag : $result;
		return stripos($result, 'url(') === false ? $result : self::neutral_css($result);
	}

	/**
	 * The page about to be stored. Feeds, sitemaps and fragments keep their full addresses.
	 */
	public static function neutral_page($html) {
		return self::is_html_document($html) ? self::neutral_markup($html) : $html;
	}
}

flash_cache_assets::hooks();
