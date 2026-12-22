<?php
/**
 * Regression tests for the 1.1.7 hardening.
 *
 * Each case corresponds to a defect that was actually present and is written so
 * that it fails against the pre-1.1.7 implementation. Run with:
 *
 *     php tests/test-security.php
 *
 * @package JPKCom_Post_Filter
 * @since 1.1.7
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

define( 'JPKCOM_POSTFILTER_CACHE_ENABLED', false );
define( 'JPKCOM_POSTFILTER_CACHE_TTL', 300 );
define( 'JPKCOM_POSTFILTER_URL_ENDPOINT', 'filter' );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/jpkpf-security-' . getmypid() );
define( 'JPKCOM_POSTFILTER_SETTINGS_DIR', WP_CONTENT_DIR . '/.ht.jpkcom-post-filter-settings' );
// 1.7.0: these checks pin the 1.5.0 robots rules, which the canonical setting
// "filter" keeps unchanged. The 1.7.0 targets (term archive, archive base) and
// their effect on robots are tested in tests/test-canonical.php.
define( 'JPKCOM_POSTFILTER_CANONICAL_SINGLE', 'filter' );
define( 'JPKCOM_POSTFILTER_CANONICAL_MULTI', 'filter' );

@mkdir( WP_CONTENT_DIR, 0755, true );
remove_at_the_end( WP_CONTENT_DIR );

require_once __DIR__ . '/../includes/settings.php';
require_once __DIR__ . '/../includes/query-handler.php';

/**
 * Local stand-in for helpers.php: the tests drive the filters directly.
 */
function jpkcom_postfilter_get_active_filters(): array {
	return $GLOBALS['__active_filters'] ?? [];
}

function jpkcom_postfilter_is_filter_request(): bool {
	return ! empty( $GLOBALS['__active_filters'] );
}

require_once __DIR__ . '/../includes/url-policy.php';
require_once __DIR__ . '/../includes/url-routing.php';
require_once __DIR__ . '/../includes/canonical-target.php';
require_once __DIR__ . '/../includes/crawl-guard.php';

// ---------------------------------------------------------------------------
section( 'Settings directory containment (the check used to be a tautology)' );

$base = WP_CONTENT_DIR;

chk( 'the configured settings dir is accepted', jpkcom_postfilter_path_is_inside( JPKCOM_POSTFILTER_SETTINGS_DIR, $base ) );
chk( 'a nested path that does not exist yet is accepted', jpkcom_postfilter_path_is_inside( $base . '/a/b/c', $base ) );
chk( 'a sibling directory is rejected', ! jpkcom_postfilter_path_is_inside( dirname( $base ) . '/somewhere-else', $base ) );
chk( 'an absolute outside path is rejected', ! jpkcom_postfilter_path_is_inside( '/etc/cron.d', $base ) );
chk( 'a traversal out of the base is rejected', ! jpkcom_postfilter_path_is_inside( $base . '/../../etc', $base ) );
chk( 'an empty path is rejected', ! jpkcom_postfilter_path_is_inside( '', $base ) );

// ---------------------------------------------------------------------------
section( 'WP_Query passthrough is typed, not verbatim' );

$args = jpkcom_postfilter_build_query_args( [
	'post_type'  => 'post',
	'meta_query' => [ [ 'key' => 'x', 'value' => 'y' ] ],
] );
chk( 'meta_query is not forwarded', ! isset( $args['meta_query'] ) );

$args = jpkcom_postfilter_build_query_args( [ 'post_type' => 'post', 's' => '<script>alert(1)</script>' ] );
chk( 's is sanitised', isset( $args['s'] ) && ! str_contains( $args['s'], '<script' ), $args['s'] ?? '(absent)' );

$args = jpkcom_postfilter_build_query_args( [ 'post_type' => 'post', 'author' => '3,abc,-7,9' ] );
chk( 'author is coerced to a list of positive ints', ( $args['author__in'] ?? [] ) === [ 3, 7, 9 ], json_encode( $args['author__in'] ?? null ) );

$args = jpkcom_postfilter_build_query_args( [ 'post_type' => 'post', 'year' => '2024abc', 'monthnum' => '-3' ] );
chk( 'year is coerced to an int', ( $args['year'] ?? null ) === 2024, var_export( $args['year'] ?? null, true ) );
chk( 'negative monthnum is dropped', ! isset( $args['monthnum'] ) || $args['monthnum'] > 0 );

$args = jpkcom_postfilter_build_query_args( [ 'post_type' => 'post', 'meta_value' => 'orphan' ] );
chk( 'meta_value without meta_key is dropped', ! isset( $args['meta_value'] ) );

$args = jpkcom_postfilter_build_query_args( [ 'post_type' => 'post', 'meta_key' => 'colour', 'meta_value' => 'blue' ] );
chk( 'meta_key + meta_value survive together', 'colour' === ( $args['meta_key'] ?? '' ) && 'blue' === ( $args['meta_value'] ?? '' ) );

// ---------------------------------------------------------------------------
section( 'Filter URLs with unknown term slugs are noindex (1.5.0: and nofollow)' );

$GLOBALS['__taxonomies'] = [ 'category', 'post_tag' ];
$GLOBALS['__terms']      = [
	'category' => [ 'web-design', 'marketing' ],
	'post_tag' => [ 'seo' ],
];

/**
 * Run the registered wp_robots callbacks over a starting array.
 */
function robots_for( array $filters ): array {
	$GLOBALS['__active_filters'] = $filters;
	$robots                      = [ 'index' => true, 'follow' => true ];

	foreach ( $GLOBALS['__filters']['wp_robots'] ?? [] as $cb ) {
		$robots = $cb( $robots );
	}

	return $robots;
}

$r = robots_for( [ 'category' => [ 'web-design' ] ] );
chk( 'known slug stays indexable', empty( $r['noindex'] ) && ! empty( $r['index'] ) );

// 1.5.0: a page combining more terms than seo_index_max_terms (default 1)
// is a combination, not content - noindex. Before, it was indexable.
$r = robots_for( [ 'category' => [ 'web-design', 'marketing' ] ] );
chk( 'two known slugs are a combination and not indexable', ! empty( $r['noindex'] ) && ! empty( $r['nofollow'] ) );

$r = robots_for( [ 'category' => [ 'does-not-exist' ] ] );
chk( 'unknown slug becomes noindex', ! empty( $r['noindex'] ) && empty( $r['index'] ) );

$r = robots_for( [ 'category' => [ 'web-design', 'does-not-exist' ] ] );
chk( 'one unknown slug among known ones is enough', ! empty( $r['noindex'] ) );

// 1.5.0: until then this asserted `follow` - every link on such a page led
// one level deeper into the combinations.
$r = robots_for( [ 'category' => [ 'does-not-exist' ] ] );
chk( 'a noindex filter page is nofollow as well', ! empty( $r['nofollow'] ) && empty( $r['follow'] ) );

$r = robots_for( [ 'nonexistent_tax' => [ 'whatever' ] ] );
chk( 'unknown taxonomy becomes noindex', ! empty( $r['noindex'] ) );

$GLOBALS['__active_filters'] = [];
$r                          = robots_for( [] );
chk( 'non-filter request is untouched', empty( $r['noindex'] ) );

// ---------------------------------------------------------------------------
// 1.7.3: a stored filter group may lack keys (written past the sanitizer, e.g.
// direct SQL or an option written by another tool). Measured on WordPress
// 7.2-RC6: the Filter Groups page emitted "Undefined array key" for `slug` and
// `order`. Every read of these two keys from a group must carry a default.

$jpkpf_group_reads = [];
foreach ( [ 'includes', 'templates', 'debug-templates' ] as $jpkpf_dir ) {
	$jpkpf_it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/' . $jpkpf_dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $jpkpf_it as $jpkpf_file ) {
		if ( ! str_ends_with( $jpkpf_file->getPathname(), '.php' ) ) {
			continue;
		}
		foreach ( file( $jpkpf_file->getPathname() ) as $jpkpf_no => $jpkpf_line ) {
			// $group / $g / $a / $b are the group arrays; a read must be followed by ?? or sit in isset().
			if ( preg_match_all( '/\$(?:group|g)\[\s*\'(slug|order)\'\s*\](?!\s*\?\?)/', $jpkpf_line, $jpkpf_m, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $jpkpf_m[0] as $jpkpf_hit ) {
					$jpkpf_before = substr( $jpkpf_line, 0, (int) $jpkpf_hit[1] );
					if ( preg_match( '/isset\(\s*$/', $jpkpf_before ) || str_contains( $jpkpf_line, '=> sanitize_key( (string) ( $group' ) ) {
						continue;
					}
					$jpkpf_group_reads[] = basename( $jpkpf_file->getPathname() ) . ':' . ( $jpkpf_no + 1 );
				}
			}
		}
	}
}
chk( 'every read of a group\'s slug / order has a default (1.7.3)', [] === $jpkpf_group_reads, implode( ', ', $jpkpf_group_reads ) );

exit( summary() );
