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
// The init-999 handler. flush_rewrite_rules() during `init` only schedules the
// rebuild for `wp_loaded`; up to 1.7.2 the handler reset the flag first, so
// every request started in between saw '0' and the old rules (measured on
// 7.2-RC6 for the same pattern in jpkcom-acf-references: 31 of 40 parallel
// requests right after the activation answered 404).
$handler = '';
if ( 1 === preg_match( "/add_action\\( 'init', static function \\(\\): void \\{\\s*if \\( get_option\\( 'jpkcom_postfilter_flush_rewrite' \\) === '1' \\) \\{(.*?)\\n\\}, 999 \\);/s", $tax, $hm ) ) {
	$handler = (string) preg_replace( '#//[^\n]*#', '', $hm[1] );
}
chk( 'taxonomies.php still applies the scheduled flush on init 999', str_contains( $handler, 'flush_rewrite_rules( false );' ) );
chk( 'init 999: the flag is not reset before the rules are written', ! str_contains( $handler, 'update_option(' ) );
chk(
	'init 999: the reset is left to wp_loaded at PHP_INT_MAX',
	str_contains( $handler, "add_action( 'wp_loaded', 'jpkcom_postfilter_clear_rewrite_flush', PHP_INT_MAX );" )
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

exit( summary() );
