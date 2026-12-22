<?php
/*
Plugin Name: JPKCom Post Filter
Plugin URI: https://github.com/JPKCom/jpkcom-post-filter
Description: Faceted navigation and filtering for Posts, Pages and Custom Post Types via WordPress taxonomies. Supports SEO-friendly URLs, AJAX filtering with history.pushState, and No-JS fallback.
Version: 1.8.0
Author: Jean Pierre Kolb <jpk@jpkc.com>
Author URI: https://www.jpkc.com/
Contributors: JPKCom
Tags: Taxonomy, Tags, Filters, Facets, Navigation
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.8.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: jpkcom-post-filter
Domain Path: /languages
Update URI: https://github.com/JPKCom/jpkcom-post-filter
*/

declare(strict_types=1);

if ( ! defined( constant_name: 'WPINC' ) ) {
    die;
}

/**
 * Plugin Constants
 *
 * All constants can be overridden in wp-config.php before the plugin loads.
 *
 * @since 1.0.0
 */
if ( ! defined( 'JPKCOM_POSTFILTER_VERSION' ) ) {
    define( 'JPKCOM_POSTFILTER_VERSION', '1.8.0' );
}

if ( ! defined( 'JPKCOM_POSTFILTER_BASENAME' ) ) {
    define( 'JPKCOM_POSTFILTER_BASENAME', plugin_basename( __FILE__ ) );
}

if ( ! defined( 'JPKCOM_POSTFILTER_PLUGIN_PATH' ) ) {
    define( 'JPKCOM_POSTFILTER_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );
}

if ( ! defined( 'JPKCOM_POSTFILTER_PLUGIN_URL' ) ) {
    define( 'JPKCOM_POSTFILTER_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}

// Where versions up to 1.7.3 kept a copy of the settings. Only used to take
// those files over and remove them (includes/settings-migration.php).
if ( ! defined( 'JPKCOM_POSTFILTER_SETTINGS_DIR' ) ) {
    define( 'JPKCOM_POSTFILTER_SETTINGS_DIR', WP_CONTENT_DIR . '/.ht.jpkcom-post-filter-settings' );
}

if ( ! defined( 'JPKCOM_POSTFILTER_CACHE_ENABLED' ) ) {
    define( 'JPKCOM_POSTFILTER_CACHE_ENABLED', true );
}

if ( ! defined( 'JPKCOM_POSTFILTER_ABILITIES' ) ) {
    define( 'JPKCOM_POSTFILTER_ABILITIES', true );
}


if ( ! defined( 'JPKCOM_POSTFILTER_DEBUG' ) ) {
    define( 'JPKCOM_POSTFILTER_DEBUG', defined( 'WP_DEBUG' ) && WP_DEBUG );
}

if ( ! defined( 'JPKCOM_POSTFILTER_URL_ENDPOINT' ) ) {
    define( 'JPKCOM_POSTFILTER_URL_ENDPOINT', 'filter' );
}


/**
 * Load plugin includes
 *
 * @since 1.0.0
 */
$jpkcom_postfilter_includes = [
    'includes/helpers.php',
    'includes/cache-manager.php',
    'includes/settings.php',
    'includes/settings-migration.php',
    'includes/internal-types.php',
    'includes/template-loader.php',
    'includes/rewrite-lifecycle.php',
    'includes/taxonomies.php',
    'includes/url-policy.php',
    'includes/url-routing.php',
    'includes/canonical-target.php',
    'includes/crawl-guard.php',
    'includes/server-rules.php',
    'includes/server-rules-render.php',
    'includes/htaccess-manager.php',
    'includes/htaccess-sync.php',
    'includes/server-rules-check.php',
    'includes/server-rules-admin.php',
    'includes/fragment-response.php',
    'includes/query-handler.php',
    'includes/abilities.php',
    'includes/filter-injection.php',
    'includes/shortcodes.php',
    'includes/blocks.php',
    'includes/elementor-widgets.php',
    'includes/oxygen-elements.php',
    'includes/assets-enqueue.php',
    'includes/admin-pages.php',
];

foreach ( $jpkcom_postfilter_includes as $include_file ) {
    $full_path = JPKCOM_POSTFILTER_PLUGIN_PATH . $include_file;
    if ( file_exists( $full_path ) ) {
        require_once $full_path;
    } elseif ( JPKCOM_POSTFILTER_DEBUG ) {
        error_log( "[jpkcom-post-filter] Missing include: {$include_file}" );
    }
}


/**
 * Initialize Plugin Updater
 *
 * Loads and initializes the GitHub-based plugin updater with SHA256 checksum verification.
 *
 * @since 1.0.0
 * @return void
 */
add_action( 'init', static function (): void {
    $updater_file = JPKCOM_POSTFILTER_PLUGIN_PATH . 'includes/class-plugin-updater.php';

    if ( file_exists( $updater_file ) ) {
        require_once $updater_file;

        if ( class_exists( 'JPKComPostFilterGitUpdate\\JPKComGitPluginUpdater' ) ) {
            new \JPKComPostFilterGitUpdate\JPKComGitPluginUpdater(
                plugin_file: __FILE__,
                current_version: JPKCOM_POSTFILTER_VERSION,
                manifest_url: 'https://jpkcom.github.io/jpkcom-post-filter/plugin_jpkcom-post-filter.json'
            );
        }
    }
}, 5 );


/**
 * Load plugin text domain for translations
 *
 * Loads translation files from the /languages directory.
 *
 * @since 1.0.0
 * @return void
 */
function jpkcom_postfilter_textdomain(): void {
    load_plugin_textdomain(
        'jpkcom-post-filter',
        false,
        dirname( path: JPKCOM_POSTFILTER_BASENAME ) . '/languages'
    );
}

add_action( 'plugins_loaded', 'jpkcom_postfilter_textdomain' );


/**
 * Plugin activation hook
 *
 * Has the next request flush the rewrite rules. Not inline: WordPress includes a plugin to activate it after
 * `init`, where the filter routes are added, so an inline flush wrote the
 * rules without them (1.7.2 and earlier: every filter URL answered 404 after
 * an activation until the permalinks were saved; see
 * `includes/rewrite-lifecycle.php`).
 *
 * @since 1.0.0
 * @since 1.7.3 The flush runs on the next request (init, priority 999).
 * @return void
 */
function jpkcom_postfilter_activate(): void {
    // Flush on the next request, once every filter route is registered.
    jpkcom_postfilter_schedule_rewrite_flush();

    // 1.6.0: a managed .htaccess block left from an earlier installation is
    // synced (option still set) or removed (option gone). Nothing is set up.
    if ( function_exists( 'jpkcom_postfilter_htaccess_lifecycle' ) ) {
        jpkcom_postfilter_htaccess_lifecycle();
    }
}

register_activation_hook( __FILE__, 'jpkcom_postfilter_activate' );


/**
 * Plugin deactivation hook
 *
 * Takes the plugin's own routes and custom taxonomies out of the rewrite
 * rules, then flushes. Up to 1.7.2 it flushed while they were still
 * registered in this request, so they stayed in the database after the
 * deactivation. Since 1.6.0 it also removes the managed .htaccess block and
 * its option: with the plugin gone, a server rule built from its settings
 * would only be in the way.
 *
 * @since 1.0.0
 * @since 1.7.3 Removes its own rewrite rules before the flush.
 * @return void
 */
function jpkcom_postfilter_deactivate(): void {
    if ( function_exists( 'jpkcom_postfilter_htaccess_deactivate' ) ) {
        jpkcom_postfilter_htaccess_deactivate();
    }
    if ( isset( $GLOBALS['wp_rewrite'] ) && is_object( $GLOBALS['wp_rewrite'] ) ) {
        jpkcom_postfilter_remove_own_rewrites( $GLOBALS['wp_rewrite'] );
    }
    flush_rewrite_rules();
}

register_deactivation_hook( __FILE__, 'jpkcom_postfilter_deactivate' );


/**
 * Flush rewrite rules once after the plugin version changes
 *
 * The activation hook does not run on an update — WordPress only fires it when
 * a plugin is activated. So a release that adds or changes a rewrite rule
 * (1.2.0 added the fragment routes) would ship rules that never reach the
 * database, and the new URLs would 404 until someone re-saved the permalink
 * settings by hand.
 *
 * Runs late on `init` so every add_rewrite_rule() call has already happened.
 *
 * @since 1.2.0
 * @return void
 */
function jpkcom_postfilter_maybe_flush_rewrites(): void {

    if ( (string) get_option( 'jpkcom_postfilter_rewrite_version', '' ) === JPKCOM_POSTFILTER_VERSION ) {
        return;
    }

    // 1.8.0: what this request loaded at its start may predate the update
    // steps of another one. The migration below writes the whole General array
    // back, and would undo them. If the other one is through, its flag still
    // makes this request flush (init 999), or the rules just read are new.
    // Without the function, OPcache still holds the old settings.php: the next
    // request goes on.
    if ( ! function_exists( 'jpkcom_postfilter_settings_refresh' ) ) {
        return;
    }
    jpkcom_postfilter_settings_refresh();
    if ( (string) get_option( 'jpkcom_postfilter_rewrite_version', '' ) === JPKCOM_POSTFILTER_VERSION ) {
        return;
    }

    // 1.6.0: the default of max_filters_per_group is 2. Installations from
    // before 1.6.0 keep 3. Runs while the marker still holds the old version
    // (the function compares it with 1.6.0; a fresh install has '' there) and
    // before update_option() below overwrites it. Never
    // refused for an unwritable .htaccess: the marker below means it would not
    // run again (the block is still loosened when it can be).
    if ( function_exists( 'jpkcom_postfilter_htaccess_without_refusal' ) ) {
        jpkcom_postfilter_htaccess_without_refusal( 'jpkcom_postfilter_migrate_pin_per_group_cap' );
    } else {
        jpkcom_postfilter_migrate_pin_per_group_cap();
    }
    // Another request may have pinned the value first: update_option() then
    // finds no changed row and leaves this request's copy without it, and a
    // valid filter URL would be answered with 410.
    jpkcom_postfilter_settings_refresh();

    flush_rewrite_rules();

    // 1.7.3: the flush above only runs on `wp_loaded`, and the marker below is
    // written before that, so a request that started in between saw the new
    // marker with the old rules. The flag makes every such request flush too
    // until the rules are written (jpkcom_postfilter_clear_rewrite_flush());
    // set before the marker, so a request that sees the marker sees the flag.
    // The reset is hooked here too, not only through the flag: parallel
    // requests that all saw the old marker all set it, and for all but the
    // first core's update_option() finds no changed row and leaves their
    // option cache on '0', so their init-999 handler would not hook it.
    jpkcom_postfilter_schedule_rewrite_flush();
    add_action( 'wp_loaded', 'jpkcom_postfilter_clear_rewrite_flush', PHP_INT_MAX );

    // 1.6.0: a new version may build other rules from the same settings.
    if ( function_exists( 'jpkcom_postfilter_htaccess_lifecycle' ) ) {
        jpkcom_postfilter_htaccess_lifecycle();
    }

    // Autoloaded since 1.5.0: these options are read on every request, and
    // without a persistent object cache each non-autoloaded one costs its own
    // SELECT. update_option() only changes the autoload flag together with the
    // value, so existing installations are switched over explicitly, once.
    update_option( 'jpkcom_postfilter_rewrite_version', JPKCOM_POSTFILTER_VERSION, true );

    // 1.8.0: the update steps (init 98) belong to this version change and are
    // through with it. See jpkcom_postfilter_update_step_due().
    if ( get_option( 'jpkcom_postfilter_auto_inject_migrated' ) === '2' ) {
        update_option( 'jpkcom_postfilter_auto_inject_migrated', '1', true );
    }

    if ( get_option( 'jpkcom_postfilter_flush_rewrite', null ) === null ) {
        update_option( 'jpkcom_postfilter_flush_rewrite', '0', true );
    }

    // 1.8.0: settings files a downgrade in between may have written again.
    if ( get_option( 'jpkcom_postfilter_settings_migrated' ) === 'done' ) {
        jpkcom_postfilter_settings_remove_files();
    }

    if ( function_exists( 'wp_set_option_autoload_values' ) ) {
        wp_set_option_autoload_values( [
            'jpkcom_postfilter_flush_rewrite' => true,
            'jpkcom_postfilter_general'       => true,
            'jpkcom_postfilter_layout'        => true,
            'jpkcom_postfilter_cache'         => true,
            'jpkcom_postfilter_filter_groups' => true,
        ] );
    }
}

add_action( 'init', 'jpkcom_postfilter_maybe_flush_rewrites', 99 );
