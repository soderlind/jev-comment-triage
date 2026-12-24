<?php
/**
 * Tests for defer(): holding, base capture, and respecting WordPress decisions.
 *
 * @package JevCommentTriage
 */

declare( strict_types=1 );

use Brain\Monkey\Functions;

use function Soderlind\Plugin\JevCommentTriage\defer;
use function Soderlind\Plugin\JevCommentTriage\defer_akismet;
use function Soderlind\Plugin\JevCommentTriage\store_akismet_context;
use function Soderlind\Plugin\JevCommentTriage\ensure_ai_comment_analysis_category;
use function Soderlind\Plugin\JevCommentTriage\yield_ai_moderation;

beforeEach(
	function (): void {
		// Defining the function makes provider_ready() see the provider as available.
		Functions\when( 'AiProviderForJev\\evaluate' )->justReturn( [] );
		Functions\when( 'wp_unslash' )->alias( 'stripslashes' );
	}
);

it(
	'holds a comment WordPress would approve',
	function (): void {
		$result = defer(
			'1',
			[
				'user_id'              => 0,
				'comment_type'         => 'comment',
				'comment_content'      => 'hello',
				'comment_author_email' => 'a@b.test',
				'comment_post_ID'      => 1,
			]
		);

		expect( $result )->toBe( '0' );
	}
);

it(
	'leaves a WordPress spam decision untouched',
	function (): void {
		expect(
			defer(
				'spam',
				[
					'user_id'      => 0,
					'comment_type' => 'comment',
				]
			)
		)->toBe( 'spam' );
	}
);

it(
	'leaves a WordPress trash decision untouched',
	function (): void {
		expect(
			defer(
				'trash',
				[
					'user_id'      => 0,
					'comment_type' => 'comment',
				]
			)
		)->toBe( 'trash' );
	}
);

it(
	'skips pingbacks and trackbacks',
	function (): void {
		expect(
			defer(
				'1',
				[
					'user_id'      => 0,
					'comment_type' => 'pingback',
				]
			)
		)->toBe( '1' );
	}
);

it(
	'skips trusted users',
	function (): void {
		Functions\when( 'user_can' )->justReturn( true );
		expect(
			defer(
				'1',
				[
					'user_id'      => 5,
					'comment_type' => 'comment',
				]
			)
		)->toBe( '1' );
	}
);

it(
	'takes comments Jev held away from the AI plugin moderation experiment',
	function (): void {
		defer(
			'1',
			[
				'user_id'              => 0,
				'comment_type'         => 'comment',
				'comment_content'      => 'It\\\'s claimed',
				'comment_author_email' => 'held@b.test',
				'comment_post_ID'      => 7,
			]
		);
		$comment = new WP_Comment(
			[
				'comment_content'      => "It's claimed",
				'comment_author_email' => 'held@b.test',
				'comment_post_ID'      => '7',
			]
		);

		expect( yield_ai_moderation( [ 'comment', 'review', '' ], $comment ) )->toBe( [ 'review' ] );
	}
);

it(
	'leaves direct inserts Jev never held to the AI plugin',
	function (): void {
		$comment = new WP_Comment(
			[
				'comment_content'      => 'Inserted directly',
				'comment_author_email' => 'direct@b.test',
				'comment_post_ID'      => 7,
			]
		);

		expect( yield_ai_moderation( [ 'comment' ], $comment ) )->toBe( [ 'comment' ] );
	}
);

it(
	'leaves the AI plugin moderation alone when jct_override_ai_moderation is false',
	function (): void {
		defer(
			'1',
			[
				'user_id'              => 0,
				'comment_type'         => 'comment',
				'comment_content'      => 'opt out',
				'comment_author_email' => 'opt@b.test',
				'comment_post_ID'      => 8,
			]
		);
		Functions\when( 'apply_filters' )->justReturn( false );

		$comment = new WP_Comment(
			[
				'comment_content'      => 'opt out',
				'comment_author_email' => 'opt@b.test',
				'comment_post_ID'      => 8,
			]
		);

		expect( yield_ai_moderation( [ 'comment' ], $comment ) )->toBe( [ 'comment' ] );
	}
);

it(
	'adds the AI category only to an uncategorized comment-analysis ability',
	function (): void {
		if ( ! defined( 'WPAI_DEFAULT_ABILITY_CATEGORY' ) ) {
			define( 'WPAI_DEFAULT_ABILITY_CATEGORY', 'test-ai-category' );
		}

		$args          = [ 'label' => 'Comment Analysis' ];
		$categorized   = $args + [ 'category' => 'custom-category' ];
		$null_category = $args + [ 'category' => null ];

		expect( ensure_ai_comment_analysis_category( $args, 'ai/comment-analysis' ) )
			->toBe( $args + [ 'category' => constant( 'WPAI_DEFAULT_ABILITY_CATEGORY' ) ] )
			->and( ensure_ai_comment_analysis_category( $categorized, 'ai/comment-analysis' ) )
			->toBe( $categorized )
			->and( ensure_ai_comment_analysis_category( $null_category, 'ai/comment-analysis' ) )
			->toBe( $null_category )
			->and( ensure_ai_comment_analysis_category( $args, 'ai/other-ability' ) )
			->toBe( $args );
	}
);

describe(
	'Akismet on submit',
	function (): void {
		beforeEach(
			function (): void {
				\Akismet::$api_key = 'test-key';
				Functions\when( 'has_filter' )->justReturn( 1 );
				Functions\when( 'get_option' )->justReturn( 'inactive' );
				Functions\when( 'sanitize_text_field' )->returnArg();
				$_POST   = [
					'ak_js'   => '1712345678',
					'comment' => 'hello',
				];
				$_SERVER = [
					'HTTP_USER_AGENT' => 'Mozilla/5.0',
					'HTTP_COOKIE'     => 'wordpress_logged_in=secret',
					'REQUEST_URI'     => '/wp-comments-post.php',
				];
			}
		);

		afterEach(
			function (): void {
				$_POST   = [];
				$_SERVER = [];
			}
		);

		it(
			'skips Akismet for a comment Jev holds and keeps its request signals with the comment',
			function (): void {
				Functions\expect( 'remove_filter' )->once()->with( 'preprocess_comment', [ 'Akismet', 'auto_check_comment' ], 1 );
				$context = null;
				Functions\when( 'add_comment_meta' )->alias(
					static function ( $id, $key, $value ) use ( &$context ): bool {
						$context = $value;
						return true;
					}
				);

				defer_akismet(
					[
						'user_id'         => 0,
						'comment_type'    => 'comment',
						'comment_post_ID' => 1,
					]
				);
				store_akismet_context( 10, '0' );

				expect( $context )->toMatchArray(
					[
						'user_ip'     => '203.0.113.7',
						'user_agent'  => 'Mozilla/5.0',
						'POST_ak_js'  => '1712345678',
						'REQUEST_URI' => '/wp-comments-post.php',
					]
				)
					->and( $context )->not->toHaveKey( 'HTTP_COOKIE' )
					->and( $context )->not->toHaveKey( 'POST_comment' );
			}
		);

		it(
			'leaves Akismet on submit for comments Jev does not hold',
			function ( array $commentdata ): void {
				Functions\when( 'user_can' )->justReturn( true );
				Functions\expect( 'remove_filter' )->never();

				defer_akismet( $commentdata );
			}
		)->with(
			[
				'pingback'        => [ [ 'comment_type' => 'pingback' ] ],
				'trusted author'  => [
					[
						'comment_type' => 'comment',
						'user_id'      => 3,
					],
				],
			]
		);

		it(
			'leaves Akismet on submit when the hand-off is turned off',
			function (): void {
				Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value = null ) => 'jct_akismet_after_jev' === $hook ? false : $value );
				Functions\expect( 'remove_filter' )->never();

				defer_akismet(
					[
						'user_id'      => 0,
						'comment_type' => 'comment',
					]
				);
			}
		);
	}
);
