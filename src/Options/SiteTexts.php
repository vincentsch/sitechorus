<?php
/**
 * The stored site texts of every edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Options;

/**
 * The site texts of the editions other than the main one, stored as one
 * small autoloaded option, `sitechorus_site_texts`:
 * `{ "version": 1, "texts": { "de": { "blogname": "…" } } }`. The main
 * edition reads the real options. Empty values are dropped, and nothing is
 * stored while no edition has a text. Immutable.
 */
final class SiteTexts {

	public const OPTION = 'sitechorus_site_texts';

	public const VERSION = 1;

	/**
	 * Most characters of one text.
	 */
	public const MAX_LENGTH = 1000;

	/**
	 * Most bytes of the stored document.
	 */
	public const MAX_BYTES = 32768;

	/**
	 * The last document read, by its stored form.
	 *
	 * @var array{raw:string,texts:self}|null
	 */
	private static ?array $read = null;

	/**
	 * Create the texts.
	 *
	 * @param array<string,array<string,string>> $texts Edition ID => key => text.
	 */
	public function __construct( private readonly array $texts ) {
	}

	/**
	 * The stored texts. Read from the autoloaded options WordPress already
	 * loaded, so a site without site texts makes no query for them.
	 *
	 * @return self
	 */
	public static function stored(): self {
		$all = wp_load_alloptions();
		$raw = $all[ self::OPTION ] ?? null;

		if ( ! is_string( $raw ) ) {
			return new self( array() );
		}

		if ( null === self::$read || self::$read['raw'] !== $raw ) {
			self::$read = array(
				'raw'   => $raw,
				'texts' => self::from_option( $raw ),
			);
		}

		return self::$read['texts'];
	}

	/**
	 * Texts from a stored value; anything unreadable counts as none.
	 *
	 * @param mixed $stored Stored option value.
	 * @return self
	 */
	public static function from_option( mixed $stored ): self {
		$document = is_string( $stored ) ? json_decode( $stored, true ) : $stored;
		$texts    = array();

		if ( ! is_array( $document ) || self::VERSION !== ( $document['version'] ?? null ) || ! is_array( $document['texts'] ?? null ) ) {
			return new self( array() );
		}

		foreach ( $document['texts'] as $edition => $values ) {
			if ( ! is_string( $edition ) || ! is_array( $values ) ) {
				continue;
			}

			foreach ( $values as $key => $text ) {
				if ( is_string( $key ) && is_string( $text ) && '' !== $text ) {
					$texts[ $edition ][ $key ] = $text;
				}
			}
		}

		return new self( $texts );
	}

	/**
	 * An edition's text, or null when it has none.
	 *
	 * @param string $edition Edition ID.
	 * @param string $key     Site text key.
	 * @return string|null
	 */
	public function text( string $edition, string $key ): ?string {
		return $this->texts[ $edition ][ $key ] ?? null;
	}

	/**
	 * An edition's texts.
	 *
	 * @param string $edition Edition ID.
	 * @return array<string,string>
	 */
	public function of( string $edition ): array {
		return $this->texts[ $edition ] ?? array();
	}

	/**
	 * Every edition's texts.
	 *
	 * @return array<string,array<string,string>> Texts by edition ID and key.
	 */
	public function all(): array {
		return $this->texts;
	}

	/**
	 * The texts with an edition's texts changed: a text sets it, null or an
	 * empty text removes it; keys not named stay.
	 *
	 * @param string                    $edition Edition ID.
	 * @param array<string,string|null> $changes Key => text.
	 * @return self
	 */
	public function with( string $edition, array $changes ): self {
		$texts = $this->texts;

		foreach ( $changes as $key => $text ) {
			if ( null === $text || '' === $text ) {
				unset( $texts[ $edition ][ $key ] );
			} else {
				$texts[ $edition ][ $key ] = $text;
			}
		}

		if ( array() === ( $texts[ $edition ] ?? array() ) ) {
			unset( $texts[ $edition ] );
		}

		return new self( $texts );
	}

	/**
	 * Only the texts of some editions, for example the ones that still exist.
	 *
	 * @param string[] $editions Edition IDs.
	 * @phpstan-param list<string> $editions
	 * @return self
	 */
	public function only( array $editions ): self {
		return new self( array_intersect_key( $this->texts, array_flip( $editions ) ) );
	}

	/**
	 * The keys whose text in an edition differs from another set of texts.
	 *
	 * @param self   $before  Texts before.
	 * @param string $edition Edition ID.
	 * @return list<string>
	 */
	public function changed_keys( self $before, string $edition ): array {
		$keys = array_unique( array_merge( array_keys( $this->of( $edition ) ), array_keys( $before->of( $edition ) ) ) );

		return array_values( array_filter( $keys, fn ( string $key ): bool => $this->text( $edition, $key ) !== $before->text( $edition, $key ) ) );
	}

	/**
	 * Whether no edition has a text.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return array() === $this->texts;
	}

	/**
	 * The stored form.
	 *
	 * @return string
	 */
	public function to_option(): string {
		return (string) wp_json_encode(
			array(
				'version' => self::VERSION,
				'texts'   => (object) $this->texts,
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	/**
	 * Forget the document read in this request.
	 */
	public static function forget(): void {
		self::$read = null;
	}
}
