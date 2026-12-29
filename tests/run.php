<?php
/**
 * Zero-dependency PHP test runner that also works alongside PHPUnit.
 * Run with: php tests/run.php
 *
 * @package Moshia
 */

declare( strict_types = 1 );

if ( ! class_exists( 'PHPUnit\\Framework\\TestCase' ) ) {
    class Moshia_Base_TestCase {
        public int $assertions = 0;

        protected function setUp(): void {}
        protected function tearDown(): void {}

        protected function assertSame( mixed $expected, mixed $actual, string $msg = '' ): void {
            $this->assertions++;
            if ( $expected !== $actual ) {
                throw new RuntimeException(
                    ( $msg !== '' ? $msg . ' — ' : '' )
                    . 'Expected ' . var_export( $expected, true )
                    . ', got ' . var_export( $actual, true )
                );
            }
        }

        protected function assertEquals( mixed $expected, mixed $actual, string $msg = '' ): void {
            $this->assertions++;
            if ( $expected != $actual ) {
                throw new RuntimeException(
                    ( $msg !== '' ? $msg . ' — ' : '' )
                    . 'Expected ' . var_export( $expected, true )
                    . ', got ' . var_export( $actual, true )
                );
            }
        }

        protected function assertTrue( bool $cond, string $msg = '' ): void {
            $this->assertSame( true, $cond, $msg );
        }

        protected function assertFalse( bool $cond, string $msg = '' ): void {
            $this->assertSame( false, $cond, $msg );
        }

        protected function assertContains( mixed $needle, array $haystack, string $msg = '' ): void {
            $this->assertions++;
            if ( ! in_array( $needle, $haystack, true ) ) {
                throw new RuntimeException(
                    ( $msg !== '' ? $msg . ' — ' : '' )
                    . 'Expected array to contain ' . var_export( $needle, true )
                );
            }
        }

        protected function assertStringContainsString( string $needle, string $haystack, string $msg = '' ): void {
            $this->assertions++;
            if ( ! str_contains( $haystack, $needle ) ) {
                throw new RuntimeException(
                    ( $msg !== '' ? $msg . ' — ' : '' )
                    . "Expected string to contain '{$needle}', got '{$haystack}'"
                );
            }
        }

        protected function assertStringNotContainsString( string $needle, string $haystack, string $msg = '' ): void {
            $this->assertions++;
            if ( str_contains( $haystack, $needle ) ) {
                throw new RuntimeException(
                    ( $msg !== '' ? $msg . ' — ' : '' )
                    . "Expected string NOT to contain '{$needle}', got '{$haystack}'"
                );
            }
        }

        protected function assertCount( int $expected, array $arr, string $msg = '' ): void {
            $this->assertSame( $expected, count( $arr ), $msg );
        }

        protected function assertEmpty( mixed $val, string $msg = '' ): void {
            $this->assertions++;
            if ( ! empty( $val ) ) {
                throw new RuntimeException(
                    ( $msg !== '' ? $msg . ' — ' : '' ) . 'Expected empty, got ' . var_export( $val, true )
                );
            }
        }

        protected function assertNotEmpty( mixed $val, string $msg = '' ): void {
            $this->assertions++;
            if ( empty( $val ) ) {
                throw new RuntimeException( ( $msg !== '' ? $msg . ' — ' : '' ) . 'Expected non-empty value' );
            }
        }
    }
} else {
    class Moshia_Base_TestCase extends \PHPUnit\Framework\TestCase {}
}

if ( realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__ ) {
    require_once __DIR__ . '/bootstrap.php';

    $files = glob( __DIR__ . '/*Test.php' ) ?: [];
    sort( $files );

    $before = get_declared_classes();
    foreach ( $files as $file ) {
        require_once $file;
    }
    $classes = array_values( array_filter(
        array_diff( get_declared_classes(), $before ),
        static fn( string $c ): bool => is_subclass_of( $c, Moshia_Base_TestCase::class )
    ) );

    $passed     = 0;
    $failed     = 0;
    $assertions = 0;

    foreach ( $classes as $class ) {
        $ref = new ReflectionClass( $class );
        foreach ( $ref->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
            if ( ! str_starts_with( $method->getName(), 'test' ) ) {
                continue;
            }
            $instance = new $class();
            try {
                $setup = $ref->getMethod( 'setUp' );
                $setup->setAccessible( true );
                $setup->invoke( $instance );

                $method->invoke( $instance );

                $teardown = $ref->getMethod( 'tearDown' );
                $teardown->setAccessible( true );
                $teardown->invoke( $instance );

                $passed++;
                $assertions += $instance->assertions;
                echo "  PASS {$class}::{$method->getName()}\n";
            } catch ( Throwable $e ) {
                $failed++;
                echo "  FAIL {$class}::{$method->getName()}: {$e->getMessage()}\n";
            }
        }
    }

    echo "\nSummary: {$passed} passed, {$failed} failed ({$assertions} assertions)\n";
    exit( $failed > 0 ? 1 : 0 );
}
