<?php
/**
 * PHPUnit extension: renders the result output in --testdox mode with
 * skipped tests in yellow (PHPUnit hardcodes cyan) and prints a
 * yellow "S <test> (reason)" list at the end of every run.
 *
 * PHPUnit preloads all of its classes before the test bootstrap, so
 * its TestDox printer cannot be subclassed or pre-declared; the
 * supported hook is replacing the result output via
 * Facade::replaceResultOutput(). The replica below covers the layouts
 * this suite produces: the testdox list, failure/error details, the
 * Time/Memory line, the summary line and the skip list.
 *
 * In the default (non-testdox) mode PHPUnit's own printer is kept and
 * only the skip list is appended.
 *
 * @since 4.0.0
 */

use PHPUnit\Event\Code\Test;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber;
use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\FailedSubscriber;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\MarkedIncomplete;
use PHPUnit\Event\Test\MarkedIncompleteSubscriber;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\Test\SkippedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Logging\TestDox\NamePrettifier;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

final class Skipped_Marker_Extension implements Extension {

	/** @var array[] Per-test outcomes, keyed by test id, in execution order. */
	public static array $tests = array();

	/** @var array[] Failure and error details: [ id, message ]. */
	public static array $issues = array();

	/** @var string[] Collected "S <test> (reason)" lines. */
	public static array $skipped = array();

	public static int $assertions = 0;

	public static int $skipped_count = 0;

	public static bool $colors  = false;
	public static bool $testdox = false;

	public function bootstrap( Configuration $configuration, Facade $facade, ParameterCollection $parameters ): void {
		self::$colors  = $configuration->colors();
		self::$testdox = $configuration->outputIsTestDox();

		if ( ! self::$testdox ) {
			// The default printer renders everything; only the skip
			// list is collected and appended below.
			$facade->registerSubscriber(
				new class() implements SkippedSubscriber {
					public function notify( Skipped $event ): void {
						Skipped_Marker_Extension::$skipped[] = sprintf(
							'S %s (%s)',
							$event->test()->id(),
							$event->message()
						);
					}
				}
			);
		} else {
			$facade->replaceResultOutput();
			$prettifier = new NamePrettifier();

			$record = static function ( Test $test, string $glyph, string $color, string $message = '' ) use ( $prettifier ): void {
				$id = $test->id();
				if ( ! isset( Skipped_Marker_Extension::$tests[ $id ] ) ) {
					// The id is "Class::method with data set ...".
					$parts    = explode( '::', $id, 2 );
					$method   = $parts[1] ?? '';
					$data_set = '';
					if ( str_contains( $method, ' with data set ' ) ) {
						[ $method, $data_set ] = explode( ' with data set ', $method, 2 );
					}
					// Honor a method-level #[TestDox] attribute.
					$title = '';
					if ( method_exists( $parts[0], $method ) ) {
						$attributes = ( new ReflectionMethod( $parts[0], $method ) )->getAttributes( PHPUnit\Framework\Attributes\TestDox::class );
						if ( ! empty( $attributes ) ) {
							$title = $attributes[0]->newInstance()->text();
						}
					}
					if ( '' === $title ) {
						$title = $prettifier->prettifyTestMethodName( $method );
					}
					Skipped_Marker_Extension::$tests[ $id ] = array(
						'class'   => $prettifier->prettifyTestClassName( $parts[0] ),
						'title'   => trim( $title . ( '' !== $data_set ? ' with data set ' . $data_set : '' ) ),
						'glyph'   => '✔',
						'color'   => '32',
						'message' => '',
					);
				}
				if ( '' !== $message ) {
					$entry           =& Skipped_Marker_Extension::$tests[ $id ];
					$entry['glyph']   = $glyph;
					$entry['color']   = $color;
					$entry['message'] = $message;
				}
			};

			$facade->registerSubscriber( new class( $record ) implements FinishedSubscriber {
				private $record;
				public function __construct( callable $record ) {
					$this->record = $record;
				}
				public function notify( Finished $event ): void {
					Skipped_Marker_Extension::$assertions += $event->numberOfAssertionsPerformed();
					( $this->record )( $event->test(), '✔', '32' );
				}
			} );
			$facade->registerSubscriber( new class( $record ) implements SkippedSubscriber {
				private $record;
				public function __construct( callable $record ) {
					$this->record = $record;
				}
				public function notify( Skipped $event ): void {
					$message = $event->message();
					( $this->record )( $event->test(), '↩', '33', $message );
					Skipped_Marker_Extension::$skipped[] = sprintf( 'S %s (%s)', $event->test()->id(), $message );
				}
			} );
			$facade->registerSubscriber( new class( $record ) implements FailedSubscriber {
				private $record;
				public function __construct( callable $record ) {
					$this->record = $record;
				}
				public function notify( Failed $event ): void {
					$message = $event->throwable()->getMessage();
					if ( $event->hasComparisonFailure() ) {
						$message .= "\n" . $event->comparisonFailure()->diff();
					}
					( $this->record )( $event->test(), '✘', '31', $message );
					Skipped_Marker_Extension::$issues[] = array( $event->test()->id(), $message );
				}
			} );
			$facade->registerSubscriber( new class( $record ) implements ErroredSubscriber {
				private $record;
				public function __construct( callable $record ) {
					$this->record = $record;
				}
				public function notify( Errored $event ): void {
					$message = $event->throwable()->getMessage();
					( $this->record )( $event->test(), '✘', '31', $message );
					Skipped_Marker_Extension::$issues[] = array( $event->test()->id(), $message );
				}
			} );
			$facade->registerSubscriber( new class( $record ) implements MarkedIncompleteSubscriber {
				private $record;
				public function __construct( callable $record ) {
					$this->record = $record;
				}
				public function notify( MarkedIncomplete $event ): void {
					( $this->record )( $event->test(), '∅', '33', $event->asString() );
				}
			} );
		}

		$facade->registerSubscriber( new Skipped_Result_Printer() );
	}

	public static function color( string $code ): string {
		return self::$colors ? "\033[" . $code . 'm' : '';
	}

	public static function reset(): string {
		return self::$colors ? "\033[0m" : '';
	}

	public static function print_skip_list(): void {
		if ( empty( self::$skipped ) ) {
			return;
		}
		self::$skipped_count = count( self::$skipped );
		printf( "\n\n%sSkipped tests:%s\n", self::color( '33' ), self::reset() );
		foreach ( self::$skipped as $line ) {
			printf( "%s%s%s\n", self::color( '33' ), $line, self::reset() );
		}
		self::$skipped = array();
	}

	public static function print_summary( ExecutionFinished $event ): void {
		$telemetry  = $event->telemetryInfo();
		$duration   = $telemetry->durationSinceStart();
		$seconds    = (int) floor( $duration->asFloat() );
		$fraction   = (int) round( ( $duration->asFloat() - $seconds ) * 1000 );
		printf(
			"\n\nTime: %02d:%02d.%03d, Memory: %.2f MB\n\n",
			(int) floor( $seconds / 60 ),
			$seconds % 60,
			$fraction,
			$telemetry->peakMemoryUsage()->bytes() / 1024 / 1024
		);
		$counts = count( self::$tests );
		$issues = count( self::$issues );
		if ( 0 === $issues ) {
			$summary = self::$skipped_count > 0 ? 'OK, but some tests were skipped!' : sprintf( 'OK (%d tests, %d assertions)', $counts, self::$assertions );
			$code    = '30;42';
		} else {
			$summary = 'FAILURES!';
			$code    = '37;41';
		}
		printf( "%s%s%s\n", self::color( $code ), $summary, self::reset() );
		printf( "%sTests: %d%s", self::color( $code ), $counts, self::reset() );
		printf( "%s, Assertions: %d%s", self::color( $code ), self::$assertions, self::reset() );
		if ( self::$skipped_count > 0 ) {
			printf( "%s, Skipped: %d%s", self::color( $code ), self::$skipped_count, self::reset() );
		}
		if ( $issues > 0 ) {
			printf( "%s, Failures: %d%s", self::color( $code ), $issues, self::reset() );
		}
		printf( "%s.%s\n", self::color( $code ), self::reset() );
	}
}

final class Skipped_Result_Printer implements ExecutionFinishedSubscriber {

	public function notify( ExecutionFinished $event ): void {
		if ( ! Skipped_Marker_Extension::$testdox ) {
			Skipped_Marker_Extension::print_skip_list();
			return;
		}
		// The testdox list.
		$last_class = '';
		foreach ( Skipped_Marker_Extension::$tests as $test ) {
			if ( $test['class'] !== $last_class ) {
				printf( "\n%s%s%s\n", Skipped_Marker_Extension::color( '4' ), $test['class'], Skipped_Marker_Extension::reset() );
				$last_class = $test['class'];
			}
			printf(
				"%s %s %s%s\n",
				Skipped_Marker_Extension::color( $test['color'] ),
				$test['glyph'],
				Skipped_Marker_Extension::reset(),
				$test['title']
			);
		}
		// Failure and error details.
		$number = 0;
		foreach ( Skipped_Marker_Extension::$issues as $issue ) {
			printf( "\n%d) %s\n%s\n", ++$number, $issue[0], $issue[1] );
		}
		Skipped_Marker_Extension::print_skip_list();
		Skipped_Marker_Extension::print_summary( $event );
	}
}
