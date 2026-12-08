<?php
/**
 * required_capabilities on WordPress 7.2 (1.7.3).
 *
 * WordPress 7.2 lets an ability declare `required_capabilities`: core checks
 * each one with current_user_can() before the permission callback, and lists
 * them in the REST answer (`has_required_capabilities=true` leaves out what the
 * current user cannot run). On 7.0 and 7.1 WP_Ability knows no such property and
 * reports it through _doing_it_wrong(), so the list is declared only when
 * WP_Ability::get_required_capabilities() exists. Its value is the capability
 * the permission callback checks, read through the same filter; a blank value
 * declares nothing (core would refuse the whole registration).
 *
 * Runs itself in three processes: no WP_Ability class, a 7.1-shaped class and a
 * 7.2-shaped one. Red against 1.7.2: the helper does not exist and the
 * registration passes no `required_capabilities`.
 *
 *     php tests/test-required-capabilities.php
 *
 * @since 1.7.3
 */

declare(strict_types=1);

const JPK_RC_ABILITIES  = [ 'jpkcom-post-filter/list-filters', 'jpkcom-post-filter/query-posts' ];
const JPK_RC_DEFAULT    = 'read';
const JPK_RC_FILTER     = 'jpkcom_postfilter_ability_capability';
const JPK_RC_REQFN      = 'jpkcom_postfilter_ability_required_capabilities';
const JPK_RC_CAPFN      = 'jpkcom_postfilter_ability_capability_name';
const JPK_RC_REGFN      = 'jpkcom_postfilter_register_abilities';

$mode = $argv[1] ?? '';

if ( '' === $mode ) {
	$fail = 0;
	foreach ( [ 'none', '71', '72' ] as $m ) {
		$out  = [];
		$code = 0;
		exec( escapeshellarg( PHP_BINARY ) . ' -d memory_limit=256M ' . escapeshellarg( __FILE__ ) . ' ' . $m . ' 2>&1', $out, $code );
		echo implode( "\n", $out ), "\n";
		if ( 0 !== $code ) {
			++$fail;
		}
	}
	echo 0 === $fail ? "\nrequired_capabilities: all modes passed\n" : "\nrequired_capabilities: {$fail} mode(s) FAILED\n";
	exit( $fail > 0 ? 1 : 0 );
}

// ---------------------------------------------------------------------------
// Child process.

define( 'ABSPATH', '/tmp/' );

$GLOBALS['__pass']    = 0;
$GLOBALS['__fail']    = 0;
$GLOBALS['__filters'] = [];
$GLOBALS['__asked']   = [];
$GLOBALS['__regs']    = [];

function rc_chk( string $label, bool $ok, string $detail = '' ): void {
	global $mode;
	if ( $ok ) {
		++$GLOBALS['__pass'];
		echo "  PASS [{$mode}] {$label}\n";
	} else {
		++$GLOBALS['__fail'];
		echo "  FAIL [{$mode}] {$label}" . ( '' !== $detail ? " -- {$detail}" : '' ) . "\n";
	}
}

function add_action( ...$a ) { return true; }
function add_filter( string $hook, $cb, int $prio = 10, int $args = 1 ) { $GLOBALS['__filters'][ $hook ][] = $cb; return true; }
function remove_all_filters( string $hook ) { unset( $GLOBALS['__filters'][ $hook ] ); return true; }
function apply_filters( string $hook, $value, ...$rest ) {
	foreach ( $GLOBALS['__filters'][ $hook ] ?? [] as $cb ) {
		$value = $cb( $value, ...$rest );
	}
	return $value;
}
function current_user_can( $cap, ...$args ): bool { $GLOBALS['__asked'][] = $cap; return true; }
function __( $t, $d = null ) { return $t; }
function wp_register_ability( string $name, array $args ) { $GLOBALS['__regs'][ $name ] = $args; return new stdClass(); }

// The registration loop is what is under test, not the definitions: stand-ins
// declared before the plugin file, which defines each function only when it
// does not exist yet.
function jpkcom_postfilter_abilities_enabled(): bool { return true; }
function jpkcom_postfilter_get_ability_definitions(): array {
	$d = [];
	foreach ( JPK_RC_ABILITIES as $n ) {
		$d[ $n ] = [ 'label' => $n, 'permission_callback' => '__return_true', 'execute_callback' => '__return_true' ];
	}
	return $d;
}

if ( '71' === $mode ) {
	class WP_Ability {}
} elseif ( '72' === $mode ) {
	class WP_Ability {
		public function get_required_capabilities(): array { return []; }
	}
}

require dirname( __DIR__ ) . '/includes/abilities.php';

rc_chk( JPK_RC_REQFN . '() exists', function_exists( JPK_RC_REQFN ) );
if ( ! function_exists( JPK_RC_REQFN ) ) {
	exit( 1 );
}

$reqfn = JPK_RC_REQFN;
$regfn = JPK_RC_REGFN;

/** The capability the permission check hands to current_user_can(). */
function rc_permission_cap( string $ability ) {
	$GLOBALS['__asked'] = [];
	jpkcom_postfilter_ability_user_can( $ability );
	return $GLOBALS['__asked'][0] ?? '(not asked)';
}

/** Core's own rule for a valid list (WP_Ability::is_valid_capability_list(), 7.2). */
function rc_core_valid( $caps ): bool {
	if ( ! is_array( $caps ) || ! array_is_list( $caps ) ) {
		return false;
	}
	foreach ( $caps as $c ) {
		if ( ! is_string( $c ) || '' === trim( $c ) ) {
			return false;
		}
	}
	return true;
}

$GLOBALS['__regs'] = [];
$regfn();
rc_chk( 'every ability is registered', array_keys( $GLOBALS['__regs'] ) === JPK_RC_ABILITIES, json_encode( array_keys( $GLOBALS['__regs'] ) ) );
rc_chk(
	'the rest of the arguments is passed through unchanged',
	array_reduce( JPK_RC_ABILITIES, static fn( $ok, $n ) => $ok && '__return_true' === ( $GLOBALS['__regs'][ $n ]['permission_callback'] ?? null ) && $n === ( $GLOBALS['__regs'][ $n ]['label'] ?? null ), true )
);

if ( '72' !== $mode ) {
	foreach ( JPK_RC_ABILITIES as $n ) {
		rc_chk( "{$n}: nothing declared before 7.2", [] === $reqfn( $n ) && ! array_key_exists( 'required_capabilities', $GLOBALS['__regs'][ $n ] ) );
	}
	echo "  [{$mode}] {$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
	exit( $GLOBALS['__fail'] > 0 ? 1 : 0 );
}

// --- 7.2 -------------------------------------------------------------------

foreach ( JPK_RC_ABILITIES as $n ) {
	rc_chk(
		"{$n}: declares the default capability " . JPK_RC_DEFAULT,
		[ JPK_RC_DEFAULT ] === ( $GLOBALS['__regs'][ $n ]['required_capabilities'] ?? null ),
		json_encode( $GLOBALS['__regs'][ $n ]['required_capabilities'] ?? null )
	);
	rc_chk( "{$n}: the permission check asks for the same capability", JPK_RC_DEFAULT === rc_permission_cap( $n ), (string) json_encode( rc_permission_cap( $n ) ) );
}

// Whatever the filter returns, the declared list is the capability the
// permission check asks for - or nothing, where that capability is blank.
foreach ( [ 'edit_others_posts', '', '   ', 42, null, [ 'read' ] ] as $value ) {
	remove_all_filters( JPK_RC_FILTER );
	add_filter( JPK_RC_FILTER, static fn() => $value );
	foreach ( JPK_RC_ABILITIES as $n ) {
		$cap      = rc_permission_cap( $n );
		$expected = ( is_string( $cap ) && '' !== trim( $cap ) ) ? [ $cap ] : [];
		$got      = $reqfn( $n );
		$label    = 'filter ' . json_encode( $value ) . " → {$n}";
		rc_chk( "{$label}: declared = what the permission check asks", $expected === $got, json_encode( [ 'asked' => $cap, 'declared' => $got ] ) );
		rc_chk( "{$label}: never a list core refuses", [] === $got || rc_core_valid( $got ) );
	}
}

remove_all_filters( JPK_RC_FILTER );
add_filter( JPK_RC_FILTER, static fn() => 'edit_others_posts' );
rc_chk( 'a capability from the filter is declared', [ 'edit_others_posts' ] === $reqfn( JPK_RC_ABILITIES[0] ) );

remove_all_filters( JPK_RC_FILTER );
add_filter( JPK_RC_FILTER, static fn() => 42 );
rc_chk( 'a non-string from the filter declares the default, like the permission check', [ JPK_RC_DEFAULT ] === $reqfn( JPK_RC_ABILITIES[0] ) );

remove_all_filters( JPK_RC_FILTER );
add_filter( JPK_RC_FILTER, static fn( $cap, $ability ) => JPK_RC_ABILITIES[0] === $ability ? 'manage_options' : $cap );
$first = JPK_RC_ABILITIES[0];
rc_chk( 'the filter receives the ability name', [ 'manage_options' ] === $reqfn( $first ) );
foreach ( array_slice( JPK_RC_ABILITIES, 1 ) as $n ) {
	rc_chk( "{$n}: a per-ability filter does not leak to the others", [ JPK_RC_DEFAULT ] === $reqfn( $n ) );
}

remove_all_filters( JPK_RC_FILTER );
add_filter( JPK_RC_FILTER, static fn() => '   ' );
$GLOBALS['__regs'] = [];
$regfn();
rc_chk(
	'a blank capability is not declared (core would refuse the registration), the ability is still registered',
	array_keys( $GLOBALS['__regs'] ) === JPK_RC_ABILITIES
		&& ! array_key_exists( 'required_capabilities', $GLOBALS['__regs'][ $first ] )
);
remove_all_filters( JPK_RC_FILTER );

echo "  [{$mode}] {$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
exit( $GLOBALS['__fail'] > 0 ? 1 : 0 );
