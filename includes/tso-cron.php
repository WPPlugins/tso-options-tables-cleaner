<?php
/**
 * TSO Options & Tables Cleaner — WP-Cron listing and management.
 *
 * @package TSO_Options_Tables_Cleaner
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooks considered WordPress core maintenance (extra confirmation in UI).
 *
 * @return string[]
 */
function tsootc_cron_get_core_hooks() {
	$hooks = array(
		'wp_version_check',
		'wp_update_plugins',
		'wp_update_themes',
		'wp_scheduled_delete',
		'delete_expired_transients',
		'wp_delete_temp_updater_backups',
		'wp_scheduled_auto_draft_delete',
		'wp_scheduled_purge_comments',
		'wp_site_health_scheduled_check',
		'recovery_mode_clean_expired_keys',
		'wp_privacy_delete_old_export_files',
		'wp_update_user_counts',
		'wp_scheduled_revision_delete',
	);
	/**
	 * Filter core cron hook names that require a stronger delete confirmation.
	 *
	 * @param string[] $hooks Hook names.
	 */
	return apply_filters( 'tsootc_cron_core_hooks', $hooks );
}

/**
 * Build a stable id for a cron row.
 *
 * @param string $hook      Hook name.
 * @param int    $timestamp Next run timestamp.
 * @param array  $args      Event arguments.
 * @return string
 */
function tsootc_cron_make_event_id( $hook, $timestamp, $args ) {
	return md5( $hook . '|' . (int) $timestamp . '|' . wp_json_encode( $args ) );
}

/**
 * Insert soft line-break opportunities after underscores in a cron hook name.
 *
 * @param string $hook Hook name.
 * @return string Unescaped hook with U+200B after each underscore (escape with esc_html() before echo).
 */
function tsootc_cron_hook_soft_breaks( $hook ) {
	return str_replace( '_', "_\u{200B}", (string) $hook );
}

/**
 * Recursively sanitize cron event arguments from POST/JSON.
 *
 * Preserves array keys and scalar types so md5(serialize()) still matches
 * WordPress cron event keys used by wp_unschedule_event().
 *
 * @param array $args Decoded arguments.
 * @return array
 */
function tsootc_cron_sanitize_decoded_args( array $args ) {
	$clean = array();
	foreach ( $args as $key => $value ) {
		// Keep original key type (int vs string) for serialize parity with WP-Cron.
		$clean_key = is_int( $key ) ? $key : (string) $key;
		if ( is_string( $clean_key ) ) {
			$clean_key = str_replace( "\0", '', $clean_key );
		}
		if ( is_array( $value ) ) {
			$clean[ $clean_key ] = tsootc_cron_sanitize_decoded_args( $value );
			continue;
		}
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			$clean[ $clean_key ] = $value;
			continue;
		}
		$str = is_string( $value ) ? $value : (string) $value;
		$str = wp_check_invalid_utf8( $str, true );
		$clean[ $clean_key ] = str_replace( "\0", '', $str );
	}
	return $clean;
}

/**
 * Decode args sent from the admin UI (JSON array).
 *
 * @param mixed $raw Raw POST value (string JSON or array).
 * @return array
 */
function tsootc_cron_decode_args( $raw ) {
	if ( is_array( $raw ) ) {
		return tsootc_cron_sanitize_decoded_args( $raw );
	}
	$json = is_string( $raw ) ? wp_unslash( $raw ) : '[]';
	$json = wp_check_invalid_utf8( $json, true );
	if ( '' === $json ) {
		return array();
	}
	$decoded = json_decode( $json, true );
	if ( ! is_array( $decoded ) ) {
		return array();
	}
	return tsootc_cron_sanitize_decoded_args( $decoded );
}

/**
 * Ensure cron API is loaded.
 */
function tsootc_cron_bootstrap() {
	if ( ! function_exists( '_get_cron_array' ) ) {
		require_once ABSPATH . 'wp-includes/cron.php';
	}
}

/**
 * Active plugin file whose folder slug prefixes the hook, longest slug first.
 *
 * @param string $hook Hook name.
 * @return string Plugin basename, or empty.
 */
function tsootc_cron_active_plugin_file_for_hook( $hook ) {
	$hook_l = strtolower( (string) $hook );
	if ( ! preg_match( '/^[a-z0-9_-]{6,80}$/', $hook_l ) ) {
		return '';
	}
	if ( ! function_exists( 'get_plugins' ) || ! function_exists( 'is_plugin_active' ) ) {
		if ( ! is_admin() ) {
			return '';
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( ! function_exists( 'get_plugins' ) || ! function_exists( 'is_plugin_active' ) ) {
		return '';
	}

	$best_len  = 0;
	$best_file = '';
	foreach ( get_plugins() as $plugin_file => $data ) {
		unset( $data );
		$plugin_file = (string) $plugin_file;
		$active      = is_plugin_active( $plugin_file );
		if ( ! $active && is_multisite() && function_exists( 'is_plugin_active_for_network' ) ) {
			$active = is_plugin_active_for_network( $plugin_file );
		}
		if ( ! $active ) {
			continue;
		}

		$dir  = dirname( $plugin_file );
		$slug = ( '.' === $dir ) ? strtolower( basename( $plugin_file, '.php' ) ) : strtolower( $dir );
		if ( strlen( $slug ) < 4 ) {
			continue;
		}
		$slug_u = str_replace( '-', '_', $slug );
		$match  = ( 0 === strpos( $hook_l, $slug . '_' ) )
			|| ( 0 === strpos( $hook_l, $slug . '-' ) )
			|| ( 0 === strpos( $hook_l, $slug_u . '_' ) )
			|| ( 0 === strpos( $hook_l, $slug_u . '-' ) );
		if ( $match && strlen( $slug ) > $best_len ) {
			$best_len  = strlen( $slug );
			$best_file = $plugin_file;
		}
	}

	return $best_file;
}

/**
 * Code roots that can still register this hook: the matching active plugin, theme, or MU plugin.
 *
 * @param string $hook Hook name.
 * @return string[]
 */
function tsootc_cron_listener_roots_for_hook( $hook ) {
	$roots       = array();
	$plugin_file = tsootc_cron_active_plugin_file_for_hook( $hook );
	if ( '' !== $plugin_file ) {
		$dir = dirname( $plugin_file );
		if ( '.' === $dir && function_exists( 'tsootc_get_plugin_file_path' ) ) {
			$roots[] = tsootc_get_plugin_file_path( $plugin_file );
		} elseif ( function_exists( 'tsootc_get_plugin_folder_path' ) ) {
			$roots[] = tsootc_get_plugin_folder_path( strtolower( $dir ) );
		}
	}

	$hook_l = strtolower( (string) $hook );
	if ( function_exists( 'get_stylesheet' ) && function_exists( 'get_theme_root' ) ) {
		$theme_root = wp_normalize_path( (string) get_theme_root() );
		$slugs      = array( (string) get_stylesheet() );
		if ( function_exists( 'get_template' ) ) {
			$slugs[] = (string) get_template();
		}
		foreach ( array_unique( $slugs ) as $slug ) {
			$slug = strtolower( $slug );
			if ( strlen( $slug ) < 4 ) {
				continue;
			}
			$slug_u = str_replace( '-', '_', $slug );
			$match  = ( 0 === strpos( $hook_l, $slug . '_' ) ) || ( 0 === strpos( $hook_l, $slug_u . '_' ) );
			if ( $match && '' !== $theme_root ) {
				$roots[] = $theme_root . '/' . $slug;
			}
		}
	}

	if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
		$mu_files = glob( trailingslashit( WPMU_PLUGIN_DIR ) . '*.php' );
		if ( is_array( $mu_files ) ) {
			foreach ( $mu_files as $mu_file ) {
				$slug = strtolower( basename( (string) $mu_file, '.php' ) );
				if ( strlen( $slug ) >= 4 && 0 === strpos( $hook_l, str_replace( '-', '_', $slug ) . '_' ) ) {
					$roots[] = (string) $mu_file;
				}
			}
		}
	}

	$clean = array();
	foreach ( $roots as $root ) {
		$root = wp_normalize_path( (string) $root );
		if ( '' !== $root && ( is_dir( $root ) || is_file( $root ) ) ) {
			$clean[] = $root;
		}
	}
	return array_values( array_unique( $clean ) );
}

/**
 * PHP files under a plugin, theme, or MU root that can register hooks.
 *
 * Skips asset/test/build folders and stops after 800 files, as the hook scans always did.
 *
 * @param string $root Plugin, theme, or MU file path.
 * @return string[] Normalized absolute paths.
 */
function tsootc_cron_collect_tree_php_files( $root ) {
	$root = wp_normalize_path( (string) $root );
	if ( '' === $root || ( ! is_dir( $root ) && ! is_file( $root ) ) ) {
		return array();
	}

	$files = array();
	if ( is_file( $root ) ) {
		$files[] = $root;
		return $files;
	}

	$skip  = array( 'node_modules', '.git', 'tests', 'test', 'images', 'img', 'languages', 'language', 'js', 'css', 'dist', 'build' );
	$flags = FilesystemIterator::SKIP_DOTS;
	try {
		$iter = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $root, $flags ),
			RecursiveIteratorIterator::LEAVES_ONLY
		);
	} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		return array();
	}
	$seen = 0;
	foreach ( $iter as $fileinfo ) {
		if ( $seen >= 800 ) {
			break;
		}
		if ( ! $fileinfo instanceof SplFileInfo || ! $fileinfo->isFile() ) {
			continue;
		}
		$path = wp_normalize_path( $fileinfo->getPathname() );
		if ( ! tsootc_cron_path_is_inside( $path, $root ) || 'php' !== strtolower( (string) $fileinfo->getExtension() ) ) {
			continue;
		}
		// Only folders inside the root count: a site installed under /test/ or /build/ must not skip every file.
		$relative  = ltrim( substr( $path, strlen( rtrim( $root, '/' ) ) ), '/' );
		$skip_file = false;
		foreach ( explode( '/', $relative ) as $part ) {
			if ( in_array( strtolower( $part ), $skip, true ) ) {
				$skip_file = true;
				break;
			}
		}
		if ( $skip_file ) {
			continue;
		}
		$files[] = $path;
		++$seen;
	}

	return $files;
}

/**
 * Whether PHP under $root registers $hook with add_action/add_filter.
 *
 * Follows class constants (`const DELETE_HOOK = 'hook'` used as `Flusher::DELETE_HOOK`)
 * so a callback attached in another file of the same plugin still counts.
 *
 * @param string $root Plugin, theme, or MU file path.
 * @param string $hook Hook name.
 * @return bool
 */
function tsootc_cron_tree_registers_hook( $root, $hook ) {
	$root = wp_normalize_path( (string) $root );
	$hook = (string) $hook;
	if ( '' === $root || '' === $hook || ( ! is_dir( $root ) && ! is_file( $root ) ) ) {
		return false;
	}

	$files = tsootc_cron_collect_tree_php_files( $root );

	$quoted = array( "'" . $hook . "'", '"' . $hook . '"' );
	$consts = array();
	foreach ( $files as $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin PHP, not a remote request.
		$contents = file_get_contents( $path, false, null, 0, 262144 );
		if ( ! is_string( $contents ) || '' === $contents ) {
			continue;
		}
		$has_literal = false;
		foreach ( $quoted as $needle ) {
			if ( false !== strpos( $contents, $needle ) ) {
				$has_literal = true;
				break;
			}
		}
		if ( ! $has_literal ) {
			continue;
		}
		$listens    = array();
		$unresolved = array();
		$parsed     = tsootc_cron_source_hooks_in_contents( $contents, array(), $unresolved, $listens );
		if ( ! empty( $listens[ $hook ] ) ) {
			return true;
		}
		foreach ( $parsed['consts'] as $const_name => $const_hook ) {
			if ( (string) $const_hook === $hook ) {
				$consts[ (string) $const_name ] = true;
			}
		}
	}

	if ( empty( $consts ) ) {
		return false;
	}

	foreach ( $files as $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin PHP, not a remote request.
		$contents = file_get_contents( $path, false, null, 0, 262144 );
		if ( ! is_string( $contents ) || '' === $contents ) {
			continue;
		}
		foreach ( array_keys( $consts ) as $const_name ) {
			if ( false === strpos( $contents, '::' . $const_name ) ) {
				continue;
			}
			$listens    = array();
			$unresolved = array();
			tsootc_cron_source_hooks_in_contents( $contents, array( $const_name => $hook ), $unresolved, $listens );
			if ( ! empty( $listens[ $hook ] ) ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Whether an active plugin, theme, or MU plugin still registers this hook.
 *
 * Some plugins, including Redirection, call add_action() only on the front end
 * or during WP-Cron. has_action() is then false in wp-admin even though the
 * event is not a leftover.
 *
 * @param string $hook Hook name.
 * @return bool
 */
function tsootc_cron_active_plugin_declares_hook( $hook ) {
	static $cache = array();

	$hook = (string) $hook;
	if ( isset( $cache[ $hook ] ) ) {
		return $cache[ $hook ];
	}

	$state = &tsootc_cron_source_scan_state();
	if ( '' !== $state['sig'] && array_key_exists( $hook, $state['declares'] ) ) {
		$cache[ $hook ] = (bool) $state['declares'][ $hook ];
		return $cache[ $hook ];
	}

	$found = false;
	foreach ( tsootc_cron_listener_roots_for_hook( $hook ) as $root ) {
		if ( tsootc_cron_tree_registers_hook( $root, $hook ) ) {
			$found = true;
			break;
		}
	}

	$cache[ $hook ] = $found;
	if ( '' !== $state['sig'] ) {
		$state['declares'][ $hook ] = $found;
		$state['dirty']             = true;
	}
	return $found;
}

/**
 * True when a detected listener label belongs to code that still loads on this site.
 *
 * @param string $label Plugin, theme, or MU label.
 * @return bool
 */
function tsootc_cron_label_is_running_code( $label ) {
	$label = (string) $label;
	if ( '' === $label ) {
		return false;
	}
	if ( false !== strpos( $label, '(MU)' ) ) {
		return true;
	}
	if ( ! function_exists( 'get_plugins' ) || ! function_exists( 'is_plugin_active' ) ) {
		if ( is_admin() ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}
	if ( function_exists( 'get_plugins' ) && function_exists( 'is_plugin_active' ) ) {
		foreach ( get_plugins() as $plugin_file => $data ) {
			$name = isset( $data['Name'] ) ? (string) $data['Name'] : '';
			if ( $name !== $label ) {
				continue;
			}
			$plugin_file = (string) $plugin_file;
			if ( is_plugin_active( $plugin_file ) ) {
				return true;
			}
			if ( is_multisite() && function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $plugin_file ) ) {
				return true;
			}
		}
	}
	if ( function_exists( 'wp_get_theme' ) ) {
		$theme = wp_get_theme();
		if ( $theme->exists() && (string) $theme->get( 'Name' ) === $label ) {
			return true;
		}
		if ( function_exists( 'get_template' ) && get_template() !== get_stylesheet() ) {
			$parent = wp_get_theme( get_template() );
			if ( $parent->exists() && (string) $parent->get( 'Name' ) === $label ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * How the code under a root uses a cron hook name, judged from the source alone.
 *
 * - `dynamic`: the name appears as data (array entry, constant, argument) in a file that also
 *   calls add_action()/add_filter() with a non-literal hook, so the callback is attached at
 *   runtime and only under some conditions (settings, pending work, front end).
 * - `clears`: the only mentions are wp_clear_scheduled_hook()/wp_unschedule_*() calls, so the
 *   code is removing the event itself and nothing listens to it any more.
 * - `referenced`: mentioned in other ways, but no runtime registration was found.
 * - `none`: not mentioned at all.
 *
 * @param string $root Plugin, theme, or MU file path.
 * @param string $hook Hook name.
 * @return string One of dynamic, clears, referenced, none.
 */
function tsootc_cron_tree_hook_usage( $root, $hook ) {
	$hook = (string) $hook;
	if ( '' === $hook ) {
		return 'none';
	}

	$quoted     = array( "'" . $hook . "'", '"' . $hook . '"' );
	$cleanup_re = '/\b(?:wp_clear_scheduled_hook|wp_unschedule_hook|wp_unschedule_event)\s*\((?:[^()]|\([^()]*\)){0,400}\)/s';
	$dynamic_re = '/\badd_(?:action|filter)\s*\(\s*(?![\'"])/';
	$usage      = 'none';

	foreach ( tsootc_cron_collect_tree_php_files( $root ) as $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin PHP, not a remote request.
		$contents = file_get_contents( $path, false, null, 0, 262144 );
		if ( ! is_string( $contents ) || '' === $contents ) {
			continue;
		}
		$mentioned = false;
		foreach ( $quoted as $needle ) {
			if ( false !== strpos( $contents, $needle ) ) {
				$mentioned = true;
				break;
			}
		}
		if ( ! $mentioned ) {
			continue;
		}

		$without_cleanup = preg_replace( $cleanup_re, '', $contents );
		$without_cleanup = is_string( $without_cleanup ) ? $without_cleanup : $contents;
		$kept            = false;
		foreach ( $quoted as $needle ) {
			if ( false !== strpos( $without_cleanup, $needle ) ) {
				$kept = true;
				break;
			}
		}

		if ( ! $kept ) {
			if ( 'none' === $usage ) {
				$usage = 'clears';
			}
			continue;
		}
		if ( 1 === preg_match( $dynamic_re, $contents ) ) {
			return 'dynamic';
		}
		$usage = 'referenced';
	}

	return $usage;
}

/**
 * Why a cron hook has no listener right now, detected from the installed code (no per-plugin rules).
 *
 * `reason` values:
 * - `conditional`: running code of the owner attaches the callback at runtime, only when needed. Not an orphan.
 * - `plugin_clears`: the owner removes this event in its own code; it is a leftover and safe to delete.
 * - `plugin_unused`: the owner is active but no longer listens to or mentions the hook.
 * - `owner_inactive`: the plugin or theme that owns the hook is installed but not running.
 * - `core_retired`: a WordPress-namespace (`wp_`) hook that core no longer listens to.
 * - `owner_missing`: no installed code claims this hook (usually a removed plugin).
 *
 * @param string $hook Hook name.
 * @return array{reason:string,owner:string}
 */
function tsootc_cron_hook_orphan_info( $hook ) {
	static $cache = array();

	$hook = (string) $hook;
	if ( isset( $cache[ $hook ] ) ) {
		return $cache[ $hook ];
	}

	$owner  = (string) tsootc_cron_detect_hook_source( $hook );
	$reason = 'owner_missing';

	if ( '' === $owner || 'WordPress' === $owner ) {
		if ( 0 === strpos( strtolower( $hook ), 'wp_' ) ) {
			$reason = 'core_retired';
		}
	} elseif ( tsootc_cron_label_is_running_code( $owner ) ) {
		$reason = 'plugin_unused';
		foreach ( tsootc_cron_build_plugin_path_map() as $dir => $name ) {
			if ( (string) $name !== $owner ) {
				continue;
			}
			$usage = tsootc_cron_tree_hook_usage( (string) $dir, $hook );
			if ( 'dynamic' === $usage ) {
				$reason = 'conditional';
			} elseif ( 'clears' === $usage ) {
				$reason = 'plugin_clears';
			}
			break;
		}
	} else {
		$installed = in_array( $owner, array_values( tsootc_cron_build_plugin_path_map() ), true );
		$reason    = $installed ? 'owner_inactive' : 'owner_missing';
	}

	$cache[ $hook ] = array(
		'reason' => $reason,
		'owner'  => $owner,
	);
	return $cache[ $hook ];
}

/**
 * Listener exists now, or running code still registers the hook for cron/front.
 *
 * @param string $hook Hook name.
 * @return bool
 */
function tsootc_cron_hook_has_listener( $hook ) {
	$hook = (string) $hook;
	if ( has_action( $hook ) ) {
		return true;
	}
	if ( tsootc_cron_active_plugin_declares_hook( $hook ) ) {
		return true;
	}

	// No slug in the hook name (for example grunion_* inside Jetpack). Use the source scan.
	if ( '' === tsootc_cron_active_plugin_file_for_hook( $hook ) ) {
		tsootc_cron_detect_hook_from_sources( $hook );
		$state = &tsootc_cron_source_scan_state();
		$owner = isset( $state['listens'][ $hook ] ) ? (string) $state['listens'][ $hook ] : '';
		if ( '' !== $owner && tsootc_cron_label_is_running_code( $owner ) ) {
			return true;
		}
	}

	// Running code that attaches the callback at runtime (settings, pending work) is not an orphan.
	$info = tsootc_cron_hook_orphan_info( $hook );
	return 'conditional' === $info['reason'];
}

/**
 * Flatten WP cron array into rows for the admin table.
 *
 * @return array<int, array<string, mixed>>
 */
function tsootc_cron_collect_events() {
	tsootc_cron_bootstrap();
	$crons = _get_cron_array();
	if ( ! is_array( $crons ) ) {
		$crons = array();
	}

	$now    = time();
	$events = array();
	$core   = tsootc_cron_get_core_hooks();

	foreach ( $crons as $timestamp => $hooks ) {
		if ( ! is_array( $hooks ) ) {
			continue;
		}
		foreach ( $hooks as $hook => $instances ) {
			if ( ! is_array( $instances ) ) {
				continue;
			}
			$hook_name = (string) $hook;
			foreach ( $instances as $data ) {
				if ( ! is_array( $data ) ) {
					continue;
				}
				$args     = isset( $data['args'] ) && is_array( $data['args'] ) ? $data['args'] : array();
				$schedule = ! empty( $data['schedule'] ) ? (string) $data['schedule'] : '';
				$interval = isset( $data['interval'] ) ? (int) $data['interval'] : 0;
				$ts       = (int) $timestamp;

				$has_cb      = tsootc_cron_hook_has_listener( $hook_name );
				$orphan_info = $has_cb ? array( 'reason' => '' ) : tsootc_cron_hook_orphan_info( $hook_name );

				$events[] = array(
					'event_id'    => tsootc_cron_make_event_id( $hook_name, $ts, $args ),
					'hook'        => $hook_name,
					'timestamp'   => $ts,
					'schedule'    => $schedule,
					'interval'    => $interval,
					'args'        => $args,
					'args_json'   => wp_json_encode( $args ),
					'is_overdue'  => $ts < $now,
					'is_core'     => in_array( $hook_name, $core, true ),
					'is_recurring' => '' !== $schedule,
					'has_callback' => $has_cb,
					'orphan_reason' => $has_cb ? '' : $orphan_info['reason'],
				);
			}
		}
	}

	usort(
		$events,
		static function ( $a, $b ) {
			return (int) $a['timestamp'] <=> (int) $b['timestamp'];
		}
	);

	tsootc_cron_source_scan_persist();

	return $events;
}

/**
 * Paused events stored by this plugin.
 *
 * @return array<int, array<string, mixed>>
 */
function tsootc_cron_get_paused_events() {
	$paused = tsootc_get_stored_option_by_id( TSOOTC_STORED_OPTION_CRON_PAUSED_EVENTS, array() );
	return is_array( $paused ) ? $paused : array();
}

/**
 * Persist paused events.
 *
 * @param array<int, array<string, mixed>> $paused Paused rows.
 */
function tsootc_cron_save_paused_events( $paused ) {
	tsootc_update_stored_option_by_id( TSOOTC_STORED_OPTION_CRON_PAUSED_EVENTS, array_values( $paused ), false );
}

/**
 * Exact cron hook → plugin label (known TSO and third-party hooks).
 *
 * @return array<string, string>
 */
function tsootc_cron_get_known_hook_labels() {
	$known = array(
		'tsootc_auto_clean_cron_hook' => 'TSO Options & Tables Cleaner',
		'tsoliin_cron_scan'          => 'TSO Link Inspector',
		'tsoliin_cron_check'         => 'TSO Link Inspector',
		'tsoliin_bg_check_step'      => 'TSO Link Inspector',
		'tsoimma_history_purge'      => 'TSO Image Master',
		'tsoimma_process_thumbnails' => 'TSO Image Master',
	);

	/**
	 * Filter known cron hook labels (exact hook name → display label).
	 *
	 * @param array<string, string> $known Hook name => label.
	 */
	return apply_filters( 'tsootc_cron_known_hook_labels', $known );
}

/**
 * Plugin directory path → plugin name (longest path first).
 *
 * @return array<string, string>
 */
function tsootc_cron_build_plugin_path_map() {
	static $map = null;
	if ( null !== $map ) {
		return $map;
	}

	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$map = array();
	foreach ( get_plugins() as $plugin_file => $data ) {
		$name = isset( $data['Name'] ) ? (string) $data['Name'] : '';
		if ( '' === $name ) {
			continue;
		}
		$dir = dirname( $plugin_file );
		if ( '.' === $dir ) {
			$path_key = function_exists( 'tsootc_get_plugin_file_path' ) ? tsootc_get_plugin_file_path( $plugin_file ) : '';
		} else {
			$path_key = function_exists( 'tsootc_get_plugin_folder_path' ) ? tsootc_get_plugin_folder_path( $dir ) : '';
		}
		$path_key = tsootc_cron_normalize_existing_path( $path_key );
		if ( '' === $path_key ) {
			continue;
		}
		$map[ $path_key ] = $name;
	}

	uksort(
		$map,
		static function ( $a, $b ) {
			return strlen( $b ) <=> strlen( $a );
		}
	);

	return $map;
}

/**
 * Installed plugin folder slug → plugin display name.
 *
 * @return array<string, string> Lowercase slug => Name.
 */
function tsootc_cron_get_installed_plugin_slug_index() {
	static $index = null;
	if ( null !== $index ) {
		return $index;
	}

	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$index = array();
	foreach ( get_plugins() as $plugin_file => $data ) {
		$name = isset( $data['Name'] ) ? (string) $data['Name'] : '';
		if ( '' === $name ) {
			continue;
		}
		$dir = dirname( $plugin_file );
		if ( '.' === $dir ) {
			$slug = strtolower( basename( $plugin_file, '.php' ) );
		} else {
			$slug = strtolower( $dir );
		}
		$index[ $slug ] = $name;
	}

	uksort(
		$index,
		static function ( $a, $b ) {
			return strlen( $b ) <=> strlen( $a );
		}
	);

	return $index;
}

/**
 * Resolve plugin folder slug(s) to an installed plugin name or readable label.
 *
 * @param string|array<int, string> $slugs One or more folder slugs.
 * @return string
 */
function tsootc_cron_resolve_plugin_slugs( $slugs ) {
	$slugs = is_array( $slugs ) ? $slugs : array( (string) $slugs );
	$index = tsootc_cron_get_installed_plugin_slug_index();

	foreach ( $slugs as $slug ) {
		$slug = strtolower( sanitize_file_name( (string) $slug ) );
		if ( '' === $slug ) {
			continue;
		}
		if ( isset( $index[ $slug ] ) ) {
			return (string) $index[ $slug ];
		}
	}

	foreach ( $slugs as $slug ) {
		$slug = strtolower( sanitize_file_name( (string) $slug ) );
		if ( '' === $slug ) {
			continue;
		}
		return ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
	}

	return '';
}

/**
 * Get the source file for a registered hook callback.
 *
 * @param mixed $callback Hook callback.
 * @return string Normalized absolute path or empty.
 */
function tsootc_cron_callback_source_file( $callback ) {
	if ( null === $callback ) {
		return '';
	}

	try {
		if ( is_string( $callback ) ) {
			return tsootc_cron_string_callback_source_file( $callback );
		}

		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && is_string( $callback[1] ) ) {
			if ( is_object( $callback[0] ) ) {
				$ref = new ReflectionMethod( $callback[0], $callback[1] );
			} elseif ( is_string( $callback[0] ) && class_exists( $callback[0] ) ) {
				$ref = new ReflectionMethod( $callback[0], $callback[1] );
			} else {
				return '';
			}
			return tsootc_cron_reflection_file( $ref );
		}

		if ( $callback instanceof Closure ) {
			return tsootc_cron_reflection_file( new ReflectionFunction( $callback ) );
		}
	} catch ( ReflectionException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		return '';
	}

	return '';
}

/**
 * Source file for a string callback, including namespaced Class::method callables.
 *
 * Jetpack Forms registers grunion_scheduled_delete as
 * '\Automattic\Jetpack\Forms\ContactForm\Util::grunion_delete_old_spam'.
 * ReflectionFunction rejects that shape, so the hook looked unknown.
 *
 * @param string $callback Callback string.
 * @return string
 */
function tsootc_cron_string_callback_source_file( $callback ) {
	$callback = ltrim( (string) $callback, '\\' );
	if ( '' === $callback ) {
		return '';
	}

	if ( false !== strpos( $callback, '::' ) ) {
		$parts  = explode( '::', $callback, 2 );
		$class  = isset( $parts[0] ) ? $parts[0] : '';
		$method = isset( $parts[1] ) ? $parts[1] : '';
		if ( '' === $class || '' === $method || ! class_exists( $class ) ) {
			return '';
		}
		return tsootc_cron_reflection_file( new ReflectionMethod( $class, $method ) );
	}

	if ( ! function_exists( $callback ) && ! is_callable( $callback ) ) {
		return '';
	}

	return tsootc_cron_reflection_file( new ReflectionFunction( $callback ) );
}

/**
 * Normalized path from a reflection object, or empty when PHP has no file.
 *
 * @param ReflectionFunctionAbstract $ref Reflection of the callback.
 * @return string
 */
function tsootc_cron_reflection_file( ReflectionFunctionAbstract $ref ) {
	$file = $ref->getFileName();
	if ( ! is_string( $file ) || '' === $file ) {
		return '';
	}
	return tsootc_cron_normalize_existing_path( $file );
}

/**
 * Normalize a path and resolve it when the file or directory exists.
 *
 * @param string $path Absolute or relative path.
 * @return string
 */
function tsootc_cron_normalize_existing_path( $path ) {
	$path = wp_normalize_path( (string) $path );
	if ( '' === $path ) {
		return '';
	}
	$real = realpath( $path );
	if ( is_string( $real ) && '' !== $real ) {
		return wp_normalize_path( $real );
	}
	return $path;
}

/**
 * Whether $file is $dir or a file inside it.
 *
 * @param string $file Normalized file path.
 * @param string $dir  Normalized directory or file path.
 * @return bool
 */
function tsootc_cron_path_is_inside( $file, $dir ) {
	$file = wp_normalize_path( (string) $file );
	$dir  = rtrim( wp_normalize_path( (string) $dir ), '/' );
	if ( '' === $file || '' === $dir ) {
		return false;
	}
	if ( 0 === strcasecmp( $file, $dir ) ) {
		return true;
	}
	return strlen( $file ) > strlen( $dir ) && 0 === stripos( $file, $dir . '/' );
}

/**
 * Collect source files from all callbacks registered on a hook.
 *
 * @param string $hook Hook name.
 * @return string[]
 */
function tsootc_cron_get_hook_callback_files( $hook ) {
	global $wp_filter;

	$files = array();
	if ( ! isset( $wp_filter[ $hook ] ) ) {
		return $files;
	}

	$hook_obj = $wp_filter[ $hook ];
	$groups   = array();

	if ( $hook_obj instanceof WP_Hook ) {
		$groups = $hook_obj->callbacks;
	} elseif ( is_array( $hook_obj ) ) {
		$groups = $hook_obj;
	}

	foreach ( $groups as $callbacks ) {
		if ( ! is_array( $callbacks ) ) {
			continue;
		}
		foreach ( $callbacks as $cb ) {
			$fn = is_array( $cb ) && isset( $cb['function'] ) ? $cb['function'] : null;
			$file = tsootc_cron_callback_source_file( $fn );
			if ( '' !== $file ) {
				$files[] = $file;
			}
		}
	}

	return array_values( array_unique( $files ) );
}

/**
 * Map an absolute file path to a plugin, theme, or WordPress core label.
 *
 * @param string $file Normalized file path.
 * @return string
 */
function tsootc_cron_plugin_label_from_path( $file ) {
	$file = tsootc_cron_normalize_existing_path( $file );
	if ( '' === $file ) {
		return '';
	}

	foreach ( tsootc_cron_build_plugin_path_map() as $dir => $name ) {
		if ( tsootc_cron_path_is_inside( $file, $dir ) ) {
			return (string) $name;
		}
	}

	$mu_dir = tsootc_cron_normalize_existing_path( WPMU_PLUGIN_DIR );
	if ( tsootc_cron_path_is_inside( $file, $mu_dir ) ) {
		return ucwords( str_replace( array( '-', '_' ), ' ', basename( $file, '.php' ) ) ) . ' (MU)';
	}

	$wp_includes = tsootc_cron_normalize_existing_path( ABSPATH . 'wp-includes' );
	$wp_admin    = tsootc_cron_normalize_existing_path( ABSPATH . 'wp-admin' );
	if ( tsootc_cron_path_is_inside( $file, $wp_includes ) || tsootc_cron_path_is_inside( $file, $wp_admin ) ) {
		return 'WordPress';
	}

	$themes_dir = tsootc_cron_normalize_existing_path( get_theme_root() );
	if ( tsootc_cron_path_is_inside( $file, $themes_dir ) ) {
		$relative = ltrim( substr( $file, strlen( rtrim( $themes_dir, '/' ) ) ), '/' );
		$parts    = explode( '/', $relative );
		$slug     = $parts[0] ?? '';
		if ( '' !== $slug ) {
			$theme = wp_get_theme( $slug );
			if ( $theme->exists() ) {
				return (string) $theme->get( 'Name' );
			}
			return ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
		}
	}

	return '';
}

/**
 * Match hook name against prefix maps (longest prefix wins).
 *
 * @param string $hook   Hook name.
 * @param array  $prefix_map Prefix => label or slug.
 * @param bool   $resolve_slugs When true, slug hints are resolved to installed plugin names.
 * @return string
 */
function tsootc_cron_match_prefix_map( $hook, array $prefix_map, $resolve_slugs = false ) {
	if ( empty( $prefix_map ) ) {
		return '';
	}

	$keys = array_keys( $prefix_map );
	usort(
		$keys,
		static function ( $a, $b ) {
			return strlen( (string) $b ) <=> strlen( (string) $a );
		}
	);

	$hook = (string) $hook;
	foreach ( $keys as $prefix ) {
		$prefix = (string) $prefix;
		if ( '' === $prefix ) {
			continue;
		}
		if ( 0 !== strpos( $hook, $prefix ) && $hook !== rtrim( $prefix, '_' ) ) {
			continue;
		}

		$mapped = $prefix_map[ $prefix ];
		if ( $resolve_slugs ) {
			return tsootc_cron_resolve_plugin_slugs( $mapped );
		}

		return is_array( $mapped ) ? tsootc_cron_resolve_plugin_slugs( $mapped ) : (string) $mapped;
	}

	return '';
}

/**
 * Match hook name against installed plugin folder slugs embedded in the hook.
 *
 * @param string $hook Hook name.
 * @return string
 */
function tsootc_cron_match_hook_to_installed_slug( $hook ) {
	$hook_l = strtolower( (string) $hook );

	foreach ( tsootc_cron_get_installed_plugin_slug_index() as $slug => $name ) {
		if ( strlen( $slug ) < 4 ) {
			continue;
		}

		$slug_u = str_replace( '-', '_', $slug );

		if (
			$hook_l === $slug
			|| $hook_l === $slug_u
			|| 0 === strpos( $hook_l, $slug . '_' )
			|| 0 === strpos( $hook_l, $slug . '-' )
			|| 0 === strpos( $hook_l, $slug_u . '_' )
			|| 0 === strpos( $hook_l, $slug_u . '-' )
		) {
			return (string) $name;
		}

		if ( preg_match( '/[_-]' . preg_quote( $slug, '/' ) . '([_-]|$)/', $hook_l ) ) {
			return (string) $name;
		}
	}

	return '';
}

/**
 * Detect plugin/source label for a cron hook (auto-detection).
 *
 * @param string $hook Hook name.
 * @return string Display label or empty when unknown.
 */
function tsootc_cron_detect_hook_source( $hook ) {
	static $cache = array();

	$hook = (string) $hook;
	if ( isset( $cache[ $hook ] ) ) {
		return $cache[ $hook ];
	}

	$label = '';

	$known = tsootc_cron_get_known_hook_labels();
	if ( isset( $known[ $hook ] ) ) {
		$label = (string) $known[ $hook ];
	}

	if ( '' === $label && in_array( $hook, tsootc_cron_get_core_hooks(), true ) ) {
		$label = 'WordPress';
	}

	if ( '' === $label ) {
		foreach ( tsootc_cron_get_hook_callback_files( $hook ) as $file ) {
			$from_file = tsootc_cron_plugin_label_from_path( $file );
			if ( '' !== $from_file ) {
				$label = $from_file;
				break;
			}
		}
	}

	if ( '' === $label && function_exists( 'tsootc_get_option_prefix_slug_hints' ) ) {
		$label = tsootc_cron_match_prefix_map( $hook, tsootc_get_option_prefix_slug_hints(), true );
	}

	if ( '' === $label && function_exists( 'tsootc_get_prefix_map' ) ) {
		$label = tsootc_cron_match_prefix_map( $hook, tsootc_get_prefix_map(), false );
	}

	if ( '' === $label && preg_match( '/^check_plugin_updates-([a-z0-9_-]+)$/i', $hook, $matches ) ) {
		$label = tsootc_cron_resolve_plugin_slugs( array( $matches[1] ) );
	}

	if ( '' === $label ) {
		$label = tsootc_cron_match_hook_to_installed_slug( $hook );
	}

	if ( '' === $label ) {
		$label = tsootc_cron_detect_hook_from_sources( $hook );
	}

	if ( '' === $label ) {
		$label = tsootc_cron_guess_source_label_legacy( $hook );
	}

	/**
	 * Filter the detected cron hook source label.
	 *
	 * @param string $label Detected label (may be empty).
	 * @param string $hook  Cron hook name.
	 */
	$label = (string) apply_filters( 'tsootc_cron_hook_source_label', $label, $hook );

	$cache[ $hook ] = $label;
	return $label;
}

/**
 * Directories skipped while searching plugin code for a cron hook.
 *
 * `jetpack_vendor` stays readable: Jetpack ships Forms there, not under `vendor`.
 *
 * @param string $name Directory name.
 * @return bool
 */
function tsootc_cron_source_scan_skip_dir( $name ) {
	$name = strtolower( (string) $name );
	return in_array(
		$name,
		array(
			'node_modules',
			'.git',
			'assets',
			'languages',
			'language',
			'tests',
			'test',
			'js',
			'css',
			'images',
			'img',
			'dist',
			'build',
			'vendor',
		),
		true
	);
}

/**
 * Roots whose PHP can register or schedule cron hooks.
 *
 * @return string[]
 */
function tsootc_cron_source_scan_roots() {
	$roots   = array();
	$plugins = function_exists( 'tsootc_get_plugins_directory' ) ? tsootc_get_plugins_directory() : '';
	if ( '' !== $plugins && is_dir( $plugins ) ) {
		$roots[] = $plugins;
	}
	if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
		$roots[] = WPMU_PLUGIN_DIR;
	}
	if ( function_exists( 'get_theme_root' ) ) {
		$themes = get_theme_root();
		if ( is_string( $themes ) && '' !== $themes && is_dir( $themes ) ) {
			$roots[] = $themes;
		}
	}
	return $roots;
}

/**
 * In-request cache of hook → label found in plugin/theme sources.
 *
 * @return array{sig:string,hooks:array<string,string>,listens:array<string,string>,declares:array<string,bool>,deadline:float,files:int,dirty:bool}
 */
function &tsootc_cron_source_scan_state() {
	static $state = null;
	if ( null !== $state ) {
		return $state;
	}

	$sig    = function_exists( 'tsootc_codescan_build_inventory_sig' ) ? (string) tsootc_codescan_build_inventory_sig() : '';
	$hooks  = array();
	$cached = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_CRON_HOOK_SOURCES );
	if ( is_array( $cached ) && (string) ( $cached['sig'] ?? '' ) === $sig && isset( $cached['hooks'] ) && is_array( $cached['hooks'] ) ) {
		foreach ( $cached['hooks'] as $name => $label ) {
			if ( is_string( $name ) && is_string( $label ) ) {
				$hooks[ $name ] = $label;
			}
		}
	}

	$listens = array();
	if ( is_array( $cached ) && isset( $cached['listens'] ) && is_array( $cached['listens'] ) && (string) ( $cached['sig'] ?? '' ) === $sig ) {
		foreach ( $cached['listens'] as $name => $label ) {
			if ( is_string( $name ) && is_string( $label ) ) {
				$listens[ $name ] = $label;
			}
		}
	}

	$declares = array();
	if ( '' !== $sig && is_array( $cached ) && isset( $cached['declares'] ) && is_array( $cached['declares'] ) && (string) ( $cached['sig'] ?? '' ) === $sig ) {
		foreach ( $cached['declares'] as $name => $flag ) {
			if ( is_string( $name ) ) {
				$declares[ $name ] = (bool) $flag;
			}
		}
	}

	$state = array(
		'sig'      => $sig,
		'hooks'    => $hooks,
		'listens'  => $listens,
		'declares' => $declares,
		'deadline' => 0.0,
		'files'    => 0,
		'dirty'    => false,
	);
	return $state;
}

/**
 * Remember a source label for a hook. A confirmed label is not replaced by a miss.
 *
 * @param string $hook  Hook name.
 * @param string $label Display label, empty when a full scan found nothing.
 * @return void
 */
function tsootc_cron_source_scan_remember( $hook, $label ) {
	$state = &tsootc_cron_source_scan_state();
	$hook  = (string) $hook;
	$label = (string) $label;
	if ( '' === $hook ) {
		return;
	}
	if ( isset( $state['hooks'][ $hook ] ) && '' !== (string) $state['hooks'][ $hook ] ) {
		return;
	}
	if ( isset( $state['hooks'][ $hook ] ) && (string) $state['hooks'][ $hook ] === $label ) {
		return;
	}
	$state['hooks'][ $hook ] = $label;
	$state['dirty']          = true;
}

/**
 * Persist hook labels found in source until the plugin inventory changes.
 *
 * @return void
 */
function tsootc_cron_source_scan_persist() {
	$state = &tsootc_cron_source_scan_state();
	if ( empty( $state['dirty'] ) ) {
		return;
	}
	tsootc_set_stored_transient_by_id(
		TSOOTC_STORED_TRANSIENT_CRON_HOOK_SOURCES,
		array(
			'sig'      => (string) $state['sig'],
			'hooks'    => $state['hooks'],
			'listens'  => $state['listens'],
			'declares' => isset( $state['declares'] ) && is_array( $state['declares'] ) ? $state['declares'] : array(),
		),
		DAY_IN_SECONDS
	);
	$state['dirty'] = false;
}

/**
 * Hook names owned by one PHP file, scored by how they are used.
 *
 * Score 3: the file schedules the hook. Score 2: it registers or clears it.
 * Score 1: it only checks whether the hook is scheduled.
 * Class constants (`const HOOK = 'name'` used as `self::HOOK` or `Class::HOOK`) count as that name.
 *
 * @param string $contents     File contents.
 * @param array  $known_consts Const name => hook, from other files of the same plugin.
 * @param array  $unresolved   Const names used before they are defined. Passed by reference.
 * @param array  $listens      Filled with hooks passed to add_action/add_filter. Passed by reference.
 * @return array Scores and constants found in this file.
 */
function tsootc_cron_source_hooks_in_contents( $contents, array $known_consts = array(), array &$unresolved = array(), array &$listens = array() ) {
	$found     = array();
	$consts    = $known_consts;
	$contents  = (string) $contents;
	$const_re  = '/\bconst\s+([A-Z][A-Z0-9_]*)\s*=\s*([\'"])([A-Za-z_][A-Za-z0-9_-]{5,80})\2/';
	$define_re = '/\bdefine\s*\(\s*([\'"])([A-Z][A-Z0-9_]*)\1\s*,\s*([\'"])([A-Za-z_][A-Za-z0-9_-]{5,80})\3/';
	if ( preg_match_all( $const_re, $contents, $const_matches, PREG_SET_ORDER ) ) {
		foreach ( $const_matches as $const_match ) {
			$consts[ $const_match[1] ] = $const_match[3];
		}
	}
	if ( preg_match_all( $define_re, $contents, $define_matches, PREG_SET_ORDER ) ) {
		foreach ( $define_matches as $define_match ) {
			$consts[ $define_match[2] ] = $define_match[4];
		}
	}

	$empty = array(
		'scores' => $found,
		'consts' => $consts,
	);
	// One level of nested parentheses, so wp_next_scheduled() does not swallow the following wp_schedule_event().
	$pattern = '/\b(wp_schedule_event|wp_schedule_single_event|wp_reschedule_event|wp_next_scheduled|wp_get_scheduled_event|wp_clear_scheduled_hook|wp_unschedule_hook|wp_unschedule_event|add_action|add_filter)\s*\(((?:[^()]|\([^()]*\)){0,400})\)/s';
	if ( ! preg_match_all( $pattern, $contents, $matches, PREG_SET_ORDER ) ) {
		return $empty;
	}

	$schedules  = array( 'hourly', 'twicedaily', 'daily', 'weekly', 'monthly' );
	$strong     = array( 'wp_schedule_event', 'wp_schedule_single_event', 'wp_reschedule_event' );
	$weak       = array( 'wp_next_scheduled', 'wp_get_scheduled_event' );
	$listen_fns = array( 'add_action', 'add_filter' );

	foreach ( $matches as $match ) {
		$fn        = (string) $match[1];
		$score     = 2;
		$is_listen = in_array( $fn, $listen_fns, true );
		if ( in_array( $fn, $strong, true ) ) {
			$score = 3;
		} elseif ( in_array( $fn, $weak, true ) ) {
			$score = 1;
		}

		$names = array();
		if ( preg_match_all( '/[\'"]([A-Za-z_][A-Za-z0-9_-]{5,80})[\'"]/', (string) $match[2], $quoted ) ) {
			foreach ( $quoted[1] as $quoted_name ) {
				$names[] = (string) $quoted_name;
			}
		}
		if ( preg_match_all( '/::([A-Z][A-Z0-9_]*)\b/', (string) $match[2], $refs ) ) {
			foreach ( $refs[1] as $const_name ) {
				$const_name = (string) $const_name;
				if ( isset( $consts[ $const_name ] ) ) {
					$names[] = (string) $consts[ $const_name ];
				} else {
					$unresolved[ $const_name ][] = array(
						'score'   => $score,
						'listens' => $is_listen,
					);
				}
			}
		}

		foreach ( array_unique( $names ) as $name ) {
			if ( in_array( strtolower( (string) $name ), $schedules, true ) ) {
				continue;
			}
			if ( ! isset( $found[ $name ] ) || $score > $found[ $name ] ) {
				$found[ $name ] = $score;
			}
			if ( $is_listen ) {
				$listens[ $name ] = true;
			}
		}
	}

	return array(
		'scores' => $found,
		'consts' => $consts,
	);
}

/**
 * Read one PHP file and score the target hook. Sibling hooks in that file are cached.
 *
 * @param string $path   Absolute file path.
 * @param string $target Hook being resolved.
 * @return array{score:int,label:string}
 */
function tsootc_cron_source_scan_file( $path, $target ) {
	$empty = array(
		'score' => 0,
		'label' => '',
	);
	$state = &tsootc_cron_source_scan_state();
	++$state['files'];

	if ( ! is_readable( $path ) ) {
		return $empty;
	}
	$max      = defined( 'TSOOTC_CODESCAN_MAX_FILE_BYTES' ) ? (int) TSOOTC_CODESCAN_MAX_FILE_BYTES : 262144;
	$contents = file_get_contents( $path, false, null, 0, $max ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	if ( ! is_string( $contents ) || '' === $contents || false === strpos( $contents, $target ) ) {
		return $empty;
	}

	$listens    = array();
	$unresolved = array();
	$parsed     = tsootc_cron_source_hooks_in_contents( $contents, array(), $unresolved, $listens );
	$owned      = $parsed['scores'];
	if ( ! isset( $owned[ $target ] ) ) {
		return $empty;
	}

	$label = tsootc_cron_plugin_label_from_path( $path );
	if ( '' === $label ) {
		return $empty;
	}

	foreach ( $owned as $name => $score ) {
		if ( (int) $score >= 2 && (string) $name !== $target ) {
			tsootc_cron_source_scan_remember( (string) $name, $label );
		}
	}
	foreach ( $listens as $name => $is_listener ) {
		if ( ! $is_listener || '' === (string) $name ) {
			continue;
		}
		if ( ! isset( $state['listens'][ $name ] ) || '' === (string) $state['listens'][ $name ] ) {
			$state['listens'][ $name ] = $label;
			$state['dirty']            = true;
		}
	}

	return array(
		'score' => (int) $owned[ $target ],
		'label' => $label,
	);
}

/**
 * Walk one root until the target hook is scheduled or registered.
 *
 * @param string $root   Directory.
 * @param string $target Hook name.
 * @return array{score:int,label:string}
 */
function tsootc_cron_source_scan_root( $root, $target ) {
	$result = array(
		'score' => 0,
		'label' => '',
	);
	$state  = &tsootc_cron_source_scan_state();
	$root   = tsootc_cron_normalize_existing_path( $root );
	if ( '' === $root || ! is_dir( $root ) ) {
		return $result;
	}

	$self = defined( 'TSOOTC_PATH' ) ? tsootc_cron_normalize_existing_path( TSOOTC_PATH ) : '';

	try {
		$directory = new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS );
		$filter    = new RecursiveCallbackFilterIterator(
			$directory,
			static function ( $current ) {
				if ( ! ( $current instanceof SplFileInfo ) ) {
					return false;
				}
				if ( $current->isDir() ) {
					return ! tsootc_cron_source_scan_skip_dir( $current->getFilename() );
				}
				$name = $current->getFilename();
				return $current->isFile() && '.php' === strtolower( substr( (string) $name, -4 ) );
			}
		);
		$iterator  = new RecursiveIteratorIterator( $filter, RecursiveIteratorIterator::LEAVES_ONLY );
	} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		return $result;
	}

	foreach ( $iterator as $file ) {
		if ( microtime( true ) > $state['deadline'] || $state['files'] >= 4000 ) {
			break;
		}
		if ( ! ( $file instanceof SplFileInfo ) ) {
			continue;
		}
		$path = wp_normalize_path( $file->getPathname() );
		if ( '' !== $self && tsootc_cron_path_is_inside( $path, $self ) ) {
			continue;
		}
		$hit = tsootc_cron_source_scan_file( $path, $target );
		if ( $hit['score'] > $result['score'] && '' !== $hit['label'] ) {
			$result = $hit;
		}
		if ( $result['score'] >= 2 ) {
			break;
		}
	}

	return $result;
}

/**
 * Find which installed plugin or theme schedules or registers a cron hook.
 *
 * Used when the callback is not loaded on this request (inactive module) and the
 * hook name does not share the plugin folder slug, as with grunion_* inside Jetpack.
 *
 * @param string $hook Hook name.
 * @return string
 */
function tsootc_cron_detect_hook_from_sources( $hook ) {
	$hook = (string) $hook;
	if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_-]{5,80}$/', $hook ) ) {
		return '';
	}

	$state = &tsootc_cron_source_scan_state();
	if ( isset( $state['hooks'][ $hook ] ) && array_key_exists( $hook, $state['listens'] ) ) {
		return (string) $state['hooks'][ $hook ];
	}

	if ( $state['deadline'] <= 0 ) {
		$state['deadline'] = microtime( true ) + 8.0;
	}

	$best_label = '';
	$best_score = 0;
	$finished   = true;
	foreach ( tsootc_cron_source_scan_roots() as $root ) {
		$hit = tsootc_cron_source_scan_root( $root, $hook );
		if ( $hit['score'] > $best_score && '' !== $hit['label'] ) {
			$best_score = $hit['score'];
			$best_label = $hit['label'];
		}
		if ( $best_score >= 2 ) {
			$finished = false;
			break;
		}
		if ( microtime( true ) > $state['deadline'] || $state['files'] >= 4000 ) {
			$finished = false;
			break;
		}
	}

	$label = ( $best_score >= 2 || $finished ) ? $best_label : '';
	if ( '' !== $best_label && empty( $state['listens'][ $hook ] ) ) {
		$owner_root = '';
		foreach ( tsootc_cron_build_plugin_path_map() as $dir => $name ) {
			if ( (string) $name === $best_label ) {
				$owner_root = (string) $dir;
				break;
			}
		}
		if ( '' !== $owner_root && tsootc_cron_tree_registers_hook( $owner_root, $hook ) ) {
			$state['listens'][ $hook ] = $best_label;
			$state['dirty']            = true;
		}
	}
	if ( ( '' !== $label || $finished ) && ! array_key_exists( $hook, $state['listens'] ) ) {
		$state['listens'][ $hook ] = '';
		$state['dirty']            = true;
	}
	if ( '' !== $label || $finished ) {
		tsootc_cron_source_scan_remember( $hook, $label );
		tsootc_cron_source_scan_persist();
	}
	return $label;
}

/**
 * Legacy prefix shortcuts (fallback when auto-detection finds nothing).
 *
 * @param string $hook Hook name.
 * @return string
 */
function tsootc_cron_guess_source_label_legacy( $hook ) {
	$hook = (string) $hook;
	if ( tsootc_starts_with_legacy_wp_options_prefix( $hook ) || 0 === strpos( $hook, 'tsoliin_' ) || 0 === strpos( $hook, 'tsoimma_' ) ) {
		return 'TSO';
	}
	if ( 0 === strpos( $hook, 'action_scheduler' ) ) {
		return 'Action Scheduler';
	}
	if ( 0 === strpos( $hook, 'woocommerce_' ) || 0 === strpos( $hook, 'wc_' ) ) {
		return 'WooCommerce';
	}
	if ( 0 === strpos( $hook, 'elementor_' ) ) {
		return 'Elementor';
	}
	if ( 0 === strpos( $hook, 'jetpack_' ) ) {
		return 'Jetpack';
	}
	return '';
}

/**
 * AJAX capability + nonce gate.
 *
 * @return bool
 */
function tsootc_cron_ajax_can_manage() {
	return tsootc_verify_ajax_nonce() && current_user_can( 'manage_options' );
}

// phpcs:disable WordPress.Security.NonceVerification.Missing -- Cron AJAX helpers; each handler calls tsootc_cron_ajax_can_manage() first.

/**
 * Sanitized POST string for cron AJAX handlers (nonce verified by caller).
 *
 * @param string $key POST field name.
 * @return string
 */
function tsootc_cron_ajax_post_string( $key ) {
	if ( ! isset( $_POST[ $key ] ) ) {
		return '';
	}
	return sanitize_text_field( (string) wp_unslash( $_POST[ $key ] ) );
}

/**
 * Sanitized POST integer for cron AJAX handlers (nonce verified by caller).
 *
 * @param string $key POST field name.
 * @return int
 */
function tsootc_cron_ajax_post_int( $key ) {
	if ( ! isset( $_POST[ $key ] ) ) {
		return 0;
	}
	return absint( $_POST[ $key ] );
}

/**
 * Decoded cron event args from POST (nonce verified by caller).
 *
 * Do not run sanitize_textarea_field() on the raw JSON string — it can strip
 * fragments containing "<" and break wp_unschedule_event() arg matching.
 *
 * @param string $key POST field name.
 * @return array
 */
function tsootc_cron_ajax_post_args( $key = 'args' ) {
	$key = sanitize_key( $key );
	if ( '' === $key || ! isset( $_POST[ $key ] ) ) {
		return array();
	}

	if ( is_array( $_POST[ $key ] ) ) {
		$raw = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in tsootc_cron_decode_args().
		return tsootc_cron_decode_args( is_array( $raw ) ? $raw : array() );
	}

	$raw = wp_unslash( (string) $_POST[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decoded then sanitized in tsootc_cron_decode_args().
	$raw = wp_check_invalid_utf8( $raw, true );
	if ( '' === $raw ) {
		return array();
	}

	return tsootc_cron_decode_args( $raw );
}

/**
 * Sanitize schedule slug from POST without destroying known custom schedule names.
 *
 * @param string $key POST field name.
 * @return string
 */
function tsootc_cron_ajax_post_schedule( $key = 'schedule' ) {
	$raw = tsootc_cron_ajax_post_string( $key );
	if ( '' === $raw ) {
		return '';
	}
	// Allow WordPress schedule keys: letters, numbers, underscore, hyphen.
	$clean = preg_replace( '/[^a-z0-9_\-]/i', '', $raw );
	return is_string( $clean ) ? strtolower( $clean ) : '';
}

/**
 * Find a cron row by hook + timestamp + args (exact serialize match via WP helpers).
 *
 * @param string $hook      Hook name.
 * @param int    $timestamp Event timestamp.
 * @param array  $args      Event args.
 * @return array|null Event data from cron array.
 */
function tsootc_cron_find_event_row( $hook, $timestamp, array $args ) {
	tsootc_cron_bootstrap();
	$crons = _get_cron_array();
	$ts    = (int) $timestamp;
	$hook  = (string) $hook;
	if ( ! is_array( $crons ) || ! isset( $crons[ $ts ][ $hook ] ) || ! is_array( $crons[ $ts ][ $hook ] ) ) {
		return null;
	}

	$want = md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Matches WordPress cron keying.
	foreach ( $crons[ $ts ][ $hook ] as $key => $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$row_args = isset( $row['args'] ) && is_array( $row['args'] ) ? $row['args'] : array();
		if ( (string) $key === $want || md5( serialize( $row_args ) ) === $want ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Matches WordPress cron keying.
			return $row;
		}
	}

	return null;
}

// phpcs:enable WordPress.Security.NonceVerification.Missing

/**
 * Unschedule one event.
 */
function tsootc_ajax_cron_unschedule() {
	nocache_headers();
	if ( ! tsootc_cron_ajax_can_manage() ) {
		wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	$hook      = tsootc_cron_ajax_post_string( 'hook' );
	$timestamp = tsootc_cron_ajax_post_int( 'timestamp' );
	$args      = tsootc_cron_ajax_post_args( 'args' );

	if ( '' === $hook || ! $timestamp ) {
		wp_send_json_error( array( 'msg' => __( 'Invalid data', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	tsootc_cron_bootstrap();
	$result = wp_unschedule_event( $timestamp, $hook, $args );
	if ( false === $result ) {
		wp_send_json_error( array( 'msg' => __( 'Event not found', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	wp_send_json_success(
		array(
			'hook' => $hook,
			'msg'  => __( 'Event removed from cron', 'tso-options-tables-cleaner' ),
		)
	);
}
add_action( 'wp_ajax_tsootc_cron_unschedule', 'tsootc_ajax_cron_unschedule' );

/**
 * Clear all scheduled instances of a hook.
 */
function tsootc_ajax_cron_clear_hook() {
	nocache_headers();
	if ( ! tsootc_cron_ajax_can_manage() ) {
		wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	$hook = tsootc_cron_ajax_post_string( 'hook' );
	if ( '' === $hook ) {
		wp_send_json_error( array( 'msg' => __( 'Empty hook', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	tsootc_cron_bootstrap();
	wp_clear_scheduled_hook( $hook );

	wp_send_json_success(
		array(
			'hook' => $hook,
			'msg'  => __( 'All instances of the hook were cleared', 'tso-options-tables-cleaner' ),
		)
	);
}
add_action( 'wp_ajax_tsootc_cron_clear_hook', 'tsootc_ajax_cron_clear_hook' );

/**
 * Run hook callback now (same request), then consume/reschedule the cron row.
 */
function tsootc_ajax_cron_run_now() {
	nocache_headers();
	if ( ! tsootc_cron_ajax_can_manage() ) {
		wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	$hook      = tsootc_cron_ajax_post_string( 'hook' );
	$args      = tsootc_cron_ajax_post_args( 'args' );
	$timestamp = tsootc_cron_ajax_post_int( 'timestamp' );
	$schedule  = tsootc_cron_ajax_post_schedule( 'schedule' );

	if ( '' === $hook ) {
		wp_send_json_error( array( 'msg' => __( 'Empty hook', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	if ( ! has_action( $hook ) ) {
		$declared = tsootc_cron_active_plugin_declares_hook( $hook );
		tsootc_cron_source_scan_persist();
		if ( $declared ) {
			wp_send_json_error(
				array(
					'msg' => __( 'The active plugin registers this hook outside the admin. It runs on WP-Cron or the front end, not from this screen.', 'tso-options-tables-cleaner' ),
				)
			);
			return;
		}
		wp_send_json_error(
			array(
				'msg' => __( 'No callback registered for this hook (may be orphaned)', 'tso-options-tables-cleaner' ),
			)
		);
		return;
	}

	/**
	 * Fires immediately before a manual cron run from TSO admin.
	 *
	 * @param string $hook Hook name.
	 * @param array  $args Event arguments.
	 */
	do_action( 'tsootc_cron_before_manual_run', $hook, $args );

	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- runs the user-selected WP-Cron event hook.
	do_action_ref_array( $hook, $args );

	tsootc_cron_bootstrap();
	$consumed = false;
	$next_ts  = 0;
	$data     = ( $timestamp > 0 ) ? tsootc_cron_find_event_row( $hook, $timestamp, $args ) : null;

	if ( null === $data ) {
		foreach ( tsootc_cron_collect_events() as $row ) {
			if ( ! is_array( $row ) || (string) ( $row['hook'] ?? '' ) !== $hook ) {
				continue;
			}
			$row_args = isset( $row['args'] ) && is_array( $row['args'] ) ? $row['args'] : array();
			if ( $row_args !== $args ) {
				continue;
			}
			$data      = $row;
			$timestamp = isset( $row['timestamp'] ) ? (int) $row['timestamp'] : $timestamp;
			break;
		}
	}

	if ( is_array( $data ) && $timestamp > 0 ) {
		$sched = $schedule ? $schedule : ( ! empty( $data['schedule'] ) ? (string) $data['schedule'] : '' );
		wp_unschedule_event( $timestamp, $hook, $args );
		$consumed  = true;
		$schedules = wp_get_schedules();
		if ( $sched && isset( $schedules[ $sched ] ) ) {
			$interval = isset( $schedules[ $sched ]['interval'] ) ? (int) $schedules[ $sched ]['interval'] : 0;
			if ( $interval < 1 && ! empty( $data['interval'] ) ) {
				$interval = (int) $data['interval'];
			}
			if ( $interval < 1 ) {
				$interval = DAY_IN_SECONDS;
			}
			$next_ts = time() + $interval;
			wp_schedule_event( $next_ts, $sched, $hook, $args );
		}
	}

	$msg = __( 'Hook executed', 'tso-options-tables-cleaner' );
	if ( $consumed && $next_ts > 0 ) {
		$msg = __( 'Hook executed. Next run rescheduled.', 'tso-options-tables-cleaner' );
	} elseif ( $consumed ) {
		$msg = __( 'Hook executed. One-time event removed from cron.', 'tso-options-tables-cleaner' );
	}

	wp_send_json_success(
		array(
			'hook'      => $hook,
			'timestamp' => $next_ts,
			'msg'       => $msg,
		)
	);
}
add_action( 'wp_ajax_tsootc_cron_run_now', 'tsootc_ajax_cron_run_now' );

/**
 * Postpone next run (reschedule same event).
 */
function tsootc_ajax_cron_postpone() {
	nocache_headers();
	if ( ! tsootc_cron_ajax_can_manage() ) {
		wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	$hook      = tsootc_cron_ajax_post_string( 'hook' );
	$timestamp = tsootc_cron_ajax_post_int( 'timestamp' );
	$minutes   = tsootc_cron_ajax_post_int( 'minutes' );
	if ( ! $minutes ) {
		$minutes = 60;
	}
	$args     = tsootc_cron_ajax_post_args( 'args' );
	$schedule = tsootc_cron_ajax_post_schedule( 'schedule' );

	if ( '' === $hook || ! $timestamp || $minutes < 1 ) {
		wp_send_json_error( array( 'msg' => __( 'Invalid data', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	tsootc_cron_bootstrap();
	$data = tsootc_cron_find_event_row( $hook, $timestamp, $args );
	if ( null === $data ) {
		wp_send_json_error( array( 'msg' => __( 'Event not found', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	$unscheduled = wp_unschedule_event( $timestamp, $hook, $args );
	if ( false === $unscheduled ) {
		wp_send_json_error( array( 'msg' => __( 'Could not unschedule the event', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	$new_ts = time() + ( $minutes * MINUTE_IN_SECONDS );
	$sched  = $schedule ? $schedule : ( ! empty( $data['schedule'] ) ? (string) $data['schedule'] : '' );

	$schedules = wp_get_schedules();
	$scheduled = false;
	if ( $sched && isset( $schedules[ $sched ] ) ) {
		$scheduled = wp_schedule_event( $new_ts, $sched, $hook, $args );
	} else {
		$scheduled = wp_schedule_single_event( $new_ts, $hook, $args );
	}

	if ( false === $scheduled ) {
		// Best-effort restore of the original timestamp.
		if ( $sched && isset( $schedules[ $sched ] ) ) {
			wp_schedule_event( $timestamp, $sched, $hook, $args );
		} else {
			wp_schedule_single_event( $timestamp, $hook, $args );
		}
		wp_send_json_error( array( 'msg' => __( 'Could not reschedule; original time restored', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	wp_send_json_success(
		array(
			'hook'      => $hook,
			'timestamp' => $new_ts,
			'msg'       => __( 'Next run postponed', 'tso-options-tables-cleaner' ),
		)
	);
}
add_action( 'wp_ajax_tsootc_cron_postpone', 'tsootc_ajax_cron_postpone' );

/**
 * Pause: unschedule and store for later restore.
 */
function tsootc_ajax_cron_pause() {
	nocache_headers();
	if ( ! tsootc_cron_ajax_can_manage() ) {
		wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	$hook      = tsootc_cron_ajax_post_string( 'hook' );
	$timestamp = tsootc_cron_ajax_post_int( 'timestamp' );
	$args      = tsootc_cron_ajax_post_args( 'args' );
	$schedule  = tsootc_cron_ajax_post_schedule( 'schedule' );
	$interval  = tsootc_cron_ajax_post_int( 'interval' );

	if ( '' === $hook || ! $timestamp ) {
		wp_send_json_error( array( 'msg' => __( 'Invalid data', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	tsootc_cron_bootstrap();
	$row = tsootc_cron_find_event_row( $hook, $timestamp, $args );
	if ( null === $row ) {
		wp_send_json_error( array( 'msg' => __( 'Event not found', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	if ( '' === $schedule && ! empty( $row['schedule'] ) ) {
		$schedule = (string) $row['schedule'];
	}
	if ( ! $interval && ! empty( $row['interval'] ) ) {
		$interval = (int) $row['interval'];
	}

	$unscheduled = wp_unschedule_event( $timestamp, $hook, $args );
	if ( false === $unscheduled ) {
		wp_send_json_error( array( 'msg' => __( 'Could not pause the event', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	$paused   = tsootc_cron_get_paused_events();
	$paused[] = array(
		'id'        => tsootc_cron_make_event_id( $hook, $timestamp, $args ),
		'hook'      => $hook,
		'timestamp' => $timestamp,
		'schedule'  => $schedule,
		'interval'  => $interval,
		'args'      => $args,
		'paused_at' => time(),
	);
	tsootc_cron_save_paused_events( $paused );

	wp_send_json_success(
		array(
			'msg' => __( 'Event paused (will not run until restored)', 'tso-options-tables-cleaner' ),
		)
	);
}
add_action( 'wp_ajax_tsootc_cron_pause', 'tsootc_ajax_cron_pause' );

/**
 * Restore a paused event.
 */
function tsootc_ajax_cron_resume() {
	nocache_headers();
	if ( ! tsootc_cron_ajax_can_manage() ) {
		wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	$pause_id = tsootc_cron_ajax_post_string( 'pause_id' );
	if ( '' === $pause_id ) {
		wp_send_json_error( array( 'msg' => __( 'Empty ID', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	$paused = tsootc_cron_get_paused_events();
	$found  = null;
	$remain = array();
	foreach ( $paused as $row ) {
		if ( isset( $row['id'] ) && (string) $row['id'] === $pause_id ) {
			$found = $row;
		} else {
			$remain[] = $row;
		}
	}

	if ( ! is_array( $found ) || empty( $found['hook'] ) ) {
		wp_send_json_error( array( 'msg' => __( 'Pause entry not found', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	tsootc_cron_bootstrap();
	$hook     = (string) $found['hook'];
	$args     = isset( $found['args'] ) && is_array( $found['args'] ) ? $found['args'] : array();
	$schedule = ! empty( $found['schedule'] ) ? (string) $found['schedule'] : '';
	$new_ts   = time() + MINUTE_IN_SECONDS;

	$scheduled = false;
	if ( $schedule ) {
		$schedules = wp_get_schedules();
		if ( isset( $schedules[ $schedule ] ) ) {
			$scheduled = wp_schedule_event( $new_ts, $schedule, $hook, $args );
		} else {
			$scheduled = wp_schedule_single_event( $new_ts, $hook, $args );
		}
	} else {
		$scheduled = wp_schedule_single_event( $new_ts, $hook, $args );
	}

	if ( false === $scheduled ) {
		wp_send_json_error( array( 'msg' => __( 'Could not restore the event to cron', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	tsootc_cron_save_paused_events( $remain );

	wp_send_json_success(
		array(
			'msg' => __( 'Event restored to cron', 'tso-options-tables-cleaner' ),
		)
	);
}
add_action( 'wp_ajax_tsootc_cron_resume', 'tsootc_ajax_cron_resume' );

/**
 * Delete a paused row without rescheduling.
 */
function tsootc_ajax_cron_delete_paused() {
	nocache_headers();
	if ( ! tsootc_cron_ajax_can_manage() ) {
		wp_send_json_error( array( 'msg' => __( 'Not authorized', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	$pause_id = tsootc_cron_ajax_post_string( 'pause_id' );
	if ( '' === $pause_id ) {
		wp_send_json_error( array( 'msg' => __( 'Empty ID', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	$paused = tsootc_cron_get_paused_events();
	$remain = array();
	$removed = false;
	foreach ( $paused as $row ) {
		if ( isset( $row['id'] ) && (string) $row['id'] === $pause_id ) {
			$removed = true;
			continue;
		}
		$remain[] = $row;
	}

	if ( ! $removed ) {
		wp_send_json_error( array( 'msg' => __( 'Pause entry not found', 'tso-options-tables-cleaner' ) ) );
		return;
	}

	tsootc_cron_save_paused_events( $remain );
	wp_send_json_success( array( 'msg' => __( 'Pause record deleted', 'tso-options-tables-cleaner' ) ) );
}
add_action( 'wp_ajax_tsootc_cron_delete_paused', 'tsootc_ajax_cron_delete_paused' );

/**
 * Relative time string for the CRON tab (CA / ES / EN), independent of WP site locale.
 *
 * @param int    $from Unix timestamp.
 * @param int    $to   Reference Unix timestamp.
 * @param string $lang UI language: ca, es, en.
 * @return string e.g. "5 minuts", "5 minutos", "5 minutes".
 */
function tsootc_cron_human_time_diff( $from, $to, $lang = '' ) {
	unset( $lang ); // Text follows the plugin text domain; kept for backwards compatibility.
	$diff = max( 1, abs( (int) $to - (int) $from ) );

	if ( $diff < MINUTE_IN_SECONDS ) {
		$n = $diff;
		return sprintf(
			/* translators: %d: number */ _n( '%d second', '%d seconds', $n, 'tso-options-tables-cleaner' ),
			$n
		);
	}
	if ( $diff < HOUR_IN_SECONDS ) {
		$n = max( 1, (int) round( $diff / MINUTE_IN_SECONDS ) );
		return sprintf(
			/* translators: %d: number */ _n( '%d minute', '%d minutes', $n, 'tso-options-tables-cleaner' ),
			$n
		);
	}
	if ( $diff < DAY_IN_SECONDS ) {
		$n = max( 1, (int) round( $diff / HOUR_IN_SECONDS ) );
		return sprintf(
			/* translators: %d: number */ _n( '%d hour', '%d hours', $n, 'tso-options-tables-cleaner' ),
			$n
		);
	}
	if ( $diff < WEEK_IN_SECONDS ) {
		$n = max( 1, (int) round( $diff / DAY_IN_SECONDS ) );
		return sprintf(
			/* translators: %d: number */ _n( '%d day', '%d days', $n, 'tso-options-tables-cleaner' ),
			$n
		);
	}
	if ( $diff < MONTH_IN_SECONDS ) {
		$n = max( 1, (int) round( $diff / WEEK_IN_SECONDS ) );
		return sprintf(
			/* translators: %d: number */ _n( '%d week', '%d weeks', $n, 'tso-options-tables-cleaner' ),
			$n
		);
	}
	if ( $diff < YEAR_IN_SECONDS ) {
		$n = max( 1, (int) round( $diff / MONTH_IN_SECONDS ) );
		return sprintf(
			/* translators: %d: number */ _n( '%d month', '%d months', $n, 'tso-options-tables-cleaner' ),
			$n
		);
	}

	$n = max( 1, (int) round( $diff / YEAR_IN_SECONDS ) );
	return sprintf(
			/* translators: %d: number */ _n( '%d year', '%d years', $n, 'tso-options-tables-cleaner' ),
			$n
		);
}

/**
 * Schedule label for the CRON tab (CA / ES / EN).
 *
 * @param string $schedule_key Cron schedule key or empty for one-off.
 * @param int    $interval     Interval in seconds (fallback).
 * @param string $lang         UI language: ca, es, en.
 * @return string
 */
function tsootc_cron_schedule_label( $schedule_key, $interval, $lang ) {
	$key = sanitize_key( (string) $schedule_key );
	$map = array(
		'hourly'                    => __( 'Once every hour', 'tso-options-tables-cleaner' ),
		'twicedaily'                => __( 'Twice daily', 'tso-options-tables-cleaner' ),
		'daily'                     => __( 'Once daily', 'tso-options-tables-cleaner' ),
		'weekly'                    => __( 'Once weekly', 'tso-options-tables-cleaner' ),
		'monthly'                   => __( 'Once monthly', 'tso-options-tables-cleaner' ),
		'tsootc_auto_clean_daily'   => __( 'Once daily (TSO)', 'tso-options-tables-cleaner' ),
		'tsootc_auto_clean_weekly'  => __( 'Once weekly (TSO)', 'tso-options-tables-cleaner' ),
		'tsootc_auto_clean_monthly' => __( 'Once monthly (TSO)', 'tso-options-tables-cleaner' ),
	);
	if ( $key && isset( $map[ $key ] ) ) {
		return $map[ $key ];
	}

	$interval = (int) $interval;
	if ( $interval <= 0 ) {
		return __( 'One-off', 'tso-options-tables-cleaner' );
	}
	if ( $interval < HOUR_IN_SECONDS ) {
		$mins = max( 1, (int) round( $interval / MINUTE_IN_SECONDS ) );
		if ( 1 === $mins ) {
			return __( 'Every minute', 'tso-options-tables-cleaner' );
		}
		return sprintf(
			/* translators: %s: number */ __( 'Every %d minutes', 'tso-options-tables-cleaner' ),
			$mins
		);
	}
	if ( $interval < DAY_IN_SECONDS ) {
		$hours = max( 1, (int) round( $interval / HOUR_IN_SECONDS ) );
		return sprintf(
			/* translators: %s: number */ __( 'Every %d hours', 'tso-options-tables-cleaner' ),
			$hours
		);
	}
	$days = max( 1, (int) round( $interval / DAY_IN_SECONDS ) );
	return sprintf(
		/* translators: %s: number */ __( 'Every %d days', 'tso-options-tables-cleaner' ),
		$days
	);
}

/**
 * Short explanation of why a cron event has no listener, for the Cron tab.
 *
 * @param string $reason Reason key from tsootc_cron_hook_orphan_info().
 * @return string Translated text, or empty for an unknown reason.
 */
function tsootc_cron_orphan_reason_label( $reason ) {
	switch ( (string) $reason ) {
		case 'plugin_clears':
			return __( 'The plugin that owns it removes this event itself, so it is a leftover. Safe to delete.', 'tso-options-tables-cleaner' );
		case 'plugin_unused':
			return __( 'The plugin that owns it is active but no longer uses this hook. Likely safe to delete.', 'tso-options-tables-cleaner' );
		case 'owner_inactive':
			return __( 'The plugin or theme that owns it is installed but not active. Keep it if you plan to reactivate it.', 'tso-options-tables-cleaner' );
		case 'core_retired':
			return __( 'WordPress no longer listens to this hook (retired by core). Likely safe to delete.', 'tso-options-tables-cleaner' );
		case 'owner_missing':
			return __( 'No installed code uses this hook: leftover from a removed plugin. Likely safe to delete.', 'tso-options-tables-cleaner' );
	}
	return '';
}

/**
 * Render CRON admin tab content.
 *
 * @param string $lang UI language (ca|es|en).
 */
function tsootc_cron_render_admin_tab( $lang ) {
	$events       = tsootc_cron_collect_events();
	$paused       = tsootc_cron_get_paused_events();
	$now          = time();
	$disabled     = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	$filter_hook  = tsootc_get_admin_screen_query_arg( 'cron_hook', '' );
	$filter_sched = tsootc_get_admin_screen_query_arg( 'cron_sched', '', 'key' );
	$search       = tsootc_get_admin_screen_query_arg( 'cron_q', '' );

	// Rows are filtered live in the browser; PHP only seeds the form controls from the URL.
	$filtered = $events;

	$unique_hooks = array_unique( array_column( $events, 'hook' ) );
	sort( $unique_hooks );

	$lbl_hook     = __( 'Hook', 'tso-options-tables-cleaner' );
	$lbl_next     = __( 'Next run', 'tso-options-tables-cleaner' );
	$lbl_sched    = __( 'Schedule', 'tso-options-tables-cleaner' );
	$lbl_args     = __( 'Arguments', 'tso-options-tables-cleaner' );
	$lbl_source   = __( 'Source', 'tso-options-tables-cleaner' );
	$lbl_actions  = __( 'Actions', 'tso-options-tables-cleaner' );
	$lbl_once     = __( 'One-off', 'tso-options-tables-cleaner' );
	$lbl_overdue  = __( 'Overdue', 'tso-options-tables-cleaner' );
	$lbl_core     = __( 'WP core', 'tso-options-tables-cleaner' );
	$lbl_no_cb    = __( 'No callback', 'tso-options-tables-cleaner' );
	$lbl_orphan   = __( 'Possibly orphaned', 'tso-options-tables-cleaner' );

	$no_callback_count = 0;
	foreach ( $events as $ev_count ) {
		if ( empty( $ev_count['has_callback'] ) ) {
			++$no_callback_count;
		}
	}
	$filter_nocallback = ( 'nocallback' === $filter_sched );

	$title_run    = __( 'Run now', 'tso-options-tables-cleaner' );
	$title_post   = __( 'Postpone 1 hour', 'tso-options-tables-cleaner' );
	$title_pause  = __( 'Pause (unschedule and save)', 'tso-options-tables-cleaner' );
	$title_del    = __( 'Remove this instance', 'tso-options-tables-cleaner' );
	$title_clear  = __( 'Clear all instances of this hook', 'tso-options-tables-cleaner' );

	echo '<div class="tso-cron-wrap">';
	echo '<div class="tso-section">';
	echo '<h3>⏱️ ' . esc_html( __( 'WordPress cron', 'tso-options-tables-cleaner' ) ) . '</h3>';
	echo '<p class="tso-cron-intro">';
	echo esc_html(
		__( 'Lists all events scheduled in the database «cron» option. You can delete, pause, postpone, or run manually (use with care).', 'tso-options-tables-cleaner' )
	);
	echo '</p>';

	echo '<div class="tso-stats-grid tso-stats-grid-compact">';
	echo '<div class="tso-stat-card color-blue"><div class="tso-stat-label">' . esc_html( __( 'Active events', 'tso-options-tables-cleaner' ) ) . '</div><div class="tso-stat-value">' . esc_html( (string) count( $events ) ) . '</div></div>';
	echo '<div class="tso-stat-card ' . ( $no_callback_count > 0 ? 'color-orange' : 'color-gray' ) . '"><div class="tso-stat-label">' . esc_html( __( 'No callback', 'tso-options-tables-cleaner' ) ) . '</div><div class="tso-stat-value">' . esc_html( (string) $no_callback_count ) . '</div></div>';
	echo '<div class="tso-stat-card color-orange"><div class="tso-stat-label">' . esc_html( __( 'Paused', 'tso-options-tables-cleaner' ) ) . '</div><div class="tso-stat-value">' . esc_html( (string) count( $paused ) ) . '</div></div>';
	echo '<div class="tso-stat-card color-gray"><div class="tso-stat-label">WP-Cron</div><div class="tso-stat-value tso-cron-stat-value">';
	echo $disabled
		? esc_html( __( 'DISABLE_WP_CRON', 'tso-options-tables-cleaner' ) )
		: esc_html( __( 'Active', 'tso-options-tables-cleaner' ) );
	echo '</div></div>';
	echo '</div>';

	if ( $disabled ) {
		echo '<div class="tso-notice-success tso-notice-warn-accent"><span class="tso-notice-icon">ℹ️</span> ';
		echo esc_html(
			__( 'DISABLE_WP_CRON is set: WordPress does not trigger cron over HTTP; a server cron should run wp-cron.php.', 'tso-options-tables-cleaner' )
		);
		echo '</div>';
	}

	if ( $no_callback_count > 0 ) {
		echo '<div class="tso-notice-warning tso-cron-orphan-notice">';
		echo '<span class="tso-notice-icon">⚠️</span><div class="tso-notice-text">';
		echo '<strong>' . esc_html(
			sprintf(
				/* translators: %s: text */ __( '%s event(s) with no registered callback (possibly orphaned).', 'tso-options-tables-cleaner' ),
				number_format_i18n( $no_callback_count )
			)
		) . '</strong> ';
		echo esc_html(
			__( 'No PHP function is listening for this hook right now (often leftovers from removed plugins). Review each marked row, then delete the instance (🗑️) or all instances of that hook (🧹). Do not delete WP core hooks.', 'tso-options-tables-cleaner' )
		);
		if ( ! $filter_nocallback ) {
			$nocb_url = add_query_arg(
				array(
					'page'       => 'tso-options-tables-cleaner',
					'tab'        => 'cron',
					'cron_sched' => 'nocallback',
				),
				admin_url( 'admin.php' )
			);
			echo ' <a class="button button-primary" href="' . esc_url( $nocb_url ) . '">' . esc_html(
				__( 'Show only these', 'tso-options-tables-cleaner' )
			) . '</a>';
		}
		echo '</div></div>';
	}

	echo '<form method="get" class="tso-filter-bar" id="tso-cron-filter-form">';
	echo '<input type="hidden" name="page" value="tso-options-tables-cleaner">';
	echo '<input type="hidden" name="tab" value="cron">';
	echo '<label class="tso-cron-label">' . esc_html( __( 'Hook', 'tso-options-tables-cleaner' ) ) . '</label>';
	echo '<select name="cron_hook" id="tso-cron-filter-hook" class="tso-cron-select">';
	echo '<option value="">' . esc_html( __( '— All —', 'tso-options-tables-cleaner' ) ) . '</option>';
	foreach ( $unique_hooks as $uh ) {
		echo '<option value="' . esc_attr( $uh ) . '"' . selected( $filter_hook, $uh, false ) . '>' . esc_html( $uh ) . '</option>';
	}
	echo '</select>';
	echo '<label class="tso-cron-label">' . esc_html( __( 'Type', 'tso-options-tables-cleaner' ) ) . '</label>';
	echo '<select name="cron_sched" id="tso-cron-filter-sched">';
	echo '<option value="">' . esc_html( __( '— All —', 'tso-options-tables-cleaner' ) ) . '</option>';
	echo '<option value="recurring"' . selected( $filter_sched, 'recurring', false ) . '>' . esc_html( __( 'Recurring', 'tso-options-tables-cleaner' ) ) . '</option>';
	echo '<option value="single"' . selected( $filter_sched, 'single', false ) . '>' . esc_html( $lbl_once ) . '</option>';
	echo '<option value="overdue"' . selected( $filter_sched, 'overdue', false ) . '>' . esc_html( $lbl_overdue ) . '</option>';
	echo '<option value="nocallback"' . selected( $filter_sched, 'nocallback', false ) . '>' . esc_html( $lbl_orphan ) . '</option>';
	echo '</select>';
	echo '<input type="search" name="cron_q" id="tso-cron-filter-q" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr( __( 'Search hook…', 'tso-options-tables-cleaner' ) ) . '" class="tso-cron-search" autocomplete="off">';
	echo '<button type="submit" class="button tso-u-hidden" tabindex="-1" aria-hidden="true">' . esc_html( __( 'Filter', 'tso-options-tables-cleaner' ) ) . '</button>';
	echo '</form>';

	$txt_sort_by  = __( 'Sort by ', 'tso-options-tables-cleaner' );
	$cron_columns = array(
		array(
			'key'    => 'hook',
			'label'  => $lbl_hook,
			'active' => false,
		),
		array(
			'key'    => 'next',
			'label'  => $lbl_next,
			'active' => true,
		),
		array(
			'key'    => 'schedule',
			'label'  => $lbl_sched,
			'active' => false,
		),
		array(
			'key'    => 'args',
			'label'  => $lbl_args,
			'active' => false,
		),
		array(
			'key'    => 'source',
			'label'  => $lbl_source,
			'active' => false,
		),
	);
	echo '<div class="tso-table-scroll tso-stack-on-mobile"><table class="tso-tables-grid widefat" id="tso-cron-events-table" data-now="' . esc_attr( (string) $now ) . '"><thead><tr>';
	foreach ( $cron_columns as $col ) {
		$th_class = 'tso-tables-sortable';
		$aria     = 'none';
		if ( ! empty( $col['active'] ) ) {
			$th_class .= ' is-sorted is-asc';
			$aria      = 'ascending';
		}
		echo '<th class="' . esc_attr( $th_class ) . '" data-sort-key="' . esc_attr( $col['key'] ) . '" scope="col" role="columnheader" tabindex="0" aria-sort="' . esc_attr( $aria ) . '" title="' . esc_attr( $txt_sort_by . $col['label'] ) . '">';
		echo '<span class="tso-sort-label">' . esc_html( $col['label'] ) . '<span class="tso-sort-ind" aria-hidden="true"></span></span></th>';
	}
	echo '<th class="tso-th-right">' . esc_html( $lbl_actions ) . '</th>';
	echo '</tr></thead><tbody>';

	echo '<tr id="tso-cron-filter-empty"' . ( empty( $filtered ) ? '' : ' class="tso-u-hidden"' ) . '><td colspan="6" class="tso-cron-empty">';
	echo esc_html( __( 'No events match these filters.', 'tso-options-tables-cleaner' ) );
	echo '</td></tr>';

	foreach ( $filtered as $ev ) {
		$hook      = $ev['hook'];
		$ts        = (int) $ev['timestamp'];
		$sched_key = $ev['schedule'];
		$sched_lbl = tsootc_cron_schedule_label( $sched_key, (int) $ev['interval'], $lang );
		$args_show = $ev['args_json'];
		if ( strlen( $args_show ) > 120 ) {
			$args_show = substr( $args_show, 0, 117 ) . '…';
		}
		$source    = tsootc_cron_detect_hook_source( $hook );
		$has_cb    = ! empty( $ev['has_callback'] );
		$row_class = 'tso-cron-event-row' . ( $has_cb ? '' : ' tso-cron-event-row--nocallback' );
		$row_id    = 'tso-cron-row-' . esc_attr( $ev['event_id'] );

		echo '<tr id="' . esc_attr( $row_id ) . '" class="' . esc_attr( $row_class ) . '" data-hook="' . esc_attr( $hook ) . '" data-ts="' . esc_attr( (string) $ts ) . '"';
		echo ' data-sort-schedule="' . esc_attr( $sched_lbl ) . '" data-sort-source="' . esc_attr( (string) $source ) . '"';
		echo ' data-args="' . esc_attr( $ev['args_json'] ) . '" data-schedule="' . esc_attr( $sched_key ) . '" data-interval="' . esc_attr( (string) $ev['interval'] ) . '"';
		echo ' data-core="' . ( $ev['is_core'] ? '1' : '0' ) . '"';
		echo ' data-recurring="' . ( ! empty( $ev['is_recurring'] ) ? '1' : '0' ) . '"';
		echo ' data-overdue="' . ( ! empty( $ev['is_overdue'] ) ? '1' : '0' ) . '"';
		echo ' data-callback="' . ( $has_cb ? '1' : '0' ) . '"';
		echo ' data-orphan-reason="' . esc_attr( isset( $ev['orphan_reason'] ) ? (string) $ev['orphan_reason'] : '' ) . '">';
		echo '<td class="tso-cron-hook-td" data-label="' . esc_attr( $lbl_hook ) . '"><code class="tso-cron-code">' . esc_html( tsootc_cron_hook_soft_breaks( $hook ) ) . '</code>';
		if ( $ev['is_core'] ) {
			echo ' <span class="tso-badge tso-badge-core" title="' . esc_attr( $lbl_core ) . '">' . esc_html( $lbl_core ) . '</span>';
		}
		if ( ! $has_cb ) {
			$reason_txt = tsootc_cron_orphan_reason_label( isset( $ev['orphan_reason'] ) ? (string) $ev['orphan_reason'] : '' );
			$badge_tip  = '' !== $reason_txt ? $reason_txt : $lbl_no_cb;
			echo ' <span class="tso-badge tso-cron-badge-orphan" title="' . esc_attr( $badge_tip ) . '">' . esc_html( $lbl_orphan ) . '</span>';
			if ( '' !== $reason_txt ) {
				echo '<br><span class="tso-cron-meta">' . esc_html( $reason_txt ) . '</span>';
			}
		}
		echo '</td>';
		echo '<td data-label="' . esc_attr( $lbl_next ) . '">';
		if ( $ev['is_overdue'] ) {
			echo '<span class="tso-badge tso-badge-auto">' . esc_html( $lbl_overdue ) . '</span> ';
		}
		echo esc_html( wp_date( 'Y-m-d H:i:s', $ts ) );
		echo '<br><span class="tso-cron-meta">';
		$diff = tsootc_cron_human_time_diff( $ts, $now, $lang );
		echo $ev['is_overdue']
			? esc_html( sprintf( /* translators: %s: text */ __( '%s ago', 'tso-options-tables-cleaner' ), $diff ) )
			: esc_html( sprintf( /* translators: %s: text */ __( 'in %s', 'tso-options-tables-cleaner' ), $diff ) );
		echo '</span></td>';
		echo '<td data-label="' . esc_attr( $lbl_sched ) . '">' . esc_html( $sched_lbl ) . '</td>';
		echo '<td data-label="' . esc_attr( $lbl_args ) . '"><code class="tso-cron-code-sm">' . esc_html( $args_show ) . '</code></td>';
		echo '<td data-label="' . esc_attr( $lbl_source ) . '">' . ( $source ? esc_html( $source ) : '—' ) . '</td>';
		echo '<td class="tso-tables-actions-td" data-label="' . esc_attr( $lbl_actions ) . '"><div class="tso-tables-actions-rowicons">';
		echo '<button type="button" class="button button-small tso-cron-run" title="' . esc_attr( $title_run ) . '" aria-label="' . esc_attr( $title_run ) . '">▶️</button>';
		echo '<button type="button" class="button button-small tso-cron-postpone" title="' . esc_attr( $title_post ) . '" aria-label="' . esc_attr( $title_post ) . '">⏳</button>';
		echo '<button type="button" class="button button-small tso-cron-pause" title="' . esc_attr( $title_pause ) . '" aria-label="' . esc_attr( $title_pause ) . '">⏸️</button>';
		echo '<button type="button" class="button button-small tso-cron-unschedule tso-cron-del-btn" title="' . esc_attr( $title_del ) . '" aria-label="' . esc_attr( $title_del ) . '">🗑️</button>';
		echo '<button type="button" class="button button-small tso-cron-clear-hook" title="' . esc_attr( $title_clear ) . '" aria-label="' . esc_attr( $title_clear ) . '">🧹</button>';
		echo '</div></td></tr>';
	}

	echo '</tbody></table></div>';
	echo '</div>';

	if ( ! empty( $paused ) ) {
		echo '<div class="tso-section tso-cron-section-mt">';
		echo '<h3>⏸️ ' . esc_html( __( 'Paused events', 'tso-options-tables-cleaner' ) ) . '</h3>';
		echo '<div class="tso-table-scroll tso-stack-on-mobile"><table class="tso-tables-grid widefat"><thead><tr>';
		echo '<th>' . esc_html( $lbl_hook ) . '</th>';
		echo '<th>' . esc_html( $lbl_sched ) . '</th>';
		echo '<th>' . esc_html( $lbl_args ) . '</th>';
		echo '<th class="tso-th-right">' . esc_html( $lbl_actions ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $paused as $row ) {
			$hook = isset( $row['hook'] ) ? (string) $row['hook'] : '';
			$pid  = isset( $row['id'] ) ? (string) $row['id'] : '';
			$args_json = wp_json_encode( isset( $row['args'] ) && is_array( $row['args'] ) ? $row['args'] : array() );
			$sched_key = ! empty( $row['schedule'] ) ? (string) $row['schedule'] : '';
			$sched_lbl = tsootc_cron_schedule_label( $sched_key, isset( $row['interval'] ) ? (int) $row['interval'] : 0, $lang );
			echo '<tr data-pause-id="' . esc_attr( $pid ) . '">';
			echo '<td class="tso-cron-hook-td" data-label="' . esc_attr( $lbl_hook ) . '"><code class="tso-cron-code">' . esc_html( tsootc_cron_hook_soft_breaks( $hook ) ) . '</code></td>';
			echo '<td data-label="' . esc_attr( $lbl_sched ) . '">' . esc_html( $sched_lbl ) . '</td>';
			echo '<td data-label="' . esc_attr( $lbl_args ) . '"><code class="tso-cron-code-sm">' . esc_html( $args_json ) . '</code></td>';
			echo '<td class="tso-tables-actions-td" data-label="' . esc_attr( $lbl_actions ) . '"><div class="tso-tables-actions-rowicons">';
			$title_resume = __( 'Restore to cron', 'tso-options-tables-cleaner' );
			$title_drop_p = __( 'Delete pause record', 'tso-options-tables-cleaner' );
			echo '<button type="button" class="button button-small tso-cron-resume" title="' . esc_attr( $title_resume ) . '">▶️</button>';
			echo '<button type="button" class="button button-small tso-cron-delete-paused tso-cron-del-btn" title="' . esc_attr( $title_drop_p ) . '">🗑️</button>';
			echo '</div></td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	echo '</div>';

	// Cron tab JS: assets/js/admin-cron.js + tsoCronConfig (enqueued via tso_admin_register_assets).
}
