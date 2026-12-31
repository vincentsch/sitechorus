<?php
/**
 * The export of everything SiteChorus knows.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Export;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\Equivalents;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Export\ExportReader;
use SiteChorus\Export\Exporter;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Support\ErrorKind;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\ExportTestCase;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\OpenApiContract;

final class ExporterTest extends ExportTestCase {

	private const TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';

	/**
	 * A member of a group, as the export writes it.
	 *
	 * @param string      $name    Name in `$ids`.
	 * @param string      $edition Edition.
	 * @param string      $role    Role.
	 * @param string|null $path    Path.
	 * @param string      $status  Post status.
	 * @return array<string,mixed>
	 */
	private function post_member( string $name, string $edition, string $role, ?string $path, string $status = 'publish' ): array {
		return array(
			'kind'    => 'post',
			'id'      => $this->ids[ $name ],
			'edition' => $edition,
			'role'    => $role,
		) + $this->found_page( $name, $path, $status );
	}

	/**
	 * What finds a page on another site, as the export writes it.
	 *
	 * @param string      $name   Name in `$ids`.
	 * @param string|null $path   Path.
	 * @param string      $status Post status.
	 * @return array{type:string,guid:string,path:string|null,status:string}
	 */
	private function found_page( string $name, ?string $path, string $status = 'publish' ): array {
		return array(
			'type'   => 'page',
			'guid'   => html_entity_decode( get_the_guid( $this->ids[ $name ] ) ),
			'path'   => $path,
			'status' => $status,
		);
	}

	/**
	 * The equivalents of the built site, as the export writes them: the
	 * shop and its German equivalent, each naming the other.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function shop_equivalents(): array {
		return array(
			array(
				'kind' => 'post',
				'id'   => $this->ids['shop'],
			) + $this->found_page( 'shop', 'shop' ) + array(
				'equivalents' => array( 'de' => array( 'id' => $this->ids['shop_de'] ) + $this->found_page( 'shop_de', 'laden' ) ),
			),
			array(
				'kind' => 'post',
				'id'   => $this->ids['shop_de'],
			) + $this->found_page( 'shop_de', 'laden' ) + array(
				'equivalents' => array( 'en' => array( 'id' => $this->ids['shop'] ) + $this->found_page( 'shop', 'shop' ) ),
			),
		);
	}

	/**
	 * A menu or menu version, as the export writes it.
	 *
	 * @param int $id Menu term ID.
	 * @return array{id:int,slug:string,name:string}
	 */
	private static function menu( int $id ): array {
		$menu = get_term( $id, 'nav_menu' );

		return array(
			'id'   => $id,
			'slug' => $menu->slug,
			'name' => $menu->name,
		);
	}

	/**
	 * A category in a group, as the export writes it.
	 *
	 * @param string $name    Name in `$ids`.
	 * @param string $edition Edition.
	 * @param string $role    Role.
	 * @param string $path    Path.
	 * @return array<string,mixed>
	 */
	private function term_member( string $name, string $edition, string $role, string $path ): array {
		return array(
			'kind'    => 'term',
			'id'      => $this->ids[ $name ],
			'edition' => $edition,
			'role'    => $role,
			'type'    => 'category',
			'guid'    => null,
			'path'    => $path,
			'status'  => null,
		);
	}

	/**
	 * Where a member came from, as the export writes it.
	 *
	 * @param string $kind   `post` or `term`.
	 * @param string $name   Name in `$ids`.
	 * @param string $source Name of its source.
	 * @param string $origin Origin.
	 * @return array<string,mixed>
	 */
	private function came_from( string $kind, string $name, string $source, string $origin = 'human' ): array {
		return array(
			'kind'      => $kind,
			'id'        => $this->ids[ $name ],
			'source_id' => $this->ids[ $source ],
			'origin'    => $origin,
		);
	}

	/**
	 * An image's entry without its texts and versions.
	 *
	 * @param string $name Name in `$ids`.
	 * @return array{id:int,guid:string,file:string}
	 */
	private function image( string $name ): array {
		return array(
			'id'   => $this->ids[ $name ],
			'guid' => get_the_guid( $this->ids[ $name ] ),
			'file' => '2026/11/' . str_replace( '_', '-', $name ) . '.png',
		);
	}

	public function test_it_holds_every_section_with_its_fields_and_nothing_else(): void {
		$this->build_site();
		$export = $this->export();

		$this->check_languages( $export );
		$this->check_groups( $export );
		$this->check_choices_menus_and_images( $export );
		$this->check_texts( $export );
		$this->check_settings( $export['settings'] );
		$this->check_fields_of_the_sitechorus_tool( $export );
	}

	/**
	 * The head, and the languages: hidden ones too, without who turned
	 * their automatic translation on.
	 *
	 * @param array<string,mixed> $export Export.
	 */
	private function check_languages( array $export ): void {
		$this->assertSame(
			array( 'format', 'exported_at', 'site', 'plugin_version', 'editions', 'groups', 'provenance', 'left_untranslated', 'not_in_market', 'market_only', 'equivalents', 'menus', 'media', 'strings', 'site_texts', 'settings' ),
			array_keys( $export )
		);
		$this->assertSame( 'sitechorus.export.v1', $export['format'] );
		$this->assertMatchesRegularExpression( self::TIME, $export['exported_at'] );
		$this->assertSame( home_url( '/' ), $export['site'] );
		$this->assertSame( SITECHORUS_VERSION, $export['plugin_version'] );

		$left = $export['editions'][1]['previous_addresses'][0]['until'] ?? '';
		$this->assertMatchesRegularExpression( self::TIME, $left );
		$this->assertSame(
			array(
				array(
					'id'                 => 'en',
					'main'               => true,
					'language'           => 'en',
					'locale'             => 'en_US',
					'fallback_locale'    => null,
					'name'               => 'English',
					'native_name'        => 'English',
					'direction'          => 'ltr',
					'address'            => array( 'mode' => 'root' ),
					'fallback_edition'   => null,
					'state'              => 'live',
					'flag'               => null,
					'market'             => null,
					'content_policy'     => 'hide',
					'update_rule'        => 'publish',
					'order'              => 0,
					'previous_addresses' => array(),
				),
				array(
					'id'                 => 'de',
					'main'               => false,
					'language'           => 'de',
					'locale'             => 'de_DE',
					'fallback_locale'    => null,
					'name'               => 'German',
					'native_name'        => 'Deutsch',
					'direction'          => 'ltr',
					'address'            => array(
						'mode'   => 'prefix',
						'prefix' => 'de',
					),
					'fallback_edition'   => null,
					'state'              => 'live',
					'flag'               => 'de',
					'market'             => null,
					'content_policy'     => 'hide',
					'update_rule'        => 'publish',
					'order'              => 1,
					'previous_addresses' => array(
						array(
							'mode'   => 'prefix',
							'prefix' => 'deutsch',
							'until'  => $left,
						),
					),
				),
				array(
					'id'                 => 'fr',
					'main'               => false,
					'language'           => 'fr',
					'locale'             => 'fr_FR',
					'fallback_locale'    => 'fr_CA',
					'name'               => 'French',
					'native_name'        => 'Français',
					'direction'          => 'ltr',
					'address'            => array(
						'mode'   => 'prefix',
						'prefix' => 'fr',
					),
					'fallback_edition'   => 'de',
					'state'              => 'hidden',
					'flag'               => 'fr',
					'market'             => null,
					'content_policy'     => 'fallback',
					'update_rule'        => 'draft',
					'order'              => 2,
					'previous_addresses' => array(),
				),
			),
			$export['editions']
		);
	}

	/**
	 * The groups with what finds each member again, and where it came from.
	 *
	 * @param array<string,mixed> $export Export.
	 */
	private function check_groups( array $export ): void {
		$this->assertSame(
			array(
				array(
					$this->post_member( 'about', 'en', 'original', 'about-us' ),
					$this->post_member( 'about_de', 'de', 'translation', 'ueber-uns' ),
					$this->post_member( 'about_fr', 'fr', 'adaptation', 'a-propos' ),
				),
				array(
					$this->post_member( 'team', 'en', 'original', 'about-us/team' ),
					$this->post_member( 'team_de', 'de', 'translation', 'ueber-uns/mannschaft', 'trash' ),
				),
				array(
					$this->post_member( 'jobs', 'en', 'original', 'jobs' ),
					$this->post_member( 'jobs_de', 'de', 'translation', null, 'draft' ),
				),
				array(
					$this->term_member( 'news', 'en', 'original', 'news' ),
					$this->term_member( 'news_de', 'de', 'translation', 'nachrichten' ),
				),
				array(
					$this->term_member( 'garden', 'en', 'original', 'news/garden' ),
					$this->term_member( 'garden_de', 'de', 'translation', 'nachrichten/garten' ),
				),
			),
			array_column( $export['groups'], 'members' )
		);

		$ids = array_column( $export['groups'], 'id' );
		$this->assertSame( array( array( 'id', 'members' ) ), array_values( array_unique( array_map( 'array_keys', $export['groups'] ), SORT_REGULAR ) ) );
		$this->assertSame( get_post_meta( $this->ids['about'], GroupMeta::GROUP, true ), $ids[0] );
		$this->assertSame( get_term_meta( $this->ids['garden_de'], GroupMeta::GROUP, true ), $ids[4] );

		$this->assertSame(
			array(
				$this->came_from( 'post', 'about_de', 'about', 'machine:wordpress-ai' ),
				$this->came_from( 'post', 'about_fr', 'about', 'machine:deepl' ),
				$this->came_from( 'post', 'team_de', 'team' ),
				$this->came_from( 'post', 'jobs_de', 'jobs' ),
				$this->came_from( 'term', 'news_de', 'news' ),
				$this->came_from( 'term', 'garden_de', 'garden' ),
			),
			$export['provenance'],
			'An origin from before the prefix existed comes out in today\'s form.'
		);
	}

	/**
	 * What stays untranslated, equivalents, menu versions and images.
	 *
	 * @param array<string,mixed> $export Export.
	 */
	private function check_choices_menus_and_images( array $export ): void {
		$this->assertSame(
			array(
				array(
					'kind' => 'post',
					'id'   => $this->ids['imprint'],
				) + $this->found_page( 'imprint', 'imprint' ) + array( 'editions' => array( 'de', 'fr' ) ),
				array(
					'kind'     => 'term',
					'id'       => $this->ids['leeds'],
					'type'     => 'post_tag',
					'guid'     => null,
					'path'     => 'leeds',
					'status'   => null,
					'editions' => array( 'de' ),
				),
			),
			$export['left_untranslated']
		);
		$this->assertSame( $this->shop_equivalents(), $export['equivalents'], 'A pair set through SiteChorus names each other.' );
		$this->assertSame(
			array(
				self::menu( $this->ids['menu'] ) + array( 'versions' => array( 'de' => self::menu( $this->ids['menu_de'] ) ) ),
			),
			$export['menus']
		);
		$this->assertSame( array( 'main', 'Main (Deutsch)' ), array( $export['menus'][0]['slug'], $export['menus'][0]['versions']['de']['name'] ) );
		$this->assertSame(
			array(
				$this->image( 'garden_photo' ) + array(
					'texts'    => array(
						'de' => array(
							'alt'     => 'Unser Garten',
							'caption' => 'Im <em>Juni</em>',
						),
						'fr' => array( 'alt' => 'Notre jardin' ),
					),
					'versions' => array(),
				),
				$this->image( 'poster' ) + array(
					'texts'    => array( 'de' => array( 'title' => 'Plakat' ) ),
					'versions' => array( 'de' => $this->image( 'poster_de' ) ),
				),
				$this->image( 'map' ) + array(
					'texts'    => array(),
					'versions' => array( 'de' => $this->image( 'map_de' ) ),
				),
			),
			$export['media']
		);
	}

	/**
	 * The theme's texts, without the one nobody translated, and the site's.
	 *
	 * @param array<string,mixed> $export Export.
	 */
	private function check_texts( array $export ): void {
		$text = static fn ( ?string $context, string $original, ?string $plural, array $translations ): array => array(
			'domain'       => 'birkenhof',
			'context'      => $context,
			'original'     => $original,
			'plural'       => $plural,
			'source_kind'  => 'theme',
			'source_slug'  => 'birkenhof',
			'translations' => $translations,
		);

		$this->assertSame(
			array(
				$text(
					null,
					'%s tree',
					'%s trees',
					array(
						'de' => array(
							'text'       => array( '%s Baum', '%s Bäume' ),
							'origin'     => 'person',
							'updated_at' => '2026-12-04T10:00:00Z',
						),
					)
				),
				$text(
					null,
					'Read more',
					null,
					array(
						'de' => array(
							'text'       => 'Weiterlesen',
							'origin'     => 'person',
							'updated_at' => '2026-12-01T10:00:00Z',
						),
						'fr' => array(
							'text'       => 'Lire la suite',
							'origin'     => 'run',
							'updated_at' => '2026-12-02T10:00:00Z',
						),
					)
				),
				$text(
					'button',
					'Read more',
					null,
					array(
						'de' => array(
							'text'       => 'Mehr',
							'origin'     => 'import',
							'updated_at' => '2026-12-03T10:00:00Z',
						),
					)
				),
			),
			$export['strings']
		);
		$this->assertSame(
			array(
				'de' => array(
					'blogdescription' => 'Gärten für jede Jahreszeit',
					'blogname'        => 'Birkengarten',
				),
			),
			$export['site_texts']
		);
	}

	/**
	 * The settings, without those of the translation sources.
	 *
	 * @param array<string,mixed> $settings Section.
	 */
	private function check_settings( array $settings ): void {
		// Every role of the site, with the rights it has.
		$roles = $settings['roles'];
		unset( $settings['roles'] );
		$this->assertSame(
			array(
				'translate' => true,
				'manage'    => true,
			),
			$roles['administrator']
		);
		$this->assertSame(
			array(
				'translate' => true,
				'manage'    => false,
			),
			$roles['author']
		);

		$this->assertSame(
			array(
				'translatable_post_types'            => array( 'page', 'post' ),
				'translatable_taxonomies'            => array( 'category', 'post_tag' ),
				'untranslated_post_types'            => array( 'post' ),
				'untranslated_taxonomies'            => array( 'post_tag' ),
				'translatable_meta_keys'             => array( 'subtitle' ),
				'copied_meta_keys'                   => array( 'layout' ),
				'ignored_meta_keys'                  => array( 'internal_note' ),
				'glossary'                           => array(
					array(
						'term'         => 'raised bed',
						'translations' => array(
							'de' => 'Hochbeet',
							'fr' => 'potager surélevé',
						),
						'note'         => 'Always this word.',
					),
				),
				'translation_notes'                  => array(
					'de' => array(
						'form_of_address' => 'formal',
						'instructions'    => 'Short sentences.',
						'readers'         => 'Austria',
						'measurements'    => 'as_written',
						'local_facts'     => 'keep',
					),
					'fr' => array(
						'form_of_address' => 'informal',
						'instructions'    => '',
						'measurements'    => 'original_first',
						'local_facts'     => 'explain',
					),
				),
				'bases'                              => array(
					'de' => array(
						'taxonomies' => array( 'category' => 'themen' ),
						'author'     => 'autor',
					),
				),
				'bases_previous'                     => array( 'de' => array( 'taxonomies' => array( 'category' => array( 'thema' ) ) ) ),
				'x_default'                          => 'de',
				'suggestion'                         => array(
					'enabled'           => true,
					'position'          => 'top',
					'home_when_missing' => true,
					'texts'             => array( 'de' => array( 'message' => 'Diese Seite gibt es auch auf Deutsch.' ) ),
				),
				'setup'                              => array(
					'translate_by_hand' => true,
					'switcher_placed'   => false,
				),
				'run_paid_jobs_without_confirmation' => true,
				'keep_activity'                      => '2_years',
				'keep_old_change_records'            => 'forever',
				'delete_data_on_uninstall'           => true,
				'indexnow'                           => true,
				'market_page_post_types'             => array(),
				'market_page_taxonomies'             => array(),
			),
			$settings
		);
	}

	public function test_it_matches_the_committed_schema_with_and_without_content(): void {
		$empty = Exporter::to_json( ( new Exporter() )->export( Actor::system() ) );
		$this->assertSame( array(), OpenApiContract::export_problems( $empty ) );
		$document = json_decode( $empty );
		foreach ( array( 'groups', 'provenance', 'left_untranslated', 'not_in_market', 'market_only', 'equivalents', 'menus', 'media', 'strings' ) as $section ) {
			$this->assertSame( array(), $document->$section, $section );
		}
		$this->assertEquals( new \stdClass(), $document->site_texts, 'An empty map is an object, not a list.' );
		$this->assertNull( $document->settings->roles, 'The default rights are not written out.' );

		$this->build_site();
		$full = Exporter::to_json( ( new Exporter() )->export( Actor::system() ) );
		$this->assertSame( array(), OpenApiContract::export_problems( $full ) );

		// The schema notices a field it does not describe, at any depth.
		foreach ( array(
			'"main": true'       => '"main": true, "by": 1',
			'"origin": "person"' => '"origin": "person", "updated_by": 1',
			'"indexnow": true'   => '"indexnow": true, "key_url": "x"',
		) as $field => $more ) {
			$this->assertStringContainsString( $field, $full );
			$this->assertNotSame( array(), OpenApiContract::export_problems( str_replace( $field, $more, $full ) ), $more );
		}
	}

	public function test_a_market_is_written_as_the_api_gives_it_with_its_details_as_an_object(): void {
		$market = array(
			'country'  => 'AT',
			'currency' => 'EUR',
			'units'    => 'metric',
			'data'     => array(
				'partner_tag' => 'at-21',
				'vat_rate'    => 20,
			),
		);
		$this->add_edition( 'de', 'German' );
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'fallback_edition' => 'de',
				'market'           => $market,
				'content_policy'   => 'market_pages',
			)
		);
		// A market without extra details, and without a currency.
		$this->add_edition(
			'de-ch',
			'German (Switzerland)',
			true,
			array(
				'language'         => 'de-CH',
				'locale'           => 'de_CH',
				'fallback_edition' => 'de',
				'market'           => array( 'country' => 'CH' ),
			)
		);

		$json     = Exporter::to_json( ( new Exporter() )->export( Actor::system() ) );
		$editions = array_column( json_decode( $json, true )['editions'], null, 'id' );
		$objects  = array_column( json_decode( $json )->editions, null, 'id' );

		$this->assertSame( array(), OpenApiContract::export_problems( $json ) );
		$this->assertNull( $editions['de']['market'] );
		$this->assertSame( $market, $editions['de-at']['market'] );
		$this->assertSame( 'market_pages', $editions['de-at']['content_policy'] );
		$this->assertSame( array( 'country', 'currency', 'units', 'data' ), array_keys( $editions['de-ch']['market'] ) );
		$this->assertSame( array( 'CH', null, 'metric' ), array( $objects['de-ch']->market->country, $objects['de-ch']->market->currency, $objects['de-ch']->market->units ) );
		$this->assertEquals( new \stdClass(), $objects['de-ch']->market->data, 'No extra details are an empty object, not a list.' );
		$this->assertStringContainsString( '"data": {}', $json );
		$this->assertStringNotContainsString( '"data": []', $json );
		// The answer of the route is the same document.
		$this->assertSame( array(), OpenApiContract::export_problems( (string) wp_json_encode( ( new Exporter() )->export( Actor::system() ) ) ) );

		// The schema knows the fields of a market and notices another, and one that is missing.
		$this->assertNotSame( array(), OpenApiContract::export_problems( str_replace( '"country": "CH"', '"country": "CH", "by": 1', $json ) ) );
		$this->assertNotSame( array(), OpenApiContract::export_problems( str_replace( '"data": {}', '"data": []', $json ) ) );
		$this->assertNotSame( array(), OpenApiContract::export_problems( str_replace( '"units": "metric",', '', $json ) ) );
	}

	public function test_the_export_names_every_field_of_a_market_and_none_without_a_valid_country(): void {
		$schema = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/docs/export-schema.json' ), true );

		$this->assertSame( array( 'country', 'currency', 'units', 'data' ), $schema['$defs']['ExportMarket']['required'] );
		$this->assertSame( array( 'string', 'null' ), $schema['$defs']['ExportMarket']['properties']['currency']['type'] );
		$this->assertArrayNotHasKey( 'default', $schema['$defs']['ExportMarket']['properties']['data'] );
		$this->assertArrayNotHasKey( 'Market', $schema['$defs'], 'The export has its own market, apart from the API\'s.' );

		// Market details written by hand: one without a country, one with a country no table knows.
		$this->add_edition( 'de', 'German' );
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'fallback_edition' => 'de',
			)
		);
		$this->add_edition(
			'de-ch',
			'German (Switzerland)',
			true,
			array(
				'language'         => 'de-CH',
				'locale'           => 'de_CH',
				'fallback_edition' => 'de',
			)
		);
		$stored = json_decode( (string) get_option( EditionsStore::OPTION ), true );

		foreach ( $stored['editions'] as $position => $edition ) {
			if ( 'de-at' === $edition['id'] ) {
				$stored['editions'][ $position ]['market'] = array( 'currency' => 'EUR' );
			} elseif ( 'de-ch' === $edition['id'] ) {
				$stored['editions'][ $position ]['market'] = array( 'country' => 'XX' );
			}
		}

		update_option( EditionsStore::OPTION, (string) wp_json_encode( $stored ) );
		$json     = Exporter::to_json( ( new Exporter() )->export( Actor::system() ) );
		$editions = array_column( json_decode( $json, true )['editions'], null, 'id' );

		$this->assertNull( $editions['de-at']['market'] );
		$this->assertNull( $editions['de-ch']['market'] );
		$this->assertSame( array(), OpenApiContract::export_problems( $json ) );
	}

	public function test_what_a_site_with_a_market_chose_is_in_it(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->add_edition( 'de', 'German' );
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'fallback_edition' => 'de',
				'market'           => array( 'country' => 'AT' ),
				'content_policy'   => 'market_pages',
			)
		);
		// A second market, after German (Austria) in the site's order.
		$this->add_edition(
			'de-ch',
			'German (Switzerland)',
			true,
			array(
				'language'         => 'de-CH',
				'locale'           => 'de_CH',
				'fallback_edition' => 'de',
				'market'           => array( 'country' => 'CH' ),
				'content_policy'   => 'market_pages',
			)
		);
		( new SettingsService() )->update(
			Actor::system(),
			array(
				'market_page_post_types' => array( 'page' ),
				'market_page_taxonomies' => array( 'category' ),
			)
		);

		// A German imprint left out of German (Austria), linked to nothing.
		$this->ids['impressum'] = $this->page( 'Impressum', 'impressum' );
		// Austrian pages kept only there: one linked to nothing at all, one with an equivalent.
		$this->ids['impressum_at'] = $this->page( 'Impressum Österreich', 'impressum-oesterreich' );
		$this->ids['laden_at']     = $this->page( 'Laden in Wien', 'laden-wien', array( 'post_status' => 'draft' ) );
		$this->ids['laden']        = $this->page( 'Laden in Bremen', 'laden-bremen' );

		// An English guide with a German version, left out of both markets: Switzerland first, then Austria.
		$this->ids['ratgeber'] = $this->page( 'Ratgeber', 'ratgeber' );
		$this->ids['guide']    = $this->page( 'Guide', 'guide' );

		foreach ( array(
			'impressum'    => 'de',
			'laden'        => 'de',
			'ratgeber'     => 'de',
			'impressum_at' => 'de-at',
			'laden_at'     => 'de-at',
		) as $name => $edition ) {
			( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $this->ids[ $name ] ), $edition );
		}

		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $this->ids['impressum'] ), 'de-at', false );
		$this->link_versions(
			'post',
			array(
				'en' => 'guide',
				'de' => 'ratgeber',
			)
		);
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $this->ids['guide'] ), 'de-ch', false );
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $this->ids['guide'] ), 'de-at', false );
		$this->assertSame( array( 'de-ch', 'de-at' ), get_post_meta( $this->ids['guide'], GroupMeta::NOT_IN_MARKET, false ), 'Stored in the order they were set.' );
		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $this->ids['impressum_at'] ), GroupMeta::ROLE_MARKET_ONLY );
		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $this->ids['laden_at'] ), GroupMeta::ROLE_MARKET_ONLY );
		( new Equivalents() )->set( Actor::system(), ObjectRef::post( $this->ids['laden_at'] ), array( 'de' => $this->ids['laden'] ) );

		$this->assertSame( '', get_post_meta( $this->ids['impressum_at'], GroupMeta::GROUP, true ), 'A page kept only in its language has no group.' );

		$json   = Exporter::to_json( ( new Exporter() )->export( Actor::system() ) );
		$export = json_decode( $json, true );

		$this->assertSame( array(), OpenApiContract::export_problems( $json ) );
		$this->assertSame(
			array(
				array(
					'kind' => 'post',
					'id'   => $this->ids['impressum'],
				) + $this->found_page( 'impressum', 'impressum' ) + array( 'editions' => array( 'de-at' ) ),
				// The original of a group, with every language it is left out of, in the site's order.
				array(
					'kind' => 'post',
					'id'   => $this->ids['guide'],
				) + $this->found_page( 'guide', 'guide' ) + array( 'editions' => array( 'de-at', 'de-ch' ) ),
			),
			$export['not_in_market']
		);
		$this->assertSame(
			array(
				$this->post_member( 'impressum_at', 'de-at', 'market_only', 'impressum-oesterreich' ),
				$this->post_member( 'laden_at', 'de-at', 'market_only', 'laden-wien', 'draft' ),
			),
			$export['market_only']
		);
		$this->assertSame( array( 'page' ), $export['settings']['market_page_post_types'] );
		$this->assertSame( array( 'category' ), $export['settings']['market_page_taxonomies'] );

		// Only the guide is in a group, where it is too, and the equivalent is still told.
		$this->assertSame(
			array(
				$this->post_member( 'guide', 'en', 'original', 'guide' ),
				$this->post_member( 'ratgeber', 'de', 'translation', 'ratgeber' ),
			),
			array_merge( ...array_column( $export['groups'], 'members' ) )
		);
		$this->assertSame( array(), $export['left_untranslated'] );
		$this->assertSame( array( $this->ids['laden_at'], $this->ids['laden'] ), array_column( $export['equivalents'], 'id' ), 'Equivalents name each other.' );

		// The schema knows the new sections: it notices a field nobody described in them.
		foreach ( array( 'not_in_market', 'market_only' ) as $section ) {
			$more                    = json_decode( $json );
			$more->{$section}[0]->by = 1;
			$this->assertNotSame( array(), OpenApiContract::export_problems( (string) wp_json_encode( $more ) ), $section );
		}
	}

	/**
	 * Every field of the fake site the `sitechorus` tool tests against
	 * (`internal/fakesite` in its repository), by the same names.
	 *
	 * @param array<string,mixed> $export Export.
	 */
	private function check_fields_of_the_sitechorus_tool( array $export ): void {
		foreach ( array( 'format', 'exported_at', 'site', 'editions', 'groups', 'provenance' ) as $field ) {
			$this->assertArrayHasKey( $field, $export );
		}
		foreach ( array( 'id', 'language', 'locale', 'fallback_locale', 'name', 'native_name', 'direction', 'address', 'fallback_edition', 'state', 'flag', 'market', 'content_policy', 'update_rule', 'order', 'main' ) as $field ) {
			$this->assertArrayHasKey( $field, $export['editions'][1], $field );
		}
		$this->assertSame( array( 'mode', 'prefix' ), array_keys( $export['editions'][1]['address'] ) );
		foreach ( array( 'kind', 'id', 'edition', 'role' ) as $field ) {
			$this->assertArrayHasKey( $field, $export['groups'][0]['members'][0], $field );
		}
		$this->assertSame( array( 'kind', 'id', 'source_id', 'origin' ), array_keys( $export['provenance'][0] ) );
	}

	public function test_it_only_reads_what_is_stored_and_gives_an_unchanged_site_the_same_document_again(): void {
		global $wpdb;

		$this->build_site();
		$options = static fn (): array => $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} ORDER BY option_id", ARRAY_A );
		$before  = array( $this->snapshot(), $options() );
		$writes  = array();
		$watch   = static function ( mixed $query ) use ( &$writes ): mixed {
			if ( 1 !== preg_match( '/^\s*(SELECT|SHOW|DESCRIBE)\b/i', (string) $query ) ) {
				$writes[] = $query;
			}

			return $query;
		};

		HttpRecorder::reset();
		add_filter( 'query', $watch );
		$first = $this->export();
		remove_filter( 'query', $watch );

		$this->assertSame( array(), $writes );
		$this->assertSame( array(), HttpRecorder::urls() );
		$this->assertSame( $before, array( $this->snapshot(), $options() ), 'Nothing changed, and nothing was recorded in Activity.' );

		// A second later, with nothing cached and while the index is being rebuilt.
		sleep( 1 );
		wp_cache_flush();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}sitechorus_index" );
		$second = $this->export();

		$this->assertCount( 5, $second['groups'] );
		$this->assertNotSame( $first['exported_at'], $second['exported_at'] );
		unset( $first['exported_at'], $second['exported_at'] );
		$this->assertSame( $first, $second );
	}

	public function test_a_query_without_an_answer_ends_the_export_instead_of_leaving_a_part_out(): void {
		global $wpdb;

		$this->build_site();

		foreach ( array(
			'the posts'                  => array( "FROM `{$wpdb->posts}` AS p WHERE p.ID >" ),
			'their meta'                 => array( 'meta_key, meta_value FROM' ),
			'the targets of equivalents' => array( 'p.guid', "FROM `{$wpdb->posts}` AS p WHERE p.ID IN (" ),
			'the languages'              => array( 'AS edition FROM' ),
			'the menus'                  => array( 'AS versions FROM' ),
			'the image texts'            => array( 'AS texts FROM' ),
			'the images'                 => array( 'AS file FROM' ),
			'the translations'           => array( 'SELECT string_id, edition, translation' ),
		) as $what => $parts ) {
			$hit   = false;
			$break = static function ( mixed $query ) use ( $parts, &$hit ): mixed {
				foreach ( $parts as $part ) {
					if ( ! str_contains( (string) $query, $part ) ) {
						return $query;
					}
				}

				$hit = true;

				return 'SELECT nothing FROM a_table_that_is_not_there';
			};

			$suppressed = $wpdb->suppress_errors( true );
			add_filter( 'query', $break );

			try {
				( new Exporter() )->export( Actor::system() );
				$this->fail( "The export goes on without {$what}." );
			} catch ( ServiceError $error ) {
				$this->assertSame( 'sitechorus_export_failed', $error->error_code, $what );
				$this->assertSame( ErrorKind::Failed, $error->kind, 'A failure on the server, not a refusal.' );
				$this->assertSame( 500, $error->kind->http_status() );
				$this->assertSame( 'The export was not made, because the database did not answer in full. Nothing was changed.', $error->getMessage() );
			} finally {
				remove_filter( 'query', $break );
				$wpdb->suppress_errors( $suppressed );
			}

			$this->assertTrue( $hit, $what );
		}//end foreach
	}

	public function test_versions_that_are_gone_are_left_out(): void {
		$this->build_site();
		wp_delete_attachment( $this->ids['map_de'], true );
		wp_delete_nav_menu( $this->ids['menu_de'] );
		wp_delete_post( $this->ids['team_de'], true );
		$export = $this->export();

		$this->assertSame( array( $this->ids['garden_photo'], $this->ids['poster'] ), array_column( $export['media'], 'id' ) );
		$this->assertSame( array(), $export['menus'] );
		// A term may have the ID of the page.
		$this->assertNotContains( $this->ids['team_de'], array_column( array_filter( array_merge( ...array_column( $export['groups'], 'members' ) ), static fn ( array $member ): bool => 'post' === $member['kind'] ), 'id' ) );
		$this->assertSame( array(), OpenApiContract::export_problems( (string) wp_json_encode( ( new Exporter() )->export( Actor::system() ) ) ) );
	}

	public function test_every_object_it_names_carries_what_finds_it_again(): void {
		$this->build_site();

		// Equivalents whose target was deleted: one of two targets, and the only one.
		$this->ids['contact'] = $this->page( 'Contact', 'contact' );
		$gone                 = $this->page( 'Gone', 'gone' );
		wp_delete_post( $gone, true );
		update_post_meta(
			$this->ids['shop'],
			GroupMeta::EQUIVALENTS,
			array(
				'de' => $this->ids['shop_de'],
				'fr' => $gone,
			)
		);
		update_post_meta( $this->ids['contact'], GroupMeta::EQUIVALENTS, array( 'de' => $gone ) );

		// A second menu, and its version, with the same names as the first.
		$footer    = wp_insert_term( 'Main', 'nav_menu', array( 'slug' => 'main-footer' ) );
		$footer_de = wp_insert_term( 'Main (Deutsch)', 'nav_menu', array( 'slug' => 'main-footer-deutsch' ) );
		$this->assertIsArray( $footer );
		$this->assertIsArray( $footer_de );
		$footer    = (int) $footer['term_id'];
		$footer_de = (int) $footer_de['term_id'];
		( new MenuVersions() )->link( $footer, 'de', $footer_de );

		$json   = Exporter::to_json( ( new Exporter() )->export( Actor::system() ) );
		$export = json_decode( $json, true );

		$this->assertSame( $this->shop_equivalents(), $export['equivalents'], 'The deleted target is left out, and so is the page whose only target it was.' );

		$this->assertSame( array( 'Main', 'Main' ), array_column( $export['menus'], 'name' ) );
		$this->assertSame( array( 'main', 'main-footer' ), array_column( $export['menus'], 'slug' ), 'Menus with the same name differ by slug.' );
		$this->assertSame( self::menu( $footer_de ), $export['menus'][1]['versions']['de'] );
		$this->assertSame( array(), OpenApiContract::export_problems( $json ) );
	}

	public function test_a_page_in_the_trash_and_its_children_keep_their_real_slugs(): void {
		$this->build_site();

		// The German parent goes to the trash; its child stays published.
		$this->ids['history']    = $this->page( 'History', 'history', array( 'post_parent' => $this->ids['about'] ) );
		$this->ids['history_de'] = $this->page( 'Geschichte', 'geschichte', array( 'post_parent' => $this->ids['about_de'] ) );
		$this->link_versions(
			'post',
			array(
				'en' => 'history',
				'de' => 'history_de',
			)
		);
		wp_trash_post( $this->ids['about_de'] );
		$this->assertSame( 'ueber-uns__trashed', get_post( $this->ids['about_de'] )->post_name );

		// A draft without a slug in the trash still has none.
		wp_trash_post( $this->ids['jobs_de'] );

		$members = array();

		// A term may have the ID of a page.
		foreach ( $this->export()['groups'] as $group ) {
			foreach ( $group['members'] as $member ) {
				if ( 'post' === $member['kind'] ) {
					$members[ $member['id'] ] = array( $member['path'], $member['status'] );
				}
			}
		}

		$this->assertSame( array( 'ueber-uns', 'trash' ), $members[ $this->ids['about_de'] ] );
		$this->assertSame( array( 'ueber-uns/geschichte', 'publish' ), $members[ $this->ids['history_de'] ] );
		$this->assertSame( array( 'ueber-uns/mannschaft', 'trash' ), $members[ $this->ids['team_de'] ] );
		$this->assertSame( array( null, 'trash' ), $members[ $this->ids['jobs_de'] ] );

		// Restored, the page has the slug the export wrote.
		wp_untrash_post( $this->ids['about_de'] );
		$this->assertSame( 'ueber-uns', get_post( $this->ids['about_de'] )->post_name );
	}

	public function test_an_origin_nobody_stored_stays_unknown(): void {
		$this->build_site();
		delete_post_meta( $this->ids['jobs_de'], GroupMeta::ORIGIN );
		$this->assertSame( (string) $this->ids['jobs'], get_post_meta( $this->ids['jobs_de'], GroupMeta::SOURCE_ID, true ) );

		$json = Exporter::to_json( ( new Exporter() )->export( Actor::system() ) );
		// A term may have the ID of a page.
		$rows = array_column( array_filter( json_decode( $json, true )['provenance'], static fn ( array $row ): bool => 'post' === $row['kind'] ), null, 'id' );

		$this->assertSame(
			array(
				'kind'      => 'post',
				'id'        => $this->ids['jobs_de'],
				'source_id' => $this->ids['jobs'],
				'origin'    => null,
			),
			$rows[ $this->ids['jobs_de'] ]
		);
		$this->assertSame( 'human', $rows[ $this->ids['team_de'] ]['origin'] );
		$this->assertSame( array(), OpenApiContract::export_problems( $json ) );
	}

	public function test_a_term_in_two_taxonomies_is_exported_once(): void {
		global $wpdb;

		$this->add_edition( 'de', 'German', true );

		// One batch and one more of tags left in English; the first and the last of the first batch are also categories, as on sites older than WordPress 4.2 that never split them.
		$ids = array();

		for ( $i = 1; $i <= ExportReader::BATCH + 1; $i++ ) {
			$wpdb->insert(
				$wpdb->terms,
				array(
					'name' => "Place {$i}",
					'slug' => "place-{$i}",
				)
			);
			$id    = (int) $wpdb->insert_id;
			$ids[] = $id;
			$wpdb->insert( $wpdb->term_taxonomy, self::taxonomy_row( $id, 'post_tag' ) );
			add_term_meta( $id, GroupMeta::LEFT_UNTRANSLATED, 'de' );
		}

		foreach ( array( $ids[0], $ids[ ExportReader::BATCH - 2 ] ) as $id ) {
			$wpdb->insert( $wpdb->term_taxonomy, self::taxonomy_row( $id, 'category' ) );
		}

		$json = Exporter::to_json( ( new Exporter() )->export( Actor::system() ) );
		$left = json_decode( $json, true )['left_untranslated'];

		$this->assertSame( $ids, array_column( $left, 'id' ), 'Every term once, in ID order.' );
		$this->assertSame( array( 'post_tag' ), array_values( array_unique( array_column( $left, 'type' ) ) ), 'A shared term with the taxonomy it had first.' );
		$this->assertSame( 'place-1', $left[0]['path'] );
		$this->assertSame( array(), OpenApiContract::export_problems( $json ) );
	}

	/**
	 * A row of the term taxonomy table.
	 *
	 * @param int    $term_id  Term.
	 * @param string $taxonomy Taxonomy.
	 * @return array<string,mixed>
	 */
	private static function taxonomy_row( int $term_id, string $taxonomy ): array {
		return array(
			'term_id'     => $term_id,
			'taxonomy'    => $taxonomy,
			'description' => '',
			'parent'      => 0,
			'count'       => 0,
		);
	}

	public function test_what_is_stored_is_exported_unless_it_is_left_out_on_purpose(): void {
		$this->build_site();
		$export = $this->export();

		// Settings: every stored one, by name, except those left out with their reason.
		$left_out = array(
			'sources' => 'It holds the keys and accounts of the translation sources: secrets, and this site\'s own.',
		);
		$stored   = ( new SettingsStore() )->get()->to_array();

		$this->assertEqualsCanonicalizing( array_diff( array_keys( $stored ), array_keys( $left_out ) ), array_keys( $export['settings'] ), 'A setting was added: export it in ExportSettings::section(), or list it here with the reason.' );
		$this->assertEqualsCanonicalizing( array_keys( $stored['suggestion'] ), array_keys( $export['settings']['suggestion'] ) );
		$this->assertEqualsCanonicalizing( array_keys( $stored['setup'] ), array_keys( $export['settings']['setup'] ) );

		// What SiteChorus stores with posts and terms: every key is read; none is left out.
		$this->assertEqualsCanonicalizing( GroupMeta::keys(), ExportReader::META_KEYS, 'A group meta key was added: read it in ExportReader, or leave it out here with the reason.' );

		// Languages: every stored field except those left out with their reason, and whether the language is the main one, which the export adds.
		$left_out = array(
			'auto_translate_new' => 'It names the person who turned it on and the source that is paid for: a choice of this site, which another site makes for itself.',
		);
		$added    = array( 'main' );
		$german   = ( new EditionRegistry() )->document()->get( 'de' );
		$fields   = array_keys( $german->to_array() );

		$this->assertContains( 'auto_translate_new', $fields, 'The German language has it, so the comparison sees it.' );
		$this->assertEqualsCanonicalizing( array_merge( array_diff( $fields, array_keys( $left_out ) ), $added ), array_keys( $export['editions'][1] ), 'A language field was added: export it in Exporter::edition(), or list it here with the reason.' );
	}
}
