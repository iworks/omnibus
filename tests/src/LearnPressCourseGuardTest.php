<?php
/**
 * Port of issue #36/#34 (main-branch commit afbfd99) to the v4
 * LearnPress integration: learn_press_get_course() can return a truthy
 * non-object (bool false) when the post is not a course or the plugin
 * data is inconsistent; calling has_sale_price()/get_id() on it fatals
 * with "Call to a member function on bool".
 *
 * The v4 class had three unguarded call sites; all three are covered
 * here: an invalid course must never fatal and must fall back to the
 * original price/configuration.
 *
 * Runs in a separate process with OMNIBUS_TEST_VARIANT=v4; the fake
 * LP_Course in the bootstrap satisfies the is_a() guard.
 */

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class LearnPressCourseGuardTest extends TestCase {

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-integration-learnpress.php';
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	private $original_wpdb = null;

	protected function setUp(): void {
		$this->original_wpdb           = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']               = new SpyWpdb();
		$GLOBALS['__test_filters']     = array();
		$GLOBALS['__test_options']     = array();
		$GLOBALS['__test_lp_course']   = array();
		update_option( 'learn_press__iwo_price_lowest_lp_on_sale', 'yes' );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	private function integration(): object {
		return new class() extends iworks_omnibus_integration_learnpress {
			public function should_it_show_up_public( $post_id ) {
				return $this->should_it_show_up( $post_id );
			}
		};
	}

	private function setCourse( $post_id, $course ): void {
		if ( null === $course ) {
			unset( $GLOBALS['__test_lp_course'][ (int) $post_id ] );
			return;
		}
		$GLOBALS['__test_lp_course'][ (int) $post_id ] = $course;
	}

	#[RunInSeparateProcess]
	public function test_missing_course_does_not_fatal_in_should_it_show_up(): void {
		// No course registered at all: learn_press_get_course() returns false.
		$this->integration()->should_it_show_up_public( 5 );
		$this->addToAssertionCount( 1 ); // reaching this line means no fatal
	}

	#[RunInSeparateProcess]
	public function test_false_course_does_not_fatal_in_price_html_filter(): void {
		$out = $this->integration()->filter_learn_press_course_price_html( '<span>99.00</span>', true, 5 );
		$this->assertSame( '<span>99.00</span>', $out, 'an invalid course must return the original price HTML untouched' );
		$this->assertCount( 0, $GLOBALS['wpdb']->queries ?? array(), 'no price lookup may run for an invalid course' );
	}

	#[RunInSeparateProcess]
	public function test_invalid_course_admin_configuration_is_untouched(): void {
		$GLOBALS['__test_post_id'] = 5;
		$configuration             = array( 'existing' => 'value' );
		$this->assertSame(
			$configuration,
			$this->integration()->filter_learnpress_admin_show_omnibus( $configuration ),
			'an invalid course must leave the admin configuration untouched'
		);
	}

	#[RunInSeparateProcess]
	public function test_valid_course_still_renders_message(): void {
		$GLOBALS['wpdb']->next_row = array( 'price_sale' => '79.00' );
		$this->setCourse( 5, new FakeLPCourse( 5, '99.00', '120.00' ) );
		$GLOBALS['__test_cond'] = array(
			'is_single'              => true,
			'is_main_query'          => true,
			'learn_press_is_course'  => true,
		);
		$out = $this->integration()->filter_learn_press_course_price_html( '<span>99.00</span>', true, 5 );
		$this->assertStringContainsString( 'iworks-omnibus', (string) $out, 'a valid course on sale must still get the message' );
	}

	#[RunInSeparateProcess]
	public function test_zero_post_id_does_not_fatal(): void {
		$this->integration()->should_it_show_up_public( 0 );
		$this->addToAssertionCount( 1 );
	}
}
