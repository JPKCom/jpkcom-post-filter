<?php
/**
 * Loading script and stylesheet only where needed (1.8.0, opt-in).
 *
 * The dependency list is a stand-in with the one property that matters here:
 * a handle can be enqueued before it is registered, as in a block theme,
 * where the page is rendered before wp_enqueue_scripts runs.
 *
 *     php tests/test-assets.php
 *
 * @package JPKCom_Post_Filter
 * @since 1.8.0
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

define( 'JPKCOM_POSTFILTER_CACHE_ENABLED', false );
define( 'JPKCOM_POSTFILTER_URL_ENDPOINT', 'filter' );
define( 'JPKCOM_POSTFILTER_DEBUG', false );
define( 'JPKCOM_POSTFILTER_VERSION', 'test' );
define( 'JPKCOM_POSTFILTER_PLUGIN_URL', 'https://site.test/p/' );
define( 'WP_CONTENT_DIR', '/tmp/jpkcom-post-filter-tests/none' );
define( 'JPKCOM_POSTFILTER_SETTINGS_DIR', WP_CONTENT_DIR . '/x' );
define( 'HOUR_IN_SECONDS', 3600 );

class WP_Post { public string $post_content = ''; }
class WP_Query {}
function __( $s, $d = '' ) { return $s; }
function esc_attr( $s ) { return (string) $s; }
function wp_cache_get( $k, $g = '' ) { return false; }
function is_admin() { return false; }
function is_singular() { return $GLOBALS['__page'] !== null; }
function get_queried_object() { return $GLOBALS['__page']; }
function has_shortcode( $content, $tag ) { return str_contains( $content, '[' . $tag ); }
function has_block( $name, $post ) { return str_contains( $post->post_content, '<!-- wp:' . $name . ' ' ); }
function jpkcom_postfilter_should_auto_inject( $q ) { return $GLOBALS['__archive']; }
function jpkcom_postfilter_fragment_segment() { return 'jpkpf-fragment'; }
function jpkcom_postfilter_get_filter_groups_enabled() { return []; }
function add( string $kind, string $handle ): void { $GLOBALS['__assets'][ $kind ]['registered'][ $handle ] = true; }
function wp_register_style( $h, ...$a ) { add( 'style', $h ); }
function wp_register_script( $h, ...$a ) { add( 'script', $h ); }
function wp_enqueue_style( $h, ...$a ) { $a === [] || add( 'style', $h ); $GLOBALS['__assets']['style']['queue'][ $h ] = true; }
function wp_enqueue_script( $h, ...$a ) { $a === [] || add( 'script', $h ); $GLOBALS['__assets']['script']['queue'][ $h ] = true; }
function wp_localize_script( ...$a ) { $GLOBALS['__data'] = true; }
function wp_add_inline_style( ...$a ) {}

foreach ( [ 'settings', 'url-policy', 'assets-enqueue' ] as $f ) {
	require_once __DIR__ . '/../includes/' . $f . '.php';
}

/** What a page loads. $render: 'before' or 'after' wp_head, null for no template of the plugin. */
function loads( array $layout, ?string $content, bool $archive = false, ?string $render = null, ?bool $force = null ): string {
	$GLOBALS['__options']['jpkcom_postfilter_layout'] = $layout;
	jpkcom_postfilter_settings_memo_reset();
	$GLOBALS['wp_query']  = new WP_Query();
	$GLOBALS['__assets']  = [];
	$GLOBALS['__archive'] = $archive;
	$GLOBALS['__page']    = $content === null ? null : new WP_Post();
	if ( $content !== null ) {
		$GLOBALS['__page']->post_content = $content;
	}
	$GLOBALS['__run_filters']['jpkcom_postfilter_load_assets'] = static fn( $load ) => $force ?? $load;

	$run = static function ( string $tag ): void {
		foreach ( $GLOBALS['__actions'][ $tag ] ?? [] as $cb ) {
			$cb();
		}
	};
	$render === 'before' && $run( 'jpkcom_postfilter_before_template_part' );
	$run( 'wp_enqueue_scripts' );
	$render === 'after' && $run( 'jpkcom_postfilter_before_template_part' );

	$out = [];
	foreach ( [ 'style', 'script' ] as $kind ) {
		if ( array_intersect_key( $GLOBALS['__assets'][ $kind ]['queue'] ?? [], $GLOBALS['__assets'][ $kind ]['registered'] ?? [] ) !== [] ) {
			$out[] = $kind;
		}
	}
	return implode( '+', $out );
}
$on = [ 'assets_on_demand' => true ];

section( 'Default: everywhere, as before' );
chk( 'a page without a filter', loads( [], 'text' ) === 'style+script' );
chk( 'stylesheet off: only the script', loads( [ 'stylesheet_mode' => 'disabled' ], 'text' ) === 'script', loads( [ 'stylesheet_mode' => 'disabled' ], 'text' ) );
chk( 'variables only: the inline style needs its handle', loads( [ 'stylesheet_mode' => 'vars_only' ], 'text' ) === 'style+script' );
chk( 'a theme that removes them keeps them removed: rendering does not bring them back', loads( [], 'text', false, 'after', false ) === '', loads( [], 'text', false, 'after', false ) );

section( 'Only where needed' );
chk( 'a page without a filter loads nothing', loads( $on, 'text' ) === '', loads( $on, 'text' ) );
chk( 'nor does another archive', loads( $on, null ) === '' );
chk( 'an archive with the filter bar', loads( $on, null, true ) === 'style+script' );
foreach ( [ 'filter', 'list', 'pagination' ] as $part ) {
	chk( "a page with the {$part} shortcode or block", loads( $on, "[jpkcom_postfilter_{$part}]" ) === 'style+script' && loads( $on, "<!-- wp:jpkcom/post-{$part} {} /-->" ) === 'style+script' );
}
chk( 'rendered by a widget or page builder, after wp_head', loads( $on, 'text', false, 'after' ) === 'style+script' );
chk( 'rendered by a block theme, before it', loads( $on, 'text', false, 'before' ) === 'style+script' );
chk( 'and there, too, no stylesheet when it is off', loads( $on + [ 'stylesheet_mode' => 'disabled' ], 'text', false, 'before' ) === 'script' );
chk( 'jpkcom_postfilter_load_assets forces it for content that arrives later', loads( $on, 'text', false, null, true ) === 'style+script' );

$saved = jpkcom_postfilter_sanitize_layout_settings( [ 'assets_on_demand' => '1' ] )['assets_on_demand'] ?? null;
chk( 'the setting is saved, and off when the box is not ticked', $saved === true && ( jpkcom_postfilter_sanitize_layout_settings( [] )['assets_on_demand'] ?? null ) === false );

exit( summary() );
