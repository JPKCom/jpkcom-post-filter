<?php
/**
 * The database is the only place for the settings (1.8.0).
 *
 * Until 1.7.3 a file per settings group was read before the database. After a
 * database import the site ran on, showed and saved back the old settings.
 * This covers the settings read, the takeover of sites whose file and
 * database already differ, the notice with its two decisions, the removal of
 * the files, and uninstall.php.
 *
 *     php tests/test-settings-source.php
 *
 * @package JPKCom_Post_Filter
 * @since 1.8.0
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/jpkpf-source-' . getmypid() );
define( 'JPKCOM_POSTFILTER_SETTINGS_DIR', WP_CONTENT_DIR . '/.ht.jpkcom-post-filter-settings' );
define( 'JPKCOM_POSTFILTER_CACHE_ENABLED', true );
define( 'JPKCOM_POSTFILTER_URL_ENDPOINT', 'filter' );
define( 'JPKCOM_POSTFILTER_DEBUG', false );
define( 'HOUR_IN_SECONDS', 3600 );
@mkdir( WP_CONTENT_DIR, 0755, true );

register_shutdown_function( static function (): void {
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( WP_CONTENT_DIR, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $f ) {
		$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() );
	}
	@rmdir( WP_CONTENT_DIR );
} );

// --- WordPress stand-ins ------------------------------------------------------------------

$GLOBALS['__blog'] = 1;
$GLOBALS['__home'] = 'https://neu.example';
function is_multisite() { return $GLOBALS['__multisite'] ?? false; }
function home_url( $path = '' ) { return $GLOBALS['__home'] . $path; }
function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
function wp_cache_get( $k, $g = '' ) { return false; }
function wp_cache_set( $k, $v, $g = '' ) { return true; }
function wp_cache_delete( $k, $g = '' ) { return true; }
function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
function esc_url_raw( $u ) { return (string) $u; }
function get_post_types( $args = [] ) { return [ 'post' => 'post', 'page' => 'page' ]; }
function jpkcom_postfilter_cache_flush_group(): void {}
function __( $s, $d = '' ) { return $s; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return (string) $s; }
function esc_html_e( $s, $d = '' ) { echo esc_html( $s ); }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function admin_url( $p = '' ) { return '/wp-admin/' . $p; }
function wp_nonce_field( $a ) { echo '<input name="_wpnonce" value="' . $a . '">'; }
function current_user_can( $c ) { return $GLOBALS['__can'] ?? true; }
function delete_transient( $k ) { $GLOBALS['__deleted_transients'][] = $k; return true; }
function has_filter( $tag, $cb = false ) { return in_array( $cb, $GLOBALS['__filters'][ $tag ] ?? [], true ) ? 10 : false; }
function remove_filter( $tag, $cb, $p = 10 ) {
	$GLOBALS['__filters'][ $tag ] = array_values( array_filter( $GLOBALS['__filters'][ $tag ] ?? [], static fn( $c ) => $c !== $cb ) );
	return true;
}
function do_action( $tag, ...$args ) {
	foreach ( $GLOBALS['__actions'][ $tag ] ?? [] as $cb ) {
		$n = ( new ReflectionFunction( $cb ) )->getNumberOfParameters();
		$cb( ...array_slice( $args, 0, $n ) );
	}
}
function update_option( $k, $v, $autoload = null ) {
	foreach ( $GLOBALS['__filters'][ 'sanitize_option_' . $k ] ?? [] as $cb ) {
		$v = $cb( $v );
	}
	$had = array_key_exists( $k, $GLOBALS['__options'] );
	if ( $had && $GLOBALS['__options'][ $k ] === $v ) {
		return false;
	}
	$GLOBALS['__options'][ $k ] = $v;
	$had ? do_action( 'update_option_' . $k, null, $v, $k ) : do_action( 'add_option_' . $k, $k, $v );
	return true;
}
function delete_option( $k ) {
	if ( ! array_key_exists( $k, $GLOBALS['__options'] ) ) {
		return false;
	}
	unset( $GLOBALS['__options'][ $k ] );
	do_action( 'delete_option_' . $k, $k );
	return true;
}
$GLOBALS['wpdb'] = new class() {
	public string $options = 'wp_options';
	public function esc_like( $s ) { return $s; }
	public function prepare( $q, ...$a ) { return $a[0]; }
	public function get_col( $like ) {
		return array_values( array_filter( array_keys( $GLOBALS['__options'] ), static fn( $k ) => str_starts_with( $k, rtrim( $like, '%' ) ) ) );
	}
};

// The base has no settings-migration.php; the checks then run against its settings.php.
foreach ( [ 'settings.php', 'settings-migration.php', 'url-policy.php' ] as $file ) {
	if ( is_file( __DIR__ . '/../includes/' . $file ) ) {
		require_once __DIR__ . '/../includes/' . $file;
	}
}

const DIR = JPKCOM_POSTFILTER_SETTINGS_DIR;

/** Write a settings file as 1.7.3 did. */
function old_file( string $group, array $value, string $dir = DIR ): void {
	@mkdir( $dir, 0755, true );
	file_put_contents( $dir . '/.htaccess', "# JPKCom Post Filter – Settings cache directory\nDeny from all\n" );
	file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
	file_put_contents( $dir . '/' . $group . '.php', "<?php\n/**\n * JPKCom Post Filter – Settings Cache: {$group}\n * Auto-generated on 2026-11-02 08:15:00\n */\n\nreturn " . var_export( $value, true ) . ";\n" );
}
/** A site that ran 1.7.3 with these rows and files. */
function site_173( array $rows, array $files ): void {
	foreach ( glob( DIR . '/{,.}[!.]*', GLOB_BRACE ) ?: [] as $f ) {
		is_file( $f ) && unlink( $f );
	}
	$GLOBALS['__options'] = [ 'jpkcom_postfilter_rewrite_version' => '1.7.3' ];
	foreach ( $rows as $group => $row ) {
		$GLOBALS['__options'][ 'jpkcom_postfilter_' . $group ] = $row;
	}
	foreach ( $files as $group => $file ) {
		old_file( $group, $file );
	}
	jpkcom_postfilter_settings_memo_reset();
}
function next_request(): void {
	jpkcom_postfilter_settings_memo_reset();
	if ( function_exists( 'jpkcom_postfilter_settings_migrate_files' ) ) {
		jpkcom_postfilter_settings_migrate_files();
	}
}
/** What the plugin runs with, in a new request. */
function runs_with( string $group = 'general' ): array {
	jpkcom_postfilter_settings_memo_reset();
	return jpkcom_postfilter_settings_get_group( $group );
}
function conflict(): mixed { return $GLOBALS['__options']['jpkcom_postfilter_settings_conflict'] ?? null; }
function notice(): string {
	if ( ! function_exists( 'jpkcom_postfilter_settings_conflict_notice' ) ) {
		return '';
	}
	ob_start();
	jpkcom_postfilter_settings_conflict_notice();
	return (string) ob_get_clean();
}
function resolve( string $use ): mixed {
	return function_exists( 'jpkcom_postfilter_settings_conflict_resolve' ) ? jpkcom_postfilter_settings_conflict_resolve( $use ) : null;
}

$A = [ 'url_endpoint' => 'filter', 'max_filters_per_group' => 2, 'settings_cache_path' => '/old/path', 'debug_mode' => false ];
$B = [ 'url_endpoint' => 'auswahl', 'max_filters_per_group' => 4, 'settings_cache_path' => '/other/path', 'debug_mode' => true ];

// ---------------------------------------------------------------------------
section( 'Once taken over, the database decides' );

site_173( [ 'general' => $A ], [ 'general' => $A ] );
next_request();
$GLOBALS['__options']['jpkcom_postfilter_general'] = $B;   // wp db import, search-replace, a restored backup: no hook
chk( 'a database import takes effect on the next request', ( runs_with()['url_endpoint'] ?? null ) === 'auswahl', json_encode( runs_with() ) );

old_file( 'general', $A );                                  // a copied wp-content, a file backup
chk( 'a settings file that turns up later is not read', ( runs_with()['url_endpoint'] ?? null ) === 'auswahl', json_encode( runs_with() ) );

jpkcom_postfilter_settings_save( 'general', [ 'url_endpoint' => 'neu' ] );
next_request();
chk( 'a save stores in the database and writes no file', ( runs_with()['url_endpoint'] ?? null ) === 'neu' && ( include DIR . '/general.php' ) === $A );

// ---------------------------------------------------------------------------
section( 'Update of a site whose file and database agree' );

site_173( [ 'general' => $A, 'filter_groups' => [ 'groups' => [] ] ], [ 'general' => array_reverse( $A, true ), 'filter_groups' => [ 'groups' => [] ] ] );
$rows = [ $GLOBALS['__options']['jpkcom_postfilter_general'], $GLOBALS['__options']['jpkcom_postfilter_filter_groups'] ];
next_request();
chk( 'no row is written, nothing to decide', $rows === [ $GLOBALS['__options']['jpkcom_postfilter_general'], $GLOBALS['__options']['jpkcom_postfilter_filter_groups'] ] && conflict() === null && notice() === '' );
chk( 'the files stay for requests that started before the takeover', is_file( DIR . '/general.php' ) );
$GLOBALS['__options']['jpkcom_postfilter_settings_migrated'] = (string) ( time() - 301 );
next_request();
clearstatcache();
chk( 'five minutes later files and directory are gone', ! file_exists( DIR ), implode( ' ', @scandir( DIR ) ?: [] ) );

site_173( [ 'general' => $A ], [ 'general' => [ 'debug_mode' => true, 'settings_cache_path' => '/x' ] + $A ] );
next_request();
chk( 'a difference only in keys nothing reads (path, debug mode) is none', conflict() === null );

// ---------------------------------------------------------------------------
section( 'Update of a site that already runs on a file differing from the database' );

site_173( [ 'general' => $B, 'layout' => [ 'filter_layout' => 'bar' ] ], [ 'general' => $A, 'layout' => [ 'filter_layout' => 'bar' ] ] );
chk( 'before the takeover, in the same request: still the running values (routes are registered from them)', ( runs_with()['url_endpoint'] ?? null ) === 'filter' );
next_request();
chk( 'after it: still the running values, now stored in the database',
	( runs_with()['url_endpoint'] ?? null ) === 'filter' && ( $GLOBALS['__options']['jpkcom_postfilter_general']['max_filters_per_group'] ?? null ) === 2,
	json_encode( $GLOBALS['__options']['jpkcom_postfilter_general'] ) );
chk( 'the replaced database values are kept, only for the group that differs',
	is_array( conflict() ) && array_keys( conflict() ) === [ 'general' ] && conflict()['general']['database'] === $B, json_encode( conflict() ) );
$n = notice();
chk( 'the notice names the differing settings with both values, and nothing that nobody reads',
	str_contains( $n, 'url_endpoint' ) && str_contains( $n, 'auswahl' ) && str_contains( $n, 'max_filters_per_group' ) && ! str_contains( $n, 'settings_cache_path' ) && ! str_contains( $n, 'debug_mode' ), $n );
$GLOBALS['__can'] = false;
chk( 'no notice for users who may not change the settings', notice() === '' && $n !== '' );
$GLOBALS['__can'] = true;

$kept = $GLOBALS['__options'];
chk( 'decision "database": its values are back, nothing left to decide',
	resolve( 'database' ) === true && ( runs_with()['url_endpoint'] ?? null ) === 'auswahl' && conflict() === null && notice() === '' );
$GLOBALS['__options'] = $kept;
chk( 'decision "in use": the running values stay, nothing left to decide',
	resolve( 'active' ) === true && ( runs_with()['url_endpoint'] ?? null ) === 'filter' && conflict() === null );
$GLOBALS['__options'] = $kept;
update_option( 'jpkcom_postfilter_general', [ 'url_endpoint' => 'drittes' ] );
chk( 'the admin saves the group meanwhile: the question is settled', is_array( $kept['jpkcom_postfilter_settings_conflict'] ?? null ) && conflict() === null );
$GLOBALS['__options'] = $kept;
update_option( 'jpkcom_postfilter_layout', [ 'filter_layout' => 'columns' ] );
chk( 'saving another group does not settle it', is_array( conflict() ) && isset( conflict()['general'] ) );

// The sanitizer must not touch the values (it drops post types registered late).
add_filter( 'sanitize_option_jpkcom_postfilter_general', 'jpkcom_postfilter_sanitize_general_settings' );
$late = [ 'enabled_post_types' => [ 'post', 'late_cpt' ] ] + $A;
site_173( [ 'general' => $B ], [ 'general' => $late ] );
next_request();
chk( 'the running values are stored as they are, without the form sanitizer',
	( $GLOBALS['__options']['jpkcom_postfilter_general']['enabled_post_types'] ?? null ) === [ 'post', 'late_cpt' ] && has_filter( 'sanitize_option_jpkcom_postfilter_general', 'jpkcom_postfilter_sanitize_general_settings' ) !== false,
	json_encode( $GLOBALS['__options']['jpkcom_postfilter_general'] ) );
remove_filter( 'sanitize_option_jpkcom_postfilter_general', 'jpkcom_postfilter_sanitize_general_settings' );

// The group has a file but no row.
site_173( [ 'filter_groups' => [ 'groups' => [] ] ], [ 'general' => $A ] );
next_request();
chk( 'a file without a row: the running values are stored', ( runs_with()['url_endpoint'] ?? null ) === 'filter' && isset( $GLOBALS['__options']['jpkcom_postfilter_general'] ) && isset( conflict()['general'] ) );
$ok = resolve( 'database' );
chk( 'decision "database" there: the defaults, which is what no row means', $ok === true && ( runs_with()['max_filters_per_group'] ?? null ) === 2 && conflict() === null );

// The file was switched off in 1.7.3.
site_173( [ 'general' => $B, 'cache' => [ 'settings_cache_enabled' => false ] ], [ 'general' => $A ] );
next_request();
chk( 'the file layer was switched off: the file was not in use, the database decides', ( runs_with()['url_endpoint'] ?? null ) === 'auswahl' && conflict() === null );

// Deleted without uninstall, installed again.
site_173( [], [ 'general' => $A ] );
unset( $GLOBALS['__options']['jpkcom_postfilter_rewrite_version'] );
next_request();
chk( 'fresh installation with left-over files: the files are ignored', runs_with() === [] && ! isset( $GLOBALS['__options']['jpkcom_postfilter_general'] ) && conflict() === null );

// A damaged file.
site_173( [ 'general' => $B ], [ 'general' => $A ] );
file_put_contents( DIR . '/general.php', "<?php\nreturn [ 'url_endpoint' => " );
next_request();
chk( 'a damaged file: the database decides', ( runs_with()['url_endpoint'] ?? null ) === 'auswahl' && conflict() === null );

// ---------------------------------------------------------------------------
section( 'A copied site after search-replace' );

$url  = static fn( string $host, array $over = [] ): array => $over + [ 'url_endpoint' => 'filter', 'endpoint_empty_action' => 'custom', 'endpoint_empty_redirect' => "https://{$host}/uebersicht/" ];
site_173( [ 'general' => $url( 'neu.example' ) ], [ 'general' => $url( 'alt.example' ) ] );
next_request();
chk( 'only the host differs and the database names this site: the database is right, no question',
	( runs_with()['endpoint_empty_redirect'] ?? null ) === 'https://neu.example/uebersicht/' && conflict() === null, json_encode( runs_with() ) );
site_173( [ 'general' => $url( 'alt.example' ) ], [ 'general' => $url( 'neu.example' ) ] );
next_request();
chk( 'the database names another host: a question, the running value stays', ( runs_with()['endpoint_empty_redirect'] ?? null ) === 'https://neu.example/uebersicht/' && isset( conflict()['general'] ) );
site_173( [ 'general' => $url( 'neu.example', [ 'url_endpoint' => 'auswahl' ] ) ], [ 'general' => $url( 'alt.example' ) ] );
next_request();
chk( 'more than the host differs: a question, the running values stay', ( runs_with()['url_endpoint'] ?? null ) === 'filter' && isset( conflict()['general'] ) );

// ---------------------------------------------------------------------------
section( 'Removing the files' );

$remove = static fn() => function_exists( 'jpkcom_postfilter_settings_remove_files' ) ? jpkcom_postfilter_settings_remove_files() : null;
site_173( [], [ 'general' => $A ] );
file_put_contents( DIR . '/general.php.tmp.a1b2', "<?php\n/**\n * JPKCom Post Filter – Sett" );   // the disk was full
file_put_contents( DIR . '/layout.php.tmp.c3d4', '' );
file_put_contents( DIR . '/notes.txt', 'not ours' );
$remove();
clearstatcache();
chk( 'only the plugin\'s own files go; with something else inside, directory and protection stay',
	! is_file( DIR . '/general.php' ) && glob( DIR . '/*.tmp.*' ) === [] && is_file( DIR . '/notes.txt' ) && is_file( DIR . '/.htaccess' ) );
unlink( DIR . '/notes.txt' );
$remove();
clearstatcache();
chk( 'the empty directory goes', ! file_exists( DIR ) );

// JPKCOM_POSTFILTER_SETTINGS_DIR may point to a directory others use as well.
site_173( [], [ 'general' => $A ] );
$foreign = [ 'cache.php' => "<?php\n// Page cache of the theme\nreturn [];\n", 'layout.php' => '', 'layout.php.tmp.bak' => 'notes', 'filter_groups.php' => "<?php return [ 'groups' => [] ];\n" ];
foreach ( $foreign as $name => $content ) {
	file_put_contents( DIR . '/' . $name, $content );
}
$remove();
clearstatcache();
$left = array_filter( $foreign, static fn( $content, $name ) => is_file( DIR . '/' . $name ) && file_get_contents( DIR . '/' . $name ) === $content, ARRAY_FILTER_USE_BOTH );
chk( 'files of others with the same names stay', $left === $foreign && ! is_file( DIR . '/general.php' ), 'left: ' . implode( ', ', array_keys( $left ) ) );
array_map( static fn( $name ) => @unlink( DIR . '/' . $name ), array_keys( $foreign ) );

$GLOBALS['__multisite'] = true;
old_file( 'general', $A, DIR . '/site-1' );
old_file( 'general', $A, DIR . '/site-2' );
file_put_contents( DIR . '/index.php', "<?php\n// Silence is golden.\n" );
$remove();
clearstatcache();
chk( 'multisite: a site removes its own directory, not the next one\'s', ! file_exists( DIR . '/site-1' ) && is_file( DIR . '/site-2/general.php' ) );
$GLOBALS['__multisite'] = false;
unlink( DIR . '/site-2/general.php' );
unlink( DIR . '/site-2/.htaccess' );
unlink( DIR . '/site-2/index.php' );
rmdir( DIR . '/site-2' );

// ---------------------------------------------------------------------------
section( 'Settings that lived on with the file' );

$defaults = jpkcom_postfilter_default_settings();
chk( 'no default for the file path or the file switch', ! isset( $defaults['general']['settings_cache_path'] ) && ! isset( $defaults['cache']['settings_cache_enabled'] ) );
$GLOBALS['__options'] = [];
chk( 'the sanitizers drop both (an export of an older version)',
	! isset( jpkcom_postfilter_sanitize_general_settings( $A )['settings_cache_path'] ) && ! isset( jpkcom_postfilter_sanitize_cache_settings( [ 'settings_cache_enabled' => '1' ] )['settings_cache_enabled'] ) );

// ---------------------------------------------------------------------------
section( 'Uninstall' );

site_173( [ 'general' => $A, 'filter_groups' => [ 'groups' => [] ], 'flush_rewrite' => '0', 'cache_generation' => 3, 'query_generation' => 'abc', 'auto_inject_migrated' => '1', 'server_rules_check' => [ 'x' ], 'listable_types' => [ 'team' ], 'list_scan' => [ 'step' => 'done' ], 'refused_lists' => [ 'x' ] ], [ 'general' => $A ] );
$GLOBALS['__options']['_transient_jpkpf_terms_category_1'] = [ 'x' ];
$GLOBALS['__options']['_transient_other']                  = [ 'y' ];
$GLOBALS['__deleted_transients'] = [];
define( 'WP_UNINSTALL_PLUGIN', 'jpkcom-post-filter/jpkcom-post-filter.php' );
$file = __DIR__ . '/../uninstall.php';
if ( is_file( $file ) ) {
	require $file;
}
clearstatcache();
chk( 'settings files and directory are gone', ! file_exists( DIR ) );
chk( 'the cached term lists are gone, other transients untouched', $GLOBALS['__deleted_transients'] === [ 'jpkpf_terms_category_1' ], json_encode( $GLOBALS['__deleted_transients'] ) );
chk( 'state options are gone, settings and version marker stay',
	array_values( array_filter( array_keys( $GLOBALS['__options'] ), static fn( $k ) => str_starts_with( $k, 'jpkcom_postfilter_' ) ) ) === [ 'jpkcom_postfilter_rewrite_version', 'jpkcom_postfilter_general', 'jpkcom_postfilter_filter_groups', 'jpkcom_postfilter_auto_inject_migrated', 'jpkcom_postfilter_listable_types', 'jpkcom_postfilter_list_scan' ],
	implode( ', ', array_keys( $GLOBALS['__options'] ) ) );

exit( summary() );
