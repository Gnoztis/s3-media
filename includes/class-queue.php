<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The background queue of S3 Media.
 *
 * One row per attachment + generation + operation (unique key), so a repeated
 * request never creates a second job. A worker leases one row at a time; a
 * crashed worker leaves the lease to expire and the next tick picks the row up
 * again. WP-Cron is the only scheduler.
 */
final class Queue {

	public const MAX_ATTEMPTS = 4;

	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 's3m_jobs';
	}

	public static function activate(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			attachment_id bigint(20) unsigned NOT NULL,
			generation varchar(40) NOT NULL DEFAULT '',
			operation varchar(16) NOT NULL DEFAULT 'upload',
			status varchar(16) NOT NULL DEFAULT 'queued',
			attempts int(11) NOT NULL DEFAULT 0,
			next_at bigint(20) unsigned NOT NULL DEFAULT 0,
			lease_until bigint(20) unsigned NOT NULL DEFAULT 0,
			last_error text NULL,
			created_at bigint(20) unsigned NOT NULL DEFAULT 0,
			updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY idem (attachment_id,generation,operation),
			KEY status_next (status,next_at)
		) {$charset};" );
	}

	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- a plugin-owned schedule.
		add_action( Config::CRON_HOOK, array( self::class, 'worker' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ), 20 );
	}

	/**
	 * @param array<string,mixed> $schedules Schedules.
	 * @return array<string,mixed>
	 */
	public static function schedules( $schedules ): array {
		$schedules = is_array( $schedules ) ? $schedules : array();

		$schedules[ Config::CRON_SCHEDULE ] = array(
			'interval' => 60,
			'display'  => __( 'S3 Media: каждую минуту', 's3-media' ),
		);

		return $schedules;
	}

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( Config::CRON_HOOK ) ) {
			wp_schedule_event( time() + 30, Config::CRON_SCHEDULE, Config::CRON_HOOK );
		}
	}

	public static function maybe_run(): void {
		if ( ! Config::enabled() || ! Config::is_configured() ) {
			return;
		}

		$next = wp_next_scheduled( Config::CRON_HOOK );

		if ( $next && $next > time() ) {
			return;
		}

		if ( get_transient( 's3m_worker_lock' ) ) {
			return;
		}

		set_transient( 's3m_worker_lock', 1, 30 );
		self::worker();
		wp_clear_scheduled_hook( Config::CRON_HOOK );
		wp_schedule_single_event( time() + 60, Config::CRON_HOOK );
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( Config::CRON_HOOK );
	}

	/**
	 * Queues an operation. Repeated calls are ignored while a row exists.
	 */
	public static function enqueue( int $attachment_id, string $generation, string $operation = 'upload' ): void {
		global $wpdb;

		$now = time();

		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name is built from $wpdb->prefix.
			'INSERT INTO ' . self::table() . ' (attachment_id,generation,operation,status,attempts,next_at,lease_until,created_at,updated_at)
			 VALUES (%d,%s,%s,%s,0,%d,0,%d,%d)
			 ON DUPLICATE KEY UPDATE status=IF(status=\'running\',status,\'queued\'), attempts=IF(status=\'running\',attempts,0), next_at=IF(status=\'running\',next_at,VALUES(next_at)), lease_until=IF(status=\'running\',lease_until,0), last_error=IF(status=\'running\',last_error,\'\'), updated_at=VALUES(updated_at)',
			$attachment_id,
			$generation,
			$operation,
			'queued',
			$now,
			$now,
			$now
		) );
	}

	/**
	 * Puts a failed job back in the queue (explicit Retry).
	 */
	public static function retry( int $attachment_id, string $operation = 'upload' ): int {
		global $wpdb;

		$now = time();

		return (int) $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table from $wpdb->prefix.
			'UPDATE ' . self::table() . " SET status='queued', attempts=0, next_at=%d, lease_until=0, updated_at=%d WHERE attachment_id=%d AND operation=%s",
			$now,
			$now,
			$attachment_id,
			$operation
		) );
	}

	/**
	 * Claims one due row.
	 *
	 * @return object|null
	 */
	public static function claim(): ?object {
		global $wpdb;

		$table = self::table();
		$now   = time();

		$id = $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table from $wpdb->prefix.
			"SELECT id FROM {$table} WHERE (status='queued' AND next_at <= %d) OR (status='running' AND lease_until < %d) ORDER BY (operation='file') ASC, next_at ASC, id ASC LIMIT 1",
			$now,
			$now
		) );

		if ( null === $id ) {
			return null;
		}

		$id      = (int) $id;
		$updated = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table from $wpdb->prefix.
			"UPDATE {$table} SET status='running', attempts=attempts+1, lease_until=%d, updated_at=%d
			 WHERE id=%d AND ((status='queued' AND next_at <= %d) OR (status='running' AND lease_until < %d))",
			$now + 300,
			$now,
			$id,
			$now,
			$now
		) );

		if ( 1 !== (int) $updated ) {
			return null;
		}

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table from $wpdb->prefix.

		return is_object( $row ) ? $row : null;
	}

	/**
	 * Writes the result of one claimed row.
	 *
	 * @param object               $job    Row.
	 * @param array<string,mixed>  $result {ok:bool,retry:bool,error:string}
	 */
	public static function finish( object $job, array $result ): void {
		global $wpdb;

		$table = self::table();
		$id    = (int) $job->id;
		$now   = time();

		if ( ! empty( $result['ok'] ) ) {
			$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
			return;
		}

		$attempts = (int) $job->attempts;
		$error    = sanitize_text_field( (string) ( $result['error'] ?? '' ) );

		if ( ! empty( $result['retry'] ) && $attempts < self::MAX_ATTEMPTS ) {
			$delay = (int) ( 60 * ( 2 ** ( $attempts - 1 ) ) + wp_rand( 0, 20 ) );

			$wpdb->update(
				$table,
				array(
					'status'     => 'queued',
					'next_at'    => $now + $delay,
					'lease_until' => 0,
					'last_error' => $error,
					'updated_at' => $now,
				),
				array( 'id' => $id )
			);
			return;
		}

		$wpdb->update(
			$table,
			array(
				'status'      => 'failed',
				'lease_until' => 0,
				'last_error'  => $error,
				'updated_at'  => $now,
			),
			array( 'id' => $id )
		);
	}

	/**
	 * WP-Cron callback: drains the queue until the time budget is over.
	 */
	public static function worker(): void {
		$storage = Plugin::instance()->storage();

		if ( null === $storage ) {
			return;
		}

		$started = microtime( true );
		$budget  = max( 1, min( 60, (float) apply_filters( 's3m_worker_budget', 20 ) ) );

		update_option( 's3m_worker_last', time(), false );

		while ( microtime( true ) - $started < $budget ) {
			$job = self::claim();

			if ( null === $job ) {
				break;
			}

			$result = $storage->run_job( $job );
			self::finish( $job, $result );

			// A failing S3 should not turn one tick into a storm of retries.
			if ( empty( $result['ok'] ) ) {
				break;
			}
		}
	}

	/**
	 * Runs one attachment's due job right now (synchronous API call / CLI).
	 */
	public static function run_for_attachment( int $attachment_id, string $operation = 'upload' ): void {
		$storage = Plugin::instance()->storage();

		if ( null === $storage ) {
			return;
		}

		global $wpdb;

		$table = self::table();
		$now   = time();
		$rows  = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table from $wpdb->prefix.
			"SELECT * FROM {$table} WHERE attachment_id=%d AND operation=%s AND (status='queued' OR status='failed') ORDER BY id ASC LIMIT 5",
			$attachment_id,
			$operation
		) );

		foreach ( (array) $rows as $job ) {
			$updated = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table from $wpdb->prefix.
				"UPDATE {$table} SET status='running', attempts=attempts+1, lease_until=%d, updated_at=%d WHERE id=%d AND status IN ('queued','failed')",
				$now + 300,
				$now,
				(int) $job->id
			) );

			if ( 1 !== (int) $updated ) {
				continue;
			}

			$job->attempts = (int) $job->attempts + 1;

			$result = $storage->run_job( $job );
			self::finish( $job, $result );
		}
	}

	/**
	 * @return array{queued:int,failed:int,running:int}
	 */
	public static function counts(): array {
		global $wpdb;

		$table = self::table();

		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM {$table} GROUP BY status", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table from $wpdb->prefix.

		$out = array( 'queued' => 0, 'failed' => 0, 'running' => 0 );

		foreach ( (array) $rows as $row ) {
			$status = (string) ( $row['status'] ?? '' );

			if ( isset( $out[ $status ] ) || 'queued' === $status ) {
				$out[ $status ] = (int) ( $row['total'] ?? 0 );
			}
		}

		return $out;
	}
}
