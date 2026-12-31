<?php
/**
 * Reading wpml-config.xml files.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Compat;

use PHPUnit\Framework\TestCase;
use SiteChorus\Compat\Wpml\ConfigReader;
use SiteChorus\Content\FieldRules;
use SiteChorus\Settings\Settings;

final class WpmlConfigReaderTest extends TestCase {

	/**
	 * A fixture file's path.
	 *
	 * @param string $folder Fixture folder.
	 * @return string
	 */
	private static function fixture( string $folder ): string {
		return dirname( __DIR__, 2 ) . '/fixtures/' . $folder . '/wpml-config.xml';
	}

	/**
	 * Merge files read, with no admin text over the limit unless named.
	 *
	 * @param array<int,array<string,mixed>> $read  Files read.
	 * @param array<string,string>           $texts Current admin text values by key.
	 * @return array<string,mixed>
	 */
	private static function merged( array $read, array $texts = array() ): array {
		return ConfigReader::merge( $read, static fn ( string $key ): ?string => $texts[ $key ] ?? null );
	}

	public function test_the_garden_shop_file_declares_fields_types_blocks_and_admin_texts(): void {
		$read = ConfigReader::read_file( self::fixture( 'wpml-plugin' ) );

		$this->assertSame( 'read', $read['status'] );
		$this->assertSame( '', $read['error'] );

		$declared = $read['declaration'];
		$this->assertSame(
			array(
				'garden_shop_subtitle' => 'translate',
				'garden_shop_care'     => 'translate',
				'garden_shop_price'    => 'copy',
				'garden_shop_sku'      => 'copy',
				'garden_shop_views'    => 'ignore',
			),
			$declared['meta_keys'],
			'copy-once means copy here; WordPress\'s own keys are never taken.'
		);
		$this->assertSame( array( 'garden_range_colour' => 'copy' ), $declared['term_meta_keys'] );
		$this->assertSame( array( 'garden_product' ), $declared['post_types'], 'translate="0" adds nothing.' );
		$this->assertSame( array( 'garden_range' ), $declared['taxonomies'] );
		$this->assertSame( array( 'garden-shop/notice' => array( 'heading', 'buttonLabel' ) ), $declared['blocks'] );
		$this->assertSame(
			array( 'garden_shop_settings/banner_title', 'garden_shop_settings/emails/thank_you', 'garden_shop_settings/terms_text', 'garden_shop_footer' ),
			$declared['options']
		);
		$this->assertSame( array( 'shortcodes', 'language-switcher-settings' ), $declared['ignored'] );

		$unsupported = array_map( static fn ( array $item ): string => $item['section'] . ':' . $item['name'] . ':' . $item['reason'], $declared['unsupported'] );
		$this->assertSame(
			array(
				'custom-fields:_wp_garden_shop_cache:reserved',
				'gutenberg-blocks:garden-shop/notice/link:link',
				'admin-texts:garden_shop_labels/*:wildcard',
				'custom-term-fields:garden_range_tagline:term_field_translation',
			),
			$unsupported
		);
	}

	public function test_a_broken_file_is_named_and_skipped(): void {
		$read = ConfigReader::read_file( self::fixture( 'wpml-plugin-broken' ) );

		$this->assertNull( $read['declaration'] );
		$this->assertSame( 'broken', $read['status'] );
		$this->assertStringStartsWith( 'The file is not valid XML (line ', $read['error'] );

		$this->assertSame( 'broken', ConfigReader::parse( '<other-root/>' )['status'] );
		$this->assertSame( 'broken', ConfigReader::parse( '' )['status'] );

		$merged = self::merged(
			array(
				array(
					'file'   => 'wp-content/plugins/garden-shop-broken/wpml-config.xml',
					'plugin' => 'Garden Shop Broken Add-on',
				) + $read,
			)
		);
		$this->assertSame( 'broken', $merged['files'][0]['status'] );
		$this->assertSame( 'Garden Shop Broken Add-on', $merged['files'][0]['plugin'] );
		$this->assertSame( array(), $merged['meta_keys'] );
	}

	public function test_files_over_one_megabyte_are_not_parsed(): void {
		$xml = '<wpml-config><custom-fields><custom-field action="translate">big</custom-field></custom-fields><!--' . str_repeat( 'x', ConfigReader::MAX_BYTES ) . '--></wpml-config>';

		$read = ConfigReader::parse( $xml );
		$this->assertSame( 'too_large', $read['status'] );
		$this->assertNull( $read['declaration'] );

		$file = tempnam( sys_get_temp_dir(), 'wpml' );
		file_put_contents( $file, $xml );

		try {
			$this->assertSame( 'too_large', ConfigReader::read_file( $file )['status'] );
		} finally {
			unlink( $file );
		}
	}

	public function test_entities_are_never_read_or_expanded(): void {
		$secret = tempnam( sys_get_temp_dir(), 'secret' );
		file_put_contents( $secret, 'stolen_key' );

		try {
			$external = '<?xml version="1.0"?><!DOCTYPE wpml-config [<!ENTITY leak SYSTEM "file://' . $secret . '">]><wpml-config><custom-fields><custom-field action="translate">&leak;</custom-field></custom-fields></wpml-config>';
			$read     = ConfigReader::parse( $external );

			$this->assertSame( 'broken', $read['status'] );
			$this->assertStringContainsString( 'entities', $read['error'] );
		} finally {
			unlink( $secret );
		}

		$laughs = '<?xml version="1.0"?><!DOCTYPE wpml-config [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;&lol;&lol;">]><wpml-config><custom-fields><custom-field action="translate">&lol2;</custom-field></custom-fields></wpml-config>';
		$this->assertSame( 'broken', ConfigReader::parse( $laughs )['status'] );

		// A DTD named without entities is not loaded, and the file still reads.
		$doctype = '<?xml version="1.0"?><!DOCTYPE wpml-config SYSTEM "http://example.invalid/wpml-config.dtd"><wpml-config><custom-fields><custom-field action="copy">price</custom-field></custom-fields></wpml-config>';
		$read    = ConfigReader::parse( $doctype );
		$this->assertSame( 'read', $read['status'] );
		$this->assertSame( array( 'price' => 'copy' ), $read['declaration']['meta_keys'] );
	}

	public function test_two_files_merge_with_the_first_declaration_winning(): void {
		$theme  = ConfigReader::parse(
			'<wpml-config>
				<custom-fields><custom-field action="copy">garden_shop_subtitle</custom-field><custom-field action="translate">theme_tagline</custom-field></custom-fields>
				<custom-types><custom-type translate="1">garden_product</custom-type></custom-types>
				<gutenberg-blocks><gutenberg-block type="garden-shop/notice" translate="1"><key name="intro"/></gutenberg-block></gutenberg-blocks>
				<admin-texts><key name="theme_mods_potting-shed"><key name="footer_text"/></key></admin-texts>
			</wpml-config>'
		);
		$plugin = ConfigReader::read_file( self::fixture( 'wpml-plugin' ) );

		$merged = self::merged(
			array(
				array(
					'file'   => 'wp-content/themes/potting-shed/wpml-config.xml',
					'plugin' => 'Potting Shed Child',
				) + $theme,
				array(
					'file'   => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
					'plugin' => 'Garden Shop Extras',
				) + $plugin,
			),
			array( 'garden_shop_settings/terms_text' => str_repeat( 'Long terms. ', 100 ) )
		);

		$this->assertSame( array( 'read', 'read' ), array_column( $merged['files'], 'status' ) );
		$this->assertSame(
			array(
				'rule'   => 'copy',
				'file'   => 'wp-content/themes/potting-shed/wpml-config.xml',
				'plugin' => 'Potting Shed Child',
			),
			$merged['meta_keys']['garden_shop_subtitle'],
			'The theme read first wins.'
		);
		$this->assertSame(
			array(
				array(
					'section' => 'meta_keys',
					'name'    => 'garden_shop_subtitle',
					'file'    => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
				),
			),
			$merged['conflicts']
		);
		$this->assertSame( 'Garden Shop Extras', $merged['meta_keys']['garden_shop_price']['plugin'] );
		$this->assertSame( 'Potting Shed Child', $merged['post_types']['garden_product']['plugin'] );
		$this->assertSame( array( 'intro', 'heading', 'buttonLabel' ), $merged['blocks']['garden-shop/notice']['attributes'], 'Both files\' attributes of one block count.' );
		$this->assertArrayHasKey( 'theme_mods_potting-shed/footer_text', $merged['options'] );
		$this->assertArrayHasKey( 'garden_shop_settings/banner_title', $merged['options'] );
		$this->assertArrayNotHasKey( 'garden_shop_settings/terms_text', $merged['options'], 'A value over 1,000 characters is not a site text.' );
		$this->assertContains(
			array(
				'section' => 'admin-texts',
				'name'    => 'garden_shop_settings/terms_text',
				'reason'  => 'too_long',
				'file'    => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
			),
			$merged['unsupported']
		);
		$this->assertSame(
			array(
				array(
					'section' => 'shortcodes',
					'file'    => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
				),
				array(
					'section' => 'language-switcher-settings',
					'file'    => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
				),
			),
			$merged['ignored']
		);
	}

	public function test_a_persons_setting_wins_over_a_file_rule(): void {
		$files = array(
			'subtitle' => array(
				'rule'   => 'translate',
				'file'   => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
				'plugin' => 'Garden Shop Extras',
			),
			'price'    => array(
				'rule'   => 'copy',
				'file'   => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
				'plugin' => 'Garden Shop Extras',
			),
			'care'     => array(
				'rule'   => 'translate',
				'file'   => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
				'plugin' => 'Garden Shop Extras',
			),
		);
		$rules = new FieldRules(
			Settings::from_array(
				array(
					'copied_meta_keys'  => array( 'subtitle' ),
					'ignored_meta_keys' => array( 'care' ),
				)
			),
			$files
		);

		$this->assertSame(
			array(
				'rule'   => 'copy',
				'source' => 'person',
			),
			$rules->for_meta_key( 'subtitle' ),
			'A field the person copies is never translated because a file says so.'
		);
		$this->assertSame( 'ignore', $rules->for_meta_key( 'care' )['rule'], '"Leave alone" wins over a file\'s translate.' );
		$this->assertSame(
			array(
				'rule'   => 'copy',
				'source' => 'wpml',
				'file'   => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
				'plugin' => 'Garden Shop Extras',
			),
			$rules->for_meta_key( 'price' )
		);
		$this->assertSame(
			array(
				'rule'   => 'ignore',
				'source' => 'default',
			),
			$rules->for_meta_key( 'other' )
		);
		$this->assertSame( array(), $rules->translated_keys() );
		$this->assertSame( array( 'subtitle', 'price' ), $rules->copied_keys() );
		$this->assertSame( array( 'price' ), array_keys( $rules->from_files() ) );
	}
}
