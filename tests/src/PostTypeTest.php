<?php

use PHPUnit\Framework\TestCase;

/**
 * Concrete subclass for the abstract post-type base class.
 *
 * @since 4.0.0
 */
class Testable_Post_Type extends iWorks_Omnibus_Post_Type {
	public function register() {
		// not under test here
	}
	public function update_meta( $post_id, $key, $value ) {
		$this->update_or_delete_single_post_meta( $post_id, $key, $value );
	}
}

/**
 * Tests for the v3 post-type price log base class: the shared
 * update-or-delete meta helper and the post type registration.
 *
 * @since 4.0.0
 */
class PostTypeTest extends TestCase {

	private $wpdb;

	protected function setUp(): void {
		$this->wpdb       = new SpyWpdb();
		$GLOBALS['wpdb']  = $this->wpdb;
		$GLOBALS['__test_meta'] = array();
	}

	/**
	 * A concrete subclass exposing the protected constructor and the
	 * protected helper. The constructor is protected, so the instance
	 * is built via reflection.
	 *
	 * @since 4.0.0
	 */
	private function make_post_type() {
		$ref  = new ReflectionClass( Testable_Post_Type::class );
		$obj  = $ref->newInstanceWithoutConstructor();
		$ctor = $ref->getConstructor();
		$ctor->invoke( $obj );
		return $obj;
	}

	/**
	 * An empty meta value deletes the meta field.
	 *
	 * @since 4.0.0
	 */
	public function test_empty_value_deletes_meta(): void {
		$this->make_post_type()->update_meta( 5515, 'price_sale', '' );
		$this->assertSame( 'delete_post_meta', $GLOBALS['__test_meta'][0][3] ?? '', 'delete_post_meta is called for an empty value' );
		$this->assertSame( 5515, $GLOBALS['__test_meta'][0][0] ?? '' );
		$this->assertSame( 'price_sale', $GLOBALS['__test_meta'][0][1] ?? '' );
	}

	/**
	 * A "0" price is an empty value: the meta is deleted, not updated.
	 *
	 * @since 4.0.0
	 */
	public function test_zero_is_empty(): void {
		$this->make_post_type()->update_meta( 5515, 'price_sale', '0' );
		$this->assertSame( 'delete_post_meta', $GLOBALS['__test_meta'][0][3] ?? '' );
	}

	/**
	 * A real value updates the meta field.
	 *
	 * @since 4.0.0
	 */
	public function test_real_value_updates_meta(): void {
		$this->make_post_type()->update_meta( 5515, 'price_sale', 99.99 );
		$this->assertSame( 'update_post_meta', $GLOBALS['__test_meta'][0][3] ?? '', 'update_post_meta is called for a real value' );
		$this->assertSame( 99.99, $GLOBALS['__test_meta'][0][2] ?? '' );
	}

	/**
	 * The base class hooks register() on init.
	 *
	 * @since 4.0.0
	 */
	public function test_constructor_hooks_register_on_init(): void {
		$GLOBALS['__test_actions'] = array();
		$this->make_post_type();
		$this->assertContains(
			array( 'init', array( 'register' ) ),
			$GLOBALS['__test_actions'],
			'register() is hooked on init'
		);
	}
}
