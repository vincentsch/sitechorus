<?php
/**
 * The original's markup as an update left it.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * What a baseline keeps of the source's markup: the media and link
 * addresses outside its texts, and a short hash of every unit's frame (its
 * markup without texts and without the units inside it).
 *
 * A translation starts as a copy of its original. What it has and the
 * original neither has nor had when the translation was last updated is a
 * person's: an image exchanged for one in the language, another link on a
 * button, a paragraph aligned otherwise. An update leaves that alone.
 *
 * The outline says which markup the original had where, so an update can
 * tell what the original changed around its texts and carry it over.
 *
 * `lost` names the fields WordPress took HTML from when it saved the
 * translation (`LostHtml`), until an update put that back.
 */
final class KnownMarkup {

	/**
	 * Create the record.
	 *
	 * @param string[]             $media   Media and link addresses (`ShownMedia`).
	 * @param string[]             $frames  Hashes of frames.
	 * @param Outline|null         $outline The source's markup part by part, null when nobody noted it.
	 * @param array<string,string> $lost    Hashes of the translation's fields that lack HTML WordPress took, by `title`, `excerpt` and `content`.
	 * @phpstan-param list<string> $media
	 * @phpstan-param list<string> $frames
	 */
	public function __construct( public readonly array $media, public readonly array $frames, public readonly ?Outline $outline = null, public readonly array $lost = array() ) {
	}

	/**
	 * What to keep after an update: what the source has now, and what it had
	 * before that the translation still has. SiteChorus follows texts, so an
	 * image the original dropped on its own stays in the translation, but it
	 * is still not a person's.
	 *
	 * @param SegmentedContent      $source      The source.
	 * @param SegmentedContent|null $translation The translation as written.
	 * @param self|null             $before      What the previous baseline kept.
	 * @param Outline|null          $outline     The source's markup part by part, as far as the translation answers it.
	 * @param array<string,string>  $lost        Hashes of the translation's fields that lack HTML WordPress took.
	 * @return self
	 */
	public static function of( SegmentedContent $source, ?SegmentedContent $translation = null, ?self $before = null, ?Outline $outline = null, array $lost = array() ): self {
		$media  = self::media( $source );
		$frames = self::frames( $source );

		if ( null !== $translation && null !== $before ) {
			$media  = array_merge( $media, ShownMedia::without( array_values( array_intersect( $before->media, self::media( $translation ) ) ), $media ) );
			$frames = array_values( array_unique( array_merge( $frames, array_intersect( $before->frames, self::frames( $translation ) ) ) ) );
		}

		return new self( $media, $frames, $outline, $lost );
	}

	/**
	 * Whether a unit's frame is the source's.
	 *
	 * @param string $frame Frame.
	 * @return bool
	 */
	public function has_frame( string $frame ): bool {
		return in_array( self::hash( $frame ), $this->frames, true );
	}

	/**
	 * Stored form.
	 *
	 * @return array{media:list<string>,frames:list<string>,outline:array<string,mixed>|null,lost?:array<string,string>}
	 */
	public function to_array(): array {
		return array(
			'media'   => $this->media,
			'frames'  => $this->frames,
			'outline' => $this->outline?->to_array(),
		) + ( array() === $this->lost ? array() : array( 'lost' => $this->lost ) );
	}

	/**
	 * From the stored form, null when there is none.
	 *
	 * @param mixed $data Stored form.
	 * @return self|null
	 */
	public static function from_array( mixed $data ): ?self {
		if ( ! is_array( $data ) || ! is_array( $data['media'] ?? null ) || ! is_array( $data['frames'] ?? null ) ) {
			return null;
		}

		return new self( array_values( array_filter( $data['media'], 'is_string' ) ), array_values( array_filter( $data['frames'], 'is_string' ) ), Outline::from_array( $data['outline'] ?? null ), array_filter( is_array( $data['lost'] ?? null ) ? $data['lost'] : array(), 'is_string' ) );
	}

	/**
	 * Media and link addresses of content.
	 *
	 * @param SegmentedContent $content Content.
	 * @return list<string>
	 */
	private static function media( SegmentedContent $content ): array {
		return array_merge( ShownMedia::in( $content->content ), ShownMedia::links( $content->without_texts() ) );
	}

	/**
	 * Hashes of the frames in content.
	 *
	 * @param SegmentedContent $content Content.
	 * @return list<string>
	 */
	private static function frames( SegmentedContent $content ): array {
		$frames = array();

		foreach ( $content->units() as $unit ) {
			$frames[ $content->frame( $unit ) ] = true;
		}

		return array_map( static fn ( int|string $frame ): string => self::hash( (string) $frame ), array_keys( $frames ) );
	}

	/**
	 * A short hash of markup.
	 *
	 * @param string $markup Markup.
	 * @return string
	 */
	public static function hash( string $markup ): string {
		return substr( hash( 'sha256', $markup ), 0, 16 );
	}
}
