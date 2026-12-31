<?php
/**
 * Placeholders such as %s and %1$d in theme and plugin texts.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

use SiteChorus\Support\ServiceError;

/**
 * The `printf` placeholders of a text (`%s`, `%d`, `%1$s`, `%2$.1f`, …),
 * which WordPress fills in when it shows the text. A translation must keep
 * every placeholder of the original and add none; their order may change.
 * `%%` is a percent sign, not a placeholder.
 */
final class PrintfPlaceholders {

	/**
	 * Pattern of one placeholder: an optional argument number, flags (no
	 * space flag, so "100% sure" has none), width, precision and the type.
	 */
	private const PATTERN = "/%(?:[1-9][0-9]*\\$)?(?:[-+0]|'.)*[0-9]*(?:\\.[0-9]+)?[bcdeEfFgGosuxX]|%%/";

	/**
	 * The placeholders of a text, in order, repeated ones repeated.
	 *
	 * @param string $text Text.
	 * @return list<string>
	 */
	public static function in( string $text ): array {
		if ( ! str_contains( $text, '%' ) ) {
			return array();
		}

		preg_match_all( self::PATTERN, $text, $matches );

		return array_values( array_filter( $matches[0], static fn ( string $placeholder ): bool => '%%' !== $placeholder ) );
	}

	/**
	 * The distinct placeholders of a text with plural forms: those of both
	 * originals.
	 *
	 * @param CatalogueString $entry Text.
	 * @return list<string>
	 */
	public static function of( CatalogueString $entry ): array {
		return array_values( array_unique( array_merge( self::in( $entry->original ), self::in( (string) $entry->plural ) ) ) );
	}

	/**
	 * Check a translation: the forms of a text with plural forms each keep
	 * the placeholders both originals share and add none of their own;
	 * a text without plural forms keeps exactly the original's.
	 *
	 * @param CatalogueString $entry Text.
	 * @param array           $forms  The translation, or one text per plural form.
	 * @phpstan-param list<string> $forms
	 * @throws ServiceError `sitechorus_string_placeholder_mismatch`.
	 */
	public static function check( CatalogueString $entry, array $forms ): void {
		$problem = self::problem( $entry, $forms );

		if ( null === $problem ) {
			return;
		}

		$refusal = ServiceError::invalid(
			'sitechorus_string_placeholder_mismatch',
			'missing' === $problem['problem']
				/* translators: %s: A placeholder such as %s or %1$d. */
				? sprintf( __( 'Keep %s; WordPress fills it in.', 'sitechorus' ), $problem['placeholder'] )
				/* translators: %s: A placeholder such as %s or %1$d. */
				: sprintf( __( 'Remove %s; the original has no such placeholder.', 'sitechorus' ), $problem['placeholder'] ),
			array(
				'string'       => $entry->id,
				'problem'      => $problem['problem'],
				'placeholder'  => $problem['placeholder'],
				'form'         => $problem['form'],
				'placeholders' => self::of( $entry ),
			)
		);
		throw $refusal;
	}

	/**
	 * The first problem of a translation, or null.
	 *
	 * @param CatalogueString $entry Text.
	 * @param array           $forms  Forms.
	 * @phpstan-param list<string> $forms
	 * @return array{problem:string,placeholder:string,form:int}|null
	 */
	public static function problem( CatalogueString $entry, array $forms ): ?array {
		$singular = self::in( $entry->original );

		if ( ! $entry->has_plural() ) {
			return self::compare( $singular, self::in( $forms[0] ?? '' ) );
		}

		// A form may leave out what only one original has ("One item" and "%d items").
		$plural  = self::in( (string) $entry->plural );
		$shared  = array_values( array_intersect( $singular, $plural ) );
		$allowed = array_values( array_unique( array_merge( $singular, $plural ) ) );

		foreach ( $forms as $index => $form ) {
			$found = self::in( $form );

			foreach ( $shared as $placeholder ) {
				if ( ! in_array( $placeholder, $found, true ) ) {
					return self::entry( 'missing', $placeholder, $index );
				}
			}

			foreach ( $found as $placeholder ) {
				if ( ! in_array( $placeholder, $allowed, true ) ) {
					return self::entry( 'extra', $placeholder, $index );
				}
			}
		}

		return null;
	}

	/**
	 * Compare the placeholders of an original and a translation as
	 * multisets: each must appear as often.
	 *
	 * @param array $expected Original's.
	 * @phpstan-param list<string> $expected
	 * @param array $found    Translation's.
	 * @phpstan-param list<string> $found
	 * @return array{problem:string,placeholder:string,form:int}|null
	 */
	private static function compare( array $expected, array $found ): ?array {
		$want = array_count_values( $expected );
		$have = array_count_values( $found );

		foreach ( $want as $placeholder => $count ) {
			if ( ( $have[ $placeholder ] ?? 0 ) < $count ) {
				return self::entry( 'missing', (string) $placeholder, 0 );
			}
		}

		foreach ( $have as $placeholder => $count ) {
			if ( $count > ( $want[ $placeholder ] ?? 0 ) ) {
				return self::entry( 'extra', (string) $placeholder, 0 );
			}
		}

		return null;
	}

	/**
	 * A problem.
	 *
	 * @param string $problem     `missing` or `extra`.
	 * @param string $placeholder The placeholder.
	 * @param int    $form        Form number.
	 * @return array{problem:string,placeholder:string,form:int}
	 */
	private static function entry( string $problem, string $placeholder, int $form ): array {
		return array(
			'problem'     => $problem,
			'placeholder' => $placeholder,
			'form'        => $form,
		);
	}

	/**
	 * A text with each placeholder replaced by a marker `<1/>`, `<2/>`, …,
	 * so a translation source keeps them like other protected content.
	 *
	 * @param string $text Text.
	 * @return array{text:string,markers:array<int,string>} The text and each marker's placeholder.
	 */
	public static function to_markers( string $text ): array {
		$markers = array();
		$number  = 0;
		$marked  = preg_replace_callback(
			self::PATTERN,
			static function ( array $found ) use ( &$markers, &$number ): string {
				if ( '%%' === $found[0] ) {
					return $found[0];
				}

				++$number;
				$markers[ $number ] = $found[0];

				return '<' . $number . '/>';
			},
			$text
		);

		return array(
			'text'    => is_string( $marked ) ? $marked : $text,
			'markers' => $markers,
		);
	}

	/**
	 * A translated text with its markers turned back into placeholders.
	 *
	 * @param string            $text    Translated text with markers.
	 * @param array<int,string> $markers Each marker's placeholder.
	 * @return string
	 */
	public static function from_markers( string $text, array $markers ): string {
		$back = preg_replace_callback(
			'#<([1-9][0-9]*)/>#',
			static fn ( array $found ): string => $markers[ (int) $found[1] ] ?? $found[0],
			$text
		);

		return is_string( $back ) ? $back : $text;
	}
}
