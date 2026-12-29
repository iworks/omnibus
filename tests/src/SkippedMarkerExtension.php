<?php
/**
 * PHPUnit extension: collects skipped tests during the run and prints
 * them as a yellow "S <test> (reason)" list below the progress output,
 * instead of interleaving them with the dots.
 *
 * @since 4.0.0
 */

use PHPUnit\Event\Code\Test;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\Test\SkippedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

final class Skipped_Marker_Extension implements Extension {

	/** @var string[] Collected "S <test> (reason)" lines. */
	public static array $skipped = array();

	public function bootstrap( Configuration $configuration, Facade $facade, ParameterCollection $parameters ): void {
		$facade->registerSubscriber(
			new class() implements SkippedSubscriber {
				public function notify( Skipped $event ): void {
					$test = $event->test();
					Skipped_Marker_Extension::$skipped[] = sprintf(
						'S %s (%s)',
						$test instanceof Test ? $test->id() : 'unknown',
						$event->message()
					);
				}
			}
		);
		$facade->registerSubscriber(
			new class() implements ExecutionFinishedSubscriber {
				public function notify( ExecutionFinished $event ): void {
					if ( empty( Skipped_Marker_Extension::$skipped ) ) {
						return;
					}
					$yellow = "\033[33m";
					$reset  = "\033[0m";
					printf( "\n\n\n%sSkipped tests:%s\n", $yellow, $reset );
					foreach ( Skipped_Marker_Extension::$skipped as $line ) {
						printf( "%s%s%s\n", $yellow, $line, $reset );
					}
					Skipped_Marker_Extension::$skipped = array();
				}
			}
		);
	}
}
