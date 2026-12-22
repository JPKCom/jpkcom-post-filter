<?php
/**
 * Asset Enqueuing – Scripts and Styles
 *
 * Handles enqueuing of CSS and JavaScript files for the plugin.
 * Frontend assets load only when filter shortcodes or auto-injection is active.
 * Admin assets load only on plugin admin pages.
 *
 * @package   JPKCom_Post_Filter
 * @since     1.0.0
 */

declare(strict_types=1);

if ( ! defined( constant_name: 'ABSPATH' ) ) {
    exit;
}


if ( ! function_exists( function: 'jpkcom_postfilter_page_has_filter' ) ) {
    /**
     * Whether the requested page has a filter bar, list or pagination, as far
     * as that can be told before it is rendered
     *
     * @since 1.8.0
     *
     * @return bool
     */
    function jpkcom_postfilter_page_has_filter(): bool {
        $query = $GLOBALS['wp_query'] ?? null;

        if ( $query instanceof \WP_Query && jpkcom_postfilter_should_auto_inject( $query ) ) {
            return true;
        }

        $post = is_singular() ? get_queried_object() : null;
        if ( ! $post instanceof \WP_Post ) {
            return false;
        }

        foreach ( [ 'filter', 'list', 'pagination' ] as $part ) {
            if ( has_shortcode( $post->post_content, 'jpkcom_postfilter_' . $part )
                || has_block( 'jpkcom/post-' . $part, $post ) ) {
                return true;
            }
        }

        return false;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_assets_on_demand' ) ) {
    /**
     * Whether script and stylesheet are only loaded where they are needed (Layout setting, off by default)
     *
     * @since 1.8.0
     *
     * @return bool
     */
    function jpkcom_postfilter_assets_on_demand(): bool {
        return (bool) jpkcom_postfilter_settings_get( 'layout', 'assets_on_demand', false );
    }
}


/**
 * A template part of the plugin is rendered: the page needs the files
 *
 * For what jpkcom_postfilter_page_has_filter() cannot see: widgets, theme
 * templates, page builders. In a block theme this runs before
 * wp_enqueue_scripts; WordPress remembers the handles until they are
 * registered.
 *
 * @since 1.8.0
 */
add_action( 'jpkcom_postfilter_before_template_part', static function (): void {
    if ( jpkcom_postfilter_assets_on_demand() && ! is_admin() ) {
        wp_enqueue_style( 'jpkcom-post-filter' );
        wp_enqueue_script( 'jpkcom-post-filter' );
    }
}, 10, 0 );


/**
 * Register the frontend script and stylesheet, and enqueue them
 *
 * @since 1.0.0
 */
add_action( 'wp_enqueue_scripts', static function (): void {

    $layout_settings  = jpkcom_postfilter_settings_get_group( 'layout' );
    $stylesheet_mode  = $layout_settings['stylesheet_mode'] ?? 'full';
    $custom_css       = $layout_settings['custom_css'] ?? '';

    // ----- Stylesheet enqueue based on mode -----

    if ( $stylesheet_mode === 'full' ) {
        wp_register_style(
            'jpkcom-post-filter',
            JPKCOM_POSTFILTER_PLUGIN_URL . 'assets/css/post-filter.css',
            [],
            JPKCOM_POSTFILTER_VERSION,
            'all'
        );

        // In full mode: only output the override vars (scheme + custom)
        $merged_vars = jpkcom_postfilter_get_merged_css_vars( false );
    } elseif ( $stylesheet_mode === 'vars_only' ) {
        // No CSS file: output all defaults + scheme overrides + custom vars as inline style
        $merged_vars = jpkcom_postfilter_get_merged_css_vars( true );

        // Register a dummy stylesheet handle so we can attach inline styles
        wp_register_style( 'jpkcom-post-filter', false, [], null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters
    } else {
        // 'disabled' – no CSS at all; skip inline vars too
        $merged_vars = [];
    }

    // ----- Build inline CSS block -----

    $inline_css = '';

    if ( ! empty( $merged_vars ) ) {
        $inline_css .= ":root {\n";
        foreach ( $merged_vars as $var_name => $var_value ) {
            $css_var_name = '--jpkpf-' . sanitize_key( (string) $var_name );
            $inline_css  .= "\t" . esc_attr( $css_var_name ) . ': ' . esc_attr( (string) $var_value ) . ";\n";
        }
        $inline_css .= "}\n";
    }

    if ( ! empty( $layout_settings['force_no_underline'] ) ) {
        $inline_css .= "\n" . '.jpkpf-filter-btn, .jpkpf-filter-btn:hover, .jpkpf-filter-btn:focus, .jpkpf-filter-btn:focus-visible, .jpkpf-filter-btn:active, .jpkpf-filter-btn:visited, .jpkpf-pm-icon { text-decoration: none !important; }';
    }

    if ( ! empty( $custom_css ) ) {
        // Without the function, OPcache still holds the settings.php of the
        // version before, for a moment after the update: as that version.
        $inline_css .= "\n" . ( function_exists( 'jpkcom_postfilter_inline_css' ) ? jpkcom_postfilter_inline_css( (string) $custom_css ) : wp_strip_all_tags( (string) $custom_css ) );
    }

    if ( $inline_css !== '' && $stylesheet_mode !== 'disabled' ) {
        wp_add_inline_style( 'jpkcom-post-filter', $inline_css );
    }

    // ----- Main frontend JavaScript -----

    wp_register_script(
        'jpkcom-post-filter',
        JPKCOM_POSTFILTER_PLUGIN_URL . 'assets/js/post-filter.js',
        [],
        JPKCOM_POSTFILTER_VERSION,
        true // Load in footer
    );

    // Pass data to JS
    wp_localize_script(
        'jpkcom-post-filter',
        'jpkcomPostFilter',
        [
            'endpoint'            => jpkcom_postfilter_settings_get( 'general', 'url_endpoint', JPKCOM_POSTFILTER_URL_ENDPOINT ),
            // Filterable, so the segment must come from PHP rather than be
            // hard-coded in the script — otherwise the two drift apart and
            // every AJAX request 404s.
            'fragmentSegment'     => jpkcom_postfilter_fragment_segment(),
            // The same caps the request guard enforces (includes/url-policy.php):
            // a selection the UI offers must never be one the server rejects.
            'maxFiltersPerGroup'  => (int) jpkcom_postfilter_policy( 'max_filters_per_group' ),
            'maxFilterCombos'     => (int) jpkcom_postfilter_policy( 'max_filter_combos' ),
            'maxTermsTotal'       => (int) jpkcom_postfilter_policy( 'max_terms_total' ),
            'filterGroupOrder'    => array_values( array_map(
                static fn( array $g ): string => (string) ( $g['taxonomy'] ?? '' ),
                jpkcom_postfilter_get_filter_groups_enabled()
            ) ),
            'debug'               => JPKCOM_POSTFILTER_DEBUG,
            'plusMinusMode' => ! empty( $layout_settings['plus_minus_mode'] ),
            'showMore'      => [
                'enabled'   => ! empty( $layout_settings['show_more_enabled'] ),
                'threshold' => max( 1, (int) ( $layout_settings['show_more_threshold'] ?? 10 ) ),
            ],
            'i18n'          => [
                'loading'      => __( 'Loading…', 'jpkcom-post-filter' ),
                'noResults'    => __( 'No posts found.', 'jpkcom-post-filter' ),
                'filterActive' => __( 'Filter active', 'jpkcom-post-filter' ),
                'resetFilters' => __( 'Reset all filters', 'jpkcom-post-filter' ),
                'showMore'     => __( '…', 'jpkcom-post-filter' ),
                'showLess'     => __( '«', 'jpkcom-post-filter' ),
                /* translators: %s: filter group label. Read by screen readers. */
                'showMoreOf'   => __( 'Show more: %s', 'jpkcom-post-filter' ),
                /* translators: %s: filter group label. Read by screen readers. */
                'showLessOf'   => __( 'Show fewer: %s', 'jpkcom-post-filter' ),
                /* translators: %s: term name. Read by screen readers. */
                'addTerm'      => __( 'Add %s to the selection', 'jpkcom-post-filter' ),
                /* translators: %s: term name. Read by screen readers. */
                'removeTerm'   => __( 'Remove %s from the selection', 'jpkcom-post-filter' ),
                'tryAgain'     => __( 'The filter could not be applied. Please try again.', 'jpkcom-post-filter' ),
                'notAvailable' => __( 'This filter combination is not available.', 'jpkcom-post-filter' ),
            ],
        ]
    );

    // ----- Load them on this page? -----

    /**
     * Filter whether script and stylesheet are loaded on the requested page.
     *
     * With "Load CSS and JavaScript only where needed" switched on, return
     * true for pages that get a filter later: in a popup, or through content
     * another script loads.
     *
     * @since 1.8.0
     *
     * @param bool $load Default: true, or with the setting on, whether the
     *                   page has a filter bar, list or pagination.
     */
    if ( (bool) apply_filters( 'jpkcom_postfilter_load_assets', ! jpkcom_postfilter_assets_on_demand() || jpkcom_postfilter_page_has_filter() ) ) {
        if ( $stylesheet_mode !== 'disabled' ) {
            wp_enqueue_style( 'jpkcom-post-filter' );
        }
        wp_enqueue_script( 'jpkcom-post-filter' );
    }

}, 20 );


/**
 * Enqueue admin scripts and styles
 *
 * @since 1.0.0
 */
add_action( 'admin_enqueue_scripts', static function ( string $hook ): void {

    // Only load on plugin admin pages
    $plugin_pages = [
        'toplevel_page_jpkcom-post-filter',
        'post-filter_page_jpkcom-postfilter-filter-groups',
        'post-filter_page_jpkcom-postfilter-layout',
        'post-filter_page_jpkcom-postfilter-shortcodes',
        'post-filter_page_jpkcom-postfilter-cache',
        'post-filter_page_jpkcom-postfilter-import-export',
    ];

    // Server Rules (1.6.0): the hook suffix add_submenu_page() returned - it
    // depends on the translated menu title, so it is not hard-coded.
    $server_rules_hook = $GLOBALS['jpkcom_postfilter_server_rules_hook'] ?? '';
    $is_server_rules   = is_string( $server_rules_hook ) && $server_rules_hook !== '' && $hook === $server_rules_hook;

    if ( ! $is_server_rules && ! in_array( $hook, $plugin_pages, true ) ) {
        return;
    }

    // Admin stylesheet
    wp_enqueue_style(
        'jpkcom-post-filter-admin',
        JPKCOM_POSTFILTER_PLUGIN_URL . 'assets/css/admin.css',
        [],
        JPKCOM_POSTFILTER_VERSION,
        'all'
    );

    // Filter groups JS – only on filter groups page
    if ( $hook === 'post-filter_page_jpkcom-postfilter-filter-groups' ) {
        wp_enqueue_script(
            'jpkcom-post-filter-filter-groups',
            JPKCOM_POSTFILTER_PLUGIN_URL . 'assets/js/filter-groups.js',
            [],
            JPKCOM_POSTFILTER_VERSION,
            true
        );
    }

    // Shortcode generator JS – only on shortcodes page
    if ( $hook === 'post-filter_page_jpkcom-postfilter-shortcodes' ) {
        wp_enqueue_script(
            'jpkcom-post-filter-shortcode-generator',
            JPKCOM_POSTFILTER_PLUGIN_URL . 'assets/js/shortcode-generator.js',
            [],
            JPKCOM_POSTFILTER_VERSION,
            true
        );
    }

    // Server Rules JS – tabs and copy buttons
    if ( $is_server_rules ) {
        wp_enqueue_script(
            'jpkcom-post-filter-admin-server-rules',
            JPKCOM_POSTFILTER_PLUGIN_URL . 'assets/js/admin-server-rules.js',
            [],
            JPKCOM_POSTFILTER_VERSION,
            true
        );
        wp_localize_script(
            'jpkcom-post-filter-admin-server-rules',
            'jpkpfServerRules',
            [
                'copied'     => __( 'Copied.', 'jpkcom-post-filter' ),
                'copyFailed' => __( 'Copying failed - the text is selected, copy it with Ctrl+C.', 'jpkcom-post-filter' ),
            ]
        );
    }

    // Layout admin JS – only on layout page
    if ( $hook === 'post-filter_page_jpkcom-postfilter-layout' ) {
        wp_enqueue_script(
            'jpkcom-post-filter-admin-layout',
            JPKCOM_POSTFILTER_PLUGIN_URL . 'assets/js/admin-layout.js',
            [],
            JPKCOM_POSTFILTER_VERSION,
            true
        );
    }

}, 10 );
