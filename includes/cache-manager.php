<?php
/**
 * Cache Manager
 *
 * Multi-layer caching system for the Post Filter plugin:
 *
 * Layer 1 (a settings file) is gone since 1.8.0, see
 * includes/settings-migration.php. The others keep their numbers.
 *
 * Layer 2 – WordPress Object Cache (wp_cache_*)
 *   Results of the list queries, invalidated on post/term/settings save.
 *
 * Layer 3 – Transients (DB-backed cache)
 *   Taxonomy term lists for filter options. Configurable TTL.
 *
 * Layer 4 – APCu (optional)
 *   When available: frequent queries in shared memory.
 *
 * @package   JPKCom_Post_Filter
 * @since     1.0.0
 */

declare(strict_types=1);

if ( ! defined( constant_name: 'ABSPATH' ) ) {
    exit;
}

/** Cache group used for wp_cache_* calls. */
const JPKCOM_POSTFILTER_CACHE_GROUP = 'jpkcom_postfilter';

/** Default TTL for transient-based caches (seconds). */
const JPKCOM_POSTFILTER_CACHE_TTL = HOUR_IN_SECONDS;


// ---------------------------------------------------------------------------
// Layer 2 – WordPress Object Cache helpers
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_apcu_key' ) ) {
    /**
     * APCu key for a plugin cache key, scoped to this site
     *
     * APCu is one memory segment per PHP-FPM pool, shared by every WordPress
     * install the pool serves and by every site of a multisite network. Until
     * 1.5.0 the key was `jpkpf_` + an MD5 of the query arguments only, so two
     * sites running the same filter query read each other's cached WP_Query -
     * one site's posts on another site's page. The WordPress object cache
     * does not have this problem: it prefixes per blog itself.
     *
     * @since 1.5.0
     *
     * @param string $key Plugin cache key ('' for the bare prefix).
     * @return string
     */
    function jpkcom_postfilter_apcu_key( string $key ): string {
        static $prefixes = [];

        $blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;

        if ( ! isset( $prefixes[ $blog_id ] ) ) {
            $install = ABSPATH . '|' . ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . ( $GLOBALS['table_prefix'] ?? '' );
            $prefixes[ $blog_id ] = 'jpkpf_' . substr( md5( $install . '|' . $blog_id ), 0, 12 ) . '_';
        }

        return $prefixes[ $blog_id ] . $key;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_cache_generation' ) ) {
    /**
     * The value every key of Layers 2 and 4 starts with; a flush changes it
     *
     * Until 1.7.3 a flush relied on wp_cache_flush_group(). That function
     * always exists, but several drop-ins cannot flush a group (LiteSpeed
     * Cache, the Memcached ones) and answer without doing anything: a post
     * set to private stayed in the lists until the TTL. APCu could only be
     * flushed from a web request, not from WP-CLI or cron.
     *
     * An option, not a cache entry: without a persistent object cache an
     * entry lives for one request, and every APCu lookup would miss.
     *
     * @since 1.8.0
     *
     * @return string '' until the first flush.
     */
    function jpkcom_postfilter_cache_generation(): string {
        // A flush that was put off must not leave this request reading, or
        // writing, under the old value.
        if ( isset( $GLOBALS['_jpkpf_cache_flush_pending'][ (int) get_current_blog_id() ] ) ) {
            jpkcom_postfilter_cache_renew_generation();
        }

        $generation = get_option( 'jpkcom_postfilter_query_generation', '' );

        return is_scalar( $generation ) ? (string) $generation : '';
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_cache_renew_generation' ) ) {
    /**
     * Give the current site a new generation
     *
     * Random, not a counter: two requests that both read 5 would both write
     * 6, and what was cached between them would stay valid.
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_cache_renew_generation(): void {
        $blog_id = (int) get_current_blog_id();

        unset( $GLOBALS['_jpkpf_cache_flush_pending'][ $blog_id ] );
        $GLOBALS['_jpkpf_cache_flushed_at'][ $blog_id ] = microtime( true );

        update_option( 'jpkcom_postfilter_query_generation', bin2hex( random_bytes( 6 ) ), true );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_cache_flush_pending' ) ) {
    /**
     * shutdown: carry out the flushes that were put off, on every site they belong to
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_cache_flush_pending(): void {
        foreach ( array_keys( $GLOBALS['_jpkpf_cache_flush_pending'] ?? [] ) as $blog_id ) {
            if ( $blog_id === (int) get_current_blog_id() ) {
                jpkcom_postfilter_cache_renew_generation();
            } elseif ( function_exists( 'switch_to_blog' ) ) {
                switch_to_blog( $blog_id );
                jpkcom_postfilter_cache_renew_generation();
                restore_current_blog();
            }
        }
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_cache_storage_key' ) ) {
    /**
     * Key an entry is stored under: the generation and the key
     *
     * @since 1.8.0
     *
     * @param string $key Plugin cache key.
     * @return string
     */
    function jpkcom_postfilter_cache_storage_key( string $key ): string {
        $generation = jpkcom_postfilter_cache_generation();

        return $generation === '' ? $key : $generation . '_' . $key;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_cache_get' ) ) {
    /**
     * Get a value from the plugin's object cache group
     *
     * Falls back to APCu if available and Layer 2 is not persistent.
     *
     * @since 1.0.0
     *
     * @param string $key   Cache key.
     * @param bool   $found Optional. Whether the key was found (passed by reference).
     * @return mixed Cached value or false on miss.
     */
    function jpkcom_postfilter_cache_get( string $key, bool &$found = false ): mixed {
        if ( ! JPKCOM_POSTFILTER_CACHE_ENABLED ) {
            $found = false;
            return false;
        }

        if ( ! (bool) jpkcom_postfilter_settings_get( 'cache', 'object_cache_enabled', true ) ) {
            $found = false;
            return false;
        }

        $key = jpkcom_postfilter_cache_storage_key( $key );

        // Try APCu first when Object Cache is not persistent (avoids double-layer on Redis/Memcached)
        if ( jpkcom_postfilter_apcu_available() && ! wp_using_ext_object_cache() ) {
            $value = apcu_fetch( jpkcom_postfilter_apcu_key( $key ), $apcu_success );
            if ( $apcu_success ) {
                $found = true;
                return $value;
            }
        }

        $value = wp_cache_get( $key, JPKCOM_POSTFILTER_CACHE_GROUP, false, $found );
        return $value;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_cache_set' ) ) {
    /**
     * Set a value in the plugin's object cache group
     *
     * Also stores in APCu when available and Object Cache is not persistent.
     *
     * @since 1.0.0
     *
     * @param string $key   Cache key.
     * @param mixed  $value Value to cache.
     * @param int    $ttl   Time-to-live in seconds (0 = no expiry for object cache).
     * @return bool True on success.
     */
    function jpkcom_postfilter_cache_set( string $key, mixed $value, int $ttl = 0 ): bool {
        if ( ! JPKCOM_POSTFILTER_CACHE_ENABLED ) {
            return false;
        }

        if ( ! (bool) jpkcom_postfilter_settings_get( 'cache', 'object_cache_enabled', true ) ) {
            return false;
        }

        $key = jpkcom_postfilter_cache_storage_key( $key );

        if ( jpkcom_postfilter_apcu_available() && ! wp_using_ext_object_cache() ) {
            apcu_store( jpkcom_postfilter_apcu_key( $key ), $value, $ttl );
        }

        return wp_cache_set( $key, $value, JPKCOM_POSTFILTER_CACHE_GROUP, $ttl );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_cache_delete' ) ) {
    /**
     * Delete a value from the plugin's object cache group
     *
     * @since 1.0.0
     *
     * @param string $key Cache key.
     * @return bool True on success.
     */
    function jpkcom_postfilter_cache_delete( string $key ): bool {
        $key = jpkcom_postfilter_cache_storage_key( $key );

        if ( jpkcom_postfilter_apcu_available() ) {
            apcu_delete( jpkcom_postfilter_apcu_key( $key ) );
        }

        return wp_cache_delete( $key, JPKCOM_POSTFILTER_CACHE_GROUP );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_cache_flush_group' ) ) {
    /**
     * Flush all plugin object-cache entries
     *
     * What makes them unreachable is the new generation, with every object
     * cache. Deleting them as well only frees the memory earlier.
     *
     * One save fires save_post and set_object_terms several times: the first
     * flush takes effect at once, further ones within a second are put off
     * to the end of the request (or the next cache access in it).
     *
     * @since 1.0.0
     * @since 1.8.0 Works without group flush support.
     * @return void
     */
    function jpkcom_postfilter_cache_flush_group(): void {
        $blog_id = (int) get_current_blog_id();

        if ( microtime( true ) - (float) ( $GLOBALS['_jpkpf_cache_flushed_at'][ $blog_id ] ?? 0 ) > 1 ) {
            jpkcom_postfilter_cache_renew_generation();
        } else {
            $GLOBALS['_jpkpf_cache_flush_pending'][ $blog_id ] = true;
            if ( ! has_action( 'shutdown', 'jpkcom_postfilter_cache_flush_pending' ) ) {
                add_action( 'shutdown', 'jpkcom_postfilter_cache_flush_pending', 1, 0 );
            }
            return;
        }

        if ( wp_cache_supports( 'flush_group' ) ) {
            wp_cache_flush_group( JPKCOM_POSTFILTER_CACHE_GROUP );
        }

        if ( jpkcom_postfilter_apcu_available() ) {
            // apcu_cache_info( true ) means $limited = true, and the limited form
            // OMITS cache_list from its return value - so the isset() below was
            // always false and this whole loop was dead code. Every invalidation
            // path in the plugin (save_post, deleted_post, the term hooks, the
            // settings save, and both admin "Clear cache" buttons) therefore left
            // the APCu layer untouched while reporting success, and stale query
            // results survived until their TTL. Measured: 20 jpkpf_ entries before
            // the call, 20 after. Guarded by a source-text assertion in
            // tests/test-abilities.php, because apc.enable_cli is 0 and no
            // behavioural test can reach this branch under WP-CLI.
            // Only this site's entries (1.5.0): the prefix carries the site.
            $own  = jpkcom_postfilter_apcu_key( '' );
            $info = apcu_cache_info( false );
            if ( isset( $info['cache_list'] ) && is_array( $info['cache_list'] ) ) {
                foreach ( $info['cache_list'] as $entry ) {
                    $entry_key = $entry['info'] ?? $entry['key'] ?? '';
                    if ( str_starts_with( (string) $entry_key, $own ) ) {
                        apcu_delete( (string) $entry_key );
                    }
                }
            }
        }
    }
}


// ---------------------------------------------------------------------------
// Layer 3 – Transient helpers
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_transient_key' ) ) {
    /**
     * Name of a plugin transient, with the generation of the last clean-up
     *
     * With a persistent object cache transients are not in the options table
     * and cannot be listed. Clearing them therefore changes their names; the
     * old ones expire.
     *
     * @since 1.8.0
     *
     * @param string $key Transient key (without plugin prefix).
     * @return string
     */
    function jpkcom_postfilter_transient_key( string $key ): string {
        $generation = (int) get_option( 'jpkcom_postfilter_cache_generation', 0 );

        return 'jpkpf_' . ( $generation > 0 ? 'g' . $generation . '_' : '' ) . $key;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_transient_flush_all' ) ) {
    /**
     * Clear all plugin transients, wherever they are stored
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_transient_flush_all(): void {
        global $wpdb;

        update_option( 'jpkcom_postfilter_cache_generation', (int) get_option( 'jpkcom_postfilter_cache_generation', 0 ) + 1, true );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_jpkpf\\_%' OR option_name LIKE '\\_transient\\_timeout\\_jpkpf\\_%'" );

        // The per-request memo of the term slugs (url-policy.php).
        $GLOBALS['_jpkpf_terms_memo_gen'] = (int) ( $GLOBALS['_jpkpf_terms_memo_gen'] ?? 0 ) + 1;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_transient_get' ) ) {
    /**
     * Get a plugin transient value
     *
     * @since 1.0.0
     *
     * @param string $key Transient key (without plugin prefix).
     * @return mixed Transient value or false on miss.
     */
    function jpkcom_postfilter_transient_get( string $key ): mixed {
        if ( ! JPKCOM_POSTFILTER_CACHE_ENABLED ) {
            return false;
        }

        if ( ! (bool) jpkcom_postfilter_settings_get( 'cache', 'transient_cache_enabled', true ) ) {
            return false;
        }

        return get_transient( jpkcom_postfilter_transient_key( $key ) );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_transient_set' ) ) {
    /**
     * Set a plugin transient value
     *
     * @since 1.0.0
     *
     * @param string $key   Transient key (without plugin prefix).
     * @param mixed  $value Value to store.
     * @param int    $ttl   Expiration in seconds. Defaults to JPKCOM_POSTFILTER_CACHE_TTL.
     * @return bool True on success.
     */
    function jpkcom_postfilter_transient_set( string $key, mixed $value, int $ttl = JPKCOM_POSTFILTER_CACHE_TTL ): bool {
        if ( ! JPKCOM_POSTFILTER_CACHE_ENABLED ) {
            return false;
        }

        if ( ! (bool) jpkcom_postfilter_settings_get( 'cache', 'transient_cache_enabled', true ) ) {
            return false;
        }

        return set_transient( jpkcom_postfilter_transient_key( $key ), $value, $ttl );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_transient_delete' ) ) {
    /**
     * Delete a plugin transient value
     *
     * @since 1.0.0
     *
     * @param string $key Transient key (without plugin prefix).
     * @return bool True on success.
     */
    function jpkcom_postfilter_transient_delete( string $key ): bool {
        return delete_transient( jpkcom_postfilter_transient_key( $key ) );
    }
}


// ---------------------------------------------------------------------------
// Layer 4 – APCu helpers
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_apcu_available' ) ) {
    /**
     * Check whether APCu is available and usable
     *
     * @since 1.0.0
     *
     * @return bool True when APCu extension is loaded and enabled.
     */
    function jpkcom_postfilter_apcu_available(): bool {
        static $available = null;

        if ( $available === null ) {

            // apcu_enabled() answers exactly this question and never emits a
            // diagnostic. The previous chain ended in apcu_cache_info( true ),
            // which raises "No APC info available" whenever the extension is
            // loaded but not active for the running SAPI — the normal case
            // under WP-CLI, where apc.enable_cli defaults to 0. ini_get(
            // 'apc.enabled' ) does not catch that, because it reports the
            // web-SAPI setting.
            //
            // Not cosmetic: with display_errors on, that warning is printed
            // into the response body. In a fragment response it lands inside
            // the swapped markup.
            $available = extension_loaded( 'apcu' )
                && function_exists( 'apcu_enabled' )
                && apcu_enabled()
                && function_exists( 'apcu_fetch' );

        }

        return $available;
    }
}


// ---------------------------------------------------------------------------
// Query cache helpers
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_query_cache_key' ) ) {
    /**
     * Generate a deterministic cache key from WP_Query arguments
     *
     * WPML and Polylang narrow a query inside WP_Query, after this key is
     * built, so the arguments are the same in every language: until 1.7.3 the
     * language requested first after a flush filled the entry for all of them.
     *
     * @since 1.0.0
     * @since 1.8.0 With the current language; prefix `list_` (new entry format).
     *
     * @param array<string, mixed> $query_args WP_Query arguments.
     * @param array<string, string[]> $active_filters Active taxonomy filters.
     * @return string MD5-based cache key.
     */
    function jpkcom_postfilter_query_cache_key( array $query_args, array $active_filters = [] ): string {
        $data = [
            'args'    => $query_args,
            // Normalised (1.5.0): `a+b` and `b+a` are one selection and one entry.
            'filters' => function_exists( 'jpkcom_postfilter_normalize_filters' )
                ? jpkcom_postfilter_normalize_filters( $active_filters )
                : $active_filters,
        ];
        // A list without paging is the same on every page number.
        if ( (int) ( $query_args['posts_per_page'] ?? 0 ) === -1 ) {
            unset( $data['args']['paged'] );
        }
        ksort( $data['args'] );
        ksort( $data['filters'] );

        $language = jpkcom_postfilter_terms_cache_language();
        if ( $language !== '' ) {
            $data['language'] = $language;
        }

        /**
         * Filter what else the result of a list query depends on.
         *
         * For plugins that change the query from inside (`pre_get_posts`,
         * `posts_where`) depending on the visitor, e.g. a membership plugin:
         * return the group of users that sees the same posts. Every distinct
         * value gets its own cache entry.
         *
         * @since 1.8.0
         *
         * @param array<int|string, scalar> $context        Default empty.
         * @param array<string, mixed>      $query_args     WP_Query arguments.
         * @param array<string, string[]>   $active_filters Active taxonomy filters.
         */
        $context = (array) apply_filters( 'jpkcom_postfilter_query_cache_context', [], $query_args, $active_filters );
        if ( $context !== [] ) {
            $data['context'] = $context;
        }

        return 'list_' . md5( serialize( $data ) );
    }
}


// ---------------------------------------------------------------------------
// Cache invalidation hooks
// ---------------------------------------------------------------------------

/**
 * Flush query caches when a post is saved or deleted
 *
 * @since 1.0.0
 */
add_action( 'save_post', static function ( int $post_id ): void {
    if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
        return;
    }
    jpkcom_postfilter_cache_flush_group();
    jpkcom_postfilter_debug_log( 'Query cache flushed on post save', [ 'post_id' => $post_id ] );
} );

add_action( 'deleted_post', static function ( int $post_id ): void {
    jpkcom_postfilter_cache_flush_group();
    jpkcom_postfilter_debug_log( 'Query cache flushed on post delete', [ 'post_id' => $post_id ] );
} );

/**
 * Flush taxonomy term caches when terms are created/edited/deleted
 *
 * @since 1.0.0
 */
/**
 * Delete both hide_empty variants of a taxonomy term transient
 *
 * @since 1.0.0
 *
 * @param string $taxonomy Taxonomy slug.
 */
$_jpkpf_flush_taxonomy_transients = static function ( string $taxonomy ): void {
    foreach ( jpkcom_postfilter_terms_cache_languages() as $language ) {
        jpkcom_postfilter_transient_delete( jpkcom_postfilter_terms_cache_key( $taxonomy, true, $language ) );
        jpkcom_postfilter_transient_delete( jpkcom_postfilter_terms_cache_key( $taxonomy, false, $language ) );
    }
    jpkcom_postfilter_transient_delete( 'slugs_' . $taxonomy );
    $GLOBALS['_jpkpf_terms_memo_gen'] = (int) ( $GLOBALS['_jpkpf_terms_memo_gen'] ?? 0 ) + 1;
    jpkcom_postfilter_cache_flush_group();
};

add_action( 'created_term', static function ( int $term_id, int $tt_id, string $taxonomy ) use ( $_jpkpf_flush_taxonomy_transients ): void {
    $_jpkpf_flush_taxonomy_transients( $taxonomy );
}, 10, 3 );

add_action( 'edited_term', static function ( int $term_id, int $tt_id, string $taxonomy ) use ( $_jpkpf_flush_taxonomy_transients ): void {
    $_jpkpf_flush_taxonomy_transients( $taxonomy );
}, 10, 3 );

add_action( 'delete_term', static function ( int $term_id, int $tt_id, string $taxonomy ) use ( $_jpkpf_flush_taxonomy_transients ): void {
    $_jpkpf_flush_taxonomy_transients( $taxonomy );
}, 10, 3 );

// Also flush when terms are assigned to / removed from posts (count changes).
add_action( 'set_object_terms', static function ( int $object_id, array $terms, array $tt_ids, string $taxonomy ) use ( $_jpkpf_flush_taxonomy_transients ): void {
    $_jpkpf_flush_taxonomy_transients( $taxonomy );
}, 10, 4 );

// And when a post appears or disappears: with "hide empty", a term is in the
// filter bar from its first published post on. A scheduled post is published
// without any of the term hooks above (1.8.0). After core has counted, which
// happens on the same hook at 10.
add_action( 'transition_post_status', static function ( string $new_status, string $old_status, object $post ) use ( $_jpkpf_flush_taxonomy_transients ): void {
    if ( ( $new_status === 'publish' ) !== ( $old_status === 'publish' ) ) {
        foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
            $_jpkpf_flush_taxonomy_transients( $taxonomy );
        }
    }
}, 20, 3 );


// ---------------------------------------------------------------------------
// Cache stats
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_cache_stats' ) ) {
    /**
     * Retrieve cache statistics for the admin panel
     *
     * @since 1.0.0
     *
     * @return array{apcu_available: bool, apcu_info: array<string,mixed>|null, object_cache_external: bool} Stats array.
     */
    function jpkcom_postfilter_cache_stats(): array {
        $apcu_info = null;
        if ( jpkcom_postfilter_apcu_available() ) {
            $raw        = apcu_cache_info( true );
            $apcu_info  = is_array( $raw ) ? $raw : [];
        }

        return [
            'apcu_available'       => jpkcom_postfilter_apcu_available(),
            'apcu_info'            => $apcu_info,
            'object_cache_external' => wp_using_ext_object_cache(),
        ];
    }
}
