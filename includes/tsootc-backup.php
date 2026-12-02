<?php
/**
 * SQL backup create / restore / download for TSO Options & Tables Cleaner.
 *
 * Extracted from tso-core.php (Phase 1 split). Depends on uploads helpers in tso-core.
 *
 * @package TSO_Options_Tables_Cleaner
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ============================================================
   HELPERS: directori de backups dins wp-content/uploads
   Usa wp_upload_dir() per respectar la configuració de WP
   (compatible amb hosting compartit, multisit, S3, etc.)
   ============================================================ */
/**
 * Uploads subdirectory for SQL backups (under unified plugin folder).
 *
 * @return string Folder name under wp_upload_dir() basedir.
 */
function tsootc_get_backup_rel_dir() {
    return tsootc_get_uploads_base_rel_dir() . '/backups';
}

/**
 * Legacy backup folders from earlier releases (read-only fallback).
 *
 * @return string[]
 */
function tsootc_get_legacy_backup_rel_dirs() {
    return array(
        'tso-backups',
        'tso-options-tables-cleaner-backups',
    );
}

function tsootc_get_backup_dir() {
    $upload = wp_upload_dir();
    if ( ! empty( $upload['error'] ) ) {
        return '';
    }

    return trailingslashit( (string) $upload['basedir'] ) . tsootc_get_backup_rel_dir();
}

/**
 * Backup directories to search (canonical first, then legacy).
 *
 * @return string[]
 */
function tsootc_get_backup_search_dir_paths() {
    $dirs      = array();
    $canonical = tsootc_get_backup_dir();
    if ( '' !== $canonical ) {
        $dirs[] = $canonical;
    }

    $upload = wp_upload_dir();
    if ( ! empty( $upload['error'] ) ) {
        return $dirs;
    }

    $basedir = trailingslashit( (string) $upload['basedir'] );
    foreach ( tsootc_get_legacy_backup_rel_dirs() as $rel_dir ) {
        $legacy_dir = $basedir . $rel_dir;
        if ( is_dir( $legacy_dir ) && ! in_array( $legacy_dir, $dirs, true ) ) {
            $dirs[] = $legacy_dir;
        }
    }

    return $dirs;
}

/**
 * Move files from a legacy uploads folder into a unified target subfolder.
 *
 * @param string $source_dir Absolute legacy directory.
 * @param string $target_dir Absolute destination directory.
 * @return void
 */
function tsootc_migrate_uploads_dir_contents( $source_dir, $target_dir ) {
    $source_dir = untrailingslashit( (string) $source_dir );
    $target_dir = untrailingslashit( (string) $target_dir );

    if ( '' === $source_dir || '' === $target_dir || ! is_dir( $source_dir ) ) {
        return;
    }

    $source_real = realpath( $source_dir );
    $target_real = is_dir( $target_dir ) ? realpath( $target_dir ) : false;
    if ( false !== $source_real && false !== $target_real && $source_real === $target_real ) {
        return;
    }

    if ( ! is_dir( $target_dir ) ) {
        wp_mkdir_p( $target_dir );
    }

    global $wp_filesystem;
    if ( ! function_exists( 'WP_Filesystem' ) ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    if ( empty( $wp_filesystem ) ) {
        WP_Filesystem();
    }

    $entries = scandir( $source_dir );
    if ( ! is_array( $entries ) ) {
        return;
    }

    foreach ( $entries as $entry ) {
        if ( ! is_string( $entry ) || '.' === $entry || '..' === $entry ) {
            continue;
        }

        $src_path = $source_dir . '/' . $entry;
        if ( is_dir( $src_path ) ) {
            continue;
        }

        $dst_path = $target_dir . '/' . $entry;
        if ( is_file( $dst_path ) ) {
            continue;
        }

        if ( ! empty( $wp_filesystem ) && is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'move' ) ) {
            if ( $wp_filesystem->move( $src_path, $dst_path, true ) ) {
                continue;
            }
        }

        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ( @rename( $src_path, $dst_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort move inside the plugin uploads tree; failure falls back to copy
            continue;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
        if ( copy( $src_path, $dst_path ) ) {
            wp_delete_file( $src_path );
        }
    }

    $remaining = scandir( $source_dir );
    if ( ! is_array( $remaining ) ) {
        return;
    }

    $only_guards = true;
    foreach ( $remaining as $entry ) {
        if ( ! is_string( $entry ) || '.' === $entry || '..' === $entry ) {
            continue;
        }
        if ( in_array( $entry, array( 'index.php', '.htaccess', 'web.config' ), true ) ) {
            continue;
        }
        $only_guards = false;
        break;
    }

    if ( ! $only_guards ) {
        return;
    }

    foreach ( $remaining as $entry ) {
        if ( is_string( $entry ) && ! in_array( $entry, array( '.', '..' ), true ) ) {
            wp_delete_file( $source_dir . '/' . $entry );
        }
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
    @rmdir( $source_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort removal of an empty plugin-owned folder
}

/**
 * Ensure the backup directory exists and is protected.
 *
 * @return string
 */
function tsootc_ensure_backup_dir() {
    tsootc_ensure_uploads_base_dir();
    $backup_dir = tsootc_get_backup_dir();

    if ( '' === $backup_dir ) {
        return '';
    }

    if ( ! tsootc_ensure_protected_uploads_dir( $backup_dir ) ) {
        return '';
    }

    return $backup_dir;
}

/**
 * Build the metadata header for plugin-generated SQL backups.
 *
 * @param string   $type   Backup type.
 * @param string[] $tables Included tables.
 * @return string
 */
function tsootc_build_backup_sql_header( $type, $tables ) {
    $created_gmt = gmdate( 'Y-m-d H:i:s' );
    $type        = 'table_snapshot' === $type ? 'table_snapshot' : 'full_db';
    $scope       = 'table_snapshot' === $type ? 'selected_tables' : 'all_tables';
    $table_count = count( $tables );
    $table_line  = 'table_snapshot' === $type ? implode( ',', $tables ) : '*';

    $header_lines = array(
        '-- TSO Options & Tables Cleaner Backup',
        '-- TSO Options & Tables Cleaner -- Backup created: ' . $created_gmt,
        '-- TSO Backup Version: 1',
        '-- TSO Backup Plugin Version: ' . ( defined( 'TSOOTC_VERSION' ) ? TSOOTC_VERSION : '' ),
        '-- TSO Backup Type: ' . $type,
        '-- TSO Backup Scope: ' . $scope,
        '-- TSO Backup Tables: ' . $table_line,
        '-- TSO Backup Table Count: ' . $table_count,
        '-- TSO Backup Created GMT: ' . $created_gmt,
    );

    return implode( "\n", $header_lines ) . "\n\n"
        . "SET NAMES utf8mb4;\n"
        . "SET FOREIGN_KEY_CHECKS=0;\n\n";
}

/**
 * Escape a value for inclusion in a generated SQL dump.
 *
 * @param mixed $value Raw database value.
 * @return string
 */
function tsootc_sql_dump_value( $value ) {
    if ( null === $value ) {
        return 'NULL';
    }

    global $wpdb;

    // esc_sql() swaps every "%" for a per-request random placeholder that is only undone when the
    // query goes through wpdb. A dump written to a file never does, so undo it here.
    return "'" . $wpdb->remove_placeholder_escape( esc_sql( (string) $value ) ) . "'";
}

/**
 * SQL comparison for the next primary-key page.
 *
 * Row order matches ORDER BY those columns ASC, which is what the previous
 * LIMIT/OFFSET walk exported. Values are prepared by the caller.
 *
 * @param string[] $quoted_columns Quoted primary-key column names, PK order.
 * @param array    $last_values    Values from the last exported row, same order.
 * @return array{0:string,1:array<int,mixed>}
 */
function tsootc_backup_pk_cursor_clause( array $quoted_columns, array $last_values ) {
    $count = count( $quoted_columns );
    if ( $count < 1 || count( $last_values ) !== $count ) {
        return array( '', array() );
    }

    $placeholders = array();
    $args         = array();
    foreach ( $last_values as $value ) {
        $placeholders[] = '%s';
        $args[]         = $value;
    }

    $clause = ' WHERE (' . implode( ', ', $quoted_columns ) . ') > (' . implode( ', ', $placeholders ) . ')';
    return array( $clause, $args );
}

/**
 * Primary-key values from one dumped row, or null when the cursor cannot advance.
 *
 * @param array    $row     Database row.
 * @param string[] $pk_cols Primary-key column names.
 * @return array<int,mixed>|null
 */
function tsootc_backup_row_pk_values( array $row, array $pk_cols ) {
    $values = array();
    foreach ( $pk_cols as $pk_col ) {
        $pk_col = (string) $pk_col;
        if ( array_key_exists( $pk_col, $row ) ) {
            $value = $row[ $pk_col ];
        } else {
            $value = null;
            foreach ( $row as $col_name => $col_value ) {
                if ( strtolower( (string) $col_name ) === strtolower( $pk_col ) ) {
                    $value = $col_value;
                    break;
                }
            }
        }
        if ( null === $value ) {
            return null;
        }
        $values[] = $value;
    }
    return $values;
}

/**
 * Build a SQL dump for one or more existing database tables.
 *
 * @param string[] $tables Valid tables in the current database.
 * @param string   $type   Backup type.
 * @return string|WP_Error
 */
function tsootc_build_sql_backup_for_tables( $tables, $type = 'full_db' ) {
    global $wpdb;

    $tables = is_array( $tables ) ? array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $tables ) ) ) ) : array();
    if ( empty( $tables ) ) {
        return new WP_Error(
            'tsootc_backup_no_tables',
            __( 'There are no valid tables to create the backup.', 'tso-options-tables-cleaner' )
        );
    }

    $sql_out  = tsootc_build_backup_sql_header( $type, $tables );

    foreach ( $tables as $table ) {
        if ( ! tsootc_is_valid_database_table( $table ) ) {
            return new WP_Error(
                'tsootc_backup_invalid_table',
                sprintf(
                    /* translators: %s: table name */
                    __( 'Invalid table for backup: %s', 'tso-options-tables-cleaner' ),
                    $table
                )
            );
        }

        $table_sql  = tsootc_quote_table_identifier( $table );
        $create_row = $wpdb->get_row( 'SHOW CREATE TABLE ' . $table_sql, ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Metadata query against a pre-validated existing table.
        if ( empty( $create_row[1] ) ) {
            return new WP_Error(
                'tsootc_backup_missing_create',
                sprintf(
                    /* translators: %s: table name */
                    __( 'Could not read the table structure for %s.', 'tso-options-tables-cleaner' ),
                    $table
                )
            );
        }

        $sql_out .= 'DROP TABLE IF EXISTS ' . $table_sql . ";\n";
        $sql_out .= $create_row[1] . ";\n\n";

        $order_sql   = '';
        $order_parts = array();
        $pk_cols     = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND CONSTRAINT_NAME = 'PRIMARY'
             ORDER BY ORDINAL_POSITION",
            $table
        ) );
        if ( ! empty( $pk_cols ) && is_array( $pk_cols ) ) {
            foreach ( $pk_cols as $pk_col ) {
                $order_parts[] = tsootc_quote_table_identifier( (string) $pk_col );
            }
            if ( ! empty( $order_parts ) ) {
                $order_sql = ' ORDER BY ' . implode( ', ', $order_parts );
            }
        }

        $offset      = 0;
        $exported    = 0;
        $use_keyset  = '' !== $order_sql && is_array( $pk_cols );
        $last_values = null;
        do {
            if ( $use_keyset && is_array( $last_values ) ) {
                list( $cursor_sql, $cursor_args ) = tsootc_backup_pk_cursor_clause( $order_parts, $last_values );
                if ( '' === $cursor_sql ) {
                    $use_keyset = false;
                    $offset     = $exported;
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifier and ORDER BY columns are quoted; LIMIT/OFFSET prepared.
                    $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $table_sql . $order_sql . ' LIMIT %d OFFSET %d', 500, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The identifier is pre-validated and limits are prepared.
                } else {
                    $cursor_args[] = 500;
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifier, ORDER BY, and cursor columns are quoted; values and LIMIT are prepared.
                    $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $table_sql . $cursor_sql . $order_sql . ' LIMIT %d', ...$cursor_args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The identifier is pre-validated and the cursor values are prepared.
                }
            } elseif ( $use_keyset ) {
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifier and ORDER BY columns are quoted; LIMIT is prepared.
                $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $table_sql . $order_sql . ' LIMIT %d', 500 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The identifier is pre-validated and the limit is prepared.
            } else {
                // No primary key: same OFFSET walk as before. If the keyset cursor stopped, keep the PK order.
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifier and optional ORDER BY columns are quoted; LIMIT/OFFSET prepared.
                $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $table_sql . $order_sql . ' LIMIT %d OFFSET %d', 500, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The identifier is pre-validated and limits are prepared.
            }
            if ( empty( $rows ) || ! is_array( $rows ) ) {
                break;
            }

            if ( $use_keyset && is_array( $last_values ) && is_array( $rows[0] ) ) {
                $first_values = tsootc_backup_row_pk_values( $rows[0], $pk_cols );
                if ( $first_values === $last_values ) {
                    break;
                }
            }

            foreach ( $rows as $row ) {
                $columns = array_map(
                    static function( $column_name ) {
                        return tsootc_quote_table_identifier( (string) $column_name );
                    },
                    array_keys( $row )
                );
                $values  = array_map( 'tsootc_sql_dump_value', array_values( $row ) );

                $sql_out .= 'INSERT INTO ' . $table_sql . ' (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $values ) . ");\n";
            }

            $exported += count( $rows );
            if ( $use_keyset ) {
                $last_row = $rows[ count( $rows ) - 1 ];
                $next     = is_array( $last_row ) ? tsootc_backup_row_pk_values( $last_row, $pk_cols ) : null;
                if ( ! is_array( $next ) || $next === $last_values ) {
                    $use_keyset = false;
                    $offset     = $exported;
                } else {
                    $last_values = $next;
                }
            } else {
                $offset += 500;
            }
        } while ( count( $rows ) === 500 );

        $sql_out .= "\n";
    }

    $sql_out .= "SET FOREIGN_KEY_CHECKS=1;\n";

    return $sql_out;
}

/**
 * Create and write a plugin-generated SQL backup file.
 *
 * @param string[] $tables Included tables.
 * @param string   $type   Backup type.
 * @return array<string,mixed>|WP_Error
 */
function tsootc_create_backup_file( $tables, $type = 'full_db' ) {
    $type       = 'table_snapshot' === $type ? 'table_snapshot' : 'full_db';
    $tables     = is_array( $tables ) ? array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $tables ) ) ) ) : array();
    $backup_dir = tsootc_ensure_backup_dir();

    if ( '' === $backup_dir ) {
        return new WP_Error(
            'tsootc_backup_dir_unavailable',
            __( 'Could not create the backups directory (uploads).', 'tso-options-tables-cleaner' )
        );
    }

    if ( function_exists( 'set_time_limit' ) ) {
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- long dumps on shared hosts.
        @set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- best-effort: the function may be disabled by the host
    }

    $sql_out = tsootc_build_sql_backup_for_tables( $tables, $type );

    if ( is_wp_error( $sql_out ) ) {
        return $sql_out;
    }

    $unique = substr( md5( implode( '|', $tables ) . '|' . microtime( true ) . '|' . wp_generate_password( 8, false ) ), 0, 8 );
    $filename = 'full_db' === $type
        ? 'backup-' . gmdate( 'Y-m-d-H-i-s' ) . '-' . $unique . '.sql'
        : 'table-snapshot-' . gmdate( 'Y-m-d-H-i-s' ) . '-' . $unique . '.sql';
    $filename = sanitize_file_name( $filename );
    $filepath = trailingslashit( $backup_dir ) . $filename;
    $written  = file_put_contents( $filepath, $sql_out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- intentional SQL dump write under protected uploads.

    if ( false === $written ) {
        return new WP_Error(
            'tsootc_backup_write_failed',
            __( 'Could not write the backup file.', 'tso-options-tables-cleaner' )
        );
    }

    return array(
        'filename'    => $filename,
        'filepath'    => $filepath,
        'size_kb'     => round( filesize( $filepath ) / 1024, 1 ),
        'type'        => $type,
        'tables'      => $tables,
        'table_count' => count( $tables ),
    );
}

/**
 * Create a restore point with the wp_options rows about to be deleted.
 *
 * The file is a plugin SQL backup of type "options_snapshot": one INSERT … ON DUPLICATE KEY UPDATE
 * per option, so restoring it puts the options back without touching any other row or table.
 * Best effort: callers keep deleting when it cannot be written.
 *
 * @param string[] $names Option names about to be deleted.
 * @return array<string,mixed>|WP_Error {filename, filepath, size_kb, type, tables, table_count, option_count}
 */
function tsootc_create_options_snapshot( array $names ) {
    global $wpdb;

    $names = array_values( array_unique( array_filter( array_map( 'strval', $names ) ) ) );
    if ( empty( $names ) ) {
        return new WP_Error( 'tsootc_options_snapshot_empty', __( 'No options selected.', 'tso-options-tables-cleaner' ) );
    }

    $backup_dir = tsootc_ensure_backup_dir();
    if ( '' === $backup_dir ) {
        return new WP_Error(
            'tsootc_backup_dir_unavailable',
            __( 'Could not create the backups directory (uploads).', 'tso-options-tables-cleaner' )
        );
    }

    $table    = (string) $wpdb->options;
    $quoted   = tsootc_quote_table_identifier( $table );
    $filename = sanitize_file_name( 'options-snapshot-' . gmdate( 'Y-m-d-H-i-s' ) . '-' . substr( md5( microtime( true ) . '|' . wp_generate_password( 8, false ) ), 0, 8 ) . '.sql' );
    $filepath = trailingslashit( $backup_dir ) . $filename;

    // Names that really exist (the header lists them so the Backups tab can show what a snapshot holds).
    $found_names = array();
    foreach ( array_chunk( $names, 100 ) as $name_chunk ) {
        $name_placeholders = implode( ', ', array_fill( 0, count( $name_chunk ), '%s' ) );
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPlaceholder -- count matches $name_chunk
        $name_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name IN ($name_placeholders)";
        $name_rows  = $wpdb->get_col( $wpdb->prepare( $name_sql, $name_chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        $found_names = array_merge( $found_names, array_map( 'strval', (array) $name_rows ) );
    }
    $found_names = array_values( array_unique( $found_names ) );
    sort( $found_names, SORT_STRING );
    if ( empty( $found_names ) ) {
        return new WP_Error( 'tsootc_options_snapshot_empty', __( 'No options selected.', 'tso-options-tables-cleaner' ) );
    }
    // Keep the header line short: the metadata reader only looks at the first 4 KB of the file.
    $listed_names = array();
    $listed_len   = 0;
    foreach ( $found_names as $found_name ) {
        $listed_len += strlen( (string) wp_json_encode( $found_name ) ) + 1;
        if ( $listed_len > 2800 ) {
            break;
        }
        $listed_names[] = $found_name;
    }

    // Own header: the shared builder only knows full_db / table_snapshot, and a wrong type would make a restore replace whole tables.
    $created_gmt = gmdate( 'Y-m-d H:i:s' );
    $header      = implode(
        "\n",
        array(
            '-- TSO Options & Tables Cleaner Backup',
            '-- TSO Options & Tables Cleaner -- Backup created: ' . $created_gmt,
            '-- TSO Backup Version: 1',
            '-- TSO Backup Plugin Version: ' . ( defined( 'TSOOTC_VERSION' ) ? TSOOTC_VERSION : '' ),
            '-- TSO Backup Type: options_snapshot',
            '-- TSO Backup Scope: selected_options',
            '-- TSO Backup Tables: ' . $table,
            '-- TSO Backup Table Count: 1',
            '-- TSO Backup Created GMT: ' . $created_gmt,
            '-- TSO Backup User: ' . (int) get_current_user_id(),
            '-- TSO Backup Option Count: ' . count( $found_names ),
            '-- TSO Backup Options: ' . wp_json_encode( $listed_names ),
        )
    ) . "\n\nSET NAMES utf8mb4;\n\n";
    if ( false === file_put_contents( $filepath, $header ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- intentional SQL dump write under protected uploads.
        return new WP_Error( 'tsootc_backup_write_failed', __( 'Could not write the backup file.', 'tso-options-tables-cleaner' ) );
    }

    $count = 0;
    foreach ( array_chunk( $names, 100 ) as $chunk ) {
        $placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPlaceholder -- count matches $chunk
        $select_sql = "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name IN ($placeholders)";
        $rows       = $wpdb->get_results( $wpdb->prepare( $select_sql, $chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        if ( empty( $rows ) ) {
            continue;
        }
        $lines = '';
        foreach ( $rows as $row ) {
            $lines .= 'INSERT INTO ' . $quoted . ' (`option_name`, `option_value`, `autoload`) VALUES ('
                . tsootc_sql_dump_value( $row['option_name'] ) . ', '
                . tsootc_sql_dump_value( $row['option_value'] ) . ', '
                . tsootc_sql_dump_value( $row['autoload'] )
                . ') ON DUPLICATE KEY UPDATE `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`);' . "\n";
            ++$count;
        }
        file_put_contents( $filepath, $lines, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- intentional SQL dump write under protected uploads.
    }

    if ( 0 === $count ) {
        wp_delete_file( $filepath );
        return new WP_Error( 'tsootc_options_snapshot_empty', __( 'No options selected.', 'tso-options-tables-cleaner' ) );
    }

    tsootc_prune_options_snapshots( $backup_dir, 30 );

    return array(
        'filename'     => $filename,
        'filepath'     => $filepath,
        'size_kb'      => round( filesize( $filepath ) / 1024, 1 ),
        'type'         => 'options_snapshot',
        'tables'       => array( $table ),
        'table_count'  => 1,
        'option_count' => $count,
    );
}

/**
 * Keep only the newest options snapshots so the backups folder cannot grow without limit.
 *
 * Only files named options-snapshot-*.sql are ever removed.
 *
 * @param string $backup_dir Backups directory.
 * @param int    $keep       Number of snapshots to keep.
 * @return void
 */
function tsootc_prune_options_snapshots( $backup_dir, $keep = 30 ) {
    $files = glob( trailingslashit( $backup_dir ) . 'options-snapshot-*.sql' );
    if ( ! is_array( $files ) || count( $files ) <= $keep ) {
        return;
    }
    usort(
        $files,
        static function ( $a, $b ) {
            return (int) filemtime( $b ) - (int) filemtime( $a );
        }
    );
    foreach ( array_slice( $files, (int) $keep ) as $old_file ) {
        wp_delete_file( $old_file );
    }
}

/**
 * Option names stored in an options snapshot file without a names header (read from its INSERT lines).
 *
 * @param string $path Absolute file path.
 * @return array<int,string>
 */
function tsootc_read_options_snapshot_names( $path ) {
    if ( ! is_string( $path ) || ! is_file( $path ) || (int) filesize( $path ) > 2 * MB_IN_BYTES ) {
        return array();
    }
    $sql = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- small plugin-owned snapshot under protected uploads.
    if ( ! is_string( $sql ) || '' === $sql ) {
        return array();
    }
    $names = array();
    if ( preg_match_all( '~^INSERT INTO\s+\S+\s+\([^)]*\)\s+VALUES\s+\(\'((?:[^\'\\\\]|\\\\.)*)\'~m', $sql, $found ) ) {
        foreach ( $found[1] as $raw_name ) {
            $names[] = stripslashes( (string) $raw_name );
        }
    }
    $names = array_values( array_unique( $names ) );
    sort( $names, SORT_STRING );

    return $names;
}

/**
 * Read plugin metadata from a SQL backup file.
 *
 * @param string $path Absolute file path.
 * @return array<string,mixed>
 */
function tsootc_get_backup_file_metadata( $path ) {
    $meta = array(
        'valid'       => false,
        'can_restore' => false,
        'type'        => 'unknown',
        'tables'      => array(),
        'table_count' => 0,
        'created_gmt' => '',
        'scope'       => '',
        'version'     => '',
        'is_legacy'   => false,
        'source'      => 'external',
        'option_names' => array(),
        'option_count' => 0,
    );

    if ( ! is_string( $path ) || ! file_exists( $path ) || 'sql' !== strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
        return $meta;
    }

    $header_sample = file_get_contents( $path, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a small fixed-size header chunk only to inspect plugin metadata.
    if ( false === $header_sample ) {
        return $meta;
    }

    $lines = preg_split( '/\r\n|\r|\n/', (string) $header_sample );
    $lines = is_array( $lines ) ? array_slice( array_map( 'strval', $lines ), 0, 20 ) : array();

    if ( empty( $lines ) ) {
        return $meta;
    }

    $has_new_header = in_array( '-- TSO Options & Tables Cleaner Backup', $lines, true );

    if ( ! $has_new_header && 0 === strpos( (string) $lines[0], '-- TSO Options & Tables Cleaner -- Backup created:' ) ) {
        $meta['valid']       = true;
        $meta['can_restore'] = true;
        $meta['type']        = 'full_db';
        $meta['scope']       = 'all_tables';
        $meta['is_legacy']   = true;
        $meta['source']      = 'plugin';

        return $meta;
    }

    if ( ! $has_new_header ) {
        return $meta;
    }

    $meta['source'] = 'plugin';

    foreach ( $lines as $line ) {
        if ( preg_match( '/^-- TSO Backup Version:\s*(.+)$/', $line, $match ) ) {
            $meta['version'] = trim( $match[1] );
        } elseif ( preg_match( '/^-- TSO Backup Type:\s*(.+)$/', $line, $match ) ) {
            $meta['type'] = sanitize_key( trim( $match[1] ) );
        } elseif ( preg_match( '/^-- TSO Backup Scope:\s*(.+)$/', $line, $match ) ) {
            $meta['scope'] = sanitize_key( trim( $match[1] ) );
        } elseif ( preg_match( '/^-- TSO Backup Tables:\s*(.+)$/', $line, $match ) ) {
            $raw_tables = trim( $match[1] );
            if ( '*' === $raw_tables ) {
                $meta['tables'] = array( '*' );
            } else {
                $meta['tables'] = array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'trim', explode( ',', $raw_tables ) ) ) ) );
            }
        } elseif ( preg_match( '/^-- TSO Backup Table Count:\s*(\d+)$/', $line, $match ) ) {
            $meta['table_count'] = absint( $match[1] );
        } elseif ( preg_match( '/^-- TSO Backup Created GMT:\s*(.+)$/', $line, $match ) ) {
            $meta['created_gmt'] = trim( $match[1] );
        } elseif ( preg_match( '/^-- TSO Backup Option Count:\s*(\d+)$/', $line, $match ) ) {
            $meta['option_count'] = absint( $match[1] );
        } elseif ( preg_match( '/^-- TSO Backup Options:\s*(\[.*\])$/', $line, $match ) ) {
            $decoded = json_decode( $match[1], true );
            if ( is_array( $decoded ) ) {
                $meta['option_names'] = array_values( array_filter( array_map( 'strval', array_filter( $decoded, 'is_scalar' ) ), 'strlen' ) );
            }
        }
    }

    if ( 'options_snapshot' === $meta['type'] && empty( $meta['option_names'] ) ) {
        // Snapshots made before the header listed the names: read them from the INSERT lines (small files only).
        $meta['option_names'] = tsootc_read_options_snapshot_names( $path );
    }
    if ( 'options_snapshot' === $meta['type'] && (int) $meta['option_count'] < count( $meta['option_names'] ) ) {
        $meta['option_count'] = count( $meta['option_names'] );
    }

    if ( 'full_db' === $meta['type'] ) {
        if ( empty( $meta['tables'] ) ) {
            $meta['tables'] = array( '*' );
        }
        $meta['valid']       = true;
        $meta['can_restore'] = true;
    } elseif ( 'table_snapshot' === $meta['type'] && ! empty( $meta['tables'] ) ) {
        $meta['valid']       = true;
        $meta['can_restore'] = true;
    } elseif ( 'options_snapshot' === $meta['type'] && ! empty( $meta['tables'] ) ) {
        $meta['valid']       = true;
        $meta['can_restore'] = true;
    }

    if ( 0 === (int) $meta['table_count'] ) {
        $meta['table_count'] = '*' === ( $meta['tables'][0] ?? '' ) ? 0 : count( $meta['tables'] );
    }

    return $meta;
}

/**
 * Resolve a backup filename to a safe path inside the backup directory.
 *
 * @param string $file Raw backup filename.
 * @return string
 */
function tsootc_resolve_backup_file_path( $file ) {
    $file = sanitize_file_name( (string) $file );

    if ( '' === $file || 'sql' !== strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) ) ) {
        return '';
    }

    $dirs = tsootc_get_backup_search_dir_paths();
    if ( empty( $dirs ) ) {
        $dirs = array( tsootc_ensure_backup_dir() );
    }
    foreach ( $dirs as $backup_dir ) {
        $backup_dir_real = is_dir( $backup_dir ) ? realpath( $backup_dir ) : false;
        if ( false === $backup_dir_real ) {
            continue;
        }
        $path      = $backup_dir . '/' . $file;
        $path_real = realpath( $path );
        if ( false !== $path_real && 0 === strpos( $path_real, $backup_dir_real . DIRECTORY_SEPARATOR ) ) {
            return $path_real;
        }
    }

    return '';
}

/**
 * Restore a plugin-generated SQL backup file.
 *
 * @param string $path Absolute file path.
 * @return array<string,mixed>|WP_Error
 */
function tsootc_restore_backup_file( $path ) {
    global $wpdb;

    $meta = tsootc_get_backup_file_metadata( $path );
    if ( empty( $meta['can_restore'] ) ) {
        return new WP_Error(
            'tsootc_restore_invalid_file',
            __( 'Only SQL backups generated by this plugin can be restored from here.', 'tso-options-tables-cleaner' )
        );
    }

    if ( function_exists( 'wp_raise_memory_limit' ) ) {
        wp_raise_memory_limit( 'admin' );
    }
    if ( function_exists( 'set_time_limit' ) ) {
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- long restores on shared hosts.
        @set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- best-effort: the function may be disabled by the host
    }

    try {
        $file = new SplFileObject( $path, 'r' );
    } catch ( Exception $e ) {
        return new WP_Error(
            'tsootc_restore_read_failed',
            __( 'Could not read the selected backup file.', 'tso-options-tables-cleaner' )
        );
    }

    $errors   = 0;
    $count    = 0;
    $repaired = 0;
    $buffer   = '';
    $wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    // Stream the dump one line at a time: a full-database SQL file can be tens of MB and
    // loading it whole (plus regex copies) exhausts PHP memory and leaves a half-restored DB.
    // Every statement is a single line (values are escaped) except CREATE TABLE, which spans
    // several lines and ends with a line starting with ")".
    while ( ! $file->eof() ) {
        $line = $file->fgets();
        if ( false === $line ) {
            break;
        }
        $trimmed = trim( $line );
        if ( '' === $buffer && ( '' === $trimmed || 0 === strpos( $trimmed, '--' ) ) ) {
            continue;
        }
        $buffer .= $line;
        if ( ';' !== substr( $trimmed, -1 ) ) {
            continue;
        }
        if ( 0 === strpos( strtoupper( ltrim( $buffer ) ), 'CREATE TABLE ' ) && 0 !== strpos( $trimmed, ')' ) ) {
            continue;
        }

        $stmt   = trim( $buffer );
        $buffer = '';

        // Backups made by 1.4.0-1.4.3 hold wpdb's random placeholder where a "%" was; put the "%" back.
        if ( false !== strpos( $stmt, '{' ) ) {
            $stmt      = preg_replace( '/\{[0-9a-f]{64}\}/', '%', $stmt, -1, $fixed );
            $repaired += (int) $fixed;
        }

        $stmt_upper      = strtoupper( $stmt );
        $is_allowed_stmt = 0 === strpos( $stmt_upper, 'SET FOREIGN_KEY_CHECKS=' )
            || 0 === strpos( $stmt_upper, 'SET NAMES ' )
            || 0 === strpos( $stmt_upper, 'DROP TABLE IF EXISTS ' )
            || 0 === strpos( $stmt_upper, 'CREATE TABLE ' )
            || 0 === strpos( $stmt_upper, 'INSERT INTO ' );
        if ( ! $is_allowed_stmt ) {
            ++$errors;
            continue;
        }

        $wpdb->query( $stmt ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Restore accepts only plugin-generated backups and only executes validated internal statements from that backup format.
        if ( $wpdb->last_error ) {
            ++$errors;
        }
        if ( 'options_snapshot' === $meta['type'] && ! $wpdb->last_error && preg_match( '~^INSERT INTO\s+\S+\s+\([^)]*\)\s+VALUES\s+\(\'((?:[^\'\\\\]|\\\\.)*)\'~', $stmt, $opt_match ) ) {
            wp_cache_delete( stripslashes( $opt_match[1] ), 'options' );
        }
        ++$count;
        if ( 0 === $count % 1000 ) {
            $wpdb->queries = array();
            if ( function_exists( 'set_time_limit' ) ) {
                // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- long restores on shared hosts.
                @set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- best-effort: the function may be disabled by the host
            }
        }
    }
    unset( $file );
    if ( 'options_snapshot' === $meta['type'] ) {
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'notoptions', 'options' );
    }
    $wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    if ( function_exists( 'tsootc_history_reset_caches' ) ) {
        tsootc_history_reset_caches();
    }
    if ( function_exists( 'tsootc_invalidate_stats_cache' ) ) {
        tsootc_invalidate_stats_cache();
    }
    if ( function_exists( 'tsootc_fragmentation_hint_flush_cache' ) ) {
        tsootc_fragmentation_hint_flush_cache();
    }
    if ( 'options_snapshot' === $meta['type'] ) {
        // Only wp_options rows changed: rebuild the options tab, but keep the plugin code-scan index (files on disk are unchanged).
        if ( function_exists( 'tsootc_options_tab_flush_cache' ) ) {
            tsootc_options_tab_flush_cache();
        }
    } elseif ( function_exists( 'tsootc_options_tab_invalidate_cache' ) ) {
        tsootc_options_tab_invalidate_cache();
    }

    return array(
        'errors'   => $errors,
        'repaired' => $repaired,
        'meta'     => $meta,
    );
}

/**
 * Return a translated backup type label for admin UI.
 *
 * @param array<string,mixed> $meta Backup metadata.
 * @return string
 */
function tsootc_get_backup_type_label( $meta ) {
    $type = isset( $meta['type'] ) ? (string) $meta['type'] : 'unknown';

    if ( 'table_snapshot' === $type ) {
        return __( 'Table snapshot', 'tso-options-tables-cleaner' );
    }

    if ( 'options_snapshot' === $type ) {
        return __( 'Options snapshot', 'tso-options-tables-cleaner' );
    }

    if ( 'full_db' === $type && ! empty( $meta['is_legacy'] ) ) {
        return __( 'Legacy full backup', 'tso-options-tables-cleaner' );
    }

    if ( 'full_db' === $type ) {
        return __( 'Full database', 'tso-options-tables-cleaner' );
    }

    return __( 'External or unknown SQL file', 'tso-options-tables-cleaner' );
}

/* ============================================================
   HANDLER BACKUP
   ============================================================ */

/**
 * Stream a backup SQL file as attachment (runs before admin HTML output).
 *
 * @return void
 */
function tsootc_handle_backup_download() {
	if ( ! isset( $_GET['page'] ) || 'tso-options-tables-cleaner' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page gate only
		return;
	}

	$download_arg = tsootc_get_admin_query_arg( TSOOTC_ADMIN_QUERY_DOWNLOAD, TSOOTC_ADMIN_QUERY_DOWNLOAD_LEGACY );
	if ( '' === $download_arg ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to download backups.', 'tso-options-tables-cleaner' ), 403 );
	}

	$dl_nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below
	$dl_ok    = wp_verify_nonce( $dl_nonce, TSOOTC_ADMIN_QUERY_DOWNLOAD ) || wp_verify_nonce( $dl_nonce, TSOOTC_ADMIN_QUERY_DOWNLOAD_LEGACY );
	if ( ! $dl_ok ) {
		wp_die( esc_html__( 'Invalid download link. Refresh the page and try again.', 'tso-options-tables-cleaner' ), 403 );
	}

	$file = sanitize_file_name( $download_arg );
	$path = tsootc_resolve_backup_file_path( $file );
	if ( '' === $path || ! is_readable( $path ) ) {
		wp_die( esc_html__( 'Backup file not found.', 'tso-options-tables-cleaner' ), 404 );
	}

	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}

	nocache_headers();
	header( 'Content-Description: File Transfer' );
	header( 'Content-Type: application/sql; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $file . '"' );
	header( 'Content-Transfer-Encoding: binary' );
	header( 'Content-Length: ' . (string) filesize( $path ) );

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- intentional binary stream for download.
	readfile( $path );
	exit;
}
add_action( 'load-tso-plugins_page_tso-options-tables-cleaner', 'tsootc_handle_backup_download' );
add_action( 'load-tools_page_tso-options-tables-cleaner', 'tsootc_handle_backup_download' ); // legacy Tools URL before redirect.

/**
 * Delete one or more backup SQL files by basename (resolved via backup search paths).
 *
 * @param string[] $files Backup basenames.
 * @return int Number of files deleted.
 */
function tsootc_delete_backup_files( array $files ) {
	$deleted = 0;

	foreach ( $files as $file ) {
		$file = sanitize_file_name( (string) $file );
		if ( '' === $file ) {
			continue;
		}

		$path = tsootc_resolve_backup_file_path( $file );
		if ( '' === $path || ! is_file( $path ) ) {
			continue;
		}

		// wp_delete_file() only returns bool since WP 6.7; on older WP treat disappearance as success.
		wp_delete_file( $path );
		if ( ! file_exists( $path ) ) {
			++$deleted;
		}
	}

	return $deleted;
}

/**
 * Confirmation word required to restore a backup (depends on UI language).
 *
 * @param string|null $lang UI language.
 * @return string
 */
function tsootc_backup_restore_confirm_word( $lang = null ) {
    if ( null === $lang || '' === (string) $lang ) {
        $lang = function_exists( 'tsootc_get_ui_lang' ) ? tsootc_get_ui_lang() : 'ca';
    }
    return 'en' === $lang ? 'RESTORE' : 'RESTAURAR';
}

/**
 * Whether typed restore confirmation matches an accepted word.
 *
 * Accepts both RESTAURAR and RESTORE so mixed-language UIs still work.
 *
 * @param string $typed Typed confirmation.
 * @return bool
 */
function tsootc_backup_restore_confirm_is_valid( $typed ) {
    $typed = strtoupper( trim( (string) $typed ) );
    return in_array( $typed, array( 'RESTAURAR', 'RESTORE' ), true );
}

function tsootc_backup_handler() {
    if ( ! isset( $_GET['page'] ) || $_GET['page'] !== 'tso-options-tables-cleaner' ) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only page check
    if ( ! tsootc_has_admin_post_action() ) return;
    if ( ! current_user_can( 'manage_options' ) ) return;
    if ( ! tsootc_verify_admin_form_nonce() ) return;

    $action = tsootc_get_admin_post_action();
    $lang   = tsootc_get_ui_lang();
    $uid    = get_current_user_id();

    if ( ! in_array( $action, array( 'create_backup', 'delete_backup', 'delete_backups_bulk', 'restore_backup' ), true ) ) {
        return;
    }

    // The result messages are built here, before the screen switches language: use the plugin language
    // (CA / ES / EN) now too, otherwise they would be stored in the WordPress language.
    $tso_ui_locale = function_exists( 'tsootc_get_ui_locale' ) ? tsootc_get_ui_locale() : '';
    if ( in_array( $tso_ui_locale, array( 'ca', 'es_ES', 'en_US' ), true ) && function_exists( 'switch_to_locale' ) ) {
        switch_to_locale( $tso_ui_locale );
        tsootc_load_ui_textdomain( true );
    }

    // Ensure protected uploads dir exists before create (also refreshes .htaccess / web.config).
    if ( 'create_backup' === $action ) {
        tsootc_ensure_backup_dir();
    }

    if ( $action === 'create_backup' ) {
        global $wpdb;
        $tables  = $wpdb->get_col( 'SHOW TABLES' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        $created = tsootc_create_backup_file( $tables, 'full_db' );

        if ( is_wp_error( $created ) ) {
            $msg_text = $created->get_error_message();
            tsootc_set_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_BACKUP_MSG, (string) $uid, array( 'type' => 'warning', 'msg' => $msg_text ), 30 );
            wp_safe_redirect( admin_url( 'admin.php?page=tso-options-tables-cleaner&tab=backup' ) );
            exit;
        }

        $msg_text = sprintf(
            /* translators: 1: text, 2: text */ __( 'Backup created: %1$s (%2$s KB)', 'tso-options-tables-cleaner' ),
            $created['filename'],
            $created['size_kb']
        );
        tsootc_set_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_BACKUP_MSG, (string) $uid, array( 'type' => 'success', 'msg' => $msg_text ), 30 );
        wp_safe_redirect( admin_url( 'admin.php?page=tso-options-tables-cleaner&tab=backup' ) );
        exit;
    }

    if ( $action === 'delete_backup' ) {
        $file = sanitize_file_name( tsootc_get_admin_post_text( 'backup_file' ) );
        if ( '' !== $file && tsootc_delete_backup_files( array( $file ) ) > 0 ) {
            $msg_text = __( 'Backup deleted.', 'tso-options-tables-cleaner' );
            tsootc_set_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_BACKUP_MSG, (string) $uid, array( 'type' => 'success', 'msg' => $msg_text ), 30 );
        } else {
            $msg_text = __( 'Could not delete the backup.', 'tso-options-tables-cleaner' );
            tsootc_set_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_BACKUP_MSG, (string) $uid, array( 'type' => 'warning', 'msg' => $msg_text ), 30 );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=tso-options-tables-cleaner&tab=backup' ) );
        exit;
    }

    if ( $action === 'delete_backups_bulk' ) {
        $files   = tsootc_collect_admin_backup_files_from_request();
        $deleted = tsootc_delete_backup_files( $files );

        if ( empty( $files ) ) {
            $msg_text = __( 'No backups selected.', 'tso-options-tables-cleaner' );
            tsootc_set_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_BACKUP_MSG, (string) $uid, array( 'type' => 'warning', 'msg' => $msg_text ), 30 );
        } elseif ( $deleted > 0 ) {
            if ( 1 === $deleted ) {
                $msg_text = __( '1 backup deleted.', 'tso-options-tables-cleaner' );
            } else {
                $msg_text = sprintf(
                    /* translators: %s: number */ __( '%d backups deleted.', 'tso-options-tables-cleaner' ),
                    $deleted
                );
            }
            tsootc_set_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_BACKUP_MSG, (string) $uid, array( 'type' => 'success', 'msg' => $msg_text ), 30 );
        } else {
            $msg_text = __( 'Could not delete the selected backups.', 'tso-options-tables-cleaner' );
            tsootc_set_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_BACKUP_MSG, (string) $uid, array( 'type' => 'warning', 'msg' => $msg_text ), 30 );
        }

        wp_safe_redirect( admin_url( 'admin.php?page=tso-options-tables-cleaner&tab=backup' ) );
        exit;
    }

    if ( $action === 'restore_backup' ) {
        $confirm_restore = tsootc_get_admin_post_text( 'confirm_restore' );
        $confirm_word    = tsootc_backup_restore_confirm_word( $lang );
        if ( ! tsootc_backup_restore_confirm_is_valid( $confirm_restore ) ) {
            $msg_text = sprintf( /* translators: %s: text */ __( 'Type %s to confirm the restore.', 'tso-options-tables-cleaner' ), $confirm_word );
            tsootc_set_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_BACKUP_MSG, (string) $uid, array( 'type' => 'warning', 'msg' => $msg_text ), 30 );
            wp_safe_redirect( admin_url( 'admin.php?page=tso-options-tables-cleaner&tab=backup' ) );
            exit;
        }

        $file = sanitize_file_name( tsootc_get_admin_post_text( 'backup_file' ) );
        $path = tsootc_resolve_backup_file_path( $file );
        if ( '' === $path ) {
            $msg_text = _x( 'Backup file not found.', 'Backup: file not found message', 'tso-options-tables-cleaner' );
            tsootc_set_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_BACKUP_MSG, (string) $uid, array( 'type' => 'warning', 'msg' => $msg_text ), 30 );
            wp_safe_redirect( admin_url( 'admin.php?page=tso-options-tables-cleaner&tab=backup' ) );
            exit;
        }

        $restored = tsootc_restore_backup_file( $path );
        if ( is_wp_error( $restored ) ) {
            tsootc_set_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_BACKUP_MSG, (string) $uid, array( 'type' => 'warning', 'msg' => $restored->get_error_message() ), 30 );
            wp_safe_redirect( admin_url( 'admin.php?page=tso-options-tables-cleaner&tab=backup' ) );
            exit;
        }

        $errors = isset( $restored['errors'] ) ? (int) $restored['errors'] : 0;
        $meta   = isset( $restored['meta'] ) && is_array( $restored['meta'] ) ? $restored['meta'] : array();

        if ( isset( $meta['type'] ) && 'table_snapshot' === $meta['type'] ) {
            $msg_text = $errors
                ? sprintf(
                    /* translators: %d: number of errors */
                    __( 'Table snapshot restored with %d error(s). Re-check Extra tables detection if needed.', 'tso-options-tables-cleaner' ),
                    $errors
                )
                : __( 'Table snapshot restored successfully. Re-check Extra tables detection if assignments look incomplete.', 'tso-options-tables-cleaner' );
        } elseif ( isset( $meta['type'] ) && 'options_snapshot' === $meta['type'] ) {
            $msg_text = $errors
                ? sprintf(
                    /* translators: %d: number of errors */
                    __( 'Options restored with %d error(s).', 'tso-options-tables-cleaner' ),
                    $errors
                )
                : __( 'Options restored successfully.', 'tso-options-tables-cleaner' );
        } else {
            $msg_text = $errors
                ? sprintf(
                    /* translators: %d: number of errors */
                    __( 'Database restored with %d error(s).', 'tso-options-tables-cleaner' ),
                    $errors
                )
                : __( 'Database restored successfully.', 'tso-options-tables-cleaner' );
        }

        $repaired = isset( $restored['repaired'] ) ? (int) $restored['repaired'] : 0;
        if ( $repaired > 0 ) {
            $msg_text .= ' ' . sprintf(
                /* translators: %d: number of repaired characters */
                __( '%d damaged percent sign(s) from a backup made by an older plugin version were repaired.', 'tso-options-tables-cleaner' ),
                $repaired
            );
        }

        tsootc_set_stored_transient_by_dynamic_id( TSOOTC_STORED_TRANSIENT_DYNAMIC_BACKUP_MSG, (string) $uid, array( 'type' => $errors ? 'warning' : 'success', 'msg' => $msg_text ), 30 );
        wp_safe_redirect( admin_url( 'admin.php?page=tso-options-tables-cleaner&tab=backup' ) );
        exit;
    }

    // Si arriba aquí sense redirect, redirigir igualment per evitar re-POST
    wp_safe_redirect( admin_url( 'admin.php?page=tso-options-tables-cleaner&tab=backup' ) );
    exit;
}
add_action( 'admin_init', 'tsootc_backup_handler' );
