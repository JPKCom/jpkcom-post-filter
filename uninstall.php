<?php
/**
 * Uninstall: remove what only this plugin's code can use
 *
 * Runs only when WordPress deletes the plugin (WP_UNINSTALL_PLUGIN), never on
 * deactivation or an update. On multisite on every site.
 *
 * Removed: the settings files of 1.7.3 and older, the cached term lists
 * (transients `jpkpf_*`) and options that only hold a state of the running
 * plugin.
 *
 * Kept: the settings, so deleting and installing the plugin again changes
 * nothing (`jpkcom_postfilter_listable_types` is one of them), and five
 * options that belong to them:
 * `jpkcom_postfilter_rewrite_version` (without it, a later installation would
 * take the kept settings for those of a version before 1.6.0 and pin three
 * terms per group), `jpkcom_postfilter_auto_inject_migrated` (without it,
 * Auto-Inject would be ticked for every enabled post type once more),
 * `jpkcom_postfilter_list_scan` (without it, the site would be searched for
 * lists once more, and what authors wrote since then would count),
 * `jpkcom_postfilter_settings_migrated`, and
 * `jpkcom_postfilter_settings_conflict` while nobody has decided. The terms
 * of taxonomies the plugin registered stay as well: they are content. The
 * README says how to delete the rest.
 *
 * The rewrite rules and the managed .htaccess block go on deactivation.
 *
 * @package JPKCom_Post_Filter
 * @since   1.8.0
 */

declare(strict_types=1);

if ( ! defined( constant_name: 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

if ( ! defined( 'JPKCOM_POSTFILTER_SETTINGS_DIR' ) ) {
    define( 'JPKCOM_POSTFILTER_SETTINGS_DIR', WP_CONTENT_DIR . '/.ht.jpkcom-post-filter-settings' );
}

require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/settings-migration.php';

if ( ! function_exists( function: 'jpkcom_postfilter_uninstall_site' ) ) {
    /**
     * Clean up the current site
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_uninstall_site(): void {
        global $wpdb;

        jpkcom_postfilter_settings_remove_files();

        // With a persistent object cache the lists are not in the table and
        // expire by themselves.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $names = $wpdb->get_col( $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like( '_transient_jpkpf_' ) . '%'
        ) );
        foreach ( (array) $names as $name ) {
            delete_transient( substr( (string) $name, strlen( '_transient_' ) ) );
        }

        foreach ( [
            'jpkcom_postfilter_cache_generation',
            'jpkcom_postfilter_flush_rewrite',
            'jpkcom_postfilter_htaccess_save_lock',
            'jpkcom_postfilter_query_generation',
            'jpkcom_postfilter_refused_lists',
            'jpkcom_postfilter_routes',
            'jpkcom_postfilter_server_rules_check',
        ] as $option ) {
            delete_option( $option );
        }
    }
}

if ( is_multisite() ) {
    foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $jpkpf_site ) {
        switch_to_blog( (int) $jpkpf_site );
        jpkcom_postfilter_uninstall_site();
        restore_current_blog();
    }
    unset( $jpkpf_site );
} else {
    jpkcom_postfilter_uninstall_site();
}
