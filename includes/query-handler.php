<?php
/**
 * Query Handler
 *
 * Builds and executes WP_Query instances for filtered post lists.
 *
 * Responsibilities:
 *  - Convert active filter maps into WP tax_query arrays
 *  - Wrap WP_Query construction with object-cache caching
 *  - Modify the main query on filter URL requests (via pre_get_posts)
 *
 * @package   JPKCom_Post_Filter
 * @since     1.0.0
 */

declare(strict_types=1);

if ( ! defined( constant_name: 'ABSPATH' ) ) {
    exit;
}


// ---------------------------------------------------------------------------
// Tax query builder
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_build_tax_query' ) ) {
    /**
     * Build a WP_Query tax_query array from an active filters map
     *
     * Each taxonomy group uses OR logic between its own terms (e.g., posts in
     * category-A OR category-B). Multiple taxonomy groups are combined with AND
     * logic (e.g., must match the category group AND the tag group).
     *
     * @since 1.0.0
     *
     * @param array<string, string[]> $active_filters Taxonomy slug => term slugs.
     * @return array<int|string, mixed> WP-compatible tax_query array.
     */
    function jpkcom_postfilter_build_tax_query( array $active_filters ): array {
        if ( empty( $active_filters ) ) {
            return [];
        }

        $clauses = [];

        foreach ( $active_filters as $taxonomy => $term_slugs ) {
            $taxonomy   = sanitize_key( $taxonomy );
            $term_slugs = array_values( array_filter(
                array_map( 'sanitize_title', (array) $term_slugs )
            ) );

            if ( $taxonomy === '' || empty( $term_slugs ) ) {
                continue;
            }

            if ( ! taxonomy_exists( $taxonomy ) ) {
                jpkcom_postfilter_debug_log( "build_tax_query: taxonomy does not exist: {$taxonomy}" );
                continue;
            }

            $clauses[] = [
                'taxonomy' => $taxonomy,
                'field'    => 'slug',
                'terms'    => $term_slugs,
                'operator' => 'IN', // OR within the same taxonomy group
            ];
        }

        if ( empty( $clauses ) ) {
            return [];
        }

        if ( count( $clauses ) === 1 ) {
            return $clauses;
        }

        // Multiple taxonomy groups → require ALL to match (AND)
        return array_merge( [ 'relation' => 'AND' ], $clauses );
    }
}


// ---------------------------------------------------------------------------
// Post types a list may show
// ---------------------------------------------------------------------------

// Also in the list of the main file. Right after an update that file can still
// be the old one for a moment (OPcache), and every list of an internal post
// type would be empty - long enough for a page cache.
require_once __DIR__ . '/internal-types.php';

if ( ! function_exists( function: 'jpkcom_postfilter_post_type_is_listable' ) ) {
    /**
     * Whether a list may show a post type to whoever reads the page
     *
     * The post type comes from a shortcode or block attribute, which every
     * contributor can write. Plugins keep form submissions or logs in
     * internal post types with the status "publish": until 1.7.3 a list
     * printed them. An internal type has to be allowed on this site, see
     * includes/internal-types.php.
     *
     * @since 1.8.0
     *
     * @param string $post_type Post type slug.
     * @return bool
     */
    function jpkcom_postfilter_post_type_is_listable( string $post_type ): bool {
        $object   = get_post_type_object( $post_type );
        // A type can be registered only in wp-admin, or not any more since a
        // change of theme: WP_Query lists its entries all the same, so an
        // administrator can allow it by name.
        $listable = $object !== null
            ? jpkcom_postfilter_type_is_public( $object ) || jpkcom_postfilter_internal_type_is_allowed( $object )
            : in_array( $post_type, jpkcom_postfilter_listable_types(), true );

        /**
         * Filter whether lists may show a post type.
         *
         * Return true to list an internal post type on purpose. Everybody who
         * can write a post can then print its published entries.
         *
         * @since 1.8.0
         *
         * @param bool   $listable  Default: viewable, public or allowed under
         *                          "Internal Post Types in Lists".
         * @param string $post_type Post type slug.
         */
        return (bool) apply_filters( 'jpkcom_postfilter_post_type_is_listable', $listable, $post_type );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_list_post_types' ) ) {
    /**
     * What a list attribute's post type means for WP_Query
     *
     * @since 1.8.0
     *
     * @param string $post_type Post type slug, or 'any'.
     * @return string|string[]|null The value for `post_type`, null when nothing may be listed.
     */
    function jpkcom_postfilter_list_post_types( string $post_type ): string|array|null {
        if ( $post_type !== 'any' ) {
            return jpkcom_postfilter_post_type_is_listable( $post_type ) ? $post_type : null;
        }

        // What WP_Query makes of 'any'. An internal type can be among them
        // when it is registered with exclude_from_search = false.
        $searchable = array_values( get_post_types( [ 'exclude_from_search' => false ] ) );
        jpkcom_postfilter_settle_any_list( $searchable );
        $listable   = array_values( array_filter( $searchable, 'jpkcom_postfilter_post_type_is_listable' ) );

        if ( $listable === $searchable ) {
            return 'any';
        }

        return $listable !== [] ? $listable : null;
    }
}


// ---------------------------------------------------------------------------
// Query args builder
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_build_query_args' ) ) {
    /**
     * Build WP_Query args for a filtered post list
     *
     * Merges caller attributes with active filters into a complete set of
     * WP_Query arguments. Accepted keys in `$atts`:
     *
     *   post_type  (string)  Post type slug, or an array. Default: 'post'
     *   limit      (int)     posts_per_page value.        Default: -1 (all)
     *   orderby    (string)  WP orderby value.            Default: 'date'
     *   order      (string)  ASC|DESC.                    Default: 'DESC'
     *   paged      (int)     Current pagination page.     Default: auto-detected
     *
     * @since 1.0.0
     *
     * @param array<string, mixed>    $atts           Caller-supplied arguments.
     * @param array<string, string[]> $active_filters Active taxonomy => term slugs.
     * @return array<string, mixed> Complete WP_Query args.
     */
    function jpkcom_postfilter_build_query_args( array $atts, array $active_filters = [] ): array {
        $post_type = $atts['post_type'] ?? 'post';
        $post_type = is_array( $post_type ) ? array_map( 'sanitize_key', $post_type ) : sanitize_key( (string) $post_type );
        $limit     = (int) ( $atts['limit'] ?? -1 );
        $orderby   = sanitize_key( (string) ( $atts['orderby'] ?? 'date' ) );
        $order     = strtoupper( sanitize_key( (string) ( $atts['order'] ?? 'DESC' ) ) );
        $order     = in_array( $order, [ 'ASC', 'DESC' ], true ) ? $order : 'DESC';
        $paged     = isset( $atts['paged'] ) ? (int) $atts['paged'] : max( 1, (int) get_query_var( 'paged' ) );

        $args = [
            'post_type'           => $post_type,
            'posts_per_page'      => $limit,
            'orderby'             => $orderby,
            'order'               => $order,
            'paged'               => $paged,
            'post_status'         => 'publish',
            'ignore_sticky_posts' => true,
            'no_found_rows'       => ( $limit === -1 ), // Skip COUNT(*) when not paginating
        ];

        // Pass through a small set of extra WP_Query args, each coerced into a
        // shape it is safe to hand to WP_Query.
        //
        // These used to be copied verbatim. Both shortcodes go through
        // shortcode_atts() and the block callback passes four fixed keys, but
        // the abilities integration does forward caller input: the query
        // ability hands its `search` argument through as `s`, sanitised here.
        // Because that makes the cache key caller-controlled, the ability sets
        // `cache => false` on the returned args whenever a search term is
        // present — see jpkcom_postfilter_ability_query_posts(). Every other key
        // below is coerced into a shape it is safe to hand to WP_Query.
        //
        // `meta_query` is deliberately not accepted: it is a nested structure
        // that cannot be meaningfully validated in passing. Callers that need
        // it can use the `jpkcom_postfilter_query_args` filter below, which
        // runs with full knowledge of its own input.
        if ( isset( $atts['s'] ) ) {
            $args['s'] = sanitize_text_field( (string) $atts['s'] );
        }

        if ( isset( $atts['meta_key'] ) && is_scalar( $atts['meta_key'] ) ) {
            $meta_key = sanitize_text_field( (string) $atts['meta_key'] );

            if ( $meta_key !== '' ) {
                $args['meta_key'] = $meta_key;

                // meta_value without meta_key is meaningless to WP_Query.
                if ( isset( $atts['meta_value'] ) && is_scalar( $atts['meta_value'] ) ) {
                    $args['meta_value'] = sanitize_text_field( (string) $atts['meta_value'] );
                }
            }
        }

        if ( isset( $atts['author'] ) ) {
            $authors = array_values( array_filter(
                array_map( 'absint', is_array( $atts['author'] ) ? $atts['author'] : explode( ',', (string) $atts['author'] ) )
            ) );

            if ( ! empty( $authors ) ) {
                $args['author__in'] = $authors;
            }
        }

        foreach ( [ 'year', 'monthnum' ] as $date_key ) {
            if ( isset( $atts[ $date_key ] ) ) {
                $value = absint( $atts[ $date_key ] );

                if ( $value > 0 ) {
                    $args[ $date_key ] = $value;
                }
            }
        }

        // Apply taxonomy filters
        $tax_query = jpkcom_postfilter_build_tax_query( $active_filters );
        if ( ! empty( $tax_query ) ) {
            $args['tax_query'] = $tax_query;
        }

        /**
         * Filter the built WP_Query args before execution
         *
         * @since 1.0.0
         *
         * @param array<string, mixed>    $args           Complete WP_Query arguments.
         * @param array<string, mixed>    $atts           Original caller attributes.
         * @param array<string, string[]> $active_filters Active taxonomy => term slugs.
         */
        return (array) apply_filters( 'jpkcom_postfilter_query_args', $args, $atts, $active_filters );
    }
}


// ---------------------------------------------------------------------------
// Cached query execution
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_query_is_random' ) ) {
    /**
     * Whether a query is ordered at random
     *
     * `rand`, `RAND(5)`, as a string of several fields or as an array. A
     * cached random order stays the same for everyone until the TTL.
     *
     * @since 1.8.0
     *
     * @param array<string, mixed> $query_args WP_Query arguments.
     * @return bool
     */
    function jpkcom_postfilter_query_is_random( array $query_args ): bool {
        $orderby = $query_args['orderby'] ?? '';
        $fields  = is_array( $orderby ) ? array_keys( $orderby ) : [ is_scalar( $orderby ) ? (string) $orderby : '' ];

        return preg_grep( '/(^|\s)rand(\(\d*\))?(\s|$)/i', array_map( 'strval', $fields ) ) !== [];
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_query_to_cache' ) ) {
    /**
     * What is stored of an executed query: the query without its posts, plus their IDs
     *
     * Until 1.7.3 the whole WP_Query was stored, posts included. A hit
     * printed the posts as they were when the entry was made, and with APCu
     * the templates loaded meta, terms and thumbnails post by post, because
     * WP_Query primes those caches only when it runs.
     *
     * @since 1.8.0
     *
     * @param \WP_Query $query Executed query.
     * @return array{query: \WP_Query, posts: array<int, string>}|null Null when it is not worth, or not possible, to store it.
     */
    function jpkcom_postfilter_query_to_cache( \WP_Query $query ): ?array {
        // Every page number past the last one would be an entry of its own.
        if ( $query->posts === [] && (int) $query->get( 'paged' ) > 1 ) {
            return null;
        }

        $posts = [];
        foreach ( (array) $query->posts as $post ) {
            if ( ! $post instanceof \WP_Post ) {
                return null; // `fields` set through jpkcom_postfilter_query_args
            }
            $posts[ $post->ID ] = $post->post_type . '|' . $post->post_status;
        }

        // Posts a plugin made up (ID 0 or below) or listed twice through
        // `the_posts` cannot be loaded again by their ID.
        if ( count( $posts ) !== count( (array) $query->posts ) || ( $posts !== [] && min( array_keys( $posts ) ) < 1 ) ) {
            return null;
        }

        $empty        = clone $query;
        $empty->posts = [];
        $empty->post  = null;

        return [ 'query' => $empty, 'posts' => $posts ];
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_query_from_cache' ) ) {
    /**
     * The query a cache entry stands for, with the posts as they are now
     *
     * @since 1.8.0
     *
     * @param mixed $entry Cached value.
     * @return \WP_Query|null Null when there is no usable entry: also when one of the posts is gone or changed its status.
     */
    function jpkcom_postfilter_query_from_cache( mixed $entry ): ?\WP_Query {
        if ( ! is_array( $entry ) || ! ( $entry['query'] ?? null ) instanceof \WP_Query || ! is_array( $entry['posts'] ?? null ) ) {
            return null;
        }

        // One query each for the posts, their terms and their meta.
        _prime_post_caches( array_keys( $entry['posts'] ), true, true );

        $posts = [];
        foreach ( $entry['posts'] as $id => $state ) {
            $post = get_post( $id );
            if ( ! $post instanceof \WP_Post || $post->post_type . '|' . $post->post_status !== $state ) {
                return null;
            }
            $posts[] = $post;
        }

        // The object cache of a request hands out the same object every time.
        $query        = clone $entry['query'];
        $query->posts = $posts;
        $query->post  = $posts[0] ?? null;

        update_post_thumbnail_cache( $query );

        return $query;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_run_query' ) ) {
    /**
     * Execute a WP_Query with object-cache caching
     *
     * Results are stored using the cache manager. Pass `'cache' => false` in
     * `$query_args` to bypass the cache for a specific call. A random order is
     * never cached.
     *
     * @since 1.0.0
     *
     * @param array<string, mixed>    $query_args     WP_Query arguments.
     * @param array<string, string[]> $active_filters Active filters (part of cache key).
     * @return \WP_Query Executed query object.
     */
    function jpkcom_postfilter_run_query( array $query_args, array $active_filters = [] ): \WP_Query {
        $cache_enabled = JPKCOM_POSTFILTER_CACHE_ENABLED && (bool) ( $query_args['cache'] ?? true );
        unset( $query_args['cache'] );

        $cache_enabled = $cache_enabled && ! jpkcom_postfilter_query_is_random( $query_args );

        // Only flat selections are worth an entry. Under crawler load every
        // deep combination was a write that was never read again, and the
        // per-combination key space has no useful upper bound.
        if ( $cache_enabled && function_exists( 'jpkcom_postfilter_count_filter_terms' ) ) {
            $max_terms = defined( 'JPKCOM_POSTFILTER_QUERY_CACHE_MAX_TERMS' ) ? (int) JPKCOM_POSTFILTER_QUERY_CACHE_MAX_TERMS : 1;

            /**
             * Filter whether this query result is cached.
             *
             * @since 1.5.0
             *
             * @param bool                    $cache          Default: at most JPKCOM_POSTFILTER_QUERY_CACHE_MAX_TERMS
             *                                                (1) terms and no unknown slug.
             * @param array<string, string[]> $active_filters Active filters.
             */
            $cache_enabled = (bool) apply_filters(
                'jpkcom_postfilter_cache_query',
                jpkcom_postfilter_count_filter_terms( $active_filters ) <= $max_terms
                    && ! ( function_exists( 'jpkcom_postfilter_filters_have_unknown_terms' ) && jpkcom_postfilter_filters_have_unknown_terms( $active_filters ) ),
                $active_filters
            );
        }

        if ( $cache_enabled ) {
            $cache_key    = jpkcom_postfilter_query_cache_key( $query_args, $active_filters );
            $cached_query = jpkcom_postfilter_query_from_cache( jpkcom_postfilter_cache_get( $cache_key ) );

            if ( $cached_query !== null ) {
                jpkcom_postfilter_debug_log( 'run_query: cache hit', [ 'key' => $cache_key ] );
                return $cached_query;
            }
        }

        $query = new \WP_Query( $query_args );

        $entry = $cache_enabled ? jpkcom_postfilter_query_to_cache( $query ) : null;

        if ( $entry !== null ) {
            $ttl = (int) jpkcom_postfilter_settings_get( 'cache', 'cache_ttl', JPKCOM_POSTFILTER_CACHE_TTL );
            jpkcom_postfilter_cache_set( $cache_key, $entry, $ttl );
            jpkcom_postfilter_debug_log( 'run_query: cached', [ 'key' => $cache_key, 'found' => $query->found_posts ] );
        }

        return $query;
    }
}


// ---------------------------------------------------------------------------
// Main query modification
// ---------------------------------------------------------------------------

/**
 * Apply active tax filters to the main query on filter URL requests
 *
 * Fires after WP_Query::parse_query() sets conditional tags. Only runs on the
 * main frontend query when a filter URL is active.
 *
 * @since 1.0.0
 */
add_action( 'pre_get_posts', static function ( \WP_Query $query ): void {

    if ( ! $query->is_main_query() || is_admin() ) {
        return;
    }

    if ( (string) $query->get( 'jpkcom_filter_path' ) === '' ) {
        return;
    }

    $active_filters = jpkcom_postfilter_get_active_filters();
    if ( empty( $active_filters ) ) {
        return;
    }

    $tax_query = jpkcom_postfilter_build_tax_query( $active_filters );
    if ( empty( $tax_query ) ) {
        return;
    }

    $existing = $query->get( 'tax_query' );
    $existing = is_array( $existing ) ? $existing : [];
    $query->set( 'tax_query', array_merge( $existing, $tax_query ) );

    // A filter page of the blog still counts as is_home, where WP_Query puts
    // every sticky post on top, whatever the tax_query says (1.8.0). Sticky
    // posts that match keep their place by date, as in core's term archives.
    $query->set( 'ignore_sticky_posts', true );

    jpkcom_postfilter_debug_log( 'pre_get_posts: tax_query applied to main query', [
        'tax_query' => $tax_query,
    ] );

}, 10 );
