<?php
/**
 * Tests for the atomic drain lock.
 *
 * @package JevCommentTriage
 */

declare( strict_types=1 );

use Brain\Monkey\Functions;

use function Soderlind\Plugin\JevCommentTriage\acquire_lock;
use function Soderlind\Plugin\JevCommentTriage\release_lock;

use const Soderlind\Plugin\JevCommentTriage\LOCK_KEY;

/**
 * An options table that applies the lock's four queries the way MySQL does.
 */
final class FakeOptionsWpdb {
	public string $options = 'wp_options';
	/** @var array<string, string> */
	public array $rows = [];
	/** Runs once just before the next UPDATE, to interleave another request. */
	public ?Closure $before_update = null;

	public function prepare( string $query, mixed ...$args ): string {
		return (string) wp_json_encode( [ $query, $args ] );
	}

	public function query( string $prepared ): int {
		[ $sql, $args ] = json_decode( $prepared, true );

		if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
			if ( isset( $this->rows[ $args[0] ] ) ) {
				return 0;
			}
			$this->rows[ $args[0] ] = $args[1];
			return 1;
		}

		if ( str_starts_with( $sql, 'UPDATE' ) ) {
			if ( null !== $this->before_update ) {
				$interleave          = $this->before_update;
				$this->before_update = null;
				$interleave();
			}
			[ $value, $name, $expected ] = $args;
			if ( ( $this->rows[ $name ] ?? null ) !== $expected ) {
				return 0;
			}
			$this->rows[ $name ] = $value;
			return 1;
		}

		if ( str_starts_with( $sql, 'DELETE' ) ) {
			[ $name, $expected ] = $args;
			if ( ( $this->rows[ $name ] ?? null ) !== $expected ) {
				return 0;
			}
			unset( $this->rows[ $name ] );
			return 1;
		}

		throw new LogicException( 'Unexpected query.' );
	}

	public function get_var( string $prepared ): ?string {
		[ , $args ] = json_decode( $prepared, true );
		return $this->rows[ $args[0] ] ?? null;
	}
}

beforeEach(
	function (): void {
		$GLOBALS['wpdb'] = new FakeOptionsWpdb();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_generate_password' )->alias( static fn(): string => bin2hex( random_bytes( 10 ) ) );
	}
);

afterEach(
	function (): void {
		unset( $GLOBALS['wpdb'] );
	}
);

it(
	'takes a free lock and stores its expiry',
	function (): void {
		$lock = acquire_lock();

		expect( $lock )->toBeString()
			->and( $GLOBALS['wpdb']->rows[ LOCK_KEY ] )->toBe( $lock )
			->and( (int) strstr( (string) $lock, ':', true ) )->toBeGreaterThan( time() );
	}
);

it(
	'does not take a lock another drain holds',
	function (): void {
		$held = acquire_lock();

		expect( acquire_lock() )->toBeNull()
			->and( $GLOBALS['wpdb']->rows[ LOCK_KEY ] )->toBe( $held );
	}
);

it(
	'takes over an expired lock',
	function (): void {
		$GLOBALS['wpdb']->rows[ LOCK_KEY ] = ( time() - 1 ) . ':stale';

		$lock = acquire_lock();

		expect( $lock )->toBeString()->not->toBe( ( time() - 1 ) . ':stale' )
			->and( $GLOBALS['wpdb']->rows[ LOCK_KEY ] )->toBe( $lock );
	}
);

it(
	'lets only one of two drains take over the same expired lock',
	function (): void {
		$GLOBALS['wpdb']->rows[ LOCK_KEY ] = ( time() - 1 ) . ':stale';
		$other                             = null;
		$GLOBALS['wpdb']->before_update    = static function () use ( &$other ): void {
			$other = acquire_lock();
		};

		$mine = acquire_lock();

		expect( $other )->toBeString()
			->and( $mine )->toBeNull()
			->and( $GLOBALS['wpdb']->rows[ LOCK_KEY ] )->toBe( $other );
	}
);

it(
	'does not release a lock another drain took over',
	function (): void {
		$GLOBALS['wpdb']->rows[ LOCK_KEY ] = ( time() - 1 ) . ':stale';
		$new                               = acquire_lock();

		release_lock( ( time() - 1 ) . ':stale' );
		expect( $GLOBALS['wpdb']->rows[ LOCK_KEY ] )->toBe( $new );

		release_lock( (string) $new );
		expect( $GLOBALS['wpdb']->rows )->toBe( [] );
	}
);
