<?php

/**
 * Front-end translation editor for store managers.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Lets a store manager open any translated page with ?eurocross_edit=1, see
 * every string translated on it and replace the AI translation with their own.
 * Edits are stored per language in a non-autoloaded option and always win
 * over the AI translation and its cache.
 */
class EuroCross_AI_Visual_Editor
{
    const OPTION_PREFIX = 'eurocross_ai_overrides_';

    const MAX_OVERRIDES_PER_LANGUAGE = 3000;

    /**
     * Overrides loaded for this request, keyed by language.
     *
     * @var array<string,array<string,array<string,mixed>>>
     */
    private static $overrides = [];

    /**
     * Strings translated during this request while the editor is open.
     *
     * @var array<string,array<string,mixed>>
     */
    private static $recorded = [];

    /**
     * True while the editor builds its own labels, which stay in the admin's language.
     *
     * @var bool
     */
    private static $building_ui = false;

    /**
     * Whether the editor is currently building its own interface text.
     *
     * @return bool
     */
    public static function is_building_ui()
    {
        return self::$building_ui;
    }

    /**
     * Register hooks.
     *
     * @return void
     */
    public static function register()
    {
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets'], 20);
        add_action('wp_footer', [__CLASS__, 'render_panel'], 999);
        add_action('admin_bar_menu', [__CLASS__, 'add_admin_bar_link'], 90);
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
    }

    /**
     * Whether the current user may edit translations.
     *
     * @return bool
     */
    public static function current_user_can_edit()
    {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    /**
     * Whether the editor panel is open for this request.
     *
     * @return bool
     */
    public static function is_active()
    {
        static $active = null;

        if ($active !== null) {
            return $active;
        }

        if (is_admin() || ! isset($_GET['eurocross_edit']) || ! function_exists('wp_get_current_user') || ! is_user_logged_in()) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display switch, capability checked below.
            return false;
        }

        $active = self::current_user_can_edit();

        return $active;
    }

    /**
     * Key that identifies a source string within one language.
     *
     * @param  string  $text  Source text.
     * @param  string  $source  Source language.
     * @return string
     */
    public static function key_for($text, $source)
    {
        return md5($source.'|'.$text);
    }

    /**
     * The store owner's translation for a string, if one was saved.
     *
     * @param  string  $text  Source text.
     * @param  string  $source  Source language.
     * @param  string  $target  Target language.
     * @return string|null
     */
    public static function override_for($text, $source, $target)
    {
        $overrides = self::overrides($target);
        $key = self::key_for($text, $source);

        return isset($overrides[$key]['translation']) && is_string($overrides[$key]['translation'])
            ? $overrides[$key]['translation']
            : null;
    }

    /**
     * Remember a translated string so the editor can list it.
     *
     * @param  string  $text  Source text.
     * @param  string  $translated  Displayed translation.
     * @param  string  $source  Source language.
     * @param  string  $target  Target language.
     * @param  bool  $is_override  Whether the translation came from a saved edit.
     * @return void
     */
    public static function record($text, $translated, $source, $target, $is_override)
    {
        if (! self::is_active() || count(self::$recorded) >= 500) {
            return;
        }

        $key = self::key_for($text, $source);
        if (isset(self::$recorded[$key]) || trim(wp_strip_all_tags($text)) === '') {
            return;
        }

        self::$recorded[$key] = [
            'key' => $key,
            'source' => $text,
            'translation' => $translated,
            'sourceLocale' => $source,
            'locale' => $target,
            'edited' => $is_override,
            'html' => $text !== wp_strip_all_tags($text),
        ];
    }

    /**
     * Save, or with an empty translation remove, the store owner's translation.
     *
     * @param  string  $text  Source text.
     * @param  string  $translation  New translation.
     * @param  string  $source  Source language.
     * @param  string  $target  Target language.
     * @return true|WP_Error
     */
    public static function save_override($text, $translation, $source, $target)
    {
        $source = eurocross_ai_sanitize_language_code($source);
        $target = eurocross_ai_sanitize_language_code($target);

        if ($text === '' || $source === '' || $target === '' || $source === $target) {
            return new WP_Error('eurocross_invalid_override', __('Choose a translated page before editing.', 'eurocross-ai'), ['status' => 400]);
        }

        $overrides = self::overrides($target);
        $key = self::key_for($text, $source);

        if (trim($translation) === '') {
            unset($overrides[$key]);
        } else {
            if (! isset($overrides[$key]) && count($overrides) >= self::MAX_OVERRIDES_PER_LANGUAGE) {
                return new WP_Error('eurocross_override_limit', __('You have reached the maximum number of manual translations for this language.', 'eurocross-ai'), ['status' => 422]);
            }

            $overrides[$key] = [
                'source' => $text,
                'translation' => $text !== wp_strip_all_tags($text) ? wp_kses_post($translation) : sanitize_textarea_field($translation),
                'updated_at' => time(),
                'updated_by' => get_current_user_id(),
            ];
        }

        update_option(self::OPTION_PREFIX.$target, $overrides, false);
        self::$overrides[$target] = $overrides;

        return true;
    }

    /**
     * @param  string  $target  Language code.
     * @return array<string,array<string,mixed>>
     */
    private static function overrides($target)
    {
        $target = eurocross_ai_sanitize_language_code($target);
        if ($target === '') {
            return [];
        }

        if (! isset(self::$overrides[$target])) {
            $stored = get_option(self::OPTION_PREFIX.$target, []);
            self::$overrides[$target] = is_array($stored) ? $stored : [];
        }

        return self::$overrides[$target];
    }

    /**
     * Register the save route.
     *
     * @return void
     */
    public static function register_routes()
    {
        register_rest_route('eurocross/v1', '/overrides', [
            'methods' => 'POST',
            'callback' => [__CLASS__, 'rest_save_override'],
            'permission_callback' => function () {
                return self::current_user_can_edit()
                    ? true
                    : new WP_Error('eurocross_rest_forbidden', __('You are not allowed to edit translations.', 'eurocross-ai'), ['status' => 403]);
            },
            'args' => [
                'source_text' => ['required' => true, 'type' => 'string'],
                'translation' => ['required' => true, 'type' => 'string'],
                'source_locale' => ['required' => true, 'type' => 'string'],
                'locale' => ['required' => true, 'type' => 'string'],
            ],
        ]);
    }

    /**
     * REST callback: save one translation.
     *
     * @param  WP_REST_Request  $request  Request.
     * @return WP_REST_Response|WP_Error
     */
    public static function rest_save_override($request)
    {
        $text = (string) $request->get_param('source_text');
        $translation = (string) $request->get_param('translation');
        $source = (string) $request->get_param('source_locale');
        $target = (string) $request->get_param('locale');

        $result = self::save_override($text, $translation, $source, $target);
        if (is_wp_error($result)) {
            return $result;
        }

        $saved = self::override_for($text, eurocross_ai_sanitize_language_code($source), eurocross_ai_sanitize_language_code($target));

        return rest_ensure_response([
            'success' => true,
            'translation' => $saved,
            'edited' => $saved !== null,
            'message' => $saved !== null ? __('Translation saved.', 'eurocross-ai') : __('Your edit was removed. The AI translation is shown again.', 'eurocross-ai'),
        ]);
    }

    /**
     * Load the editor assets when the panel is open.
     *
     * @return void
     */
    public static function enqueue_assets()
    {
        if (! self::is_active()) {
            return;
        }

        self::$building_ui = true;
        wp_enqueue_style('eurocross-ai-visual-editor', EUROCROSS_AI_PLUGIN_URL.'assets/visual-editor.css', [], EUROCROSS_AI_VERSION);
        wp_enqueue_script('eurocross-ai-visual-editor', EUROCROSS_AI_PLUGIN_URL.'assets/visual-editor.js', [], EUROCROSS_AI_VERSION, true);
        wp_localize_script('eurocross-ai-visual-editor', 'EuroCrossEditor', [
            'restUrl' => esc_url_raw(rest_url('eurocross/v1/overrides')),
            'nonce' => wp_create_nonce('wp_rest'),
            'strings' => [
                'title' => __('Edit translations', 'eurocross-ai'),
                'search' => __('Search this page…', 'eurocross-ai'),
                'save' => __('Save', 'eurocross-ai'),
                'reset' => __('Use AI translation', 'eurocross-ai'),
                'saving' => __('Saving…', 'eurocross-ai'),
                'saved' => __('Saved', 'eurocross-ai'),
                'error' => __('Could not save. Please try again.', 'eurocross-ai'),
                'edited' => __('Edited', 'eurocross-ai'),
                'close' => __('Close editor', 'eurocross-ai'),
                'empty' => __('No translated text was found on this page. Switch to another language first.', 'eurocross-ai'),
                'reload' => __('Reload the page to see the change everywhere.', 'eurocross-ai'),
            ],
        ]);
        self::$building_ui = false;
    }

    /**
     * Print the strings translated on this page for the editor script.
     *
     * @return void
     */
    public static function render_panel()
    {
        if (! self::is_active()) {
            return;
        }

        $close_url = remove_query_arg('eurocross_edit');
        self::$building_ui = true;
        $label = esc_attr__('Edit translations', 'eurocross-ai');
        self::$building_ui = false;

        echo '<script type="application/json" id="eurocross-editor-data">'.wp_json_encode([
            'items' => array_values(self::$recorded),
            'closeUrl' => esc_url_raw($close_url),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).'</script>';
        echo '<div id="eurocross-editor" class="eurocross-editor" role="complementary" aria-label="'.$label.'"></div>';
    }

    /**
     * Add "Edit translations" to the admin bar on translated pages.
     *
     * @param  WP_Admin_Bar  $admin_bar  Admin bar.
     * @return void
     */
    public static function add_admin_bar_link($admin_bar)
    {
        if (is_admin() || ! self::current_user_can_edit()) {
            return;
        }

        $current = eurocross_ai_get_current_locale();
        $source = EuroCross_AI_Language_Urls::source_locale();

        self::$building_ui = true;
        $open_label = esc_html__('Edit translations', 'eurocross-ai');
        $close_label = esc_html__('Close translation editor', 'eurocross-ai');
        self::$building_ui = false;

        if (self::is_active()) {
            $admin_bar->add_node([
                'id' => 'eurocross-edit-translations',
                'title' => $close_label,
                'href' => esc_url(remove_query_arg('eurocross_edit')),
            ]);

            return;
        }

        if ($current === '' || $current === $source) {
            return;
        }

        $admin_bar->add_node([
            'id' => 'eurocross-edit-translations',
            'title' => $open_label,
            'href' => esc_url(add_query_arg('eurocross_edit', '1')),
        ]);
    }
}
