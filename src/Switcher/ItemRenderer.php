<?php
/**
 * One language entry of a switcher.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

use SiteChorus\Editions\Edition;

/**
 * Renders one language entry the same way in every placement: its name (by
 * the `names` option) with an optional flag, the attributes `lang`,
 * `hreflang` (links only), `dir` (when it differs from the page's) and
 * `aria-current="true"` on the current language, and the classes
 * `sitechorus-switcher__item`, `lang-item`, `lang-item-{id}` and
 * `current-lang`, which themes written for Polylang already style.
 * Standalone switchers use `item()`; the classic menu item gives the
 * theme's walker `classes()`, `attributes()` and `label()`.
 */
final class ItemRenderer {

	/**
	 * Create the renderer.
	 *
	 * @param Options $options       Switcher options.
	 * @param Edition $page          The page's edition.
	 * @param bool    $current_links Whether the current language links to the page itself, as Polylang's switcher does.
	 */
	public function __construct( private readonly Options $options, private readonly Edition $page, private readonly bool $current_links = false ) {
	}

	/**
	 * Whether an entry is a link: every target with an address except the
	 * current language, which links to the page itself only in switchers
	 * written for Polylang.
	 *
	 * @param Target $target Target.
	 * @return bool
	 */
	public function links( Target $target ): bool {
		return $target->is_link() || ( $this->current_links && $target->is_current() && null !== $target->url && '' !== $target->url );
	}

	/**
	 * The whole entry: `<li>` with a link, or a `<span>` for the current
	 * language and disabled entries.
	 *
	 * @param Target   $target Target.
	 * @param string[] $extra  More classes of the list item, such as those of Polylang's switcher.
	 * @phpstan-param list<string> $extra
	 * @return string
	 */
	public function item( Target $target, array $extra = array() ): string {
		$attributes = $this->attributes( $target );
		$tag        = $this->links( $target ) ? 'a' : 'span';
		$html       = '';

		foreach ( array( 'class' => 'sitechorus-switcher__link' ) + $attributes as $name => $value ) {
			$html .= ' ' . $name . '="' . ( 'href' === $name ? esc_url( $value ) : esc_attr( $value ) ) . '"';
		}

		$classes = array_values( array_unique( array_merge( $this->classes( $target ), $extra ) ) );

		return '<li class="' . esc_attr( implode( ' ', $classes ) ) . '"><' . $tag . $html . '>' . $this->label( $target ) . '</' . $tag . '></li>';
	}

	/**
	 * Classes of the entry's list item.
	 *
	 * @param Target $target Target.
	 * @return list<string>
	 */
	public function classes( Target $target ): array {
		$classes = array( 'sitechorus-switcher__item', 'lang-item', 'lang-item-' . sanitize_html_class( $target->edition->id ) );

		if ( $target->is_current() ) {
			$classes[] = 'current-lang';
			$classes[] = 'sitechorus-switcher__item--current';
		}

		if ( Target::HOME === $target->kind ) {
			$classes[] = 'sitechorus-switcher__item--home';
		}

		if ( Target::DISABLED === $target->kind ) {
			$classes[] = 'sitechorus-switcher__item--disabled';
		}

		if ( $target->hidden ) {
			$classes[] = 'sitechorus-switcher__item--hidden';
		}

		return $classes;
	}

	/**
	 * Attributes of the entry's link (or span), unescaped: `href` and
	 * `hreflang` for links, `lang` (the page's language when names are
	 * shown in it), `dir` when it differs from the page's,
	 * `aria-current` for the current language, `aria-disabled` for a
	 * disabled entry.
	 *
	 * @param Target $target Target.
	 * @return array<string,string>
	 */
	public function attributes( Target $target ): array {
		$attributes = array();

		if ( $this->links( $target ) ) {
			$attributes['href']     = (string) $target->url;
			$attributes['hreflang'] = $target->edition->language;
		}

		// Names in the page's language are read in the page's language.
		$language = 'translated' === $this->options->names ? $this->page : $target->edition;

		$attributes['lang'] = $language->language;

		if ( $language->direction !== $this->page->direction ) {
			$attributes['dir'] = $language->direction;
		}

		if ( $target->is_current() ) {
			$attributes['aria-current'] = 'true';
		}

		if ( Target::DISABLED === $target->kind ) {
			$attributes['aria-disabled'] = 'true';
		}

		return $attributes;
	}

	/**
	 * The entry's visible content, escaped: the flag, the name and the notes
	 * screen readers read (the language of a title, home page, not
	 * available, hidden). An entry named by its version's title adds the
	 * language's own name for screen readers, so its accessible name is,
	 * for example, "Leistungen (Deutsch)".
	 *
	 * @param Target $target Target.
	 * @return string
	 */
	public function label( Target $target ): string {
		$title = $this->title( $target );
		$html  = $this->flag( $target->edition ) . esc_html( $title ?? $this->name( $target->edition ) );

		if ( null !== $title ) {
			$html .= '<span class="screen-reader-text"> (' . esc_html( self::native_name( $target->edition ) ) . ')</span>';
		}

		$note = match ( $target->kind ) {
			Target::HOME     => 'home',
			Target::DISABLED => 'missing',
			default          => '',
		};

		if ( '' !== $note ) {
			$texts = VisitorTexts::of( $target->edition );
			// A note that fell back to English is marked English inside the language's entry.
			$lang  = $texts['notes_lang'] !== $this->attributes( $target )['lang'] ? ' lang="' . esc_attr( $texts['notes_lang'] ) . '"' : '';
			$html .= '<span class="screen-reader-text"' . $lang . '> ' . esc_html( $texts[ $note ] ) . '</span>';
		}

		if ( $target->hidden ) {
			// The suffix is for the person checking the page, so it is in the page's language.
			$html .= ' <span class="sitechorus-switcher__hidden" lang="' . esc_attr( $this->page->language ) . '">' . esc_html__( '(hidden)', 'sitechorus' ) . '</span>';
		}

		return $html;
	}

	/**
	 * An edition's name by the `names` option (`title` names a language by
	 * its own name, as `native` does).
	 *
	 * @param Edition $edition Edition.
	 * @return string
	 */
	public function name( Edition $edition ): string {
		return match ( $this->options->names ) {
			'code'       => strtoupper( $edition->id ),
			'translated' => Languages::translated_name( $edition ),
			default      => self::native_name( $edition ),
		};
	}

	/**
	 * The title an entry shows instead of its language's name: the title
	 * of the version it links to, with `names: title`; null otherwise.
	 *
	 * @param Target $target Target.
	 * @return string|null
	 */
	public function title( Target $target ): ?string {
		return 'title' === $this->options->names && null !== $target->title && '' !== $target->title ? $target->title : null;
	}

	/**
	 * An edition's name in its own language.
	 *
	 * @param Edition $edition Edition.
	 * @return string
	 */
	private static function native_name( Edition $edition ): string {
		return '' !== $edition->native_name ? $edition->native_name : $edition->name;
	}

	/**
	 * The flag image, next to the name and never alone, or nothing.
	 *
	 * @param Edition $edition Edition.
	 * @return string
	 */
	public function flag( Edition $edition ): string {
		if ( ! $this->options->shows_flags() ) {
			return '';
		}

		$url = Flags::url( $edition );

		return null === $url ? '' : '<img class="sitechorus-switcher__flag" src="' . esc_url( $url ) . '" alt="" width="16" height="12" decoding="async">';
	}
}
