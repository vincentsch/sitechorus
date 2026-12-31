<?php
/**
 * The WPML layer stays out of the way while WPML runs, or when turned off.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Compat;

use ReflectionProperty;
use SiteChorus\Compat\Wpml\ConfigReader;
use SiteChorus\Compat\Wpml\FileRules;
use SiteChorus\Compat\Wpml\Layer;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\EditionsTestCase;

/**
 * Runs in processes of their own: WPML's version constant would stay
 * defined for every later test, and the layer loads once per request.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class WpmlLayerOffTest extends EditionsTestCase {

	/**
	 * The processes reuse the site the suite installed. A fresh install in
	 * each process would reset the database's IDs under the tests that run
	 * after this class, whose request memos still know the old ones.
	 */
	public static function set_up_before_class(): void {
		putenv( 'WP_TESTS_SKIP_INSTALL=1' );

		parent::set_up_before_class();
	}

	public static function tear_down_after_class(): void {
		putenv( 'WP_TESTS_SKIP_INSTALL' );

		parent::tear_down_after_class();
	}

	/**
	 * Undo the layer's loading in this process, as a request before
	 * `plugins_loaded` would be.
	 */
	private static function unload(): void {
		foreach ( Layer::hooks() as $hook ) {
			remove_all_filters( $hook );
		}

		( new ReflectionProperty( Layer::class, 'loaded' ) )->setValue( null, false );
	}

	public function test_nothing_is_registered_or_read_while_wpml_is_active(): void {
		FileRules::save(
			ConfigReader::merge(
				array(
					array(
						'file'   => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
						'plugin' => 'Garden Shop Extras',
					) + ConfigReader::read_file( dirname( __DIR__, 2 ) . '/fixtures/wpml-plugin/wpml-config.xml' ),
				),
				static fn (): ?string => null
			)
		);
		$this->assertNotSame( array(), FileRules::meta_keys() );

		self::unload();
		// A stub of WPML, as WPML defines it when it loads.
		define( 'ICL_SITEPRESS_VERSION', '4.7.0' );
		Layer::load();

		$this->assertFalse( Layer::is_active() );

		foreach ( Layer::hooks() as $hook ) {
			$this->assertFalse( has_filter( $hook ), $hook );
		}

		$this->assertSame( array(), FileRules::meta_keys(), 'File rules are inert while WPML runs.' );
		$this->assertSame( array(), FileRules::post_types() );
		$this->assertSame( array( 'unchanged' ), FileRules::block_attributes( array( 'unchanged' ), 'garden-shop/notice' ) );
		$this->assertSame( ConfigReader::empty_result(), FileRules::refresh( Actor::system() ) );
		$this->assertNotFalse( get_option( FileRules::OPTION ), 'WPML\'s presence changes nothing stored.' );
	}

	public function test_the_filter_turns_the_hooks_off(): void {
		self::unload();
		add_filter( Layer::FILTER, '__return_false' );
		Layer::load();

		$this->assertFalse( Layer::is_active() );
		$this->assertFalse( has_filter( 'wpml_object_id' ) );
		$this->assertFalse( has_filter( 'wpml_current_language' ) );
		$this->assertNull( apply_filters( 'wpml_current_language', null ) );

		remove_filter( Layer::FILTER, '__return_false' );
		Layer::load();
		$this->assertTrue( Layer::is_active() );
		$this->assertSame( 'en', apply_filters( 'wpml_current_language', null ) );
	}
}
