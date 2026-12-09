<?php
/*
 * Plugin Name: WP-Crontable
 * Description: Replaces WordPress's option-based cron storage with a dedicated database table for proper task tracking.
 * Version:     1.0.0
 * Author:      liedekef
 * License:     GPL-2.0
 * Text Domain: wp-crontable
 *
 * Intercepts all cron operations via the official pre_* filters and stores
 * individual scheduled events in a dedicated database table instead of a
 * single serialized option row. Fully backwards-compatible with plugins that
 * use the standard wp_schedule_event() / wp_schedule_single_event() API.
 *
 * On activation the existing cron option is migrated into the table.
 * On deactivation the table contents are migrated back and the table is dropped.
 */

defined( 'ABSPATH' ) || exit;

define( 'TABLE_CRON_VERSION', '1.0.0' );
define( 'TABLE_CRON_TABLE', 'cron' );

// Bumped when a schema change needs a one-time ALTER on existing installs.
define( 'TABLE_CRON_DB_VERSION', '2' );

/*
 * Safely unserialize data without allowing object instantiation.
 */
function table_cron_unserialize( $data ) {
    return is_serialized( $data ) ? unserialize( $data, array( 'allowed_classes' => false ) ) : $data;
}

/*
 * One-time schema upgrades dbDelta() can't express (e.g. storage engine).
 * //Runs on admin_init so it also catches plain file-update deploys, not
 * //just (re)activation.
 */
function table_cron_maybe_upgrade_schema() {
    global $wpdb;

    if ( get_option( 'table_cron_db_version' ) === TABLE_CRON_DB_VERSION ) {
        return;
    }

    $table = $wpdb->prefix . TABLE_CRON_TABLE;

    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
        $wpdb->query( "ALTER TABLE {$table} ENGINE=InnoDB" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    update_option( 'table_cron_db_version', TABLE_CRON_DB_VERSION );
}
//add_action( 'admin_init', 'table_cron_maybe_upgrade_schema' );

/* =========================================================================
 * Table Creation / Migration
 * =========================================================================
 */

/*
 * Create the cron tasks table and migrate any existing option-based events.
 *
 * Called on plugin activation and during the fallback schema check.
 */
function table_cron_create_table() {
    global $wpdb;

    $table   = $wpdb->prefix . TABLE_CRON_TABLE;
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        hook          VARCHAR(255)    NOT NULL DEFAULT '',
        timestamp     BIGINT UNSIGNED NOT NULL DEFAULT 0,
        schedule      VARCHAR(255)    DEFAULT NULL,
        interval_sec  INT UNSIGNED    DEFAULT NULL,
        args          LONGTEXT,
        args_hash     VARCHAR(32)     NOT NULL DEFAULT '',
        last_run      BIGINT UNSIGNED DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY idx_hook_args  (hook, args_hash),
        KEY idx_scheduled  (timestamp),
        UNIQUE KEY uniq_hook_args_ts (hook(191), args_hash, timestamp)
    ) ENGINE=InnoDB {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );

    table_cron_maybe_upgrade_schema();

    $created = ( $wpdb->get_var(
        $wpdb->prepare( 'SHOW TABLES LIKE %s', $table )
    ) === $table );

    if ( $created ) {
        // set the instanciated table_ready var to true
        Table_Cron::instance()->set_table_ready( true );
        table_cron_migrate_from_option();
        update_option( 'table_cron_version', TABLE_CRON_VERSION );
    }

    return $created;
}

/*
 * Migrate events from the legacy wp_options `cron` row into the table.
 *
 * Runs silently; if the table already has rows the option is left untouched
 * so that a re-activation does not create duplicates.
 */
function table_cron_migrate_from_option() {
    global $wpdb;

    $table = $wpdb->prefix . TABLE_CRON_TABLE;

    $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    if ( $count > 0 ) {
        return;
    }

    // Read the raw option value directly from wp_options to bypass
    // our own pre_option_cron filter, which would return the (empty)
    // table contents instead of the legacy data we need to migrate.
    $raw = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            'cron'
        )
    );
    $cron = table_cron_unserialize( $raw );
    if ( ! is_array( $cron ) ) {
        return;
    }

    unset( $cron['version'] );

    $rows = array();

    foreach ( $cron as $timestamp => $hooks ) {
        if ( ! is_array( $hooks ) ) {
            continue;
        }
        foreach ( $hooks as $hook => $events ) {
            if ( ! is_array( $events ) ) {
                continue;
            }
            foreach ( $events as $hash => $data ) {
                $args      = isset( $data['args'] ) ? $data['args'] : array();
                $schedule  = isset( $data['schedule'] ) ? $data['schedule'] : null;
                $interval  = isset( $data['interval'] ) ? (int) $data['interval'] : null;
                $args_hash = is_string( $hash ) && 32 === strlen( $hash ) ? $hash : md5( serialize( $args ) );

                $rows[] = array(
                    'hook'         => $hook,
                    'timestamp'    => (int) $timestamp,
                    'schedule'     => $schedule,
                    'interval_sec' => $interval,
                    'args'         => maybe_serialize( $args ),
                    'args_hash'    => $args_hash,
                );
            }
        }
    }

    if ( empty( $rows ) ) {
        return;
    }

    foreach ( $rows as $row ) {
        $wpdb->insert( $table, $row );
    }

    // Leave a minimal placeholder in the legacy `cron` option so WP core
    // does not complain about a missing option. We can't call update_option()
    // here since that would go through our own pre_update_option_cron filter
    // and try to sync back into the table we're still migrating into.
    $wpdb->update(
        $wpdb->options,
        array( 'option_value' => serialize( array( 'version' => 2 ) ) ),
        array( 'option_name' => 'cron' ),
        array( '%s' ), array( '%s' )
    );
}

/*
 * Verify the table exists on every admin_init / init and create it if needed.
 * Currently commented out, should not be needed
 * This covers edge cases where the table was dropped or the activation hook
 * did not fire (e.g. manual file copy).
 */
/*
function table_cron_schema_check() {
    global $wpdb;

    $table = $wpdb->prefix . TABLE_CRON_TABLE;
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
        return;
    }

    table_cron_create_table();
}
add_action( 'init', 'table_cron_schema_check' );
*/

/* =========================================================================
 * Cron Interception — the core of the replacement.
 *
 * Each handler returns a non-null value through the pre_* filter to
 * short-circuit the default option-based code path.
 * =========================================================================
 */

class Table_Cron {

    /* @var Table_Cron|null */
    private static $instance = null;

    /* @var string Fully-qualified table name. */
    private $table;

    /* @var int|null Cached GMT timestamp for the current request. */
    private $gmt_time;

    /* @var bool|null Cached table-existence check. */
    private $table_ready;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . TABLE_CRON_TABLE;

        // Schedule event (single + recurring).
        add_filter( 'pre_schedule_event', array( $this, 'filter_schedule_event' ), 5, 3 );

        // Reschedule recurring event.
        add_filter( 'pre_reschedule_event', array( $this, 'filter_reschedule_event' ), 5, 3 );

        // Unschedule a specific event.
        add_filter( 'pre_unschedule_event', array( $this, 'filter_unschedule_event' ), 5, 5 );

        // Clear all events for a hook (optionally matching args).
        add_filter( 'pre_clear_scheduled_hook', array( $this, 'filter_clear_scheduled_hook' ), 5, 4 );

        // Unschedule all events for a hook regardless of args.
        add_filter( 'pre_unschedule_hook', array( $this, 'filter_unschedule_hook' ), 5, 3 );

        // Retrieve a scheduled event.
        add_filter( 'pre_get_scheduled_event', array( $this, 'filter_get_scheduled_event' ), 5, 4 );

        // Retrieve all ready-to-run events.
        add_filter( 'pre_get_ready_cron_jobs', array( $this, 'filter_get_ready_cron_jobs' ), 5, 1 );

        // Intercept direct get_option('cron') calls.
        add_filter( 'pre_option_cron', array( $this, 'filter_pre_option_cron' ), 5, 3 );

        // Intercept direct update_option('cron') calls.
        add_filter( 'pre_update_option_cron', array( $this, 'filter_pre_update_option_cron' ), 5, 3 );
    }

    /*
     * Return the current GMT time (cached per request).
     */
    private function now() {
        if ( null === $this->gmt_time ) {
            $this->gmt_time = microtime( true );
        }
        return $this->gmt_time;
    }

    /*
     * Check whether the table exists (cached per request).
     *
     * Returns false if the table is missing so that filter handlers can
     * fall through to the default option-based code path.
     */
    private function table_exists() {
        if ( null === $this->table_ready ) {
            global $wpdb;
            $this->table_ready = ( $wpdb->get_var(
                $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table )
            ) === $this->table );
        }
        return $this->table_ready;
    }

    /*
     * Set the cached table-existence flag directly.
     *
     * @param bool $ready Whether the table is known to exist right now.
     */
    public function set_table_ready( $ready ) {
        $this->table_ready = (bool) $ready;
    }

    /*
     * Intercept wp_schedule_single_event() and wp_schedule_event().
     *
     * @param null|bool|WP_Error $pre      Existing filter value (null = proceed).
     * @param object             $event    Event data object.
     * @param bool               $wp_error Whether to return a WP_Error on failure.
     * @return bool|WP_Error True on success, false/WP_Error on failure.
     */
    public function filter_schedule_event( $pre, $event, $wp_error ) {
        if ( null !== $pre || ! $this->table_exists() ) {
            return $pre;
        }

        global $wpdb;

        // Validate timestamp.
        if ( ! is_numeric( $event->timestamp ) || $event->timestamp <= 0 ) {
            return $wp_error
                ? new WP_Error( 'invalid_timestamp', __( 'Event timestamp must be a valid Unix timestamp.' ) ) // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
                : false;
        }

        // Validate recurrence for recurring events.
        if ( ! empty( $event->schedule ) ) {
            $schedules = wp_get_schedules();
            if ( ! isset( $schedules[ $event->schedule ] ) ) {
                return $wp_error
                    ? new WP_Error( 'invalid_schedule', __( 'Event schedule does not exist.' ) ) // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
                    : false;
            }
        }

        $args     = isset( $event->args ) ? $event->args : array();
        $key      = md5( serialize( $args ) );
        $hook     = $event->hook;
        $schedule = ! empty( $event->schedule ) ? $event->schedule : null;
        $interval = isset( $event->interval ) ? (int) $event->interval : null;

        // Duplicate detection (mirrors core logic for single events).
        if ( ! $schedule ) {
            if ( $event->timestamp < time() + 10 * MINUTE_IN_SECONDS ) {
                $min_ts = 0;
            } else {
                $min_ts = $event->timestamp - 10 * MINUTE_IN_SECONDS;
            }

            if ( $event->timestamp < time() ) {
                $max_ts = time() + 10 * MINUTE_IN_SECONDS;
            } else {
                $max_ts = $event->timestamp + 10 * MINUTE_IN_SECONDS;
            }

            $existing = $wpdb->get_var(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    "SELECT id FROM {$this->table}
                    WHERE hook = %s AND args_hash = %s
                    AND timestamp BETWEEN %d AND %d
                    LIMIT 1",
                    $hook,
                    $key,
                    $min_ts,
                    $max_ts
                )
            );

            if ( $existing ) {
                return $wp_error
                    ? new WP_Error( 'duplicate_event', __( 'A duplicate event already exists.' ) ) // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
                    : false;
            }
        }

        // Allow other plugins to disallow via the schedule_event filter.
        $event = apply_filters( 'schedule_event', $event );
        if ( ! $event ) {
            return $wp_error
                ? new WP_Error( 'schedule_event_false', __( 'A plugin disallowed this event.' ) ) // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
                : false;
        }

        // NULLIF(..., 0) on interval_sec assumes 0 is never a real interval
        // (no core or custom wp_get_schedules() entry has a 0-second
        // interval — recurrence with interval 0 is meaningless), so
        // coercing 0/'' to SQL NULL here is safe rather than accidental.
        $result = $wpdb->query(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "INSERT INTO {$this->table} (hook, timestamp, schedule, interval_sec, args, args_hash)
                VALUES (%s, %d, NULLIF(%s, ''), NULLIF(%d, 0), %s, %s)
                ON DUPLICATE KEY UPDATE id = id",
                $hook,
                (int) $event->timestamp,
                $schedule ?? '',
                $interval ?? 0,
                maybe_serialize( $args ),
                $key
            )
        );

        if ( false === $result ) {
            return $wp_error
                ? new WP_Error( 'db_insert_error', __( 'Could not schedule the event.' ) ) // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
                : false;
        }

        // affected_rows=0 means a row with the same unique key already existed.
        if ( 0 === $wpdb->rows_affected ) {
            return $wp_error
                ? new WP_Error( 'duplicate_event', __( 'A duplicate event already exists.' ) ) // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
                : false;
        }

        return true;
    }

    /*
     * Intercept wp_reschedule_event().
     *
     * Calculates the next run time, updates the existing row in-place,
     * and records the execution timestamp in last_run.
     *
     * @param null|bool|WP_Error $pre      Existing filter value.
     * @param object             $event    Event data object.
     * @param bool               $wp_error Whether to return a WP_Error on failure.
     * @return bool|WP_Error|object True on success (prevents the default
     *         wp_schedule_event() call from creating a duplicate row).
     */
    public function filter_reschedule_event( $pre, $event, $wp_error ) {
        if ( null !== $pre || ! $this->table_exists() ) {
            return $pre;
        }

        global $wpdb;

        $schedules = wp_get_schedules();
        $interval  = 0;

        if ( isset( $schedules[ $event->schedule ] ) ) {
            $interval = $schedules[ $event->schedule ]['interval'];
        }

        // Fallback: use the interval stored in the table.
        if ( 0 === $interval ) {
            $existing = $this->get_event_from_table( $event->hook, $event->args, $event->timestamp );
            if ( $existing && ! empty( $existing->interval ) ) {
                $interval = (int) $existing->interval;
            }
        }

        if ( 0 === $interval ) {
            return $wp_error
                ? new WP_Error( 'invalid_schedule', __( 'Event schedule does not exist.' ) ) // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
                : false;
        }

        $now      = time();
        $old_ts   = (int) $event->timestamp;
        $args     = $event->args;
        $key      = md5( serialize( $args ) );
        $hook     = $event->hook;
        $schedule = $event->schedule;

        // Calculate next occurrence (same logic as core).
        if ( $old_ts >= $now ) {
            $new_ts = $now + $interval;
        } else {
            $new_ts = $now + ( $interval - ( ( $now - $old_ts ) % $interval ) );
        }

        // Allow other plugins to modify via schedule_event filter.
        $new_event = apply_filters(
            'schedule_event',
            (object) array(
                'hook'      => $hook,
                'timestamp' => $new_ts,
                'schedule'  => $schedule,
                'args'      => $args,
                'interval'  => $interval,
            )
        );

        if ( ! $new_event ) {
            return $wp_error
                ? new WP_Error( 'schedule_event_false', __( 'A plugin disallowed this event.' ) ) // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
                : false;
        }

        $new_ts = (int) $new_event->timestamp;

        // Update the existing row: set last_run to now and point to the new time.
        $updated = $wpdb->update(
            $this->table,
            array(
                'timestamp' => $new_ts,
                'last_run'  => $now,
            ),
            array(
                'hook'      => $hook,
                'args_hash' => $key,
                'timestamp' => $old_ts,
            ),
            array( '%d', '%d' ),
            array( '%s', '%s', '%d' )
        );

        // If the old row was not found (maybe already deleted), insert a new one.
        if ( 0 === $updated ) {
            // A concurrent reschedule may have already inserted the same
            // (hook, args_hash, new_ts) row via uniq_hook_args_ts before we
            // got here. Rather than insert-then-inspect-the-error (which
            // depended on matching driver/locale-specific error text),
            // fold the collision into the statement itself: ON DUPLICATE
            // KEY UPDATE means this can never fail on the unique key —
            // it just becomes the update we wanted in the first place.
            $inserted = $wpdb->query(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    "INSERT INTO {$this->table} (hook, timestamp, schedule, interval_sec, args, args_hash, last_run)
                    VALUES (%s, %d, NULLIF(%s, ''), NULLIF(%d, 0), %s, %s, %d)
                    ON DUPLICATE KEY UPDATE
                        last_run = VALUES(last_run)",
                    $hook,
                    $new_ts,
                    $schedule ?? '',
                    $interval ?? 0,
                    maybe_serialize( $args ),
                    $key,
                    $now
                )
            );

            // Only a genuine query failure is an error now; a unique-key
            // collision is handled above and always succeeds.
            if ( false === $inserted ) {
                return $wp_error
                    ? new WP_Error( 'db_insert_error', __( 'Could not reschedule the event.' ) ) // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
                    : false;
            }
        }

        return true;
    }

    /*
     * Intercept wp_unschedule_event().
     *
     * @param null|bool|WP_Error $pre       Existing filter value.
     * @param int                $timestamp Event timestamp.
     * @param string             $hook      Hook name.
     * @param array              $args      Event arguments.
     * @param bool               $wp_error  Whether to return a WP_Error.
     * @return bool|WP_Error True on success.
     */
    public function filter_unschedule_event( $pre, $timestamp, $hook, $args, $wp_error ) {
        if ( null !== $pre || ! $this->table_exists() ) {
            return $pre;
        }

        global $wpdb;

        if ( ! is_numeric( $timestamp ) || $timestamp <= 0 ) {
            return $wp_error
                ? new WP_Error( 'invalid_timestamp', __( 'Event timestamp must be a valid Unix timestamp.' ) ) // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
                : false;
        }

        $key = md5( serialize( $args ) );

        $deleted = $wpdb->delete(
            $this->table,
            array(
                'hook'      => $hook,
                'args_hash' => $key,
                'timestamp' => (int) $timestamp,
            ),
            array( '%s', '%s', '%d' )
        );

        return $deleted !== false ? true : false;
    }

    /*
     * Intercept wp_clear_scheduled_hook().
     *
     * @param null|int|false|WP_Error $pre       Existing filter value.
     * @param string                  $hook      Hook name.
     * @param array                   $args      Event arguments (optional match).
     * @param bool                    $wp_error  Whether to return a WP_Error.
     * @return int|false|WP_Error Number of events removed.
     */
    public function filter_clear_scheduled_hook( $pre, $hook, $args, $wp_error ) {
        if ( null !== $pre || ! $this->table_exists() ) {
            return $pre;
        }

        global $wpdb;

        $where = array( 'hook' => $hook );
        $fmt   = array( '%s' );

        if ( ! empty( $args ) ) {
            $where['args_hash'] = md5( serialize( $args ) );
            $fmt[]              = '%s';
        }

        $count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table} WHERE hook = %s" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                . ( isset( $where['args_hash'] ) ? ' AND args_hash = %s' : '' ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                ...array_values( $where )
            )
        );

        $wpdb->delete( $this->table, $where, $fmt );

        return $count;
    }

    /*
     * Intercept wp_unschedule_hook().
     *
     * @param null|int|false|WP_Error $pre       Existing filter value.
     * @param string                  $hook      Hook name.
     * @param bool                    $wp_error  Whether to return a WP_Error.
     * @return int|false|WP_Error Number of events removed.
     */
    public function filter_unschedule_hook( $pre, $hook, $wp_error ) {
        if ( null !== $pre || ! $this->table_exists() ) {
            return $pre;
        }

        global $wpdb;

        $count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table} WHERE hook = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $hook
            )
        );

        $wpdb->delete(
            $this->table,
            array( 'hook' => $hook ),
            array( '%s' )
        );

        return $count;
    }

    /*
     * Intercept wp_get_scheduled_event().
     *
     * @param null|false|object $pre       Existing filter value.
     * @param string            $hook      Hook name.
     * @param array             $args      Event arguments.
     * @param int|null          $timestamp Specific timestamp or null for next.
     * @return object|false Event object or false.
     */
    public function filter_get_scheduled_event( $pre, $hook, $args, $timestamp ) {
        if ( null !== $pre || ! $this->table_exists() ) {
            return $pre;
        }

        if ( null !== $timestamp && ! is_numeric( $timestamp ) ) {
            return false;
        }

        $key = md5( serialize( $args ) );

        global $wpdb;

        if ( null !== $timestamp && false !== $timestamp && '' !== $timestamp ) {
            // Specific timestamp requested.
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    "SELECT * FROM {$this->table}
                    WHERE hook = %s AND args_hash = %s AND timestamp = %d
                    LIMIT 1",
                    $hook,
                    $key,
                    (int) $timestamp
                )
            );
        } else {
            // Next scheduled event (lowest timestamp >= now or lowest overall).
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    "SELECT * FROM {$this->table}
                    WHERE hook = %s AND args_hash = %s
                    ORDER BY timestamp ASC
                    LIMIT 1",
                    $hook,
                    $key
                )
            );
        }

        if ( ! $row ) {
            return false;
        }

        return $this->row_to_event( $row );
    }

    /*
     * Intercept wp_get_ready_cron_jobs().
     *
     * Returns events in the nested array format expected by wp-cron.php:
     *   array( timestamp => array( hook => array( hash => event_data ) ) )
     *
     * Also updates last_run for all events being picked up.
     *
     * @param null|array $pre Existing filter value.
     * @return array Ready cron jobs in core format.
     */
    public function filter_get_ready_cron_jobs( $pre ) {
        if ( null !== $pre || ! $this->table_exists() ) {
            return $pre;
        }

        global $wpdb;

        $now = (int) $this->now();

        // Mark all due events as "picked up" for execution.
        $wpdb->query(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "UPDATE {$this->table}
                SET last_run = %d
                WHERE timestamp <= %d AND last_run IS NULL",
                $now,
                $now
            )
        );

        // Fetch all due events.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT * FROM {$this->table}
                WHERE timestamp <= %d
                ORDER BY timestamp ASC",
                $now
            )
        );

        if ( empty( $rows ) ) {
            return array();
        }

        $results = array();

        foreach ( $rows as $row ) {
            $ts   = (int) $row->timestamp;
            $hook = $row->hook;
            $hash = $row->args_hash;

            $event_data = array(
                'schedule' => $row->schedule,
                'args'     => table_cron_unserialize( $row->args ),
            );

            if ( ! empty( $row->interval_sec ) ) {
                $event_data['interval'] = (int) $row->interval_sec;
            }

            $results[ $ts ][ $hook ][ $hash ] = $event_data;
        }

        return $results;
    }

    /*
     * Intercept direct get_option('cron') calls.
     *
     * Reconstructs the legacy nested cron array from the table so that
     * any code using get_option('cron') sees current data instead of the
     * emptied option row.
     *
     * @param mixed  $pre          Existing filter value (false = proceed).
     * @param string $option       Option name ('cron').
     * @param mixed  $default_value Default value passed to get_option().
     * @return array|false Cron array to short-circuit, or false to proceed normally.
     */
    public function filter_pre_option_cron( $pre, $option, $default_value ) {
        if ( false !== $pre ) {
            return $pre;
        }

        if ( ! $this->table_exists() ) {
            return false;
        }

        return $this->build_cron_array_from_table();
    }

    /*
     * Intercept direct update_option('cron') calls.
     *
     * Syncs the incoming cron array into the table and prevents the actual
     * DB write by returning a non-false value, which short-circuits
     * update_option() in wp-includes/option.php.
     *
     * @param mixed $value     The new value being saved.
     * @param mixed $old_value The current value (from get_option, which is
     *                         short-circuited by our pre_option_cron handler).
     * @param string $option   Option name ('cron').
     * @return mixed Returns $value to short-circuit the DB write.
     */
    public function filter_pre_update_option_cron( $value, $old_value, $option ) {
        if ( ! $this->table_exists() ) {
            return $value;
        }

        _doing_it_wrong(
            "update_option( 'cron', ... )",
            'Writing directly to the cron option is deprecated under Table Cron; use wp_schedule_event(), wp_schedule_single_event(), wp_unschedule_event(), etc. instead.',
            TABLE_CRON_VERSION // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        );

        if ( ! is_array( $value ) ) {
            $value = array();
        }

        $this->sync_cron_array_to_table( $value );

        return $value;
    }

    /*
     * Build the legacy nested cron array from the table.
     *
     * @return array Cron array in the format expected by wp_get_cron_array().
     */
    private function build_cron_array_from_table() {
        global $wpdb;

        $rows = $wpdb->get_results( "SELECT * FROM {$this->table} ORDER BY timestamp ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $cron = array();

        if ( ! empty( $rows ) ) {
            foreach ( $rows as $row ) {
                $ts   = (string) $row->timestamp;
                $hook = $row->hook;
                $hash = $row->args_hash;

                $entry = array(
                    'schedule' => $row->schedule,
                    'args'     => table_cron_unserialize( $row->args ),
                );

                if ( ! empty( $row->interval_sec ) ) {
                    $entry['interval'] = (int) $row->interval_sec;
                }

                $cron[ $ts ][ $hook ][ $hash ] = $entry;
            }
        }

        $cron['version'] = 2;

        return $cron;
    }

    /*
     * Replace all table contents with events from a legacy cron array.
     *
     * @param array $cron Cron array in the format produced by wp_get_cron_array().
     */
    private function sync_cron_array_to_table( array $cron ) {
        global $wpdb;

        unset( $cron['version'] );

        $rows = array();

        foreach ( $cron as $timestamp => $hooks ) {
            if ( ! is_array( $hooks ) ) {
                continue;
            }
            foreach ( $hooks as $hook => $events ) {
                if ( ! is_array( $events ) ) {
                    continue;
                }
                foreach ( $events as $hash => $data ) {
                    $args     = isset( $data['args'] ) ? $data['args'] : array();
                    $schedule = isset( $data['schedule'] ) ? $data['schedule'] : null;
                    $interval = isset( $data['interval'] ) ? (int) $data['interval'] : null;

                    $rows[] = array(
                        'hook'         => $hook,
                        'timestamp'    => (int) $timestamp,
                        'schedule'     => $schedule,
                        'interval_sec' => $interval,
                        'args'         => maybe_serialize( $args ),
                        'args_hash'    => is_string( $hash ) && 32 === strlen( $hash ) ? $hash : md5( serialize( $args ) ),
                    );
                }
            }
        }

        // Full replace: DELETE + re-INSERT in one transaction. Relies on
        // ENGINE=InnoDB (see table_cron_create_table()) so a crash mid-sync
        // rolls back instead of leaving the table half-written or empty.
        $wpdb->query( 'START TRANSACTION' );

        $ok = false !== $wpdb->query( "DELETE FROM {$this->table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        foreach ( $rows as $row ) {
            if ( ! $ok ) {
                break;
            }

            $ok = false !== $wpdb->query(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    "INSERT INTO {$this->table} (hook, timestamp, schedule, interval_sec, args, args_hash)
                    VALUES (%s, %d, NULLIF(%s, ''), NULLIF(%d, 0), %s, %s)
                    ON DUPLICATE KEY UPDATE id = id",
                    $row['hook'],
                    $row['timestamp'],
                    $row['schedule'] ?? '',
                    $row['interval_sec'] ?? 0,
                    $row['args'],
                    $row['args_hash']
                )
            );
        }

        if ( ! $ok ) {
            $wpdb->query( 'ROLLBACK' );
            error_log( 'wp-crontable: cron sync failed and was rolled back: ' . $wpdb->last_error );
            return;
        }

        $wpdb->query( 'COMMIT' );
    }

    /* ------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------
     */

    /*
     * Look up a single event from the table.
     *
     * @param string $hook      Hook name.
     * @param array  $args      Event arguments.
     * @param int    $timestamp Event timestamp.
     * @return object|false Event object or false.
     */
    private function get_event_from_table( $hook, $args, $timestamp ) {
        global $wpdb;

        $key = md5( serialize( $args ) );

        $row = $wpdb->get_row(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT * FROM {$this->table}
                WHERE hook = %s AND args_hash = %s AND timestamp = %d
                LIMIT 1",
        $hook,
            $key,
            (int) $timestamp
            )
        );

        return $row ? $this->row_to_event( $row ) : false;
    }

    /*
     * Convert a database row into the event object expected by WP core.
     *
     * @param object $row Database row.
     * @return object Event object.
     */
    private function row_to_event( $row ) {
        $event = (object) array(
            'hook'      => $row->hook,
            'timestamp' => (int) $row->timestamp,
            'schedule'  => $row->schedule,
            'args'      => table_cron_unserialize( $row->args ),
        );

        if ( ! empty( $row->interval_sec ) ) {
            $event->interval = (int) $row->interval_sec;
        }

        return $event;
    }
}

/* =========================================================================
 * Core Cron Protection
 * ========================================================================= */

/**
 * Return WP core cron hooks that should not be deletable.
 *
 * @return array Hook names.
 */
function table_cron_get_core_hooks() {
	$hooks = array(
		'wp_update_plugins',
		'wp_update_themes',
		'wp_version_check',
		'wp_scheduled_delete',
		'update_network_counts',
		'wp_scheduled_auto_draft_delete',
		'delete_expired_transients',
		'wp_privacy_delete_old_export_files',
		'recovery_mode_clean_expired_keys',
		'wp_site_health_scheduled_check',
		'wp_https_detection',
	);

	if ( ! is_multisite() ) {
		$hooks[] = 'wp_update_user_counts';
	}

    return $hooks;
}

/* =========================================================================
 * Admin Tools Page (optional — lists all cron tasks)
 * =========================================================================
 */

function table_cron_admin_menu() {
    add_management_page(
        __( 'Cron Tasks', 'wp-crontable' ),
        __( 'Cron Tasks', 'wp-crontable' ),
        'manage_options',
        'wp-crontable',
        'table_cron_admin_page'
    );
}

function table_cron_admin_page() {
    global $wpdb;

    $table = $wpdb->prefix . TABLE_CRON_TABLE;

    $core_hooks = table_cron_get_core_hooks();
    $schedules  = wp_get_schedules();

	// Handle bulk actions.
	if ( isset( $_POST['table_cron_action'] ) && check_admin_referer( 'table_cron_bulk' ) ) {
		$action = sanitize_text_field( wp_unslash( $_POST['table_cron_action'] ) );
		$ids    = isset( $_POST['task_ids'] ) ? array_map( 'absint', (array) $_POST['task_ids'] ) : array();

		$deletable = array();

		if ( ! empty( $ids ) && 'delete' === $action ) {

			// Look up hooks for the selected IDs and exclude core hooks.
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$selected = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, hook FROM {$table} WHERE id IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					...$ids
				)
			);

			foreach ( $selected as $row ) {
				if ( ! in_array( $row->hook, $core_hooks, true ) ) {
					$deletable[] = (int) $row->id;
				}
			}

			if ( ! empty( $deletable ) ) {
				$del_placeholders = implode( ',', array_fill( 0, count( $deletable ), '%d' ) );
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$table} WHERE id IN ($del_placeholders)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						...$deletable
					)
				);
			}
		}

		// Redirect after processing so a page refresh doesn't resubmit the
		// same bulk action (classic POST/redirect/GET pattern).
		wp_safe_redirect(
			add_query_arg(
				array( 'table_cron_deleted' => count( $deletable ) ),
				remove_query_arg( array( 'table_cron_deleted' ) )
			)
		);
		exit;
	}

	if ( isset( $_GET['table_cron_deleted'] ) ) {
		$deleted_count = absint( $_GET['table_cron_deleted'] );
		if ( $deleted_count > 0 ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of deleted cron tasks. */
					_n( '%d task deleted.', '%d tasks deleted.', $deleted_count, 'wp-crontable' ),
					$deleted_count
				)
			) . '</p></div>';
		}
	}

    $tasks = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY timestamp ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $now   = time();

    echo '<div class="wrap">';
    echo '<h1>' . esc_html__( 'Scheduled Cron Tasks', 'wp-crontable' ) . '</h1>';

    // this should not be possible ...
    if ( empty( $tasks ) ) {
        echo '<p>' . esc_html__( 'No cron tasks scheduled.', 'wp-crontable' ) . '</p>';
        echo '</div>';
        return;
    }

    echo '<form method="post">';
	wp_nonce_field( 'table_cron_bulk' );
    echo '<table class="wp-list-table widefat fixed striped">';
    echo '<thead><tr>';
    echo '<td style="width:30px" class="check-column"><input type="checkbox" id="cb-select-all-1" /></td>';
    echo '<th style="width:30px">' . esc_html__( 'ID', 'wp-crontable' ) . '</th>';
    echo '<th>' . esc_html__( 'Hook', 'wp-crontable' ) . '</th>';
    echo '<th>' . esc_html__( 'Scheduled For (UTC)', 'wp-crontable' ) . '</th>';
    echo '<th>' . esc_html__( 'Schedule', 'wp-crontable' ) . '</th>';
    echo '<th>' . esc_html__( 'Interval', 'wp-crontable' ) . '</th>';
    echo '<th>' . esc_html__( 'Last Run', 'wp-crontable' ) . '</th>';
    echo '<th>' . esc_html__( 'Arguments', 'wp-crontable' ) . '</th>';
    echo '</tr></thead><tbody>';

    foreach ( $tasks as $task ) {
        $ts      = (int) $task->timestamp;
        $overdue = $ts <= $now;
        $class   = $overdue ? 'wp-crontable-overdue' : '';
        $core    = in_array( $task->hook, $core_hooks, true );

        echo '<tr class="' . esc_attr( $class ) . '">';
		if ( $core ) {
			echo '<td><input type="checkbox" disabled="disabled" title="' . esc_attr__( 'WordPress core event — cannot be deleted.', 'wp-crontable' ) . '" /></td>';
		} else {
			echo '<th class="check-column"><input type="checkbox" name="task_ids[]" value="' . esc_attr( $task->id ) . '" /></td>';
		}
        echo '<td>' . esc_html( $task->id ) . '</td>';
        echo '<td><code>' . esc_html( $task->hook ) . '</code>';
		if ( $core ) {
			echo ' <span class="dashicons dashicons-lock" style="color:#999" title="' . esc_attr__( 'WordPress core event', 'wp-crontable' ) . '"></span>';
		}
		echo '</td>';
        echo '<td>' . esc_html( gmdate( 'Y-m-d H:i:s', $ts ) );
        if ( $overdue ) {
            echo ' <span style="color:#a00">(' . esc_html__( 'overdue', 'wp-crontable' ) . ')</span>';
        }
        echo '</td>';
        echo '<td>' . esc_html( $task->schedule ? ( isset( $schedules[ $task->schedule ] ) ? $schedules[ $task->schedule ]['display'] : $task->schedule ) : __( 'once', 'wp-crontable' ) ) . '</td>';
        echo '<td>' . ( ! empty( $task->interval_sec ) ? esc_html( human_time_diff( 0, $task->interval_sec ) ) : '&mdash;' ) . '</td>';
        echo '<td>' . ( $task->last_run ? esc_html( gmdate( 'Y-m-d H:i:s', (int) $task->last_run ) ) : '&mdash;' ) . '</td>';
        $args = table_cron_unserialize( $task->args );
        echo '<td><code>' . esc_html( wp_json_encode( $args ) ) . '</code></td>';
        echo '</tr>';
    }

    echo '</tbody></table>';

    echo '<p class="description">' . esc_html( sprintf(
        /* translators: %d: number of scheduled cron tasks. */
        __( '%d total tasks. Overdue tasks have passed their scheduled execution time.', 'wp-crontable' ),
        count( $tasks )
    ) ) . '</p>';

    echo '<div style="margin-top:10px">';
	echo '<select name="table_cron_action">';
	echo '<option value="delete">' . esc_html__( 'Delete Selected', 'wp-crontable' ) . '</option>';
	echo '</select> ';
	echo '<input type="submit" class="button" value="' . esc_attr__( 'Apply', 'wp-crontable' ) . '" />';
	echo '</div>';

	echo '</form>';
    echo '</div>';
}

/* =========================================================================
 * Activation / Deactivation Hooks
 * =========================================================================
 */

register_activation_hook( __FILE__, 'table_cron_activate' );

function table_cron_activate() {
    table_cron_create_table();
}

register_deactivation_hook( __FILE__, 'table_cron_deactivate' );

function table_cron_deactivate() {
    global $wpdb;

    $table = $wpdb->prefix . TABLE_CRON_TABLE;

    // Only migrate back if the table exists.
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
        return;
    }

    // Reconstruct the old cron option from the table.
    $rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY timestamp ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

    $cron = array();

    if ( ! empty( $rows ) ) {
        foreach ( $rows as $row ) {
            $ts   = (string) $row->timestamp;
            $hook = $row->hook;
            $hash = $row->args_hash;

            $entry = array(
                'schedule' => $row->schedule,
                'args'     => table_cron_unserialize( $row->args ),
            );

            if ( ! empty( $row->interval_sec ) ) {
                $entry['interval'] = (int) $row->interval_sec;
            }

            $cron[ $ts ][ $hook ][ $hash ] = $entry;
        }
    }

    $cron['version'] = 2;

    // Write directly to wp_options to bypass our pre_update_option_cron
    // filter, which would sync back to the table we are about to drop.
    $wpdb->update(
        $wpdb->options,
        array( 'option_value' => serialize( $cron ) ),
        array( 'option_name' => 'cron' ),
        array( '%s' ), array( '%s' )
    );

    // The Table_Cron singleton was already instantiated earlier in this
    // request and may have cached table_ready = true. Without this, a
    // later filter call in the same request (e.g. _wp_cron() on
    // 'shutdown') would still trust that stale cache and query the table
    // we just dropped causing a minor php error upon deactivation.
    Table_Cron::instance()->set_table_ready( false );

    // Drop the table.
    $wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

    delete_option( 'table_cron_version' );
}

/* =========================================================================
 * Bootstrap
 * =========================================================================
 */

// Instantiate the interceptor early so filters are registered before any
// cron operations (e.g. WP-CLI commands, plugin schedulers on init).
Table_Cron::instance();

// Admin tools page.
if ( is_admin() ) {
    add_action( 'admin_menu', 'table_cron_admin_menu' );
}
