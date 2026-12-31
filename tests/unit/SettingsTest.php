<?php
/**
 * Settings document tests.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Settings\TranslationSettingsInput;

final class SettingsTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	public function test_data_is_kept_on_uninstall_by_default(): void {
		$this->assertFalse( Settings::defaults()->delete_data_on_uninstall );
		$this->assertFalse( ( new SettingsStore() )->get()->delete_data_on_uninstall );
	}

	public function test_invalid_stored_values_fall_back_to_defaults(): void {
		$this->assertFalse( Settings::from_array( array( 'delete_data_on_uninstall' => 'yes' ) )->delete_data_on_uninstall );
		$this->assertFalse( Settings::from_array( array() )->delete_data_on_uninstall );
		$this->assertTrue( Settings::from_array( array( 'delete_data_on_uninstall' => true ) )->delete_data_on_uninstall );
	}

	public function test_saves_a_versioned_autoloaded_json_document(): void {
		$store = new SettingsStore();
		$store->save( Settings::defaults()->with_delete_data_on_uninstall( true ) );

		$stored = $GLOBALS['sitechorus_fake_options'][ SettingsStore::OPTION ];

		$this->assertTrue( $stored['autoload'] );
		$this->assertSame(
			array(
				'version'  => 1,
				'settings' => array(
					'delete_data_on_uninstall'           => true,
					'translatable_post_types'            => null,
					'translatable_taxonomies'            => null,
					'glossary'                           => array(),
					'translation_notes'                  => array(),
					'translatable_meta_keys'             => array(),
					'run_paid_jobs_without_confirmation' => false,
					'sources'                            => array(),
					'bases'                              => array(),
					'bases_previous'                     => array(),
					'x_default'                          => null,
					'suggestion'                         => Settings::SUGGESTION_DEFAULTS,
					'setup'                              => Settings::SETUP_DEFAULTS,
					'copied_meta_keys'                   => array(),
					'roles'                              => null,
					'ignored_meta_keys'                  => array(),
					'untranslated_post_types'            => array(),
					'untranslated_taxonomies'            => array(),
					'keep_activity'                      => '1_year',
					'keep_old_change_records'            => '1_year',
					'indexnow'                           => false,
					'market_page_post_types'             => array(),
					'market_page_taxonomies'             => array(),
				),
			),
			json_decode( $stored['value'], true )
		);
		$this->assertTrue( $store->get()->delete_data_on_uninstall );
	}

	public function test_records_are_kept_a_year_unless_the_site_chose_another_time(): void {
		$this->assertSame( '1_year', Settings::defaults()->keep_activity );
		$this->assertSame( '1_year', Settings::defaults()->keep_old_change_records );

		$chosen = Settings::from_array(
			array(
				'keep_activity'           => '90_days',
				'keep_old_change_records' => 'forever',
			)
		);
		$this->assertSame( '90_days', $chosen->keep_activity );
		$this->assertSame( 'forever', $chosen->keep_old_change_records );

		// A stored value no choice has falls back to the default.
		$odd = Settings::from_array(
			array(
				'keep_activity'           => '5_years',
				'keep_old_change_records' => '2_years',
			)
		);
		$this->assertSame( '1_year', $odd->keep_activity );
		$this->assertSame( '1_year', $odd->keep_old_change_records );

		$changed = Settings::defaults()->with_keep_activity( '2_years' )->with_keep_old_change_records( '3_months' );
		$this->assertSame( '2_years', $changed->keep_activity );
		$this->assertSame( '3_months', $changed->keep_old_change_records );
		$this->assertSame( '1_year', $changed->with_keep_activity( 'never' )->keep_activity );
	}

	public function test_indexnow_reads_true_only_and_survives_other_changes(): void {
		$this->assertFalse( Settings::defaults()->indexnow );
		$this->assertTrue( Settings::from_array( array( 'indexnow' => true ) )->indexnow );
		$this->assertFalse( Settings::from_array( array( 'indexnow' => 'yes' ) )->indexnow );
		$this->assertFalse( Settings::from_array( array( 'indexnow' => array( 'enabled' => true ) ) )->indexnow );
		$this->assertTrue( Settings::defaults()->with_indexnow( true )->with_x_default( 'de' )->indexnow );
		$this->assertTrue( Settings::from_array( Settings::defaults()->with_indexnow( true )->to_array() )->indexnow );
	}

	public function test_setup_answers_read_true_only_and_keep_each_other(): void {
		$this->assertSame( Settings::SETUP_DEFAULTS, Settings::defaults()->setup );
		$this->assertSame(
			array(
				'translate_by_hand' => true,
				'switcher_placed'   => false,
			),
			Settings::from_array(
				array(
					'setup' => array(
						'translate_by_hand' => true,
						'switcher_placed'   => 'yes',
					),
				)
			)->setup
		);
		$this->assertSame( Settings::SETUP_DEFAULTS, Settings::from_array( array( 'setup' => 'done' ) )->setup );
		$this->assertTrue(
			Settings::defaults()->with_setup(
				array(
					'translate_by_hand' => false,
					'switcher_placed'   => true,
				)
			)->with_delete_data_on_uninstall( true )->setup['switcher_placed']
		);
	}

	public function test_x_default_reads_an_edition_none_or_the_main_edition(): void {
		$this->assertNull( Settings::defaults()->x_default );
		$this->assertSame( 'de', Settings::from_array( array( 'x_default' => 'de' ) )->x_default );
		$this->assertSame( 'none', Settings::from_array( array( 'x_default' => 'none' ) )->x_default );
		$this->assertNull( Settings::from_array( array( 'x_default' => 'Not An ID' ) )->x_default );
		$this->assertNull( Settings::from_array( array( 'x_default' => 7 ) )->x_default );
		$this->assertSame( 'de', Settings::defaults()->with_x_default( 'de' )->with_delete_data_on_uninstall( true )->x_default );
	}

	public function test_translatable_types_default_to_every_public_type(): void {
		$this->assertNull( Settings::defaults()->translatable_post_types );
		$this->assertNull( Settings::defaults()->translatable_taxonomies );

		$settings = Settings::from_array(
			array(
				'translatable_post_types' => array( 'post', 'page', 'post', 'Bad Name', 7 ),
				'translatable_taxonomies' => 'category',
			)
		);

		$this->assertSame( array( 'post', 'page' ), $settings->translatable_post_types );
		$this->assertNull( $settings->translatable_taxonomies );
		$this->assertSame( array( 'product' ), $settings->with_translatable_post_types( array( 'product' ) )->translatable_post_types );
		$this->assertSame( array( 'post', 'page' ), $settings->with_delete_data_on_uninstall( true )->translatable_post_types );
	}

	public function test_ensure_exists_keeps_existing_settings(): void {
		$store = new SettingsStore();
		$store->save( new Settings( true ) );

		$store->ensure_exists();

		$this->assertTrue( $store->get()->delete_data_on_uninstall );
	}

	public function test_ensure_exists_creates_and_repairs_the_document(): void {
		$store = new SettingsStore();

		$store->ensure_exists();
		$this->assertNotNull( SettingsStore::decode( get_option( SettingsStore::OPTION ) ) );

		update_option( SettingsStore::OPTION, '{not json' );
		$this->assertFalse( $store->get()->delete_data_on_uninstall );

		$store->ensure_exists();
		$this->assertNotNull( SettingsStore::decode( get_option( SettingsStore::OPTION ) ) );
	}

	public function test_decode_rejects_values_that_are_not_settings_documents(): void {
		$this->assertNull( SettingsStore::decode( false ) );
		$this->assertNull( SettingsStore::decode( '' ) );
		$this->assertNull( SettingsStore::decode( array( 'delete_data_on_uninstall' => true ) ) );
		$this->assertNull( SettingsStore::decode( '{"settings":{}}' ) );
		$this->assertNull( SettingsStore::decode( '{"version":"1","settings":{}}' ) );
	}

	public function test_translation_settings_default_to_empty_and_read_back_leniently(): void {
		$defaults = Settings::defaults();

		$this->assertSame( array(), $defaults->glossary );
		$this->assertSame( array(), $defaults->translation_notes );
		$this->assertSame( array(), $defaults->translatable_meta_keys );
		$this->assertSame(
			array(
				'form_of_address' => 'default',
				'instructions'    => '',
				'measurements'    => 'original_first',
				'local_facts'     => 'explain',
			),
			$defaults->translation_note( 'de' ),
			'Without a note, readers follow the language (no readers key), measurements keep the original first and local facts are explained.'
		);

		$settings = Settings::from_array(
			array(
				'glossary'               => array(
					array(
						'term'         => 'Hochbeet',
						'translations' => array(
							'en' => 'raised bed',
							'fr' => '',
						),
					),
					array( 'term' => '' ),
					'broken',
				),
				'translation_notes'      => array(
					'en' => array(
						'form_of_address' => 'polite',
						'instructions'    => 'Short sentences.',
						'readers'         => '  United States  ',
						'measurements'    => 'readers_first',
						'local_facts'     => 'keep',
					),
					'fr' => array(
						'readers'      => str_repeat( 'x', 61 ),
						'measurements' => 'metric',
						'local_facts'  => 'hide',
					),
					'nl' => array(
						'readers'      => '',
						'measurements' => 'as_written',
					),
					7    => array(),
				),
				'translatable_meta_keys' => array( 'subtitle', 'subtitle', 3, '' ),
			)
		);

		$this->assertSame(
			array(
				array(
					'term'         => 'Hochbeet',
					'translations' => array( 'en' => 'raised bed' ),
					'note'         => '',
				),
			),
			$settings->glossary
		);
		$this->assertSame(
			array(
				'en' => array(
					'form_of_address' => 'default',
					'instructions'    => 'Short sentences.',
					'readers'         => 'United States',
					'measurements'    => 'readers_first',
					'local_facts'     => 'keep',
				),
				'fr' => array(
					'form_of_address' => 'default',
					'instructions'    => '',
					'measurements'    => 'original_first',
					'local_facts'     => 'explain',
				),
				'nl' => array(
					'form_of_address' => 'default',
					'instructions'    => '',
					'measurements'    => 'as_written',
					'local_facts'     => 'explain',
				),
			),
			$settings->translation_notes,
			'Valid choices read back, invalid ones fall back to their defaults, and a place that is empty or too long means the language\'s default.'
		);
		$this->assertSame( $settings->translation_notes['en'], $settings->translation_note( 'en' ) );
		$this->assertSame( array( 'subtitle' ), $settings->translatable_meta_keys );
		$this->assertSame( $settings->glossary, $settings->with_delete_data_on_uninstall( true )->glossary );
		$this->assertTrue( $settings->with_translatable_meta_keys( array( 'x' ) )->with_delete_data_on_uninstall( true )->delete_data_on_uninstall );
	}

	public function test_translation_settings_input_lists_every_problem_with_its_field(): void {
		$input = new TranslationSettingsInput( array( self::edition( 'de' ), self::edition( 'en' ) ) );

		$glossary = $input->glossary(
			array(
				array(
					'term'         => ' Hochbeet ',
					'translations' => array(
						'en' => 'raised bed',
						'de' => '',
					),
					'note'         => 'Never "high bed".',
				),
				array(
					'term'         => 'hochbeet',
					'translations' => array( 'xx' => 'x' ),
				),
				array( 'term' => '' ),
				array(
					'term'   => 'Mulch',
					'colour' => 'brown',
				),
				'Kompost',
			)
		);
		$notes    = $input->translation_notes(
			array(
				'en' => array(
					'form_of_address' => 'formal',
					'instructions'    => str_repeat( 'a', 1001 ),
				),
				'de' => array(
					'form_of_address' => 'default',
					'instructions'    => '',
				),
				'fr' => array( 'form_of_address' => 'formal' ),
			)
		);
		$keys     = $input->meta_keys( array( 'subtitle', '_sitechorus_group', '_wp_page_template', '', 'subtitle' ) );

		$this->assertSame(
			array(
				array(
					'term'         => 'Hochbeet',
					'translations' => array( 'en' => 'raised bed' ),
					'note'         => 'Never "high bed".',
				),
			),
			$glossary
		);
		$this->assertSame( array(), $notes, 'Invalid and default-only notes are left out.' );
		$this->assertSame( array( 'subtitle' ), $keys );
		$this->assertSame(
			array(
				'glossary[1].term',
				'glossary[1].translations.xx',
				'glossary[2].term',
				'glossary[3].colour',
				'glossary[4]',
				'translation_notes.en.instructions',
				'translation_notes.fr',
				'translatable_meta_keys[1]',
				'translatable_meta_keys[2]',
				'translatable_meta_keys[3]',
			),
			array_column( $input->problems(), 'field' )
		);
		$this->assertSame( array( 'sitechorus_invalid_setting' ), array_values( array_unique( array_column( $input->problems(), 'code' ) ) ) );

		$limit = new TranslationSettingsInput( array( self::edition( 'en' ) ) );
		$limit->glossary( array_fill( 0, Settings::GLOSSARY_LIMIT + 1, array( 'term' => 'x' ) ) );
		$this->assertSame( array( 'glossary' ), array_column( $limit->problems(), 'field' ) );

		$shapes = new TranslationSettingsInput( array( self::edition( 'en' ) ) );
		$shapes->glossary( array( 'a' => array() ) );
		$shapes->translation_notes( array( 'not', 'an', 'object' ) );
		$shapes->meta_keys( 'subtitle' );
		$this->assertSame( array( 'glossary', 'translation_notes', 'translatable_meta_keys' ), array_column( $shapes->problems(), 'field' ) );
	}

	public function test_the_readers_choices_are_checked_and_defaults_are_left_out(): void {
		$input = new TranslationSettingsInput( array( self::edition( 'de' ), self::edition( 'en' ), self::edition( 'fr' ), self::edition( 'nl' ), self::edition( 'it' ) ) );
		$notes = $input->translation_notes(
			array(
				'en' => array(
					'readers'      => 'everywhere',
					'measurements' => 'original_first',
					'local_facts'  => 'explain',
				),
				'de' => array(
					'readers'      => ' <b>United Kingdom</b> ',
					'measurements' => 'readers_first',
				),
				'fr' => array(
					'readers'      => '   ',
					'measurements' => 'metric',
					'local_facts'  => 'hide',
					'units'        => 'imperial',
				),
				'nl' => array( 'readers' => str_repeat( 'x', Settings::READERS_PLACE_LIMIT + 1 ) ),
				'it' => array(
					'readers'     => null,
					'local_facts' => 'keep',
				),
			)
		);

		$this->assertSame(
			array(
				'de' => array(
					'form_of_address' => 'default',
					'instructions'    => '',
					'readers'         => 'United Kingdom',
					'measurements'    => 'readers_first',
					'local_facts'     => 'explain',
				),
				'it' => array(
					'form_of_address' => 'default',
					'instructions'    => '',
					'measurements'    => 'original_first',
					'local_facts'     => 'keep',
				),
			),
			$notes,
			'An entry of five defaults is dropped (readers in many countries are the default of a plain tag), the place is cleaned, and null readers mean the default.'
		);
		$this->assertSame(
			array(
				'translation_notes.fr.readers'      => 'Name the country or region where the readers live.',
				'translation_notes.fr.measurements' => 'Measurements are "original_first", "readers_first" or "as_written".',
				'translation_notes.fr.local_facts'  => 'Facts that hold in one country are "explain" or "keep".',
				'translation_notes.fr.units'        => 'Translation notes have no field called "units".',
				'translation_notes.nl.readers'      => 'Where the readers live can have at most 60 characters.',
			),
			array_column( $input->problems(), 'message', 'field' ),
			'Every problem of a note is named at its field, collected with the others.'
		);
	}

	/**
	 * A language with a plain tag, whose readers live in many countries by default.
	 *
	 * @param string $id ID and tag.
	 * @return Edition
	 */
	private static function edition( string $id ): Edition {
		return new Edition( $id, $id, $id, $id, $id, EditionAddress::prefix( $id ) );
	}

	public function test_the_suggestion_bar_is_off_by_default_and_reads_back_leniently(): void {
		$this->assertSame( Settings::SUGGESTION_DEFAULTS, Settings::defaults()->suggestion );

		$stored = Settings::from_array(
			array(
				'suggestion' => array(
					'enabled'           => true,
					'position'          => 'middle',
					'home_when_missing' => 'yes',
					'texts'             => array(
						'de' => array(
							'message' => 'Diese Seite gibt es auch auf Deutsch.',
							'go'      => '',
							'colour'  => 'red',
						),
						'fr' => 'Bonjour',
					),
				),
			)
		);

		$this->assertSame(
			array(
				'enabled'           => true,
				'position'          => 'bottom',
				'home_when_missing' => false,
				'texts'             => array( 'de' => array( 'message' => 'Diese Seite gibt es auch auf Deutsch.' ) ),
			),
			$stored->suggestion
		);
		$this->assertSame( array( 'message' => 'Diese Seite gibt es auch auf Deutsch.' ), $stored->suggestion_texts( 'de' ) );
		$this->assertSame( array(), $stored->suggestion_texts( 'en' ) );
		$this->assertSame( $stored->suggestion, Settings::from_array( $stored->with_delete_data_on_uninstall( true )->to_array() )->suggestion );
	}
}
