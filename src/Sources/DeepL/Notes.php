<?php
/**
 * Which translation notes reach DeepL, per language.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\DeepL;

use SiteChorus\Editions\Edition;
use SiteChorus\Settings\Settings;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Sync\SegmentBatch;
use WP_Error;

/**
 * What DeepL does with a language's translation notes and the glossary,
 * from DeepL's languages as the last key check stored them: whether the
 * target language takes formality, custom instructions and glossaries.
 * The DeepL card and `GET /sources/deepl` (`notes`) say it honestly, per
 * language, from stored facts only:
 *
 * - "For English, DeepL follows your glossary, the form of address and
 *   your other notes."
 * - "For Polish, DeepL follows your glossary and the form of address only:
 *   it has no instructions for Polish."
 * - "For Thai, DeepL follows none of your notes: it has no glossaries,
 *   formal and informal forms or instructions for Thai."
 *
 * The form of address is DeepL's `formality` where the language has
 * formal and informal forms, else one of the instructions.
 *
 * @phpstan-import-type Languages from Account
 * @phpstan-type Facts array{followed:list<string>,not_followed:list<string>,sentence:string,left_out:bool}
 */
final class Notes {

	public const GLOSSARY        = 'glossary';
	public const FORM_OF_ADDRESS = 'form_of_address';
	public const INSTRUCTIONS    = 'instructions';

	/**
	 * What DeepL takes for a target language: formality, custom
	 * instructions and a glossary from the source language. Without a
	 * stored list, only formality, whose `prefer_` values never fail.
	 *
	 * @param string         $target    DeepL's target code.
	 * @param string|null    $source    DeepL's source code, null when DeepL detects it.
	 * @param Languages|null $languages Stored languages.
	 * @return array{formality:bool,instructions:bool,glossary:bool}
	 */
	public static function features( string $target, ?string $source, ?array $languages ): array {
		if ( null === $languages ) {
			return array(
				'formality'    => true,
				'instructions' => false,
				'glossary'     => false,
			);
		}

		$entry = null;

		foreach ( $languages['target'] as $language ) {
			if ( strtoupper( $language['code'] ) === strtoupper( $target ) ) {
				$entry = $language;
				break;
			}
		}

		$source_glossary = false;

		foreach ( $languages['source'] as $language ) {
			if ( null !== $source && strtoupper( $language['code'] ) === strtoupper( $source ) ) {
				$source_glossary = $language['glossary'];
				break;
			}
		}

		return array(
			'formality'    => null !== $entry && $entry['formality'],
			'instructions' => null !== $entry && $entry['instructions'],
			'glossary'     => null !== $entry && $entry['glossary'] && $source_glossary,
		);
	}

	/**
	 * Which of a language's notes DeepL follows, and the sentence that
	 * says so.
	 *
	 * @param Edition        $edition   The language translated into.
	 * @param Edition        $main      The main language, which the glossary's terms are in.
	 * @param Settings       $settings  Settings.
	 * @param Languages|null $languages Stored languages.
	 * @return Facts
	 */
	public static function facts( Edition $edition, Edition $main, Settings $settings, ?array $languages ): array {
		$name = $edition->name;

		if ( null === $languages ) {
			return self::result(
				array(),
				array(),
				/* translators: %s: Language name. */
				sprintf( __( 'Test the key to see which of your notes DeepL follows for %s.', 'sitechorus' ), $name ),
				false
			);
		}

		$target = LanguageCodes::target( $edition->language, $edition->locale, array_column( $languages['target'], 'code' ) );

		if ( null === $target ) {
			/* translators: %s: Language name. */
			return self::result( array(), array(), sprintf( __( 'DeepL does not translate into %s.', 'sitechorus' ), $name ), false );
		}

		$source       = LanguageCodes::source( $main->language, array_column( $languages['source'], 'code' ) );
		$features     = self::features( $target, $source, $languages );
		$note         = $settings->translation_note( $edition->id );
		$form         = is_string( $note['form_of_address'] ?? null ) ? $note['form_of_address'] : 'default';
		$has_terms    = '' !== Glossaries::entries( SegmentBatch::glossary( $settings, $main->id, $edition->id, $main->id ) );
		$glossary     = $has_terms && null !== $source && $features['glossary'];
		$instructions = $features['instructions'];
		$followed     = array();
		$not_followed = array();
		$missing      = array();

		if ( $has_terms ) {
			if ( $glossary ) {
				$followed[] = self::GLOSSARY;
			} else {
				$not_followed[] = self::GLOSSARY;
				$missing[]      = __( 'glossaries', 'sitechorus' );
			}
		}

		if ( null !== Request::formality( $form ) ) {
			if ( $features['formality'] || $instructions ) {
				$followed[] = self::FORM_OF_ADDRESS;
			} else {
				$not_followed[] = self::FORM_OF_ADDRESS;

				$missing[] = __( 'formal and informal forms', 'sitechorus' );
			}
		}

		if ( $instructions ) {
			$followed[] = self::INSTRUCTIONS;
		} else {
			$not_followed[] = self::INSTRUCTIONS;
			$missing[]      = __( 'instructions', 'sitechorus' );
		}

		$left_out = $instructions && Request::instructions( Request::note_lines( TranslationNotes::of_note( $note, $edition ), $features['formality'] ) )['left_out'] > 0;

		return self::result( $followed, $not_followed, self::sentence( $name, $followed, $not_followed, $missing ), $left_out );
	}

	/**
	 * DeepL's languages for text translation, read with a key from its
	 * languages endpoint (`GET /v3/languages?resource=translate_text`, which
	 * replaces the deprecated `/v2/languages`): the target languages with
	 * what each takes (formality, custom instructions, glossaries) and the
	 * source languages. Codes are stored in capitals (`EN-GB`, `ZH-HANS`),
	 * as the translate request takes them. Null when DeepL did not answer
	 * with a list. The call uses no characters.
	 *
	 * @param Client $client Transport.
	 * @param string $key    Key.
	 * @return Languages|null
	 */
	public static function read_languages( Client $client, string $key ): ?array {
		$answer = $client->request( $key, 'GET', '/v3/languages', null, array( 'resource' => 'translate_text' ) );

		if ( $answer instanceof WP_Error || 200 !== $answer['status'] || ! is_array( $answer['data'] ) ) {
			return null;
		}

		$target = array();
		$source = array();

		foreach ( $answer['data'] as $language ) {
			if ( ! is_array( $language ) || ! is_string( $language['lang'] ?? null ) || '' === $language['lang'] ) {
				continue;
			}

			$code     = strtoupper( $language['lang'] );
			$name     = is_string( $language['name'] ?? null ) && '' !== $language['name'] ? $language['name'] : $code;
			$features = is_array( $language['features'] ?? null ) ? $language['features'] : array();
			$glossary = array_key_exists( 'glossary', $features );

			if ( true === ( $language['usable_as_target'] ?? false ) ) {
				$target[] = array(
					'code'         => $code,
					'name'         => $name,
					'formality'    => array_key_exists( 'formality', $features ),
					'instructions' => self::takes_instructions( $features ),
					'glossary'     => $glossary,
				);
			}

			if ( true === ( $language['usable_as_source'] ?? false ) ) {
				$source[] = array(
					'code'     => $code,
					'name'     => $name,
					'glossary' => $glossary,
				);
			}
		}//end foreach

		if ( array() === $target ) {
			return null;
		}

		return array(
			'target'     => $target,
			'source'     => $source,
			'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
	}

	/**
	 * Whether a target language takes custom instructions. DeepL's list
	 * marks them with the feature `style_rules`, which its Languages API
	 * describes as used with the `custom_instructions` and `style_id`
	 * parameters of the translate endpoint, checked on the target language.
	 *
	 * @param array<string,mixed> $features The language's features in DeepL's list.
	 * @return bool
	 */
	private static function takes_instructions( array $features ): bool {
		return array_key_exists( 'style_rules', $features );
	}

	/**
	 * The sentence about a language's notes.
	 *
	 * @param string   $name         Language name.
	 * @param string[] $followed     What DeepL follows.
	 * @phpstan-param list<string> $followed
	 * @param string[] $not_followed What it does not.
	 * @phpstan-param list<string> $not_followed
	 * @param string[] $missing      What DeepL lacks for the language, such as "glossaries".
	 * @phpstan-param list<string> $missing
	 * @return string
	 */
	private static function sentence( string $name, array $followed, array $not_followed, array $missing ): string {
		// "your other notes" only next to the glossary or the form of address.
		$alone = array( self::INSTRUCTIONS ) === array_values( array_unique( array_merge( $followed, $not_followed ) ) );
		$these = self::joined( array_map( static fn ( string $note ): string => $alone ? __( 'your notes', 'sitechorus' ) : self::label( $note ), $followed ) );

		if ( array() === $not_followed ) {
			/* translators: 1: Language name, 2: What DeepL follows, such as "your glossary, the form of address and your other notes". */
			return sprintf( __( 'For %1$s, DeepL follows %2$s.', 'sitechorus' ), $name, $these );
		}

		$lacks = self::either( array() === $missing ? array( __( 'instructions', 'sitechorus' ) ) : $missing );

		if ( array() === $followed ) {
			/* translators: 1: Language name, 2: What DeepL lacks, such as "glossaries or instructions". */
			return sprintf( __( 'For %1$s, DeepL follows none of your notes: it has no %2$s for %1$s.', 'sitechorus' ), $name, $lacks );
		}

		/* translators: 1: Language name, 2: What DeepL follows, such as "the form of address", 3: What DeepL lacks, such as "glossaries or instructions". */
		return sprintf( __( 'For %1$s, DeepL follows %2$s only: it has no %3$s for %1$s.', 'sitechorus' ), $name, $these, $lacks );
	}

	/**
	 * Notes joined with "and": "your glossary and the form of address",
	 * "your glossary, the form of address and your other notes".
	 *
	 * @param string[] $notes Notes, at most three.
	 * @phpstan-param list<string> $notes
	 * @return string
	 */
	private static function joined( array $notes ): string {
		return match ( count( $notes ) ) {
			0 => '',
			1 => $notes[0],
			/* translators: 1: A note, such as "your glossary", 2: Another note, such as "the form of address". */
			2 => sprintf( __( '%1$s and %2$s', 'sitechorus' ), $notes[0], $notes[1] ),
			/* translators: 1: A note, such as "your glossary", 2: Another note, such as "the form of address", 3: A third note, such as "your other notes". */
			default => sprintf( __( '%1$s, %2$s and %3$s', 'sitechorus' ), $notes[0], $notes[1], $notes[2] ),
		};
	}

	/**
	 * Things joined with "or": "glossaries or instructions", "glossaries,
	 * formal and informal forms or instructions".
	 *
	 * @param string[] $things Things.
	 * @phpstan-param list<string> $things
	 * @return string
	 */
	private static function either( array $things ): string {
		return match ( count( $things ) ) {
			1 => $things[0],
			/* translators: 1: A thing, such as "glossaries", 2: Another thing, such as "instructions". */
			2 => sprintf( __( '%1$s or %2$s', 'sitechorus' ), $things[0], $things[1] ),
			/* translators: 1: A thing, such as "glossaries", 2: Another thing, such as "formal and informal forms", 3: A third thing, such as "instructions". */
			default => sprintf( __( '%1$s, %2$s or %3$s', 'sitechorus' ), $things[0], $things[1], $things[2] ),
		};
	}

	/**
	 * What a note is called in the sentence.
	 *
	 * @param string $note `glossary`, `form_of_address` or `instructions`.
	 * @return string
	 */
	private static function label( string $note ): string {
		return match ( $note ) {
			self::GLOSSARY => __( 'your glossary', 'sitechorus' ),
			self::FORM_OF_ADDRESS => __( 'the form of address', 'sitechorus' ),
			default => __( 'your other notes', 'sitechorus' ),
		};
	}

	/**
	 * Facts as data.
	 *
	 * @param string[] $followed     What DeepL follows.
	 * @phpstan-param list<string> $followed
	 * @param string[] $not_followed What it does not.
	 * @phpstan-param list<string> $not_followed
	 * @param string   $sentence     The sentence.
	 * @param bool     $left_out     Whether some instructions do not fit.
	 * @return Facts
	 */
	private static function result( array $followed, array $not_followed, string $sentence, bool $left_out ): array {
		if ( $left_out ) {
			$sentence .= ' ' . __( 'Part of your instructions is left out: DeepL takes at most 10 instructions of up to 300 characters.', 'sitechorus' );
		}

		return array(
			'followed'     => $followed,
			'not_followed' => $not_followed,
			'sentence'     => $sentence,
			'left_out'     => $left_out,
		);
	}
}
