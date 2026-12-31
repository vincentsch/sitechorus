<?php
/**
 * What the things an original changed outside its texts are found by.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;

/**
 * Names each change outside the texts for people and agents: the words
 * around a changed link, the first line of a code block, an image's file
 * name, the first text in a section, or the name of anything else.
 */
final class MarkupNames {

	/** Longest name, in characters. */
	private const LENGTH = 80;

	/**
	 * What the original changed outside its texts, with names.
	 *
	 * `words` says whether a name is text a person wrote.
	 *
	 * @param SyncState $state State of the translation.
	 * @return list<array{change:string,what:string,about:string,words:bool}>
	 */
	public static function of( SyncState $state ): array {
		$rows  = array();
		$shown = array();

		foreach ( $state->markup as $change ) {
			if ( MarkupChanges::IMAGE === $change['what'] && null !== $change['source'] ) {
				$shown[ (string) $state->source->content()->enclosing_unit( $change['source'] )?->key ] = true;
			}
		}

		foreach ( $state->markup as $change ) {
			$content = null === $change['source'] ? $state->target?->content() : $state->source->content();
			$part    = $state->part( (string) $change['source'] );
			$unit    = $content?->unit( $change['source'] ?? $change['target'] ?? '' );
			$words   = null !== $part && null !== $part->relinked;
			$there   = null === $change['source'] ? null : $state->target?->content()->unit( (string) $change['target'] );
			$unknown = null === $content || null === $unit || null === $there;
			$images  = $unknown || MarkupChanges::IMAGE !== $change['what'] ? array() : self::new_images( $content, $unit, $state->target->content(), $there );

			if ( ! $unknown && MarkupChanges::LAYOUT === $change['what'] && isset( $shown[ $unit->key ] ) && ImageSettings::are_all_between( $content->frame( $unit ), $state->target->content()->frame( $there ) ) ) {
				// The image has a row of its own.
				continue;
			}

			$rows[] = array(
				'change' => $change['change'],
				'what'   => $change['what'],
				'about'  => match ( true ) {
					$words => self::excerpt( (string) $part?->after ),
					in_array( $change['source'], array( 'title', 'excerpt' ), true ) => self::lost_from( $change['source'], (string) $state->source->field( $change['source'] )?->content ),
					null === $content || null === $unit => '',
					array() !== $images => self::excerpt( self::file_name( $images[0] ) ),
					default => self::name( $content, $unit, $change['what'] ),
				},
				'words'  => $words || MarkupChanges::LAYOUT === $change['what'],
			);
		}//end foreach

		return $rows;
	}

	/**
	 * The first element WordPress took from a title or an excerpt (`LostHtml`).
	 *
	 * @param string $field Field.
	 * @phpstan-param 'title'|'excerpt' $field
	 * @param string $text  The original's.
	 * @return string
	 */
	private static function lost_from( string $field, string $text ): string {
		return explode( ' ', HtmlFiltering::removed_from( Actor::user( 0 ), $text, $field . '_save_pre' )[0] ?? '' )[0];
	}

	/**
	 * What a unit is found by.
	 *
	 * @param SegmentedContent $content Content.
	 * @param Unit             $unit    Unit.
	 * @param string           $what    One of `MarkupChanges`' kinds.
	 * @return string
	 */
	private static function name( SegmentedContent $content, Unit $unit, string $what ): string {
		$markup = $content->fragment( $unit->key );
		$text   = match ( $what ) {
			MarkupChanges::LAYOUT => ( $content->segments_within( $unit )[0]->text ?? '' ),
			MarkupChanges::IMAGE  => self::file_name( self::images( $markup )[0] ?? '' ),
			MarkupChanges::CODE   => trim( (string) preg_replace( '~^(?:`{3,}|\~{3,}).*$~m', '', html_entity_decode( wp_strip_all_tags( $markup ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ),
			default               => (string) preg_replace( '~^core/~', '', $unit->name ),
		};

		return self::excerpt( $text );
	}

	/**
	 * The addresses of the images that a unit of the original shows itself,
	 * outside those inside it, and that the translation's does not.
	 *
	 * @param SegmentedContent $source   The original.
	 * @param Unit             $unit     Its unit.
	 * @param SegmentedContent $target   The translation.
	 * @param Unit             $existing The unit that answers it.
	 * @return list<string>
	 */
	public static function new_images( SegmentedContent $source, Unit $unit, SegmentedContent $target, Unit $existing ): array {
		return array_values( array_diff( self::images( $source->frame( $unit ) ), self::images( $target->frame( $existing ) ) ) );
	}

	/**
	 * The addresses of the images in markup.
	 *
	 * @param string $markup Markup.
	 * @return list<string>
	 */
	private static function images( string $markup ): array {
		preg_match_all( '~(?:<img\b[^>]*?\ssrc=["\']|!\[[^\]]*\]\(\s*<?)([^"\'\s)>]+)~i', $markup, $found );

		return $found[1];
	}

	/**
	 * The file name of an address.
	 *
	 * @param string $address Address.
	 * @return string
	 */
	private static function file_name( string $address ): string {
		return wp_basename( (string) strtok( $address, '?#' ) );
	}

	/**
	 * The start of a text's first line, without markers and the space one
	 * leaves behind.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function excerpt( string $text ): string {
		$line = (string) strtok( (string) preg_replace( '~</?\d+/?>~', '', $text ), "\n" );

		return wp_html_excerpt( trim( (string) preg_replace( '~ {2,}~', ' ', $line ) ), self::LENGTH, '…' );
	}
}
