<?php
/**
 * Several requests at once right after the update (1.8.0).
 *
 * On a busy site the first requests after an update overlap. Every request
 * loads the options once at its start, and core's update_option() leaves that
 * copy alone when the database reports no changed row - which is what happens
 * when another request has just written the same value. The next update step
 * then read the old value from the copy and wrote it back: settings flipped,
 * filter bars disappeared, or every filter URL answered with a 404.
 *
 * Two or three requests run here in turns, each with its own option cache, on
 * one database. They are switched before every database access: at each single
 * point of one request, at each pair of points, and at random. Whatever the
 * order, the site must end up as after an undisturbed update.
 *
 *     php tests/test-parallel-update.php
 *
 * @package JPKCom_Post_Filter
 * @since 1.8.0
 */

declare(strict_types=1);

// The options of the bootstrap know no cache, so get_option() is defined here.
$bootstrap = (string) file_get_contents( __DIR__ . '/bootstrap.php' );
$bootstrap = preg_replace( '/^(<\?php|declare.*|function (get_option|wp_load_alloptions|add_action|get_current_blog_id)\b.*)$/m', '', $bootstrap );
eval( $bootstrap );

define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/jpkpf-parallel-' . getmypid() );
define( 'JPKCOM_POSTFILTER_SETTINGS_DIR', WP_CONTENT_DIR . '/.ht.jpkcom-post-filter-settings' );
define( 'JPKCOM_POSTFILTER_CACHE_ENABLED', true );
define( 'JPKCOM_POSTFILTER_URL_ENDPOINT', 'filter' );
define( 'JPKCOM_POSTFILTER_DEBUG', false );
define( 'JPKCOM_POSTFILTER_VERSION', '1.8.0' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MB_IN_BYTES', 1048576 );
define( 'DB_NAME', 'test' );
mkdir( JPKCOM_POSTFILTER_SETTINGS_DIR, 0755, true );
remove_at_the_end( WP_CONTENT_DIR );

// --- one database, one option cache per request --------------------------------------------

$GLOBALS['__db']    = [];   // option_name => serialized value, all autoloaded
$GLOBALS['__locks'] = [];
$GLOBALS['__asleep'] = []; // request => lock it waits for
$GLOBALS['__req']   = null; // the request that is running

/** What belongs to a request, not to the site. */
const PER_REQUEST = [ '__cache', 'wp_rewrite', '_jpkpf_caught_up', '_jpkpf_settings_memo_gen', 'jpkcom_postfilter_routes_now', '__wp_loaded', '__flush' ];

/** A database access: here another request may come first. */
function db( callable $access ): mixed {
	if ( Fiber::getCurrent() !== null ) {
		Fiber::suspend();
	}
	return $access();
}
function wp_cache_get( $k, $g = '' ) { return $GLOBALS['__cache'][ $k ] ?? false; }
function wp_cache_set( $k, $v, $g = '' ) { $GLOBALS['__cache'][ $k ] = $v; return true; }
function wp_cache_delete( $k, $g = '' ) { unset( $GLOBALS['__cache'][ $k ] ); return true; }
function wp_load_alloptions( $force = false ) {
	if ( ! isset( $GLOBALS['__cache']['alloptions'] ) ) {
		$all = db( static fn() => $GLOBALS['__db'] );
		$GLOBALS['__cache']['alloptions'] = $all;
	}
	return $GLOBALS['__cache']['alloptions'];
}
function get_option( $k, $d = false ) {
	$all = wp_load_alloptions();
	if ( isset( $all[ $k ] ) ) {
		return unserialize( $all[ $k ] );
	}
	if ( isset( $GLOBALS['__cache']['notoptions'][ $k ] ) ) {
		return $d;
	}
	if ( ! isset( $GLOBALS['__cache'][ $k ] ) ) {
		$row = db( static fn() => $GLOBALS['__db'][ $k ] ?? null );
		if ( $row === null ) {
			$GLOBALS['__cache']['notoptions'][ $k ] = true;
			return $d;
		}
		$GLOBALS['__cache'][ $k ] = $row;
	}
	return unserialize( $GLOBALS['__cache'][ $k ] );
}
/** As core's: nothing in the cache changes when the database had the value already. */
function update_option( $k, $v, $autoload = null ) {
	$old = get_option( $k );
	if ( $old === $v ) {
		return false;
	}
	$changed = db( static function () use ( $k, $v ): bool {
		$changed = ( $GLOBALS['__db'][ $k ] ?? null ) !== serialize( $v );
		$GLOBALS['__db'][ $k ] = serialize( $v );
		return $changed;
	} );
	if ( ! $changed ) {
		return false;
	}
	unset( $GLOBALS['__cache']['notoptions'][ $k ], $GLOBALS['__cache'][ $k ] );
	wp_load_alloptions();
	$GLOBALS['__cache']['alloptions'][ $k ] = serialize( $v );
	do_action( 'update_option_' . $k, $old, $v );
	return true;
}
function delete_option( $k ) { db( static function () use ( $k ) { unset( $GLOBALS['__db'][ $k ] ); } ); unset( $GLOBALS['__cache']['alloptions'][ $k ] ); return true; }
$GLOBALS['wpdb'] = new class() {
	public string $options = 'wp_options';
	public string $posts = 'wp_posts';
	public string $postmeta = 'wp_postmeta';
	public function suppress_errors( $s = true ) { return false; }
	public function esc_like( $s ) { return $s; }
	public function prepare( $q, ...$a ) { return $a === [] ? $q : $q . '|' . implode( '|', $a ); }
	public function get_results( $q ) { return db( static fn() => [] ); }
	public function get_var( $q ) {
		$me = $GLOBALS['__req'];
		if ( str_contains( $q, 'GET_LOCK' ) ) {
			[ , $name, $wait ] = explode( '|', $q );
			do {
				$free = db( static function () use ( $name, $me ): bool {
					$free = ( $GLOBALS['__locks'][ $name ] ?? $me ) === $me;
					if ( $free ) {
						$GLOBALS['__locks'][ $name ] = $me;
					}
					return $free;
				} );
				// Asleep until the lock is released: run() leaves it out.
				$GLOBALS['__asleep'][ $me ] = $free ? null : $name;
			} while ( ! $free && $wait > 0 );
			unset( $GLOBALS['__asleep'][ $me ] );
			return $free ? '1' : '0';
		}
		if ( str_contains( $q, 'RELEASE_LOCK' ) ) {
			unset( $GLOBALS['__locks'][ explode( '|', $q )[1] ] );
			return '1';
		}
		return db( static fn() => null );   // no posts, no meta
	}
};

// --- the rest of WordPress ------------------------------------------------------------------

$GLOBALS['__hooks'] = [];
function add_action( $tag, $cb, $p = 10, $a = 1 ) {
	if ( $GLOBALS['__req'] !== null ) {
		$GLOBALS['__wp_loaded'][ is_string( $cb ) ? $cb : spl_object_id( $cb ) ] = $cb;
		return;
	}
	$GLOBALS['__hooks'][ $tag ][ $p ][] = $cb;
}
function do_action( $tag, ...$args ) {
	$by_priority = $GLOBALS['__hooks'][ $tag ] ?? [];
	ksort( $by_priority );
	foreach ( $by_priority as $callbacks ) {
		foreach ( $callbacks as $cb ) {
			$cb( ...array_slice( $args, 0, ( new ReflectionFunction( $cb ) )->getNumberOfParameters() ) );
		}
	}
}
function get_current_blog_id() { return 1; }
function is_multisite() { return false; }
function is_admin() { return false; }
function wp_doing_ajax() { return false; }
function wp_installing() { return false; }
function has_filter( ...$a ) { return false; }
function home_url( $p = '' ) { return 'https://site.example' . $p; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function get_post_types( $args = [], $o = 'names' ) { return []; }
function get_post_type_object( $n ) { return null; }
function get_stylesheet_directory() { return WP_CONTENT_DIR . '/theme'; }
function get_template_directory() { return WP_CONTENT_DIR . '/theme'; }
function flush_rewrite_rules( $hard = true ) { $GLOBALS['__flush'] = true; }
function wp_set_option_autoload_values( $o ) { return []; }

$root = dirname( __DIR__ );
foreach ( [ 'settings', 'settings-migration', 'internal-types', 'rewrite-lifecycle' ] as $f ) {
	if ( is_file( "{$root}/includes/{$f}.php" ) ) {
		require_once "{$root}/includes/{$f}.php";
	}
}
// The main file needs a whole WordPress; its version change runs at init 99.
preg_match( '/^function jpkcom_postfilter_maybe_flush_rewrites\(\): void \{.*?^\}/ms', (string) file_get_contents( $root . '/jpkcom-post-filter.php' ), $m );
eval( $m[0] );
add_action( 'init', 'jpkcom_postfilter_maybe_flush_rewrites', 99 );
// The routes, as includes/url-routing.php registers them.
add_action( 'init', static function (): void {
	$GLOBALS['wp_rewrite']->extra_rules_top[ '^blog/' . jpkcom_postfilter_settings_get( 'general', 'url_endpoint', 'filter' ) . '/' ] = 'index.php?jpkcom_filter_path=$1';
}, 10 );

/** One request up to the end of wp_loaded. */
function request(): void {
	$GLOBALS['wp_rewrite'] = (object) [ 'extra_rules_top' => [], 'rules' => null ];
	do_action( 'init' );
	if ( $GLOBALS['__flush'] ?? false ) {
		$GLOBALS['wp_rewrite']->rules = $GLOBALS['wp_rewrite']->extra_rules_top;
		update_option( 'rewrite_rules', $GLOBALS['wp_rewrite']->rules );
	}
	foreach ( $GLOBALS['__wp_loaded'] ?? [] as $cb ) {
		$cb();
	}
	$GLOBALS['__ends'][] = [
		'bars'   => (array) jpkcom_postfilter_settings_get( 'general', 'auto_inject', [] ),
		'routes' => array_keys( (array) get_option( 'rewrite_rules' ) ),
		'limit'  => jpkcom_postfilter_settings_get( 'general', 'max_filters_per_group', 2 ),
	];
}

/**
 * Run requests; $next names the one to go on with, by index, until it needs
 * the database again.
 *
 * @return int Number of turns.
 */
function run( int $count, callable $next ): int {
	$GLOBALS['__ends'] = [];
	$fibers            = [];
	$own               = [];
	for ( $i = 0; $i < $count; $i++ ) {
		$fibers[ $i ] = new Fiber( 'request' );
		$own[ $i ]    = [ '_jpkpf_settings_memo_gen' => ( ++$GLOBALS['__serial'] ) * 100000 ];
	}
	for ( $turn = 0; $turn < 20000; $turn++ ) {
		$alive = array_keys( array_filter( $fibers, static fn( $f ) => ! $f->isTerminated() ) );
		if ( $alive === [] ) {
			return $turn;
		}
		$alive = array_values( array_filter( $alive, static fn( $i ) => ! isset( $GLOBALS['__locks'][ $GLOBALS['__asleep'][ $i ] ?? '' ] ) ) );
		$i     = $next( $turn, $alive );
		$i = in_array( $i, $alive, true ) ? $i : $alive[0];
		foreach ( PER_REQUEST as $name ) {
			unset( $GLOBALS[ $name ] );
			if ( isset( $own[ $i ][ $name ] ) ) {
				$GLOBALS[ $name ] = $own[ $i ][ $name ];
			}
		}
		$GLOBALS['__req'] = $i;
		$fibers[ $i ]->isStarted() ? $fibers[ $i ]->resume() : $fibers[ $i ]->start();
		$GLOBALS['__req'] = null;
		$own[ $i ]        = array_intersect_key( $GLOBALS, array_flip( PER_REQUEST ) );
	}
	throw new RuntimeException( 'the requests wait for each other' );
}
$GLOBALS['__serial'] = 0;

// --- the site -----------------------------------------------------------------------------------

$groups   = static fn( array ...$g ): array => [ 'groups' => $g ];
$category = [ 'taxonomy' => 'category', 'enabled' => true, 'post_types' => [] ];
$tag      = [ 'taxonomy' => 'post_tag', 'enabled' => true, 'post_types' => [ 'event' ] ];
$FILE     = [
	'general'       => [ 'enabled_post_types' => [ 'post', 'job' ], 'auto_inject' => [ 'post' ], 'url_endpoint' => 'filter' ],
	'filter_groups' => $groups( $category, $tag ),
];
$DATABASE = [
	'general'       => [ 'enabled_post_types' => [ 'post', 'book' ], 'auto_inject' => [ 'job' ], 'url_endpoint' => 'auswahl' ],
	'filter_groups' => $groups( $category ),
];
foreach ( $FILE as $group => $value ) {
	file_put_contents( JPKCOM_POSTFILTER_SETTINGS_DIR . "/{$group}.php", "<?php\n/** JPKCom Post Filter - Settings Cache: {$group} */\nreturn " . var_export( $value, true ) . ";\n" );
}
$fill = static function ( array $database, string $version = '1.7.3', array $general = [] ): void {
	$GLOBALS['__locks'] = [];
	$GLOBALS['__db']    = array_map( 'serialize', [
		'jpkcom_postfilter_general'         => $general + $database['general'],
		'jpkcom_postfilter_filter_groups'   => $database['filter_groups'],
		'jpkcom_postfilter_rewrite_version' => $version,
		'jpkcom_postfilter_flush_rewrite'   => '0',
		'rewrite_rules'                     => [ '^blog/filter/' => 'index.php?jpkcom_filter_path=$1' ],
	] );
};
/** What the site ended with; also after one more, quiet request. */
$result = static function (): array {
	$ends = $GLOBALS['__ends'];
	run( 1, static fn() => 0 );
	$db      = array_map( 'unserialize', $GLOBALS['__db'] );
	$general = $db['jpkcom_postfilter_general'];
	$bars    = $general['auto_inject'];
	sort( $bars );
	return [
		'endpoint'  => $general['url_endpoint'],
		'types'     => implode( ',', $general['enabled_post_types'] ),
		'per group' => $general['max_filters_per_group'] ?? '-',
		'bars'      => implode( ',', $bars ),
		'groups'    => count( $db['jpkcom_postfilter_filter_groups']['groups'] ),
		'kept'      => implode( ',', array_map( static fn( $v ) => $v['database']['url_endpoint'] ?? count( $v['database']['groups'] ?? [] ), $db['jpkcom_postfilter_settings_conflict'] ?? [] ) ),
		'rules'     => implode( ' ', array_keys( $db['rewrite_rules'] ) ),
		'flag'      => $db['jpkcom_postfilter_flush_rewrite'],
		'version'   => $db['jpkcom_postfilter_rewrite_version'],
		// What the visitors of the parallel requests got.
		'answers'   => implode( ' | ', array_unique( array_map( static function ( $end ): string {
			sort( $end['bars'] );
			return implode( ',', $end['bars'] ) . ' ' . implode( ' ', $end['routes'] ) . ' ' . $end['limit'];
		}, $ends ) ) ),
	];
};

/** Try every order of a scenario; returns [ orders tried, first difference ]. */
$all_orders = static function ( callable $site ) use ( $result ): array {
	$site();
	$turns  = run( 1, static fn() => 0 );
	$wanted = $result();
	$tried  = 0;
	$wrong  = [];
	$check  = static function ( string $order, int $count, callable $next ) use ( $site, $result, $wanted, &$tried, &$wrong ): void {
		$site();
		run( $count, $next );
		$got = $result();
		$tried++;
		if ( $got !== $wanted ) {
			$wrong[] = $order . ': ' . json_encode( array_diff_assoc( $got, $wanted ), JSON_UNESCAPED_SLASHES );
		}
	};

	// The second request comes to a halt at each point, the first runs through.
	for ( $k = 0; $k <= $turns; $k++ ) {
		$check( "halt at {$k}", 2, static fn( int $turn ): int => $turn < $k ? 1 : 0 );
	}
	// Both come to a halt.
	for ( $k = 0; $k <= $turns; $k += 2 ) {
		for ( $j = 1; $j <= $turns; $j += 3 ) {
			$check( "halt at {$k} and {$j}", 2, static fn( int $turn ): int => $turn < $k || $turn >= $k + $j ? 1 : 0 );
		}
	}
	mt_srand( 18 );
	for ( $i = 0; $i < 300; $i++ ) {
		$check( "random {$i}", 3, static fn( int $turn, array $alive ): int => $alive[ mt_rand( 0, count( $alive ) - 1 ) ] );
	}

	return [ $tried, $wrong, $wanted ];
};
$report = static fn( array $wrong ): string => count( $wrong ) . ' wrong, e.g. ' . implode( ' ;; ', array_slice( $wrong, 0, 2 ) );

// ---------------------------------------------------------------------------
section( 'When the update steps run' );

$fill( $DATABASE );
$seen  = [];
$probe = static function ( string $when ) use ( &$seen ): Closure {
	return static function () use ( $when, &$seen ): void {
		$db            = array_map( 'unserialize', $GLOBALS['__db'] );
		$seen[ $when ] = [ isset( $db['jpkcom_postfilter_settings_migrated'] ), isset( $db['jpkcom_postfilter_auto_inject_migrated'] ), $db['jpkcom_postfilter_rewrite_version'] ];
	};
};
$hooks = $GLOBALS['__hooks'];
add_action( 'init', $probe( 'before' ), 97 );
$GLOBALS['__hooks']['init'][99] = array_merge( [ $probe( 'after' ) ], $GLOBALS['__hooks']['init'][99] );
run( 1, static fn() => 0 );
$GLOBALS['__hooks'] = $hooks;
chk( 'after everything is registered on init, and before the version change',
	$seen === [ 'before' => [ false, false, '1.7.3' ], 'after' => [ true, true, '1.7.3' ] ], json_encode( $seen ) );

section( 'Settings file and database differ' );

[ $tried, $wrong, $wanted ] = $all_orders( static fn() => $fill( $DATABASE ) );
chk( 'undisturbed: the values of the file, bars on all archives that had one, the database values kept',
	array_slice( $wanted, 0, 7 ) === [ 'endpoint' => 'filter', 'types' => 'post,job', 'per group' => '-', 'bars' => 'event,job,post', 'groups' => 2, 'kept' => 'auswahl,1', 'rules' => '^blog/filter/' ], json_encode( $wanted ) );
chk( "{$tried} orders of parallel requests: the same", $wrong === [], $report( $wrong ) );

section( 'The same from a version before 1.6.0, which gets its limit pinned' );

[ $tried, $wrong, $wanted ] = $all_orders( static fn() => $fill( $DATABASE, '1.5.0' ) );
chk( 'undisturbed: three terms per group', $wanted['per group'] === 3 && $wanted['bars'] === 'event,job,post', json_encode( $wanted ) );
chk( "{$tried} orders of parallel requests: the same", $wrong === [], $report( $wrong ) );

section( 'File and database agree' );

[ $tried, $wrong, $wanted ] = $all_orders( static fn() => $fill( $FILE ) );
chk( 'undisturbed: nothing to decide', $wanted['kept'] === '' && $wanted['bars'] === 'event,job,post', json_encode( $wanted ) );
chk( "{$tried} orders of parallel requests: the same", $wrong === [], $report( $wrong ) );

// ---------------------------------------------------------------------------
section( 'A save while the rewrite rules are being rebuilt' );

// Request 1 has read the flag as set, request 0 resets it first. Request 1
// then saves the settings, as options.php does after wp_loaded.
$lost = [];
for ( $k = 0; $k < 40; $k++ ) {
	$fill( $FILE, '1.8.0' );
	$GLOBALS['__db'] = [ 'jpkcom_postfilter_flush_rewrite' => serialize( '1' ), 'jpkcom_postfilter_auto_inject_migrated' => serialize( '1' ), 'jpkcom_postfilter_settings_migrated' => serialize( 'done' ),
		'jpkcom_postfilter_list_scan' => serialize( [ 'step' => 'done' ] ) ] + $GLOBALS['__db'];
	$GLOBALS['__hooks']['save'][10] = [ static function (): void {
		update_option( 'jpkcom_postfilter_general', [ 'url_endpoint' => 'neu' ] + get_option( 'jpkcom_postfilter_general' ) );
	} ];
	run( 2, static function ( int $turn, array $alive ) use ( $k ): int {
		return $turn < $k ? 1 : 0;
	} );
	// The saving request goes on where it ended: with its own option cache.
	$GLOBALS['__cache'] = $GLOBALS['__cache'] ?? [];
	do_action( 'save' );
	run( 1, static fn() => 0 );
	$rules = array_keys( unserialize( $GLOBALS['__db']['rewrite_rules'] ) );
	if ( $rules !== [ '^blog/neu/' ] ) {
		$lost[] = $k;
	}
}
chk( 'the changed endpoint gets its rules', $lost === [], 'lost when halted at ' . implode( ',', $lost ) );

exit( summary() );
