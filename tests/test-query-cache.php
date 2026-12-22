<?php
/**
 * The list query and its cache (1.8.0): flushing with every object cache, one
 * entry per language, posts as they are now, no entries for random or empty
 * pages, no sticky posts on filter pages, no internal post types in a list.
 *
 * Everything goes through the functions the shortcodes use and the plugin's
 * own hooks. The object cache stand-in behaves like a persistent one: what
 * goes in comes out as a copy, also in the next "request".
 *
 *     php tests/test-query-cache.php
 *
 * @package JPKCom_Post_Filter
 * @since 1.8.0
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

define( 'JPKCOM_POSTFILTER_CACHE_ENABLED', true );
define( 'JPKCOM_POSTFILTER_DEBUG', false );
define( 'JPKCOM_POSTFILTER_URL_ENDPOINT', 'filter' );
define( 'HOUR_IN_SECONDS', 3600 );

// --- WordPress stand-ins --------------------------------------------------------------------

/** What the object cache can do: flush_group() of LiteSpeed Cache does nothing. */
$GLOBALS['__flush_group'] = false;
$GLOBALS['__cache']       = [];
$GLOBALS['__writes']      = 0;     // option writes
$GLOBALS['__queries']     = 0;     // executed WP_Querys
$GLOBALS['__blog']        = 1;
$GLOBALS['__language']    = null;

function wp_using_ext_object_cache() { return true; }
function wp_cache_supports( $feature ) { return $feature === 'flush_group' && $GLOBALS['__flush_group']; }
function wp_cache_flush_group( $group ) {
	if ( $GLOBALS['__flush_group'] ) {
		unset( $GLOBALS['__cache'][ $GLOBALS['__blog'] ][ $group ] );
	}
	return $GLOBALS['__flush_group'];
}
function wp_cache_get( $k, $g = '', $force = false, &$found = null ) {
	$found = isset( $GLOBALS['__cache'][ $GLOBALS['__blog'] ][ $g ][ $k ] );
	return $found ? unserialize( $GLOBALS['__cache'][ $GLOBALS['__blog'] ][ $g ][ $k ] ) : false;
}
function wp_cache_set( $k, $v, $g = '', $ttl = 0 ) {
	$GLOBALS['__cache'][ $GLOBALS['__blog'] ][ $g ][ $k ] = serialize( $v );
	return true;
}
function wp_cache_delete( $k, $g = '' ) { unset( $GLOBALS['__cache'][ $GLOBALS['__blog'] ][ $g ][ $k ] ); return true; }
function update_option( $k, $v, $autoload = null ) {
	$GLOBALS['__writes']++;
	$GLOBALS['__options'][ $k ] = $v;
	return true;
}
function has_action( $tag, $cb = false ) { return in_array( $cb, $GLOBALS['__actions'][ $tag ] ?? [], true ) ? 1 : false; }
function wp_is_post_revision( $id ) { return false; }
function wp_is_post_autosave( $id ) { return false; }
function delete_transient( $k ) { $GLOBALS['__deleted'][] = $k; return true; }
function get_object_taxonomies( $type ) { return $type === 'post' ? [ 'category', 'post_tag' ] : []; }
function current_user_can( $c ) { return false; }
function did_action( $tag ) { return 1; }
function is_preview() { return false; }
function is_singular() { return false; }
function wp_doing_cron() { return false; }
function wp_doing_ajax() { return false; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function is_multisite() { return false; }
function is_admin() { return $GLOBALS['__admin'] ?? false; }
function get_terms( $args ) { return []; }
function add_shortcode( $tag, $cb ) {}
function shortcode_atts( $pairs, $atts, $tag = '' ) { return array_merge( $pairs, array_intersect_key( (array) $atts, $pairs ) ); }
function sanitize_html_class( $c ) { return (string) $c; }
function jpkcom_postfilter_get_archive_base_url( $pt ) { return 'https://example.org/'; }
function jpkcom_postfilter_wrap_zone( $html ) { return $html; }
function jpkcom_postfilter_get_template_html( $slug, $name = '', $args = [] ) {
	return $slug . ':' . implode( ',', array_map( static fn( $p ) => $p->post_title, $args['query']->posts ) );
}

class WP_Post {
	public function __construct( public int $ID = 0, public string $post_title = '', public string $post_type = 'post', public string $post_status = 'publish', public string $lang = '' ) {}
}
/** ID => WP_Post, the table. */
$GLOBALS['__posts']  = [];
$GLOBALS['__primed'] = [];
function get_post( $id = 0 ) { return $GLOBALS['__posts'][ $id ] ?? null; }
function _prime_post_caches( $ids, $terms = true, $meta = true ) { $GLOBALS['__primed'][] = [ $ids, $terms, $meta ]; }
function update_post_thumbnail_cache( $q = null ) { $GLOBALS['__primed'][] = 'thumbnails'; }
function get_post_type_object( $t ) { return $GLOBALS['__types'][ $t ] ?? null; }
function is_post_type_viewable( $o ) { return $o->publicly_queryable || ( $o->_builtin && $o->public ); }
function get_post_types( $args = [], $output = 'names' ) {
	return array_map( static fn( $o ) => $o->name, array_filter( $GLOBALS['__types'], static function ( $o ) use ( $args ) {
		foreach ( $args as $k => $v ) {
			if ( $o->$k !== $v ) {
				return false;
			}
		}
		return true;
	} ) );
}
function type( string $name, bool $public, bool $queryable, bool $search_excluded, bool $builtin = false ): void {
	$GLOBALS['__types'][ $name ] = (object) [ 'name' => $name, 'public' => $public, 'publicly_queryable' => $queryable, 'exclude_from_search' => $search_excluded, '_builtin' => $builtin ];
}
type( 'post', true, true, false, true );
type( 'page', true, false, false, true );
type( 'job', true, true, false );
type( 'template_kit', true, false, true );      // public, not queryable: Elementor's kind
type( 'form_entry', false, false, true );       // a form plugin's submissions
type( 'log', false, false, false );             // internal, but not excluded from the search

class WP_Query {
	public array $query_vars = [];
	public array $posts = [];
	public ?WP_Post $post = null;
	public int $post_count = 0;
	public int $found_posts = 0;
	public int $max_num_pages = 0;
	public function __construct( array|null $args = null ) {
		if ( $args === null ) {
			return;
		}
		$GLOBALS['__queries']++;
		$this->query_vars = $args;
		$types = $args['post_type'] === 'any' ? array_values( get_post_types( [ 'exclude_from_search' => false ] ) ) : (array) $args['post_type'];
		// The language is applied inside WP_Query, as WPML does.
		$all = array_values( array_filter( $GLOBALS['__posts'], static fn( $p ) => in_array( $p->post_type, $types, true ) && $p->post_status === 'publish'
			&& ( $p->lang === '' || $GLOBALS['__language'] === null || $p->lang === $GLOBALS['__language'] )
			&& ( ! isset( $GLOBALS['__visible'] ) || in_array( $p->ID, $GLOBALS['__visible'], true ) ) ) );
		$per                 = (int) $args['posts_per_page'];
		$this->found_posts   = count( $all );
		$this->max_num_pages = $per > 0 ? (int) ceil( count( $all ) / $per ) : 0;
		$this->posts         = array_map( static fn( $p ) => clone $p, $per > 0 ? array_slice( $all, ( $args['paged'] - 1 ) * $per, $per ) : $all );
		if ( $GLOBALS['__run_filters']['the_posts'] ?? null ) {
			$this->posts = $GLOBALS['__run_filters']['the_posts']( $this->posts );
		}
		$this->post_count = count( $this->posts );
		$this->post       = $this->posts[0] ?? null;
	}
	public function get( $k, $d = '' ) { return $this->query_vars[ $k ] ?? $d; }
	public function set( $k, $v ) { $this->query_vars[ $k ] = $v; }
	public function is_main_query() { return true; }
}

$inc = __DIR__ . '/../includes/';
foreach ( [ 'settings', 'url-policy', 'cache-manager', 'taxonomies', 'query-handler', 'shortcodes' ] as $file ) {
	require_once $inc . $file . '.php';
}
if ( ! function_exists( 'jpkcom_postfilter_get_active_filters' ) ) {
	function jpkcom_postfilter_get_active_filters() { return $GLOBALS['__active'] ?? []; }
}
$GLOBALS['__run_filters']['wpml_current_language'] = static fn( $v ) => $GLOBALS['__language'] ?? $v;

/** Fresh request: the globals of the flush are gone, database and cache stay. */
function next_request( bool $shutdown = true ): void {
	if ( $shutdown ) {
		foreach ( $GLOBALS['__actions']['shutdown'] ?? [] as $cb ) {
			$cb();
		}
	}
	unset( $GLOBALS['__actions']['shutdown'], $GLOBALS['_jpkpf_cache_flushed_at'], $GLOBALS['_jpkpf_cache_flush_pending'] );
	$GLOBALS['jpkpf_shortcode_queries'] = [];
}
function site( array $posts ): void {
	next_request( false );
	$GLOBALS['__cache']    = [];
	$GLOBALS['__options']  = [];
	$GLOBALS['__posts']    = [];
	$GLOBALS['__language'] = null;
	unset( $GLOBALS['__visible'] );
	foreach ( $posts as $i => $post ) {
		$GLOBALS['__posts'][ $i + 1 ] = is_string( $post ) ? new WP_Post( $i + 1, $post ) : new WP_Post( $i + 1, ...$post );
	}
}
function titles( array $atts = [] ): string { return substr( (string) strstr( jpkcom_postfilter_shortcode_list( $atts ), ':' ), 1 ); }
function hook( string $tag, ...$args ): void {
	foreach ( $GLOBALS['__actions'][ $tag ] as $cb ) {
		$cb( ...array_slice( $args, 0, ( new ReflectionFunction( $cb ) )->getNumberOfParameters() ) );
	}
}
function entries(): int { return count( $GLOBALS['__cache'][ $GLOBALS['__blog'] ]['jpkcom_postfilter'] ?? [] ); }

// ---------------------------------------------------------------------------------------------
section( 'A saved post is in the lists at once, whatever the object cache can do' );
foreach ( [ 'flush_group() works' => true, 'flush_group() does nothing (LiteSpeed Cache, Memcached)' => false ] as $name => $can ) {
	$GLOBALS['__flush_group'] = $can;
	site( [ 'a', 'b' ] );
	titles();
	next_request();
	$before = $GLOBALS['__queries'];
	chk( "{$name}: the second request is answered from the cache", titles() === 'a,b' && $GLOBALS['__queries'] === $before );

	$GLOBALS['__posts'][3] = new WP_Post( 3, 'c' );
	hook( 'save_post', 3 );
	next_request();
	chk( "{$name}: a new post appears after save_post", titles() === 'a,b,c', titles() );

	unset( $GLOBALS['__posts'][1] );
	hook( 'deleted_post', 1 );
	next_request();
	chk( "{$name}: and after another flush, in the next request, again", titles() === 'b,c', titles() );
}
site( [ 'a' ] );
titles();
$GLOBALS['__posts'][2] = new WP_Post( 2, 'b' );
$GLOBALS['__writes']   = 0;
hook( 'save_post', 2 );
foreach ( [ 'category', 'post_tag', 'post_format', 'x', 'y' ] as $taxonomy ) {
	hook( 'set_object_terms', 2, [], [], $taxonomy );
}
chk( 'one save with six flushes: the list is right in the same request', titles() === 'a,b', titles() );
$GLOBALS['__posts'][3] = new WP_Post( 3, 'c' );
hook( 'save_post', 3 );
next_request();
chk( 'a save after that list was cached again is not lost', titles() === 'a,b,c', titles() );
chk( 'and the option was not written once per flush', $GLOBALS['__writes'] >= 1 && $GLOBALS['__writes'] <= 3, (string) $GLOBALS['__writes'] );

// Two requests at the same time must not end with the same generation.
site( [ 'a' ] );
$seen = [];
foreach ( range( 1, 5 ) as $i ) {
	$GLOBALS['__options'] = [];                 // both read the same old state
	hook( 'save_post', 1 );
	next_request();
	$seen[] = json_encode( $GLOBALS['__options'] );
}
chk( 'parallel flushes from the same state give different generations', count( array_unique( $seen ) ) === 5, implode( ' ', $seen ) );

// ---------------------------------------------------------------------------------------------
section( 'One entry per language' );
site( [ [ 'eins', 'post', 'publish', 'de' ], [ 'one', 'post', 'publish', 'en' ] ] );
$GLOBALS['__language'] = 'de';
$de                    = titles();
next_request();
$GLOBALS['__language'] = 'en';
$en                    = titles();
next_request();
$before = $GLOBALS['__queries'];
$GLOBALS['__language'] = 'de';
chk( 'each language gets its own posts', [ $de, $en ] === [ 'eins', 'one' ], "{$de} / {$en}" );
chk( 'and its own cache entry', titles() === 'eins' && $GLOBALS['__queries'] === $before );

site( [ 'a', 'members' ] );
$GLOBALS['__run_filters']['jpkcom_postfilter_query_cache_context'] = static fn( $c ) => $c + [ 'group' => $GLOBALS['__visible'] === [ 1 ] ? 'guest' : 'member' ];
$GLOBALS['__visible'] = [ 1, 2 ];
$member               = titles();
next_request();
$GLOBALS['__visible'] = [ 1 ];
chk( 'jpkcom_postfilter_query_cache_context keeps other visitor groups apart', $member === 'a,members' && titles() === 'a', titles() );
unset( $GLOBALS['__run_filters']['jpkcom_postfilter_query_cache_context'], $GLOBALS['__visible'] );

// ---------------------------------------------------------------------------------------------
section( 'A cached list shows the posts as they are now' );
site( [ 'a', 'b', 'c' ] );
titles();
next_request();
$GLOBALS['__posts'][2]->post_title = 'renamed';     // $wpdb->update(), no hook
$GLOBALS['__primed']               = [];
$before                            = $GLOBALS['__queries'];
chk( 'a changed title without a hook is shown', titles() === 'a,renamed,c' && $GLOBALS['__queries'] === $before, titles() );
chk( 'posts, terms and meta are loaded in one go, not post by post', in_array( [ [ 1, 2, 3 ], true, true ], $GLOBALS['__primed'], true ) && in_array( 'thumbnails', $GLOBALS['__primed'], true ), json_encode( $GLOBALS['__primed'] ) );
next_request();
$GLOBALS['__posts'][2]->post_status = 'private';
chk( 'a post made private without a hook is gone', titles() === 'a,c', titles() );
next_request();
unset( $GLOBALS['__posts'][1] );
chk( 'a post deleted from the table is gone', titles() === 'c', titles() );

site( [ 'a', 'b', 'c' ] );
$args  = jpkcom_postfilter_build_query_args( [ 'post_type' => 'post', 'limit' => 2 ] );
$fresh = jpkcom_postfilter_run_query( $args );
$hit   = jpkcom_postfilter_run_query( $args );
foreach ( [ 'found_posts', 'max_num_pages', 'post_count', 'query_vars' ] as $prop ) {
	chk( "{$prop} is the same from the cache", $hit->$prop === $fresh->$prop );
}
chk( 'and the first post is set', $hit->post?->ID === 1 );
$stored = implode( '', $GLOBALS['__cache'][1]['jpkcom_postfilter'] ?? [] );
chk( 'no post is stored', $stored !== '' && ! str_contains( $stored, 'WP_Post' ) );

$GLOBALS['__run_filters']['the_posts'] = static fn( $posts ) => array_merge( [ new WP_Post( 0, 'made up' ) ], $posts );
site( [ 'a' ] );
titles();
next_request();
chk( 'a post made up through the_posts is not looked up by its ID', titles() === 'made up,a', titles() );
unset( $GLOBALS['__run_filters']['the_posts'] );

// ---------------------------------------------------------------------------------------------
section( 'No entries nobody needs' );
site( [ 'a', 'b', 'c' ] );
foreach ( range( 2, 40 ) as $page ) {
	jpkcom_postfilter_run_query( jpkcom_postfilter_build_query_args( [ 'post_type' => 'post', 'limit' => 2, 'paged' => $page ] ) );
}
chk( 'page numbers past the last one are not stored', entries() === 1, (string) entries() );
site( [ 'a' ] );
foreach ( range( 1, 20 ) as $page ) {
	$GLOBALS['__query_vars']['paged'] = $page;
	titles();
}
$GLOBALS['__query_vars'] = [];
chk( 'a list without paging is stored once, not per page number', entries() === 1, (string) entries() );
site( [] );
titles();
chk( 'an empty first page is stored', entries() === 1, (string) entries() );

foreach ( [ 'rand', 'RAND', 'RAND(5)', 'date rand', [ 'rand' => 'ASC' ], [ 'date' => 'DESC', 'rand' => '' ] ] as $orderby ) {
	site( [ 'a' ] );
	$args = [ 'orderby' => $orderby ] + jpkcom_postfilter_build_query_args( [ 'post_type' => 'post' ] );
	jpkcom_postfilter_run_query( $args );
	chk( 'random order is not cached: ' . json_encode( $orderby ), entries() === 0 );
}
foreach ( [ 'date', 'title', 'brand', 'meta_value_num', [ 'brand_clause' => 'ASC' ] ] as $orderby ) {
	site( [ 'a' ] );
	$args = [ 'orderby' => $orderby ] + jpkcom_postfilter_build_query_args( [ 'post_type' => 'post' ] );
	jpkcom_postfilter_run_query( $args );
	chk( 'another order is: ' . json_encode( $orderby ), entries() === 1 );
}

// ---------------------------------------------------------------------------------------------
section( 'A term appears in the filter bar with its first published post' );
$dropped = static function ( string $new, string $old, string $type = 'post' ): array {
	$GLOBALS['__deleted'] = [];
	if ( isset( $GLOBALS['__actions']['transition_post_status'] ) ) {
		hook( 'transition_post_status', $new, $old, new WP_Post( 1, 'x', $type, $new ) );
	}
	return array_values( array_filter( $GLOBALS['__deleted'], static fn( $k ) => str_contains( $k, 'terms_' ) ) );
};
$both = static fn( array $keys ): bool => str_contains( implode( ' ', $keys ), 'category' ) && str_contains( implode( ' ', $keys ), 'post_tag' );
chk( 'a scheduled post is published: the term lists of its taxonomies are read again', $both( $dropped( 'publish', 'future' ) ), json_encode( $dropped( 'publish', 'future' ) ) );
foreach ( [ [ 'publish', 'draft' ], [ 'draft', 'publish' ], [ 'trash', 'publish' ], [ 'private', 'publish' ] ] as [ $new, $old ] ) {
	chk( "{$old} -> {$new}: too", $both( $dropped( $new, $old ) ) );
}
chk( 'an edit of a published post, or of a draft, leaves them', $dropped( 'publish', 'publish' ) === [] && $dropped( 'pending', 'draft' ) === [] );
$priority = array_key_first( $GLOBALS['__priorities']['transition_post_status'] ?? [ 0 => 0 ] );
chk( 'after core has counted the terms (priority 10)', $priority > 10, (string) $priority );

// ---------------------------------------------------------------------------------------------
section( 'Filter pages of the blog: no sticky posts on top' );
$GLOBALS['__taxonomies'] = [ 'category' ];
$pre                     = static function ( string $path, array $active ): WP_Query {
	$GLOBALS['__active'] = $active;
	$query               = new WP_Query();
	$query->query_vars   = [ 'jpkcom_filter_path' => $path ];
	hook( 'pre_get_posts', $query );
	$GLOBALS['__active'] = [];
	return $query;
};
$query = $pre( 'news', [ 'category' => [ 'news' ] ] );
chk( 'the filter reaches the main query', $query->get( 'tax_query' ) !== '' );
chk( 'and sticky posts are ignored', $query->get( 'ignore_sticky_posts' ) === true );
chk( 'the blog without a filter keeps them', $pre( '', [] )->get( 'ignore_sticky_posts' ) === '' );

// ---------------------------------------------------------------------------------------------
section( 'Lists show no internal post types' );
site( [ 'a', [ 'secret form entry', 'form_entry' ], [ 'log line', 'log' ], [ 'engineer', 'job' ], [ 'kit', 'template_kit' ], [ 'about', 'page' ] ] );
foreach ( [ 'form_entry', 'log', 'not_registered' ] as $type ) {
	chk( "{$type}: nothing", jpkcom_postfilter_shortcode_list( [ 'post_type' => $type ] ) === '', titles( [ 'post_type' => $type ] ) );
	$GLOBALS['jpkpf_shortcode_queries'] = [];
	chk( "{$type}: no pagination either, no query", jpkcom_postfilter_shortcode_pagination( [ 'post_type' => $type ] ) === '' && ! isset( $GLOBALS['jpkpf_shortcode_queries'][ $type ] ) );
}
foreach ( [ 'post' => 'a', 'page' => 'about', 'job' => 'engineer', 'template_kit' => 'kit' ] as $type => $title ) {
	chk( "{$type} as before", titles( [ 'post_type' => $type ] ) === $title, titles( [ 'post_type' => $type ] ) );
}
chk( '"any" leaves out the internal type', titles( [ 'post_type' => 'any' ] ) === 'a,engineer,about', titles( [ 'post_type' => 'any' ] ) );
unset( $GLOBALS['__types']['log'], $GLOBALS['__posts'][3] );
$GLOBALS['jpkpf_shortcode_queries'] = [];
titles( [ 'post_type' => 'any' ] );
chk( 'and stays "any" where there is none', $GLOBALS['jpkpf_shortcode_queries']['any']->get( 'post_type' ) === 'any' );
$GLOBALS['__run_filters']['jpkcom_postfilter_post_type_is_listable'] = static fn( $ok, $type ) => $ok || $type === 'form_entry';
chk( 'a site can allow one on purpose', titles( [ 'post_type' => 'form_entry' ] ) === 'secret form entry' );

exit( summary() );
