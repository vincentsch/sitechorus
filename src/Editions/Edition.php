<?php
/**
 * One edition of the site.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editions;

/**
 * An edition: one language version of the site, optionally with a market.
 * Immutable; `with()` returns a changed copy. EditionValidator checks the
 * values before an edition is stored.
 *
 * `auto_translate_new` is the language's automatic translation of new pages
 * and posts (`Jobs\AutoTranslations`): the source that translates them, the
 * WordPress user who turned it on and since when, or null when it is off.
 * It is stored only while it is on, so a document without it reads as off.
 *
 * @phpstan-type PreviousAddress array{mode:string,prefix?:string,domain?:string,until:string}
 * @phpstan-type AutoTranslateNew array{source:string,by:int,since:string}
 */
final class Edition {

	public const STATE_HIDDEN = 'hidden';
	public const STATE_LIVE   = 'live';
	public const STATES       = array( self::STATE_HIDDEN, self::STATE_LIVE );

	public const DIRECTIONS = array( 'ltr', 'rtl' );

	public const CONTENT_POLICIES = array( 'hide', 'fallback', 'market_pages' );
	public const UPDATE_PUBLISH   = 'publish';
	public const UPDATE_DRAFT     = 'draft';
	public const UPDATE_FLAG_ONLY = 'flag_only';
	public const UPDATE_RULES     = array( self::UPDATE_PUBLISH, self::UPDATE_DRAFT, self::UPDATE_FLAG_ONLY );

	/**
	 * Most previous addresses kept per edition.
	 */
	public const PREVIOUS_ADDRESSES_LIMIT = 5;

	/**
	 * Create an edition.
	 *
	 * @param string                   $id               Stable slug, never changes.
	 * @param string                   $language         BCP 47 tag.
	 * @param string                   $locale           WordPress locale.
	 * @param string                   $name             Name in the site's language.
	 * @param string                   $native_name      Name in the edition's own language.
	 * @param EditionAddress           $address          Where the edition lives.
	 * @param string                   $direction        `ltr` or `rtl`.
	 * @param string                   $state            `hidden` or `live`.
	 * @param int                      $order            Display order.
	 * @param string|null              $fallback_locale  Locale for missing translation files.
	 * @param string|null              $fallback_edition Edition used when content is missing.
	 * @param string|null              $flag             Flag code.
	 * @param array<string,mixed>|null $market           Market data, null for a plain language.
	 * @param string                   $content_policy   How missing content behaves.
	 * @param string                   $update_rule      How automatic updates are saved.
	 * @param array|null               $auto_translate_new Automatic translation of new pages and posts, null when off.
	 * @phpstan-param AutoTranslateNew|null $auto_translate_new
	 * @param array                    $previous_addresses Earlier prefixes and domains, newest first; requests there redirect.
	 * @phpstan-param list<PreviousAddress> $previous_addresses
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $language,
		public readonly string $locale,
		public readonly string $name,
		public readonly string $native_name,
		public readonly EditionAddress $address,
		public readonly string $direction = 'ltr',
		public readonly string $state = self::STATE_HIDDEN,
		public readonly int $order = 0,
		public readonly ?string $fallback_locale = null,
		public readonly ?string $fallback_edition = null,
		public readonly ?string $flag = null,
		public readonly ?array $market = null,
		public readonly string $content_policy = 'hide',
		public readonly string $update_rule = 'publish',
		public readonly ?array $auto_translate_new = null,
		public readonly array $previous_addresses = array()
	) {
	}

	/**
	 * Build from stored data. Stored documents were validated when saved.
	 *
	 * @param array<mixed> $data Stored edition.
	 * @return self
	 */
	public static function from_array( array $data ): self {
		$string = static fn ( string $key, string $fallback = '' ): string => is_string( $data[ $key ] ?? null ) ? $data[ $key ] : $fallback;
		$maybe  = static fn ( string $key ): ?string => is_string( $data[ $key ] ?? null ) && '' !== $data[ $key ] ? $data[ $key ] : null;

		$name = $string( 'name', $string( 'id' ) );

		return new self(
			$string( 'id' ),
			$string( 'language' ),
			$string( 'locale' ),
			$name,
			$string( 'native_name', $name ),
			EditionAddress::from_array( is_array( $data['address'] ?? null ) ? $data['address'] : array() ),
			$string( 'direction', 'ltr' ),
			$string( 'state', self::STATE_HIDDEN ),
			is_int( $data['order'] ?? null ) ? $data['order'] : 0,
			$maybe( 'fallback_locale' ),
			$maybe( 'fallback_edition' ),
			$maybe( 'flag' ),
			is_array( $data['market'] ?? null ) ? $data['market'] : null,
			$string( 'content_policy', 'hide' ),
			$string( 'update_rule', 'publish' ),
			self::auto_translate_new_from( $data['auto_translate_new'] ?? null ),
			self::previous_addresses_from( $data['previous_addresses'] ?? null )
		);
	}

	/**
	 * The stored automatic translation of new pages and posts: complete with
	 * a source, a person and a time, else off (null).
	 *
	 * @param mixed $value Stored value.
	 * @return AutoTranslateNew|null
	 */
	public static function auto_translate_new_from( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! is_string( $value['source'] ?? null ) || '' === $value['source'] || ! is_int( $value['by'] ?? null ) || $value['by'] < 1 || ! is_string( $value['since'] ?? null ) ) {
			return null;
		}

		return array(
			'source' => $value['source'],
			'by'     => $value['by'],
			'since'  => $value['since'],
		);
	}

	/**
	 * Stored previous addresses; malformed entries are left out.
	 *
	 * @param mixed $value Stored value.
	 * @return list<PreviousAddress>
	 */
	public static function previous_addresses_from( mixed $value ): array {
		$addresses = array();

		foreach ( is_array( $value ) ? $value : array() as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['until'] ?? null ) ) {
				continue;
			}

			$mode = $entry['mode'] ?? '';

			if ( EditionAddress::PREFIX === $mode && is_string( $entry['prefix'] ?? null ) && '' !== $entry['prefix'] ) {
				$addresses[] = array(
					'mode'   => $mode,
					'prefix' => $entry['prefix'],
					'until'  => $entry['until'],
				);
			} elseif ( EditionAddress::DOMAIN === $mode && is_string( $entry['domain'] ?? null ) && '' !== $entry['domain'] ) {
				$addresses[] = array(
					'mode'   => $mode,
					'domain' => $entry['domain'],
					'until'  => $entry['until'],
				);
			}
		}//end foreach

		return array_slice( $addresses, 0, self::PREVIOUS_ADDRESSES_LIMIT );
	}

	/**
	 * The edition as plain data, in the documented field order.
	 * `auto_translate_new` is there only while it is on.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		$data = array(
			'id'               => $this->id,
			'language'         => $this->language,
			'locale'           => $this->locale,
			'fallback_locale'  => $this->fallback_locale,
			'name'             => $this->name,
			'native_name'      => $this->native_name,
			'direction'        => $this->direction,
			'address'          => $this->address->to_array(),
			'fallback_edition' => $this->fallback_edition,
			'state'            => $this->state,
			'flag'             => $this->flag,
			'market'           => $this->market,
			'content_policy'   => $this->content_policy,
			'update_rule'      => $this->update_rule,
		);

		if ( null !== $this->auto_translate_new ) {
			$data['auto_translate_new'] = $this->auto_translate_new;
		}

		return $data + array(
			'order'              => $this->order,
			'previous_addresses' => $this->previous_addresses,
		);
	}

	/**
	 * A copy with some fields changed.
	 *
	 * @param array<string,mixed> $changes Field names to new values, as in to_array().
	 * @return self
	 */
	public function with( array $changes ): self {
		$data = array_merge( $this->to_array(), $changes );

		if ( $data['address'] instanceof EditionAddress ) {
			$data['address'] = $data['address']->to_array();
		}

		return self::from_array( $data );
	}

	/**
	 * Whether visitors can see the edition.
	 *
	 * @return bool
	 */
	public function is_live(): bool {
		return self::STATE_LIVE === $this->state;
	}
}
