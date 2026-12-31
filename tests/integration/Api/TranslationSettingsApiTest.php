<?php
/**
 * The settings that are sent to translation sources, through the API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Settings\SettingsStore;
use SiteChorus\Tests\Support\ApiTestCase;

final class TranslationSettingsApiTest extends ApiTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );
		$this->login_with_application_password( $this->admin() );
	}

	public function test_new_settings_start_empty_and_round_trip(): void {
		$settings = $this->data( $this->api( 'GET', '/settings' ) );

		$this->assertSame( array(), $settings['glossary'] );
		$this->assertSame( array(), $settings['translation_notes'] );
		$this->assertSame( array(), $settings['translatable_meta_keys'] );

		$changes = array(
			'glossary'               => array(
				array(
					'term'         => 'Raised bed',
					'translations' => array(
						'de' => 'Hochbeet',
						'fr' => 'potager surélevé',
					),
					'note'         => 'Never "high bed".',
				),
				array( 'term' => 'SiteChorus' ),
			),
			'translation_notes'      => array(
				'de' => array(
					'form_of_address' => 'formal',
					'instructions'    => 'Keep product names in English.',
				),
				'fr' => array(
					'form_of_address' => 'default',
					'instructions'    => '',
				),
			),
			'translatable_meta_keys' => array( 'subtitle', 'teaser_text' ),
		);

		$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), $changes ) );
		$this->assertTrue( $preview['changed'] );
		$this->assertSame( array( 'glossary', 'translation_notes', 'translatable_meta_keys' ), $preview['fields'] );
		$this->assertSame( array(), ( new SettingsStore() )->get()->glossary, 'A dry run changes nothing.' );

		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), $changes ) );
		$this->assertSame( array( 'glossary', 'translation_notes', 'translatable_meta_keys' ), $changed['fields'] );

		$settings = $this->data( $this->api( 'GET', '/settings' ) );
		$this->assertSame(
			array(
				array(
					'term'         => 'Raised bed',
					'translations' => array(
						'de' => 'Hochbeet',
						'fr' => 'potager surélevé',
					),
					'note'         => 'Never "high bed".',
				),
				array(
					'term'         => 'SiteChorus',
					'translations' => array(),
					'note'         => '',
				),
			),
			$settings['glossary']
		);
		$this->assertSame(
			array(
				'de' => array(
					'form_of_address' => 'formal',
					'instructions'    => 'Keep product names in English.',
					'measurements'    => 'original_first',
					'local_facts'     => 'explain',
				),
			),
			$settings['translation_notes'],
			'A note with only defaults is the same as none, and a stored note names every choice.'
		);
		$this->assertSame( array( 'subtitle', 'teaser_text' ), $settings['translatable_meta_keys'] );
		$this->assertContains( 'settings_changed', $this->activity_actions() );

		$again = $this->data( $this->api( 'PATCH', '/settings', array(), $changes ) );
		$this->assertFalse( $again['changed'] );
	}

	public function test_a_dry_run_names_the_settings_it_would_change_in_the_words_activity_uses(): void {
		$cases = array(
			array(
				array(
					'glossary'               => array(
						array(
							'term'         => 'Raised bed',
							'translations' => array( 'de' => 'Hochbeet' ),
						),
					),
					'translation_notes'      => array( 'fr' => array( 'form_of_address' => 'formal' ) ),
					'translatable_meta_keys' => array( 'subtitle' ),
				),
				array(
					'Would change the glossary, the translation notes, and which custom fields are translated.',
					'From now on, German and French pages would be translated with the new instructions.',
				),
				array( 'de', 'fr' ),
			),
			array(
				array(
					'translatable_post_types' => array( 'post', 'page' ),
					'translatable_taxonomies' => array( 'category' ),
				),
				array( 'Would change which content, categories and tags are translated.' ),
				array(),
			),
			array(
				array(
					'delete_data_on_uninstall'           => true,
					'run_paid_jobs_without_confirmation' => true,
				),
				array( 'Would change whether deleting SiteChorus deletes its data and whether paid runs need a confirmation.' ),
				array(),
			),
			array(
				array(
					'keep_activity'           => '90_days',
					'keep_old_change_records' => 'forever',
				),
				array( 'Would change how long activity is kept and how long old change records are kept.' ),
				array(),
			),
			array(
				array( 'setup' => array( 'translate_by_hand' => true ) ),
				array( 'Would choose to translate by hand.' ),
				array(),
			),
		);

		$before = ( new SettingsStore() )->get()->to_array();

		foreach ( $cases as $case ) {
			$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), $case[0] ) );
			$this->assertTrue( $preview['dry_run'] );
			$this->assertSame( $case[1], $preview['summary'], (string) wp_json_encode( $case[0] ) );
			$this->assertSame( $case[2], $preview['notes_changed'] );
		}

		$this->assertSame( $before, ( new SettingsStore() )->get()->to_array(), 'Dry runs change nothing.' );

		// The real call says it in the same words.
		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), $cases[0][0] ) );
		$this->assertSame(
			array(
				'Changed the glossary, the translation notes, and which custom fields are translated.',
				'From now on, German and French pages are translated with the new instructions.',
			),
			$changed['summary']
		);
		$this->assertSame( array( 'de', 'fr' ), $changed['notes_changed'] );
		$this->assertSame( array( 'Chose to translate by hand.' ), $this->data( $this->api( 'PATCH', '/settings', array(), $cases[4][0] ) )['summary'] );
	}

	public function test_invalid_values_are_listed_in_details_errors_and_nothing_changes(): void {
		$response = $this->api(
			'PATCH',
			'/settings',
			array(),
			array(
				'glossary'               => array(
					array( 'term' => '' ),
					array(
						'term'         => 'Mulch',
						'translations' => array( 'es' => 'mantillo' ),
					),
				),
				'translation_notes'      => array(
					'de' => array( 'form_of_address' => 'polite' ),
					'it' => array(),
				),
				'translatable_meta_keys' => array( '_sitechorus_group' ),
			)
		);

		$error = $this->assert_error( $response, 400, 'sitechorus_invalid_setting' );
		$this->assertSame(
			array( 'glossary[0].term', 'glossary[1].translations.es', 'translation_notes.de.form_of_address', 'translation_notes.it', 'translatable_meta_keys[0]' ),
			array_column( $error['data']['details']['errors'], 'field' )
		);
		$this->assertSame( array(), ( new SettingsStore() )->get()->glossary );

		$this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'glossary' => array_fill( 0, 501, array( 'term' => 'x' ) ) ) ), 400, 'sitechorus_invalid_setting' );
	}

	public function test_the_readers_choices_are_refused_at_their_field_and_a_default_is_stored_as_absent(): void {
		$this->add_edition(
			'en-gb',
			'English (UK)',
			true,
			array(
				'language' => 'en-GB',
				'locale'   => 'en_GB',
			)
		);

		$response = $this->api(
			'PATCH',
			'/settings',
			array(),
			array(
				'translation_notes' => array(
					'de'    => array(
						'readers'      => ' ',
						'measurements' => 'metric',
					),
					'fr'    => array(
						'readers'     => str_repeat( 'x', 61 ),
						'local_facts' => 'hide',
					),
					'en-gb' => array( 'readers' => 'United Kingdom' ),
				),
			)
		);

		$error = $this->assert_error( $response, 400, 'sitechorus_invalid_setting' );
		$this->assertSame(
			array(
				'translation_notes.de.readers'      => 'Name the country or region where the readers live.',
				'translation_notes.de.measurements' => 'Measurements are "original_first", "readers_first" or "as_written".',
				'translation_notes.fr.readers'      => 'Where the readers live can have at most 60 characters.',
				'translation_notes.fr.local_facts'  => 'Facts that hold in one country are "explain" or "keep".',
			),
			array_column( $error['data']['details']['errors'], 'message', 'field' )
		);
		$this->assertSame( array(), ( new SettingsStore() )->get()->translation_notes, 'Nothing changes.' );

		$changed = $this->data(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'translation_notes' => array(
						'de'    => array(
							'readers'      => 'Austria',
							'measurements' => 'as_written',
							'local_facts'  => 'keep',
						),
						'fr'    => array( 'readers' => 'everywhere' ),
						'en-gb' => array(
							'form_of_address' => 'formal',
							'readers'         => 'United Kingdom',
						),
					),
				)
			)
		);

		$this->assertSame(
			array(
				'de'    => array(
					'form_of_address' => 'default',
					'instructions'    => '',
					'readers'         => 'Austria',
					'measurements'    => 'as_written',
					'local_facts'     => 'keep',
				),
				'en-gb' => array(
					'form_of_address' => 'formal',
					'instructions'    => '',
					'measurements'    => 'original_first',
					'local_facts'     => 'explain',
				),
			),
			$changed['settings']['translation_notes'],
			'Readers equal to the language\'s default (many countries for fr, the United Kingdom for en-GB) are stored as absent, and a note of five defaults is dropped.'
		);
		$this->assertSame( 'The readers live in this country or region: United Kingdom.', $this->data( $this->api( 'GET', '/editions/en-gb' ) )['translator_lines'][1] );
		$this->assertSame( 'The readers live in this country or region: Austria.', $this->data( $this->api( 'GET', '/editions/de' ) )['translator_lines'][0] );
	}

	public function test_a_market_language_compares_a_place_with_its_market_s_country_and_stores_many_countries(): void {
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
				'market'           => array(
					'country'  => 'AT',
					'currency' => 'EUR',
					'units'    => 'metric',
					'data'     => array( 'partner_tag' => 'at-21' ),
				),
				'content_policy'   => 'market_pages',
			)
		);

		// German named its readers' place before it had market details; getting them changes nothing stored.
		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array(), array( 'translation_notes' => array( 'de' => array( 'readers' => 'Germany' ) ) ) )->get_status() );
		$this->assertSame( 'Germany', ( new SettingsStore() )->get()->translation_notes['de']['readers'] );
		$this->assertSame( 200, $this->api( 'PUT', '/editions/de/market', array(), array( 'country' => 'DE' ) )->get_status() );
		$this->assertSame( 'Germany', ( new SettingsStore() )->get()->translation_notes['de']['readers'], 'Nothing stored is migrated.' );

		// The market's country is each language's default now: naming it stores it as absent, and notes of five defaults are dropped.
		$changed = $this->data(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'translation_notes' => array(
						'de'    => array( 'readers' => 'Germany' ),
						'de-at' => array( 'readers' => 'Austria' ),
					),
				)
			)
		);
		$this->assertSame( array(), $changed['settings']['translation_notes'] );
		$this->assertSame( array( 'The readers live in this country or region: Austria.', 'The readers use metric units.' ), array_slice( $this->data( $this->api( 'GET', '/editions/de-at' ) )['translator_lines'], 0, 2 ) );
		$this->assertSame( 'The readers live in this country or region: Germany.', $this->data( $this->api( 'GET', '/editions/de' ) )['translator_lines'][0] );

		// "In many countries" differs from a market language's default, so it is stored; its units stay.
		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'translation_notes' => array( 'de-at' => array( 'readers' => 'everywhere' ) ) ) ) );
		$this->assertSame(
			array(
				'de-at' => array(
					'form_of_address' => 'default',
					'instructions'    => '',
					'readers'         => 'everywhere',
					'measurements'    => 'original_first',
					'local_facts'     => 'explain',
				),
			),
			$changed['settings']['translation_notes']
		);
		$this->assertSame(
			array( 'The readers live in many countries, so do not assume they live where the original was written.', 'The readers use metric units.' ),
			array_slice( $this->data( $this->api( 'GET', '/editions/de-at' ) )['translator_lines'], 0, 2 )
		);

		// With Germany's market details, the region of the de-AT tag is no default any more, so it is stored.
		$this->assertSame( 200, $this->api( 'PUT', '/editions/de-at/market', array(), array( 'country' => 'DE' ) )->get_status() );
		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'translation_notes' => array( 'de-at' => array( 'readers' => 'Austria' ) ) ) ) );
		$this->assertSame( 'Austria', $changed['settings']['translation_notes']['de-at']['readers'] );
	}

	public function test_the_openapi_document_describes_the_new_settings(): void {
		$document = $this->data( $this->api( 'GET', '/openapi.json' ) );
		$settings = $document['components']['schemas']['Settings']['properties'];

		$this->assertSame( 500, $settings['glossary']['maxItems'] );
		$this->assertSame( array( 'default', 'formal', 'informal' ), $settings['translation_notes']['additionalProperties']['properties']['form_of_address']['enum'] );
		$this->assertSame( 1000, $settings['translation_notes']['additionalProperties']['properties']['instructions']['maxLength'] );
		$this->assertArrayHasKey( 'translatable_meta_keys', $document['components']['schemas']['SettingsChanges']['properties'] );

		// What `default` means, in the settings and in the parts of pages, posts and terms alike.
		$form = $settings['translation_notes']['additionalProperties']['properties']['form_of_address'];
		$this->assertStringContainsString( '`default` when the site has chosen none. With `default`, translation sources get no instruction about it and choose one themselves.', $form['description'] );
		$this->assertArrayNotHasKey( 'form_of_address_text', $settings['translation_notes']['additionalProperties']['properties'], 'The settings store only the choice and the instructions.' );

		$note = $settings['translation_notes']['additionalProperties']['properties'];
		$this->assertSame( array( 'original_first', 'readers_first', 'as_written' ), $note['measurements']['enum'] );
		$this->assertSame( array( 'explain', 'keep' ), $note['local_facts']['enum'] );
		$this->assertSame( 60, $note['readers']['maxLength'] );

		$notes = $document['components']['schemas']['SegmentsBatch']['properties']['notes'];
		$this->assertContains( 'lines', $notes['required'] );
		$this->assertTrue( $notes['properties']['lines']['readOnly'] );
		$this->assertSame( array( 'form_of_address', 'form_of_address_text', 'instructions', 'lines' ), array_keys( $notes['properties'] ), 'The segments document gains only the lines.' );
		$this->assertContains( 'translator_lines', $document['components']['schemas']['Edition']['required'] );
		$this->assertArrayNotHasKey( 'translator_lines', $document['components']['schemas']['EditionChanges']['properties'] );
		$this->assertSame( $form, $notes['properties']['form_of_address'] );
		$this->assertContains( 'form_of_address_text', $notes['required'] );
		$this->assertTrue( $notes['properties']['form_of_address_text']['readOnly'] );
		$this->assertStringContainsString( 'in a sentence in the site\'s language', $notes['properties']['form_of_address_text']['description'] );
	}
}
