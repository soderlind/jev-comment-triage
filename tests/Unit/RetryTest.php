<?php
/**
 * Tests for showing and retrying items Jev failed on.
 *
 * @package JevCommentTriage
 */

declare( strict_types=1 );

use Brain\Monkey\Functions;

use function Soderlind\Plugin\JevCommentTriage\bulk_retry_comments;
use function Soderlind\Plugin\JevCommentTriage\bulk_retry_replies;
use function Soderlind\Plugin\JevCommentTriage\comment_retry_action;
use function Soderlind\Plugin\JevCommentTriage\empty_column_text;
use function Soderlind\Plugin\JevCommentTriage\forum_retry_action;
use function Soderlind\Plugin\JevCommentTriage\handle_retry;

beforeEach(
	function (): void {
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'AiProviderForJev\\evaluate' )->justReturn( [] );
		Functions\when( 'bbp_get_topic_post_type' )->justReturn( 'topic' );
		Functions\when( 'bbp_get_reply_post_type' )->justReturn( 'reply' );
		Functions\when( 'bbp_get_pending_status_id' )->justReturn( 'pending' );
		Functions\when( 'bbp_approve_topic' )->justReturn( true );
		Functions\when( 'wp_next_scheduled' )->justReturn( true );
		Functions\when( 'add_query_arg' )->alias( fn( $key, $value, $url = '' ) => is_array( $key ) ? 'url' : "{$url}?{$key}={$value}" );
		Functions\when( 'admin_url' )->justReturn( 'admin' );
		Functions\when( 'wp_nonce_url' )->returnArg( 1 );
		Functions\when( 'esc_url' )->returnArg( 1 );

		$this->moderator = true;
		$this->checked   = [];
		Functions\when( 'current_user_can' )->alias(
			function ( ...$args ): bool {
				$this->checked[] = $args;
				return $this->moderator;
			}
		);

		// Comment 7 and reply 8: held, retries used up, no result, no longer queued.
		$failed     = [
			'_jct_attempts' => 3,
			'_jct_base'     => '1',
		];
		$this->meta = [
			7 => $failed,
			8 => $failed,
		];
		$read       = fn( $id, $key ) => $this->meta[ $id ][ $key ] ?? '';
		$write      = function ( $id, $key, $value ): void {
			$this->meta[ $id ][ $key ] = $value;
		};
		$delete     = function ( $id, $key ): void {
			unset( $this->meta[ $id ][ $key ] );
		};
		foreach ( [ 'comment', 'post' ] as $kind ) {
			Functions\when( "get_{$kind}_meta" )->alias( $read );
			Functions\when( "update_{$kind}_meta" )->alias( $write );
			Functions\when( "delete_{$kind}_meta" )->alias( $delete );
		}

		$this->approved = '0';
		Functions\when( 'get_comment' )->alias(
			fn( $id ) => new WP_Comment(
				[
					'comment_ID'       => $id,
					'comment_approved' => $this->approved,
				]
			)
		);
		$this->reply = new WP_Post(
			[
				'ID'          => 8,
				'post_type'   => 'reply',
				'post_status' => 'pending',
			]
		);
		Functions\when( 'get_post' )->alias( fn() => $this->reply );
	}
);

/**
 * A comment as the comments list passes it to row-action filters.
 */
function retry_comment(): WP_Comment {
	return new WP_Comment( [ 'comment_ID' => 7 ] );
}

it(
	'shows Jev failed in the column only once the retries are used up',
	function ( array $meta, string $text ): void {
		$this->meta[7] = $meta;

		expect(
			empty_column_text(
				[
					'type' => 'comment',
					'id'   => 7,
				]
			)
		)->toBe( $text );
	}
)->with(
	[
		'retries used up'   => [ [ '_jct_attempts' => 3 ], 'Jev failed after 3 attempts' ],
		'still queued'      => [
			[
				'_jct_attempts' => 3,
				'_jct_pending'  => 1,
			],
			'—',
		],
		'retries remaining' => [ [ '_jct_attempts' => 2 ], '—' ],
		'never triaged'     => [ [], '—' ],
	]
);

it(
	'offers Retry Jev on a held comment and reply that Jev failed on',
	function (): void {
		expect( comment_retry_action( [], retry_comment() ) )->toHaveKey( 'jct_retry' )
			->and( forum_retry_action( [], $this->reply ) )->toHaveKey( 'jct_retry' );
	}
);

it(
	'does not offer Retry Jev when the item cannot be retried',
	function ( Closure $change ): void {
		$change->call( $this );

		expect( comment_retry_action( [ 'edit' => 'x' ], retry_comment() ) )->toBe( [ 'edit' => 'x' ] );
	}
)->with(
	[
		'not a moderator'       => [
			function (): void {
						$this->moderator = false; },
		],
		'moderator approved it' => [
			function (): void {
							$this->approved = '1'; },
		],
		'retries remaining'     => [
			function (): void {
							$this->meta[7]['_jct_attempts'] = 2; },
		],
		'already has a result'  => [
			function (): void {
							$this->meta[7]['_jev_triage'] = [ 'decision' => '0' ]; },
		],
	]
);

it(
	'bulk retry queues only failed items and keeps their base decision',
	function (): void {
		$this->meta[9] = [ '_jct_attempts' => 1 ];

		$url = bulk_retry_comments( 'list', 'jct_retry', [ '7', '9' ] );

		expect( $url )->toBe( 'list?jct_retried=1' )
			->and( $this->meta[7] )->toBe(
				[
					'_jct_base'    => '1',
					'_jct_pending' => 1,
				]
			)
			->and( $this->meta[9] )->toBe( [ '_jct_attempts' => 1 ] );
	}
);

it(
	'bulk retry of replies checks the forum moderate capability',
	function (): void {
		bulk_retry_replies( 'list', 'jct_retry', [ '8' ] );

		expect( $this->checked )->toBe( [ [ 'moderate', 8 ] ] )
			->and( $this->meta[8] )->toHaveKey( '_jct_pending' );
	}
);

it(
	'leaves other bulk actions alone',
	function (): void {
		expect( bulk_retry_comments( 'list', 'approve', [ '7' ] ) )->toBe( 'list' )
			->and( $this->meta[7] )->not->toHaveKey( '_jct_pending' );
	}
);

it(
	'refuses a Retry Jev link without a valid nonce or moderate permission',
	function ( bool $nonce_ok, bool $moderator ): void {
		$_GET = [
			'type' => 'comment',
			'id'   => '7',
		];
		Functions\when( 'sanitize_key' )->returnArg( 1 );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
		Functions\when( 'check_admin_referer' )->alias(
			function () use ( $nonce_ok ): void {
				if ( ! $nonce_ok ) {
					throw new RuntimeException( 'Bad nonce.' );
				}
			}
		);
		Functions\when( 'wp_die' )->alias(
			function (): void {
				throw new RuntimeException( 'Denied.' );
			}
		);
		$this->moderator = $moderator;

		expect( fn() => handle_retry() )->toThrow( RuntimeException::class )
			->and( $this->meta[7] )->not->toHaveKey( '_jct_pending' );
	}
)->with(
	[
		'bad nonce'       => [ false, true ],
		'not a moderator' => [ true, false ],
	]
);

afterEach(
	function (): void {
		$_GET = [];
	}
);
