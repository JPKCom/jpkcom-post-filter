<?php
/**
 * Guard: the translation catalogue keeps up with the code.
 *
 * Why this exists: the .pot fell three minor releases behind without anything
 * noticing, because regenerating it was neither automated nor on the release
 * checklist. Every string added since simply shipped untranslated, and the only
 * way to find out was to look. This turns that into a red build.
 *
 * It deliberately does NOT reimplement `wp i18n make-pot` - CI has no WP-CLI and
 * no WordPress. It extracts only the shape it can read without ambiguity: a
 * single-line call to one of the gettext wrappers whose first argument is a
 * single-quoted literal and whose second argument is this plugin's text domain.
 * Anything it cannot read with certainty it does not report, because a guard
 * that rejects legitimate code is worse than the gap it closes - the gap needs
 * someone to forget, the false positive needs only someone to commit.
 *
 * Consequence of that choice, stated rather than hidden: a string built by
 * concatenation, or spread over several lines, is invisible here. Those exist in
 * this plugin. The guard catches the ordinary case, which is the one that
 * actually happened.
 *
 * @package JPKComPostFilter
 */

declare(strict_types=1);

$root   = dirname( __DIR__ );
$slug   = 'jpkcom-post-filter';
$domain = 'jpkcom-post-filter';

$pass = 0;
$fail = 0;

/**
 * Assert a condition.
 *
 * @param string $label Check name.
 * @param bool   $ok    Whether the check holds.
 * @param string $why   Explanation printed on failure.
 */
function i18n_chk( string $label, bool $ok, string $why = '' ): void {
	global $pass, $fail;

	if ( $ok ) {
		$pass++;
		echo "  PASS  {$label}\n";
		return;
	}

	$fail++;
	echo "  FAIL  {$label}\n";

	if ( $why !== '' ) {
		echo '        why:  ' . $why . "\n";
	}
}

$pot_path = $root . '/languages/' . $slug . '.pot';

i18n_chk(
	'the .pot exists',
	is_readable( $pot_path ),
	'Expected ' . $pot_path . '. Without it every string ships untranslated and no locale can be started.'
);

if ( ! is_readable( $pot_path ) ) {
	printf( "\n  %d passed, %d failed\n", $pass, $fail );
	exit( 1 );
}

// --- Read the catalogue -----------------------------------------------------

$pot = (string) file_get_contents( $pot_path );

/**
 * Unescape a POT string literal into its plain value.
 *
 * @param string $value Raw literal from the catalogue, without quotes.
 * @return string Plain value.
 */
function i18n_unescape_pot( string $value ): string {
	return strtr(
		$value,
		[
			'\\"'  => '"',
			'\\n'  => "\n",
			'\\t'  => "\t",
			'\\\\' => '\\',
		]
	);
}

$catalogue = [];

// msgid may span several quoted lines; join them before unescaping.
if ( preg_match_all( '/^msgid((?:\s+"(?:[^"\\\\]|\\\\.)*")+)/m', $pot, $matches ) ) {
	foreach ( $matches[1] as $raw ) {
		preg_match_all( '/"((?:[^"\\\\]|\\\\.)*)"/', $raw, $parts );
		$catalogue[ i18n_unescape_pot( implode( '', $parts[1] ) ) ] = true;
	}
}

i18n_chk(
	'the .pot carries entries',
	count( $catalogue ) > 1,
	'Parsed ' . count( $catalogue ) . ' msgids. A catalogue holding only its header means the parse failed, '
	. 'and every check below would pass for the wrong reason.'
);

// --- Read the code ----------------------------------------------------------

$skip = [ '/tests/', '/tools/', '/docs/', '/node_modules/', '/vendor/', '/blocks/build/', '/debug-templates/', '/.git/' ];
$files = [];

$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );

foreach ( $iterator as $file ) {
	$path = str_replace( '\\', '/', $file->getPathname() );

	if ( substr( $path, -4 ) !== '.php' ) {
		continue;
	}

	foreach ( $skip as $fragment ) {
		if ( strpos( $path, $fragment ) !== false ) {
			continue 2;
		}
	}

	$files[] = $path;
}

sort( $files );

// Only the unambiguous shape: one line, single-quoted literal, this domain, and
// nothing glued to either end of the literal.
$wrappers = 'esc_html__|esc_attr__|esc_html_e|esc_attr_e|__|_e|_x|esc_html_x';
$pattern  = '/\b(?:' . $wrappers . ')\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*,\s*\'' . preg_quote( $domain, '/' ) . '\'\s*\)/';

$missing = [];
$found   = 0;

foreach ( $files as $path ) {
	$source = (string) file_get_contents( $path );

	foreach ( explode( "\n", $source ) as $number => $line ) {
		if ( ! preg_match_all( $pattern, $line, $hits, PREG_SET_ORDER ) ) {
			continue;
		}

		foreach ( $hits as $hit ) {
			// PHP single-quoted literals only honour \' and \\.
			$value = strtr( $hit[1], [ "\\'" => "'", '\\\\' => '\\' ] );
			$found++;

			if ( ! isset( $catalogue[ $value ] ) ) {
				$missing[] = str_replace( $root . '/', '', $path ) . ':' . ( $number + 1 ) . '  ' . substr( $value, 0, 90 );
			}
		}
	}
}

i18n_chk(
	'the extractor found translatable strings at all',
	$found > 20,
	'Found ' . $found . '. A regex that matches nothing would make the check below pass on any catalogue, '
	. 'which is the failure mode this assertion exists to prevent.'
);

i18n_chk(
	'every unambiguously translatable string is in the .pot',
	$missing === [],
	count( $missing ) . " string(s) exist in the code and not in the catalogue. Regenerate it:\n"
	. "        ddev wp i18n make-pot <plugin> languages/" . $slug . ".pot --slug=" . $slug
	. " --domain=" . $domain . " --exclude=\"node_modules,tests,tools,docs,.github,blocks/build,debug-templates\"\n"
	. "        then msgmerge each languages/*-*.po against it, msgfmt the .mo, and wp i18n make-php.\n"
	. ( $missing === [] ? '' : "        first few:\n          " . implode( "\n          ", array_slice( $missing, 0, 8 ) ) )
);

// --- The compiled forms must be derived from the .po ------------------------
//
// Since WordPress 6.5 the .l10n.php is the format core loads FIRST. It is not a
// build artefact of the .po - across this plugin family some locales are
// authored directly in it and have no .po at all. Check a file's `x-generator`
// before assuming where it came from.
//
// The two directions are therefore NOT symmetrical:
//
//   .po has a translation the .l10n.php lacks -> FAIL. Core reads the .l10n.php
//     first, so the translation is not being served.
//   .l10n.php has more than the .po           -> legitimate, reported as a NOTE.
//     The danger is not the state but `wp i18n make-php`, which writes the
//     .l10n.php FROM the .po and deletes the difference. That is how the sibling
//     plugin jpkcom-acf-jobs lost 27 German entries in its 1.5.1.
//
// Direction matters: a string translated in the .po and missing from the
// .l10n.php is a build that was not run. A string in the .l10n.php and not in
// the .po is worse - it means the .po is not the source, and the next person to
// regenerate destroys work.

foreach ( glob( $root . '/languages/*-*.po' ) as $po_path ) {
	$locale = preg_replace( '/^.*-([^-]+(?:_[A-Za-z_]+)?)\.po$/', '$1', basename( $po_path ) );
	$php_path = preg_replace( '/\.po$/', '.l10n.php', $po_path );

	if ( ! is_readable( $php_path ) ) {
		i18n_chk(
			$locale . ': the .l10n.php exists beside the .po',
			false,
			'WordPress 6.8+ prefers the .l10n.php. Without it this locale falls back to the .mo, and if '
			. 'that is stale too the strings appear untranslated. Run `wp i18n make-php languages`.'
		);
		continue;
	}

	$po       = (string) file_get_contents( $po_path );
	$compiled = include $php_path;
	$messages = is_array( $compiled ) ? ( $compiled['messages'] ?? $compiled ) : [];

	// Translated msgids in the .po: an entry whose msgstr is a non-empty literal.
	$translated = [];
	// For the placeholder check below: which entries are php-format (xgettext
	// flags every string with a placeholder), and the further plural forms of
	// a plural entry - msgstr[1..n] - against their msgid_plural.
	$php_format = [];
	$plurals    = [];

	foreach ( preg_split( '/\n\s*\n/', $po ) as $entry ) {
		if ( strpos( $entry, '#~' ) !== false ) {
			continue;
		}

		if ( ! preg_match( '/^msgid((?:\s+"(?:[^"\\\\]|\\\\.)*")+)/m', $entry, $id_match ) ) {
			continue;
		}

		// A msgctxt makes the catalogue key "<context>\4<msgid>", which is how
		// WordPress stores and looks it up. Ignoring it reports all 16 of this
		// plugin's block.json entries as missing from a compiled file that has
		// them - a guard failing on a correct catalogue, caught by its own first
		// run against a locale that carries context entries.
		$context = '';

		if ( preg_match( '/^msgctxt((?:\s+"(?:[^"\\\\]|\\\\.)*")+)/m', $entry, $ctx_match ) ) {
			preg_match_all( '/"((?:[^"\\\\]|\\\\.)*)"/', $ctx_match[1], $ctx_parts );
			$context = i18n_unescape_pot( implode( '', $ctx_parts[1] ) ) . chr( 4 );
		}

		// msgstr[0] as well as msgstr: a plural entry carries its translation in
		// the indexed form, and reading only the bare one reports every plural as
		// untranslated in the .po while it is present in the compiled file - a
		// guard failing on a correct catalogue. Caught by the first run against
		// jpkcom-post-filter, which has one.
		if ( ! preg_match( '/^msgstr(?:\[0\])?((?:\s+"(?:[^"\\\\]|\\\\.)*")+)/m', $entry, $str_match ) ) {
			continue;
		}

		preg_match_all( '/"((?:[^"\\\\]|\\\\.)*)"/', $id_match[1], $id_parts );
		preg_match_all( '/"((?:[^"\\\\]|\\\\.)*)"/', $str_match[1], $str_parts );

		$id  = i18n_unescape_pot( implode( '', $id_parts[1] ) );
		$str = i18n_unescape_pot( implode( '', $str_parts[1] ) );

		if ( $id !== '' && $str !== '' ) {
			$translated[ $context . $id ] = $str;
		}

		if ( preg_match( '/^#,.*\bphp-format\b/m', $entry ) ) {
			$php_format[ $context . $id ] = true;
		}
		if ( preg_match( '/^msgid_plural((?:\s+"(?:[^"\\\\]|\\\\.)*")+)/m', $entry, $pl_match ) ) {
			preg_match_all( '/"((?:[^"\\\\]|\\\\.)*)"/', $pl_match[1], $pl_parts );
			$plural_id = i18n_unescape_pot( implode( '', $pl_parts[1] ) );
			preg_match_all( '/^msgstr\[([1-9]\d*)\]((?:\s+"(?:[^"\\\\]|\\\\.)*")+)/m', $entry, $forms, PREG_SET_ORDER );
			foreach ( $forms as $form ) {
				preg_match_all( '/"((?:[^"\\\\]|\\\\.)*)"/', $form[2], $form_parts );
				$form_str = i18n_unescape_pot( implode( '', $form_parts[1] ) );
				if ( $form_str !== '' ) {
					$plurals[] = [ 'key' => $context . $id, 'id' => $plural_id, 'str' => $form_str, 'n' => (int) $form[1] ];
				}
			}
		}
	}

	$only_in_po  = array_diff_key( $translated, $messages );
	$only_in_php = array_diff_key( $messages, $translated );

	i18n_chk(
		$locale . ': the .l10n.php carries every translation the .po has',
		$only_in_po === [],
		count( $only_in_po ) . ' translated string(s) are in the .po and not in the compiled file, so they '
		. 'are not being served. Run `wp i18n make-php languages` and `msgfmt` the .mo.'
	);

	// A translation must use the placeholders its msgid uses - argument numbers
	// and types, unnumbered ones counted in order. Before 1.7.1 both German
	// files rendered `For the built-in "post" post type: … %1$s … %2$s` as
	// `Beitragstyp "%s": … %1$s … %2$s`: the bare %s took argument 1, so the
	// German showed the Reading settings link where "post" belonged (M-8).
	// msgfmt -c lets a mix of numbered and bare placeholders through.
	$placeholders = static function ( string $text ): array {
		preg_match_all( '/%(?:(\d+)\$)?[-+ 0]*\d*(?:\.\d+)?([bcdeEfFgGosuxX%])/', $text, $m, PREG_SET_ORDER );
		$out  = [];
		$next = 1;
		foreach ( $m as $p ) {
			if ( $p[2] === '%' ) {
				continue;
			}
			$out[] = ( $p[1] !== '' ? (int) $p[1] : $next++ ) . $p[2];
		}
		sort( $out );
		return $out;
	};
	// Only php-format entries (1.7.1 re-review d9): elsewhere a literal "% d"
	// ("40 % der Zeit") is text, not a placeholder. The further plural forms
	// are checked against msgid_plural - before, only msgstr[0] was.
	$mismatch = [];
	foreach ( $translated as $key => $str ) {
		if ( ! isset( $php_format[ $key ] ) ) {
			continue;
		}
		$id = (string) substr( (string) $key, (int) strrpos( (string) $key, chr( 4 ) ) + ( str_contains( (string) $key, chr( 4 ) ) ? 1 : 0 ) );
		if ( $placeholders( $id ) !== $placeholders( $str ) ) {
			$mismatch[] = substr( $id, 0, 60 );
		}
	}
	foreach ( $plurals as $form ) {
		if ( isset( $php_format[ $form['key'] ] ) && $placeholders( $form['id'] ) !== $placeholders( $form['str'] ) ) {
			$mismatch[] = substr( $form['id'], 0, 60 ) . ' [' . $form['n'] . ']';
		}
	}
	i18n_chk(
		$locale . ': every translation uses the placeholders of its msgid',
		$mismatch === [],
		count( $mismatch ) . ' translation(s) use other placeholders: ' . implode( ' | ', $mismatch )
	);

	// Deliberately NOT an assertion. A .l10n.php carrying more than its .po is a
	// legitimate state in this plugin family - some locales are authored directly
	// in that format, which is the one WordPress loads first. Failing on it would
	// be a guard rejecting correct work, and it would push whoever hit it toward
	// `make-php`, the operation that destroys exactly these entries.
	if ( $only_in_php !== [] ) {
		echo '  NOTE  ' . $locale . ': the .l10n.php carries ' . count( $only_in_php )
			. " translation(s) the .po does not.\n";
		echo "        That is allowed - it is the format WordPress loads first. But it means\n";
		echo "        `wp i18n make-php` would DELETE them, because it writes the .l10n.php\n";
		echo "        from the .po. Do not run it for this locale without merging first.\n";
	}
}

// --- The block editor (1.8.0) -------------------------------------------------
//
// Scripts read neither the .mo nor the .l10n.php: until 1.7.3 the settings
// panels of the three blocks were English in every language, although all their
// texts were translated. The files are made by tools/make-js-translations.php.

define( 'ABSPATH', $root . '/' );
define( 'JPKCOM_POSTFILTER_PLUGIN_PATH', $root . '/' );
define( 'JPKCOM_POSTFILTER_DEBUG', false );
$GLOBALS['i18n_init'] = $GLOBALS['i18n_scripts'] = $GLOBALS['i18n_blocks'] = [];
function add_action( $tag, $cb, $p = 10, $a = 1 ) {
	if ( $tag === 'init' ) {
		$GLOBALS['i18n_init'][] = $cb;
	}
}
function add_filter( ...$args ) {}
function register_block_type( $dir, $args = [] ) { $GLOBALS['i18n_blocks'][] = json_decode( (string) file_get_contents( $dir . '/block.json' ), true ); }
function wp_set_script_translations( $handle, $domain = 'default', $path = '' ) { $GLOBALS['i18n_scripts'][ $handle ] = [ $domain, rtrim( (string) $path, '/' ) ]; }
require $root . '/includes/blocks.php';
foreach ( $GLOBALS['i18n_init'] as $callback ) {
	$callback();
}

// The handle register_block_type() makes of an "editorScript": "file:…".
$expected = [];
foreach ( $GLOBALS['i18n_blocks'] as $block ) {
	$expected[ str_replace( '/', '-', $block['name'] ) . '-editor-script' ] = [ $domain, $root . '/languages' ];
}
i18n_chk(
	'the editor scripts of the three blocks are told domain and directory of their translations',
	count( $expected ) === 3 && $GLOBALS['i18n_scripts'] == $expected,
	'WordPress only looks for translations of a script after wp_set_script_translations(). Got: ' . json_encode( $GLOBALS['i18n_scripts'], JSON_UNESCAPED_SLASHES )
);
$no_file = [];
foreach ( $GLOBALS['i18n_scripts'] as $handle => [ $script_domain, $path ] ) {
	foreach ( glob( $root . '/languages/*-*.l10n.php' ) as $php_path ) {
		$locale = substr( basename( $php_path, '.l10n.php' ), strlen( $slug ) + 1 );
		if ( ! is_file( "{$path}/{$script_domain}-{$locale}-{$handle}.json" ) ) {
			$no_file[] = "{$script_domain}-{$locale}-{$handle}.json";
		}
	}
}
i18n_chk( 'and find a file there for every language', $no_file === [], implode( ', ', $no_file ) );

foreach ( glob( $root . '/languages/*-*.l10n.php' ) as $php_path ) {
	$locale   = substr( basename( $php_path, '.l10n.php' ), strlen( $slug ) + 1 );
	$messages = ( include $php_path )['messages'];
	$wrong    = [];
	$texts    = 0;

	foreach ( glob( $root . '/blocks/*/edit.js' ) as $script ) {
		$name = json_decode( (string) file_get_contents( dirname( $script ) . '/block.json' ), true )['name'];
		// The name load_script_textdomain() looks for: domain, locale, handle.
		$file = "{$root}/languages/{$slug}-{$locale}-" . str_replace( '/', '-', $name ) . '-editor-script.json';
		$data = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
		$got  = $data['locale_data']['messages'] ?? [];

		preg_match_all( "/__\(\s*'((?:[^'\\\\]|\\\\.)*)'\s*,\s*'" . preg_quote( $domain, '/' ) . "'/", (string) file_get_contents( $script ), $m );
		foreach ( array_unique( array_map( 'stripslashes', $m[1] ) ) as $text ) {
			$texts++;
			if ( ( $got[ $text ][0] ?? '' ) === '' || $got[ $text ][0] !== ( $messages[ $text ] ?? null ) ) {
				$wrong[] = basename( dirname( $script ) ) . ': ' . $text;
			}
		}
	}

	i18n_chk(
		$locale . ': every text of the block editor is translated, as in the .l10n.php',
		$texts > 20 && $wrong === [],
		count( $wrong ) . ' text(s) missing or old. Run `php tools/make-js-translations.php`. ' . implode( ' | ', array_slice( $wrong, 0, 5 ) )
	);
}

printf( "\n  %d passed, %d failed\n", $pass, $fail );

exit( $fail > 0 ? 1 : 0 );
