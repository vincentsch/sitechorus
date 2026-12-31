<?php
/**
 * The segment exchange batch.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Settings\Settings;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentBatch;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Tests\Support\SegmentFixtures;

final class SegmentBatchTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	public function test_the_document_carries_segments_with_context_glossary_and_notes(): void {
		$settings = Settings::defaults()
			->with_glossary(
				array(
					array(
						'term'         => 'Hochbeet',
						'translations' => array(
							'en' => 'raised bed',
							'fr' => 'potager surélevé',
						),
						'note'         => 'Never "high bed".',
					),
					array(
						'term'         => 'Kompost',
						'translations' => array( 'fr' => 'compost' ),
						'note'         => '',
					),
				)
			)
			->with_translation_notes(
				array(
					'en' => array(
						'form_of_address' => 'informal',
						'instructions'    => 'Keep plant names in Latin.',
					),
				)
			);

		$document = SegmentBatch::document(
			$this->post(),
			array(
				'kind'  => 'post',
				'id'    => 42,
				'type'  => 'post',
				'url'   => 'https://garden.example/de/beet/',
				'title' => 'Ein Beet',
			),
			$this->edition( 'de', 'de' ),
			$this->edition( 'nl', 'nl' ),
			$settings,
			'de',
			'01JC0000000000000000000000'
		);

		$this->assertSame( 'sitechorus.segments.v1', $document['format'] );
		$this->assertSame( '01JC0000000000000000000000', $document['batch_id'] );
		$this->assertSame( 'de', $document['source_language'] );
		$this->assertSame( 'nl', $document['target_language'] );
		$this->assertSame( 'blocks', $document['content_format'] );
		$this->assertSame( 42, $document['object']['id'] );
		$this->assertSame( array(), $document['glossary'], 'No entry has an nl text.' );
		$this->assertSame(
			array(
				'form_of_address'      => 'default',
				'form_of_address_text' => 'No form of address is set for nl. Use the one the nl pages already use, and keep it the same throughout.',
				'instructions'         => '',
				'lines'                => array(
					'The readers live in many countries, so do not assume they live where the original was written.',
					'Keep the original\'s measurements, and where the readers usually use other units, add the converted value in brackets, for example "5 km (3.1 miles)".',
					'Never convert doses of medicine, lab values or nutrient amounts unless the site\'s instructions ask for it.',
					'When the original states something that holds only in one country, such as a law, health insurance, a public office, a phone number or a price, say which country it applies to, and where it helps, add one short hint for readers elsewhere.',
					'Write numbers, dates and times the way readers of the target language write them.',
				),
			),
			$document['notes'],
			'A language without notes has no form of address of its own, and the sentence says so; its lines are the defaults of a plain tag.'
		);

		$keys = array_column( $document['segments'], 'key' );
		$this->assertSame( array( 'title', 'slug', 'blocks/0/p', 'blocks/1/h2' ), $keys );

		$paragraph = $document['segments'][2];
		$this->assertSame( 'Das <1>Hochbeet</1> füllen.', $paragraph['text'] );
		$this->assertSame( Segment::KIND_PARAGRAPH, $paragraph['kind'] );
		$this->assertMatchesRegularExpression( '/^sha256:[0-9a-f]{64}$/', $paragraph['hash'] );
		$this->assertSame(
			array(
				'field'      => 'content',
				'max_length' => null,
				'before'     => 'ein-beet',
				'after'      => 'Erde',
			),
			$paragraph['context']
		);
		$this->assertNull( $paragraph['existing_translation'] );
		$this->assertNull( $paragraph['target_hash'] );
		$this->assertFalse( $paragraph['locked'] );
		$this->assertNull( $paragraph['status'] );
		$this->assertSame( 200, $document['segments'][1]['context']['max_length'] );
		$this->assertNull( $document['segments'][0]['context']['before'] );

		$english = SegmentBatch::document( $this->post(), $document['object'], $this->edition( 'de', 'de' ), $this->edition( 'en', 'en' ), $settings, 'de' );
		$this->assertSame(
			array(
				array(
					'source' => 'Hochbeet',
					'target' => 'raised bed',
					'note'   => 'Never "high bed".',
				),
			),
			$english['glossary']
		);
		$this->assertSame( 'informal', $english['notes']['form_of_address'] );
		$this->assertSame( 'Keep plant names in Latin.', $english['notes']['instructions'] );
		$this->assertSame( TranslationNotes::lines( $settings->translation_note( 'en' ), $this->edition( 'en', 'en' ) ), $english['notes']['lines'], 'The lines are those of the target language\'s note.' );
		$this->assertSame( 'Address the reader in the informal form.', $english['notes']['lines'][0] );
		$this->assertSame( 'Instructions from the site: Keep plant names in Latin.', end( $english['notes']['lines'] ) );
		$this->assertMatchesRegularExpression( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $english['batch_id'] );

		$this->assertSame(
			array(
				array(
					'source' => 'raised bed',
					'target' => 'potager surélevé',
					'note'   => 'Never "high bed".',
				),
			),
			SegmentBatch::glossary( $settings, 'en', 'fr', 'de' ),
			'From another edition, its text is the source term.'
		);
	}

	public function test_long_neighbours_are_shortened_at_a_word(): void {
		$long    = str_repeat( 'Beete brauchen Pflege. ', 20 );
		$post    = new SegmentedPost( 1, ContentFormat::Html, array( 'content' => SegmentFixtures::segmenter( ContentFormat::Html )->segment( '<p>' . $long . '</p><p>Kurz.</p>' ) ) );
		$context = SegmentBatch::document(
			$post,
			array(
				'kind'  => 'post',
				'id'    => 1,
				'type'  => 'post',
				'url'   => '',
				'title' => '',
			),
			$this->edition( 'de', 'de' ),
			$this->edition( 'en', 'en' ),
			Settings::defaults(),
			'de'
		)['segments'][1]['context'];

		$this->assertStringEndsWith( '…', $context['before'] );
		$this->assertLessThanOrEqual( SegmentBatch::CONTEXT_LENGTH + 1, mb_strlen( $context['before'] ) );
		$cut = mb_substr( $context['before'], 0, -1 );
		$this->assertStringStartsWith( $cut . ' ', $long, 'Cut at a whole word.' );
	}

	public function test_returned_segments_are_accepted_or_rejected_one_by_one(): void {
		$post   = $this->post();
		$hashes = array_column( array_map( static fn ( Segment $segment ): array => $segment->to_array(), $post->segments() ), 'hash', 'key' );

		$result = SegmentBatch::parse(
			$post,
			array(
				'batch_id' => 'x',
				'segments' => array(
					array(
						'key'  => 'blocks/0/p',
						'hash' => $hashes['blocks/0/p'],
						'text' => 'Fill the <1>raised bed</1>.',
					),
					array(
						'key'  => 'blocks/1/h2',
						'hash' => 'sha256:' . str_repeat( '0', 64 ),
						'text' => 'Soil',
					),
					array(
						'key'  => 'title',
						'hash' => $hashes['title'],
						'text' => 'A <1>bed</1>',
					),
					array(
						'key'  => 'slug',
						'hash' => $hashes['slug'],
						'text' => str_repeat( 'b', 201 ),
					),
					array(
						'key'  => 'blocks/9/p',
						'hash' => $hashes['title'],
						'text' => 'Gone',
					),
				),
			)
		);

		$this->assertSame( array( 'blocks/0/p' => 'Fill the <1>raised bed</1>.' ), $result['accepted'] );
		$this->assertSame(
			array(
				array( 'blocks/1/h2', 'sitechorus_source_changed' ),
				array( 'title', 'sitechorus_placeholder_mismatch' ),
				array( 'slug', 'sitechorus_text_too_long' ),
				array( 'blocks/9/p', 'sitechorus_unknown_segment' ),
			),
			array_map( static fn ( array $rejection ): array => array( $rejection['key'], $rejection['code'] ), $result['rejected'] )
		);
		$this->assertSame( $hashes['blocks/1/h2'], $result['rejected'][0]['details']['current_hash'] );

		$list = array(
			array(
				'key'  => 'blocks/0/p',
				'hash' => $hashes['blocks/0/p'],
				'text' => 'Fill the <1>raised bed</1>.',
			),
		);
		$this->assertSame( array( 'blocks/0/p' => 'Fill the <1>raised bed</1>.' ), SegmentBatch::parse( $post, $list )['accepted'], 'A bare list works too.' );
	}

	public function test_a_malformed_return_is_refused_with_every_problem(): void {
		foreach ( array( 'text', array( 'a' => 1 ), array( 'segments' => 'x' ) ) as $returned ) {
			try {
				SegmentBatch::parse( $this->post(), $returned );
				$this->fail( 'Accepted.' );
			} catch ( ServiceError $error ) {
				$this->assertSame( 'sitechorus_invalid_parameter', $error->error_code );
			}
		}

		try {
			SegmentBatch::parse(
				$this->post(),
				array(
					array( 'key' => 'title' ),
					array(
						'key'  => 'slug',
						'hash' => 'h',
						'text' => 't',
					),
					array(
						'key'  => 'slug',
						'hash' => 'h',
						'text' => 't',
					),
				)
			);
			$this->fail( 'Accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( array( 'segments[0]', 'segments[2].key' ), array_column( $error->details['errors'], 'field' ) );
		}
	}

	/**
	 * A small segmented post.
	 *
	 * @return SegmentedPost
	 */
	private function post(): SegmentedPost {
		$segmenter = new PostSegmenter( null, SegmentFixtures::protection(), SegmentFixtures::block_rules() );

		return new SegmentedPost(
			42,
			ContentFormat::Blocks,
			array(
				'title'   => $segmenter->inline_field( 'Ein Beet', 'title', Segment::KIND_TITLE ),
				'slug'    => PostSegmenter::plain_field( 'ein-beet', 'slug', Segment::KIND_SLUG, PostSegmenter::SLUG_LENGTH ),
				'content' => SegmentFixtures::segmenter( ContentFormat::Blocks )->segment( "<!-- wp:paragraph -->\n<p>Das <strong>Hochbeet</strong> füllen.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:heading -->\n<h2>Erde</h2>\n<!-- /wp:heading -->" ),
			)
		);
	}

	/**
	 * An edition.
	 *
	 * @param string $id       ID.
	 * @param string $language Language tag.
	 * @return Edition
	 */
	private function edition( string $id, string $language ): Edition {
		return new Edition( $id, $language, str_replace( '-', '_', $language ), $id, $id, EditionAddress::prefix( $id ) );
	}
}
