<?php
/**
 * A change of the notes or the glossary names every language whose
 * sources get other instructions, and offers to translate again only the
 * translations it concerns.
 *
 * The site's main language is English, the test site's language. It has
 * originals in English and in German, translations of both into French,
 * and translations of the German ones into English.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\TranslationsFilter;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\PostCopier;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\JobsTestCase;

final class NotesChangeReachTest extends JobsTestCase {

	/**
	 * The originals in English.
	 *
	 * @var list<int>
	 */
	private array $english = array();

	/**
	 * The originals in German.
	 *
	 * @var list<int>
	 */
	private array $german = array();

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'fr', 'French' );

		// The glossary before: "bulb" with its German and French words.
		$this->change( self::glossary( 'bulb', 'Zwiebel', 'bulbe' ) );

		foreach ( array( 'Planting guide', 'Watering roses' ) as $title ) {
			$this->english[] = $this->original( $title );
		}

		foreach ( array( 'Gartenplan', 'Rosen gießen', 'Beete mulchen' ) as $title ) {
			$this->german[] = EditionContext::creating_in( 'de', fn (): int => $this->original( $title ) );
		}

		foreach ( array_merge( $this->english, $this->german ) as $original ) {
			( new PostCopier() )->copy( Actor::system(), $original, 'fr', 'publish' );
		}

		foreach ( $this->german as $original ) {
			( new PostCopier() )->copy( Actor::system(), $original, 'en', 'publish' );
		}

		$this->assertSame( array(), TranslateAgainOffers::all(), 'The glossary came before the translations, so nothing is offered yet.' );
	}

	/**
	 * A published original with two paragraphs.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function original( string $title ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Plant the bulbs in autumn.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Water them once.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * A glossary of one term.
	 *
	 * @param string $term   The term in English, the main language.
	 * @param string $german Its German word.
	 * @param string $french Its French word.
	 * @return array<string,mixed>
	 */
	private static function glossary( string $term, string $german, string $french ): array {
		return array(
			'glossary' => array(
				array(
					'term'         => $term,
					'translations' => array(
						'de' => $german,
						'fr' => $french,
					),
				),
			),
		);
	}

	/**
	 * Change settings through the API.
	 *
	 * @param array<string,mixed> $changes Changes.
	 * @return array<string,mixed>
	 */
	private function change( array $changes ): array {
		$response = $this->api( 'PATCH', '/settings', array(), $changes );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * The offer row of a language under Needs attention.
	 *
	 * @param string $edition Edition ID.
	 * @return array<string,mixed>
	 */
	private function offer_row( string $edition ): array {
		foreach ( $this->data( $this->api( 'GET', '/status' ) )['attention'] as $row ) {
			if ( 'notes_changed' === $row['kind'] && $edition === $row['edition'] ) {
				return $row;
			}
		}

		$this->fail( 'No offer for ' . $edition . '.' );
	}

	/**
	 * The posts `GET /content` lists; the terms, such as the English
	 * category every post has, are left out.
	 *
	 * @param array<string,string> $query Query.
	 * @return list<int>
	 */
	private function listed( array $query ): array {
		$response = $this->api(
			'GET',
			'/content',
			$query + array(
				'kind'  => 'post',
				'limit' => 100,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$ids = array_map( 'intval', array_column( $this->data( $response )['items'], 'id' ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * Sorted IDs.
	 *
	 * @param list<int> ...$lists Lists of IDs.
	 * @return list<int>
	 */
	private static function sorted( array ...$lists ): array {
		$ids = array_merge( ...$lists );
		sort( $ids );

		return $ids;
	}

	public function test_a_glossary_change_between_two_other_languages_offers_only_the_translations_of_their_originals(): void {
		// Only the German word changes: German to French gets another entry, English to French keeps its own.
		$answer = $this->change( self::glossary( 'bulb', 'Blumenzwiebel', 'bulbe' ) );

		$this->assertSame( array( 'en', 'de', 'fr' ), $answer['notes_changed'], 'English to German always counts; German to French and German to English reach French and English, the main language, through German originals.' );

		$offers = TranslateAgainOffers::all();
		$this->assertSame( array( 'en', 'fr' ), array_keys( $offers ), 'German has no translations to translate again.' );
		$this->assertSame( array( 'de' ), $offers['fr']['sources'] );
		$this->assertSame( array( 'de' ), $offers['en']['sources'] );
		$this->assertSame( 3, TranslateAgainOffers::facts( 'fr' )['pages'], 'The French translations of the German originals, not those of the English ones.' );
		$this->assertSame( 3, TranslateAgainOffers::facts( 'en' )['pages'] );
		$this->assertStringContainsString( 'SiteChorus offers to translate the 6 English and French pages again under Needs attention.', implode( ' ', $answer['summary'] ) );

		$row = $this->offer_row( 'fr' );
		$this->assertStringContainsString( '3 posts were translated before that. Translate them again?', $row['sentence'] );
		$this->assertSame( 'POST /jobs', $row['action']['api'] );
		$this->assertStringContainsString( 'source_edition=de', $row['action']['url'] );
		$this->assertStringContainsString( '3 posts were translated before that. Translate them again?', $this->offer_row( 'en' )['sentence'], 'The main language is offered too.' );

		// The dialog's run selects only those originals, also for the main language.
		$french = TranslateAgainOffers::request( ( new EditionRegistry() )->get( 'fr' ), array( 'de' ), 'overview' )->body( 'wordpress-ai', null );
		$this->assertSame(
			array(
				'edition'        => 'fr',
				'status'         => 'any',
				'source_edition' => 'de',
			),
			$french['selection']['filter']
		);
		$this->assertSame( array( 'fr' ), $french['editions'] );
		$this->assertTrue( $french['again'] );

		$english = TranslateAgainOffers::request( ( new EditionRegistry() )->get( 'en' ), array( 'de' ), 'overview' )->body( 'wordpress-ai', null );
		$this->assertSame( 'en', $english['selection']['filter']['edition'], 'The main language stays the language of the run.' );
		$this->assertSame( array( 'en' ), $english['editions'] );
		$this->assertSame( self::sorted( $this->german ), $this->selected_into( 'en', $english['selection']['filter'] ) );
	}

	public function test_adapted_versions_make_no_pair_of_languages(): void {
		$this->add_edition( 'it', 'Italian' );

		$glossary = static function ( string $german ): array {
			$entry = self::glossary( 'bulb', $german, 'bulbe' );

			$entry['glossary'][0]['translations']['it'] = 'bulbo';

			return $entry;
		};

		// The Italian word joins the entry before Italian has any version.
		$this->change( $glossary( 'Zwiebel' ) );

		// A person adapts the German originals for Italian: no run writes those versions.
		foreach ( $this->german as $original ) {
			( new PostCopier() )->copy( Actor::system(), $original, 'it', 'publish', role: GroupMeta::ROLE_ADAPTATION );
		}

		$answer = $this->change( $glossary( 'Blumenzwiebel' ) );

		$this->assertSame( array( 'en', 'de', 'fr' ), $answer['notes_changed'], 'German to Italian has only adapted versions, so Italian is not named.' );
		$this->assertSame( array( 'en', 'fr' ), array_keys( TranslateAgainOffers::all() ) );
		$this->assertStringNotContainsString( 'Italian', implode( ' ', $answer['summary'] ) );

		// A translation of a German original into Italian makes the pair.
		$another = EditionContext::creating_in( 'de', fn (): int => $this->original( 'Hecken schneiden' ) );
		( new PostCopier() )->copy( Actor::system(), $another, 'it', 'publish' );

		$answer = $this->change( $glossary( 'Zwiebel' ) );

		$this->assertSame( array( 'en', 'de', 'fr', 'it' ), $answer['notes_changed'] );
		$this->assertSame( array( 'de' ), TranslateAgainOffers::all()['it']['sources'] );
		$this->assertSame( 1, TranslateAgainOffers::facts( 'it' )['pages'], 'The translation counts, the three adapted versions do not.' );
	}

	public function test_a_translation_made_from_another_version_counts_by_its_groups_original(): void {
		$this->add_edition( 'it', 'Italian' );

		$glossary = static function ( string $italian ): array {
			$entry = self::glossary( 'bulb', 'Zwiebel', 'bulbe' );

			$entry['glossary'][0]['translations']['it'] = $italian;

			return $entry;
		};
		$this->change( $glossary( 'bulbo' ) );

		// An Italian version adapted from the German version of an English page, which later becomes a translation: its record keeps the German version as its source.
		$german  = (int) ( new PostCopier() )->copy( Actor::system(), $this->english[0], 'de', 'publish' )['post_id'];
		$adapted = ( new PostCopier() )->copy( Actor::system(), $german, 'it', 'publish', role: GroupMeta::ROLE_ADAPTATION );
		$this->assertSame( $german, $adapted['source_id'] );
		$role = $this->api( 'POST', '/content/post/' . (int) $adapted['post_id'] . '/role', array(), array( 'role' => 'translation' ) );
		$this->assertSame( 200, $role->get_status(), (string) wp_json_encode( $role->get_data() ) );

		$answer = $this->change( $glossary( 'cipolla' ) );

		$this->assertSame( array( 'it' ), $answer['notes_changed'] );
		$this->assertSame( array( 'en' ), TranslateAgainOffers::all()['it']['sources'], 'Its original is English.' );
		$this->assertSame( 1, TranslateAgainOffers::facts( 'it' )['pages'], 'It is counted, as the run takes it.' );
		$this->assertStringContainsString( 'was translated before that. Translate it again?', $this->offer_row( 'it' )['sentence'], 'The offer shows.' );

		// A plain list of languages names no offer, and changes nothing.
		$offers = TranslateAgainOffers::all();
		$this->assertSame( array(), ( new TranslateAgainOffers() )->record_changes( Actor::system(), array( 'it', 'fr' ), array() ) );
		$this->assertSame( $offers, TranslateAgainOffers::all() );
	}

	public function test_a_change_of_the_main_languages_own_notes_names_it_and_offers_only_its_translations(): void {
		$answer = $this->change( array( 'translation_notes' => array( 'en' => array( 'readers' => 'Canada' ) ) ) );

		$this->assertSame( array( 'en' ), $answer['notes_changed'] );
		$this->assertSame( array( 'de' ), TranslateAgainOffers::all()['en']['sources'] );
		$this->assertSame( 3, TranslateAgainOffers::facts( 'en' )['pages'], 'The English translations of the German originals.' );
	}

	public function test_a_second_change_before_the_offer_is_taken_joins_its_languages(): void {
		$this->change( self::glossary( 'bulb', 'Blumenzwiebel', 'bulbe' ) );
		$this->assertSame( 3, TranslateAgainOffers::facts( 'fr' )['pages'] );

		// Now the English term changes: English to French gets another entry, German to French keeps its own.
		$answer = $this->change( self::glossary( 'flower bulb', 'Blumenzwiebel', 'bulbe' ) );

		$this->assertSame( array( 'en', 'de', 'fr' ), $answer['notes_changed'] );
		$this->assertSame( array( 'en', 'de' ), TranslateAgainOffers::all()['fr']['sources'], 'The lists are joined, in display order.' );
		$this->assertSame( 5, TranslateAgainOffers::facts( 'fr' )['pages'] );
		$this->assertSame( array( 'de' ), TranslateAgainOffers::all()['en']['sources'] );
		$this->assertMatchesRegularExpression( '/source_edition=en(,|%2C)de(&|$)/', $this->offer_row( 'fr' )['action']['url'] );

		// An offer stored before the languages were kept counts every translation, and a change joins it as that.
		update_option(
			TranslateAgainOffers::OPTION,
			array(
				'fr' => array(
					'at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'by' => null,
				),
			),
			false
		);
		$this->assertNull( TranslateAgainOffers::all()['fr']['sources'] );
		$this->assertSame( 5, TranslateAgainOffers::facts( 'fr' )['pages'] );
		$this->change( self::glossary( 'flower bulb', 'Zwiebel', 'bulbe' ) );
		$this->assertNull( TranslateAgainOffers::all()['fr']['sources'] );
		$this->assertStringNotContainsString( 'source_edition', $this->offer_row( 'fr' )['action']['url'] );
	}

	public function test_the_filter_for_the_language_of_the_originals_picks_the_right_pages(): void {
		$german_family = $this->listed( array( 'source_edition' => 'de' ) );
		$this->assertCount( 9, $german_family, 'The German originals with their French and English translations.' );
		$this->assertSame( array(), array_values( array_intersect( $german_family, $this->english ) ) );

		$this->assertSame(
			self::sorted( $this->german ),
			$this->listed(
				array(
					'edition'        => 'fr',
					'status'         => 'any',
					'source_edition' => 'de',
				)
			)
		);
		$this->assertSame(
			self::sorted( $this->english ),
			$this->listed(
				array(
					'edition'        => 'fr',
					'status'         => 'any',
					'source_edition' => 'en',
				)
			),
			'The main language is a value like any other.'
		);
		$this->assertSame(
			self::sorted( $this->english, $this->german ),
			$this->listed(
				array(
					'edition'        => 'fr',
					'status'         => 'any',
					'source_edition' => 'en,de',
				)
			)
		);
		$this->assertSame( 'sitechorus_edition_not_found', $this->code( $this->api( 'GET', '/content', array( 'source_edition' => 'xx' ) ) ) );
		$this->assertSame( 'sitechorus_invalid_filter', $this->code( $this->api( 'GET', '/content', array( 'source_edition' => ',' ) ) ) );

		// A run's selection takes the same filter.
		$this->assertSame(
			self::sorted( $this->german ),
			$this->selected_into(
				'fr',
				array(
					'edition'        => 'fr',
					'status'         => 'any',
					'source_edition' => 'de',
				)
			)
		);
		$this->assertSame(
			self::sorted( $this->english ),
			$this->selected_into(
				'fr',
				array(
					'edition'        => 'fr',
					'status'         => 'any',
					'source_edition' => 'en',
				)
			)
		);

		// The Translations screen reads it, the main language included, and keeps it on its way back.
		$registry = new EditionRegistry();
		$filter   = TranslationsFilter::from_args(
			array(
				'edition'        => 'fr',
				'source_edition' => 'de,en',
			),
			$registry
		);
		$this->assertSame( array( 'en', 'de' ), $filter->sources );
		$this->assertSame( 'en,de', $filter->api_filter()['source_edition'] );
		$this->assertStringContainsString( 'source_edition=en,de', $filter->back() );
		$this->assertSame( array( 'en', 'de' ), TranslationsFilter::from_back( $filter->back(), $registry )->sources );
		$this->assertSame(
			'en',
			TranslationsFilter::from_args(
				array(
					'edition'        => 'en',
					'source_edition' => 'de',
				),
				$registry
			)->edition?->id,
			'The versions in the main language of German originals.'
		);
		$this->assertSame( 'de', TranslationsFilter::from_args( array( 'edition' => 'en' ), $registry )->edition?->id, 'Without it the main language is no list of its own.' );
	}

	/**
	 * The originals a run that translates a language again selects with a filter.
	 *
	 * @param string               $edition Edition ID.
	 * @param array<string,string> $filter  Filter.
	 * @return list<int>
	 */
	private function selected_into( string $edition, array $filter ): array {
		$job = $this->start_confirmed(
			array(
				'selection' => array( 'filter' => $filter ),
				'editions'  => array( $edition ),
				'source'    => 'wordpress-ai',
				'again'     => true,
			)
		)['job'];
		$ids = array_map( static fn ( array $item ): int => (int) $item['object']['id'], $this->job( (string) $job['id'] )['items'] );
		sort( $ids );

		return $ids;
	}
}
