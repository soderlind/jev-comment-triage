<?php
/**
 * WP-Cron scheduling and queue drain.
 *
 * @package JevCommentTriage
 */

declare( strict_types=1 );

namespace Soderlind\Plugin\JevCommentTriage;

/**
 * Add the one-minute schedule used by the triage drain.
 *
 * @param array $schedules Existing schedules.
 * @return array
 */
function add_schedule( array $schedules ): array {
	$schedules[ INTERVAL ] = [
		'interval' => MINUTE_IN_SECONDS,
		'display'  => __( 'Every minute (Jev triage)', 'jev-comment-triage' ),
	];

	return $schedules;
}

/**
 * Ensure the recurring drain exists while the provider is ready.
 */
function ensure_scheduled(): void {
	if ( provider_ready() && ! wp_next_scheduled( EVENT ) ) {
		wp_schedule_event( time() + MINUTE_IN_SECONDS, INTERVAL, EVENT );
	}
}

/**
 * Remove all scheduled triage events during deactivation.
 */
function deactivate(): void {
	wp_unschedule_hook( EVENT );
}

/**
 * Process one bounded batch while preventing overlapping drains.
 *
 * The drain stops starting new chunks LOCK_MARGIN seconds before its lock
 * expires, so another drain never takes over a lock that is still in use.
 * Items it does not reach stay queued for the next drain.
 */
function drain(): void {
	if ( ! provider_ready() ) {
		return;
	}

	$lock = acquire_lock();
	if ( null === $lock ) {
		return;
	}

	try {
		$batch = (int) apply_filters( 'jct_batch_size', 20 );

		$items = array_merge( comment_queue( $batch ), forum_queue( $batch ) );

		usort( $items, static fn( array $a, array $b ): int => strcmp( (string) $a['date'], (string) $b['date'] ) );

		process_items( array_slice( $items, 0, max( 0, $batch ) ), null, lock_expires( $lock ) - LOCK_MARGIN );
	} finally {
		release_lock( $lock );
	}
}

/**
 * Take the drain lock, or return null if another drain holds it.
 *
 * The lock is an option row written with direct queries, so the database
 * decides the race: INSERT IGNORE lets only one request create the row, and
 * an expired lock is taken over with a compare-and-swap UPDATE that only one
 * request can win. The options API is not used, so no cache can hide the row.
 *
 * @return string|null Lock value ("expiry:token") to pass to release_lock().
 */
function acquire_lock(): ?string {
	global $wpdb;

	$value = ( time() + LOCK_TTL ) . ':' . wp_generate_password( 20, false );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic lock needs direct, uncached queries.
	if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", LOCK_KEY, $value ) ) ) {
		return $value;
	}

	$current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", LOCK_KEY ) );

	// The holder released it in the meantime; the next scheduled drain runs.
	if ( '' === $current || lock_expires( $current ) > time() ) {
		return null;
	}

	$won = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, LOCK_KEY, $current ) );
	// phpcs:enable

	return 1 === (int) $won ? $value : null;
}

/**
 * Release the drain lock if this drain still holds it.
 *
 * @param string $value Value returned by acquire_lock().
 */
function release_lock( string $value ): void {
	global $wpdb;

	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", LOCK_KEY, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases the atomic lock.
}

/**
 * Expiry timestamp stored in a lock value.
 *
 * @param string $value Lock value ("expiry:token").
 */
function lock_expires( string $value ): int {
	return (int) strstr( $value, ':', true );
}

/**
 * Meta query that selects queued, not yet triaged items.
 *
 * @return array<int|string, mixed>
 */
function queue_meta_query(): array {
	return [
		'relation' => 'AND',
		[
			'key'     => PENDING_META,
			'compare' => 'EXISTS',
		],
		[
			'key'     => META_KEY,
			'compare' => 'NOT EXISTS',
		],
	];
}

/**
 * Select held, untriaged comments, oldest first.
 *
 * @param int $limit Maximum number of items.
 * @return array<int, array<string, mixed>>
 */
function comment_queue( int $limit ): array {
	if ( $limit < 1 ) {
		return [];
	}

	$comments = get_comments(
		[
			'status'     => 'hold',
			'number'     => $limit,
			'orderby'    => 'comment_date_gmt',
			'order'      => 'ASC',
			'meta_query' => queue_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Queue markers are stored as comment metadata.
		]
	);

	return array_map( __NAMESPACE__ . '\\comment_item', array_filter( (array) $comments, static fn( $comment ): bool => $comment instanceof \WP_Comment ) );
}
