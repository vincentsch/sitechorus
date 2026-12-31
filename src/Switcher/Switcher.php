<?php
/**
 * The standalone switcher: block, shortcode and template function.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

use SiteChorus\Seo\Alternates;

/**
 * Renders the switcher the block `sitechorus/switcher`, the shortcode
 * `[sitechorus_switcher]` and the template function `sitechorus_switcher()`
 * share: a `<nav>` with a translated label around a list for the `list`
 * and `links` layouts, and `<details>` with a `<summary>` for `dropdown`,
 * which works without JavaScript. Sites with one language, and switchers
 * left with a single entry, render nothing. A front-end page that asks for
 * the block, the shortcode or the template function is noted as placing
 * the switcher (`Placements::note()`), also when it renders nothing.
 */
final class Switcher {

	public const BLOCK     = 'sitechorus/switcher';
	public const SHORTCODE = 'sitechorus_switcher';

	/**
	 * The markup of every layout, for `wp_kses()` where a caller prints
	 * what `render()` returned.
	 */
	public const ALLOWED_HTML = array(
		'nav'     => array(
			'class'      => true,
			'aria-label' => true,
		),
		'details' => array( 'class' => true ),
		'summary' => array(
			'class'      => true,
			'aria-label' => true,
			'lang'       => true,
		),
		'ul'      => array( 'class' => true ),
		'li'      => array( 'class' => true ),
		'a'       => array(
			'class'         => true,
			'href'          => true,
			'hreflang'      => true,
			'lang'          => true,
			'dir'           => true,
			'aria-current'  => true,
			'aria-disabled' => true,
		),
		'span'    => array(
			'class'         => true,
			'lang'          => true,
			'dir'           => true,
			'aria-current'  => true,
			'aria-disabled' => true,
		),
		'img'     => array(
			'class'    => true,
			'src'      => true,
			'alt'      => true,
			'width'    => true,
			'height'   => true,
			'decoding' => true,
		),
	);

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 10, 0 );
	}

	/**
	 * Register the block and the shortcode.
	 */
	public static function register(): void {
		$block = SITECHORUS_DIR . '/assets/build/switcher-block';

		if ( is_readable( $block . '/block.json' ) && ! \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ) {
			register_block_type(
				$block,
				array( 'render_callback' => array( self::class, 'render_block' ) )
			);
		}

		add_shortcode( self::SHORTCODE, array( self::class, 'render_shortcode' ) );
	}

	/**
	 * Render the block, with the classes and styles set in the editor on
	 * its outer element.
	 *
	 * @param array<mixed> $attributes Block attributes.
	 * @return string
	 */
	public static function render_block( array $attributes ): string {
		Placements::note( 'block' );

		$wrapped = null !== \WP_Block_Supports::$block_to_render;

		return self::render(
			Options::from_array( $attributes ),
			static fn ( string $classes ): string => $wrapped ? get_block_wrapper_attributes( array( 'class' => $classes ) ) : 'class="' . esc_attr( $classes ) . '"'
		);
	}

	/**
	 * Render the shortcode.
	 *
	 * @param mixed $attributes Shortcode attributes.
	 * @return string
	 */
	public static function render_shortcode( mixed $attributes ): string {
		Placements::note( 'shortcode' );

		return self::render( Options::from_array( is_array( $attributes ) ? $attributes : array() ) );
	}

	/**
	 * The switcher's markup for the current page, enqueuing its stylesheet
	 * (and the dropdown's script) when it renders.
	 *
	 * @param Options       $options Options.
	 * @param callable|null $root    Attributes of the outer element from its classes: `fn( string $classes ): string`, escaped.
	 * @param Target[]|null $targets Entries, when the caller chose them (`Targets::current()` otherwise).
	 * @phpstan-param list<Target>|null $targets
	 * @param callable|null $classes More classes of an entry from its target and position among the listed ones: `fn( Target $target, int $position ): list<string>`.
	 * @return string
	 */
	public static function render( Options $options, ?callable $root = null, ?array $targets = null, ?callable $classes = null ): string {
		$targets ??= Targets::current( $options );
		$page      = Alternates::current()->edition;
		$items     = new ItemRenderer( $options, $page );
		$current   = Targets::current_of( $targets );
		$listed    = self::listed( $targets, $options );

		if ( null === $current || count( $targets ) < 2 || array() === $listed ) {
			return '';
		}

		$root ??= static fn ( string $classes ): string => 'class="' . esc_attr( $classes ) . '"';
		$list   = '<ul class="sitechorus-switcher__list">';

		foreach ( $listed as $position => $target ) {
			$list .= $items->item( $target, null === $classes ? array() : $classes( $target, $position ) );
		}

		$list .= '</ul>';

		Assets::switcher( 'dropdown' === $options->layout );

		if ( 'dropdown' === $options->layout ) {
			$name  = $items->name( $current->edition );
			$label = sprintf(
				/* translators: %s: Name of the page's language, such as "English". */
				__( 'Language: %s. Change language', 'sitechorus' ),
				$name
			);
			$attributes = $items->attributes( $current );

			return '<details ' . $root( 'sitechorus-switcher sitechorus-switcher--dropdown' ) . '>'
				. '<summary class="sitechorus-switcher__toggle" aria-label="' . esc_attr( $label ) . '" lang="' . esc_attr( $attributes['lang'] ) . '">' . $items->flag( $current->edition ) . esc_html( $name ) . '</summary>'
				. $list
				. '</details>';
		}

		return '<nav ' . $root( 'sitechorus-switcher sitechorus-switcher--' . $options->layout ) . ' aria-label="' . esc_attr__( 'Language', 'sitechorus' ) . '">' . $list . '</nav>';
	}

	/**
	 * The entries a switcher lists: every target, the current language only
	 * when the options show it.
	 *
	 * @param Target[] $targets Targets.
	 * @phpstan-param list<Target> $targets
	 * @param Options  $options Options.
	 * @return list<Target>
	 */
	public static function listed( array $targets, Options $options ): array {
		return array_values( array_filter( $targets, static fn ( Target $target ): bool => ! $target->is_current() || $options->shows_current() ) );
	}
}
