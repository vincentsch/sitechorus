<?php
/**
 * What SiteChorus sends DeepL and how it reads the answer: markers as XML
 * elements, formality, context, the glossary, custom instructions within
 * DeepL's limits, and the checks of every returned part.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sources;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sources\DeepL\Glossaries;
use SiteChorus\Sources\DeepL\LanguageCodes;
use SiteChorus\Sources\DeepL\Request;
use SiteChorus\Sources\SourceFailure;
use SiteChorus\Sources\TranslationBatch;
use SiteChorus\Sync\Destination;
use SiteChorus\Sync\Placeholder;
use SiteChorus\Sync\Segment;

final class DeepLRequestTest extends TestCase {

	private const FORMAL = 'Address the reader formally.';

	private const READERS = 'The readers live mainly in Austria.';

	public function test_markers_travel_as_xml_elements_and_come_back_unchanged(): void {
		$text = 'Read <1>the "guide" & tips</1> < here > <2/>.';
		$xml  = Request::to_xml( $text );

		$this->assertSame( 'Read <x1>the "guide" &amp; tips</x1> &lt; here &gt; <x2/>.', $xml );
		$this->assertSame( $text, Request::from_xml( $xml ) );
		$this->assertSame( 'Lies <1>den "Leitfaden" & Tipps</1> < hier > <2/>.', Request::from_xml( 'Lies <x1>den &quot;Leitfaden&quot; &amp; Tipps</x1> &lt; hier &gt; <x2 />.' ) );
	}

	public function test_the_form_of_address_becomes_a_formality_that_never_fails(): void {
		$this->assertSame( 'prefer_more', Request::formality( 'formal' ) );
		$this->assertSame( 'prefer_less', Request::formality( 'informal' ) );
		$this->assertNull( Request::formality( 'default' ) );
	}

	public function test_the_body_carries_the_title_as_context_the_glossary_and_the_other_lines_as_instructions(): void {
		$body = Request::body( self::batch(), 'DE', 'EN', 'g-1', true );

		$this->assertSame( array( 'Hello <x1>world</x1>.', 'A second part.' ), $body['text'] );
		$this->assertSame( 'DE', $body['target_lang'] );
		$this->assertSame( 'EN', $body['source_lang'] );
		$this->assertSame( 'xml', $body['tag_handling'] );
		$this->assertSame( 'Spring garden', $body['context'] );
		$this->assertSame( 'prefer_more', $body['formality'] );
		$this->assertSame( 'g-1', $body['glossary_id'] );
		$this->assertSame( array( self::READERS, 'Instructions from the site: Keep product names in German.' ), $body['custom_instructions'], 'The form of address travels as formality, the rest in order.' );
	}

	public function test_a_target_without_formal_forms_keeps_the_form_of_address_as_an_instruction(): void {
		$body = Request::body( self::batch(), 'PT-BR', 'EN', null, true, false );

		$this->assertSame( array( self::FORMAL, self::READERS, 'Instructions from the site: Keep product names in German.' ), $body['custom_instructions'] );
		$this->assertArrayNotHasKey( 'glossary_id', $body );
	}

	public function test_a_target_without_instructions_gets_none_and_a_glossary_needs_the_source_language(): void {
		$body = Request::body( self::batch(), 'PL', null, 'g-1', false );

		$this->assertArrayNotHasKey( 'custom_instructions', $body );
		$this->assertArrayNotHasKey( 'source_lang', $body );
		$this->assertArrayNotHasKey( 'glossary_id', $body, 'Without the source language DeepL would detect it, so no glossary goes.' );
	}

	public function test_long_site_instructions_are_cut_at_sentence_ends_and_what_does_not_fit_is_left_out(): void {
		$sentence = 'Keep the name of every garden tool in German and explain it once in brackets where it first appears.';
		$long     = 'Instructions from the site: ' . trim( str_repeat( $sentence . ' ', 10 ) );
		$found    = Request::instructions( array( self::READERS, $long ) );

		$this->assertSame( 0, $found['left_out'] );
		$this->assertSame( self::READERS, $found['sent'][0] );

		foreach ( array_slice( $found['sent'], 1 ) as $piece ) {
			$this->assertLessThanOrEqual( Request::MAX_INSTRUCTION_LENGTH, mb_strlen( $piece ) );
			$this->assertStringStartsWith( 'Instructions from the site: Keep the name', $piece, 'Each piece says what it is and starts at a sentence.' );
			$this->assertStringEndsWith( 'appears.', $piece );
		}

		$this->assertSame( 10, substr_count( implode( ' ', $found['sent'] ), $sentence ) );

		// More pieces than DeepL takes: the last ones are left out, and a sentence longer than a piece too.
		$many = Request::instructions( array_merge( array_fill( 0, 9, self::READERS ), array( $long, 'Instructions from the site: ' . str_repeat( 'x', 400 ) . '.' ) ) );

		$this->assertCount( Request::MAX_INSTRUCTIONS, $many['sent'] );
		$this->assertGreaterThan( 0, $many['left_out'] );
	}

	public function test_the_answer_is_mapped_back_and_unusable_parts_are_reported_one_by_one(): void {
		$read = Request::read_answer(
			self::batch(),
			array(
				'translations' => array(
					array(
						'detected_source_language' => 'EN',
						'text'                     => 'Hallo <x1>Welt</x1> &amp; mehr.',
					),
					array(
						'detected_source_language' => 'EN',
						'text'                     => 'Ein zweiter <x7>Teil</x7>.',
					),
				),
			)
		);

		$this->assertSame( array( 'p1' => 'Hallo <1>Welt</1> & mehr.' ), $read->texts );
		$this->assertSame( 'p2', $read->rejected[0]['key'] );
		$this->assertSame( 'sitechorus_placeholder_mismatch', $read->rejected[0]['code'] );
	}

	public function test_an_answer_with_the_wrong_number_of_texts_failed_and_counted(): void {
		try {
			Request::read_answer( self::batch(), array( 'translations' => array( array( 'text' => 'Hallo.' ) ) ) );
			$this->fail( 'An incomplete answer is not usable.' );
		} catch ( SourceFailure $failure ) {
			$this->assertSame( 'sitechorus_invalid_answer', $failure->error_code );
			$this->assertSame( SourceFailure::CHARGED_YES, $failure->charged );
			$this->assertSame( 'DeepL answered in a form SiteChorus could not read, so nothing was applied.', $failure->getMessage() );
		}
	}

	public function test_languages_take_deepls_variant_of_their_locale(): void {
		$targets = array( 'BG', 'DE', 'EN-GB', 'EN-US', 'ES', 'ES-419', 'FR', 'NB', 'PT-BR', 'PT-PT', 'ZH-HANS', 'ZH-HANT' );

		$this->assertSame( 'EN-GB', LanguageCodes::target( 'en-GB', 'en_GB', $targets ) );
		$this->assertSame( 'EN-US', LanguageCodes::target( 'en', 'en_US', $targets ) );
		$this->assertSame( 'EN-GB', LanguageCodes::target( 'en-AU', 'en_AU', $targets ), 'Australian English writes British spelling.' );
		$this->assertSame( 'EN-US', LanguageCodes::target( 'en-CA', 'en_CA', $targets ), 'Without an exact variant, the language\'s default.' );
		$this->assertSame( 'PT-BR', LanguageCodes::target( 'pt-BR', 'pt_BR', $targets ) );
		$this->assertSame( 'PT-PT', LanguageCodes::target( 'pt', 'pt_PT', $targets ) );
		$this->assertSame( 'PT-PT', LanguageCodes::target( 'pt-AO', 'pt_AO', $targets ) );
		$this->assertSame( 'ZH-HANT', LanguageCodes::target( 'zh-TW', 'zh_TW', $targets ) );
		$this->assertSame( 'ZH-HANS', LanguageCodes::target( 'zh', 'zh_CN', $targets ) );
		$this->assertSame( 'ES-419', LanguageCodes::target( 'es-MX', 'es_MX', $targets ) );
		$this->assertSame( 'ES', LanguageCodes::target( 'es', 'es_ES', $targets ) );
		$this->assertSame( 'DE', LanguageCodes::target( 'de-CH', 'de_CH', $targets ) );
		$this->assertSame( 'NB', LanguageCodes::target( 'nb', 'nb_NO', $targets ) );
		$this->assertNull( LanguageCodes::target( 'ga', 'ga', $targets ), 'DeepL does not translate into Irish here.' );

		$this->assertSame( 'PT', LanguageCodes::source( 'pt-BR', array( 'DE', 'EN', 'PT' ) ) );
		$this->assertNull( LanguageCodes::source( 'ga', array( 'DE', 'EN', 'PT' ) ) );
		$this->assertSame( 'zh', LanguageCodes::base( 'zh-Hant' ) );
	}

	public function test_glossary_entries_are_one_tab_separated_line_per_term(): void {
		$this->assertSame(
			"Hochbeet\traised bed\nKompost\tcompost",
			Glossaries::entries(
				array(
					array(
						'source' => ' Hochbeet ',
						'target' => 'raised bed',
						'note'   => 'A garden bed.',
					),
					array(
						'source' => 'Kompost',
						'target' => 'compost',
					),
					array(
						'source' => 'Hochbeet',
						'target' => 'second entry',
					),
					array(
						'source' => 'Leer',
						'target' => '',
					),
					array(
						'source' => "Tab\tTerm",
						'target' => 'tab',
					),
					array(
						'source' => str_repeat( 'ä', 600 ),
						'target' => 'too long for DeepL',
					),
				)
			)
		);
		$this->assertSame( '', Glossaries::entries( array() ) );
	}

	/**
	 * Two parts of a post with a formal German note, readers in Austria and
	 * the site's instructions.
	 *
	 * @return TranslationBatch
	 */
	private static function batch(): TranslationBatch {
		$segments = array(
			new Segment( 'p1', 'paragraph', 'content', 'Hello <1>world</1>.', 'h-p1', 0, 0, Destination::HtmlText, array( 1 => new Placeholder( 1, true, 6, 9, 14, 18, '<b>' ) ) ),
			new Segment( 'p2', 'paragraph', 'content', 'A second part.', 'h-p2', 0, 0, Destination::HtmlText ),
		);

		return TranslationBatch::of(
			array(
				'batch_id'        => 'b-1',
				'source_language' => 'en',
				'target_language' => 'de',
				'source_edition'  => 'en',
				'target_edition'  => 'de',
				'object'          => array(
					'title' => ' Spring garden ',
					'type'  => 'post',
				),
				'segments'        => array(
					array(
						'key'  => 'p1',
						'text' => 'Hello <1>world</1>.',
					),
					array(
						'key'  => 'p2',
						'text' => 'A second part.',
					),
				),
				'glossary'        => array(),
				'notes'           => array(
					'form_of_address' => 'formal',
					'instructions'    => 'Keep product names in German.',
					'lines'           => array( self::FORMAL, self::READERS, 'Instructions from the site: Keep product names in German.' ),
				),
			),
			$segments
		);
	}
}
