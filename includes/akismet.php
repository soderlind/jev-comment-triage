<?php
/**
 * Akismet hand-off: Jev judges spam first, Akismet checks the rest.
 *
 * When Akismet is active, it normally checks every comment on submit, before
 * Jev sees it. For a comment Jev will hold and triage, the submit-time Akismet
 * call is skipped and the request signals Akismet relies on are kept with the
 * comment. After Jev's verdict, a comment Jev did not mark as spam is sent to
 * Akismet with those signals, and Akismet's spam verdict wins.
 *
 * @package JevCommentTriage
 */

declare( strict_types=1 );

namespace Soderlind\Plugin\JevCommentTriage;

const AKISMET_CHECK = [ 'Akismet', 'auto_check_comment' ];

/**
 * Whether Akismet is active with an API key, and the hand-off is enabled.
 */
function akismet_ready(): bool {
	return class_exists( '\Akismet' )
		&& method_exists( '\Akismet', 'check_db_comment' )
		&& '' !== (string) \Akismet::get_api_key()
		&& (bool) apply_filters( 'jct_akismet_after_jev', true );
}

/**
 * Submit-time Akismet signals for the comment being submitted in this request.
 *
 * @return array<string, string>|null
 */
function &akismet_slot(): ?array {
	static $slot = null;

	return $slot;
}

/**
 * Skip Akismet's submit-time check for a comment Jev will triage.
 *
 * Runs on preprocess_comment before Akismet (priority 1). Uses the same
 * conditions as defer(), so a skipped comment is either claimed by Jev or
 * already spam or trash.
 *
 * @param mixed $commentdata Comment data.
 * @return mixed
 */
function defer_akismet( $commentdata ) {
	if ( ! is_array( $commentdata ) || ! provider_ready() || ! akismet_ready() ) {
		return $commentdata;
	}

	$user_id = (int) ( $commentdata['user_id'] ?? $commentdata['user_ID'] ?? 0 );
	if ( ! is_regular_comment( $commentdata ) || is_trusted( $user_id ) ) {
		return $commentdata;
	}

	if ( false === has_filter( 'preprocess_comment', AKISMET_CHECK ) ) {
		return $commentdata;
	}

	remove_filter( 'preprocess_comment', AKISMET_CHECK, 1 );

	$slot = &akismet_slot();
	$slot = akismet_context( (int) ( $commentdata['comment_post_ID'] ?? 0 ) );

	return $commentdata;
}

/**
 * Put Akismet's submit-time check back for later comments in the same request.
 *
 * @param mixed $commentdata Comment data.
 * @return mixed
 */
function restore_akismet( $commentdata ) {
	if ( null !== akismet_slot() && false === has_filter( 'preprocess_comment', AKISMET_CHECK ) ) {
		add_filter( 'preprocess_comment', AKISMET_CHECK, 1 );
	}

	return $commentdata;
}

/**
 * Keep the submit-time signals with a comment Jev queued.
 *
 * @param int        $comment_id New comment ID.
 * @param int|string $approved   Approval status.
 */
function store_akismet_context( int $comment_id, $approved ): void {
	$slot    = &akismet_slot();
	$context = $slot;
	$slot    = null;

	if ( null === $context || 'spam' === $approved || 'trash' === $approved ) {
		return;
	}

	add_comment_meta( $comment_id, AKISMET_META, $context, true );
}

/**
 * Collect the request signals Akismet reads on submit, minus cookies and credentials.
 *
 * @param int $post_id Comment post ID.
 * @return array<string, string>
 */
function akismet_context( int $post_id ): array {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Mirrors Akismet's own submit-time check; nothing is changed here.
	$server  = static fn( string $key ): string => isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
	$context = [
		'user_ip'               => (string) \Akismet::get_ip_address(),
		'user_agent'            => $server( 'HTTP_USER_AGENT' ),
		'referrer'              => $server( 'HTTP_REFERER' ),
		'akismet_comment_nonce' => 'inactive',
	];

	$nonce_option = apply_filters( 'akismet_comment_nonce', get_option( 'akismet_comment_nonce' ) );
	if ( 'true' === $nonce_option || '' === $nonce_option || false === $nonce_option ) {
		$nonce                            = isset( $_POST['akismet_comment_nonce'] ) && is_string( $_POST['akismet_comment_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['akismet_comment_nonce'] ) ) : '';
		$context['akismet_comment_nonce'] = '' !== $nonce && wp_verify_nonce( $nonce, 'akismet_comment_nonce_' . $post_id ) ? 'passed' : 'failed';
	}

	// Fields Akismet's form script adds, such as ak_js and ak_hp.
	foreach ( $_POST as $key => $value ) {
		if ( is_string( $key ) && is_string( $value ) && str_starts_with( $key, 'ak_' ) ) {
			$context[ 'POST_' . $key ] = sanitize_text_field( wp_unslash( $value ) );
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	foreach ( array_keys( $_SERVER ) as $key ) {
		if ( ! is_string( $key ) || in_array( $key, [ 'HTTP_COOKIE', 'HTTP_AUTHORIZATION' ], true ) ) {
			continue;
		}
		if ( preg_match( '/^(HTTP_|REMOTE_ADDR$|REQUEST_URI$|DOCUMENT_URI$)/', $key ) ) {
			$context[ $key ] = $server( $key );
		}
	}

	return $context;
}

/**
 * Submit-time signals for the comment Akismet is checking right now from the drain.
 *
 * @return array<string, string>|null
 */
function &akismet_request_context(): ?array {
	static $context = null;

	return $context;
}

/**
 * Send the kept submit-time signals with a drain-time Akismet check.
 *
 * @param mixed  $args     Akismet request arguments.
 * @param string $endpoint Akismet API endpoint.
 * @return mixed
 */
function add_akismet_context( $args, $endpoint = '' ) {
	$context = akismet_request_context();
	if ( null === $context || ! is_array( $args ) || 'comment-check' !== $endpoint ) {
		return $args;
	}

	// This is the comment's first check, not a recheck.
	unset( $args['recheck_reason'] );

	return array_merge( $args, $context );
}

/**
 * Whether a comment's submit-time Akismet check was skipped and is still owed.
 *
 * The kept signals stay until a verdict and the final decision are saved, so an
 * interrupted or failed check is asked again on the next triage.
 *
 * @param array<string, mixed> $item Triage item.
 */
function awaits_akismet( array $item ): bool {
	return 'comment' === $item['type'] && is_array( item_meta( $item, AKISMET_META ) );
}

/**
 * Ask Akismet about a comment whose submit-time check was skipped.
 *
 * Records the result in Akismet's own comment meta and history, so Akismet's
 * screens show the check.
 *
 * @param int $comment_id Comment ID.
 * @return string|null 'spam', 'ham', 'error', or null when Akismet was not skipped for this comment.
 */
function akismet_verdict( int $comment_id ): ?string {
	$context = get_comment_meta( $comment_id, AKISMET_META, true );
	if ( ! is_array( $context ) ) {
		return null;
	}

	// The comment was never checked on submit; without Akismet now, it is unchecked.
	if ( ! akismet_ready() ) {
		return 'error';
	}

	$slot = &akismet_request_context();
	$slot = $context;
	try {
		$response = \Akismet::check_db_comment( $comment_id );
	} finally {
		$slot = null;
	}

	if ( 'true' === $response || 'false' === $response ) {
		update_comment_meta( $comment_id, 'akismet_result', $response );
		\Akismet::update_comment_history( $comment_id, '', 'true' === $response ? 'check-spam' : 'check-ham' );

		return 'true' === $response ? 'spam' : 'ham';
	}

	update_comment_meta( $comment_id, 'akismet_result', 'error' );
	\Akismet::update_comment_history(
		$comment_id,
		'',
		'recheck-error',
		[ 'response' => substr( is_wp_error( $response ) ? $response->get_error_message() : (string) $response, 0, 50 ) ]
	);

	return 'error';
}

/**
 * Combine Jev's decision with Akismet's verdict.
 *
 * Akismet's spam verdict wins. If Akismet cannot answer, an approval becomes a
 * hold, so a comment Akismet never checked is not published automatically.
 *
 * @param string      $decision Jev's moderation decision.
 * @param string|null $verdict  Akismet's verdict.
 */
function with_akismet( string $decision, ?string $verdict ): string {
	return match ( $verdict ) {
		'spam'  => 'spam',
		'error' => '1' === $decision ? '0' : $decision,
		default => $decision,
	};
}

/**
 * Drop the kept signals once the comment's final decision is saved.
 *
 * After an Akismet error they stay, so a later triage (an edit or Retry Jev)
 * asks Akismet again.
 *
 * @param array<string, mixed> $item    Triage item.
 * @param string|null          $verdict Akismet's verdict, if it was asked.
 */
function settle_akismet( array $item, ?string $verdict ): void {
	if ( 'error' !== $verdict && awaits_akismet( $item ) ) {
		delete_comment_meta( (int) $item['id'], AKISMET_META );
	}
}
