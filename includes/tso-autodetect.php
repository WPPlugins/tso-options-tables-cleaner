<?php
/**
 * Automatic plugin detection for wp_options (widgets + prefix heuristics).
 *
 * Avoids maintaining manual maps for every plugin: uses WP_Widget registry,
 * filesystem scan of register_widget() calls, and installed-plugin slug variants.
 *
 * @package TSO_Options_Tables_Cleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clear cached autodetection data.
 *
 * @return void
 */
function tsootc_autodetect_flush_cache() {
	tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_AUTODETECT_WIDGET_MAP );
	tsootc_delete_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_AUTODETECT_SCAN_SIG );
	if ( function_exists( 'tsootc_codescan_flush_cache' ) ) {
		tsootc_codescan_flush_cache();
	}
}

add_action( 'activated_plugin', 'tsootc_autodetect_flush_cache', 10, 0 );
add_action( 'deactivated_plugin', 'tsootc_autodetect_flush_cache', 10, 0 );
add_action( 'deleted_plugin', 'tsootc_autodetect_flush_cache', 10, 0 );
add_action( 'upgrader_process_complete', 'tsootc_autodetect_flush_cache', 10, 0 );

/**
 * Plugin folder slug from an absolute file path.
 *
 * @param string $file_path Absolute path.
 * @return string Folder slug, theme:slug, __core__, or empty.
 */
function tsootc_autodetect_folder_from_path( $file_path ) {
	$file_path = wp_normalize_path( (string) $file_path );
	if ( '' === $file_path ) {
		return '';
	}
	if ( false !== strpos( $file_path, '/wp-includes/' ) ) {
		return '__core__';
	}
	if ( preg_match( '#wp-content/plugins/([^/]+)/#', $file_path, $m ) ) {
		return function_exists( 'tsootc_normalize_plugin_folder_slug' )
			? tsootc_normalize_plugin_folder_slug( $m[1] )
			: strtolower( $m[1] );
	}
	if ( preg_match( '#wp-content/themes/([^/]+)/#', $file_path, $m ) ) {
		return 'theme:' . strtolower( $m[1] );
	}
	return '';
}

/**
 * Build detection row from a plugin folder slug.
 *
 * @param string $folder              Plugin directory slug or theme:slug.
 * @param array  $installed_plugins   Inventory.
 * @return array|null
 */
function tsootc_autodetect_row_from_folder( $folder, array $installed_plugins ) {
	$folder = (string) $folder;
	if ( '' === $folder || '__core__' === $folder ) {
		return null;
	}

	if ( 0 === strpos( $folder, 'theme:' ) ) {
		$theme_slug = substr( $folder, 6 );
		return array(
			'name'   => 'Tema: ' . $theme_slug,
			'file'   => $theme_slug,
			'folder' => $folder,
			'active' => null,
			'type'   => 'theme',
			'auto'   => true,
			'source' => 'autodetect',
		);
	}

	foreach ( $installed_plugins as $pl ) {
		if ( ! isset( $pl['file'] ) ) {
			continue;
		}
		if ( strtolower( dirname( (string) $pl['file'] ) ) === $folder ) {
			return array(
				'name'   => $pl['name'],
				'file'   => $pl['file'],
				'folder' => $folder,
				'active' => $pl['active'],
				'auto'   => true,
				'source' => 'autodetect',
			);
		}
	}

	if ( function_exists( 'tsootc_resolve_installed_theme_slug_from_folder_token' )
		&& function_exists( 'tsootc_build_theme_detection_row' ) ) {
		$theme_slug = tsootc_resolve_installed_theme_slug_from_folder_token( $folder, $installed_plugins );
		if ( '' !== $theme_slug ) {
			$row = tsootc_build_theme_detection_row( $theme_slug, $installed_plugins, $folder );
			if ( is_array( $row ) ) {
				$row['auto']    = true;
				$row['source']  = 'autodetect';
				return $row;
			}
		}
	}

	if ( function_exists( 'tsootc_build_plugin_detection_row_from_folder' ) ) {
		$row = tsootc_build_plugin_detection_row_from_folder( $folder, $installed_plugins, $folder );
		if ( is_array( $row ) ) {
			$row['auto']   = true;
			$row['source'] = 'autodetect';
			return $row;
		}
	}

	if ( function_exists( 'tsootc_build_uninstalled_detection_row' ) ) {
		$row = tsootc_build_uninstalled_detection_row( $folder, $installed_plugins, $folder );
		if ( is_array( $row ) ) {
			$row['auto']    = true;
			$row['source']  = 'autodetect';
			return $row;
		}
	}

	return null;
}

/**
 * Map widget option keys / id_base values to plugin folder slugs.
 *
 * @return array{by_option:array<string,string>,by_id_base:array<string,string>}
 */
function tsootc_autodetect_get_widget_map() {
	static $runtime     = null;
	static $runtime_sig = '';

	global $wp_widget_factory;
	$registered = ( isset( $wp_widget_factory->widgets ) && is_array( $wp_widget_factory->widgets ) )
		? count( $wp_widget_factory->widgets )
		: 0;

	// The stored map is only reused for the same registered widgets, active plugins and theme.
	$sig = md5(
		wp_json_encode(
			array(
				$registered,
				function_exists( 'get_stylesheet' ) ? (string) get_stylesheet() : '',
				function_exists( 'get_template' ) ? (string) get_template() : '',
				(array) get_option( 'active_plugins', array() ),
				'static-widgets-1', // Bump when the way the map is built changes, so an older stored map is not reused.
			)
		)
	);

	if ( null !== $runtime && $runtime_sig === $sig ) {
		return $runtime;
	}

	$cached = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_AUTODETECT_WIDGET_MAP );
	if ( is_array( $cached ) && isset( $cached['by_option'], $cached['by_id_base'], $cached['sig'] ) && $cached['sig'] === $sig ) {
		$runtime     = $cached;
		$runtime_sig = $sig;
		return $runtime;
	}

	$map = array(
		'by_option'  => array(),
		'by_id_base' => array(),
	);

	tsootc_autodetect_fill_widget_map_from_factory( $map );
	tsootc_autodetect_fill_widget_map_from_plugin_scan( $map );

	$map['sig'] = $sig;
	// A map built before any widget is registered would hide every owner for a day: do not keep it.
	if ( $registered > 0 ) {
		tsootc_set_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_AUTODETECT_WIDGET_MAP, $map, DAY_IN_SECONDS );
		$runtime     = $map;
		$runtime_sig = $sig;
	}
	return $map;
}

/**
 * Register widgets from the global $wp_widget_factory.
 *
 * @param array{by_option:array<string,string>,by_id_base:array<string,string>} $map Map (by reference).
 * @return void
 */
function tsootc_autodetect_fill_widget_map_from_factory( array &$map ) {
	global $wp_widget_factory;
	if ( ! isset( $wp_widget_factory->widgets ) || ! is_array( $wp_widget_factory->widgets ) ) {
		return;
	}

	foreach ( $wp_widget_factory->widgets as $class_name => $widget_obj ) {
		if ( ! is_object( $widget_obj ) || ! isset( $widget_obj->id_base ) ) {
			continue;
		}
		$id_base = (string) $widget_obj->id_base;
		if ( '' === $id_base ) {
			continue;
		}

		$folder = '';
		if ( is_string( $class_name ) && class_exists( $class_name, false ) ) {
			try {
				$ref    = new ReflectionClass( $class_name );
				$folder = tsootc_autodetect_folder_from_path( $ref->getFileName() );
			} catch ( ReflectionException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- skip invalid class
				$folder = '';
			}
		}

		if ( '' === $folder || '__core__' === $folder ) {
			continue;
		}

		$map['by_id_base'][ $id_base ]                   = $folder;
		$map['by_option'][ 'widget_' . $id_base ]        = $folder;
	}
}

/**
 * id_base => owner folder for widgets registered in this request (plugin folder or `theme:slug`).
 *
 * Read from the live widget registry, never stored: it always reflects the code that is running now.
 * Empty when no third-party widget is registered yet.
 *
 * @return array<string,string>
 */
function tsootc_autodetect_get_live_widget_index() {
	static $index = null;
	static $built = -1;

	global $wp_widget_factory;
	if ( ! isset( $wp_widget_factory->widgets ) || ! is_array( $wp_widget_factory->widgets ) || empty( $wp_widget_factory->widgets ) ) {
		return array();
	}

	$count = count( $wp_widget_factory->widgets );
	if ( null !== $index && $count === $built ) {
		return $index;
	}

	$map = array(
		'by_option'  => array(),
		'by_id_base' => array(),
	);
	tsootc_autodetect_fill_widget_map_from_factory( $map );

	$index = $map['by_id_base'];
	$built = $count;
	return $index;
}

/**
 * Detection row for a widget_* option whose widget is registered right now by a plugin or theme.
 *
 * The widget class file tells which plugin or theme owns it, which is stronger evidence than any
 * name guess or a cached map. Only an exact id_base match counts.
 *
 * @param string $option_name       Full option key (widget_*).
 * @param array  $installed_plugins Inventory.
 * @return array|null Row with source widget_map, or null when no live widget matches.
 */
function tsootc_autodetect_live_widget_row( $option_name, array $installed_plugins = array() ) {
	$lower = strtolower( (string) $option_name );
	if ( 0 !== strpos( $lower, 'widget_' ) ) {
		return null;
	}
	if ( function_exists( 'tsootc_is_wp_core_widget_option' ) && tsootc_is_wp_core_widget_option( $option_name ) ) {
		return null;
	}

	$id_base = substr( $lower, 7 );
	if ( '' === $id_base ) {
		return null;
	}

	$folder = '';
	foreach ( tsootc_autodetect_get_live_widget_index() as $live_id => $live_folder ) {
		if ( strtolower( (string) $live_id ) === $id_base ) {
			$folder = (string) $live_folder;
			break;
		}
	}
	if ( '' === $folder ) {
		return null;
	}

	$row = null;
	if ( 0 === strpos( $folder, 'theme:' ) && function_exists( 'tsootc_build_theme_detection_row' ) ) {
		$row = tsootc_build_theme_detection_row( substr( $folder, 6 ), $installed_plugins, '' );
	}
	if ( ! is_array( $row ) ) {
		$row = tsootc_autodetect_row_from_folder( $folder, $installed_plugins );
	}
	if ( ! is_array( $row ) ) {
		return null;
	}

	$row['auto']            = true;
	$row['source']          = 'widget_map';
	$row['widget_evidence'] = true;
	return $row;
}

/**
 * Scan plugin PHP files for register_widget() and map id_base → folder.
 *
 * @param array{by_option:array<string,string>,by_id_base:array<string,string>} $map Map (by reference).
 * @return void
 */
function tsootc_autodetect_fill_widget_map_from_plugin_scan( array &$map ) {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$sig = md5( wp_json_encode( array_keys( get_plugins() ) ) . '|static-widgets-1' );
	$scan_cache = tsootc_get_stored_transient_by_id( TSOOTC_STORED_TRANSIENT_AUTODETECT_SCAN_SIG );
	$resume     = null;
	if ( is_array( $scan_cache ) && isset( $scan_cache['sig'], $scan_cache['map'] ) && $scan_cache['sig'] === $sig
		&& isset( $scan_cache['complete'] ) && ! $scan_cache['complete'] ) {
		$resume     = $scan_cache; // Unfinished source scan: continue where it stopped.
		$scan_cache = null;
	}
	if ( is_array( $scan_cache ) && isset( $scan_cache['sig'], $scan_cache['map'] ) && $scan_cache['sig'] === $sig ) {
		foreach ( $scan_cache['map']['by_id_base'] as $id_base => $folder ) {
			if ( ! isset( $map['by_id_base'][ $id_base ] ) ) {
				$map['by_id_base'][ $id_base ]            = $folder;
				$map['by_option'][ 'widget_' . $id_base ] = $folder;
			}
		}
		return;
	}

	$scan_map = array(
		'by_option'  => array(),
		'by_id_base' => array(),
	);
	$done_dirs = array();
	if ( is_array( $resume ) && isset( $resume['map']['by_id_base'], $resume['map']['by_option'] ) ) {
		$scan_map  = $resume['map'];
		$done_dirs = isset( $resume['done'] ) && is_array( $resume['done'] ) ? $resume['done'] : array();
	}

	$plugins_dir = function_exists( 'tsootc_get_plugins_directory' ) ? tsootc_get_plugins_directory() : '';
	if ( '' === $plugins_dir ) {
		return;
	}
	$plugin_dirs = glob( $plugins_dir . '/*', GLOB_ONLYDIR );
	if ( ! is_array( $plugin_dirs ) ) {
		return;
	}

	$class_pattern = '/register_widget\s*\(\s*(?:\\\\?([A-Za-z0-9_\\\\]+)|new\s+\\\\?([A-Za-z0-9_\\\\]+))/';
	$files_scanned = 0;
	$max_files     = 400;

	foreach ( $plugin_dirs as $plugin_root ) {
		if ( $files_scanned >= $max_files ) {
			break;
		}
		$folder_slug = strtolower( basename( $plugin_root ) );
		$php_files   = array_merge(
			(array) glob( $plugin_root . '/*.php' ),
			(array) glob( $plugin_root . '/widgets/*.php' ),
			(array) glob( $plugin_root . '/includes/*.php' ),
			(array) glob( $plugin_root . '/inc/*.php' )
		);

		foreach ( $php_files as $php_file ) {
			if ( $files_scanned >= $max_files || ! is_readable( $php_file ) ) {
				break;
			}
			++$files_scanned;
			$contents = file_get_contents( $php_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bounded local scan
			if ( false === $contents || false === strpos( $contents, 'register_widget' ) ) {
				continue;
			}
			if ( ! preg_match_all( $class_pattern, $contents, $matches, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $matches as $match ) {
				$class = ! empty( $match[1] ) ? $match[1] : ( $match[2] ?? '' );
				$class = ltrim( str_replace( '\\\\', '\\', (string) $class ), '\\' );
				if ( '' === $class || ! class_exists( $class, false ) ) {
					continue;
				}
				try {
					$ref = new ReflectionClass( $class );
				} catch ( ReflectionException $e ) {
					continue;
				}
				if ( ! $ref->isSubclassOf( 'WP_Widget' ) && 'WP_Widget' !== $ref->getName() ) {
					continue;
				}
				$id_base = '';
				if ( preg_match( '/\$this->id_base\s*=\s*[\'"]([^\'"]+)[\'"]/', $contents, $idm ) ) {
					$id_base = (string) $idm[1];
				} elseif ( preg_match( '/parent::__construct\s*\(\s*[\'"]([^\'"]+)[\'"]/', $contents, $idm ) ) {
					$id_base = (string) $idm[1];
				}
				if ( '' === $id_base ) {
					continue;
				}
				$file_folder = tsootc_autodetect_folder_from_path( $ref->getFileName() );
				if ( '' === $file_folder || '__core__' === $file_folder ) {
					$file_folder = function_exists( 'tsootc_normalize_plugin_folder_slug' )
						? tsootc_normalize_plugin_folder_slug( $folder_slug )
						: $folder_slug;
				}
				$scan_map['by_id_base'][ $id_base ]            = $file_folder;
				$scan_map['by_option'][ 'widget_' . $id_base ] = $file_folder;
			}
		}
	}

	// Widgets whose class is not loaded now (inactive module, lazy loading) still reveal their owner in source.
	$complete = tsootc_autodetect_scan_widget_sources( $plugin_dirs, $scan_map, $done_dirs );

	tsootc_set_stored_transient_by_id(
		TSOOTC_STORED_TRANSIENT_AUTODETECT_SCAN_SIG,
		array(
			'sig'      => $sig,
			'map'      => $scan_map,
			'complete' => $complete,
			'done'     => $complete ? array() : $done_dirs,
		),
		$complete ? DAY_IN_SECONDS : HOUR_IN_SECONDS
	);

	foreach ( $scan_map['by_id_base'] as $id_base => $folder ) {
		if ( ! isset( $map['by_id_base'][ $id_base ] ) ) {
			$map['by_id_base'][ $id_base ]            = $folder;
			$map['by_option'][ 'widget_' . $id_base ] = $folder;
		}
	}
}

/**
 * Find widget id_base values declared in PHP source (classes extending WP_Widget), per plugin folder.
 *
 * Works without loading any code, so widgets of a module that is switched off, or of a class loaded lazily,
 * are still attributed to the plugin that ships them. Existing entries in $scan_map are never replaced.
 *
 * @param string[] $plugin_dirs Plugin root folders.
 * @param array{by_option:array<string,string>,by_id_base:array<string,string>} $scan_map Map (by reference).
 * @param string[] $done_dirs Plugin roots already scanned in an earlier request (by reference, updated).
 * @return bool True when every plugin folder has been scanned; false when the time budget ran out first.
 */
function tsootc_autodetect_scan_widget_sources( array $plugin_dirs, array &$scan_map, array &$done_dirs = array() ) {
	$skip_dirs   = array( 'vendor', 'node_modules', 'tests', 'test', 'languages', 'assets', 'build', 'images', 'img', 'css', 'js', 'docs', '.git', '.svn' );
	$max_plugin = 4000;
	$deadline   = microtime( true ) + 6;

	foreach ( $plugin_dirs as $plugin_root ) {
		if ( in_array( $plugin_root, $done_dirs, true ) ) {
			continue;
		}
		if ( microtime( true ) > $deadline ) {
			return false;
		}
		$folder_slug = strtolower( basename( $plugin_root ) );
		$owner       = function_exists( 'tsootc_normalize_plugin_folder_slug' )
			? tsootc_normalize_plugin_folder_slug( $folder_slug )
			: $folder_slug;

		$stack         = array( $plugin_root );
		$plugin_files  = 0;
		while ( ! empty( $stack ) && $plugin_files < $max_plugin ) {
			$dir     = array_pop( $stack );
			$entries = scandir( $dir );
			if ( ! is_array( $entries ) ) {
				continue;
			}
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$path = $dir . '/' . $entry;
				if ( is_dir( $path ) ) {
					if ( ! in_array( strtolower( $entry ), $skip_dirs, true ) ) {
						$stack[] = $path;
					}
					continue;
				}
				if ( '.php' !== strtolower( substr( $entry, -4 ) ) || $plugin_files >= $max_plugin ) {
					continue;
				}
				++$plugin_files;
				$size = filesize( $path );
				if ( false === $size || $size > 600000 || ! is_readable( $path ) ) {
					continue;
				}
				$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bounded local scan
				if ( false === $contents || false === strpos( $contents, 'WP_Widget' ) ) {
					continue;
				}
				foreach ( tsootc_autodetect_widget_ids_from_source( $contents ) as $id_base ) {
					if ( ! isset( $scan_map['by_id_base'][ $id_base ] ) ) {
						$scan_map['by_id_base'][ $id_base ]            = $owner;
						$scan_map['by_option'][ 'widget_' . $id_base ] = $owner;
					}
				}
			}
		}
		$done_dirs[] = $plugin_root;
	}

	return true;
}

/**
 * id_base values of every class extending WP_Widget declared in a PHP source string.
 *
 * Only literal ids passed to the parent constructor (or set as $this->id_base) count; dynamic ids are skipped.
 *
 * @param string $contents PHP source.
 * @return string[]
 */
function tsootc_autodetect_widget_ids_from_source( $contents ) {
	$ids = array();
	if ( ! preg_match_all( '/class\s+[A-Za-z0-9_]+\s+extends\s+\\\\?WP_Widget\b/', $contents, $classes, PREG_OFFSET_CAPTURE ) ) {
		return $ids;
	}
	$offsets = array_column( $classes[0], 1 );
	foreach ( $offsets as $i => $start ) {
		$end     = isset( $offsets[ $i + 1 ] ) ? $offsets[ $i + 1 ] : strlen( $contents );
		$segment = substr( $contents, $start, $end - $start );
		if ( preg_match( '/(?:parent|WP_Widget)::__construct\s*\(\s*[\'"]([A-Za-z0-9_\-]+)[\'"]/', $segment, $m )
			|| preg_match( '/\$this->id_base\s*=\s*[\'"]([A-Za-z0-9_\-]+)[\'"]/', $segment, $m ) ) {
			$ids[] = strtolower( (string) $m[1] ); // WP_Widget lowercases id_base.
		} elseif ( preg_match( '/(?:parent|WP_Widget)::__construct\s*\(\s*(?:self|static|[A-Za-z0-9_\\\\]+)::([A-Za-z0-9_]+)/', $segment, $m )
			&& preg_match( '/\bconst\s+' . preg_quote( $m[1], '/' ) . '\s*=\s*[\'"]([A-Za-z0-9_\-]+)[\'"]/', $contents, $c ) ) {
			// The id is a class constant declared in the same file.
			$ids[] = strtolower( (string) $c[1] );
		}
	}
	return $ids;
}

/**
 * Flag a widget detection row as backed by the widget class (registry or source), not by a name guess.
 *
 * @param array|null $row Detection row.
 * @return array|null
 */
function tsootc_autodetect_mark_widget_evidence( $row ) {
	if ( is_array( $row ) ) {
		$row['widget_evidence'] = true;
	}
	return $row;
}

/**
 * Cached slug variant index from installed plugins (longest match wins).
 *
 * @param array $installed_plugins Plugin inventory.
 * @return array<string,array<string,mixed>>
 */
function tsootc_autodetect_get_variant_index( array $installed_plugins ) {
	static $cache_key = '';
	static $cache     = null;

	$sig = md5( wp_json_encode( wp_list_pluck( $installed_plugins, 'file' ) ) );
	if ( $sig === $cache_key && null !== $cache ) {
		return $cache;
	}

	$index = array();
	foreach ( $installed_plugins as $pl ) {
		if ( empty( $pl['file'] ) ) {
			continue;
		}
		$folder = strtolower( dirname( (string) $pl['file'] ) );
		$words  = preg_split( '/[-_]/', $folder );
		$variants = array_unique(
			array(
				$folder,
				str_replace( '-', '_', $folder ),
				str_replace( array( '-', '_' ), '', $folder ),
			)
		);

		$abbr_base = '';
		foreach ( $words as $w ) {
			if ( ! $w ) {
				continue;
			}
			$abbr_base .= $w[0];
			$variants[] = $abbr_base;
			if ( strlen( $w ) >= 2 ) {
				$variants[] = $abbr_base . substr( $w, 1, 1 );
			}
			if ( strlen( $w ) >= 3 ) {
				$variants[] = $abbr_base . substr( $w, 1, 2 );
			}
		}
		if ( count( $words ) >= 2 ) {
			$compound = $words[0];
			for ( $i = 1; $i < count( $words ); $i++ ) {
				$compound .= substr( $words[ $i ], 0, 2 );
				$variants[] = $compound;
			}
		}

		foreach ( $variants as $variant ) {
			$variant = strtolower( (string) $variant );
			if ( strlen( $variant ) < 3 ) {
				continue;
			}
			if ( ! isset( $index[ $variant ] ) ) {
				$index[ $variant ] = $pl;
			}
		}
	}

	uksort(
		$index,
		static function( $a, $b ) {
			return strlen( (string) $b ) - strlen( (string) $a );
		}
	);

	$cache_key = $sig;
	$cache     = $index;
	return $index;
}

/**
 * Guess plugin for a widget id_base using slug variants (when registry miss).
 *
 * @param string $id_base             Widget id_base (without widget_ prefix).
 * @param array  $installed_plugins   Inventory.
 * @return array|null
 */
function tsootc_autodetect_guess_widget_id_base( $id_base, array $installed_plugins ) {
	$id_lower = strtolower( (string) $id_base );
	if ( strlen( $id_lower ) < 3 ) {
		return null;
	}

	$index      = tsootc_autodetect_get_variant_index( $installed_plugins );
	$best_score = 0;
	$best_pl    = null;
	$second     = 0;

	foreach ( $index as $variant => $pl ) {
		$vlen = strlen( $variant );
		if ( $vlen < 4 ) {
			continue;
		}
		$score = 0;
		if ( 0 === strpos( $id_lower, $variant ) ) {
			$next = $id_lower[ $vlen ] ?? '';
			if ( '' === $next || '_' === $next || '-' === $next ) {
				$score = 100 + $vlen;
			}
		} elseif ( false !== strpos( $id_lower, $variant ) ) {
			$score = 40 + $vlen;
		}
		if ( $score > $best_score ) {
			$second     = $best_score;
			$best_score = $score;
			$best_pl    = $pl;
		} elseif ( $score > $second ) {
			$second = $score;
		}
	}

	if ( null === $best_pl || $best_score < 55 ) {
		return null;
	}
	// Avoid ambiguous short matches (e.g. wpt → WPTouch vs TSO wpt).
	if ( $second > 0 && ( $best_score - $second ) < 15 ) {
		return null;
	}

	$folder = strtolower( dirname( (string) $best_pl['file'] ) );
	return tsootc_autodetect_row_from_folder( $folder, $installed_plugins );
}

/**
 * Detect plugin for a widget_* option using registry + heuristics.
 *
 * @param string $option_name         Full option key (widget_*).
 * @param array  $installed_plugins   Inventory.
 * @return array|null
 */
function tsootc_autodetect_widget_option( $option_name, array $installed_plugins = array() ) {
	$lower = strtolower( (string) $option_name );
	if ( 0 !== strpos( $lower, 'widget_' ) ) {
		return null;
	}

	if ( function_exists( 'tsootc_is_wp_core_widget_option' ) && tsootc_is_wp_core_widget_option( $option_name ) ) {
		return null;
	}

	// A widget registered right now tells its owner; this does not depend on the cached map.
	$live_row = tsootc_autodetect_live_widget_row( $option_name, $installed_plugins );
	if ( is_array( $live_row ) ) {
		return $live_row;
	}

	// Registry or source evidence: the widget class itself belongs to that plugin or theme.
	$map = tsootc_autodetect_get_widget_map();
	if ( isset( $map['by_option'][ $lower ] ) ) {
		return tsootc_autodetect_mark_widget_evidence( tsootc_autodetect_row_from_folder( $map['by_option'][ $lower ], $installed_plugins ) );
	}

	$id_bases = function_exists( 'tsootc_get_widget_id_base_variants' )
		? tsootc_get_widget_id_base_variants( $option_name )
		: array( substr( $option_name, 7 ) );
	foreach ( $id_bases as $id_base ) {
		if ( isset( $map['by_id_base'][ $id_base ] ) ) {
			return tsootc_autodetect_mark_widget_evidence( tsootc_autodetect_row_from_folder( $map['by_id_base'][ $id_base ], $installed_plugins ) );
		}
	}

	foreach ( $id_bases as $id_base ) {
		$row = tsootc_autodetect_guess_widget_id_base( $id_base, $installed_plugins );
		if ( is_array( $row ) ) {
			return $row;
		}
	}

	return null;
}

/**
 * Try automatic prefix detection for any option name (installed plugins only).
 *
 * @param string $option_name         Option key.
 * @param array  $installed_plugins   Inventory.
 * @return array|null
 */
function tsootc_autodetect_option_prefix( $option_name, array $installed_plugins = array() ) {
	if ( empty( $installed_plugins ) ) {
		return null;
	}

	$lower = strtolower( (string) $option_name );
	$index = tsootc_autodetect_get_variant_index( $installed_plugins );

	foreach ( $index as $variant => $pl ) {
		$vlen = strlen( $variant );
		if ( $vlen < 5 ) {
			continue;
		}
		if ( 0 !== strpos( $lower, $variant ) ) {
			continue;
		}
		$next = $lower[ $vlen ] ?? '';
		if ( '' !== $next && '_' !== $next && '-' !== $next ) {
			continue;
		}
		$folder = strtolower( dirname( (string) $pl['file'] ) );
		return tsootc_autodetect_row_from_folder( $folder, $installed_plugins );
	}

	return null;
}
