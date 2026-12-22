<?php
/**
 * Write the translation files for the block editor scripts.
 *
 *     php tools/make-js-translations.php          write them
 *     php tools/make-js-translations.php --check  only compare, exit 1 when one is missing or old
 *
 * One JSON file per script and locale, languages/{domain}-{locale}-{handle}.json,
 * the name wp_set_script_translations() looks for first. The texts come from the
 * __() calls in blocks/{block}/edit.js, the translations from the .l10n.php of
 * the locale. Not `wp i18n make-json`: it names the files after the hash of
 * blocks/{block}/edit.js, a file that is not the one WordPress loads, and takes the
 * JavaScript texts out of the .po files on the way.
 *
 * Run it after every change of languages/ or blocks/ (tests/test-i18n.php fails
 * otherwise).
 *
 * @package JPKCom_Post_Filter
 * @since 1.8.0
 */

declare(strict_types=1);

const DOMAIN = 'jpkcom-post-filter';

$root  = dirname( __DIR__ );
$check = in_array( '--check', $argv, true );
$old   = [];

foreach ( glob( $root . '/languages/' . DOMAIN . '-*.l10n.php' ) ?: [] as $catalogue ) {
	$locale   = substr( basename( $catalogue, '.l10n.php' ), strlen( DOMAIN ) + 1 );
	$compiled = include $catalogue;

	foreach ( glob( $root . '/blocks/*/edit.js' ) ?: [] as $script ) {
		// Like the handle WordPress makes of the block name in block.json.
		$block  = json_decode( (string) file_get_contents( dirname( $script ) . '/block.json' ), true );
		$handle = str_replace( '/', '-', $block['name'] ) . '-editor-script';

		preg_match_all( "/\\b__\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'" . DOMAIN . "'/", (string) file_get_contents( $script ), $m );

		$messages = [];
		foreach ( array_unique( array_map( 'stripslashes', $m[1] ) ) as $text ) {
			$translation = $compiled['messages'][ $text ] ?? '';
			if ( $translation !== '' ) {
				$messages[ $text ] = [ $translation ];
			}
		}
		ksort( $messages );

		$json = json_encode(
			[
				'domain'      => 'messages',
				'locale_data' => [
					'messages' => [ '' => [ 'domain' => 'messages', 'lang' => $locale, 'plural-forms' => $compiled['plural-forms'] ] ] + $messages,
				],
			],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
		) . "\n";

		$file = $root . '/languages/' . DOMAIN . '-' . $locale . '-' . $handle . '.json';
		if ( is_file( $file ) && file_get_contents( $file ) === $json ) {
			continue;
		}
		if ( $check ) {
			$old[] = basename( $file );
		} else {
			file_put_contents( $file, $json );
			echo basename( $file ) . ': ' . count( $messages ) . " texts\n";
		}
	}
}

if ( $old !== [] ) {
	echo 'Missing or old: ' . implode( ', ', $old ) . "\n";
	exit( 1 );
}
