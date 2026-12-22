<?php
/**
 * Rewrite rules: on activation and deactivation, and whenever the routes change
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
 * Since 1.8.0 this file also decides when the rules are rebuilt afterwards.
 * Up to 1.7.3 only the plugin's own import did that: saving the General or
 * Filter Groups page goes through options.php, so a changed endpoint, post
 * type or taxonomy slug answered 404 until somebody saved the permalinks.
 * Now every change of the two options schedules the rebuild, a posts page that
 * moves does too, and an admin page notices routes that changed without any
 * event (a post type registered with another archive slug, a constant).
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
     * The flag is read on `init` at priority 999
     * (jpkcom_postfilter_apply_rewrite_flush()), after every filter route and
     * custom taxonomy is registered. Used by the activation hook instead of an
     * inline flush, and after every change of the settings.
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
     * Hooked by jpkcom_postfilter_apply_rewrite_flush() (`init` 999) on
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

        // The same with the flag itself, when a parallel request reset it
        // first. If this request then saved the settings, its
        // update_option( '1' ) would compare with the outdated '1' and write
        // nothing, and the changed routes would answer with a 404.
        if ( get_option( 'jpkcom_postfilter_flush_rewrite' ) !== '0' ) {
            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( 'jpkcom_postfilter_flush_rewrite', 'options' );
        }

        // What the stored rules were built from, as `init` 999 saw it - that
        // is where the next request compares.
        if ( isset( $GLOBALS['jpkcom_postfilter_routes_now'] ) ) {
            update_option( 'jpkcom_postfilter_routes', $GLOBALS['jpkcom_postfilter_routes_now'], true );
        }
    }
}

if ( ! function_exists( 'jpkcom_postfilter_routes_signature' ) ) {
    /**
     * Fingerprint of the routes this request registered
     *
     * The patterns of the filter routes and the custom taxonomies with their
     * URL slug, in no particular order: the posts page of the current
     * language comes first, and an admin who switches the language must not
     * cause a rebuild.
     *
     * @since 1.8.0
     * @param WP_Rewrite|object $wp_rewrite The rewrite instance.
     * @return string
     */
    function jpkcom_postfilter_routes_signature( object $wp_rewrite ): string {
        $routes = [];

        foreach ( (array) ( $wp_rewrite->extra_rules_top ?? [] ) as $regex => $query ) {
            if ( is_string( $query ) && str_contains( $query, 'jpkcom_filter_' ) ) {
                $routes[] = (string) $regex;
            }
        }
        foreach ( array_keys( (array) ( $GLOBALS['jpkcom_postfilter_own_taxonomies'] ?? [] ) ) as $taxonomy ) {
            $object   = get_taxonomy( (string) $taxonomy );
            $slug     = is_object( $object ) && is_array( $object->rewrite ?? null ) ? (string) ( $object->rewrite['slug'] ?? '' ) : '';
            $routes[] = 'taxonomy ' . $taxonomy . ' ' . $slug;
        }
        sort( $routes, SORT_STRING );

        return md5( implode( "\n", $routes ) );
    }
}

if ( ! function_exists( 'jpkcom_postfilter_apply_rewrite_flush' ) ) {
    /**
     * init, priority 999: rebuild the rewrite rules when that is due
     *
     * Due when the flag is set, or when an admin page registers other routes
     * than the stored rules were built from. Only on admin pages, not on
     * admin-ajax: a front-end request must not compare, or a post type that
     * is registered on one side only would rebuild the rules back and forth.
     *
     * The flag stays '1' until the rules are written (1.7.3): during `init`
     * flush_rewrite_rules() only schedules the rebuild for `wp_loaded`, and a
     * request that started in between saw '0' and the old rules. Until the
     * reset on `wp_loaded` every such request flushes as well. See
     * jpkcom_postfilter_clear_rewrite_flush().
     *
     * @since 1.8.0 A closure in includes/taxonomies.php before.
     * @return void
     */
    function jpkcom_postfilter_apply_rewrite_flush(): void {
        global $wp_rewrite;

        $due   = get_option( 'jpkcom_postfilter_flush_rewrite' ) === '1';
        $admin = is_admin() && ! wp_doing_ajax();

        if ( ( $due || $admin ) && isset( $wp_rewrite ) && is_object( $wp_rewrite ) ) {
            $routes = jpkcom_postfilter_routes_signature( $wp_rewrite );
            $GLOBALS['jpkcom_postfilter_routes_now'] = $routes;

            if ( ! $due && get_option( 'jpkcom_postfilter_routes' ) !== $routes ) {
                // For requests that start before the rules are written.
                jpkcom_postfilter_schedule_rewrite_flush();
                $due = true;
            }
        }

        if ( $due ) {
            flush_rewrite_rules( false );
            add_action( 'wp_loaded', 'jpkcom_postfilter_clear_rewrite_flush', PHP_INT_MAX );
            jpkcom_postfilter_debug_log( 'Rewrite rules flushed' );
        }
    }
}

if ( ! function_exists( 'jpkcom_postfilter_posts_page_moved' ) ) {
    /**
     * post_updated: the posts page, or a page above it, has another address now
     *
     * Its path is part of the filter routes.
     *
     * @since 1.8.0
     * @param int             $post_id Post id.
     * @param WP_Post|object $after   The post after the update.
     * @param WP_Post|object $before  The post before it.
     * @return void
     */
    function jpkcom_postfilter_posts_page_moved( int $post_id, object $after, object $before ): void {
        if ( ( $after->post_type ?? '' ) !== 'page'
            || ( $after->post_name === $before->post_name && (int) $after->post_parent === (int) $before->post_parent && $after->post_status === $before->post_status ) ) {
            return;
        }

        foreach ( jpkcom_postfilter_posts_page_ids( (int) get_option( 'page_for_posts' ) ) as $page_id ) {
            if ( $page_id > 0 && ( $page_id === $post_id || in_array( $post_id, array_map( 'intval', get_post_ancestors( $page_id ) ), true ) ) ) {
                jpkcom_postfilter_schedule_rewrite_flush();
                return;
            }
        }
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

add_action( 'init', 'jpkcom_postfilter_apply_rewrite_flush', 999 );

// Not inline: this request has registered the routes of the old settings.
foreach ( [ 'jpkcom_postfilter_general', 'jpkcom_postfilter_filter_groups', 'page_for_posts' ] as $jpkpf_option ) {
    add_action( "update_option_{$jpkpf_option}", 'jpkcom_postfilter_schedule_rewrite_flush', 10, 0 );
    add_action( "add_option_{$jpkpf_option}", 'jpkcom_postfilter_schedule_rewrite_flush', 10, 0 );
    add_action( "delete_option_{$jpkpf_option}", 'jpkcom_postfilter_schedule_rewrite_flush', 10, 0 );
}
unset( $jpkpf_option );

add_action( 'post_updated', 'jpkcom_postfilter_posts_page_moved', 10, 3 );
