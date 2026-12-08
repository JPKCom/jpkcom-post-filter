<?php
/**
 * Rewrite rules on activation and deactivation
 *
 * The filter routes are added with add_rewrite_rule() on `init`
 * (`includes/url-routing.php`), the custom taxonomies of the filter groups are
 * registered on `init` too (`includes/taxonomies.php`). WordPress includes a
 * plugin to activate it long after `init` has run, so a flush inside the
 * activation hook wrote the rules **without** the filter routes: measured on
 * WordPress 7.2-RC6 with WP-CLI 2.12 and 3.0.1, 6 filter rules before
 * `wp plugin activate`, 0 after, and every filter URL answered 404 until the
 * permalinks were saved by hand (nothing else flushes: the version marker is
 * unchanged on a re-activation). The deactivation hook had the opposite
 * fault: it flushed while the plugin's own rules were still registered in
 * that request, so they stayed in the database after deactivation.
 *
 * Pure apart from the option write and the WP_Rewrite instance it is handed;
 * tested in `tests/test-rewrite-lifecycle.php`.
 *
 * @package JPKCom_Post_Filter
 * @since 1.7.3
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'jpkcom_postfilter_schedule_rewrite_flush' ) ) {
    /**
     * Have the next request flush the rewrite rules
     *
     * The flag is read on `init` at priority 999 (`includes/taxonomies.php`),
     * after every filter route and custom taxonomy is registered. Used by the
     * activation hook instead of an inline flush.
     *
     * @since 1.7.3
     * @return void
     */
    function jpkcom_postfilter_schedule_rewrite_flush(): void {
        update_option( 'jpkcom_postfilter_flush_rewrite', '1', true );
    }
}

if ( ! function_exists( 'jpkcom_postfilter_clear_rewrite_flush' ) ) {
    /**
     * Reset the flush flag once the rules are written
     *
     * Hooked by the `init` 999 handler (`includes/taxonomies.php`) on
     * `wp_loaded` at the last priority: during `init`, flush_rewrite_rules()
     * only schedules the rebuild for `wp_loaded` (WP_Rewrite::flush_rules()),
     * at the default priority. Up to 1.7.2 the handler reset the flag before
     * that, so every request that started in between saw '0' together with the
     * old rules; for the same pattern in jpkcom-acf-references, 31 of 40
     * requests fired in parallel right after `wp plugin activate` answered 404
     * (7.2-RC6). Now each of them flushes too until the flag is reset. Reset
     * rather than deleted: a missing option is looked up again on every
     * request, an autoloaded '0' costs nothing.
     *
     * A parallel request that flushed first has already written the same
     * rules. Core's update_option() then finds no changed row and returns
     * before it updates this request's option cache, and WP::parse_request()
     * reads the rules back from that cache: the old ones (measured on
     * 7.2-RC6: 3 of 4 parallel requests answered 404 although each had built
     * the new rules). The cache is dropped in that case, so it is reloaded
     * from the database, which holds the new rules.
     *
     * @since 1.7.3
     * @return void
     */
    function jpkcom_postfilter_clear_rewrite_flush(): void {
        global $wp_rewrite;

        if ( isset( $wp_rewrite ) && is_array( $wp_rewrite->rules ) && get_option( 'rewrite_rules' ) !== $wp_rewrite->rules ) {
            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( 'rewrite_rules', 'options' );
        }

        update_option( 'jpkcom_postfilter_flush_rewrite', '0', true );
    }
}

if ( ! function_exists( 'jpkcom_postfilter_note_own_taxonomy' ) ) {
    /**
     * Remember a custom taxonomy this plugin registered in this request
     *
     * Only taxonomies the plugin itself registered: a filter group may point
     * at a taxonomy another plugin or the theme registered, and that one must
     * survive the deactivation.
     *
     * @since 1.7.3
     * @param string $taxonomy Taxonomy name.
     * @return void
     */
    function jpkcom_postfilter_note_own_taxonomy( string $taxonomy ): void {
        $GLOBALS['jpkcom_postfilter_own_taxonomies'][ $taxonomy ] = true;
    }
}

if ( ! function_exists( 'jpkcom_postfilter_remove_own_rewrites' ) ) {
    /**
     * Take the plugin's own routes out of the rules about to be flushed
     *
     * Removes every `top` rule whose query names a `jpkcom_filter_` query var
     * (all filter, page and fragment routes) and unregisters the custom
     * taxonomies the plugin registered in this request, which takes their
     * permastructs and query vars with them. Other plugins' rules and
     * taxonomies are left alone.
     *
     * @since 1.7.3
     * @param WP_Rewrite|object $wp_rewrite The rewrite instance (`$GLOBALS['wp_rewrite']`).
     * @return int Number of rules and taxonomies removed.
     */
    function jpkcom_postfilter_remove_own_rewrites( object $wp_rewrite ): int {
        $removed = 0;

        if ( isset( $wp_rewrite->extra_rules_top ) && is_array( $wp_rewrite->extra_rules_top ) ) {
            foreach ( $wp_rewrite->extra_rules_top as $regex => $query ) {
                if ( is_string( $query ) && str_contains( $query, 'jpkcom_filter_' ) ) {
                    unset( $wp_rewrite->extra_rules_top[ $regex ] );
                    ++$removed;
                }
            }
        }

        foreach ( array_keys( (array) ( $GLOBALS['jpkcom_postfilter_own_taxonomies'] ?? [] ) ) as $taxonomy ) {
            if ( is_string( $taxonomy ) && taxonomy_exists( $taxonomy ) && true === unregister_taxonomy( $taxonomy ) ) {
                ++$removed;
            }
        }

        $GLOBALS['jpkcom_postfilter_own_taxonomies'] = [];

        return $removed;
    }
}
