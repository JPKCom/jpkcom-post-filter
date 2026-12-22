<?php
/**
 * Lists of internal post types (1.8.0)
 *
 * Since 1.8.0 a list only shows post types with public content
 * (jpkcom_postfilter_post_type_is_listable()): the post type comes from a
 * shortcode or block attribute, which every author can write, and plugins keep
 * form entries and orders in internal post types. But testimonials, team
 * members or FAQs are often registered with `public => false` as well, only
 * because they need no pages of their own - and a list of them is what the
 * plugin was installed for. So:
 *
 * - **Once, at the update,** the site is searched for lists that exist today:
 *   published posts and their meta (page builders), widgets, theme options and
 *   the HTML templates of the theme. An internal type found there is allowed
 *   if it looks like editorial content (jpkcom_postfilter_type_looks_editorial()).
 *   The option `jpkcom_postfilter_listable_types` holds the allowed ones, the
 *   General page shows them.
 * - **Every other internal type stays closed.** Administrators get a notice
 *   that names type and place, with a button to allow it, and see a short
 *   explanation where the list would be. Visitors and other users see nothing.
 * - **Content written later never allows a type,** or an author could open one.
 *
 * The search reads the tables in small parts by primary key, spread over
 * several requests where a site is large (jpkcom_postfilter_list_scan_continue()).
 * Until it is through, editorial-looking types stay visible as before.
 *
 * Post types can be registered later than `init`, or only on the front end.
 * The search therefore works on names; a name that is not registered at that
 * moment is decided when a list asks for it.
 *
 * @package   JPKCom_Post_Filter
 * @since     1.8.0
 */

declare(strict_types=1);

if ( ! defined( constant_name: 'ABSPATH' ) ) {
    exit;
}

/**
 * Internal post types of WordPress plugins that hold no editorial content but
 * are registered like it. The core's own are recognised by `_builtin`.
 */
const JPKCOM_POSTFILTER_TECHNICAL_TYPES = '/^(?:acf-|acfe-|astra-|bp-|bricks_|ct_template$|custom-css-js$|edd_|elementor_|et_pb_|et_theme_|et_header_|et_body_|et_footer_|feedback$|fl-|flamingo_|fluentform|formidable|frm_|gp_elements$|gp_font$|jet-|jp_mem_|jp_pay_|kadence_|mailpoet_|mc4wp|ml-slider$|nf_|oxy_|_pods_|popup|postman_|rank_math_|scheduled-action$|seopress_|shop_|submission|tablepress_|templatera$|um_|vc_|vc4_|wc_|wc-|woocommerce|wp_log|wp-types-|wpcf7|wpcode|wpdiscuz|wpforms|wpml)/';

/**
 * Internal post types that hold parts of the site's pages: synced patterns and
 * templates of the core and of page builders. Lists live in them, and only
 * people who build the site write there.
 */
const JPKCOM_POSTFILTER_TEMPLATE_TYPES = '/^(?:wp_(?:block|template|template_part|navigation)|elementor_library|ct_template|oxy_user_library|bricks_template|breakdance_\w+|fl-builder-template|fl-theme-layout|et_pb_layout|et_template|et_(?:header|body|footer)_layout|gp_elements|kadence_element|astra-advanced-hook|jet-(?:engine|theme-core|popup|menu|woo-builder)|templatera|vc4_templates|vc_grid_item|popup|brizy[-_]\w+)$/';


// ---------------------------------------------------------------------------
// What a post type is
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_type_is_public' ) ) {
    /**
     * Whether a post type has public content
     *
     * Viewable or public: Elementor and Oxygen offer types with `public` but
     * without `publicly_queryable` as well.
     *
     * @since 1.8.0
     *
     * @param object $type Post type object.
     * @return bool
     */
    function jpkcom_postfilter_type_is_public( object $type ): bool {
        return is_post_type_viewable( $type ) || ! empty( $type->public );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_type_looks_editorial' ) ) {
    /**
     * Whether an internal post type looks like content written for visitors
     *
     * Edited in wp-admin with exactly the capabilities of posts or pages.
     * Plugins that store orders, form entries or their own configuration give
     * their types capabilities of their own, or forbid creating entries by
     * hand; the known exceptions are in JPKCOM_POSTFILTER_TECHNICAL_TYPES.
     *
     * @since 1.8.0
     *
     * @param object $type Post type object.
     * @return bool
     */
    function jpkcom_postfilter_type_looks_editorial( object $type ): bool {
        if ( ! empty( $type->_builtin ) || empty( $type->show_ui ) || preg_match( JPKCOM_POSTFILTER_TECHNICAL_TYPES, (string) $type->name ) === 1 ) {
            return false;
        }

        foreach ( [ 'post', 'page' ] as $base ) {
            $default = get_post_type_capabilities( (object) [
                'capability_type' => $base,
                'map_meta_cap'    => ! empty( $type->map_meta_cap ),
                'capabilities'    => [],
            ] );
            if ( (array) $type->cap == (array) $default ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- any order
                return true;
            }
        }

        return false;
    }
}


// ---------------------------------------------------------------------------
// The setting: allowed internal types
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_clean_type_names' ) ) {
    /**
     * A list of post type names from anywhere
     *
     * @since 1.8.0
     *
     * @param mixed $value Anything.
     * @return string[]
     */
    function jpkcom_postfilter_clean_type_names( mixed $value ): array {
        $names = array_map( static fn( mixed $name ): string => is_scalar( $name ) ? sanitize_key( (string) $name ) : '', is_array( $value ) ? $value : [] );

        // register_post_type() takes no longer ones.
        return array_values( array_unique( array_filter( $names, static fn( string $name ): bool => $name !== '' && strlen( $name ) <= 20 ) ) );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_listable_types' ) ) {
    /**
     * The internal post types lists may show on this site
     *
     * An option of its own and not a key of the General settings: the General
     * form of an older version (after a downgrade), an import from one and the
     * settings notice of the update all write that array without the key, and
     * the lists would be gone.
     *
     * @since 1.8.0
     *
     * @return string[]
     */
    function jpkcom_postfilter_listable_types(): array {
        return jpkcom_postfilter_clean_type_names( get_option( 'jpkcom_postfilter_listable_types', [] ) );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_allow_types' ) ) {
    /**
     * Add internal post types to the allowed ones
     *
     * @since 1.8.0
     *
     * @param string[] $names Post type names.
     * @return void
     */
    function jpkcom_postfilter_allow_types( array $names ): void {
        $allowed = jpkcom_postfilter_listable_types();
        $wanted  = array_values( array_unique( array_merge( $allowed, jpkcom_postfilter_clean_type_names( $names ) ) ) );

        if ( $wanted !== $allowed ) {
            update_option( 'jpkcom_postfilter_listable_types', $wanted, true );
        }
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_internal_type_choices' ) ) {
    /**
     * What the General page offers: allowed types, refused ones, and registered ones that look editorial
     *
     * @since 1.8.0
     *
     * @return array<string, array{label: string, missing: bool}> Keyed by name.
     */
    function jpkcom_postfilter_internal_type_choices(): array {
        $allowed = jpkcom_postfilter_listable_types();
        $names   = array_merge( $allowed, array_keys( jpkcom_postfilter_refused_lists() ) );

        foreach ( get_post_types( [], 'objects' ) as $type ) {
            if ( jpkcom_postfilter_type_looks_editorial( $type ) ) {
                $names[] = $type->name;
            }
        }

        $choices = [];
        foreach ( array_unique( $names ) as $name ) {
            $type = get_post_type_object( $name );
            // Meanwhile public: nothing to allow, but what is stored stays visible.
            if ( $type === null || in_array( $name, $allowed, true ) || ! jpkcom_postfilter_type_is_public( $type ) ) {
                $choices[ $name ] = [ 'label' => (string) ( $type->labels->singular_name ?? $name ), 'missing' => $type === null ];
            }
        }

        return $choices;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_sanitize_listable_types' ) ) {
    /**
     * Sanitize the allowed internal post types
     *
     * The form sends `types` (ticked) and `offered` (all it showed). A type
     * the form did not show stays as it is: the page may have been opened
     * before the update added it. No value at all, from a form without the
     * field, changes nothing for the same reason.
     *
     * @since 1.8.0
     *
     * @param mixed $input Form input, or a plain list from code.
     * @return string[]
     */
    function jpkcom_postfilter_sanitize_listable_types( mixed $input ): array {
        $stored = jpkcom_postfilter_listable_types();

        if ( ! is_array( $input ) ) {
            return $stored;
        }
        if ( ! isset( $input['offered'] ) ) {
            return jpkcom_postfilter_clean_type_names( $input );
        }

        $offered = jpkcom_postfilter_clean_type_names( is_string( $input['offered'] ) ? explode( ',', $input['offered'] ) : [] );
        $ticked  = array_intersect(
            jpkcom_postfilter_clean_type_names( $input['types'] ?? [] ),
            array_merge( $stored, array_map( 'strval', array_keys( jpkcom_postfilter_internal_type_choices() ) ) )
        );

        return array_values( array_unique( array_merge( array_diff( $stored, $offered ), $ticked ) ) );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_listable_types_changed' ) ) {
    /**
     * After every change of the setting: keep the refused lists in step
     *
     * An allowed type needs no notice any more. One that was taken off the
     * list was closed on purpose: noted as dismissed, so that no notice asks
     * about it, and a later update from an older version leaves it closed.
     *
     * @since 1.8.0
     *
     * @param mixed $old Old value.
     * @param mixed $new New value.
     * @return void
     */
    function jpkcom_postfilter_listable_types_changed( mixed $old, mixed $new ): void {
        $old  = jpkcom_postfilter_clean_type_names( $old );
        $new  = jpkcom_postfilter_clean_type_names( $new );
        $all  = jpkcom_postfilter_refused_lists();
        $then = array_diff_key( $all, array_flip( $new ) );

        foreach ( array_diff( $old, $new ) as $name ) {
            $then[ $name ] = [ 'where' => $all[ $name ]['where'] ?? [], 'dismissed' => true ];
        }

        if ( $then !== $all ) {
            update_option( 'jpkcom_postfilter_refused_lists', $then, true );
        }
    }
}


// ---------------------------------------------------------------------------
// Refused lists
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_refused_lists' ) ) {
    /**
     * Internal post types a list on this site asked for in vain
     *
     * @since 1.8.0
     *
     * @return array<string, array{where: string[], dismissed: bool}> Keyed by post type name.
     */
    function jpkcom_postfilter_refused_lists(): array {
        $out = [];
        $all = get_option( 'jpkcom_postfilter_refused_lists', [] );

        foreach ( is_array( $all ) ? $all : [] as $name => $entry ) {
            $name = sanitize_key( (string) $name );
            if ( $name !== '' && is_array( $entry ) ) {
                $out[ $name ] = [
                    'where'     => array_values( array_filter( (array) ( $entry['where'] ?? [] ), 'is_string' ) ),
                    'dismissed' => ! empty( $entry['dismissed'] ),
                ];
            }
        }

        return $out;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_record_refused' ) ) {
    /**
     * Note refused types with the places they were asked for
     *
     * Lists are rendered on every page view, so this writes only for a type
     * that is new, or a new place while fewer than three are known. The caller
     * leaves out made-up names.
     *
     * @since 1.8.0
     *
     * @param array<string, string[]> $refused Post type name => places.
     * @return void
     */
    function jpkcom_postfilter_record_refused( array $refused ): void {
        $all = jpkcom_postfilter_refused_lists();
        $new = $all;

        foreach ( $refused as $name => $where ) {
            $known        = $all[ $name ]['where'] ?? [];
            $new[ $name ] = [
                'where'     => array_slice( array_values( array_unique( array_merge( $known, $where ) ) ), 0, 3 ),
                'dismissed' => $all[ $name ]['dismissed'] ?? false,
            ];
        }

        if ( $new !== $all ) {
            update_option( 'jpkcom_postfilter_refused_lists', $new, true );
        }
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_list_place' ) ) {
    /**
     * Where a list is being rendered, or null where that does not count
     *
     * Previews, drafts and the editors do not: a notice about them would let a
     * contributor put a request to the administrator into wp-admin, and nothing
     * is missing on the site. Private pages do: they are in use, and only people
     * who may publish can write them.
     *
     * Theme code can print a list in an answer to AJAX or REST requests. Those
     * of visitors are output of the site, those of editors may be previews.
     *
     * @since 1.8.0
     *
     * @return string|null `post:12`, `url:/path/`, `ajax:action` or `rest:/route`.
     */
    function jpkcom_postfilter_list_place(): ?string {
        $rest = defined( 'REST_REQUEST' ) && REST_REQUEST;
        if ( $rest || wp_doing_ajax() ) {
            if ( current_user_can( 'edit_posts' ) ) {
                return null;
            }
            $name = $rest ? $GLOBALS['wp']->query_vars['rest_route'] ?? '' : $_REQUEST['action'] ?? '';

            return ( $rest ? 'rest:' : 'ajax:' ) . substr( sanitize_text_field( is_string( $name ) ? $name : '' ), 0, 200 );
        }

        // The conditional tags answer once the main query has run.
        if ( ! did_action( 'wp' ) || is_admin() || is_preview() || wp_doing_cron() ) {
            return null;
        }

        $post = get_post();
        if ( is_object( $post ) && ! in_array( $post->post_status, [ 'publish', 'private' ], true ) ) {
            return null;
        }
        if ( is_singular() && (int) get_queried_object_id() > 0 ) {
            return 'post:' . (int) get_queried_object_id();
        }

        $path = wp_parse_url( is_string( $_SERVER['REQUEST_URI'] ?? null ) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH );

        return 'url:' . substr( sanitize_text_field( is_string( $path ) ? $path : '/' ), 0, 200 );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_list_refused' ) ) {
    /**
     * A list may not show its post type: note it, and tell an administrator on the spot
     *
     * @since 1.8.0
     *
     * @param string $post_type Post type slug of the list, or 'any'.
     * @return string HTML for users who may change the settings, '' for everybody else.
     */
    function jpkcom_postfilter_list_refused( string $post_type ): string {
        $type     = get_post_type_object( $post_type );
        // Not one the site has allowed or that is public: then the filter
        // jpkcom_postfilter_post_type_is_listable closed it, on purpose.
        // A name nobody has registered counts if the search found it: the site
        // had that list before the update.
        $internal = ( $type !== null ? ! jpkcom_postfilter_type_is_public( $type ) : $post_type !== 'any' && isset( jpkcom_postfilter_list_scan_state()['found'][ $post_type ] ) )
            && ! in_array( $post_type, jpkcom_postfilter_listable_types(), true );

        if ( $internal ) {
            $place = jpkcom_postfilter_list_place();
            if ( $place !== null ) {
                jpkcom_postfilter_record_refused( [ $post_type => [ $place ] ] );
            }
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            return '';
        }

        // Not for the page cache, which may serve this page to everyone.
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );
        }

        if ( $internal ) {
            $text = sprintf(
                /* translators: %s: post type name */
                __( 'This list is empty because the post type "%s" is internal. Allow it under "Internal Post Types in Lists" if everyone may read its published entries.', 'jpkcom-post-filter' ),
                $post_type
            );
        } elseif ( $type === null && $post_type !== 'any' ) {
            $text = sprintf(
                /* translators: %s: post type name */
                __( 'This list is empty because the post type "%s" is not registered.', 'jpkcom-post-filter' ),
                $post_type
            );
        } else {
            $text = sprintf(
                /* translators: %s: name of a filter hook */
                __( 'This list is empty because code on this site does not allow its post type (filter %s).', 'jpkcom-post-filter' ),
                'jpkcom_postfilter_post_type_is_listable'
            );
        }

        return '<div class="jpkpf-admin-note" role="note" style="border:1px dashed currentColor;padding:.75em 1em;">'
            . '<strong>' . esc_html__( 'JPKCom Post Filter (only administrators see this):', 'jpkcom-post-filter' ) . '</strong> '
            . esc_html( $text )
            . ( $internal ? ' <a href="' . esc_url( admin_url( 'admin.php?page=jpkcom-post-filter#jpkcom-postfilter-internal-types' ) ) . '">' . esc_html__( 'Open the settings', 'jpkcom-post-filter' ) . '</a>' : '' )
            . '</div>';
    }
}


// ---------------------------------------------------------------------------
// The decision
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_internal_type_is_allowed' ) ) {
    /**
     * Whether lists may show an internal post type on this site
     *
     * @since 1.8.0
     *
     * @param object $type Post type object of a type that is not public.
     * @return bool
     */
    function jpkcom_postfilter_internal_type_is_allowed( object $type ): bool {
        if ( in_array( $type->name, jpkcom_postfilter_listable_types(), true ) ) {
            return true;
        }

        $state = jpkcom_postfilter_list_scan_state();

        if ( $state === null || $state['step'] !== 'done' ) {
            // The search is still running, so nobody knows yet: as before the
            // update, for what it can allow at all.
            return jpkcom_postfilter_type_looks_editorial( $type ) && ! isset( jpkcom_postfilter_refused_lists()[ $type->name ] );
        }

        if ( isset( $state['found'][ $type->name ] ) ) {
            // Found by the search, but not registered at that moment.
            jpkcom_postfilter_list_scan_settle( [ $type->name => $state['found'][ $type->name ] ], $type->name );
            return in_array( $type->name, jpkcom_postfilter_listable_types(), true );
        }

        return false;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settle_any_list' ) ) {
    /**
     * A list with the post type "any" is rendered: decide the internal types in it, once
     *
     * WP_Query's "any" holds internal types that are registered with
     * `exclude_from_search => false`. Which ones is only known on a page of
     * the front end, where everything is registered.
     *
     * @since 1.8.0
     *
     * @param string[] $types The post types "any" stands for.
     * @return void
     */
    function jpkcom_postfilter_settle_any_list( array $types ): void {
        $state = jpkcom_postfilter_list_scan_state();
        if ( $state === null || $state['step'] !== 'done' || ! isset( $state['found']['any'] ) || preg_match( '/^(?:post|url):/', (string) jpkcom_postfilter_list_place() ) !== 1 ) {
            return;
        }

        jpkcom_postfilter_list_scan_settle( array_fill_keys( $types, $state['found']['any'] ), 'any' );
    }
}


// ---------------------------------------------------------------------------
// The search for existing lists
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_listed_post_types' ) ) {
    /**
     * The post types of all lists of this plugin in a text
     *
     * Reads shortcodes, blocks, Elementor widgets and Oxygen elements, also
     * inside JSON or serialized data, where quotes are escaped.
     *
     * @since 1.8.0
     *
     * @param string $text Post content, meta value or option value as stored.
     * @return string[] Without `post`, the default.
     */
    function jpkcom_postfilter_listed_post_types( string $text ): array {
        $names = [];

        $plain = strtr( $text, [
            '\\u0022' => '"', '\\u0027' => "'", '&quot;' => '"', '&#34;' => '"', '&#034;' => '"', '&#39;' => "'", '&#039;' => "'",
            '\\n'     => ' ', '\\r' => ' ', '\\t' => ' ', '&nbsp;' => ' ', "\u{00A0}" => ' ',
        ] );
        $plain = (string) preg_replace( '#\\\\+(?=["\'/])#', '', $plain );

        // [[…]] is a shortcode somebody shows, not one that runs.
        preg_match_all( '#(?<!\[)\[jpkcom_postfilter_list(?![\w-])([^\[\]]*)\]#', $plain, $shortcodes );
        foreach ( $shortcodes[1] as $attributes ) {
            preg_match_all( '#(?:^|\s)post_type\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))#i', $attributes, $found, PREG_SET_ORDER );
            $last    = end( $found );
            $names[] = $last === false ? '' : implode( '', array_slice( $last, 1 ) );
        }

        preg_match_all( '#wp:jpkcom/post-list\s([^>]*?)/?-->#', $plain, $blocks );
        foreach ( $blocks[1] as $attributes ) {
            $names[] = preg_match( '#"postType"\s*:\s*"([^"]*)"#', $attributes, $found ) === 1 ? $found[1] : '';
        }

        preg_match_all( '#jpkcom-post-list_jpkpf_post_type"\s*:\s*"([^"]*)"#', $plain, $oxygen );
        $names = array_merge( $names, $oxygen[1] );

        if ( str_contains( $text, '"widgetType":"jpkcom-post-list"' ) ) {
            $walk = static function ( mixed $node ) use ( &$walk, &$names ): void {
                if ( ! is_array( $node ) ) {
                    return;
                }
                if ( ( $node['widgetType'] ?? '' ) === 'jpkcom-post-list' && is_scalar( $node['settings']['post_type'] ?? null ) ) {
                    $names[] = (string) $node['settings']['post_type'];
                }
                array_map( $walk, $node );
            };
            $walk( json_decode( $text, true ) );
        }

        return array_values( array_diff( jpkcom_postfilter_clean_type_names( $names ), [ 'post' ] ) );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_type_shows_content' ) ) {
    /**
     * Whether a list in the content of this post type is one of the site's
     *
     * Not in form entries, logs and the like: their text comes from visitors,
     * who could have sent a shortcode through a contact form.
     *
     * @since 1.8.0
     *
     * @param string $post_type Post type slug.
     * @return bool
     */
    function jpkcom_postfilter_type_shows_content( string $post_type ): bool {
        if ( preg_match( JPKCOM_POSTFILTER_TEMPLATE_TYPES, $post_type ) === 1 ) {
            return true;
        }

        $type = get_post_type_object( $post_type );
        if ( $type === null ) {
            return false;
        }
        if ( jpkcom_postfilter_type_is_public( $type ) || jpkcom_postfilter_type_looks_editorial( $type ) ) {
            return true;
        }

        // Layouts of themes and page builders: written by people who may
        // change the site, not only its posts.
        return in_array( $type->cap->edit_posts ?? '', [ 'edit_pages', 'edit_theme_options', 'manage_options' ], true )
            && ( $type->cap->create_posts ?? 'do_not_allow' ) !== 'do_not_allow';
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_list_scan_state' ) ) {
    /**
     * How far the search is
     *
     * @since 1.8.0
     *
     * @return array{step: string, after: int, tries: int, since: string, last: array<string, int>, found: array<string, string[]>}|null
     *         `step`: options, posts, meta, done. `after`: last id read in that
     *         step. `since`: when the search began (UTC), and
     *         `last`: the highest id of each table then. `found`: post type name => places; once done, only the
     *         names still to be decided. Null before the first request after
     *         the update.
     */
    function jpkcom_postfilter_list_scan_state(): ?array {
        $state = get_option( 'jpkcom_postfilter_list_scan', null );

        if ( ! is_array( $state ) || ! in_array( $state['step'] ?? null, [ 'options', 'posts', 'meta', 'done' ], true ) ) {
            return null;
        }

        return [
            'step'  => $state['step'],
            'after' => (int) ( $state['after'] ?? 0 ),
            'tries' => (int) ( $state['tries'] ?? 0 ),
            'since' => (string) ( $state['since'] ?? '' ),
            'last'  => is_array( $state['last'] ?? null ) ? $state['last'] : [],
            'found' => is_array( $state['found'] ?? null ) ? $state['found'] : [],
        ];
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_list_scan_save' ) ) {
    /**
     * Store how far the search is
     *
     * @since 1.8.0
     *
     * @param array{step: string, after: int, tries: int, since: string, last: array<string, int>, found: array<string, string[]>} $state State.
     * @return void
     */
    function jpkcom_postfilter_list_scan_save( array $state ): void {
        update_option( 'jpkcom_postfilter_list_scan', $state, true );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_list_scan_start' ) ) {
    /**
     * Begin the search, or note that there is nothing to search on a new installation
     *
     * @since 1.8.0
     *
     * @param bool $installed_before Whether an earlier version has run here.
     * @return void
     */
    function jpkcom_postfilter_list_scan_start( bool $installed_before ): void {
        global $wpdb;

        $state = [ 'step' => 'done', 'after' => 0, 'tries' => 0, 'since' => gmdate( 'Y-m-d H:i:s' ), 'last' => [], 'found' => [] ];

        if ( $installed_before ) {
            $state['step'] = 'options';
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $state['last'] = [
                'posts' => (int) $wpdb->get_var( "SELECT MAX( ID ) FROM {$wpdb->posts}" ),
                'meta'  => (int) $wpdb->get_var( "SELECT MAX( meta_id ) FROM {$wpdb->postmeta}" ),
            ];
            // phpcs:enable
        }

        jpkcom_postfilter_list_scan_save( $state );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_list_scan_continue' ) ) {
    /**
     * Search the next part of the site
     *
     * Small sites are through with the first request. A large one is read in
     * parts of a few thousand rows until the time is up, and the next request
     * goes on from there; parallel ones do not search the same part. A
     * request that dies leaves the state of the part before, and after three
     * failures at the same place the search ends with what it has: the lists
     * it missed are reported when they are requested.
     *
     * @since 1.8.0
     *
     * @param float $seconds Time for this request.
     * @return void
     */
    function jpkcom_postfilter_list_scan_continue( float $seconds = 1.0 ): void {
        $state = jpkcom_postfilter_list_scan_state();
        if ( $state === null || $state['step'] === 'done' || wp_installing() || ! jpkcom_postfilter_db_lock( 'lists', 0 ) ) {
            return;
        }

        try {
            jpkcom_postfilter_settings_refresh();
            $state = jpkcom_postfilter_list_scan_state();
            if ( $state === null || $state['step'] === 'done' ) {
                return;
            }

            if ( $state['tries'] >= 3 ) {
                jpkcom_postfilter_debug_log( 'Search for lists of internal post types given up', $state );
                jpkcom_postfilter_list_scan_settle( $state['found'] );
                return;
            }
            $state['tries']++;
            jpkcom_postfilter_list_scan_save( $state );

            $until = microtime( true ) + $seconds;
            do {
                $state = jpkcom_postfilter_list_scan_part( $state );
            } while ( $state['step'] !== 'done' && microtime( true ) < $until );

            if ( $state['step'] === 'done' ) {
                jpkcom_postfilter_list_scan_settle( $state['found'] );
            } else {
                jpkcom_postfilter_list_scan_save( [ 'tries' => 0 ] + $state );
            }
        } finally {
            jpkcom_postfilter_db_unlock( 'lists' );
        }
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_list_scan_part' ) ) {
    /**
     * Search one part and move on
     *
     * The LIKE runs over a range of the primary key that holds a fixed number
     * of rows, so its duration does not depend on the size of the table, nor
     * on gaps in the ids. Only rows with a list in them reach PHP, a few at a
     * time. Posts changed after the search began do not count: on a large site
     * it runs over several requests, and an author could open a type meanwhile.
     * The time alone does not tell: core gives a new post with a date in the
     * past that date as its modification time as well, hence the highest ids.
     *
     * @since 1.8.0
     *
     * @param array{step: string, after: int, tries: int, since: string, last: array<string, int>, found: array<string, string[]>} $state State.
     * @return array{step: string, after: int, tries: int, since: string, last: array<string, int>, found: array<string, string[]>}
     */
    function jpkcom_postfilter_list_scan_part( array $state ): array {
        global $wpdb;

        $like = static fn( string $column ): string => $wpdb->prepare(
            "( {$column} LIKE %s OR {$column} LIKE %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            '%' . $wpdb->esc_like( 'jpkcom_postfilter_list' ) . '%',
            '%' . $wpdb->esc_like( 'jpkcom' ) . '%' . $wpdb->esc_like( 'post-list' ) . '%'
        );
        $add = static function ( string $text, string $place ) use ( &$state ): void {
            foreach ( jpkcom_postfilter_listed_post_types( $text ) as $name ) {
                $type = get_post_type_object( $name );
                // A name nobody has registered is kept for later, but anyone
                // who can publish can write any number of them.
                if ( ! isset( $state['found'][ $name ] ) && ( $type !== null ? jpkcom_postfilter_type_is_public( $type ) : count( $state['found'] ) >= 100 ) ) {
                    continue;
                }
                if ( count( $state['found'][ $name ] ?? [] ) < 3 && ! in_array( $place, $state['found'][ $name ] ?? [], true ) ) {
                    $state['found'][ $name ][] = $place;
                }
            }
        };

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( $state['step'] === 'options' ) {
            // Widgets, the theme's settings, option pages of ACF.
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE ( option_name LIKE %s OR option_name LIKE %s OR option_name = %s ) AND {$like( 'option_value' )} LIMIT 200",
                $wpdb->esc_like( 'widget_' ) . '%',
                $wpdb->esc_like( 'options_' ) . '%',
                'theme_mods_' . get_option( 'stylesheet' )
            ) );
            foreach ( (array) $rows as $row ) {
                $add( (string) $row->option_value, 'option:' . $row->option_name );
            }
            foreach ( jpkcom_postfilter_theme_template_files() as $file ) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                $add( (string) @file_get_contents( $file, false, null, 0, MB_IN_BYTES ), 'file:' . basename( dirname( $file ) ) . '/' . basename( $file ) );
            }

            return [ 'step' => 'posts', 'after' => 0 ] + $state;
        }

        $posts = $state['step'] === 'posts';
        $limit = $posts ? 50 : 20;
        [ $table, $key, $size ] = $posts ? [ $wpdb->posts, 'ID', 2000 ] : [ $wpdb->postmeta, 'meta_id', 5000 ];

        $last = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX( {$key} ) FROM ( SELECT {$key} FROM {$table} WHERE {$key} > %d AND {$key} <= %d ORDER BY {$key} LIMIT %d ) AS part", $state['after'], $state['last'][ $state['step'] ] ?? 0, $size ) );
        if ( $last <= $state['after'] ) {
            return [ 'step' => $posts ? 'meta' : 'done', 'after' => 0 ] + $state;
        }

        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            $posts
                ? "SELECT ID AS id, ID AS post_id, post_type, post_content AS content FROM {$table} WHERE ID > %d AND ID <= %d AND post_status = 'publish' AND post_modified_gmt <= %s AND {$like( 'post_content' )} ORDER BY ID LIMIT {$limit}"
                : "SELECT m.meta_id AS id, m.post_id, p.post_type, m.meta_value AS content FROM {$table} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_id > %d AND m.meta_id <= %d AND p.post_status = 'publish' AND p.post_modified_gmt <= %s AND {$like( 'm.meta_value' )} ORDER BY m.meta_id LIMIT {$limit}",
            $state['after'],
            $last,
            $state['since']
        ) );
        // phpcs:enable
        foreach ( $rows as $row ) {
            if ( jpkcom_postfilter_type_shows_content( (string) $row->post_type ) ) {
                $add( (string) $row->content, 'post:' . (int) $row->post_id );
            }
        }

        // A full page of hits: the rest of the range is next.
        $state['after'] = count( $rows ) === $limit ? (int) end( $rows )->id : $last;

        return $state;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_theme_template_files' ) ) {
    /**
     * HTML templates and patterns of the active theme
     *
     * They are in no table until somebody edits them in the site editor.
     *
     * @since 1.8.0
     *
     * @return string[] Absolute paths.
     */
    function jpkcom_postfilter_theme_template_files(): array {
        $files = [];
        foreach ( array_unique( [ get_stylesheet_directory(), get_template_directory() ] ) as $theme ) {
            foreach ( [ 'templates/*.html', 'templates/*/*.html', 'parts/*.html', 'parts/*/*.html', 'block-templates/*.html', 'block-template-parts/*.html', 'patterns/*.php' ] as $pattern ) {
                $files = array_merge( $files, glob( $theme . '/' . $pattern ) ?: [] );
            }
        }

        return array_slice( $files, 0, 500 );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_list_scan_settle' ) ) {
    /**
     * Decide on the types that were found: allow the editorial ones, report the others
     *
     * A type somebody has closed, or was asked about, stays as it is. The
     * decisions are written before the state that says they are made, so an
     * interruption repeats them.
     *
     * @since 1.8.0
     *
     * @param array<string, string[]> $found   Post type name => places.
     * @param string|null             $pending Name to take off the ones still
     *                                         to be decided; null at the end of
     *                                         the search.
     * @return void
     */
    function jpkcom_postfilter_list_scan_settle( array $found, ?string $pending = null ): void {
        if ( $pending !== null ) {
            jpkcom_postfilter_settings_refresh();
        }

        $known   = jpkcom_postfilter_refused_lists();
        $allowed = jpkcom_postfilter_listable_types();
        $allow   = [];
        $refuse  = [];
        $later   = [];

        foreach ( $found as $name => $where ) {
            $name = (string) $name;
            $type = $name === 'any' ? null : get_post_type_object( $name );

            if ( $type === null ) {
                $later[ $name ] = $where;
            } elseif ( ! jpkcom_postfilter_type_is_public( $type ) && ! isset( $known[ $name ] ) && ! in_array( $name, $allowed, true ) ) {
                if ( jpkcom_postfilter_type_looks_editorial( $type ) ) {
                    $allow[] = $name;
                } elseif ( ! apply_filters( 'jpkcom_postfilter_post_type_is_listable', false, $name ) ) {
                    $refuse[ $name ] = $where;
                }
            }
        }

        // Written also when it is empty: a missing option is looked up in the
        // database on every request that asks for it.
        if ( $allow !== [] || get_option( 'jpkcom_postfilter_listable_types', null ) === null ) {
            update_option( 'jpkcom_postfilter_listable_types', array_merge( $allowed, $allow ), true );
        }
        jpkcom_postfilter_record_refused( $refuse );

        if ( $pending !== null ) {
            $later = jpkcom_postfilter_list_scan_state()['found'] ?? [];
            unset( $later[ $pending ] );
        }
        jpkcom_postfilter_list_scan_save( [ 'step' => 'done', 'after' => 0, 'tries' => 0, 'since' => '', 'last' => [], 'found' => $later ] );
    }
}


// ---------------------------------------------------------------------------
// wp-admin: setting and notice
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_field_listable_types' ) ) {
    /**
     * Render: Internal Post Types in Lists
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_field_listable_types(): void {
        $allowed = jpkcom_postfilter_listable_types();
        $choices = jpkcom_postfilter_internal_type_choices();
        ?>
        <fieldset id="jpkcom-postfilter-internal-types">
            <legend class="screen-reader-text"><?php esc_html_e( 'Internal Post Types in Lists', 'jpkcom-post-filter' ); ?></legend>
            <input type="hidden" name="jpkcom_postfilter_listable_types[offered]" value="<?php echo esc_attr( implode( ',', array_keys( $choices ) ) ); ?>">
            <?php foreach ( $choices as $name => $choice ) : ?>
                <label style="display: block; margin-bottom: 4px;">
                    <input
                        type="checkbox"
                        name="jpkcom_postfilter_listable_types[types][]"
                        value="<?php echo esc_attr( (string) $name ); ?>"
                        <?php checked( in_array( (string) $name, $allowed, true ) ); ?>
                    >
                    <?php echo esc_html( $choice['label'] ); ?>
                    <code style="font-size: 11px; color: #666;">(<?php echo esc_html( (string) $name ); ?>)</code>
                    <?php jpkcom_postfilter_missing_note( $choice['missing'] ); ?>
                </label>
            <?php endforeach; ?>
            <?php if ( $choices === [] ) : ?>
                <p><?php esc_html_e( 'This site has no internal post types that could be shown in a list.', 'jpkcom-post-filter' ); ?></p>
            <?php endif; ?>
            <p class="description"><?php esc_html_e( 'Internal post types have no public pages, for example testimonials or team members. A list only shows them if they are ticked here.', 'jpkcom-post-filter' ); ?></p>
            <p class="description"><?php esc_html_e( 'Tick a type only if everyone may read all of its published entries: every author can place a list of it.', 'jpkcom-post-filter' ); ?></p>
        </fieldset>
        <?php
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_list_place_html' ) ) {
    /**
     * A place of a refused list for the notice
     *
     * @since 1.8.0
     *
     * @param string $place As stored: `post:12`, `url:/path/`, `ajax:action`, `rest:/route`, `option:widget_text`, `file:parts/footer.html`.
     * @return string HTML.
     */
    function jpkcom_postfilter_list_place_html( string $place ): string {
        [ $kind, $value ] = array_pad( explode( ':', $place, 2 ), 2, '' );

        if ( $kind === 'post' ) {
            $title = trim( wp_strip_all_tags( get_the_title( (int) $value ) ) );
            $title = $title !== '' ? $title : '#' . (int) $value;
            $link  = get_edit_post_link( (int) $value, 'raw' );

            return is_string( $link ) && $link !== '' ? '<a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
        }
        if ( $kind === 'option' && str_starts_with( $value, 'widget_' ) ) {
            return esc_html__( 'Widgets', 'jpkcom-post-filter' );
        }

        return '<code>' . esc_html( $value ) . '</code>';
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_refused_lists_notice' ) ) {
    /**
     * admin_notices: lists that stay empty because of their post type
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_refused_lists_notice(): void {
        // Right after an update OPcache can hold the old query-handler.php,
        // without this function.
        if ( ! current_user_can( 'manage_options' ) || ! function_exists( function: 'jpkcom_postfilter_post_type_is_listable' ) ) {
            return;
        }

        $open = [];
        foreach ( jpkcom_postfilter_refused_lists() as $name => $entry ) {
            $name = (string) $name;
            // Meanwhile public, or allowed by code.
            if ( ! $entry['dismissed'] && ! jpkcom_postfilter_post_type_is_listable( $name ) ) {
                $open[ $name ] = $entry['where'];
            }
        }
        if ( $open === [] ) {
            return;
        }
        ?>
        <div class="notice notice-warning">
            <p><strong><?php esc_html_e( 'JPKCom Post Filter: lists on this site leave out an internal post type.', 'jpkcom-post-filter' ); ?></strong></p>
            <p><?php esc_html_e( 'Since version 1.8.0 lists only show post types with public pages, and internal ones an administrator has allowed. Allow a type only if everyone may read all of its published entries: every author can place a list of it.', 'jpkcom-post-filter' ); ?></p>
            <?php foreach ( $open as $name => $places ) : ?>
                <?php
                $name = (string) $name;
                $type = get_post_type_object( $name );
                ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="jpkcom_postfilter_internal_type">
                    <input type="hidden" name="type" value="<?php echo esc_attr( $name ); ?>">
                    <?php wp_nonce_field( 'jpkcom_postfilter_internal_type_' . $name ); ?>
                    <p>
                        <strong><?php echo esc_html( (string) ( $type->labels->name ?? $name ) ); ?></strong> <code><?php echo esc_html( $name ); ?></code>
                        <?php if ( $places !== [] ) : ?>
                            &ndash; <?php esc_html_e( 'Found in:', 'jpkcom-post-filter' ); ?>
                            <?php echo implode( ', ', array_map( 'jpkcom_postfilter_list_place_html', $places ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                        <?php endif; ?>
                        <?php if ( $type !== null && ! jpkcom_postfilter_type_looks_editorial( $type ) ) : ?>
                            <br><?php esc_html_e( 'Caution: this does not look like content for visitors. The entries may be orders, messages or settings.', 'jpkcom-post-filter' ); ?>
                        <?php endif; ?>
                    </p>
                    <p>
                        <button type="submit" class="button" name="do" value="allow"><?php esc_html_e( 'Allow this post type in lists', 'jpkcom-post-filter' ); ?></button>
                        <button type="submit" class="button" name="do" value="dismiss"><?php esc_html_e( 'Keep it closed and hide this notice', 'jpkcom-post-filter' ); ?></button>
                    </p>
                </form>
            <?php endforeach; ?>
        </div>
        <?php
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_internal_type_action' ) ) {
    /**
     * admin-post.php: a button of the notice
     *
     * Only for types the notice names.
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_internal_type_action(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'jpkcom-post-filter' ), '', [ 'response' => 403 ] );
        }

        $name = sanitize_key( is_string( $_POST['type'] ?? null ) ? $_POST['type'] : '' );
        check_admin_referer( 'jpkcom_postfilter_internal_type_' . $name );

        $do      = is_string( $_POST['do'] ?? null ) ? $_POST['do'] : '';
        $refused = jpkcom_postfilter_refused_lists();

        if ( isset( $refused[ $name ] ) && $do === 'allow' ) {
            jpkcom_postfilter_allow_types( [ $name ] );
        } elseif ( isset( $refused[ $name ] ) && $do === 'dismiss' ) {
            $refused[ $name ]['dismissed'] = true;
            update_option( 'jpkcom_postfilter_refused_lists', $refused, true );
        }

        wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=jpkcom-post-filter' ) );
        exit;
    }
}


// ---------------------------------------------------------------------------
// Hooks
// ---------------------------------------------------------------------------

add_action( 'admin_init', static function (): void {
    register_setting(
        option_group: 'jpkcom_postfilter_general',
        option_name: 'jpkcom_postfilter_listable_types',
        args: [
            'type'              => 'array',
            'sanitize_callback' => 'jpkcom_postfilter_sanitize_listable_types',
        ]
    );
} );

add_action( 'admin_notices', 'jpkcom_postfilter_refused_lists_notice', 10, 0 );
add_action( 'admin_post_jpkcom_postfilter_internal_type', 'jpkcom_postfilter_internal_type_action', 10, 0 );

add_action( 'update_option_jpkcom_postfilter_listable_types', 'jpkcom_postfilter_listable_types_changed', 10, 2 );
add_action( 'add_option_jpkcom_postfilter_listable_types', static function ( string $option, mixed $value ): void {
    jpkcom_postfilter_listable_types_changed( [], $value );
}, 10, 2 );
