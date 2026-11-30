<?php
/**
 * TSO Options & Tables Cleaner — wp_options keys and plugin/theme history tracking
 * @package TSO_Options_Tables_Cleaner
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function tsootc_get_option_key_map( $force_reload = false ) {
    static $cache = null;
    if ( $cache === null || $force_reload ) {
        $raw   = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_OPTION_KEY_MAP, array() );
        $cache = is_array( $raw ) ? $raw : array();
    }
    return $cache;
}

/**
 * Persist the automatic option-key → owner map.
 *
 * Does not invalidate the wp_options tab payload cache by default (that cache is
 * expensive to rebuild). Call {@see tsootc_options_tab_invalidate_cache()} when
 * plugins/themes change or the user requests "Refresh detection".
 *
 * @param array $map                         Option key map.
 * @param bool  $invalidate_options_tab_cache When true, drop grouped wp_options cache.
 * @return void
 */
function tsootc_option_key_map_save( $map, $invalidate_options_tab_cache = false ) {
    // Límit de seguretat: màxim 2000 entrades
    if ( count( $map ) > 2000 ) {
        $map = array_slice( $map, -2000, null, true );
    }
    tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_OPTION_KEY_MAP, $map, false );
    tsootc_get_option_key_map( true ); // reset static cache
    if ( $invalidate_options_tab_cache && function_exists( 'tsootc_options_tab_invalidate_cache' ) ) {
        tsootc_options_tab_invalidate_cache();
    }
    if ( function_exists( 'tsootc_history_reset_caches' ) ) {
        tsootc_history_reset_caches();
    }
}

/**
 * Snapshot current wp_options keys (minus transients).
 *
 * Memoized per request: within a single 'activated_plugin' dispatch, several
 * hooked callbacks (map_keys at priority 20, deep_codescan/remap at priority 25)
 * read this back-to-back with no option writes in between, which previously
 * meant one full wp_options scan per callback (2x per activated plugin — 229
 * queries on a bulk-activate of ~115 plugins). Callers that need a guaranteed
 * fresh read of the *current* DB state (baseline "before" snapshots taken right
 * before a mutation, or "after" snapshots taken right after one) must pass
 * $force_reload = true. Callers that just need "the state as of a moment ago
 * in this same request, nothing has written since" can rely on the cache.
 *
 * @param bool $force_reload Bypass the static cache and re-query wp_options.
 * @return array<string,int> option_name => 1
 */
function tsootc_snapshot_option_keys( $force_reload = false ) {
    $cache = &tsootc_option_keys_scan_cache();
    if ( $force_reload || null === $cache ) {
        global $wpdb;
        $keys = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '_transient_%' AND option_name NOT LIKE '_site_transient_%'"
        );
        $cache = array_flip( $keys ?: array() );
    }
    return $cache;
}

/**
 * Option names for maintenance scans, reusing this request's last scan while no option row was added or deleted.
 *
 * Unlike tsootc_snapshot_option_keys( true ), which always queries (before/after snapshots around a mutation),
 * this skips the query when WordPress reported no add_option/delete_option since the last scan.
 *
 * @return array<string,int> option_name => 1
 */
function tsootc_snapshot_option_keys_reusable() {
    return tsootc_snapshot_option_keys( null === tsootc_option_keys_scan_cache() );
}

/**
 * Per-request store behind tsootc_snapshot_option_keys().
 *
 * @return array<string,int>|null
 */
function &tsootc_option_keys_scan_cache() {
    static $cache = null;
    return $cache;
}

/**
 * Drop the stored option-name scan when an option row is added or deleted.
 *
 * @return void
 */
function tsootc_invalidate_option_keys_scan_cache() {
    $cache = &tsootc_option_keys_scan_cache();
    $cache = null;
}
add_action( 'added_option', 'tsootc_invalidate_option_keys_scan_cache', 10, 0 );
add_action( 'deleted_option', 'tsootc_invalidate_option_keys_scan_cache', 10, 0 );

/**
 * Map owner token stored in tso_option_key_map for a theme stylesheet.
 *
 * @param string $stylesheet Theme stylesheet slug.
 * @return string e.g. theme:customizr
 */
function tsootc_theme_option_map_owner( $stylesheet ) {
    $stylesheet = sanitize_title( (string) $stylesheet );
    if ( '' === $stylesheet ) {
        return '';
    }
    return 'theme:' . $stylesheet;
}

/**
 * Whether an owner token in tso_option_key_map still belongs on this site.
 *
 * Theme rows use theme:stylesheet (not plugin bootstrap paths). Deleted themes
 * stay valid so mapped_on_delete / orphan attribution is not wiped by cron.
 * Malformed theme: tokens are purged.
 *
 * @param string   $owner            Plugin bootstrap path or theme:stylesheet.
 * @param string[] $installed_files  Plugin bootstrap paths from get_plugins().
 * @return bool
 */
function tsootc_option_key_map_owner_is_valid( $owner, array $installed_files ) {
    $owner = (string) $owner;
    if ( '' === $owner ) {
        return false;
    }
    if ( 0 === strpos( $owner, 'theme:' ) ) {
        $stylesheet = sanitize_title( substr( $owner, 6 ) );
        return '' !== $stylesheet;
    }
    return in_array( $owner, $installed_files, true );
}

/**
 * Human label for a theme history / mapping row.
 *
 * @param string $stylesheet Theme stylesheet slug.
 * @return string
 */
function tsootc_get_theme_label_for_history( $stylesheet ) {
    $stylesheet = sanitize_title( (string) $stylesheet );
    if ( '' === $stylesheet ) {
        return '';
    }
    if ( function_exists( 'tsootc_format_theme_group_label' ) ) {
        return tsootc_format_theme_group_label( $stylesheet );
    }
    $theme = wp_get_theme( $stylesheet );
    return $theme->exists() ? (string) $theme->get( 'Name' ) : $stylesheet;
}

/**
 * Assign newly appeared wp_options keys to a plugin file or theme owner.
 *
 * @param array  $before_keys Keys present before the event (option_name => 1).
 * @param string $owner_file  Plugin bootstrap path or theme:stylesheet.
 * @param string $owner_type  plugin|theme.
 * @param string $owner_label Display label for history.
 * @return array{assigned_keys:string[],candidate_total:int}
 */
function tsootc_assign_new_option_keys_from_diff( array $before_keys, $owner_file, $owner_type, $owner_label ) {
    $owner_file  = (string) $owner_file;
    $owner_type  = ( 'theme' === $owner_type ) ? 'theme' : 'plugin';
    $owner_label = (string) $owner_label;

    if ( '' === $owner_file || '' === $owner_label ) {
        return array(
            'assigned_keys'   => array(),
            'candidate_total' => 0,
        );
    }

    $after    = tsootc_snapshot_option_keys( true ); // fresh: options just written by this activation/switch
    $new_keys = array_diff_key( $after, $before_keys );
    if ( empty( $new_keys ) ) {
        return array(
            'assigned_keys'   => array(),
            'candidate_total' => 0,
        );
    }

    $candidate_total    = 0;
    $assigned_keys      = array();
    $map                = tsootc_get_option_key_map();
    $installed_plugins  = function_exists( 'tsootc_get_installed_plugins' ) ? tsootc_get_installed_plugins() : array();

    foreach ( array_keys( $new_keys ) as $key ) {
        $key = (string) $key;
        if ( tsootc_is_wp_core_option( $key ) ) {
            continue;
        }
        if ( tsootc_starts_with_legacy_wp_options_prefix( $key ) ) {
            continue;
        }
        if ( function_exists( 'tsootc_option_is_hosting_softaculous_key' )
            && tsootc_option_is_hosting_softaculous_key( $key ) ) {
            continue;
        }
        $candidate_total++;
        if ( ! isset( $map[ $key ] ) ) {
            if ( 'plugin' === $owner_type && false !== strpos( $owner_file, '/' ) ) {
                if ( function_exists( 'tsootc_auto_option_map_is_safe_for_option' )
                    && ! tsootc_auto_option_map_is_safe_for_option( $key, $owner_file, $installed_plugins ) ) {
                    continue;
                }
                $owner_folder = function_exists( 'tsootc_normalize_plugin_folder_slug' )
                    ? tsootc_normalize_plugin_folder_slug( dirname( $owner_file ) )
                    : strtolower( dirname( $owner_file ) );
                if ( function_exists( 'tsootc_option_key_matches_plugin_folder_evidence' )
                    && ! tsootc_option_key_matches_plugin_folder_evidence( $key, $owner_folder ) ) {
                    continue;
                }
                if ( function_exists( 'tsootc_option_key_expected_plugin_folders' ) ) {
                    $expected = tsootc_option_key_expected_plugin_folders( $key );
                    if ( ! empty( $expected ) && ! in_array( $owner_folder, $expected, true ) ) {
                        continue;
                    }
                }
            }
            $map[ $key ]     = $owner_file;
            $assigned_keys[] = $key;
        }
    }

    if ( ! empty( $assigned_keys ) ) {
        tsootc_option_key_map_save( $map );
    }

    if ( $candidate_total > 0 ) {
        tsootc_history_add_event(
            $owner_type,
            'keys_mapped',
            $owner_label,
            'theme' === $owner_type ? sanitize_title( substr( $owner_file, 6 ) ) : $owner_file,
            array(
                'option_keys'       => $assigned_keys,
                'option_keys_total' => $candidate_total,
            )
        );
    }

    if ( ! empty( $assigned_keys ) && function_exists( 'tsootc_codescan_flush_cache' ) ) {
        tsootc_codescan_flush_cache();
    }

    return array(
        'assigned_keys'   => $assigned_keys,
        'candidate_total' => $candidate_total,
    );
}

/**
 * After install/update: map existing wp_options keys to the plugin (not only diff new keys).
 *
 * Rebuilds the code-scan index and uses prefix hints + detection for keys already present.
 *
 * @param string $plugin_file       Plugin bootstrap path.
 * @param bool   $rebuild_codescan  When true, flush and rebuild the code-scan index first.
 * @return array{assigned_keys:string[],candidate_total:int}
 */
function tsootc_remap_existing_options_to_plugin_file( $plugin_file, $rebuild_codescan = true ) {
    $plugin_file = (string) $plugin_file;
    if ( '' === $plugin_file || false === strpos( $plugin_file, '/' ) ) {
        return array(
            'assigned_keys'   => array(),
            'candidate_total' => 0,
        );
    }

    if ( $rebuild_codescan && function_exists( 'tsootc_codescan_flush_cache' ) ) {
        tsootc_codescan_flush_cache();
    }

    $installed_plugins = function_exists( 'tsootc_get_installed_plugins' ) ? tsootc_get_installed_plugins() : array();
    $owner_folder      = function_exists( 'tsootc_normalize_plugin_folder_slug' )
        ? tsootc_normalize_plugin_folder_slug( dirname( $plugin_file ) )
        : strtolower( dirname( $plugin_file ) );
    $index             = function_exists( 'tsootc_codescan_get_option_index' )
        ? tsootc_codescan_get_option_index( (bool) $rebuild_codescan )
        : array( 'exact' => array(), 'prefix' => array() );
    $map               = tsootc_reload_stored_plugin_map( TSOOTC_STORED_OPTION_OPTION_KEY_MAP );
    $assigned_keys     = array();
    $candidate_total   = 0;

    // This pass runs in a later request. An earlier snapshot in that request can
    // miss keys the plugin wrote on admin_init, so reload from the database.
    foreach ( array_keys( tsootc_snapshot_option_keys_reusable() ) as $key ) {
        $key = (string) $key;
        if ( tsootc_is_wp_core_option( $key ) || tsootc_starts_with_legacy_wp_options_prefix( $key ) ) {
            continue;
        }
        if ( isset( $map[ $key ] ) ) {
            continue;
        }

        $candidate_total++;
        $matched = false;

        if ( function_exists( 'tsootc_codescan_find_mapping' ) ) {
            $mapping = tsootc_codescan_find_mapping( $key, $index );
            if ( is_array( $mapping ) && ! empty( $mapping['file'] ) && (string) $mapping['file'] === $plugin_file ) {
                $matched = true;
            }
        }

        if ( ! $matched && function_exists( 'tsootc_detect_plugin_with_history' ) ) {
            $detected = tsootc_detect_plugin_with_history( $key, $installed_plugins );
            if ( is_array( $detected ) && ! empty( $detected['file'] ) && (string) $detected['file'] === $plugin_file ) {
                $matched = true;
            } elseif ( is_array( $detected ) && ! empty( $detected['folder'] ) ) {
                $det_folder = function_exists( 'tsootc_normalize_plugin_folder_slug' )
                    ? tsootc_normalize_plugin_folder_slug( (string) $detected['folder'] )
                    : strtolower( sanitize_file_name( (string) $detected['folder'] ) );
                if ( $det_folder === $owner_folder ) {
                    $matched = true;
                }
            }
        }

        if ( ! $matched && function_exists( 'tsootc_option_key_expected_plugin_folders' ) ) {
            $expected = tsootc_option_key_expected_plugin_folders( $key );
            if ( ! empty( $expected ) && in_array( $owner_folder, $expected, true ) ) {
                $matched = true;
            }
        }

        if ( ! $matched ) {
            continue;
        }

        if ( function_exists( 'tsootc_auto_option_map_is_safe_for_option' )
            && ! tsootc_auto_option_map_is_safe_for_option( $key, $plugin_file, $installed_plugins ) ) {
            continue;
        }
        if ( function_exists( 'tsootc_option_key_matches_plugin_folder_evidence' )
            && ! tsootc_option_key_matches_plugin_folder_evidence( $key, $owner_folder ) ) {
            continue;
        }

        $map[ $key ]     = $plugin_file;
        $assigned_keys[] = $key;
    }

    if ( ! empty( $assigned_keys ) ) {
        tsootc_option_key_map_save( $map );
        if ( ! tsootc_history_merge_recent_remap_list( $plugin_file, 'keys_mapped', 'option_keys', 'option_keys_total', $assigned_keys )
            && function_exists( 'tsootc_history_add_event' ) ) {
            tsootc_history_add_event(
                'plugin',
                'keys_mapped',
                function_exists( 'tsootc_history_get_plugin_name' )
                    ? tsootc_history_get_plugin_name( $plugin_file )
                    : $plugin_file,
                $plugin_file,
                array(
                    'option_keys'       => $assigned_keys,
                    'option_keys_total' => count( $assigned_keys ),
                    'trigger'           => 'remap',
                )
            );
        }
    }

    return array(
        'assigned_keys'   => $assigned_keys,
        'candidate_total' => $candidate_total,
    );
}

/**
 * Snapshot wp_options keys at the start of an admin request (before theme switch).
 *
 * @return void
 */
function tsootc_pre_switch_theme_snapshot() {
    if ( ! is_admin() ) {
        return;
    }

    // Only the screens where a theme switch can actually happen (Appearance > Themes,
    // the Customizer). Running the full wp_options key scan + transient write on every
    // admin_init hit every wp-admin page load for no benefit.
    global $pagenow;
    if ( ! in_array( $pagenow, array( 'themes.php', 'customize.php' ), true ) ) {
        return;
    }

    tsootc_set_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_SWITCH_THEME_SNAPSHOT, tsootc_snapshot_option_keys( true ), 120 );
}
add_action( 'admin_init', 'tsootc_pre_switch_theme_snapshot', 1 );

/**
 * After theme switch: map new wp_options keys to the activated theme.
 *
 * @param string   $new_name  New theme name.
 * @param WP_Theme $new_theme New theme object.
 * @param WP_Theme $old_theme Previous theme object.
 * @return void
 */
function tsootc_post_switch_theme_map_keys( $new_name, $new_theme, $old_theme ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $old_theme reserved for future use
    if ( ! ( $new_theme instanceof WP_Theme ) ) {
        return;
    }

    $stylesheet = sanitize_title( (string) $new_theme->get_stylesheet() );
    if ( '' === $stylesheet ) {
        return;
    }

    $before = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_SWITCH_THEME_SNAPSHOT );
    tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_SWITCH_THEME_SNAPSHOT );
    if ( ! is_array( $before ) ) {
        return;
    }

    $label = function_exists( 'tsootc_get_theme_label_for_history' )
        ? tsootc_get_theme_label_for_history( $stylesheet )
        : (string) $new_name;

    tsootc_assign_new_option_keys_from_diff(
        $before,
        tsootc_theme_option_map_owner( $stylesheet ),
        'theme',
        $label
    );
}
add_action( 'switch_theme', 'tsootc_post_switch_theme_map_keys', 25, 3 );

// Hook PRE-activació: guardar snapshot de claus actuals
function tsootc_pre_activate_snapshot( $plugin_file ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Hook signature.
    tsootc_set_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_ACTIVATE_SNAPSHOT, tsootc_snapshot_option_keys( true ), 30 );
}
add_action( 'activate_plugin', 'tsootc_pre_activate_snapshot', 1, 1 );

/**
 * Snapshot database tables before plugin activation (dbDelta may create new tables).
 *
 * @param string $plugin_file Plugin bootstrap path.
 * @return void
 */
function tsootc_pre_activate_table_snapshot( $plugin_file ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Hook signature.
    tsootc_set_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_ACTIVATE_TABLE_SNAPSHOT, tsootc_snapshot_tables(), 30 );
}
add_action( 'activate_plugin', 'tsootc_pre_activate_table_snapshot', 1, 1 );

// Hook POST-activació: calcular diff i desar el mapa
function tsootc_post_activate_map_keys( $plugin_file ) {
    $before = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_ACTIVATE_SNAPSHOT );
    tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_ACTIVATE_SNAPSHOT );
    if ( ! is_array( $before ) ) {
        return;
    }

    $plugin_file = (string) $plugin_file;
    if ( '' === $plugin_file || false === strpos( $plugin_file, '/' ) ) {
        return;
    }

    tsootc_assign_new_option_keys_from_diff(
        $before,
        $plugin_file,
        'plugin',
        tsootc_history_get_plugin_name( $plugin_file )
    );
}
add_action( 'activated_plugin', 'tsootc_post_activate_map_keys', 20, 1 );

/**
 * After activation: map newly created database tables to the activated plugin.
 *
 * @param string $plugin_file Plugin bootstrap path.
 * @return void
 */
function tsootc_post_activate_map_new_tables( $plugin_file ) {
    $before = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_ACTIVATE_TABLE_SNAPSHOT );
    tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_ACTIVATE_TABLE_SNAPSHOT );
    if ( ! is_array( $before ) ) {
        return;
    }

    $plugin_file = (string) $plugin_file;
    if ( '' === $plugin_file || false === strpos( $plugin_file, '/' ) ) {
        return;
    }

    $after      = tsootc_snapshot_tables();
    $new_tables = array_keys( array_diff_key( $after, $before ) );
    if ( empty( $new_tables ) ) {
        return;
    }

    $map          = tsootc_get_table_key_map();
    $tables_added = array();
    foreach ( $new_tables as $table ) {
        $table = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $table );
        if ( '' === $table ) {
            continue;
        }
        if ( ! isset( $map[ $table ] ) ) {
            $map[ $table ]  = $plugin_file;
            $tables_added[] = $table;
        }
    }

    if ( empty( $tables_added ) ) {
        return;
    }

    tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_TABLE_KEY_MAP, $map, false );
    tsootc_get_table_key_map( true );
    tsootc_history_add_event(
        'plugin',
        'tables_mapped',
        tsootc_history_get_plugin_name( $plugin_file ),
        $plugin_file,
        array(
            'tables'       => $tables_added,
            'tables_total' => count( $new_tables ),
            'trigger'      => 'activation',
        )
    );
}
add_action( 'activated_plugin', 'tsootc_post_activate_map_new_tables', 21, 1 );

/**
 * Queue a plugin for the deep code-scan + remap pass.
 *
 * Used after install, update, and activation. The pass reads the plugin source and
 * walks wp_options keys and tables. It runs on WP-Cron, or when the Options & Tables
 * Cleaner screen is opened, whichever happens first.
 *
 * @param string $plugin_file Plugin bootstrap path.
 * @return void
 */
function tsootc_activation_scan_queue_add( $plugin_file ) {
    $plugin_file = (string) $plugin_file;
    if ( '' === $plugin_file || false === strpos( $plugin_file, '/' ) ) {
        return;
    }

    $queue = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_ACTIVATION_SCAN_QUEUE );
    if ( ! is_array( $queue ) ) {
        $queue = array();
    }
    if ( ! in_array( $plugin_file, $queue, true ) ) {
        $queue[] = $plugin_file;
        tsootc_set_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_ACTIVATION_SCAN_QUEUE, $queue, DAY_IN_SECONDS );
    }
}

/**
 * Schedule the queued deep scan once, a few seconds after the current request.
 *
 * @return void
 */
function tsootc_activation_scan_schedule() {
    if ( ! wp_next_scheduled( 'tsootc_process_activation_scan' ) ) {
        wp_schedule_single_event( time() + 5, 'tsootc_process_activation_scan' );
    }
    // Without WP-Cron the event never fires on its own; start the scan once this request ends.
    if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON && ! has_action( 'shutdown', 'tsootc_activation_scan_spawn_background' ) ) {
        add_action( 'shutdown', 'tsootc_activation_scan_spawn_background' );
    }
}

if ( ! defined( 'TSOOTC_SCAN_SPAWN_INLINE_AFTER' ) ) {
    // A background pass ends within the 25s queue budget plus the warm budget.
    define( 'TSOOTC_SCAN_SPAWN_INLINE_AFTER', 120 );
}

/**
 * Stored background-scan state, or null when none is running.
 *
 * @return array{ts:int,token:string}|null
 */
function tsootc_activation_scan_spawn_state() {
    $state = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_SCAN_SPAWN );
    if ( ! is_array( $state ) || empty( $state['ts'] ) ) {
        return null;
    }
    return array(
        'ts'    => (int) $state['ts'],
        'token' => isset( $state['token'] ) ? (string) $state['token'] : '',
    );
}

/**
 * Whether a background scan was started recently and may still be running.
 *
 * @return bool
 */
function tsootc_activation_scan_background_running() {
    $state = tsootc_activation_scan_spawn_state();
    return null !== $state && ( time() - $state['ts'] ) < TSOOTC_SCAN_SPAWN_INLINE_AFTER;
}

/**
 * Whether a background scan was started but did not finish in time (loopback blocked or fatal).
 *
 * @return bool
 */
function tsootc_activation_scan_background_stalled() {
    $state = tsootc_activation_scan_spawn_state();
    return null !== $state && ( time() - $state['ts'] ) >= TSOOTC_SCAN_SPAWN_INLINE_AFTER;
}

/**
 * Start the queued scan in a separate non-blocking request to this site.
 *
 * @return bool True when a background scan is running or was started.
 */
function tsootc_activation_scan_spawn_background() {
    if ( ! tsootc_activation_scan_queue_has_items() ) {
        return false;
    }
    if ( tsootc_activation_scan_background_running() ) {
        return true;
    }

    $token = wp_generate_password( 32, false, false );
    tsootc_set_stored_transient_by_id(
        TSOOTC_STORED_TRANSIENT_SCAN_SPAWN,
        array(
            'ts'    => time(),
            'token' => wp_hash( $token ),
        ),
        10 * MINUTE_IN_SECONDS
    );

    $response = wp_remote_post(
        admin_url( 'admin-ajax.php' ),
        array(
            'timeout'   => 0.01,
            'blocking'  => false,
            'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, same as spawn_cron().
            'body'      => array(
                'action' => 'tsootc_run_scan_queue',
                'token'  => $token,
            ),
        )
    );

    return ! is_wp_error( $response );
}

/**
 * Background request: drain the scan queue and rebuild the code-scan cache.
 *
 * Authenticated by the single-use token stored when the request was spawned.
 *
 * @return void
 */
function tsootc_ajax_run_scan_queue() {
    $state = tsootc_activation_scan_spawn_state();
    $token = tsootc_get_ajax_post_text( 'token' );
    if ( null === $state || '' === $state['token'] || '' === $token || ! hash_equals( $state['token'], wp_hash( $token ) ) ) {
        wp_die( '', '', array( 'response' => 403 ) );
    }

    tsootc_set_stored_transient_by_id(
        TSOOTC_STORED_TRANSIENT_SCAN_SPAWN,
        array(
            'ts'    => $state['ts'],
            'token' => '',
        ),
        10 * MINUTE_IN_SECONDS
    );

    ignore_user_abort( true );
    tsootc_process_activation_scan_queue();
    if ( function_exists( 'tsootc_codescan_warm_cache' ) ) {
        tsootc_codescan_warm_cache();
    }
    tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_SCAN_SPAWN );

    wp_die( '', '', array( 'response' => 200 ) );
}
add_action( 'wp_ajax_tsootc_run_scan_queue', 'tsootc_ajax_run_scan_queue' );
add_action( 'wp_ajax_nopriv_tsootc_run_scan_queue', 'tsootc_ajax_run_scan_queue' );

/**
 * Whether plugins are waiting for the post-activation deep scan.
 *
 * @return bool
 */
function tsootc_activation_scan_queue_has_items() {
    $queue = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_ACTIVATION_SCAN_QUEUE );
    return is_array( $queue ) && ! empty( $queue );
}

/**
 * Attribute tables created since a stored before-snapshot.
 *
 * @param array  $before     Table name => 1.
 * @param string $owner_file Plugin bootstrap.
 * @param string $trigger    History trigger.
 * @return string[] Tables newly mapped.
 */
function tsootc_assign_new_tables_from_before( array $before, $owner_file, $trigger ) {
    $owner_file = (string) $owner_file;
    $trigger    = (string) $trigger;
    if ( '' === $owner_file || false === strpos( $owner_file, '/' ) ) {
        return array();
    }

    $after      = tsootc_snapshot_tables();
    $new_tables = array_keys( array_diff_key( $after, $before ) );
    if ( empty( $new_tables ) ) {
        return array();
    }

    $map          = tsootc_get_table_key_map();
    $tables_added = array();
    foreach ( $new_tables as $table ) {
        $table = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $table );
        if ( '' === $table || isset( $map[ $table ] ) ) {
            continue;
        }
        $map[ $table ]  = $owner_file;
        $tables_added[] = $table;
    }
    if ( empty( $tables_added ) ) {
        return array();
    }

    tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_TABLE_KEY_MAP, $map, false );
    tsootc_get_table_key_map( true );
    tsootc_history_add_event(
        'plugin',
        'tables_mapped',
        tsootc_history_get_plugin_name( $owner_file ),
        $owner_file,
        array(
            'tables'       => $tables_added,
            'tables_total' => count( $new_tables ),
            'trigger'      => '' !== $trigger ? $trigger : 'update',
        )
    );

    return $tables_added;
}

/**
 * Diff one deferred upgrade snapshot, then drop it.
 *
 * @param string $transient_id Stored transient id.
 * @param string $list_key     keys|tables.
 * @param string $kind         plugin|theme.
 * @return void
 */
function tsootc_consume_deferred_upgrade_snapshot( $transient_id, $list_key, $kind ) {
    $snapshot = tsootc_get_stored_transient_by_id( $transient_id );
    if ( ! tsootc_upgrade_snapshot_is_deferred( $snapshot, $list_key ) ) {
        return;
    }
    tsootc_delete_stored_transient_by_id( $transient_id );

    $owner = (string) $snapshot['owner'];
    $list  = $snapshot[ $list_key ];
    if ( 'tables' === $list_key ) {
        tsootc_assign_new_tables_from_before( $list, $owner, 'update' );
        return;
    }

    if ( 'theme' === $kind ) {
        $theme = wp_get_theme( $owner );
        $name  = function_exists( 'tsootc_get_theme_label_for_history' )
            ? tsootc_get_theme_label_for_history( $owner )
            : ( $theme->exists() ? (string) $theme->get( 'Name' ) : $owner );
        tsootc_assign_new_option_keys_from_diff(
            $list,
            tsootc_theme_option_map_owner( $owner ),
            'theme',
            $name
        );
        return;
    }

    $diff = tsootc_assign_new_option_keys_from_diff(
        $list,
        $owner,
        'plugin',
        tsootc_history_get_plugin_name( $owner )
    );
    if ( ! empty( $diff['assigned_keys'] ) && function_exists( 'tsootc_options_tab_invalidate_cache' ) ) {
        tsootc_options_tab_invalidate_cache();
    }
}

/**
 * Run upgrade diffs that were taken out of the upgrader request.
 *
 * @return void
 */
function tsootc_apply_deferred_upgrade_diffs() {
    tsootc_consume_deferred_upgrade_snapshot( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT, 'keys', 'plugin' );
    tsootc_consume_deferred_upgrade_snapshot( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_TABLE_SNAPSHOT, 'tables', 'plugin' );
    tsootc_consume_deferred_upgrade_snapshot( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT_THEME, 'keys', 'theme' );
}

/**
 * Finish a pending diff before another upgrade replaces its baseline.
 *
 * @param string $transient_id Stored transient id.
 * @param string $list_key     keys|tables.
 * @param string $new_owner    Plugin file or theme stylesheet about to be snapshotted.
 * @return void
 */
function tsootc_release_deferred_upgrade_snapshot( $transient_id, $list_key, $new_owner ) {
    $snapshot = tsootc_get_stored_transient_by_id( $transient_id );
    if ( ! tsootc_upgrade_snapshot_is_deferred( $snapshot, $list_key ) ) {
        return;
    }
    if ( (string) $snapshot['owner'] === (string) $new_owner ) {
        return;
    }
    $kind = ( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT_THEME === $transient_id ) ? 'theme' : 'plugin';
    tsootc_consume_deferred_upgrade_snapshot( $transient_id, $list_key, $kind );
}

/**
 * Run the deep code-scan + remap for every queued plugin.
 *
 * Same work as before, off the install, update, and activation requests.
 *
 * The queue is emptied before work starts so a concurrent request (cron + screen load)
 * never repeats the scan. Plugins still waiting when the request budget runs out are
 * put back and scheduled, so the admin screen is not held until max_execution_time.
 *
 * @return void
 */
function tsootc_process_activation_scan_queue() {
    tsootc_apply_deferred_upgrade_diffs();

    $queue = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_ACTIVATION_SCAN_QUEUE );
    if ( ! is_array( $queue ) || empty( $queue ) ) {
        return;
    }
    tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_ACTIVATION_SCAN_QUEUE );

    if ( ! function_exists( 'get_plugins' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if ( function_exists( 'tsootc_codescan_begin_request_budget' ) ) {
        tsootc_codescan_begin_request_budget( (float) TSOOTC_CODESCAN_TIME_BUDGET_DEEP_SECONDS );
    }

    $pending = array();
    $over    = false;

    foreach ( $queue as $plugin_file ) {
        $plugin_file = (string) $plugin_file;
        if ( '' === $plugin_file || false === strpos( $plugin_file, '/' ) ) {
            continue;
        }
        if ( $over || ( function_exists( 'tsootc_codescan_request_budget_exceeded' ) && tsootc_codescan_request_budget_exceeded() ) ) {
            $over      = true;
            $pending[] = $plugin_file;
            continue;
        }

        if ( function_exists( 'tsootc_codescan_deep_scan_plugin' ) ) {
            tsootc_codescan_deep_scan_plugin( $plugin_file );
        }

        if ( function_exists( 'tsootc_remap_existing_options_to_plugin_file' ) ) {
            tsootc_remap_existing_options_to_plugin_file( $plugin_file, false );
        }

        if ( function_exists( 'tsootc_remap_existing_tables_to_plugin_file' ) ) {
            tsootc_remap_existing_tables_to_plugin_file( $plugin_file, false );
        }
    }

    if ( ! empty( $pending ) ) {
        foreach ( $pending as $plugin_file ) {
            tsootc_activation_scan_queue_add( $plugin_file );
        }
        tsootc_activation_scan_schedule();
    }

    if ( function_exists( 'tsootc_options_tab_invalidate_after_inventory_change' ) ) {
        tsootc_options_tab_invalidate_after_inventory_change();
    }
}
add_action( 'tsootc_process_activation_scan', 'tsootc_process_activation_scan_queue' );

/**
 * Deep code-scan + remap existing keys when a plugin is activated.
 *
 * Only queues the work so activation stays fast; see tsootc_process_activation_scan_queue().
 *
 * @param string $plugin_file Plugin bootstrap path.
 * @return void
 */
function tsootc_post_activate_deep_codescan( $plugin_file ) {
    $plugin_file = (string) $plugin_file;
    if ( '' === $plugin_file || false === strpos( $plugin_file, '/' ) ) {
        return;
    }

    tsootc_activation_scan_queue_add( $plugin_file );
    tsootc_activation_scan_schedule();
}
add_action( 'activated_plugin', 'tsootc_post_activate_deep_codescan', 25, 1 );

/**
 * After install/activate: map existing extra tables to the plugin (prefix hints + detection).
 *
 * @param string $plugin_file       Plugin bootstrap path.
 * @param bool   $rebuild_codescan  When true, flush and rebuild the code-scan table index first.
 * @return array{assigned_tables:string[],candidate_total:int}
 */
function tsootc_remap_existing_tables_to_plugin_file( $plugin_file, $rebuild_codescan = true ) {
    $plugin_file = (string) $plugin_file;
    if ( '' === $plugin_file || false === strpos( $plugin_file, '/' ) ) {
        return array(
            'assigned_tables' => array(),
            'candidate_total' => 0,
        );
    }

    if ( $rebuild_codescan && function_exists( 'tsootc_codescan_flush_cache' ) ) {
        tsootc_codescan_flush_cache();
    }

    global $wpdb;

    $installed_plugins = function_exists( 'tsootc_get_installed_plugins' ) ? tsootc_get_installed_plugins() : array();
    $owner_folder      = function_exists( 'tsootc_normalize_plugin_folder_slug' )
        ? tsootc_normalize_plugin_folder_slug( dirname( $plugin_file ) )
        : strtolower( dirname( $plugin_file ) );
    $index             = function_exists( 'tsootc_codescan_get_table_index' )
        ? tsootc_codescan_get_table_index( (bool) $rebuild_codescan )
        : array( 'exact' => array(), 'prefix' => array() );
    $table_map         = tsootc_reload_stored_plugin_map( TSOOTC_STORED_OPTION_TABLE_KEY_MAP );
    $custom_map        = function_exists( 'tsootc_get_custom_table_map' ) ? tsootc_get_custom_table_map() : array();
    $assigned_tables   = array();
    $candidate_total   = 0;

    $core_suffixes = function_exists( 'tsootc_codescan_get_core_table_suffixes' )
        ? tsootc_codescan_get_core_table_suffixes()
        : array();

    foreach ( array_keys( tsootc_snapshot_tables() ) as $full_table ) {
        $full_table = (string) $full_table;
        if ( '' === $full_table ) {
            continue;
        }

        $name_without_prefix = $full_table;
        $prefix              = (string) $wpdb->prefix;
        if ( '' !== $prefix && 0 === strpos( $full_table, $prefix ) ) {
            $name_without_prefix = substr( $full_table, strlen( $prefix ) );
        }

        if ( in_array( $name_without_prefix, $core_suffixes, true ) ) {
            continue;
        }
        if ( function_exists( 'tsootc_is_wordpress_protected_table' )
            && tsootc_is_wordpress_protected_table( $full_table ) ) {
            continue;
        }
        if ( function_exists( 'tsootc_table_is_hosting_softaculous' )
            && tsootc_table_is_hosting_softaculous( $name_without_prefix ) ) {
            continue;
        }

        if ( isset( $table_map[ $full_table ] ) || isset( $custom_map[ $full_table ] ) ) {
            continue;
        }

        $candidate_total++;
        $matched = false;

        if ( function_exists( 'tsootc_codescan_find_mapping' ) ) {
            $mapping = tsootc_codescan_find_mapping( $name_without_prefix, $index );
            if ( is_array( $mapping ) && ! empty( $mapping['file'] ) && (string) $mapping['file'] === $plugin_file
                && ! ( function_exists( 'tsootc_codescan_mapping_is_foreign_reference' )
                    && tsootc_codescan_mapping_is_foreign_reference( $mapping, $name_without_prefix, $installed_plugins ) ) ) {
                $matched = true;
            }
        }

        if ( ! $matched && function_exists( 'tsootc_detect_plugin_from_table' ) ) {
            $detected = tsootc_detect_plugin_from_table( $name_without_prefix, $installed_plugins );
            if ( is_array( $detected ) && ! empty( $detected['file'] ) && (string) $detected['file'] === $plugin_file ) {
                $matched = true;
            } elseif ( is_array( $detected ) && ! empty( $detected['folder'] ) ) {
                $det_folder = function_exists( 'tsootc_normalize_plugin_folder_slug' )
                    ? tsootc_normalize_plugin_folder_slug( (string) $detected['folder'] )
                    : strtolower( sanitize_file_name( (string) $detected['folder'] ) );
                if ( $det_folder === $owner_folder ) {
                    $matched = true;
                }
            }
        }

        if ( ! $matched && function_exists( 'tsootc_table_name_has_known_plugin_prefix' )
            && tsootc_table_name_has_known_plugin_prefix( $name_without_prefix ) ) {
            $matched_prefix = '';
            $matched_label  = '';
            if ( function_exists( 'tsootc_match_table_prefix_map' )
                && tsootc_match_table_prefix_map( $name_without_prefix, $matched_prefix, $matched_label ) ) {
                foreach ( tsootc_collect_table_prefix_plugin_folders( $matched_prefix, $matched_label ) as $target_folder ) {
                    if ( $target_folder === $owner_folder ) {
                        $matched = true;
                        break;
                    }
                }
            }
        }

        if ( ! $matched ) {
            continue;
        }

        $table_map[ $full_table ] = $plugin_file;
        $assigned_tables[]        = $full_table;
    }

    if ( ! empty( $assigned_tables ) ) {
        tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_TABLE_KEY_MAP, $table_map, false );
        tsootc_get_table_key_map( true );
        if ( ! tsootc_history_merge_recent_remap_list( $plugin_file, 'tables_mapped', 'tables', 'tables_total', $assigned_tables )
            && function_exists( 'tsootc_history_add_event' ) ) {
            tsootc_history_add_event(
                'plugin',
                'tables_mapped',
                function_exists( 'tsootc_history_get_plugin_name' )
                    ? tsootc_history_get_plugin_name( $plugin_file )
                    : $plugin_file,
                $plugin_file,
                array(
                    'tables'       => $assigned_tables,
                    'tables_total' => count( $assigned_tables ),
                    'trigger'      => 'remap',
                )
            );
        }
    }

    return array(
        'assigned_tables' => $assigned_tables,
        'candidate_total' => $candidate_total,
    );
}

/**
 * Whether an upgrader payload is a multi-item bulk run.
 *
 * A shared before-snapshot cannot be attributed to one plugin or theme, and the
 * deferred remap already covers those items.
 *
 * @param array  $options  Upgrader hook payload.
 * @param string $list_key plugins|themes.
 * @return bool
 */
function tsootc_upgrader_is_bulk_list( array $options, $list_key ) {
    if ( ! empty( $options['bulk'] ) ) {
        return true;
    }
    return ! empty( $options[ $list_key ] ) && is_array( $options[ $list_key ] ) && count( $options[ $list_key ] ) > 1;
}

/**
 * Plugin bootstrap from a single-item upgrader payload.
 *
 * @param array $options Upgrader hook payload.
 * @return string Empty when this is not one known plugin file.
 */
function tsootc_upgrader_single_plugin_file( array $options ) {
    if ( ! empty( $options['plugin'] ) && is_string( $options['plugin'] ) ) {
        $plugin = (string) $options['plugin'];
        return false !== strpos( $plugin, '/' ) ? $plugin : '';
    }
    if ( ! empty( $options['plugins'] ) && is_array( $options['plugins'] ) && 1 === count( $options['plugins'] ) ) {
        $only = reset( $options['plugins'] );
        if ( is_string( $only ) && false !== strpos( $only, '/' ) ) {
            return $only;
        }
    }
    return '';
}

/**
 * Theme stylesheet from a single-item upgrader payload.
 *
 * @param array $options Upgrader hook payload.
 * @return string
 */
function tsootc_upgrader_single_theme_slug( array $options ) {
    if ( ! empty( $options['theme'] ) && is_string( $options['theme'] ) ) {
        return sanitize_text_field( $options['theme'] );
    }
    if ( ! empty( $options['themes'] ) && is_array( $options['themes'] ) && 1 === count( $options['themes'] ) ) {
        $only = reset( $options['themes'] );
        return is_string( $only ) ? sanitize_text_field( $only ) : '';
    }
    return '';
}

/**
 * Whether a stored upgrade snapshot should be diffed off the upgrader request.
 *
 * @param mixed  $snapshot Stored value.
 * @param string $list_key keys|tables.
 * @return bool
 */
function tsootc_upgrade_snapshot_is_deferred( $snapshot, $list_key ) {
    return is_array( $snapshot )
        && ! empty( $snapshot['tsootc_deferred'] )
        && isset( $snapshot['owner'], $snapshot[ $list_key ] )
        && is_string( $snapshot['owner'] )
        && '' !== $snapshot['owner']
        && is_array( $snapshot[ $list_key ] );
}

// Hook PRE-instal·lació (upgrader): snapshot abans d'una actualització.
// Una instal·lació nova de plugin no executa el plugin. Un tema es pot instal·lar sense
// fulla d'estil coneguda encara; la comparació es fa quan el rastreig diferit s'executa.
function tsootc_pre_install_snapshot( $upgrader, $options ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Hook signature.
    if ( ! isset( $options['type'], $options['action'] ) ) {
        return;
    }
    if ( ! in_array( $options['action'], array( 'install', 'update' ), true ) ) {
        return;
    }
    if ( 'plugin' === $options['type'] && 'install' === $options['action'] ) {
        return;
    }
    if ( 'plugin' === $options['type'] ) {
        if ( tsootc_upgrader_is_bulk_list( $options, 'plugins' ) ) {
            return;
        }
        $plugin = tsootc_upgrader_single_plugin_file( $options );
        if ( '' !== $plugin ) {
            tsootc_release_deferred_upgrade_snapshot( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT, 'keys', $plugin );
        }
        $keys = tsootc_snapshot_option_keys( true );
        if ( '' === $plugin ) {
            tsootc_set_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT, $keys, 300 );
            return;
        }
        tsootc_set_stored_transient_by_id(
            TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT,
            array(
                'tsootc_deferred' => 1,
                'owner'           => $plugin,
                'keys'            => $keys,
            ),
            DAY_IN_SECONDS
        );
    } elseif ( 'theme' === $options['type'] ) {
        if ( tsootc_upgrader_is_bulk_list( $options, 'themes' ) ) {
            return;
        }
        $stylesheet = tsootc_upgrader_single_theme_slug( $options );
        if ( '' !== $stylesheet ) {
            tsootc_release_deferred_upgrade_snapshot( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT_THEME, 'keys', $stylesheet );
        }
        $keys = tsootc_snapshot_option_keys( true );
        if ( '' === $stylesheet ) {
            tsootc_set_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT_THEME, $keys, 300 );
            return;
        }
        tsootc_set_stored_transient_by_id(
            TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT_THEME,
            array(
                'tsootc_deferred' => 1,
                'owner'           => $stylesheet,
                'keys'            => $keys,
            ),
            DAY_IN_SECONDS
        );
    }
}
add_action( 'upgrader_pre_install', 'tsootc_pre_install_snapshot', 10, 2 );

/**
 * After a plugin install or update: queue the deep scan, and on update map new option keys.
 *
 * The deep scan and the full remap used to run inside this request. Plugin install waits
 * on that request, so the heavy pass is the same deferred queue as activation.
 * A fresh install does not execute the plugin; keys it creates later are captured on activation.
 * An update can write options during the upgrader. The before-snapshot stays here, and the
 * after-diff runs on the deferred scan so this request does not scan wp_options twice.
 *
 * @param WP_Upgrader $upgrader Upgrader instance.
 * @param array       $options  Hook payload.
 * @return void
 */
function tsootc_post_upgrade_map_keys( $upgrader, $options ) {
    if ( ! isset( $options['type'] ) || $options['type'] !== 'plugin' ) {
        return;
    }
    if ( ! in_array( $options['action'], array( 'install', 'update' ), true ) ) {
        return;
    }

    // Resolve the plugin before touching the snapshot. Install has no snapshot, and the
    // scan still has to be queued for that plugin.
    $plugin_files = array();
    if ( ! empty( $options['plugin'] ) ) {
        $plugin_files[] = $options['plugin'];
    } elseif ( ! empty( $options['plugins'] ) && is_array( $options['plugins'] ) ) {
        $plugin_files = $options['plugins'];
    } elseif ( isset( $upgrader->result['destination_name'] ) ) {
        $slug = sanitize_text_field( (string) ( $upgrader->result['destination_name'] ?? '' ) );
        if ( $slug ) {
            $plugin_file = function_exists( 'tsootc_resolve_installed_plugin_file_for_folder' )
                ? tsootc_resolve_installed_plugin_file_for_folder( $slug )
                : '';
            // Never invent slug/slug.php — wrong bootstrap breaks option-key attribution.
            if ( '' !== $plugin_file ) {
                $plugin_files[] = $plugin_file;
            }
        }
    }

    $queued = false;
    foreach ( $plugin_files as $plugin_file ) {
        $plugin_file = (string) $plugin_file;
        if ( '' === $plugin_file || false === strpos( $plugin_file, '/' ) ) {
            continue;
        }
        tsootc_activation_scan_queue_add( $plugin_file );
        $queued = true;
    }
    if ( $queued ) {
        tsootc_activation_scan_schedule();
    }

    $before = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT );
    if ( tsootc_upgrade_snapshot_is_deferred( $before, 'keys' ) ) {
        return;
    }

    if ( 'install' === $options['action'] || count( $plugin_files ) > 1 || tsootc_upgrader_is_bulk_list( $options, 'plugins' ) ) {
        tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT );
        return;
    }

    tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT );
    if ( ! is_array( $before ) || empty( $plugin_files ) ) {
        return;
    }

    // Flat snapshot from an update whose plugin file was not known yet.
    $is_bulk      = count( $plugin_files ) > 1;
    $all_assigned = array();
    foreach ( $plugin_files as $plugin_file ) {
        $plugin_file = (string) $plugin_file;
        if ( '' === $plugin_file || false === strpos( $plugin_file, '/' ) || $is_bulk ) {
            continue;
        }

        $diff_result = tsootc_assign_new_option_keys_from_diff(
            $before,
            $plugin_file,
            'plugin',
            tsootc_history_get_plugin_name( $plugin_file )
        );
        if ( ! empty( $diff_result['assigned_keys'] ) && is_array( $diff_result['assigned_keys'] ) ) {
            $all_assigned = array_merge( $all_assigned, $diff_result['assigned_keys'] );
        }
    }

    if ( ! empty( $all_assigned ) && function_exists( 'tsootc_options_tab_invalidate_cache' ) ) {
        tsootc_options_tab_invalidate_cache();
    }
}
add_action( 'upgrader_process_complete', 'tsootc_post_upgrade_map_keys', 25, 2 );

/**
 * After theme install/update: map new wp_options keys to the installed theme.
 *
 * @param WP_Upgrader $upgrader Upgrader instance.
 * @param array       $options  Hook payload.
 */
function tsootc_post_upgrade_theme_options_history( $upgrader, $options ) {
    if ( ! isset( $options['type'] ) || 'theme' !== $options['type'] ) {
        return;
    }
    if ( ! in_array( $options['action'], array( 'install', 'update' ), true ) ) {
        return;
    }

    $before = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT_THEME );
    if ( tsootc_upgrade_snapshot_is_deferred( $before, 'keys' ) ) {
        tsootc_activation_scan_schedule();
        return;
    }

    $stylesheet = '';
    if ( ! empty( $options['theme'] ) ) {
        $stylesheet = sanitize_text_field( (string) $options['theme'] );
    } elseif ( ! empty( $options['themes'] ) && is_array( $options['themes'] ) ) {
        // Bulk theme update: shared snapshot cannot attribute keys safely.
        if ( count( $options['themes'] ) !== 1 ) {
            tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT_THEME );
            return;
        }
        $only_theme = reset( $options['themes'] );
        $stylesheet = sanitize_text_field( (string) $only_theme );
    } elseif ( isset( $upgrader->result['destination_name'] ) ) {
        $stylesheet = sanitize_text_field( (string) ( $upgrader->result['destination_name'] ?? '' ) );
    }
    if ( '' === $stylesheet || ! is_array( $before ) || tsootc_upgrader_is_bulk_list( $options, 'themes' ) ) {
        tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT_THEME );
        return;
    }

    // The stylesheet is known only after unpack. Keep the before-list and diff it off this request.
    tsootc_set_stored_transient_by_id(
        TSOOTC_STORED_TRANSIENT_PRE_INSTALL_SNAPSHOT_THEME,
        array(
            'tsootc_deferred' => 1,
            'owner'           => $stylesheet,
            'keys'            => $before,
        ),
        DAY_IN_SECONDS
    );
    tsootc_activation_scan_schedule();
}
add_action( 'upgrader_process_complete', 'tsootc_post_upgrade_theme_options_history', 28, 2 );

// AJAX: obtenir el mapa actual (per a la UI)
function tsootc_ajax_get_key_map() {
    nocache_headers();
    if ( ! tsootc_verify_ajax_nonce() || ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) ); return;
    }
    wp_send_json_success( array( 'map' => tsootc_get_option_key_map() ) );
}
add_action( 'wp_ajax_tsootc_get_key_map', 'tsootc_ajax_get_key_map' );

// AJAX: eliminar una entrada del mapa (per si s'ha detectat malament)
function tsootc_ajax_delete_key_map_entry() {
    nocache_headers();
    if ( ! tsootc_verify_ajax_nonce() || ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) ); return;
    }
    $key = tsootc_get_ajax_post_text( 'key' );
    if ( ! $key ) { wp_send_json_error( array( 'msg' => __( 'Empty key', 'tso-options-tables-cleaner' ) ) ); return; }
    $map = tsootc_get_option_key_map();
    unset( $map[ $key ] );
    tsootc_option_key_map_save( $map );
    wp_send_json_success( array( 'key' => $key ) );
}
add_action( 'wp_ajax_tsootc_delete_key_map_entry', 'tsootc_ajax_delete_key_map_entry' );

// ---- Situació 4: confirmació diferida per falsos positius en actualitzacions massives ----
// En lloc de desar directament, les claus noves d'actualitzacions massives
// es guarden com a "pendents" per 24h perquè l'usuari les confirmi.
function tsootc_get_pending_key_map() {
    $raw = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_PENDING_KEY_MAP, array() );
    if ( ! is_array( $raw ) ) return array();
    $cutoff  = time() - DAY_IN_SECONDS;
    $pending = array();
    $changed = false;
    foreach ( $raw as $key => $entry ) {
        if ( isset( $entry['ts'] ) && $entry['ts'] > $cutoff ) {
            $pending[ $key ] = $entry;
        } else {
            $changed = true; // entrada caducada
        }
    }
    if ( $changed ) tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_PENDING_KEY_MAP, $pending, false );
    return $pending;
}

// AJAX: obtenir claus pendents de confirmació
function tsootc_ajax_get_pending_map() {
    nocache_headers();
    if ( ! tsootc_verify_ajax_nonce() || ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) ); return;
    }
    wp_send_json_success( array( 'pending' => tsootc_get_pending_key_map() ) );
}
add_action( 'wp_ajax_tsootc_get_pending_map', 'tsootc_ajax_get_pending_map' );

// AJAX: confirmar assignació d'una clau pendent
function tsootc_ajax_confirm_pending_key() {
    nocache_headers();
    if ( ! tsootc_verify_ajax_nonce() || ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) ); return;
    }
    $key         = tsootc_get_ajax_post_text( 'key' );
    $plugin_file = tsootc_get_ajax_post_text( 'plugin_file' );
    if ( ! $key ) { wp_send_json_error( array( 'msg' => __( 'Empty key', 'tso-options-tables-cleaner' ) ) ); return; }

    // Eliminar de pendents
    $pending = tsootc_get_pending_key_map();
    unset( $pending[ $key ] );
    tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_PENDING_KEY_MAP, $pending, false );

    // Si s'ha triat un plugin, afegir al mapa definitiu
    if ( $plugin_file ) {
        $map         = tsootc_get_option_key_map();
        $map[ $key ] = $plugin_file;
        tsootc_option_key_map_save( $map );
    }
    wp_send_json_success( array( 'key' => $key, 'plugin_file' => $plugin_file ) );
}
add_action( 'wp_ajax_tsootc_confirm_pending_key', 'tsootc_ajax_confirm_pending_key' );

// AJAX: descartar tota la cua de pendents
function tsootc_ajax_dismiss_pending_map() {
    nocache_headers();
    if ( ! tsootc_verify_ajax_nonce() || ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) ); return;
    }
    tsootc_delete_stored_option_by_id( TSOOTC_STORED_OPTION_PENDING_KEY_MAP );
    wp_send_json_success( array( 'msg' => 'OK' ) );
}
add_action( 'wp_ajax_tsootc_dismiss_pending_map', 'tsootc_ajax_dismiss_pending_map' );

// ---- Situació 3: retroactivitat — escanejat dels plugins existents ----
// Genera un mapping per als plugins instal·lats basant-se en les FASES 2+3
// de detecció i proposa les claus amb match alt com a "semi-confirmades".
function tsootc_ajax_retroactive_scan() {
    nocache_headers();
    if ( ! tsootc_verify_ajax_nonce() || ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) ); return;
    }

    $plugins  = tsootc_get_installed_plugins();
    $all_opts = tsootc_get_all_options();
    if ( ! $all_opts ) { wp_send_json_success( array( 'added' => 0 ) ); return; }

    $map        = tsootc_get_option_key_map();
    $pending    = tsootc_get_pending_key_map();
    $added      = 0;
    $ambiguous  = 0;

    foreach ( $all_opts as $opt ) {
        $name = (string) $opt->option_name;
        if ( strpos( $name, '_transient_' ) !== false ) continue;
        if ( tsootc_is_wp_core_option( $name ) ) continue;
        if ( isset( $map[ $name ] ) ) continue; // ja mapejat
        if ( tsootc_starts_with_legacy_wp_options_prefix( $name ) ) continue;

        $detected = tsootc_detect_plugin_with_history( $name, $plugins );
        if ( ! $detected || empty( $detected['file'] ) ) continue;
        if ( ! empty( $detected['auto'] ) ) {
            // Detecció automàtica (no manual/slug-hint) → pendent de confirmació
            $pending[ $name ] = array(
                'ts'       => time(),
                'plugins'  => array( $detected['file'] ),
                'detected' => $detected['file'],
            );
            $ambiguous++;
        } else {
            // Detecció fiable (slug-hint o mapa) → afegir directament
            $map[ $name ] = $detected['file'];
            $added++;
        }
    }

    tsootc_option_key_map_save( $map );
    tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_PENDING_KEY_MAP, $pending, false );

    wp_send_json_success( array(
        'added'     => $added,
        'ambiguous' => $ambiguous,
        'msg'       => sprintf(
            /* translators: 1: number, 2: number */ __( 'Scan completed: %1$d keys mapped, %2$d pending confirmation.', 'tso-options-tables-cleaner' ),
            $added,
            $ambiguous
        ),
    ) );
}
add_action( 'wp_ajax_tsootc_retroactive_scan', 'tsootc_ajax_retroactive_scan' );
function tsootc_on_deleted_plugin_clean_map( $plugin_file, $deleted ) {
    if ( ! $deleted ) {
        return;
    }
    $map      = tsootc_get_option_key_map();
    $existing = function_exists( 'tsootc_snapshot_option_names_set' )
        ? tsootc_snapshot_option_names_set()
        : array();
    $result   = tsootc_reconcile_option_key_map_after_plugin_delete( $map, $plugin_file, $existing );
    if ( $result['removed'] > 0 ) {
        tsootc_option_key_map_save( $result['map'] );
    }
}
add_action( 'deleted_plugin', 'tsootc_on_deleted_plugin_clean_map', 10, 2 );

/**
 * Whether an option key starts with (or equals) one of the plugin-folder prefix variants.
 *
 * @param string   $option_name Option key.
 * @param string[] $variants    Variants from tsootc_history_folder_option_variants().
 * @return bool
 */
function tsootc_option_key_matches_folder_variants( $option_name, array $variants ) {
    $norm = ltrim( strtolower( (string) $option_name ), '_' );
    if ( 0 === strpos( $norm, 'widget_' ) ) {
        $norm = ltrim( substr( $norm, 7 ), '_' );
    }
    if ( '' === $norm ) {
        return false;
    }
    foreach ( $variants as $variant ) {
        $variant = (string) $variant;
        $len     = strlen( $variant );
        if ( $len < 3 ) {
            continue;
        }
        if ( $norm === $variant || ( 0 === strpos( $norm, $variant ) && in_array( substr( $norm, $len, 1 ), array( '_', '-' ), true ) ) ) {
            return true;
        }
    }
    return false;
}

/**
 * Option keys that one installed plugin demonstrably owns (strong evidence only).
 *
 * A key qualifies only when all of these hold: it is not already in option_key_map, it is
 * not a WP core / custom-map key, it matches the plugin folder variants, the detection
 * engine independently attributes it to the very same plugin file, and it passes the same
 * validity/safety checks as every other map write.
 *
 * @param string   $plugin_file Plugin bootstrap path (relative to the plugins dir).
 * @param string[] $option_keys Option names to inspect.
 * @param array    $installed   Installed plugins inventory.
 * @param array    $map         Current option_key_map (keys already mapped are skipped).
 * @param int      $limit       Maximum number of keys to return.
 * @return string[] Option names owned by $plugin_file.
 */
function tsootc_collect_owned_option_keys_for_plugin( $plugin_file, array $option_keys, array $installed, array $map, $limit = 200 ) {
    $plugin_file = (string) $plugin_file;
    $limit       = (int) $limit;
    if ( '' === $plugin_file || false === strpos( $plugin_file, '/' ) || $limit < 1 ) {
        return array();
    }
    if ( ! function_exists( 'tsootc_detect_plugin' ) ) {
        return array();
    }
    // This plugin's own keys are always resolved by the branded rule; they never need a map entry.
    if ( defined( 'TSOOTC_FILE' ) && plugin_basename( TSOOTC_FILE ) === $plugin_file ) {
        return array();
    }

    $variants = tsootc_history_folder_option_variants( strtolower( dirname( $plugin_file ) ) );
    if ( empty( $variants ) ) {
        return array();
    }

    $found = array();
    foreach ( $option_keys as $key ) {
        $key = (string) $key;
        if ( isset( $map[ $key ] ) || ! tsootc_option_key_matches_folder_variants( $key, $variants ) ) {
            continue;
        }
        if ( function_exists( 'tsootc_is_wp_core_option' ) && tsootc_is_wp_core_option( $key ) ) {
            continue;
        }
        if ( function_exists( 'tsootc_custom_map_get_plugin' ) && null !== tsootc_custom_map_get_plugin( $key ) ) {
            continue;
        }

        $row = tsootc_detect_plugin( $key, $installed, array( 'fast' => true ) );
        if ( ! is_array( $row ) || empty( $row['file'] ) || (string) $row['file'] !== $plugin_file ) {
            continue;
        }
        if ( ! tsootc_option_key_map_entry_is_valid( $key, $plugin_file, $installed ) ) {
            continue;
        }
        if ( function_exists( 'tsootc_auto_option_map_is_safe_for_option' )
            && ! tsootc_auto_option_map_is_safe_for_option( $key, $plugin_file, $installed ) ) {
            continue;
        }

        $found[] = $key;
        if ( count( $found ) >= $limit ) {
            break;
        }
    }

    return $found;
}

/**
 * Before a plugin is deleted, persist ownership of its runtime-created options.
 *
 * Detection of keys such as tml_* / widget_* depends on the plugin being installed.
 * While it still is, keys that match the plugin folder variants and that the engine
 * attributes to the same plugin are written to option_key_map, so they stay grouped
 * under the removed plugin afterwards. Conservative: unique engine verdict + the same
 * validity/safety checks as every other map write; bounded number of assignments.
 *
 * @param string $plugin_file Plugin bootstrap path (relative to the plugins dir).
 * @return void
 */
function tsootc_learn_option_keys_before_plugin_delete( $plugin_file ) {
    $plugin_file = (string) $plugin_file;
    if ( '' === $plugin_file || false === strpos( $plugin_file, '/' ) ) {
        return;
    }
    if ( ! function_exists( 'tsootc_detect_plugin' ) || ! function_exists( 'tsootc_get_installed_plugins' ) ) {
        return;
    }

    $installed = tsootc_get_installed_plugins();
    $map       = tsootc_get_option_key_map();
    $found     = tsootc_collect_owned_option_keys_for_plugin(
        $plugin_file,
        array_keys( tsootc_snapshot_option_keys_reusable() ),
        $installed,
        $map,
        200
    );

    if ( ! empty( $found ) ) {
        foreach ( $found as $key ) {
            $map[ $key ] = $plugin_file;
        }
        tsootc_option_key_map_save( $map );
    }
}
add_action( 'delete_plugin', 'tsootc_learn_option_keys_before_plugin_delete', 10, 1 );

/**
 * On "Refresh detection", remember which options installed plugins demonstrably own.
 *
 * Covers plugins that later get removed without WordPress firing delete_plugin (FTP,
 * hosting panel, file manager), where {@see tsootc_learn_option_keys_before_plugin_delete()}
 * never runs. Same strict criteria as that hook, plus: existing entries are never
 * overwritten, at most 300 new entries per run, and it never fills the map beyond 1800
 * entries so the 2000 safety cap can not evict older (possibly manual) entries.
 *
 * @param array $installed_plugins Installed plugins inventory.
 * @param int   $max_assign        Maximum new entries per run.
 * @return int Number of entries added.
 */
function tsootc_learn_owned_option_keys_on_refresh( array $installed_plugins = array(), $max_assign = 300 ) {
    if ( empty( $installed_plugins ) && function_exists( 'tsootc_get_installed_plugins' ) ) {
        $installed_plugins = tsootc_get_installed_plugins();
    }
    if ( empty( $installed_plugins ) ) {
        return 0;
    }

    $map  = tsootc_get_option_key_map();
    $room = 1800 - count( $map );
    $max  = min( (int) $max_assign, $room );
    if ( $max < 1 ) {
        return 0;
    }

    $keys     = array_keys( tsootc_snapshot_option_keys_reusable() );
    $assigned = 0;

    foreach ( $installed_plugins as $plugin ) {
        $file = isset( $plugin['file'] ) ? (string) $plugin['file'] : '';
        if ( '' === $file || false === strpos( $file, '/' ) ) {
            continue;
        }
        $found = tsootc_collect_owned_option_keys_for_plugin( $file, $keys, $installed_plugins, $map, $max - $assigned );
        foreach ( $found as $key ) {
            $map[ $key ] = $file;
            ++$assigned;
        }
        if ( $assigned >= $max ) {
            break;
        }
    }

    if ( $assigned > 0 ) {
        tsootc_option_key_map_save( $map );
    }

    return $assigned;
}

/**
 * Snapshot of current non-transient option names (name => 1).
 *
 * @return array<string,int>
 */
function tsootc_snapshot_option_names_set() {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $keys = $wpdb->get_col(
        "SELECT option_name FROM {$wpdb->options}
        WHERE option_name NOT LIKE '\\_transient\\_%'
            AND option_name NOT LIKE '\\_site\\_transient\\_%'"
    );
    return array_flip( is_array( $keys ) ? $keys : array() );
}

/**
 * Keep option_key_map ownership for leftover options after a plugin is deleted.
 *
 * Mirrors table-map preserve-on-delete: only drop map rows when the option
 * itself is gone.
 *
 * @param array  $map             Option key => owner file.
 * @param string $plugin_file     Deleted plugin bootstrap file.
 * @param array  $existing_options Set of current option names.
 * @return array{map:array,removed:int,preserved:int}
 */
function tsootc_reconcile_option_key_map_after_plugin_delete( array $map, $plugin_file, array $existing_options ) {
    $plugin_file = (string) $plugin_file;
    $removed     = 0;
    $preserved   = 0;

    foreach ( $map as $option_name => $file ) {
        $file        = (string) $file;
        $same_plugin = $file === $plugin_file
            || ( '' !== $plugin_file && false !== strpos( $file, '/' ) && dirname( $file ) === dirname( $plugin_file ) );
        if ( ! $same_plugin ) {
            continue;
        }
        if ( isset( $existing_options[ (string) $option_name ] ) ) {
            ++$preserved;
            continue;
        }
        unset( $map[ $option_name ] );
        ++$removed;
    }

    return array(
        'map'       => $map,
        'removed'   => $removed,
        'preserved' => $preserved,
    );
}

// ---- Situació 2: tracking de taules de BD per plugin ----
/**
 * Table → plugin-file map (request-cached).
 *
 * @param bool $force_reload Bust in-request cache after writes.
 * @return array<string,string>
 */
function tsootc_get_table_key_map( $force_reload = false ) {
    static $cache = null;
    if ( $force_reload ) {
        $cache = null;
    }
    if ( null === $cache ) {
        $raw   = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_TABLE_KEY_MAP, array() );
        $cache = is_array( $raw ) ? $raw : array();
    }
    return $cache;
}

/**
 * Resolve mapped plugin file for a table, including legacy TSO wrapper aliases.
 *
 * @param string $full_table_name Full table name including site prefix.
 * @param bool   $migrate_alias   When true, move alias map entries to the live table name.
 * @return string|null Plugin bootstrap relative path.
 */
function tsootc_resolve_table_key_map_mapped_file( $full_table_name, $migrate_alias = true ) {
    $full_table_name = (string) $full_table_name;
    if ( '' === $full_table_name ) {
        return null;
    }

    $table_map = tsootc_get_table_key_map();
    if ( isset( $table_map[ $full_table_name ] ) && '' !== (string) $table_map[ $full_table_name ] ) {
        // An automatic assignment is ignored when code-scan evidence shows the plugin only reads the table.
        if ( function_exists( 'tsootc_codescan_table_assignment_is_contradicted' )
            && tsootc_codescan_table_assignment_is_contradicted( $full_table_name, (string) $table_map[ $full_table_name ] ) ) {
            return null;
        }
        return (string) $table_map[ $full_table_name ];
    }

    $aliases = function_exists( 'tsootc_table_key_map_alias_full_names' )
        ? tsootc_table_key_map_alias_full_names( $full_table_name )
        : array();

    foreach ( $aliases as $alias ) {
        if ( ! isset( $table_map[ $alias ] ) || '' === (string) $table_map[ $alias ] ) {
            continue;
        }

        $file = (string) $table_map[ $alias ];
        if ( $migrate_alias
            && function_exists( 'tsootc_database_table_exists_fresh' )
            && tsootc_database_table_exists_fresh( $full_table_name )
            && ! tsootc_database_table_exists_fresh( $alias ) ) {
            $table_map[ $full_table_name ] = $file;
            unset( $table_map[ $alias ] );
            tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_TABLE_KEY_MAP, $table_map, false );
            tsootc_get_table_key_map( true );
        }

        return $file;
    }

    return null;
}

/**
 * Remove table_key_map entries that no longer exist in the database.
 *
 * @return int Number of removed entries.
 */
function tsootc_prune_stale_table_key_map_entries() {
    $map = tsootc_get_table_key_map();
    if ( empty( $map ) ) {
        return 0;
    }

    $existing = tsootc_snapshot_tables();
    $removed  = 0;
    foreach ( array_keys( $map ) as $table ) {
        if ( ! isset( $existing[ $table ] ) ) {
            unset( $map[ $table ] );
            ++$removed;
        }
    }

    if ( $removed > 0 ) {
        tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_TABLE_KEY_MAP, $map, false );
        tsootc_get_table_key_map( true );
    }

    return $removed;
}

function tsootc_snapshot_tables() {
    global $wpdb;
    $tables = $wpdb->get_col( 'SHOW TABLES' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return array_flip( $tables ?: array() );
}

function tsootc_pre_install_table_snapshot( $upgrader, $options ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Hook signature.
    if ( ! isset( $options['type'], $options['action'] ) ) {
        return;
    }
    // Install does not run dbDelta. Tables created on activation are snapshotted there.
    if ( 'plugin' !== $options['type'] || 'update' !== $options['action'] ) {
        return;
    }
    if ( tsootc_upgrader_is_bulk_list( $options, 'plugins' ) ) {
        return;
    }
    $plugin = tsootc_upgrader_single_plugin_file( $options );
    if ( '' !== $plugin ) {
        tsootc_release_deferred_upgrade_snapshot( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_TABLE_SNAPSHOT, 'tables', $plugin );
    }
    $tables = tsootc_snapshot_tables();
    if ( '' === $plugin ) {
        tsootc_set_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_TABLE_SNAPSHOT, $tables, 300 );
        return;
    }
    tsootc_set_stored_transient_by_id(
        TSOOTC_STORED_TRANSIENT_PRE_INSTALL_TABLE_SNAPSHOT,
        array(
            'tsootc_deferred' => 1,
            'owner'           => $plugin,
            'tables'          => $tables,
        ),
        DAY_IN_SECONDS
    );
}
add_action( 'upgrader_pre_install', 'tsootc_pre_install_table_snapshot', 2, 2 );

function tsootc_post_upgrade_map_tables( $upgrader, $options ) {
    if ( ! isset( $options['type'] ) || $options['type'] !== 'plugin' ) {
        return;
    }
    if ( ! in_array( $options['action'], array( 'install', 'update' ), true ) ) {
        return;
    }

    $before = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_TABLE_SNAPSHOT );
    if ( tsootc_upgrade_snapshot_is_deferred( $before, 'tables' ) ) {
        return;
    }

    // No pre-install table snapshot on install. Drop a stale flat one so it cannot be reused.
    tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_PRE_INSTALL_TABLE_SNAPSHOT );
    if ( 'install' === $options['action'] || ! is_array( $before ) || tsootc_upgrader_is_bulk_list( $options, 'plugins' ) ) {
        return;
    }

    // Bulk updates cannot safely attribute every new table to one plugin.
    $owner_file = '';
    if ( ! empty( $options['plugin'] ) && is_string( $options['plugin'] ) ) {
        $owner_file = (string) $options['plugin'];
    } elseif ( ! empty( $options['plugins'] ) && is_array( $options['plugins'] ) ) {
        if ( count( $options['plugins'] ) !== 1 ) {
            return;
        }
        $only       = reset( $options['plugins'] );
        $owner_file = is_string( $only ) ? $only : '';
    } elseif ( isset( $upgrader->result['destination_name'] ) ) {
        $slug = sanitize_text_field( (string) ( $upgrader->result['destination_name'] ?? '' ) );
        if ( '' === $slug ) {
            return;
        }
        // Never invent slug/slug.php — wrong bootstrap breaks table attribution.
        $owner_file = function_exists( 'tsootc_resolve_installed_plugin_file_for_folder' )
            ? tsootc_resolve_installed_plugin_file_for_folder( $slug )
            : '';
    }
    if ( '' === $owner_file || false === strpos( $owner_file, '/' ) ) {
        return;
    }

    tsootc_assign_new_tables_from_before(
        $before,
        $owner_file,
        (string) ( $options['action'] ?? 'update' )
    );
}
add_action( 'upgrader_process_complete', 'tsootc_post_upgrade_map_tables', 26, 2 );

/**
 * Remove mappings only for tables that disappeared during plugin deletion.
 *
 * Mappings for tables left behind are valuable residue evidence and must survive.
 *
 * @param array  $table_map      Automatic table => plugin file map.
 * @param array  $custom_map     Manual table => label map.
 * @param string $plugin_file    Deleted plugin bootstrap.
 * @param string $plugin_label   Deleted plugin display name.
 * @param array  $existing_tables Set of current full table names.
 * @return array{table_map:array,custom_map:array,removed_auto:int,removed_custom:int,preserved:int}
 */
function tsootc_reconcile_table_maps_after_plugin_delete(
	array $table_map,
	array $custom_map,
	$plugin_file,
	$plugin_label,
	array $existing_tables
) {
	$plugin_file   = (string) $plugin_file;
	$plugin_label  = strtolower( trim( (string) $plugin_label ) );
	$removed_auto  = 0;
	$removed_custom = 0;
	$preserved     = 0;

	foreach ( $table_map as $table => $file ) {
		$same_plugin = (string) $file === $plugin_file
			|| ( '' !== $plugin_file && dirname( (string) $file ) === dirname( $plugin_file ) );
		if ( ! $same_plugin ) {
			continue;
		}
		if ( isset( $existing_tables[ $table ] ) ) {
			++$preserved;
			continue;
		}
		unset( $table_map[ $table ] );
		++$removed_auto;
	}

	if ( '' !== $plugin_label ) {
		foreach ( $custom_map as $table => $group_label ) {
			$group_label = strtolower( (string) $group_label );
			$same_plugin = $group_label === $plugin_label || false !== strpos( $group_label, $plugin_label );
			if ( ! $same_plugin ) {
				continue;
			}
			if ( isset( $existing_tables[ $table ] ) ) {
				++$preserved;
				continue;
			}
			unset( $custom_map[ $table ] );
			++$removed_custom;
		}
	}

	return array(
		'table_map'      => $table_map,
		'custom_map'     => $custom_map,
		'removed_auto'   => $removed_auto,
		'removed_custom' => $removed_custom,
		'preserved'      => $preserved,
	);
}

function tsootc_on_deleted_plugin_clean_table_map( $plugin_file, $deleted ) {
    if ( ! $deleted ) return;

    $table_map    = tsootc_get_table_key_map();
    $custom_map   = function_exists( 'tsootc_get_custom_table_map' ) ? tsootc_get_custom_table_map() : array();
    $plugin_label = function_exists( 'tsootc_history_get_plugin_name' ) ? tsootc_history_get_plugin_name( $plugin_file ) : '';
    $result       = tsootc_reconcile_table_maps_after_plugin_delete(
        $table_map,
        $custom_map,
        $plugin_file,
        $plugin_label,
        tsootc_snapshot_tables()
    );

    if ( $result['removed_auto'] > 0 ) {
        tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_TABLE_KEY_MAP, $result['table_map'], false );
        tsootc_get_table_key_map( true );
    }
    if ( $result['removed_custom'] > 0 && function_exists( 'tsootc_get_custom_table_map' ) ) {
        tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_CUSTOM_TABLE_MAP, $result['custom_map'], false );
        tsootc_get_custom_table_map( true );
    }
}
add_action( 'deleted_plugin', 'tsootc_on_deleted_plugin_clean_table_map', 11, 2 );

/* ============================================================
   HISTORIAL DE PLUGINS / TEMES — REGISTRE D'ESDEVENIMENTS
   Desa un log circular a l'opció tso_plugin_history (màx 500 entrades).
   Cada entrada: ['ts'=>int,'type'=>'plugin'|'theme','action'=>string,'name'=>string,'file'=>string,'detail'=>?array]
   ============================================================ */

if ( ! defined( 'TSOOTC_HISTORY_MAX' ) ) {
    define( 'TSOOTC_HISTORY_MAX', 500 );
}

if ( ! defined( 'TSOOTC_HISTORY_DETAIL_KEYS_MAX' ) ) {
    define( 'TSOOTC_HISTORY_DETAIL_KEYS_MAX', 50 );
}

if ( ! defined( 'TSOOTC_HISTORY_DETAIL_TABLES_MAX' ) ) {
    define( 'TSOOTC_HISTORY_DETAIL_TABLES_MAX', 30 );
}

if ( ! defined( 'TSOOTC_HISTORY_REPLACED_FOLDER_WINDOW' ) ) {
    define( 'TSOOTC_HISTORY_REPLACED_FOLDER_WINDOW', 14 * DAY_IN_SECONDS );
}

/**
 * All plugin folder slugs that share a prefix-hint target list with this folder.
 *
 * @param string $folder_slug Plugin directory slug.
 * @return string[]
 */
function tsootc_history_get_prefix_hint_folder_family( $folder_slug ) {
    $folder_slug = function_exists( 'tsootc_sanitize_plugin_folder_slug' )
        ? tsootc_sanitize_plugin_folder_slug( $folder_slug )
        : strtolower( sanitize_file_name( (string) $folder_slug ) );
    if ( '' === $folder_slug ) {
        return array();
    }

    $family = array( $folder_slug );
    $maps   = array();
    if ( function_exists( 'tsootc_get_option_prefix_slug_hints' ) ) {
        $maps[] = tsootc_get_option_prefix_slug_hints();
    }
    if ( function_exists( 'tsootc_get_tso_option_prefix_slug_hints' ) ) {
        $maps[] = tsootc_get_tso_option_prefix_slug_hints();
    }

    foreach ( $maps as $hints ) {
        foreach ( $hints as $targets ) {
            $targets = is_array( $targets ) ? $targets : array( $targets );
            $slugs   = array();
            foreach ( $targets as $target ) {
                $slug = function_exists( 'tsootc_sanitize_plugin_folder_slug' )
                    ? tsootc_sanitize_plugin_folder_slug( $target )
                    : strtolower( sanitize_file_name( (string) $target ) );
                if ( '' !== $slug ) {
                    $slugs[] = $slug;
                }
            }
            if ( in_array( $folder_slug, $slugs, true ) ) {
                $family = array_merge( $family, $slugs );
            }
        }
    }

    return array_values( array_unique( array_filter( $family ) ) );
}

/**
 * Recently deleted plugin folder in the same prefix-hint family (replacement context).
 *
 * @param string $folder_slug   Newly installed plugin folder.
 * @param int    $before_ts     Event timestamp (0 = now).
 * @param int    $window_seconds Look-back window.
 * @return string Empty when none.
 */
function tsootc_history_find_recent_deleted_related_folder( $folder_slug, $before_ts = 0, $window_seconds = 0 ) {
    $folder_slug = function_exists( 'tsootc_sanitize_plugin_folder_slug' )
        ? tsootc_sanitize_plugin_folder_slug( $folder_slug )
        : strtolower( sanitize_file_name( (string) $folder_slug ) );
    if ( '' === $folder_slug ) {
        return '';
    }

    $family = tsootc_history_get_prefix_hint_folder_family( $folder_slug );
    if ( count( $family ) < 2 ) {
        return '';
    }

    $before_ts      = $before_ts > 0 ? (int) $before_ts : time();
    $window_seconds = $window_seconds > 0 ? (int) $window_seconds : (int) TSOOTC_HISTORY_REPLACED_FOLDER_WINDOW;
    $min_ts         = $before_ts - $window_seconds;

    $log = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY, array() );
    if ( ! is_array( $log ) || empty( $log ) ) {
        return '';
    }

    for ( $i = count( $log ) - 1; $i >= 0; $i-- ) {
        $entry = $log[ $i ];
        if ( ! is_array( $entry ) || 'plugin' !== (string) ( $entry['type'] ?? '' ) || 'deleted' !== (string) ( $entry['action'] ?? '' ) ) {
            continue;
        }
        $ts = isset( $entry['ts'] ) ? (int) $entry['ts'] : 0;
        if ( $ts < $min_ts || $ts > $before_ts ) {
            continue;
        }
        $file = isset( $entry['file'] ) ? (string) $entry['file'] : '';
        if ( '' === $file || false === strpos( $file, '/' ) ) {
            continue;
        }
        $deleted_folder = function_exists( 'tsootc_sanitize_plugin_folder_slug' )
            ? tsootc_sanitize_plugin_folder_slug( dirname( $file ) )
            : strtolower( dirname( $file ) );
        if ( '' === $deleted_folder || $deleted_folder === $folder_slug ) {
            continue;
        }
        if ( in_array( $deleted_folder, $family, true ) ) {
            return $deleted_folder;
        }
    }

    return '';
}

/**
 * Read a plugin/theme version string for history detail.
 *
 * @param string $type plugin|theme.
 * @param string $file Plugin bootstrap path or theme stylesheet.
 * @return string
 */
function tsootc_history_get_component_version( $type, $file ) {
    $file = (string) $file;
    $type = sanitize_key( (string) $type );

    if ( 'theme' === $type ) {
        $theme = wp_get_theme( $file );
        if ( $theme->exists() ) {
            $version = (string) $theme->get( 'Version' );
            if ( '' !== $version ) {
                return sanitize_text_field( $version );
            }
        }
        return '';
    }

    if ( false === strpos( $file, '/' ) ) {
        return '';
    }

    if ( ! function_exists( 'get_plugin_data' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $resolved = function_exists( 'tsootc_reconcile_plugin_bootstrap_file' )
        ? tsootc_reconcile_plugin_bootstrap_file( $file )
        : $file;
    $path     = function_exists( 'tsootc_get_plugin_file_path' ) ? tsootc_get_plugin_file_path( $resolved ) : '';
    if ( '' === $path || ! is_readable( $path ) ) {
        return '';
    }
    $data = get_plugin_data( $path, false, false );
    return ! empty( $data['Version'] ) ? sanitize_text_field( (string) $data['Version'] ) : '';
}

/**
 * Build inventory detail for installed/updated history rows.
 *
 * @param string $type                plugin|theme.
 * @param string $action              installed|updated.
 * @param string $file                Plugin bootstrap or theme stylesheet.
 * @param int    $event_ts            Event timestamp for replacement look-back (0 = now).
 * @param bool   $include_live_version When false, skip reading current on-disk version (history display).
 * @param bool   $include_replaces     When false, skip computing replaces_folder (history display).
 * @return array<string,mixed>
 */
function tsootc_history_build_inventory_detail( $type, $action, $file, $event_ts = 0, $include_live_version = true, $include_replaces = true ) {
    $type   = sanitize_key( (string) $type );
    $action = sanitize_key( (string) $action );
    $file   = (string) $file;
    $detail = array();

    if ( ! in_array( $action, array( 'installed', 'updated' ), true ) ) {
        return $detail;
    }

    if ( $include_live_version ) {
        $version = tsootc_history_get_component_version( $type, $file );
        if ( '' !== $version ) {
            $detail['version'] = $version;
        }
    }

    if ( 'plugin' === $type && false !== strpos( $file, '/' ) ) {
        $raw_file  = (string) $file;
        $bootstrap = function_exists( 'tsootc_reconcile_plugin_bootstrap_file' )
            ? tsootc_reconcile_plugin_bootstrap_file( $file )
            : $file;
        $folder    = function_exists( 'tsootc_sanitize_plugin_folder_slug' )
            ? tsootc_sanitize_plugin_folder_slug( dirname( $bootstrap ) )
            : strtolower( dirname( $bootstrap ) );
        if ( '' !== $folder ) {
            $detail['folder'] = $folder;
        }
        if ( '' !== $bootstrap && $bootstrap !== $raw_file ) {
            $detail['bootstrap'] = sanitize_text_field( $bootstrap );
        }
        if ( $include_replaces && 'installed' === $action && '' !== $folder ) {
            $before_ts = $event_ts > 0 ? (int) $event_ts : time();
            $replaces  = tsootc_history_find_recent_deleted_related_folder( $folder, $before_ts );
            if ( '' !== $replaces ) {
                $detail['replaces_folder'] = $replaces;
            }
        }
    } elseif ( 'theme' === $type ) {
        $folder = sanitize_title( $file );
        if ( '' !== $folder ) {
            $detail['folder'] = $folder;
        }
    }

    return $detail;
}

/**
 * Merge stored detail with render-time inventory fields for older log rows.
 *
 * @param array $ev History row.
 * @return array<string,mixed>
 */
function tsootc_history_enrich_detail_for_display( array $ev ) {
    $detail = isset( $ev['detail'] ) && is_array( $ev['detail'] ) ? $ev['detail'] : array();
    $action = isset( $ev['action'] ) ? sanitize_key( (string) $ev['action'] ) : '';
    $type   = isset( $ev['type'] ) ? sanitize_key( (string) $ev['type'] ) : '';
    $file   = isset( $ev['file'] ) ? (string) $ev['file'] : '';

    if ( in_array( $action, array( 'installed', 'updated' ), true ) && '' !== $file ) {
        $event_ts = isset( $ev['ts'] ) ? (int) $ev['ts'] : 0;
        // Display enrich: keep stored version/replaces; only fill folder/bootstrap hints.
        $built  = tsootc_history_build_inventory_detail( $type, $action, $file, $event_ts, false, false );
        $detail = array_merge( $built, $detail );
    }

    return $detail;
}

/**
 * Render the history table DETAILS column HTML for one event row.
 *
 * @param array  $ev   History row.
 * @param string $lang UI language (ca|es|en).
 * @return string HTML.
 */
function tsootc_history_format_detail_html( array $ev, $lang = 'ca' ) {
    $detail = tsootc_history_enrich_detail_for_display( $ev );
    $chunks = array();

    if ( ! empty( $detail['version'] ) ) {
        $chunks[] = '<div class="tso-hist-detail-line"><strong>'
            . esc_html( __( 'Version:', 'tso-options-tables-cleaner' ) )
            . '</strong> ' . esc_html( (string) $detail['version'] ) . '</div>';
    }
    if ( ! empty( $detail['folder'] ) ) {
        $chunks[] = '<div class="tso-hist-detail-line"><strong>'
            . esc_html( __( 'Folder:', 'tso-options-tables-cleaner' ) )
            . '</strong> <code class="tso-hist-detail-code">'
            . esc_html( (string) $detail['folder'] ) . '</code></div>';
    }
    if ( ! empty( $detail['bootstrap'] ) ) {
        $chunks[] = '<div class="tso-hist-detail-line"><strong>'
            . esc_html( __( 'Bootstrap:', 'tso-options-tables-cleaner' ) )
            . '</strong> <code class="tso-hist-detail-code">'
            . esc_html( (string) $detail['bootstrap'] ) . '</code></div>';
    }
    if ( ! empty( $detail['replaces_folder'] ) ) {
        $chunks[] = '<div class="tso-hist-detail-line"><strong>'
            . esc_html( __( 'Replaces:', 'tso-options-tables-cleaner' ) )
            . '</strong> <code class="tso-hist-detail-code tso-hist-detail-code--warm">'
            . esc_html( (string) $detail['replaces_folder'] ) . '</code></div>';
    }
    if ( ! empty( $detail['mapped_on_delete'] ) ) {
        $chunks[] = '<div class="tso-hist-detail-line tso-hist-detail-line--warn"><strong>'
            . esc_html(
                __( 'Mapped when the theme was deleted', 'tso-options-tables-cleaner' )
            )
            . '</strong></div>';
    }
    if ( ! empty( $detail['trigger'] ) ) {
        $trigger_labels = array(
            'activation' => __( 'Activation', 'tso-options-tables-cleaner' ),
            'install'    => __( 'Install', 'tso-options-tables-cleaner' ),
            'update'     => __( 'Update', 'tso-options-tables-cleaner' ),
            'remap'      => __( 'Remap', 'tso-options-tables-cleaner' ),
            'family'     => __( 'Table family', 'tso-options-tables-cleaner' ),
        );
        $trigger_key = sanitize_key( (string) $detail['trigger'] );
        if ( isset( $trigger_labels[ $trigger_key ] ) ) {
            $chunks[] = '<div class="tso-hist-detail-line"><strong>'
                . esc_html( __( 'Source:', 'tso-options-tables-cleaner' ) )
                . '</strong> ' . esc_html( $trigger_labels[ $trigger_key ] ) . '</div>';
        }
    }

    if ( isset( $detail['option_keys_total'] ) && (int) $detail['option_keys_total'] > 0 ) {
        $kt    = (int) $detail['option_keys_total'];
        $kl    = isset( $detail['option_keys'] ) && is_array( $detail['option_keys'] ) ? $detail['option_keys'] : array();
        $lines = array();
        foreach ( $kl as $kn ) {
            $lines[] = '<code class="tso-hist-detail-chip">' . esc_html( (string) $kn ) . '</code>';
        }
        $more = max( 0, $kt - count( $kl ) );
        $head = sprintf(
            /* translators: %d: number of new wp_options keys detected (diff snapshot). */
            esc_html__( 'New wp_options keys (%d)', 'tso-options-tables-cleaner' ),
            $kt
        );
        $tail = '';
        if ( $more > 0 ) {
            $tail = ' <span class="tso-hist-detail-more">' . esc_html(
                sprintf(
                    /* translators: %d: number of keys not shown in the list. */
                    __( '… +%d more', 'tso-options-tables-cleaner' ),
                    $more
                )
            ) . '</span>';
        }
        $chunks[] = '<div class="tso-hist-detail-block"><div class="tso-hist-detail-head">' . $head . $tail . '</div><div class="tso-hist-detail-list">' . implode( '', $lines ) . '</div></div>';
    }

    if ( isset( $detail['tables_total'] ) && (int) $detail['tables_total'] > 0 ) {
        $tt    = (int) $detail['tables_total'];
        $tl    = isset( $detail['tables'] ) && is_array( $detail['tables'] ) ? $detail['tables'] : array();
        $lines = array();
        foreach ( $tl as $tn ) {
            $lines[] = '<code class="tso-hist-detail-chip">' . esc_html( (string) $tn ) . '</code>';
        }
        $more = max( 0, $tt - count( $tl ) );
        $head = sprintf(
            /* translators: %d: number of new database tables detected. */
            esc_html__( 'New tables (%d)', 'tso-options-tables-cleaner' ),
            $tt
        );
        $tail = '';
        if ( $more > 0 ) {
            $tail = ' <span class="tso-hist-detail-more">' . esc_html(
                sprintf(
                    /* translators: %d: number of tables not shown in the list. */
                    __( '… +%d more', 'tso-options-tables-cleaner' ),
                    $more
                )
            ) . '</span>';
        }
        $chunks[] = '<div class="tso-hist-detail-block tso-hist-detail-block--last"><div class="tso-hist-detail-head">' . $head . $tail . '</div><div class="tso-hist-detail-list">' . implode( '', $lines ) . '</div></div>';
    }

    if ( empty( $chunks ) ) {
        return '<span class="tso-hist-detail-empty">—</span>';
    }

    $allowed = array(
        'div'    => array( 'class' => true ),
        'span'   => array( 'class' => true ),
        'code'   => array( 'class' => true ),
        'strong' => array(),
    );

    return wp_kses( implode( '', $chunks ), $allowed );
}

/**
 * Normalize optional history payload (limits size for wp_options storage).
 *
 * @param array|null $detail Raw detail from caller.
 * @param string     $type   Optional plugin|theme for folder slug normalization.
 * @return array<string,mixed>
 */
function tsootc_history_sanitize_detail( $detail, $type = '' ) {
    if ( ! is_array( $detail ) ) {
        return array();
    }
    $out = array();

    if ( isset( $detail['option_keys'] ) && is_array( $detail['option_keys'] ) ) {
        $keys = array();
        foreach ( $detail['option_keys'] as $k ) {
            $k = sanitize_text_field( str_replace( "\0", '', (string) $k ) );
            if ( '' !== $k ) {
                $keys[] = $k;
            }
        }
        $keys = array_slice( array_values( array_unique( $keys ) ), 0, (int) TSOOTC_HISTORY_DETAIL_KEYS_MAX );
        if ( ! empty( $keys ) ) {
            $out['option_keys'] = $keys;
        }
    }
    if ( isset( $detail['option_keys_total'] ) && absint( $detail['option_keys_total'] ) > 0 ) {
        $ktotal = absint( $detail['option_keys_total'] );
        $out['option_keys_total'] = min( 99999, max( $ktotal, isset( $out['option_keys'] ) ? count( $out['option_keys'] ) : 0 ) );
        if ( ! isset( $out['option_keys'] ) ) {
            $out['option_keys'] = array();
        }
    }

    if ( isset( $detail['tables'] ) && is_array( $detail['tables'] ) ) {
        $tables = array();
        foreach ( $detail['tables'] as $t ) {
            $t = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $t );
            if ( '' !== $t ) {
                $tables[] = $t;
            }
        }
        $tables = array_slice( array_values( array_unique( $tables ) ), 0, (int) TSOOTC_HISTORY_DETAIL_TABLES_MAX );
        if ( ! empty( $tables ) ) {
            $out['tables'] = $tables;
        }
    }
    if ( isset( $detail['tables_total'] ) && absint( $detail['tables_total'] ) > 0 ) {
        $ttotal = absint( $detail['tables_total'] );
        $out['tables_total'] = min( 99999, max( $ttotal, isset( $out['tables'] ) ? count( $out['tables'] ) : 0 ) );
        if ( ! isset( $out['tables'] ) ) {
            $out['tables'] = array();
        }
    }

    if ( ! empty( $detail['version'] ) ) {
        $out['version'] = sanitize_text_field( (string) $detail['version'] );
    }
    if ( ! empty( $detail['folder'] ) ) {
        if ( 'theme' === sanitize_key( (string) $type ) ) {
            $folder = sanitize_title( (string) $detail['folder'] );
        } else {
            $folder = function_exists( 'tsootc_sanitize_plugin_folder_slug' )
                ? tsootc_sanitize_plugin_folder_slug( $detail['folder'] )
                : sanitize_title( (string) $detail['folder'] );
        }
        if ( '' !== $folder ) {
            $out['folder'] = $folder;
        }
    }
    if ( ! empty( $detail['bootstrap'] ) ) {
        $bootstrap = sanitize_text_field( (string) $detail['bootstrap'] );
        if ( false !== strpos( $bootstrap, '/' ) ) {
            $out['bootstrap'] = $bootstrap;
        }
    }
    if ( ! empty( $detail['replaces_folder'] ) ) {
        $replaces = function_exists( 'tsootc_sanitize_plugin_folder_slug' )
            ? tsootc_sanitize_plugin_folder_slug( $detail['replaces_folder'] )
            : sanitize_title( (string) $detail['replaces_folder'] );
        if ( '' !== $replaces ) {
            $out['replaces_folder'] = $replaces;
        }
    }
    if ( ! empty( $detail['mapped_on_delete'] ) ) {
        $out['mapped_on_delete'] = true;
    }
    if ( ! empty( $detail['trigger'] ) ) {
        $trigger = sanitize_key( (string) $detail['trigger'] );
        if ( in_array( $trigger, array( 'activation', 'install', 'update', 'remap', 'family' ), true ) ) {
            $out['trigger'] = $trigger;
        }
    }

    return $out;
}

/**
 * Read an option or table map from the database, skipping this request's cached copy.
 *
 * A parallel scan may have saved rows while this request still holds the map it loaded
 * at admin_init. Remap must see those rows or it records the same keys again.
 *
 * @param string $option_id Symbolic stored-option id.
 * @return array<string,string>
 */
function tsootc_reload_stored_plugin_map( $option_id ) {
    $legacy_key = function_exists( 'tsootc_resolve_stored_option_legacy_key_by_id' )
        ? tsootc_resolve_stored_option_legacy_key_by_id( $option_id )
        : false;
    if ( is_string( $legacy_key ) && function_exists( 'tsootc_forget_stored_option_runtime_cache' ) ) {
        tsootc_forget_stored_option_runtime_cache( $legacy_key );
    }

    if ( TSOOTC_STORED_OPTION_TABLE_KEY_MAP === $option_id ) {
        $map = tsootc_get_table_key_map( true );
    } else {
        $map = tsootc_get_option_key_map( true );
    }

    return is_array( $map ) ? $map : array();
}

/**
 * Fold newly mapped names into a remap history row from the last few minutes.
 *
 * The install cron and the history screen can both finish a scan. The later one
 * should extend the row already written, not add a second list that repeats names.
 *
 * @param string   $file      Plugin bootstrap path.
 * @param string   $action    keys_mapped|tables_mapped.
 * @param string   $list_key  Detail list key.
 * @param string   $total_key Detail total key.
 * @param string[] $items     Names found by this pass.
 * @return bool True when no new history row is needed.
 */
function tsootc_history_merge_recent_remap_list( $file, $action, $list_key, $total_key, array $items ) {
    $file   = sanitize_text_field( (string) $file );
    $action = sanitize_key( (string) $action );
    if ( '' === $file || '' === $action || empty( $items ) ) {
        return false;
    }

    $legacy_key = function_exists( 'tsootc_resolve_stored_option_legacy_key_by_id' )
        ? tsootc_resolve_stored_option_legacy_key_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY )
        : false;
    if ( is_string( $legacy_key ) && function_exists( 'tsootc_forget_stored_option_runtime_cache' ) ) {
        tsootc_forget_stored_option_runtime_cache( $legacy_key );
    }

    $stored = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY, array() );
    $log    = is_array( $stored ) ? array_merge( array(), $stored ) : array();
    $now    = time();

    for ( $i = count( $log ) - 1; $i >= 0; $i-- ) {
        $entry = $log[ $i ];
        if ( ! is_array( $entry ) || 'plugin' !== (string) ( $entry['type'] ?? '' ) ) {
            continue;
        }
        if ( (string) ( $entry['file'] ?? '' ) !== $file || (string) ( $entry['action'] ?? '' ) !== $action ) {
            continue;
        }
        $detail  = isset( $entry['detail'] ) && is_array( $entry['detail'] ) ? $entry['detail'] : array();
        $trigger = isset( $detail['trigger'] ) ? sanitize_key( (string) $detail['trigger'] ) : '';
        if ( 'remap' !== $trigger ) {
            continue;
        }
        $ts = isset( $entry['ts'] ) ? (int) $entry['ts'] : 0;
        if ( $ts < $now - 180 ) {
            return false;
        }

        $existing = isset( $detail[ $list_key ] ) && is_array( $detail[ $list_key ] ) ? $detail[ $list_key ] : array();

        $detail[ $list_key ]  = array_merge( $existing, $items );
        $detail[ $total_key ] = count( $detail[ $list_key ] );
        $detail['trigger']    = 'remap';
        $san                  = tsootc_history_sanitize_detail( $detail, 'plugin' );
        $merged               = isset( $san[ $list_key ] ) && is_array( $san[ $list_key ] ) ? $san[ $list_key ] : array();
        if ( count( $merged ) === count( $existing ) ) {
            return true;
        }

        $log[ $i ]['detail'] = $san;
        $log[ $i ]['ts']     = $now;
        tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY, $log, false );
        if ( function_exists( 'tsootc_history_reset_plugin_index' ) ) {
            tsootc_history_reset_plugin_index();
        }
        return true;
    }

    return false;
}

/**
 * Append a row to the plugin/theme history log.
 *
 * @param string          $type   plugin|theme.
 * @param string          $action Event slug.
 * @param string          $name   Display name.
 * @param string          $file   Plugin file or theme stylesheet.
 * @param array|null      $detail Optional keys: option_keys, option_keys_total, tables, tables_total, version, folder, bootstrap, replaces_folder, mapped_on_delete.
 */
function tsootc_history_add_event( $type, $action, $name, $file, $detail = null ) {
    $legacy_key = function_exists( 'tsootc_resolve_stored_option_legacy_key_by_id' )
        ? tsootc_resolve_stored_option_legacy_key_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY )
        : false;
    if ( is_string( $legacy_key ) && function_exists( 'tsootc_forget_stored_option_runtime_cache' ) ) {
        tsootc_forget_stored_option_runtime_cache( $legacy_key );
    }
    $stored = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY, array() );
    // Copy so a shared object-cache array is not mutated before update_option compares it.
    $log = is_array( $stored ) ? array_merge( array(), $stored ) : array();

    $type     = sanitize_key( (string) $type );
    $action   = sanitize_key( (string) $action );
    $file     = sanitize_text_field( (string) $file );
    $event_ts = time();
    $entry    = array(
        'ts'     => $event_ts,
        'type'   => $type,
        'action' => $action,
        'name'   => sanitize_text_field( (string) $name ),
        'file'   => $file,
    );
    $detail_payload = is_array( $detail ) ? $detail : array();
    if ( in_array( $action, array( 'installed', 'updated' ), true ) && '' !== $file ) {
        $detail_payload = array_merge(
            tsootc_history_build_inventory_detail( $type, $action, $file, $event_ts ),
            $detail_payload
        );
    }
    if ( ! empty( $detail_payload ) ) {
        $san = tsootc_history_sanitize_detail( $detail_payload, $type );
        if ( ! empty( $san ) ) {
            $entry['detail'] = $san;
        }
    }
    $log[] = $entry;
    if ( count( $log ) > TSOOTC_HISTORY_MAX ) {
        $log = array_slice( $log, -TSOOTC_HISTORY_MAX );
    }
    tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY, $log, false );
    if ( function_exists( 'tsootc_history_reset_plugin_index' ) ) {
        tsootc_history_reset_plugin_index();
    }
}

/**
 * Reset cached plugin index (call after history writes).
 *
 * @return void
 */
function tsootc_history_reset_plugin_index() {
    tsootc_history_reset_caches();
}

/**
 * Invalidate all history-derived detection caches.
 *
 * @return void
 */
function tsootc_history_reset_caches() {
    tsootc_history_get_plugin_index( true );
    tsootc_history_get_theme_index( true );
    tsootc_history_get_option_index( true );
    if ( function_exists( 'tsootc_history_get_table_index' ) ) {
        tsootc_history_get_table_index( true );
    }
}

/**
 * Index full table names → plugin owner (table_key_map + history tables_mapped).
 *
 * @param bool $force_rebuild Skip cache when true.
 * @return array{exact:array<string,array{type:string,file:string,name:string,ts:int}>}
 */
function tsootc_history_get_table_index( $force_rebuild = false ) {
    static $index = null;
    if ( $force_rebuild ) {
        $index = null;
    }
    if ( null !== $index ) {
        return $index;
    }

    $index = array(
        'exact' => array(),
    );

    $register = static function ( $table_name, $file, $name, $ts ) use ( &$index ) {
        $table_key = strtolower( preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $table_name ) );
        $file      = sanitize_text_field( (string) $file );
        $name      = sanitize_text_field( (string) $name );
        $ts        = (int) $ts;
        if ( '' === $table_key || '' === $file || false === strpos( $file, '/' ) || '' === $name ) {
            return;
        }
        $row = array(
            'type' => 'plugin',
            'file' => $file,
            'name' => $name,
            'ts'   => $ts,
        );
        if ( ! isset( $index['exact'][ $table_key ] ) || $ts >= (int) $index['exact'][ $table_key ]['ts'] ) {
            $index['exact'][ $table_key ] = $row;
        }
    };

    if ( function_exists( 'tsootc_get_table_key_map' ) ) {
        $ts_map = time();
        foreach ( tsootc_get_table_key_map() as $table => $mapped_file ) {
            $mapped_file = (string) $mapped_file;
            if ( '' === $mapped_file || false === strpos( $mapped_file, '/' ) ) {
                continue;
            }
            $name = function_exists( 'tsootc_history_get_plugin_name' )
                ? tsootc_history_get_plugin_name( $mapped_file )
                : ucwords( str_replace( array( '-', '_' ), ' ', dirname( $mapped_file ) ) );
            $register( $table, $mapped_file, $name, $ts_map );
        }
    }

    $log = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY, array() );
    if ( is_array( $log ) ) {
        foreach ( $log as $entry ) {
            if ( ! is_array( $entry ) || 'plugin' !== (string) ( $entry['type'] ?? '' ) ) {
                continue;
            }
            $file = isset( $entry['file'] ) ? (string) $entry['file'] : '';
            $name = isset( $entry['name'] ) ? (string) $entry['name'] : '';
            $ts   = isset( $entry['ts'] ) ? (int) $entry['ts'] : 0;
            if ( '' === $file || false === strpos( $file, '/' ) || '' === $name ) {
                continue;
            }
            if ( empty( $entry['detail']['tables'] ) || ! is_array( $entry['detail']['tables'] ) ) {
                continue;
            }
            foreach ( $entry['detail']['tables'] as $table ) {
                $register( $table, $file, $name, $ts );
            }
        }
    }

    return $index;
}

/**
 * Build index folder/file → latest plugin name from tso_plugin_history.
 *
 * @param bool $force_rebuild Skip cache when true.
 * @return array{by_folder:array<string,array{name:string,file:string,ts:int}>,by_file:array<string,array{name:string,file:string,ts:int}>}
 */
function tsootc_history_get_plugin_index( $force_rebuild = false ) {
    static $index = null;
    if ( $force_rebuild ) {
        $index = null;
    }
    if ( null !== $index ) {
        return $index;
    }

    $index = array(
        'by_folder' => array(),
        'by_file'   => array(),
    );

    $log = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY, array() );
    if ( ! is_array( $log ) ) {
        return $index;
    }

    foreach ( $log as $entry ) {
        if ( ! is_array( $entry ) || ( $entry['type'] ?? '' ) !== 'plugin' ) {
            continue;
        }
        $file = isset( $entry['file'] ) ? sanitize_text_field( (string) $entry['file'] ) : '';
        if ( function_exists( 'tsootc_reconcile_plugin_bootstrap_file' ) ) {
            $file = tsootc_reconcile_plugin_bootstrap_file( $file );
        }
        $name = isset( $entry['name'] ) ? sanitize_text_field( (string) $entry['name'] ) : '';
        $ts   = isset( $entry['ts'] ) ? (int) $entry['ts'] : 0;
        if ( '' === $file || '' === $name || false === strpos( $file, '/' ) ) {
            continue;
        }

        $folder = strtolower( dirname( $file ) );
        $row    = array(
            'name' => $name,
            'file' => $file,
            'ts'   => $ts,
        );

        if ( ! isset( $index['by_folder'][ $folder ] ) || $ts >= $index['by_folder'][ $folder ]['ts'] ) {
            $index['by_folder'][ $folder ] = $row;
        }

        foreach ( array( $file, strtolower( $file ) ) as $file_key ) {
            if ( ! isset( $index['by_file'][ $file_key ] ) || $ts >= $index['by_file'][ $file_key ]['ts'] ) {
                $index['by_file'][ $file_key ] = $row;
            }
        }
    }

    return $index;
}

/**
 * Latest display name from plugin history for a plugin folder slug.
 *
 * @param string $folder Plugin directory under wp-content/plugins (e.g. revslider).
 * @return string Empty when not found.
 */
function tsootc_history_get_latest_plugin_name_for_folder( $folder ) {
    $folder = strtolower( sanitize_file_name( (string) $folder ) );
    if ( '' === $folder ) {
        return '';
    }
    $index = tsootc_history_get_plugin_index();
    if ( isset( $index['by_folder'][ $folder ]['name'] ) ) {
        return (string) $index['by_folder'][ $folder ]['name'];
    }
    return '';
}

/**
 * Theme stylesheet slug → latest name from history (same shape as plugin index).
 *
 * @param bool $force_rebuild Skip cache when true.
 * @return array{by_folder:array<string,array{name:string,file:string,ts:int}>,by_file:array<string,array{name:string,file:string,ts:int}>}
 */
function tsootc_history_get_theme_index( $force_rebuild = false ) {
    static $index = null;
    if ( $force_rebuild ) {
        $index = null;
    }
    if ( null !== $index ) {
        return $index;
    }

    $index = array(
        'by_folder' => array(),
        'by_file'   => array(),
    );

    $log = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY, array() );
    if ( ! is_array( $log ) ) {
        return $index;
    }

    foreach ( $log as $entry ) {
        if ( ! is_array( $entry ) || ( $entry['type'] ?? '' ) !== 'theme' ) {
            continue;
        }
        $file = isset( $entry['file'] ) ? sanitize_text_field( (string) $entry['file'] ) : '';
        $name = isset( $entry['name'] ) ? sanitize_text_field( (string) $entry['name'] ) : '';
        $ts   = isset( $entry['ts'] ) ? (int) $entry['ts'] : 0;
        if ( '' === $file || '' === $name ) {
            continue;
        }

        $folder = strtolower( $file );
        $row    = array(
            'name' => $name,
            'file' => $file,
            'ts'   => $ts,
        );

        if ( ! isset( $index['by_folder'][ $folder ] ) || $ts >= $index['by_folder'][ $folder ]['ts'] ) {
            $index['by_folder'][ $folder ] = $row;
        }

        foreach ( array( $file, strtolower( $file ) ) as $file_key ) {
            if ( ! isset( $index['by_file'][ $file_key ] ) || $ts >= $index['by_file'][ $file_key ]['ts'] ) {
                $index['by_file'][ $file_key ] = $row;
            }
        }
    }

    return $index;
}

/**
 * Index wp_options keys and prefixes → plugin/theme (history log + activation map).
 *
 * @param bool $force_rebuild Skip cache when true.
 * @return array{exact:array<string,array{type:string,file:string,name:string,ts:int}>,prefix:array<string,array{type:string,file:string,name:string,ts:int}>}
 */
function tsootc_history_get_option_index( $force_rebuild = false ) {
    static $index = null;
    if ( $force_rebuild ) {
        $index = null;
    }
    if ( null !== $index ) {
        return $index;
    }

    $index = array(
        'exact'  => array(),
        'prefix' => array(),
    );

    $register = static function ( $option_key, $type, $file, $name, $ts ) use ( &$index ) {
        $option_key = strtolower( (string) $option_key );
        $type       = ( 'theme' === $type ) ? 'theme' : 'plugin';
        $file       = sanitize_text_field( (string) $file );
        $name       = sanitize_text_field( (string) $name );
        $ts         = (int) $ts;
        if ( '' === $option_key || '' === $file || '' === $name ) {
            return;
        }
        if ( function_exists( 'tsootc_is_wp_core_option' ) && tsootc_is_wp_core_option( $option_key ) ) {
            return;
        }
        if ( function_exists( 'tsootc_option_is_hosting_softaculous_key' )
            && tsootc_option_is_hosting_softaculous_key( $option_key ) ) {
            return;
        }

        $row = array(
            'type' => $type,
            'file' => $file,
            'name' => $name,
            'ts'   => $ts,
        );

        if ( function_exists( 'tsootc_option_key_matches_plugin_folder_evidence' )
            && 'plugin' === $type
            && false !== strpos( $file, '/' ) ) {
            $mapped_folder = function_exists( 'tsootc_normalize_plugin_folder_slug' )
                ? tsootc_normalize_plugin_folder_slug( dirname( $file ) )
                : strtolower( dirname( $file ) );
            if ( ! tsootc_option_key_matches_plugin_folder_evidence( $option_key, $mapped_folder ) ) {
                return;
            }
        }

        if ( function_exists( 'tsootc_auto_option_map_is_safe_for_option' )
            && 'plugin' === $type
            && false !== strpos( $file, '/' )
            && ! tsootc_auto_option_map_is_safe_for_option( $option_key, $file, array() ) ) {
            return;
        }

        if ( ! isset( $index['exact'][ $option_key ] ) || $ts >= $index['exact'][ $option_key ]['ts'] ) {
            $index['exact'][ $option_key ] = $row;
        }

        $parts = preg_split( '/[-_]/', $option_key );
        $acc   = '';
        foreach ( $parts as $part ) {
            if ( '' === $part ) {
                continue;
            }
            $acc = ( '' === $acc ) ? $part : $acc . '_' . $part;
            if ( strlen( $acc ) < 3 ) {
                continue;
            }
            if ( function_exists( 'tsootc_history_should_register_option_prefix' )
                && ! tsootc_history_should_register_option_prefix( $acc, $option_key ) ) {
                continue;
            }
            if ( ! isset( $index['prefix'][ $acc ] ) || $ts >= $index['prefix'][ $acc ]['ts'] ) {
                $index['prefix'][ $acc ] = $row;
            }
        }
        if ( ! empty( $parts[0] ) && strlen( $parts[0] ) >= 3 ) {
            $root = $parts[0];
            if ( ( ! function_exists( 'tsootc_history_should_register_option_prefix' )
                || tsootc_history_should_register_option_prefix( $root, $option_key ) )
                && ( ! isset( $index['prefix'][ $root ] ) || $ts >= $index['prefix'][ $root ]['ts'] ) ) {
                $index['prefix'][ $root ] = $row;
            }
        }
    };

    if ( function_exists( 'tsootc_get_option_key_map' ) ) {
        $ts_map = time();
        foreach ( tsootc_get_option_key_map() as $key => $mapped_file ) {
            $mapped_file = (string) $mapped_file;
            if ( '' === $mapped_file ) {
                continue;
            }
            if ( 0 === strpos( $mapped_file, 'theme:' ) ) {
                $slug = sanitize_title( substr( $mapped_file, 6 ) );
                if ( '' === $slug ) {
                    continue;
                }
                $name = function_exists( 'tsootc_get_theme_label_for_history' )
                    ? tsootc_get_theme_label_for_history( $slug )
                    : $slug;
                $register( $key, 'theme', $slug, $name, $ts_map );
                continue;
            }
            if ( false === strpos( $mapped_file, '/' ) ) {
                continue;
            }
            $name = function_exists( 'tsootc_history_get_plugin_name' )
                ? tsootc_history_get_plugin_name( $mapped_file )
                : ucwords( str_replace( array( '-', '_' ), ' ', dirname( $mapped_file ) ) );
            $register( $key, 'plugin', $mapped_file, $name, $ts_map );
        }
    }

    $log = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY, array() );
    if ( is_array( $log ) ) {
        foreach ( $log as $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }
            $type   = (string) ( $entry['type'] ?? 'plugin' );
            $file   = isset( $entry['file'] ) ? (string) $entry['file'] : '';
            $name   = isset( $entry['name'] ) ? (string) $entry['name'] : '';
            $ts     = isset( $entry['ts'] ) ? (int) $entry['ts'] : 0;
            $action = (string) ( $entry['action'] ?? '' );

            if ( 'theme' === $type && '' !== $file && '' !== $name ) {
                $register( 'theme_mods_' . $file, 'theme', $file, $name, $ts );
                if ( ! empty( $entry['detail']['option_keys'] ) && is_array( $entry['detail']['option_keys'] ) ) {
                    foreach ( $entry['detail']['option_keys'] as $key ) {
                        $register( $key, 'theme', $file, $name, $ts );
                    }
                }
            }

            if ( 'plugin' !== $type || '' === $file || false === strpos( $file, '/' ) ) {
                continue;
            }

            if ( ! empty( $entry['detail']['option_keys'] ) && is_array( $entry['detail']['option_keys'] ) ) {
                foreach ( $entry['detail']['option_keys'] as $key ) {
                    $register( $key, 'plugin', $file, $name, $ts );
                }
            }
        }
    }

    return $index;
}

/**
 * Whether a theme slug was ever seen on this site (history / theme_mods).
 *
 * @param string $theme_slug Stylesheet slug.
 * @return bool
 */
function tsootc_theme_slug_has_site_evidence( $theme_slug ) {
    $theme_slug = sanitize_title( (string) $theme_slug );
    if ( '' === $theme_slug ) {
        return false;
    }

    if ( function_exists( 'tsootc_theme_slug_exists' ) && tsootc_theme_slug_exists( $theme_slug ) ) {
        return true;
    }

    $index = tsootc_history_get_theme_index();
    return isset( $index['by_folder'][ $theme_slug ] );
}

/**
 * Build detection row from a history mapping (plugin or theme).
 *
 * @param array $mapping           Keys: type, file, name.
 * @param array $installed_plugins Inventory.
 * @return array|null
 */
function tsootc_history_row_from_mapping( array $mapping, array $installed_plugins ) {
    $type = (string) ( $mapping['type'] ?? 'plugin' );
    $file = (string) ( $mapping['file'] ?? '' );
    $name = (string) ( $mapping['name'] ?? '' );
    if ( '' === $file || '' === $name ) {
        return null;
    }

    if ( 'theme' === $type ) {
        $slug = sanitize_title( $file );
        foreach ( $installed_plugins as $pl ) {
            if ( ( $pl['type'] ?? '' ) !== 'theme' || empty( $pl['file'] ) ) {
                continue;
            }
            $pl_slug = dirname( (string) $pl['file'] );
            if ( false === strpos( (string) $pl['file'], '/' ) ) {
                $pl_slug = (string) $pl['file'];
            }
            if ( strtolower( $pl_slug ) !== strtolower( $slug ) ) {
                continue;
            }
            return array(
                'name'      => 'Tema: ' . $pl['name'],
                'file'      => $slug,
                'folder'    => 'theme:' . $slug,
                'active'    => ! empty( $pl['active'] ),
                'installed' => true,
                'type'      => 'theme',
                'auto'      => false,
                'source'    => 'history',
            );
        }
        if ( function_exists( 'tsootc_theme_slug_exists' ) && tsootc_theme_slug_exists( $slug ) ) {
            $theme = wp_get_theme( $slug );
            $label = ( $theme instanceof WP_Theme && $theme->exists() ) ? $theme->get( 'Name' ) : $name;
            $active = ( get_stylesheet() === $slug || get_template() === $slug );
            return array(
                'name'      => 'Tema: ' . $label,
                'file'      => $slug,
                'folder'    => 'theme:' . $slug,
                'active'    => $active,
                'installed' => true,
                'type'      => 'theme',
                'auto'      => false,
                'source'    => 'history',
            );
        }
        if ( ! tsootc_theme_slug_has_site_evidence( $slug ) ) {
            return null;
        }
        return array(
            'name'      => 'Tema: ' . $name,
            'file'      => $slug,
            'folder'    => 'theme:' . $slug,
            'active'    => null,
            'installed' => false,
            'type'      => 'theme',
            'auto'      => false,
            'source'    => 'history',
        );
    }

    foreach ( $installed_plugins as $pl ) {
        if ( ( $pl['type'] ?? 'plugin' ) === 'theme' ) {
            continue;
        }
        if ( ! empty( $pl['file'] ) && (string) $pl['file'] === $file ) {
            $folder = strtolower( dirname( (string) $pl['file'] ) );
            return array(
                'name'      => $pl['name'],
                'file'      => $pl['file'],
                'folder'    => function_exists( 'tsootc_normalize_plugin_folder_slug' )
                    ? tsootc_normalize_plugin_folder_slug( $folder )
                    : $folder,
                'active'    => ! empty( $pl['active'] ),
                'installed' => true,
                'auto'      => false,
                'source'    => 'history',
            );
        }
    }

    if ( function_exists( 'tsootc_plugin_file_exists' ) && tsootc_plugin_file_exists( $file ) ) {
        $folder = strtolower( dirname( $file ) );
        return array(
            'name'      => $name,
            'file'      => $file,
            'folder'    => function_exists( 'tsootc_normalize_plugin_folder_slug' )
                ? tsootc_normalize_plugin_folder_slug( $folder )
                : $folder,
            'active'    => null,
            'installed' => true,
            'auto'      => false,
            'source'    => 'history',
        );
    }

    $folder = strtolower( dirname( $file ) );
    if ( function_exists( 'tsootc_find_theme_stylesheet_by_folder_hint' ) ) {
        $theme_slug = tsootc_find_theme_stylesheet_by_folder_hint( $folder, $installed_plugins );
        if ( '' !== $theme_slug && function_exists( 'tsootc_build_theme_detection_row' ) ) {
            $row = tsootc_build_theme_detection_row( $theme_slug, $installed_plugins, $name );
            if ( is_array( $row ) ) {
                $row['source'] = 'history';
                return $row;
            }
        }
    }
    if ( function_exists( 'tsootc_build_uninstalled_detection_row' ) ) {
        $row = tsootc_build_uninstalled_detection_row( $folder, $installed_plugins, $name );
        if ( is_array( $row ) ) {
            $row['source'] = 'history';
            return $row;
        }
    }

    return null;
}

/**
 * Find the best history mapping for an option key (exact, then longest prefix).
 *
 * @param string $option_name Option key.
 * @return array|null Mapping row from the option index.
 */
function tsootc_history_find_mapping_for_option( $option_name ) {
    $lower = strtolower( (string) $option_name );
    if ( '' === $lower ) {
        return null;
    }

    $index = tsootc_history_get_option_index();
    if ( isset( $index['exact'][ $lower ] ) ) {
        return $index['exact'][ $lower ];
    }

    if ( empty( $index['prefix'] ) ) {
        return null;
    }

    $prefixes = array_keys( $index['prefix'] );
    usort(
        $prefixes,
        static function( $a, $b ) {
            return strlen( (string) $b ) - strlen( (string) $a );
        }
    );

    foreach ( $prefixes as $prefix ) {
        $plen = strlen( $prefix );
        if ( 0 !== strpos( $lower, $prefix ) ) {
            continue;
        }
        $next = $lower[ $plen ] ?? '';
        if ( '' !== $next && '_' !== $next && '-' !== $next ) {
            continue;
        }
        return $index['prefix'][ $prefix ];
    }

    return null;
}

/**
 * Whether a history prefix bucket is too generic to index from one mapped option.
 *
 * @param string $prefix      Candidate prefix (e.g. options).
 * @param string $option_name Full option key.
 * @return bool
 */
function tsootc_history_should_register_option_prefix( $prefix, $option_name ) {
    $prefix      = strtolower( (string) $prefix );
    $option_name = strtolower( (string) $option_name );
    if ( '' === $prefix || strlen( $prefix ) < 3 ) {
        return false;
    }

    $stoplist = array(
        'options',
        'settings',
        'config',
        'configuration',
        'css',
        'logo',
        'gateway',
        'enabled',
        'version',
        'slider',
        'slide',
        'custom',
        'theme',
        'widget',
        'data',
        'cache',
        'admin',
        'user',
        'api',
        'key',
        'name',
        'type',
        'status',
        'mode',
        'layout',
        'menu',
        'page',
        'post',
        'mail',
        'email',
        'alert',
        'featured',
        'port',
        'probe',
        'transients',
    );

    if ( ! in_array( $prefix, $stoplist, true ) ) {
        return true;
    }

    return $prefix === $option_name;
}

/**
 * Check whether a history mapping is safe enough for a generic option root.
 *
 * @param array  $mapping           Mapping row.
 * @param string $option_name       Option key.
 * @param array  $installed_plugins Inventory.
 * @return bool
 */
function tsootc_history_mapping_is_safe_for_option( array $mapping, $option_name, array $installed_plugins = array() ) {
    $lower = strtolower( (string) $option_name );

    if ( function_exists( 'tsootc_option_is_hosting_softaculous_key' )
        && tsootc_option_is_hosting_softaculous_key( $option_name ) ) {
        return false;
    }

    if ( 0 === strpos( $lower, 'theme_mods_' ) && 'theme' !== (string) ( $mapping['type'] ?? 'plugin' ) ) {
        return false;
    }

    if ( 0 === strpos( $lower, 'widget_' ) && 'theme' !== (string) ( $mapping['type'] ?? 'plugin' ) ) {
        $file = isset( $mapping['file'] ) ? (string) $mapping['file'] : '';
        if ( '' !== $file && function_exists( 'tsootc_option_key_map_entry_is_valid' )
            && ! tsootc_option_key_map_entry_is_valid( $option_name, $file, $installed_plugins ) ) {
            return false;
        }
    }

    if ( 'theme' === (string) ( $mapping['type'] ?? 'plugin' ) ) {
        return true;
    }

    $file = isset( $mapping['file'] ) ? (string) $mapping['file'] : '';
    if ( '' === $file ) {
        return false;
    }

    if ( function_exists( 'tsootc_auto_option_map_is_safe_for_option' )
        && ! tsootc_auto_option_map_is_safe_for_option( $option_name, $file, $installed_plugins ) ) {
        return false;
    }

    if ( false !== strpos( $file, '/' ) ) {
        $folder = function_exists( 'tsootc_sanitize_plugin_folder_slug' )
            ? tsootc_sanitize_plugin_folder_slug( dirname( $file ) )
            : strtolower( dirname( $file ) );
        $legacy_swiss = array( 'tso-wp-swiss', 'tso-swiss-knife', 'tso-swiss-knife-advanced-maintenance-developer-toolkit' );
        if ( in_array( $folder, $legacy_swiss, true )
            && function_exists( 'tsootc_option_key_expected_plugin_folders' ) ) {
            $expected = tsootc_option_key_expected_plugin_folders( $option_name );
            if ( ! empty( $expected ) && ! in_array( $folder, $expected, true ) ) {
                return false;
            }
        }
    }

    return true;
}

/**
 * Whether an option_key_map owner is structurally valid for the option key.
 *
 * @param string $option_name       Option key.
 * @param string $owner             Plugin bootstrap path or theme:slug.
 * @param array  $installed_plugins Inventory.
 * @return bool
 */
function tsootc_option_key_map_entry_is_valid( $option_name, $owner, array $installed_plugins = array() ) {
    $lower = strtolower( (string) $option_name );
    $owner = (string) $owner;
    if ( '' === $lower || '' === $owner ) {
        return false;
    }

    if ( 0 === strpos( $lower, 'theme_mods_' ) ) {
        $slug = sanitize_title( substr( $option_name, 11 ) );
        if ( 0 === strpos( $owner, 'theme:' ) ) {
            return sanitize_title( substr( $owner, 6 ) ) === $slug;
        }
        return false;
    }

    if ( 0 === strpos( $lower, 'widget_' ) ) {
        if ( 0 === strpos( $owner, 'theme:' ) ) {
            return false;
        }
        if ( false === strpos( $owner, '/' ) ) {
            return false;
        }
        $folder = function_exists( 'tsootc_normalize_plugin_folder_slug' )
            ? tsootc_normalize_plugin_folder_slug( dirname( $owner ) )
            : strtolower( dirname( $owner ) );
        $haystack = str_replace( array( '-', '_' ), '', $lower );
        foreach ( preg_split( '/[-_]/', $folder ) as $token ) {
            $token = (string) $token;
            if ( strlen( $token ) >= 4 && false !== strpos( $haystack, str_replace( array( '-', '_' ), '', $token ) ) ) {
                return true;
            }
        }
        $folder_flat = str_replace( array( '-', '_' ), '', $folder );
        return '' !== $folder_flat && false !== strpos( $haystack, $folder_flat );
    }

    if ( 0 === strpos( $lower, '_tml_' ) || 0 === strpos( $lower, 'tml_' ) ) {
        return false !== strpos( $owner, 'theme-my-login' );
    }

    if ( 0 === strpos( $lower, 'theme_my_login_' ) ) {
        return false !== strpos( $owner, 'theme-my-login' );
    }

    return true;
}

/**
 * Remove polluted option_key_map rows (generic prefix false positives).
 *
 * @return int Number of entries removed.
 */
function tsootc_sanitize_option_key_map() {
    $map     = tsootc_get_option_key_map();
    $removed = 0;

    foreach ( $map as $key => $owner ) {
        $owner = (string) $owner;
        if ( '' === $owner ) {
            unset( $map[ $key ] );
            ++$removed;
            continue;
        }
        if ( ! tsootc_option_key_map_entry_is_valid( (string) $key, $owner ) ) {
            unset( $map[ $key ] );
            ++$removed;
            continue;
        }
        if ( function_exists( 'tsootc_auto_option_map_is_safe_for_option' )
            && ! tsootc_auto_option_map_is_safe_for_option( (string) $key, $owner, array() ) ) {
            unset( $map[ $key ] );
            ++$removed;
        }
    }

    if ( $removed > 0 ) {
        tsootc_option_key_map_save( $map );
    }

    return $removed;
}

/**
 * Resolve a detection row from the automatic option-key → owner map.
 *
 * @param string $option_name       Option key.
 * @param array  $installed_plugins Inventory.
 * @return array|null
 */
function tsootc_resolve_detection_row_from_option_key_map( $option_name, array $installed_plugins = array() ) {
    $option_name = (string) $option_name;
    if ( '' === $option_name ) {
        return null;
    }

    $key_map     = tsootc_get_option_key_map();
    $mapped_file = isset( $key_map[ $option_name ] ) ? (string) $key_map[ $option_name ] : '';
    if ( '' === $mapped_file ) {
        return null;
    }

    if ( ! tsootc_option_key_map_entry_is_valid( $option_name, $mapped_file, $installed_plugins ) ) {
        return null;
    }

    if ( function_exists( 'tsootc_auto_option_map_is_safe_for_option' )
        && ! tsootc_auto_option_map_is_safe_for_option( $option_name, $mapped_file, $installed_plugins ) ) {
        return null;
    }

    if ( function_exists( 'tsootc_match_installed_theme_slug_from_option' )
        && function_exists( 'tsootc_build_theme_detection_row' ) ) {
        $live_theme_slug = tsootc_match_installed_theme_slug_from_option( $option_name, $installed_plugins );
        if ( '' !== $live_theme_slug ) {
            $live_theme_row = tsootc_build_theme_detection_row( $live_theme_slug, $installed_plugins );
            if ( is_array( $live_theme_row ) ) {
                $live_theme_row['auto']   = true;
                $live_theme_row['source'] = 'option_key_map';
                return $live_theme_row;
            }
        }
    }

    if ( 0 === strpos( $mapped_file, 'theme:' ) ) {
        $theme_slug = sanitize_title( substr( $mapped_file, 6 ) );
        if ( '' !== $theme_slug && function_exists( 'tsootc_build_theme_detection_row' ) ) {
            $theme_row = tsootc_build_theme_detection_row( $theme_slug, $installed_plugins );
            if ( is_array( $theme_row ) ) {
                $theme_row['auto']   = true;
                $theme_row['source'] = 'option_key_map';
                return $theme_row;
            }
        }
        return null;
    }

    foreach ( $installed_plugins as $pl ) {
        if ( ! empty( $pl['file'] ) && (string) $pl['file'] === $mapped_file ) {
            return array(
                'name'   => (string) $pl['name'],
                'file'   => (string) $pl['file'],
                'active' => ! empty( $pl['active'] ),
                'auto'   => false,
                'source' => 'option_key_map',
            );
        }
    }

    if ( function_exists( 'tsootc_plugin_file_exists' ) && tsootc_plugin_file_exists( $mapped_file ) ) {
        $folder = function_exists( 'tsootc_normalize_plugin_folder_slug' )
            ? tsootc_normalize_plugin_folder_slug( dirname( $mapped_file ) )
            : strtolower( dirname( $mapped_file ) );
        if ( function_exists( 'tsootc_build_plugin_detection_row_from_folder' ) ) {
            $row = tsootc_build_plugin_detection_row_from_folder( $folder, $installed_plugins );
            if ( is_array( $row ) ) {
                $row['source'] = 'option_key_map';
                return $row;
            }
        }
    }

    return null;
}

/**
 * Fast path: validated option_key_map only (exact entries from install/history).
 *
 * @param string $option_name       Option key.
 * @param array  $installed_plugins Inventory.
 * @return array|null
 */
function tsootc_detect_option_from_persistent_evidence( $option_name, array $installed_plugins = array() ) {
    return tsootc_resolve_detection_row_from_option_key_map( $option_name, $installed_plugins );
}

/**
 * Populate option_key_map from a warm code-scan index (Refresh detection / post-rebuild).
 *
 * @param array $installed_plugins Inventory.
 * @param int   $max_assign        Max new assignments (0 = unlimited).
 * @return array{assigned:int,scanned:int}
 */
function tsootc_refresh_option_key_map_from_codescan( array $installed_plugins = array(), $max_assign = 0 ) {
    if ( empty( $installed_plugins ) && function_exists( 'tsootc_get_installed_plugins' ) ) {
        $installed_plugins = tsootc_get_installed_plugins();
    }

    if ( ! function_exists( 'tsootc_codescan_get_option_index' )
        || ! function_exists( 'tsootc_codescan_find_mapping' ) ) {
        return array(
            'assigned' => 0,
            'scanned'  => 0,
        );
    }

    $index = tsootc_codescan_get_option_index( false );
    if ( empty( $index['exact'] ) && empty( $index['prefix'] ) ) {
        return array(
            'assigned' => 0,
            'scanned'  => 0,
        );
    }

    $map      = tsootc_get_option_key_map();
    $assigned = 0;
    $scanned  = 0;
    $max_assign = (int) $max_assign;

    // Standalone maintenance run (not part of the activation hook chain) — force fresh.
    foreach ( array_keys( tsootc_snapshot_option_keys_reusable() ) as $key ) {
        $key = (string) $key;
        if ( isset( $map[ $key ] ) ) {
            continue;
        }
        if ( function_exists( 'tsootc_is_wp_core_option' ) && tsootc_is_wp_core_option( $key ) ) {
            continue;
        }
        if ( function_exists( 'tsootc_starts_with_legacy_wp_options_prefix' )
            && tsootc_starts_with_legacy_wp_options_prefix( $key ) ) {
            continue;
        }
        if ( function_exists( 'tsootc_custom_map_get_plugin' ) && null !== tsootc_custom_map_get_plugin( $key ) ) {
            continue;
        }

        ++$scanned;
        $mapping = function_exists( 'tsootc_codescan_find_exact_mapping' )
            ? tsootc_codescan_find_exact_mapping( $key, $index )
            : null;
        if ( ! is_array( $mapping ) || empty( $mapping['file'] ) ) {
            continue;
        }

        $owner = (string) $mapping['file'];
        if ( ! tsootc_option_key_map_entry_is_valid( $key, $owner, $installed_plugins ) ) {
            continue;
        }
        if ( 0 !== strpos( $owner, 'theme:' ) && false === strpos( $owner, '/' ) ) {
            continue;
        }

        if ( function_exists( 'tsootc_auto_option_map_is_safe_for_option' )
            && ! tsootc_auto_option_map_is_safe_for_option( $key, $owner, $installed_plugins ) ) {
            continue;
        }

        $owner_installed = false;
        if ( 0 === strpos( $owner, 'theme:' ) ) {
            $slug = sanitize_title( substr( $owner, 6 ) );
            if ( '' !== $slug && function_exists( 'tsootc_theme_slug_exists' ) ) {
                $owner_installed = tsootc_theme_slug_exists( $slug );
            }
        } else {
            foreach ( $installed_plugins as $pl ) {
                if ( ! empty( $pl['file'] ) && (string) $pl['file'] === $owner ) {
                    $owner_installed = true;
                    break;
                }
            }
            if ( ! $owner_installed && function_exists( 'tsootc_plugin_file_exists' ) ) {
                $owner_installed = tsootc_plugin_file_exists( $owner );
            }
        }

        if ( ! $owner_installed ) {
            continue;
        }

        $map[ $key ] = $owner;
        ++$assigned;
        if ( $max_assign > 0 && $assigned >= $max_assign ) {
            break;
        }
    }

    if ( $assigned > 0 ) {
        tsootc_option_key_map_save( $map );
    }

    return array(
        'assigned' => $assigned,
        'scanned'  => $scanned,
    );
}

/**
 * Option-key prefix tokens a plugin folder can own (full slug, underscore, flat, initials).
 *
 * @param string $folder        Plugin folder slug.
 * @param bool   $with_initials Include the initials variant (e.g. tml).
 * @return string[]
 */
function tsootc_history_folder_option_variants( $folder, $with_initials = true ) {
    $folder = strtolower( (string) $folder );
    if ( '' === $folder ) {
        return array();
    }
    $words    = array_values( array_filter( preg_split( '/[-_]/', $folder ) ) );
    $variants = array();
    $under    = str_replace( '-', '_', $folder );
    $flat     = str_replace( array( '-', '_' ), '', $folder );
    foreach ( array( $folder, $under, $flat ) as $cand ) {
        if ( strlen( $cand ) >= 5 ) {
            $variants[] = $cand;
        }
    }
    if ( $with_initials && count( $words ) >= 3 ) {
        $initials = '';
        foreach ( $words as $w ) {
            $initials .= $w[0];
        }
        if ( strlen( $initials ) >= 3 && strlen( $initials ) <= 5 ) {
            $variants[] = $initials;
        }
    }
    return array_values( array_unique( $variants ) );
}

/**
 * Removed plugin (kept in history) whose slug variants match the option key.
 *
 * Only when exactly one folder owns the matching variant (history + installed) and
 * that folder is no longer installed. Never overrides an installed owner.
 *
 * @param string $option_name       Option key.
 * @param array  $installed_plugins Inventory.
 * @return string Folder slug or ''.
 */
function tsootc_history_match_removed_plugin_folder( $option_name, array $installed_plugins = array() ) {
    static $cache = array();

    $lower = strtolower( (string) $option_name );
    if ( '' === $lower ) {
        return '';
    }
    if ( function_exists( 'tsootc_is_wp_core_option' ) && tsootc_is_wp_core_option( $option_name ) ) {
        return '';
    }
    if ( function_exists( 'tsootc_starts_with_legacy_wp_options_prefix' ) && tsootc_starts_with_legacy_wp_options_prefix( $option_name ) ) {
        return '';
    }

    $norm      = ltrim( $lower, '_' );
    $is_widget = false;
    if ( 0 === strpos( $norm, 'widget_' ) ) {
        $norm      = ltrim( substr( $norm, 7 ), '_' );
        $is_widget = true;
    }
    if ( '' === $norm ) {
        return '';
    }

    $hist = tsootc_history_get_plugin_index();
    if ( empty( $hist['by_folder'] ) || ! is_array( $hist['by_folder'] ) ) {
        return '';
    }

    $installed_folders = array();
    foreach ( $installed_plugins as $pl ) {
        if ( ! empty( $pl['file'] ) && false !== strpos( (string) $pl['file'], '/' ) ) {
            $installed_folders[ strtolower( dirname( (string) $pl['file'] ) ) ] = true;
        }
    }

    $cache_key = md5( implode( '|', array_keys( $hist['by_folder'] ) ) . '#' . implode( '|', array_keys( $installed_folders ) ) );
    if ( ! isset( $cache[ $cache_key ] ) ) {
        // $owners[ variant ][ folder ] = true when the variant is a full-slug form, 'init' when initials only.
        $owners = array();
        foreach ( array_merge( array_keys( $hist['by_folder'] ), array_keys( $installed_folders ) ) as $folder ) {
            $full = tsootc_history_folder_option_variants( $folder, false );
            foreach ( tsootc_history_folder_option_variants( $folder ) as $variant ) {
                $owners[ $variant ][ $folder ] = in_array( $variant, $full, true ) ? true : 'init';
            }
        }
        $cache = array( $cache_key => $owners );
    }
    $owners = $cache[ $cache_key ];

    $found = array();
    foreach ( $owners as $variant => $folders ) {
        $variant = (string) $variant;
        $len     = strlen( $variant );
        if ( $norm === $variant || ( 0 === strpos( $norm, $variant ) && in_array( $norm[ $len ], array( '_', '-' ), true ) ) ) {
            foreach ( $folders as $folder => $kind ) {
                // widget_* keys need the full slug (same rule as the widget structural filter).
                if ( $is_widget && 'init' === $kind ) {
                    continue;
                }
                $found[ $folder ] = true;
            }
        }
    }
    if ( 1 !== count( $found ) ) {
        return '';
    }
    $folder = (string) key( $found );
    if ( isset( $installed_folders[ $folder ] ) || ! isset( $hist['by_folder'][ $folder ] ) ) {
        return '';
    }
    if ( function_exists( 'tsootc_option_key_matches_plugin_folder_evidence' )
        && ! tsootc_option_key_matches_plugin_folder_evidence( $option_name, $folder ) ) {
        return '';
    }
    return $folder;
}

/**
 * Detection row for a removed plugin whose slug variants match the option key (history index).
 *
 * @param string $option_name       Option key.
 * @param array  $installed_plugins Inventory.
 * @return array|null
 */
function tsootc_history_detect_removed_plugin_by_slug_variants( $option_name, array $installed_plugins = array() ) {
    $removed_folder = tsootc_history_match_removed_plugin_folder( $option_name, $installed_plugins );
    if ( '' === $removed_folder ) {
        return null;
    }
    $hist_removed = tsootc_history_get_plugin_index();
    if ( ! isset( $hist_removed['by_folder'][ $removed_folder ] ) ) {
        return null;
    }
    $removed_row = tsootc_history_row_from_mapping(
        array_merge(
            array( 'type' => 'plugin' ),
            $hist_removed['by_folder'][ $removed_folder ]
        ),
        $installed_plugins
    );
    return is_array( $removed_row ) ? $removed_row : null;
}

/**
 * Detect plugin/theme for an option using history + activation map (default fallback).
 *
 * @param string $option_name       Option key.
 * @param array  $installed_plugins Inventory.
 * @return array|null
 */
function tsootc_history_detect_option( $option_name, array $installed_plugins = array() ) {
    $option_name = (string) $option_name;
    $lower       = strtolower( $option_name );

    if ( function_exists( 'tsootc_option_is_hosting_softaculous_key' )
        && tsootc_option_is_hosting_softaculous_key( $option_name )
        && function_exists( 'tsootc_detect_hosting_installer_option' ) ) {
        return tsootc_detect_hosting_installer_option( $option_name );
    }

    if ( function_exists( 'tsootc_custom_map_get_plugin' ) ) {
        $custom_plugin = tsootc_custom_map_get_plugin( $option_name );
        if ( null !== $custom_plugin ) {
            return null;
        }
    }

    if ( function_exists( 'tsootc_detect_option_from_persistent_evidence' ) ) {
        $persistent_row = tsootc_detect_option_from_persistent_evidence( $option_name, $installed_plugins );
        if ( is_array( $persistent_row ) ) {
            return $persistent_row;
        }
    }

    if ( function_exists( 'tsootc_detect_tso_branded_option' )
        && function_exists( 'tsootc_option_key_uses_tso_branded_prefix' )
        && tsootc_option_key_uses_tso_branded_prefix( $option_name ) ) {
        $tso_row = tsootc_detect_tso_branded_option( $option_name, $installed_plugins );
        if ( is_array( $tso_row ) ) {
            $tso_row['source'] = 'history';
            return $tso_row;
        }
    }

    if ( function_exists( 'tsootc_detect_theme_my_login_option' ) ) {
        $tml_row = tsootc_detect_theme_my_login_option( $option_name, $installed_plugins );
        if ( is_array( $tml_row ) ) {
            $tml_row['source'] = 'history';
            return $tml_row;
        }
    }

    if ( function_exists( 'tsootc_find_theme_for_option_name' ) && function_exists( 'tsootc_build_theme_detection_row' ) ) {
        $theme_slug = tsootc_find_theme_for_option_name( $option_name, $installed_plugins );
        if ( '' !== $theme_slug ) {
            $theme_row = tsootc_build_theme_detection_row( $theme_slug, $installed_plugins );
            if ( is_array( $theme_row ) ) {
                $theme_row['source'] = 'history';
                return $theme_row;
            }
        }
    }

    if ( 0 === strpos( $lower, 'theme_mods_' ) ) {
        $theme_slug = substr( $option_name, 11 );
        $theme_idx  = tsootc_history_get_theme_index();
        if ( isset( $theme_idx['by_folder'][ strtolower( $theme_slug ) ] ) ) {
            return tsootc_history_row_from_mapping(
                array_merge(
                    array( 'type' => 'theme' ),
                    $theme_idx['by_folder'][ strtolower( $theme_slug ) ]
                ),
                $installed_plugins
            );
        }
    }

    if ( function_exists( 'tsootc_infer_plugin_folder_from_option' ) ) {
        $folder = tsootc_infer_plugin_folder_from_option( $option_name, $installed_plugins );
        if ( '' !== $folder ) {
            if ( function_exists( 'tsootc_build_plugin_detection_row_from_folder' ) ) {
                $row = tsootc_build_plugin_detection_row_from_folder( $folder, $installed_plugins );
                if ( is_array( $row ) ) {
                    $row['source'] = 'history';
                    return $row;
                }
            }
            $hist = tsootc_history_get_plugin_index();
            if ( isset( $hist['by_folder'][ $folder ] ) ) {
                $row = tsootc_history_row_from_mapping(
                    array_merge(
                        array( 'type' => 'plugin' ),
                        $hist['by_folder'][ $folder ]
                    ),
                    $installed_plugins
                );
                if ( is_array( $row ) ) {
                    return $row;
                }
            }
        }
    }

    $mapping = tsootc_history_find_mapping_for_option( $option_name );
    if ( ! is_array( $mapping ) ) {
        // Last resort, only when nothing else knows this key: removed plugin matched by slug variants.
        return tsootc_history_detect_removed_plugin_by_slug_variants( $option_name, $installed_plugins );
    }
    if ( ! tsootc_history_mapping_is_safe_for_option( $mapping, $option_name, $installed_plugins ) ) {
        return null;
    }

    if ( 'plugin' === (string) ( $mapping['type'] ?? 'plugin' ) ) {
        $mapped_file = (string) ( $mapping['file'] ?? '' );
        if ( '' !== $mapped_file && false !== strpos( $mapped_file, '/' ) ) {
            $mapped_folder = function_exists( 'tsootc_normalize_plugin_folder_slug' )
                ? tsootc_normalize_plugin_folder_slug( dirname( $mapped_file ) )
                : strtolower( dirname( $mapped_file ) );
            if ( function_exists( 'tsootc_option_key_matches_plugin_folder_evidence' )
                && ! tsootc_option_key_matches_plugin_folder_evidence( $option_name, $mapped_folder ) ) {
                return null;
            }
        }
    }

    return tsootc_history_row_from_mapping( $mapping, $installed_plugins );
}

/**
 * Whether a detection row lacks folder/file (label-only from static maps).
 *
 * @param array|null $detected Detection row.
 * @return bool
 */
function tsootc_detection_row_is_label_only( $detected ) {
    if ( empty( $detected ) || ! is_array( $detected ) ) {
        return true;
    }
    if ( ! empty( $detected['folder'] ) || ! empty( $detected['file'] ) ) {
        return false;
    }
    return ! array_key_exists( 'installed', $detected );
}

/**
 * Merge history-based detection when maps/autodetect are weak or empty.
 *
 * @param array|null $detected          Current detection.
 * @param string     $option_name       Option key.
 * @param array      $installed_plugins Inventory.
 * @return array|null
 */
function tsootc_history_enhance_detection( $detected, $option_name, array $installed_plugins = array() ) {
    // Softaculous / hosting / shared SDK rows must not inherit a WP plugin file from history.
    if ( is_array( $detected )
        && (
            ( function_exists( 'tsootc_option_is_hosting_softaculous_key' ) && tsootc_option_is_hosting_softaculous_key( $option_name ) )
            || ( function_exists( 'tsootc_detection_row_is_shared_protected_sdk' ) && tsootc_detection_row_is_shared_protected_sdk( $detected ) )
            || ( ! empty( $detected['folder'] ) && function_exists( 'tsootc_is_synthetic_shared_sdk_folder' )
                && tsootc_is_synthetic_shared_sdk_folder( (string) $detected['folder'] ) )
            || 'hosting' === (string) ( $detected['source'] ?? '' )
        ) ) {
        return $detected;
    }

    $from_history = tsootc_history_detect_option( $option_name, $installed_plugins );
    if ( empty( $from_history ) || ! is_array( $from_history ) ) {
        return $detected;
    }

    if ( empty( $detected ) || ! is_array( $detected ) ) {
        return $from_history;
    }

    if ( function_exists( 'tsootc_option_key_expected_plugin_folders' ) ) {
        $expected = tsootc_option_key_expected_plugin_folders( $option_name );
        if ( ! empty( $expected )
            && function_exists( 'tsootc_detection_row_matches_expected_installed_folder' )
            && tsootc_detection_row_matches_expected_installed_folder( $detected, $option_name, $installed_plugins ) ) {
            return $detected;
        }
    }

    if ( ! empty( $detected['file'] ) && false !== strpos( (string) $detected['file'], '/' )
        && function_exists( 'tsootc_plugin_file_exists' ) && tsootc_plugin_file_exists( (string) $detected['file'] ) ) {
        $hist_file = isset( $from_history['file'] ) ? (string) $from_history['file'] : '';
        if ( '' === $hist_file || ! tsootc_plugin_file_exists( $hist_file ) ) {
            return $detected;
        }
    }

    $detected_is_theme = ( ! empty( $detected['type'] ) && 'theme' === $detected['type'] )
        || ( ! empty( $detected['folder'] ) && 0 === strpos( (string) $detected['folder'], 'theme:' ) );
    $history_is_plugin = 'theme' !== (string) ( $from_history['type'] ?? 'plugin' );
    if ( ! empty( $from_history['folder'] ) && 0 === strpos( (string) $from_history['folder'], 'theme:' ) ) {
        $history_is_plugin = false;
    }
    if ( $detected_is_theme && $history_is_plugin ) {
        return $from_history;
    }

    if ( tsootc_detection_row_is_label_only( $detected ) ) {
        if ( ! empty( $from_history['folder'] ) || ! empty( $from_history['file'] ) || array_key_exists( 'installed', $from_history ) ) {
            $from_history = function_exists( 'tsootc_reconcile_installed_detection_row' )
                ? tsootc_reconcile_installed_detection_row( $from_history, $installed_plugins, (string) ( $from_history['name'] ?? '' ) )
                : ( function_exists( 'tsootc_reconcile_installed_plugin_detection_row' )
                    ? tsootc_reconcile_installed_plugin_detection_row( $from_history, $installed_plugins, (string) ( $from_history['name'] ?? '' ) )
                    : $from_history );
            return $from_history;
        }
    }

    if ( empty( $detected['folder'] ) && ! empty( $from_history['folder'] ) ) {
        $detected['folder'] = $from_history['folder'];
    }
    if ( empty( $detected['file'] ) && ! empty( $from_history['file'] ) ) {
        $detected['file'] = $from_history['file'];
    }
    if ( ! array_key_exists( 'installed', $detected ) && array_key_exists( 'installed', $from_history ) ) {
        if ( ! $from_history['installed'] && function_exists( 'tsootc_reconcile_installed_detection_row' ) ) {
            $from_history = tsootc_reconcile_installed_detection_row(
                $from_history,
                $installed_plugins,
                (string) ( $from_history['name'] ?? '' )
            );
        } elseif ( ! $from_history['installed'] && function_exists( 'tsootc_reconcile_installed_plugin_detection_row' ) ) {
            $from_history = tsootc_reconcile_installed_plugin_detection_row(
                $from_history,
                $installed_plugins,
                (string) ( $from_history['name'] ?? '' )
            );
        }
        $detected['installed'] = $from_history['installed'];
    }
    if ( ! empty( $from_history['type'] ) && empty( $detected['type'] ) ) {
        $detected['type'] = $from_history['type'];
    }

    return $detected;
}

/**
 * Apply history log names to a detection row (wp_options / tables UI).
 *
 * @param array|null $detected          Result from tsootc_detect_plugin().
 * @param array      $installed_plugins Optional inventory.
 * @param string     $option_name       Option key (for full history cross-match).
 * @return array|null
 */
function tsootc_apply_history_to_detected( $detected, $installed_plugins = array(), $option_name = '' ) {
    if ( ( empty( $detected ) || ! is_array( $detected ) ) && '' !== (string) $option_name ) {
        $detected = tsootc_history_detect_option( (string) $option_name, $installed_plugins );
    }

    if ( empty( $detected ) || ! is_array( $detected ) ) {
        return $detected;
    }

    if ( ( function_exists( 'tsootc_option_is_hosting_softaculous_key' ) && tsootc_option_is_hosting_softaculous_key( $option_name ) )
        || ( function_exists( 'tsootc_detection_row_is_shared_protected_sdk' ) && tsootc_detection_row_is_shared_protected_sdk( $detected ) )
        || ( ! empty( $detected['folder'] ) && function_exists( 'tsootc_is_synthetic_shared_sdk_folder' )
            && tsootc_is_synthetic_shared_sdk_folder( (string) $detected['folder'] ) )
        || 'hosting' === (string) ( $detected['source'] ?? '' ) ) {
        return $detected;
    }

    if ( '' !== (string) $option_name && function_exists( 'tsootc_detection_row_matches_expected_installed_folder' ) ) {
        if ( tsootc_detection_row_matches_expected_installed_folder( $detected, (string) $option_name, $installed_plugins ) ) {
            return $detected;
        }
    }

    $index = tsootc_history_get_plugin_index();
    $file  = isset( $detected['file'] ) ? (string) $detected['file'] : '';
    $folder = isset( $detected['folder'] ) ? strtolower( (string) $detected['folder'] ) : '';

    if ( '' === $folder && '' !== $file && false !== strpos( $file, '/' ) ) {
        $folder = strtolower( dirname( $file ) );
    }

    if ( '' !== $file ) {
        foreach ( array( $file, strtolower( $file ) ) as $file_key ) {
            if ( isset( $index['by_file'][ $file_key ]['name'] ) ) {
                $detected['name']          = (string) $index['by_file'][ $file_key ]['name'];
                $detected['file']          = (string) $index['by_file'][ $file_key ]['file'];
                if ( function_exists( 'tsootc_reconcile_plugin_bootstrap_file' ) ) {
                    $detected['file'] = tsootc_reconcile_plugin_bootstrap_file( $detected['file'] );
                }
                $detected['from_history']  = true;
                return $detected;
            }
        }
    }

    if ( '' !== $folder && isset( $index['by_folder'][ $folder ]['name'] ) ) {
        $detected['name']         = (string) $index['by_folder'][ $folder ]['name'];
        $detected['from_history'] = true;
        if ( '' === $file && ! empty( $index['by_folder'][ $folder ]['file'] ) ) {
            $detected['file'] = (string) $index['by_folder'][ $folder ]['file'];
        }
        return $detected;
    }

    $current_name = isset( $detected['name'] ) ? (string) $detected['name'] : '';
    if ( '' !== $current_name && function_exists( 'tsootc_plugin_label_tokens_match' ) ) {
        foreach ( $index['by_folder'] as $entry ) {
            if ( ! empty( $entry['name'] ) && tsootc_plugin_label_tokens_match( $current_name, $entry['name'] ) ) {
                $detected['name']         = (string) $entry['name'];
                $detected['from_history'] = true;
                if ( '' === $file && ! empty( $entry['file'] ) ) {
                    $detected['file'] = (string) $entry['file'];
                }
                if ( '' === $folder && ! empty( $entry['file'] ) && false !== strpos( $entry['file'], '/' ) ) {
                    $detected['folder'] = strtolower( dirname( $entry['file'] ) );
                }
                return $detected;
            }
        }
    }

    return $detected;
}

function tsootc_history_get_plugin_name( $plugin_file ) {
    $plugin_file = (string) $plugin_file;
    if ( ! function_exists( 'get_plugin_data' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $path = function_exists( 'tsootc_get_plugin_file_path' ) ? tsootc_get_plugin_file_path( $plugin_file ) : '';
    if ( '' !== $path && file_exists( $path ) ) {
        $data = get_plugin_data( $path, false, false );
        if ( ! empty( $data['Name'] ) ) {
            return $data['Name'];
        }
    }
    return ucwords( str_replace( array( '-', '_', '/' ), ' ', pathinfo( $plugin_file, PATHINFO_FILENAME ) ) );
}

function tsootc_history_on_activated_plugin( $plugin_file ) {
    $name = tsootc_history_get_plugin_name( $plugin_file );
    tsootc_history_add_event( 'plugin', 'activated', $name, $plugin_file );
}
add_action( 'activated_plugin', 'tsootc_history_on_activated_plugin', 10, 1 );

function tsootc_history_on_deactivated_plugin( $plugin_file ) {
    $name = tsootc_history_get_plugin_name( $plugin_file );
    tsootc_history_add_event( 'plugin', 'deactivated', $name, $plugin_file );
}
add_action( 'deactivated_plugin', 'tsootc_history_on_deactivated_plugin', 10, 1 );

function tsootc_history_on_deleted_plugin( $plugin_file, $deleted ) {
    if ( $deleted ) {
        $name   = '';
        $folder = strtolower( dirname( (string) $plugin_file ) );
        $index  = tsootc_history_get_plugin_index();
        if ( '' !== $folder && isset( $index['by_folder'][ $folder ]['name'] ) ) {
            $name = (string) $index['by_folder'][ $folder ]['name'];
        }
        if ( '' === $name && function_exists( 'tsootc_history_get_plugin_name' ) ) {
            $name = tsootc_history_get_plugin_name( $plugin_file );
        }
        if ( '' === $name ) {
            $name = ucwords( str_replace( array( '-', '_', '/' ), ' ', pathinfo( $plugin_file, PATHINFO_FILENAME ) ) );
        }
        tsootc_history_add_event( 'plugin', 'deleted', $name, $plugin_file );
    }
}
add_action( 'deleted_plugin', 'tsootc_history_on_deleted_plugin', 10, 2 );

function tsootc_history_on_upgrader_complete( $upgrader, $options ) {
    if ( ! isset( $options['type'], $options['action'] ) ) {
        return;
    }
    $type      = $options['type'];
    $wp_action = ( $options['action'] === 'install' ) ? 'installed' : 'updated';

    if ( $type === 'plugin' ) {
        if ( ! empty( $options['plugin'] ) ) {
            $name = tsootc_history_get_plugin_name( $options['plugin'] );
            tsootc_history_add_event( 'plugin', $wp_action, $name, $options['plugin'] );
        } elseif ( ! empty( $options['plugins'] ) && is_array( $options['plugins'] ) ) {
            foreach ( $options['plugins'] as $pf ) {
                $name = tsootc_history_get_plugin_name( $pf );
                tsootc_history_add_event( 'plugin', $wp_action, $name, $pf );
            }
        } elseif ( isset( $upgrader->result['destination_name'] ) ) {
            $slug = sanitize_text_field( (string) ( $upgrader->result['destination_name'] ?? '' ) );
            if ( '' === $slug ) {
                return;
            }
            $plugin_file = function_exists( 'tsootc_resolve_installed_plugin_file_for_folder' )
                ? tsootc_resolve_installed_plugin_file_for_folder( $slug )
                : '';
            // Never invent slug/slug.php — pollutes File column and detection indexes.
            if ( '' === $plugin_file ) {
                return;
            }
            $name = tsootc_history_get_plugin_name( $plugin_file );
            tsootc_history_add_event( 'plugin', $wp_action, $name, $plugin_file );
        }
    } elseif ( $type === 'theme' ) {
        if ( ! empty( $options['theme'] ) ) {
            $theme = wp_get_theme( $options['theme'] );
            $name  = $theme->exists() ? (string) $theme->get( 'Name' ) : (string) $options['theme'];
            tsootc_history_add_event( 'theme', $wp_action, $name, (string) $options['theme'] );
        } elseif ( ! empty( $options['themes'] ) && is_array( $options['themes'] ) ) {
            foreach ( $options['themes'] as $slug ) {
                $theme = wp_get_theme( $slug );
                $name  = $theme->exists() ? (string) $theme->get( 'Name' ) : (string) $slug;
                tsootc_history_add_event( 'theme', $wp_action, $name, (string) $slug );
            }
        } elseif ( isset( $upgrader->result['destination_name'] ) ) {
            // Theme install payload carries no stylesheet; core only sets destination_name.
            $slug = sanitize_text_field( (string) ( $upgrader->result['destination_name'] ?? '' ) );
            if ( '' === $slug ) {
                return;
            }
            $theme = wp_get_theme( $slug );
            $name  = $theme->exists() ? (string) $theme->get( 'Name' ) : $slug;
            tsootc_history_add_event( 'theme', $wp_action, $name, $slug );
        }
    }
}
add_action( 'upgrader_process_complete', 'tsootc_history_on_upgrader_complete', 10, 2 );

function tsootc_history_on_switch_theme( $new_name, $new_theme, $old_theme ) {
    tsootc_history_add_event( 'theme', 'activated', (string) $new_name, (string) $new_theme->get_stylesheet() );
    if ( $old_theme instanceof WP_Theme && $old_theme->exists() ) {
        tsootc_history_add_event( 'theme', 'deactivated', (string) $old_theme->get( 'Name' ), (string) $old_theme->get_stylesheet() );
    }
}
add_action( 'switch_theme', 'tsootc_history_on_switch_theme', 10, 3 );

/**
 * Snapshot wp_options keys before a theme directory is removed.
 *
 * @param string $stylesheet Theme stylesheet slug.
 * @return void
 */
function tsootc_pre_delete_theme_snapshot( $stylesheet ) {
    $stylesheet = sanitize_title( (string) $stylesheet );
    if ( '' === $stylesheet ) {
        return;
    }
    tsootc_set_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_PRE_DELETE_THEME, $stylesheet, tsootc_snapshot_option_keys( true ), 300 );
}
add_action( 'delete_theme', 'tsootc_pre_delete_theme_snapshot', 1, 1 );

/**
 * Map existing wp_options keys to a deleted theme owner (prefix + diff).
 *
 * @param string $theme_slug Theme stylesheet slug.
 * @return int Number of keys mapped.
 */
function tsootc_map_existing_options_to_deleted_theme( $theme_slug ) {
    $theme_slug = sanitize_title( (string) $theme_slug );
    if ( '' === $theme_slug ) {
        return 0;
    }

    if ( function_exists( 'tsootc_theme_slug_exists' ) && tsootc_theme_slug_exists( $theme_slug ) ) {
        return 0;
    }

    $owner = tsootc_theme_option_map_owner( $theme_slug );
    $label = function_exists( 'tsootc_get_theme_label_for_history' )
        ? tsootc_get_theme_label_for_history( $theme_slug )
        : $theme_slug;

    $map     = tsootc_get_option_key_map();
    $mapped  = 0;
    $plugins = function_exists( 'tsootc_get_installed_plugins' ) ? tsootc_get_installed_plugins() : array();

    global $wpdb;
    $keys = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        "SELECT option_name FROM {$wpdb->options}
        WHERE option_name NOT LIKE '_transient_%'
        AND option_name NOT LIKE '_site_transient_%'"
    );

    if ( is_array( $keys ) ) {
        foreach ( $keys as $key ) {
            $key = (string) $key;
            if ( '' === $key || isset( $map[ $key ] ) || tsootc_is_wp_core_option( $key ) ) {
                continue;
            }
            if ( ! function_exists( 'tsootc_find_history_theme_slug_for_option' ) ) {
                continue;
            }
            if ( function_exists( 'tsootc_find_theme_slug_for_option_key' ) ) {
                if ( tsootc_find_theme_slug_for_option_key( $key, $plugins ) !== $theme_slug ) {
                    continue;
                }
            } elseif ( tsootc_find_history_theme_slug_for_option( $key, $plugins ) !== $theme_slug ) {
                continue;
            }
            if ( function_exists( 'tsootc_option_uses_blocked_generic_theme_prefix' )
                && tsootc_option_uses_blocked_generic_theme_prefix( $key ) ) {
                continue;
            }
            $map[ $key ] = $owner;
            ++$mapped;
        }
    }

    if ( $mapped > 0 ) {
        tsootc_option_key_map_save( $map );
        tsootc_history_add_event(
            'theme',
            'keys_mapped',
            $label,
            $theme_slug,
            array(
                'option_keys'       => array(),
                'option_keys_total' => $mapped,
                'mapped_on_delete'  => true,
            )
        );
    }

    return $mapped;
}

function tsootc_history_on_deleted_theme( $stylesheet, $deleted ) {
    if ( $deleted ) {
        $theme = wp_get_theme( $stylesheet );
        $name  = $theme->exists() ? $theme->get( 'Name' ) : $stylesheet;
        tsootc_history_add_event( 'theme', 'deleted', $name, $stylesheet );

        $stylesheet = sanitize_title( (string) $stylesheet );
        $before     = tsootc_get_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_PRE_DELETE_THEME, $stylesheet );
        tsootc_delete_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_PRE_DELETE_THEME, $stylesheet );
        if ( is_array( $before ) ) {
            tsootc_assign_new_option_keys_from_diff(
                $before,
                tsootc_theme_option_map_owner( $stylesheet ),
                'theme',
                $name
            );
        }
        tsootc_map_existing_options_to_deleted_theme( $stylesheet );
    }
}
add_action( 'deleted_theme', 'tsootc_history_on_deleted_theme', 10, 2 );

function tsootc_ajax_save_group_alias() {
    nocache_headers();
    if ( ! tsootc_verify_ajax_nonce() || ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) ); return;
    }
    $group_key = tsootc_get_ajax_post_text( 'group_key' );
    $alias     = tsootc_get_ajax_post_text( 'alias' );
    if ( ! $group_key ) { wp_send_json_error( array( 'msg' => __( 'Empty key', 'tso-options-tables-cleaner' ) ) ); return; }

    $map = tsootc_get_group_aliases();
    if ( $alias === '' ) {
        unset( $map[ $group_key ] );
    } else {
        $map[ $group_key ] = $alias;
    }
    tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_GROUP_ALIASES, $map, false );
    tsootc_get_group_aliases( true ); // reset static cache
    wp_send_json_success( array( 'alias' => $alias, 'group_key' => $group_key ) );
}
add_action( 'wp_ajax_tsootc_save_group_alias', 'tsootc_ajax_save_group_alias' );

/**
 * Updates an existing wp_options row (AJAX). Restricted to administrators; raw POST value is intentional for serialized or markup-heavy options.
 *
 * @since 1.0.0
 */
function tsootc_ajax_save_option_value() {
    nocache_headers();
    if ( ! tsootc_verify_ajax_nonce() || ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) ); return;
    }
    $name = tsootc_get_ajax_post_text( 'option_name' );
    if ( ! $name ) { wp_send_json_error( array( 'msg' => __( 'Empty name', 'tso-options-tables-cleaner' ) ) ); return; }

    if ( tsootc_option_modify_is_blocked( $name ) ) {
        wp_send_json_error(
            array(
                'msg' => __( 'This option cannot be edited here for security reasons.', 'tso-options-tables-cleaner' ),
            )
        );
        return;
    }
    $posted_value = tsootc_get_ajax_post_unslashed( 'option_value', null );
    $raw_value    = function_exists( 'tsootc_sanitize_stored_option_value_from_post' )
        ? tsootc_sanitize_stored_option_value_from_post( 'option_value', $posted_value )
        : '';

    $old_value = get_option( $name );
    update_option( $name, $raw_value ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
    wp_cache_delete( $name, 'options' );
    wp_cache_delete( 'alloptions', 'options' );

    wp_send_json_success( array(
        'msg'       => __( 'Saved successfully.', 'tso-options-tables-cleaner' ),
        'name'      => $name,
        'old_bytes' => strlen( maybe_serialize( $old_value ) ),
        'new_bytes' => strlen( maybe_serialize( $raw_value ) ),
    ) );
}
add_action( 'wp_ajax_tsootc_save_option_value', 'tsootc_ajax_save_option_value' );

function tsootc_ajax_clear_history() {
    nocache_headers();
    if ( ! tsootc_verify_ajax_nonce() || ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) );
        return;
    }
    tsootc_delete_stored_option_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY );
    if ( function_exists( 'tsootc_history_reset_plugin_index' ) ) {
        tsootc_history_reset_plugin_index();
    }
    if ( function_exists( 'tsootc_options_tab_invalidate_cache' ) ) {
        tsootc_options_tab_invalidate_cache();
    }
    wp_send_json_success( array( 'msg' => 'OK' ) );
}
add_action( 'wp_ajax_tsootc_clear_history', 'tsootc_ajax_clear_history' );

/**
 * Invalidate wp_options grouping cache after plugin/theme inventory changes.
 *
 * @return void
 */
function tsootc_options_tab_invalidate_after_inventory_change() {
    if ( ! function_exists( 'tsootc_options_tab_invalidate_cache' ) ) {
        return;
    }
    tsootc_options_tab_invalidate_cache();
    if ( function_exists( 'tsootc_get_options_tab_invalidation_sig' ) && function_exists( 'tsootc_options_tab_invalidation_sig_transient_key' ) ) {
        tsootc_set_stored_transient(
            tsootc_options_tab_invalidation_sig_transient_key(),
            tsootc_get_options_tab_invalidation_sig( true ),
            WEEK_IN_SECONDS
        );
    }
}
add_action( 'activated_plugin', 'tsootc_options_tab_invalidate_after_inventory_change', 99 );
add_action( 'deactivated_plugin', 'tsootc_options_tab_invalidate_after_inventory_change', 99 );
add_action( 'deleted_plugin', 'tsootc_options_tab_invalidate_after_inventory_change', 99 );
add_action( 'switch_theme', 'tsootc_options_tab_invalidate_after_inventory_change', 99 );
add_action( 'deleted_theme', 'tsootc_options_tab_invalidate_after_inventory_change', 99 );
