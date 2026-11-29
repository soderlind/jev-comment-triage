<?php
/**
 * WordPress administration presentation and notices.
 *
 * @package Soderlind\Plugin\JevCommentTriage
 */

declare( strict_types=1 );

namespace Soderlind\Plugin\JevCommentTriage;

/**
 * Add the Jev result column to the comments list.
 *
 * @param array<string, string> $columns Comments-list columns.
 */
function add_column( array $columns ): array {
	$columns['jev_triage'] = __( 'Jev', 'jev-comment-triage' );

	return $columns;
}

/**
 * Render a stored Jev result for one comments-list row.
 *
 * @param string $column     Current column name.
 * @param int    $comment_id Comment ID.
 */
function render_column( string $column, int $comment_id ): void {
	if ( 'jev_triage' !== $column ) {
		return;
	}

	$data = get_comment_meta( $comment_id, META_KEY, true );
	echo esc_html(
		is_array( $data ) ? column_text( $data ) : empty_column_text(
			[
				'type' => 'comment',
				'id'   => $comment_id,
			]
		)
	);
}

/**
 * Column text for an item without a stored assessment.
 *
 * @param array<string, mixed> $item Triage item (type, id).
 */
function empty_column_text( array $item ): string {
	if ( ! jev_failed( $item ) ) {
		return '—';
	}

	return sprintf(
		/* translators: %d: number of attempts. */
		_n( 'Jev failed after %d attempt', 'Jev failed after %d attempts', MAX_ATTEMPTS, 'jev-comment-triage' ),
		MAX_ATTEMPTS
	);
}

/**
 * Whether Jev gave up on an item after its retry budget ran out.
 *
 * @param array<string, mixed> $item Triage item (type, id).
 */
function jev_failed( array $item ): bool {
	return (int) item_meta( $item, ATTEMPTS_META ) >= MAX_ATTEMPTS
		&& '' === (string) item_meta( $item, PENDING_META )
		&& ! is_array( item_meta( $item, META_KEY ) );
}

/**
 * Whether an item is still held for moderation.
 *
 * @param array<string, mixed> $item Triage item (type, id).
 */
function item_is_held( array $item ): bool {
	if ( 'comment' === $item['type'] ) {
		$comment = get_comment( (int) $item['id'] );

		return $comment instanceof \WP_Comment && '0' === (string) $comment->comment_approved;
	}

	$post = get_post( (int) $item['id'] );

	return $post instanceof \WP_Post
		&& bbpress_active()
		&& forum_kind( $post->post_type ) === $item['type']
		&& bbp_get_pending_status_id() === $post->post_status;
}

/**
 * Whether the current user moderates an item.
 *
 * @param array<string, mixed> $item Triage item (type, id).
 */
function can_moderate_item( array $item ): bool {
	if ( 'comment' === $item['type'] ) {
		return current_user_can( 'moderate_comments' );
	}

	return bbpress_active() && current_user_can( 'moderate', (int) $item['id'] ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- bbPress maps this capability.
}

/**
 * Whether the current user may send a failed, still-held item back to Jev.
 *
 * @param array<string, mixed> $item Triage item (type, id).
 */
function can_retry( array $item ): bool {
	return provider_ready()
		&& jev_failed( $item )
		&& item_is_held( $item )
		&& can_moderate_item( $item );
}

/**
 * Queue a failed item for Jev again, keeping its original base decision.
 *
 * @param array<string, mixed> $item Triage item (type, id).
 * @return bool Whether the item was queued.
 */
function retry_item( array $item ): bool {
	if ( ! can_retry( $item ) ) {
		return false;
	}

	queue_item( $item, null );

	return true;
}

/**
 * Admin URL that retries one item.
 *
 * @param array<string, mixed> $item Triage item (type, id).
 */
function retry_url( array $item ): string {
	$url = add_query_arg(
		[
			'action' => 'jct_retry',
			'type'   => $item['type'],
			'id'     => (int) $item['id'],
		],
		admin_url( 'admin-post.php' )
	);

	return wp_nonce_url( $url, retry_nonce_action( $item ) );
}

/**
 * Nonce action for retrying one item.
 *
 * @param array<string, mixed> $item Triage item (type, id).
 */
function retry_nonce_action( array $item ): string {
	return 'jct_retry_' . $item['type'] . '_' . (int) $item['id'];
}

/**
 * Add the "Retry Jev" link to a failed item's row actions.
 *
 * @param array<string, string> $actions Row actions.
 * @param array<string, mixed>  $item    Triage item (type, id).
 * @return array<string, string>
 */
function add_retry_action( array $actions, array $item ): array {
	if ( can_retry( $item ) ) {
		$actions['jct_retry'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( retry_url( $item ) ),
			esc_html__( 'Retry Jev', 'jev-comment-triage' )
		);
	}

	return $actions;
}

/**
 * Add "Retry Jev" to a comment's row actions.
 *
 * @param array<string, string> $actions Row actions.
 * @param \WP_Comment           $comment Comment.
 * @return array<string, string>
 */
function comment_retry_action( array $actions, $comment ): array {
	if ( ! $comment instanceof \WP_Comment ) {
		return $actions;
	}

	return add_retry_action(
		$actions,
		[
			'type' => 'comment',
			'id'   => (int) $comment->comment_ID,
		]
	);
}

/**
 * Add "Retry Jev" to a topic's or reply's row actions.
 *
 * @param array<string, string> $actions Row actions.
 * @param \WP_Post              $post    Topic or reply.
 * @return array<string, string>
 */
function forum_retry_action( array $actions, $post ): array {
	$kind = $post instanceof \WP_Post ? forum_kind( $post->post_type ) : '';
	if ( '' === $kind ) {
		return $actions;
	}

	return add_retry_action(
		$actions,
		[
			'type' => $kind,
			'id'   => (int) $post->ID,
		]
	);
}

/**
 * Add "Retry Jev" to a list screen's bulk actions.
 *
 * @param array<string, string> $actions Bulk actions.
 * @return array<string, string>
 */
function add_retry_bulk_action( array $actions ): array {
	if ( provider_ready() ) {
		$actions['jct_retry'] = __( 'Retry Jev', 'jev-comment-triage' );
	}

	return $actions;
}

/**
 * Retry the selected comments.
 *
 * @param string   $redirect Redirect URL.
 * @param string   $action   Bulk action.
 * @param string[] $ids      Selected comment IDs.
 */
function bulk_retry_comments( $redirect, $action, $ids ): string {
	return bulk_retry( (string) $redirect, (string) $action, (array) $ids, 'comment' );
}

/**
 * Retry the selected topics.
 *
 * @param string   $redirect Redirect URL.
 * @param string   $action   Bulk action.
 * @param string[] $ids      Selected topic IDs.
 */
function bulk_retry_topics( $redirect, $action, $ids ): string {
	return bulk_retry( (string) $redirect, (string) $action, (array) $ids, 'topic' );
}

/**
 * Retry the selected replies.
 *
 * @param string   $redirect Redirect URL.
 * @param string   $action   Bulk action.
 * @param string[] $ids      Selected reply IDs.
 */
function bulk_retry_replies( $redirect, $action, $ids ): string {
	return bulk_retry( (string) $redirect, (string) $action, (array) $ids, 'reply' );
}

/**
 * Retry selected items of one type and report how many were queued.
 *
 * Core has already verified the list screen's bulk-action nonce. Items the
 * user cannot moderate, or that are not failed and still held, are skipped.
 *
 * @param string            $redirect Redirect URL.
 * @param string            $action   Bulk action.
 * @param array<int|string> $ids      Selected IDs.
 * @param string            $type     Item type.
 */
function bulk_retry( string $redirect, string $action, array $ids, string $type ): string {
	if ( 'jct_retry' !== $action ) {
		return $redirect;
	}

	$queued = 0;
	foreach ( $ids as $id ) {
		$queued += retry_item(
			[
				'type' => $type,
				'id'   => (int) $id,
			]
		) ? 1 : 0;
	}

	return add_query_arg( 'jct_retried', $queued, $redirect );
}

/**
 * Handle a "Retry Jev" row-action link.
 */
function handle_retry(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The nonce is verified below, per item.
	$type = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
	$id   = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$item = [
		'type' => $type,
		'id'   => $id,
	];

	if ( ! in_array( $type, [ 'comment', 'topic', 'reply' ], true ) || 0 === $id ) {
		wp_die( esc_html__( 'Invalid item.', 'jev-comment-triage' ), '', [ 'response' => 400 ] );
	}

	check_admin_referer( retry_nonce_action( $item ) );

	if ( ! can_moderate_item( $item ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to moderate this item.', 'jev-comment-triage' ), '', [ 'response' => 403 ] );
	}

	$queued   = retry_item( $item ) ? 1 : 0;
	$fallback = 'comment' === $type ? admin_url( 'edit-comments.php' ) : admin_url( 'edit.php?post_type=' . get_post_type( $id ) );
	$referer  = wp_get_referer();
	$back     = remove_query_arg( 'jct_retried', $referer ? $referer : $fallback );

	wp_safe_redirect( add_query_arg( 'jct_retried', $queued, $back ) );
	exit;
}

/**
 * Report how many items "Retry Jev" queued.
 */
function retry_notice(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
	if ( ! isset( $_GET['jct_retried'] ) ) {
		return;
	}

	$queued = absint( $_GET['jct_retried'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
	$text   = 0 === $queued
		? __( 'Nothing was queued for Jev. Only held items that Jev failed on can be retried.', 'jev-comment-triage' )
		/* translators: %d: number of queued items. */
		: sprintf( _n( '%d item queued for Jev.', '%d items queued for Jev.', $queued, 'jev-comment-triage' ), $queued );

	printf(
		'<div class="notice %s is-dismissible"><p>%s</p></div>',
		0 === $queued ? 'notice-warning' : 'notice-success',
		esc_html( $text )
	);
}

/**
 * Remove the retry count from the address bar after the notice shows.
 *
 * @param string[] $args Query arguments WordPress removes.
 * @return string[]
 */
function removable_query_args( array $args ): array {
	$args[] = 'jct_retried';

	return $args;
}

/**
 * Format a stored assessment for the comments list.
 *
 * @param array<string, mixed> $data Stored assessment.
 */
function column_text( array $data ): string {
	$decisions = [
		'spam' => __( 'spam', 'jev-comment-triage' ),
		'1'    => __( 'approved', 'jev-comment-triage' ),
		'0'    => __( 'held', 'jev-comment-triage' ),
	];
	$decision  = isset( $data['decision'] ) ? ( $decisions[ (string) $data['decision'] ] ?? (string) $data['decision'] ) : '';
	$suffix    = '' !== $decision ? ' → ' . $decision : '';

	if ( SCHEMA_VERSION !== (int) ( $data['version'] ?? 0 ) ) {
		return __( 'Earlier version', 'jev-comment-triage' ) . $suffix;
	}

	$source = (string) ( $data['source'] ?? 'jev' );

	if ( 'rule' === $source ) {
		return __( 'Too short to judge', 'jev-comment-triage' ) . $suffix;
	}

	if ( 'cache' === $source ) {
		return sprintf(
			/* translators: %s: spam probability, e.g. 0.99. */
			__( 'Known spam text (cached) · spam %s', 'jev-comment-triage' ),
			number_format( (float) ( $data['spam'] ?? 0 ), 2 )
		) . $suffix;
	}

	$relevance = [
		'on_topic'  => __( 'on-topic', 'jev-comment-triage' ),
		'off_topic' => __( 'off-topic', 'jev-comment-triage' ),
		'unclear'   => __( 'unclear', 'jev-comment-triage' ),
	];
	$choice    = (string) ( $data['relevance']['choice'] ?? '' );

	return sprintf(
		/* translators: 1: relevance label, 2: relevance confidence, 3: spam probability, 4: abuse probability. */
		__( '%1$s %2$s · spam %3$s · abuse %4$s', 'jev-comment-triage' ),
		$relevance[ $choice ] ?? $choice,
		number_format( (float) ( $data['relevance']['confidence'] ?? 0 ), 2 ),
		number_format( (float) ( $data['spam'] ?? 0 ), 2 ),
		number_format( (float) ( $data['abusive'] ?? 0 ), 2 )
	) . $suffix;
}

/**
 * Add the external-processing disclosure to the privacy policy.
 */
function register_privacy_content(): void {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}

	$content = __( 'When you submit or edit a comment, forum topic, or forum reply, its text and the related post, forum, or topic content — and, unless the site disables it, your name, email address, and website — are sent to the TypeSafe (Jev) service to check it for relevance, spam, and abuse before it is published.', 'jev-comment-triage' );
	wp_add_privacy_policy_content( 'Jev Comment Triage', wp_kses_post( wpautop( $content ) ) );
}

/**
 * Warn administrators when WP-Cron is disabled.
 */
function cron_notice(): void {
	if ( ! current_user_can( 'manage_options' ) || ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON ) {
		return;
	}

	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || ! in_array( $screen->id, [ 'edit-comments', 'edit-topic', 'edit-reply', 'plugins' ], true ) ) {
		return;
	}

	printf(
		'<div class="notice notice-warning"><p>%s</p></div>',
		esc_html__( 'Jev Comment Triage: WP-Cron is disabled (DISABLE_WP_CRON). Make sure a system cron runs wp-cron.php, or deferred comments and forum posts will not be triaged.', 'jev-comment-triage' )
	);
}
