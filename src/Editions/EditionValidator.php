<?php
/**
 * Validation of editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editions;

use SiteChorus\Support\ServiceError;

/**
 * Turns input into editions and checks the rules every editions document
 * keeps. Errors carry stable codes and plain sentences, so the API and
 * WP-CLI pass them through unchanged.
 */
final class EditionValidator {

	/**
	 * Longest edition ID.
	 */
	public const MAX_ID_LENGTH = 20;

	/**
	 * IDs that would collide with query arguments such as `edition=all`.
	 */
	private const RESERVED_IDS = array( 'all', 'none', 'default' );

	/**
	 * Prefixes that would hide WordPress's own addresses.
	 */
	private const RESERVED_PREFIXES = array( 'feed', 'page', 'embed', 'comments', 'trackback', 'xmlrpc' );

	/**
	 * Input fields an edition accepts. `auto_translate_new` is not one of
	 * them: only `EditionService::update()` changes it, with its own checks,
	 * and every other change keeps it (`parse()`).
	 */
	private const FIELDS = array( 'id', 'language', 'locale', 'fallback_locale', 'name', 'native_name', 'direction', 'address', 'fallback_edition', 'state', 'flag', 'market', 'content_policy', 'update_rule', 'order' );

	/**
	 * Problems found so far.
	 *
	 * @var list<array{code:string,field:string,message:string}>
	 */
	private array $errors = array();

	/**
	 * Build an edition from input, on top of an existing edition for updates.
	 *
	 * @param array<string,mixed> $input    Fields to set.
	 * @param Edition|null        $existing Edition being updated, null when creating.
	 * @return Edition
	 * @throws ServiceError When a field is invalid.
	 */
	public static function edition_from_input( array $input, ?Edition $existing = null ): Edition {
		$validator = new self();
		$edition   = $validator->parse( $input, $existing );

		$validator->throw_if_invalid();

		return $edition;
	}

	/**
	 * Check the rules that involve several editions.
	 *
	 * @param EditionsDocument $document Document to check.
	 * @throws ServiceError When a rule is broken.
	 */
	public static function check_document( EditionsDocument $document ): void {
		$validator = new self();
		$validator->document_rules( $document );
		$validator->throw_if_invalid();
	}

	/**
	 * Whether a string is a well-formed BCP 47 language tag. Primary language
	 * subtags have two or three letters; the longer forms the syntax reserves
	 * are not used by any language.
	 *
	 * @param string $tag Tag.
	 * @return bool
	 */
	public static function is_language_tag( string $tag ): bool {
		$language  = '[a-z]{2,3}(?:-[a-z]{3}){0,3}';
		$script    = '(?:-[a-z]{4})?';
		$region    = '(?:-(?:[a-z]{2}|[0-9]{3}))?';
		$variant   = '(?:-(?:[a-z0-9]{5,8}|[0-9][a-z0-9]{3}))*';
		$extension = '(?:-[0-9a-wy-z](?:-[a-z0-9]{2,8})+)*';
		$private   = '(?:-x(?:-[a-z0-9]{1,8})+)?';

		return 1 === preg_match( "/^{$language}{$script}{$region}{$variant}{$extension}{$private}$/i", $tag );
	}

	/**
	 * A language tag in its usual letter case: `de-AT`, `zh-Hant-TW`.
	 *
	 * @param string $tag Well-formed tag.
	 * @return string
	 */
	public static function canonical_language_tag( string $tag ): string {
		$parts = explode( '-', strtolower( $tag ) );

		foreach ( $parts as $index => $part ) {
			if ( 0 === $index || 'x' === ( $parts[ $index - 1 ] ?? '' ) ) {
				continue;
			}

			if ( 4 === strlen( $part ) && ctype_alpha( $part ) ) {
				$parts[ $index ] = ucfirst( $part );
			} elseif ( 2 === strlen( $part ) && ctype_alpha( $part ) ) {
				$parts[ $index ] = strtoupper( $part );
			}
		}

		return implode( '-', $parts );
	}

	/**
	 * Whether a string is a valid edition ID: lowercase letters and digits
	 * with at least one letter, joined by single hyphens, at most 20
	 * characters, and not reserved. The one check every new ID passes
	 * (creating a language, the Polylang import's planner and its rename of
	 * the main language). The letter keeps an ID from ever being all
	 * digits, which PHP would turn into an integer array key wherever data
	 * is kept per language.
	 *
	 * @param string $id ID.
	 * @return bool
	 */
	public static function is_valid_id( string $id ): bool {
		return strlen( $id ) <= self::MAX_ID_LENGTH
			&& 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $id )
			&& 1 === preg_match( '/[a-z]/', $id )
			&& ! in_array( $id, self::RESERVED_IDS, true );
	}

	/**
	 * The sentence that states the ID rule, for every refusal of an ID.
	 *
	 * @return string
	 */
	public static function id_rule(): string {
		return sprintf(
			/* translators: %d: Maximum number of characters. */
			__( 'The language ID must be lowercase letters and numbers with at least one letter, optionally joined by hyphens, at most %d characters, for example "de" or "de-at". "all", "none" and "default" are reserved.', 'sitechorus' ),
			self::MAX_ID_LENGTH
		);
	}

	/**
	 * Parse and check every field.
	 *
	 * @param array<string,mixed> $input    Input.
	 * @param Edition|null        $existing Edition being updated.
	 * @return Edition
	 */
	private function parse( array $input, ?Edition $existing ): Edition {
		foreach ( array_keys( $input ) as $field ) {
			if ( ! in_array( $field, self::FIELDS, true ) ) {
				$this->error(
					'sitechorus_unknown_field',
					(string) $field,
					/* translators: %s: Field name. */
					sprintf( __( 'Languages have no field called "%s".', 'sitechorus' ), (string) $field )
				);
			}
		}

		$id       = $this->parse_id( $input, $existing );
		$language = $this->parse_language( $input, $existing );
		$name     = $this->parse_name( $input, 'name', $existing?->name );

		return new Edition(
			$id,
			$language,
			$this->parse_locale( $input, 'locale', $existing?->locale, true ) ?? '',
			$name,
			$this->parse_name( $input, 'native_name', $existing->native_name ?? $name ),
			$this->parse_address( $input, $existing, $id ),
			$this->parse_choice( $input, 'direction', Edition::DIRECTIONS, $existing->direction ?? SiteLanguage::direction( $language ) ),
			$this->parse_choice( $input, 'state', Edition::STATES, $existing->state ?? Edition::STATE_HIDDEN ),
			$this->parse_order( $input, $existing->order ?? 0 ),
			$this->parse_locale( $input, 'fallback_locale', $existing?->fallback_locale, false ),
			$this->parse_fallback_edition( $input, $existing, $id ),
			$this->parse_flag( $input, $existing?->flag ),
			$this->parse_market( $input, $existing?->market ),
			$this->parse_choice( $input, 'content_policy', Edition::CONTENT_POLICIES, $existing->content_policy ?? 'hide' ),
			$this->parse_choice( $input, 'update_rule', Edition::UPDATE_RULES, $existing->update_rule ?? 'publish' ),
			// Kept as it is, with who turned it on and since when, whatever else changes.
			$existing?->auto_translate_new,
			$existing->previous_addresses ?? array()
		);
	}

	/**
	 * The ID. Required when creating, unchangeable when updating.
	 *
	 * @param array<string,mixed> $input    Input.
	 * @param Edition|null        $existing Edition being updated.
	 * @return string
	 */
	private function parse_id( array $input, ?Edition $existing ): string {
		if ( null !== $existing ) {
			if ( array_key_exists( 'id', $input ) && $input['id'] !== $existing->id ) {
				$this->error( 'sitechorus_edition_id_immutable', 'id', __( 'The ID of a language never changes. Add a new language instead.', 'sitechorus' ) );
			}

			return $existing->id;
		}

		$id = is_string( $input['id'] ?? null ) ? trim( $input['id'] ) : '';

		if ( ! self::is_valid_id( $id ) ) {
			$this->error( 'sitechorus_invalid_edition_id', 'id', self::id_rule() );
		}

		return $id;
	}

	/**
	 * The BCP 47 language tag.
	 *
	 * @param array<string,mixed> $input    Input.
	 * @param Edition|null        $existing Edition being updated.
	 * @return string
	 */
	private function parse_language( array $input, ?Edition $existing ): string {
		if ( ! array_key_exists( 'language', $input ) && null !== $existing ) {
			return $existing->language;
		}

		$language = is_string( $input['language'] ?? null ) ? trim( $input['language'] ) : '';

		if ( ! self::is_language_tag( $language ) ) {
			$this->error( 'sitechorus_invalid_language', 'language', __( 'The language tag is not valid. Use a tag like "de", "de-AT" or "pt-BR".', 'sitechorus' ) );
			return $language;
		}

		return self::canonical_language_tag( $language );
	}

	/**
	 * A WordPress locale.
	 *
	 * @param array<string,mixed> $input    Input.
	 * @param string              $field    `locale` or `fallback_locale`.
	 * @param string|null         $current  Current value.
	 * @param bool                $required Whether a value is required.
	 * @return string|null
	 */
	private function parse_locale( array $input, string $field, ?string $current, bool $required ): ?string {
		if ( ! array_key_exists( $field, $input ) && ( null !== $current || ! $required ) ) {
			return $current;
		}

		$locale = is_string( $input[ $field ] ?? null ) ? trim( $input[ $field ] ) : '';

		if ( '' === $locale && ! $required ) {
			return null;
		}

		if ( ! SiteLanguage::is_valid_locale( $locale ) ) {
			$this->error( 'sitechorus_invalid_locale', $field, __( 'WordPress has no language files with this name. Use a name like "de_DE", "pt_BR" or "ja".', 'sitechorus' ) );
		}

		return $locale;
	}

	/**
	 * A name.
	 *
	 * @param array<string,mixed> $input   Input.
	 * @param string              $field   `name` or `native_name`.
	 * @param string|null         $current Current value or default.
	 * @return string
	 */
	private function parse_name( array $input, string $field, ?string $current ): string {
		if ( ! array_key_exists( $field, $input ) && null !== $current ) {
			return $current;
		}

		$name = is_string( $input[ $field ] ?? null ) ? trim( $input[ $field ] ) : '';

		if ( '' === $name && 'native_name' === $field && null !== $current ) {
			return $current;
		}

		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name );

		if ( '' === $name || $length > 100 || 1 === preg_match( '/[<>\x00-\x1F\x7F]/', $name ) ) {
			$this->error( 'sitechorus_invalid_name', $field, __( 'Names must be between 1 and 100 characters, without "<" or ">".', 'sitechorus' ) );
		}

		return $name;
	}

	/**
	 * The address. A prefix defaults to the edition ID.
	 *
	 * @param array<string,mixed> $input    Input.
	 * @param Edition|null        $existing Edition being updated.
	 * @param string              $id       Edition ID.
	 * @return EditionAddress
	 */
	private function parse_address( array $input, ?Edition $existing, string $id ): EditionAddress {
		if ( ! array_key_exists( 'address', $input ) ) {
			if ( null !== $existing ) {
				return $existing->address;
			}

			// A new edition without an address lives at the prefix of its ID, which must be a usable prefix too.
			$input['address'] = array(
				'mode'   => EditionAddress::PREFIX,
				'prefix' => $id,
			);
		}

		$address = $input['address'];
		$mode    = is_array( $address ) && is_string( $address['mode'] ?? null ) ? $address['mode'] : '';

		if ( ! is_array( $address ) || ! in_array( $mode, EditionAddress::MODES, true ) ) {
			$this->error( 'sitechorus_invalid_address', 'address', __( 'Choose where the language lives: at the main address, with a prefix such as /de/, or on its own domain.', 'sitechorus' ) );
			return EditionAddress::prefix( $id );
		}

		if ( EditionAddress::PREFIX === $mode ) {
			$prefix = is_string( $address['prefix'] ?? null ) ? strtolower( trim( $address['prefix'], " \t/" ) ) : $id;

			if ( ! self::is_valid_prefix( $prefix ) ) {
				$this->error( 'sitechorus_invalid_prefix', 'address.prefix', __( 'The prefix must be lowercase letters and numbers, optionally joined by hyphens, for example "de". It cannot start with "wp-" or be a word WordPress uses in addresses, such as "feed" or "page".', 'sitechorus' ) );
			}

			return EditionAddress::prefix( $prefix );
		}

		if ( EditionAddress::DOMAIN === $mode ) {
			$domain = is_string( $address['domain'] ?? null ) ? strtolower( trim( $address['domain'] ) ) : '';

			if ( ! self::is_valid_domain( $domain ) ) {
				$this->error( 'sitechorus_invalid_domain', 'address.domain', __( 'The domain must be a host name like "example.de", without "https://" or a path.', 'sitechorus' ) );
			}

			return EditionAddress::domain( $domain );
		}

		return EditionAddress::root();
	}

	/**
	 * One of a fixed set of values.
	 *
	 * @param array<string,mixed> $input   Input.
	 * @param string              $field   Field.
	 * @param string[]            $allowed Allowed values.
	 * @phpstan-param list<string> $allowed
	 * @param string              $current Current value or default.
	 * @return string
	 */
	private function parse_choice( array $input, string $field, array $allowed, string $current ): string {
		if ( ! array_key_exists( $field, $input ) ) {
			return $current;
		}

		$value = $input[ $field ];

		if ( ! is_string( $value ) || ! in_array( $value, $allowed, true ) ) {
			$this->error(
				'sitechorus_invalid_' . $field,
				$field,
				/* translators: 1: Field name, 2: Allowed values separated by commas. */
				sprintf( __( 'The field "%1$s" must be one of: %2$s.', 'sitechorus' ), $field, implode( ', ', $allowed ) )
			);
			return $current;
		}

		return $value;
	}

	/**
	 * Display order.
	 *
	 * @param array<string,mixed> $input   Input.
	 * @param int                 $current Current value.
	 * @return int
	 */
	private function parse_order( array $input, int $current ): int {
		if ( ! array_key_exists( 'order', $input ) ) {
			return $current;
		}

		$order = $input['order'];

		if ( is_string( $order ) && ctype_digit( $order ) ) {
			$order = (int) $order;
		}

		if ( ! is_int( $order ) || $order < 0 || $order > 10000 ) {
			$this->error( 'sitechorus_invalid_order', 'order', __( 'The order must be a whole number from 0 to 10000.', 'sitechorus' ) );
			return $current;
		}

		return $order;
	}

	/**
	 * Fallback edition ID. Existence and cycles are document rules.
	 *
	 * @param array<string,mixed> $input    Input.
	 * @param Edition|null        $existing Edition being updated.
	 * @param string              $id       Edition ID.
	 * @return string|null
	 */
	private function parse_fallback_edition( array $input, ?Edition $existing, string $id ): ?string {
		if ( ! array_key_exists( 'fallback_edition', $input ) ) {
			return $existing?->fallback_edition;
		}

		$fallback = $input['fallback_edition'];

		if ( null === $fallback || '' === $fallback ) {
			return null;
		}

		if ( ! is_string( $fallback ) || ! self::is_valid_id( $fallback ) ) {
			$this->error( 'sitechorus_fallback_edition_not_found', 'fallback_edition', __( 'The fallback language must be the ID of another language.', 'sitechorus' ) );
			return null;
		}

		if ( $fallback === $id ) {
			$this->error( 'sitechorus_fallback_cycle', 'fallback_edition', __( 'A language cannot be its own fallback.', 'sitechorus' ) );
		}

		return $fallback;
	}

	/**
	 * Optional flag code.
	 *
	 * @param array<string,mixed> $input   Input.
	 * @param string|null         $current Current value.
	 * @return string|null
	 */
	private function parse_flag( array $input, ?string $current ): ?string {
		if ( ! array_key_exists( 'flag', $input ) ) {
			return $current;
		}

		$flag = $input['flag'];

		if ( null === $flag || '' === $flag ) {
			return null;
		}

		$flag = is_string( $flag ) ? strtolower( trim( $flag ) ) : '';

		if ( 1 !== preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $flag ) || strlen( $flag ) > 16 ) {
			$this->error( 'sitechorus_invalid_flag', 'flag', __( 'The flag must be a short code like "de" or "gb-sct".', 'sitechorus' ) );
		}

		return $flag;
	}

	/**
	 * Market data: null for a plain language, otherwise country, currency,
	 * units and free data. Stored as data only.
	 *
	 * @param array<string,mixed>      $input   Input.
	 * @param array<string,mixed>|null $current Current value.
	 * @return array<string,mixed>|null
	 */
	private function parse_market( array $input, ?array $current ): ?array {
		if ( ! array_key_exists( 'market', $input ) ) {
			return $current;
		}

		$market = $input['market'];

		if ( null === $market ) {
			return null;
		}

		if ( ! is_array( $market ) || array() !== array_diff( array_keys( $market ), array( 'country', 'currency', 'units', 'data' ) ) ) {
			$this->error( 'sitechorus_invalid_market', 'market', __( 'Market data has the fields "country", "currency", "units" and "data", or is empty for a plain language.', 'sitechorus' ) );
			return null;
		}

		$country  = is_string( $market['country'] ?? null ) ? strtoupper( trim( $market['country'] ) ) : '';
		$currency = $market['currency'] ?? null;
		$currency = is_string( $currency ) && '' !== trim( $currency ) ? strtoupper( trim( $currency ) ) : null;
		$units    = $market['units'] ?? 'metric';
		$data     = $market['data'] ?? array();

		if ( 1 !== preg_match( '/^[A-Z]{2}$/', $country ) ) {
			$this->error( 'sitechorus_invalid_market', 'market.country', __( 'The market country must be a two-letter country code like "AT".', 'sitechorus' ) );
		}

		if ( null !== $currency && 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			$this->error( 'sitechorus_invalid_market', 'market.currency', __( 'The market currency must be a three-letter currency code like "EUR".', 'sitechorus' ) );
		}

		if ( ! in_array( $units, array( 'metric', 'imperial' ), true ) ) {
			$this->error( 'sitechorus_invalid_market', 'market.units', __( 'The market units must be "metric" or "imperial".', 'sitechorus' ) );
		}

		$clean_data = array();

		if ( ! is_array( $data ) ) {
			$data = array( '' => null );
		}

		foreach ( $data as $key => $value ) {
			$valid_value = is_int( $value ) || is_float( $value ) || is_bool( $value ) || ( is_string( $value ) && ( function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value ) ) <= 1000 );

			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z0-9_]{1,64}$/', $key ) || ! $valid_value ) {
				$this->error( 'sitechorus_invalid_market', 'market.data', __( 'Market data must map short lowercase keys to text, numbers or true and false.', 'sitechorus' ) );
				break;
			}

			$clean_data[ $key ] = $value;
		}

		return array(
			'country'  => $country,
			'currency' => $currency,
			'units'    => $units,
			'data'     => $clean_data,
		);
	}

	/**
	 * Rules across editions.
	 *
	 * @param EditionsDocument $document Document.
	 */
	private function document_rules( EditionsDocument $document ): void {
		$main = $document->find( $document->main_edition );

		if ( null === $main ) {
			$this->error( 'sitechorus_main_edition_missing', 'main_edition', __( 'The main language must always exist.', 'sitechorus' ) );
		} elseif ( ! $main->is_live() ) {
			$this->error( 'sitechorus_main_edition_must_be_live', 'state', __( 'The main language is always live, so it cannot be hidden.', 'sitechorus' ) );
		}

		$prefixes  = array();
		$domains   = array();
		$languages = array();

		foreach ( $document->all() as $edition ) {
			if ( $edition->address->is_root() && ! $document->is_main( $edition->id ) ) {
				$this->error(
					'sitechorus_root_address_not_main',
					'address',
					/* translators: %s: Language name. */
					sprintf( __( 'Only the main language can use the main address. Give %s a prefix or a domain.', 'sitechorus' ), $edition->name )
				);
			}

			$this->check_unique( $prefixes, EditionAddress::PREFIX === $edition->address->mode ? $edition->address->prefix : null, $edition, 'sitechorus_duplicate_prefix', 'address.prefix', __( 'Another language already uses this prefix.', 'sitechorus' ) );
			$this->check_unique( $domains, EditionAddress::DOMAIN === $edition->address->mode ? $edition->address->domain : null, $edition, 'sitechorus_duplicate_domain', 'address.domain', __( 'Another language already uses this domain.', 'sitechorus' ) );
			$this->check_unique( $languages, strtolower( $edition->language ), $edition, 'sitechorus_duplicate_language', 'language', __( 'Another language already uses this language tag. Add a region, such as "de-AT", to tell them apart.', 'sitechorus' ) );

			if ( null !== $edition->fallback_edition && ! $document->has( $edition->fallback_edition ) ) {
				$this->error( 'sitechorus_fallback_edition_not_found', 'fallback_edition', __( 'The fallback language does not exist.', 'sitechorus' ) );
			}
		}

		foreach ( $document->all() as $edition ) {
			if ( $this->has_fallback_cycle( $document, $edition ) ) {
				$this->error(
					'sitechorus_fallback_cycle',
					'fallback_edition',
					/* translators: %s: Language name. */
					sprintf( __( 'The fallback languages of %s lead back to it. Choose a fallback that does not.', 'sitechorus' ), $edition->name )
				);
				break;
			}
		}
	}

	/**
	 * Record a value and report it when another edition already has it.
	 *
	 * @param array<string,string> $seen    Values seen so far, value to edition ID.
	 * @param string|null          $value   Value, null to skip.
	 * @param Edition              $edition Edition.
	 * @param string               $code    Error code.
	 * @param string               $field   Field.
	 * @param string               $message Message.
	 */
	private function check_unique( array &$seen, ?string $value, Edition $edition, string $code, string $field, string $message ): void {
		if ( null === $value ) {
			return;
		}

		if ( isset( $seen[ $value ] ) ) {
			$this->error( $code, $field, $message );
			return;
		}

		$seen[ $value ] = $edition->id;
	}

	/**
	 * Whether following an edition's fallbacks leads back to it.
	 *
	 * @param EditionsDocument $document Document.
	 * @param Edition          $edition  Starting edition.
	 * @return bool
	 */
	private function has_fallback_cycle( EditionsDocument $document, Edition $edition ): bool {
		$visited = array( $edition->id => true );
		$next    = $edition->fallback_edition;

		while ( null !== $next ) {
			if ( isset( $visited[ $next ] ) ) {
				return true;
			}

			$visited[ $next ] = true;
			$next             = $document->find( $next )?->fallback_edition;
		}

		return false;
	}

	/**
	 * Whether WordPress reserves a word for its own addresses, so it can be
	 * neither an edition prefix nor a translated base: words starting with
	 * `wp-`, and `feed`, `page`, `embed`, `comments`, `trackback`, `xmlrpc`.
	 *
	 * @param string $word First path segment.
	 * @return bool
	 */
	public static function is_reserved_address_word( string $word ): bool {
		return str_starts_with( $word, 'wp-' ) || in_array( $word, self::RESERVED_PREFIXES, true );
	}

	/**
	 * Whether a prefix is usable.
	 *
	 * @param string $prefix Prefix.
	 * @return bool
	 */
	private static function is_valid_prefix( string $prefix ): bool {
		return strlen( $prefix ) <= 32
			&& 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $prefix )
			&& ! self::is_reserved_address_word( $prefix );
	}

	/**
	 * Whether a domain is a plain host name.
	 *
	 * @param string $domain Domain.
	 * @return bool
	 */
	private static function is_valid_domain( string $domain ): bool {
		return strlen( $domain ) <= 253
			&& 1 === preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $domain );
	}

	/**
	 * Record a problem.
	 *
	 * @param string $code    Error code.
	 * @param string $field   Field.
	 * @param string $message Plain sentence.
	 */
	private function error( string $code, string $field, string $message ): void {
		$this->errors[] = array(
			'code'    => $code,
			'field'   => $field,
			'message' => $message,
		);
	}

	/**
	 * Throw when problems were found.
	 *
	 * @throws ServiceError When problems were found.
	 */
	private function throw_if_invalid(): void {
		if ( array() !== $this->errors ) {
			$refusal = ServiceError::validation( $this->errors );
			throw $refusal;
		}
	}
}
