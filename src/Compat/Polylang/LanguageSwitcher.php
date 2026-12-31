<?php
/**
 * Polylang's language switcher, rendered as SiteChorus's switcher.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\Polylang;

use SiteChorus\Routing\EditionUrls;
use SiteChorus\Seo\Alternates;
use SiteChorus\Switcher\Assets;
use SiteChorus\Switcher\Flags;
use SiteChorus\Switcher\ItemRenderer;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Placements;
use SiteChorus\Switcher\Switcher;
use SiteChorus\Switcher\Target;
use SiteChorus\Switcher\Targets;

/**
 * `pll_the_languages()` and the options of Polylang's switcher menu items,
 * mapped to the switcher's options and entries (`Switcher\Targets`,
 * `Switcher\ItemRenderer`), so they lead where SiteChorus's switcher leads
 * and read the same for screen readers.
 *
 * Polylang's settings map to the options: `show_flags` to `flags`,
 * `show_names` and `display_names_as` (or `show_labels`) to `names` (a
 * switcher never shows a flag alone, so without names it shows the codes),
 * `hide_current` to `current`, `hide_if_no_translation` to `missing`
 * (`hide`, else that language's home), `dropdown` (or `layout` `dropdown`
 * or `select`) to `layout`. `force_home` links every other language to its
 * home, and `hide_if_empty` leaves out languages without published posts.
 *
 * Entries keep Polylang's classes: `lang-item`, `lang-item-{code}`,
 * `current-lang`, `lang-item-{number}` where the importer recorded
 * Polylang's number, and `lang-item-first` on the first entry.
 */
final class LanguageSwitcher {

	/**
	 * Polylang's defaults of `pll_the_languages()`.
	 */
	private const DEFAULTS = array(
		'dropdown'               => 0,
		'echo'                   => 1,
		'hide_if_empty'          => 1,
		'show_flags'             => 0,
		'show_names'             => 1,
		'display_names_as'       => 'name',
		'force_home'             => 0,
		'hide_if_no_translation' => 0,
		'hide_current'           => 0,
		'raw'                    => 0,
	);

	/**
	 * `pll_the_languages()`: the switcher's entries as `<li>` items, the
	 * dropdown as SiteChorus's own `<details>` switcher, or with `raw` the
	 * entries as data, keyed by language code. Nothing in the admin. A
	 * front-end page that calls it, in any of these ways, counts as placing
	 * the switcher (`Placements::note()`).
	 *
	 * @param mixed $args Arguments; unknown ones are ignored.
	 * @return string|array<string,array<string,mixed>> Escaped markup (empty when echoed), or the entries.
	 */
	public static function the_languages( mixed $args = '' ): string|array {
		// A page that asks places a switcher, also one a theme builds itself from the raw entries.
		Placements::note( 'polylang' );

		$args = wp_parse_args( is_array( $args ) || is_string( $args ) ? $args : array(), self::DEFAULTS );
		$raw  = ! empty( $args['raw'] );

		if ( is_admin() && ! wp_doing_ajax() ) {
			return $raw ? array() : '';
		}

		$args    = self::with_new_names( $args );
		$options = self::options( $args );
		$targets = self::targets( $options, ! empty( $args['force_home'] ), ! empty( $args['hide_if_empty'] ) );

		if ( $raw ) {
			return self::raw( $targets, $options, 'slug' === $args['display_names_as'] );
		}

		if ( 'dropdown' === $options->layout ) {
			$html = Switcher::render( $options, null, $targets, array( self::class, 'classes' ) );
		} else {
			$html = self::items( $targets, $options );
		}

		if ( ! empty( $args['echo'] ) ) {
			echo wp_kses( $html, Switcher::ALLOWED_HTML );

			return '';
		}

		return $html;
	}

	/**
	 * The options of Polylang's switcher settings.
	 *
	 * @param array<mixed> $settings Polylang's settings (menu item meta or function arguments).
	 * @return Options
	 */
	public static function options( array $settings ): Options {
		$flags = ! empty( $settings['show_flags'] );
		$names = ! array_key_exists( 'show_names', $settings ) || ! empty( $settings['show_names'] );
		$codes = 'slug' === ( $settings['display_names_as'] ?? 'name' ) || ( ! $names && $flags );

		return new Options(
			! empty( $settings['dropdown'] ) ? 'dropdown' : 'list',
			$codes ? 'code' : 'native',
			$flags ? 'on' : 'off',
			! empty( $settings['hide_current'] ) ? 'hide' : 'show',
			! empty( $settings['hide_if_no_translation'] ) ? 'hide' : 'home'
		);
	}

	/**
	 * The targets of the current page for Polylang's settings.
	 *
	 * @param Options $options       Options.
	 * @param bool    $force_home    Whether every other language links to its home.
	 * @param bool    $hide_if_empty Whether languages without published posts are left out.
	 * @return list<Target>
	 */
	public static function targets( Options $options, bool $force_home, bool $hide_if_empty ): array {
		$targets = Targets::current( $options );
		$urls    = EditionUrls::current();
		$posts   = $hide_if_empty ? Languages::post_counts() : null;
		$found   = array();

		foreach ( $targets as $target ) {
			if ( null !== $posts && ! $target->is_current() && ( $posts[ $target->edition->id ] ?? 0 ) < 1 ) {
				continue;
			}

			if ( $force_home && ! $target->is_current() && Target::DISABLED !== $target->kind ) {
				$target = new Target( $target->edition, Target::HOME, $urls->home( $target->edition ), $target->hidden );
			}

			$found[] = $target;
		}

		return $found;
	}

	/**
	 * The Polylang classes an entry gets besides the switcher's own.
	 *
	 * @param Target $target   Target.
	 * @param int    $position Position among the listed entries, 0 for the first.
	 * @return list<string>
	 */
	public static function classes( Target $target, int $position ): array {
		$classes = array();
		$number  = Languages::number( $target->edition );

		if ( $number > 0 ) {
			$classes[] = 'lang-item-' . $number;
		}

		if ( 0 === $position ) {
			$classes[] = 'lang-item-first';
		}

		return $classes;
	}

	/**
	 * The `<li>` items of a list.
	 *
	 * @param Target[] $targets Targets.
	 * @phpstan-param list<Target> $targets
	 * @param Options  $options Options.
	 * @return string
	 */
	private static function items( array $targets, Options $options ): string {
		$current = Targets::current_of( $targets );
		$listed  = Switcher::listed( $targets, $options );

		if ( null === $current || count( $targets ) < 2 || array() === $listed ) {
			return '';
		}

		$items = new ItemRenderer( $options, Alternates::current()->edition, true );
		$html  = '';

		foreach ( $listed as $position => $target ) {
			$html .= $items->item( $target, self::classes( $target, $position ) );
		}

		Assets::switcher( false );

		return $html;
	}

	/**
	 * The entries as data, keyed by language code, with the fields
	 * Polylang documents (and its older names).
	 *
	 * @param Target[] $targets Targets.
	 * @phpstan-param list<Target> $targets
	 * @param Options  $options Options.
	 * @param bool     $codes   Whether names are shown as codes.
	 * @return array<string,array<string,mixed>>
	 */
	private static function raw( array $targets, Options $options, bool $codes ): array {
		$items   = new ItemRenderer( $options, Alternates::current()->edition );
		$posts   = Languages::post_counts();
		$entries = array();

		foreach ( Switcher::listed( $targets, $options ) as $position => $target ) {
			$edition = $target->edition;
			$name    = $codes ? $edition->id : (string) Languages::field( $edition, 'name' );
			$classes = array_values( array_unique( array_merge( $items->classes( $target ), self::classes( $target, $position ) ) ) );
			$has     = $target->is_current() || Target::VERSION === $target->kind || Target::EQUIVALENT === $target->kind;

			$entries[ $edition->id ] = array(
				'id'               => Languages::number( $edition ),
				'order'            => $edition->order,
				'slug'             => $edition->id,
				'locale'           => (string) Languages::field( $edition, 'locale' ),
				'is_rtl'           => 'rtl' === $edition->direction,
				'direction'        => $edition->direction,
				'name'             => $name,
				'label'            => $name,
				'url'              => (string) $target->url,
				'flag'             => (string) Flags::url( $edition ),
				'is_current'       => $target->is_current(),
				'current_lang'     => $target->is_current(),
				'has_translations' => $has,
				'no_translation'   => ! $has,
				'is_empty'         => ( $posts[ $edition->id ] ?? 0 ) < 1,
				'item_classes'     => $classes,
				'classes'          => $classes,
				'link_classes'     => array(),
			);
		}//end foreach

		return $entries;
	}

	/**
	 * Polylang 3.9's argument names in terms of the older ones: `layout`
	 * (`dropdown` and `select` for a dropdown) and `show_labels` (`''`,
	 * `names`, `codes`).
	 *
	 * @param array<mixed> $args Arguments.
	 * @return array<mixed>
	 */
	private static function with_new_names( array $args ): array {
		if ( isset( $args['layout'] ) && is_string( $args['layout'] ) ) {
			$args['dropdown'] = in_array( $args['layout'], array( 'dropdown', 'select' ), true ) ? 1 : 0;
		}

		if ( array_key_exists( 'show_labels', $args ) ) {
			$args['show_names']       = '' === $args['show_labels'] ? 0 : 1;
			$args['display_names_as'] = 'codes' === $args['show_labels'] ? 'slug' : 'name';
		}

		return $args;
	}
}
