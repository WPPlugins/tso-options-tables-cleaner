=== TSO Options & Tables Cleaner ===

Contributors: deadko
Donate link: https://ko-fi.com/deadko_cat
Tags: database, cleanup, optimization, maintenance, wp-options
Requires at least: 6.1
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.5.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Database cleanup for wp_options, orphan metadata, revisions, and unused tables. Includes backups. English, Spanish, and Catalan.

== Description ==

TSO Options & Tables Cleaner is a database maintenance plugin for WordPress. It helps you clean wp_options, orphan metadata, revisions, and leftover plugin tables, with backups and table optimization.

**Features:**

* **Current status** — Dashboard tab with database size, options/transients summary, autoload highlights, and quick links to cleanup actions
* **General cleanup** — Remove expired transients, post revisions, auto-drafts, trashed posts and comments, orphan post/comment/user/term metadata
* **wp_options manager** — Browse, search and delete orphan options grouped by plugin, with autoload management and plugin detection for 300+ known plugins
* **Extra tables** — Detect and remove tables left by uninstalled plugins (see detection limitations below)
* **Plugin & theme history** — Track installation, activation, deactivation and deletion events for plugins and themes
* **Database backup** — Export the full database to SQL, download, restore or delete backups stored in wp-content/uploads/tso-options-tables-cleaner/backups/
* **Table optimizer** — Run OPTIMIZE TABLE on all fragmented WordPress tables
* **Interface languages** — Catalan, Spanish and English UI with per-user language preference
* **Cache-plugin compatible** — Compatible with LiteSpeed Cache and other caching plugins

**Detection is heuristic, not perfect**

WordPress does not record which database table belongs to which plugin. TSO Options & Tables Cleaner infers ownership from table prefixes, plugin folders on disk, install history, and other signals. That works well for many sites, but it cannot be 100% accurate in every case.

You may occasionally see:

* A table marked as **probably orphaned** while the plugin is still installed or active (false positive)
* A leftover table **not flagged** as orphaned after uninstall (false negative)
* **Recent activity** on a table because MySQL metadata was updated (maintenance, repair, or unreliable timestamps on some engines) even though the plugin is gone
* **Unclear ownership** for shared prefixes, renamed plugin folders, or custom tables

The plugin is intentionally conservative: when confidence is low, delete actions are blocked and you will see **Review only**. Always check the plugin list, export SQL before dropping tables, and use manual assignment when the automatic label looks wrong. Never delete a table unless you are sure it is safe for your site.

== Installation ==

1. Upload the plugin folder to /wp-content/plugins/
2. Activate the plugin through the Plugins screen in WordPress
3. Go to TSO Plugins > Options & Tables Cleaner to start cleaning

== Frequently Asked Questions ==

= Is it safe to delete options from inactive plugins? =

Yes. Options from inactive plugins can be deleted safely. The plugin marks active plugin options with a warning so you can identify them.

= Is plugin and table detection always accurate? =

No. Detection is heuristic. WordPress does not store a definitive link between each table or option and its plugin. TSO uses prefixes, folder names, history, and other clues. Results are usually helpful, but false positives and false negatives can happen — especially after plugin renames, shared prefixes, stale maps, or unusual custom setups.

= Why does a table show as orphaned when the plugin is still active? =

Usually because automatic detection matched an outdated path, a label-only prefix map, or conflicting signals. Reload the Extra tables tab after plugin updates. If the label is wrong, use **Assign** to link the table to the correct plugin, or export SQL and review before deleting anything.

= Why is delete blocked for a table that looks orphaned? =

Delete is allowed only when status and usage signals both look safe. If MySQL reports recent writes, the plugin folder still exists but is inactive, or ownership is uncertain, the UI shows **Review only** to reduce the risk of dropping a table still in use. Export the SQL backup and verify manually when in doubt.

= Where are the backups stored? =

In wp-content/uploads/tso-options-tables-cleaner/backups/. This directory is protected by .htaccess and an index.php to prevent direct access. Files are stored locally and never transmitted to any external service.

= What happens to backups when I uninstall the plugin? =

Uninstall removes the plugin-owned uploads folder (including SQL backups and options-tab cache). Download any backups you want to keep before deleting the plugin from WordPress.

= Does it work with LiteSpeed Cache? =

Yes. The plugin sends the appropriate no-cache headers and LiteSpeed Cache API calls to avoid caching the admin interface.

= What data does this plugin store? =

Only the administrator interface language preference (Catalan, Spanish or English), saved as user meta (tso_ui_lang). No data is sent to external servers.

== Privacy Policy ==

TSO Options & Tables Cleaner does not collect, transmit, or share any personal data with external services.

Data stored locally:

* Language preference: The administrator's chosen UI language (Catalan, Spanish or English) is stored in wp_usermeta under the key tso_ui_lang. This data stays on your server and is never transmitted anywhere.
* Plugin/theme history: A log of plugin and theme events is stored in wp_options under the key tso_plugin_history. This log is optional and can be cleared at any time from the History tab.
* Database backups: SQL backup files are stored locally in wp-content/uploads/tso-options-tables-cleaner/backups/ and are never uploaded to any external service. They are removed when you uninstall the plugin (download first if you need to keep them).
* Scan state: two short-lived transients (tso_options_tables_cleaner_activation_scan_queue and tso_options_tables_cleaner_scan_spawn) hold the plugins waiting for a code scan and a single-use token for the background scan. They are removed when the scan ends, expire on their own, and are deleted on uninstall.

No external connections: This plugin does not make any HTTP requests to external servers, does not use analytics, and does not track usage of any kind. The only request it makes is a non-blocking request to your own site's admin-ajax.php (action tsootc_run_scan_queue, protected by a single-use token) that runs the plugin code scan in the background. It never leaves your server.

== Changelog ==

= 1.5.1 =
* Improvement: widgets are grouped under the plugin or theme that ships them (including Jetpack widgets and widgets of switched-off modules) instead of the shared Widgets group.
* Improvement: the Cron tab no longer flags events whose plugin attaches the callback only when needed, and each orphaned event says why.
* Improvement: fewer duplicate database queries on the Options tab.
* Fix: notices on the TSO Plugins screen appear in the standard WordPress position.

= 1.5.0 =
* Fix: Action Scheduler options left after the plugin that bundled it is removed are grouped as a shared component instead of unconfirmed.
* Fix: options of a removed plugin (e.g. Theme My Login tml_* and widget keys) stay grouped under that plugin instead of falling back to unconfirmed; ownership is also remembered before a plugin is deleted, and on "Refresh detection" for installed plugins (strong evidence only, never overwrites existing entries).
* Fix: options starting with gsg_ (XML Sitemap Generator for Google, IndexNow keys) are detected as that plugin, not left without plugin.
* Improvement: the badge of a removed plugin's options group now says the leftovers are "probably" safe to delete, matching the notice below it.
* Improvement: all interface texts now use standard WordPress translations (gettext), so the plugin can be translated into any language; Catalan, Spanish and English keep working as before.

= 1.4.9 =
* Improvement: the History screen opens at once; the pending code scan runs in the background.
* Improvement: installs, updates, and sites with DISABLE_WP_CRON no longer wait for the code scan.
* Fix: the first History load no longer stops at the 120-second PHP limit.
* Fix: History keeps the "Activated" row and records new keys once per plugin.
* Fix: theme installs are recorded in History.

See changelog.txt in the plugin folder for older versions.
