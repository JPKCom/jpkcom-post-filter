<?php
/**
 * Settings API
 *
 * The four settings groups live in wp_options and nowhere else. They are
 * autoloaded and read once per request (memoised), so a read costs no query.
 *
 * Until 1.7.3 a copy of every group was kept in
 * wp-content/.ht.jpkcom-post-filter-settings/{group}.php and read before the
 * database. Anything that changes the database without WordPress's option
 * hooks - a database import, search-replace, a restored backup - left that
 * copy as it was: the site kept running on the old settings, showed them in
 * the forms and wrote them back into the database with the next save. The
 * copy is gone; includes/settings-migration.php takes over sites where copy
 * and database already differ, and removes the old files.
 *
 * @package   JPKCom_Post_Filter
 * @since     1.0.0
 */

declare(strict_types=1);

if ( ! defined( constant_name: 'ABSPATH' ) ) {
    exit;
}


if ( ! function_exists( function: 'jpkcom_postfilter_path_is_inside' ) ) {
    /**
     * Check whether a path resolves inside a base directory
     *
     * `realpath()` returns false for a path that does not exist yet, which is
     * the normal case when the cache directory is about to be created. So the
     * deepest ancestor that *does* exist is resolved instead — that is enough
     * to catch a symlink or `..` pointing out of the base, while still allowing
     * the directory itself to be missing.
     *
     * @since 1.1.7
     *
     * @param string $path Path to test (need not exist).
     * @param string $base Base directory it must live inside.
     * @return bool True if $path resolves inside $base.
     */
    function jpkcom_postfilter_path_is_inside( string $path, string $base ): bool {
        $real_base = realpath( $base );

        if ( $real_base === false || $path === '' ) {
            return false;
        }

        // Walk up to the deepest existing ancestor.
        $probe = $path;
        while ( ! file_exists( $probe ) ) {
            $parent = dirname( $probe );

            if ( $parent === $probe ) {
                return false; // Reached the root without finding anything.
            }

            $probe = $parent;
        }

        $real_probe = realpath( $probe );

        if ( $real_probe === false ) {
            return false;
        }

        $real_base  = rtrim( $real_base, '/\\' ) . DIRECTORY_SEPARATOR;
        $real_probe = rtrim( $real_probe, '/\\' ) . DIRECTORY_SEPARATOR;

        return str_starts_with( $real_probe, $real_base );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_memo_reset' ) ) {
    /**
     * Invalidate the per-request settings memo
     *
     * Called on every settings save and option update, so a long-running
     * process (WP-CLI, cron) never reads a stale group.
     *
     * @since 1.5.0
     *
     * @return void
     */
    function jpkcom_postfilter_settings_memo_reset(): void {
        $GLOBALS['_jpkpf_settings_memo_gen'] = (int) ( $GLOBALS['_jpkpf_settings_memo_gen'] ?? 0 ) + 1;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_refresh' ) ) {
    /**
     * Have the next settings read come from the database, not from the copy
     * of the options this request loaded at its start
     *
     * get_option() answers from that copy, which may predate another
     * request's save. Whoever writes the managed .htaccess block has to know
     * what is stored now: a block built from an outdated value could reject
     * URLs the plugin serves.
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_settings_refresh(): void {
        $names = [
            'jpkcom_postfilter_general',
            'jpkcom_postfilter_filter_groups',
            'jpkcom_postfilter_layout',
            'jpkcom_postfilter_cache',
            'jpkcom_postfilter_settings_migrated',
            'jpkcom_postfilter_settings_conflict',
            'jpkcom_postfilter_auto_inject_migrated',
            'jpkcom_postfilter_rewrite_version',
            'jpkcom_postfilter_flush_rewrite',
            'jpkcom_postfilter_listable_types',
            'jpkcom_postfilter_list_scan',
            'jpkcom_postfilter_refused_lists',
        ];

        wp_cache_delete( 'alloptions', 'options' );
        foreach ( $names as $name ) {
            wp_cache_delete( $name, 'options' );
        }

        // "This option does not exist" is remembered separately.
        $missing = wp_cache_get( 'notoptions', 'options' );
        if ( is_array( $missing ) && array_intersect_key( $missing, array_flip( $names ) ) !== [] ) {
            wp_cache_set( 'notoptions', array_diff_key( $missing, array_flip( $names ) ), 'options' );
        }

        jpkcom_postfilter_settings_memo_reset();
    }
}


// ---------------------------------------------------------------------------
// Unified settings read/write API
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_settings_get' ) ) {
    /**
     * Get a settings value
     *
     * @since 1.0.0
     *
     * @param string $group   Settings group slug (e.g., 'general', 'layout').
     * @param string $key     Key within the group.
     * @param mixed  $default Default value if not found.
     * @return mixed Setting value or default.
     */
    function jpkcom_postfilter_settings_get( string $group, string $key, mixed $default = null ): mixed {
        $settings = jpkcom_postfilter_settings_get_group( $group );
        return array_key_exists( $key, $settings ) ? $settings[ $key ] : $default;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_get_group' ) ) {
    /**
     * Get all settings for a group
     *
     * @since 1.0.0
     *
     * @param string $group Settings group slug.
     * @return array<string, mixed> All settings for the group.
     */
    function jpkcom_postfilter_settings_get_group( string $group ): array {
        // Memoised per request: read dozens of times per filter page.
        static $memo = [];
        static $memo_gen = null;

        $gen = (int) ( $GLOBALS['_jpkpf_settings_memo_gen'] ?? 0 );
        if ( $memo_gen !== $gen ) {
            $memo     = [];
            $memo_gen = $gen;
        }

        if ( isset( $memo[ $group ] ) ) {
            return $memo[ $group ];
        }

        // Another request took the old files over while this one was starting.
        if ( function_exists( function: 'jpkcom_postfilter_settings_catch_up' ) && jpkcom_postfilter_settings_catch_up( 'jpkcom_postfilter_settings_migrated' ) ) {
            return jpkcom_postfilter_settings_get_group( $group );
        }

        $db_value = get_option( 'jpkcom_postfilter_' . $group, [] );
        $settings = is_array( $db_value ) ? $db_value : [];

        // Only until the first request after the update has taken the old
        // settings file over (includes/settings-migration.php).
        if ( function_exists( function: 'jpkcom_postfilter_settings_legacy' ) ) {
            $settings = jpkcom_postfilter_settings_legacy( $group ) ?? $settings;
        }

        return $memo[ $group ] = $settings;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_save' ) ) {
    /**
     * Save settings to wp_options
     *
     * @since 1.0.0
     *
     * @param string               $group    Settings group slug.
     * @param array<string, mixed> $settings Settings array to save.
     * @return bool True on success.
     */
    function jpkcom_postfilter_settings_save( string $group, array $settings ): bool {
        // Autoloaded: every group is read on ordinary requests.
        $db_result = update_option( 'jpkcom_postfilter_' . $group, $settings, true );

        jpkcom_postfilter_settings_memo_reset();

        // Also flush object cache
        jpkcom_postfilter_cache_flush_group();

        /**
         * Fires after plugin settings are saved.
         *
         * @since 1.0.0
         *
         * @param string               $group    Settings group.
         * @param array<string, mixed> $settings Saved settings.
         */
        do_action( 'jpkcom_postfilter_settings_saved', $group, $settings );

        return $db_result;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_delete_cache' ) ) {
    /**
     * Have the next settings read come from the database
     *
     * Until 1.7.3 this deleted the settings file of a group. Kept because it
     * is documented for developers.
     *
     * @since 1.0.0
     * @since 1.8.0 There is no settings file any more.
     *
     * @param string $group Settings group slug, or '*' for all groups. Always refreshes all of them.
     * @return void
     */
    function jpkcom_postfilter_settings_delete_cache( string $group = '*' ): void {
        jpkcom_postfilter_settings_refresh();
    }
}


// ---------------------------------------------------------------------------
// Default settings definitions
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_default_settings' ) ) {
    /**
     * Get the default settings for all groups
     *
     * @since 1.0.0
     *
     * @return array<string, array<string, mixed>> Nested array of group => key => default.
     */
    function jpkcom_postfilter_default_settings(): array {
        return [
            'general' => [
                'enabled_post_types'      => [ 'post' ],
                'auto_inject'             => [ 'post' ],
                'max_filter_combos'       => 3,
                'max_filters_per_group'   => 2,
                'url_endpoint'            => JPKCOM_POSTFILTER_URL_ENDPOINT,
                'endpoint_empty_action'   => '404',
                'endpoint_empty_redirect' => '',
                'debug_mode'              => JPKCOM_POSTFILTER_DEBUG,
                // URL/crawl policy (1.5.0), see includes/url-policy.php
                'max_terms_total'         => 0,
                'filter_link_mode'        => 'single',
                'seo_index_max_terms'     => 1,
                'strict_urls'             => true,
                'reject_status'           => 410,
                'unknown_terms_action'    => 'redirect',
                'robots_txt_mode'         => 'deep',
                'strip_query'             => false,
                // Canonical targets (1.7.0), see includes/canonical-target.php
                'canonical_single'        => 'archive',
                'canonical_multi'         => 'home',
            ],
            'filter_groups' => [
                'groups' => [],
            ],
            'layout' => [
                'filter_layout'       => 'bar',
                'list_layout'         => 'cards',
                'reset_button_mode'   => 'on_selection',
                'plus_minus_mode'     => false,
                'force_no_underline'  => false,
                'show_more_enabled'   => false,
                'show_more_threshold' => 10,
                'pagination_position' => 'below',
                'color_scheme'        => 'default',
                'stylesheet_mode'     => 'full',
                'assets_on_demand'    => false,
                'custom_css'          => '',
                'css_vars'            => [],
            ],
            'cache' => [
                'object_cache_enabled'   => true,
                'transient_cache_enabled' => true,
                'cache_ttl'              => HOUR_IN_SECONDS,
            ],
        ];
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_store_as_is' ) ) {
    /**
     * Store a group exactly as given, without its form sanitizer
     *
     * For writes the admin did not submit through the form: the sanitizer
     * drops post types that are not registered at that moment and reads
     * missing checkbox keys as "none selected". Not a save the admin made
     * either, so it raises no "update your server rules" notice
     * (includes/server-rules-check.php) unless `$quiet` is false. The
     * .htaccess sync still runs, and may refuse the write.
     *
     * @since 1.8.0
     *
     * @param string               $group    Settings group slug.
     * @param array<string, mixed> $settings Value to store.
     * @param bool                 $quiet    Raise no notice.
     * @return void
     */
    function jpkcom_postfilter_settings_store_as_is( string $group, array $settings, bool $quiet = true ): void {
        $option   = 'jpkcom_postfilter_' . $group;
        $hook     = 'sanitize_option_' . $option;
        $callback = 'jpkcom_postfilter_sanitize_' . $group . '_settings';
        $priority = has_filter( $hook, $callback );

        if ( $priority !== false ) {
            remove_filter( $hook, $callback, $priority );
        }

        $write = static fn(): bool => update_option( $option, $settings, true );

        try {
            if ( $quiet && function_exists( function: 'jpkcom_postfilter_server_check_quietly' ) ) {
                jpkcom_postfilter_server_check_quietly( $write );
            } else {
                $write();
            }
        } finally {
            if ( $priority !== false ) {
                add_filter( $hook, $callback, $priority );
            }
        }
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_migrate_pin_per_group_cap' ) ) {
    /**
     * Keep existing installations at 3 terms per group
     *
     * 1.6.0 lowers the default of max_filters_per_group from 3 to 2, for new
     * installations only. The effective value of a key that was never stored is
     * the default, so an installation that never saved the key (or never saved
     * the General page at all) would silently drop to 2. This pins 3 for those.
     *
     * Runs only on the step from a version before 1.6.0: the rewrite version
     * marker is older than 1.6.0, or - an installation from before the marker
     * existed (1.2.0) - it is empty and the filter groups option exists. A
     * fresh install has neither; once the marker says 1.6.0 or later this
     * never writes again, so a fresh 1.6.0 install keeps its 2 on every later
     * update. Call before jpkcom_postfilter_maybe_flush_rewrites() updates the
     * marker.
     *
     * Only the stored array plus the pinned key is written; keys that were never
     * stored stay missing and keep reading their defaults (merging the defaults
     * in would freeze constant-derived ones such as debug_mode or url_endpoint).
     * The General sanitizer is detached for this one write: it filters
     * enabled_post_types / auto_inject against the post types registered at that
     * moment (a CPT of a plugin that loads later would be dropped for good) and
     * reads missing checkbox keys as "none selected". The add_option_* /
     * update_option_* actions still run and refresh the memo.
     *
     * @since 1.6.0
     *
     * @return bool True when the pin was written.
     */
    function jpkcom_postfilter_migrate_pin_per_group_cap(): bool {
        $stored = get_option( 'jpkcom_postfilter_general', [] );
        $stored = is_array( $stored ) ? $stored : [];

        if ( array_key_exists( 'max_filters_per_group', $stored ) ) {
            return false;
        }

        // Only the step from a version before 1.6.0. The marker holds the
        // version of the last init (since 1.2.0); an installation older than
        // that has none and counts as existing when its filter groups were
        // saved. A fresh 1.6.0 install also has groups and a marker by the
        // next release - it must keep its default (fix wave item 3).
        $marker = (string) get_option( 'jpkcom_postfilter_rewrite_version', '' );

        if ( $marker !== '' ) {
            $before_160 = version_compare( $marker, '1.6.0', '<' );
        } else {
            $before_160 = get_option( 'jpkcom_postfilter_filter_groups', null ) !== null;
        }

        if ( ! $before_160 ) {
            return false;
        }

        $stored['max_filters_per_group'] = 3;

        jpkcom_postfilter_settings_store_as_is( 'general', $stored );

        return true;
    }
}


// ---------------------------------------------------------------------------
// WordPress Settings API registration (admin_init)
// ---------------------------------------------------------------------------

add_action( 'admin_init', static function (): void {

    // --- General Settings ---
    register_setting(
        option_group: 'jpkcom_postfilter_general',
        option_name: 'jpkcom_postfilter_general',
        args: [
            'type'              => 'array',
            'sanitize_callback' => 'jpkcom_postfilter_sanitize_general_settings',
            'default'           => jpkcom_postfilter_default_settings()['general'],
        ]
    );

    // --- Layout Settings ---
    register_setting(
        option_group: 'jpkcom_postfilter_layout',
        option_name: 'jpkcom_postfilter_layout',
        args: [
            'type'              => 'array',
            'sanitize_callback' => 'jpkcom_postfilter_sanitize_layout_settings',
            'default'           => jpkcom_postfilter_default_settings()['layout'],
        ]
    );

    // --- Cache Settings ---
    register_setting(
        option_group: 'jpkcom_postfilter_cache',
        option_name: 'jpkcom_postfilter_cache',
        args: [
            'type'              => 'array',
            'sanitize_callback' => 'jpkcom_postfilter_sanitize_cache_settings',
            'default'           => jpkcom_postfilter_default_settings()['cache'],
        ]
    );

    // --- Filter Groups Settings ---
    register_setting(
        option_group: 'jpkcom_postfilter_filter_groups',
        option_name: 'jpkcom_postfilter_filter_groups',
        args: [
            'type'              => 'array',
            'sanitize_callback' => 'jpkcom_postfilter_sanitize_filter_groups_settings',
            'default'           => jpkcom_postfilter_default_settings()['filter_groups'],
        ]
    );

} );


// ---------------------------------------------------------------------------
// Sanitization callbacks
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_selectable_post_types' ) ) {
    /**
     * Post types a General setting may contain
     *
     * Every public one, plus those the setting holds already: a post type
     * whose plugin is switched off for a while, or that is only registered on
     * the front end, must survive a save of an unrelated setting (until 1.7.3
     * it was dropped). A new name still has to be registered.
     *
     * @since 1.8.0
     *
     * @param string $key 'enabled_post_types' or 'auto_inject'.
     * @return array<string, string> Post type names as keys and values.
     */
    function jpkcom_postfilter_selectable_post_types( string $key ): array {
        $stored = get_option( 'jpkcom_postfilter_general', [] );
        $stored = is_array( $stored ) && is_array( $stored[ $key ] ?? null ) ? $stored[ $key ] : [];
        $stored = array_filter( array_map( static fn( mixed $pt ): string => is_scalar( $pt ) ? sanitize_key( (string) $pt ) : '', $stored ) );

        return get_post_types( [ 'public' => true ] ) + array_combine( $stored, $stored );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_inline_css' ) ) {
    /**
     * CSS that is safe to print inside a <style> element
     *
     * Only `</style` ends the element, in any case, so only that is escaped -
     * as `<\/style`, which means the same inside a CSS string.
     * wp_strip_all_tags(), used until 1.7.3, took every `<` for the start of a
     * tag and cut the CSS there: `@media (width <= 600px)`.
     *
     * @since 1.8.0
     *
     * @param string $css CSS.
     * @return string
     */
    function jpkcom_postfilter_inline_css( string $css ): string {
        return (string) preg_replace( '#</(?=style)#i', '<\\\\/', $css );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_sanitize_general_settings' ) ) {
    /**
     * Sanitize general settings before saving
     *
     * @since 1.0.0
     *
     * @param mixed $input Raw input from the settings form.
     * @return array<string, mixed> Sanitized settings array.
     */
    function jpkcom_postfilter_sanitize_general_settings( mixed $input ): array {
        $defaults = jpkcom_postfilter_default_settings()['general'];
        $input    = is_array( $input ) ? $input : [];

        $output = [];

        // enabled_post_types: array of valid post type slugs
        // Note: unchecked checkboxes are not submitted by the browser, so absence of the key means "none selected".
        $raw_types = isset( $input['enabled_post_types'] ) && is_array( $input['enabled_post_types'] )
            ? $input['enabled_post_types']
            : [];

        $valid_post_types = jpkcom_postfilter_selectable_post_types( 'enabled_post_types' );
        $output['enabled_post_types'] = array_values( array_filter(
            array_map( 'sanitize_key', $raw_types ),
            static fn( string $pt ): bool => isset( $valid_post_types[ $pt ] )
        ) );

        // auto_inject: array of post type slugs
        // Note: unchecked checkboxes are not submitted by the browser, so absence of the key means "none selected".
        $raw_inject = isset( $input['auto_inject'] ) && is_array( $input['auto_inject'] )
            ? $input['auto_inject']
            : [];

        $valid_post_types = jpkcom_postfilter_selectable_post_types( 'auto_inject' );
        $output['auto_inject'] = array_values( array_filter(
            array_map( 'sanitize_key', $raw_inject ),
            static fn( string $pt ): bool => isset( $valid_post_types[ $pt ] )
        ) );

        // max_filter_combos: integer 1–10
        $output['max_filter_combos'] = min( 10, max( 1, absint( $input['max_filter_combos'] ?? $defaults['max_filter_combos'] ) ) );

        // max_filters_per_group: integer 1–20 (0 = unlimited)
        $raw_per_group = absint( $input['max_filters_per_group'] ?? $defaults['max_filters_per_group'] );
        $output['max_filters_per_group'] = $raw_per_group === 0 ? 0 : min( 20, max( 1, $raw_per_group ) );

        // url_endpoint: alphanumeric + dashes
        $raw_endpoint = sanitize_title( $input['url_endpoint'] ?? $defaults['url_endpoint'] );
        $output['url_endpoint'] = $raw_endpoint !== '' ? $raw_endpoint : JPKCOM_POSTFILTER_URL_ENDPOINT;

        // endpoint_empty_action: one of '404', 'home', 'custom'
        $valid_actions = [ '404', 'home', 'custom' ];
        $raw_action    = $input['endpoint_empty_action'] ?? '404';
        $output['endpoint_empty_action'] = in_array( $raw_action, $valid_actions, true ) ? $raw_action : '404';

        // endpoint_empty_redirect: URL for custom redirect target
        $output['endpoint_empty_redirect'] = esc_url_raw( sanitize_text_field( $input['endpoint_empty_redirect'] ?? '' ) );

        // debug_mode: boolean
        $output['debug_mode'] = (bool) ( $input['debug_mode'] ?? $defaults['debug_mode'] );

        // URL/crawl policy (1.5.0). A key pinned by a wp-config.php constant is
        // rendered as a disabled field, which the browser does not submit - so
        // keep what was stored instead of overwriting it with "absent".
        $stored = get_option( 'jpkcom_postfilter_general', [] );
        $stored = is_array( $stored ) ? $stored : [];

        foreach ( [ 'max_terms_total', 'filter_link_mode', 'seo_index_max_terms', 'strict_urls', 'reject_status', 'unknown_terms_action', 'robots_txt_mode', 'strip_query', 'canonical_single', 'canonical_multi' ] as $policy_key ) {
            if ( jpkcom_postfilter_policy_locked( $policy_key ) ) {
                $output[ $policy_key ] = $stored[ $policy_key ] ?? $defaults[ $policy_key ];
                continue;
            }
            $output[ $policy_key ] = jpkcom_postfilter_policy_sanitize( $policy_key, $input[ $policy_key ] ?? $defaults[ $policy_key ] );
        }

        foreach ( [ 'max_filter_combos', 'max_filters_per_group' ] as $policy_key ) {
            if ( jpkcom_postfilter_policy_locked( $policy_key ) ) {
                $output[ $policy_key ] = $stored[ $policy_key ] ?? $defaults[ $policy_key ];
            }
        }

        return $output;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_sanitize_layout_settings' ) ) {
    /**
     * Sanitize layout settings before saving
     *
     * @since 1.0.0
     *
     * @param mixed $input Raw input from the settings form.
     * @return array<string, mixed> Sanitized settings.
     */
    function jpkcom_postfilter_sanitize_layout_settings( mixed $input ): array {
        $defaults = jpkcom_postfilter_default_settings()['layout'];
        $input    = is_array( $input ) ? $input : [];

        $valid_filter_layouts = [ 'bar', 'sidebar', 'dropdown', 'columns' ];
        $valid_list_layouts   = [ 'cards', 'rows', 'minimal', 'theme' ];

        $valid_reset_modes = [ 'always', 'on_selection', 'never' ];

        $valid_pagination_positions = [ 'above', 'below', 'both' ];

        $valid_color_schemes   = [ 'default', 'dark', 'contrast', 'mono' ];
        $valid_stylesheet_modes = [ 'full', 'vars_only', 'disabled' ];

        $output = [
            'filter_layout' => in_array( $input['filter_layout'] ?? '', $valid_filter_layouts, true )
                ? $input['filter_layout']
                : $defaults['filter_layout'],

            'list_layout' => in_array( $input['list_layout'] ?? '', $valid_list_layouts, true )
                ? $input['list_layout']
                : $defaults['list_layout'],

            'reset_button_mode' => in_array( $input['reset_button_mode'] ?? '', $valid_reset_modes, true )
                ? $input['reset_button_mode']
                : $defaults['reset_button_mode'],

            'plus_minus_mode' => ! empty( $input['plus_minus_mode'] ),

            'force_no_underline' => ! empty( $input['force_no_underline'] ),

            'show_more_enabled' => ! empty( $input['show_more_enabled'] ),

            'show_more_threshold' => max( 1, (int) ( $input['show_more_threshold'] ?? $defaults['show_more_threshold'] ) ),

            'pagination_position' => in_array( $input['pagination_position'] ?? '', $valid_pagination_positions, true )
                ? $input['pagination_position']
                : $defaults['pagination_position'],

            'color_scheme' => in_array( $input['color_scheme'] ?? '', $valid_color_schemes, true )
                ? $input['color_scheme']
                : $defaults['color_scheme'],

            'stylesheet_mode' => in_array( $input['stylesheet_mode'] ?? '', $valid_stylesheet_modes, true )
                ? $input['stylesheet_mode']
                : $defaults['stylesheet_mode'],

            'assets_on_demand' => ! empty( $input['assets_on_demand'] ),

            'custom_css' => trim( jpkcom_postfilter_inline_css( (string) ( $input['custom_css'] ?? '' ) ) ),

            'css_vars' => [],
        ];

        // CSS variables: validate each value
        $raw_vars = isset( $input['css_vars'] ) && is_array( $input['css_vars'] ) ? $input['css_vars'] : [];
        foreach ( $raw_vars as $var_name => $var_value ) {
            $safe_name  = sanitize_key( (string) $var_name );
            $safe_value = sanitize_text_field( (string) $var_value );
            if ( $safe_name !== '' && $safe_value !== '' ) {
                $output['css_vars'][ $safe_name ] = $safe_value;
            }
        }

        return $output;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_sanitize_cache_settings' ) ) {
    /**
     * Sanitize cache settings before saving
     *
     * @since 1.0.0
     *
     * @param mixed $input Raw input from the settings form.
     * @return array<string, mixed> Sanitized settings.
     */
    function jpkcom_postfilter_sanitize_cache_settings( mixed $input ): array {
        $defaults = jpkcom_postfilter_default_settings()['cache'];
        $input    = is_array( $input ) ? $input : [];

        $output = [
            'object_cache_enabled'    => (bool) ( $input['object_cache_enabled'] ?? $defaults['object_cache_enabled'] ),
            'transient_cache_enabled' => (bool) ( $input['transient_cache_enabled'] ?? $defaults['transient_cache_enabled'] ),
            'cache_ttl'               => max( 60, absint( $input['cache_ttl'] ?? $defaults['cache_ttl'] ) ),
        ];

        return $output;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_sanitize_filter_groups_settings' ) ) {
    /**
     * Sanitize filter groups settings before saving
     *
     * @since 1.0.0
     *
     * @param mixed $input Raw input from the settings form.
     * @return array<string, mixed> Sanitized settings.
     */
    function jpkcom_postfilter_sanitize_filter_groups_settings( mixed $input ): array {
        $input  = is_array( $input ) ? $input : [];
        $groups = isset( $input['groups'] ) && is_array( $input['groups'] ) ? $input['groups'] : [];

        $sanitized_groups = [];

        foreach ( $groups as $group ) {
            if ( ! is_array( $group ) ) {
                continue;
            }

            $sanitized_group = [
                'slug'          => sanitize_key( (string) ( $group['slug'] ?? '' ) ),
                'taxonomy'      => sanitize_key( (string) ( $group['taxonomy'] ?? '' ) ),
                'label'         => sanitize_text_field( (string) ( $group['label'] ?? '' ) ),
                'label_plural'  => sanitize_text_field( (string) ( $group['label_plural'] ?? '' ) ),
                'order'         => absint( $group['order'] ?? 0 ),
                'enabled'       => (bool) ( $group['enabled'] ?? true ),
                'hide_empty'    => (bool) ( $group['hide_empty'] ?? true ),
                'custom'        => (bool) ( $group['custom'] ?? false ),
                'hierarchical'  => (bool) ( $group['hierarchical'] ?? false ),
                'public'            => (bool) ( $group['public'] ?? true ),
                'show_admin_column' => (bool) ( $group['show_admin_column'] ?? true ),
                'show_in_rest'      => (bool) ( $group['show_in_rest'] ?? true ),
                'post_types'    => isset( $group['post_types'] ) && is_array( $group['post_types'] )
                    ? array_values( array_map( 'sanitize_key', $group['post_types'] ) )
                    : [],
            ];

            if ( $sanitized_group['taxonomy'] !== '' ) {
                $sanitized_groups[] = $sanitized_group;
            }
        }

        // Sort by order
        usort( $sanitized_groups, static fn( array $a, array $b ): int => $a['order'] <=> $b['order'] );

        $output = [ 'groups' => $sanitized_groups ];

        return $output;
    }
}


// ---------------------------------------------------------------------------
// CSS Variable helpers
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_get_css_var_defaults' ) ) {
    /**
     * Get all CSS variable default values (matches :root in post-filter.css)
     *
     * @since 1.0.0
     *
     * @return array<string, string> Map of var-name (without --jpkpf- prefix) => default value.
     */
    function jpkcom_postfilter_get_css_var_defaults(): array {
        return [
            'primary'                   => '#0073aa',
            'primary-hover'             => '#005d8c',
            'filter-bg'                 => '#f0f0f1',
            'filter-color'              => '#3c434a',
            'filter-active-bg'          => '#0073aa',
            'filter-active-color'       => '#ffffff',
            'filter-hover-bg'           => '#dcdcde',
            'filter-hover-color'        => '#1d2327',
            'reset-bg'                  => 'transparent',
            'reset-color'               => '#646970',
            'reset-border'              => '#8c8f94',
            'reset-radius'              => '3px',
            'reset-hover-bg'            => '#dcdcde',
            'reset-hover-color'         => '#1d2327',
            'card-bg'                   => '#ffffff',
            'card-border'               => '#dcdcde',
            'card-shadow'               => '0 1px 3px rgba(0,0,0,0.08)',
            'card-shadow-hover'         => '0 4px 12px rgba(0,0,0,0.12)',
            'card-radius'               => '4px',
            'card-padding'              => '1.25rem',
            'text-primary'              => '#1d2327',
            'text-secondary'            => '#646970',
            'link-color'                => '#0073aa',
            'link-hover'                => '#005d8c',
            'no-results-color'          => '#646970',
            'gap'                       => '0.5rem',
            'gap-lg'                    => '1rem',
            'padding'                   => '0.5rem 1rem',
            'section-gap'               => '1.5rem',
            'filter-radius'             => '3px',
            'input-radius'              => '3px',
            'font-size-sm'              => '0.875rem',
            'font-size-base'            => '1rem',
            'font-weight-medium'        => '500',
            'transition'                => '0.2s ease',
            'grid-cols'                 => '3',
            'grid-cols-md'              => '2',
            'grid-cols-sm'              => '1',
            'filter-btn-font-size'      => 'inherit',
            'filter-btn-font-weight'    => 'inherit',
            'pm-color'                  => 'currentColor',
            'pm-font-size'              => '0.9em',
            'pm-font-weight'            => 'inherit',
            'filter-label-color'        => '#646970',
            'filter-label-font-weight'  => '600',
            'filter-label-font-size'    => '0.75rem',
            'dropdown-panel-bg'         => '#ffffff',
            'dropdown-panel-border'     => '#dcdcde',
            'dropdown-panel-shadow'     => '0 4px 12px rgba(0,0,0,0.12)',
            'dropdown-panel-radius'     => '4px',
            'pagi-bg'                   => '#f0f0f1',
            'pagi-color'                => '#3c434a',
            'pagi-hover-bg'             => '#dcdcde',
            'pagi-hover-color'          => '#1d2327',
            'pagi-active-bg'            => '#0073aa',
            'pagi-active-color'         => '#ffffff',
            'pagi-radius'               => '3px',
            'pagi-font-size'            => '0.875rem',
        ];
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_get_color_scheme_vars' ) ) {
    /**
     * Get CSS variable overrides for a named color scheme
     *
     * @since 1.0.0
     *
     * @param string $scheme Color scheme key: 'default', 'dark', 'contrast', 'mono'.
     * @return array<string, string> Map of var-name => value. Empty array for 'default'.
     */
    function jpkcom_postfilter_get_color_scheme_vars( string $scheme ): array {
        $schemes = [
            'default' => [],

            'dark' => [
                'primary'              => '#4da6d2',
                'primary-hover'        => '#73b9db',
                'filter-bg'            => '#2c3338',
                'filter-color'         => '#e0e0e0',
                'filter-active-bg'     => '#4da6d2',
                'filter-active-color'  => '#1d2327',
                'filter-hover-bg'      => '#3c4349',
                'filter-hover-color'   => '#e0e0e0',
                'card-bg'              => '#1d2327',
                'card-border'          => '#2c3338',
                'text-primary'         => '#e0e0e0',
                'text-secondary'       => '#a7aaad',
                'link-color'           => '#4da6d2',
                'link-hover'           => '#73b9db',
                'reset-color'          => '#a7aaad',
                'reset-border'         => '#4a5055',
                'reset-hover-bg'       => '#3c4349',
                'reset-hover-color'    => '#e0e0e0',
                'pagi-bg'              => '#2c3338',
                'pagi-color'           => '#e0e0e0',
                'pagi-active-bg'       => '#4da6d2',
                'pagi-active-color'    => '#1d2327',
                'dropdown-panel-bg'    => '#2c3338',
                'dropdown-panel-border' => '#4a5055',
            ],

            'contrast' => [
                'reset-bg'           => '#d63638',
                'reset-color'        => '#ffffff',
                'reset-border'       => '#d63638',
                'reset-hover-bg'     => '#b32d2e',
                'reset-hover-color'  => '#ffffff',
            ],

            'mono' => [
                'primary'            => '#1d2327',
                'primary-hover'      => '#000000',
                'filter-bg'          => '#e6e6e6',
                'filter-color'       => '#1d2327',
                'filter-active-bg'   => '#1d2327',
                'filter-active-color' => '#ffffff',
                'filter-hover-bg'    => '#c0c0c0',
                'filter-hover-color' => '#000000',
                'card-border'        => '#1d2327',
                'link-color'         => '#1d2327',
                'link-hover'         => '#000000',
                'pagi-active-bg'     => '#1d2327',
                'pagi-hover-bg'      => '#c0c0c0',
            ],
        ];

        return $schemes[ $scheme ] ?? [];
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_get_merged_css_vars' ) ) {
    /**
     * Get the merged CSS variables for frontend output
     *
     * Merge order (last wins): scheme overrides → custom admin vars.
     * For 'full' stylesheet mode, defaults are in the CSS file so only overrides are needed.
     * For 'vars_only' mode, all defaults are included.
     *
     * @since 1.0.0
     *
     * @param bool $include_defaults Whether to include default values (true for vars_only mode).
     * @return array<string, string> Map of var-name => value.
     */
    function jpkcom_postfilter_get_merged_css_vars( bool $include_defaults = false ): array {
        $settings    = jpkcom_postfilter_settings_get_group( 'layout' );
        $scheme      = $settings['color_scheme'] ?? 'default';
        $custom_vars = isset( $settings['css_vars'] ) && is_array( $settings['css_vars'] )
            ? $settings['css_vars']
            : [];

        $base         = $include_defaults ? jpkcom_postfilter_get_css_var_defaults() : [];
        $scheme_vars  = jpkcom_postfilter_get_color_scheme_vars( $scheme );

        return array_merge( $base, $scheme_vars, $custom_vars );
    }
}


// ---------------------------------------------------------------------------
// An option changed in any way: read the settings again
// ---------------------------------------------------------------------------

foreach ( [ 'general', 'layout', 'cache', 'filter_groups' ] as $jpkpf_group ) {
    add_action( "update_option_jpkcom_postfilter_{$jpkpf_group}", 'jpkcom_postfilter_settings_memo_reset', 10, 0 );
    add_action( "add_option_jpkcom_postfilter_{$jpkpf_group}", 'jpkcom_postfilter_settings_memo_reset', 10, 0 );
    add_action( "delete_option_jpkcom_postfilter_{$jpkpf_group}", 'jpkcom_postfilter_settings_memo_reset', 10, 0 );
}
unset( $jpkpf_group );

// Multisite: every site has its own options. Without this, a request that
// switch_to_blog()s would keep reading the first site's memoised settings.
add_action( 'switch_blog', 'jpkcom_postfilter_settings_memo_reset', 10, 0 );
