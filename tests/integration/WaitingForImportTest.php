<?php
/**
 * Next to an active Polylang that has data no import took over, SiteChorus
 * registers nothing that changes what visitors receive or the editing
 * screens.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use Closure;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use SiteChorus\Abilities\AbilityHooks;
use SiteChorus\Editor\ClassicBox;
use SiteChorus\Admin\Menu;
use SiteChorus\Api\RestApi;
use SiteChorus\Editor\EditorAssets;
use SiteChorus\Import\Polylang\ImportRunner;
use SiteChorus\Plugin;
use SiteChorus\Routing\RequestLocale;
use WP_UnitTestCase;

/**
 * Runs in processes of their own: the test takes every SiteChorus hook
 * away and registers the modules again, as a request that boots while
 * SiteChorus waits for the import would.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class WaitingForImportTest extends WP_UnitTestCase {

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
	 * The class a SiteChorus callback belongs to, or null for other code.
	 *
	 * @param mixed $callback Callback.
	 * @return string|null
	 */
	private static function owner( mixed $callback ): ?string {
		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && is_string( $callback[1] ) && method_exists( $callback[0], $callback[1] ) ) {
			$class = ( new ReflectionMethod( $callback[0], $callback[1] ) )->getDeclaringClass()->getName();

			return str_starts_with( $class, 'SiteChorus\\' ) ? $class : null;
		}

		if ( $callback instanceof Closure ) {
			$scope = ( new ReflectionFunction( $callback ) )->getClosureScopeClass();

			return null !== $scope && str_starts_with( $scope->getName(), 'SiteChorus\\' ) && ! str_starts_with( $scope->getName(), 'SiteChorus\\Tests\\' ) ? $scope->getName() : null;
		}

		return null;
	}

	/**
	 * Every SiteChorus callback now registered: hook => owning classes.
	 *
	 * @return array<string,list<string>>
	 */
	private static function registered(): array {
		global $wp_filter;

		$found = array();

		foreach ( $wp_filter as $hook => $wp_hook ) {
			foreach ( $wp_hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$owner = self::owner( $callback['function'] );

					if ( null !== $owner ) {
						$found[ (string) $hook ][] = $owner;
					}
				}
			}
		}

		return $found;
	}

	/**
	 * Take every SiteChorus callback away, as before the plugin booted.
	 */
	private static function unregister(): void {
		global $wp_filter;

		foreach ( $wp_filter as $hook => $wp_hook ) {
			foreach ( $wp_hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( null !== self::owner( $callback['function'] ) ) {
						$wp_hook->remove_filter( (string) $hook, $callback['function'], (int) $priority );
					}
				}
			}
		}
	}

	/**
	 * The modules that change what visitors receive.
	 *
	 * @return list<string>
	 */
	private static function visitor_modules(): array {
		$modules = ( new ReflectionClass( Plugin::class ) )->getConstant( 'MODULES' );
		$groups  = is_array( $modules ) ? $modules : array();

		return array_values( array_map( 'strval', array_keys( array_filter( $groups, static fn ( mixed $group ): bool => 'visitors' === $group ) ) ) );
	}

	public function test_while_waiting_nothing_visitors_receive_is_registered(): void {
		self::unregister();
		Plugin::register_modules( true );

		$registered = self::registered();
		$owners     = array_unique( array_merge( ...array_values( $registered ) ) );

		$this->assertSame( array(), array_values( array_intersect( $owners, self::visitor_modules() ) ), 'No visitor module registers a hook.' );

		foreach ( array( 'determine_locale', 'locale', 'option_rewrite_rules', 'posts_clauses', 'language_attributes', 'wp_head', 'request', 'wp_unique_post_slug', 'wp_enqueue_scripts', 'render_block_data', 'admin_bar_menu', 'get_terms_args' ) as $hook ) {
			$this->assertArrayNotHasKey( $hook, $registered, "Nothing on {$hook}." );
		}

		// What keeps working: the API and the abilities that run it, the import's background runner and WP-CLI.
		$this->assertContains( RestApi::class, $registered['rest_api_init'] ?? array() );
		$this->assertContains( AbilityHooks::class, $registered['wp_abilities_api_init'] ?? array() );
		$this->assertContains( ImportRunner::class, $registered[ ImportRunner::HOOK ] ?? array() );
	}

	public function test_without_waiting_every_module_is_registered(): void {
		self::unregister();
		Plugin::register_modules( false );

		$registered = self::registered();

		$this->assertContains( RequestLocale::class, $registered['determine_locale'] ?? array() );
		$this->assertContains( RequestLocale::class, $registered['locale'] ?? array() );
		$this->assertNotSame( array(), array_values( array_intersect( array_unique( array_merge( ...array_values( $registered ) ) ), self::visitor_modules() ) ) );
	}

	public function test_while_waiting_the_admin_keeps_the_menu_and_leaves_the_editing_screens_to_polylang(): void {
		set_current_screen( 'dashboard' );
		self::unregister();
		Plugin::register_modules( true );

		$registered = self::registered();
		$owners     = array_unique( array_merge( ...array_values( $registered ) ) );

		$this->assertContains( Menu::class, $owners, 'The SiteChorus menu with the import stays.' );
		$this->assertNotContains( EditorAssets::class, $owners, 'No editor panel.' );
		$this->assertNotContains( ClassicBox::class, $owners, 'No classic editor box.' );
		$this->assertArrayNotHasKey( 'enqueue_block_editor_assets', $registered );
		$this->assertArrayNotHasKey( 'add_meta_boxes', $registered );

		Plugin::register_modules( false );
		$this->assertContains( ClassicBox::class, array_unique( array_merge( ...array_values( self::registered() ) ) ) );
	}
}
