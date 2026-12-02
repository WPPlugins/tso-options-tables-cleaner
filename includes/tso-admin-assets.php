<?php
/**
 * Admin asset registration (CSS/JS) for TSO Options & Tables Cleaner.
 *
 * @package TSO_Options_Tables_Cleaner
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base URL for plugin assets (from main file define).
 *
 * @return string Trailing slash.
 */
function tsootc_admin_assets_base_url() {
	if ( defined( 'TSOOTC_URL' ) && '' !== TSOOTC_URL ) {
		return trailingslashit( TSOOTC_URL );
	}
	if ( defined( 'TSOOTC_FILE' ) ) {
		return trailingslashit( plugin_dir_url( TSOOTC_FILE ) );
	}
	return '';
}

/**
 * @return string
 */
function tsootc_admin_assets_version() {
	return defined( 'TSOOTC_VERSION' ) ? TSOOTC_VERSION : '1.0.0';
}

/**
 * Cache-busting version for a single asset file (filemtime).
 *
 * @param string $relative_path Path relative to plugin root, e.g. assets/js/admin-options.js.
 * @return string
 */
function tsootc_admin_asset_file_version( $relative_path ) {
	$relative_path = ltrim( (string) $relative_path, '/' );
	$base          = defined( 'TSOOTC_PATH' ) ? TSOOTC_PATH : '';
	if ( '' === $base || '' === $relative_path ) {
		return tsootc_admin_assets_version();
	}
	$path = $base . $relative_path;
	if ( is_readable( $path ) ) {
		return (string) filemtime( $path );
	}
	return tsootc_admin_assets_version();
}

/**
 * Enqueue admin styles/scripts on the plugin screen.
 *
 * @param string $hook_suffix Admin page hook.
 * @return void
 */
function tsootc_admin_register_assets( $hook_suffix ) {
	static $registered = false;

	if ( $registered ) {
		return;
	}

	$tsootc_admin_hooks = array(
		'tso-plugins_page_tso-options-tables-cleaner',
		'tools_page_tso-options-tables-cleaner', // legacy Tools placement / redirect race.
	);
	if ( ! in_array( $hook_suffix, $tsootc_admin_hooks, true ) ) {
		return;
	}

	$registered = true;

	$ver_shell   = tsootc_admin_asset_file_version( 'assets/js/admin-shell.js' );
	$ver_options = tsootc_admin_asset_file_version( 'assets/js/admin-options.js' );
	$url         = tsootc_admin_assets_base_url();
	if ( '' === $url ) {
		return;
	}

	if ( function_exists( 'tsootc_get_theme_boot_script' ) ) {
		wp_register_script( 'tsootc-theme-boot', false, array(), defined( 'TSOOTC_VERSION' ) ? TSOOTC_VERSION : false, false );
		wp_enqueue_script( 'tsootc-theme-boot' );
		wp_add_inline_script( 'tsootc-theme-boot', tsootc_get_theme_boot_script() );
	}

	wp_register_style(
		'tso-options-tables-cleaner-admin',
		$url . 'assets/css/admin.css',
		array(),
		tsootc_admin_asset_file_version( 'assets/css/admin.css' )
	);
	wp_enqueue_style( 'tso-options-tables-cleaner-admin' );
	wp_enqueue_style(
		'tso-options-tables-cleaner-admin-panels',
		$url . 'assets/css/admin-panels.css',
		array( 'tso-options-tables-cleaner-admin' ),
		tsootc_admin_asset_file_version( 'assets/css/admin-panels.css' )
	);

	$css_extra = tsootc_admin_get_extra_css();
	if ( '' !== $css_extra ) {
		wp_add_inline_style( 'tso-options-tables-cleaner-admin', $css_extra );
	}

	wp_register_script(
		'tso-options-tables-cleaner-admin',
		$url . 'assets/js/admin-shell.js',
		array(),
		$ver_shell,
		true
	);
	wp_enqueue_script( 'tso-options-tables-cleaner-admin' );

	wp_register_script(
		'tso-options-tables-cleaner-admin-ui-bindings',
		$url . 'assets/js/admin-ui-bindings.js',
		array( 'tso-options-tables-cleaner-admin' ),
		tsootc_admin_asset_file_version( 'assets/js/admin-ui-bindings.js' ),
		true
	);
	wp_enqueue_script( 'tso-options-tables-cleaner-admin-ui-bindings' );

	$tab = tsootc_get_admin_screen_tab( 'status' );

	$deps = array( 'tso-options-tables-cleaner-admin-ui-bindings' );
	if ( 'options' === $tab ) {
		wp_enqueue_style(
			'tso-options-tables-cleaner-admin-options',
			$url . 'assets/css/admin-options.css',
			array( 'tso-options-tables-cleaner-admin' ),
			tsootc_admin_asset_file_version( 'assets/css/admin-options.css' )
		);
		wp_enqueue_style(
			'tso-options-tables-cleaner-admin-autoload',
			$url . 'assets/css/admin-autoload.css',
			array( 'tso-options-tables-cleaner-admin-options' ),
			tsootc_admin_asset_file_version( 'assets/css/admin-autoload.css' )
		);
		wp_register_script(
			'tso-options-tables-cleaner-admin-options',
			$url . 'assets/js/admin-options.js',
			$deps,
			$ver_options,
			true
		);
		wp_enqueue_script( 'tso-options-tables-cleaner-admin-options' );
		wp_register_script(
			'tso-options-tables-cleaner-admin-autoload',
			$url . 'assets/js/admin-autoload.js',
			array( 'tso-options-tables-cleaner-admin-options' ),
			tsootc_admin_asset_file_version( 'assets/js/admin-autoload.js' ),
			true
		);
		wp_enqueue_script( 'tso-options-tables-cleaner-admin-autoload' );
		$deps[] = 'tso-options-tables-cleaner-admin-options';
	}
	if ( 'tables' === $tab ) {
		wp_enqueue_style(
			'tso-options-tables-cleaner-admin-options',
			$url . 'assets/css/admin-options.css',
			array( 'tso-options-tables-cleaner-admin' ),
			tsootc_admin_asset_file_version( 'assets/css/admin-options.css' )
		);
		wp_register_script(
			'tso-options-tables-cleaner-admin-tables',
			$url . 'assets/js/admin-tables.js',
			$deps,
			tsootc_admin_asset_file_version( 'assets/js/admin-tables.js' ),
			true
		);
		wp_enqueue_script( 'tso-options-tables-cleaner-admin-tables' );
		$deps[] = 'tso-options-tables-cleaner-admin-tables';
	}
	if ( 'history' === $tab ) {
		wp_register_script(
			'tso-options-tables-cleaner-admin-history',
			$url . 'assets/js/admin-history.js',
			$deps,
			tsootc_admin_asset_file_version( 'assets/js/admin-history.js' ),
			true
		);
		wp_enqueue_script( 'tso-options-tables-cleaner-admin-history' );
		wp_localize_script(
			'tso-options-tables-cleaner-admin-history',
			'tsootcHistoryConfig',
			tsootc_admin_get_history_script_config( function_exists( 'tsootc_get_ui_lang' ) ? tsootc_get_ui_lang() : 'ca' )
		);
	}
	if ( 'cron' === $tab ) {
		wp_register_script(
			'tso-options-tables-cleaner-admin-cron',
			$url . 'assets/js/admin-cron.js',
			$deps,
			tsootc_admin_asset_file_version( 'assets/js/admin-cron.js' ),
			true
		);
		wp_enqueue_script( 'tso-options-tables-cleaner-admin-cron' );
	}
	if ( 'backup' === $tab ) {
		wp_register_script(
			'tso-options-tables-cleaner-admin-backup',
			$url . 'assets/js/admin-backup.js',
			$deps,
			tsootc_admin_asset_file_version( 'assets/js/admin-backup.js' ),
			true
		);
		wp_enqueue_script( 'tso-options-tables-cleaner-admin-backup' );
	}

	$lang      = function_exists( 'tsootc_get_ui_lang' ) ? tsootc_get_ui_lang() : 'ca';
	$admin_cfg = tsootc_admin_get_script_config( $lang );

	if ( function_exists( 'tsootc_theme_coords' ) ) {
		$coords                 = tsootc_theme_coords();
		$admin_cfg['timezone']  = function_exists( 'tsootc_theme_timezone_string' ) ? tsootc_theme_timezone_string() : '';
		$admin_cfg['lat']       = isset( $coords['lat'] ) ? (float) $coords['lat'] : 41.39;
		$admin_cfg['lng']       = isset( $coords['lng'] ) ? (float) $coords['lng'] : 2.17;
		$admin_cfg['themeI18n'] = function_exists( 'tsootc_theme_i18n' ) ? tsootc_theme_i18n( $lang ) : array();
	}

	if ( 'options' === $tab ) {
		$options_cfg = tsootc_admin_get_options_script_config( $lang );
		$admin_cfg['assignGroups']            = isset( $options_cfg['assignGroups'] ) ? $options_cfg['assignGroups'] : array();
		$admin_cfg['assignSelectPlaceholder'] = isset( $options_cfg['assignSelectPlaceholder'] ) ? $options_cfg['assignSelectPlaceholder'] : '';
		$admin_cfg['assignBtnExisting']       = isset( $options_cfg['assignBtnExisting'] ) ? $options_cfg['assignBtnExisting'] : '';
		$admin_cfg['assignBtnNew']            = isset( $options_cfg['assignBtnNew'] ) ? $options_cfg['assignBtnNew'] : '';
		$admin_cfg['assignBtnSaving']         = isset( $options_cfg['assignBtnSaving'] ) ? $options_cfg['assignBtnSaving'] : '';
		$admin_cfg['assignSelectGroup'] = isset( $options_cfg['assignSelectGroup'] ) ? $options_cfg['assignSelectGroup'] : '';
		$admin_cfg['assignSaveError'] = isset( $options_cfg['assignSaveError'] ) ? $options_cfg['assignSaveError'] : '';
		$admin_cfg['assignEditTitle'] = isset( $options_cfg['assignEditTitle'] ) ? $options_cfg['assignEditTitle'] : '';
		$admin_cfg['autoloadLabelOff'] = isset( $options_cfg['autoloadLabelOff'] ) ? $options_cfg['autoloadLabelOff'] : '';
		$admin_cfg['autoloadLabelOn'] = isset( $options_cfg['autoloadLabelOn'] ) ? $options_cfg['autoloadLabelOn'] : '';
		$admin_cfg['assignBulkSummaryTpl']    = isset( $options_cfg['assignBulkSummaryTpl'] ) ? $options_cfg['assignBulkSummaryTpl'] : '';
		$admin_cfg['confirmDetectionPrompt']    = isset( $options_cfg['confirmDetectionPrompt'] ) ? $options_cfg['confirmDetectionPrompt'] : '';
		$admin_cfg['confirmError']              = isset( $options_cfg['confirmError'] ) ? $options_cfg['confirmError'] : '';
		wp_localize_script(
			'tso-options-tables-cleaner-admin-options',
			'tsootcOptionsConfig',
			$options_cfg
		);
	}

	if ( 'tables' === $tab ) {
		$table_assign_cfg = tsootc_admin_get_options_script_config( $lang );
		$admin_cfg['assignGroups']            = isset( $table_assign_cfg['assignGroups'] ) ? $table_assign_cfg['assignGroups'] : array();
		$admin_cfg['assignSelectPlaceholder'] = isset( $table_assign_cfg['assignSelectPlaceholder'] ) ? $table_assign_cfg['assignSelectPlaceholder'] : '';
		$admin_cfg['assignBtnExisting']       = isset( $table_assign_cfg['assignBtnExisting'] ) ? $table_assign_cfg['assignBtnExisting'] : '';
		$admin_cfg['assignBtnNew']            = isset( $table_assign_cfg['assignBtnNew'] ) ? $table_assign_cfg['assignBtnNew'] : '';
		$admin_cfg['assignBtnSaving']         = isset( $table_assign_cfg['assignBtnSaving'] ) ? $table_assign_cfg['assignBtnSaving'] : '';
		$admin_cfg['confirmDetectionPrompt']  = __( 'Confirm automatic assignment for table:', 'tso-options-tables-cleaner' );
		$admin_cfg['confirmError']            = isset( $table_assign_cfg['confirmError'] ) ? $table_assign_cfg['confirmError'] : '';
		$admin_cfg['extraTablesDeleteEnabled'] = function_exists( 'tsootc_extra_table_delete_is_enabled' )
			? (bool) tsootc_extra_table_delete_is_enabled()
			: false;
		$admin_cfg['extraTablesDeleteSaving']  = __( 'Saving…', 'tso-options-tables-cleaner' );
	}

	if ( 'backup' === $tab ) {
		$admin_cfg['backup'] = array(
			'selectedOne'   => /* translators: %s: number */ _x( '%d selected', 'Backup bulk bar: one table selected', 'tso-options-tables-cleaner' ),
			'selectedMany'  => /* translators: %s: number */ _x( '%d selected', 'Backup bulk bar: several tables selected', 'tso-options-tables-cleaner' ),
			'confirmBulk'   => /* translators: %s: number */ __( 'Delete %d selected backup(s)?', 'tso-options-tables-cleaner' ),
			'creatingBusy'  => __( '⏳ Creating backup…', 'tso-options-tables-cleaner' ),
			'deletingBusy'  => __( '⏳ Deleting…', 'tso-options-tables-cleaner' ),
		);
	}

	wp_localize_script(
		'tso-options-tables-cleaner-admin',
		'tsootcAdminConfig',
		$admin_cfg
	);

	if ( 'cron' === $tab ) {
		wp_localize_script(
			'tso-options-tables-cleaner-admin-cron',
			'tsootcCronConfig',
			tsootc_admin_get_cron_script_config( $lang )
		);
	}

	// Hide third-party admin notices on this screen. Do NOT carve out bare
	// .notice-success: promo/review nags (Media Cleaner, etc.) use that class and
	// WordPress core relocates them into #tso-wrap. Only first-party TSO markers stay.
	$tsootc_body = 'body:is(.tools_page_tso-options-tables-cleaner, .tso-plugins_page_tso-options-tables-cleaner)';
	$guard  = $tsootc_body . ' #wpbody-content > h1{display:none!important;}';
	$guard .= $tsootc_body . ' #wpbody-content .notice,';
	$guard .= $tsootc_body . ' #wpbody-content .updated,';
	$guard .= $tsootc_body . ' #wpbody-content .update-nag,';
	$guard .= $tsootc_body . ' #wpbody-content div.error{display:none!important;}';
	$guard .= $tsootc_body . ' #tso-wrap .tso-notice-success{display:flex!important;}';
	$guard .= $tsootc_body . ' #tso-wrap .tso-notice-warning{display:flex!important;}';
	$guard .= $tsootc_body . ' #tso-wrap .tso-notice-info{display:flex!important;}';
	$guard .= $tsootc_body . ' #tso-wrap .tso-notice-flex{display:flex!important;}';
	$guard .= $tsootc_body . ' #tso-wrap .notice.tsootc-own-notice{display:block!important;}';
	// Win over page-specific show rules when TSO Admin Notices marked a notice.
	$guard .= $tsootc_body . ' #wpbody-content [data-tsoan-hide],';
	$guard .= $tsootc_body . ' #wpbody-content .tsoan-hidden-group{display:none!important;}';
	wp_add_inline_style( 'tso-options-tables-cleaner-admin', $guard );

	// Night theme last (after tab CSS) so contrast overrides always win.
	$night_deps = array( 'tso-options-tables-cleaner-admin-panels' );
	if ( wp_style_is( 'tso-options-tables-cleaner-admin-options', 'enqueued' ) ) {
		$night_deps[] = 'tso-options-tables-cleaner-admin-options';
	}
	if ( wp_style_is( 'tso-options-tables-cleaner-admin-autoload', 'enqueued' ) ) {
		$night_deps[] = 'tso-options-tables-cleaner-admin-autoload';
	}
	wp_enqueue_style(
		'tso-options-tables-cleaner-admin-theme-night',
		$url . 'assets/css/admin-theme-night.css',
		$night_deps,
		tsootc_admin_asset_file_version( 'assets/css/admin-theme-night.css' )
	);

	$hide_foreign_notices_js = <<<'JS'
(function () {
    if (!(document.body.classList.contains('tools_page_tso-options-tables-cleaner') || document.body.classList.contains('tso-plugins_page_tso-options-tables-cleaner'))) {
        return;
    }
    function isOwnNotice(el) {
        // First-party markers only — never bare .notice-success (promo nags use it).
        return el.classList.contains('tso-notice-success')
            || el.classList.contains('tso-notice-warning')
            || el.classList.contains('tso-notice-info')
            || el.classList.contains('tso-notice-flex')
            || el.classList.contains('tsootc-own-notice');
    }
    function hideForeignNotices() {
        var root = document.getElementById('wpbody-content');
        if (!root) {
            return;
        }
        root.querySelectorAll('.notice, .updated, .update-nag, div.error').forEach(function (el) {
            if (el.hasAttribute('data-tsoan-hide') || el.closest('.tsoan-hidden-group')) {
                el.style.setProperty('display', 'none', 'important');
                return;
            }
            if (el.hasAttribute('data-tsoan-keep') || isOwnNotice(el)) {
                return;
            }
            if (el.classList.contains('notice') || el.classList.contains('updated') || el.classList.contains('update-nag') || el.classList.contains('error')) {
                el.style.setProperty('display', 'none', 'important');
            }
        });
    }
    hideForeignNotices();
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', hideForeignNotices);
    }
    if (window.MutationObserver) {
        var root = document.getElementById('wpbody-content');
        if (root) {
            new MutationObserver(hideForeignNotices).observe(root, { childList: true, subtree: true });
        }
    }
})();
JS;
	wp_add_inline_script( 'tso-options-tables-cleaner-admin', $hide_foreign_notices_js, 'after' );
}
add_action( 'admin_enqueue_scripts', 'tsootc_admin_register_assets' );

/**
 * Extra CSS not yet split to static files (autoload panel severity modifiers).
 *
 * @return string
 */
function tsootc_admin_get_extra_css() {
	// Critical layout safety net (also covers float clear if admin.css is late/cached).
	return '
#tso-wrap{max-width:100%;box-sizing:border-box}
#tso-wrap .tso-nav-inner,#tso-wrap .tso-tab-inner{max-width:1100px;width:100%;margin:0 auto;box-sizing:border-box}
#tso-wrap .tso-nav-inner{padding:8px 20px 0}
#tso-wrap .tso-tab-inner{padding:0 20px}
#tso-wrap .tso-nav-top{display:flex;align-items:center;justify-content:space-between;gap:12px 16px;flex-wrap:wrap;margin-bottom:10px}
#tso-wrap .tso-main-tabs{display:flex;flex-wrap:wrap;gap:8px;width:100%;max-width:100%;min-width:0;margin:0 0 4px;padding:10px;box-sizing:border-box;overflow:hidden;background:var(--tsootc-surface,#fff);border:1px solid var(--tsootc-border,#e2e4e7);border-radius:12px}
#tso-wrap .tso-main-tabs .tso-main-tab{display:inline-flex;align-items:center;flex:0 1 auto;min-width:0;max-width:100%;margin:0;border:1px solid var(--tsootc-border,#dcdcde);background:var(--tsootc-surface,#fff);color:var(--tsootc-text,#1d2327);font-size:13px;font-weight:500;line-height:1.35;padding:10px 14px;border-radius:8px;text-decoration:none;box-sizing:border-box}
#tso-wrap .tso-main-tabs .tso-main-tab.is-active{background:var(--tsootc-accent,var(--wp-admin-theme-color,#2271b1))!important;border-color:var(--tsootc-accent,var(--wp-admin-theme-color,#2271b1))!important;color:#fff!important;font-weight:700}
#tso-wrap .tso-tab-content{clear:both;display:block;width:100%;box-sizing:border-box}
#tso-wrap .tso-stats-grid{display:grid!important;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:10px;margin-bottom:24px;width:100%}
#tso-wrap .tso-actions-grid{display:grid!important;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px;width:100%}
#tso-wrap .tso-lang-switch{display:flex;align-items:center;gap:5px}
#tso-wrap .tso-action-card,.tso-action-card{display:flex;flex-direction:column;gap:10px}
.tso-al-panel.tso-al-severity-high .tso-al-head{background:#fff5f5}
.tso-al-panel.tso-al-severity-high{border-left-color:#dc3232}
.tso-al-panel.tso-al-severity-high .tso-al-total{color:#dc3232}
.tso-al-panel.tso-al-severity-medium .tso-al-head{background:#fffbf0}
.tso-al-panel.tso-al-severity-medium{border-left-color:#f56e28}
.tso-al-panel.tso-al-severity-medium .tso-al-total{color:#f56e28}
.tso-al-panel.tso-al-severity-low .tso-al-head{background:#f5fff6}
.tso-al-panel.tso-al-severity-low{border-left-color:#46b450}
.tso-al-panel.tso-al-severity-low .tso-al-total{color:#46b450}
';
}

/**
 * Localized strings and AJAX config for admin scripts.
 *
 * @param string $lang UI language.
 * @return array<string,mixed>
 */
function tsootc_admin_get_script_config( $lang ) {
	return array(
		'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
		'nonce'     => wp_create_nonce( TSOOTC_NONCE_AJAX ),
		'formNonce' => wp_create_nonce( TSOOTC_NONCE_FORM ),
		'lang'      => array(
			/* translators: %d: number of options */
			'confirmDeleteOptionsOne'  => __( 'DELETE %d selected option?', 'tso-options-tables-cleaner' ),
			/* translators: %d: number of options */
			'confirmDeleteOptionsMany' => __( 'DELETE %d selected options?', 'tso-options-tables-cleaner' ),
			/* translators: %d: number of tables */
			'tablesSelectedOne'        => _x( '%d selected', 'Tables bulk bar: one selected (feminine)', 'tso-options-tables-cleaner' ),
			/* translators: %d: number of tables */
			'tablesSelectedMany'       => _x( '%d selected', 'Tables bulk bar: several selected (feminine)', 'tso-options-tables-cleaner' ),
		),
		'optimize'  => array(
			'confirm'           => __( 'Optimize all fragmented database tables?
This may take several seconds on large databases.', 'tso-options-tables-cleaner' ),
			'btnBusy'           => __( '⏳ Optimizing...', 'tso-options-tables-cleaner' ),
			'btnLabel'          => __( '🔧 Optimize fragmented tables', 'tso-options-tables-cleaner' ),
			/* translators: %d: number of tables */
			'headerOne'         => __( '🔧 Optimization result — %d table processed', 'tso-options-tables-cleaner' ),
			/* translators: %d: number of tables */
			'headerMany'        => __( '🔧 Optimization result — %d tables processed', 'tso-options-tables-cleaner' ),
			'completedNoErrors' => __( '✅ Completed without errors', 'tso-options-tables-cleaner' ),
			/* translators: %s: error message */
			'errorFmt'          => __( 'Error: %s', 'tso-options-tables-cleaner' ),
			'fragWord'          => _x( 'fragmented', 'Optimize: word after size, plural', 'tso-options-tables-cleaner' ),
			'fragNoTitle'       => __( 'No fragmentation', 'tso-options-tables-cleaner' ),
			'allOptimizedSub'   => __( 'All tables are optimized', 'tso-options-tables-cleaner' ),
			'fragSummaryTpl'    => __( 'Fragmented free space (DATA_FREE): {before} KB → {after} KB · ~{freed} KB reclaimed.', 'tso-options-tables-cleaner' ),
			'noFragMaintTpl'    => __( 'No relevant DATA_FREE was reported before; {n} tables were processed (maintenance).', 'tso-options-tables-cleaner' ),
			'schemaStaleNote'   => __( 'Note: information_schema can take a few seconds to refresh; if KB do not change, reload the page.', 'tso-options-tables-cleaner' ),
		),
		'common'    => array(
			/* translators: %s: error detail */
			'networkErrorFmt'         => __( 'Network error: %s', 'tso-options-tables-cleaner' ),
			'unknownShort'            => __( 'unknown', 'tso-options-tables-cleaner' ),
			'unknownLong'             => __( 'Unknown error', 'tso-options-tables-cleaner' ),
			/* translators: %s: error message */
			'errorDeletingTableFmt'   => __( 'Error deleting table: %s', 'tso-options-tables-cleaner' ),
			/* translators: %s: error message */
			'errorExportingSqlFmt'    => __( 'Error exporting SQL: %s', 'tso-options-tables-cleaner' ),
			/* translators: %s: list of table names */
			'couldNotDeleteFmt'       => __( 'Could not delete: %s', 'tso-options-tables-cleaner' ),
			'deleteBlockedShort'      => __( 'Deletion blocked', 'tso-options-tables-cleaner' ),
			'deleteSelectionBlocked'  => __( 'Some selected tables cannot be deleted safely:', 'tso-options-tables-cleaner' ),
			'deleteCreatesSnapshot'   => __( 'Before deleting, a restorable backup will be created automatically. You can open it from the Database backup tab (same contents as the «💾» button—a downloadable .sql file from that tab).', 'tso-options-tables-cleaner' ),
			'deleteTableConfirmLabel' => __( 'DELETE TABLE', 'tso-options-tables-cleaner' ),
			'deleteTablesBulkLabel'   => __( 'DELETE TABLES', 'tso-options-tables-cleaner' ),
			'deleteTypeTablePrompt'   => __( 'Type the exact table name to confirm deletion:', 'tso-options-tables-cleaner' ),
			'deleteTypeBulkPrompt'    => __( 'Type DELETE to confirm bulk deletion:', 'tso-options-tables-cleaner' ),
			'deleteConfirmMismatch' => __( 'The confirmation did not match. Deletion cancelled.', 'tso-options-tables-cleaner' ),
			/* translators: %s: backup file name */
			'deleteSnapshotCreatedFmt' => __( 'Restore point created: %s', 'tso-options-tables-cleaner' ),
			'deleteCompleted'         => __( 'Table deleted.', 'tso-options-tables-cleaner' ),
			'bulkDeleteCompleted'     => __( 'Tables deleted.', 'tso-options-tables-cleaner' ),
			'deleteBusy'              => __( 'Deleting...', 'tso-options-tables-cleaner' ),
			'bulkDeleteBtn'           => __( '🗑️ Delete selected', 'tso-options-tables-cleaner' ),
			'bulkExportBtn'           => __( '🧾 Export DROP SQL', 'tso-options-tables-cleaner' ),
			'exportBusy'              => __( 'Exporting SQL...', 'tso-options-tables-cleaner' ),
			/* translators: %s: list of table names */
			'exportPartialFmt'        => __( 'Some tables were skipped from the export: %s', 'tso-options-tables-cleaner' ),
			/* translators: %s: error message */
			'errorFmt'                => __( 'Error: %s', 'tso-options-tables-cleaner' ),
			/* translators: %s: option name */
			'deleteOptionConfirm'     => __( 'DELETE %s?', 'tso-options-tables-cleaner' ),
			'optionsDeletedOne'       => __( 'Option deleted.', 'tso-options-tables-cleaner' ),
			'optionsDeletedMany'      => /* translators: %s: number */ __( '%d options deleted.', 'tso-options-tables-cleaner' ),
			'optionsDeleting'         => __( 'Deleting...', 'tso-options-tables-cleaner' ),
		),
		'rename'    => array(
			'originalPrefix' => __( 'Original name (internal):', 'tso-options-tables-cleaner' ),
		),
		'autoClean' => array(
			'savedOk'       => _x( 'Saved. Next: ', 'Cron screen: saved message prefix', 'tso-options-tables-cleaner' ),
			'savedOff'      => __( 'Saved (disabled)', 'tso-options-tables-cleaner' ),
			'nextLabel'     => _x( 'Next', 'Cron screen: next run label', 'tso-options-tables-cleaner' ),
			'notScheduled'  => _x( 'Not scheduled', 'Cron screen: no schedule label', 'tso-options-tables-cleaner' ),
		),
		'cleanup'   => array(
			'busy'        => __( '⏳ Cleaning...', 'tso-options-tables-cleaner' ),
			'entries'     => __( ' entries', 'tso-options-tables-cleaner' ),
			'alreadyClean'=> __( ' — already clean', 'tso-options-tables-cleaner' ),
			'nothingClean'=> _x( '✅ Nothing to clean', 'Cleanup screen: nothing to clean (script)', 'tso-options-tables-cleaner' ),
		),
		'modalCopy' => array(
			'copied' => __( 'Content copied to clipboard.', 'tso-options-tables-cleaner' ),
			'empty'  => __( 'Nothing to copy.', 'tso-options-tables-cleaner' ),
			'failed' => __( 'Could not copy. Select the text manually.', 'tso-options-tables-cleaner' ),
		),
		'tableInspector' => array(
			'loading'       => __( 'Loading table data...', 'tso-options-tables-cleaner' ),
			'overview'      => __( 'Technical summary', 'tso-options-tables-cleaner' ),
			'columns'       => __( 'Columns', 'tso-options-tables-cleaner' ),
			'indexes'       => __( 'Indexes', 'tso-options-tables-cleaner' ),
			'sampleRows'    => __( 'Sample rows', 'tso-options-tables-cleaner' ),
			'createTable'   => __( 'CREATE TABLE', 'tso-options-tables-cleaner' ),
			'notAvailable'  => '—',
			'noRows'        => __( 'The table has no sample rows.', 'tso-options-tables-cleaner' ),
			'sampleLimitTpl'=> /* translators: 1: text, 2: number */ __( '%1$s (LIMIT %2$d)', 'tso-options-tables-cleaner' ),
			'emptyRaw'      => __( '(empty)', 'tso-options-tables-cleaner' ),
			'serializedBadge'=> __( '🔢 PHP serialized', 'tso-options-tables-cleaner' ),
			'previewLabel'  => __( '👁️ Preview', 'tso-options-tables-cleaner' ),
			'editLabel'     => __( '✏️ Edit', 'tso-options-tables-cleaner' ),
			'saveChange'    => __( '💾 Save change', 'tso-options-tables-cleaner' ),
			'saving'        => __( '⏳ Saving...', 'tso-options-tables-cleaner' ),
			'saved'         => __( 'Saved!', 'tso-options-tables-cleaner' ),
			'saveError'     => __( 'Error saving.', 'tso-options-tables-cleaner' ),
			'engine'        => _x( 'Engine', 'Table detail: storage engine label (keep English term)', 'tso-options-tables-cleaner' ),
			'rowFormat'     => __( 'Row format', 'tso-options-tables-cleaner' ),
			'collation'     => __( 'Collation', 'tso-options-tables-cleaner' ),
			'rowsApprox'    => __( 'Approx. rows', 'tso-options-tables-cleaner' ),
			'dataSize'      => __( 'Data', 'tso-options-tables-cleaner' ),
			'indexSize'     => __( 'Indexes', 'tso-options-tables-cleaner' ),
			'freeSize'      => __( 'Fragmentation', 'tso-options-tables-cleaner' ),
			'totalSize'     => __( 'Total', 'tso-options-tables-cleaner' ),
			'autoIncrement' => __( 'Auto increment', 'tso-options-tables-cleaner' ),
			'created'       => __( 'Created', 'tso-options-tables-cleaner' ),
			'updated'       => _x( 'Updated', 'Table last updated (feminine)', 'tso-options-tables-cleaner' ),
			'columnsCount'  => __( 'Columns', 'tso-options-tables-cleaner' ),
			'indexesCount'  => __( 'Indexes', 'tso-options-tables-cleaner' ),
			'colName'       => __( 'Name', 'tso-options-tables-cleaner' ),
			'colType'       => __( 'Type', 'tso-options-tables-cleaner' ),
			'colNullable'   => __( 'Null', 'tso-options-tables-cleaner' ),
			'colKey'        => __( 'Key', 'tso-options-tables-cleaner' ),
			'colDefault'    => __( 'Default', 'tso-options-tables-cleaner' ),
			'colExtra'      => __( 'Extra', 'tso-options-tables-cleaner' ),
			'idxName'       => __( 'Index', 'tso-options-tables-cleaner' ),
			'idxType'       => __( 'Type', 'tso-options-tables-cleaner' ),
			'idxUnique'     => __( 'Unique', 'tso-options-tables-cleaner' ),
			'idxColumns'    => __( 'Columns', 'tso-options-tables-cleaner' ),
			'yes'           => __( 'Yes', 'tso-options-tables-cleaner' ),
			'no'            => 'No',
		),
	);
}

/**
 * Push assign-group list into admin JS after the options payload is built.
 *
 * @param array<string,string> $assign_groups Internal key => display label.
 * @return void
 */
function tsootc_admin_inject_assign_groups_script( array $assign_groups ) {
	if ( empty( $assign_groups ) ) {
		return;
	}

	$json   = wp_json_encode( $assign_groups );
	$inline = '(function(){var g=' . $json . ';'
		. 'var o=window.tsootcOptionsConfig=window.tsootcOptionsConfig||{};o.assignGroups=g;'
		. 'var a=window.tsootcAdminConfig=window.tsootcAdminConfig||{};a.assignGroups=g;})();';

	wp_add_inline_script( 'tso-options-tables-cleaner-admin', $inline, 'before' );
	wp_add_inline_script( 'tso-options-tables-cleaner-admin-options', $inline, 'before' );
}

function tsootc_admin_get_options_script_config( $lang ) {
	$plugins = function_exists( 'tsootc_get_installed_plugins' ) ? tsootc_get_installed_plugins() : array();
	$assign  = function_exists( 'tsootc_get_existing_group_names_light' )
		? tsootc_get_existing_group_names_light( $plugins )
		: ( function_exists( 'tsootc_get_existing_group_names' ) ? tsootc_get_existing_group_names( $plugins ) : array() );

	if ( function_exists( 'tsootc_options_tab_get_cached_payload' ) ) {
		$cached = tsootc_options_tab_get_cached_payload();
		if ( is_array( $cached ) && ! empty( $cached['group_names'] ) && is_array( $cached['group_names'] ) ) {
			$assign = $cached['group_names'];
		} elseif ( is_array( $cached ) && ! empty( $cached['grouped'] ) && is_array( $cached['grouped'] )
			&& function_exists( 'tsootc_options_tab_group_names_from_grouped' ) ) {
			$assign = tsootc_options_tab_group_names_from_grouped( $cached['grouped'], $plugins );
		}
	}

	return array(
		/* translators: 1: number of options in the group, 2: total size (e.g. 12 KB) */
		'groupMetaOne'              => _x( '%1$s entry · %2$s', 'Group header counter (JavaScript): one entry', 'tso-options-tables-cleaner' ),
		/* translators: 1: number of options in the group, 2: total size (e.g. 12 KB) */
		'groupMetaMany'             => _x( '%1$s entries · %2$s', 'Group header counter (JavaScript): several entries', 'tso-options-tables-cleaner' ),
		'reloadSync'                => __( 'Reload the page to sync.', 'tso-options-tables-cleaner' ),
		'selectAtLeast'             => __( 'Select at least one option.', 'tso-options-tables-cleaner' ),
		/* translators: %s: option name */
		'disableAutoloadConfirm'    => __( 'Disable autoload for %s?', 'tso-options-tables-cleaner' ),
		/* translators: %s: option name */
		'enableAutoloadConfirm'     => __( 'Enable autoload for %s?', 'tso-options-tables-cleaner' ),
		'assignSelectPlaceholder'   => __( '-- Select a group --', 'tso-options-tables-cleaner' ),
		'assignBtnExisting'         => __( 'Assign to group', 'tso-options-tables-cleaner' ),
		'assignBtnNew'              => __( 'Create and assign', 'tso-options-tables-cleaner' ),
		'assignBtnSaving'           => __( 'Saving...', 'tso-options-tables-cleaner' ),
		'assignSelectGroup'         => __( 'Select an existing group or create a new one.', 'tso-options-tables-cleaner' ),
		'assignSaveError'           => __( 'Error saving the assignment.', 'tso-options-tables-cleaner' ),
		'assignEditTitle'           => __( 'Edit assignment', 'tso-options-tables-cleaner' ),
		'autoloadLabelOff'          => '🔇 ' . _x( 'auto', 'autoload toggle button label', 'tso-options-tables-cleaner' ),
		'autoloadLabelOn'           => '🔊 ' . _x( 'auto', 'autoload toggle button label', 'tso-options-tables-cleaner' ),
		'assignBulkSummaryTpl'      => /* translators: %s: number */ __( '%d options selected', 'tso-options-tables-cleaner' ),
		'confirmDetectionPrompt'    => __( 'Confirm automatic assignment for:', 'tso-options-tables-cleaner' ),
		'confirmError'              => __( 'Could not confirm.', 'tso-options-tables-cleaner' ),
		'assignGroups'              => $assign,
	);
}

/**
 * History tab localized strings.
 *
 * @param string $lang UI language.
 * @return array<string,string>
 */
function tsootc_admin_get_history_script_config( $lang = 'ca' ) {
	return array(
		'clearConfirm' => _x( 'Clear all history? This action cannot be undone.', 'History screen: confirm clearing the log (script)', 'tso-options-tables-cleaner' ),
		'clearedMsg'   => __( 'History cleared.', 'tso-options-tables-cleaner' ),
		'histBtnLabel' => __( '🗑️ Clear history', 'tso-options-tables-cleaner' ),
	);
}

/**
 * Cron tab localized strings.
 *
 * @param string $lang UI language.
 * @return array<string,string>
 */
function tsootc_admin_get_cron_script_config( $lang ) {
	return array(
		'confirmDelete'     => __( 'Remove this event from cron?', 'tso-options-tables-cleaner' ),
		'confirmDeleteCore' => __( '⚠️ This hook is WordPress core maintenance. Are you sure you want to remove it?', 'tso-options-tables-cleaner' ),
		'confirmClear'      => __( 'Remove ALL instances of this hook?', 'tso-options-tables-cleaner' ),
		'confirmRun'        => __( 'Run this hook right now? It may change the database.', 'tso-options-tables-cleaner' ),
		'confirmPause'      => __( 'Pause (unschedule) this event?', 'tso-options-tables-cleaner' ),
		'confirmResume'     => __( 'Restore to cron (next run ~1 min)?', 'tso-options-tables-cleaner' ),
		'ok'                => __( 'Done', 'tso-options-tables-cleaner' ),
		/* translators: %s: error message */
		'errorFmt'          => __( 'Error: %s', 'tso-options-tables-cleaner' ),
	);
}

if ( ! function_exists( 'tsootc_enqueue_assets' ) ) {
	/**
	 * Enqueue hook alias — delegates to {@see tsootc_admin_register_assets()}.
	 *
	 * @param string $hook_suffix Admin page hook suffix.
	 * @return void
	 */
	function tsootc_enqueue_assets( $hook_suffix ) {
		tsootc_admin_register_assets( $hook_suffix );
	}
}
