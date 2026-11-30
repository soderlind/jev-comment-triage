<?php
/**
 * Tests for manual, preview-only comment analysis.
 *
 * @package JevCommentTriage
 */

declare( strict_types=1 );

use Brain\Monkey\Functions;
use Soderlind\Plugin\JevCommentTriage\Assessment;

use function Soderlind\Plugin\JevCommentTriage\ajax_comment_analysis;
use function Soderlind\Plugin\JevCommentTriage\comment_analysis_action;
use function Soderlind\Plugin\JevCommentTriage\comment_analysis_preview;
use function Soderlind\Plugin\JevCommentTriage\comment_preview_for;
use function Soderlind\Plugin\JevCommentTriage\comment_preview_html;
use function Soderlind\Plugin\JevCommentTriage\handle_comment_analysis;
use function Soderlind\Plugin\JevCommentTriage\render_column;

beforeEach(
	function (): void {
		Functions\stubTranslationFunctions();
		Functions\when( 'AiProviderForJev\\evaluate' )->justReturn( [] );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'add_query_arg' )->justReturn( 'admin?action=jct_analyze_comment&id=329' );
		Functions\when( 'admin_url' )->justReturn( 'admin' );
		Functions\when( 'wp_nonce_url' )->returnArg( 1 );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'esc_url' )->returnArg( 1 );
		Functions\stubEscapeFunctions();
		Functions\when( 'get_post' )->justReturn(
			(object) [
				'post_title'   => 'A useful post',
				'post_content' => 'Detailed post content.',
			]
		);
	}
);

it(
	'offers a preview action for approved and held regular comments',
	function ( string $status ): void {
		$comment = new WP_Comment(
			[
				'comment_ID'       => 329,
				'comment_approved' => $status,
				'comment_type'     => 'comment',
			]
		);

		expect( comment_analysis_action( [], $comment ) )
			->toHaveKey( 'jct_analyze' )
			->and( comment_analysis_action( [ 'edit' => 'Edit' ], new WP_Comment() ) )
			->toHaveKey( 'edit' );
	}
)->with(
	[
		'approved' => '1',
		'held'     => '0',
	]
);

it(
	'hides the preview action from non-moderators',
	function (): void {
		$comment = new WP_Comment(
			[
				'comment_ID'       => 329,
				'comment_approved' => '1',
				'comment_type'     => 'comment',
			]
		);
		Functions\when( 'current_user_can' )->justReturn( false );

		expect( comment_analysis_action( [ 'edit' => 'Edit' ], $comment ) )->toBe( [ 'edit' => 'Edit' ] );
	}
);

it(
	'hides the preview action from moderators who cannot edit the comment',
	function (): void {
		$comment = new WP_Comment(
			[
				'comment_ID'       => 329,
				'comment_approved' => '1',
				'comment_type'     => 'comment',
			]
		);
		Functions\when( 'current_user_can' )->alias(
			static fn ( string $cap ): bool => 'edit_comment' !== $cap
		);

		expect( comment_analysis_action( [ 'edit' => 'Edit' ], $comment ) )->toBe( [ 'edit' => 'Edit' ] );
	}
);

it(
	'hides the preview action for non-regular comments',
	function (): void {
		$comment = new WP_Comment(
			[
				'comment_ID'       => 329,
				'comment_approved' => '1',
				'comment_type'     => 'pingback',
			]
		);

		expect( comment_analysis_action( [ 'edit' => 'Edit' ], $comment ) )->toBe( [ 'edit' => 'Edit' ] );
	}
);

it(
	'previews the policy outcome for an existing comment without changing its state',
	function ( string $status, string $expected ): void {
		$comment    = new WP_Comment(
			[
				'comment_ID'           => 329,
				'comment_post_ID'      => 1,
				'comment_content'      => 'A useful comment.',
				'comment_author'       => 'Reader',
				'comment_author_email' => 'reader@example.test',
				'comment_approved'     => $status,
			]
		);
		$assessment = new Assessment(
			static fn(): array => [
				'answers' => [
					'c0_relevance' => [
						'choice'        => 'on_topic',
						'confidence'    => 0.95,
						'probabilities' => [
							'on_topic'  => 0.95,
							'off_topic' => 0.03,
							'unclear'   => 0.02,
						],
					],
					'c0_spam'      => [ 'noul' => 0.02 ],
					'c0_abusive'   => [ 'noul' => 0.01 ],
				],
			]
		);

		Functions\expect( 'wp_set_comment_status' )->never();
		Functions\expect( 'add_comment_meta' )->never();
		Functions\expect( 'update_comment_meta' )->never();
		Functions\expect( 'delete_comment_meta' )->never();

		$result = comment_analysis_preview( $comment, $assessment );

		expect( $result )
			->toBeArray()
			->toHaveKey( 'decision', $expected )
			->toHaveKey( 'link_count', 0 )
			->and( $result['source'] )->toBe( 'jev' )
			->and( $result['spam'] )->toBe( 0.02 )
			->and( $result['abusive'] )->toBe( 0.01 );
	}
)->with(
	[
		'approved comments use their current status as the policy ceiling' => [ '1', '1' ],
		'held comments stay held in the preview' => [ '0', '0' ],
	]
);

it(
	'returns provider errors without storing a result',
	function (): void {
		$comment = new WP_Comment(
			[
				'comment_ID'       => 329,
				'comment_post_ID'  => 1,
				'comment_content'  => 'A useful comment.',
				'comment_approved' => '1',
			]
		);
		$error   = new WP_Error( 'provider_unavailable', 'Provider unavailable.' );

		$result = comment_analysis_preview( $comment, new Assessment( static fn() => $error ) );

		expect( $result )->toBe( $error );
	}
);

it(
	'requires a valid nonce before loading a comment for manual analysis',
	function (): void {
		$_GET = [ 'id' => '329' ];
		Functions\when( 'absint' )->alias( fn( $value ) => abs( (int) $value ) );
		Functions\when( 'check_admin_referer' )->alias(
			static function (): void {
				throw new RuntimeException( 'Invalid nonce.' );
			}
		);
		Functions\expect( 'get_comment' )->never();

		expect( fn() => handle_comment_analysis() )->toThrow( RuntimeException::class, 'Invalid nonce.' );
	}
);

it(
	'ignores malformed preview tokens without reading transient data',
	function (): void {
		$_GET = [ 'jct_preview' => [ 'invalid' ] ];
		Functions\expect( 'get_transient' )->never();

		expect( comment_preview_for( 329 ) )->toBeNull();
	}
);

it(
	'shows the preview only in the analyzed comment row and consumes it once',
	function (): void {
		$token = str_repeat( 'a', 32 );
		$_GET  = [ 'jct_preview' => $token ];
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'number_format_i18n' )->alias( fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
		Functions\when( 'get_comment_meta' )->justReturn( '' );
		Functions\expect( 'get_transient' )
			->once()
			->with( 'jct_preview_7_' . $token )
			->andReturn(
				[
					'comment_id' => 329,
					'result'     => [
						'relevance' => [
							'choice'     => 'on_topic',
							'confidence' => 0.62,
						],
						'spam'      => 0.15,
						'abusive'   => 0.01,
						'decision'  => '0',
					],
				]
			);
		Functions\expect( 'delete_transient' )->once();

		ob_start();
		render_column( 'jev_triage', 329 );
		$row = ob_get_clean();
		ob_start();
		render_column( 'jev_triage', 330 );
		$other = ob_get_clean();

		expect( $row )
			->toContain( 'Suggests: Hold' )
			->toContain( '<span>On-topic</span><b>0.62</b>' )
			->toContain( '<span>Spam</span><b>0.15</b>' )
			->toContain( '<span>Abuse</span><b>0.01</b>' )
			->and( $other )->not->toContain( 'jct-preview' );
	}
);

it(
	'shows a provider error in the analyzed comment row',
	function (): void {
		expect( comment_preview_html( [ 'error' => 'Provider <down>.' ] ) )
			->toContain( 'jct-preview--error' )
			->toContain( 'Provider &lt;down&gt;.' );
	}
);

it(
	'returns preview markup for in-place analysis without saving anything',
	function (): void {
		$_POST = [ 'id' => '329' ];
		Functions\when( 'absint' )->alias( fn( $value ) => abs( (int) $value ) );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'number_format_i18n' )->alias( fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
		Functions\when( 'get_comment' )->justReturn(
			new WP_Comment(
				[
					'comment_ID'       => 329,
					'comment_post_ID'  => 1,
					'comment_content'  => 'A useful comment.',
					'comment_approved' => '1',
					'comment_type'     => 'comment',
				]
			)
		);
		Functions\when( 'AiProviderForJev\\evaluate' )->justReturn(
			[
				'answers' => [
					'c0_relevance' => [
						'choice'        => 'on_topic',
						'confidence'    => 0.62,
						'probabilities' => [
							'on_topic'  => 0.62,
							'off_topic' => 0.3,
							'unclear'   => 0.08,
						],
					],
					'c0_spam'      => [ 'noul' => 0.15 ],
					'c0_abusive'   => [ 'noul' => 0.01 ],
				],
			]
		);
		Functions\expect( 'set_transient' )->never();
		Functions\expect( 'update_comment_meta' )->never();
		Functions\when( 'wp_send_json_error' )->alias(
			static function ( array $data ): void {
				throw new LogicException( esc_html( $data['html'] ) );
			}
		);
		$html = '';
		Functions\expect( 'wp_send_json_success' )->once()->andReturnUsing(
			static function ( array $data ) use ( &$html ): void {
				$html = $data['html'];
			}
		);

		ajax_comment_analysis();

		expect( $html )
			->toContain( '<span>On-topic</span><b>0.62</b>' )
			->toContain( 'Suggests: Hold' );
	}
);

it(
	'checks the nonce before loading a comment for in-place analysis',
	function (): void {
		$_POST = [ 'id' => '329' ];
		Functions\when( 'absint' )->alias( fn( $value ) => abs( (int) $value ) );
		Functions\when( 'check_ajax_referer' )->alias(
			static function (): void {
				throw new RuntimeException( 'Invalid nonce.' );
			}
		);
		Functions\expect( 'get_comment' )->never();

		expect( fn() => ajax_comment_analysis() )->toThrow( RuntimeException::class, 'Invalid nonce.' );
	}
);

afterEach(
	function (): void {
		$_GET  = [];
		$_POST = [];
	}
);
