<?php
/**
 * The settings forms, saved the way a browser saves them (1.8.0).
 *
 * Renders General, Filter Groups and Layout, collects what a browser would
 * submit without touching anything, and runs it through the sanitizer: an
 * untouched save must not change a setting. Until 1.7.3 it stored four font
 * weights as "inherit" and dropped post types and taxonomies whose plugin was
 * switched off. Also here: a label for every control, custom CSS, and the
 * labels of the taxonomies the plugin registers.
 *
 *     php tests/test-admin-forms.php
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

// --- WordPress stand-ins ------------------------------------------------------------------

function __( $s, $d = '' ) { return $GLOBALS['__translations'][ $s ] ?? $s; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return (string) $s; }
function esc_url_raw( $s ) { return (string) $s; }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_html__( $s, $d = '' ) { return esc_html( __( $s ) ); }
function esc_html_e( $s, $d = '' ) { echo esc_html( __( $s ) ); }
function esc_attr_e( $s, $d = '' ) { echo esc_attr( __( $s ) ); }
function esc_attr__( $s, $d = '' ) { return esc_attr( __( $s ) ); }
function checked( $a, $b = true, $echo = true ) { $r = (string) $a === (string) $b ? " checked='checked'" : ''; if ( $echo ) { echo $r; } return $r; }
function selected( $a, $b = true, $echo = true ) { $r = (string) $a === (string) $b ? " selected='selected'" : ''; if ( $echo ) { echo $r; } return $r; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_strip_all_tags( $s, $b = false ) { return trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s ) ) ); }
function current_user_can( $c ) { return true; }
function settings_errors( ...$a ) {}
function get_settings_errors( ...$a ) { return []; }
function settings_fields( $g ) {}
function submit_button( ...$a ) {}
function get_admin_page_title() { return 'Title'; }
function is_multisite() { return false; }
function has_filter( $t, $cb = false ) { return true; }
function wp_cache_get( $k, $g = '' ) { return false; }
function wp_cache_set( ...$a ) { return true; }
function wp_cache_delete( ...$a ) { return true; }
function update_option( $k, $v, $a = null ) { $GLOBALS['__options'][ $k ] = $v; return true; }
function wp_enqueue_style( ...$a ) {}
function wp_register_style( ...$a ) {}
function wp_enqueue_script( ...$a ) {}
function wp_register_script( ...$a ) {}
function wp_localize_script( ...$a ) {}
function add_rewrite_rule( ...$a ) {}
function wp_create_nonce( $a ) { return 'n'; }
function admin_url( $p = '' ) { return '/wp-admin/' . $p; }
function wp_add_inline_style( $h, $css ) { $GLOBALS['__inline'] = $css; }
function rest_url( $p = '' ) { return '/wp-json/' . $p; }
function jpkcom_postfilter_fragment_segment(): string { return 'jpkpf-fragment'; }

/** name => [ singular label, public, show_ui ] of what is registered right now. */
$GLOBALS['__pts'] = [ 'post' => [ 'Post', true ], 'page' => [ 'Page', true ], 'internal' => [ 'Internal', false ] ];
$GLOBALS['__tax'] = [ 'category' => [ 'Category', true ], 'post_tag' => [ 'Tag', true ], 'hidden_tax' => [ 'Hidden', false ] ];
function as_object( string $name, array $row ): object {
	return (object) [ 'name' => $name, 'public' => $row[1], 'has_archive' => false, 'labels' => (object) [ 'singular_name' => $row[0] ] ];
}
function get_post_types( $args = [], $output = 'names' ) {
	$out = [];
	foreach ( $GLOBALS['__pts'] as $name => $row ) {
		if ( ! isset( $args['public'] ) || $args['public'] === $row[1] ) {
			$out[ $name ] = $output === 'names' ? $name : as_object( $name, $row );
		}
	}
	return $out;
}
function get_post_type_object( $n ) { return isset( $GLOBALS['__pts'][ $n ] ) ? as_object( $n, $GLOBALS['__pts'][ $n ] ) : null; }
function get_taxonomies( $args = [], $output = 'names' ) {
	$out = [];
	foreach ( $GLOBALS['__tax'] as $name => $row ) {
		if ( ! isset( $args['show_ui'] ) || $args['show_ui'] === $row[1] ) {
			$out[ $name ] = as_object( $name, $row );
		}
	}
	return $out;
}
function get_taxonomy( $n ) { return isset( $GLOBALS['__tax'][ $n ] ) ? as_object( $n, $GLOBALS['__tax'][ $n ] ) : false; }
function register_taxonomy( $t, $pts, $args ) { $GLOBALS['__registered'][ $t ] = $args; }
function register_taxonomy_for_object_type( ...$a ) {}

foreach ( [ 'settings.php', 'url-policy.php', 'taxonomies.php', 'url-routing.php', 'rewrite-lifecycle.php', 'admin-pages.php', 'assets-enqueue.php' ] as $f ) {
	require_once __DIR__ . '/../includes/' . $f;
}

// --- a browser, as far as saving goes -----------------------------------------------------

function dom( string $html ): DOMXPath {
	$doc = new DOMDocument();
	@$doc->loadHTML( '<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>' );
	return new DOMXPath( $doc );
}
/** What the form submits, as the array PHP makes of it. */
function submit( DOMXPath $x, ?DOMNode $scope = null ): array {
	$pairs = [];
	foreach ( $x->query( './/input[@name]|.//select[@name]|.//textarea[@name]', $scope ?? $x->document->documentElement ) as $el ) {
		if ( $el->hasAttribute( 'disabled' ) ) {
			continue;
		}
		$name = $el->getAttribute( 'name' );
		if ( $el->nodeName === 'select' ) {
			$options = iterator_to_array( $x->query( './/option', $el ) );
			$chosen  = array_values( array_filter( $options, static fn( $o ) => $o->hasAttribute( 'selected' ) ) );
			$option  = end( $chosen ) ?: ( $options[0] ?? null );   // nothing selected: the first one
			$value   = $option === null ? null : $option->getAttribute( 'value' );
		} elseif ( $el->nodeName === 'textarea' ) {
			$value = $el->textContent;
		} else {
			if ( in_array( $el->getAttribute( 'type' ), [ 'checkbox', 'radio' ], true ) && ! $el->hasAttribute( 'checked' ) ) {
				continue;
			}
			$value = $el->getAttribute( 'value' );
		}
		if ( $value !== null ) {
			$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $value );
		}
	}
	parse_str( implode( '&', $pairs ), $out );
	return $out;
}
/** Accessible name of a control, roughly in the order browsers use. */
function accessible_name( DOMXPath $x, DOMElement $el ): string {
	$by_id = static fn( string $id ): string => ( $n = $x->query( '//*[@id="' . $id . '"]' )->item( 0 ) ) instanceof DOMElement
		? ( $n->isSameNode( $el ) && $el->hasAttribute( 'aria-label' ) ? $el->getAttribute( 'aria-label' ) : trim( $n->textContent ) ) : '';
	if ( $el->hasAttribute( 'aria-labelledby' ) ) {
		return trim( implode( ' ', array_map( $by_id, explode( ' ', $el->getAttribute( 'aria-labelledby' ) ) ) ) );
	}
	if ( $el->hasAttribute( 'aria-label' ) ) {
		return $el->getAttribute( 'aria-label' );
	}
	$id    = $el->getAttribute( 'id' );
	$label = $id !== '' ? $x->query( '//label[@for="' . $id . '"]' )->item( 0 ) : null;
	$label = $label ?? $x->query( 'ancestor::label', $el )->item( 0 );
	if ( $label !== null ) {
		return trim( $label->textContent );
	}
	return $el->nodeName === 'button' ? trim( $el->getAttribute( 'title' ) ?: $el->textContent ) : '';
}
function render( callable $page, mixed ...$args ): string {
	jpkcom_postfilter_settings_memo_reset();
	ob_start();
	$page( ...$args );
	return (string) ob_get_clean();
}
function general_form(): DOMXPath {
	return dom( render( 'jpkcom_postfilter_field_enabled_post_types' ) . render( 'jpkcom_postfilter_field_auto_inject' ) );
}
function groups_form(): DOMXPath { return dom( render( 'jpkcom_postfilter_page_filter_groups' ) ); }
function layout_form( array $settings ): DOMXPath {
	$vars = $settings['css_vars'] ?? [];
	$defs = jpkcom_postfilter_get_css_var_defaults();
	$html = '';
	foreach ( [ 'global', 'filter', 'posts', 'pagination' ] as $tab ) {
		$html .= render( 'jpkcom_postfilter_layout_tab_' . $tab, $settings, $vars, $defs );
	}
	return dom( $html . render( 'jpkcom_postfilter_layout_tab_schemes', $settings ) . render( 'jpkcom_postfilter_layout_tab_advanced', $settings ) );
}

// ---------------------------------------------------------------------------
section( 'General: post types that are not registered at the moment' );

$stored = [ 'enabled_post_types' => [ 'post', 'job', 'internal' ], 'auto_inject' => [ 'post', 'job' ], 'url_endpoint' => 'filter' ];
$GLOBALS['__options']['jpkcom_postfilter_general'] = $stored;

$form = general_form();
$sent = submit( $form )['jpkcom_postfilter_general'] ?? [];
$out  = jpkcom_postfilter_sanitize_general_settings( $sent );
$sort = static function ( array $a ): array { sort( $a ); return $a; };
chk( 'an untouched save keeps them, enabled and auto-inject',
	$sort( $out['enabled_post_types'] ) === [ 'internal', 'job', 'post' ] && $sort( $out['auto_inject'] ) === [ 'job', 'post' ], json_encode( [ $out['enabled_post_types'], $out['auto_inject'] ] ) );
$text = $form->document->textContent;
chk( 'the form says which one is not registered, and only for that one', substr_count( $text, 'not registered at the moment' ) === 2 );

$less = $sent;
$less['enabled_post_types'] = [ 'post' ];
$less['auto_inject']        = [ 'post' ];
$out = jpkcom_postfilter_sanitize_general_settings( $less );
chk( 'unticking it removes it', $out['enabled_post_types'] === [ 'post' ] && $out['auto_inject'] === [ 'post' ] );
$out = jpkcom_postfilter_sanitize_general_settings( [ 'enabled_post_types' => [ 'post', 'made_up' ], 'auto_inject' => [ 'made_up', 'internal' ] ] + $sent );
chk( 'a name that is neither registered nor stored is refused', $out['enabled_post_types'] === [ 'post' ] && $out['auto_inject'] === [] );
$out = jpkcom_postfilter_sanitize_general_settings( [ 'url_endpoint' => 'x' ] );
chk( 'nothing ticked still means none', $out['enabled_post_types'] === [] && $out['auto_inject'] === [] );
$GLOBALS['__options']['jpkcom_postfilter_general'] = [ 'enabled_post_types' => [ [ 'x' ], 5, '' ], 'auto_inject' => 'post' ];
chk( 'a damaged stored value does no harm', jpkcom_postfilter_sanitize_general_settings( [ 'enabled_post_types' => [ 'post' ] ] )['enabled_post_types'] === [ 'post' ] );
$GLOBALS['__options']['jpkcom_postfilter_general'] = $stored;

// ---------------------------------------------------------------------------
section( 'Filter Groups: taxonomies and post types that are not registered at the moment' );

$group  = static fn( array $over ): array => $over + [ 'slug' => '', 'label' => 'L', 'order' => 0, 'enabled' => true, 'hide_empty' => true, 'custom' => false, 'hierarchical' => false, 'post_types' => [] ];
$groups = [
	$group( [ 'taxonomy' => 'job_type', 'order' => 0, 'post_types' => [ 'job', 'post' ] ] ),
	$group( [ 'taxonomy' => 'hidden_tax', 'order' => 1 ] ),
	$group( [ 'taxonomy' => 'post_tag', 'order' => 2 ] ),
	$group( [ 'taxonomy' => 'topic', 'custom' => true, 'slug' => 'thema', 'order' => 3, 'label_plural' => 'Themen' ] ),
];
$GLOBALS['__options']['jpkcom_postfilter_filter_groups'] = [ 'groups' => $groups ];
$form  = groups_form();
$scope = $form->query( '//form' )->item( 0 );
$out   = jpkcom_postfilter_sanitize_filter_groups_settings( submit( $form, $scope )['jpkcom_postfilter_filter_groups'] ?? [] )['groups'];
chk( 'an untouched save keeps every taxonomy', array_column( $out, 'taxonomy' ) === [ 'job_type', 'hidden_tax', 'post_tag', 'topic' ], json_encode( array_column( $out, 'taxonomy' ) ) );
chk( 'and the post types of the group', $sort( $out[0]['post_types'] ) === [ 'job', 'post' ] && $out[1]['post_types'] === [], json_encode( $out[0]['post_types'] ) );
chk( 'the plural label survives the round trip', ( $out[3]['label_plural'] ?? null ) === 'Themen' );
$options = [];
foreach ( $form->query( '(//form//select)[1]/option' ) as $o ) {
	$options[ $o->getAttribute( 'value' ) ] = preg_replace( '/\s+/', ' ', trim( $o->textContent ) );
}
chk( 'the missing taxonomy is an entry of its own, marked', str_contains( $options['job_type'] ?? '', 'not registered at the moment' ) && isset( $options['category'], $options['post_tag'] ), json_encode( $options ) );
$options = [];
foreach ( $form->query( '(//form//select)[2]/option[@value="hidden_tax"]' ) as $o ) {
	$options[] = $o->textContent;
}
chk( 'one that is registered without an admin screen is an entry without the mark', count( $options ) === 1 && ! str_contains( $options[0], 'not registered' ) );
chk( 'the row template offers registered taxonomies only', $form->query( '//*[@id="jpkcom-filter-group-template"]//option' )->length === 2 );
chk( 'the plural field is in the row template too', $form->query( '//*[@id="jpkcom-filter-group-template"]//input[contains(@name,"[label_plural]")]' )->length === 1 );
chk( 'no text claims that removing a group deletes the assignments',
	! str_contains( $form->document->textContent, 'permanently lost' ) && ! str_contains( (string) file_get_contents( __DIR__ . '/../assets/js/filter-groups.js' ), 'permanently lost' ) );

// ---------------------------------------------------------------------------
section( 'Layout: saving without a change' );

$layout = static fn( array $over = [] ): array => array_replace_recursive( jpkcom_postfilter_default_settings()['layout'], $over );
$save   = static fn( DOMXPath $form ): array => jpkcom_postfilter_sanitize_layout_settings( submit( $form )['jpkcom_postfilter_layout'] ?? [] );

$new = $save( layout_form( $layout() ) );
chk( 'a fresh installation: no CSS variable gets stored', $new['css_vars'] === [], json_encode( $new['css_vars'] ) );
$form = layout_form( $layout() );
$defs = jpkcom_postfilter_get_css_var_defaults();
$seen = [];
foreach ( $form->query( '//select[contains(@name,"font-weight")]' ) as $select ) {
	$first = $form->query( './option', $select )->item( 0 );
	preg_match( '/\[([a-z-]+)\]$/', $select->getAttribute( 'name' ), $m );
	$seen[ $m[1] ] = $first->getAttribute( 'value' ) === '' && stripos( $first->textContent, $defs[ $m[1] ] ) !== false;
}
chk( 'each of the four font weights names its default in an empty first entry', count( $seen ) === 4 && ! in_array( false, $seen, true ), json_encode( $seen ) );
$set = $layout( [ 'css_vars' => [ 'font-weight-medium' => 'inherit', 'pm-font-weight' => '700', 'filter-label-font-weight' => '800', 'primary' => '#abc', 'grid-cols' => '4' ] ] );
$new = $save( layout_form( $set ) );
ksort( $new['css_vars'] );
$want = $set['css_vars'];
ksort( $want );
chk( 'set values stay, also a weight that is not in the list', $new['css_vars'] == $want, json_encode( $new['css_vars'] ) );

// ---------------------------------------------------------------------------
section( 'Layout: every control has a name' );

$form    = layout_form( $layout() );
$without = [];
$names   = [];
foreach ( $form->query( '//input[not(@type="hidden")][not(@aria-hidden="true")]|//select|//textarea|//button' ) as $el ) {
	$name = accessible_name( $form, $el );
	if ( $name === '' ) {
		$without[] = $el->getAttribute( 'name' ) ?: $el->getAttribute( 'class' );
	}
	$section = $form->query( 'ancestor::*[@role="group"][1]', $el )->item( 0 );
	$section = $section === null ? '' : (string) $form->query( '//*[@id="' . $section->getAttribute( 'aria-labelledby' ) . '"]' )->item( 0 )?->textContent;
	$names[] = $section . ' / ' . $name;
}
chk( 'no control without a label', $without === [], count( $without ) . ': ' . implode( ', ', array_slice( $without, 0, 4 ) ) );
$twice = array_keys( array_filter( array_count_values( $names ), static fn( $n ) => $n > 1 ) );
$twice = array_filter( $twice, static fn( $n ) => ! str_contains( $n, 'Reset Tab to Defaults' ) );
chk( 'no two controls with the same name in the same section (also the reset buttons)', $twice === [], implode( ' | ', $twice ) );
$ids = array_map( static fn( $n ) => $n->value, iterator_to_array( $form->query( '//@id' ) ) );
chk( 'no id twice', count( $ids ) === count( array_unique( $ids ) ) );
$click = [];
foreach ( $form->query( '//label[@for]' ) as $l ) {
	$click[] = $form->query( '//*[@id="' . $l->getAttribute( 'for' ) . '"][self::input[not(@type="color")] or self::select or self::textarea]' )->length === 1;
}
chk( 'every label points to a field that can take the focus', count( $click ) > 50 && ! in_array( false, $click, true ), (string) count( $click ) );

// ---------------------------------------------------------------------------
section( 'Layout: color swatches' );

$bad = $disabled = [];
foreach ( [ [], [ 'primary' => '#abc', 'card-bg' => 'rgba(0,0,0,.5)', 'link-color' => '#A1B2C3' ] ] as $css_vars ) {
	$form = layout_form( $layout( [ 'css_vars' => $css_vars ] ) );
	foreach ( $form->query( '//input[@type="color"]' ) as $el ) {
		$swatches[ $form->query( 'following-sibling::input', $el )->item( 0 )->getAttribute( 'name' ) ] = $el->getAttribute( 'value' );
		if ( preg_match( '/^#[0-9a-f]{6}$/i', $el->getAttribute( 'value' ) ) !== 1 ) {
			$bad[] = $el->getAttribute( 'value' );
		}
		$disabled[] = $el->hasAttribute( 'disabled' );
	}
}
$swatch = static fn( string $name ): ?string => $swatches[ "jpkcom_postfilter_layout[css_vars][{$name}]" ] ?? null;
chk( 'a color can be picked for every field', $disabled !== [] && ! in_array( true, $disabled, true ), count( array_filter( $disabled ) ) . ' disabled' );
chk( 'each swatch has a value the browser accepts', $bad === [], implode( ' ', array_unique( $bad ) ) );
chk( 'it shows the value, a short one written out, else the default',
	[ $swatch( 'primary' ), $swatch( 'link-color' ), $swatch( 'card-bg' ), $swatch( 'link-hover' ) ] === [ '#aabbcc', '#A1B2C3', '#ffffff', '#005d8c' ],
	json_encode( [ $swatch( 'primary' ), $swatch( 'link-color' ), $swatch( 'card-bg' ), $swatch( 'link-hover' ) ] ) );

// ---------------------------------------------------------------------------
section( 'Custom CSS' );

$inline = static function ( string $css, bool $sanitize = true ): string {
	$GLOBALS['__inline'] = '';
	$GLOBALS['__options']['jpkcom_postfilter_layout'] = $sanitize ? jpkcom_postfilter_sanitize_layout_settings( [ 'custom_css' => $css ] ) : [ 'custom_css' => $css ];
	jpkcom_postfilter_settings_memo_reset();
	foreach ( $GLOBALS['__actions']['wp_enqueue_scripts'] as $cb ) {
		$cb();
	}
	return $GLOBALS['__inline'];
};
$css = "@media (width <= 600px) { .a > .b { color: red; } }\n@container (400px<width<700px) { .c::before { content: \"<b>\"; } }\n.d { background: url('data:image/svg+xml,<svg xmlns=\"x\"/>'); }";
chk( 'range syntax, strings and SVG arrive on the page as entered', str_contains( $inline( $css ), $css ), $inline( $css ) );
$GLOBALS['__options']['jpkcom_postfilter_layout'] = jpkcom_postfilter_sanitize_layout_settings( [ 'custom_css' => $css ] );
$twice = jpkcom_postfilter_sanitize_layout_settings( [ 'custom_css' => jpkcom_postfilter_sanitize_layout_settings( [ 'custom_css' => $css ] )['custom_css'] ] )['custom_css'];
chk( 'sanitizing twice changes nothing', $twice === $css );
$open = [];
foreach ( [ '</style><script>alert(1)</script>', 'a{}</STYLE >x', "</style\n>", '<</style>/style>', '</sty</style>le>', '</style/', '<<b>/style><img src=x>', "</\0style>" ] as $attack ) {
	foreach ( [ true, false ] as $sanitize ) {   // false: stored by an older version, an import or WP-CLI
		if ( preg_match( '#</style[\s/>]#i', $inline( $attack, $sanitize ) ) === 1 ) {
			$open[] = $attack;
		}
	}
}
chk( 'nothing entered or stored can close the style element', $open === [], implode( ' ', $open ) );
$html = '<style>' . $inline( '</style><p id="out">', false ) . '</style>';
chk( 'a parser sees one style element and nothing after it', dom( $html )->query( '//*[@id="out"]' )->length === 0 );

// ---------------------------------------------------------------------------
section( 'Shortcode generator' );

$x      = dom( render( 'jpkcom_postfilter_page_shortcodes' ) );
$double = [];
foreach ( $x->query( '//select' ) as $select ) {
	$values = array_map( static fn( $o ) => $o->getAttribute( 'value' ), iterator_to_array( $x->query( './/option', $select ) ) );
	if ( $values !== array_unique( $values ) ) {
		$double[] = $select->getAttribute( 'id' ) . ': ' . implode( ',', $values );
	}
}
chk( 'its selects are there and offer every value once', $x->query( '//select' )->length > 3 && $double === [], implode( ' | ', $double ) );

// ---------------------------------------------------------------------------
section( 'Labels of the registered taxonomies' );

$labels = static function ( array $over ) use ( $group ): array {
	$GLOBALS['__registered'] = [];
	$GLOBALS['__options']['jpkcom_postfilter_filter_groups'] = [ 'groups' => [ $over + $group( [ 'taxonomy' => 'topic', 'custom' => true, 'label' => 'Thema' ] ) ] ];
	jpkcom_postfilter_settings_memo_reset();
	foreach ( $GLOBALS['__actions']['init'] as $cb ) {
		if ( $cb instanceof Closure ) {
			$cb();
		}
	}
	return $GLOBALS['__registered']['topic']['labels'] ?? [];
};
$l = $labels( [] );
chk( 'without a plural label: the label, no invented "Themas"', ( $l['name'] ?? '' ) === 'Thema' && ( $l['menu_name'] ?? '' ) === 'Thema' && ! str_contains( json_encode( $l ), 'Themas' ), json_encode( $l ) );
$l = $labels( [ 'label_plural' => 'Themen' ] );
chk( 'with one: it is used where WordPress shows the plural', ( $l['name'] ?? '' ) === 'Themen' && $l['singular_name'] === 'Thema' && $l['all_items'] === 'All Themen' && $l['edit_item'] === 'Edit Thema', json_encode( $l ) );
$GLOBALS['__translations'] = [ 'All %s' => 'Alle %s', 'Edit %s' => '%s bearbeiten' ];
$l = $labels( [ 'label_plural' => 'Themen' ] );
chk( 'the texts around it are translatable', $l['all_items'] === 'Alle Themen' && $l['edit_item'] === 'Thema bearbeiten', json_encode( $l ) );
$GLOBALS['__translations'] = [];
$l = $labels( [ 'label' => '' ] );
chk( 'without any label: the taxonomy name', ( $l['name'] ?? '' ) === 'Topic', json_encode( $l ) );

exit( summary() );
