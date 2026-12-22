<?php
/**
 * Auto-Inject counts per post type (1.8.0).
 *
 * Until 1.7.3 the list of ticked post types was only asked whether it is
 * empty. Two things to prove: a ticked type no longer switches the filter bar
 * on for the others, and no archive of an updated site loses its bar.
 *
 *     php tests/test-auto-inject.php
 *
 * @package JPKCom_Post_Filter
 * @since 1.8.0
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

define( 'JPKCOM_POSTFILTER_CACHE_ENABLED', false );
define( 'JPKCOM_POSTFILTER_URL_ENDPOINT', 'filter' );
define( 'JPKCOM_POSTFILTER_DEBUG', false );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/jpkpf-inject-' . getmypid() );
define( 'JPKCOM_POSTFILTER_SETTINGS_DIR', WP_CONTENT_DIR . '/x' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'JPKCOM_POSTFILTER_VERSION', '1.8.0' );

// --- WordPress stand-ins ------------------------------------------------------------------

class WP_Post_Type { public function __construct( public string $name ) {} }
class WP_Query {
	public function __construct( private string $type ) {}
	public function is_main_query() { return true; }
	public function is_feed() { return false; }
	public function is_home() { return $this->type === 'post'; }
	public function is_post_type_archive() { return $this->type !== 'post'; }
	public function get( $k, $d = '' ) { return ''; }
}
function is_admin() { return false; }
function get_queried_object() { return new WP_Post_Type( $GLOBALS['__archive'] ); }
function jpkcom_postfilter_is_filter_request() { return false; }
function is_multisite() { return false; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_cache_get( $k, $g = '' ) { return false; }
function wp_cache_delete( ...$a ) { return true; }
function has_filter( $t, $cb = false ) { return false; }
function esc_url_raw( $u ) { return (string) $u; }
function current_user_can( $c ) { return true; }
function check_admin_referer( $a ) { return 1; }
function add_settings_error( ...$a ) {}
class Rendering_Starts extends Exception {}
function settings_errors( ...$a ) { throw new Rendering_Starts(); }
function __( $s, $d = '' ) { return $s; }
function esc_html__( $s, $d = '' ) { return $s; }
function esc_html_e( $s, $d = '' ) { echo $s; }
function esc_html( $s ) { return (string) $s; }
function esc_attr( $s ) { return (string) $s; }
function checked( $a, $b = true ) { echo $a === $b ? ' checked' : ''; }
function delete_option( $k ) { unset( $GLOBALS['__options'][ $k ] ); return true; }
function jpkcom_postfilter_cache_flush_group(): void {}
function do_action( ...$a ) {}
function update_option( $k, $v, $autoload = null ) {
	$GLOBALS['__writes'][]      = $k;
	$GLOBALS['__options'][ $k ] = $v;
	jpkcom_postfilter_settings_memo_reset();
	return true;
}
const TYPES = [ 'post', 'page', 'job', 'event', 'book' ];
function get_post_types( $args = [], $output = 'names' ) {
	$names = array_combine( TYPES, TYPES );
	return $output === 'names' ? $names : array_map( static fn( $n ) => (object) [ 'name' => $n, 'labels' => (object) [ 'singular_name' => $n ] ], $names );
}
function get_post_type_object( $n ) { return in_array( $n, TYPES, true ) ? (object) [ 'name' => $n, 'labels' => (object) [ 'singular_name' => $n ] ] : null; }

foreach ( [ 'settings', 'settings-migration', 'internal-types', 'url-policy', 'taxonomies', 'url-routing', 'filter-injection', 'admin-pages' ] as $f ) {
	require_once __DIR__ . '/../includes/' . $f . '.php';
}

/** On which archives the filter bar is. */
function bars(): array {
	$out = [];
	foreach ( TYPES as $type ) {
		$GLOBALS['__archive'] = $type;
		if ( jpkcom_postfilter_should_auto_inject( new WP_Query( $type ) ) ) {
			$out[] = $type;
		}
	}
	return $out;
}
/** On which it was with 1.7.3. */
function bars_173( array $general, array $groups ): array {
	if ( ! (bool) ( $general['auto_inject'] ?? true ) ) {
		return [];
	}
	$types = (array) ( $general['enabled_post_types'] ?? [ 'post' ] );
	foreach ( $groups as $group ) {
		if ( ( $group['enabled'] ?? true ) && is_array( $group['post_types'] ?? null ) ) {
			$types = array_merge( $types, $group['post_types'] );
		}
	}
	return array_values( array_intersect( TYPES, $types ) );
}
function site( ?array $general, ?array $groups, array $more = [] ): void {
	$GLOBALS['__options'] = $more;
	if ( $general !== null ) {
		$GLOBALS['__options']['jpkcom_postfilter_general'] = $general;
	}
	if ( $groups !== null ) {
		$GLOBALS['__options']['jpkcom_postfilter_filter_groups'] = [ 'groups' => $groups ];
	}
	$GLOBALS['__writes'] = [];
	jpkcom_postfilter_settings_memo_reset();
}
function migrate(): void {
	if ( function_exists( 'jpkcom_postfilter_migrate_auto_inject' ) ) {
		jpkcom_postfilter_migrate_auto_inject();
	}
	jpkcom_postfilter_settings_memo_reset();
}
$group = static fn( mixed $types, mixed $enabled = true ): array => [ 'slug' => 'g', 'taxonomy' => 'category', 'enabled' => $enabled, 'post_types' => $types, 'order' => 1 ];

// ---------------------------------------------------------------------------
section( 'A ticked post type counts for itself' );
$migrated = [ 'jpkcom_postfilter_auto_inject_migrated' => '1' ];
site( [ 'enabled_post_types' => [ 'post', 'job', 'event' ], 'auto_inject' => [ 'job' ] ], [ $group( [ 'book' ] ) ], $migrated );
chk( 'only the ticked one has the bar', bars() === [ 'job' ], implode( ',', bars() ) );
site( [ 'enabled_post_types' => [ 'post' ], 'auto_inject' => [ 'post', 'book' ] ], [ $group( [ 'book' ] ) ], $migrated );
chk( 'also a type only a filter group names', bars() === [ 'post', 'book' ], implode( ',', bars() ) );
site( [ 'enabled_post_types' => [ 'post' ], 'auto_inject' => [ 'post', 'job' ] ], [], $migrated );
chk( 'a ticked type that is not enabled any more has none', bars() === [ 'post' ], implode( ',', bars() ) );
site( [ 'enabled_post_types' => [ 'post', 'job' ], 'auto_inject' => [] ], [], $migrated );
chk( 'nothing ticked: none', bars() === [] );
site( null, null );
migrate();
chk( 'a new installation: the blog, and no settings row is written', bars() === [ 'post' ] && ! in_array( 'jpkcom_postfilter_general', $GLOBALS['__writes'], true ) );

// ---------------------------------------------------------------------------
section( 'The update moves no filter bar' );
$n     = 0;
$wrong = [];
foreach ( [ null, [], [ 'post' ], [ 'job' ], [ 'gone' ], [ 'post', 'job', 'event' ], true, false, 1, 0, '1', '' ] as $ticked ) {
	foreach ( [ null, [], [ 'post' ], [ 'job', 'event' ], [ 'post', 'page', 'job', 'event', 'book' ] ] as $enabled ) {
		foreach ( [ null, [], [ $group( [ 'book' ] ) ], [ $group( [ 'book' ], false ) ], [ $group( [] ), $group( [ 'page', 'job' ] ) ], [ $group( 'damaged' ) ] ] as $groups ) {
			$general = array_filter( [ 'auto_inject' => $ticked, 'enabled_post_types' => $enabled ], static fn( $v ) => $v !== null );
			site( $general, $groups );
			migrate();
			$n++;
			if ( bars() !== bars_173( $general, $groups ?? [] ) ) {
				$wrong[] = json_encode( [ $general, $groups ] ) . ' => ' . implode( ',', bars() );
			}
		}
	}
}
chk( "{$n} settings of 1.7.3: the same archives as before", $wrong === [], count( $wrong ) . ', e.g. ' . ( $wrong[0] ?? '' ) );

site( [ 'enabled_post_types' => [ 'post', 'job' ], 'auto_inject' => [ 'post' ], 'url_endpoint' => 'auswahl' ], [] );
migrate();
chk( 'the ticks now show what is the case', ( $GLOBALS['__options']['jpkcom_postfilter_general']['auto_inject'] ?? [] ) === [ 'post', 'job' ] );
chk( 'the other settings stay', $GLOBALS['__options']['jpkcom_postfilter_general']['url_endpoint'] === 'auswahl' );
$GLOBALS['__options']['jpkcom_postfilter_general']['auto_inject'] = [ 'post' ];   // the admin unticks job
migrate();
chk( 'once only: a type unticked afterwards stays off', bars() === [ 'post' ], implode( ',', bars() ) );

// ---------------------------------------------------------------------------
section( 'Back to 1.7.3 and forth again' );
// 1.7.3 shows the bar on every enabled type while one is ticked, and its form
// does not offer `book`, which only a filter group names: a save drops it.
site( [ 'enabled_post_types' => [ 'post', 'job' ], 'auto_inject' => [ 'post' ] ], [ $group( [ 'book' ] ) ],
	[ 'jpkcom_postfilter_auto_inject_migrated' => '1', 'jpkcom_postfilter_rewrite_version' => '1.7.3' ] );
migrate();
chk( 'the archives that had the bar with 1.7.3 keep it', bars() === [ 'post', 'job', 'book' ], implode( ',', bars() ) );
$GLOBALS['__options']['jpkcom_postfilter_general']['auto_inject'] = [ 'post' ];
migrate();
chk( 'a parallel request before the version marker is written does not start over', bars() === [ 'post' ], implode( ',', bars() ) );
// The first request died between the version change and the marker.
site( [ 'enabled_post_types' => [ 'post', 'job' ], 'auto_inject' => [ 'post' ] ], [],
	[ 'jpkcom_postfilter_settings_migrated' => 'done', 'jpkcom_postfilter_list_scan' => [ 'step' => 'done' ], 'jpkcom_postfilter_auto_inject_migrated' => '2', 'jpkcom_postfilter_rewrite_version' => '1.8.0' ] );
jpkcom_postfilter_run_update_steps();
chk( 'an interrupted version change is completed by the next request', get_option( 'jpkcom_postfilter_auto_inject_migrated' ) === '1' && bars() === [ 'post' ] );
// Saved in 1.7.3 while the notice about file and database was still open.
$in_use = [ 'enabled_post_types' => [ 'post' ], 'auto_inject' => [ 'post' ], 'url_endpoint' => 'filter' ];
foreach ( [ 'saved in 1.7.3: settled' => 'neu', 'not saved: still open' => 'filter' ] as $what => $endpoint ) {
	$unasked = [ 'active' => [ 'groups' => [ $group( [ 'post' ] ) ] ], 'database' => [ 'groups' => [] ] ];
	site( [ 'url_endpoint' => $endpoint ] + $in_use, $unasked['active']['groups'], [ 'jpkcom_postfilter_settings_migrated' => 'done', 'jpkcom_postfilter_auto_inject_migrated' => '1', 'jpkcom_postfilter_rewrite_version' => '1.7.3',
		'jpkcom_postfilter_settings_conflict' => [ 'general' => [ 'active' => $in_use, 'database' => [ 'url_endpoint' => 'auswahl' ] + $in_use ], 'filter_groups' => $unasked ] ] );
	migrate();
	chk( "the decision between file and database, General {$what}, Filter Groups still open", array_keys( jpkcom_postfilter_settings_conflict() ) === ( $endpoint === 'neu' ? [ 'filter_groups' ] : [ 'general', 'filter_groups' ] ), json_encode( array_keys( jpkcom_postfilter_settings_conflict() ) ) );
}
foreach ( [ '1.8.0', '1.9.0', '' ] as $version ) {
	site( [ 'enabled_post_types' => [ 'post', 'job' ], 'auto_inject' => [ 'post' ] ], [], [ 'jpkcom_postfilter_auto_inject_migrated' => '1', 'jpkcom_postfilter_rewrite_version' => $version ] );
	migrate();
	chk( 'coming from ' . ( $version ?: 'an unknown version' ) . ': the ticks stay', bars() === [ 'post' ], implode( ',', bars() ) );
}

// ---------------------------------------------------------------------------
section( 'While file and database differ (see test-settings-source.php)' );
$database = [ 'enabled_post_types' => [ 'post', 'event' ], 'auto_inject' => [ 'post' ] ];
$active   = [ 'enabled_post_types' => [ 'post', 'job' ], 'auto_inject' => [ 'post' ] ];
site( $active, [], [ 'jpkcom_postfilter_settings_migrated' => 'done', 'jpkcom_postfilter_settings_conflict' => [ 'general' => [ 'active' => $active, 'database' => $database ] ] ] );
migrate();
$active_bars = bars();
jpkcom_postfilter_settings_conflict_resolve( 'database' );
chk( 'the active settings', $active_bars === [ 'post', 'job' ], implode( ',', $active_bars ) );
chk( 'and the database ones, once chosen', bars() === [ 'post', 'event' ], implode( ',', bars() ) );

// ---------------------------------------------------------------------------
section( 'The settings form' );
$form = static function (): array {
	ob_start();
	jpkcom_postfilter_field_auto_inject();
	preg_match_all( '/value="([^"]+)"\s*(checked)?/', (string) ob_get_clean(), $m, PREG_SET_ORDER );
	return array_column( array_map( static fn( $x ) => [ $x[1], isset( $x[2] ) ], $m ), 1, 0 );
};
site( [ 'enabled_post_types' => [ 'post', 'job' ], 'auto_inject' => [ 'post', 'book' ] ], [ $group( [ 'book' ] ), $group( [ 'event' ], false ) ], $migrated );
chk( 'offers the enabled types and those a filter group names, ticked as stored', $form() === [ 'post' => true, 'job' => false, 'book' => true ], json_encode( $form() ) );
site( [ 'enabled_post_types' => [ 'post', 'job' ], 'auto_inject' => true ], [], $migrated );
chk( 'a single true (set by code) is shown as all', $form() === [ 'post' => true, 'job' => true ], json_encode( $form() ) );

// ---------------------------------------------------------------------------
section( 'Import' );
$import = static function ( array $data ): void {
	$file = tempnam( sys_get_temp_dir(), 'jpkpf-import-' );
	file_put_contents( $file, json_encode( $data ) );
	$_POST['jpkcom_postfilter_import']       = '1';
	$_FILES['jpkcom_postfilter_import_file'] = [ 'error' => UPLOAD_ERR_OK, 'size' => filesize( $file ), 'tmp_name' => $file ];
	try {
		jpkcom_postfilter_page_import_export();
	} catch ( Rendering_Starts $e ) {
		unset( $_POST['jpkcom_postfilter_import'] );
	}
	unlink( $file );
	jpkcom_postfilter_settings_memo_reset();
};
$old = [ 'general' => [ 'enabled_post_types' => [ 'post', 'job' ], 'auto_inject' => [ 'post' ] ], 'filter_groups' => [ 'groups' => [ $group( [ 'book' ] ) ] ] ];
site( null, null, $migrated );
$import( $old );
chk( 'a file of 1.7.3: the bars of the site it comes from', bars() === [ 'post', 'job', 'book' ], implode( ',', bars() ) );
site( null, null, $migrated );
$import( [ 'auto_inject_per_type' => true ] + $old );
chk( 'a file of 1.8.0: exactly the ticked ones', bars() === [ 'post' ], implode( ',', bars() ) );
site( null, null, $migrated );
$import( [ 'general' => [ 'url_endpoint' => 'auswahl' ] ] );
chk( 'a file without the two lists: their defaults, not "none"', bars() === [ 'post' ], implode( ',', bars() ) );

$allowed = static fn(): mixed => $GLOBALS['__options']['jpkcom_postfilter_listable_types'] ?? null;
site( null, null, $migrated + [ 'jpkcom_postfilter_listable_types' => [ 'team' ] ] );
$import( $old );
chk( 'a file of 1.7.3 leaves the internal post types in lists alone', $allowed() === [ 'team' ], json_encode( $allowed() ) );
$import( [ 'auto_inject_per_type' => true, 'listable_types' => [ 'faq', '<b>', [ 'x' ], 'faq' ] ] + $old );
chk( 'a file of 1.8.0 replaces them, cleaned', $allowed() === [ 'faq', 'b' ], json_encode( $allowed() ) );
$import( [ 'auto_inject_per_type' => true, 'listable_types' => [] ] + $old );
chk( 'also with none', $allowed() === [], json_encode( $allowed() ) );

exit( summary() );
