<?php

/**
 * Language URLs (/fr/ subdirectories or ?eurocross_lang=fr) and browser language detection.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Resolves and builds language-specific URLs.
 *
 * In directory mode the language prefix is removed from REQUEST_URI before
 * WordPress parses the request, so every existing permalink keeps working,
 * and home_url() adds the prefix back to generated links. Query mode keeps the
 * original ?eurocross_lang= behaviour.
 */
class EuroCross_AI_Language_Urls
{
    /**
     * Language codes the plugin can serve, used when no cached plan data exists yet.
     *
     * @var array<int,string>
     */
    const FALLBACK_CODES = [
        'en', 'fr', 'de', 'es', 'it', 'pt', 'nl', 'ar', 'zh', 'ja', 'sv', 'da', 'fi', 'pl', 'el',
        'cs', 'ro', 'hu', 'sk', 'bg', 'hr', 'sl', 'lt', 'lv', 'et', 'nb', 'tr', 'uk', 'ru', 'ko',
    ];

    /**
     * Language taken from the URL prefix of the current request.
     *
     * @var string
     */
    private static $path_locale = '';

    /**
     * REQUEST_URI before the language prefix was removed.
     *
     * @var string
     */
    private static $original_request_uri = '';

    /**
     * Register hooks. Must run before WordPress parses the request.
     *
     * @return void
     */
    public static function register()
    {
        self::detect_path_locale();

        add_filter('home_url', [__CLASS__, 'filter_home_url'], 20, 3);
        add_filter('redirect_canonical', [__CLASS__, 'filter_redirect_canonical'], 20, 2);
        add_action('template_redirect', [__CLASS__, 'redirect_legacy_and_source_urls'], 0);
        add_action('template_redirect', [__CLASS__, 'maybe_redirect_to_browser_language'], 1);
        add_action('template_redirect', [__CLASS__, 'sync_locale_cookie'], 2);
        add_filter('woocommerce_cart_fragment_name', [__CLASS__, 'language_specific_fragment_name']);
    }

    /**
     * WooCommerce keeps the header cart in the browser's sessionStorage. Give each language
     * its own copy so switching language never shows the mini-cart in the previous language.
     *
     * @param  string  $name  Storage key.
     * @return string
     */
    public static function language_specific_fragment_name($name)
    {
        $locale = eurocross_ai_get_current_locale();

        return $locale !== '' ? $name.'_'.$locale : $name;
    }

    /**
     * In directory mode, keep the cookie in step with the page language so cart and checkout AJAX match it.
     *
     * @return void
     */
    public static function sync_locale_cookie()
    {
        if (! self::is_directory_mode() || is_admin() || self::is_api_request() || ! self::is_get_request()) {
            return;
        }

        $current = eurocross_ai_get_current_locale();
        $cookie = isset($_COOKIE['eurocross_locale']) ? eurocross_ai_sanitize_language_code(sanitize_text_field(wp_unslash($_COOKIE['eurocross_locale']))) : '';

        if ($current !== '' && $current !== $cookie) {
            self::remember_locale($current);
        }
    }

    /**
     * Whether /fr/ style URLs are active. Requires pretty permalinks.
     *
     * @return bool
     */
    public static function is_directory_mode()
    {
        return eurocross_ai_get_option('eurocross_url_mode') === 'directory'
            && (string) get_option('permalink_structure') !== '';
    }

    /**
     * The language set by the URL prefix, or an empty string.
     *
     * @return string
     */
    public static function path_locale()
    {
        return self::$path_locale;
    }

    /**
     * Source (store) language code.
     *
     * @return string
     */
    public static function source_locale()
    {
        $locale = eurocross_ai_sanitize_language_code(eurocross_ai_get_option('eurocross_locale'));

        return $locale !== '' ? $locale : 'en';
    }

    /**
     * Language codes that may appear as a URL prefix.
     *
     * @return array<int,string>
     */
    public static function known_codes()
    {
        $codes = self::FALLBACK_CODES;
        $cached = get_transient('eurocross_language_payload');

        if (is_array($cached)) {
            foreach (['languages', 'all_languages'] as $key) {
                if (! empty($cached[$key]) && is_array($cached[$key])) {
                    foreach ($cached[$key] as $language) {
                        if (is_array($language) && isset($language['code'])) {
                            $codes[] = eurocross_ai_sanitize_language_code($language['code']);
                        }
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($codes)));
    }

    /**
     * Split a language prefix off a request path.
     *
     * @param  string  $path  Request path, without the query string.
     * @param  string  $home_path  Path of the home URL, e.g. '' or '/shop'.
     * @param  array<int,string>  $codes  Allowed language codes.
     * @return array{0:string,1:string} [language code or '', path without the prefix]
     */
    public static function split_language_path($path, $home_path, $codes)
    {
        $home_path = rtrim((string) $home_path, '/');
        $path = (string) $path;

        if ($home_path !== '' && strpos($path, $home_path.'/') !== 0 && $path !== $home_path) {
            return ['', $path];
        }

        $relative = (string) substr($path, strlen($home_path));
        if (! preg_match('#^/([a-z]{2,3}(?:-[a-z0-9]{2,8})?)(/.*)?$#i', $relative, $matches)) {
            return ['', $path];
        }

        $code = strtolower($matches[1]);
        if (! in_array($code, $codes, true)) {
            return ['', $path];
        }

        $rest = isset($matches[2]) && $matches[2] !== '' ? $matches[2] : '/';

        return [$code, $home_path.$rest];
    }

    /**
     * Add a language prefix to a URL that points inside the site.
     *
     * @param  string  $url  URL to change.
     * @param  string  $home_url  Unfiltered home URL.
     * @param  string  $lang  Language code to add.
     * @param  array<int,string>  $codes  Known language codes, used to avoid double prefixes.
     * @return string
     */
    public static function prefix_url($url, $home_url, $lang, $codes)
    {
        $url = (string) $url;
        $home_url = untrailingslashit((string) $home_url);
        $lang = strtolower((string) $lang);

        if ($lang === '' || $url === '') {
            return $url;
        }

        $url_without_scheme = preg_replace('#^https?:#i', '', $url);
        $home_without_scheme = preg_replace('#^https?:#i', '', $home_url);

        if (stripos((string) $url_without_scheme, (string) $home_without_scheme) !== 0) {
            return $url;
        }

        $base = substr($url, 0, strlen($url) - strlen((string) $url_without_scheme) + strlen((string) $home_without_scheme));
        $rest = (string) substr($url, strlen($base));

        if ($rest !== '' && ! in_array($rest[0], ['/', '?', '#'], true)) {
            return $url;
        }

        $path = (string) wp_parse_url('http://x'.($rest === '' ? '/' : $rest), PHP_URL_PATH);

        if (preg_match('#^/(wp-admin|wp-login\.php|wp-json|wp-content|wp-includes|xmlrpc\.php|wp-cron\.php)(/|$)#', $path)
            || preg_match('#\.[a-z0-9]{2,5}$#i', $path)) {
            return $url;
        }

        if (preg_match('#^/([a-z]{2,3}(?:-[a-z0-9]{2,8})?)(/|$)#i', $path, $matches) && in_array(strtolower($matches[1]), $codes, true)) {
            return $url;
        }

        if ($rest === '' || $rest[0] !== '/') {
            $rest = '/'.$rest;
        }

        return $base.'/'.$lang.$rest;
    }

    /**
     * Languages a browser asks for, most preferred first, as two/three-letter codes.
     *
     * @param  string  $header  Accept-Language header.
     * @return array<int,string>
     */
    public static function parse_accept_language($header)
    {
        $weighted = [];
        $position = 0;

        foreach (explode(',', (string) $header) as $part) {
            $pieces = explode(';', trim($part));
            $tag = strtolower(trim($pieces[0]));
            if ($tag === '' || $tag === '*') {
                continue;
            }

            $quality = 1.0;
            foreach (array_slice($pieces, 1) as $parameter) {
                $parameter = trim($parameter);
                if (strpos($parameter, 'q=') === 0) {
                    $quality = (float) substr($parameter, 2);
                }
            }

            if ($quality <= 0) {
                continue;
            }

            $primary = explode('-', $tag)[0];
            if ($primary === 'no' || $primary === 'nn') {
                $primary = 'nb';
            }

            if (! preg_match('/^[a-z]{2,3}$/', $primary)) {
                continue;
            }

            $weighted[] = [$primary, $quality, $position++];
        }

        usort($weighted, function ($a, $b) {
            if ($a[1] === $b[1]) {
                return $a[2] <=> $b[2];
            }

            return $a[1] < $b[1] ? 1 : -1;
        });

        return array_values(array_unique(array_column($weighted, 0)));
    }

    /**
     * Remove the language prefix from REQUEST_URI so WordPress resolves the normal page.
     *
     * @return void
     */
    private static function detect_path_locale()
    {
        if (is_admin() || ! self::is_directory_mode() || ! isset($_SERVER['REQUEST_URI'])) {
            return;
        }

        $request_uri = (string) wp_unslash($_SERVER['REQUEST_URI']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only the path prefix is inspected and removed.
        $query_position = strpos($request_uri, '?');
        $path = $query_position === false ? $request_uri : substr($request_uri, 0, $query_position);
        $query = $query_position === false ? '' : substr($request_uri, $query_position);

        $home_path = (string) wp_parse_url((string) get_option('home'), PHP_URL_PATH);
        [$code, $stripped_path] = self::split_language_path($path, $home_path, self::known_codes());

        if ($code === '') {
            return;
        }

        self::$path_locale = $code;
        self::$original_request_uri = $request_uri;
        $_SERVER['REQUEST_URI'] = $stripped_path.$query;
    }

    /**
     * Add the active language prefix to links generated with home_url().
     *
     * @param  string  $url  Generated URL.
     * @param  string  $path  Requested path.
     * @param  string|null  $scheme  URL scheme context.
     * @return string
     */
    public static function filter_home_url($url, $path = '', $scheme = null)
    {
        if (! self::is_directory_mode() || $scheme === 'rest' || is_admin() || wp_doing_ajax() || wp_doing_cron()) {
            return $url;
        }

        $current = eurocross_ai_get_current_locale();
        if ($current === '' || $current === self::source_locale()) {
            return $url;
        }

        // Relative URLs (home_url('/', 'relative'), used e.g. for WooCommerce AJAX) are compared with the home path only.
        $is_relative = $scheme === 'relative' || (strpos((string) $url, '/') === 0 && strpos((string) $url, '//') !== 0);
        $home = $is_relative
            ? untrailingslashit((string) wp_parse_url((string) get_option('home'), PHP_URL_PATH))
            : (string) get_option('home');

        return self::prefix_url($url, $home, $current, self::known_codes());
    }

    /**
     * Stop WordPress redirecting /fr/page/ to itself because REQUEST_URI no longer has the prefix.
     *
     * @param  string|false  $redirect_url  Canonical URL WordPress wants.
     * @param  string  $requested_url  URL WordPress believes was requested.
     * @return string|false
     */
    public static function filter_redirect_canonical($redirect_url, $requested_url)
    {
        if (self::$path_locale === '' || ! is_string($redirect_url)) {
            return $redirect_url;
        }

        $home = (string) get_option('home');
        $codes = self::known_codes();
        $requested_with_prefix = self::prefix_url($requested_url, $home, self::$path_locale, $codes);

        // Some canonical fixes (like adding a trailing slash) are built from the unprefixed REQUEST_URI.
        $redirect_url = self::prefix_url($redirect_url, $home, self::$path_locale, $codes);

        if ($redirect_url === $requested_with_prefix) {
            return false;
        }

        return $redirect_url;
    }

    /**
     * In directory mode, send old ?eurocross_lang= links and /{source}/ links to their clean URL.
     *
     * @return void
     */
    public static function redirect_legacy_and_source_urls()
    {
        if (! self::is_directory_mode() || is_admin() || self::is_api_request() || ! self::is_get_request()) {
            return;
        }

        $source = self::source_locale();
        $query_lang = isset($_GET['eurocross_lang']) ? eurocross_ai_sanitize_language_code(sanitize_text_field(wp_unslash($_GET['eurocross_lang']))) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public locale switch.

        if ($query_lang === '' && self::$path_locale !== $source) {
            return;
        }

        $target = $query_lang !== '' ? $query_lang : $source;
        $url = self::url_for_current_request($target);

        if ($url !== '') {
            wp_safe_redirect($url, 301);
            exit;
        }
    }

    /**
     * Send first-time visitors to the store language their browser prefers.
     *
     * @return void
     */
    public static function maybe_redirect_to_browser_language()
    {
        if (! eurocross_ai_is_enabled('eurocross_browser_redirect')
            || is_admin()
            || self::is_api_request()
            || ! self::is_get_request()
            || self::$path_locale !== ''
            || isset($_GET['eurocross_lang']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check.
            || isset($_COOKIE['eurocross_locale'])
            || is_preview()
            || is_customize_preview()
            || self::is_bot()
            || self::is_internal_referer()) {
            return;
        }

        $header = isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT_LANGUAGE'])) : '';
        $source = self::source_locale();
        $available = [];

        foreach (eurocross_ai_get_languages() as $language) {
            if (is_array($language) && isset($language['code'])) {
                $available[] = eurocross_ai_sanitize_language_code($language['code']);
            }
        }

        $preferred = '';
        foreach (self::parse_accept_language($header) as $code) {
            if ($code === $source) {
                break;
            }
            if (in_array($code, $available, true)) {
                $preferred = $code;
                break;
            }
        }

        self::remember_locale($preferred !== '' ? $preferred : $source);

        if ($preferred === '') {
            return;
        }

        $url = self::url_for_current_request($preferred);
        if ($url === '') {
            return;
        }

        nocache_headers();
        header('Vary: Accept-Language, Cookie');
        wp_safe_redirect($url, 302);
        exit;
    }

    /**
     * Current request URL in another language, using the active URL mode.
     *
     * @param  string  $lang  Language code.
     * @return string
     */
    public static function url_for_current_request($lang)
    {
        $lang = eurocross_ai_sanitize_language_code($lang);
        $source = self::source_locale();

        $host = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $request_uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
        $request_uri = preg_replace('#^https?://[^/]+#i', '', $request_uri);
        $url = (is_ssl() ? 'https' : 'http').'://'.$host.$request_uri;
        $url = remove_query_arg(['eurocross_lang', 'lang', 'eurocross_edit'], $url);

        if (! self::is_directory_mode()) {
            return ($lang !== '' && $lang !== $source) ? add_query_arg('eurocross_lang', $lang, $url) : $url;
        }

        if ($lang === '' || $lang === $source) {
            return $url;
        }

        return self::prefix_url($url, (string) get_option('home'), $lang, self::known_codes());
    }

    /**
     * Store the visitor's language so later requests (and AJAX) use it.
     *
     * @param  string  $lang  Language code.
     * @return void
     */
    public static function remember_locale($lang)
    {
        if ($lang === '' || headers_sent()) {
            return;
        }

        setcookie('eurocross_locale', $lang, time() + YEAR_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), false);
        $_COOKIE['eurocross_locale'] = $lang;
    }

    /**
     * Whether the request is an AJAX, REST or Woo AJAX call rather than a page view.
     *
     * @return bool
     */
    public static function is_api_request()
    {
        $request_uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only searched for fixed substrings.

        return wp_doing_ajax()
            || wp_doing_cron()
            || (defined('REST_REQUEST') && REST_REQUEST)
            || strpos($request_uri, '/wp-json/') !== false
            || isset($_GET['rest_route']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check.
            || isset($_GET['wc-ajax']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check.
    }

    /**
     * @return bool
     */
    private static function is_get_request()
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';

        return $method === 'GET' || $method === 'HEAD';
    }

    /**
     * Search engines must see every language at its own URL, so they are never redirected.
     *
     * @return bool
     */
    private static function is_bot()
    {
        $agent = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';

        return $agent === '' || (bool) preg_match('/bot|crawl|spider|slurp|facebookexternalhit|embedly|preview|lighthouse|pingdom|headless/i', $agent);
    }

    /**
     * A visitor clicking a link inside the store already chose where to go.
     *
     * @return bool
     */
    private static function is_internal_referer()
    {
        $referer = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '';
        if ($referer === '') {
            return false;
        }

        $referer_host = wp_parse_url($referer, PHP_URL_HOST);
        $home_host = wp_parse_url((string) get_option('home'), PHP_URL_HOST);

        return $referer_host && $home_host && strcasecmp((string) $referer_host, (string) $home_host) === 0;
    }
}
