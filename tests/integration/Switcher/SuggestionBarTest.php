<?php
/**
 * The suggestion bar's setting, script and data.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Switcher;

use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Support\ServiceError;
use SiteChorus\Switcher\Assets;
use SiteChorus\Switcher\SuggestionBar;
use SiteChorus\Switcher\VisitorTexts;
use SiteChorus\Tests\Integration\Seo\SearchEngineTestCase;

final class SuggestionBarTest extends SearchEngineTestCase {

	public function tear_down(): void {
		wp_dequeue_script( Assets::SUGGESTION );
		delete_option( VisitorTexts::OPTION );
		VisitorTexts::forget();

		parent::tear_down();
	}

	public function test_the_bar_is_off_by_default_and_loads_nothing(): void {
		$this->assertSame(
			array(
				'enabled'           => false,
				'position'          => 'bottom',
				'home_when_missing' => false,
				'texts'             => array(),
			),
			( new SettingsStore() )->get()->suggestion
		);

		$this->visit( home_url( '/de/tomaten-1/' ) );
		SuggestionBar::enqueue();

		$this->assertNull( SuggestionBar::data() );
		$this->assertFalse( wp_script_is( Assets::SUGGESTION ) );
		$this->assertSame( '', $this->footer() );
	}

	public function test_when_on_visitors_get_the_script_and_the_live_languages(): void {
		$this->turn_on( array( 'home_when_missing' => true ) );
		$this->visit( home_url( '/de/tomaten-1/' ) );
		SuggestionBar::enqueue();

		$this->assertTrue( wp_script_is( Assets::SUGGESTION ) );
		$this->assertSame( 'defer', wp_scripts()->get_data( Assets::SUGGESTION, 'strategy' ) );

		$data = SuggestionBar::data();
		$this->assertSame( 'de', $data['page'] );
		$this->assertSame( 'bottom', $data['position'] );
		$this->assertTrue( $data['home'] );
		$this->assertSame( array( 'en', 'de' ), array_column( $data['languages'], 'tag' ), 'Hidden languages are never suggested.' );
		$this->assertSame(
			array(
				'tag'          => 'en',
				'lang'         => 'en',
				'dir'          => 'ltr',
				'url'          => 'http://example.org/',
				'label'        => 'Language suggestion',
				'message'      => 'This page is also available in English.',
				'home_message' => 'This site is also available in English.',
				'go'           => 'Switch to English',
				'close'        => 'No thanks',
			),
			$data['languages'][0]
		);

		// WordPress decides the order of the attributes, so the test reads them by name.
		$footer = $this->footer();
		$tag    = new \WP_HTML_Tag_Processor( $footer );
		$this->assertStringStartsWith( '<script ', $footer );
		$this->assertTrue( $tag->next_tag( 'script' ) );
		$this->assertSame( 'application/json', $tag->get_attribute( 'type' ) );
		$this->assertSame( SuggestionBar::DATA_ID, $tag->get_attribute( 'id' ) );
		$this->assertSame( $data, json_decode( (string) preg_replace( '#^<script[^>]*>|</script>\s*$#', '', $footer ), true ) );
	}

	public function test_texts_a_person_changed_replace_the_defaults(): void {
		$this->turn_on(
			array(
				'position' => 'top',
				'texts'    => array(
					'de' => array(
						'message' => 'Diese Seite gibt es auch auf Deutsch. </script>',
						'go'      => 'Auf Deutsch lesen',
					),
				),
			)
		);
		$this->visit( home_url( '/tomatoes-1/' ) );

		$data   = SuggestionBar::data();
		$german = $data['languages'][1];

		$this->assertSame( 'top', $data['position'] );
		$this->assertSame( 'Diese Seite gibt es auch auf Deutsch.', $german['message'], 'Texts are plain text.' );
		$this->assertSame( 'Auf Deutsch lesen', $german['go'] );
		$this->assertSame( 'de', $german['lang'], 'Texts a person wrote are in the language.' );
		$this->assertSame( 'No thanks', $german['close'] );
		$this->assertStringNotContainsString( '</script>', substr( $this->footer(), 0, -10 ) );
	}

	public function test_texts_without_a_translation_are_english_throughout_and_marked_so(): void {
		$this->add_edition(
			'ar',
			'Arabic',
			true,
			array(
				'locale'      => 'ar',
				'direction'   => 'rtl',
				'native_name' => 'العربية',
			)
		);
		$this->turn_on();
		$this->visit( home_url( '/de/tomaten-1/' ) );

		$arabic = array_values( array_filter( SuggestionBar::data()['languages'], static fn ( array $language ): bool => 'ar' === $language['tag'] ) )[0];

		$this->assertSame( 'This page is also available in Arabic.', $arabic['message'], 'An English sentence names the language in English.' );
		$this->assertSame( 'This site is also available in Arabic.', $arabic['home_message'] );
		$this->assertSame( 'Switch to Arabic', $arabic['go'] );
		$this->assertSame( 'en', $arabic['lang'] );
		$this->assertSame( 'ltr', $arabic['dir'] );
	}

	public function test_translators_never_get_the_bar(): void {
		$this->turn_on();

		$data = $this->as_role(
			'editor',
			function (): ?array {
				$this->visit( home_url( '/de/tomaten-1/' ) );

				return SuggestionBar::data();
			}
		);

		$this->assertNull( $data );
	}

	public function test_texts_are_computed_once_and_kept_until_something_they_depend_on_changes(): void {
		$this->turn_on();
		$this->visit( home_url( '/de/tomaten-1/' ) );
		SuggestionBar::data();

		$stored = get_option( VisitorTexts::OPTION );
		$this->assertIsArray( $stored );
		$this->assertSame( array( 'en', 'de', 'fr' ), array_keys( $stored['texts'] ) );

		VisitorTexts::forget();
		$this->visit( home_url( '/de/tomaten-2/' ) );
		$queries = get_num_queries();
		SuggestionBar::data();
		$this->assertSame( $queries, get_num_queries(), 'Stored texts are read from the autoloaded options.' );

		$this->turn_on( array( 'texts' => array( 'en' => array( 'close' => 'Not now' ) ) ) );
		VisitorTexts::forget();
		$this->assertSame( 'Not now', SuggestionBar::data()['languages'][0]['close'] );
	}

	public function test_invalid_values_are_listed_and_nothing_changes(): void {
		try {
			( new SettingsService() )->update(
				Actor::system(),
				array(
					'suggestion' => array(
						'enabled'  => 'yes',
						'position' => 'middle',
						'texts'    => array(
							'xx' => array( 'message' => 'Hallo' ),
							'de' => array(
								'message' => str_repeat( 'a', 201 ),
								'title'   => 'Hallo',
								'go'      => 7,
							),
						),
						'colour'   => 'red',
					),
				)
			);
			$this->fail( 'Invalid values must be refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_invalid_setting', $error->error_code );
			$this->assertSame(
				array(
					'suggestion.enabled',
					'suggestion.position',
					'suggestion.texts.xx',
					'suggestion.texts.de.message',
					'suggestion.texts.de.title',
					'suggestion.texts.de.go',
					'suggestion.colour',
				),
				array_column( $error->details['errors'], 'field' )
			);
		}

		$this->assertFalse( ( new SettingsStore() )->get()->suggestion['enabled'] );
	}

	public function test_a_null_text_goes_back_to_the_default_and_null_for_a_language_removes_its_texts(): void {
		$this->turn_on(
			array(
				'texts' => array(
					'de' => array(
						'message' => 'Eins',
						'go'      => 'Zwei',
					),
				),
			)
		);
		$report = ( new SettingsService() )->update( Actor::system(), array( 'suggestion' => array( 'texts' => array( 'de' => array( 'message' => null ) ) ) ) );
		$this->assertSame( array( 'de' => array( 'go' => 'Zwei' ) ), json_decode( (string) wp_json_encode( $report['settings']['suggestion']['texts'] ), true ) );
		$this->assertTrue( $report['settings']['suggestion']['enabled'], 'Fields left out stay.' );

		$report = ( new SettingsService() )->update( Actor::system(), array( 'suggestion' => array( 'texts' => array( 'de' => null ) ) ) );
		$this->assertSame( '{}', wp_json_encode( $report['settings']['suggestion']['texts'] ) );
	}

	/**
	 * Turn the bar on.
	 *
	 * @param array<string,mixed> $more More fields.
	 */
	private function turn_on( array $more = array() ): void {
		( new SettingsService() )->update( Actor::system(), array( 'suggestion' => array( 'enabled' => true ) + $more ) );
	}

	/**
	 * What the bar adds to the footer.
	 *
	 * @return string
	 */
	private function footer(): string {
		ob_start();
		SuggestionBar::print_data();

		return trim( (string) ob_get_clean() );
	}
}
