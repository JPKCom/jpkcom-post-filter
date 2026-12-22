<?php
/**
 * Settings migration – takes over and removes the settings files of 1.7.3 and older
 *
 * Until 1.7.3 every settings group had a copy in
 * wp-content/.ht.jpkcom-post-filter-settings/{group}.php that was read before
 * the database. Since 1.8.0 the database is the only place.
 *
 * On most sites copy and database are the same and the files are just removed.
 * They differ where the database was changed past WordPress's option hooks (a
 * database import, a restored backup, search-replace). Such a site runs on
 * the FILE. Switching it to the database would change endpoint, limits and
 * filter groups from one request to the next, although nobody decided that at
 * this moment. So, once per site:
 *
 * - The values the site runs on are written into the database. Nothing
 *   changes for visitors, and from then on the database decides.
 * - What the database held instead is kept in the option
 *   `jpkcom_postfilter_settings_conflict`, and an admin notice names the
 *   differences and offers both: use the database values, or keep the current
 *   ones.
 * - One difference is not a conflict: the same settings where only the host
 *   of URLs differs and the database names this site. That is a copied site
 *   whose database went through search-replace; the file still points to the
 *   source site (it redirected visitors there). The database is right.
 *
 * The files are deleted a few minutes later, not at once: a request that
 * started before the takeover may still have to read them. The marker
 * `jpkcom_postfilter_settings_migrated` holds the time of the takeover until
 * then, `done` afterwards. Files are never read again once it is set, so
 * files that arrive later (an old backup, a copied wp-content) have no effect.
 *
 * The second step, jpkcom_postfilter_migrate_auto_inject(), keeps the filter
 * bar on the archives that show it: Auto-Inject counts per post type now. The
 * third, in includes/internal-types.php, keeps the lists of internal post
 * types. jpkcom_postfilter_run_update_steps() runs all of them, one request
 * at a time.
 *
 * @package   JPKCom_Post_Filter
 * @since     1.8.0
 */

declare(strict_types=1);

if ( ! defined( constant_name: 'ABSPATH' ) ) {
    exit;
}

/** Settings groups that had a file. */
const JPKCOM_POSTFILTER_SETTINGS_GROUPS = [ 'general', 'filter_groups', 'layout', 'cache' ];


// ---------------------------------------------------------------------------
// Parallel requests
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_db_lock' ) ) {
    /**
     * Take a named database lock for the current site
     *
     * GET_LOCK() and not an option: the database releases it when the request
     * ends, also when it is killed.
     *
     * @since 1.8.0
     *
     * @param string $name Short name.
     * @param int    $wait Seconds to wait while another request holds it.
     * @return bool False while another request holds it. True as well on a
     *              database without such locks; every step can be repeated.
     */
    function jpkcom_postfilter_db_lock( string $name, int $wait ): bool {
        global $wpdb;

        $quiet = $wpdb->suppress_errors( true );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', 'jpkpf_' . $name . '_' . md5( DB_NAME . $wpdb->options ), $wait ) );
        $wpdb->suppress_errors( $quiet );

        return $got === null || (string) $got === '1';
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_db_unlock' ) ) {
    /**
     * Release a lock of jpkcom_postfilter_db_lock()
     *
     * @since 1.8.0
     *
     * @param string $name Short name.
     * @return void
     */
    function jpkcom_postfilter_db_unlock( string $name ): void {
        global $wpdb;

        $quiet = $wpdb->suppress_errors( true );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', 'jpkpf_' . $name . '_' . md5( DB_NAME . $wpdb->options ) ) );
        $wpdb->suppress_errors( $quiet );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_catch_up' ) ) {
    /**
     * Read the settings again when another request has changed them since this one began
     *
     * A request loads all options at its start. If another one runs an update
     * step after that, this one finds the step's marker (not among its loaded
     * options, so looked up in the database) next to the settings from before.
     * It would then register the filter routes of settings nobody uses any
     * more, and may store them as the site's rewrite rules.
     *
     * @since 1.8.0
     *
     * @param string $marker Option an update step writes when it is done.
     * @return bool Whether the settings have to be read again.
     */
    function jpkcom_postfilter_settings_catch_up( string $marker ): bool {
        if ( (string) get_option( $marker, '' ) === '' || isset( wp_load_alloptions()[ $marker ] ) ) {
            return false;
        }

        // Once: the marker may have lost its autoload flag for good.
        $key = $marker . '@' . (int) get_current_blog_id();
        if ( isset( $GLOBALS['_jpkpf_caught_up'][ $key ] ) ) {
            return false;
        }
        $GLOBALS['_jpkpf_caught_up'][ $key ] = true;

        jpkcom_postfilter_settings_refresh();
        return true;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_update_step_due' ) ) {
    /**
     * Whether the steps for sites from before 1.8.0 have to run
     *
     * Also a second time after a downgrade: the older version showed the
     * filter bar and the lists by its own rules, and its General form knows
     * nothing of the new ones. The marker is `2` from the steps until the
     * version change of the same update is through (init 99), `1` after it, so
     * parallel requests in between do not start over.
     *
     * @since 1.8.0
     *
     * @return bool
     */
    function jpkcom_postfilter_update_step_due(): bool {
        $marker = (string) get_option( 'jpkcom_postfilter_auto_inject_migrated', '' );
        if ( $marker !== '1' ) {
            return $marker === '';
        }

        $version = (string) get_option( 'jpkcom_postfilter_rewrite_version', '' );

        return $version !== '' && $version !== JPKCOM_POSTFILTER_VERSION && version_compare( $version, '1.8.0', '<' );
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_was_installed_before' ) ) {
    /**
     * Whether the plugin has run on this site before this request
     *
     * @since 1.8.0
     *
     * @return bool
     */
    function jpkcom_postfilter_was_installed_before(): bool {
        if ( (string) get_option( 'jpkcom_postfilter_rewrite_version', '' ) !== '' ) {
            return true;
        }
        foreach ( JPKCOM_POSTFILTER_SETTINGS_GROUPS as $group ) {
            if ( get_option( 'jpkcom_postfilter_' . $group, null ) !== null ) {
                return true;
            }
        }

        return false;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_run_update_steps' ) ) {
    /**
     * init, priority 98: everything a site from before 1.8.0 needs once
     *
     * After every post type, taxonomy and route is registered (the .htaccess
     * sync needs them) and before the version change at 99. One request at a
     * time: each step reads a whole settings array, changes it and writes it
     * back, so a request that was slower in between would write the state
     * from before another one's step over its result. The others wait - a few
     * milliseconds - and then find the work done.
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_run_update_steps(): void {
        // Right after the update OPcache can still hold the old settings.php,
        // without this function. The next request does it then.
        if ( ! function_exists( function: 'jpkcom_postfilter_settings_refresh' ) ) {
            return;
        }

        // A request that died right after the version change left the marker on
        // `2`, and the steps would not run again after a downgrade.
        if ( get_option( 'jpkcom_postfilter_auto_inject_migrated' ) === '2' && get_option( 'jpkcom_postfilter_rewrite_version' ) === JPKCOM_POSTFILTER_VERSION ) {
            update_option( 'jpkcom_postfilter_auto_inject_migrated', '1', true );
        }

        $lists = function_exists( function: 'jpkcom_postfilter_list_scan_state' );
        $open  = static fn(): bool => (string) get_option( 'jpkcom_postfilter_settings_migrated', '' ) === ''
            || jpkcom_postfilter_update_step_due()
            || ( $lists && jpkcom_postfilter_list_scan_state() === null );

        if ( $open() ) {
            if ( ! jpkcom_postfilter_db_lock( 'update', 10 ) ) {
                // This request goes on with the settings as they were.
                return;
            }
            try {
                jpkcom_postfilter_settings_refresh();
                if ( $open() ) {
                    if ( $lists && ( jpkcom_postfilter_update_step_due() || jpkcom_postfilter_list_scan_state() === null ) ) {
                        jpkcom_postfilter_list_scan_start( jpkcom_postfilter_was_installed_before() );
                    }
                    jpkcom_postfilter_settings_migrate_files();
                    jpkcom_postfilter_migrate_auto_inject();
                }
            } finally {
                jpkcom_postfilter_db_unlock( 'update' );
            }
        } else {
            jpkcom_postfilter_settings_migrate_files();   // the old files go later
            jpkcom_postfilter_settings_catch_up( 'jpkcom_postfilter_auto_inject_migrated' );
        }

        if ( $lists ) {
            jpkcom_postfilter_list_scan_continue();
        }
    }
}


// ---------------------------------------------------------------------------
// The old files
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_settings_dir' ) ) {
    /**
     * Directory the current site's settings files were in
     *
     * On multisite `site-{blog_id}` below the directory (since 1.5.0).
     *
     * @since 1.5.0
     *
     * @return string Absolute path without trailing slash.
     */
    function jpkcom_postfilter_settings_dir(): string {
        $dir = JPKCOM_POSTFILTER_SETTINGS_DIR;

        if ( function_exists( 'is_multisite' ) && is_multisite() ) {
            $dir .= '/site-' . (int) get_current_blog_id();
        }

        return $dir;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_read_file' ) ) {
    /**
     * Read a settings file of 1.7.3 or older, under the conditions it was read then
     *
     * @since 1.0.0
     *
     * @param string $group Settings group slug.
     * @return array<string, mixed>|null Settings array, or null when the file was not in use.
     */
    function jpkcom_postfilter_settings_read_file( string $group ): ?array {
        if ( ! JPKCOM_POSTFILTER_CACHE_ENABLED || ! in_array( $group, JPKCOM_POSTFILTER_SETTINGS_GROUPS, true ) ) {
            return null;
        }

        // The "Settings File Cache" box of 1.7.3.
        $cache = get_option( 'jpkcom_postfilter_cache', [] );
        if ( is_array( $cache ) && ! (bool) ( $cache['settings_cache_enabled'] ?? true ) ) {
            return null;
        }

        $path = jpkcom_postfilter_settings_dir() . '/' . $group . '.php';
        if ( ! is_file( $path ) || ! jpkcom_postfilter_path_is_inside( $path, jpkcom_postfilter_settings_dir() ) ) {
            return null;
        }

        try {
            // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable
            $data = include $path;
        } catch ( \Throwable $e ) {
            jpkcom_postfilter_debug_log( 'Settings file include error', [ 'group' => $group, 'error' => $e->getMessage() ] );
            return null;
        }

        return is_array( $data ) ? $data : null;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_remove_files' ) ) {
    /**
     * Delete the current site's settings files, and the directory when nothing else is in it
     *
     * Only files the plugin wrote itself, which its header in them says:
     * JPKCOM_POSTFILTER_SETTINGS_DIR can be any directory below wp-content,
     * and `cache.php` or `layout.php` are names others use as well.
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_settings_remove_files(): void {
        foreach ( array_unique( [ jpkcom_postfilter_settings_dir(), JPKCOM_POSTFILTER_SETTINGS_DIR ] ) as $dir ) {
            if ( ! is_dir( $dir ) || ! jpkcom_postfilter_path_is_inside( $dir, WP_CONTENT_DIR ) ) {
                continue;
            }

            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            $starts_with = static fn( string $file ): string => (string) @file_get_contents( $file, false, null, 0, 300 );

            // A finished file, or the temporary one of a write that died -
            // empty when it died at once.
            foreach ( JPKCOM_POSTFILTER_SETTINGS_GROUPS as $group ) {
                $path = $dir . '/' . $group . '.php';
                foreach ( array_merge( [ $path ], glob( $path . '.tmp.*' ) ?: [] ) as $file ) {
                    if ( ! is_file( $file ) ) {
                        continue;
                    }
                    if ( str_contains( $starts_with( $file ), 'JPKCom Post Filter' ) || ( $file !== $path && @filesize( $file ) === 0 ) ) {
                        if ( function_exists( 'opcache_invalidate' ) ) {
                            opcache_invalidate( $file, true );
                        }
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                        @unlink( $file );
                    }
                }
            }

            // .htaccess and index.php protect what is left - go only when nothing is.
            $left = array_diff( scandir( $dir ) ?: [ '?' ], [ '.', '..', '.htaccess', 'index.php' ] );
            if ( $left !== [] ) {
                continue;
            }
            foreach ( [ '.htaccess' => 'JPKCom Post Filter', 'index.php' => 'Silence is golden' ] as $name => $ours ) {
                if ( is_file( $dir . '/' . $name ) && str_contains( $starts_with( $dir . '/' . $name ), $ours ) ) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                    @unlink( $dir . '/' . $name );
                }
            }
            if ( ( scandir( $dir ) ?: [] ) === [ '.', '..' ] ) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
                @rmdir( $dir );
            }
        }
    }
}


// ---------------------------------------------------------------------------
// File against database
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_settings_comparable' ) ) {
    /**
     * A settings array without what does not matter for a comparison
     *
     * Key order, and the keys nothing reads: `settings_cache_path`,
     * `settings_cache_enabled` (gone with the files) and `debug_mode` (the
     * constant decides).
     *
     * @since 1.8.0
     *
     * @param array<array-key, mixed> $settings Settings.
     * @return array<array-key, mixed>
     */
    function jpkcom_postfilter_settings_comparable( array $settings ): array {
        unset( $settings['settings_cache_path'], $settings['settings_cache_enabled'], $settings['debug_mode'] );

        foreach ( $settings as $key => $value ) {
            if ( is_array( $value ) ) {
                $settings[ $key ] = jpkcom_postfilter_settings_comparable( $value );
            }
        }
        if ( ! array_is_list( $settings ) ) {
            ksort( $settings );
        }

        return $settings;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_moved_here' ) ) {
    /**
     * Are these the same settings, with the URLs of another site replaced by this one's?
     *
     * @since 1.8.0
     *
     * @param array<string, mixed> $file   Settings from the file.
     * @param array<string, mixed> $stored Settings from the database.
     * @return bool
     */
    function jpkcom_postfilter_settings_moved_here( array $file, array $stored ): bool {
        $url  = '#\bhttps?://[^/\s"\'()<>\\\\?\#]+#i';
        $text = static fn( array $settings ): string => (string) wp_json_encode( jpkcom_postfilter_settings_comparable( $settings ), JSON_UNESCAPED_SLASHES );

        $old = $text( $file );
        $new = $text( $stored );

        if ( preg_replace( $url, '//', $old ) !== preg_replace( $url, '//', $new ) ) {
            return false;
        }

        preg_match_all( $url, $old, $old_hosts );
        preg_match_all( $url, $new, $new_hosts );

        $host = static fn( string $url ): string => strtolower( (string) preg_replace( '#^https?://#i', '', $url ) );
        $own  = $host( (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', home_url() ) );

        foreach ( $old_hosts[0] as $i => $old_url ) {
            if ( strcasecmp( $old_url, $new_hosts[0][ $i ] ) !== 0 && $host( $new_hosts[0][ $i ] ) !== $own ) {
                return false;
            }
        }

        return true;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_legacy' ) ) {
    /**
     * The settings file's values, where the site still runs on them and they differ from the database
     *
     * Null as soon as the takeover is done, and then without touching the disk.
     *
     * @since 1.8.0
     *
     * @param string $group Settings group slug.
     * @return array<string, mixed>|null Null: the database counts.
     */
    function jpkcom_postfilter_settings_legacy( string $group ): ?array {
        if ( (string) get_option( 'jpkcom_postfilter_settings_migrated', '' ) !== '' ) {
            return null;
        }

        $file = jpkcom_postfilter_settings_read_file( $group );
        if ( $file === null ) {
            return null;
        }

        $stored = get_option( 'jpkcom_postfilter_' . $group, null );
        if ( is_array( $stored ) ) {
            $same = jpkcom_postfilter_settings_comparable( $file ) === jpkcom_postfilter_settings_comparable( $stored )
                || jpkcom_postfilter_settings_moved_here( file: $file, stored: $stored );

            return $same ? null : $file;
        }

        // Nothing stored at all: the plugin was deleted here before and is
        // being installed again. Files of the earlier installation are no
        // settings of this one.
        return jpkcom_postfilter_was_installed_before() ? $file : null;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_migrate_files' ) ) {
    /**
     * Make the database the only place, once per site
     *
     * Until it has run, jpkcom_postfilter_settings_get_group() keeps answering
     * with the values the site was running on, so nothing earlier in the
     * request sees others.
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_settings_migrate_files(): void {
        $marker = (string) get_option( 'jpkcom_postfilter_settings_migrated', '' );

        if ( $marker === 'done' ) {
            return;
        }
        if ( $marker !== '' ) {
            // Five minutes: longer than any request that began before it.
            if ( (int) $marker < time() - 300 ) {
                jpkcom_postfilter_settings_remove_files();
                update_option( 'jpkcom_postfilter_settings_migrated', 'done', true );
            }
            return;
        }

        // A parallel request may have been faster.
        jpkcom_postfilter_settings_refresh();
        if ( (string) get_option( 'jpkcom_postfilter_settings_migrated', '' ) !== '' ) {
            return;
        }

        $groups = [];
        foreach ( JPKCOM_POSTFILTER_SETTINGS_GROUPS as $group ) {
            $file = jpkcom_postfilter_settings_legacy( $group );
            if ( $file !== null ) {
                unset( $file['settings_cache_path'], $file['settings_cache_enabled'] );
                $stored           = get_option( 'jpkcom_postfilter_' . $group, null );
                $groups[ $group ] = [ 'active' => $file, 'database' => is_array( $stored ) ? $stored : null ];
            }
        }

        if ( $groups !== [] ) {
            // First what would otherwise be lost, then the change.
            // A parallel request may have noted and stored a group already.
            update_option( 'jpkcom_postfilter_settings_conflict', jpkcom_postfilter_settings_conflict() + $groups, true );
            foreach ( $groups as $group => $values ) {
                // Not refused for a read-only .htaccess: the plugin goes on
                // with the values it already runs on.
                $store = static fn() => jpkcom_postfilter_settings_store_as_is( $group, $values['active'] );
                if ( function_exists( function: 'jpkcom_postfilter_htaccess_without_refusal' ) ) {
                    jpkcom_postfilter_htaccess_without_refusal( $store );
                } else {
                    $store();
                }
            }
            jpkcom_postfilter_debug_log( 'Settings file and database differed, the file values were kept', [ 'groups' => array_keys( $groups ) ] );
        }

        update_option( 'jpkcom_postfilter_settings_migrated', (string) time(), true );

        // Not only the memo: where another request had stored the same value
        // already, update_option() finds no changed row and leaves this
        // request's copy of the option on the old value. The next step would
        // read it there and write it back.
        jpkcom_postfilter_settings_refresh();
    }
}


// ---------------------------------------------------------------------------
// Auto-Inject counts per post type (1.8.0)
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_auto_inject_as_before' ) ) {
    /**
     * General settings of 1.7.3 or older with Auto-Inject ticked wherever it was in effect
     *
     * Until 1.7.3 the list was only asked whether it is empty: one ticked
     * type put the filter bar on the archive of every enabled post type and of
     * every type named by an enabled filter group. A key that was never
     * stored, and `true`, meant the same.
     *
     * @since 1.8.0
     *
     * @param array<string, mixed> $general      General settings.
     * @param mixed                ...$groupings The `filter_groups` settings to look for post types in.
     * @return array<string, mixed> Unchanged where the setting says the same already.
     */
    function jpkcom_postfilter_auto_inject_as_before( array $general, mixed ...$groupings ): array {
        $ticked = $general['auto_inject'] ?? true;

        if ( ! $ticked ) {
            $general['auto_inject'] = [];
            return $general;
        }

        $lists = [ $ticked, $general['enabled_post_types'] ?? [ 'post' ] ];
        foreach ( $groupings as $grouping ) {
            foreach ( is_array( $grouping ) && is_array( $grouping['groups'] ?? null ) ? $grouping['groups'] : [] as $group ) {
                if ( is_array( $group ) && ( $group['enabled'] ?? true ) ) {
                    $lists[] = $group['post_types'] ?? [];
                }
            }
        }

        $types = [];
        foreach ( $lists as $list ) {
            foreach ( is_array( $list ) ? $list : [] as $type ) {
                $types[] = is_scalar( $type ) ? sanitize_key( (string) $type ) : '';
            }
        }
        $types = array_values( array_unique( array_filter( $types ) ) );

        // What a missing key means from now on.
        if ( isset( $general['auto_inject'] ) || $types !== [ 'post' ] ) {
            $general['auto_inject'] = $types;
        }

        return $general;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_migrate_auto_inject' ) ) {
    /**
     * After the takeover of the files: keep the filter bar where it is shown today
     *
     * Once per site and update from before 1.8.0, with a marker of its own: a
     * database that arrives from a site with 1.7.3 has none and is brought
     * over as well, and sites that unticked a type after the update are left
     * alone. After a downgrade it runs again: 1.7.3 shows the bar on all
     * types while one is ticked, and its form does not offer the types only a
     * filter group names, so a save there drops them.
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_migrate_auto_inject(): void {
        if ( ! jpkcom_postfilter_update_step_due() ) {
            return;
        }
        jpkcom_postfilter_settings_refresh();
        if ( ! jpkcom_postfilter_update_step_due() ) {
            return;
        }

        // After a downgrade: a save in the older version, which knows nothing of
        // the conflict, settles it like one in this version.
        if ( get_option( 'jpkcom_postfilter_auto_inject_migrated' ) === '1' ) {
            foreach ( jpkcom_postfilter_settings_conflict() as $group => $values ) {
                $now = get_option( 'jpkcom_postfilter_' . $group, [] );
                if ( jpkcom_postfilter_settings_comparable( is_array( $now ) ? $now : [] ) !== jpkcom_postfilter_settings_comparable( $values['active'] ) ) {
                    jpkcom_postfilter_settings_conflict_settled( $group );
                }
            }
        }

        $conflict  = jpkcom_postfilter_settings_conflict();
        $groupings = [ get_option( 'jpkcom_postfilter_filter_groups', [] ), $conflict['filter_groups']['database'] ?? null ];
        $as_before = static fn( mixed $general ): array => jpkcom_postfilter_auto_inject_as_before( is_array( $general ) ? $general : [], ...$groupings );

        $stored  = get_option( 'jpkcom_postfilter_general', [] );
        $general = $as_before( $stored );
        if ( $general !== ( is_array( $stored ) ? $stored : [] ) ) {
            // No filter URL depends on it, so there is nothing to refuse.
            $store = static fn() => jpkcom_postfilter_settings_store_as_is( 'general', $general );
            if ( function_exists( function: 'jpkcom_postfilter_htaccess_without_refusal' ) ) {
                jpkcom_postfilter_htaccess_without_refusal( $store );
            } else {
                $store();
            }
        }

        // The state the notice offers is one of 1.7.3 as well.
        if ( isset( $conflict['general'] ) ) {
            $conflict['general']['active']   = $as_before( $conflict['general']['active'] );
            $conflict['general']['database'] = $as_before( $conflict['general']['database'] ) ?: null;
            update_option( 'jpkcom_postfilter_settings_conflict', $conflict, true );
        }

        update_option( 'jpkcom_postfilter_auto_inject_migrated', '2', true );
    }
}


// ---------------------------------------------------------------------------
// The notice where file and database differed
// ---------------------------------------------------------------------------

if ( ! function_exists( function: 'jpkcom_postfilter_settings_conflict' ) ) {
    /**
     * The settings the database held where the settings file won
     *
     * @since 1.8.0
     *
     * @return array<string, array{active: array<string, mixed>, database: array<string, mixed>|null}> Group => values, [] when there is nothing to decide.
     */
    function jpkcom_postfilter_settings_conflict(): array {
        $value = get_option( 'jpkcom_postfilter_settings_conflict', [] );
        $out   = [];

        foreach ( is_array( $value ) ? $value : [] as $group => $values ) {
            if ( in_array( $group, JPKCOM_POSTFILTER_SETTINGS_GROUPS, true ) && is_array( $values['active'] ?? null ) ) {
                $out[ $group ] = [
                    'active'   => $values['active'],
                    'database' => is_array( $values['database'] ?? null ) ? $values['database'] : null,
                ];
            }
        }

        return $out;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_conflict_settled' ) ) {
    /**
     * Forget one group's conflict
     *
     * Also after every save of that group by an admin: from then on neither
     * of the two old states is what the site runs on, and "use the database
     * values" would undo that save.
     *
     * @since 1.8.0
     *
     * @param string $group Settings group slug.
     * @return void
     */
    function jpkcom_postfilter_settings_conflict_settled( string $group ): void {
        // The takeover itself and the 1.6.0 pin are no saves by an admin.
        if ( (string) get_option( 'jpkcom_postfilter_settings_migrated', '' ) === '' ) {
            return;
        }
        if ( function_exists( function: 'jpkcom_postfilter_server_check_quietly' ) && jpkcom_postfilter_server_check_quietly() ) {
            return;
        }

        $conflict = jpkcom_postfilter_settings_conflict();
        if ( ! isset( $conflict[ $group ] ) ) {
            return;
        }

        unset( $conflict[ $group ] );
        if ( $conflict === [] ) {
            delete_option( 'jpkcom_postfilter_settings_conflict' );
        } else {
            update_option( 'jpkcom_postfilter_settings_conflict', $conflict, true );
        }
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_conflict_differences' ) ) {
    /**
     * The keys in which two states of a group differ, with short values
     *
     * @since 1.8.0
     *
     * @param array<string, mixed>      $active   Values in use.
     * @param array<string, mixed>|null $database Values the database held, null for none.
     * @return array<string, array{0: string, 1: string}> Key => [ in use, database ].
     */
    function jpkcom_postfilter_settings_conflict_differences( array $active, ?array $database ): array {
        $active   = jpkcom_postfilter_settings_comparable( $active );
        $database = jpkcom_postfilter_settings_comparable( $database ?? [] );

        $short = static function ( array $settings, string $key ): string {
            if ( ! array_key_exists( $key, $settings ) ) {
                return '–';
            }
            $value = $settings[ $key ];
            if ( $key === 'groups' && is_array( $value ) ) {
                // Taxonomy names say more than the start of the nested array.
                $value = array_map( static fn( mixed $g ): string => is_array( $g ) && is_scalar( $g['taxonomy'] ?? null ) ? (string) $g['taxonomy'] : '?', $value );
            }
            $text = is_string( $value ) ? $value : (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

            return mb_strlen( $text ) > 80 ? mb_substr( $text, 0, 80 ) . '…' : $text;
        };

        $out = [];
        foreach ( array_keys( $active + $database ) as $key ) {
            $key  = (string) $key;
            $same = array_key_exists( $key, $active ) && array_key_exists( $key, $database ) && $active[ $key ] === $database[ $key ];
            if ( ! $same ) {
                $out[ $key ] = [ $short( $active, $key ), $short( $database, $key ) ];
            }
        }

        return $out;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_conflict_notice' ) ) {
    /**
     * admin_notices: file and database differed - which settings are right?
     *
     * Stays until somebody decides. Only for users who may change the settings.
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_settings_conflict_notice(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $conflict = jpkcom_postfilter_settings_conflict();
        if ( $conflict === [] ) {
            return;
        }

        $pages = [
            'general'       => __( 'General', 'jpkcom-post-filter' ),
            'filter_groups' => __( 'Filter Groups', 'jpkcom-post-filter' ),
            'layout'        => __( 'Layout & Design', 'jpkcom-post-filter' ),
            'cache'         => __( 'Cache', 'jpkcom-post-filter' ),
        ];
        ?>
        <div class="notice notice-warning">
            <p><strong><?php esc_html_e( 'JPKCom Post Filter: two different sets of settings were found on this site.', 'jpkcom-post-filter' ); ?></strong></p>
            <p><?php esc_html_e( 'Earlier versions kept a copy of the settings in a file and preferred it to the database. Here the two differed, usually because the database was imported or restored. The site keeps running with the settings from the file, as before; they are now stored in the database. Please decide which ones are right:', 'jpkcom-post-filter' ); ?></p>
            <table class="widefat striped" style="max-width:60em;">
                <thead>
                    <tr>
                        <th scope="col"><?php esc_html_e( 'Setting', 'jpkcom-post-filter' ); ?></th>
                        <th scope="col"><?php esc_html_e( 'In use now', 'jpkcom-post-filter' ); ?></th>
                        <th scope="col"><?php esc_html_e( 'Was in the database', 'jpkcom-post-filter' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $conflict as $group => $values ) : ?>
                        <?php foreach ( jpkcom_postfilter_settings_conflict_differences( $values['active'], $values['database'] ) as $key => [ $active, $database ] ) : ?>
                            <tr>
                                <th scope="row"><?php echo esc_html( $pages[ $group ] ); ?>: <code><?php echo esc_html( $key ); ?></code></th>
                                <td><?php echo esc_html( $active ); ?></td>
                                <td><?php echo esc_html( $database ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="jpkcom_postfilter_settings_conflict">
                <?php wp_nonce_field( 'jpkcom_postfilter_settings_conflict' ); ?>
                <p>
                    <button type="submit" class="button button-primary" name="use" value="active"><?php esc_html_e( 'Keep the settings in use', 'jpkcom-post-filter' ); ?></button>
                    <button type="submit" class="button" name="use" value="database"><?php esc_html_e( 'Use the settings from the database', 'jpkcom-post-filter' ); ?></button>
                </p>
            </form>
        </div>
        <?php
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_conflict_resolve' ) ) {
    /**
     * Apply the decision of the notice
     *
     * "Database": each group goes through update_option(), so a managed
     * .htaccess block is loosened first and the rewrite rules follow. A group
     * the .htaccess sync refuses keeps its conflict.
     *
     * @since 1.8.0
     *
     * @param string $use `active` or `database`.
     * @return bool False when a group could not be switched.
     */
    function jpkcom_postfilter_settings_conflict_resolve( string $use ): bool {
        $conflict = jpkcom_postfilter_settings_conflict();

        if ( $use !== 'database' ) {
            delete_option( 'jpkcom_postfilter_settings_conflict' );
            return true;
        }

        $done = true;
        foreach ( $conflict as $group => $values ) {
            // No row: the plugin would have run on its defaults.
            $wanted = $values['database'] ?? jpkcom_postfilter_default_settings()[ $group ];
            jpkcom_postfilter_settings_store_as_is( $group, $wanted, quiet: false );

            if ( get_option( 'jpkcom_postfilter_' . $group ) === $wanted ) {
                jpkcom_postfilter_settings_conflict_settled( $group );
            } else {
                $done = false;
            }
        }

        return $done;
    }
}


if ( ! function_exists( function: 'jpkcom_postfilter_settings_conflict_action' ) ) {
    /**
     * admin-post.php: a button of the notice
     *
     * @since 1.8.0
     *
     * @return void
     */
    function jpkcom_postfilter_settings_conflict_action(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'jpkcom-post-filter' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( 'jpkcom_postfilter_settings_conflict' );

        $use = sanitize_key( is_string( $_POST['use'] ?? null ) ? $_POST['use'] : '' );

        if ( ! in_array( $use, [ 'active', 'database' ], true ) || ! jpkcom_postfilter_settings_conflict_resolve( $use ) ) {
            // The .htaccess sync says why it refused.
            $messages = array_filter( array_column( get_settings_errors(), 'message' ), 'is_string' );
            $text     = $messages !== [] ? implode( ' ', array_unique( $messages ) ) : __( 'The settings could not be switched. Please try again.', 'jpkcom-post-filter' );
            wp_die( esc_html( $text ), '', [ 'response' => 409, 'back_link' => true ] );
        }

        wp_safe_redirect( admin_url( 'admin.php?page=jpkcom-post-filter&settings-updated=true' ) );
        exit;
    }
}


// ---------------------------------------------------------------------------
// Hooks
// ---------------------------------------------------------------------------

add_action( 'init', 'jpkcom_postfilter_run_update_steps', 98 );
add_action( 'admin_notices', 'jpkcom_postfilter_settings_conflict_notice', 10, 0 );
add_action( 'admin_post_jpkcom_postfilter_settings_conflict', 'jpkcom_postfilter_settings_conflict_action', 10, 0 );

foreach ( JPKCOM_POSTFILTER_SETTINGS_GROUPS as $jpkpf_group ) {
    foreach ( [ 'update_option_', 'add_option_', 'delete_option_' ] as $jpkpf_event ) {
        add_action(
            $jpkpf_event . 'jpkcom_postfilter_' . $jpkpf_group,
            static function () use ( $jpkpf_group ): void {
                jpkcom_postfilter_settings_conflict_settled( $jpkpf_group );
            },
            40,
            0
        );
    }
}
unset( $jpkpf_group, $jpkpf_event );
