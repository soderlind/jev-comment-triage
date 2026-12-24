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

	$data    = get_comment_meta( $comment_id, META_KEY, true );
	$preview = comment_preview_for( $comment_id );
	if ( null !== $preview ) {
		echo comment_preview_html( $preview ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while building the markup.
	}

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
 * Whether the current user can analyze a regular, approved or held comment.
 *
 * @param \WP_Comment $comment Comment.
 */
function can_analyze_comment( \WP_Comment $comment ): bool {
	return provider_ready()
		&& current_user_can( 'moderate_comments' )
		&& current_user_can( 'edit_comment', (int) $comment->comment_ID )
		&& is_regular_comment( [ 'comment_type' => (string) ( $comment->comment_type ?? '' ) ] )
		&& in_array( (string) $comment->comment_approved, [ '0', '1' ], true );
}

/**
 * Admin URL that previews an analysis for one comment.
 *
 * @param \WP_Comment $comment Comment.
 */
function comment_analysis_url( \WP_Comment $comment ): string {
	$url = add_query_arg(
		[
			'action' => 'jct_analyze_comment',
			'id'     => (int) $comment->comment_ID,
		],
		admin_url( 'admin-post.php' )
	);

	return wp_nonce_url( $url, 'jct_analyze_comment_' . (int) $comment->comment_ID );
}

/**
 * Analyze a comment without storing the assessment or applying its decision.
 *
 * @param \WP_Comment     $comment     Comment.
 * @param Assessment|null $assessment Assessment service, injectable for tests.
 * @return array<string, mixed>|\WP_Error
 */
function comment_analysis_preview( \WP_Comment $comment, ?Assessment $assessment = null ): array|\WP_Error {
	$item    = comment_item( $comment );
	$content = (string) $comment->comment_content;
	$links   = count_links( $content );
	$post    = get_post( (int) $comment->comment_post_ID );

	$assessment ??= new Assessment(
		static fn( array $state, array $questions ) => \AiProviderForJev\evaluate( $state, $questions )
	);
	$results      = $assessment->assess(
		[
			'post_title'   => is_object( $post ) ? (string) ( $post->post_title ?? '' ) : '',
			'post_content' => is_object( $post ) ? (string) ( $post->post_content ?? '' ) : '',
		],
		[
			(int) $comment->comment_ID => [
				'commentdata' => $item['commentdata'],
				'link_count'  => $links,
			],
		]
	);
	$result       = $results[ (int) $comment->comment_ID ] ?? new \WP_Error( 'jct_invalid_response', 'Jev returned no answer for this comment.' );

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$base = '1' === (string) $comment->comment_approved ? '1' : '0';

	return $result + [
		'link_count' => $links,
		'decision'   => (string) decide( $result, $base ),
	];
}

/**
 * Add "Analyze with Jev" to an eligible comment's row actions.
 *
 * @param array<string, string> $actions Row actions.
 * @param \WP_Comment           $comment Comment.
 * @return array<string, string>
 */
function comment_analysis_action( array $actions, $comment ): array {
	if ( ! $comment instanceof \WP_Comment || ! can_analyze_comment( $comment ) ) {
		return $actions;
	}

	$actions['jct_analyze'] = sprintf(
		'<a href="%1$s" class="jct-analyze" data-comment-id="%2$d" data-nonce="%3$s">%4$s</a>',
		esc_url( comment_analysis_url( $comment ) ),
		(int) $comment->comment_ID,
		esc_attr( wp_create_nonce( 'jct_analyze_comment_' . (int) $comment->comment_ID ) ),
		esc_html__( 'Analyze with Jev', 'jev-comment-triage' )
	);

	return $actions;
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
 * Queue a short-lived, user-specific result for the analysis preview.
 *
 * @param array<string, mixed> $result Preview result or error message, with comment ID.
 * @return string|false Random notice token, or false if it could not be stored.
 */
function store_comment_preview_notice( array $result ): string|false {
	$token = wp_generate_password( 32, false, false );
	$key   = 'jct_preview_' . get_current_user_id() . '_' . $token;

	return set_transient( $key, $result, MINUTE_IN_SECONDS ) ? $token : false;
}

/**
 * Load a comment the current user may analyze with Jev.
 *
 * @param int $comment_id Comment ID.
 * @return \WP_Comment|\WP_Error Error data holds the HTTP status.
 */
function comment_for_analysis( int $comment_id ): \WP_Comment|\WP_Error {
	$comment = get_comment( $comment_id );
	if ( ! $comment instanceof \WP_Comment ) {
		return new \WP_Error( 'jct_not_found', __( 'Comment not found.', 'jev-comment-triage' ), 404 );
	}
	if ( ! current_user_can( 'moderate_comments' ) ) {
		return new \WP_Error( 'jct_forbidden', __( 'Sorry, you are not allowed to moderate this comment.', 'jev-comment-triage' ), 403 );
	}
	if ( ! can_analyze_comment( $comment ) ) {
		return new \WP_Error( 'jct_not_analyzable', __( 'This comment cannot be analyzed with Jev.', 'jev-comment-triage' ), 400 );
	}

	return $comment;
}

/**
 * Analyze a comment in place on the Comments screen and return the preview markup.
 */
function ajax_comment_analysis(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The nonce is verified below.
	$comment_id = isset( $_POST['id'] ) && is_string( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
	if ( 0 === $comment_id ) {
		wp_send_json_error( [ 'html' => comment_preview_html( [ 'error' => __( 'Invalid comment.', 'jev-comment-triage' ) ] ) ], 400 );
	}

	check_ajax_referer( 'jct_analyze_comment_' . $comment_id );

	$comment = comment_for_analysis( $comment_id );
	if ( is_wp_error( $comment ) ) {
		wp_send_json_error( [ 'html' => comment_preview_html( [ 'error' => $comment->get_error_message() ] ) ], (int) $comment->get_error_data() );
	}

	$result = comment_analysis_preview( $comment );
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( [ 'html' => comment_preview_html( [ 'error' => $result->get_error_message() ] ) ] );
	}

	wp_send_json_success( [ 'html' => comment_preview_html( [ 'result' => $result ] ) ] );
}

/**
 * Handle the "Analyze with Jev" row action when JavaScript is unavailable.
 */
function handle_comment_analysis(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is verified below.
	$comment_id = isset( $_GET['id'] ) && is_string( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
	if ( 0 === $comment_id ) {
		wp_die( esc_html__( 'Invalid comment.', 'jev-comment-triage' ), '', [ 'response' => 400 ] );
	}

	check_admin_referer( 'jct_analyze_comment_' . $comment_id );

	$comment = comment_for_analysis( $comment_id );
	if ( is_wp_error( $comment ) ) {
		wp_die( esc_html( $comment->get_error_message() ), '', [ 'response' => (int) $comment->get_error_data() ] );
	}

	$result = comment_analysis_preview( $comment );
	$notice = [ 'comment_id' => $comment_id ] + ( is_wp_error( $result ) ? [ 'error' => $result->get_error_message() ] : [ 'result' => $result ] );
	$token  = store_comment_preview_notice( $notice );

	if ( false === $token ) {
		wp_die( esc_html__( 'The analysis preview could not be saved. Please try again.', 'jev-comment-triage' ), '', [ 'response' => 500 ] );
	}

	$fallback = admin_url( 'edit-comments.php' );
	$referer  = wp_get_referer();
	$back     = remove_query_arg( 'jct_preview', $referer ? $referer : $fallback );

	wp_safe_redirect( add_query_arg( 'jct_preview', $token, strtok( $back, '#' ) ) . '#comment-' . $comment_id );
	exit;
}

/**
 * Consume the short-lived analysis preview for one comments-list row.
 *
 * @param int $comment_id Comment ID being rendered.
 * @return array<string, mixed>|null
 */
function comment_preview_for( int $comment_id ): ?array {
	static $previews = [];

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only; token is random and user-specific.
	if ( ! isset( $_GET['jct_preview'] ) || ! is_string( $_GET['jct_preview'] ) ) {
		return null;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only; token is random and user-specific.
	$token = sanitize_text_field( wp_unslash( $_GET['jct_preview'] ) );
	if ( ! preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
		return null;
	}

	// The list renders many rows, so read and consume the transient once per request.
	if ( ! array_key_exists( $token, $previews ) ) {
		$key                = 'jct_preview_' . get_current_user_id() . '_' . $token;
		$previews[ $token ] = get_transient( $key );
		delete_transient( $key );
	}

	$preview = $previews[ $token ];

	return is_array( $preview ) && (int) ( $preview['comment_id'] ?? 0 ) === $comment_id ? $preview : null;
}

/**
 * Compact markup for a Jev analysis preview in the comments list.
 *
 * @param array<string, mixed> $preview Preview result or error message.
 */
function comment_preview_html( array $preview ): string {
	if ( isset( $preview['error'] ) ) {
		return sprintf(
			'<div class="jct-preview jct-preview--error" role="status"><strong>%1$s</strong> %2$s</div>',
			esc_html__( 'Jev preview failed:', 'jev-comment-triage' ),
			esc_html( (string) $preview['error'] )
		);
	}

	$result = $preview['result'] ?? null;
	if ( ! is_array( $result ) ) {
		return '';
	}

	$relevance = [
		'on_topic'  => __( 'On-topic', 'jev-comment-triage' ),
		'off_topic' => __( 'Off-topic', 'jev-comment-triage' ),
		'unclear'   => __( 'Unclear', 'jev-comment-triage' ),
	];
	$outcomes  = [
		'spam' => __( 'Spam', 'jev-comment-triage' ),
		'1'    => __( 'Approve', 'jev-comment-triage' ),
		'0'    => __( 'Hold', 'jev-comment-triage' ),
	];
	$outcome   = $outcomes[ (string) ( $result['decision'] ?? '0' ) ] ?? $outcomes['0'];
	$metrics   = [
		[
			$relevance[ (string) ( $result['relevance']['choice'] ?? '' ) ] ?? __( 'Relevance', 'jev-comment-triage' ),
			(float) ( $result['relevance']['confidence'] ?? 0 ),
			__( 'Relevance confidence', 'jev-comment-triage' ),
		],
		[ __( 'Spam', 'jev-comment-triage' ), (float) ( $result['spam'] ?? 0 ), __( 'Spam probability', 'jev-comment-triage' ) ],
		[ __( 'Abuse', 'jev-comment-triage' ), (float) ( $result['abusive'] ?? 0 ), __( 'Abuse probability', 'jev-comment-triage' ) ],
	];
	$items     = '';
	foreach ( $metrics as [ $label, $value, $title ] ) {
		$items .= sprintf(
			'<span class="jct-metric" title="%1$s"><span>%2$s</span><b>%3$s</b></span>',
			esc_attr( $title ),
			esc_html( $label ),
			esc_html( number_format_i18n( $value, 2 ) )
		);
	}

	return sprintf(
		'<div class="jct-preview" role="status" title="%1$s">%2$s</div>',
		/* translators: %s: suggested moderation outcome. */
		esc_attr( sprintf( __( 'Jev preview, not saved. Suggests: %s', 'jev-comment-triage' ), $outcome ) ),
		$items
	);
}

/**
 * Style the compact analysis preview on the Comments screen.
 */
function comment_preview_styles(): void {
	?>
	<style>
		.jct-preview{display:flex;flex-wrap:wrap;gap:4px;margin:0 0 6px}
		.jct-preview--error{display:block;color:#d63638}
		.jct-metric{display:inline-flex;gap:4px;padding:1px 6px;border:1px solid #c3c4c7;border-radius:2px;background:#f6f7f7;font-size:12px;line-height:1.6;white-space:nowrap}
	</style>
	<?php
}

/**
 * Run "Analyze with Jev" in place, without reloading the Comments screen.
 */
function comment_preview_script(): void {
	$strings = [
		'busy'  => __( 'Analyzing…', 'jev-comment-triage' ),
		'error' => comment_preview_html( [ 'error' => __( 'The request failed. Please try again.', 'jev-comment-triage' ) ] ),
	];
	?>
	<script>
	( function ( strings ) {
		document.addEventListener( 'click', function ( event ) {
			var link = event.target.closest( 'a.jct-analyze' );
			var cell = link && document.querySelector( '#comment-' + link.dataset.commentId + ' td.column-jev_triage' );
			if ( ! cell || ! window.fetch ) {
				return;
			}
			event.preventDefault();
			if ( link.getAttribute( 'aria-busy' ) === 'true' ) {
				return;
			}

			var label = link.textContent;
			link.setAttribute( 'aria-busy', 'true' );
			link.textContent = strings.busy;

			var show = function ( html ) {
				var old = cell.querySelector( '.jct-preview' );
				if ( old ) {
					old.remove();
				}
				cell.insertAdjacentHTML( 'afterbegin', html );
			};

			fetch( window.ajaxurl, {
				method: 'POST',
				credentials: 'same-origin',
				body: new URLSearchParams( { action: 'jct_analyze_comment', id: link.dataset.commentId, _wpnonce: link.dataset.nonce } )
			} )
				.then( function ( response ) { return response.json(); } )
				.then( function ( json ) { show( json && json.data && json.data.html ? json.data.html : strings.error ); } )
				.catch( function () { show( strings.error ); } )
				.finally( function () {
					link.removeAttribute( 'aria-busy' );
					link.textContent = label;
				} );
		} );
	}( <?php echo wp_json_encode( $strings ); ?> ) );
	</script>
	<?php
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
	$args[] = 'jct_preview';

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
	$akismet   = [
		'spam'  => __( 'spam (Akismet)', 'jev-comment-triage' ),
		'error' => __( 'held (Akismet unavailable)', 'jev-comment-triage' ),
	];
	$decision  = $akismet[ (string) ( $data['akismet'] ?? '' ) ] ?? $decision;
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

	$content = __( 'When you submit or edit a comment, forum topic, or forum reply, or a moderator manually analyzes an existing comment, its text and the related post, forum, or topic content — and, unless the site disables it, your name, email address, and website — are sent to the TypeSafe (Jev) service to check it for relevance, spam, and abuse.', 'jev-comment-triage' );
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
