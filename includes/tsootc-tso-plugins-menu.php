<?php
/**
 * Shared TSO Plugins parent menu + branded hub + Options & Tables Cleaner submenu.
 *
 * Idempotent parent slug `tso-plugins` at position 81.1. Full branded hub matches
 * the Link Inspector reference. WP keeps one callback for the parent slug — first
 * `add_menu_page` wins unless a later branded plugin re-binds with a hub
 * version >= `$GLOBALS['tsoplugins_hub_version']` (see claim @ admin_menu 999).
 * Late-move @ admin_menu 9999 forces `$menu` key `'81.1'` when a sibling
 * registered the parent without a position.
 *
 * Bump TSOOTC_TSO_PLUGINS_HUB_VERSION whenever hub UX changes so this copy
 * can reclaim the page from older stubs/siblings.
 *
 * @package TSO_Options_Tables_Cleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Branded hub UI version for multi-plugin binding.
 *
 * Shared convention: `$GLOBALS['tsoplugins_hub_version']` (prefix ≥ 5 chars).
 * Highest version wins the late claim of `toplevel_page_tso-plugins`.
 */
if ( ! defined( 'TSOOTC_TSO_PLUGINS_HUB_VERSION' ) ) {
	define( 'TSOOTC_TSO_PLUGINS_HUB_VERSION', 3 );
}

/**
 * Canonical admin URL for this plugin’s screens (under TSO Plugins).
 *
 * @param array<string,scalar|array> $args Optional query args (page defaults to main screen).
 * @return string
 */
function tsootc_admin_page_url( $args = array() ) {
	if ( ! is_array( $args ) ) {
		$args = array();
	}
	if ( ! isset( $args['page'] ) ) {
		$args['page'] = 'tso-options-tables-cleaner';
	}

	return add_query_arg( urlencode_deep( $args ), admin_url( 'admin.php' ) );
}

/**
 * Shared parent menu icon: PC mouse matching Tu Soporte Online logo.
 *
 * Full 20×20 viewBox (dashicon weight). Identical data-URI across TSO plugins.
 * Precomputed data-URI avoids runtime base64_encode() (PHPCS discourages it).
 *
 * @return string Data-URI for add_menu_page.
 */
function tsootc_tso_plugins_menu_icon() {
	return 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyMCAyMCI+PHBhdGggZmlsbD0iYmxhY2siIGZpbGwtcnVsZT0iZXZlbm9kZCIgZD0iTTEwIC41QzYuMi41IDMuMiAzLjMgMy4yIDYuOHY1LjRjMCAzLjUgMyA2LjMgNi44IDYuM3M2LjgtMi44IDYuOC02LjNWNi44QzE2LjggMy4zIDEzLjguNSAxMCAuNXpNOS4xIDIuMmgxLjh2NS4ySDkuMVYyLjJ6bS00LjYgNi4zaDExdjEuMTVoLTExVjguNXoiLz48cGF0aCBmaWxsPSJub25lIiBzdHJva2U9ImJsYWNrIiBzdHJva2Utd2lkdGg9IjEuNCIgc3Ryb2tlLWxpbmVjYXA9InJvdW5kIiBkPSJNMTAgMTguNmMxLjM1LjQ1IDIuOS4xNSAzLjgtLjg1Ii8+PC9zdmc+';
}

/**
 * Idempotent shared parent: TSO Plugins @ position 81.1.
 *
 * If the parent already exists, still records intent to claim via the late
 * re-bind (versioned). Creating the parent sets the shared hub version.
 *
 * @return void
 */
function tsootc_ensure_tso_plugins_parent() {
	if ( ! empty( $GLOBALS['admin_page_hooks']['tso-plugins'] ) ) {
		return;
	}

	add_menu_page(
		'TSO Plugins',
		'TSO Plugins',
		'manage_options',
		'tso-plugins',
		'tsootc_render_tso_plugins_hub',
		tsootc_tso_plugins_menu_icon(),
		81.1
	);

	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Shared hub version. Same key in every TSO plugin.
	$GLOBALS['tsoplugins_hub_version'] = (int) TSOOTC_TSO_PLUGINS_HUB_VERSION;
}

/**
 * Rename the auto first submenu row to the hub label (EN source / CA catalog).
 *
 * @return void
 */
function tsootc_rename_tso_plugins_hub_submenu() {
	global $submenu;

	if ( empty( $submenu['tso-plugins'] ) || ! is_array( $submenu['tso-plugins'] ) ) {
		return;
	}

	foreach ( $submenu['tso-plugins'] as $index => $item ) {
		if ( isset( $item[2] ) && 'tso-plugins' === $item[2] ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional hub submenu label.
			$submenu['tso-plugins'][ $index ][0] = __( 'More plugins', 'tso-options-tables-cleaner' );
			break;
		}
	}
}

/**
 * Force the shared mouse icon on the parent menu item.
 *
 * @return void
 */
function tsootc_sync_tso_plugins_menu_icon() {
	global $menu;

	$icon = tsootc_tso_plugins_menu_icon();
	if ( ! is_array( $menu ) ) {
		return;
	}

	foreach ( $menu as $index => $item ) {
		if ( isset( $item[2] ) && 'tso-plugins' === $item[2] ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Shared TSO mouse icon contract.
			$menu[ $index ][6] = $icon;
			break;
		}
	}
}

/**
 * Late re-bind: claim the branded hub when this plugin’s hub version wins.
 *
 * WordPress keeps one callback for slug `tso-plugins`. Stubs or older hubs that
 * registered first are replaced when this version is >= the bound version.
 *
 * @return void
 */
function tsootc_claim_tso_plugins_hub() {
	$mine  = (int) TSOOTC_TSO_PLUGINS_HUB_VERSION;
	$bound = isset( $GLOBALS['tsoplugins_hub_version'] ) ? (int) $GLOBALS['tsoplugins_hub_version'] : 0;

	if ( $mine < $bound ) {
		return;
	}

	if ( empty( $GLOBALS['admin_page_hooks']['tso-plugins'] ) ) {
		return;
	}

	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Shared hub version. Same key in every TSO plugin.
	$GLOBALS['tsoplugins_hub_version'] = $mine;

	remove_all_actions( 'toplevel_page_tso-plugins' );
	add_action( 'toplevel_page_tso-plugins', 'tsootc_render_tso_plugins_hub' );

	tsootc_sync_tso_plugins_menu_icon();
	tsootc_rename_tso_plugins_hub_submenu();
}
add_action( 'admin_menu', 'tsootc_claim_tso_plugins_hub', 999 );

/**
 * Force TSO Plugins to sit at menu key 81.1 (under Settings).
 *
 * A sibling that called add_menu_page without a position appends the item;
 * later plugins skip creating the parent, so the bottom placement sticks.
 * Late-move the existing row onto string key '81.1'.
 *
 * @return void
 */
function tsootc_ensure_tso_plugins_menu_position() {
	global $menu;

	if ( ! is_array( $menu ) ) {
		return;
	}

	$found_key = null;
	$item      = null;
	foreach ( $menu as $key => $entry ) {
		if ( isset( $entry[2] ) && 'tso-plugins' === $entry[2] ) {
			$found_key = $key;
			$item      = $entry;
			break;
		}
	}

	if ( null === $found_key || ! is_array( $item ) ) {
		return;
	}

	if ( '81.1' === (string) $found_key ) {
		return;
	}

	unset( $menu[ $found_key ] );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Locked TSO Plugins position under Settings.
	$menu['81.1'] = $item;
}
add_action( 'admin_menu', 'tsootc_ensure_tso_plugins_menu_position', 9999 );

/**
 * Register Options & Tables Cleaner under TSO Plugins (no Tools dual link).
 *
 * @return string|false Hook suffix from add_submenu_page.
 */
function tsootc_register_admin_submenu() {
	tsootc_ensure_tso_plugins_parent();
	tsootc_rename_tso_plugins_hub_submenu();

	return add_submenu_page(
		'tso-plugins',
		__( 'TSO Options & Tables Cleaner', 'tso-options-tables-cleaner' ),
		__( 'Options & Tables Cleaner', 'tso-options-tables-cleaner' ),
		'manage_options',
		'tso-options-tables-cleaner',
		'tsootc_page',
		2
	);
}

/**
 * Redirect legacy Tools URLs to admin.php under TSO Plugins.
 *
 * Runs on admin_menu (before WordPress' page access check). admin_init is too
 * late: tools.php?page=tso-options-tables-cleaner already died with no permission.
 *
 * @return void
 */
function tsootc_redirect_legacy_admin_urls() {
	if ( ! is_admin() || wp_doing_ajax() ) {
		return;
	}

	global $pagenow;
	if ( 'tools.php' !== $pagenow ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only legacy page slug redirect.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'tso-options-tables-cleaner' !== $page ) {
		return;
	}

	$args = array();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only legacy URL redirect; values sanitized below.
	foreach ( $_GET as $key => $value ) {
		$key = sanitize_key( wp_unslash( (string) $key ) );
		if ( '' === $key ) {
			continue;
		}
		if ( is_array( $value ) ) {
			$args[ $key ] = map_deep( wp_unslash( $value ), 'sanitize_text_field' );
		} else {
			$args[ $key ] = sanitize_text_field( wp_unslash( (string) $value ) );
		}
	}

	wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
	exit;
}
add_action( 'admin_menu', 'tsootc_redirect_legacy_admin_urls', 0 );

/**
 * Enqueue menu marks + hub styles on every admin screen (menu is global).
 *
 * @return void
 */
function tsootc_enqueue_tso_plugins_menu_style() {
	$css = TSOOTC_PATH . 'assets/css/tsootc-tso-plugins-menu.css';
	$ver = is_readable( $css ) ? TSOOTC_VERSION . '.' . (string) filemtime( $css ) : TSOOTC_VERSION;
	wp_enqueue_style(
		'tsootc-tso-plugins-menu',
		TSOOTC_URL . 'assets/css/tsootc-tso-plugins-menu.css',
		array(),
		$ver
	);
}
add_action( 'admin_enqueue_scripts', 'tsootc_enqueue_tso_plugins_menu_style' );

/**
 * Shared Ko-fi donation URL (same as other TSO .org plugins).
 *
 * @return string
 */
function tsootc_tso_plugins_kofi_url() {
	return 'https://ko-fi.com/deadko_cat/goal?g=0';
}

/**
 * Donation page for non–WordPress.org TSO products.
 *
 * @return string
 */
function tsootc_tso_plugins_site_donate_url() {
	return 'https://www.tusoporteonline.es/blog/gracias-por-tu-donacion';
}

/**
 * Plugin installer search URL (wp-admin) for a .org slug.
 *
 * @param string $slug Plugin directory slug.
 * @return string
 */
function tsootc_tso_plugins_installer_url( $slug ) {
	return admin_url(
		'plugin-install.php?s=' . rawurlencode( $slug ) . '&tab=search&type=term'
	);
}

/**
 * Hub status for a plugin main file: active, inactive, or missing.
 *
 * @param string $plugin_file Relative plugin file (e.g. folder/plugin.php).
 * @return string active|inactive|missing
 */
function tsootc_tso_plugins_hub_status( $plugin_file ) {
	if ( '' === $plugin_file ) {
		return 'missing';
	}

	if ( ! function_exists( 'is_plugin_active' ) || ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( is_plugin_active( $plugin_file ) ) {
		return 'active';
	}

	$installed = get_plugins();
	if ( isset( $installed[ $plugin_file ] ) ) {
		return 'inactive';
	}

	return 'missing';
}

/**
 * Nonced activate URL for an installed inactive plugin.
 *
 * @param string $plugin_file Relative plugin file.
 * @return string
 */
function tsootc_tso_plugins_activate_url( $plugin_file ) {
	return wp_nonce_url(
		self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $plugin_file ) ),
		'activate-plugin_' . $plugin_file
	);
}

/**
 * Promo hub: branded catalog (.org six + non-.org secondary).
 *
 * Identical UX to the Link Inspector reference hub. Bound via add_menu_page
 * and/or late claim when TSOOTC_TSO_PLUGINS_HUB_VERSION wins
 * `$GLOBALS['tsoplugins_hub_version']`.
 *
 * @return void
 */
function tsootc_render_tso_plugins_hub() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$org_plugins    = tsootc_tso_plugins_hub_org_catalog();
	$other_products = tsootc_tso_plugins_hub_other_catalog();
	$site_url       = 'https://www.tusoporteonline.es/blog/';
	$kofi_url       = tsootc_tso_plugins_kofi_url();
	$site_donate    = tsootc_tso_plugins_site_donate_url();
	?>
	<div class="wrap tsootc-hub-wrap">
		<hr class="wp-header-end">
		<header class="tsootc-hub-hero">
			<span class="tsootc-hub-hero-icon" aria-hidden="true"></span>
			<div class="tsootc-hub-hero-text">
				<p class="tsootc-hub-kicker">Tu Soporte Online</p>
				<h1><?php esc_html_e( 'More free plugins and themes', 'tso-options-tables-cleaner' ); ?></h1>
				<p class="tsootc-hub-intro">
					<?php esc_html_e( 'Free tools from Tu Soporte Online. Install from WordPress.org when available, or open a product that is already active.', 'tso-options-tables-cleaner' ); ?>
				</p>
				<p class="tsootc-hub-site">
					<a href="<?php echo esc_url( $site_url ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Visit tusoporteonline.es/blog', 'tso-options-tables-cleaner' ); ?>
					</a>
				</p>
				<p class="tsootc-hub-site">
					<a href="<?php echo esc_url( 'https://profiles.wordpress.org/deadko/' ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'WordPress.org profile', 'tso-options-tables-cleaner' ); ?>
					</a>
				</p>
			</div>
		</header>

		<section class="tsootc-hub-section" aria-labelledby="tsootc-hub-org-heading">
			<h2 id="tsootc-hub-org-heading"><?php esc_html_e( 'On WordPress.org', 'tso-options-tables-cleaner' ); ?></h2>
			<ul class="tsootc-hub-list">
				<?php foreach ( $org_plugins as $plugin ) : ?>
					<?php
					$org_url       = 'https://wordpress.org/plugins/' . $plugin['slug'] . '/';
					$installer_url = tsootc_tso_plugins_installer_url( $plugin['slug'] );
					$status        = tsootc_tso_plugins_hub_status( isset( $plugin['file'] ) ? $plugin['file'] : '' );
					?>
					<li class="tsootc-hub-item">
						<div class="tsootc-hub-item-main">
							<span class="tsootc-hub-name"><?php echo esc_html( $plugin['title'] ); ?></span>
							<?php if ( 'missing' === $status ) : ?>
								<p class="tsootc-hub-summary"><?php echo esc_html( $plugin['summary'] ); ?></p>
							<?php endif; ?>
						</div>
						<span class="tsootc-hub-actions">
							<?php if ( 'active' === $status ) : ?>
								<span class="tsootc-hub-badge tsootc-hub-badge-active"><?php esc_html_e( 'Active', 'tso-options-tables-cleaner' ); ?></span>
								<a class="button button-secondary" href="<?php echo esc_url( $plugin['open_url'] ); ?>"><?php esc_html_e( 'Open', 'tso-options-tables-cleaner' ); ?></a>
							<?php elseif ( 'inactive' === $status ) : ?>
								<span class="tsootc-hub-badge"><?php esc_html_e( 'Inactive', 'tso-options-tables-cleaner' ); ?></span>
								<a class="button button-primary" href="<?php echo esc_url( tsootc_tso_plugins_activate_url( $plugin['file'] ) ); ?>"><?php esc_html_e( 'Activate', 'tso-options-tables-cleaner' ); ?></a>
							<?php else : ?>
								<a class="button button-primary" href="<?php echo esc_url( $installer_url ); ?>"><?php esc_html_e( 'Install from your site', 'tso-options-tables-cleaner' ); ?></a>
								<a class="button button-secondary" href="<?php echo esc_url( $org_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View on WordPress.org', 'tso-options-tables-cleaner' ); ?></a>
							<?php endif; ?>
						</span>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="tsootc-hub-donate-row">
				<a class="tsootc-hub-donate" href="<?php echo esc_url( $kofi_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( '☕ Support this plugin', 'tso-options-tables-cleaner' ); ?></a>
			</p>
		</section>

		<section class="tsootc-hub-section tsootc-hub-section-other" aria-labelledby="tsootc-hub-other-heading">
			<h2 id="tsootc-hub-other-heading"><?php esc_html_e( 'Other TSO products (not on WordPress.org)', 'tso-options-tables-cleaner' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'These are distributed outside the WordPress.org plugin directory.', 'tso-options-tables-cleaner' ); ?>
			</p>
			<ul class="tsootc-hub-list">
				<?php foreach ( $other_products as $product ) : ?>
					<?php
					$status       = tsootc_tso_plugins_hub_status( isset( $product['file'] ) ? $product['file'] : '' );
					$widgets_only = ! empty( $product['widgets_only'] );
					$can_open     = ( 'active' === $status ) && ! empty( $product['open_url'] ) && false !== strpos( $product['open_url'], 'admin.php?page=' );
					?>
					<li class="tsootc-hub-item">
						<div class="tsootc-hub-item-main">
							<span class="tsootc-hub-name"><?php echo esc_html( $product['title'] ); ?></span>
							<?php if ( 'missing' === $status ) : ?>
								<p class="tsootc-hub-summary"><?php echo esc_html( $product['summary'] ); ?></p>
								<?php if ( ! empty( $product['note'] ) ) : ?>
									<p class="tsootc-hub-note"><?php echo esc_html( $product['note'] ); ?></p>
								<?php endif; ?>
							<?php endif; ?>
						</div>
						<span class="tsootc-hub-actions">
							<?php if ( $can_open ) : ?>
								<span class="tsootc-hub-badge tsootc-hub-badge-active"><?php esc_html_e( 'Active', 'tso-options-tables-cleaner' ); ?></span>
								<a class="button button-secondary" href="<?php echo esc_url( $product['open_url'] ); ?>"><?php esc_html_e( 'Open', 'tso-options-tables-cleaner' ); ?></a>
							<?php elseif ( 'active' === $status && $widgets_only ) : ?>
								<span class="tsootc-hub-badge tsootc-hub-badge-active"><?php esc_html_e( 'Active', 'tso-options-tables-cleaner' ); ?></span>
								<a class="button button-primary" href="<?php echo esc_url( admin_url( 'widgets.php' ) ); ?>"><?php esc_html_e( 'Widgets', 'tso-options-tables-cleaner' ); ?></a>
							<?php elseif ( 'inactive' === $status ) : ?>
								<span class="tsootc-hub-badge"><?php esc_html_e( 'Inactive', 'tso-options-tables-cleaner' ); ?></span>
								<a class="button button-primary" href="<?php echo esc_url( tsootc_tso_plugins_activate_url( $product['file'] ) ); ?>"><?php esc_html_e( 'Activate', 'tso-options-tables-cleaner' ); ?></a>
							<?php elseif ( 'missing' === $status ) : ?>
								<a class="button button-primary" href="<?php echo esc_url( $site_donate ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Download', 'tso-options-tables-cleaner' ); ?></a>
								<?php if ( ! empty( $product['open_url'] ) && false === strpos( $product['open_url'], 'admin.php?page=' ) ) : ?>
									<a class="button button-secondary" href="<?php echo esc_url( $product['open_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Visit site', 'tso-options-tables-cleaner' ); ?></a>
								<?php endif; ?>
							<?php endif; ?>
						</span>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="tsootc-hub-donate-row">
				<a class="tsootc-hub-donate" href="<?php echo esc_url( $site_donate ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( '☕ Support Tu Soporte Online', 'tso-options-tables-cleaner' ); ?></a>
			</p>
		</section>
	</div>
	<?php
}

/**
 * Catalog rows for the WordPress.org block.
 *
 * @return array<int,array<string,string>>
 */
function tsootc_tso_plugins_hub_org_catalog() {
	return array(
		array(
			'title'    => __( 'Swiss Knife', 'tso-options-tables-cleaner' ),
			'summary'  => __( 'All-in-one maintenance toolkit: clean options and tables, inspect the stack, manage cron, mail and developer tools from one dashboard.', 'tso-options-tables-cleaner' ),
			'slug'     => 'tso-swiss-knife-advanced-maintenance-developer-toolkit',
			'file'     => 'tso-swiss-knife-advanced-maintenance-developer-toolkit/tso-swiss-knife.php',
			'open_url' => admin_url( 'admin.php?page=tso-swiss-knife' ),
		),
		array(
			'title'    => __( 'Options & Tables Cleaner', 'tso-options-tables-cleaner' ),
			'summary'  => __( 'Keep your WordPress database lean and fast. Clean wp_options, orphan metadata, revisions and leftover tables — with SQL backups before you delete anything.', 'tso-options-tables-cleaner' ),
			'slug'     => 'tso-options-tables-cleaner',
			'file'     => 'tso-options-tables-cleaner/tso-options-tables-cleaner.php',
			'open_url' => tsootc_admin_page_url(),
		),
		array(
			'title'    => __( 'Link Inspector', 'tso-options-tables-cleaner' ),
			'summary'  => __( 'Find and fix broken links across your whole site without opening each post. Checks posts, pages, menus and more for SEO hygiene and peace of mind.', 'tso-options-tables-cleaner' ),
			'slug'     => 'tso-link-inspector',
			'file'     => 'tso-link-inspector/tso-link-inspector.php',
			'open_url' => admin_url( 'admin.php?page=tso-link-inspector' ),
		),
		array(
			'title'    => __( 'Stack Inspector', 'tso-options-tables-cleaner' ),
			'summary'  => __( 'Know where a plugin is still used before you remove it. Scans shortcodes, blocks and meta and gives a safe, review or risk verdict.', 'tso-options-tables-cleaner' ),
			'slug'     => 'tso-stack-inspector',
			'file'     => 'tso-stack-inspector/tso-stack-inspector.php',
			'open_url' => admin_url( 'admin.php?page=tso-stack-inspector' ),
		),
		array(
			'title'    => __( 'Login Organizer', 'tso-options-tables-cleaner' ),
			'summary'  => __( 'Give your site its own login, registration and password-reset pages so visitors never see wp-login.php. Optional redirects, restrictions and two-factor auth.', 'tso-options-tables-cleaner' ),
			'slug'     => 'tso-login-organizer',
			'file'     => 'tso-login-organizer/tso-login-organizer.php',
			'open_url' => admin_url( 'admin.php?page=tso-login-organizer' ),
		),
		array(
			'title'    => __( 'Image Master', 'tso-options-tables-cleaner' ),
			'summary'  => __( 'Convert uploads to WebP or AVIF, compress PDFs and repair your media library. Finds orphan images, leftover sizes and broken image URLs.', 'tso-options-tables-cleaner' ),
			'slug'     => 'tso-image-master',
			'file'     => 'tso-image-master/tso-image-master.php',
			'open_url' => admin_url( 'admin.php?page=tso-image-master' ),
		),
	);
}

/**
 * Catalog rows for the non–WordPress.org block.
 *
 * @return array<int,array<string,string>>
 */
function tsootc_tso_plugins_hub_other_catalog() {
	return array(
		array(
			'title'    => __( 'Admin Notices', 'tso-options-tables-cleaner' ),
			'summary'  => __( 'Hides annoying plugin notices (promos, backups, “please rate us”) in wp-admin while keeping WordPress core notices intact. Reveal them anytime from the admin bar.', 'tso-options-tables-cleaner' ),
			'file'     => 'tso-admin-notices/tso-admin-notices.php',
			'open_url' => admin_url( 'admin.php?page=tso-admin-notices' ),
			'note'     => '',
		),
		array(
			'title'    => __( 'RSS Noticias', 'tso-options-tables-cleaner' ),
			'summary'  => __( 'Shows news from an RSS feed in a widget or block — handy for Tu Soporte Online headlines on your own site.', 'tso-options-tables-cleaner' ),
			'file'     => 'tso-widget-rss-noticias/tso-widget-rss-noticias.php',
			'open_url' => admin_url( 'admin.php?page=tso-widget-rss-noticias' ),
			'note'     => '',
		),
		array(
			'title'        => __( 'Tabs Widget', 'tso-options-tables-cleaner' ),
			'summary'      => __( 'Tabbed content widget and block to group posts or custom panels without cluttering the sidebar.', 'tso-options-tables-cleaner' ),
			'file'         => 'tso-tabs-widget/tso-tabs-widget.php',
			'open_url'     => '',
			'widgets_only' => true,
			'note'         => __( 'Widget / block — no admin settings page.', 'tso-options-tables-cleaner' ),
		),
		array(
			'title'        => __( 'Tabla Liga', 'tso-options-tables-cleaner' ),
			'summary'      => __( 'League standings table via widget or shortcode — scores and ranking for sports sites.', 'tso-options-tables-cleaner' ),
			'file'         => 'tso-tabla-liga/tso-tabla-liga.php',
			'open_url'     => '',
			'widgets_only' => true,
			'note'         => __( 'Widget / shortcode — no admin settings page.', 'tso-options-tables-cleaner' ),
		),
		array(
			'title'    => __( 'TSO Blog (theme)', 'tso-options-tables-cleaner' ),
			'summary'  => __( 'The Tu Soporte Online blog theme. Customize layout and branding under Appearance.', 'tso-options-tables-cleaner' ),
			'file'     => '',
			'open_url' => 'https://www.tusoporteonline.es/blog/',
			'note'     => __( 'Theme — customize in Appearance.', 'tso-options-tables-cleaner' ),
		),
	);
}
