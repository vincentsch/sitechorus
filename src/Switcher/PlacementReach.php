<?php
/**
 * Which languages' pages show the switcher that was found.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Menus\MenuVersions;
use WP_Block_Template;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Says in sentences, for every language (hidden ones too), whether its
 * pages show the switcher the site holds, and through which header,
 * template or menu, by the rules the front end follows:
 *
 * - a language's pages show its own published copy of a template or
 *   template part, else the main language's saved copy, else the theme's
 *   file (`Query\QueryFilter`, `Query\FallbackSelection`);
 * - a menu location shows the language's version of the menu, else the
 *   main menu (`Menus\MenuRendering`).
 *
 * Anything else that holds the switcher (a post's content, a navigation
 * menu or synced pattern, a menu at no menu location) gets one sentence
 * saying where it is. Languages that show the switcher the same way share a
 * sentence, and everything is named by name, never by ID. Stores nothing.
 */
final class PlacementReach {

	private const OWN_WITH      = 'own_with';
	private const MAIN_WITH     = 'main_with';
	private const THEME_WITH    = 'theme_with';
	private const OWN_WITHOUT   = 'own_without';
	private const MAIN_WITHOUT  = 'main_without';
	private const THEME_WITHOUT = 'theme_without';

	/**
	 * Create the reader.
	 *
	 * @param EditionRegistry|null $editions Editions.
	 * @param MenuVersions|null    $menus    Menu versions.
	 */
	public function __construct( private ?EditionRegistry $editions = null, private ?MenuVersions $menus = null ) {
		$this->editions ??= new EditionRegistry();
		$this->menus    ??= new MenuVersions();
	}

	/**
	 * The sentences for what was found, and for the switcher a page asked
	 * for from PHP (`Placements::seen()`): after the sentences about what
	 * was found, or instead of saying that nothing was found, so the two
	 * never contradict each other.
	 *
	 * @param list<array<string,mixed>>                   $found          Every switcher found (`Placements::found()`).
	 * @param bool                                        $placed_by_site Whether the person said the site places the switcher itself ("Place it myself").
	 * @param array{how:string,url:string,at:string}|null $seen           The last page that asked for the switcher, while it counts.
	 * @return list<string>
	 */
	public function sentences( array $found, bool $placed_by_site, ?array $seen = null ): array {
		$printed = null === $seen ? array() : array( self::seen_sentence( $seen ) );

		if ( array() === $found ) {
			if ( array() !== $printed ) {
				return $printed;
			}

			return array(
				$placed_by_site
					? __( 'SiteChorus finds no switcher it can see, and the site places the switcher itself, so check the pages to see where it shows.', 'sitechorus' )
					: __( 'The switcher is not on the site yet, so visitors can reach other languages only through links.', 'sitechorus' ),
			);
		}

		$document = $this->registry()->document();
		$lines    = array_merge( $this->templates( $found, $document ), $this->menu_locations( $found, $document ) );

		return array_merge( $lines, $this->elsewhere( $found, array() !== $lines ), $printed );
	}

	/**
	 * The sentence for a switcher a page asked for from PHP: "Your theme or
	 * a plugin shows the switcher. SiteChorus last saw it on
	 * example.com/en/ on 23 November 2026.", the date in the site's format.
	 *
	 * @param array{how:string,url:string,at:string} $seen The record.
	 * @return string
	 */
	private static function seen_sentence( array $seen ): string {
		$time = strtotime( $seen['at'] );
		$date = false === $time ? $seen['at'] : (string) wp_date( (string) get_option( 'date_format' ), $time );

		return sprintf(
			/* translators: 1: Address of a page, such as "example.com/en/", 2: Date in the site's format. */
			__( 'Your theme or a plugin shows the switcher. SiteChorus last saw it on %1$s on %2$s.', 'sitechorus' ),
			Labels::readable_address( $seen['url'] ),
			$date
		);
	}

	/**
	 * The published saved copies of a template or template part of the
	 * active theme, one per language (the oldest), by edition ID. A copy
	 * without a language of its own is the main language's.
	 *
	 * @param string $type `wp_template` or `wp_template_part`.
	 * @param string $slug Slug, such as `header`.
	 * @return array<string,WP_Post>
	 */
	public function saved_copies( string $type, string $slug ): array {
		$query = new WP_Query(
			array(
				'post_type'              => $type,
				'post_status'            => array( 'publish' ),
				'name'                   => $slug,
				'edition'                => 'all',
				'posts_per_page'         => -1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Templates are few; WordPress finds them the same way.
				'tax_query'              => array(
					array(
						'taxonomy' => 'wp_theme',
						'field'    => 'name',
						'terms'    => get_stylesheet(),
					),
				),
			)
		);

		$editions = new ObjectEditions();
		$main     = $this->registry()->main()->id;
		$copies   = array();

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$edition = $editions->of_post( $post ) ?? $main;

			if ( ! isset( $copies[ $edition ] ) && $this->registry()->has( $edition ) ) {
				$copies[ $edition ] = $post;
			}
		}

		return $copies;
	}

	/**
	 * One sentence per way the languages show each template or template
	 * part that holds the switcher in some copy.
	 *
	 * @param list<array<string,mixed>> $found    Every switcher found.
	 * @param EditionsDocument          $document Editions.
	 * @return list<string>
	 */
	private function templates( array $found, EditionsDocument $document ): array {
		$slugs = array();

		foreach ( $found as $place ) {
			if ( 'block' !== ( $place['kind'] ?? null ) ) {
				continue;
			}

			foreach ( array(
				'template'      => 'wp_template',
				'template_part' => 'wp_template_part',
			) as $field => $type ) {
				if ( is_string( $place[ $field ] ?? null ) ) {
					$key = $type . '//' . $place[ $field ];

					$slugs[ $key ] ??= array(
						'type' => $type,
						'slug' => $place[ $field ],
						'ids'  => array(),
						'file' => false,
					);

					if ( is_int( $place['id'] ?? null ) ) {
						$slugs[ $key ]['ids'][] = $place['id'];
					} else {
						$slugs[ $key ]['file'] = true;
					}
				}
			}
		}//end foreach

		$lines = array();

		foreach ( $slugs as $template ) {
			$lines = array_merge( $lines, $this->template_lines( $template['type'], $template['slug'], $template['ids'], $template['file'], $document ) );
		}

		return $lines;
	}

	/**
	 * The sentences of one template or template part.
	 *
	 * @param string           $type     `wp_template` or `wp_template_part`.
	 * @phpstan-param 'wp_template'|'wp_template_part' $type
	 * @param string           $slug     Slug.
	 * @param int[]            $holding  Saved copies that hold the switcher.
	 * @phpstan-param list<int> $holding
	 * @param bool             $file     Whether the theme's file holds it.
	 * @param EditionsDocument $document Editions.
	 * @return list<string>
	 */
	private function template_lines( string $type, string $slug, array $holding, bool $file, EditionsDocument $document ): array {
		$copies = $this->saved_copies( $type, $slug );
		$main   = $document->main();
		$theme  = get_block_file_template( get_stylesheet() . '//' . $slug, $type );
		$groups = array();

		foreach ( $document->all() as $edition ) {
			$own = $copies[ $edition->id ] ?? null;

			if ( null !== $own ) {
				$group = in_array( (int) $own->ID, $holding, true ) ? self::OWN_WITH : self::OWN_WITHOUT;
			} elseif ( isset( $copies[ $main->id ] ) ) {
				$group = in_array( (int) $copies[ $main->id ]->ID, $holding, true ) ? self::MAIN_WITH : self::MAIN_WITHOUT;
			} elseif ( $theme instanceof WP_Block_Template ) {
				$group = $file ? self::THEME_WITH : self::THEME_WITHOUT;
			} else {
				// The theme has no such file and the language no copy: its pages show nothing of it.
				continue;
			}

			$groups[ $group ][] = $edition->name;
		}

		$header = 'wp_template_part' === $type && 'header' === $slug;
		$name   = $header ? '' : self::template_name( $type, $slug, $copies[ $main->id ] ?? null, $theme );
		// Placing the switcher in the header (`POST /switcher/placements`) needs the theme's header file.
		$again = $header && $theme instanceof WP_Block_Template;
		$lines = array();

		foreach ( array( self::OWN_WITH, self::MAIN_WITH, self::THEME_WITH, self::OWN_WITHOUT, self::MAIN_WITHOUT, self::THEME_WITHOUT ) as $group ) {
			if ( isset( $groups[ $group ] ) ) {
				$names   = Labels::language_list( $groups[ $group ] );
				$lines[] = $header ? self::header_sentence( $group, $names, $main->name, $again ) : self::template_sentence( $group, $names, $name, $main->name );
			}
		}

		return $lines;
	}

	/**
	 * A template or template part named for people: "the template "Single
	 * Posts"", "the template part "Footer"". A template is used only by the
	 * pages it is for, so its title says which.
	 *
	 * @param string                 $type  `wp_template` or `wp_template_part`.
	 * @param string                 $slug  Slug.
	 * @param WP_Post|null           $saved The main language's saved copy.
	 * @param WP_Block_Template|null $theme The theme's file.
	 * @return string
	 */
	private static function template_name( string $type, string $slug, ?WP_Post $saved, ?WP_Block_Template $theme ): string {
		$title = null === $saved ? '' : trim( wp_strip_all_tags( $saved->post_title ) );

		if ( '' === $title && null !== $theme ) {
			$title = trim( wp_strip_all_tags( (string) $theme->title ) );
		}

		$title = '' === $title ? $slug : $title;

		return 'wp_template' === $type
			/* translators: %s: Title of a template, such as "Single Posts". */
			? sprintf( __( 'the template "%s"', 'sitechorus' ), $title )
			/* translators: %s: Title of a template part, such as "Footer". */
			: sprintf( __( 'the template part "%s"', 'sitechorus' ), $title );
	}

	/**
	 * How languages show the header.
	 *
	 * @param string $group One of the groups above.
	 * @param string $names Language names, such as "English and German".
	 * @param string $main  Name of the main language.
	 * @param bool   $again Whether placing the switcher in the header can add it.
	 * @return string
	 */
	private static function header_sentence( string $group, string $names, string $main, bool $again ): string {
		$sentence = match ( $group ) {
			/* translators: %s: Language names, such as "English and German". */
			self::OWN_WITH => sprintf( __( '%s pages show the switcher in their own copy of the header.', 'sitechorus' ), $names ),
			/* translators: 1: Language names, such as "French", 2: Name of the main language, such as "English". */
			self::MAIN_WITH => sprintf( __( '%1$s pages have no header of their own, so they show the %2$s header, with the switcher.', 'sitechorus' ), $names, $main ),
			/* translators: %s: Language names, such as "English and French". */
			self::THEME_WITH => sprintf( __( '%s pages show the theme\'s header, with the switcher.', 'sitechorus' ), $names ),
			/* translators: %s: Language names, such as "Dutch". */
			self::OWN_WITHOUT => sprintf( __( '%s pages have their own copy of the header without the switcher, so they do not show it there.', 'sitechorus' ), $names ),
			/* translators: 1: Language names, such as "French", 2: Name of the main language, such as "English". */
			self::MAIN_WITHOUT => sprintf( __( '%1$s pages have no header of their own, so they show the %2$s header, without the switcher.', 'sitechorus' ), $names, $main ),
			/* translators: %s: Language names, such as "English and French". */
			default => sprintf( __( '%s pages show the theme\'s header, without the switcher.', 'sitechorus' ), $names ),
		};

		if ( $again && in_array( $group, array( self::OWN_WITHOUT, self::MAIN_WITHOUT, self::THEME_WITHOUT ), true ) ) {
			$sentence .= ' ' . __( 'Placing the switcher in the header again adds it.', 'sitechorus' );
		}

		return $sentence;
	}

	/**
	 * How languages show another template or template part.
	 *
	 * @param string $group One of the groups above.
	 * @param string $names Language names, such as "English and German".
	 * @param string $name  The template or part, such as "the template "Single Posts"".
	 * @param string $main  Name of the main language.
	 * @return string
	 */
	private static function template_sentence( string $group, string $names, string $name, string $main ): string {
		return match ( $group ) {
			/* translators: 1: Language names, such as "English and German", 2: A template or template part, such as "the template "Single Posts"". */
			self::OWN_WITH => sprintf( __( '%1$s pages show the switcher in their own copy of %2$s.', 'sitechorus' ), $names, $name ),
			/* translators: 1: Language names, such as "French", 2: A template or template part, such as "the template "Single Posts"", 3: Name of the main language, such as "English". */
			self::MAIN_WITH => sprintf( __( '%1$s pages have no copy of %2$s of their own, so they show the %3$s copy, with the switcher.', 'sitechorus' ), $names, $name, $main ),
			/* translators: 1: Language names, such as "English and French", 2: A template or template part, such as "the template "Single Posts"". */
			self::THEME_WITH => sprintf( __( '%1$s pages show %2$s as the theme has it, with the switcher.', 'sitechorus' ), $names, $name ),
			/* translators: 1: Language names, such as "Dutch", 2: A template or template part, such as "the template "Single Posts"". */
			self::OWN_WITHOUT => sprintf( __( '%1$s pages have their own copy of %2$s without the switcher, so they do not show it there.', 'sitechorus' ), $names, $name ),
			/* translators: 1: Language names, such as "French", 2: A template or template part, such as "the template "Single Posts"", 3: Name of the main language, such as "English". */
			self::MAIN_WITHOUT => sprintf( __( '%1$s pages have no copy of %2$s of their own, so they show the %3$s copy, without the switcher.', 'sitechorus' ), $names, $name, $main ),
			/* translators: 1: Language names, such as "English and French", 2: A template or template part, such as "the template "Single Posts"". */
			default => sprintf( __( '%1$s pages show %2$s as the theme has it, without the switcher.', 'sitechorus' ), $names, $name ),
		};
	}

	/**
	 * The sentences of menus that a theme menu location shows, through the
	 * main menu or one of its versions.
	 *
	 * @param list<array<string,mixed>> $found    Every switcher found.
	 * @param EditionsDocument          $document Editions.
	 * @return list<string>
	 */
	private function menu_locations( array $found, EditionsDocument $document ): array {
		$holding = self::found_menus( $found );
		$located = $this->located_menus();
		$mains   = array();

		foreach ( $holding as $menu ) {
			$main = $this->main_menu( $menu, $located );

			if ( in_array( $main, $located, true ) ) {
				$mains[ $main ] = true;
			}
		}

		$lines = array();

		foreach ( array_keys( $mains ) as $main ) {
			$lines = array_merge( $lines, $this->menu_lines( $main, $holding, $document ) );
		}

		return $lines;
	}

	/**
	 * The sentences of one main menu at a menu location.
	 *
	 * @param int              $main     Main menu term ID.
	 * @param int[]            $holding  Menus that hold the switcher.
	 * @phpstan-param list<int> $holding
	 * @param EditionsDocument $document Editions.
	 * @return list<string>
	 */
	private function menu_lines( int $main, array $holding, EditionsDocument $document ): array {
		$versions  = $this->menu_versions()->versions( $main );
		$name      = self::menu_name( $main );
		$has       = in_array( $main, $holding, true );
		$first     = $document->main();
		$no_own    = array();
		$lines     = array();
		$sentences = array();

		/**
		 * Languages whose own version of the menu holds the switcher, with the version.
		 *
		 * @var list<array{0:Edition,1:int}> $with
		 */
		$with = array();

		/**
		 * Languages whose own version of the menu does not hold it, with the version.
		 *
		 * @var list<array{0:Edition,1:int}> $without
		 */
		$without = array();

		foreach ( $document->all() as $edition ) {
			if ( $edition->id === $first->id ) {
				continue;
			}

			$version = $versions[ $edition->id ] ?? null;

			if ( null === $version ) {
				$no_own[] = $edition->name;
			} elseif ( in_array( $version, $holding, true ) ) {
				$with[] = array( $edition, $version );
			} else {
				$without[] = array( $edition, $version );
			}
		}

		$clauses = array_map(
			/* translators: 1: Language name, such as "German", 2: Language name, such as "German", 3: Name of the menu version, such as "Hauptmenü". */
			static fn ( array $entry ): string => sprintf( __( '%1$s pages in its %2$s version, "%3$s"', 'sitechorus' ), $entry[0]->name, $entry[0]->name, self::menu_name( $entry[1] ) ),
			$with
		);

		if ( $has ) {
			$sentences[] = array() === $clauses
				/* translators: 1: Name of the main language, such as "English", 2: Menu name, such as "Main menu". */
				? sprintf( __( '%1$s pages show the switcher in the menu "%2$s".', 'sitechorus' ), $first->name, $name )
				/* translators: 1: Name of the main language, such as "English", 2: Menu name, such as "Main menu", 3: Languages and their versions of the menu, such as "German pages in its German version, "Hauptmenü"". */
				: sprintf( __( '%1$s pages show the switcher in the menu "%2$s", and %3$s.', 'sitechorus' ), $first->name, $name, Labels::language_list( $clauses ) );
		} else {
			foreach ( $with as $entry ) {
				/* translators: 1: Language name, such as "German", 2: Menu name, such as "Main menu", 3: Name of the menu version, such as "Hauptmenü". */
				$sentences[] = sprintf( __( '%1$s pages show the switcher in their own version of "%2$s", "%3$s".', 'sitechorus' ), $entry[0]->name, $name, self::menu_name( $entry[1] ) );
			}
		}

		if ( $has && array() !== $no_own ) {
			/* translators: 1: Language names, such as "French", 2: Menu name, such as "Main menu". */
			$sentences[] = sprintf( __( '%1$s pages have no version of "%2$s", so they show it, with the switcher.', 'sitechorus' ), Labels::language_list( $no_own ), $name );
		}

		$missing = false;

		if ( ! $has ) {
			$missing = true;
			/* translators: 1: Name of the main language, such as "English", 2: Menu name, such as "Main menu". */
			$lines[] = sprintf( __( '%1$s pages show the menu "%2$s", without the switcher.', 'sitechorus' ), $first->name, $name );

			if ( array() !== $no_own ) {
				/* translators: 1: Language names, such as "French", 2: Menu name, such as "Main menu". */
				$lines[] = sprintf( __( '%1$s pages have no version of "%2$s", so they show it, without the switcher.', 'sitechorus' ), Labels::language_list( $no_own ), $name );
			}
		}

		foreach ( $without as $entry ) {
			$missing = true;
			/* translators: 1: Language name, such as "Dutch", 2: Menu name, such as "Main menu", 3: Name of the menu version, such as "Hoofdmenu". */
			$lines[] = sprintf( __( '%1$s pages show their own version of "%2$s", "%3$s", without the switcher.', 'sitechorus' ), $entry[0]->name, $name, self::menu_name( $entry[1] ) );
		}

		if ( $missing ) {
			/* translators: %s: Menu name, such as "Main menu". */
			$lines[] = sprintf( __( 'Placing the switcher in the menu "%s" again adds it there and in its versions.', 'sitechorus' ), $name );
		}

		return array_merge( $sentences, $lines );
	}

	/**
	 * One sentence for every other place that holds the switcher: the
	 * content of a post, a navigation menu or synced pattern, or a menu at
	 * no menu location.
	 *
	 * @param list<array<string,mixed>> $found Every switcher found.
	 * @param bool                      $also  Whether sentences about other places come before.
	 * @return list<string>
	 */
	private function elsewhere( array $found, bool $also ): array {
		$lines   = array();
		$posts   = array();
		$located = $this->located_menus();

		foreach ( $found as $place ) {
			if ( is_int( $place['post'] ?? null ) && ! isset( $posts[ $place['post'] ] ) ) {
				$posts[ $place['post'] ] = true;
				$lines[]                 = self::post_sentence( $place['post'], $also || array() !== $lines );
			}
		}

		foreach ( self::found_menus( $found ) as $menu ) {
			if ( ! in_array( $this->main_menu( $menu, $located ), $located, true ) ) {
				$lines[] = ( $also || array() !== $lines )
					/* translators: %s: Menu name, such as "Footer links". */
					? sprintf( __( 'The switcher is also in the menu "%s", which is at no menu location of the theme, so it shows only where that menu is placed, such as in a widget.', 'sitechorus' ), self::menu_name( $menu ) )
					/* translators: %s: Menu name, such as "Footer links". */
					: sprintf( __( 'The switcher is in the menu "%s", which is at no menu location of the theme, so it shows only where that menu is placed, such as in a widget.', 'sitechorus' ), self::menu_name( $menu ) );
			}
		}

		return $lines;
	}

	/**
	 * Where a switcher in a published post shows.
	 *
	 * @param int  $id   Post ID.
	 * @param bool $also Whether sentences about other places come before.
	 * @return string
	 */
	private static function post_sentence( int $id, bool $also ): string {
		$title = Labels::title( ObjectRef::post( $id ) );

		return match ( get_post_type( $id ) ) {
			'wp_navigation' => $also
				/* translators: %s: Title of the navigation menu in quotes, such as ""Header navigation"". */
				? sprintf( __( 'The switcher is also in the navigation menu %s, so it shows wherever that menu is used.', 'sitechorus' ), $title )
				/* translators: %s: Title of the navigation menu in quotes, such as ""Header navigation"". */
				: sprintf( __( 'The switcher is in the navigation menu %s, so it shows wherever that menu is used.', 'sitechorus' ), $title ),
			'wp_block' => $also
				/* translators: %s: Title of the synced pattern in quotes, such as ""Garden rule"". */
				? sprintf( __( 'The switcher is also in the synced pattern %s, so it shows wherever that pattern is used.', 'sitechorus' ), $title )
				/* translators: %s: Title of the synced pattern in quotes, such as ""Garden rule"". */
				: sprintf( __( 'The switcher is in the synced pattern %s, so it shows wherever that pattern is used.', 'sitechorus' ), $title ),
			default => $also
				/* translators: %s: Title of the page or post in quotes, such as ""Contact"". */
				? sprintf( __( 'The switcher is also in the content of %s, so it shows on that page.', 'sitechorus' ), $title )
				/* translators: %s: Title of the page or post in quotes, such as ""Contact"". */
				: sprintf( __( 'The switcher is in the content of %s, so it shows on that page.', 'sitechorus' ), $title ),
		};
	}

	/**
	 * The menu a location shows for a menu that holds the switcher: the
	 * menu itself when it is at a location, else the main menu it is a
	 * version of, else itself.
	 *
	 * @param int   $menu    Menu term ID.
	 * @param int[] $located Menus at the theme's menu locations.
	 * @phpstan-param list<int> $located
	 * @return int
	 */
	private function main_menu( int $menu, array $located ): int {
		if ( in_array( $menu, $located, true ) ) {
			return $menu;
		}

		return $this->menu_versions()->of( $menu )['menu'] ?? $menu;
	}

	/**
	 * The menus that hold a switcher item, each once.
	 *
	 * @param list<array<string,mixed>> $found Every switcher found.
	 * @return list<int>
	 */
	private static function found_menus( array $found ): array {
		$menus = array();

		foreach ( $found as $place ) {
			if ( 'menu_item' === ( $place['kind'] ?? null ) && is_int( $place['menu'] ?? null ) ) {
				$menus[ $place['menu'] ] = $place['menu'];
			}
		}

		return array_values( $menus );
	}

	/**
	 * The menus at the theme's registered menu locations.
	 *
	 * @return list<int>
	 */
	private function located_menus(): array {
		$assigned = get_nav_menu_locations();
		$menus    = array();

		foreach ( array_keys( get_registered_nav_menus() ) as $location ) {
			$menu = (int) ( $assigned[ $location ] ?? 0 );

			if ( $menu > 0 ) {
				$menus[] = $menu;
			}
		}

		return $menus;
	}

	/**
	 * A menu's name.
	 *
	 * @param int $menu Menu term ID.
	 * @return string
	 */
	private static function menu_name( int $menu ): string {
		$term = wp_get_nav_menu_object( $menu );

		return $term instanceof WP_Term ? $term->name : (string) $menu;
	}

	/**
	 * Editions.
	 *
	 * @return EditionRegistry
	 */
	private function registry(): EditionRegistry {
		return $this->editions ?? new EditionRegistry();
	}

	/**
	 * Menu versions.
	 *
	 * @return MenuVersions
	 */
	private function menu_versions(): MenuVersions {
		return $this->menus ?? new MenuVersions();
	}
}
