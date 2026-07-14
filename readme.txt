=== Table Cron ===
Contributors: liedekef
Tags: cron, scheduling, performance, database
Requires at least: 5.2
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Replaces WordPress's option-based cron storage with a dedicated database table for proper task tracking.

== Description ==

WordPress stores all scheduled cron events in a single serialized row in `wp_options`. This causes concurrency issues, makes debugging difficult, and can lead to silently lost events.

Table Cron solves this by intercepting all cron operations via the official `pre_*` filters and storing each event as its own row in a dedicated database table.

**Features:**

* Fully backwards-compatible with `wp_schedule_event()` and `wp_schedule_single_event()`
* Admin page (Tools > Cron Tasks) with overdue indicators and bulk delete
* WordPress core cron hooks are protected from deletion
* Human-readable schedule names (e.g. "Once Hourly")
* `last_run` tracking for each event
* Duplicate detection for single events
* Automatic migration on activation and deactivation
* Multisite compatible

== Installation ==

1. Upload the `table-cron` folder to `/wp-content/plugins/`.
2. Activate the plugin through the Plugins menu.
3. Existing cron events are automatically migrated into the table.

== Frequently Asked Questions ==

= What happens when I deactivate the plugin? =

All events are migrated back to the `wp_options` cron row and the database table is dropped. No data is lost.

= Does this work with multisite? =

Yes. On non-multisite installs, `wp_update_user_counts` is also listed as a core hook.

= Can I delete WordPress core cron events? =

No. Core events (like `wp_version_check`, `wp_update_plugins`, etc.) are locked in the admin UI to prevent accidental deletion.

== Changelog ==

= 1.0.0 =
* Initial release.
