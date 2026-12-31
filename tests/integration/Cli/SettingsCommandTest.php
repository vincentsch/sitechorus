<?php
/**
 * `wp sitechorus settings`: which types are translated, and what a
 * translation of WooCommerce's products does not get.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use ReflectionProperty;
use SiteChorus\Cli\Output;
use SiteChorus\Cli\SettingsCommand;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\WooCommerceProducts;
use WP_CLI;
use WP_CLI\ExitException;

final class SettingsCommandTest extends EditionsTestCase {

	use WooCommerceProducts;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function tear_down(): void {
		self::unregister_woocommerce_products();

		parent::tear_down();
	}

	/**
	 * Run a command and read its JSON and exit code.
	 *
	 * @param callable $command The command.
	 * @return array{0:array<string,mixed>,1:int}
	 */
	private function answer( callable $command ): array {
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, true );
		$code = 0;
		ob_start();

		try {
			$command();
		} catch ( ExitException $exit ) {
			$code = $exit->getCode();
		} finally {
			$output = (string) ob_get_clean();
		}

		$data = json_decode( $output, true );
		$this->assertIsArray( $data, $output );

		return array( $data, $code );
	}

	/**
	 * Run `settings set`.
	 *
	 * @param array<string,string|bool> $options Options.
	 * @return array{0:array<string,mixed>,1:int}
	 */
	private function set( array $options ): array {
		return $this->answer( static fn () => ( new SettingsCommand() )->set( array(), $options ) );
	}

	public function test_get_shows_what_a_translated_product_does_not_get(): void {
		self::register_woocommerce_products();
		list( $data, $code ) = $this->answer( static fn () => ( new SettingsCommand() )->get( array( 'type_notes' ), array() ) );

		$this->assertSame( 0, $code );
		$this->assertSame( array( 'product' => self::PRODUCT_NOTE ), $data['type_notes']['post_types'] );
		$this->assertSame( self::PRODUCT_TERM_NOTE, $data['type_notes']['taxonomies']['product_cat'] );
	}

	public function test_set_turns_products_on_and_says_what_a_translation_does_not_get(): void {
		self::register_woocommerce_products();

		list( $dry, $code ) = $this->set(
			array(
				'translatable-post-types' => 'post,page,product',
				'dry-run'                 => true,
			)
		);
		$this->assertSame( 0, $code );
		$this->assertSame( array( 'Would change which content is translated.', self::PRODUCT_NOTE ), $dry['summary'] );
		$this->assertNull( ( new SettingsStore() )->get()->translatable_post_types, 'A dry run changes nothing.' );

		list( $changed, $code ) = $this->set(
			array(
				'translatable-post-types' => 'post, page, product',
				'translatable-taxonomies' => 'category,post_tag,product_cat',
			)
		);
		$this->assertSame( 0, $code );
		$this->assertSame( array( 'Changed which content, categories and tags are translated.', self::PRODUCT_NOTE, self::PRODUCT_TERM_NOTE ), $changed['summary'] );
		$this->assertSame( array( 'post', 'page', 'product' ), ( new SettingsStore() )->get()->translatable_post_types );
		$this->assertSame( array( 'category', 'post_tag', 'product_cat' ), ( new SettingsStore() )->get()->translatable_taxonomies );

		list( $default, $code ) = $this->set(
			array(
				'translatable-post-types' => 'default',
				'translatable-taxonomies' => 'default',
			)
		);
		$this->assertSame( 0, $code );
		$this->assertSame( array( 'Changed which content, categories and tags are translated.' ), $default['summary'] );
		$this->assertNull( ( new SettingsStore() )->get()->translatable_post_types );
		$this->assertNull( ( new SettingsStore() )->get()->translatable_taxonomies );
	}

	public function test_set_refuses_an_empty_name(): void {
		list( $data, $code ) = $this->set( array( 'translatable-post-types' => 'post,,page' ) );

		$this->assertSame( Output::EXIT_REFUSED, $code );
		$this->assertSame( 'sitechorus_invalid_setting', $data['error']['code'] );
		$this->assertNull( ( new SettingsStore() )->get()->translatable_post_types );
	}
}
