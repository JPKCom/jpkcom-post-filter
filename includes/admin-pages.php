<?php
/**
 * Admin Pages
 *
 * Registers the "Post Filter" top-level menu and all sub-pages:
 *   1. General Settings
 *   2. Filter Groups / Taxonomies
 *   3. Layout & Design
 *   4. Shortcode Configurator
 *   5. Cache & Performance
 *   6. Import / Export
 *
 * @package   JPKCom_Post_Filter
 * @since     1.0.0
 */

declare(strict_types=1);

if ( ! defined( constant_name: 'ABSPATH' ) ) {
    exit;
}


// ---------------------------------------------------------------------------
// Menu registration
// ---------------------------------------------------------------------------

/**
 * Register admin menu pages
 *
 * @since 1.0.0
 */
add_action( 'admin_menu', static function (): void {

    // Top-level menu
    add_menu_page(
        page_title: __( 'Post Filter', 'jpkcom-post-filter' ),
        menu_title: __( 'Post Filter', 'jpkcom-post-filter' ),
        capability: 'manage_options',
        menu_slug: 'jpkcom-post-filter',
        callback: 'jpkcom_postfilter_page_general',
        icon_url: 'dashicons-filter',
        position: 80
    );

    // Sub: General (renamed to avoid duplicate with top-level)
    add_submenu_page(
        parent_slug: 'jpkcom-post-filter',
        page_title: __( 'General Settings', 'jpkcom-post-filter' ),
        menu_title: __( 'General', 'jpkcom-post-filter' ),
        capability: 'manage_options',
        menu_slug: 'jpkcom-post-filter',
        callback: 'jpkcom_postfilter_page_general'
    );

    // Sub: Filter Groups
    add_submenu_page(
        parent_slug: 'jpkcom-post-filter',
        page_title: __( 'Filter Groups', 'jpkcom-post-filter' ),
        menu_title: __( 'Filter Groups', 'jpkcom-post-filter' ),
        capability: 'manage_options',
        menu_slug: 'jpkcom-postfilter-filter-groups',
        callback: 'jpkcom_postfilter_page_filter_groups'
    );

    // Sub: Layout & Design
    add_submenu_page(
        parent_slug: 'jpkcom-post-filter',
        page_title: __( 'Layout & Design', 'jpkcom-post-filter' ),
        menu_title: __( 'Layout & Design', 'jpkcom-post-filter' ),
        capability: 'manage_options',
        menu_slug: 'jpkcom-postfilter-layout',
        callback: 'jpkcom_postfilter_page_layout'
    );

    // Sub: Shortcode Configurator
    add_submenu_page(
        parent_slug: 'jpkcom-post-filter',
        page_title: __( 'Shortcode Configurator', 'jpkcom-post-filter' ),
        menu_title: __( 'Shortcodes', 'jpkcom-post-filter' ),
        capability: 'manage_options',
        menu_slug: 'jpkcom-postfilter-shortcodes',
        callback: 'jpkcom_postfilter_page_shortcodes'
    );

    // Sub: Cache & Performance
    add_submenu_page(
        parent_slug: 'jpkcom-post-filter',
        page_title: __( 'Cache & Performance', 'jpkcom-post-filter' ),
        menu_title: __( 'Cache', 'jpkcom-post-filter' ),
        capability: 'manage_options',
        menu_slug: 'jpkcom-postfilter-cache',
        callback: 'jpkcom_postfilter_page_cache'
    );

    // Sub: Import / Export
    add_submenu_page(
        parent_slug: 'jpkcom-post-filter',
        page_title: __( 'Import / Export', 'jpkcom-post-filter' ),
        menu_title: __( 'Import / Export', 'jpkcom-post-filter' ),
        capability: 'manage_options',
        menu_slug: 'jpkcom-postfilter-import-export',
        callback: 'jpkcom_postfilter_page_import_export'
    );

}, 20 );


// ---------------------------------------------------------------------------
// Settings sections and fields – registered in admin_init (see settings.php)
// ---------------------------------------------------------------------------

/**
 * Handle settings JSON export – must run before any output is sent.
 *
 * @since 1.0.0
 */
add_action( 'admin_init', static function (): void {

    if ( ! isset( $_POST['jpkcom_postfilter_export'] ) ) {
        return;
    }

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'jpkcom-post-filter' ) );
    }

    check_admin_referer( 'jpkcom_postfilter_export' );

    $defaults    = jpkcom_postfilter_default_settings();
    // Auto-Inject counts per post type (1.8.0). The import has to know:
    // in older files one ticked type stood for all of them.
    $export_data = [ 'auto_inject_per_type' => true, 'listable_types' => jpkcom_postfilter_listable_types() ];
    foreach ( [ 'general', 'layout', 'cache', 'filter_groups' ] as $group ) {
        $saved = jpkcom_postfilter_settings_get_group( $group );
        // Keys of 1.7.3 and older that nothing reads any more.
        unset( $saved['settings_cache_path'], $saved['settings_cache_enabled'] );
        // Fall back to defaults when a group was never explicitly saved.
        $export_data[ $group ] = ! empty( $saved ) ? $saved : ( $defaults[ $group ] ?? [] );
    }

    $json = wp_json_encode( $export_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );

    header( 'Content-Type: application/json; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="jpkcom-post-filter-settings-' . gmdate( 'Y-m-d' ) . '.json"' );
    header( 'Content-Length: ' . strlen( (string) $json ) );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    echo $json;
    exit;

}, 1 ); // Priority 1: before Settings API registration so headers are still clean.


add_action( 'admin_init', static function (): void {

    // === General Settings ===
    add_settings_section(
        id: 'jpkcom_postfilter_general_post_types',
        title: __( 'Post Types', 'jpkcom-post-filter' ),
        callback: static function (): void {
            echo '<p>' . esc_html__( 'Select which post types the filter plugin should be active for.', 'jpkcom-post-filter' ) . '</p>';
        },
        page: 'jpkcom-post-filter'
    );

    add_settings_field(
        id: 'jpkcom_postfilter_enabled_post_types',
        title: __( 'Enabled Post Types', 'jpkcom-post-filter' ),
        callback: 'jpkcom_postfilter_field_enabled_post_types',
        page: 'jpkcom-post-filter',
        section: 'jpkcom_postfilter_general_post_types'
    );

    add_settings_field(
        id: 'jpkcom_postfilter_auto_inject',
        title: __( 'Auto-Inject Filter', 'jpkcom-post-filter' ),
        callback: 'jpkcom_postfilter_field_auto_inject',
        page: 'jpkcom-post-filter',
        section: 'jpkcom_postfilter_general_post_types'
    );

    add_settings_field(
        id: 'jpkcom_postfilter_listable_types',
        title: __( 'Internal Post Types in Lists', 'jpkcom-post-filter' ),
        callback: 'jpkcom_postfilter_field_listable_types',
        page: 'jpkcom-post-filter',
        section: 'jpkcom_postfilter_general_post_types'
    );

    add_settings_section(
        id: 'jpkcom_postfilter_general_advanced',
        title: __( 'Advanced', 'jpkcom-post-filter' ),
        callback: static function (): void {
            echo '<p>' . esc_html__( 'Advanced configuration options.', 'jpkcom-post-filter' ) . '</p>';
        },
        page: 'jpkcom-post-filter'
    );

    add_settings_field(
        id: 'jpkcom_postfilter_max_filter_combos',
        title: __( 'Max Filter Combinations', 'jpkcom-post-filter' ),
        callback: 'jpkcom_postfilter_field_max_filter_combos',
        page: 'jpkcom-post-filter',
        section: 'jpkcom_postfilter_general_advanced'
    );

    add_settings_field(
        id: 'jpkcom_postfilter_max_filters_per_group',
        title: __( 'Max. Filters per Group', 'jpkcom-post-filter' ),
        callback: 'jpkcom_postfilter_field_max_filters_per_group',
        page: 'jpkcom-post-filter',
        section: 'jpkcom_postfilter_general_advanced'
    );

    add_settings_field(
        id: 'jpkcom_postfilter_url_endpoint',
        title: __( 'URL Endpoint', 'jpkcom-post-filter' ),
        callback: 'jpkcom_postfilter_field_url_endpoint',
        page: 'jpkcom-post-filter',
        section: 'jpkcom_postfilter_general_advanced'
    );

    add_settings_field(
        id: 'jpkcom_postfilter_endpoint_empty_action',
        title: __( 'Bare Endpoint Behaviour', 'jpkcom-post-filter' ),
        callback: 'jpkcom_postfilter_field_endpoint_empty_action',
        page: 'jpkcom-post-filter',
        section: 'jpkcom_postfilter_general_advanced'
    );

    add_settings_field(
        id: 'jpkcom_postfilter_debug_mode',
        title: __( 'Debug Mode', 'jpkcom-post-filter' ),
        callback: 'jpkcom_postfilter_field_debug_mode',
        page: 'jpkcom-post-filter',
        section: 'jpkcom_postfilter_general_advanced'
    );

    // === Crawlers & SEO (1.5.0) ===
    add_settings_section(
        id: 'jpkcom_postfilter_general_crawl',
        title: __( 'Crawlers & SEO', 'jpkcom-post-filter' ),
        callback: static function (): void {
            echo '<p>' . esc_html__( 'Every combination of filter terms is its own URL. These settings keep that URL space small: one spelling per selection, invalid combinations rejected before any database query, and only single-term pages offered to search engines. Content stays fully crawlable.', 'jpkcom-post-filter' ) . '</p>';
        },
        page: 'jpkcom-post-filter'
    );

    $crawl_fields = [
        'filter_link_mode'     => __( 'Filter Links for Crawlers', 'jpkcom-post-filter' ),
        'seo_index_max_terms'  => __( 'Indexable Filter Pages', 'jpkcom-post-filter' ),
        'canonical_single'     => __( 'Canonical: Single Term', 'jpkcom-post-filter' ),
        'canonical_multi'      => __( 'Canonical: Multiple Terms', 'jpkcom-post-filter' ),
        'max_terms_total'      => __( 'Max. Terms in Total', 'jpkcom-post-filter' ),
        'strict_urls'          => __( 'Strict Filter URLs', 'jpkcom-post-filter' ),
        'reject_status'        => __( 'Invalid Combinations', 'jpkcom-post-filter' ),
        'unknown_terms_action' => __( 'Unknown Terms in URLs', 'jpkcom-post-filter' ),
        'strip_query'          => __( 'Query Strings on Filter URLs', 'jpkcom-post-filter' ),
        'robots_txt_mode'      => __( 'robots.txt Rules', 'jpkcom-post-filter' ),
    ];

    foreach ( $crawl_fields as $key => $title ) {
        add_settings_field(
            id: 'jpkcom_postfilter_' . $key,
            title: $title,
            callback: 'jpkcom_postfilter_field_' . $key,
            page: 'jpkcom-post-filter',
            section: 'jpkcom_postfilter_general_crawl'
        );
    }

    // Layout page uses custom tab UI – no add_settings_section/field needed here.
    // Sanitization is still handled via register_setting() in settings.php.

    // === Cache Settings ===
    add_settings_section(
        id: 'jpkcom_postfilter_cache_main',
        title: __( 'Cache Layers', 'jpkcom-post-filter' ),
        callback: static function (): void {
            echo '<p>' . esc_html__( 'Enable or disable individual cache layers.', 'jpkcom-post-filter' ) . '</p>';
        },
        page: 'jpkcom-postfilter-cache'
    );

    add_settings_field(
        id: 'jpkcom_postfilter_object_cache_enabled',
        title: __( 'Object Cache', 'jpkcom-post-filter' ),
        callback: 'jpkcom_postfilter_field_object_cache_enabled',
        page: 'jpkcom-postfilter-cache',
        section: 'jpkcom_postfilter_cache_main'
    );

    add_settings_field(
        id: 'jpkcom_postfilter_transient_cache_enabled',
        title: __( 'Transient Cache', 'jpkcom-post-filter' ),
        callback: 'jpkcom_postfilter_field_transient_cache_enabled',
        page: 'jpkcom-postfilter-cache',
        section: 'jpkcom_postfilter_cache_main'
    );

    add_settings_field(
        id: 'jpkcom_postfilter_cache_ttl',
        title: __( 'Cache TTL (seconds)', 'jpkcom-post-filter' ),
        callback: 'jpkcom_postfilter_field_cache_ttl',
        page: 'jpkcom-postfilter-cache',
        section: 'jpkcom_postfilter_cache_main'
    );

}, 20 );


// ---------------------------------------------------------------------------
// Field rendering callbacks – General
// ---------------------------------------------------------------------------

/**
 * Post types for a list of checkboxes: every public one, then those that are
 * selected already but not public or not registered in this request
 *
 * Without the second part, saving the page while another plugin is switched
 * off for a while removed its post types from the settings.
 *
 * @since 1.8.0
 *
 * @param mixed $selected Selected post type names.
 * @return array<string, array{label: string, missing: bool}> Keyed by name.
 */
function jpkcom_postfilter_post_type_choices( mixed $selected ): array {
    $choices = [];
    foreach ( get_post_types( [ 'public' => true ], 'objects' ) as $pt ) {
        $choices[ $pt->name ] = [ 'label' => (string) ( $pt->labels->singular_name ?? $pt->name ), 'missing' => false ];
    }

    foreach ( is_array( $selected ) ? $selected : [] as $name ) {
        $name = is_scalar( $name ) ? sanitize_key( (string) $name ) : '';
        if ( $name !== '' && ! isset( $choices[ $name ] ) ) {
            $object           = get_post_type_object( $name );
            $choices[ $name ] = [ 'label' => (string) ( $object->labels->singular_name ?? $name ), 'missing' => $object === null ];
        }
    }

    return $choices;
}

/**
 * Print the note next to a selected post type that is not registered
 *
 * @since 1.8.0
 *
 * @param bool $missing Whether to print it.
 * @return void
 */
function jpkcom_postfilter_missing_note( bool $missing ): void {
    if ( $missing ) {
        echo ' <em>' . esc_html__( '(not registered at the moment)', 'jpkcom-post-filter' ) . '</em>';
    }
}

/**
 * Render: Enabled Post Types checkboxes
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_field_enabled_post_types(): void {
    $settings    = jpkcom_postfilter_settings_get_group( 'general' );
    $enabled     = $settings['enabled_post_types'] ?? [ 'post' ];
    ?>
    <fieldset>
        <legend class="screen-reader-text"><?php esc_html_e( 'Enabled Post Types', 'jpkcom-post-filter' ); ?></legend>
        <?php foreach ( jpkcom_postfilter_post_type_choices( $enabled ) as $name => $choice ) : ?>
            <label style="display: block; margin-bottom: 4px;">
                <input
                    type="checkbox"
                    name="jpkcom_postfilter_general[enabled_post_types][]"
                    value="<?php echo esc_attr( $name ); ?>"
                    <?php checked( in_array( $name, $enabled, true ) ); ?>
                >
                <?php echo esc_html( $choice['label'] ); ?>
                <code style="font-size: 11px; color: #666;">(<?php echo esc_html( $name ); ?>)</code>
                <?php jpkcom_postfilter_missing_note( $choice['missing'] ); ?>
            </label>
        <?php endforeach; ?>
    </fieldset>
    <?php
}

/**
 * Render: Auto-Inject checkboxes
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_field_auto_inject(): void {
    $settings   = jpkcom_postfilter_settings_get_group( 'general' );
    $auto_inject = $settings['auto_inject'] ?? [ 'post' ];
    $auto_inject = is_array( $auto_inject ) ? $auto_inject : ( $auto_inject ? jpkcom_postfilter_routable_post_types() : [] );

    // Enabled post types, and those only a filter group names.
    $offered = jpkcom_postfilter_routable_post_types();
    ?>
    <fieldset>
        <legend class="screen-reader-text"><?php esc_html_e( 'Auto-inject filter into archive pages', 'jpkcom-post-filter' ); ?></legend>
        <?php foreach ( jpkcom_postfilter_post_type_choices( $offered ) as $name => $choice ) : ?>
            <?php if ( ! in_array( $name, $offered, true ) ) continue; ?>
            <label style="display: block; margin-bottom: 4px;">
                <input
                    type="checkbox"
                    name="jpkcom_postfilter_general[auto_inject][]"
                    value="<?php echo esc_attr( $name ); ?>"
                    <?php checked( in_array( $name, $auto_inject, true ) ); ?>
                >
                <?php echo esc_html( $choice['label'] ); ?>
                <?php jpkcom_postfilter_missing_note( $choice['missing'] ); ?>
            </label>
        <?php endforeach; ?>
        <p class="description"><?php esc_html_e( 'Automatically inject the filter bar into archive/blog pages for selected post types (no shortcode needed).', 'jpkcom-post-filter' ); ?></p>
        <p class="description"><?php esc_html_e( 'The list shows the enabled post types and those a filter group names. A post type you have just enabled appears after saving.', 'jpkcom-post-filter' ); ?></p>
    </fieldset>
    <?php
}

/**
 * Render: Max Filter Combinations number field
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_field_max_filter_combos(): void {
    $state = jpkcom_postfilter_policy_field_state( 'max_filter_combos' );
    ?>
    <input
        type="number"
        id="jpkcom_postfilter_max_filter_combos"
        name="jpkcom_postfilter_general[max_filter_combos]"
        value="<?php echo esc_attr( (string) $state['value'] ); ?>"
        min="1"
        max="10"
        class="small-text"
        <?php disabled( $state['locked'] ); ?>
    >
    <p class="description"><?php esc_html_e( 'Maximum number of active filter groups at once. Higher values increase URL complexity.', 'jpkcom-post-filter' ); ?></p>
    <?php
    jpkcom_postfilter_policy_lock_note( 'max_filter_combos' );
}

/**
 * Render: Max. Filters per Group number field
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_field_max_filters_per_group(): void {
    $state = jpkcom_postfilter_policy_field_state( 'max_filters_per_group' );
    ?>
    <input
        type="number"
        id="jpkcom_postfilter_max_filters_per_group"
        name="jpkcom_postfilter_general[max_filters_per_group]"
        value="<?php echo esc_attr( (string) $state['value'] ); ?>"
        min="0"
        max="20"
        class="small-text"
        <?php disabled( $state['locked'] ); ?>
    >
    <p class="description">
        <?php esc_html_e( 'Maximum number of terms that can be selected within a single filter group. When the limit is reached, all other terms in that group are visually disabled until a selection is removed. Set to 0 for no limit.', 'jpkcom-post-filter' ); ?>
    </p>
    <?php
    jpkcom_postfilter_policy_lock_note( 'max_filters_per_group' );
}

/**
 * Render: URL Endpoint text field
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_field_url_endpoint(): void {
    $settings = jpkcom_postfilter_settings_get_group( 'general' );
    $value    = $settings['url_endpoint'] ?? JPKCOM_POSTFILTER_URL_ENDPOINT;
    ?>
    <input
        type="text"
        id="jpkcom_postfilter_url_endpoint"
        name="jpkcom_postfilter_general[url_endpoint]"
        value="<?php echo esc_attr( $value ); ?>"
        class="regular-text"
        pattern="[a-z0-9\-]+"
    >
    <p class="description">
        <?php
        printf(
            /* translators: 1: example filter URL */
            esc_html__( 'The URL segment used for filter URLs (default: "filter"). Example: /blog/%s/category/tag/', 'jpkcom-post-filter' ),
            '<code>' . esc_html( $value ) . '</code>'
        );
        ?>
        <?php esc_html_e( 'The rewrite rules are updated automatically after saving.', 'jpkcom-post-filter' ); ?>
    </p>
    <?php
}

/**
 * Render: Bare Endpoint Behaviour select + optional redirect input
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_field_endpoint_empty_action(): void {
    $settings = jpkcom_postfilter_settings_get_group( 'general' );
    $action   = $settings['endpoint_empty_action'] ?? '404';
    $redirect = $settings['endpoint_empty_redirect'] ?? '';

    $options = [
        '404'    => __( 'Error 404', 'jpkcom-post-filter' ),
        'home'   => __( 'Redirect to blog homepage', 'jpkcom-post-filter' ),
        'custom' => __( 'Custom destination', 'jpkcom-post-filter' ),
    ];
    ?>
    <select
        id="jpkcom_postfilter_endpoint_empty_action"
        name="jpkcom_postfilter_general[endpoint_empty_action]"
        onchange="document.getElementById('jpkpf-endpoint-custom-wrap').style.display = this.value === 'custom' ? 'block' : 'none';"
    >
        <?php foreach ( $options as $val => $label ) : ?>
            <option value="<?php echo esc_attr( $val ); ?>" <?php selected( $action, $val ); ?>>
                <?php echo esc_html( $label ); ?>
            </option>
        <?php endforeach; ?>
    </select>

    <div id="jpkpf-endpoint-custom-wrap" style="margin-top:8px;<?php echo $action !== 'custom' ? 'display:none;' : ''; ?>">
        <input
            type="text"
            id="jpkcom_postfilter_endpoint_empty_redirect"
            name="jpkcom_postfilter_general[endpoint_empty_redirect]"
            value="<?php echo esc_attr( $redirect ); ?>"
            class="regular-text"
            placeholder="https://example.com/blog/"
        >
        <p class="description"><?php esc_html_e( 'Full URL or absolute path for the 307 redirect.', 'jpkcom-post-filter' ); ?></p>
    </div>

    <p class="description" style="margin-top:6px;">
        <?php
        printf(
            /* translators: %s: example bare endpoint URL */
            esc_html__( 'Determines what happens when the filter endpoint is accessed without a filter path (e.g. %s).', 'jpkcom-post-filter' ),
            '<code>/' . esc_html( $settings['url_endpoint'] ?? 'filter' ) . '/</code>'
        );
        ?>
    </p>
    <?php
}

/**
 * Render: Debug Mode (read-only)
 *
 * Shows JPKCOM_POSTFILTER_DEBUG. The stored `debug_mode` setting this box
 * used to save was never read: logging (jpkcom_postfilter_debug_log()), the
 * debug templates and the script's debug flag follow the constant alone,
 * which is decided when the plugin loads (default: WP_DEBUG). So the box
 * claimed a switch that did nothing - unchecking it changed nothing on the
 * front end (1.7.1 review). Disabled, it sends nothing.
 *
 * @since 1.0.0
 * @since 1.7.1 Read-only, shows the constant.
 */
function jpkcom_postfilter_field_debug_mode(): void {
    ?>
    <label>
        <input
            type="checkbox"
            id="jpkcom_postfilter_debug_mode"
            disabled
            <?php checked( (bool) JPKCOM_POSTFILTER_DEBUG ); ?>
        >
        <?php esc_html_e( 'Debug logging and debug templates', 'jpkcom-post-filter' ); ?>
    </label>
    <p class="description"><?php esc_html_e( 'When enabled, detailed logs are written to the PHP error log and debug-templates/ are used instead of templates/.', 'jpkcom-post-filter' ); ?></p>
    <p class="description">
        <?php
        printf(
            /* translators: 1: the constant JPKCOM_POSTFILTER_DEBUG, 2: the constant WP_DEBUG */
            esc_html__( 'Set in wp-config.php with the constant %1$s (default: the value of %2$s). This box only shows the current state.', 'jpkcom-post-filter' ),
            '<code>JPKCOM_POSTFILTER_DEBUG</code>',
            '<code>WP_DEBUG</code>'
        );
        ?>
    </p>
    <?php
}


// ---------------------------------------------------------------------------
// General page – Crawlers & SEO fields (1.5.0)
// ---------------------------------------------------------------------------

/**
 * Current value of a policy setting for a form field, plus its lock state
 *
 * A key pinned by a wp-config.php constant is shown with the effective value
 * and disabled, so the form never pretends a change would take effect.
 *
 * @since 1.5.0
 *
 * @param string $key Policy key.
 * @return array{value: mixed, locked: bool}
 */
function jpkcom_postfilter_policy_field_state( string $key ): array {
    $locked = jpkcom_postfilter_policy_locked( $key );
    $value  = $locked
        ? jpkcom_postfilter_policy( $key )
        : jpkcom_postfilter_settings_get( 'general', $key, jpkcom_postfilter_policy_definitions()[ $key ]['default'] ?? null );

    return [ 'value' => $value, 'locked' => $locked ];
}

/**
 * Print the "set by constant" note for a locked policy field
 *
 * @since 1.5.0
 *
 * @param string $key Policy key.
 * @return void
 */
function jpkcom_postfilter_policy_lock_note( string $key ): void {
    if ( ! jpkcom_postfilter_policy_locked( $key ) ) {
        return;
    }
    printf(
        '<p class="description"><strong>%s</strong></p>',
        sprintf(
            /* translators: %s: PHP constant name */
            esc_html__( 'Set by %s in wp-config.php.', 'jpkcom-post-filter' ),
            '<code>' . esc_html( jpkcom_postfilter_policy_definitions()[ $key ]['constant'] ) . '</code>'
        )
    );
}

/**
 * Render a select for a policy key
 *
 * @since 1.5.0
 *
 * @param string                $key     Policy key.
 * @param array<string, string> $options Value => label.
 * @return void
 */
function jpkcom_postfilter_policy_select( string $key, array $options ): void {
    $state = jpkcom_postfilter_policy_field_state( $key );
    ?>
    <select
        id="jpkcom_postfilter_<?php echo esc_attr( $key ); ?>"
        name="jpkcom_postfilter_general[<?php echo esc_attr( $key ); ?>]"
        <?php disabled( $state['locked'] ); ?>
    >
        <?php foreach ( $options as $val => $label ) : ?>
            <option value="<?php echo esc_attr( (string) $val ); ?>" <?php selected( (string) $state['value'], (string) $val ); ?>>
                <?php echo esc_html( $label ); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <?php
}

/**
 * Render a checkbox for a boolean policy key
 *
 * The hidden field makes "unchecked" an explicit 0: browsers do not submit an
 * unchecked box, and the sanitizer would otherwise fall back to the default.
 *
 * @since 1.5.0
 *
 * @param string $key   Policy key.
 * @param string $label Checkbox label.
 * @return void
 */
function jpkcom_postfilter_policy_checkbox( string $key, string $label ): void {
    $state = jpkcom_postfilter_policy_field_state( $key );
    ?>
    <input type="hidden" name="jpkcom_postfilter_general[<?php echo esc_attr( $key ); ?>]" value="0" <?php disabled( $state['locked'] ); ?>>
    <label>
        <input
            type="checkbox"
            id="jpkcom_postfilter_<?php echo esc_attr( $key ); ?>"
            name="jpkcom_postfilter_general[<?php echo esc_attr( $key ); ?>]"
            value="1"
            <?php checked( (bool) $state['value'] ); ?>
            <?php disabled( $state['locked'] ); ?>
        >
        <?php echo esc_html( $label ); ?>
    </label>
    <?php
}

/**
 * Render: Filter link mode
 *
 * @since 1.5.0
 */
function jpkcom_postfilter_field_filter_link_mode(): void {
    jpkcom_postfilter_policy_select( 'filter_link_mode', [
        'single' => __( 'Single terms only (recommended)', 'jpkcom-post-filter' ),
        'combo'  => __( 'Combinations within the limits', 'jpkcom-post-filter' ),
        'none'   => __( 'No links', 'jpkcom-post-filter' ),
    ] );
    ?>
    <p class="description"><?php esc_html_e( 'Which address a filter button links to. Visitors with JavaScript are not affected: the script handles every click itself and can always combine terms. The links only matter for crawlers and for browsers without JavaScript. "Single terms only" links each term to its own page, so crawlers find one page per term instead of every combination.', 'jpkcom-post-filter' ); ?></p>
    <?php
    jpkcom_postfilter_policy_lock_note( 'filter_link_mode' );
}

/**
 * Render: Indexable filter pages
 *
 * @since 1.5.0
 */
function jpkcom_postfilter_field_seo_index_max_terms(): void {
    $state = jpkcom_postfilter_policy_field_state( 'seo_index_max_terms' );
    ?>
    <input
        type="number"
        id="jpkcom_postfilter_seo_index_max_terms"
        name="jpkcom_postfilter_general[seo_index_max_terms]"
        value="<?php echo esc_attr( (string) $state['value'] ); ?>"
        min="0"
        max="10"
        class="small-text"
        <?php disabled( $state['locked'] ); ?>
    >
    <p class="description"><?php esc_html_e( 'Filter pages with up to this many selected terms may be indexed (index, follow). Pages with more terms are sent as noindex, nofollow - unless their canonical points to another page (see the canonical settings below), which replaces the noindex. Pages with unknown terms or no results are always noindex, nofollow without a canonical. 0 = no filter page is indexed. Default: 1.', 'jpkcom-post-filter' ); ?></p>
    <?php
    jpkcom_postfilter_policy_lock_note( 'seo_index_max_terms' );
}

/**
 * Render: Canonical of a single-term filter page
 *
 * @since 1.7.0
 */
function jpkcom_postfilter_field_canonical_single(): void {
    jpkcom_postfilter_policy_select( 'canonical_single', [
        'archive' => __( 'Term archive (recommended)', 'jpkcom-post-filter' ),
        'filter'  => __( 'Filter URL', 'jpkcom-post-filter' ),
        'off'     => __( 'Off', 'jpkcom-post-filter' ),
    ] );
    ?>
    <p class="description"><?php esc_html_e( 'Where the canonical of a filter page with exactly one term points. "Term archive": the category, tag or custom taxonomy archive of that term, which shows the same posts - as long as that archive is public, lists this post type and is not set to noindex in Rank Math or Yoast; otherwise the filter URL. "Filter URL": the filter page itself. "Off": no canonical at all, also none from Rank Math or Yoast. From page 2 on, as long as one-term filter pages may be indexed ("Indexable Filter Pages" at least 1), the canonical is the paginated filter page itself; with "Off" there is none.', 'jpkcom-post-filter' ); ?></p>
    <?php
    jpkcom_postfilter_policy_lock_note( 'canonical_single' );
}

/**
 * Render: Canonical of a filter page with several terms
 *
 * @since 1.7.0
 */
function jpkcom_postfilter_field_canonical_multi(): void {
    jpkcom_postfilter_policy_select( 'canonical_multi', [
        'home'   => __( 'Archive base (recommended)', 'jpkcom-post-filter' ),
        'filter' => __( 'Filter URL', 'jpkcom-post-filter' ),
        'off'    => __( 'Off', 'jpkcom-post-filter' ),
    ] );
    ?>
    <p class="description"><?php esc_html_e( 'Where the canonical of a filter page with two or more terms points. "Archive base": the unfiltered blog page or post type archive, as long as it is not set to noindex in Rank Math or Yoast; this replaces the noindex of these pages (they stay nofollow). Otherwise, and with "Filter URL", the page follows "Indexable Filter Pages" as before. "Off": no canonical at all, also none from Rank Math or Yoast. With the default robots.txt rules, combinations within one group stay blocked, so crawlers never see their canonical.', 'jpkcom-post-filter' ); ?></p>
    <?php
    jpkcom_postfilter_policy_lock_note( 'canonical_multi' );
}

/**
 * Render: Max. terms in total
 *
 * @since 1.5.0
 */
function jpkcom_postfilter_field_max_terms_total(): void {
    $state = jpkcom_postfilter_policy_field_state( 'max_terms_total' );
    ?>
    <input
        type="number"
        id="jpkcom_postfilter_max_terms_total"
        name="jpkcom_postfilter_general[max_terms_total]"
        value="<?php echo esc_attr( (string) $state['value'] ); ?>"
        min="0"
        max="50"
        class="small-text"
        <?php disabled( $state['locked'] ); ?>
    >
    <p class="description"><?php esc_html_e( 'Maximum number of selected terms across all filter groups together. The filter bar disables further terms once it is reached, and the server rejects longer combinations. 0 = no limit.', 'jpkcom-post-filter' ); ?></p>
    <?php
    jpkcom_postfilter_policy_lock_note( 'max_terms_total' );
}

/**
 * Render: Strict filter URLs
 *
 * @since 1.5.0
 */
function jpkcom_postfilter_field_strict_urls(): void {
    jpkcom_postfilter_policy_checkbox( 'strict_urls', __( 'Redirect and reject filter URLs before the database is queried', 'jpkcom-post-filter' ) );
    ?>
    <p class="description"><?php esc_html_e( 'Every other spelling of a selection (term order, duplicates, upper case, /page/1/) is redirected (301) to its one canonical address. Combinations beyond the limits above, and extra URL segments, are rejected with a short error page. Without this, every variant is rendered as a full page.', 'jpkcom-post-filter' ); ?></p>
    <?php
    jpkcom_postfilter_policy_lock_note( 'strict_urls' );
}

/**
 * Render: Reject status
 *
 * @since 1.5.0
 */
function jpkcom_postfilter_field_reject_status(): void {
    jpkcom_postfilter_policy_select( 'reject_status', [
        '410' => __( '410 Gone (recommended)', 'jpkcom-post-filter' ),
        '404' => __( '404 Not Found', 'jpkcom-post-filter' ),
    ] );
    ?>
    <p class="description"><?php esc_html_e( 'HTTP status for combinations that can never be valid on this site. 410 tells crawlers not to come back.', 'jpkcom-post-filter' ); ?></p>
    <?php
    jpkcom_postfilter_policy_lock_note( 'reject_status' );
}

/**
 * Render: Unknown terms action
 *
 * @since 1.5.0
 */
function jpkcom_postfilter_field_unknown_terms_action(): void {
    jpkcom_postfilter_policy_select( 'unknown_terms_action', [
        'redirect' => __( 'Redirect to the selection without them (recommended)', 'jpkcom-post-filter' ),
        'noindex'  => __( 'Show the page, but noindex', 'jpkcom-post-filter' ),
        'reject'   => __( 'Reject like an invalid combination', 'jpkcom-post-filter' ),
    ] );
    ?>
    <p class="description"><?php esc_html_e( 'What to do with a term in the URL that does not exist (anymore). Redirecting keeps old links to renamed terms working.', 'jpkcom-post-filter' ); ?></p>
    <?php
    jpkcom_postfilter_policy_lock_note( 'unknown_terms_action' );
}

/**
 * Render: Strip query strings
 *
 * @since 1.5.0
 */
function jpkcom_postfilter_field_strip_query(): void {
    jpkcom_postfilter_policy_checkbox( 'strip_query', __( 'Redirect filter URLs with a query string to the address without it', 'jpkcom-post-filter' ) );
    ?>
    <p class="description"><?php esc_html_e( 'Each ?parameter is a new address for the same page, which page caches usually do not store. Parameters you need (for example utm_*) can be kept with the jpkcom_postfilter_strip_query_allowlist filter.', 'jpkcom-post-filter' ); ?></p>
    <?php
    jpkcom_postfilter_policy_lock_note( 'strip_query' );
}

/**
 * Render: robots.txt mode, with the generated rules
 *
 * @since 1.5.0
 */
function jpkcom_postfilter_field_robots_txt_mode(): void {
    jpkcom_postfilter_policy_select( 'robots_txt_mode', [
        'deep' => __( 'Disallow combinations (recommended)', 'jpkcom-post-filter' ),
        'all'  => __( 'Disallow all filter pages', 'jpkcom-post-filter' ),
        'off'  => __( 'No rules', 'jpkcom-post-filter' ),
    ] );
    jpkcom_postfilter_policy_lock_note( 'robots_txt_mode' );

    $rules = jpkcom_postfilter_robots_txt_rules();
    ?>
    <p class="description"><?php esc_html_e( 'Added to the robots.txt WordPress generates. The rules apply to every crawler alike; content and single-term pages stay allowed. A physical robots.txt file in the web root replaces the generated one - copy these lines into it:', 'jpkcom-post-filter' ); ?></p>
    <?php if ( ! empty( $rules ) ) : ?>
        <pre style="max-width:48em;padding:8px 12px;background:#f6f7f7;border:1px solid #dcdcde;"><?php echo esc_html( "User-agent: *\n" . implode( "\n", $rules ) ); ?></pre>
    <?php endif; ?>
    <?php
}


// ---------------------------------------------------------------------------
// Layout page – Tab rendering helpers
// ---------------------------------------------------------------------------

/**
 * Render a dual-input color field (color swatch + text input + reset button)
 *
 * @since 1.0.0
 *
 * @param string $var_name   Short var name without --jpkpf- prefix.
 * @param string $current    Current saved value (empty string = not set).
 * @param string $default    Default value shown as placeholder.
 */
function jpkcom_postfilter_render_color_field( string $var_name, string $current, string $default ): void {
    // input[type=color] only takes #rrggbb. Anything else shows the default,
    // and white when that is no hex colour either (transparent, currentColor).
    $swatch = '#ffffff';
    foreach ( [ $current, $default ] as $color ) {
        if ( preg_match( '/^#(?:[0-9a-f]{3}){1,2}$/i', trim( $color ) ) === 1 ) {
            $swatch = trim( $color );
            $swatch = strlen( $swatch ) === 4 ? '#' . $swatch[1] . $swatch[1] . $swatch[2] . $swatch[2] . $swatch[3] . $swatch[3] : $swatch;
            break;
        }
    }
    $id = 'jpkpf-var-' . $var_name;
    ?>
    <div class="jpkpf-color-field">
        <input
            type="color"
            class="jpkpf-color-swatch"
            value="<?php echo esc_attr( $swatch ); ?>"
            tabindex="-1"
            aria-hidden="true"
        >
        <input
            type="text"
            id="<?php echo esc_attr( $id ); ?>"
            name="jpkcom_postfilter_layout[css_vars][<?php echo esc_attr( $var_name ); ?>]"
            value="<?php echo esc_attr( $current ); ?>"
            placeholder="<?php echo esc_attr( $default ); ?>"
            class="small-text jpkpf-color-text"
        >
        <button
            type="button"
            class="jpkpf-color-reset"
            id="<?php echo esc_attr( $id ); ?>-reset"
            title="<?php esc_attr_e( 'Reset to default', 'jpkcom-post-filter' ); ?>"
            aria-label="<?php esc_attr_e( 'Reset to default', 'jpkcom-post-filter' ); ?>"
            aria-labelledby="<?php echo esc_attr( "{$id}-label {$id}-reset" ); ?>"
        >&#8635;</button>
    </div>
    <?php
}

/**
 * Render a text input field for a CSS variable
 *
 * @since 1.0.0
 *
 * @param string $var_name Short var name without --jpkpf- prefix.
 * @param string $current  Current saved value.
 * @param string $default  Default value shown as placeholder.
 */
function jpkcom_postfilter_render_text_var_field( string $var_name, string $current, string $default ): void {
    ?>
    <input
        type="text"
        id="jpkpf-var-<?php echo esc_attr( $var_name ); ?>"
        name="jpkcom_postfilter_layout[css_vars][<?php echo esc_attr( $var_name ); ?>]"
        value="<?php echo esc_attr( $current ); ?>"
        placeholder="<?php echo esc_attr( $default ); ?>"
        class="regular-text"
    >
    <?php
}

/**
 * Render a select field for a CSS variable
 *
 * @since 1.0.0
 *
 * @param string                $var_name Short var name without --jpkpf- prefix.
 * @param string                $current  Current saved value.
 * @param array<string, string> $options  Options array [value => label].
 * @param string                $default  Default value of the variable.
 */
function jpkcom_postfilter_render_select_var_field( string $var_name, string $current, array $options, string $default = '' ): void {
    // Empty means "not set", as in the text fields. Without this entry the
    // browser preselected the first one, and saving the page stored it.
    $choices = [
        /* translators: %s: default value of a CSS variable, e.g. 600 */
        '' => sprintf( __( 'Default (%s)', 'jpkcom-post-filter' ), $options[ $default ] ?? $default ),
    ] + $options;
    if ( ! isset( $choices[ $current ] ) ) {
        $choices[ $current ] = $current; // imported or set by code
    }
    ?>
    <select id="jpkpf-var-<?php echo esc_attr( $var_name ); ?>" name="jpkcom_postfilter_layout[css_vars][<?php echo esc_attr( $var_name ); ?>]">
        <?php foreach ( $choices as $val => $label ) : ?>
            <option value="<?php echo esc_attr( (string) $val ); ?>" <?php selected( $current, (string) $val ); ?>>
                <?php echo esc_html( $label ); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <?php
}

/**
 * Open a settings section fieldset with heading
 *
 * @since 1.0.0
 *
 * @param string $title Section heading text (already translated).
 */
function jpkcom_postfilter_layout_section_open( string $title ): void {
    static $number = 0;
    $id = 'jpkpf-section-' . ++$number;

    // Several sections have a field "Background": the group name tells them apart.
    echo '<div class="jpkpf-settings-section" role="group" aria-labelledby="' . esc_attr( $id ) . '"><h3 id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h3><div class="jpkpf-settings-grid">';
}

/**
 * Close a settings section fieldset
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_layout_section_close(): void {
    echo '</div></div>';
}

/**
 * Render a "Reset tab to defaults" action row
 *
 * @since 1.0.0
 *
 * @param string $tab Tab identifier (global, filter, posts, pagination).
 */
function jpkcom_postfilter_layout_tab_reset_button( string $tab ): void {
    ?>
    <div class="jpkpf-tab-reset-row">
        <button
            type="button"
            class="button jpkpf-tab-reset-btn"
            data-tab="<?php echo esc_attr( $tab ); ?>"
            data-confirm="<?php esc_attr_e( 'Reset all CSS variable overrides in this tab to their defaults? This cannot be undone until you first save the current values.', 'jpkcom-post-filter' ); ?>"
        ><?php esc_html_e( 'Reset Tab to Defaults', 'jpkcom-post-filter' ); ?></button>
        <span class="jpkpf-tab-reset-hint"><?php esc_html_e( 'Clears all overrides in this tab. Click "Save Settings" to apply.', 'jpkcom-post-filter' ); ?></span>
    </div>
    <?php
}

/**
 * Render a row inside the settings grid (label + field)
 *
 * @since 1.0.0
 *
 * @param string $label      Field label (already translated).
 * @param string $field_html HTML of the form field.
 * @param string $desc       Optional description text (already translated).
 */
function jpkcom_postfilter_layout_row( string $label, string $field_html, string $desc = '' ): void {
    // Every field carries the id of its CSS variable.
    $id = preg_match( '/ id="(jpkpf-var-[a-z0-9-]+)"/', $field_html, $m ) === 1 ? $m[1] : '';

    echo '<label id="' . esc_attr( $id ) . '-label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
    echo $field_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    if ( $desc !== '' ) {
        echo '<p class="description" style="grid-column:2;">' . esc_html( $desc ) . '</p>';
    }
}

/**
 * Render: Layout page Tab 1 – Global
 *
 * @since 1.0.0
 *
 * @param array<string, mixed> $settings Saved layout settings.
 * @param array<string, string> $vars    Saved css_vars array.
 * @param array<string, string> $defs    CSS variable defaults.
 */
function jpkcom_postfilter_layout_tab_global( array $settings, array $vars, array $defs ): void {
    jpkcom_postfilter_layout_section_open( __( 'Primary Colors', 'jpkcom-post-filter' ) );

    ob_start();
    jpkcom_postfilter_render_color_field( 'primary', $vars['primary'] ?? '', $defs['primary'] );
    jpkcom_postfilter_layout_row( __( 'Primary Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'primary-hover', $vars['primary-hover'] ?? '', $defs['primary-hover'] );
    jpkcom_postfilter_layout_row( __( 'Primary Hover', 'jpkcom-post-filter' ), ob_get_clean() );

    jpkcom_postfilter_layout_section_close();

    jpkcom_postfilter_layout_section_open( __( 'Typography', 'jpkcom-post-filter' ) );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'font-size-base', $vars['font-size-base'] ?? '', $defs['font-size-base'] );
    jpkcom_postfilter_layout_row( __( 'Base Font Size', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'font-size-sm', $vars['font-size-sm'] ?? '', $defs['font-size-sm'] );
    jpkcom_postfilter_layout_row( __( 'Small Font Size', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_select_var_field( 'font-weight-medium', $vars['font-weight-medium'] ?? '', [
        'inherit' => __( 'Inherit', 'jpkcom-post-filter' ),
        '400'     => '400',
        '500'     => '500',
        '600'     => '600',
        '700'     => '700',
    ], $defs['font-weight-medium'] );
    jpkcom_postfilter_layout_row( __( 'Medium Font Weight', 'jpkcom-post-filter' ), ob_get_clean() );

    jpkcom_postfilter_layout_section_close();

    jpkcom_postfilter_layout_section_open( __( 'Spacing & Animation', 'jpkcom-post-filter' ) );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'gap', $vars['gap'] ?? '', $defs['gap'] );
    jpkcom_postfilter_layout_row( __( 'Gap (small)', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'gap-lg', $vars['gap-lg'] ?? '', $defs['gap-lg'] );
    jpkcom_postfilter_layout_row( __( 'Gap (large)', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'section-gap', $vars['section-gap'] ?? '', $defs['section-gap'] );
    jpkcom_postfilter_layout_row( __( 'Section Gap', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'transition', $vars['transition'] ?? '', $defs['transition'] );
    jpkcom_postfilter_layout_row( __( 'Transition', 'jpkcom-post-filter' ), ob_get_clean() );

    jpkcom_postfilter_layout_section_close();

    jpkcom_postfilter_layout_tab_reset_button( 'global' );
}

/**
 * Render: Layout page Tab 2 – Filter
 *
 * @since 1.0.0
 *
 * @param array<string, mixed>  $settings Saved layout settings.
 * @param array<string, string> $vars     Saved css_vars array.
 * @param array<string, string> $defs     CSS variable defaults.
 */
function jpkcom_postfilter_layout_tab_filter( array $settings, array $vars, array $defs ): void {
    $weight_options = [
        'inherit' => __( 'Inherit', 'jpkcom-post-filter' ),
        '400'     => '400',
        '500'     => '500',
        '600'     => '600',
        '700'     => '700',
    ];

    jpkcom_postfilter_layout_section_open( __( 'Filter Buttons', 'jpkcom-post-filter' ) );

    ob_start();
    jpkcom_postfilter_render_color_field( 'filter-bg', $vars['filter-bg'] ?? '', $defs['filter-bg'] );
    jpkcom_postfilter_layout_row( __( 'Background', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'filter-color', $vars['filter-color'] ?? '', $defs['filter-color'] );
    jpkcom_postfilter_layout_row( __( 'Text Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'filter-hover-bg', $vars['filter-hover-bg'] ?? '', $defs['filter-hover-bg'] );
    jpkcom_postfilter_layout_row( __( 'Hover Background', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'filter-hover-color', $vars['filter-hover-color'] ?? '', $defs['filter-hover-color'] );
    jpkcom_postfilter_layout_row( __( 'Hover Text Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'filter-active-bg', $vars['filter-active-bg'] ?? '', $defs['filter-active-bg'] );
    jpkcom_postfilter_layout_row( __( 'Active Background', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'filter-active-color', $vars['filter-active-color'] ?? '', $defs['filter-active-color'] );
    jpkcom_postfilter_layout_row( __( 'Active Text Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'filter-radius', $vars['filter-radius'] ?? '', $defs['filter-radius'] );
    jpkcom_postfilter_layout_row( __( 'Border Radius', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'padding', $vars['padding'] ?? '', $defs['padding'] );
    jpkcom_postfilter_layout_row( __( 'Padding', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'filter-btn-font-size', $vars['filter-btn-font-size'] ?? '', $defs['filter-btn-font-size'] );
    jpkcom_postfilter_layout_row( __( 'Button Font Size', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_select_var_field( 'filter-btn-font-weight', $vars['filter-btn-font-weight'] ?? '', $weight_options, $defs['filter-btn-font-weight'] );
    jpkcom_postfilter_layout_row( __( 'Button Font Weight', 'jpkcom-post-filter' ), ob_get_clean() );

    jpkcom_postfilter_layout_section_close();

    jpkcom_postfilter_layout_section_open( __( 'Filter Group Labels', 'jpkcom-post-filter' ) );

    ob_start();
    jpkcom_postfilter_render_color_field( 'filter-label-color', $vars['filter-label-color'] ?? '', $defs['filter-label-color'] );
    jpkcom_postfilter_layout_row( __( 'Label Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_select_var_field( 'filter-label-font-weight', $vars['filter-label-font-weight'] ?? '', $weight_options, $defs['filter-label-font-weight'] );
    jpkcom_postfilter_layout_row( __( 'Label Font Weight', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'filter-label-font-size', $vars['filter-label-font-size'] ?? '', $defs['filter-label-font-size'] );
    jpkcom_postfilter_layout_row( __( 'Label Font Size', 'jpkcom-post-filter' ), ob_get_clean() );

    jpkcom_postfilter_layout_section_close();

    jpkcom_postfilter_layout_section_open( __( 'Reset Button', 'jpkcom-post-filter' ) );

    ob_start();
    jpkcom_postfilter_render_color_field( 'reset-bg', $vars['reset-bg'] ?? '', $defs['reset-bg'] );
    jpkcom_postfilter_layout_row( __( 'Background', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'reset-color', $vars['reset-color'] ?? '', $defs['reset-color'] );
    jpkcom_postfilter_layout_row( __( 'Text Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'reset-border', $vars['reset-border'] ?? '', $defs['reset-border'] );
    jpkcom_postfilter_layout_row( __( 'Border Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'reset-radius', $vars['reset-radius'] ?? '', $defs['reset-radius'] );
    jpkcom_postfilter_layout_row( __( 'Border Radius', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'reset-hover-bg', $vars['reset-hover-bg'] ?? '', $defs['reset-hover-bg'] );
    jpkcom_postfilter_layout_row( __( 'Hover Background', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'reset-hover-color', $vars['reset-hover-color'] ?? '', $defs['reset-hover-color'] );
    jpkcom_postfilter_layout_row( __( 'Hover Text Color', 'jpkcom-post-filter' ), ob_get_clean() );

    jpkcom_postfilter_layout_section_close();

    jpkcom_postfilter_layout_section_open( __( 'Plus/Minus Icon', 'jpkcom-post-filter' ) );

    ob_start();
    jpkcom_postfilter_render_color_field( 'pm-color', $vars['pm-color'] ?? '', $defs['pm-color'] );
    jpkcom_postfilter_layout_row( __( 'Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'pm-font-size', $vars['pm-font-size'] ?? '', $defs['pm-font-size'] );
    jpkcom_postfilter_layout_row( __( 'Font Size', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_select_var_field( 'pm-font-weight', $vars['pm-font-weight'] ?? '', $weight_options, $defs['pm-font-weight'] );
    jpkcom_postfilter_layout_row( __( 'Font Weight', 'jpkcom-post-filter' ), ob_get_clean() );

    jpkcom_postfilter_layout_section_close();

    jpkcom_postfilter_layout_section_open( __( 'Dropdown Panel', 'jpkcom-post-filter' ) );

    ob_start();
    jpkcom_postfilter_render_color_field( 'dropdown-panel-bg', $vars['dropdown-panel-bg'] ?? '', $defs['dropdown-panel-bg'] );
    jpkcom_postfilter_layout_row( __( 'Background', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'dropdown-panel-border', $vars['dropdown-panel-border'] ?? '', $defs['dropdown-panel-border'] );
    jpkcom_postfilter_layout_row( __( 'Border Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'dropdown-panel-shadow', $vars['dropdown-panel-shadow'] ?? '', $defs['dropdown-panel-shadow'] );
    jpkcom_postfilter_layout_row( __( 'Box Shadow', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'dropdown-panel-radius', $vars['dropdown-panel-radius'] ?? '', $defs['dropdown-panel-radius'] );
    jpkcom_postfilter_layout_row( __( 'Border Radius', 'jpkcom-post-filter' ), ob_get_clean() );

    jpkcom_postfilter_layout_section_close();

    jpkcom_postfilter_layout_tab_reset_button( 'filter' );
}

/**
 * Render: Layout page Tab 3 – Posts
 *
 * @since 1.0.0
 *
 * @param array<string, mixed>  $settings Saved layout settings.
 * @param array<string, string> $vars     Saved css_vars array.
 * @param array<string, string> $defs     CSS variable defaults.
 */
function jpkcom_postfilter_layout_tab_posts( array $settings, array $vars, array $defs ): void {
    jpkcom_postfilter_layout_section_open( __( 'Card Layout', 'jpkcom-post-filter' ) );

    ob_start();
    jpkcom_postfilter_render_color_field( 'card-bg', $vars['card-bg'] ?? '', $defs['card-bg'] );
    jpkcom_postfilter_layout_row( __( 'Card Background', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'card-border', $vars['card-border'] ?? '', $defs['card-border'] );
    jpkcom_postfilter_layout_row( __( 'Card Border', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'card-shadow', $vars['card-shadow'] ?? '', $defs['card-shadow'] );
    jpkcom_postfilter_layout_row( __( 'Card Shadow', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'card-shadow-hover', $vars['card-shadow-hover'] ?? '', $defs['card-shadow-hover'] );
    jpkcom_postfilter_layout_row( __( 'Card Hover Shadow', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'card-radius', $vars['card-radius'] ?? '', $defs['card-radius'] );
    jpkcom_postfilter_layout_row( __( 'Card Radius', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'card-padding', $vars['card-padding'] ?? '', $defs['card-padding'] );
    jpkcom_postfilter_layout_row( __( 'Card Padding', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    ?><input type="number" id="jpkpf-var-grid-cols" name="jpkcom_postfilter_layout[css_vars][grid-cols]"
        value="<?php echo esc_attr( $vars['grid-cols'] ?? '' ); ?>"
        placeholder="<?php echo esc_attr( $defs['grid-cols'] ); ?>"
        min="1" max="6" class="small-text"><?php
    jpkcom_postfilter_layout_row( __( 'Grid Columns (desktop)', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    ?><input type="number" id="jpkpf-var-grid-cols-md" name="jpkcom_postfilter_layout[css_vars][grid-cols-md]"
        value="<?php echo esc_attr( $vars['grid-cols-md'] ?? '' ); ?>"
        placeholder="<?php echo esc_attr( $defs['grid-cols-md'] ); ?>"
        min="1" max="4" class="small-text"><?php
    jpkcom_postfilter_layout_row( __( 'Grid Columns (tablet)', 'jpkcom-post-filter' ), ob_get_clean(),
        __( 'Applies below 900px.', 'jpkcom-post-filter' ) );

    ob_start();
    ?><input type="number" id="jpkpf-var-grid-cols-sm" name="jpkcom_postfilter_layout[css_vars][grid-cols-sm]"
        value="<?php echo esc_attr( $vars['grid-cols-sm'] ?? '' ); ?>"
        placeholder="<?php echo esc_attr( $defs['grid-cols-sm'] ); ?>"
        min="1" max="2" class="small-text"><?php
    jpkcom_postfilter_layout_row( __( 'Grid Columns (mobile)', 'jpkcom-post-filter' ), ob_get_clean(),
        __( 'Applies below 600px.', 'jpkcom-post-filter' ) );

    jpkcom_postfilter_layout_section_close();

    jpkcom_postfilter_layout_section_open( __( 'Typography & Links', 'jpkcom-post-filter' ) );

    ob_start();
    jpkcom_postfilter_render_color_field( 'text-primary', $vars['text-primary'] ?? '', $defs['text-primary'] );
    jpkcom_postfilter_layout_row( __( 'Primary Text', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'text-secondary', $vars['text-secondary'] ?? '', $defs['text-secondary'] );
    jpkcom_postfilter_layout_row( __( 'Secondary Text', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'link-color', $vars['link-color'] ?? '', $defs['link-color'] );
    jpkcom_postfilter_layout_row( __( 'Link Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'link-hover', $vars['link-hover'] ?? '', $defs['link-hover'] );
    jpkcom_postfilter_layout_row( __( 'Link Hover', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'no-results-color', $vars['no-results-color'] ?? '', $defs['no-results-color'] );
    jpkcom_postfilter_layout_row( __( 'No Results Text', 'jpkcom-post-filter' ), ob_get_clean() );

    jpkcom_postfilter_layout_section_close();

    jpkcom_postfilter_layout_tab_reset_button( 'posts' );
}

/**
 * Render: Layout page Tab 4 – Pagination
 *
 * @since 1.0.0
 *
 * @param array<string, mixed>  $settings Saved layout settings.
 * @param array<string, string> $vars     Saved css_vars array.
 * @param array<string, string> $defs     CSS variable defaults.
 */
function jpkcom_postfilter_layout_tab_pagination( array $settings, array $vars, array $defs ): void {
    jpkcom_postfilter_layout_section_open( __( 'Pagination Buttons', 'jpkcom-post-filter' ) );

    echo '<p class="description" style="grid-column:1/-1;margin-bottom:8px;">'
        . esc_html__( 'Leave empty to inherit from Filter Button colors.', 'jpkcom-post-filter' )
        . '</p>';

    ob_start();
    jpkcom_postfilter_render_color_field( 'pagi-bg', $vars['pagi-bg'] ?? '', $defs['pagi-bg'] );
    jpkcom_postfilter_layout_row( __( 'Background', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'pagi-color', $vars['pagi-color'] ?? '', $defs['pagi-color'] );
    jpkcom_postfilter_layout_row( __( 'Text Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'pagi-hover-bg', $vars['pagi-hover-bg'] ?? '', $defs['pagi-hover-bg'] );
    jpkcom_postfilter_layout_row( __( 'Hover Background', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'pagi-hover-color', $vars['pagi-hover-color'] ?? '', $defs['pagi-hover-color'] );
    jpkcom_postfilter_layout_row( __( 'Hover Text Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'pagi-active-bg', $vars['pagi-active-bg'] ?? '', $defs['pagi-active-bg'] );
    jpkcom_postfilter_layout_row( __( 'Active Background', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_color_field( 'pagi-active-color', $vars['pagi-active-color'] ?? '', $defs['pagi-active-color'] );
    jpkcom_postfilter_layout_row( __( 'Active Text Color', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'pagi-radius', $vars['pagi-radius'] ?? '', $defs['pagi-radius'] );
    jpkcom_postfilter_layout_row( __( 'Border Radius', 'jpkcom-post-filter' ), ob_get_clean() );

    ob_start();
    jpkcom_postfilter_render_text_var_field( 'pagi-font-size', $vars['pagi-font-size'] ?? '', $defs['pagi-font-size'] );
    jpkcom_postfilter_layout_row( __( 'Font Size', 'jpkcom-post-filter' ), ob_get_clean() );

    jpkcom_postfilter_layout_section_close();

    jpkcom_postfilter_layout_tab_reset_button( 'pagination' );
}

/**
 * Render: Layout page Tab 5 – Color Schemes
 *
 * @since 1.0.0
 *
 * @param array<string, mixed> $settings Saved layout settings.
 */
function jpkcom_postfilter_layout_tab_schemes( array $settings ): void {
    $current_scheme = $settings['color_scheme'] ?? 'default';

    $schemes = [
        'default'  => [
            'name'    => __( 'Default', 'jpkcom-post-filter' ),
            'desc'    => __( 'WordPress blue accent, light backgrounds.', 'jpkcom-post-filter' ),
            'preview' => 'default',
        ],
        'dark'     => [
            'name'    => __( 'Dark', 'jpkcom-post-filter' ),
            'desc'    => __( 'Dark backgrounds, light texts, blue accent.', 'jpkcom-post-filter' ),
            'preview' => 'dark',
        ],
        'contrast' => [
            'name'    => __( 'Contrast', 'jpkcom-post-filter' ),
            'desc'    => __( 'Red reset button for stronger visual differentiation.', 'jpkcom-post-filter' ),
            'preview' => 'contrast',
        ],
        'mono'     => [
            'name'    => __( 'Monochrome', 'jpkcom-post-filter' ),
            'desc'    => __( 'Black, white and grey only – no color accent.', 'jpkcom-post-filter' ),
            'preview' => 'mono',
        ],
    ];
    ?>
    <p><?php esc_html_e( 'Choose a predefined color scheme. Your custom CSS variable overrides (other tabs) are applied on top of the selected scheme.', 'jpkcom-post-filter' ); ?></p>
    <div class="jpkpf-scheme-cards">
        <?php foreach ( $schemes as $key => $scheme ) : ?>
            <div class="jpkpf-scheme-card">
                <input
                    type="radio"
                    name="jpkcom_postfilter_layout[color_scheme]"
                    id="jpkpf_scheme_<?php echo esc_attr( $key ); ?>"
                    value="<?php echo esc_attr( $key ); ?>"
                    <?php checked( $current_scheme, $key ); ?>
                >
                <div class="jpkpf-scheme-card-inner">
                    <div class="jpkpf-scheme-preview jpkpf-scheme-preview--<?php echo esc_attr( $scheme['preview'] ); ?>">
                        <span></span><span></span><span></span><span></span>
                    </div>
                    <strong class="jpkpf-scheme-name"><label for="jpkpf_scheme_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $scheme['name'] ); ?></label></strong>
                    <p class="description" style="text-align:center;margin:4px 0 0;font-size:11px;"><?php echo esc_html( $scheme['desc'] ); ?></p>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php
}

/**
 * Render: Layout page Tab 6 – Advanced
 *
 * @since 1.0.0
 *
 * @param array<string, mixed> $settings Saved layout settings.
 */
function jpkcom_postfilter_layout_tab_advanced( array $settings ): void {
    $stylesheet_mode = $settings['stylesheet_mode'] ?? 'full';
    $reset_mode      = $settings['reset_button_mode'] ?? 'on_selection';
    $pagination_pos  = $settings['pagination_position'] ?? 'below';
    $plus_minus      = ! empty( $settings['plus_minus_mode'] );
    $no_underline    = ! empty( $settings['force_no_underline'] );
    $show_more       = ! empty( $settings['show_more_enabled'] );
    $show_threshold  = (int) ( $settings['show_more_threshold'] ?? 10 );
    $custom_css      = $settings['custom_css'] ?? '';

    $stylesheet_modes = [
        'full'      => [
            'label' => __( 'Full stylesheet', 'jpkcom-post-filter' ),
            'desc'  => __( 'Loads the complete plugin CSS (layout + variables).', 'jpkcom-post-filter' ),
        ],
        'vars_only' => [
            'label' => __( 'Variables only', 'jpkcom-post-filter' ),
            'desc'  => __( 'Outputs only the :root CSS variable block as inline style. Your theme handles all layout CSS.', 'jpkcom-post-filter' ),
        ],
        'disabled'  => [
            'label' => __( 'Disabled', 'jpkcom-post-filter' ),
            'desc'  => __( 'No CSS is loaded at all. Fully self-managed styling.', 'jpkcom-post-filter' ),
        ],
    ];

    $reset_modes = [
        'always'       => [
            'label' => __( 'Always visible', 'jpkcom-post-filter' ),
            'desc'  => __( 'The reset button is always shown, even when no filters are active.', 'jpkcom-post-filter' ),
        ],
        'on_selection' => [
            'label' => __( 'On selection', 'jpkcom-post-filter' ),
            'desc'  => __( 'The reset button appears only when at least one filter is active.', 'jpkcom-post-filter' ),
        ],
        'never'        => [
            'label' => __( 'Never', 'jpkcom-post-filter' ),
            'desc'  => __( 'The reset button is never shown.', 'jpkcom-post-filter' ),
        ],
    ];

    $pagination_positions = [
        'below' => [
            'label' => __( 'Below posts', 'jpkcom-post-filter' ),
            'desc'  => __( 'Pagination appears after the post list (default).', 'jpkcom-post-filter' ),
        ],
        'above' => [
            'label' => __( 'Above posts', 'jpkcom-post-filter' ),
            'desc'  => __( 'Pagination appears before the post list.', 'jpkcom-post-filter' ),
        ],
        'both'  => [
            'label' => __( 'Above and below posts', 'jpkcom-post-filter' ),
            'desc'  => __( 'Pagination appears both before and after the post list.', 'jpkcom-post-filter' ),
        ],
    ];
    ?>

    <div class="jpkpf-settings-section">
        <h3><?php esc_html_e( 'Stylesheet Mode', 'jpkcom-post-filter' ); ?></h3>
        <fieldset>
            <legend class="screen-reader-text"><?php esc_html_e( 'Stylesheet Mode', 'jpkcom-post-filter' ); ?></legend>
            <?php foreach ( $stylesheet_modes as $key => $opt ) : ?>
                <label style="display:block;margin-bottom:6px;">
                    <input
                        type="radio"
                        name="jpkcom_postfilter_layout[stylesheet_mode]"
                        value="<?php echo esc_attr( $key ); ?>"
                        <?php checked( $stylesheet_mode, $key ); ?>
                    >
                    <strong><?php echo esc_html( $opt['label'] ); ?></strong>
                    <span style="color:#646970;margin-left:4px;">– <?php echo esc_html( $opt['desc'] ); ?></span>
                </label>
            <?php endforeach; ?>
        </fieldset>

        <hr style="margin:16px 0;">

        <label style="display:block;margin-bottom:8px;">
            <input
                type="checkbox"
                name="jpkcom_postfilter_layout[assets_on_demand]"
                value="1"
                <?php checked( ! empty( $settings['assets_on_demand'] ) ); ?>
            >
            <strong><?php esc_html_e( 'Load CSS and JavaScript only where needed', 'jpkcom-post-filter' ); ?></strong>
        </label>
        <p class="description">
            <?php esc_html_e( 'Loads the files only on pages with a filter bar, post list or pagination of this plugin. Leave this off if a filter is loaded later, for example in a popup.', 'jpkcom-post-filter' ); ?>
        </p>
    </div>

    <div class="jpkpf-settings-section">
        <h3><?php esc_html_e( 'Filter Interaction', 'jpkcom-post-filter' ); ?></h3>

        <p style="font-weight:600;margin-bottom:4px;"><?php esc_html_e( 'Reset Button Visibility', 'jpkcom-post-filter' ); ?></p>
        <fieldset>
            <legend class="screen-reader-text"><?php esc_html_e( 'Reset Button', 'jpkcom-post-filter' ); ?></legend>
            <?php foreach ( $reset_modes as $key => $opt ) : ?>
                <label style="display:block;margin-bottom:6px;">
                    <input
                        type="radio"
                        name="jpkcom_postfilter_layout[reset_button_mode]"
                        value="<?php echo esc_attr( $key ); ?>"
                        <?php checked( $reset_mode, $key ); ?>
                    >
                    <strong><?php echo esc_html( $opt['label'] ); ?></strong>
                    <span style="color:#646970;margin-left:4px;">– <?php echo esc_html( $opt['desc'] ); ?></span>
                </label>
            <?php endforeach; ?>
        </fieldset>

        <hr style="margin:16px 0;">

        <label style="display:block;margin-bottom:8px;">
            <input
                type="checkbox"
                name="jpkcom_postfilter_layout[plus_minus_mode]"
                value="1"
                <?php checked( $plus_minus ); ?>
            >
            <strong><?php esc_html_e( 'Plus/Minus Mode', 'jpkcom-post-filter' ); ?></strong>
        </label>
        <p class="description" style="margin-bottom:16px;">
            <?php esc_html_e( 'Adds a +/– icon to each filter button. Clicking the label selects a filter exclusively; clicking + adds it to the selection.', 'jpkcom-post-filter' ); ?>
        </p>

        <label style="display:block;margin-bottom:8px;">
            <input
                type="checkbox"
                name="jpkcom_postfilter_layout[force_no_underline]"
                value="1"
                <?php checked( $no_underline ); ?>
            >
            <strong><?php esc_html_e( 'Force no underline', 'jpkcom-post-filter' ); ?></strong>
        </label>
        <p class="description" style="margin-bottom:16px;">
            <?php esc_html_e( 'Adds text-decoration: none !important to all filter buttons and icons. Use this when your theme forces underlines on links.', 'jpkcom-post-filter' ); ?>
        </p>

        <label style="display:block;margin-bottom:8px;">
            <input
                type="checkbox"
                name="jpkcom_postfilter_layout[show_more_enabled]"
                value="1"
                <?php checked( $show_more ); ?>
            >
            <strong><?php esc_html_e( 'Show More Button (…)', 'jpkcom-post-filter' ); ?></strong>
        </label>
        <label style="display:flex;align-items:center;gap:8px;margin-bottom:8px;">
            <span><?php esc_html_e( 'Show button when group has more than', 'jpkcom-post-filter' ); ?></span>
            <input
                type="number"
                name="jpkcom_postfilter_layout[show_more_threshold]"
                value="<?php echo esc_attr( (string) $show_threshold ); ?>"
                min="1"
                max="100"
                style="width:70px;"
            >
            <span><?php esc_html_e( 'filters', 'jpkcom-post-filter' ); ?></span>
        </label>
        <p class="description">
            <?php esc_html_e( 'Not available in Dropdown layout.', 'jpkcom-post-filter' ); ?>
        </p>
    </div>

    <div class="jpkpf-settings-section">
        <h3><?php esc_html_e( 'Pagination Position', 'jpkcom-post-filter' ); ?></h3>
        <fieldset>
            <legend class="screen-reader-text"><?php esc_html_e( 'Pagination Position', 'jpkcom-post-filter' ); ?></legend>
            <?php foreach ( $pagination_positions as $key => $opt ) : ?>
                <label style="display:block;margin-bottom:6px;">
                    <input
                        type="radio"
                        name="jpkcom_postfilter_layout[pagination_position]"
                        value="<?php echo esc_attr( $key ); ?>"
                        <?php checked( $pagination_pos, $key ); ?>
                    >
                    <strong><?php echo esc_html( $opt['label'] ); ?></strong>
                    <span style="color:#646970;margin-left:4px;">– <?php echo esc_html( $opt['desc'] ); ?></span>
                </label>
            <?php endforeach; ?>
        </fieldset>
        <p class="description"><?php esc_html_e( 'Applies to auto-injection only. Shortcode pagination is placed manually.', 'jpkcom-post-filter' ); ?></p>
    </div>

    <div class="jpkpf-settings-section">
        <h3><label for="jpkcom_postfilter_custom_css"><?php esc_html_e( 'Custom CSS', 'jpkcom-post-filter' ); ?></label></h3>
        <textarea
            id="jpkcom_postfilter_custom_css"
            name="jpkcom_postfilter_layout[custom_css]"
            rows="10"
            class="large-text code"
            spellcheck="false"
        ><?php echo esc_textarea( $custom_css ); ?></textarea>
        <p class="description"><?php esc_html_e( 'Additional CSS rules appended after the plugin\'s stylesheet. Avoid using !important.', 'jpkcom-post-filter' ); ?></p>
    </div>
    <?php
}



// ---------------------------------------------------------------------------
// Field rendering callbacks – Cache
// ---------------------------------------------------------------------------

/**
 * Render: Object Cache checkbox
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_field_object_cache_enabled(): void {
    $settings = jpkcom_postfilter_settings_get_group( 'cache' );
    $value    = $settings['object_cache_enabled'] ?? true;
    ?>
    <?php // Unchecked boxes send nothing, and the sanitizer reads a missing key as the default - where that default is on, the box could never be switched off (1.7.1). ?>
    <input type="hidden" name="jpkcom_postfilter_cache[object_cache_enabled]" value="0">
    <label>
        <input
            type="checkbox"
            name="jpkcom_postfilter_cache[object_cache_enabled]"
            value="1"
            <?php checked( $value ); ?>
        >
        <?php esc_html_e( 'Enable WordPress Object Cache for query results', 'jpkcom-post-filter' ); ?>
    </label>
    <?php
}

/**
 * Render: Transient Cache checkbox
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_field_transient_cache_enabled(): void {
    $settings = jpkcom_postfilter_settings_get_group( 'cache' );
    $value    = $settings['transient_cache_enabled'] ?? true;
    ?>
    <?php // Unchecked boxes send nothing, and the sanitizer reads a missing key as the default - where that default is on, the box could never be switched off (1.7.1). ?>
    <input type="hidden" name="jpkcom_postfilter_cache[transient_cache_enabled]" value="0">
    <label>
        <input
            type="checkbox"
            name="jpkcom_postfilter_cache[transient_cache_enabled]"
            value="1"
            <?php checked( $value ); ?>
        >
        <?php esc_html_e( 'Enable transient caching for taxonomy term lists', 'jpkcom-post-filter' ); ?>
    </label>
    <?php
}

/**
 * Render: Cache TTL number field
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_field_cache_ttl(): void {
    $settings = jpkcom_postfilter_settings_get_group( 'cache' );
    $value    = $settings['cache_ttl'] ?? HOUR_IN_SECONDS;
    ?>
    <input
        type="number"
        id="jpkcom_postfilter_cache_ttl"
        name="jpkcom_postfilter_cache[cache_ttl]"
        value="<?php echo esc_attr( (string) $value ); ?>"
        min="60"
        step="60"
        class="regular-text"
    >
    <p class="description">
        <?php
        printf(
            /* translators: 1: seconds value, 2: human readable */
            esc_html__( 'Transient cache TTL in seconds. Current: %1$d seconds (%2$s)', 'jpkcom-post-filter' ),
            (int) $value,
            esc_html( human_time_diff( 0, (int) $value ) )
        );
        ?>
    </p>
    <?php
}


// ---------------------------------------------------------------------------
// Page rendering callbacks
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_settings_has_error' ) ) {
    /**
     * Did options.php hand back an error for this settings slug?
     *
     * get_settings_errors() moves the errors from the redirect transient into
     * the global list, so settings_errors() still prints them afterwards.
     *
     * @since 1.6.0
     *
     * @param string $setting Settings error slug.
     * @return bool
     */
    function jpkcom_postfilter_settings_has_error( string $setting ): bool {
        foreach ( get_settings_errors( $setting ) as $error ) {
            if ( ( $error['type'] ?? '' ) === 'error' ) {
                return true;
            }
        }
        return false;
    }
}

/**
 * Render: General Settings page
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_page_general(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    // Handle cache clear action
    if ( isset( $_POST['jpkcom_postfilter_action'] ) && $_POST['jpkcom_postfilter_action'] === 'flush_rewrite' ) {
        check_admin_referer( 'jpkcom_postfilter_flush_rewrite' );
        flush_rewrite_rules();
        add_settings_error( 'jpkcom_postfilter_general_messages', 'flushed', __( 'Rewrite rules flushed.', 'jpkcom-post-filter' ), 'success' );
    }

    // Not when the save was refused (managed .htaccess, includes/htaccess-sync.php).
    if ( isset( $_GET['settings-updated'] ) && ! jpkcom_postfilter_settings_has_error( 'jpkcom_postfilter_general_messages' ) ) {
        add_settings_error( 'jpkcom_postfilter_general_messages', 'saved', __( 'Settings saved.', 'jpkcom-post-filter' ), 'success' );
    }

    settings_errors( 'jpkcom_postfilter_general_messages' );
    ?>
    <div class="wrap">
        <h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

        <form method="post" action="options.php">
            <?php
            settings_fields( 'jpkcom_postfilter_general' );
            do_settings_sections( 'jpkcom-post-filter' );
            submit_button();
            ?>
        </form>

        <hr>
        <h2><?php esc_html_e( 'Rewrite Rules', 'jpkcom-post-filter' ); ?></h2>
        <p><?php esc_html_e( 'The plugin updates the rewrite rules by itself when the settings change. Use this button if filter pages still answer with a 404.', 'jpkcom-post-filter' ); ?></p>
        <form method="post">
            <?php wp_nonce_field( 'jpkcom_postfilter_flush_rewrite' ); ?>
            <input type="hidden" name="jpkcom_postfilter_action" value="flush_rewrite">
            <?php submit_button( __( 'Flush Rewrite Rules', 'jpkcom-post-filter' ), 'secondary' ); ?>
        </form>
    </div>
    <?php
}

/**
 * Render: Filter Groups page
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_page_filter_groups(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    if ( isset( $_GET['settings-updated'] ) && ! jpkcom_postfilter_settings_has_error( 'jpkcom_postfilter_filter_groups_messages' ) ) {
        add_settings_error( 'jpkcom_postfilter_filter_groups_messages', 'saved', __( 'Filter groups saved.', 'jpkcom-post-filter' ), 'success' );
    }

    settings_errors( 'jpkcom_postfilter_filter_groups_messages' );

    $settings            = jpkcom_postfilter_settings_get_group( 'filter_groups' );
    $groups              = $settings['groups'] ?? [];
    $all_taxonomies      = get_taxonomies( [ 'show_ui' => true ], 'objects' );
    $all_post_types      = get_post_types( [ 'public' => true ], 'objects' );
    $enabled_post_types  = (array) jpkcom_postfilter_settings_get( 'general', 'enabled_post_types', [ 'post' ] );
    ?>
    <div class="wrap">
        <h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
        <p><?php esc_html_e( 'Configure which taxonomies are used as filter groups. The order here determines the URL segment order.', 'jpkcom-post-filter' ); ?></p>

        <form method="post" action="options.php">
            <?php settings_fields( 'jpkcom_postfilter_filter_groups' ); ?>

            <div id="jpkcom-filter-groups-list" data-next-index="<?php echo esc_attr( (string) count( $groups ) ); ?>">

                <p class="description" id="jpkcom-groups-empty-msg"<?php echo ! empty( $groups ) ? ' style="display:none;"' : ''; ?>>
                    <?php esc_html_e( 'No filter groups configured yet. Click "Add Filter Group" below.', 'jpkcom-post-filter' ); ?>
                </p>

                <?php foreach ( $groups as $index => $group ) : ?>
                    <div class="jpkcom-filter-group postbox" style="padding: 12px; margin-bottom: 12px;">
                        <div class="jpkcom-group-header">
                            <span class="jpkcom-segment-badge"></span>
                        </div>
                        <table class="form-table" role="presentation">
                            <tr>
                                <th><?php esc_html_e( 'Custom Taxonomy', 'jpkcom-post-filter' ); ?></th>
                                <td>
                                    <input type="hidden"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][custom]"
                                        value="0">
                                    <label>
                                        <input type="checkbox"
                                            name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][custom]"
                                            value="1"
                                            class="jpkcom-custom-toggle"
                                            <?php checked( ! empty( $group['custom'] ) ); ?>>
                                        <?php esc_html_e( 'Register as new WordPress taxonomy', 'jpkcom-post-filter' ); ?>
                                    </label>
                                    <p class="description"><?php esc_html_e( 'Enable only if this taxonomy does not yet exist in WordPress.', 'jpkcom-post-filter' ); ?></p>
                                </td>
                            </tr>
                            <tr class="jpkcom-taxonomy-text-row"<?php echo empty( $group['custom'] ) ? ' style="display:none;"' : ''; ?>>
                                <th><?php esc_html_e( 'Taxonomy Slug', 'jpkcom-post-filter' ); ?> <abbr title="<?php esc_attr_e( 'Required', 'jpkcom-post-filter' ); ?>">*</abbr></th>
                                <td>
                                    <input type="text"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][taxonomy]"
                                        value="<?php echo esc_attr( (string) ( $group['taxonomy'] ?? '' ) ); ?>"
                                        class="regular-text"
                                        required
                                        <?php echo empty( $group['custom'] ) ? 'disabled' : ''; ?>>
                                    <p class="description"><?php esc_html_e( 'Required. Unique slug for the new taxonomy, lowercase letters and hyphens only (e.g. "meine-themen").', 'jpkcom-post-filter' ); ?></p>
                                </td>
                            </tr>
                            <tr class="jpkcom-taxonomy-select-row"<?php echo ! empty( $group['custom'] ) ? ' style="display:none;"' : ''; ?>>
                                <th><?php esc_html_e( 'Taxonomy', 'jpkcom-post-filter' ); ?></th>
                                <td>
                                    <select name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][taxonomy]"
                                            <?php echo ! empty( $group['custom'] ) ? 'disabled' : ''; ?>>
                                        <?php
                                        // Not in the list below: registered by a plugin that is
                                        // switched off for a while, or without an admin screen.
                                        // Without its own entry the browser would submit the first
                                        // one and the next save would change the filter group.
                                        $current_tax = (string) ( $group['taxonomy'] ?? '' );
                                        if ( $current_tax !== '' && ! isset( $all_taxonomies[ $current_tax ] ) ) :
                                            $tax_object = get_taxonomy( $current_tax );
                                        ?>
                                            <option value="<?php echo esc_attr( $current_tax ); ?>" selected>
                                                <?php echo esc_html( (string) ( $tax_object->labels->singular_name ?? $current_tax ) ); ?>
                                                <?php
                                                echo $tax_object
                                                    ? '(' . esc_html( $current_tax ) . ')'
                                                    : esc_html__( '(not registered at the moment)', 'jpkcom-post-filter' );
                                                ?>
                                            </option>
                                        <?php endif; ?>
                                        <?php foreach ( $all_taxonomies as $tax ) : ?>
                                            <option value="<?php echo esc_attr( $tax->name ); ?>" <?php selected( (string) ( $group['taxonomy'] ?? '' ), $tax->name ); ?>>
                                                <?php echo esc_html( $tax->labels->singular_name ?? $tax->name ); ?>
                                                (<?php echo esc_html( $tax->name ); ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <p class="description"><?php esc_html_e( 'Select the existing WordPress taxonomy to use as filter.', 'jpkcom-post-filter' ); ?></p>
                                </td>
                            </tr>
                            <tr class="jpkcom-slug-row"<?php echo empty( $group['custom'] ) ? ' style="display:none;"' : ''; ?>>
                                <th><?php esc_html_e( 'Rewrite Slug', 'jpkcom-post-filter' ); ?></th>
                                <td>
                                    <input type="text"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][slug]"
                                        value="<?php echo esc_attr( (string) ( $group['slug'] ?? '' ) ); ?>"
                                        class="regular-text">
                                    <p class="description"><?php esc_html_e( 'URL rewrite slug for this custom taxonomy (e.g. "my-topics"). Defaults to the taxonomy name if left empty.', 'jpkcom-post-filter' ); ?></p>
                                </td>
                            </tr>
                            <tr class="jpkcom-hierarchical-row"<?php echo empty( $group['custom'] ) ? ' style="display:none;"' : ''; ?>>
                                <th><?php esc_html_e( 'Type', 'jpkcom-post-filter' ); ?></th>
                                <td>
                                    <input type="hidden"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][hierarchical]"
                                        value="0">
                                    <label>
                                        <input type="checkbox"
                                            name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][hierarchical]"
                                            value="1"
                                            <?php checked( ! empty( $group['hierarchical'] ) ); ?>>
                                        <?php esc_html_e( 'Hierarchical (like categories, with parent/child terms)', 'jpkcom-post-filter' ); ?>
                                    </label>
                                    <p class="description"><?php esc_html_e( 'Uncheck for tag-like behaviour (flat list, no parent/child).', 'jpkcom-post-filter' ); ?></p>
                                </td>
                            </tr>
                            <tr class="jpkcom-custom-row"<?php echo empty( $group['custom'] ) ? ' style="display:none;"' : ''; ?>>
                                <th><?php esc_html_e( 'Public', 'jpkcom-post-filter' ); ?></th>
                                <td>
                                    <input type="hidden"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][public]"
                                        value="0">
                                    <label>
                                        <input type="checkbox"
                                            name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][public]"
                                            value="1"
                                            <?php checked( (bool) ( $group['public'] ?? true ) ); ?>>
                                        <?php esc_html_e( 'Enable term archive pages (public = true)', 'jpkcom-post-filter' ); ?>
                                    </label>
                                    <p class="description"><?php esc_html_e( 'Enables frontend URLs for individual terms (e.g. /my-taxonomy/my-term/). Note: WordPress does not create a taxonomy index page — only per-term archives are generated. Disable for purely internal taxonomies.', 'jpkcom-post-filter' ); ?></p>
                                </td>
                            </tr>
                            <tr class="jpkcom-custom-row"<?php echo empty( $group['custom'] ) ? ' style="display:none;"' : ''; ?>>
                                <th><?php esc_html_e( 'Admin Column', 'jpkcom-post-filter' ); ?></th>
                                <td>
                                    <input type="hidden"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][show_admin_column]"
                                        value="0">
                                    <label>
                                        <input type="checkbox"
                                            name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][show_admin_column]"
                                            value="1"
                                            <?php checked( (bool) ( $group['show_admin_column'] ?? true ) ); ?>>
                                        <?php esc_html_e( 'Show as column in post list (show_admin_column = true)', 'jpkcom-post-filter' ); ?>
                                    </label>
                                    <p class="description"><?php esc_html_e( 'Adds a column for this taxonomy to the post list table in the WordPress admin.', 'jpkcom-post-filter' ); ?></p>
                                </td>
                            </tr>
                            <tr class="jpkcom-custom-row"<?php echo empty( $group['custom'] ) ? ' style="display:none;"' : ''; ?>>
                                <th><?php esc_html_e( 'REST API', 'jpkcom-post-filter' ); ?></th>
                                <td>
                                    <input type="hidden"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][show_in_rest]"
                                        value="0">
                                    <label>
                                        <input type="checkbox"
                                            name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][show_in_rest]"
                                            value="1"
                                            <?php checked( (bool) ( $group['show_in_rest'] ?? true ) ); ?>>
                                        <?php esc_html_e( 'Expose in REST API (show_in_rest = true)', 'jpkcom-post-filter' ); ?>
                                    </label>
                                    <p class="description"><?php esc_html_e( 'Required for the Block Editor (Gutenberg). Disable only for purely server-side workflows.', 'jpkcom-post-filter' ); ?></p>
                                </td>
                            </tr>
                            <tr>
                                <th><?php esc_html_e( 'Post Types', 'jpkcom-post-filter' ); ?></th>
                                <td>
                                    <?php
                                    $selected_pt = isset( $group['post_types'] ) && is_array( $group['post_types'] )
                                        ? $group['post_types']
                                        : [];
                                    foreach ( jpkcom_postfilter_post_type_choices( $selected_pt ) as $name => $choice ) :
                                    ?>
                                    <label style="display:inline-block; margin-right:12px;">
                                        <input type="checkbox"
                                            name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][post_types][]"
                                            value="<?php echo esc_attr( $name ); ?>"
                                            <?php checked( in_array( $name, $selected_pt, true ) ); ?>>
                                        <?php echo esc_html( $choice['label'] ); ?>
                                        <small>(<?php echo esc_html( $name ); ?>)</small>
                                        <?php jpkcom_postfilter_missing_note( $choice['missing'] ); ?>
                                    </label>
                                    <?php endforeach; ?>
                                    <p class="description"><?php esc_html_e( 'On which archive pages should this filter group appear? Leave empty = all enabled post types. For new (custom) taxonomies this also determines for which post types the taxonomy is registered in WordPress.', 'jpkcom-post-filter' ); ?></p>
                                </td>
                            </tr>
                            <tr>
                                <th><?php esc_html_e( 'Label', 'jpkcom-post-filter' ); ?></th>
                                <td>
                                    <input type="text"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][label]"
                                        value="<?php echo esc_attr( (string) ( $group['label'] ?? '' ) ); ?>"
                                        class="regular-text">
                                    <p class="description"><?php esc_html_e( 'Shown in the filter bar and (for custom taxonomies) in the WordPress backend.', 'jpkcom-post-filter' ); ?></p>
                                </td>
                            </tr>
                            <tr class="jpkcom-custom-row"<?php echo empty( $group['custom'] ) ? ' style="display:none;"' : ''; ?>>
                                <th><?php esc_html_e( 'Plural Label', 'jpkcom-post-filter' ); ?></th>
                                <td>
                                    <input type="text"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][label_plural]"
                                        value="<?php echo esc_attr( (string) ( $group['label_plural'] ?? '' ) ); ?>"
                                        class="regular-text">
                                    <p class="description"><?php esc_html_e( 'Used in the WordPress backend, e.g. as menu name. Leave empty to use the label.', 'jpkcom-post-filter' ); ?></p>
                                </td>
                            </tr>
                            <tr>
                                <th><?php esc_html_e( 'Order', 'jpkcom-post-filter' ); ?></th>
                                <td>
                                    <input type="number"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][order]"
                                        value="<?php echo esc_attr( (string) ( $group['order'] ?? $index ) ); ?>"
                                        min="0" class="small-text">
                                </td>
                            </tr>
                            <tr>
                                <th><?php esc_html_e( 'Enabled', 'jpkcom-post-filter' ); ?></th>
                                <td>
                                    <input type="hidden"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][enabled]"
                                        value="0">
                                    <input type="checkbox"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][enabled]"
                                        value="1" <?php checked( ! empty( $group['enabled'] ) ); ?>>
                                </td>
                            </tr>
                            <tr>
                                <td colspan="2">
                                    <input type="hidden"
                                        name="jpkcom_postfilter_filter_groups[groups][<?php echo $index; ?>][hide_empty]"
                                        value="<?php echo esc_attr( (string) ( $group['hide_empty'] ?? '1' ) ); ?>">
                                </td>
                            </tr>
                        </table>
                        <div style="padding: 4px 0; display:flex; align-items:flex-start; flex-wrap:wrap; gap:10px;">
                            <button type="button" class="button button-link-delete jpkcom-remove-group">
                                <?php esc_html_e( 'Remove Group', 'jpkcom-post-filter' ); ?>
                            </button>
                            <span class="jpkcom-remove-custom-warning"<?php echo empty( $group['custom'] ) ? ' style="display:none;"' : ''; ?> aria-live="polite">
                                <strong style="color:#d63638;">&#9888; <?php esc_html_e( 'Removing this group unregisters the custom taxonomy: its archive pages stop working and its terms can no longer be edited. The terms and their assignments stay in the database and come back with a custom taxonomy of the same slug.', 'jpkcom-post-filter' ); ?></strong>
                            </span>
                        </div>
                    </div>
                <?php endforeach; ?>

            </div><!-- #jpkcom-filter-groups-list -->

            <p>
                <button type="button" id="jpkcom-add-filter-group" class="button button-primary">
                    <?php esc_html_e( '+ Add Filter Group', 'jpkcom-post-filter' ); ?>
                </button>
            </p>

            <?php submit_button( __( 'Save Filter Groups', 'jpkcom-post-filter' ) ); ?>
        </form>

    </div><!-- .wrap -->

    <?php
    // Group template – outside the <form> so its inputs are never submitted as-is.
    // JavaScript clones this, replaces __INDEX__ with a real index, and appends
    // the clone into #jpkcom-filter-groups-list (which is inside the form).
    ?>
    <div id="jpkcom-filter-group-template" style="display:none;" aria-hidden="true">
        <div class="jpkcom-filter-group postbox" style="padding: 12px; margin-bottom: 12px;">
            <div class="jpkcom-group-header">
                <span class="jpkcom-segment-badge"></span>
            </div>
            <table class="form-table" role="presentation">
                <tr>
                    <th><?php esc_html_e( 'Custom Taxonomy', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <input type="hidden"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][custom]"
                            value="0">
                        <label>
                            <input type="checkbox"
                                name="jpkcom_postfilter_filter_groups[groups][__INDEX__][custom]"
                                value="1"
                                class="jpkcom-custom-toggle">
                            <?php esc_html_e( 'Register as new WordPress taxonomy', 'jpkcom-post-filter' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Enable only if this taxonomy does not yet exist in WordPress.', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr class="jpkcom-taxonomy-text-row" style="display:none;">
                    <th><?php esc_html_e( 'Taxonomy Slug', 'jpkcom-post-filter' ); ?> <abbr title="<?php esc_attr_e( 'Required', 'jpkcom-post-filter' ); ?>">*</abbr></th>
                    <td>
                        <input type="text"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][taxonomy]"
                            value="" class="regular-text" required disabled>
                        <p class="description"><?php esc_html_e( 'Required. Unique slug for the new taxonomy, lowercase letters and hyphens only (e.g. "meine-themen").', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr class="jpkcom-taxonomy-select-row">
                    <th><?php esc_html_e( 'Taxonomy', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <select name="jpkcom_postfilter_filter_groups[groups][__INDEX__][taxonomy]">
                            <?php foreach ( $all_taxonomies as $tax ) : ?>
                                <option value="<?php echo esc_attr( $tax->name ); ?>">
                                    <?php echo esc_html( $tax->labels->singular_name ?? $tax->name ); ?>
                                    (<?php echo esc_html( $tax->name ); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php esc_html_e( 'Select the existing WordPress taxonomy to use as filter.', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr class="jpkcom-slug-row" style="display:none;">
                    <th><?php esc_html_e( 'Rewrite Slug', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <input type="text"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][slug]"
                            value="" class="regular-text">
                        <p class="description"><?php esc_html_e( 'URL rewrite slug for this custom taxonomy (e.g. "my-topics"). Defaults to the taxonomy name if left empty.', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr class="jpkcom-hierarchical-row" style="display:none;">
                    <th><?php esc_html_e( 'Type', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <input type="hidden"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][hierarchical]"
                            value="0">
                        <label>
                            <input type="checkbox"
                                name="jpkcom_postfilter_filter_groups[groups][__INDEX__][hierarchical]"
                                value="1">
                            <?php esc_html_e( 'Hierarchical (like categories, with parent/child terms)', 'jpkcom-post-filter' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Uncheck for tag-like behaviour (flat list, no parent/child).', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr class="jpkcom-custom-row" style="display:none;">
                    <th><?php esc_html_e( 'Public', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <input type="hidden"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][public]"
                            value="0">
                        <label>
                            <input type="checkbox"
                                name="jpkcom_postfilter_filter_groups[groups][__INDEX__][public]"
                                value="1" checked>
                            <?php esc_html_e( 'Enable term archive pages (public = true)', 'jpkcom-post-filter' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Enables frontend URLs for individual terms (e.g. /my-taxonomy/my-term/). Note: WordPress does not create a taxonomy index page — only per-term archives are generated. Disable for purely internal taxonomies.', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr class="jpkcom-custom-row" style="display:none;">
                    <th><?php esc_html_e( 'Admin Column', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <input type="hidden"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][show_admin_column]"
                            value="0">
                        <label>
                            <input type="checkbox"
                                name="jpkcom_postfilter_filter_groups[groups][__INDEX__][show_admin_column]"
                                value="1" checked>
                            <?php esc_html_e( 'Show as column in post list (show_admin_column = true)', 'jpkcom-post-filter' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Adds a column for this taxonomy to the post list table in the WordPress admin.', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr class="jpkcom-custom-row" style="display:none;">
                    <th><?php esc_html_e( 'REST API', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <input type="hidden"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][show_in_rest]"
                            value="0">
                        <label>
                            <input type="checkbox"
                                name="jpkcom_postfilter_filter_groups[groups][__INDEX__][show_in_rest]"
                                value="1" checked>
                            <?php esc_html_e( 'Expose in REST API (show_in_rest = true)', 'jpkcom-post-filter' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Required for the Block Editor (Gutenberg). Disable only for purely server-side workflows.', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Post Types', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <?php foreach ( $all_post_types as $pt ) : ?>
                        <label style="display:inline-block; margin-right:12px;">
                            <input type="checkbox"
                                name="jpkcom_postfilter_filter_groups[groups][__INDEX__][post_types][]"
                                value="<?php echo esc_attr( $pt->name ); ?>">
                            <?php echo esc_html( $pt->labels->singular_name ?? $pt->name ); ?>
                            <small>(<?php echo esc_html( $pt->name ); ?>)</small>
                        </label>
                        <?php endforeach; ?>
                        <p class="description"><?php esc_html_e( 'On which archive pages should this filter group appear? Leave empty = all enabled post types. For new (custom) taxonomies this also determines for which post types the taxonomy is registered in WordPress.', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Label', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <input type="text"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][label]"
                            value="" class="regular-text">
                        <p class="description"><?php esc_html_e( 'Shown in the filter bar and (for custom taxonomies) in the WordPress backend.', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr class="jpkcom-custom-row" style="display:none;">
                    <th><?php esc_html_e( 'Plural Label', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <input type="text"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][label_plural]"
                            value="" class="regular-text">
                        <p class="description"><?php esc_html_e( 'Used in the WordPress backend, e.g. as menu name. Leave empty to use the label.', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Order', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <input type="number"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][order]"
                            value="0" min="0" class="small-text">
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Enabled', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <input type="hidden"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][enabled]"
                            value="0">
                        <input type="checkbox"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][enabled]"
                            value="1" checked>
                    </td>
                </tr>
                <tr>
                    <td colspan="2">
                        <input type="hidden"
                            name="jpkcom_postfilter_filter_groups[groups][__INDEX__][hide_empty]"
                            value="1">
                    </td>
                </tr>
            </table>
            <div style="padding: 4px 0; display:flex; align-items:flex-start; flex-wrap:wrap; gap:10px;">
                <button type="button" class="button button-link-delete jpkcom-remove-group">
                    <?php esc_html_e( 'Remove Group', 'jpkcom-post-filter' ); ?>
                </button>
                <span class="jpkcom-remove-custom-warning" style="display:none;" aria-live="polite">
                    <strong style="color:#d63638;">&#9888; <?php esc_html_e( 'Removing this group unregisters the custom taxonomy: its archive pages stop working and its terms can no longer be edited. The terms and their assignments stay in the database and come back with a custom taxonomy of the same slug.', 'jpkcom-post-filter' ); ?></strong>
                </span>
            </div>
        </div>
    </div><!-- #jpkcom-filter-group-template -->

    <script>
    var jpkcomFilterGroupsI18n = {
        segmentLabel:        <?php echo wp_json_encode( __( 'URL-Filter-Segment', 'jpkcom-post-filter' ) ); ?>,
        confirmRemove:       <?php echo wp_json_encode( __( 'Are you sure you want to remove this filter group?', 'jpkcom-post-filter' ) ); ?>,
        // \u{2014} WITH braces. PHP reads only the braced form as an escape, so the
        // bare \u2014 stayed in the string verbatim and the admin read those six
        // characters in the confirm dialog. Kept as an escape rather than as the
        // character itself: the em dash does not survive every editing path into
        // this file, which is how the bare form got here in the first place.
        confirmRemoveCustom: <?php echo wp_json_encode( __( "Warning: This group uses a Custom Taxonomy registered by this plugin.\n\nRemoving it unregisters the taxonomy \u{2014} its archive pages stop working and its terms can no longer be edited. The terms and their assignments stay in the database and come back with a custom taxonomy of the same slug.\n\nAre you sure you want to remove this group?", 'jpkcom-post-filter' ) ); ?>
    };
    document.addEventListener( 'change', function ( e ) {
        if ( ! e.target.classList.contains( 'jpkcom-custom-toggle' ) ) return;
        var group = e.target.closest( '.jpkcom-filter-group' );
        var on    = e.target.checked;

        // Slug + hierarchical + custom-only rows + taxonomy text: only visible when custom
        [ '.jpkcom-slug-row', '.jpkcom-hierarchical-row', '.jpkcom-custom-row', '.jpkcom-taxonomy-text-row' ].forEach( function ( sel ) {
            group.querySelectorAll( sel ).forEach( function ( row ) {
                row.style.display = on ? '' : 'none';
            } );
        } );

        // Taxonomy select: only visible when NOT custom
        var selectRow = group.querySelector( '.jpkcom-taxonomy-select-row' );
        if ( selectRow ) selectRow.style.display = on ? 'none' : '';

        // Enable/disable the correct taxonomy input so only one submits
        var sel = group.querySelector( '.jpkcom-taxonomy-select-row select' );
        var txt = group.querySelector( '.jpkcom-taxonomy-text-row input' );
        if ( sel ) sel.disabled = on;
        if ( txt ) txt.disabled = ! on;

        // Show/hide the custom taxonomy note near the remove button
        var warning = group.querySelector( '.jpkcom-remove-custom-warning' );
        if ( warning ) warning.style.display = on ? '' : 'none';
    } );
    </script>
    <?php
}

/**
 * Render: Layout & Design page
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_page_layout(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    if ( isset( $_GET['settings-updated'] ) ) {
        add_settings_error( 'jpkcom_postfilter_layout_messages', 'saved', __( 'Layout settings saved.', 'jpkcom-post-filter' ), 'success' );
    }

    settings_errors( 'jpkcom_postfilter_layout_messages' );

    $settings = jpkcom_postfilter_settings_get_group( 'layout' );
    $vars     = isset( $settings['css_vars'] ) && is_array( $settings['css_vars'] ) ? $settings['css_vars'] : [];
    $defs     = jpkcom_postfilter_get_css_var_defaults();

    $filter_layout = $settings['filter_layout'] ?? 'bar';
    $list_layout   = $settings['list_layout'] ?? 'cards';

    $tabs = [
        'global'     => __( 'Global', 'jpkcom-post-filter' ),
        'filter'     => __( 'Filter', 'jpkcom-post-filter' ),
        'posts'      => __( 'Posts', 'jpkcom-post-filter' ),
        'pagination' => __( 'Pagination', 'jpkcom-post-filter' ),
        'schemes'    => __( 'Color Schemes', 'jpkcom-post-filter' ),
        'advanced'   => __( 'Advanced', 'jpkcom-post-filter' ),
    ];
    ?>
    <div class="wrap">
        <h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

        <form method="post" action="options.php">
            <?php settings_fields( 'jpkcom_postfilter_layout' ); ?>

            <nav class="jpkpf-tab-nav">
                <?php foreach ( $tabs as $id => $label ) : ?>
                    <button type="button" class="jpkpf-tab-btn" data-tab="<?php echo esc_attr( $id ); ?>">
                        <?php echo esc_html( $label ); ?>
                    </button>
                <?php endforeach; ?>
            </nav>

            <div id="tab-global" class="jpkpf-tab-panel">
                <?php jpkcom_postfilter_layout_tab_global( $settings, $vars, $defs ); ?>
            </div>

            <div id="tab-filter" class="jpkpf-tab-panel">
                <?php jpkcom_postfilter_layout_tab_filter( $settings, $vars, $defs ); ?>
            </div>

            <div id="tab-posts" class="jpkpf-tab-panel">
                <?php jpkcom_postfilter_layout_tab_posts( $settings, $vars, $defs ); ?>
            </div>

            <div id="tab-pagination" class="jpkpf-tab-panel">
                <?php jpkcom_postfilter_layout_tab_pagination( $settings, $vars, $defs ); ?>
            </div>

            <div id="tab-schemes" class="jpkpf-tab-panel">
                <?php jpkcom_postfilter_layout_tab_schemes( $settings ); ?>
            </div>

            <div id="tab-advanced" class="jpkpf-tab-panel">
                <div class="jpkpf-settings-section">
                    <h3><?php esc_html_e( 'Default Layouts', 'jpkcom-post-filter' ); ?></h3>
                    <div class="jpkpf-settings-grid">
                        <label><?php esc_html_e( 'Filter Layout', 'jpkcom-post-filter' ); ?></label>
                        <select name="jpkcom_postfilter_layout[filter_layout]">
                            <?php foreach ( [
                                'bar'      => __( 'Horizontal Bar', 'jpkcom-post-filter' ),
                                'sidebar'  => __( 'Sidebar', 'jpkcom-post-filter' ),
                                'dropdown' => __( 'Dropdown', 'jpkcom-post-filter' ),
                                'columns'  => __( 'Column View', 'jpkcom-post-filter' ),
                            ] as $key => $label ) : ?>
                                <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filter_layout, $key ); ?>><?php echo esc_html( $label ); ?></option>
                            <?php endforeach; ?>
                        </select>

                        <label><?php esc_html_e( 'Post List Layout', 'jpkcom-post-filter' ); ?></label>
                        <select name="jpkcom_postfilter_layout[list_layout]">
                            <?php foreach ( [
                                'cards'   => __( 'Cards (grid)', 'jpkcom-post-filter' ),
                                'rows'    => __( 'Rows (list)', 'jpkcom-post-filter' ),
                                'minimal' => __( 'Minimal', 'jpkcom-post-filter' ),
                                'theme'   => __( 'Theme Default', 'jpkcom-post-filter' ),
                            ] as $key => $label ) : ?>
                                <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $list_layout, $key ); ?>><?php echo esc_html( $label ); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php esc_html_e( 'Applies only to [jpkcom_postfilter_list] shortcode. "Theme Default" uses your theme\'s native content templates. Auto-injection always uses the theme\'s native loop.', 'jpkcom-post-filter' ); ?></p>
                    </div>
                </div>

                <?php jpkcom_postfilter_layout_tab_advanced( $settings ); ?>
            </div>

            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}

/**
 * Render: Shortcode Configurator page
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_page_shortcodes(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }
    ?>
    <div class="wrap">
        <h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

        <div class="notice notice-info" style="margin-left:0;">
            <h3 style="margin:.6em 0 .3em;"><?php esc_html_e( 'How shortcodes work — and where they work', 'jpkcom-post-filter' ); ?></h3>
            <p>
                <?php esc_html_e( 'The three shortcodes always connect to the WordPress archive of the configured post type. The filter bar generates URLs like', 'jpkcom-post-filter' ); ?>
                <code>/news/filter/category-slug/</code>
                <?php esc_html_e( 'and after a filter click the browser navigates to that archive URL — regardless of which page the shortcode is placed on.', 'jpkcom-post-filter' ); ?>
            </p>
            <p><strong><?php esc_html_e( 'Supported use cases:', 'jpkcom-post-filter' ); ?></strong></p>
            <ul style="list-style:disc;margin-left:1.5em;">
                <li><?php esc_html_e( 'Embed shortcodes inside an archive template via a page builder or the Gutenberg Full Site Editor (FSE). The page IS the archive, so archive URL = current URL.', 'jpkcom-post-filter' ); ?></li>
                <li>
                    <?php
                    printf(
                        /* translators: 1: Settings → Reading, 2: example URL */
                        esc_html__( 'For the built-in "post" post type: assign a WordPress page as the "Posts Page" under %1$s and place the shortcodes there. WordPress treats that page as the blog archive, so %2$s and the shortcode page are the same URL.', 'jpkcom-post-filter' ),
                        '<strong>' . esc_html__( 'Settings → Reading', 'jpkcom-post-filter' ) . '</strong>',
                        '<code>/blog/</code>'
                    );
                    ?>
                </li>
                <li><?php esc_html_e( 'Use the Auto-Inject feature (General → Auto-Inject Filter) instead of shortcodes. The plugin then adds the filter UI to archive pages automatically — no shortcode needed.', 'jpkcom-post-filter' ); ?></li>
            </ul>
            <p><strong><?php esc_html_e( 'What does NOT work:', 'jpkcom-post-filter' ); ?></strong></p>
            <ul style="list-style:disc;margin-left:1.5em;">
                <li>
                    <?php
                    printf(
                        /* translators: example URL */
                        esc_html__( 'Placing the shortcodes on an arbitrary custom page (e.g. %s) whose URL has nothing to do with the post type archive. When a visitor clicks a filter button, the URL will change to the archive URL and the custom page is left behind.', 'jpkcom-post-filter' ),
                        '<code>/my-test-page/</code>'
                    );
                    ?>
                </li>
                <li><?php esc_html_e( 'AJAX results and pagination also point to the archive URL, not to the custom page.', 'jpkcom-post-filter' ); ?></li>
            </ul>
            <p>
                <?php esc_html_e( 'This is an architectural limitation, not a bug. The plugin\'s SEO-friendly URL system is tied to WordPress archive URLs and rewrite rules, which require a fixed base URL per post type.', 'jpkcom-post-filter' ); ?>
            </p>
        </div>

        <div class="jpkcom-shortcode-generator">
            <h2><?php esc_html_e( 'Shortcode Builder', 'jpkcom-post-filter' ); ?></h2>
            <p class="description"><?php esc_html_e( 'Configure options below. The preview updates automatically.', 'jpkcom-post-filter' ); ?></p>

            <table class="form-table" role="presentation">
                <tr>
                    <th><label for="sg_post_type"><?php esc_html_e( 'Post Type', 'jpkcom-post-filter' ); ?></label></th>
                    <td>
                        <select id="sg_post_type" name="post_type">
                            <?php foreach ( get_post_types( [ 'public' => true ], 'objects' ) as $pt ) : ?>
                                <option value="<?php echo esc_attr( $pt->name ); ?>"><?php echo esc_html( $pt->labels->singular_name ?? $pt->name ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><label for="sg_filter_layout"><?php esc_html_e( 'Filter Layout', 'jpkcom-post-filter' ); ?></label></th>
                    <td>
                        <select id="sg_filter_layout" name="filter_layout">
                            <option value="bar"><?php esc_html_e( 'Horizontal Bar', 'jpkcom-post-filter' ); ?></option>
                            <option value="sidebar"><?php esc_html_e( 'Sidebar', 'jpkcom-post-filter' ); ?></option>
                            <option value="dropdown"><?php esc_html_e( 'Dropdown', 'jpkcom-post-filter' ); ?></option>
                            <option value="columns"><?php esc_html_e( 'Column View', 'jpkcom-post-filter' ); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><label for="sg_groups"><?php esc_html_e( 'Filter Groups', 'jpkcom-post-filter' ); ?></label></th>
                    <td>
                        <input type="text" id="sg_groups" name="groups" value="" class="regular-text"
                               placeholder="<?php esc_attr_e( 'group-slug-1, group-slug-2', 'jpkcom-post-filter' ); ?>">
                        <p class="description"><?php esc_html_e( 'Comma-separated group slugs to display. Leave empty to show all.', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Show Reset Button', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" id="sg_reset" name="reset" value="true" checked>
                            <?php esc_html_e( 'Display a "Reset filters" link', 'jpkcom-post-filter' ); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th><label for="sg_list_layout"><?php esc_html_e( 'List Layout', 'jpkcom-post-filter' ); ?></label></th>
                    <td>
                        <select id="sg_list_layout" name="list_layout">
                            <option value="cards"><?php esc_html_e( 'Cards', 'jpkcom-post-filter' ); ?></option>
                            <option value="rows"><?php esc_html_e( 'Rows', 'jpkcom-post-filter' ); ?></option>
                            <option value="minimal"><?php esc_html_e( 'Minimal', 'jpkcom-post-filter' ); ?></option>
                            <option value="theme"><?php esc_html_e( 'Theme Default', 'jpkcom-post-filter' ); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><label for="sg_limit"><?php esc_html_e( 'Posts per Page', 'jpkcom-post-filter' ); ?></label></th>
                    <td>
                        <input type="number" id="sg_limit" name="limit" value="-1" min="-1" class="small-text">
                        <p class="description"><?php esc_html_e( '-1 = all posts', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="sg_orderby"><?php esc_html_e( 'Order By', 'jpkcom-post-filter' ); ?></label></th>
                    <td>
                        <select id="sg_orderby" name="orderby">
                            <option value="date"><?php esc_html_e( 'Date', 'jpkcom-post-filter' ); ?></option>
                            <option value="title"><?php esc_html_e( 'Title', 'jpkcom-post-filter' ); ?></option>
                            <option value="menu_order"><?php esc_html_e( 'Menu Order', 'jpkcom-post-filter' ); ?></option>
                        </select>
                        <select id="sg_order" name="order" style="margin-left: 6px;">
                            <option value="DESC"><?php esc_html_e( 'Descending', 'jpkcom-post-filter' ); ?></option>
                            <option value="ASC"><?php esc_html_e( 'Ascending', 'jpkcom-post-filter' ); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th></th>
                    <td>
                        <button type="button" id="sg_generate" class="button button-primary button-large">
                            <?php esc_html_e( 'Generate Shortcodes', 'jpkcom-post-filter' ); ?>
                        </button>
                    </td>
                </tr>
                <tr id="sg_output_row" style="display: none;">
                    <th><?php esc_html_e( 'Generated Shortcodes', 'jpkcom-post-filter' ); ?></th>
                    <td>
                        <textarea id="sg_output" readonly class="large-text code" rows="5"></textarea>
                        <p>
                            <button type="button" id="sg_copy" class="button">
                                <?php esc_html_e( 'Copy to Clipboard', 'jpkcom-post-filter' ); ?>
                            </button>
                            <span id="sg_copy_feedback" style="display: none; color: green; margin-left: 10px;">
                                <?php esc_html_e( 'Copied!', 'jpkcom-post-filter' ); ?>
                            </span>
                        </p>
                    </td>
                </tr>
            </table>
        </div>

        <hr>
        <h2><?php esc_html_e( 'Available Shortcodes', 'jpkcom-post-filter' ); ?></h2>

        <h3><code>[jpkcom_postfilter_filter]</code></h3>
        <p><?php esc_html_e( 'Displays the filter/facets bar.', 'jpkcom-post-filter' ); ?></p>
        <ul>
            <li><code>post_type</code> – <?php esc_html_e( 'Target post type (default: post)', 'jpkcom-post-filter' ); ?></li>
            <li><code>layout</code> – bar / sidebar / dropdown</li>
            <li><code>groups</code> – <?php esc_html_e( 'CSV of group slugs (empty = all)', 'jpkcom-post-filter' ); ?></li>
            <li><code>reset</code> – true / false</li>
            <li><code>class</code> – <?php esc_html_e( 'Extra CSS classes', 'jpkcom-post-filter' ); ?></li>
        </ul>

        <h3><code>[jpkcom_postfilter_list]</code></h3>
        <p><?php esc_html_e( 'Displays the post list.', 'jpkcom-post-filter' ); ?></p>
        <ul>
            <li><code>post_type</code> – <?php esc_html_e( 'Post type (default: post)', 'jpkcom-post-filter' ); ?></li>
            <li><code>layout</code> – cards / rows / minimal / theme</li>
            <li><code>limit</code> – <?php esc_html_e( 'Number of posts (-1 = all)', 'jpkcom-post-filter' ); ?></li>
            <li><code>orderby</code> – date / title / menu_order</li>
            <li><code>order</code> – ASC / DESC</li>
            <li><code>class</code> – <?php esc_html_e( 'Extra CSS classes', 'jpkcom-post-filter' ); ?></li>
        </ul>

        <h3><code>[jpkcom_postfilter_pagination]</code></h3>
        <p><?php esc_html_e( 'Displays pagination for the filtered list.', 'jpkcom-post-filter' ); ?></p>

        <h3><?php esc_html_e( 'Example combination:', 'jpkcom-post-filter' ); ?></h3>
        <pre><code>[jpkcom_postfilter_filter post_type="post" layout="bar" reset="true"]
[jpkcom_postfilter_list post_type="post" layout="cards" limit="12"]
[jpkcom_postfilter_pagination post_type="post"]</code></pre>
    </div>
    <?php
}

/**
 * Render: Cache & Performance page
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_page_cache(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    // Handle cache flush actions
    if ( isset( $_POST['jpkcom_postfilter_cache_action'] ) ) {
        check_admin_referer( 'jpkcom_postfilter_cache_action' );

        $action = sanitize_key( $_POST['jpkcom_postfilter_cache_action'] );

        switch ( $action ) {
            case 'flush_all':
                jpkcom_postfilter_cache_flush_group();
                jpkcom_postfilter_settings_delete_cache( '*' );
                jpkcom_postfilter_transient_flush_all();
                add_settings_error( 'jpkcom_postfilter_cache_messages', 'flushed', __( 'All caches cleared.', 'jpkcom-post-filter' ), 'success' );
                break;

            case 'flush_object':
                jpkcom_postfilter_cache_flush_group();
                add_settings_error( 'jpkcom_postfilter_cache_messages', 'flushed', __( 'Object cache cleared.', 'jpkcom-post-filter' ), 'success' );
                break;

            case 'flush_transients':
                jpkcom_postfilter_transient_flush_all();
                add_settings_error( 'jpkcom_postfilter_cache_messages', 'flushed', __( 'Transient cache cleared.', 'jpkcom-post-filter' ), 'success' );
                break;

            case 'flush_rewrite':
                flush_rewrite_rules();
                add_settings_error( 'jpkcom_postfilter_cache_messages', 'flushed', __( 'Rewrite rules flushed.', 'jpkcom-post-filter' ), 'success' );
                break;
        }
    }

    if ( isset( $_GET['settings-updated'] ) ) {
        add_settings_error( 'jpkcom_postfilter_cache_messages', 'saved', __( 'Cache settings saved.', 'jpkcom-post-filter' ), 'success' );
    }

    settings_errors( 'jpkcom_postfilter_cache_messages' );

    $stats = jpkcom_postfilter_cache_stats();
    ?>
    <div class="wrap">
        <h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

        <form method="post" action="options.php">
            <?php
            settings_fields( 'jpkcom_postfilter_cache' );
            do_settings_sections( 'jpkcom-postfilter-cache' );
            submit_button();
            ?>
        </form>

        <hr>
        <h2><?php esc_html_e( 'Cache Statistics', 'jpkcom-post-filter' ); ?></h2>

        <table class="widefat" style="max-width: 600px;">
            <tbody>
                <tr>
                    <th><?php esc_html_e( 'APCu Available', 'jpkcom-post-filter' ); ?></th>
                    <td><?php echo $stats['apcu_available'] ? '<span style="color:green">&#10003; ' . esc_html__( 'Yes', 'jpkcom-post-filter' ) . '</span>' : '<span style="color:red">&#10007; ' . esc_html__( 'No', 'jpkcom-post-filter' ) . '</span>'; ?></td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'External Object Cache', 'jpkcom-post-filter' ); ?></th>
                    <td><?php echo $stats['object_cache_external'] ? esc_html__( 'Yes (Redis/Memcached/other)', 'jpkcom-post-filter' ) : esc_html__( 'No (WordPress default)', 'jpkcom-post-filter' ); ?></td>
                </tr>
                <?php if ( $stats['apcu_available'] ) : ?>
                    <tr>
                        <th><?php esc_html_e( 'APCu Memory Used', 'jpkcom-post-filter' ); ?></th>
                        <td><?php echo esc_html( size_format( (int) ( $stats['apcu_info']['mem_size'] ?? 0 ) ) ); ?></td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <hr>
        <h2><?php esc_html_e( 'Clear Caches', 'jpkcom-post-filter' ); ?></h2>

        <form method="post">
            <?php wp_nonce_field( 'jpkcom_postfilter_cache_action' ); ?>
            <p>
                <button type="submit" name="jpkcom_postfilter_cache_action" value="flush_all" class="button button-primary">
                    <?php esc_html_e( 'Clear All Caches', 'jpkcom-post-filter' ); ?>
                </button>
                &nbsp;
                <button type="submit" name="jpkcom_postfilter_cache_action" value="flush_object" class="button">
                    <?php esc_html_e( 'Clear Object Cache', 'jpkcom-post-filter' ); ?>
                </button>
                &nbsp;
                <button type="submit" name="jpkcom_postfilter_cache_action" value="flush_transients" class="button">
                    <?php esc_html_e( 'Clear Transient Cache', 'jpkcom-post-filter' ); ?>
                </button>
            </p>
            <hr>
            <h2><?php esc_html_e( 'Rewrite Rules', 'jpkcom-post-filter' ); ?></h2>
            <p><?php esc_html_e( 'The plugin updates the rewrite rules by itself when the settings change. Use this button if filter pages still answer with a 404.', 'jpkcom-post-filter' ); ?></p>
            <p>
                <button type="submit" name="jpkcom_postfilter_cache_action" value="flush_rewrite" class="button">
                    <?php esc_html_e( 'Flush Rewrite Rules', 'jpkcom-post-filter' ); ?>
                </button>
            </p>
        </form>
    </div>
    <?php
}

/**
 * Render: Import / Export page
 *
 * @since 1.0.0
 */
function jpkcom_postfilter_page_import_export(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    // Handle import
    $import_message = '';
    if ( isset( $_POST['jpkcom_postfilter_import'] ) && isset( $_FILES['jpkcom_postfilter_import_file'] ) ) {
        check_admin_referer( 'jpkcom_postfilter_import' );

        $file = $_FILES['jpkcom_postfilter_import_file'];

        if ( $file['error'] === UPLOAD_ERR_OK && $file['size'] > 0 ) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            $content = file_get_contents( $file['tmp_name'] );
            $data    = json_decode( $content, true );

            if ( json_last_error() === JSON_ERROR_NONE && is_array( $data ) ) {
                $valid_groups = [ 'general', 'layout', 'cache', 'filter_groups' ];
                $imported     = 0;

                if ( isset( $data['general'] ) && is_array( $data['general'] ) ) {
                    if ( empty( $data['auto_inject_per_type'] ) ) {
                        $data['general'] = jpkcom_postfilter_auto_inject_as_before(
                            $data['general'],
                            $data['filter_groups'] ?? jpkcom_postfilter_settings_get_group( 'filter_groups' )
                        );
                    }
                    // The exporting site ran on the default of a key it never
                    // stored. The sanitizer reads a missing list as "none".
                    $data['general'] += jpkcom_postfilter_default_settings()['general'];
                }

                // Map each group to its sanitize callback so imported data is
                // validated the same way as data submitted via the admin forms.
                $sanitize_callbacks = [
                    'general'       => 'jpkcom_postfilter_sanitize_general_settings',
                    'layout'        => 'jpkcom_postfilter_sanitize_layout_settings',
                    'cache'         => 'jpkcom_postfilter_sanitize_cache_settings',
                    'filter_groups' => 'jpkcom_postfilter_sanitize_filter_groups_settings',
                ];

                // 1.7.1 (M-5): one save lock for the whole import, so another
                // save cannot take it between two groups and leave the import
                // half applied. Busy: nothing is imported (the error says why).
                $may_import = ! function_exists( 'jpkcom_postfilter_htaccess_import_begin' )
                    || jpkcom_postfilter_htaccess_import_begin( $data, 'jpkcom_postfilter_import_messages' );
                if ( ! $may_import ) {
                    $valid_groups = [];
                }

                foreach ( $valid_groups as $group ) {
                    if ( isset( $data[ $group ] ) && is_array( $data[ $group ] ) ) {
                        // A managed .htaccess block is loosened first - or the group skipped.
                        if ( function_exists( 'jpkcom_postfilter_htaccess_prepare_save' )
                            && ! jpkcom_postfilter_htaccess_prepare_save( option: 'jpkcom_postfilter_' . $group, raw: $data[ $group ], setting: 'jpkcom_postfilter_import_messages' ) ) {
                            continue;
                        }
                        // The "before" state of the server rules notice, too - read
                        // before the first write
                        // (includes/server-rules-check.php).
                        if ( function_exists( 'jpkcom_postfilter_server_check_capture_before' ) ) {
                            jpkcom_postfilter_server_check_capture_before( value: $data[ $group ], option: 'jpkcom_postfilter_' . $group );
                        }
                        $cb        = $sanitize_callbacks[ $group ] ?? null;
                        $sanitized = ( $cb && function_exists( $cb ) ) ? $cb( $data[ $group ] ) : $data[ $group ];
                        jpkcom_postfilter_settings_save( $group, $sanitized );
                        $imported++;
                    }
                }

                if ( function_exists( 'jpkcom_postfilter_htaccess_import_end' ) ) {
                    jpkcom_postfilter_htaccess_import_end();
                }

                // Files of 1.7.3 and older have no such list: nothing changes.
                if ( $may_import && is_array( $data['listable_types'] ?? null ) ) {
                    update_option( 'jpkcom_postfilter_listable_types', jpkcom_postfilter_clean_type_names( $data['listable_types'] ), true );
                }

                if ( $may_import ) {
                    $import_message = sprintf(
                        /* translators: %d: number of imported settings groups */
                        __( 'Successfully imported %d settings groups.', 'jpkcom-post-filter' ),
                        $imported
                    );
                    add_settings_error( 'jpkcom_postfilter_import_messages', 'imported', $import_message, 'success' );
                }
            } else {
                add_settings_error( 'jpkcom_postfilter_import_messages', 'invalid', __( 'Invalid JSON file. Import aborted.', 'jpkcom-post-filter' ), 'error' );
            }
        } else {
            add_settings_error( 'jpkcom_postfilter_import_messages', 'upload_error', __( 'File upload failed.', 'jpkcom-post-filter' ), 'error' );
        }
    }

    // 1.6.0: an import that loosened the filter URL settings sets the "update
    // your server rules" notice - but admin_notices has already run before
    // this page callback imports anything, so it is printed here, on the import
    // result page itself (it is shown once; the next page does not repeat it).
    if ( function_exists( 'jpkcom_postfilter_server_check_notice' ) ) {
        jpkcom_postfilter_server_check_notice();
    }

    settings_errors( 'jpkcom_postfilter_import_messages' );
    ?>
    <div class="wrap">
        <h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

        <h2><?php esc_html_e( 'Export Settings', 'jpkcom-post-filter' ); ?></h2>
        <p><?php esc_html_e( 'Download all plugin settings as a JSON file.', 'jpkcom-post-filter' ); ?></p>

        <form method="post">
            <?php wp_nonce_field( 'jpkcom_postfilter_export' ); ?>
            <input type="hidden" name="jpkcom_postfilter_export" value="1">
            <?php submit_button( __( 'Export Settings as JSON', 'jpkcom-post-filter' ), 'secondary' ); ?>
        </form>

        <hr>
        <h2><?php esc_html_e( 'Import Settings', 'jpkcom-post-filter' ); ?></h2>
        <p><?php esc_html_e( 'Import settings from a previously exported JSON file. Existing settings will be overwritten.', 'jpkcom-post-filter' ); ?></p>

        <form method="post" enctype="multipart/form-data">
            <?php wp_nonce_field( 'jpkcom_postfilter_import' ); ?>
            <input type="hidden" name="jpkcom_postfilter_import" value="1">
            <table class="form-table">
                <tr>
                    <th><label for="jpkcom_postfilter_import_file"><?php esc_html_e( 'JSON File', 'jpkcom-post-filter' ); ?></label></th>
                    <td>
                        <input
                            type="file"
                            id="jpkcom_postfilter_import_file"
                            name="jpkcom_postfilter_import_file"
                            accept=".json,application/json"
                            required
                        >
                        <p class="description"><?php esc_html_e( 'Select a .json file exported from this plugin.', 'jpkcom-post-filter' ); ?></p>
                    </td>
                </tr>
            </table>
            <?php submit_button( __( 'Import Settings', 'jpkcom-post-filter' ), 'primary', 'submit', true, [ 'id' => 'jpkcom-import-btn' ] ); ?>
        </form>
    </div>
    <?php
}
