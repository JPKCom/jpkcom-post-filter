<?php
/**
 * Rewrite rules on activation and deactivation (1.7.3).
 *
 * Up to 1.7.2 the activation hook flushed inline. WordPress includes a plugin
 * to activate it after `init`, where the filter routes are added, so that
 * flush wrote the rules without them: measured on WordPress 7.2-RC6, 6 filter
 * rules before `wp plugin activate` (WP-CLI 2.12 and 3.0.1), 0 after, every
 * filter URL a 404 until the permalinks were saved by hand. The deactivation
 * hook flushed while the plugin's own rules were still registered, so they
 * stayed behind. Red against 1.7.2: the helpers do not exist and both hooks
 * still flush the old way.
 *
 * Run with:
 *
 *     php tests/test-rewrite-lifecycle.php
 *
 * @package JPKCom_Post_Filter
 * @since 1.7.3
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

define( 'JPKCOM_POSTFILTER_CACHE_ENABLED', false );
define( 'JPKCOM_POSTFILTER_URL_ENDPOINT', 'filter' );
define( 'JPKCOM_POSTFILTER_DEBUG', false );
define( 'WP_CONTENT_DIR', '/tmp/jpkcom-post-filter-tests/none' );
define( 'JPKCOM_POSTFILTER_SETTINGS_DIR', WP_CONTENT_DIR . '/x' );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['__registered_taxonomies'] = [ 'category' => true, 'jpk_topic' => true, 'other_plugin_tax' => true ];
$GLOBALS['__unregistered']          = [];

function update_option( $k, $v, $autoload = null ) { $GLOBALS['__options'][ $k ] = $v; return true; }
function wp_cache_delete( $key, $group = '' ) { $GLOBALS['__cache_deleted'][] = "{$group}:{$key}"; return true; }
function unregister_taxonomy( $t ) {
	if ( ! isset( $GLOBALS['__registered_taxonomies'][ $t ] ) ) {
		return new WP_Error();
	}
	unset( $GLOBALS['__registered_taxonomies'][ $t ] );
	$GLOBALS['__unregistered'][] = $t;
	return true;
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {}
}

$root   = dirname( __DIR__ );
$helper = $root . '/includes/rewrite-lifecycle.php';

chk( 'includes/rewrite-lifecycle.php exists', is_file( $helper ) );
if ( is_file( $helper ) ) {
	require_once $helper;
}

// ---------------------------------------------------------------------------
// The helpers.

if ( function_exists( 'jpkcom_postfilter_schedule_rewrite_flush' ) ) {
	$GLOBALS['__options']['jpkcom_postfilter_flush_rewrite'] = '0';
	jpkcom_postfilter_schedule_rewrite_flush();
	chk( 'schedule: the flag the init-999 handler reads is set', '1' === ( $GLOBALS['__options']['jpkcom_postfilter_flush_rewrite'] ?? null ) );
} else {
	chk( 'jpkcom_postfilter_schedule_rewrite_flush() exists', false );
}

if ( function_exists( 'jpkcom_postfilter_remove_own_rewrites' ) && function_exists( 'jpkcom_postfilter_note_own_taxonomy' ) ) {
	// taxonomy_exists() of the bootstrap reads $GLOBALS['__taxonomies'].
	$GLOBALS['__taxonomies'] = array_keys( $GLOBALS['__registered_taxonomies'] );

	$rewrite                  = new stdClass();
	$rewrite->extra_rules_top = [
		'^filter/(.+?)/jpkpf-fragment/?$'           => 'index.php?jpkcom_filter_post_type=post&jpkcom_filter_path=$matches[1]&jpkcom_filter_fragment=1',
		'^filter/(.+?)/?$'                          => 'index.php?jpkcom_filter_post_type=post&jpkcom_filter_path=$matches[1]',
		'^jobs/filter/(.+?)/page/?([0-9]{1,})/?$'   => 'index.php?post_type=job&jpkcom_filter_post_type=job&jpkcom_filter_path=$matches[1]&paged=$matches[2]',
		'^sitemap_index\.xml$'                      => 'index.php?sitemap=1',
		'^shop/filter/(.+?)/?$'                     => 'index.php?other_plugin_filter=$matches[1]',
		'^wp-json/?$'                               => 'index.php?rest_route=/',
	];

	jpkcom_postfilter_note_own_taxonomy( 'jpk_topic' );
	$removed = jpkcom_postfilter_remove_own_rewrites( $rewrite );

	chk(
		'remove: every jpkcom_filter_ route is gone (filter, page and fragment routes)',
		[] === array_filter( $rewrite->extra_rules_top, static fn( $q ) => str_contains( $q, 'jpkcom_filter_' ) ),
		json_encode( array_keys( $rewrite->extra_rules_top ) )
	);
	chk(
		'remove: other plugins\' rules stay, in order (also a foreign "filter/" path)',
		[ '^sitemap_index\.xml$', '^shop/filter/(.+?)/?$', '^wp-json/?$' ] === array_keys( $rewrite->extra_rules_top ),
		json_encode( array_keys( $rewrite->extra_rules_top ) )
	);
	chk( 'remove: the custom taxonomy the plugin registered is unregistered', [ 'jpk_topic' ] === $GLOBALS['__unregistered'], json_encode( $GLOBALS['__unregistered'] ) );
	chk(
		'remove: a taxonomy the plugin did not register (core, other plugins) stays',
		isset( $GLOBALS['__registered_taxonomies']['category'], $GLOBALS['__registered_taxonomies']['other_plugin_tax'] )
	);
	chk( 'remove: reports what it removed (3 rules + 1 taxonomy)', 4 === $removed, (string) $removed );
	chk( 'remove: a second call removes nothing more', 0 === jpkcom_postfilter_remove_own_rewrites( $rewrite ) );

	$bare = new stdClass();
	chk( 'remove: an instance without extra_rules_top does not throw', 0 === jpkcom_postfilter_remove_own_rewrites( $bare ) );
} else {
	chk( 'jpkcom_postfilter_remove_own_rewrites() and jpkcom_postfilter_note_own_taxonomy() exist', false );
}

// ---------------------------------------------------------------------------
// The hooks use them. Source checks: the main file cannot be loaded without
// WordPress.

$main = (string) file_get_contents( $root . '/jpkcom-post-filter.php' );

/** Body of a top-level function in $src, '' when absent. */
function jpkpf_fn_body( string $src, string $name ): string {
	if ( 1 !== preg_match( '/function\s+' . preg_quote( $name, '/' ) . '\s*\([^)]*\)\s*:\s*void\s*\{(.*?)\n\}/s', $src, $m ) ) {
		return '';
	}
	// Comments do not count as calls.
	return (string) preg_replace( '#//[^\n]*|/\*.*?\*/#s', '', $m[1] );
}

$activate   = jpkpf_fn_body( $main, 'jpkcom_postfilter_activate' );
$deactivate = jpkpf_fn_body( $main, 'jpkcom_postfilter_deactivate' );

chk( 'activation hook found', '' !== $activate );
chk( 'activation: schedules the flush for the next request', str_contains( $activate, 'jpkcom_postfilter_schedule_rewrite_flush()' ) );
chk( 'activation: no inline flush (it would write the rules without the filter routes)', ! str_contains( $activate, 'flush_rewrite_rules(' ) );

chk( 'deactivation hook found', '' !== $deactivate );
$pos_remove = strpos( $deactivate, 'jpkcom_postfilter_remove_own_rewrites(' );
$pos_flush  = strpos( $deactivate, 'flush_rewrite_rules(' );
chk( 'deactivation: removes its own routes, then flushes', false !== $pos_remove && false !== $pos_flush && $pos_remove < $pos_flush );

chk( 'the main file loads includes/rewrite-lifecycle.php', str_contains( $main, "'includes/rewrite-lifecycle.php'" ) );

$tax = (string) file_get_contents( $root . '/includes/taxonomies.php' );
chk(
	'taxonomies.php records each custom taxonomy it registers',
	1 === preg_match( '/register_taxonomy\(.*?\);\s*\n\s*jpkcom_postfilter_note_own_taxonomy\(\s*\$taxonomy\s*\);/s', $tax )
);
if ( function_exists( 'jpkcom_postfilter_clear_rewrite_flush' ) ) {
	$GLOBALS['__cache_deleted'] = [];
	$GLOBALS['wp_rewrite']        = new stdClass();
	$GLOBALS['wp_rewrite']->rules = [ '^filter/(.+?)/?$' => 'index.php?jpkcom_filter_path=$matches[1]' ];

	$GLOBALS['__options']['rewrite_rules']                   = $GLOBALS['wp_rewrite']->rules;
	$GLOBALS['__options']['jpkcom_postfilter_flush_rewrite'] = '1';
	jpkcom_postfilter_clear_rewrite_flush();
	chk( 'jpkcom_postfilter_clear_rewrite_flush() resets the flag to 0', '0' === $GLOBALS['__options']['jpkcom_postfilter_flush_rewrite'] );
	chk( 'clear: the option cache is kept when it holds the rules this request built', [] === $GLOBALS['__cache_deleted'] );

	// A parallel request wrote the same rules first: core's update_option()
	// found no changed row and left this request's option cache on the old
	// rules, which WP::parse_request() reads back (7.2-RC6: 3 of 4 parallel
	// requests 404 although each had built the new rules).
	$GLOBALS['__options']['rewrite_rules']                   = [ '([^/]+)/?$' => 'index.php?attachment=$matches[1]' ];
	$GLOBALS['__options']['jpkcom_postfilter_flush_rewrite'] = '1';
	jpkcom_postfilter_clear_rewrite_flush();
	chk(
		'clear: a stale option cache is dropped, so it is reloaded from the database',
		[ 'options:alloptions', 'options:rewrite_rules' ] === $GLOBALS['__cache_deleted'],
		json_encode( $GLOBALS['__cache_deleted'] )
	);
	unset( $GLOBALS['wp_rewrite'], $GLOBALS['__options']['rewrite_rules'] );
} else {
	chk( 'jpkcom_postfilter_clear_rewrite_flush() exists', false );
}

// The version-change flush (init 99) has the same window: a parallel request
// saw the new version marker and the old rules. It now also sets the flag,
// before the marker, so a request that sees the new marker also sees the flag.
$maybe = '';
if ( 1 === preg_match( '/function jpkcom_postfilter_maybe_flush_rewrites\(\): void \{(.*?)\n\}/s', $main, $mm ) ) {
	$maybe = (string) preg_replace( '#//[^\n]*#', '', $mm[1] );
}
$pos_sched  = strpos( $maybe, 'jpkcom_postfilter_schedule_rewrite_flush();' );
$pos_marker = strpos( $maybe, "update_option( 'jpkcom_postfilter_rewrite_version'" );
chk( 'version change: also schedules the flush, before the version marker is written', false !== $pos_sched && false !== $pos_marker && $pos_sched < $pos_marker );
// Not only through the flag: parallel requests that all saw the old marker all
// set it, and for all but the first core's update_option() finds no changed
// row and leaves their option cache on '0' - their init-999 handler then never
// hooked the reset with its cache check (7.2-RC6: 2-3 of 6 parallel requests
// after a simulated update answered 404 with only the flag).
chk(
	'version change: hooks the reset (with its cache check) on wp_loaded at PHP_INT_MAX itself',
	str_contains( $maybe, "add_action( 'wp_loaded', 'jpkcom_postfilter_clear_rewrite_flush', PHP_INT_MAX );" )
);

// ---------------------------------------------------------------------------
// When the rules are rebuilt (1.8.0). A small WordPress: options with their
// hooks, WP_Rewrite with its extra rules, requests one after the other.

section( 'Changed settings, posts page and routes rebuild the rules' );

function is_admin() { return $GLOBALS['__admin'] ?? false; }
function wp_doing_ajax() { return $GLOBALS['__ajax'] ?? false; }
function has_filter( $t, $cb = false ) { return false; }
function remove_filter( ...$a ) { return true; }
function wp_cache_get( $k, $g = '' ) { return false; }
function wp_cache_set( ...$a ) { return true; }
function is_multisite() { return false; }
function jpkcom_postfilter_cache_flush_group(): void {}
function jpkcom_postfilter_fragment_segment(): string { return 'jpkpf-fragment'; }
function get_post_types( $args = [] ) { return [ 'post' => 'post', 'job' => 'job' ]; }
function get_post_type_object( $pt ) { return (object) [ 'has_archive' => $GLOBALS['__job_archive'] ?? 'jobs', 'rewrite' => [ 'slug' => 'job' ] ]; }
function get_page_uri( $id ) { return $GLOBALS['__pages'][ $id ] ?? ''; }
function get_post_ancestors( $id ) { return $GLOBALS['__ancestors'][ $id ] ?? []; }
function get_taxonomy( $t ) { return $GLOBALS['__tax_objects'][ $t ] ?? false; }
function register_taxonomy( $t, $pt, $args ) {
	$GLOBALS['__taxonomies'][]     = $t;
	$GLOBALS['__tax_objects'][ $t ] = (object) $args;
}
function register_taxonomy_for_object_type( ...$a ) { return true; }
function __( $s, $d = '' ) { return $s; }
function add_rewrite_rule( $regex, $query, $after = 'bottom' ) { $GLOBALS['wp_rewrite']->extra_rules_top[ $regex ] = $query; }
/** As core during init: the rebuild runs on wp_loaded. */
function flush_rewrite_rules( $hard = true ) { $GLOBALS['__rebuild'] = true; }
function trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }

$GLOBALS['__actions'] = [];
foreach ( [ 'settings.php', 'taxonomies.php', 'url-policy.php', 'url-routing.php' ] as $f ) {
	require_once $root . '/includes/' . $f;
}
// rewrite-lifecycle.php was loaded above, before the list of hooks was emptied.
if ( is_file( $helper ) ) {
	preg_match_all( '/^(?:add_action\(.*?\);|foreach \( \[ \'jpkcom_postfilter_general\'.*?^\})/ms', (string) file_get_contents( $helper ), $hooks );
	eval( implode( "\n", $hooks[0] ) );
}
// In the order of their priorities; the lifecycle handler (999) is last.
$init_hooks = $GLOBALS['__actions']['init'];

/** The option API with the hooks a change fires. */
function set_opt( string $option, mixed $value ): void {
	$had = array_key_exists( $option, $GLOBALS['__options'] );
	$old = $GLOBALS['__options'][ $option ] ?? false;
	if ( $had && $old === $value ) {
		return;
	}
	$GLOBALS['__options'][ $option ] = $value;
	foreach ( $GLOBALS['__actions'][ ( $had ? 'update_option_' : 'add_option_' ) . $option ] ?? [] as $cb ) {
		$cb( $option, $value );
	}
}
/** One request: init, and what wp_loaded does with a scheduled rebuild. Returns whether the rules were rebuilt. */
function request( bool $admin = false, bool $ajax = false ): bool {
	global $init_hooks;
	$GLOBALS['__admin']   = $admin;
	$GLOBALS['__ajax']    = $ajax;
	$GLOBALS['__rebuild'] = false;
	$GLOBALS['__taxonomies']  = [ 'category' ];
	$GLOBALS['__tax_objects'] = [];
	$GLOBALS['jpkcom_postfilter_own_taxonomies'] = [];
	unset( $GLOBALS['jpkcom_postfilter_routes_now'] );
	$GLOBALS['wp_rewrite'] = (object) [ 'extra_rules_top' => [], 'rules' => null ];
	$GLOBALS['__actions']['wp_loaded'] = [];
	jpkcom_postfilter_settings_memo_reset();
	foreach ( $init_hooks as $cb ) {
		$cb();
	}
	if ( $GLOBALS['__rebuild'] ) {
		$GLOBALS['wp_rewrite']->rules        = $GLOBALS['wp_rewrite']->extra_rules_top + array_fill_keys( array_map( static fn( $t ) => $t . '/' . $GLOBALS['__tax_objects'][ $t ]->rewrite['slug'], array_keys( $GLOBALS['__tax_objects'] ) ), 'tax' );
		$GLOBALS['__options']['rewrite_rules'] = $GLOBALS['wp_rewrite']->rules;
	}
	foreach ( $GLOBALS['__actions']['wp_loaded'] as $cb ) {
		$cb();
	}
	return $GLOBALS['__rebuild'];
}
/** Does a stored rule serve this path? */
function served( string $path ): bool {
	foreach ( $GLOBALS['__options']['rewrite_rules'] ?? [] as $regex => $query ) {
		if ( str_contains( $query, 'jpkcom_filter_path' ) && preg_match( '#' . $regex . '#', $path ) === 1 ) {
			return true;
		}
	}
	return false;
}
function post( int $id, string $slug, int $parent = 0, string $status = 'publish' ): object {
	return (object) [ 'ID' => $id, 'post_type' => 'page', 'post_name' => $slug, 'post_parent' => $parent, 'post_status' => $status ];
}

$general = static fn( array $over = [] ): array => $over + [ 'enabled_post_types' => [ 'post' ], 'url_endpoint' => 'filter' ];
$groups  = static fn( array ...$g ): array => [ 'groups' => $g ];
$GLOBALS['__options'] = [
	'jpkcom_postfilter_general'       => $general(),
	'jpkcom_postfilter_filter_groups' => $groups( [ 'taxonomy' => 'category', 'enabled' => true ] ),
	'page_for_posts'                  => 7,
	'jpkcom_postfilter_flush_rewrite' => '1',
];
$GLOBALS['__pages'] = [ 7 => 'blog', 8 => 'news', 9 => 'magazin' ];
request();
chk( 'start: the filter routes are stored', served( 'blog/filter/web/' ) );
request( admin: true );
chk( 'an admin page with the same routes rebuilds nothing', request( admin: true ) === false );

// What options.php does: update_option() alone, no jpkcom_postfilter_settings_saved.
set_opt( 'jpkcom_postfilter_general', $general( [ 'url_endpoint' => 'auswahl' ] ) );
request();
chk( 'General saved with another endpoint: the next request serves it', served( 'blog/auswahl/web/' ) && ! served( 'blog/filter/web/' ), implode( ' ', array_keys( $GLOBALS['__options']['rewrite_rules'] ) ) );
chk( 'and only that request rebuilds', request() === false );

set_opt( 'jpkcom_postfilter_general', $general( [ 'enabled_post_types' => [ 'post', 'job' ] ] ) );
request();
chk( 'another post type enabled: its archive gets the routes', served( 'jobs/filter/web/' ) );

$topic = static fn( string $slug ): array => [ 'taxonomy' => 'topic', 'custom' => true, 'enabled' => true, 'label' => 'Topic', 'slug' => $slug, 'post_types' => [ 'post' ] ];
set_opt( 'jpkcom_postfilter_filter_groups', $groups( $topic( 'thema' ) ) );
request();
chk( 'Filter Groups saved with a new taxonomy: its archive is stored', isset( $GLOBALS['__options']['rewrite_rules']['topic/thema'] ) );
set_opt( 'jpkcom_postfilter_filter_groups', $groups( $topic( 'rubrik' ) ) );
request();
chk( 'its URL slug changed: stored too', isset( $GLOBALS['__options']['rewrite_rules']['topic/rubrik'] ) );

set_opt( 'page_for_posts', 8 );
request();
chk( 'another posts page: its path is served', served( 'news/filter/web/' ) && ! served( 'blog/filter/web/' ) );

$updated = static function ( int $id, object $after, object $before ): void {
	foreach ( $GLOBALS['__actions']['post_updated'] ?? [] as $cb ) {
		$cb( $id, $after, $before );
	}
};
$GLOBALS['__pages'][8] = 'neuigkeiten';
$updated( 8, post( 8, 'neuigkeiten' ), post( 8, 'news' ) );
request();
chk( 'the posts page gets another slug: the new path is served', served( 'neuigkeiten/filter/web/' ) );
$GLOBALS['__ancestors'][8] = [ 5 ];
$GLOBALS['__pages'][8]     = 'firma/neuigkeiten';
$updated( 5, post( 5, 'firma' ), post( 5, 'company' ) );
request();
chk( 'a page above it gets another slug: the new path is served', served( 'firma/neuigkeiten/filter/web/' ) );
$updated( 8, post( 8, 'neuigkeiten' ), post( 8, 'neuigkeiten' ) );
$updated( 9, post( 9, 'andere' ), post( 9, 'magazin' ) );
chk( 'its content edited, or another page renamed: no rebuild', request() === false );

// No event at all: the job plugin now registers its archive elsewhere.
$GLOBALS['__job_archive'] = 'stellen';
chk( 'routes changed without an event: a front-end or AJAX request rebuilds nothing', request() === false && request( admin: true, ajax: true ) === false );
chk( 'the next admin page does, once', request( admin: true ) === true && request( admin: true ) === false && served( 'stellen/filter/web/' ) );

// Multilingual: whoever rebuilds, every language's posts page is served.
$GLOBALS['__lang']        = 'de';
$GLOBALS['__run_filters'] = [
	'wpml_active_languages' => static fn( $v ) => [ 'de' => [], 'en' => [], 'fr' => [] ],
	'wpml_object_id'        => static fn( $id, $type = '', $orig = false, $lang = '' ) => [ 'de' => 8, 'en' => 9 ][ $lang ] ?? null,
];
request( admin: true );
chk( 'WPML: the posts pages of all languages are served, whatever the admin\'s language', served( 'firma/neuigkeiten/filter/web/' ) && served( 'magazin/filter/web/' ) );
$GLOBALS['__options']['page_for_posts'] = 9;   // WPML translates the option for an English admin page
chk( 'WPML: an admin page in another language rebuilds nothing', request( admin: true ) === false );

exit( summary() );
