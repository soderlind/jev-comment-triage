<?php
/**
 * Test bootstrap: minimal WordPress surface, then load the plugin functions.
 *
 * @package JevCommentTriage
 */

declare( strict_types=1 );

namespace {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );

	if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
		define( 'MINUTE_IN_SECONDS', 60 );
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		/** Minimal WP_Error stand-in. */
		class WP_Error {
			/** @var array<string, list<string>> */
			public array $errors = [];

			/** @var mixed */
			public mixed $data = null;

			public function __construct( string $code = '', string $message = '', mixed $data = null ) {
				if ( '' !== $code ) {
					$this->errors[ $code ][] = $message;
				}
				$this->data = $data;
			}

			public function get_error_data(): mixed {
				return $this->data;
			}

			public function get_error_message(): string {
				foreach ( $this->errors as $messages ) {
					return $messages[0] ?? '';
				}
				return '';
			}
		}
	}

	if ( ! class_exists( 'WP_Comment' ) ) {
		/** Minimal WP_Comment stand-in. */
		class WP_Comment {
			public int|string $comment_ID       = 0;
			public string $comment_content      = '';
			public string $comment_author       = '';
			public string $comment_author_url   = '';
			public string $comment_author_email = '';
			public string $comment_approved     = '1';
			public string $comment_type         = '';
			public int|string $comment_post_ID  = 0;
			public int|string $user_id          = 0;

			/** @param array<string, mixed> $props */
			public function __construct( array $props = [] ) {
				foreach ( $props as $key => $value ) {
					$this->$key = $value;
				}
			}
		}
	}

	if ( ! class_exists( 'WP_Post' ) ) {
		/** Minimal WP_Post stand-in. */
		class WP_Post {
			public int $ID                 = 0;
			public string $post_type       = 'post';
			public string $post_title      = '';
			public string $post_content    = '';
			public string $post_status     = 'publish';
			public string $post_date_gmt   = '';
			public int $post_parent        = 0;
			public int|string $post_author = 0;

			/** @param array<string, mixed> $props */
			public function __construct( array $props = [] ) {
				foreach ( $props as $key => $value ) {
					$this->$key = $value;
				}
			}
		}
	}

	// No-op stubs for the hooks the plugin registers at load time.
	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( ...$args ): bool {
			return true;
		}
	}
	if ( ! function_exists( 'add_action' ) ) {
		function add_action( ...$args ): bool {
			return true;
		}
	}
	if ( ! function_exists( 'register_activation_hook' ) ) {
		function register_activation_hook( ...$args ): void {}
	}
	if ( ! function_exists( 'register_deactivation_hook' ) ) {
		function register_deactivation_hook( ...$args ): void {}
	}
	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ): bool {
			return $thing instanceof \WP_Error;
		}
	}

	if ( ! class_exists( 'Akismet' ) ) {
		/** Akismet stand-in; inactive until a test sets an API key. */
		class Akismet {
			public static string $api_key = '';

			/** @var string|\WP_Error */
			public static string|\WP_Error $response = 'false';

			/** @var list<array<string, mixed>> */
			public static array $requests = [];

			/** @var list<string> */
			public static array $history = [];

			/** Runs while a check is in flight, to simulate changes made meanwhile. */
			public static ?\Closure $during = null;

			public static function reset(): void {
				self::$api_key  = '';
				self::$response = 'false';
				self::$requests = [];
				self::$history  = [];
				self::$during   = null;
			}

			public static function get_api_key(): string {
				return self::$api_key;
			}

			public static function get_ip_address(): string {
				return '203.0.113.7';
			}

			public static function check_db_comment( $id, $recheck_reason = 'recheck_queue' ) {
				$args = [
					'comment_ID'     => $id,
					'referrer'       => '',
					'recheck_reason' => $recheck_reason,
				];
				// What the real filter chain does: the plugin's add_akismet_context() runs on akismet_request_args.
				self::$requests[] = \Soderlind\Plugin\JevCommentTriage\add_akismet_context( $args, 'comment-check' );
				if ( null !== self::$during ) {
					( self::$during )();
				}

				return self::$response;
			}

			public static function update_comment_history( $comment_id, $message, $event = null, $meta = null ): void {
				self::$history[] = (string) $event;
			}
		}
	}
}

namespace AiProviderForJev\Settings {
	// The provider's settings surface; the evaluate() function is stubbed per test.
	if ( ! class_exists( SettingsManager::class ) ) {
		class SettingsManager {
			private static ?SettingsManager $instance = null;

			public static function instance(): self {
				return self::$instance ??= new self();
			}

			public function is_configured(): bool {
				return true;
			}

			public function get_model(): string {
				return 'jev-test';
			}
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/vendor/autoload.php';
	require_once dirname( __DIR__ ) . '/jev-comment-triage.php';
}
