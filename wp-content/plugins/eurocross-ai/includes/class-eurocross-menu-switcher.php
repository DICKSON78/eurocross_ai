<?php

/**
 * Language menu that lives inside the theme's own navigation.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Adds the language switcher to the site's main navigation as an ordinary menu
 * item with a sub-menu, so it uses the theme's own fonts, colours and dropdown
 * behaviour instead of adding a styled widget to the page.
 */
class EuroCross_AI_Menu_Switcher
{
    const CSS_CLASS = 'eurocross-menu-language';

    /**
     * Register hooks.
     *
     * @return void
     */
    public static function register()
    {
        add_filter('wp_nav_menu_items', [__CLASS__, 'append_to_classic_menu'], 20, 2);
        add_filter('block_core_navigation_render_inner_blocks', [__CLASS__, 'append_to_block_navigation'], 20);
    }

    /**
     * Whether the menu switcher should be shown on this request.
     *
     * @return bool
     */
    private static function is_enabled()
    {
        return eurocross_ai_is_enabled('eurocross_switcher_in_menu')
            && ! is_admin()
            && ! is_feed()
            && ! EuroCross_AI_Language_Urls::is_api_request();
    }

    /**
     * Current language and the others, each with its URL for this page.
     *
     * @return array{current: array{code:string,label:string,url:string}, others: array<int,array{code:string,label:string,url:string}>}|null
     */
    public static function menu_items()
    {
        $current_code = eurocross_ai_get_current_locale();
        $current = null;
        $others = [];

        foreach (eurocross_ai_get_languages() as $language) {
            $code = isset($language['code']) ? eurocross_ai_sanitize_language_code($language['code']) : '';
            if ($code === '') {
                continue;
            }

            $item = [
                'code' => $code,
                'label' => ! empty($language['native_name']) ? (string) $language['native_name'] : strtoupper($code),
                'url' => EuroCross_AI_Language_Urls::url_for_current_request($code),
            ];

            if ($code === $current_code) {
                $current = $item;
            } else {
                $others[] = $item;
            }
        }

        if ($current === null || $others === []) {
            return null;
        }

        return ['current' => $current, 'others' => $others];
    }

    /**
     * Classic themes: add the language item to the menu in the theme's first menu location.
     *
     * @param  string  $items  Menu HTML.
     * @param  stdClass  $args  wp_nav_menu() arguments.
     * @return string
     */
    public static function append_to_classic_menu($items, $args)
    {
        if (! self::is_enabled() || ! is_object($args) || empty($args->theme_location) || $args->theme_location !== self::primary_location()) {
            return $items;
        }

        $menu = self::menu_items();
        if ($menu === null) {
            return $items;
        }

        $html = '<li class="menu-item menu-item-has-children '.esc_attr(self::CSS_CLASS).'">';
        $html .= self::link($menu['current'], true);
        $html .= '<ul class="sub-menu">';
        foreach ($menu['others'] as $item) {
            $html .= '<li class="menu-item '.esc_attr(self::CSS_CLASS).'-item">'.self::link($item, false).'</li>';
        }
        $html .= '</ul></li>';

        return $items.$html;
    }

    /**
     * Block themes: add a regular Navigation submenu to the first navigation block (the header).
     *
     * @param  WP_Block_List  $inner_blocks  Navigation items.
     * @return WP_Block_List
     */
    public static function append_to_block_navigation($inner_blocks)
    {
        static $added = false;

        if ($added || ! self::is_enabled() || ! $inner_blocks instanceof WP_Block_List) {
            return $inner_blocks;
        }

        $menu = self::menu_items();
        if ($menu === null) {
            return $inner_blocks;
        }

        $children = [];
        foreach ($menu['others'] as $item) {
            $children[] = [
                'blockName' => 'core/navigation-link',
                'attrs' => [
                    'label' => esc_html($item['label']),
                    'url' => esc_url_raw($item['url']),
                    'kind' => 'custom',
                    'isTopLevelLink' => false,
                    'className' => self::CSS_CLASS.'-item',
                ],
                'innerBlocks' => [],
                'innerHTML' => '',
                'innerContent' => [],
            ];
        }

        $inner_blocks[] = [
            'blockName' => 'core/navigation-submenu',
            'attrs' => [
                'label' => esc_html($menu['current']['label']),
                'url' => esc_url_raw($menu['current']['url']),
                'kind' => 'custom',
                'className' => self::CSS_CLASS,
            ],
            'innerBlocks' => $children,
            'innerHTML' => '',
            'innerContent' => array_fill(0, count($children), null),
        ];

        $added = true;

        return $inner_blocks;
    }

    /**
     * Whether a rendered block is part of this language menu (and must not be translated).
     *
     * @param  array<string,mixed>  $block  Parsed block.
     * @return bool
     */
    public static function is_language_block($block)
    {
        $class_name = isset($block['attrs']['className']) ? (string) $block['attrs']['className'] : '';

        return strpos($class_name, self::CSS_CLASS) !== false;
    }

    /**
     * The theme location to extend: the first registered location that has a menu.
     *
     * @return string
     */
    private static function primary_location()
    {
        static $location = null;

        if ($location !== null) {
            return $location;
        }

        $location = '';
        $assigned = get_nav_menu_locations();

        foreach (array_keys(get_registered_nav_menus()) as $candidate) {
            if (! empty($assigned[$candidate])) {
                $location = (string) $candidate;
                break;
            }
        }

        return $location;
    }

    /**
     * @param  array{code:string,label:string,url:string}  $item  Language.
     * @param  bool  $is_current  Whether this is the active language.
     * @return string
     */
    private static function link($item, $is_current)
    {
        return '<a href="'.esc_url($item['url']).'" hreflang="'.esc_attr($item['code']).'" lang="'.esc_attr($item['code']).'"'
            .($is_current ? ' aria-current="true"' : '').'>'.esc_html($item['label']).'</a>';
    }
}
