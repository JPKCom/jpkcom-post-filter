<?php
/**
 * Lists of internal post types across the update to 1.8.0 (includes/internal-types.php).
 *
 * A site keeps the lists of testimonials or team members it shows, orders and
 * form entries stay closed, and an administrator is told about both. An
 * author can neither open a type nor bring one up for a decision with a draft.
 *
 *     php tests/test-internal-types.php
 *
 * The search runs against SQLite where PHP has it, with MySQL's functions as
 * stand-ins; the real database is covered by a lab run, see CLAUDE.md.
 *
 * @package JPKCom_Post_Filter
 * @since 1.8.0
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

if ( ! is_file( __DIR__ . '/../includes/internal-types.php' ) || ! extension_loaded( 'pdo_sqlite' ) ) {
	echo "  FAIL  includes/internal-types.php and pdo_sqlite are needed\n";
	exit( 1 );
}

define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/jpkpf-types-' . getmypid() );
define( 'JPKCOM_POSTFILTER_SETTINGS_DIR', WP_CONTENT_DIR . '/x' );
define( 'JPKCOM_POSTFILTER_CACHE_ENABLED', false );
define( 'JPKCOM_POSTFILTER_URL_ENDPOINT', 'filter' );
define( 'JPKCOM_POSTFILTER_DEBUG', false );
define( 'JPKCOM_POSTFILTER_VERSION', '1.8.0' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MB_IN_BYTES', 1048576 );
define( 'DB_NAME', 'test' );
define( 'THEME', WP_CONTENT_DIR . '/themes/t' );
mkdir( THEME . '/parts', 0755, true );
remove_at_the_end( WP_CONTENT_DIR );

// --- WordPress stand-ins ------------------------------------------------------------------

function __( $s, $d = '' ) { return $s; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return esc_html( $s ); }
function esc_url_raw( $s ) { return (string) $s; }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function esc_html_e( $s, $d = '' ) { echo esc_html( $s ); }
function checked( $a, $b = true ) { echo $a === $b ? ' checked' : ''; }
function admin_url( $p = '' ) { return '/wp-admin/' . $p; }
function wp_nonce_field( $a ) { echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $a ) . '">'; }
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function get_the_title( $id ) { return "Title <b>{$id}</b>"; }
function get_edit_post_link( $id, $c = '' ) { return "/wp-admin/post.php?post={$id}&action=edit"; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_cache_get( $k, $g = '' ) { return false; }
function wp_cache_delete( ...$a ) { return true; }
function has_filter( ...$a ) { return false; }
function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
function is_multisite() { return false; }
function wp_installing() { return false; }
function wp_doing_cron() { return false; }
function wp_doing_ajax() { return $GLOBALS['__page']['ajax'] ?? false; }
function did_action( $t ) { return $GLOBALS['__page']['wp'] ?? 1; }
function is_admin() { return $GLOBALS['__page']['admin'] ?? false; }
function is_preview() { return $GLOBALS['__page']['preview'] ?? false; }
function is_singular() { return isset( $GLOBALS['__page']['post'] ); }
function get_queried_object_id() { return $GLOBALS['__page']['post'] ?? 0; }
function get_post() { return (object) [ 'post_status' => $GLOBALS['__page']['status'] ?? 'publish' ]; }
function current_user_can( $c ) { return ( $GLOBALS['__admin'] ?? false ) || ( $c === 'edit_posts' && ( $GLOBALS['__page']['editor'] ?? false ) ); }
function get_stylesheet_directory() { return THEME; }
function get_template_directory() { return THEME; }
function register_setting( ...$a ) {}
class Ends extends Exception {}
function wp_die( $m = '', ...$a ) { throw new Ends( 'die' ); }
function check_admin_referer( $a ) { if ( ( $_POST['_wpnonce'] ?? '' ) !== $a ) { throw new Ends( 'nonce' ); } return 1; }
function wp_get_referer() { return '/wp-admin/index.php'; }
function wp_safe_redirect( $u ) { throw new Ends( $u ); }
function jpkcom_postfilter_missing_note( bool $m ): void { echo $m ? '[missing]' : ''; }
function jpkcom_postfilter_get_filter_groups_enabled(): array { return []; }

function update_option( $k, $v, $autoload = null ) {
	$old = $GLOBALS['__options'][ $k ] ?? null;
	if ( $old === $v ) {
		return false;
	}
	$GLOBALS['__writes'][]      = $k;
	$GLOBALS['__options'][ $k ] = $v;
	$tag                        = $old === null ? 'add_option_' . $k : 'update_option_' . $k;
	foreach ( $GLOBALS['__actions'][ $tag ] ?? [] as $cb ) {
		$old === null ? $cb( $k, $v ) : $cb( $old, $v );
	}
	return true;
}

/** As core builds it, for what the plugin asks. */
function get_post_type_capabilities( $args ) {
	$one  = $args->capability_type;
	$many = $one . 's';
	$cap  = [ 'edit_post' => "edit_{$one}", 'read_post' => "read_{$one}", 'delete_post' => "delete_{$one}", 'edit_posts' => "edit_{$many}", 'edit_others_posts' => "edit_others_{$many}",
		'delete_posts' => "delete_{$many}", 'publish_posts' => "publish_{$many}", 'read_private_posts' => "read_private_{$many}" ];
	if ( $args->map_meta_cap ) {
		$cap += [ 'read' => 'read', 'delete_private_posts' => "delete_private_{$many}", 'edit_private_posts' => "edit_private_{$many}" ];
	}
	$cap = array_merge( $cap, $args->capabilities );
	return (object) ( $cap + [ 'create_posts' => $cap['edit_posts'] ] );
}
/** register_post_type(), internal unless told otherwise. */
function type( string $name, array $args = [] ): void {
	$args += [ 'public' => false, 'publicly_queryable' => false, 'show_ui' => true, 'exclude_from_search' => true, '_builtin' => false, 'capability_type' => 'post', 'capabilities' => [], 'map_meta_cap' => true ];
	$args['cap'] = get_post_type_capabilities( (object) $args );
	$GLOBALS['__types'][ $name ] = (object) ( $args + [ 'name' => $name, 'labels' => (object) [ 'name' => ucfirst( $name ) . 's', 'singular_name' => ucfirst( $name ) ] ] );
}
function get_post_type_object( $n ) { return $GLOBALS['__types'][ $n ] ?? null; }
function is_post_type_viewable( $o ) { return $o->publicly_queryable || ( $o->_builtin && $o->public ); }
function get_post_types( $args = [], $output = 'names' ) {
	$found = array_filter( $GLOBALS['__types'], static fn( $o ) => array_diff_assoc( $args, array_filter( (array) $o, 'is_scalar' ) ) === [] );
	return $output === 'objects' ? $found : array_combine( array_keys( $found ), array_keys( $found ) );
}

/** wpdb on SQLite. */
$GLOBALS['wpdb'] = new class() {
	public string $options = 'wp_options';
	public string $posts = 'wp_posts';
	public string $postmeta = 'wp_postmeta';
	public PDO $db;
	public string $lock = '1';
	public array $queries = [];
	public ?Closure $on_query = null;
	public function suppress_errors( $s = true ) { return false; }
	public function esc_like( $s ) { return esc_like( $s ); }
	public function prepare( $q, ...$args ) {
		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$args ) {
			$v = array_shift( $args );
			// The % of a value is not one of a later prepare().
			return $m[0] === '%d' ? (string) (int) $v : str_replace( '%', "\x01", $this->db->quote( (string) $v ) );
		}, $q );
	}
	private function run( string $q ): PDOStatement {
		$q               = str_replace( "\x01", '%', $q );
		$this->queries[] = $q;
		if ( $this->on_query ) {
			( $this->on_query )( $q );
		}
		return $this->db->query( preg_replace( "/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $q ) );
	}
	public function get_var( $q ) {
		return str_contains( $q, '_LOCK' ) ? $this->lock : $this->run( $q )->fetchColumn();
	}
	public function get_results( $q ) { return $this->run( $q )->fetchAll( PDO::FETCH_OBJ ); }
};

foreach ( [ 'settings', 'settings-migration', 'internal-types', 'url-policy', 'query-handler' ] as $f ) {
	require_once __DIR__ . '/../includes/' . $f . '.php';
}

/**
 * A site with the usual post types and this content.
 *
 * @param array<int, array{0: string, 1?: string, 2?: string, 3?: array<string, string>}> $posts ID => content, type, status, meta.
 */
function site( array $posts = [], array $options = [], string $version = '1.7.3' ): void {
	global $wpdb;
	$GLOBALS['__types'] = $GLOBALS['__page'] = $GLOBALS['__writes'] = $GLOBALS['__run_filters'] = [];
	$GLOBALS['__admin'] = false;
	$_SERVER['REQUEST_URI'] = '/news/?x=1';
	foreach ( [ 'post', 'page' ] as $name ) {
		type( $name, [ 'public' => true, 'publicly_queryable' => $name === 'post', '_builtin' => true, 'capability_type' => $name, 'exclude_from_search' => false ] );
	}
	type( 'wp_block', [ '_builtin' => true ] );
	type( 'job', [ 'public' => true, 'publicly_queryable' => true ] );
	type( 'team' );
	type( 'faq', [ 'capability_type' => 'page' ] );
	type( 'shop_order', [ 'capability_type' => 'shop_order' ] );
	type( 'flamingo_inbound', [ 'capability_type' => 'x', 'capabilities' => [ 'create_posts' => 'do_not_allow' ] ] );
	type( 'inquiry', [ 'capabilities' => [ 'create_posts' => 'do_not_allow' ] ] );
	type( 'hidden_log', [ 'show_ui' => false ] );

	$GLOBALS['__options'] = $options + ( $version !== '' ? [ 'jpkcom_postfilter_rewrite_version' => $version ] : [] );
	$wpdb->db             = new PDO( 'sqlite::memory:' );
	$wpdb->queries        = [];
	$wpdb->lock           = '1';
	$wpdb->on_query       = null;
	$wpdb->db->exec( 'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_content TEXT, post_modified_gmt TEXT );
		CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_value TEXT );
		CREATE TABLE wp_options ( option_name TEXT, option_value TEXT )' );
	foreach ( $posts as $id => $post ) {
		add_post( $id, ...$post );
	}
	foreach ( $GLOBALS['__options'] as $name => $value ) {
		$wpdb->db->prepare( 'INSERT INTO wp_options VALUES ( ?, ? )' )->execute( [ $name, is_string( $value ) ? $value : serialize( $value ) ] );
	}
	jpkcom_postfilter_settings_memo_reset();
}
function add_post( int $id, string $content, string $type = 'page', string $status = 'publish', array $meta = [], string $modified = '2026-01-01 00:00:00' ): void {
	global $wpdb;
	$wpdb->db->prepare( 'INSERT INTO wp_posts VALUES ( ?, ?, ?, ?, ? )' )->execute( [ $id, $type, $status, $content, $modified ] );
	foreach ( $meta as $value ) {
		$wpdb->db->prepare( 'INSERT INTO wp_postmeta ( post_id, meta_value ) VALUES ( ?, ? )' )->execute( [ $id, $value ] );
	}
}
/** One request up to init 99. */
function request(): void {
	jpkcom_postfilter_run_update_steps();
	if ( ( $GLOBALS['__options']['jpkcom_postfilter_auto_inject_migrated'] ?? '' ) === '2' ) {
		$GLOBALS['__options']['jpkcom_postfilter_rewrite_version']      = '1.8.0';
		$GLOBALS['__options']['jpkcom_postfilter_auto_inject_migrated'] = '1';
	}
}
function step(): ?string { return jpkcom_postfilter_list_scan_state()['step'] ?? null; }
function shown( string ...$types ): array { return array_values( array_filter( $types, 'jpkcom_postfilter_post_type_is_listable' ) ); }
function refused(): array { return array_map( static fn( $e ) => $e['where'], jpkcom_postfilter_refused_lists() ); }
function notice( bool $admin = true ): string {
	$GLOBALS['__admin'] = $admin;
	$GLOBALS['__page']  = [ 'admin' => true ];
	ob_start();
	jpkcom_postfilter_refused_lists_notice();
	$GLOBALS['__page'] = [];
	return (string) ob_get_clean();
}
function press( string $type, string $do, bool $admin = true, ?string $nonce = null ): string {
	$GLOBALS['__admin'] = $admin;
	$_POST              = [ 'type' => $type, 'do' => $do, '_wpnonce' => $nonce ?? 'jpkcom_postfilter_internal_type_' . $type ];
	try {
		jpkcom_postfilter_internal_type_action();
	} catch ( Ends $e ) {
		return $e->getMessage();
	}
	return 'ran on';
}
const LIST_OF = '[jpkcom_postfilter_list post_type="%s"]';

// ---------------------------------------------------------------------------
section( 'Where a list can be' );

$texts = [
	'shortcode'                            => [ '<p>x</p>[jpkcom_postfilter_list post_type="team" limit="3"]', [ 'team' ] ],
	'single quotes, other order'           => [ "[jpkcom_postfilter_list limit='3' post_type='team']", [ 'team' ] ],
	'no quotes'                            => [ '[jpkcom_postfilter_list post_type=team]', [ 'team' ] ],
	'over several lines'                   => [ "[jpkcom_postfilter_list\n\tlayout=\"cards\"\n\tpost_type=\"team\"\n]", [ 'team' ] ],
	'two in one text'                      => [ '[jpkcom_postfilter_list post_type="team"] [jpkcom_postfilter_list post_type="faq"]', [ 'team', 'faq' ] ],
	'the default type'                     => [ '[jpkcom_postfilter_list]', [] ],
	'any'                                  => [ '[jpkcom_postfilter_list post_type="any"]', [ 'any' ] ],
	'shown, not run'                       => [ '[[jpkcom_postfilter_list post_type="team"]]', [] ],
	'another shortcode'                    => [ '[jpkcom_postfilter_list_x post_type="team"] [other post_type="team"]', [] ],
	'another attribute'                    => [ '[jpkcom_postfilter_list my_post_type="team"]', [] ],
	'block'                                => [ '<!-- wp:jpkcom/post-list {"postType":"team","limit":3} /-->', [ 'team' ] ],
	'block without a type'                 => [ '<!-- wp:jpkcom/post-list /--> <!-- wp:x {"postType":"team"} /-->', [] ],
	'block with escaped quotes'            => [ '<!-- wp:jpkcom/post-list {\"postType\":\"team\"} /-->', [ 'team' ] ],
	'shortcode in a block attribute'       => [ '<!-- wp:x {"text":"[jpkcom_postfilter_list post_type=\u0022team\u0022]"} /-->', [ 'team' ] ],
	'entities (an HTML editor)'            => [ '[jpkcom_postfilter_list post_type=&quot;team&quot;]', [ 'team' ] ],
	'Elementor widget'                     => [ json_encode( [ [ 'elType' => 'section', 'elements' => [ [ 'elType' => 'widget', 'widgetType' => 'jpkcom-post-list', 'settings' => [ 'limit' => 3, 'post_type' => 'team' ] ] ] ] ] ), [ 'team' ] ],
	'Elementor widget, default type'       => [ json_encode( [ [ 'widgetType' => 'jpkcom-post-list', 'settings' => [] ], [ 'widgetType' => 'x', 'settings' => [ 'post_type' => 'team' ] ] ] ), [] ],
	'shortcode in an Elementor text'       => [ json_encode( [ [ 'widgetType' => 'text-editor', 'settings' => [ 'editor' => "<p>a</p>\n[jpkcom_postfilter_list post_type=\"team\"]" ] ] ] ), [ 'team' ] ],
	'Oxygen element'                       => [ '{"options":{"original":{"oxy-jpkcom-post-list_jpkpf_post_type":"team"}}}', [ 'team' ] ],
	'widget option (serialized)'           => [ serialize( [ 2 => [ 'content' => '<!-- wp:jpkcom/post-list {"postType":"team"} /-->' ] ] ), [ 'team' ] ],
	'a name no post type can have'         => [ '[jpkcom_postfilter_list post_type="' . str_repeat( 'x', 30 ) . '"]', [] ],
];
foreach ( $texts as $name => [ $text, $expected ] ) {
	$got = jpkcom_postfilter_listed_post_types( $text );
	chk( $name, $got === $expected, json_encode( $got ) );
}

// ---------------------------------------------------------------------------
section( 'The update' );

site( [
	10 => [ sprintf( LIST_OF, 'team' ) ],
	11 => [ '', 'page', 'publish', [ '_elementor_data' => $texts['Elementor widget'][0] ] ],
	12 => [ sprintf( LIST_OF, 'shop_order' ) ],
	13 => [ sprintf( LIST_OF, 'inquiry' ), 'wp_block' ],
	14 => [ sprintf( LIST_OF, 'hidden_log' ), 'job' ],
	15 => [ sprintf( LIST_OF, 'job' ) ],
], [ 'widget_block' => [ 2 => [ 'content' => sprintf( LIST_OF, 'faq' ) ] ] ] );
request();
chk( 'one request is enough for a small site', step() === 'done' );
chk( 'the editorial types stay in their lists: team (posts) and faq (a widget)', shown( 'team', 'faq', 'job' ) === [ 'team', 'faq', 'job' ] && jpkcom_postfilter_listable_types() === [ 'faq', 'team' ], json_encode( jpkcom_postfilter_listable_types() ) );
chk( 'orders, entries nobody can create by hand, and types without an admin page are closed', shown( 'shop_order', 'inquiry', 'hidden_log', 'flamingo_inbound' ) === [] );
chk( 'and reported with the place', refused() === [ 'shop_order' => [ 'post:12' ], 'inquiry' => [ 'post:13' ], 'hidden_log' => [ 'post:14' ] ], json_encode( refused() ) );

add_post( 20, sprintf( LIST_OF, 'team2' ) );
type( 'team2' );
$GLOBALS['wpdb']->queries = [];
request();
chk( 'a list added after the update opens nothing', shown( 'team2' ) === [] && $GLOBALS['wpdb']->queries === [] );

file_put_contents( THEME . '/parts/footer.html', '<!-- wp:jpkcom/post-list {"postType":"team"} /-->' );
site();
request();
chk( 'a list in a template file of the theme', shown( 'team' ) === [ 'team' ] );
unlink( THEME . '/parts/footer.html' );

site( [
	1 => [ sprintf( LIST_OF, 'team' ), 'page', 'draft' ],
	2 => [ sprintf( LIST_OF, 'team' ), 'post', 'pending', [ $texts['Elementor widget'][0] ] ],
	3 => [ sprintf( LIST_OF, 'team' ), 'revision', 'inherit' ],
	4 => [ sprintf( LIST_OF, 'team' ), 'flamingo_inbound', 'publish', [ sprintf( LIST_OF, 'team' ) ] ],
	5 => [ sprintf( LIST_OF, 'team' ), 'inquiry' ],
	6 => [ sprintf( LIST_OF, 'team' ), 'not_registered' ],
] );
request();
chk( 'drafts, revisions and what visitors sent through a form do not count', jpkcom_postfilter_listable_types() === [] && shown( 'team' ) === [] );

site( [ 1 => [ sprintf( LIST_OF, 'team' ) ] ], [], '' );
request();
chk( 'a new installation is not searched', step() === 'done' && shown( 'team' ) === [] && $GLOBALS['wpdb']->queries === [] );

site( [ 1 => [ sprintf( LIST_OF, 'team' ) ] ] );
$GLOBALS['__run_filters']['jpkcom_postfilter_post_type_is_listable'] = static fn( $ok, $type ) => $type === 'team' ? false : ( $type === 'shop_order' ? true : $ok );
request();
chk( 'the filter has the last word, both ways', shown( 'team', 'shop_order' ) === [ 'shop_order' ] );

foreach ( [ 'acf-field-group', 'elementor_font', 'wpcf7_contact_form', 'nf_sub', 'mc4wp-form', 'wc_booking', 'edd_payment', 'scheduled-action', 'tablepress_table' ] as $name ) {
	type( $name );
	chk( "{$name}, registered like a post: technical", ! jpkcom_postfilter_type_looks_editorial( get_post_type_object( $name ) ) );
}
foreach ( [ 'testimonial', 'team-member', 'event', 'reference', 'wp_team', 'product_faq' ] as $name ) {
	type( $name );
	chk( "{$name}: editorial", jpkcom_postfilter_type_looks_editorial( get_post_type_object( $name ) ) );
}

// ---------------------------------------------------------------------------
section( 'Post types registered late or only on the front end' );

site( [ 1 => [ sprintf( LIST_OF, 'late' ) ], 2 => [ sprintf( LIST_OF, 'late_order' ) ], 3 => [ sprintf( LIST_OF, 'never' ) ] ] );
request();
chk( 'not registered during the search: kept for later', array_keys( jpkcom_postfilter_list_scan_state()['found'] ) === [ 'late', 'late_order', 'never' ] && jpkcom_postfilter_listable_types() === [] );
type( 'late' );
type( 'late_order', [ 'capability_type' => 'late_order' ] );
chk( 'the first list decides: editorial shown, the other closed and reported', shown( 'late', 'late_order' ) === [ 'late' ] && refused() === [ 'late_order' => [ 'post:2' ] ], json_encode( refused() ) );
$GLOBALS['__writes'] = [];
shown( 'late', 'late_order', 'never' );
chk( 'a name still not registered: closed, and reported, because the site had that list', shown( 'never' ) === [] && jpkcom_postfilter_list_refused( 'never' ) === '' && refused()['never'] === [ 'url:/news/' ], json_encode( refused() ) );
jpkcom_postfilter_allow_types( [ 'never' ] );
chk( 'an administrator can allow it by name (registered in wp-admin only, or not any more)', shown( 'never' ) === [ 'never' ] );
update_option( 'jpkcom_postfilter_listable_types', [ 'late' ] );
chk( 'and close it again', shown( 'never' ) === [] );
$GLOBALS['__writes'] = [];
shown( 'late', 'late_order', 'never' );
chk( 'once', $GLOBALS['__writes'] === [] && array_keys( jpkcom_postfilter_list_scan_state()['found'] ) === [ 'never' ] );

site( [ 1 => [ sprintf( LIST_OF, 'any' ) ] ] );
type( 'story', [ 'exclude_from_search' => false ] );
type( 'ledger', [ 'exclude_from_search' => false, 'capability_type' => 'ledger' ] );
request();
$GLOBALS['__page'] = [ 'admin' => true ];
jpkcom_postfilter_list_post_types( 'any' );
chk( '"any": nothing is decided in wp-admin', isset( jpkcom_postfilter_list_scan_state()['found']['any'] ) );
$GLOBALS['__page'] = [ 'ajax' => true, 'admin' => true ];
jpkcom_postfilter_list_post_types( 'any' );
chk( 'nor in an AJAX answer, where a type of the front end is missing', isset( jpkcom_postfilter_list_scan_state()['found']['any'] ) );
$GLOBALS['__page'] = [];
chk( '"any" keeps the internal editorial types it has shown', jpkcom_postfilter_list_post_types( 'any' ) === [ 'post', 'page', 'story' ], json_encode( jpkcom_postfilter_list_post_types( 'any' ) ) );
chk( 'and reports the others', array_keys( refused() ) === [ 'ledger' ] && ! isset( jpkcom_postfilter_list_scan_state()['found']['any'] ) );
type( 'story2', [ 'exclude_from_search' => false ] );
chk( 'a type that comes later is not added', ! in_array( 'story2', jpkcom_postfilter_list_post_types( 'any' ), true ) );

// ---------------------------------------------------------------------------
section( 'Large, busy and interrupted' );

$many = [];
for ( $i = 1; $i <= 4500; $i++ ) {
	$many[ $i * 7 ] = [ $i === 4400 ? sprintf( LIST_OF, 'team' ) : 'text', 'post' ];
}
site( $many );
$GLOBALS['wpdb']->db->exec( 'BEGIN' );
for ( $i = 0; $i < 120; $i++ ) {   // more hits than one query reads
	add_post( 100000 + $i, sprintf( LIST_OF, $i === 119 ? 'faq' : 'job' ), 'page', 'publish', [ sprintf( LIST_OF, $i === 119 ? 'shop_order' : 'job' ) ] );
}
$GLOBALS['wpdb']->db->exec( 'COMMIT' );
jpkcom_postfilter_list_scan_start( true );
$requests = 0;
$interim  = true;
while ( step() !== 'done' && $requests < 50 ) {
	jpkcom_postfilter_list_scan_continue( 0.0 );
	$requests++;
	$interim = $interim && ( step() === 'done' || shown( 'team', 'faq', 'shop_order' ) === [ 'team', 'faq' ] );
}
chk( "found in parts, over {$requests} requests", $requests > 5 && $requests < 50 && jpkcom_postfilter_listable_types() === [ 'team', 'faq' ] && array_keys( refused() ) === [ 'shop_order' ], json_encode( [ $requests, jpkcom_postfilter_listable_types(), refused() ] ) );
chk( 'until then the editorial lists stay, the others are closed', $interim );
site( $many );
type( 'story' );
type( 'poem' );
type( 'song' );
type( 'tale' );
jpkcom_postfilter_list_scan_start( true );
jpkcom_postfilter_list_scan_continue( 0.0 );
$later = gmdate( 'Y-m-d H:i:s', time() + 5 );
add_post( 200000, sprintf( LIST_OF, 'story' ), 'post', 'publish', [], $later );
add_post( 200001, '', 'post', 'publish', [ sprintf( LIST_OF, 'poem' ) ], $later );
add_post( 200002, sprintf( LIST_OF, 'song' ), 'post', 'publish', [ sprintf( LIST_OF, 'song' ) ] );   // backdated: so is its modification time
$GLOBALS['wpdb']->db->prepare( 'UPDATE wp_posts SET post_content = ?, post_modified_gmt = ? WHERE ID = 28000' )->execute( [ sprintf( LIST_OF, 'tale' ), $later ] );
while ( step() !== 'done' ) {
	jpkcom_postfilter_list_scan_continue( 0.0 );
}
chk( 'what an author publishes, backdates or edits while the search is running opens nothing', jpkcom_postfilter_listable_types() === [ 'team' ], json_encode( jpkcom_postfilter_listable_types() ) );
$unbounded = array_filter( $GLOBALS['wpdb']->queries, static fn( $q ) => ! str_contains( $q, 'LIMIT' ) && ! preg_match( '/^SELECT MAX\( (?:ID|meta_id) \) FROM \w+$/', $q ) );
chk( 'every query has a limit, or asks for the highest id only', $unbounded === [], implode( ' | ', $unbounded ) );
$ranges = array_filter( $GLOBALS['wpdb']->queries, static fn( $q ) => str_contains( $q, 'LIKE' ) && ! str_contains( $q, 'wp_options' ) && ! preg_match( '/id > \d+ AND (?:m\.meta_)?id <= \d+/i', $q ) );
chk( 'and each search of posts or meta a range of the primary key', $ranges === [], implode( ' | ', array_slice( $ranges, 0, 1 ) ) );

site( [ 1 => [ sprintf( LIST_OF, 'team' ) ] ] );
$GLOBALS['wpdb']->lock = '0';
jpkcom_postfilter_list_scan_start( true );
$GLOBALS['wpdb']->queries = [];
jpkcom_postfilter_list_scan_continue();
chk( 'another request is searching: this one leaves it alone', step() === 'options' && $GLOBALS['wpdb']->queries === [] );
$GLOBALS['wpdb']->lock     = '1';
$GLOBALS['wpdb']->on_query = static function ( string $q ): void {
	if ( str_contains( $q, 'wp_postmeta' ) ) {
		throw new Ends( 'killed' );
	}
};
$died = 0;
for ( $i = 0; $i < 5; $i++ ) {
	try {
		jpkcom_postfilter_list_scan_continue();
	} catch ( Ends $e ) {
		$died++;
	}
}
chk( 'a search that always dies at the same place is given up after three requests', $died === 3 && step() === 'done', "{$died} " . step() );
site( [ 1 => [ sprintf( LIST_OF, 'team' ) ] ] );
$GLOBALS['wpdb']->on_query = static function ( string $q ) use ( &$once ): void {
	if ( str_contains( $q, 'wp_postmeta' ) && ! $once ) {
		$once = true;
		throw new Ends( 'killed' );
	}
};
try {
	request();
} catch ( Ends $e ) {
	$once = true;
}
chk( 'interrupted once: the list stays', shown( 'team' ) === [ 'team' ] && step() !== 'done' );
request();
chk( 'and the next request completes the search', step() === 'done' && jpkcom_postfilter_listable_types() === [ 'team' ] );

// ---------------------------------------------------------------------------
section( 'A list that is refused' );

site( [], [] );
request();
$say = static function ( string $type, array $page = [], bool $admin = false ): string {
	$GLOBALS['__page']  = $page;
	$GLOBALS['__admin'] = $admin;
	return jpkcom_postfilter_list_refused( $type );
};
chk( 'visitors and other roles see nothing', $say( 'team', [ 'post' => 7 ] ) === '' && ! defined( 'DONOTCACHEPAGE' ) );
chk( 'the type is reported with the page', refused() === [ 'team' => [ 'post:7' ] ], json_encode( refused() ) );
$GLOBALS['__writes'] = [];
$say( 'team', [ 'post' => 7 ] );
chk( 'the same page again writes nothing', $GLOBALS['__writes'] === [] );
$say( 'team' );
$say( 'team', [ 'post' => 8 ] );
$GLOBALS['__writes'] = [];
for ( $i = 9; $i < 30; $i++ ) {
	$say( 'team', [ 'post' => $i ] );
}
chk( 'no more than three places are kept, further ones write nothing', refused()['team'] === [ 'post:7', 'url:/news/', 'post:8' ] && $GLOBALS['__writes'] === [], json_encode( refused() ) );
foreach ( [ 'a preview' => [ 'preview' => true ], 'a draft' => [ 'status' => 'draft' ], 'wp-admin' => [ 'admin' => true ], 'before the page is known' => [ 'wp' => 0 ] ] as $name => $page ) {
	$say( 'faq', $page );
	chk( "{$name}: not reported", ! isset( refused()['faq'] ) );
}
$say( 'faq', [ 'status' => 'private', 'post' => 5 ] );
chk( 'a private page is in use: reported', ( refused()['faq'] ?? null ) === [ 'post:5' ], json_encode( refused() ) );
$_REQUEST['action'] = 'load<b>more';
$say( 'inquiry', [ 'ajax' => true, 'admin' => true, 'editor' => true ] );
chk( 'an AJAX answer for an editor may be a preview: not reported', ! isset( refused()['inquiry'] ) );
$say( 'inquiry', [ 'ajax' => true, 'admin' => true, 'wp' => 0 ] );
chk( 'one for a visitor is output of the site: reported with its action', str_starts_with( refused()['inquiry'][0] ?? '', 'ajax:load' ), json_encode( refused() ) );
$say( 'made_up' );
$say( 'job' );
chk( 'a made-up name, or a public type closed by code, neither', array_keys( refused() ) === [ 'team', 'faq', 'inquiry' ] );
$html = $say( 'team', [], true );
chk( 'an administrator reads why, with a link to the setting', str_contains( $html, '&quot;team&quot; is internal' ) && str_contains( $html, '#jpkcom-postfilter-internal-types' ), $html );
chk( 'and that page is not for the page cache', defined( 'DONOTCACHEPAGE' ) );
chk( 'a type nobody registered: that', str_contains( $say( 'made_up', [], true ), 'not registered' ) );
chk( 'a type closed by code: that', str_contains( $say( 'job', [], true ), 'jpkcom_postfilter_post_type_is_listable' ) );

// ---------------------------------------------------------------------------
section( 'The notice' );

site( [ 12 => [ sprintf( LIST_OF, 'shop_order' ) ] ], [ 'widget_text' => sprintf( LIST_OF, 'inquiry' ) ] );
request();
$html = notice();
chk( 'names type and place, escaped', str_contains( $html, 'Shop_orders' ) && str_contains( $html, 'post.php?post=12' ) && str_contains( $html, 'Title 12' ) && str_contains( $html, 'Widgets' ), $html );
chk( 'warns about types that hold no content for visitors', substr_count( $html, 'Caution' ) === 2 );
chk( 'only for administrators', notice( false ) === '' );
chk( 'the buttons need the right', press( 'shop_order', 'allow', false ) === 'die' && shown( 'shop_order' ) === [] );
chk( 'and the nonce of that type', press( 'shop_order', 'allow', true, 'jpkcom_postfilter_internal_type_inquiry' ) === 'nonce' && shown( 'shop_order' ) === [] );
chk( 'a type the notice does not name cannot be allowed', press( 'flamingo_inbound', 'allow' ) === '/wp-admin/index.php' && shown( 'flamingo_inbound' ) === [] );
press( 'shop_order', 'allow' );
chk( 'allow: the list is back, the notice names the other one only', shown( 'shop_order' ) === [ 'shop_order' ] && ! str_contains( notice(), 'shop_order' ) && str_contains( notice(), 'inquiry' ) );
press( 'inquiry', 'dismiss' );
chk( 'dismiss: gone, and the type stays closed', notice() === '' && shown( 'inquiry' ) === [] );
$say( 'inquiry', [ 'post' => 99 ] );
chk( 'also when the list is requested again', notice() === '' );

// ---------------------------------------------------------------------------
section( 'The setting' );

$field = static function (): array {
	ob_start();
	jpkcom_postfilter_field_listable_types();
	$html = (string) ob_get_clean();
	preg_match( '/\[offered\]" value="([^"]*)"/', $html, $offered );
	preg_match_all( '/\[types\]\[\]"\s+value="([^"]+)"\s+(checked)?/', $html, $m, PREG_SET_ORDER );
	return [ 'offered' => $offered[1] ?? '', 'types' => array_column( array_filter( $m, static fn( $x ) => isset( $x[2] ) ), 1 ), 'all' => array_column( $m, 1 ) ];
};
$save = static function ( mixed $form ): void {
	// options.php sanitizes, and update_option() once more.
	$value = jpkcom_postfilter_sanitize_listable_types( $form );
	update_option( 'jpkcom_postfilter_listable_types', jpkcom_postfilter_sanitize_listable_types( $value ) );
};
site( [ 1 => [ sprintf( LIST_OF, 'team' ) . sprintf( LIST_OF, 'shop_order' ) ] ] );
request();
$form = $field();
chk( 'shows what the update allowed, and offers the reported and the editorial types', $form['types'] === [ 'team' ] && $form['all'] === [ 'team', 'shop_order', 'faq' ], json_encode( $form ) );
$save( $form );
chk( 'saved as it is: no change', jpkcom_postfilter_listable_types() === [ 'team' ] );
$save( [ 'types' => [ 'faq', 'team' ] ] + $form );
chk( 'ticked: allowed', shown( 'faq', 'team' ) === [ 'faq', 'team' ] );
$save( [ 'offered' => 'faq,shop_order', 'types' => [ 'faq' ] ] );
chk( 'a form from before the update does not take away a type it did not show', shown( 'team' ) === [ 'team' ] );
$save( null );
chk( 'nor does a form without the field', shown( 'faq', 'team' ) === [ 'faq', 'team' ] );
$save( [ 'types' => [ 'flamingo_inbound', 'x"><b>' ] ] + $field() );
chk( 'nothing ticked is accepted that was not offered', jpkcom_postfilter_listable_types() === [], json_encode( jpkcom_postfilter_listable_types() ) );
$say( 'team', [ 'post' => 1 ] );
chk( 'unticked: closed on purpose, no notice asks', shown( 'team' ) === [] && ! str_contains( notice(), 'team' ) && str_contains( notice(), 'shop_order' ) );

$GLOBALS['__options']['jpkcom_postfilter_rewrite_version'] = '1.7.3';   // a downgrade, and back
add_post( 2, sprintf( LIST_OF, 'faq' ) . sprintf( LIST_OF, 'story' ) );
type( 'story' );
request();
chk( 'after a downgrade the site is searched again; a type closed on purpose stays closed', shown( 'team', 'faq', 'story' ) === [ 'story' ], json_encode( jpkcom_postfilter_listable_types() ) );

// ---------------------------------------------------------------------------
section( 'A REST answer (last: the constant stays)' );

define( 'REST_REQUEST', true );
$GLOBALS['wp'] = (object) [ 'query_vars' => [ 'rest_route' => '/theme/v1/more' ] ];
site();
request();
$say( 'team', [ 'editor' => true ] );
chk( 'for an editor: not reported', refused() === [] );
$say( 'team', [ 'wp' => 0 ] );
chk( 'for a visitor: reported with the route', refused() === [ 'team' => [ 'rest:/theme/v1/more' ] ], json_encode( refused() ) );

exit( summary() );
