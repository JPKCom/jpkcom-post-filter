<?php
/**
 * .htaccess sync – keeps the managed block in step with the settings
 *
 * The managed block (includes/htaccess-manager.php) may never be stricter
 * than the plugin, not even for one request: a server that rejects a URL the
 * plugin would answer with 200 or 301 breaks the site. So the block follows
 * every change of the inputs it is built from (spec 7):
 *
 * - A save of the General or Filter Groups page first brings the block to the
 *   UNION of the current and the submitted state - looser than either - and
 *   only then lets WordPress commit the option. After the commit the block is
 *   brought to the new state, which tightens it where the save tightened.
 * - When the block cannot be loosened (file not writable, markers damaged,
 *   .htaccess management no longer available) the save is refused: an error
 *   for the admin, and option and .htaccess both stay as they were.
 * - One save at a time (1.7.1, T9-d): a lock is held from the loosen step to
 *   the tighten step. A second save of General, Filter Groups or an import
 *   that starts meanwhile is refused - loosening from values the first save
 *   has not committed yet could leave the block stricter than what that save
 *   commits.
 * - Options outside the plugin that move the archive bases (page_for_posts,
 *   permalink_structure) sync after the commit; constants and filters change
 *   the effective values without any option event, so admin_init compares
 *   the hash in the file with the current one.
 *
 * WHY sanitize_option_*
 * ---------------------
 * It is the first filter of update_option(), and the only one add_option()
 * has at all: a first save goes update_option() -> add_option(). Priority 5 is
 * ahead of the settings sanitizer (10), which works on what is handed on here.
 *
 * Refusing works through the same filter: it hands on the stored value
 * instead of the submitted one, and a last filter on PHP_INT_MAX hands on
 * exactly the value update_option() compares against (get_option()) - the
 * sanitizer at 10 may have added keys to a partially stored array.
 * update_option() then sees no change and returns false without a hook
 * (wp-includes/option.php 7.1.3:923-925). add_option() sanitizes a second time
 * (:1113); a refused first save never gets there.
 *
 * @package   JPKCom_Post_Filter
 * @since     1.6.0
 */

declare(strict_types=1);

if ( ! defined( constant_name: 'ABSPATH' ) ) {
    exit;
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_is_managed' ) ) {
    /**
     * Has the admin set up the managed .htaccess block?
     *
     * Option `jpkcom_postfilter_htaccess_managed`: the absolute path of the
     * .htaccess resolved at Set up (jpkcom_postfilter_htaccess_file() uses it
     * from then on), '1' as written before that path was stored, or missing.
     * Never autoloaded.
     *
     * @since 1.6.0
     *
     * @return bool
     */
    function jpkcom_postfilter_htaccess_is_managed(): bool {
        $value = get_option( 'jpkcom_postfilter_htaccess_managed', '' );

        return is_string( $value ) && ( $value === '1' || str_ends_with( $value, '/.htaccess' ) );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_server_rule_union' ) ) {
    /**
     * Rule inputs that reject only what both of two states reject
     *
     * Strict only when both are; N = 0 (unlimited) when either is 0, else the
     * larger N; the larger group count; every position either state leaves
     * without a taxonomy. A different endpoint, fragment segment or set of
     * bases, a side without groups or a filtered verdict on either side leaves
     * no reject part at all - the patterns of one state say nothing about the
     * paths of the other.
     *
     * @since 1.6.0
     *
     * @param array<string, mixed> $old As returned by jpkcom_postfilter_server_rule_inputs().
     * @param array<string, mixed> $new Same shape.
     * @return array<string, mixed> Same shape, with its own hash.
     */
    function jpkcom_postfilter_server_rule_union( array $old, array $new ): array {
        $bases_of = static function ( array $inputs ): array {
            $bases = array_values( array_unique( array_map( 'strval', (array) ( $inputs['bases'] ?? [] ) ) ) );
            sort( $bases, SORT_STRING );
            return $bases;
        };

        $same_paths = (string) ( $old['endpoint'] ?? '' ) === (string) ( $new['endpoint'] ?? '' )
            && (string) ( $old['fragment'] ?? '' ) === (string) ( $new['fragment'] ?? '' )
            && $bases_of( $old ) === $bases_of( $new );

        $old_groups = (int) ( $old['groups'] ?? 0 );
        $new_groups = (int) ( $new['groups'] ?? 0 );
        $old_max    = (int) ( $old['max_per_group'] ?? 0 );
        $new_max    = (int) ( $new['max_per_group'] ?? 0 );
        $max        = ( $old_max <= 0 || $new_max <= 0 ) ? 0 : max( $old_max, $new_max );

        $skip = array_values( array_unique( array_map(
            'intval',
            array_merge( (array) ( $old['skip_positions'] ?? [] ), (array) ( $new['skip_positions'] ?? [] ) )
        ) ) );
        sort( $skip );

        $policy_filtered = array_values( array_unique( array_map(
            'strval',
            array_merge( (array) ( $old['policy_filtered'] ?? [] ), (array) ( $new['policy_filtered'] ?? [] ) )
        ) ) );

        $union = [
            'strict'           => ! empty( $old['strict'] ) && ! empty( $new['strict'] ) && $same_paths && $old_groups > 0 && $new_groups > 0,
            'max_per_group'    => $max,
            'groups'           => max( $old_groups, $new_groups ),
            'skip_positions'   => $skip,
            'reject_status'    => (int) ( $new['reject_status'] ?? $old['reject_status'] ?? 0 ),
            'endpoint'         => (string) ( $new['endpoint'] ?? '' ),
            'fragment'         => (string) ( $new['fragment'] ?? '' ),
            'bases'            => $bases_of( $new ),
            'verdict_filtered' => ! empty( $old['verdict_filtered'] ) || ! empty( $new['verdict_filtered'] ),
            'policy_filtered'  => $policy_filtered,
            'hash'             => '',
        ];

        $union['hash'] = jpkcom_postfilter_server_rule_hash( inputs: $union );

        return $union;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_server_policy_from_raw' ) ) {
    /**
     * The effective value a policy key will have once a raw form value is saved
     *
     * A constant wins (the sanitizer keeps the stored value, the getter reads
     * the constant). Otherwise the raw value, or the default when the form did
     * not send it, through jpkcom_postfilter_policy_sanitize() and the
     * `jpkcom_postfilter_{key}` filter, as jpkcom_postfilter_policy() resolves
     * it. For `max_filters_per_group` anything but a plain non-negative
     * integer counts as 0: the General sanitizer reads it with absint()
     * ("3abc" is 3, "abc" is 0) where policy_sanitize() falls back to the
     * default, and when unclear, the looser reading is the safe one.
     *
     * @since 1.6.0
     *
     * @param string               $key Policy key.
     * @param array<string, mixed> $raw Submitted General form values.
     * @return mixed
     */
    function jpkcom_postfilter_server_policy_from_raw( string $key, array $raw ): mixed {
        if ( jpkcom_postfilter_policy_locked( $key ) ) {
            return jpkcom_postfilter_policy( $key );
        }

        $value = array_key_exists( $key, $raw )
            ? $raw[ $key ]
            : ( jpkcom_postfilter_policy_definitions()[ $key ]['default'] ?? null );

        if ( $key === 'max_filters_per_group' ) {
            $plain = is_int( $value ) || ( is_string( $value ) && ctype_digit( trim( $value ) ) );
            $value = $plain ? (int) $value : 0;
        }

        $value = jpkcom_postfilter_policy_sanitize( $key, $value );

        /** This filter is documented in includes/url-policy.php */
        $value = apply_filters( 'jpkcom_postfilter_' . $key, $value );

        return jpkcom_postfilter_policy_sanitize( $key, $value );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_server_inputs_from_raw' ) ) {
    /**
     * The rule inputs a submitted, not yet sanitized option value will lead to
     *
     * Starts from the current inputs and replaces what the option decides.
     * Reads the raw value the way the settings sanitizers and the getters will:
     *
     * - General: strict URLs, N and reject status as
     *   jpkcom_postfilter_server_policy_from_raw() resolves them, the endpoint
     *   through sanitize_title() like the sanitizer, the archive bases of the
     *   submitted post types.
     * - Filter Groups: the enabled groups in `order`, their taxonomies (an empty
     *   one is dropped where the plugin's sanitizer will run and becomes a
     *   position without taxonomy where it will not) and their post types.
     *
     * With `$sanitized` false the value is read the way the getters read a
     * stored value (a missing post type list is the default `post`, a group
     * without taxonomy keeps its position) - that is how the stored value of
     * the option is turned into inputs, too.
     *
     * @since 1.6.0
     *
     * @param string    $option    `jpkcom_postfilter_general` or `jpkcom_postfilter_filter_groups`.
     * @param mixed     $raw       Value as handed to update_option().
     * @param bool|null $sanitized Will the plugin's settings sanitizer process `$raw`? Null: whether it is hooked.
     * @return array<string, mixed> Same shape as jpkcom_postfilter_server_rule_inputs().
     */
    function jpkcom_postfilter_server_inputs_from_raw( string $option, mixed $raw, ?bool $sanitized = null ): array {
        $inputs = jpkcom_postfilter_server_rule_inputs();
        $raw    = is_array( $raw ) ? $raw : [];

        if ( $sanitized === null ) {
            $sanitizer = 'jpkcom_postfilter_sanitize_' . substr( $option, strlen( 'jpkcom_postfilter_' ) ) . '_settings';
            $sanitized = has_filter( 'sanitize_option_' . $option, $sanitizer ) !== false;
        }

        // Post type slugs out of whatever was submitted: scalars only.
        $slugs = static fn( mixed $list ): array => array_map(
            static fn( mixed $pt ): string => sanitize_key( (string) $pt ),
            array_filter( (array) $list, 'is_scalar' )
        );

        $enabled_post_types = $slugs( jpkcom_postfilter_settings_get( 'general', 'enabled_post_types', [ 'post' ] ) );
        $groups             = jpkcom_postfilter_get_filter_groups_enabled();

        if ( $option === 'jpkcom_postfilter_general' ) {
            $inputs['strict']        = (bool) jpkcom_postfilter_server_policy_from_raw( key: 'strict_urls', raw: $raw );
            $inputs['max_per_group'] = (int) jpkcom_postfilter_server_policy_from_raw( key: 'max_filters_per_group', raw: $raw );
            $inputs['reject_status'] = (int) jpkcom_postfilter_server_policy_from_raw( key: 'reject_status', raw: $raw );

            $endpoint = is_scalar( $raw['url_endpoint'] ?? null ) ? (string) $raw['url_endpoint'] : JPKCOM_POSTFILTER_URL_ENDPOINT;
            $endpoint = sanitize_key( sanitize_title( $endpoint ) );
            $inputs['endpoint'] = $endpoint !== '' ? $endpoint : sanitize_key( JPKCOM_POSTFILTER_URL_ENDPOINT );

            if ( isset( $raw['enabled_post_types'] ) && is_array( $raw['enabled_post_types'] ) ) {
                $enabled_post_types = $slugs( $raw['enabled_post_types'] );
                if ( $sanitized ) {
                    $selectable         = jpkcom_postfilter_selectable_post_types( 'enabled_post_types' );
                    $enabled_post_types = array_filter( $enabled_post_types, static fn( string $pt ): bool => isset( $selectable[ $pt ] ) );
                }
            } elseif ( $sanitized ) {
                $enabled_post_types = [];   // the sanitizer reads a missing checkbox list as "none"
            } else {
                $enabled_post_types = [ 'post' ];   // stored without the key: the getter's default
            }
        } elseif ( $option === 'jpkcom_postfilter_filter_groups' ) {
            $groups = [];
            foreach ( (array) ( $raw['groups'] ?? [] ) as $group ) {
                if ( ! is_array( $group ) || ! (bool) ( $group['enabled'] ?? true ) ) {
                    continue;
                }
                $taxonomy = is_scalar( $group['taxonomy'] ?? null ) ? (string) $group['taxonomy'] : '';
                $taxonomy = sanitize_key( $taxonomy );
                if ( $taxonomy === '' && $sanitized ) {
                    continue;
                }
                $group['taxonomy'] = $taxonomy;
                $groups[]          = $group;
            }
            usort( $groups, static fn( array $a, array $b ): int => (int) ( $a['order'] ?? 0 ) <=> (int) ( $b['order'] ?? 0 ) );

            $inputs['groups']         = count( $groups );
            $inputs['skip_positions'] = [];
            foreach ( array_values( $groups ) as $position => $group ) {
                if ( $group['taxonomy'] === '' ) {
                    $inputs['skip_positions'][] = $position;
                }
            }
        }

        // Same list as jpkcom_postfilter_routable_post_types(), from the prospective values.
        $post_types = $enabled_post_types;
        foreach ( $groups as $group ) {
            $post_types = array_merge( $post_types, $slugs( $group['post_types'] ?? [] ) );
        }
        $inputs['bases'] = jpkcom_postfilter_server_rule_bases( post_types: array_values( array_unique( array_filter( $post_types ) ) ) );

        $inputs['hash'] = jpkcom_postfilter_server_rule_hash( inputs: $inputs );

        return $inputs;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_apply' ) ) {
    /**
     * Bring the managed block in the file to the given inputs
     *
     * Writes the block, or removes it when the inputs have no reject part
     * (strict URLs off, a filtered verdict, ...): an empty managed block has
     * nothing to say. The option `jpkcom_postfilter_htaccess_managed` stays
     * either way, so the block comes back when there is a reject part again.
     *
     * @since 1.6.0
     *
     * @param string               $file   Path of the .htaccess.
     * @param array<string, mixed> $inputs Rule inputs.
     * @return bool True when the file holds exactly that afterwards.
     */
    function jpkcom_postfilter_htaccess_apply( string $file, array $inputs ): bool {
        $block = jpkcom_postfilter_htaccess_block( inputs: $inputs );

        if ( $block === '' ) {
            return jpkcom_postfilter_htaccess_remove( file: $file );
        }

        return jpkcom_postfilter_htaccess_write( file: $file, block: $block );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_sync' ) ) {
    /**
     * Write the managed block for the given (default: current) inputs
     *
     * Only when the admin set the block up and the plugin may manage the
     * .htaccess on this site. The current inputs are read from the database
     * (jpkcom_postfilter_settings_refresh()): this request may have loaded its
     * options before another request saved.
     *
     * Nothing is written while another request holds the save lock (M-1):
     * that request is between its loosen and its tighten, the block is its
     * union, and this request may still read the values from before that
     * save - writing them could leave the block stricter than what that save
     * commits. Its own tighten writes the current state. The holder itself
     * syncs as before (its tighten goes through here).
     *
     * @since 1.6.0
     * @since 1.7.1 Returns false while another request holds the save lock.
     *
     * @param array<string, mixed>|null $inputs Rule inputs, null for the current ones.
     * @return bool True when the block was brought to the inputs.
     */
    function jpkcom_postfilter_htaccess_sync( ?array $inputs = null ): bool {
        if ( ! jpkcom_postfilter_htaccess_is_managed() || ! jpkcom_postfilter_htaccess_available()['ok'] ) {
            return false;
        }
        if ( jpkcom_postfilter_htaccess_save_locked_elsewhere() ) {
            return false;
        }
        // Right after an update OPcache can still hold the old settings.php,
        // without this function: the next admin page or request does it.
        if ( $inputs === null && ! function_exists( function: 'jpkcom_postfilter_settings_refresh' ) ) {
            return false;
        }

        if ( $inputs === null ) {
            jpkcom_postfilter_settings_refresh();
            $inputs = jpkcom_postfilter_server_rule_inputs();
        }

        return jpkcom_postfilter_htaccess_apply( file: jpkcom_postfilter_htaccess_file(), inputs: $inputs );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_without_refusal' ) ) {
    /**
     * Run a callback during which a loosening save is never refused
     *
     * For the 1.6.0 migration (jpkcom_postfilter_migrate_pin_per_group_cap()):
     * it must not be lost because the .htaccess is read-only at that moment -
     * the version marker is updated right after it, so it would never run
     * again. The block is still loosened when it can be, and the version-change
     * sync and the admin_init hash comparison try again afterwards.
     *
     * Without an argument: whether such a callback is running.
     *
     * @since 1.6.0
     *
     * @param callable|null $callback Callback to run.
     * @return mixed The callback's return value, or the flag.
     */
    function jpkcom_postfilter_htaccess_without_refusal( ?callable $callback = null ): mixed {
        static $depth = 0;

        if ( $callback === null ) {
            return $depth > 0;
        }

        $depth++;
        try {
            return $callback();
        } finally {
            $depth--;
        }
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_refused' ) ) {
    /**
     * Was the last save of an option refused in this request?
     *
     * @since 1.6.0
     *
     * @param string    $option Option name.
     * @param bool|null $set    New state, or null to read.
     * @return bool
     */
    function jpkcom_postfilter_htaccess_refused( string $option, ?bool $set = null ): bool {
        static $refused = [];

        if ( $set !== null ) {
            $refused[ $option ] = $set;
        }

        return $refused[ $option ] ?? false;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_server_reads' ) ) {
    /**
     * May the web server read .htaccess?
     *
     * False only when SERVER_SOFTWARE positively names a server that never
     * reads it - nginx, Caddy, FrankenPHP, Ferron: a leftover managed block is
     * inert there. Everything else counts as reading it (ruling R22, which
     * replaces R17's "unknown server"): an empty SERVER_SOFTWARE is what
     * php-cli under WP-CLI or a system cron has on an Apache site, and when
     * in doubt a block has to count as active.
     *
     * @since 1.6.0
     *
     * @return bool
     */
    function jpkcom_postfilter_htaccess_server_reads(): bool {
        $software = isset( $_SERVER['SERVER_SOFTWARE'] ) && is_string( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( $_SERVER['SERVER_SOFTWARE'] ) : '';

        foreach ( [ 'nginx', 'caddy', 'frankenphp', 'ferron' ] as $ignores ) {
            if ( str_contains( $software, $ignores ) ) {
                return false;
            }
        }

        return true;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_as_strict_as' ) ) {
    /**
     * Is the block in the file exactly as strict as the given inputs?
     *
     * The `# rule` hash of the block against the hash of the inputs, with the
     * reject status left out of the comparison (ruling R20): a block that
     * answers 410 where the settings now say 404 rejects the same URLs, so it
     * cannot be stricter. A block below WordPress's never counts.
     *
     * @since 1.6.0
     *
     * @param array<string, mixed> $state  As returned by jpkcom_postfilter_htaccess_state().
     * @param array<string, mixed> $inputs Rule inputs.
     * @return bool
     */
    function jpkcom_postfilter_htaccess_as_strict_as( array $state, array $inputs ): bool {
        if ( ! $state['managed'] || $state['hash'] === null || $state['misplaced'] ) {
            return false;
        }

        return jpkcom_postfilter_htaccess_hash_rejects_as( hash: $state['hash'], inputs: $inputs );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_hash_rejects_as' ) ) {
    /**
     * Does a rule hash stand for the same rejects as the given inputs?
     *
     * The hash of the inputs, with the reject status left out of the
     * comparison (ruling R20): 404 and 410 reject the same URLs.
     *
     * The hash these inputs had before R161-4 counts too - without the
     * `dropped` part (M-4). A 1.6.0 block for a layout over the size guard's
     * limits carries it, and its rules are the current ones plus the rule the
     * guard now leaves out, which rejects only what the plugin rejects as
     * well: never stricter. Without this, every save on a read-only .htaccess
     * with such a block was refused as `not-writable`, even one that loosens
     * nothing. For every other layout nothing is dropped and the two hashes
     * are the same.
     *
     * @since 1.7.1
     *
     * @param string               $hash   A rule hash (12 hex characters).
     * @param array<string, mixed> $inputs Rule inputs.
     * @return bool
     */
    function jpkcom_postfilter_htaccess_hash_rejects_as( string $hash, array $inputs ): bool {
        $statuses = array_unique( [ (int) ( $inputs['reject_status'] ?? 0 ), 404, 410 ] );
        // The status shapes no pattern: decide the dropped ones once.
        $dropped = jpkcom_postfilter_server_patterns_dropped( inputs: $inputs );
        foreach ( $statuses as $status ) {
            $inputs['reject_status'] = $status;
            if ( jpkcom_postfilter_server_rule_hash( inputs: $inputs, dropped: $dropped ) === $hash ) {
                return true;
            }
            if ( $dropped !== [] && jpkcom_postfilter_server_rule_hash( inputs: $inputs, dropped: [] ) === $hash ) {
                return true;
            }
        }

        return false;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_loosen' ) ) {
    /**
     * Make sure the .htaccess is no stricter than the given inputs
     *
     * Writing a looser block, like removing one, is always safe, so it is
     * attempted whenever the file holds a managed block and is writable -
     * whatever jpkcom_postfilter_htaccess_available() says and whatever
     * SERVER_SOFTWARE names (empty under WP-CLI). Where the plugin may manage
     * the file, a missing block is written, too.
     *
     * True when the block was brought to the inputs, already is as strict as
     * them, the file holds no managed block that could be stricter, or the
     * server positively does not read .htaccess (nothing more is done; the
     * block stays for the Remove action and deactivation). False, with a
     * reason, when a managed block (or markers that no longer pair up) stays
     * stricter on a server that may read it (ruling R22).
     *
     * An orphaned block (managed markers in the file, option gone - e.g. a
     * deactivation that could not remove it) is not brought to the inputs but
     * removed: nothing would keep it in step afterwards.
     *
     * A write that failed half way and could not be undone
     * (jpkcom_postfilter_htaccess_last_error() `rollback-failed`) is reported
     * as `write-unrestored` ahead of every other reason: the file may be
     * incomplete, and the admin has to check it, not just retry (T8-a).
     *
     * A file that exists but cannot be read (T9-e) holds a block nobody can
     * see, possibly stricter than anything: `not-readable`, like damaged
     * markers - unless `$current` is given and the inputs reject exactly what
     * it rejects (the save loosens nothing, so whatever the block is, it is
     * not made stricter than the plugin by this save).
     *
     * @since 1.6.0
     *
     * @param array<string, mixed>      $inputs  Rule inputs (usually a union).
     * @param bool                      $orphan  The block is in the file without the managed option.
     * @param array<string, mixed>|null $current Inputs the plugin runs with before the save (1.7.1).
     * @return array{ok: bool, reason: string} Reason: `write-unrestored`, `damaged`, `not-readable`, `manual-block`, `not-writable` or `write-failed`.
     */
    function jpkcom_postfilter_htaccess_loosen( array $inputs, bool $orphan = false, ?array $current = null ): array {
        $ok    = [ 'ok' => true, 'reason' => '' ];
        $file  = jpkcom_postfilter_htaccess_file();
        $state = jpkcom_postfilter_htaccess_state( file: $file );

        // apply() can fail without reaching modify(); no earlier failure may count.
        jpkcom_postfilter_htaccess_last_error( set: '' );

        if ( $orphan ) {
            if ( jpkcom_postfilter_htaccess_remove( file: $file ) ) {
                return $ok;
            }
        } elseif ( ( $state['managed'] && $state['writable'] ) || jpkcom_postfilter_htaccess_available()['ok'] ) {
            if ( jpkcom_postfilter_htaccess_apply( file: $file, inputs: $inputs ) ) {
                return $ok;
            }
        }
        $unrestored = jpkcom_postfilter_htaccess_last_error() === 'rollback-failed';

        // A block on a server that never reads it cannot be stricter than the plugin.
        if ( ! jpkcom_postfilter_htaccess_server_reads() ) {
            return $ok;
        }

        if ( $unrestored ) {
            return [ 'ok' => false, 'reason' => 'write-unrestored' ];
        }

        $state = jpkcom_postfilter_htaccess_state( file: $file );

        if ( $state['damaged'] ) {
            return [ 'ok' => false, 'reason' => 'damaged' ];
        }
        if ( $state['exists'] && ! $state['readable'] ) {
            $loosens = $current === null || ! jpkcom_postfilter_htaccess_hash_rejects_as( hash: (string) ( $current['hash'] ?? '' ), inputs: $inputs );
            return $loosens ? [ 'ok' => false, 'reason' => 'not-readable' ] : $ok;
        }
        if ( ! $state['managed'] ) {
            return $ok;
        }
        // Already as strict as these inputs (a tightening save on a read-only file).
        if ( jpkcom_postfilter_htaccess_as_strict_as( state: $state, inputs: $inputs ) ) {
            return $ok;
        }

        if ( $state['manual'] ) {
            $reason = 'manual-block';
        } elseif ( ! $state['writable'] ) {
            $reason = 'not-writable';
        } else {
            $reason = 'write-failed';
        }

        return [ 'ok' => false, 'reason' => $reason ];
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_refusal_message' ) ) {
    /**
     * The error shown when a save is refused
     *
     * @since 1.6.0
     *
     * The sentence that says what to do depends on the reason: damaged
     * markers are fixed by hand, a manual block next to the managed one is
     * deleted, a read-only file is made writable, an unreadable one readable.
     *
     * @param string $reason `busy`, `db-error`, `write-unrestored`, `damaged`, `not-readable`, `manual-block`, `not-writable`, `write-failed`, or a reason from jpkcom_postfilter_htaccess_available().
     * @return string
     */
    function jpkcom_postfilter_htaccess_refusal_message( string $reason ): string {
        if ( $reason === 'busy' ) {
            return __( 'Settings not saved: another save of the JPKCom Post Filter settings is updating the .htaccess rules at this moment, and two saves at once could leave the rules stricter than the plugin. Wait a few seconds, then save again.', 'jpkcom-post-filter' );
        }
        if ( $reason === 'db-error' ) {
            return __( 'Settings not saved: the database answered with an error when the plugin tried to reserve the .htaccess rules for this save, so it could not rule out a second save at the same time. Check the database (the options table), then save again.', 'jpkcom-post-filter' );
        }

        $reasons = [
            'write-unrestored'     => __( 'writing the file failed, and its previous content could not be put back', 'jpkcom-post-filter' ),
            'not-writable'         => __( 'the file is not writable', 'jpkcom-post-filter' ),
            'not-readable'         => __( 'the file is not readable', 'jpkcom-post-filter' ),
            'no-file'              => __( 'the file does not exist', 'jpkcom-post-filter' ),
            'manual-block'         => __( 'it also contains a manually inserted block', 'jpkcom-post-filter' ),
            'file-mods-disallowed' => __( 'DISALLOW_FILE_MODS is set', 'jpkcom-post-filter' ),
            'multisite'            => __( 'this is a multisite network', 'jpkcom-post-filter' ),
            'litespeed'            => __( 'the server is LiteSpeed', 'jpkcom-post-filter' ),
            'not-apache'           => __( 'the server does not report itself as Apache', 'jpkcom-post-filter' ),
            'damaged'              => __( 'its JPKCom Post Filter markers do not pair up', 'jpkcom-post-filter' ),
        ];
        $why = $reasons[ $reason ] ?? __( 'writing the file failed', 'jpkcom-post-filter' );

        // What fixes it depends on the reason: chmod does not repair markers (D3).
        $remedy = match ( $reason ) {
            'write-unrestored' => __( 'The .htaccess may be incomplete: check it now and repair it by hand, or restore it from a backup - while Apache cannot parse it, it answers every request with an error. Then save again.', 'jpkcom-post-filter' ),
            'damaged'          => __( 'Fix the file by hand: every # BEGIN JPKCom Post Filter line needs its own # END JPKCom Post Filter line, and WordPress\'s block (# BEGIN WordPress to # END WordPress) must stay outside it. Or delete the JPKCom Post Filter lines. Then save again.', 'jpkcom-post-filter' ),
            'manual-block'     => __( 'Delete one of the two blocks - the one inserted by hand (# BEGIN JPKCom Post Filter (manual)) or the managed one - then save again.', 'jpkcom-post-filter' ),
            'not-readable'     => __( 'Make the .htaccess readable and writable for the web server user, or remove the JPKCom Post Filter block from it, then save again.', 'jpkcom-post-filter' ),
            'not-writable', 'no-file' => __( 'Make the .htaccess writable, or remove the JPKCom Post Filter block from it, then save again.', 'jpkcom-post-filter' ),
            default            => __( 'Check the .htaccess (permissions, free disk space), or remove the JPKCom Post Filter block from it, then save again.', 'jpkcom-post-filter' ),
        };

        $message = sprintf(
            /* translators: %s: why the .htaccess could not be changed, e.g. "the file is not writable" */
            __( 'Settings not saved: the JPKCom Post Filter rules in .htaccess could not be updated to match the new settings (%s), and with the old rules the server could reject filter pages the plugin serves.', 'jpkcom-post-filter' ),
            $why
        );

        return $message . ' ' . $remedy;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_request_id' ) ) {
    /**
     * A token for this request, to tell its save lock from another request's
     *
     * @since 1.7.1
     *
     * @return string 16 hex characters, the same for the whole request.
     */
    function jpkcom_postfilter_htaccess_request_id(): string {
        static $id = '';

        if ( $id === '' ) {
            $id = bin2hex( random_bytes( 8 ) );
        }

        return $id;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_save_lock_row' ) ) {
    /**
     * The save lock as it is in the database: [ row value, since, owner ]
     *
     * Read past the options cache - another request writes the row, and a
     * cached "no such option" from earlier in this request would hide it.
     *
     * @since 1.7.1
     *
     * @return array{0: string, 1: int, 2: string}|null Null when nobody holds it (or there is no database).
     */
    function jpkcom_postfilter_htaccess_save_lock_row(): ?array {
        global $wpdb;

        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return null;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name only
        $value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s LIMIT 1", 'jpkcom_postfilter_htaccess_save_lock' ) );
        if ( ! is_string( $value ) ) {
            return null;
        }

        $parts = explode( '|', $value, 2 );

        return [ $value, (int) $parts[0], $parts[1] ?? '' ];
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_save_lock_taken' ) ) {
    /**
     * Has this request taken the save lock (and not released it yet)?
     *
     * Keeps jpkcom_postfilter_htaccess_save_unlock() from sending a query on
     * every option event of a request that never took it.
     *
     * @since 1.7.1
     *
     * @param bool|null $set New state, or null to read.
     * @return bool
     */
    function jpkcom_postfilter_htaccess_save_lock_taken( ?bool $set = null ): bool {
        static $taken = [];

        // Keyed by the request id: one per request in WordPress, and the
        // tests play two requests in one process.
        $rid = jpkcom_postfilter_htaccess_request_id();
        if ( $set !== null ) {
            $taken[ $rid ] = $set;
        }

        return $taken[ $rid ] ?? false;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_save_lock' ) ) {
    /**
     * Take the save lock, held from the loosen step to the tighten step (T9-d)
     *
     * Two saves at once break "never stricter": B loosens from the values A
     * has not committed yet and can write a block stricter than what A then
     * commits. So one save at a time - for a managed block only; a site
     * without one sends no query.
     *
     * The option `jpkcom_postfilter_htaccess_save_lock` holds
     * "<time>|<request id>", inserted with INSERT IGNORE like core's
     * WP_Upgrader::create_lock(): the row either goes in or it is there
     * already, nothing in between. The request holding it may take it again
     * (add_option() sanitizes a second time, an import saves two options).
     * Released after the tighten (jpkcom_postfilter_htaccess_after_save()),
     * on a refusal, after an import, and at the latest by a shutdown function
     * - which PHP runs after a fatal error, too. A lock older than a minute
     * belongs to a request that died without even that (killed); it is
     * taken over, atomically, so two takers cannot both win.
     *
     * Without $wpdb (never the case in WordPress) there is nothing to lock
     * with, and the save goes on.
     *
     * A statement that fails (`$wpdb->last_error`, a false result) is not
     * another request's lock: INSERT IGNORE turns a duplicate key into a
     * warning, so an error means the options table could not be used. That
     * is `db-error` (M-6) - before, it ended as `busy`, and the admin was told
     * to wait for a save that did not exist.
     *
     * @since 1.7.1
     *
     * @return string '' when this request holds it now, `busy` when another
     *                request holds it, `db-error` when a statement failed.
     */
    function jpkcom_postfilter_htaccess_save_lock(): string {
        global $wpdb;
        static $shutdown = false;

        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return '';
        }

        $name   = 'jpkcom_postfilter_htaccess_save_lock';
        $mine   = jpkcom_postfilter_htaccess_request_id();
        $now    = time();
        $value  = $now . '|' . $mine;
        $taken  = false;
        $failed = static fn( mixed $result ): bool => $result === false || (string) ( $wpdb->last_error ?? '' ) !== '';

        // Twice: the holder may release it between the INSERT and the SELECT.
        for ( $try = 0; $try < 2 && ! $taken; $try++ ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name only
            $inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'off' )", $name, $value ) );
            if ( $failed( $inserted ) ) {
                return 'db-error';
            }
            if ( (int) $inserted === 1 ) {
                $taken = true;
                break;
            }

            $row = jpkcom_postfilter_htaccess_save_lock_row();
            if ( (string) ( $wpdb->last_error ?? '' ) !== '' ) {
                return 'db-error';
            }
            if ( $row === null ) {
                continue;
            }
            [ $held, $since, $owner ] = $row;

            if ( $owner === $mine ) {
                jpkcom_postfilter_htaccess_save_lock_taken( set: true );
                return '';
            }
            if ( $since > $now - 60 ) {
                return 'busy';
            }

            // Stale: replace exactly that value, so of two takers only one wins.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name only
            $updated = $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s", $value, $name, $held ) );
            if ( $failed( $updated ) ) {
                return 'db-error';
            }
            $taken = (int) $updated === 1;
            break;
        }

        if ( $taken ) {
            jpkcom_postfilter_htaccess_save_lock_taken( set: true );
            if ( ! $shutdown ) {
                $shutdown = true;
                register_shutdown_function( 'jpkcom_postfilter_htaccess_save_unlock', true );
            }
        }

        return $taken ? '' : 'busy';
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_save_unlock' ) ) {
    /**
     * Release the save lock, if this request holds it
     *
     * Deletes exactly the value this request wrote: a lock another request
     * has taken over meanwhile stays. While an import holds it
     * (jpkcom_postfilter_htaccess_save_lock_held()) only `$force` - the
     * shutdown function - releases it.
     *
     * @since 1.7.1
     *
     * @param bool $force Release a lock held for an import, too.
     * @return void
     */
    function jpkcom_postfilter_htaccess_save_unlock( bool $force = false ): void {
        global $wpdb;

        if ( ! jpkcom_postfilter_htaccess_save_lock_taken() ) {
            return;
        }
        // Held for a whole import (M-5): only its end - or the shutdown
        // function, after a fatal error in between - lets it go.
        if ( jpkcom_postfilter_htaccess_save_lock_held() && ! $force ) {
            return;
        }
        jpkcom_postfilter_htaccess_save_lock_held( set: false );

        $row = jpkcom_postfilter_htaccess_save_lock_row();
        // The SELECT failed: nothing is known, so the flag stays and the
        // shutdown function tries again - read as "gone", the row stayed
        // until it went stale, and every save waited out the minute (d3).
        if ( (string) ( $wpdb->last_error ?? '' ) !== '' ) {
            return;
        }
        // Gone, or taken over by another request once ours went stale: either
        // way this request holds nothing any more (M-6 - the flag stayed set
        // after a takeover, and every later option event sent a query).
        jpkcom_postfilter_htaccess_save_lock_taken( set: false );
        if ( $row === null || $row[2] !== jpkcom_postfilter_htaccess_request_id() ) {
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name only
        $wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE `option_name` = %s AND `option_value` = %s", 'jpkcom_postfilter_htaccess_save_lock', $row[0] ) );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_save_locked_elsewhere' ) ) {
    /**
     * Is another request between its loosen and its tighten right now?
     *
     * A SELECT that fails counts as "yes" (d3): the callers - the syncs, Set
     * up, the admin_init resync - then write nothing, which is never stricter.
     * Read as "no", they wrote the block from values a running save may be
     * about to loosen.
     *
     * @since 1.7.1
     *
     * @return bool
     */
    function jpkcom_postfilter_htaccess_save_locked_elsewhere(): bool {
        global $wpdb;

        $row = jpkcom_postfilter_htaccess_save_lock_row();
        if ( isset( $wpdb ) && is_object( $wpdb ) && (string) ( $wpdb->last_error ?? '' ) !== '' ) {
            return true;
        }

        return $row !== null && $row[2] !== jpkcom_postfilter_htaccess_request_id() && $row[1] > time() - 60;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_guarded' ) ) {
    /**
     * Is there a block a save has to keep in step - and lock for?
     *
     * The option `jpkcom_postfilter_htaccess_managed`, or managed markers in
     * the file without it (a removal that failed must not leave a block
     * nothing guards).
     *
     * @since 1.7.1
     *
     * @return array{guarded: bool, managed: bool} `managed`: the option says so.
     */
    function jpkcom_postfilter_htaccess_guarded(): array {
        if ( jpkcom_postfilter_htaccess_is_managed() ) {
            return [ 'guarded' => true, 'managed' => true ];
        }
        $state = jpkcom_postfilter_htaccess_state( file: jpkcom_postfilter_htaccess_file() );

        return [ 'guarded' => $state['managed'] || $state['damaged'], 'managed' => false ];
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_save_lock_held' ) ) {
    /**
     * Is the save lock held for a whole import right now?
     *
     * While it is, the release points of a single save (after the tighten,
     * after one option of the import) leave the lock alone;
     * jpkcom_postfilter_htaccess_import_end() releases it.
     *
     * @since 1.7.1
     *
     * @param bool|null $set New state, or null to read.
     * @return bool
     */
    function jpkcom_postfilter_htaccess_save_lock_held( ?bool $set = null ): bool {
        static $held = [];

        // Keyed by the request id: the tests play two requests in one process.
        $rid = jpkcom_postfilter_htaccess_request_id();
        if ( $set !== null ) {
            $held[ $rid ] = $set;
        }

        return $held[ $rid ] ?? false;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_import_begin' ) ) {
    /**
     * Take the save lock for a whole import, before its first option (M-5)
     *
     * An import saves General and Filter Groups one after the other. Taken
     * and released per option, the lock was free in between: another save
     * could take it, and the import was refused half way - General imported,
     * Filter Groups not. Now it is taken once and held until
     * jpkcom_postfilter_htaccess_import_end(); when another request holds it
     * (or the lock statement fails), the whole import is refused: an error
     * for `$setting`, nothing imported.
     *
     * Nothing to lock - no General or Filter Groups in the data, or no block
     * to guard - is true without a query.
     *
     * @since 1.7.1
     *
     * @param array<string, mixed> $data    The decoded import, group => settings.
     * @param string               $setting Settings error slug.
     * @return bool True when the import may run.
     */
    function jpkcom_postfilter_htaccess_import_begin( array $data, string $setting ): bool {
        $shapes_rule = ( isset( $data['general'] ) && is_array( $data['general'] ) )
            || ( isset( $data['filter_groups'] ) && is_array( $data['filter_groups'] ) );
        if ( ! $shapes_rule || ! jpkcom_postfilter_htaccess_guarded()['guarded'] ) {
            return true;
        }

        $lock = jpkcom_postfilter_htaccess_save_lock();
        if ( $lock === '' ) {
            jpkcom_postfilter_htaccess_save_lock_held( set: true );
            return true;
        }

        if ( function_exists( function: 'add_settings_error' ) ) {
            add_settings_error( $setting, 'jpkcom_postfilter_htaccess', jpkcom_postfilter_htaccess_refusal_message( reason: $lock ), 'error' );
        }

        return false;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_import_end' ) ) {
    /**
     * Release the save lock an import held (M-5)
     *
     * @since 1.7.1
     *
     * @return void
     */
    function jpkcom_postfilter_htaccess_import_end(): void {
        jpkcom_postfilter_htaccess_save_lock_held( set: false );
        jpkcom_postfilter_htaccess_save_unlock();
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_prepare_save' ) ) {
    /**
     * Loosen the block for a submitted option value, before it is committed
     *
     * Writes union( current, prospective ) when the block is managed, and
     * removes an orphaned managed block (markers in the file without the
     * option). On failure adds a settings error for `$setting` (default: the
     * messages of the option's admin page), a warning under WP-CLI - or,
     * otherwise outside wp-admin, a debug log line - and returns false: the
     * caller must then not save. Inside
     * jpkcom_postfilter_htaccess_without_refusal() it never returns false.
     *
     * First it takes the save lock (jpkcom_postfilter_htaccess_save_lock());
     * while another request holds it, the save is refused with reason `busy`
     * and nothing is written (T9-d).
     *
     * @since 1.6.0
     *
     * @param string $option  Option name.
     * @param mixed  $raw     Submitted value.
     * @param string $setting Settings error slug, '' for "{$option}_messages".
     * @return bool True when the value may be saved.
     */
    function jpkcom_postfilter_htaccess_prepare_save( string $option, mixed $raw, string $setting = '' ): bool {
        // Layout and cache settings do not shape the rule.
        if ( ! in_array( $option, [ 'jpkcom_postfilter_general', 'jpkcom_postfilter_filter_groups' ], true ) ) {
            return true;
        }
        // Managed: the option, or managed markers in the file without it (a
        // removal that failed must not leave a block nothing guards).
        $guarded = jpkcom_postfilter_htaccess_guarded();
        if ( ! $guarded['guarded'] ) {
            return true;
        }
        $managed = $guarded['managed'];

        // Taken inside jpkcom_postfilter_htaccess_without_refusal() too; only
        // its answer does not count there.
        $lock = jpkcom_postfilter_htaccess_save_lock();
        if ( $lock !== '' && ! jpkcom_postfilter_htaccess_without_refusal() ) {
            $result = [ 'ok' => false, 'reason' => $lock ];
        } else {
            // "Current" from the database, not from the options this request
            // loaded at its start: the save that held the lock before this
            // one may have changed the other group since. Twice over - what
            // the plugin runs with and what is stored -, as they differ while
            // the settings file of 1.7.3 is taken over
            // (includes/settings-migration.php).
            jpkcom_postfilter_settings_refresh();
            $current = jpkcom_postfilter_server_rule_union(
                old: jpkcom_postfilter_server_rule_inputs(),
                new: jpkcom_postfilter_server_inputs_from_raw( option: $option, raw: get_option( $option ), sanitized: false )
            );
            $union   = jpkcom_postfilter_server_rule_union(
                old: $current,
                new: jpkcom_postfilter_server_inputs_from_raw( option: $option, raw: $raw )
            );
            $result  = jpkcom_postfilter_htaccess_loosen( inputs: $union, orphan: ! $managed, current: $current );
        }

        if ( $result['ok'] || jpkcom_postfilter_htaccess_without_refusal() ) {
            return true;
        }

        $message = jpkcom_postfilter_htaccess_refusal_message( reason: $result['reason'] );
        if ( function_exists( function: 'add_settings_error' ) ) {
            $slug = $setting !== '' ? $setting : $option . '_messages';
            add_settings_error( $slug, 'jpkcom_postfilter_htaccess', $message, 'error' );
        }
        if ( defined( constant_name: 'WP_CLI' ) && WP_CLI && class_exists( class: 'WP_CLI' ) ) {
            // `wp option update` only says "Could not update option" otherwise.
            WP_CLI::warning( $message );
        } elseif ( ! function_exists( function: 'add_settings_error' ) && function_exists( function: 'jpkcom_postfilter_debug_log' ) ) {
            jpkcom_postfilter_debug_log( $message, [ 'option' => $option, 'reason' => $result['reason'] ] );
        }

        return false;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_before_save' ) ) {
    /**
     * sanitize_option_{option}, priority 5: loosen first, or refuse
     *
     * On refusal the stored value is handed on, so the sanitizer at 10 works
     * on the old state; jpkcom_postfilter_htaccess_settle_refusal() on
     * PHP_INT_MAX finishes the refusal.
     *
     * @since 1.6.0
     *
     * @param mixed  $value  Submitted value.
     * @param string $option Option name.
     * @return mixed
     */
    function jpkcom_postfilter_htaccess_before_save( mixed $value, string $option = '' ): mixed {
        jpkcom_postfilter_htaccess_refused( $option, false );

        if ( jpkcom_postfilter_htaccess_prepare_save( option: $option, raw: $value ) ) {
            return $value;
        }

        jpkcom_postfilter_htaccess_refused( $option, true );

        return get_option( $option );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_settle_refusal' ) ) {
    /**
     * sanitize_option_{option}, priority PHP_INT_MAX: make a refusal a no-op
     *
     * Returns exactly what update_option() compares with (get_option() without
     * a default, i.e. the registered default for an option not stored yet), so
     * nothing is written and no update_option_* / add_option_* fires, and
     * releases the save lock (only if this request holds it - a `busy`
     * refusal never took it).
     *
     * @since 1.6.0
     *
     * @param mixed  $value  Sanitized value.
     * @param string $option Option name.
     * @return mixed
     */
    function jpkcom_postfilter_htaccess_settle_refusal( mixed $value, string $option = '' ): mixed {
        if ( ! jpkcom_postfilter_htaccess_refused( $option ) ) {
            return $value;
        }

        jpkcom_postfilter_htaccess_save_unlock();

        return get_option( $option );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_unchanged_save' ) ) {
    /**
     * pre_update_option_{option}, priority PHP_INT_MAX: an unchanged save lets go (R5)
     *
     * update_option() compares the value with the stored one right after this
     * filter and returns without any update_option_* hook when they are
     * equal - so after_save() never runs, and the save lock stayed until the
     * request ended. In a long-running process (a WP-CLI script, a queue or
     * cron runner) that is every save of the settings refused `busy` for up
     * to a minute. Same comparison as core; only update_option() runs this
     * filter, so add_option() (which inserts whatever it is given) keeps its
     * lock until its add_option_* hook. An import holds the lock until its
     * end anyway (jpkcom_postfilter_htaccess_save_unlock() leaves it).
     *
     * @since 1.7.1
     *
     * @param mixed  $value     Value about to be saved.
     * @param mixed  $old_value Stored value, as update_option() compares it.
     * @param string $option    Option name.
     * @return mixed $value, unchanged.
     */
    function jpkcom_postfilter_htaccess_unchanged_save( mixed $value, mixed $old_value, string $option = '' ): mixed {
        if ( $value === $old_value || maybe_serialize( $value ) === maybe_serialize( $old_value ) ) {
            jpkcom_postfilter_htaccess_save_unlock();
        }

        return $value;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_after_settings_saved' ) ) {
    /**
     * jpkcom_postfilter_settings_saved: the import of one option is done
     *
     * The save lock goes - also when nothing changed and no update_option_*
     * hook released it.
     *
     * @since 1.6.0
     *
     * @return void
     */
    function jpkcom_postfilter_htaccess_after_settings_saved(): void {
        jpkcom_postfilter_htaccess_save_unlock();
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_after_save' ) ) {
    /**
     * After an option commit: bring the block to the new state
     *
     * Tightens where the save tightened; for the plugin's own options the
     * block is already loose enough. Then the save lock goes (if this request
     * holds it). Hooked with 0 arguments.
     *
     * @since 1.6.0
     *
     * @return void
     */
    function jpkcom_postfilter_htaccess_after_save(): void {
        jpkcom_postfilter_settings_memo_reset();
        jpkcom_postfilter_htaccess_sync();
        jpkcom_postfilter_htaccess_save_unlock();
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_before_delete' ) ) {
    /**
     * delete_option (core, before the row goes): loosen for the defaults (I-2)
     *
     * Deleting `jpkcom_postfilter_general` or `jpkcom_postfilter_filter_groups`
     * leaves the plugin with what it falls back to - the defaults, or no
     * groups at all. That can be looser than the block (stored N1, default
     * N2), so the block is first brought to union( current, state after the
     * delete ),
     * under the save lock, like a save.
     *
     * When the block cannot be loosened (or another request holds the save
     * lock, or the lock statement fails), the delete is refused before core
     * deletes the row: the lock is released, then WP_CLI::error() ends
     * `wp option delete` with exit code 1, and anywhere else wp_die() answers
     * 409 with the reason. Option and .htaccess stay as they were, like a
     * refused save (user decision, 1.7.1 re-review).
     *
     * core's delete_option() offers no filter to stop it; this action runs
     * before its DELETE, so ending the request here is the only way.
     *
     * @since 1.7.1
     *
     * @param string $option Option name.
     * @return void
     */
    function jpkcom_postfilter_htaccess_before_delete( string $option ): void {
        if ( ! in_array( $option, [ 'jpkcom_postfilter_general', 'jpkcom_postfilter_filter_groups' ], true ) ) {
            return;
        }
        jpkcom_postfilter_htaccess_refused( $option, false );

        $guarded = jpkcom_postfilter_htaccess_guarded();
        if ( ! $guarded['guarded'] ) {
            return;
        }

        $lock = jpkcom_postfilter_htaccess_save_lock();
        if ( $lock !== '' ) {
            $result = [ 'ok' => false, 'reason' => $lock ];
        } else {
            jpkcom_postfilter_settings_refresh();
            $current = jpkcom_postfilter_server_rule_union(
                old: jpkcom_postfilter_server_rule_inputs(),
                new: jpkcom_postfilter_server_inputs_from_raw( option: $option, raw: get_option( $option ), sanitized: false )
            );
            // Without the row the getters read nothing stored: the same as a
            // stored empty array.
            $union  = jpkcom_postfilter_server_rule_union(
                old: $current,
                new: jpkcom_postfilter_server_inputs_from_raw( option: $option, raw: [], sanitized: false )
            );
            $result = jpkcom_postfilter_htaccess_loosen( inputs: $union, orphan: ! $guarded['managed'], current: $current );
        }

        if ( $result['ok'] ) {
            return;
        }

        // Refused: nothing may be left held when the request ends here.
        jpkcom_postfilter_htaccess_save_unlock( force: true );

        $message = sprintf(
            /* translators: 1: option name, e.g. jpkcom_postfilter_general; 2: reason code, e.g. not-writable */
            __( 'The option %1$s was not deleted: the JPKCom Post Filter rules in .htaccess could not first be loosened to the values the plugin would fall back to (reason: %2$s). Without that, the server would reject filter pages the plugin serves. Fix the cause, then delete the option again.', 'jpkcom-post-filter' ),
            $option,
            $result['reason']
        );
        if ( function_exists( function: 'jpkcom_postfilter_debug_log' ) ) {
            jpkcom_postfilter_debug_log( $message, [ 'option' => $option, 'reason' => $result['reason'] ] );
        }
        if ( defined( constant_name: 'WP_CLI' ) && WP_CLI && class_exists( class: 'WP_CLI' ) ) {
            WP_CLI::error( $message );
        }
        wp_die( esc_html( $message ), '', [ 'response' => 409, 'back_link' => true ] );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_after_delete' ) ) {
    /**
     * delete_option_{option}, priority 20: tighten to the state after the delete
     *
     * The block is brought to what the plugin now runs with, and the save lock
     * goes. A
     * delete that could not loosen the block never gets here
     * (jpkcom_postfilter_htaccess_before_delete() refuses it).
     *
     * @since 1.7.1
     *
     * @param string $option Option name.
     * @return void
     */
    function jpkcom_postfilter_htaccess_after_delete( string $option ): void {
        jpkcom_postfilter_htaccess_after_save();
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_block_rejects_served' ) ) {
    /**
     * Does the managed block in a file reject URLs the plugin serves?
     *
     * For a block the plugin did not write from settings it knows: it came
     * with a copied .htaccess, or the database was replaced under it. The
     * block's own patterns are run against the fullest URLs the current
     * settings allow, in the form Apache matches them (THE_REQUEST): every
     * group with as many terms as it may have, all groups together and each
     * one alone, with page and fragment suffix. A pattern that lets those
     * through lets every smaller selection through as well.
     *
     * @since 1.8.0
     *
     * @param string               $file   Path of the .htaccess.
     * @param array<string, mixed> $inputs Current rule inputs.
     * @return bool
     */
    function jpkcom_postfilter_htaccess_block_rejects_served( string $file, array $inputs ): bool {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $parsed   = jpkcom_postfilter_htaccess_parse( content: (string) @file_get_contents( $file ) );
        $patterns = [];
        foreach ( $parsed['damaged'] || $parsed['misplaced'] ? [] : $parsed['blocks'] as [ $start, $end ] ) {
            foreach ( array_slice( $parsed['lines'], $start, $end - $start ) as $line ) {
                if ( preg_match( '/^\s*RewriteCond\s+%\{THE_REQUEST\}\s+"(.+)"\s*$/', $line, $m ) === 1 ) {
                    $patterns[] = '~' . str_replace( '~', '\\~', $m[1] ) . '~';
                }
            }
        }
        if ( $patterns === [] ) {
            return false;
        }
        // No rejects at all: whatever the block rejects, the plugin does not.
        if ( empty( $inputs['strict'] ) || ! empty( $inputs['verdict_filtered'] ) ) {
            return true;
        }

        $groups = max( 0, (int) $inputs['groups'] );
        $max    = (int) $inputs['max_per_group'];
        $terms  = static fn( int $position ): string => implode( '+', array_fill(
            0,
            $max > 0 && ! in_array( $position, (array) $inputs['skip_positions'], true ) ? $max : 50,
            'a'
        ) );

        $paths = [ [] ];
        for ( $position = 0; $position < $groups; $position++ ) {
            $paths[0][] = $terms( $position );
            $paths[]    = [ ...array_fill( 0, $position, '_' ), $terms( $position ) ];
        }

        foreach ( (array) $inputs['bases'] as $base ) {
            foreach ( $groups > 0 ? $paths : [] as $segments ) {
                $path = $base . $inputs['endpoint'] . '/' . implode( '/', $segments ) . '/';
                foreach ( [ $path, $path . 'page/2/' . $inputs['fragment'] . '/' ] as $uri ) {
                    foreach ( $patterns as $pattern ) {
                        // A pattern PHP cannot run counts as a reject.
                        if ( @preg_match( $pattern, 'GET ' . $uri . ' HTTP/1.1' ) !== 0 ) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_stricter_notice' ) ) {
    /**
     * admin_notices: a block the plugin cannot change rejects pages it serves
     *
     * @since 1.8.0
     *
     * @param string|null $file Set by jpkcom_postfilter_htaccess_maybe_resync(); null prints the notice.
     * @return void
     */
    function jpkcom_postfilter_htaccess_stricter_notice( ?string $file = null ): void {
        static $stricter = '';

        if ( $file !== null ) {
            $stricter = $file;
            return;
        }
        if ( $stricter === '' || ! current_user_can( 'manage_options' ) ) {
            return;
        }

        echo '<div class="notice notice-error"><p>' . esc_html( sprintf(
            /* translators: %s: path of the .htaccess file */
            __( 'JPKCom Post Filter: the rules in %s belong to other settings, so the server rejects filter pages this site offers. The plugin cannot change the file. Make it writable and reload this page, or delete everything from "# BEGIN JPKCom Post Filter" to "# END JPKCom Post Filter" by hand.', 'jpkcom-post-filter' ),
            $stricter
        ) ) . '</p></div>';
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_maybe_resync' ) ) {
    /**
     * admin_init: sync when the file's hash is not the current one
     *
     * Constants and filters change effective values without an option event.
     * A block below WordPress's (it never takes effect) is moved, too. Only on
     * admin page loads - not on admin-ajax (heartbeat), REST or cron requests
     * (ruling R18), and only for a user who can manage_options (not for an
     * anonymous request to admin-post.php). Known limit: a constant that
     * loosens between two requests leaves the block stricter until the next
     * admin page load. No write while another request is between its loosen
     * and its tighten (T9-d): this request may still read the values before
     * that save, and the save's own tighten writes the current state anyway.
     *
     * Cheapest first, since this runs on every admin page (1.7.1): the site
     * checks before the managed flag (not autoloaded, so a query - T9-b),
     * the file read once, and on an equal hash nothing is rendered (T9-a).
     * The hash still runs the size guard once
     * (jpkcom_postfilter_server_patterns_dropped(), R161-4); rendering the
     * block would run it twice more. Returning on an equal hash is safe
     * because a `# rule` line is only written with a non-empty block, and
     * the same hash means the same rule - as long as a renderer change bumps
     * jpkcom_postfilter_server_renderer_version().
     *
     * After a transfer (1.8.0) database and .htaccess can come from different
     * sites. Two more cases, both only ever loosening:
     *
     * - The file has a managed block, the database knows nothing of it (the
     *   database was replaced): nothing keeps it in step, so it is removed
     *   unless it matches the current settings.
     * - The block is managed but the plugin may not manage the file here
     *   (DISALLOW_FILE_MODS, multisite, LiteSpeed, a manual block next to
     *   it): if it rejects URLs the plugin serves, it is loosened or removed.
     *
     * When the file cannot be written and the block rejects served URLs, an
     * admin notice says so. Costs one read of the .htaccess per admin page on
     * servers that may read it, no query where the plugin may not manage it
     * and the file holds no block.
     *
     * @since 1.6.0
     * @since 1.7.1 Site checks before the option read; returns on an equal hash before rendering.
     * @since 1.8.0 Handles blocks that do not belong to this database.
     *
     * @return void
     */
    function jpkcom_postfilter_htaccess_maybe_resync(): void {
        $background = ( defined( constant_name: 'DOING_AJAX' ) && DOING_AJAX )
            || ( defined( constant_name: 'REST_REQUEST' ) && REST_REQUEST )
            || ( defined( constant_name: 'DOING_CRON' ) && DOING_CRON );

        if ( $background ) {
            return;
        }

        // admin_init also runs on admin-post.php for anonymous requests (core
        // fires it before its login check): only for someone who could change
        // the settings anyway.
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        // nginx, Caddy, ...: a block in the file does nothing.
        if ( ! jpkcom_postfilter_htaccess_server_reads() ) {
            return;
        }

        $site_reason = jpkcom_postfilter_htaccess_site_reason();

        // The network's .htaccess belongs to the main site.
        if ( $site_reason === 'multisite' && ! is_main_site() ) {
            return;
        }

        // htaccess_file() reads an option that is not autoloaded.
        $file  = $site_reason === '' ? jpkcom_postfilter_htaccess_file() : jpkcom_postfilter_htaccess_home_file();
        $state = jpkcom_postfilter_htaccess_state( file: $file );
        if ( ! $state['managed'] && ( $site_reason !== '' || ! jpkcom_postfilter_htaccess_is_managed() ) ) {
            return;
        }

        $inputs = jpkcom_postfilter_server_rule_inputs();
        if ( $state['managed'] && ! $state['misplaced'] && $state['hash'] === $inputs['hash'] ) {
            return;
        }

        $managed = jpkcom_postfilter_htaccess_is_managed();
        if ( $managed && $site_reason === '' && jpkcom_postfilter_htaccess_file_reason( state: $state ) === '' ) {
            // Not equal: stale whenever there is a block to write, and when
            // there is none, only if a managed block is still in the file.
            $stale = jpkcom_postfilter_htaccess_block( inputs: $inputs ) === '' ? $state['managed'] : true;

            // sync() writes nothing while another request holds the save
            // lock, and reads the settings again: this request may have
            // loaded them before a save that has finished since.
            if ( $stale ) {
                jpkcom_postfilter_htaccess_sync();
            }
            return;
        }

        if ( ! $state['managed'] || jpkcom_postfilter_htaccess_save_locked_elsewhere() || ! function_exists( function: 'jpkcom_postfilter_settings_refresh' ) ) {
            return;
        }

        jpkcom_postfilter_settings_refresh();
        $inputs = jpkcom_postfilter_server_rule_inputs();
        if ( $state['hash'] === $inputs['hash'] && ! $state['misplaced'] ) {
            return;
        }

        $stricter = jpkcom_postfilter_htaccess_block_rejects_served( file: $file, inputs: $inputs );
        if ( $managed && ! $stricter ) {
            return;
        }

        $done = $state['writable'] && (
            ( $managed && jpkcom_postfilter_htaccess_loosen_to( file: $file, block: jpkcom_postfilter_htaccess_block( inputs: $inputs ) ) )
            || jpkcom_postfilter_htaccess_remove( file: $file )
        );
        if ( ! $done && $stricter ) {
            jpkcom_postfilter_htaccess_stricter_notice( file: $file );
        }
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_lifecycle' ) ) {
    /**
     * Activation and version change
     *
     * Managed: sync (a new version may build other rules from the same
     * settings). Not managed but a managed block is in the file - the plugin
     * was deleted without being deactivated and installed again, say: remove
     * it, it must never stay with outdated limits. Removing only ever loosens,
     * so it does not wait for jpkcom_postfilter_htaccess_available(); a manual
     * block is never touched. Nothing is set up.
     *
     * Managed, but SERVER_SOFTWARE is empty (WP-CLI, a system cron) or names
     * an unknown server that may read .htaccess (R161-3): the block is
     * rewritten only when the new one is provably looser
     * (jpkcom_postfilter_htaccess_provably_looser(): it drops whole reject
     * rules and adds none). A 1.6.0 block with a rule the size guard now
     * drops makes Apache answer 500 for the whole site, so PHP only ever runs
     * under WP-CLI there - and on a server the plugin cannot see, it never
     * tightens. Everything else stays as it was until the next admin page
     * load on Apache.
     *
     * Under WP-CLI SERVER_SOFTWARE is empty, so available() answers
     * `not-apache` before it looks at multisite, DISALLOW_FILE_MODS,
     * LiteSpeed or a manual block: the repair runs on such a site as well
     * (M-2). It is loosen-only, like a loosening save under
     * DISALLOW_FILE_MODS (F-4). Next to a manual block it can only remove the
     * managed block (the new one is '', no reject part any more); deleting a
     * rule there is not provable. On a web request those reasons stop the
     * version change here - no sync, no repair - and so does a server that
     * positively ignores .htaccess.
     *
     * @since 1.6.0
     *
     * @return void
     */
    function jpkcom_postfilter_htaccess_lifecycle(): void {
        if ( jpkcom_postfilter_htaccess_is_managed() ) {
            $available = jpkcom_postfilter_htaccess_available();
            if ( $available['ok'] ) {
                jpkcom_postfilter_htaccess_sync();
            } elseif ( $available['reason'] === 'not-apache' && jpkcom_postfilter_htaccess_server_reads() ) {
                jpkcom_postfilter_settings_refresh();
                $block = jpkcom_postfilter_htaccess_block( inputs: jpkcom_postfilter_server_rule_inputs() );
                jpkcom_postfilter_htaccess_loosen_to( file: jpkcom_postfilter_htaccess_file(), block: $block );
            }
            return;
        }

        $file = jpkcom_postfilter_htaccess_file();
        if ( jpkcom_postfilter_htaccess_state( file: $file )['managed'] ) {
            jpkcom_postfilter_htaccess_remove( file: $file );
        }
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_htaccess_deactivate' ) ) {
    /**
     * Deactivation: remove the managed block and forget it was set up
     *
     * Reactivating sets nothing up again (spec 12, decision 7). Removing only
     * loosens, so it runs whenever the file is writable, whatever
     * jpkcom_postfilter_htaccess_available() says. When the block cannot be
     * removed (read-only file, damaged markers) - or the file cannot even be
     * read, so nobody knows whether a block is there (T9-e) - the option
     * stays, so the block is still guarded after a reactivation.
     *
     * @since 1.6.0
     *
     * @return void
     */
    function jpkcom_postfilter_htaccess_deactivate(): void {
        $file = jpkcom_postfilter_htaccess_file();
        if ( jpkcom_postfilter_htaccess_state( file: $file )['managed'] ) {
            jpkcom_postfilter_htaccess_remove( file: $file );
        }

        // Forget it only when it is gone: a block that could not be removed
        // stays managed, so a later loosening save is still refused for it.
        $state = jpkcom_postfilter_htaccess_state( file: $file );
        if ( ! $state['managed'] && ! $state['damaged'] && ( $state['readable'] || ! $state['exists'] ) ) {
            delete_option( 'jpkcom_postfilter_htaccess_managed' );
        }
    }
}


// ---------------------------------------------------------------------------
// Hooks
// ---------------------------------------------------------------------------

foreach ( [ 'jpkcom_postfilter_general', 'jpkcom_postfilter_filter_groups' ] as $jpkpf_option ) {
    add_filter( "sanitize_option_{$jpkpf_option}", 'jpkcom_postfilter_htaccess_before_save', 5, 2 );
    add_filter( "sanitize_option_{$jpkpf_option}", 'jpkcom_postfilter_htaccess_settle_refusal', PHP_INT_MAX, 2 );
    add_filter( "pre_update_option_{$jpkpf_option}", 'jpkcom_postfilter_htaccess_unchanged_save', PHP_INT_MAX, 3 );
    add_action( "update_option_{$jpkpf_option}", 'jpkcom_postfilter_htaccess_after_save', 20, 0 );
    add_action( "add_option_{$jpkpf_option}", 'jpkcom_postfilter_htaccess_after_save', 20, 0 );
    add_action( "delete_option_{$jpkpf_option}", 'jpkcom_postfilter_htaccess_after_delete', 20, 1 );
}
unset( $jpkpf_option );

add_action( 'jpkcom_postfilter_settings_saved', 'jpkcom_postfilter_htaccess_after_settings_saved', 10, 0 );

// Core fires 'delete_option' before the row goes (I-2).
add_action( 'delete_option', 'jpkcom_postfilter_htaccess_before_delete', 10, 1 );

// Archive bases follow the posts page and the permalink structure.
// permalink_structure_changed fires after WP_Rewrite::init() - update_option_*
// comes before it, while $wp_rewrite->front is still the old one.
add_action( 'update_option_page_for_posts', 'jpkcom_postfilter_htaccess_after_save', 20, 0 );
add_action( 'update_option_permalink_structure', 'jpkcom_postfilter_htaccess_after_save', 20, 0 );
add_action( 'permalink_structure_changed', 'jpkcom_postfilter_htaccess_after_save', 20, 0 );

add_action( 'admin_init', 'jpkcom_postfilter_htaccess_maybe_resync', 20, 0 );
add_action( 'admin_notices', 'jpkcom_postfilter_htaccess_stricter_notice', 10, 0 );
