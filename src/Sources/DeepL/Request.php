<?php
/**
 * What SiteChorus sends DeepL to translate a chunk, and how it reads the answer.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\DeepL;

use SiteChorus\Sources\SourceFailure;
use SiteChorus\Sources\Submission;
use SiteChorus\Sources\TranslationBatch;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Placeholders;

/**
 * The body of DeepL's text translation (`POST /v2/translate`) for one
 * chunk, and the reading of its answer.
 *
 * - **Markers.** SiteChorus's markers (`<1>…</1>`, `<2/>`) are no valid XML
 *   names, so each becomes an XML element (`<x1>…</x1>`, `<x2/>`), the text
 *   between them is escaped, and DeepL translates with its XML tag
 *   handling, which keeps the elements. The answer is mapped back, and
 *   every part is checked with `Placeholders::check()` (markers and
 *   `max_length`): usable parts are kept, unusable ones reported per part.
 * - **The form of address** becomes `formality`: formal → `prefer_more`,
 *   informal → `prefer_less`, the language's default sends nothing. The
 *   `prefer_` values never fail for a language without formality.
 * - **The page title** is the `context`, which DeepL reads to understand
 *   short texts and neither translates nor counts.
 * - **The other lines of the translation notes** (`TranslationNotes`) are
 *   DeepL's `custom_instructions`, in their order, when the target takes
 *   them: at most 10 of at most 300 characters each. A market's units go
 *   with where the readers live, as one instruction, so a market language
 *   leaves as much room for the site's own instructions as any other. The
 *   site's own instructions are cut at sentence ends to fit; what does not
 *   fit is left out. DeepL takes them together with a glossary. Where the
 *   target has no formal and informal forms, the form of address stays one
 *   of them.
 * - **The glossary** is the ID of the DeepL glossary for the pair
 *   (`Glossaries`), sent only with the source language.
 */
final class Request {

	/**
	 * Most custom instructions in one request.
	 */
	public const MAX_INSTRUCTIONS = 10;

	/**
	 * Most characters of one custom instruction.
	 */
	public const MAX_INSTRUCTION_LENGTH = 300;

	/**
	 * The line of the site's own instructions starts with this
	 * (`TranslationNotes::lines()`).
	 */
	private const SITE_INSTRUCTIONS = 'Instructions from the site: ';

	/**
	 * The XML element a marker becomes.
	 */
	private const ELEMENT = '#<(/?)x([1-9][0-9]{0,3})\s*(/?)>#';

	/**
	 * A text with its markers as XML elements and everything else escaped.
	 *
	 * @param string $text Text with SiteChorus's markers.
	 * @return string
	 */
	public static function to_xml( string $text ): string {
		$xml = '';

		foreach ( Placeholders::pieces( $text ) as $piece ) {
			$xml .= match ( $piece['type'] ) {
				'open' => '<x' . $piece['number'] . '>',
				'close' => '</x' . $piece['number'] . '>',
				'single' => '<x' . $piece['number'] . '/>',
				default => str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $piece['value'] ),
			};
		}

		return $xml;
	}

	/**
	 * A text DeepL sent back, with SiteChorus's markers again and the text
	 * between them unescaped.
	 *
	 * @param string $xml DeepL's text.
	 * @return string
	 */
	public static function from_xml( string $xml ): string {
		$text   = '';
		$offset = 0;

		preg_match_all( self::ELEMENT, $xml, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		foreach ( $matches as $match ) {
			$text  .= self::unescape( substr( $xml, $offset, $match[0][1] - $offset ) );
			$text  .= '<' . $match[1][0] . $match[2][0] . $match[3][0] . '>';
			$offset = $match[0][1] + strlen( $match[0][0] );
		}

		return $text . self::unescape( substr( $xml, $offset ) );
	}

	/**
	 * DeepL's `formality` for a form of address, or null for none.
	 *
	 * @param string $form `formal`, `informal` or `default`.
	 * @return string|null
	 */
	public static function formality( string $form ): ?string {
		return match ( $form ) {
			'formal' => 'prefer_more',
			'informal' => 'prefer_less',
			default => null,
		};
	}

	/**
	 * The lines of a batch's notes that become custom instructions: all
	 * but the form of address where the target has formal and informal
	 * forms, which `formality` asks for, and the market's units joined to
	 * the line before them, where the readers live, as one instruction.
	 *
	 * @param array<mixed> $notes     A batch's `notes`.
	 * @param bool         $formality Whether the target takes `formality`.
	 * @return list<string>
	 */
	public static function note_lines( array $notes, bool $formality = true ): array {
		$lines = TranslationNotes::of_batch( $notes );
		$form  = is_string( $notes['form_of_address'] ?? null ) ? $notes['form_of_address'] : 'default';

		// The form of address comes first when it is set (`TranslationNotes::lines()`).
		if ( $formality && null !== self::formality( $form ) && array() !== $lines ) {
			array_shift( $lines );
		}

		$joined = array();

		foreach ( $lines as $line ) {
			$last = count( $joined ) - 1;

			// The units come right after the readers; together they stay well under DeepL's 300 characters.
			if ( $last >= 0 && in_array( $line, TranslationNotes::UNITS_LINES, true ) && mb_strlen( $joined[ $last ] . ' ' . $line ) <= self::MAX_INSTRUCTION_LENGTH ) {
				$joined[ $last ] .= ' ' . $line;
				continue;
			}

			$joined[] = $line;
		}

		return array_values( $joined );
	}

	/**
	 * The custom instructions that fit DeepL's limits, in order, and how
	 * many sentences of them were left out.
	 *
	 * @param string[] $lines Lines of the notes, without the form of address.
	 * @phpstan-param list<string> $lines
	 * @return array{sent:list<string>,left_out:int}
	 */
	public static function instructions( array $lines ): array {
		$pieces   = array();
		$left_out = 0;

		foreach ( $lines as $line ) {
			if ( mb_strlen( $line ) <= self::MAX_INSTRUCTION_LENGTH ) {
				$pieces[] = $line;
				continue;
			}

			// Long lines are the site's own instructions: cut them at sentence ends.
			$fitted    = self::fit( $line );
			$pieces    = array_merge( $pieces, $fitted['pieces'] );
			$left_out += $fitted['left_out'];
		}

		if ( count( $pieces ) > self::MAX_INSTRUCTIONS ) {
			$left_out += count( $pieces ) - self::MAX_INSTRUCTIONS;
			$pieces    = array_slice( $pieces, 0, self::MAX_INSTRUCTIONS );
		}

		return array(
			'sent'     => $pieces,
			'left_out' => $left_out,
		);
	}

	/**
	 * The body of `POST /v2/translate` for a chunk.
	 *
	 * @param TranslationBatch $batch        Parts, at most one chunk.
	 * @param string           $target       DeepL's target code.
	 * @param string|null      $source       DeepL's source code, null to let DeepL detect it.
	 * @param string|null      $glossary     DeepL's glossary ID, null for none.
	 * @param bool             $instructions Whether the target takes custom instructions.
	 * @param bool             $formality    Whether the target has formal and informal forms; else the form of address is one of the instructions.
	 * @return array<string,mixed>
	 */
	public static function body( TranslationBatch $batch, string $target, ?string $source, ?string $glossary, bool $instructions, bool $formality = true ): array {
		$document = $batch->document;
		$notes    = is_array( $document['notes'] ?? null ) ? $document['notes'] : array();
		$texts    = array();

		foreach ( $batch->segments() as $segment ) {
			$texts[] = self::to_xml( $segment->text );
		}

		$body = array(
			'text'         => $texts,
			'target_lang'  => $target,
			'tag_handling' => 'xml',
		);

		if ( null !== $source ) {
			$body['source_lang'] = $source;
		}

		$title = is_array( $document['object'] ?? null ) && is_string( $document['object']['title'] ?? null ) ? trim( $document['object']['title'] ) : '';

		if ( '' !== $title ) {
			$body['context'] = $title;
		}

		$form = self::formality( is_string( $notes['form_of_address'] ?? null ) ? $notes['form_of_address'] : 'default' );

		if ( null !== $form ) {
			$body['formality'] = $form;
		}

		if ( null !== $glossary && null !== $source ) {
			$body['glossary_id'] = $glossary;
		}

		if ( $instructions ) {
			$sent = self::instructions( self::note_lines( $notes, $formality ) )['sent'];

			if ( array() !== $sent ) {
				$body['custom_instructions'] = $sent;
			}
		}

		return $body;
	}

	/**
	 * Read DeepL's answer: one translation per text, in order, each mapped
	 * back and checked. Usable parts are kept; unusable ones are reported.
	 * An answer without any usable translation failed and counted.
	 *
	 * @param TranslationBatch $batch Parts sent.
	 * @param mixed            $data  DeepL's decoded answer.
	 * @return Submission
	 * @throws SourceFailure When the answer is not usable at all.
	 */
	public static function read_answer( TranslationBatch $batch, mixed $data ): Submission {
		$segments     = $batch->segments();
		$translations = is_array( $data ) && is_array( $data['translations'] ?? null ) ? $data['translations'] : null;

		if ( null === $translations || ! array_is_list( $translations ) || count( $translations ) !== count( $segments ) ) {
			$failure = SourceFailure::charged( 'sitechorus_invalid_answer', __( 'DeepL answered in a form SiteChorus could not read, so nothing was applied.', 'sitechorus' ), array( 'parts' => count( $segments ) ) );
			throw $failure;
		}

		$texts    = array();
		$rejected = array();

		foreach ( $segments as $index => $segment ) {
			$xml = is_array( $translations[ $index ] ) && is_string( $translations[ $index ]['text'] ?? null ) ? $translations[ $index ]['text'] : null;

			if ( null === $xml || ( '' === trim( $xml ) && '' !== trim( $segment->text ) ) ) {
				$rejected[] = array(
					'key'     => $segment->key,
					'code'    => 'sitechorus_invalid_answer',
					/* translators: %s: Segment key. */
					'message' => sprintf( __( 'The answer had no translation for part "%s".', 'sitechorus' ), $segment->key ),
					'details' => array(),
				);
				continue;
			}

			$text = self::from_xml( $xml );

			try {
				Placeholders::check( $segment, $text );
			} catch ( ServiceError $error ) {
				$rejected[] = array(
					'key'     => $segment->key,
					'code'    => $error->error_code,
					'message' => $error->getMessage(),
					'details' => $error->details,
				);
				continue;
			}

			$texts[ $segment->key ] = $text;
		}//end foreach

		if ( array() === $texts && array() !== $rejected ) {
			$first   = $rejected[0];
			$failure = SourceFailure::charged( $first['code'], $first['message'], array( 'rejected' => $rejected ) );
			throw $failure;
		}

		return Submission::completed( $texts, $rejected );
	}

	/**
	 * A long line cut at sentence ends into pieces DeepL takes, each with
	 * the line's label ("Instructions from the site: "), so each piece says
	 * what it is. A sentence too long for a piece is left out.
	 *
	 * @param string $line Line.
	 * @return array{pieces:list<string>,left_out:int}
	 */
	private static function fit( string $line ): array {
		$label     = str_starts_with( $line, self::SITE_INSTRUCTIONS ) ? self::SITE_INSTRUCTIONS : '';
		$sentences = preg_split( '/(?<=[.!?])\s+/u', trim( substr( $line, strlen( $label ) ) ) );
		$pieces    = array();
		$current   = '';
		$left_out  = 0;

		foreach ( is_array( $sentences ) ? $sentences : array() as $sentence ) {
			$sentence = trim( $sentence );

			if ( '' === $sentence ) {
				continue;
			}

			if ( mb_strlen( $label . $sentence ) > self::MAX_INSTRUCTION_LENGTH ) {
				++$left_out;
				continue;
			}

			$joined = '' === $current ? $sentence : $current . ' ' . $sentence;

			if ( mb_strlen( $label . $joined ) <= self::MAX_INSTRUCTION_LENGTH ) {
				$current = $joined;
				continue;
			}

			$pieces[] = $label . $current;
			$current  = $sentence;
		}//end foreach

		if ( '' !== $current ) {
			$pieces[] = $label . $current;
		}

		return array(
			'pieces'   => $pieces,
			'left_out' => $left_out,
		);
	}

	/**
	 * Text between elements, unescaped.
	 *
	 * @param string $text Escaped text.
	 * @return string
	 */
	private static function unescape( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}
}
