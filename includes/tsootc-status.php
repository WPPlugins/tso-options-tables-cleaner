<?php
/**
 * TSO Options & Tables Cleaner — Current status / health dashboard tab.
 *
 * @package TSO_Options_Tables_Cleaner
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Backup list summary for the status tab.
 *
 * Only complete database backups (type full_db: wp_options plus all tables) count as
 * "the" backup; single-table snapshots are ignored.
 *
 * @return array{count:int,latest_ts:int,age_days:int|null,old_snapshots:int,old_options_snapshots:int}
 */
function tsootc_status_get_backup_summary() {
	$backups  = array();
	$old_snapshots = 0;
	$old_options_snapshots = 0;
	$seen     = array();
	$scan_dirs = function_exists( 'tsootc_get_backup_search_dir_paths' )
		? tsootc_get_backup_search_dir_paths()
		: array();
	if ( function_exists( 'tsootc_ensure_backup_dir' ) ) {
		$scan_dirs[] = tsootc_ensure_backup_dir();
	}
	$scan_dirs = array_values( array_unique( array_filter( $scan_dirs ) ) );

	foreach ( $scan_dirs as $scan_dir ) {
		if ( ! is_dir( $scan_dir ) ) {
			continue;
		}
		foreach ( glob( trailingslashit( $scan_dir ) . '*.sql' ) ?: array() as $file ) {
			$base = basename( $file );
			if ( isset( $seen[ $base ] ) ) {
				continue;
			}
			$seen[ $base ] = true;
			$meta          = function_exists( 'tsootc_get_backup_file_metadata' ) ? tsootc_get_backup_file_metadata( $file ) : array();
			if ( isset( $meta['type'] ) && 'table_snapshot' === $meta['type'] ) {
				// Safety copies taken before deleting tables: count the ones older than 30 days.
				if ( (int) filemtime( $file ) < ( time() - ( 30 * DAY_IN_SECONDS ) ) ) {
					++$old_snapshots;
				}
				continue;
			}
			if ( isset( $meta['type'] ) && 'options_snapshot' === $meta['type'] ) {
				// Safety copies taken before deleting options: count the ones older than 30 days.
				if ( (int) filemtime( $file ) < ( time() - ( 30 * DAY_IN_SECONDS ) ) ) {
					++$old_options_snapshots;
				}
				continue;
			}
			if ( isset( $meta['type'] ) && 'full_db' !== $meta['type'] ) {
				continue;
			}
			$backups[] = (int) filemtime( $file );
		}
	}

	if ( empty( $backups ) ) {
		return array(
			'count'     => 0,
			'latest_ts' => 0,
			'age_days'  => null,
			'old_snapshots' => $old_snapshots,
			'old_options_snapshots' => $old_options_snapshots,
		);
	}

	rsort( $backups, SORT_NUMERIC );
	$latest = (int) $backups[0];

	return array(
		'count'     => count( $backups ),
		'latest_ts' => $latest,
		'age_days'  => (int) floor( max( 0, time() - $latest ) / DAY_IN_SECONDS ),
		'old_snapshots' => $old_snapshots,
			'old_options_snapshots' => $old_options_snapshots,
	);
}

/**
 * Size of every table in the current schema (name => bytes), biggest first.
 *
 * Read-only metadata query against information_schema — cheap regardless of
 * table row counts. Kept for five minutes and dropped after cleanup, optimize,
 * drop, or Refresh.
 *
 * @return array<string,int>
 */
function tsootc_status_get_db_table_sizes() {
	static $memo = null;
	if ( ! empty( $GLOBALS['tsootc_db_table_sizes_bust'] ) ) {
		$memo                                  = null;
		$GLOBALS['tsootc_db_table_sizes_bust'] = false;
	}
	if ( null !== $memo ) {
		return $memo;
	}
	if ( function_exists( 'tsootc_schema_meta_cache_get' ) ) {
		$cached = tsootc_schema_meta_cache_get( 'sizes' );
		if ( is_array( $cached ) ) {
			$memo = $cached;
			return $memo;
		}
	}
	global $wpdb;
	$rows = $wpdb->get_results( "SELECT TABLE_NAME AS table_name, (DATA_LENGTH + INDEX_LENGTH) AS table_bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- read-only metadata query, no user input
	$memo = array();
	if ( is_array( $rows ) && '' === (string) $wpdb->last_error ) {
		foreach ( $rows as $row ) {
			if ( ! empty( $row['table_name'] ) ) {
				$memo[ (string) $row['table_name'] ] = (int) round( (float) $row['table_bytes'] );
			}
		}
		arsort( $memo, SORT_NUMERIC );
		if ( function_exists( 'tsootc_schema_meta_cache_store' ) ) {
			tsootc_schema_meta_cache_store( 'sizes', $memo );
		}
	}
	return $memo;
}

/**
 * Total database size (all tables in the current schema), in bytes.
 *
 * @return int Bytes.
 */
function tsootc_status_get_db_total_size_bytes() {
	return (int) array_sum( tsootc_status_get_db_table_sizes() );
}

/**
 * The biggest tables of the database.
 *
 * @param int $limit Max rows.
 * @return array<int,array{name:string,bytes:int}>
 */
function tsootc_status_get_biggest_tables( $limit = 3 ) {
	$out = array();
	foreach ( array_slice( tsootc_status_get_db_table_sizes(), 0, max( 1, (int) $limit ), true ) as $name => $bytes ) {
		$out[] = array(
			'name'  => (string) $name,
			'bytes' => (int) $bytes,
		);
	}
	return $out;
}

/**
 * Number of autoloaded options (same autoload definition as the autoload KB figure).
 *
 * @return int
 */
function tsootc_status_get_autoload_count() {
	static $memo = null;
	if ( null !== $memo ) {
		return $memo;
	}
	global $wpdb;
	$memo = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE autoload NOT IN ('no','off','0','')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- read-only count, no user input
	return $memo;
}

/**
 * WordPress, PHP and database server versions.
 *
 * @return array{wp:string,php:string,db:string}
 */
function tsootc_status_get_versions() {
	global $wpdb;
	$db = is_object( $wpdb ) && method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : '';
	if ( '' !== $db && ! empty( $wpdb->is_mariadb ) ) {
		$db = 'MariaDB ' . $db;
	} elseif ( '' !== $db ) {
		$db = 'MySQL ' . $db;
	}
	return array(
		'wp'  => (string) get_bloginfo( 'version' ),
		'php' => PHP_VERSION,
		'db'  => $db,
	);
}

/**
 * Full cleanup stats for the status tab, cached for a few minutes.
 *
 * The status tab needs the complete set of counters (13 COUNT queries). The cache is
 * flushed by the «Refresh» link and after any verified plugin action, so figures never
 * look stale after a cleanup. The returned array carries _generated_at (timestamp).
 *
 * @param array $age_days Retention profile passed to tsootc_get_stats().
 * @return array<string,int|float>
 */
function tsootc_status_get_stats_cached( $age_days = array() ) {
	$sig    = md5( wp_json_encode( $age_days ) );
	$cached = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_STATUS_STATS );
	if ( is_array( $cached ) && isset( $cached['sig'], $cached['stats'], $cached['at'] ) && $cached['sig'] === $sig && is_array( $cached['stats'] ) ) {
		$stats                  = $cached['stats'];
		$stats['_generated_at'] = (int) $cached['at'];
		return $stats;
	}
	$stats = tsootc_get_stats( $age_days );
	$now   = time();
	tsootc_set_stored_transient_by_id(
		TSOOTC_STORED_TRANSIENT_STATUS_STATS,
		array(
			'sig'   => $sig,
			'stats' => $stats,
			'at'    => $now,
		),
		5 * MINUTE_IN_SECONDS
	);
	$stats['_generated_at'] = $now;
	return $stats;
}

/**
 * Handle the «Refresh figures» link of the status tab (nonce + capability, then redirect).
 *
 * @return void
 */
function tsootc_status_handle_refresh() {
	if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( 'tso-options-tables-cleaner' !== tsootc_get_admin_screen_query_arg( 'page', '', 'key' ) ) {
		return;
	}
	if ( ! tsootc_get_admin_screen_query_arg( TSOOTC_ADMIN_QUERY_STATUS_REFRESH, '', 'bool_flag' ) ) {
		return;
	}
	$nonce = (string) tsootc_get_admin_screen_query_arg( '_wpnonce', '', 'text' );
	if ( ! wp_verify_nonce( $nonce, TSOOTC_ADMIN_QUERY_STATUS_REFRESH ) ) {
		return;
	}
	tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_STATUS_STATS );
	if ( function_exists( 'tsootc_schema_meta_cache_flush' ) ) {
		tsootc_schema_meta_cache_flush();
	}
	wp_safe_redirect( remove_query_arg( array( TSOOTC_ADMIN_QUERY_STATUS_REFRESH, '_wpnonce' ) ) );
	exit;
}
add_action( 'admin_init', 'tsootc_status_handle_refresh', 15 );

/**
 * Whether a persistent external object cache (Redis, Memcached, APCu drop-in…)
 * is active. When it isn't, every request re-reads options/transients from the
 * DB instead of an in-memory cache.
 *
 * @return bool
 */
function tsootc_status_has_persistent_object_cache() {
	return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
}

/**
 * Finding keys that can be hidden (urgent items, «all clear» and the missing full backup recommendation cannot).
 *
 * @return string[]
 */
function tsootc_status_dismissible_finding_keys() {
	return array(
		'autoload_elevated',
		'expired_transients',
		'orphan_metadata',
		'options_uninstalled',
		'options_unknown',
		'options_cache_missing',
		'tables_unidentified',
		'tables_not_in_use',
		'fragmentation',
		'cron_overdue',
		'cron_orphans',
		'cron_disabled',
		'no_object_cache',
		'recent_delete_residue',
		'backup_stale',
		'backup_old_snapshots',
		'backup_old_options_snapshots',
	);
}

/**
 * Nonce action used by the «hide this notice» link of one finding.
 *
 * @param string $key     Finding key.
 * @param bool   $forever Whether the link hides the notice permanently.
 * @return string
 */
function tsootc_status_dismiss_nonce_action( $key, $forever = false ) {
	return TSOOTC_ADMIN_QUERY_DISMISS_FINDING . ( $forever ? '_forever_' : '_' ) . sanitize_key( (string) $key );
}

/**
 * Findings the admin has temporarily hidden (finding key => expiry timestamp).
 * Read-only: expired entries are ignored here and pruned when a new one is saved.
 *
 * @return array<string,int>
 */
function tsootc_status_get_dismissed_findings() {
	$raw = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_DISMISSED_FINDINGS, array() );
	if ( ! is_array( $raw ) ) {
		return array();
	}
	$now    = time();
	$active = array();
	foreach ( $raw as $key => $until ) {
		if ( (int) $until > $now ) {
			$active[ sanitize_key( (string) $key ) ] = (int) $until;
		}
	}
	return $active;
}

/**
 * Temporarily hide one status finding.
 *
 * @param string $key  Finding key (see tsootc_status_build_findings()).
 * @param int    $days    How many days to hide it for.
 * @param bool   $forever Hide it until the admin restores hidden notices.
 * @return void
 */
function tsootc_status_dismiss_finding( $key, $days = 7, $forever = false ) {
	$key = sanitize_key( (string) $key );
	if ( '' === $key || ! in_array( $key, tsootc_status_dismissible_finding_keys(), true ) ) {
		return;
	}
	$active         = tsootc_status_get_dismissed_findings();
	// 2147483647 = max 32-bit timestamp: «always» without overflowing on 32-bit PHP.
	$active[ $key ] = $forever ? 2147483647 : time() + ( max( 1, (int) $days ) * DAY_IN_SECONDS );
	tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_DISMISSED_FINDINGS, $active, false );
}

/**
 * Handle the "hide this finding" link from the status tab (admin-only, this
 * plugin's own screen). Verifies nonce + capability, then redirects to strip
 * the query args so a page refresh cannot re-trigger it.
 *
 * @return void
 */
function tsootc_status_handle_dismiss_finding() {
	if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( 'tso-options-tables-cleaner' !== tsootc_get_admin_screen_query_arg( 'page', '', 'key' ) ) {
		return;
	}
	$nonce = (string) tsootc_get_admin_screen_query_arg( '_wpnonce', '', 'text' );

	// Bring back every hidden notice.
	if ( tsootc_get_admin_screen_query_arg( TSOOTC_ADMIN_QUERY_RESTORE_FINDINGS, false, 'bool_flag' ) ) {
		if ( wp_verify_nonce( $nonce, TSOOTC_ADMIN_QUERY_RESTORE_FINDINGS ) ) {
			tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_DISMISSED_FINDINGS, array(), false );
			wp_safe_redirect( remove_query_arg( array( TSOOTC_ADMIN_QUERY_RESTORE_FINDINGS, '_wpnonce' ) ) );
			exit;
		}
		return;
	}

	$key = (string) tsootc_get_admin_screen_query_arg( TSOOTC_ADMIN_QUERY_DISMISS_FINDING, '', 'key' );
	if ( '' === $key || ! in_array( $key, tsootc_status_dismissible_finding_keys(), true ) ) {
		return;
	}
	$forever = (bool) tsootc_get_admin_screen_query_arg( TSOOTC_ADMIN_QUERY_DISMISS_FOREVER, false, 'bool_flag' );
	if ( ! wp_verify_nonce( $nonce, tsootc_status_dismiss_nonce_action( $key, $forever ) ) ) {
		return;
	}
	tsootc_status_dismiss_finding( $key, 7, $forever );
	wp_safe_redirect( remove_query_arg( array( TSOOTC_ADMIN_QUERY_DISMISS_FINDING, TSOOTC_ADMIN_QUERY_DISMISS_FOREVER, '_wpnonce' ) ) );
	exit;
}
add_action( 'admin_init', 'tsootc_status_handle_dismiss_finding', 15 );

/**
 * CRON summary for the status tab.
 *
 * @return array{active:int,paused:int,overdue:int,orphans:int,disabled:bool}
 */
function tsootc_status_get_cron_summary() {
	$events  = function_exists( 'tsootc_cron_collect_events' ) ? tsootc_cron_collect_events() : array();
	$paused  = function_exists( 'tsootc_cron_get_paused_events' ) ? tsootc_cron_get_paused_events() : array();
	$overdue = 0;
	$orphans = 0;
	foreach ( $events as $event ) {
		if ( ! empty( $event['is_overdue'] ) ) {
			++$overdue;
		}
		if ( empty( $event['has_callback'] ) ) {
			++$orphans;
		}
	}

	return array(
		'active'   => count( $events ),
		'paused'   => is_array( $paused ) ? count( $paused ) : 0,
		'overdue'  => $overdue,
		'orphans'  => $orphans,
		'disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
	);
}

/**
 * Extra tables summary (memoized per request).
 *
 * @return array{total:int,orphans:int,unidentified:int,not_in_use:int,free_kb:int}
 */
function tsootc_status_get_tables_summary() {
	static $memo = null;
	if ( null !== $memo ) {
		return $memo;
	}

	if ( ! function_exists( 'tsootc_get_orphan_tables' ) ) {
		$memo = array(
			'total'    => 0,
			'orphans'  => 0,
			'unidentified' => 0,
			'not_in_use'   => 0,
			'free_kb'  => 0,
		);
		return $memo;
	}

	if ( function_exists( 'tsootc_codescan_warm_cache' ) ) {
		tsootc_codescan_warm_cache();
	}

	$tables = tsootc_get_orphan_tables();
	// Counted apart from orphan candidates (those already have their own, stronger finding).
	$unidentified = 0;
	$not_in_use   = 0;
	foreach ( $tables as $row ) {
		if ( ! empty( $row['is_orphan_candidate'] ) ) {
			continue;
		}
		if ( '' === trim( (string) ( $row['plugin_name'] ?? '' ) ) ) {
			++$unidentified;
		}
		if ( isset( $row['usage_estimate']['key'] ) && 'not_in_use' === $row['usage_estimate']['key'] ) {
			++$not_in_use;
		}
	}
	$memo   = array(
		'total'    => count( $tables ),
		'orphans'  => count(
			array_filter(
				$tables,
				static function ( $row ) {
					return ! empty( $row['is_orphan_candidate'] );
				}
			)
		),
		'unidentified' => $unidentified,
		'not_in_use'   => $not_in_use,
		'free_kb'  => (int) array_sum( array_map( static function ( $row ) { return (int) ( $row['free_kb'] ?? 0 ); }, $tables ) ),
	);

	return $memo;
}

/**
 * wp_options inventory summary from cached payload.
 *
 * Single source of truth for «is the options inventory available»: only a payload that
 * carries non-empty tab_counts counts, so findings and cards never disagree.
 *
 * @param array|null $payload Options tab cache payload.
 * @return array{available:bool,n_total:int,n_uninstalled:int,n_inactive:int,n_unknown:int,from_cache:bool}
 */
function tsootc_status_get_wp_options_inventory( $payload ) {
	$empty = array(
		'available'     => false,
		'n_total'       => 0,
		'n_uninstalled' => 0,
		'n_inactive'    => 0,
		'n_unknown'     => 0,
		'from_cache'    => false,
	);
	if ( ! is_array( $payload ) || empty( $payload['tab_counts'] ) || ! is_array( $payload['tab_counts'] ) ) {
		return $empty;
	}
	$counts = $payload['tab_counts'];

	return array(
		'available'     => true,
		'n_total'       => isset( $payload['n_total'] ) ? (int) $payload['n_total'] : 0,
		'n_uninstalled' => isset( $counts['n_uninstalled'] ) ? (int) $counts['n_uninstalled'] : 0,
		'n_inactive'    => isset( $counts['n_inactive'] ) ? (int) $counts['n_inactive'] : 0,
		'n_unknown'     => isset( $counts['n_unknown'] ) ? (int) $counts['n_unknown'] : 0,
		'from_cache'    => ! empty( $payload['from_cache'] ),
	);
}

/**
 * wp_options orphan summary (subset of the inventory).
 *
 * @param array|null $payload Options tab cache payload.
 * @return array{available:bool,n_uninstalled:int,n_unknown:int,n_inactive:int}
 */
function tsootc_status_get_options_summary( $payload ) {
	$inv = tsootc_status_get_wp_options_inventory( $payload );

	return array(
		'available'     => $inv['available'],
		'n_uninstalled' => $inv['n_uninstalled'],
		'n_unknown'     => $inv['n_unknown'],
		'n_inactive'    => $inv['n_inactive'],
	);
}

/**
 * Diagnostic freshness metadata for the status tab.
 *
 * @param array|null $payload Options tab cache payload.
 * @return array{computed_at:int,options_cache:bool,options_cache_note:string}
 */
function tsootc_status_get_diagnostic_meta( $payload ) {
	$cache_ok  = is_array( $payload ) && ! empty( $payload['from_cache'] );
	$miss_note = '';
	if ( ! $cache_ok && function_exists( 'tsootc_options_tab_get_cache_miss_reason' ) ) {
		$reason = (string) tsootc_options_tab_get_cache_miss_reason();
		if ( 'missing' === $reason ) {
			$miss_note = 'missing';
		} elseif ( 'invalid' === $reason ) {
			$miss_note = 'invalid';
		} elseif ( '' !== $reason ) {
			$miss_note = 'stale';
		}
	}

	return array(
		'computed_at'        => time(),
		'options_cache'      => $cache_ok,
		'options_cache_note' => $miss_note,
	);
}

/**
 * Top autoloaded options by size (KB).
 *
 * @param int        $limit   Max rows.
 * @param array|null $payload Optional options tab cache payload.
 * @return array<int,array{name:string,kb:float}>
 */
function tsootc_status_get_autoload_top_items( $limit = 3, $payload = null ) {
	$limit = max( 1, min( 10, (int) $limit ) );
	$items = array();

	if ( is_array( $payload ) && ! empty( $payload['autoload_panel']['groups'] ) && is_array( $payload['autoload_panel']['groups'] ) ) {
		foreach ( $payload['autoload_panel']['groups'] as $group_data ) {
			if ( empty( $group_data['items'] ) || ! is_array( $group_data['items'] ) ) {
				continue;
			}
			foreach ( $group_data['items'] as $item ) {
				if ( empty( $item['name'] ) ) {
					continue;
				}
				$items[] = array(
					'name' => (string) $item['name'],
					'kb'   => isset( $item['kb'] ) ? (float) $item['kb'] : 0.0,
				);
			}
		}
	} elseif ( function_exists( 'tsootc_get_autoload_top' ) ) {
		$rows = tsootc_get_autoload_top( max( $limit, 10 ) );
		foreach ( (array) $rows as $row ) {
			if ( empty( $row->option_name ) ) {
				continue;
			}
			$items[] = array(
				'name' => (string) $row->option_name,
				'kb'   => round( (int) ( $row->mida ?? 0 ) / 1024, 1 ),
			);
		}
	}

	usort(
		$items,
		static function ( $a, $b ) {
			return $b['kb'] <=> $a['kb'];
		}
	);

	$seen = array();
	$uniq = array();
	foreach ( $items as $item ) {
		$key = strtolower( (string) $item['name'] );
		if ( isset( $seen[ $key ] ) ) {
			continue;
		}
		$seen[ $key ] = true;
		$uniq[]       = $item;
		if ( count( $uniq ) >= $limit ) {
			break;
		}
	}

	return $uniq;
}

/**
 * Last automatic cleanup run summary.
 *
 * @return array{last_run:int,results:array<int,string>}
 */
function tsootc_status_get_autoclean_last_summary() {
	$last_run = (int) tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_AUTO_CLEAN_LAST_RUN, 0 );
	$results  = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_AUTO_CLEAN_LAST_RESULTS, array() );

	return array(
		'last_run' => $last_run,
		'results'  => is_array( $results ) ? array_values( array_map( 'strval', $results ) ) : array(),
	);
}

/**
 * Whether an automatic-cleanup result line reports something that was removed or changed.
 *
 * Lines from the cleanup messages start with the count. A leading 0 means that action ran and touched nothing.
 *
 * @param string $line Stored result sentence.
 * @return bool
 */
function tsootc_status_autoclean_result_changed( $line ) {
	$line = trim( (string) $line );
	if ( '' === $line ) {
		return false;
	}
	if ( preg_match( '/^\d+/', $line, $match ) ) {
		return (int) $match[0] > 0;
	}
	return true;
}

/**
 * Plain-text detail line for a history row.
 *
 * @param string $lang UI language.
 * @param array  $ev   History event.
 * @return string
 */
function tsootc_status_history_detail_summary( $lang, array $ev ) {
	$detail = function_exists( 'tsootc_history_enrich_detail_for_display' )
		? tsootc_history_enrich_detail_for_display( $ev )
		: ( isset( $ev['detail'] ) && is_array( $ev['detail'] ) ? $ev['detail'] : array() );
	$parts  = array();

	if ( ! empty( $detail['version'] ) ) {
		$parts[] = 'v' . (string) $detail['version'];
	}
	if ( isset( $detail['option_keys_total'] ) && (int) $detail['option_keys_total'] > 0 ) {
		$parts[] = sprintf( /* translators: %s: number of items */ _n( '%s new option', '%s new options', (int) (int) $detail['option_keys_total'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) (int) $detail['option_keys_total'] ) );
	}
	if ( isset( $detail['tables_total'] ) && (int) $detail['tables_total'] > 0 ) {
		$parts[] = sprintf( /* translators: %s: number of items */ _n( '%s new table', '%s new tables', (int) (int) $detail['tables_total'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) (int) $detail['tables_total'] ) );
	}
	if ( ! empty( $detail['replaces_folder'] ) ) {
		$parts[] = __( 'replaces', 'tso-options-tables-cleaner' ) . ' ' . (string) $detail['replaces_folder'];
	}

	return implode( ' · ', array_filter( $parts ) );
}

/**
 * Recent plugin/theme lifecycle events for the status dashboard.
 *
 * @param int $limit Max rows.
 * @return array<int,array{ts:int,type:string,action:string,name:string,detail:array}>
 */
function tsootc_status_get_recent_history( $limit = 5 ) {
	$limit = max( 1, min( 10, (int) $limit ) );
	$log   = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY, array() );
	if ( ! is_array( $log ) || empty( $log ) ) {
		return array();
	}

	$allowed_actions = array( 'installed', 'deleted', 'activated', 'deactivated', 'updated', 'keys_mapped', 'tables_mapped' );
	$rows            = array();
	foreach ( $log as $ev ) {
		if ( ! is_array( $ev ) ) {
			continue;
		}
		$action = sanitize_key( (string) ( $ev['action'] ?? '' ) );
		if ( ! in_array( $action, $allowed_actions, true ) ) {
			continue;
		}
		$rows[] = array(
			'ts'     => (int) ( $ev['ts'] ?? 0 ),
			'type'   => sanitize_key( (string) ( $ev['type'] ?? 'plugin' ) ),
			'action' => $action,
			'name'   => sanitize_text_field( (string) ( $ev['name'] ?? '' ) ),
			'detail' => isset( $ev['detail'] ) && is_array( $ev['detail'] ) ? $ev['detail'] : array(),
		);
	}

	usort(
		$rows,
		static function ( $a, $b ) {
			return (int) $b['ts'] <=> (int) $a['ts'];
		}
	);

	return array_slice( $rows, 0, $limit );
}

/**
 * Most recent «deleted» lifecycle event inside a time window (searches the whole log,
 * not only the latest few rows shown in «Recent changes»).
 *
 * @param int $days Look-back window in days.
 * @return array{ts:int,type:string,action:string,name:string,detail:array}|null
 */
function tsootc_status_get_latest_deleted_event( $days = 14 ) {
	$log = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_PLUGIN_HISTORY, array() );
	if ( ! is_array( $log ) || empty( $log ) ) {
		return null;
	}
	$since = time() - ( max( 1, (int) $days ) * DAY_IN_SECONDS );
	$best  = null;
	foreach ( $log as $ev ) {
		if ( ! is_array( $ev ) || 'deleted' !== sanitize_key( (string) ( $ev['action'] ?? '' ) ) ) {
			continue;
		}
		$ts = (int) ( $ev['ts'] ?? 0 );
		if ( $ts < $since || ( null !== $best && $ts <= $best['ts'] ) ) {
			continue;
		}
		$best = array(
			'ts'     => $ts,
			'type'   => sanitize_key( (string) ( $ev['type'] ?? 'plugin' ) ),
			'action' => 'deleted',
			'name'   => sanitize_text_field( (string) ( $ev['name'] ?? '' ) ),
			'detail' => isset( $ev['detail'] ) && is_array( $ev['detail'] ) ? $ev['detail'] : array(),
		);
	}
	return $best;
}

/**
 * Localized history action label for the status tab.
 *
 * @param string $lang   UI language.
 * @param string $action Event action key.
 * @return string
 */
function tsootc_status_history_action_label( $lang, $action ) {
	$labels = array(
		'installed'     => __( 'Installed', 'tso-options-tables-cleaner' ),
		'deleted'       => __( 'Deleted', 'tso-options-tables-cleaner' ),
		'activated'     => __( 'Activated', 'tso-options-tables-cleaner' ),
		'deactivated'   => __( 'Deactivated', 'tso-options-tables-cleaner' ),
		'updated'       => _x( 'Updated', 'History event: plugin updated', 'tso-options-tables-cleaner' ),
		'keys_mapped'   => __( 'Options mapped', 'tso-options-tables-cleaner' ),
		'tables_mapped' => __( 'Tables mapped', 'tso-options-tables-cleaner' ),
	);
	return isset( $labels[ $action ] ) ? (string) $labels[ $action ] : (string) $action;
}

/**
 * Localized component type label for history rows.
 *
 * @param string $lang UI language.
 * @param string $type plugin|theme.
 * @return string
 */
function tsootc_status_history_type_label( $lang, $type ) {
	return 'theme' === $type
		? __( 'Theme', 'tso-options-tables-cleaner' )
		: __( 'Plugin', 'tso-options-tables-cleaner' );
}

/**
 * Badge class + icon for a history action (status / history tables).
 *
 * @param string $action Event action key.
 * @return array{class:string,icon:string}
 */
function tsootc_status_history_action_badge_meta( $action ) {
	$map = array(
		'activated'     => array( 'class' => 'tso-hist-act-activated', 'icon' => '✅' ),
		'deactivated'   => array( 'class' => 'tso-hist-act-deactivated', 'icon' => '⚠️' ),
		'installed'     => array( 'class' => 'tso-hist-act-installed', 'icon' => '📥' ),
		'updated'       => array( 'class' => 'tso-hist-act-updated', 'icon' => '🔄' ),
		'deleted'       => array( 'class' => 'tso-hist-act-deleted', 'icon' => '🗑️' ),
		'keys_mapped'   => array( 'class' => 'tso-hist-act-keys_mapped', 'icon' => '🔑' ),
		'tables_mapped' => array( 'class' => 'tso-hist-act-tables_mapped', 'icon' => '📊' ),
	);
	$action = sanitize_key( (string) $action );
	return isset( $map[ $action ] ) ? $map[ $action ] : array( 'class' => 'tso-hist-act-default', 'icon' => '•' );
}

/**
 * Render recent plugin/theme history rows as a compact admin table.
 *
 * @param string $lang   UI language.
 * @param array  $events History events from tsootc_status_get_recent_history().
 * @return void
 */
function tsootc_status_render_recent_history_table( $lang, array $events ) {
	if ( empty( $events ) ) {
		return;
	}

	$th_dt   = __( 'Date and time', 'tso-options-tables-cleaner' );
	$th_type = __( 'Type', 'tso-options-tables-cleaner' );
	$th_name = __( 'Name', 'tso-options-tables-cleaner' );
	$th_act  = __( 'Action', 'tso-options-tables-cleaner' );
	$th_det  = __( 'Details', 'tso-options-tables-cleaner' );

	echo '<div class="tso-table-scroll tso-stack-on-mobile tso-status-recent-table-wrap">';
	echo '<table class="tso-hist-table tso-status-recent-table">';
	echo '<thead><tr class="tso-hist-thead-row">';
	echo '<th class="tso-hist-th tso-th-left tso-hist-th--nowrap" scope="col">' . esc_html( $th_dt ) . '</th>';
	echo '<th class="tso-hist-th tso-th-center" scope="col">' . esc_html( $th_type ) . '</th>';
	echo '<th class="tso-hist-th tso-th-left" scope="col">' . esc_html( $th_name ) . '</th>';
	echo '<th class="tso-hist-th tso-th-center" scope="col">' . esc_html( $th_act ) . '</th>';
	echo '<th class="tso-hist-th tso-th-left" scope="col">' . esc_html( $th_det ) . '</th>';
	echo '</tr></thead><tbody>';

	$idx = 0;
	foreach ( $events as $ev ) {
		if ( ! is_array( $ev ) ) {
			continue;
		}
		$action       = sanitize_key( (string) ( $ev['action'] ?? '' ) );
		$type         = sanitize_key( (string) ( $ev['type'] ?? 'plugin' ) );
		$when         = ! empty( $ev['ts'] )
			? wp_date( get_option( 'date_format' ) . ' H:i', (int) $ev['ts'] )
			: '—';
		$type_label   = tsootc_status_history_type_label( $lang, $type );
		$action_label = tsootc_status_history_action_label( $lang, $action );
		$badge        = tsootc_status_history_action_badge_meta( $action );
		$name         = (string) ( $ev['name'] ?? '' );
		$detail       = tsootc_status_history_detail_summary( $lang, $ev );
		$row_class    = $idx % 2 === 0 ? 'tso-hist-row--even' : 'tso-hist-row--odd';

		echo '<tr class="tso-hist-row ' . esc_attr( $row_class ) . ' tso-status-recent-row tso-status-recent-row--' . esc_attr( $action ) . '">';
		echo '<td class="tso-hist-td tso-hist-td--dt" data-label="' . esc_attr( $th_dt ) . '">' . esc_html( $when ) . '</td>';
		echo '<td class="tso-hist-td tso-hist-td--type" data-label="' . esc_attr( $th_type ) . '">' . esc_html( $type_label ) . '</td>';
		echo '<td class="tso-hist-td tso-hist-td--name" data-label="' . esc_attr( $th_name ) . '">' . esc_html( $name ) . '</td>';
		echo '<td class="tso-hist-td tso-hist-td--act" data-label="' . esc_attr( $th_act ) . '">';
		echo '<span class="tso-hist-act-badge ' . esc_attr( (string) $badge['class'] ) . '">'
			. esc_html( (string) $badge['icon'] . ' ' . $action_label ) . '</span>';
		echo '</td>';
		echo '<td class="tso-hist-td tso-hist-td--det" data-label="' . esc_attr( $th_det ) . '">';
		if ( '' !== $detail ) {
			echo esc_html( $detail );
		} else {
			echo '<span class="tso-auto-off-text">—</span>';
		}
		echo '</td>';
		echo '</tr>';
		++$idx;
	}

	echo '</tbody></table>';
	echo '</div>';
}

/**
 * Build automatic cleanup suggestion from current metrics.
 *
 * @param string $lang UI language.
 * @param array  $stats Cleanup stats.
 * @param array  $frag  Fragmentation snapshot.
 * @param array  $auto_cfg Auto-clean settings.
 * @return array<string,mixed>
 */
function tsootc_status_build_autoclean_suggestion( $lang, array $stats, array $frag, array $auto_cfg ) {
	$next_ts = wp_next_scheduled( 'tsootc_auto_clean_cron_hook' );
	if ( ! empty( $auto_cfg['enabled'] ) ) {
		return array(
			'mode'     => 'active',
			'interval' => isset( $auto_cfg['interval'] ) ? (string) $auto_cfg['interval'] : 'weekly',
			'actions'  => isset( $auto_cfg['actions'] ) && is_array( $auto_cfg['actions'] ) ? $auto_cfg['actions'] : array(),
			'next_ts'  => $next_ts ? (int) $next_ts : 0,
		);
	}

	$action_keys = array();
	if ( (int) ( $stats['expired_transients'] ?? 0 ) > 0 ) {
		$action_keys[] = 'expired_transients';
	}
	if ( (int) ( $stats['spam_comments'] ?? 0 ) > 0 ) {
		$action_keys[] = 'spam_comments';
	}
	$orphan_meta = (int) ( $stats['orphan_postmeta'] ?? 0 )
		+ (int) ( $stats['orphan_commentmeta'] ?? 0 )
		+ (int) ( $stats['orphan_usermeta'] ?? 0 )
		+ (int) ( $stats['orphan_termmeta'] ?? 0 );
	if ( $orphan_meta > 0 ) {
		$action_keys[] = 'orphan_postmeta';
	}
	if ( (int) ( $stats['revisions'] ?? 0 ) > 100 ) {
		$action_keys[] = 'revisions_older_than_days';
	}
	if ( (int) ( $stats['trashed_posts'] ?? 0 ) > 0 ) {
		$action_keys[] = 'trashed_posts_older_than_days';
	}
	if ( (int) ( $frag['free_kb'] ?? 0 ) > 1024 ) {
		$action_keys[] = 'optimize_fragmented_tables';
	}
	if ( empty( $action_keys ) ) {
		$action_keys[] = 'expired_transients';
	}
	$action_keys = array_values( array_unique( $action_keys ) );

	$interval = 'weekly';
	if ( (int) ( $stats['expired_transients'] ?? 0 ) > 200 || $orphan_meta > 500 ) {
		$interval = 'daily';
	} elseif (
		0 === (int) ( $stats['expired_transients'] ?? 0 )
		&& 0 === $orphan_meta
		&& (int) ( $stats['spam_comments'] ?? 0 ) === 0
		&& (int) ( $frag['free_kb'] ?? 0 ) <= 256
	) {
		$interval = 'monthly';
	}

	$interval_labels = array(
		'daily'   => __( 'daily', 'tso-options-tables-cleaner' ),
		'weekly'  => __( 'weekly', 'tso-options-tables-cleaner' ),
		'monthly' => __( 'monthly', 'tso-options-tables-cleaner' ),
	);

	return array(
		'mode'           => 'suggest',
		'interval'       => $interval,
		'interval_label' => isset( $interval_labels[ $interval ] ) ? $interval_labels[ $interval ] : $interval_labels['weekly'],
		'actions'        => $action_keys,
		'next_ts'        => 0,
	);
}

/**
 * Resolve cleanup action titles for display.
 *
 * @param array $stats Stats for definitions.
 * @param array $action_keys Action keys.
 * @return string[]
 */
function tsootc_status_autoclean_action_titles( array $stats, array $action_keys ) {
	if ( ! function_exists( 'tsootc_get_cleanup_action_definitions' ) ) {
		return $action_keys;
	}
	$definitions = tsootc_get_cleanup_action_definitions( $stats );
	$titles      = array();
	foreach ( $action_keys as $key ) {
		if ( isset( $definitions[ $key ]['title'] ) ) {
			$titles[] = (string) $definitions[ $key ]['title'];
		}
	}
	return $titles;
}

/**
 * Build prioritized findings for the status dashboard.
 *
 * @param string               $lang UI language code.
 * @param array                $stats Cleanup stats from tsootc_get_stats().
 * @param array                $tables Tables summary.
 * @param array                $options Options summary.
 * @param array                $cron Cron summary.
 * @param array                $backup Backup summary.
 * @param array                $frag Fragmentation snapshot.
 * @param string               $base_url Admin page base URL.
 * @param array|null           $latest_history Most recent «deleted» event within 14 days (from
 *                                              tsootc_status_get_latest_deleted_event()), or null.
 * @return array<int,array{key:string,severity:string,message:string,action_label:string,action_url:string}>
 */
function tsootc_status_build_findings( $lang, array $stats, array $tables, array $options, array $cron, array $backup, array $frag, $base_url, $latest_history = null ) {
	$findings = array();
	$tab_url  = static function ( $tab ) use ( $base_url ) {
		return $base_url . '&tab=' . rawurlencode( (string) $tab );
	};

	$autoload_kb = isset( $stats['autoload_kb'] ) ? (float) $stats['autoload_kb'] : 0.0;
	if ( $autoload_kb > 1024 ) {
		$findings[] = array(
			'key'           => 'autoload_high',
			'severity'      => 'critical',
			'message'       => sprintf( /* translators: %s: text */ __( 'Autoload is very high (%s KB) — it may slow every page load.', 'tso-options-tables-cleaner' ), number_format_i18n( $autoload_kb ) ),
			'action_label'  => __( 'Review wp_options', 'tso-options-tables-cleaner' ),
			'action_url'    => $tab_url( 'options' ),
		);
	} elseif ( $autoload_kb > 512 ) {
		$findings[] = array(
			'key'           => 'autoload_elevated',
			'severity'      => 'warning',
			'message'       => sprintf( /* translators: %s: text */ __( 'Autoload is elevated (%s KB) — review large or unnecessary autoloaded options.', 'tso-options-tables-cleaner' ), number_format_i18n( $autoload_kb ) ),
			'action_label'  => __( 'Review wp_options', 'tso-options-tables-cleaner' ),
			'action_url'    => $tab_url( 'options' ),
		);
	}

	$expired = isset( $stats['expired_transients'] ) ? (int) $stats['expired_transients'] : 0;
	if ( $expired > 0 ) {
		$findings[] = array(
			'key'           => 'expired_transients',
			'severity'      => 'warning',
			'message'       => sprintf( /* translators: %s: number of items */ _n( '%s expired transient is using space in wp_options.', '%s expired transients are using space in wp_options.', (int) $expired, 'tso-options-tables-cleaner' ), number_format_i18n( (int) $expired ) ),
			'action_label'  => __( 'Clean transients', 'tso-options-tables-cleaner' ),
			'action_url'    => $tab_url( 'cleanup' ),
		);
	}

	$orphan_meta = (int) ( $stats['orphan_postmeta'] ?? 0 )
		+ (int) ( $stats['orphan_commentmeta'] ?? 0 )
		+ (int) ( $stats['orphan_usermeta'] ?? 0 )
		+ (int) ( $stats['orphan_termmeta'] ?? 0 );
	if ( $orphan_meta > 0 ) {
		$findings[] = array(
			'key'           => 'orphan_metadata',
			'severity'      => 'warning',
			'message'       => sprintf( /* translators: %s: number of items */ _n( '%s orphan metadata row detected.', '%s orphan metadata rows detected.', (int) $orphan_meta, 'tso-options-tables-cleaner' ), number_format_i18n( (int) $orphan_meta ) ),
			'action_label'  => __( 'General cleanup', 'tso-options-tables-cleaner' ),
			'action_url'    => $tab_url( 'cleanup' ),
		);
	}

	if ( $options['available'] ) {
		if ( $options['n_uninstalled'] > 0 ) {
			$findings[] = array(
				'key'           => 'options_uninstalled',
				'severity'      => 'warning',
				'message'       => sprintf( /* translators: %s: number of items */ _n( '%s option from an uninstalled plugin remains in wp_options.', '%s options from uninstalled plugins remain in wp_options.', (int) $options['n_uninstalled'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) $options['n_uninstalled'] ) ),
				'action_label'  => __( 'Review options', 'tso-options-tables-cleaner' ),
				'action_url'    => $tab_url( 'options' ),
			);
		}
		if ( $options['n_unknown'] > 0 ) {
			$findings[] = array(
				'key'           => 'options_unknown',
				'severity'      => 'warning',
				'message'       => sprintf( /* translators: %s: number of items */ _n( '%s option has no plugin detected — manual review recommended.', '%s options have no plugin detected — manual review recommended.', (int) $options['n_unknown'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) $options['n_unknown'] ) ),
				'action_label'  => __( 'Review options', 'tso-options-tables-cleaner' ),
				'action_url'    => $tab_url( 'options' ),
			);
		}
	} else {
		$findings[] = array(
			'key'           => 'options_cache_missing',
			'severity'      => 'info',
			'message'       => __( 'The wp_options key detection has not been run yet — refresh it to complete the diagnosis.', 'tso-options-tables-cleaner' ),
			'action_label'  => __( 'Refresh detection', 'tso-options-tables-cleaner' ),
			// Forces a rebuild instead of just opening the tab, so this is a real one-click refresh.
			'action_url'    => $tab_url( 'options' ) . '&' . TSOOTC_ADMIN_QUERY_REFRESH . '=1',
		);
	}

	if ( $tables['orphans'] > 0 ) {
		$findings[] = array(
			'key'           => 'tables_orphans',
			'severity'      => 'critical',
			'message'       => sprintf( /* translators: %s: number of items */ _n( '%s plugin-created table looks like a leftover from a removed plugin.', '%s plugin-created tables look like leftovers from removed plugins.', (int) $tables['orphans'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) $tables['orphans'] ) ),
			'action_label'  => __( 'Review tables', 'tso-options-tables-cleaner' ),
			'action_url'    => $tab_url( 'tables' ),
		);
	}

	if ( ! empty( $tables['unidentified'] ) ) {
		$findings[] = array(
			'key'          => 'tables_unidentified',
			'severity'     => 'info',
			'message'      => sprintf( /* translators: %s: number of items */ _n( '%s extra table has no plugin identified — review it before deleting anything.', '%s extra tables have no plugin identified — review them before deleting anything.', (int) $tables['unidentified'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) $tables['unidentified'] ) ),
			'action_label' => __( 'View tables', 'tso-options-tables-cleaner' ),
			'action_url'   => $tab_url( 'tables' ),
		);
	}

	if ( ! empty( $tables['not_in_use'] ) ) {
		$findings[] = array(
			'key'          => 'tables_not_in_use',
			'severity'     => 'info',
			'message'      => sprintf( /* translators: %s: number of items */ _n( '%s extra table shows no sign of being in use.', '%s extra tables show no sign of being in use.', (int) $tables['not_in_use'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) $tables['not_in_use'] ) ),
			'action_label' => __( 'View tables', 'tso-options-tables-cleaner' ),
			'action_url'   => $tab_url( 'tables' ),
		);
	}

	$free_kb = isset( $frag['free_kb'] ) ? (int) $frag['free_kb'] : 0;
	if ( $free_kb > 1024 ) {
		$findings[] = array(
			'key'           => 'fragmentation',
			'severity'      => 'warning',
			'message'       => sprintf( /* translators: %s: text */ __( 'Approx. %s KB of estimated fragmentation on prefixed tables.', 'tso-options-tables-cleaner' ), number_format_i18n( $free_kb ) ),
			'action_label'  => __( 'Optimize tables', 'tso-options-tables-cleaner' ),
			'action_url'    => $tab_url( 'cleanup' ),
		);
	}

	if ( $cron['overdue'] > 0 ) {
		$findings[] = array(
			'key'           => 'cron_overdue',
			'severity'      => 'warning',
			'message'       => sprintf( /* translators: %s: number of items */ _n( '%s overdue CRON event.', '%s overdue CRON events.', (int) $cron['overdue'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) $cron['overdue'] ) ),
			'action_label'  => __( 'Review CRON', 'tso-options-tables-cleaner' ),
			'action_url'    => $tab_url( 'cron' ) . '&cron_sched=overdue',
		);
	}

	if ( ! empty( $cron['orphans'] ) ) {
		$findings[] = array(
			'key'           => 'cron_orphans',
			'severity'      => 'warning',
			'message'       => sprintf( /* translators: %s: number of items */ _n( '%s CRON event has no registered callback (possibly orphaned).', '%s CRON events have no registered callback (possibly orphaned).', (int) (int) $cron['orphans'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) (int) $cron['orphans'] ) ),
			'action_label'  => __( 'Show without callback', 'tso-options-tables-cleaner' ),
			'action_url'    => $tab_url( 'cron' ) . '&cron_sched=nocallback',
		);
	}

	if ( ! empty( $cron['disabled'] ) ) {
		$findings[] = array(
			'key'           => 'cron_disabled',
			'severity'      => 'info',
			'message'       => __( 'DISABLE_WP_CRON is enabled — a server cron should run scheduled tasks.', 'tso-options-tables-cleaner' ),
			'action_label'  => __( 'View CRON', 'tso-options-tables-cleaner' ),
			'action_url'    => $tab_url( 'cron' ),
		);
	}

	if ( ! tsootc_status_has_persistent_object_cache() ) {
		$findings[] = array(
			'key'           => 'no_object_cache',
			'severity'      => 'info',
			'message'       => __( 'No persistent object cache detected (Redis, Memcached…) — every request re-reads wp_options from the database.', 'tso-options-tables-cleaner' ),
			'action_label'  => '',
			'action_url'    => '',
		);
	}

	if ( ! empty( $latest_history['action'] ) && 'deleted' === $latest_history['action'] ) {
		$deleted_ts = (int) ( $latest_history['ts'] ?? 0 );
		$has_table_residue  = $tables['orphans'] > 0;
		$has_option_residue = $options['available'] && $options['n_uninstalled'] > 0;
		// Skip if there is nothing actionable: recent deletes already appear under «Recent changes».
		if ( $deleted_ts > ( time() - ( 14 * DAY_IN_SECONDS ) ) && ( $has_table_residue || $has_option_residue ) ) {
			$deleted_name = (string) ( $latest_history['name'] ?? '' );
			$residue_bits = array();
			if ( $has_table_residue ) {
				$residue_bits[] = sprintf( /* translators: %s: number of items */ _n( '%s suspect table', '%s suspect tables', (int) $tables['orphans'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) $tables['orphans'] ) );
			}
			if ( $has_option_residue ) {
				$residue_bits[] = sprintf( /* translators: %s: number of items */ _n( '%s orphan option', '%s orphan options', (int) $options['n_uninstalled'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) $options['n_uninstalled'] ) );
			}
			$residue_tail = ' (' . implode( ', ', $residue_bits ) . ').';
			$go_tables    = $has_table_residue;
			$findings[]   = array(
				'key'          => 'recent_delete_residue',
				'severity'     => 'warning',
				'message'      => sprintf( /* translators: 1: text, 2: text */ __( 'You recently uninstalled «%1$s»: check for leftovers. Site-wide totals%2$s', 'tso-options-tables-cleaner' ), $deleted_name, $residue_tail ),
				'action_label' => $go_tables
					? __( 'Review tables', 'tso-options-tables-cleaner' )
					: __( 'Review options', 'tso-options-tables-cleaner' ),
				'action_url'   => $go_tables ? $tab_url( 'tables' ) : $tab_url( 'options' ),
			);
		}
	}

	if ( 0 === (int) $backup['count'] ) {
		$findings[] = array(
			'key'           => 'backup_missing',
			'severity'      => 'warning',
			'message'       => __( 'Recommended: create a full database backup (includes wp_options and all extra tables) before cleaning. Single-table backups do not replace it.', 'tso-options-tables-cleaner' ),
			'action_label'  => __( 'Create full backup now', 'tso-options-tables-cleaner' ),
			'action_url'    => $tab_url( 'backup' ),
		);
	} else {
		$backup_date = wp_date( get_option( 'date_format' ) . ' H:i', (int) $backup['latest_ts'] );
		if ( null !== $backup['age_days'] && $backup['age_days'] > 7 ) {
			$findings[] = array(
				'key'          => 'backup_stale',
				'severity'     => 'warning',
				'message'      => sprintf( /* translators: 1: days since the last full backup, 2: date of the last full backup */ _n( 'Latest full backup was on %2$s (%1$s day ago) — download it or create a new one.', 'Latest full backup was on %2$s (%1$s days ago) — download it or create a new one.', (int) $backup['age_days'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) $backup['age_days'] ), $backup_date ),
				'action_label' => __( 'Manage backups', 'tso-options-tables-cleaner' ),
				'action_url'   => $tab_url( 'backup' ),
			);
		} else {
			$findings[] = array(
				'key'          => 'backup_last',
				'severity'     => 'info',
				'message'      => sprintf( /* translators: %s: date of the last full backup */ __( 'Latest full backup was on %s.', 'tso-options-tables-cleaner' ), $backup_date ),
				'action_label' => __( 'Manage backups', 'tso-options-tables-cleaner' ),
				'action_url'   => $tab_url( 'backup' ),
			);
		}
	}

	if ( ! empty( $backup['old_snapshots'] ) ) {
		$findings[] = array(
			'key'          => 'backup_old_snapshots',
			'severity'     => 'info',
			'message'      => sprintf( /* translators: %s: number of items */ _n( 'You keep %s backup of deleted tables that is more than 30 days old — you may be able to delete it.', 'You keep %s backups of deleted tables that are more than 30 days old — you may be able to delete them.', (int) $backup['old_snapshots'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) $backup['old_snapshots'] ) ),
			'action_label' => __( 'Manage backups', 'tso-options-tables-cleaner' ),
			'action_url'   => $tab_url( 'backup' ),
		);
	}

	if ( ! empty( $backup['old_options_snapshots'] ) ) {
		$findings[] = array(
			'key'          => 'backup_old_options_snapshots',
			'severity'     => 'info',
			'message'      => sprintf( /* translators: %s: number of items */ _n( 'You keep %s backup of deleted options that is more than 30 days old — you may be able to delete it.', 'You keep %s backups of deleted options that are more than 30 days old — you may be able to delete them.', (int) $backup['old_options_snapshots'], 'tso-options-tables-cleaner' ), number_format_i18n( (int) $backup['old_options_snapshots'] ) ),
			'action_label' => __( 'Manage backups', 'tso-options-tables-cleaner' ),
			'action_url'   => $tab_url( 'backup' ),
		);
	}

	// Apply user-hidden findings before deciding whether the list is "empty" —
	// dismissing everything should fall back to the "all clear" message below.
	$dismissed = tsootc_status_get_dismissed_findings();
	if ( ! empty( $dismissed ) ) {
		$findings = array_values(
			array_filter(
				$findings,
				static function ( $finding ) use ( $dismissed ) {
					$key = isset( $finding['key'] ) ? (string) $finding['key'] : '';
					return '' === $key || ! isset( $dismissed[ $key ] );
				}
			)
		);
	}

	if ( empty( $findings ) ) {
		$findings[] = array(
			'key'           => 'all_clear',
			'severity'      => 'ok',
			'message'       => __( 'No relevant issues were detected with the current thresholds.', 'tso-options-tables-cleaner' ),
			'action_label'  => __( 'General cleanup', 'tso-options-tables-cleaner' ),
			'action_url'    => $tab_url( 'cleanup' ),
		);
	}

	usort(
		$findings,
		static function ( $a, $b ) {
			$rank = array(
				'critical' => 0,
				'warning'  => 1,
				'info'     => 2,
				'ok'       => 3,
			);
			$ra = isset( $rank[ $a['severity'] ] ) ? $rank[ $a['severity'] ] : 9;
			$rb = isset( $rank[ $b['severity'] ] ) ? $rank[ $b['severity'] ] : 9;
			return $ra <=> $rb;
		}
	);

	return $findings;
}

/**
 * Overall health key from findings.
 *
 * @param array<int,array{severity:string}> $findings Findings list.
 * @return string critical|warning|ok
 */
function tsootc_status_overall_health( array $findings ) {
	foreach ( $findings as $row ) {
		if ( 'critical' === ( $row['severity'] ?? '' ) ) {
			return 'critical';
		}
	}
	foreach ( $findings as $row ) {
		if ( 'warning' === ( $row['severity'] ?? '' ) ) {
			return 'warning';
		}
	}
	return 'ok';
}

/**
 * Map status hex color to a semantic CSS class (options/table group badges).
 *
 * @param string $hex Color hex from detection status.
 * @return string
 */
function tsootc_status_hex_class( $hex ) {
	$map = array(
		'#2a7a2a' => 'tso-status-active',
		'#46b450' => 'tso-status-active',
		'#c07000' => 'tso-status-inactive',
		'#9a6700' => 'tso-status-hosting-warn',
		'#0075be' => 'tso-status-core',
		'#c00'    => 'tso-status-undetected',
		'#c00000' => 'tso-status-removed',
		'#999'    => 'tso-text-muted-faint',
		'#555'    => 'tso-text-muted-dark',
	);
	$key = strtolower( (string) $hex );
	return isset( $map[ $key ] ) ? $map[ $key ] : 'tso-status-default';
}

/**
 * Render the Current status admin tab.
 *
 * @param string     $lang UI language.
 * @param array      $stats Stats from tsootc_get_stats().
 * @param string     $base_url Admin page URL without tab.
 * @param array|null $options_payload Cached wp_options payload if available.
 */
function tsootc_status_render_admin_tab( $lang, array $stats, $base_url, $options_payload = null ) {
	$tables  = tsootc_status_get_tables_summary();
	$options = tsootc_status_get_options_summary( $options_payload );
	$cron    = tsootc_status_get_cron_summary();
	$backup  = tsootc_status_get_backup_summary();
	$frag    = function_exists( 'tsootc_get_prefix_table_fragmentation' )
		? tsootc_get_prefix_table_fragmentation()
		: array( 'free_kb' => 0 );

	// Computed once for the "Recent changes" table below. The recent-uninstall residue
	// finding uses its own lookup of the latest «deleted» event, so a later activation
	// or update no longer hides it.
	$recent   = tsootc_status_get_recent_history( 5 );
	$findings = tsootc_status_build_findings( $lang, $stats, $tables, $options, $cron, $backup, $frag, $base_url, tsootc_status_get_latest_deleted_event( 14 ) );
	$overall  = tsootc_status_overall_health( $findings );
	$auto_cfg = function_exists( 'tsootc_auto_clean_get_settings' ) ? tsootc_auto_clean_get_settings() : array( 'enabled' => false );
	$autoclean = tsootc_status_build_autoclean_suggestion( $lang, $stats, $frag, $auto_cfg );
	$autoclean_last = tsootc_status_get_autoclean_last_summary();
	$inventory      = tsootc_status_get_wp_options_inventory( $options_payload );
	$diagnostic     = tsootc_status_get_diagnostic_meta( $options_payload );
	// Real time the figures were computed (the stats are cached for a few minutes).
	if ( ! empty( $stats['_generated_at'] ) ) {
		$diagnostic['computed_at'] = (int) $stats['_generated_at'];
	}
	$refresh_url = wp_nonce_url( add_query_arg( TSOOTC_ADMIN_QUERY_STATUS_REFRESH, '1', $base_url . '&tab=status' ), TSOOTC_ADMIN_QUERY_STATUS_REFRESH );
	$autoload_top   = tsootc_status_get_autoload_top_items( 3, $options_payload );
	$autoload_top_sum_kb = array_sum( array_column( $autoload_top, 'kb' ) );
	$saved_bytes    = function_exists( 'tsootc_get_saved_bytes' ) ? tsootc_get_saved_bytes() : 0;
	$db_total_bytes = tsootc_status_get_db_total_size_bytes();
	$cleanup_url = $base_url . '&tab=cleanup#tso-auto-clean-panel';
	$history_url = $base_url . '&tab=history';
	$options_url = $base_url . '&tab=options';

	$overall_labels = array(
		'critical' => __( 'Urgent action', 'tso-options-tables-cleaner' ),
		'warning'  => __( 'Attention recommended', 'tso-options-tables-cleaner' ),
		'ok'       => __( 'Good standing', 'tso-options-tables-cleaner' ),
	);
	$overall_desc = array(
		'critical' => __( 'There are critical items to review before cleaning or deleting.', 'tso-options-tables-cleaner' ),
		'warning'  => __( 'Some indicators need review; most actions are safe with a backup.', 'tso-options-tables-cleaner' ),
		'ok'       => __( 'Nothing notable outside usual thresholds. Keep backups and review periodically.', 'tso-options-tables-cleaner' ),
	);

	$autoload_kb = isset( $stats['autoload_kb'] ) ? (float) $stats['autoload_kb'] : 0.0;
	// Same thresholds as the «autoload_high» / «autoload_elevated» findings (card colour = finding severity).
	$autoload_color = $autoload_kb > 1024 ? 'red' : ( $autoload_kb > 512 ? 'orange' : 'green' );

	if ( 0 === (int) $backup['count'] ) {
		$backup_label = __( 'No full backup', 'tso-options-tables-cleaner' );
	} else {
		// Calendar days in the site timezone (so «Today» means today, not «less than 48 hours»).
		$tz            = wp_timezone();
		$backup_day    = ( new DateTimeImmutable( '@' . (int) $backup['latest_ts'] ) )->setTimezone( $tz )->setTime( 0, 0 );
		$today_day     = ( new DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0 );
		$backup_days   = (int) $today_day->diff( $backup_day )->days;
		if ( 0 === $backup_days ) {
			$backup_label = __( 'Today', 'tso-options-tables-cleaner' );
		} elseif ( 1 === $backup_days ) {
			$backup_label = __( 'Yesterday', 'tso-options-tables-cleaner' );
		} else {
			$backup_label = sprintf(
				/* translators: %d: days since last backup */
				/* translators: %s: number */ __( '%d days ago', 'tso-options-tables-cleaner' ),
				$backup_days
			);
		}
	}
	// Same threshold as the «backup_stale» finding: card colour = finding severity.
	$backup_color = ( 0 === (int) $backup['count'] || ( null !== $backup['age_days'] && $backup['age_days'] > 7 ) ) ? 'orange' : 'green';

	echo '<div class="tso-max-w-1100 tso-status-wrap">';
	echo '<div class="tso-section">';
	echo '<h3>' . esc_html( __( '📊 Current database status', 'tso-options-tables-cleaner' ) ) . '</h3>';
	echo '<p class="tso-desc-sm tso-desc-mb12">' . esc_html(
		__( 'Read-only summary of what is happening in your WordPress right now. Each action links to the right tab.', 'tso-options-tables-cleaner' )
	) . '</p>';

	echo '<div class="tso-status-hero tso-status-hero--' . esc_attr( $overall ) . '">';
	echo '<div class="tso-status-hero-badge">' . esc_html( $overall_labels[ $overall ] ?? $overall_labels['ok'] ) . '</div>';
	echo '<p class="tso-status-hero-desc">' . esc_html( $overall_desc[ $overall ] ?? $overall_desc['ok'] ) . '</p>';
	echo '</div>';

	echo '<div class="tso-stats-grid tso-stats-grid-compact tso-status-metrics">';
	echo '<div class="tso-stat-card color-' . esc_attr( $autoload_color ) . '"><div class="tso-stat-value">' . esc_html( number_format_i18n( $autoload_kb ) ) . ' KB</div><div class="tso-stat-label">' . esc_html( __( 'Autoload', 'tso-options-tables-cleaner' ) ) . '</div></div>';
	echo '<div class="tso-stat-card ' . esc_attr( ( (int) ( $stats['expired_transients'] ?? 0 ) ) > 0 ? 'color-orange' : 'color-green' ) . '"><div class="tso-stat-value">' . esc_html( number_format_i18n( (int) ( $stats['expired_transients'] ?? 0 ) ) ) . '</div><div class="tso-stat-label">' . esc_html( _x( 'Expired transients', 'Status screen: expired transients label', 'tso-options-tables-cleaner' ) ) . '</div></div>';
	echo '<div class="tso-stat-card ' . esc_attr( $tables['orphans'] > 0 ? 'color-red' : ( $tables['total'] > 0 ? 'color-blue' : 'color-green' ) ) . '"><div class="tso-stat-value">' . esc_html( number_format_i18n( $tables['total'] ) ) . '</div><div class="tso-stat-label">' . esc_html( __( 'Plugin tables', 'tso-options-tables-cleaner' ) ) . '</div></div>';
	echo '<div class="tso-stat-card ' . esc_attr( 'color-' . $backup_color ) . '"><div class="tso-stat-value tso-status-stat-sm">' . esc_html( $backup_label ) . '</div><div class="tso-stat-label">' . esc_html( __( 'Latest backup', 'tso-options-tables-cleaner' ) ) . '</div></div>';
	echo '<div class="tso-stat-card ' . esc_attr( $cron['overdue'] > 0 ? 'color-orange' : 'color-green' ) . '"><div class="tso-stat-value">' . esc_html( number_format_i18n( $cron['overdue'] ) ) . '</div><div class="tso-stat-label">' . esc_html( __( 'Overdue CRON', 'tso-options-tables-cleaner' ) ) . '</div></div>';
	echo '<div class="tso-stat-card ' . esc_attr( ( (int) ( $frag['free_kb'] ?? 0 ) ) > 1024 ? 'color-orange' : 'color-green' ) . '"><div class="tso-stat-value">' . esc_html( number_format_i18n( (int) ( $frag['free_kb'] ?? 0 ) ) ) . ' KB</div><div class="tso-stat-label">' . esc_html( __( 'Fragmentation', 'tso-options-tables-cleaner' ) ) . '</div></div>';
	echo '<div class="tso-stat-card color-blue"><div class="tso-stat-value tso-status-stat-sm">' . esc_html( function_exists( 'tsootc_format_bytes' ) ? tsootc_format_bytes( $db_total_bytes ) : number_format_i18n( $db_total_bytes ) . ' B' ) . '</div><div class="tso-stat-label">' . esc_html( __( 'DB size', 'tso-options-tables-cleaner' ) ) . '</div></div>';
	echo '</div>';
	echo '<p class="tso-hist-meta-note tso-status-metrics-note">' . esc_html(
		__( '«Plugin tables»: tables plugins created in the database that are not part of WordPress core.', 'tso-options-tables-cleaner' )
	) . '</p>';

	echo '<p class="tso-hist-meta-note tso-status-freshness">';
	echo esc_html( __( 'Computed:', 'tso-options-tables-cleaner' ) ) . ' <strong>' . esc_html( wp_date( get_option( 'date_format' ) . ' H:i:s', (int) $diagnostic['computed_at'] ) ) . '</strong>';
	echo ' (' . esc_html( __( 'figures are kept for up to 5 minutes', 'tso-options-tables-cleaner' ) ) . ') · ';
	echo '<a href="' . esc_url( $refresh_url ) . '">' . esc_html( __( 'Refresh data', 'tso-options-tables-cleaner' ) ) . '</a>';
	echo ' · ';
	if ( ! empty( $diagnostic['options_cache'] ) ) {
		echo esc_html( __( 'wp_options inventory: cache OK', 'tso-options-tables-cleaner' ) );
	} else {
		echo esc_html( __( 'wp_options inventory: open the wp_options tab once', 'tso-options-tables-cleaner' ) );
	}
	echo '</p>';

	echo '<p class="tso-hist-meta-note tso-status-cron-line">';
	echo esc_html(
		sprintf(
			/* translators: 1: text, 2: text, 3: text, 4: text */ __( 'CRON: %1$s active · %2$s overdue · %3$s without callback · %4$s paused', 'tso-options-tables-cleaner' ),
			number_format_i18n( (int) $cron['active'] ),
			number_format_i18n( (int) $cron['overdue'] ),
			number_format_i18n( (int) ( $cron['orphans'] ?? 0 ) ),
			number_format_i18n( (int) $cron['paused'] )
		)
	);
	echo ' · <a href="' . esc_url( $base_url . '&tab=cron' . ( ! empty( $cron['orphans'] ) ? '&cron_sched=nocallback' : '' ) ) . '">' . esc_html( __( 'View CRON →', 'tso-options-tables-cleaner' ) ) . '</a>';
	echo '</p>';

	echo '<div class="tso-status-findings">';
	echo '<h4 class="tso-status-findings-title">' . esc_html( __( 'Recommended priorities', 'tso-options-tables-cleaner' ) ) . '</h4>';
	echo '<ul class="tso-status-findings-list">';
	foreach ( $findings as $finding ) {
		$severity = isset( $finding['severity'] ) ? (string) $finding['severity'] : 'info';
		echo '<li class="tso-status-finding tso-status-finding--' . esc_attr( $severity ) . '">';
		echo '<span class="tso-status-finding-icon" aria-hidden="true">';
		echo 'critical' === $severity ? '🔴' : ( 'warning' === $severity ? '🟠' : ( 'ok' === $severity ? '🟢' : 'ℹ️' ) );
		echo '</span>';
		echo '<span class="tso-status-finding-text">' . esc_html( (string) ( $finding['message'] ?? '' ) ) . '</span>';
		$has_button    = ! empty( $finding['action_url'] ) && ! empty( $finding['action_label'] );
		$finding_key   = isset( $finding['key'] ) ? (string) $finding['key'] : '';
		$can_dismiss   = '' !== $finding_key && in_array( $finding_key, tsootc_status_dismissible_finding_keys(), true );
		if ( $has_button || $can_dismiss ) {
			// Button on top, «hide» links underneath: keeps every row aligned in one column.
			echo '<div class="tso-status-finding-actions">';
		}
		if ( $has_button ) {
			echo '<a class="button button-primary tso-status-finding-btn" href="' . esc_url( (string) $finding['action_url'] ) . '">' . esc_html( (string) $finding['action_label'] ) . '</a>';
		}
		// Urgent items and the "all clear" placeholder are not dismissible — everything
		// else can be hidden for a week (it comes back on its own if still true then).
		if ( $can_dismiss ) {
			$dismiss_url = wp_nonce_url(
				add_query_arg( array( TSOOTC_ADMIN_QUERY_DISMISS_FINDING => $finding_key ), $base_url . '&tab=status' ),
				tsootc_status_dismiss_nonce_action( $finding_key )
			);
			$forever_url = wp_nonce_url(
				add_query_arg(
					array(
						TSOOTC_ADMIN_QUERY_DISMISS_FINDING => $finding_key,
						TSOOTC_ADMIN_QUERY_DISMISS_FOREVER => '1',
					),
					$base_url . '&tab=status'
				),
				tsootc_status_dismiss_nonce_action( $finding_key, true )
			);
			echo '<span class="tso-status-finding-dismiss-row">';
			echo '<a class="tso-status-finding-dismiss" href="' . esc_url( $dismiss_url ) . '" title="' . esc_attr( __( 'Hide this notice for 7 days', 'tso-options-tables-cleaner' ) ) . '">' . esc_html( __( 'Hide 7 days', 'tso-options-tables-cleaner' ) ) . '</a>';
			echo '<a class="tso-status-finding-dismiss" href="' . esc_url( $forever_url ) . '" title="' . esc_attr( __( 'Hide this notice until you restore hidden notices', 'tso-options-tables-cleaner' ) ) . '">' . esc_html( __( 'Hide always', 'tso-options-tables-cleaner' ) ) . '</a>';
			echo '</span>';
		}
		if ( $has_button || $can_dismiss ) {
			echo '</div>';
		}
		echo '</li>';
	}
	echo '</ul>';
	$hidden_findings = tsootc_status_get_dismissed_findings();
	if ( ! empty( $hidden_findings ) ) {
		$restore_url = wp_nonce_url(
			add_query_arg( array( TSOOTC_ADMIN_QUERY_RESTORE_FINDINGS => '1' ), $base_url . '&tab=status' ),
			TSOOTC_ADMIN_QUERY_RESTORE_FINDINGS
		);
		echo '<p class="tso-desc-sm"><a href="' . esc_url( $restore_url ) . '">' . esc_html( sprintf( /* translators: %s: number of hidden notices */ __( 'Show hidden notices (%s)', 'tso-options-tables-cleaner' ), number_format_i18n( count( $hidden_findings ) ) ) ) . '</a></p>';
	}
	echo '</div>';

	if ( $saved_bytes > 0 ) {
		$saved_label = function_exists( 'tsootc_format_bytes' ) ? tsootc_format_bytes( $saved_bytes ) : number_format_i18n( $saved_bytes ) . ' B';
		echo '<div class="tso-status-saved">';
		echo '<strong>🧹 ' . esc_html( __( 'Space freed by this plugin', 'tso-options-tables-cleaner' ) ) . '</strong>';
		echo ' <span class="tso-status-saved-value">' . esc_html( $saved_label ) . '</span>';
		echo '</div>';
	}

	if ( $inventory['available'] ) {
		echo '<div class="tso-status-inventory">';
		echo '<h4 class="tso-status-findings-title">' . esc_html( __( 'wp_options summary', 'tso-options-tables-cleaner' ) ) . '</h4>';
		echo '<div class="tso-stats-grid tso-stats-grid-compact tso-status-inventory-grid">';
		echo '<div class="tso-stat-card color-blue"><div class="tso-stat-value">' . esc_html( number_format_i18n( (int) $inventory['n_total'] ) ) . '</div><div class="tso-stat-label">' . esc_html( __( 'Total options, excluding transients', 'tso-options-tables-cleaner' ) ) . '</div></div>';
		echo '<div class="tso-stat-card ' . esc_attr( $inventory['n_uninstalled'] > 0 ? 'color-orange' : 'color-green' ) . '"><div class="tso-stat-value">' . esc_html( number_format_i18n( (int) $inventory['n_uninstalled'] ) ) . '</div><div class="tso-stat-label">' . esc_html( __( 'Options from plugins that are gone', 'tso-options-tables-cleaner' ) ) . '</div></div>';
		echo '<div class="tso-stat-card ' . esc_attr( $inventory['n_inactive'] > 0 ? 'color-orange' : 'color-gray' ) . '"><div class="tso-stat-value">' . esc_html( number_format_i18n( (int) $inventory['n_inactive'] ) ) . '</div><div class="tso-stat-label">' . esc_html( __( 'Options from inactive plugins', 'tso-options-tables-cleaner' ) ) . '</div></div>';
		echo '<div class="tso-stat-card ' . esc_attr( $inventory['n_unknown'] > 0 ? 'color-orange' : 'color-green' ) . '"><div class="tso-stat-value">' . esc_html( number_format_i18n( (int) $inventory['n_unknown'] ) ) . '</div><div class="tso-stat-label">' . esc_html( __( 'Options with no plugin detected', 'tso-options-tables-cleaner' ) ) . '</div></div>';
		echo '</div>';
		echo '<p class="tso-hist-meta-note"><a href="' . esc_url( $options_url ) . '">' . esc_html( __( 'Open wp_options →', 'tso-options-tables-cleaner' ) ) . '</a></p>';
		echo '</div>';
	}

	// Accumulated content: figures already counted by the stats, plus the autoload row count.
	$content_cards = array(
		array( (int) ( $stats['revisions'] ?? 0 ), __( 'Revisions', 'tso-options-tables-cleaner' ) ),
		array( (int) ( $stats['auto_drafts'] ?? 0 ), __( 'Auto-drafts', 'tso-options-tables-cleaner' ) ),
		array( (int) ( $stats['trashed_posts'] ?? 0 ), __( 'Posts in trash', 'tso-options-tables-cleaner' ) ),
		array( (int) ( $stats['spam_comments'] ?? 0 ), __( 'Spam comments', 'tso-options-tables-cleaner' ) ),
		array( (int) ( $stats['trashed_comments'] ?? 0 ), __( 'Comments in trash', 'tso-options-tables-cleaner' ) ),
		array( tsootc_status_get_autoload_count(), __( 'Autoloaded options', 'tso-options-tables-cleaner' ) ),
	);
	echo '<div class="tso-status-inventory">';
	echo '<h4 class="tso-status-findings-title">' . esc_html( __( 'Accumulated content', 'tso-options-tables-cleaner' ) ) . '</h4>';
	echo '<div class="tso-stats-grid tso-stats-grid-compact tso-status-inventory-grid">';
	foreach ( $content_cards as $content_card ) {
		echo '<div class="tso-stat-card ' . esc_attr( $content_card[0] > 0 ? 'color-blue' : 'color-gray' ) . '"><div class="tso-stat-value">' . esc_html( number_format_i18n( (int) $content_card[0] ) ) . '</div><div class="tso-stat-label">' . esc_html( $content_card[1] ) . '</div></div>';
	}
	echo '</div>';
	$versions = tsootc_status_get_versions();
	echo '<p class="tso-hist-meta-note">';
	echo 'WordPress ' . esc_html( $versions['wp'] ) . ' · PHP ' . esc_html( $versions['php'] );
	if ( '' !== $versions['db'] ) {
		echo ' · ' . esc_html( $versions['db'] );
	}
	echo ' · <a href="' . esc_url( $base_url . '&tab=cleanup' ) . '">' . esc_html( __( 'Go to General cleanup →', 'tso-options-tables-cleaner' ) ) . '</a>';
	echo '</p>';
	echo '</div>';

	$biggest_tables = tsootc_status_get_biggest_tables( 3 );
	if ( ! empty( $biggest_tables ) ) {
		echo '<div class="tso-status-autoload">';
		echo '<div class="tso-status-recent-head">';
		echo '<h4 class="tso-status-findings-title">' . esc_html( __( 'Biggest tables', 'tso-options-tables-cleaner' ) ) . '</h4>';
		echo '<a class="tso-status-recent-all" href="' . esc_url( $base_url . '&tab=tables' ) . '">' . esc_html( __( 'View tables →', 'tso-options-tables-cleaner' ) ) . '</a>';
		echo '</div>';
		echo '<ul class="tso-status-autoload-list">';
		foreach ( $biggest_tables as $big_table ) {
			echo '<li class="tso-status-autoload-item">';
			echo '<span class="tso-status-autoload-name"><code>' . esc_html( $big_table['name'] ) . '</code></span>';
			echo '<span class="tso-status-autoload-kb">' . esc_html( tsootc_format_bytes( $big_table['bytes'] ) ) . '</span>';
			echo '</li>';
		}
		echo '</ul>';
		echo '</div>';
	}

	if ( ! empty( $autoload_top ) ) {
		echo '<div class="tso-status-autoload">';
		echo '<div class="tso-status-recent-head">';
		$autoload_top_heading = __( 'Top autoload (heaviest options)', 'tso-options-tables-cleaner' );
		echo '<h4 class="tso-status-findings-title">' . esc_html( $autoload_top_heading ) . '</h4>';
		echo '<a class="tso-status-recent-all" href="' . esc_url( $options_url ) . '">' . esc_html( __( 'Full diagnosis →', 'tso-options-tables-cleaner' ) ) . '</a>';
		echo '</div>';
		echo '<ul class="tso-status-autoload-list">';
		foreach ( $autoload_top as $item ) {
			$opt_url = add_query_arg(
				array(
					'page' => 'tso-options-tables-cleaner',
					'tab'  => 'options',
					's'    => (string) $item['name'],
				),
				admin_url( 'admin.php' )
			);
			$kb_label = $item['kb'] >= 1
				? number_format_i18n( (float) $item['kb'], 1 ) . ' KB'
				: number_format_i18n( (int) round( (float) $item['kb'] * 1024 ) ) . ' B';
			echo '<li class="tso-status-autoload-item">';
			echo '<a class="tso-status-autoload-name" href="' . esc_url( $opt_url ) . '"><code>' . esc_html( (string) $item['name'] ) . '</code></a>';
			echo '<span class="tso-status-autoload-kb">' . esc_html( $kb_label ) . '</span>';
			echo '</li>';
		}
		echo '</ul>';
		$autoload_total_kb = isset( $stats['autoload_kb'] ) ? (float) $stats['autoload_kb'] : 0.0;
		echo '<p class="tso-hist-meta-note">' . esc_html(
			sprintf(
			/* translators: 1: KB of the listed options, 2: total autoload KB. */
				/* translators: 1: text, 2: text */ __( 'These options add up to %1$s KB of the %2$s KB total autoload.', 'tso-options-tables-cleaner' ),
				number_format_i18n( (float) $autoload_top_sum_kb, 1 ),
				number_format_i18n( $autoload_total_kb )
			)
		) . '</p>';
		echo '</div>';
	}

	echo '<div class="tso-status-recent">';
	echo '<div class="tso-status-recent-head">';
	echo '<h4 class="tso-status-findings-title">' . esc_html( __( 'Recent plugin and theme changes', 'tso-options-tables-cleaner' ) ) . '</h4>';
	echo '<a class="tso-status-recent-all" href="' . esc_url( $history_url ) . '">' . esc_html( __( 'Full history →', 'tso-options-tables-cleaner' ) ) . '</a>';
	echo '</div>';
	if ( empty( $recent ) ) {
		echo '<p class="tso-status-recent-empty">' . esc_html(
			__( 'No events recorded yet. Installs, uninstalls, activations, and updates will be logged from now on.', 'tso-options-tables-cleaner' )
		) . '</p>';
	} else {
		tsootc_status_render_recent_history_table( $lang, $recent );
	}
	echo '</div>';

	$action_titles = tsootc_status_autoclean_action_titles( $stats, isset( $autoclean['actions'] ) ? (array) $autoclean['actions'] : array() );
	echo '<div class="tso-status-autoclean tso-status-autoclean--' . esc_attr( 'active' === ( $autoclean['mode'] ?? 'suggest' ) ? 'active' : 'suggest' ) . '">';
	echo '<h4 class="tso-status-findings-title">' . esc_html( __( '⏰ Automatic cleanup', 'tso-options-tables-cleaner' ) ) . '</h4>';
	if ( 'active' === ( $autoclean['mode'] ?? '' ) ) {
		$active_interval = isset( $autoclean['interval'] ) ? (string) $autoclean['interval'] : 'weekly';
		$interval_map    = array(
			'daily'   => __( 'daily', 'tso-options-tables-cleaner' ),
			'weekly'  => __( 'weekly', 'tso-options-tables-cleaner' ),
			'monthly' => __( 'monthly', 'tso-options-tables-cleaner' ),
		);
		$interval_human = isset( $interval_map[ $active_interval ] ) ? $interval_map[ $active_interval ] : $active_interval;
		echo '<p class="tso-status-autoclean-text">' . esc_html(
			sprintf( /* translators: %s: text */ __( 'Automatic cleanup is enabled (%s schedule).', 'tso-options-tables-cleaner' ), $interval_human )
		) . '</p>';
		if ( ! empty( $autoclean['next_ts'] ) ) {
			echo '<p class="tso-hist-meta-note">' . esc_html( __( 'Next run:', 'tso-options-tables-cleaner' ) ) . ' <strong>' . esc_html( wp_date( get_option( 'date_format' ) . ' H:i', (int) $autoclean['next_ts'] ) ) . '</strong></p>';
		}
	} else {
		echo '<p class="tso-status-autoclean-text">' . esc_html(
			__( 'We recommend enabling scheduled cleanup to prevent database clutter from building up.', 'tso-options-tables-cleaner' )
		) . '</p>';
		echo '<p class="tso-status-autoclean-suggest"><strong>' . esc_html( __( 'Suggestion:', 'tso-options-tables-cleaner' ) ) . '</strong> ';
		echo esc_html(
			sprintf(
				/* translators: %s: how often the scheduled cleanup runs, e.g. weekly */
				__( '%s frequency.', 'tso-options-tables-cleaner' ),
				(string) ( $autoclean['interval_label'] ?? __( 'weekly', 'tso-options-tables-cleaner' ) )
			)
		);
		if ( ! empty( $action_titles ) ) {
			echo ' ' . esc_html( __( 'Actions:', 'tso-options-tables-cleaner' ) ) . ' ' . esc_html( implode( ', ', $action_titles ) ) . '.';
		}
		echo '</p>';
	}
	$frag_kb = (int) ( $frag['free_kb'] ?? 0 );
	if ( $frag_kb > 0 ) {
		$scheduled_actions  = isset( $autoclean['actions'] ) && is_array( $autoclean['actions'] ) ? $autoclean['actions'] : array();
		$optimize_scheduled = 'active' === ( $autoclean['mode'] ?? '' ) && in_array( 'optimize_fragmented_tables', $scheduled_actions, true );
		$frag_sentence      = $optimize_scheduled
			? /* translators: %s: text */ __( 'Current fragmentation: %s KB. It will be optimized on the next scheduled cleanup.', 'tso-options-tables-cleaner' )
			: /* translators: %s: text */ __( 'Current fragmentation: %s KB. It is not part of the scheduled cleanup.', 'tso-options-tables-cleaner' );
		$frag_preview = isset( $frag['preview'] ) ? trim( (string) $frag['preview'] ) : '';
		echo '<p class="tso-hist-meta-note">' . esc_html( sprintf( $frag_sentence, number_format_i18n( $frag_kb ) ) );
		if ( '' !== $frag_preview ) {
			echo ' ' . esc_html( $frag_preview );
		}
		echo '</p>';
	}
	if ( ! empty( $autoclean_last['last_run'] ) ) {
		echo '<p class="tso-hist-meta-note">' . esc_html( __( 'Last automatic run:', 'tso-options-tables-cleaner' ) ) . ' <strong>' . esc_html( wp_date( get_option( 'date_format' ) . ' H:i', (int) $autoclean_last['last_run'] ) ) . '</strong></p>';
		$changed_results = array();
		foreach ( $autoclean_last['results'] as $result_line ) {
			if ( tsootc_status_autoclean_result_changed( $result_line ) ) {
				$changed_results[] = (string) $result_line;
			}
		}
		if ( ! empty( $changed_results ) ) {
			echo '<ul class="tso-status-autoclean-results">';
			foreach ( $changed_results as $result_line ) {
				echo '<li>' . esc_html( $result_line ) . '</li>';
			}
			echo '</ul>';
		}
	}
	echo '<a class="button button-primary" href="' . esc_url( $cleanup_url ) . '">' . esc_html(
		'active' === ( $autoclean['mode'] ?? '' )
			? __( 'Manage schedule', 'tso-options-tables-cleaner' )
			: __( 'Set up automatic cleanup', 'tso-options-tables-cleaner' )
	) . '</a>';
	echo '</div>';

	echo '<p class="tso-hist-meta-note tso-status-footnote">' . esc_html(
		__( 'Tip: create a backup before any bulk deletion. After cleanup, purge cache (e.g. LiteSpeed Purge All).', 'tso-options-tables-cleaner' )
	) . '</p>';

	echo '</div></div>';
}
