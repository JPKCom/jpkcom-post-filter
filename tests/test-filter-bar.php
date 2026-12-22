<?php
/**
 * The filter bar in the browser (1.8.0): several dropdown bars on one page,
 * plus/minus mode without a pointer, "Show more" with selected terms, and
 * reading the selection out of an address.
 *
 * Renders the shipped templates and lets tests/filter-bar.mjs run the shipped
 * script on them. Also here: what the editor preview does with the same
 * markup, that every template and its debug copy differ in nothing, and the
 * scope of the reduced-motion rule.
 *
 *     php tests/test-filter-bar.php
 *
 * @package JPKCom_Post_Filter
 * @since 1.8.0
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

define( 'JPKCOM_POSTFILTER_CACHE_ENABLED', false );
define( 'JPKCOM_POSTFILTER_URL_ENDPOINT', 'filter' );
define( 'JPKCOM_POSTFILTER_DEBUG', false );
define( 'WP_CONTENT_DIR', '/tmp/jpkcom-post-filter-tests/none' );
define( 'JPKCOM_POSTFILTER_SETTINGS_DIR', WP_CONTENT_DIR . '/x' );
define( 'HOUR_IN_SECONDS', 3600 );

function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function esc_attr_e( $s, $d = '' ) { echo esc_attr( $s ); }
function esc_html_e( $s, $d = '' ) { echo esc_html( $s ); }
function _n( $single, $plural, $n, $d = '' ) { return (int) $n === 1 ? $single : $plural; }
function sanitize_html_class( $c ) { return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $c ); }
function wp_cache_get( $k, $g = '' ) { return false; }
function add_rewrite_rule( ...$a ) {}
function jpkcom_postfilter_get_filter_groups_enabled(): array {
	return [ [ 'taxonomy' => 'category', 'enabled' => true, 'order' => 0 ], [ 'taxonomy' => 'post_tag', 'enabled' => true, 'order' => 1 ] ];
}

foreach ( [ 'helpers', 'settings', 'url-policy', 'url-routing', 'canonical-target', 'crawl-guard', 'blocks' ] as $f ) {
	require_once __DIR__ . '/../includes/' . $f . '.php';
}

$GLOBALS['__taxonomies'] = [ 'category', 'post_tag' ];
$GLOBALS['__terms']      = [ 'category' => [ 'alpha', 'beta', 'gamma', '%d0%bd%d0%be%d0%b2' ], 'post_tag' => [ 'red', 'blue' ] ];

function terms( array $names ): array {
	$out = [];
	foreach ( $names as $slug => $name ) {
		$out[] = (object) [ 'slug' => (string) $slug, 'name' => $name, 'count' => 3 ];
	}
	return $out;
}
/** One bar as the shortcode renders it, followed by its result zone. */
function bar( string $layout, string $post_type = 'post', array $active = [], array $categories = [ 'alpha' => 'Alpha', 'beta' => 'Beta $& Co', 'gamma' => 'Gamma' ], bool $tags = true, string $dir = 'templates' ): string {
	$filter_groups = [ [ 'slug' => 'c', 'label' => 'Category', 'taxonomy' => 'category', 'terms' => terms( $categories ) ] ];
	if ( $tags ) {
		$filter_groups[] = [ 'slug' => 't', 'label' => 'Tag', 'taxonomy' => 'post_tag', 'terms' => terms( [ 'red' => 'Red', 'blue' => 'Blue' ] ) ];
	}
	$active_filters = $active;
	$base_url       = 'https://example.test/blog/';
	$show_reset     = true;
	$reset_mode     = 'on_selection';
	$extra_class    = '';
	ob_start();
	include __DIR__ . "/../{$dir}/partials/filter/filter-{$layout}.php";
	return ob_get_clean() . '<div data-jpkpf-results data-jpkpf-post-type="' . $post_type . '"><p>list</p></div>';
}

// ---------------------------------------------------------------------------
section( 'In the browser (assets/js/post-filter.js on the rendered bars)' );
$two   = bar( 'dropdown' ) . bar( 'dropdown', 'book', [], [ 'alpha' => 'Alpha' ], false );
$input = [
	'dropdowns' => [
		'two dropdown bars' => $two,
		// A template override made before 1.8.0 prints the same id in both bars.
		'theme override'    => (string) preg_replace( '/(jpkpf-dp-[a-z_]+)-\d+/', '$1', $two ),
	],
	'bars'      => [ 'bar' => bar( 'bar' ), 'sidebar' => bar( 'sidebar' ), 'dropdown' => bar( 'dropdown' ), 'columns' => bar( 'columns' ) ],
	'active'    => bar( 'bar', 'post', [ 'category' => [ 'gamma' ] ] ),
	'cyrillic'  => bar( 'bar', 'post', [], [ 'alpha' => 'Alpha', '%d0%bd%d0%be%d0%b2' => 'Нов' ] ),
];
$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
if ( $node === '' ) {
	echo "  SKIP  node not available - the script was NOT verified\n";
} else {
	$pipes = [];
	$proc  = proc_open( [ $node, __DIR__ . '/filter-bar.mjs' ], [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'redirect', 1 ] ], $pipes );
	fwrite( $pipes[0], (string) json_encode( $input ) );
	fclose( $pipes[0] );
	$raw = (string) stream_get_contents( $pipes[1] );
	proc_close( $proc );
	$result = json_decode( $raw, true );
	chk( 'filter-bar.mjs ran', is_array( $result ), substr( trim( $raw ), 0, 600 ) );
	foreach ( $result['checks'] ?? [] as [ $name, $ok, $detail ] ) {
		chk( $name, $ok, $detail );
	}
	if ( is_array( $result ) && ! $result['jsdom'] ) {
		echo "  SKIP  jsdom not installed (npm ci) - clicking was NOT verified\n";
	}
}

// ---------------------------------------------------------------------------
section( 'Editor preview' );
$preview = static function ( array $layout, string $html ): DOMXPath {
	$GLOBALS['__options']['jpkcom_postfilter_layout'] = $layout;
	jpkcom_postfilter_settings_memo_reset();
	// As jpkcom_postfilter_block_render_filter() does.
	$GLOBALS['__preview'] = $html;
	$html = jpkcom_postfilter_block_render_filter( [] );
	$doc  = new DOMDocument();
	@$doc->loadHTML( '<?xml encoding="UTF-8">' . $html );
	return new DOMXPath( $doc );
};
function jpkcom_postfilter_shortcode_filter( $atts ) { return $GLOBALS['__preview']; }
define( 'REST_REQUEST', true );
$hidden          = static fn( DOMXPath $x ): array => array_map( static fn( $e ) => $e->getAttribute( 'data-filter-term' ), iterator_to_array( $x->query( '//*[@data-filter-taxonomy="category" and @data-filter-term and ancestor-or-self::*[@hidden]]' ) ) );
foreach ( [ false, true ] as $pm ) {
	$x = $preview( [ 'show_more_enabled' => true, 'show_more_threshold' => 1, 'plus_minus_mode' => $pm ], bar( 'bar', 'post', [ 'category' => [ 'gamma' ] ] ) );
	chk( 'show more' . ( $pm ? ' with plus/minus' : '' ) . ': hides what the page hides, no selected term', $hidden( $x ) === [ 'beta' ], implode( ',', $hidden( $x ) ) );
	chk( 'and has one "…" per group with hidden terms', $x->query( '//*[contains(@class,"jpkpf-show-more-btn")]' )->length === 2 );
	$siblings = $x->query( '//*[contains(@class,"jpkpf-pm-item")]/button[contains(@class,"jpkpf-pm-toggle")]' )->length;
	chk( 'plus/minus buttons next to the terms: ' . ( $pm ? 5 : 0 ), $siblings === ( $pm ? 5 : 0 ), (string) $siblings );
}

// ---------------------------------------------------------------------------
section( 'Templates' );
$files = static function ( string $dir ): array {
	$out = [];
	$it  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( __DIR__ . '/../' . $dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) {
		$out[ substr( $f->getPathname(), strlen( __DIR__ . '/../' . $dir . '/' ) ) ] = md5_file( $f->getPathname() );
	}
	ksort( $out );
	return $out;
};
$diff = array_keys( array_diff_assoc( $files( 'templates' ), $files( 'debug-templates' ) ) + array_diff_assoc( $files( 'debug-templates' ), $files( 'templates' ) ) );
chk( 'debug mode renders the same templates', $diff === [], implode( ', ', $diff ) );

// ---------------------------------------------------------------------------
section( 'Links built by code' );
$both = [ 'post_tag' => [ 'red' ], 'category' => [ 'beta', 'alpha' ] ];
foreach ( [ [ $both, 0 ], [ [ 'post_tag' => [ 'red' ] ], 0 ], [ [ 'post_tag' => [ 'red' ], 'category' => [] ], 3 ], [ [], 0 ] ] as [ $filters, $page ] ) {
	$want = jpkcom_postfilter_get_filter_url( 'https://example.test/blog/', $filters, $page );
	$got  = jpkcom_postfilter_build_filter_url( 'https://example.test/blog/', $filters, $page );
	chk( 'build_filter_url() gives the address the plugin itself uses: ' . json_encode( $filters ), $got === $want, "{$got} / {$want}" );
}

// ---------------------------------------------------------------------------
section( 'Reduced motion' );
$css = (string) preg_replace( '#/\*.*?\*/#s', '', (string) file_get_contents( __DIR__ . '/../assets/css/post-filter.css' ) );
preg_match( '/@media \(prefers-reduced-motion: reduce\)\s*\{(.*?)\{/s', $css, $m );
$foreign = array_filter( array_map( 'trim', explode( ',', $m[1] ?? '*' ) ), static fn( $s ) => ! str_contains( $s, 'jpkpf-' ) );
chk( 'the rule only selects elements of the plugin', $foreign === [], implode( ' | ', $foreign ) );

exit( summary() );
