<?php
/**
 * Finding and placing the switcher, for the API and WP-CLI.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;
use WP_Block_Template;
use WP_Error;
use WP_Post;
use WP_Term;

/**
 * Where the switcher is (`GET /switcher/placements`) and adding it in one
 * step (`POST /switcher/placements`), the setup checklist's "Add the
 * language switcher":
 *
 * - `header` (block themes) inserts the block at the end of the header
 *   template part, or right after its navigation block when it has one
 *   (then in the navigation's font size), in every edition's version of
 *   the part. A part that is still the theme's file is saved as the
 *   site's customised part, as the Site Editor would.
 * - `menu` adds the switcher item at the end of a menu (by default the one
 *   at the theme's first menu location) and of that menu's versions.
 *
 * A placement that is already there changes nothing.
 */
final class PlacementService {

	public const PLACEMENTS = array( 'header', 'menu' );

	/**
	 * Create the service.
	 *
	 * @param Placements|null      $placements Finder.
	 * @param Policy|null          $policy     Permission policy.
	 * @param ActivityLog|null     $activity   Activity log.
	 * @param EditionRegistry|null $editions   Editions.
	 * @param MenuVersions|null    $menus      Menu versions.
	 */
	public function __construct(
		private ?Placements $placements = null,
		private ?Policy $policy = null,
		private ?ActivityLog $activity = null,
		private ?EditionRegistry $editions = null,
		private ?MenuVersions $menus = null
	) {
		$this->placements ??= new Placements();
		$this->policy     ??= new Policy();
		$this->activity   ??= new ActivityLog();
		$this->editions   ??= new EditionRegistry();
		$this->menus      ??= new MenuVersions();
	}

	/**
	 * Where the switcher is, which languages' pages show it (`sentences`,
	 * every language, hidden ones too: only people who may see them read
	 * this), the last page that asked for it from PHP (`seen`), whether it
	 * is placed (found, or seen within the last 30 days), what the setup
	 * suggests and the kind of theme.
	 *
	 * @param Actor $actor Actor.
	 * @return array{found:list<array<string,mixed>>,seen:array{how:string,url:string,at:string}|null,sentences:list<string>,placed:bool,suggested:array{placement:string,menu_id:int|null},theme:array{kind:string}}
	 */
	public function report( Actor $actor ): array {
		$this->policy()->require_read_settings( $actor );

		$found = $this->placements()->found();
		$seen  = $this->placements()->seen();

		return array(
			'found'     => $found,
			'seen'      => $seen,
			'sentences' => $this->reach()->sentences( $found, ( new SettingsStore() )->get()->setup['switcher_placed'], $seen ),
			'placed'    => array() !== $found || null !== $seen,
			'suggested' => $this->suggested(),
			'theme'     => array( 'kind' => wp_is_block_theme() ? 'block' : 'classic' ),
		);
	}

	/**
	 * Add the switcher to the header or a menu.
	 *
	 * @param Actor    $actor     Actor.
	 * @param string   $placement `header` or `menu`.
	 * @param int|null $menu_id   Menu for `menu`; the suggested one when null.
	 * @param bool     $dry_run   Only report.
	 * @return array<string,mixed>
	 * @throws ServiceError When the placement is not possible.
	 */
	public function place( Actor $actor, string $placement, ?int $menu_id = null, bool $dry_run = false ): array {
		$this->policy()->require_place_switcher( $actor );

		if ( ! in_array( $placement, self::PLACEMENTS, true ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Choose "header" or "menu" for the switcher.', 'sitechorus' ),
				array( 'field' => 'placement' )
			);
			throw $refusal;
		}

		$result = 'header' === $placement ? $this->place_in_header( $dry_run ) : $this->place_in_menu( $menu_id, $dry_run );
		$report = array(
			'action'    => 'place_switcher',
			'dry_run'   => $dry_run,
			'changed'   => array() !== $result['changes'],
			'placement' => $placement,
			'changes'   => $result['changes'],
			'message'   => $result['message'],
			'links'     => (object) $result['links'],
		);

		if ( $dry_run ) {
			$report['summary'] = array() === $result['changes'] ? array( __( 'Nothing would change.', 'sitechorus' ) ) : $result['summary'];
		} elseif ( array() !== $result['changes'] ) {
			Placements::forget();
			// The log keeps what was done; the hint where to move it is for the screen.
			$this->activity()->record( $actor, 'switcher_placed', $result['fact'], null, '', '', array( 'placement' => $placement ) );
		}

		return $report;
	}

	/**
	 * What the setup suggests: `header` on a block theme with a header
	 * part, `menu` with the menu at the theme's first location on a
	 * classic theme that has one, else `none`.
	 *
	 * @return array{placement:string,menu_id:int|null}
	 */
	public function suggested(): array {
		if ( wp_is_block_theme() ) {
			return array(
				'placement' => null !== $this->theme_header() ? 'header' : 'none',
				'menu_id'   => null,
			);
		}

		$menu = $this->first_location_menu();

		return array(
			'placement' => null === $menu ? 'none' : 'menu',
			'menu_id'   => $menu,
		);
	}

	/**
	 * Add the block to every edition's header part.
	 *
	 * @param bool $dry_run Only report.
	 * @return array{changes:list<array<string,mixed>>,message:string,fact:string,summary:list<string>,links:array<string,string>}
	 */
	private function place_in_header( bool $dry_run ): array {
		$file = wp_is_block_theme() ? $this->theme_header() : null;

		if ( null === $file ) {
			$refusal = ServiceError::refused(
				'sitechorus_placement_unavailable',
				wp_is_block_theme()
					? __( 'Your theme has no header template part, so the switcher cannot be added there. Add it yourself: the "Language switcher" block, the menu item under Appearance → Menus, or the shortcode [sitechorus_switcher].', 'sitechorus' )
					: __( 'Your theme is a classic theme without a header template part. Add the switcher to a menu instead, or place it yourself: the "Language switcher" menu item under Appearance → Menus, the shortcode [sitechorus_switcher] or the sitechorus_switcher() template function.', 'sitechorus' ),
				array(
					'placement' => 'header',
					'theme'     => wp_is_block_theme() ? 'block' : 'classic',
				)
			);
			throw $refusal;
		}

		$main    = $this->editions()->main();
		$parts   = $this->saved_headers();
		$changes = array();
		$summary = array();

		if ( ! isset( $parts[ $main->id ] ) ) {
			$parts = array( $main->id => null ) + $parts;
		}

		foreach ( $parts as $edition => $part ) {
			$content = null === $part ? (string) $file->content : $part->post_content;

			if ( Placements::has_block( $content ) ) {
				continue;
			}

			$id = null === $part ? null : (int) $part->ID;

			if ( ! $dry_run ) {
				$id = $this->save_header( $part, $file, self::with_switcher( $content ), $edition );
			}

			$changes[] = array(
				'kind'    => 'template_part',
				'id'      => $id,
				'slug'    => $file->slug,
				'edition' => $edition,
				'created' => null === $part,
			);
			/* translators: %s: Language ID. */
			$summary[] = sprintf( __( 'Add the switcher to the header in %s.', 'sitechorus' ), $edition );
		}//end foreach

		return array(
			'changes' => $changes,
			'message' => array() === $changes
				? __( 'The switcher is already in your header.', 'sitechorus' )
				: __( 'Added the switcher to your header. Open the Site Editor to move or style it.', 'sitechorus' ),
			'fact'    => __( 'Added the switcher to the header.', 'sitechorus' ),
			'summary' => $summary,
			'links'   => array(
				'site_editor' => add_query_arg(
					array(
						'postType' => 'wp_template_part',
						'postId'   => rawurlencode( $file->id ),
						'canvas'   => 'edit',
					),
					admin_url( 'site-editor.php' )
				),
			),
		);
	}

	/**
	 * Add the item to a menu and its versions.
	 *
	 * @param int|null $menu_id Menu; the suggested one when null.
	 * @param bool     $dry_run Only report.
	 * @return array{changes:list<array<string,mixed>>,message:string,fact:string,summary:list<string>,links:array<string,string>}
	 */
	private function place_in_menu( ?int $menu_id, bool $dry_run ): array {
		$menu_id ??= $this->first_location_menu();

		if ( null === $menu_id ) {
			$refusal = ServiceError::refused(
				'sitechorus_placement_unavailable',
				__( 'Your theme has no menu at a menu location to add the switcher to. Name a menu, or place the switcher yourself: the "Language switcher" block, the menu item under Appearance → Menus, or the shortcode [sitechorus_switcher].', 'sitechorus' ),
				array( 'placement' => 'menu' )
			);
			throw $refusal;
		}

		$menu = wp_get_nav_menu_object( $menu_id );

		if ( ! $menu instanceof WP_Term || (int) $menu->term_id !== $menu_id ) {
			$refusal = ServiceError::not_found(
				'sitechorus_menu_not_found',
				/* translators: %d: Menu ID. */
				sprintf( __( 'There is no menu with the ID %d.', 'sitechorus' ), $menu_id ),
				array( 'menu' => $menu_id )
			);
			throw $refusal;
		}

		$of      = $this->menus()->of( $menu_id );
		$targets = array( $menu_id => null === $of ? $this->editions()->main()->id : $of['edition'] );

		if ( null === $of ) {
			foreach ( $this->menus()->versions( $menu_id ) as $edition => $version ) {
				$targets[ (int) $version ] = (string) $edition;
			}
		}

		$changes = array();
		$summary = array();

		foreach ( $targets as $target => $edition ) {
			if ( Placements::menu_has_switcher( $target ) ) {
				continue;
			}

			$item = null;

			if ( ! $dry_run ) {
				$item = $this->add_menu_item( $target );
			}

			$changes[]   = array(
				'kind'    => 'menu_item',
				'menu'    => $target,
				'item'    => $item,
				'edition' => $edition,
				'created' => true,
			);
			$target_menu = wp_get_nav_menu_object( $target );
			/* translators: %s: Menu name. */
			$summary[] = sprintf( __( 'Add the switcher to the end of the menu "%s".', 'sitechorus' ), $target_menu instanceof WP_Term ? $target_menu->name : (string) $target );
		}//end foreach

		return array(
			'changes' => $changes,
			'message' => array() === $changes
				/* translators: %s: Menu name. */
				? sprintf( __( 'The switcher is already in the menu "%s".', 'sitechorus' ), $menu->name )
				/* translators: %s: Menu name. */
				: sprintf( __( 'Added the switcher to the end of the menu "%s" and its versions in other languages. Open Appearance → Menus to move it or change how it looks.', 'sitechorus' ), $menu->name ),
			/* translators: %s: Menu name. */
			'fact'    => sprintf( __( 'Added the switcher to the end of the menu "%s" and its versions in other languages.', 'sitechorus' ), $menu->name ),
			'summary' => $summary,
			'links'   => array(
				'menus' => add_query_arg(
					array(
						'action' => 'edit',
						'menu'   => $menu_id,
					),
					admin_url( 'nav-menus.php' )
				),
			),
		);
	}

	/**
	 * Add a switcher item at the end of a menu.
	 *
	 * @param int $menu Menu term ID.
	 * @return int The new item's ID.
	 * @throws ServiceError When WordPress refuses the item.
	 */
	private function add_menu_item( int $menu ): int {
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'   => MenuItem::TYPE,
				'menu-item-object' => MenuItem::TYPE,
				'menu-item-title'  => __( 'Language switcher', 'sitechorus' ),
				'menu-item-status' => 'publish',
			)
		);

		if ( $item instanceof WP_Error || ! is_int( $item ) || $item <= 0 ) {
			$refusal = ServiceError::refused(
				'sitechorus_placement_failed',
				__( 'WordPress could not add the switcher to the menu. Add it under Appearance → Menus instead.', 'sitechorus' ),
				array(
					'menu'   => $menu,
					'reason' => $item instanceof WP_Error ? $item->get_error_code() : 'unknown',
				)
			);
			throw $refusal;
		}

		return $item;
	}

	/**
	 * Save a header part with the switcher: the edition's saved part, or a
	 * new saved part from the theme's file for the main edition.
	 *
	 * @param WP_Post|null      $part    Saved part, null to create one.
	 * @param WP_Block_Template $file    The theme's header part.
	 * @param string            $content New content.
	 * @param string            $edition Edition ID.
	 * @return int The part's post ID.
	 * @throws ServiceError When WordPress refuses the change.
	 */
	private function save_header( ?WP_Post $part, WP_Block_Template $file, string $content, string $edition ): int {
		if ( null !== $part ) {
			$saved = wp_update_post(
				wp_slash(
					array(
						'ID'           => (int) $part->ID,
						'post_content' => $content,
					)
				),
				true
			);
		} else {
			$saved = EditionContext::creating_in(
				$edition,
				static fn () => wp_insert_post(
					wp_slash(
						array(
							'post_type'    => 'wp_template_part',
							'post_status'  => 'publish',
							'post_name'    => $file->slug,
							'post_title'   => '' !== $file->title ? $file->title : $file->slug,
							'post_excerpt' => $file->description,
							'post_content' => $content,
						)
					),
					true
				)
			);

			if ( is_int( $saved ) && $saved > 0 ) {
				wp_set_post_terms( $saved, array( get_stylesheet() ), 'wp_theme' );
				wp_set_post_terms( $saved, array( '' !== (string) $file->area ? (string) $file->area : 'header' ), 'wp_template_part_area' );
			}
		}//end if

		if ( ! is_int( $saved ) || $saved <= 0 ) {
			$refusal = ServiceError::refused(
				'sitechorus_placement_failed',
				__( 'WordPress could not save the header. Add the switcher in the Site Editor instead.', 'sitechorus' ),
				array(
					'edition' => $edition,
					'reason'  => $saved instanceof WP_Error ? $saved->get_error_code() : 'unknown',
				)
			);
			throw $refusal;
		}

		return $saved;
	}

	/**
	 * Block content with the switcher right after the first navigation
	 * block, in its font size, or at the end when there is none. Theme
	 * patterns the content refers to are written out first, as the Site
	 * Editor does when it saves a part, so a navigation block inside one is
	 * found.
	 *
	 * @param string $content Block content.
	 * @return string
	 */
	public static function with_switcher( string $content ): string {
		$switcher = array(
			'blockName'    => Switcher::BLOCK,
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
		$blocks   = resolve_pattern_blocks( parse_blocks( $content ) );
		$inserted = self::insert_after_navigation( $blocks, $switcher );

		if ( null === $inserted ) {
			$blocks[] = $switcher;
			$inserted = $blocks;
		}

		return serialize_blocks( $inserted );
	}

	/**
	 * Blocks with the switcher inserted right after the first navigation
	 * block, at whatever depth; null when there is none.
	 *
	 * @param array<mixed>        $blocks Parsed blocks.
	 * @param array<string,mixed> $insert The switcher's block.
	 * @return array<mixed>|null
	 */
	private static function insert_after_navigation( array $blocks, array $insert ): ?array {
		foreach ( $blocks as $index => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( 'core/navigation' === ( $block['blockName'] ?? null ) ) {
				$insert['attrs'] = self::navigation_size( is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array() );
				array_splice( $blocks, (int) $index + 1, 0, array( $insert ) );

				return $blocks;
			}

			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();

			foreach ( $inner as $position => $child ) {
				if ( ! is_array( $child ) ) {
					continue;
				}

				$changed = 'core/navigation' === ( $child['blockName'] ?? null ) ? null : self::insert_after_navigation( array( $child ), $insert );

				if ( 'core/navigation' === ( $child['blockName'] ?? null ) ) {
					$navigation      = is_array( $child['attrs'] ?? null ) ? $child['attrs'] : array();
					$insert['attrs'] = self::navigation_size( $navigation );
					array_splice( $inner, (int) $position + 1, 0, array( $insert ) );
					$blocks[ $index ]['innerBlocks']  = $inner;
					$blocks[ $index ]['innerContent'] = self::content_with_block_after( is_array( $block['innerContent'] ?? null ) ? $block['innerContent'] : array(), (int) $position );
					$blocks[ $index ]['attrs']        = self::with_navigation_gap( is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array(), $navigation );

					return $blocks;
				}

				if ( null !== $changed ) {
					$inner[ $position ]              = $changed[0];
					$blocks[ $index ]['innerBlocks'] = $inner;

					return $blocks;
				}
			}//end foreach
		}//end foreach

		return null;
	}

	/**
	 * The switcher's attributes next to a navigation block: the
	 * navigation's font size, so both read as one line. Many themes give
	 * the navigation a size of its own (Twenty Twenty-Five `medium`, where
	 * the page's text is `large`), and the switcher would inherit the page's
	 * size. It is the size set on the navigation block, or else the one the
	 * site's styles give navigation blocks; without either, both inherit the
	 * same size and nothing is written. It is written as the block's own
	 * font size, which people see and change in the Site Editor.
	 *
	 * @param array<string,mixed> $navigation Attributes of the navigation block.
	 * @return array<string,mixed>
	 */
	private static function navigation_size( array $navigation ): array {
		$preset = $navigation['fontSize'] ?? null;
		$size   = $navigation['style']['typography']['fontSize'] ?? null;

		if ( is_string( $preset ) && '' !== $preset ) {
			return array( 'fontSize' => $preset );
		}

		if ( ! is_string( $size ) || '' === $size ) {
			// WordPress answers with every style when this one is not set.
			$size = wp_get_global_styles( array( 'typography', 'fontSize' ), array( 'block_name' => 'core/navigation' ) );
		}

		if ( ! is_string( $size ) || '' === $size ) {
			return array();
		}

		if ( 1 === preg_match( '/^var(?:\(--wp--preset--font-size--|:preset\|font-size\|)([a-z0-9-]+)\)?$/', $size, $found ) ) {
			return array( 'fontSize' => $found[1] );
		}

		return array( 'style' => array( 'typography' => array( 'fontSize' => $size ) ) );
	}

	/**
	 * The attributes of the block that holds the navigation, so the
	 * switcher next to it gets the navigation's own spacing as the block
	 * gap. A gap that names a spacing size the theme does not define (as
	 * Twenty Twenty-Five's header does with `var:preset|spacing|10`) gives
	 * no gap at all and glues the switcher to the last menu item
	 * ("ContactEnglish"); it is replaced with the navigation's own gap, or
	 * removed so the theme's block gap applies, which the navigation uses
	 * between its items.
	 *
	 * @param array<string,mixed> $attrs      Attributes of the block that holds the navigation.
	 * @param array<string,mixed> $navigation Attributes of the navigation block.
	 * @return array<string,mixed>
	 */
	private static function with_navigation_gap( array $attrs, array $navigation ): array {
		$gap = $attrs['style']['spacing']['blockGap'] ?? null;

		if ( ! is_string( $gap ) || self::defined_gap( $gap ) ) {
			return $attrs;
		}

		$own = $navigation['style']['spacing']['blockGap'] ?? null;

		if ( is_string( $own ) && self::defined_gap( $own ) ) {
			$attrs['style']['spacing']['blockGap'] = $own;

			return $attrs;
		}

		unset( $attrs['style']['spacing']['blockGap'] );

		if ( array() === $attrs['style']['spacing'] ) {
			unset( $attrs['style']['spacing'] );
		}

		if ( array() === $attrs['style'] ) {
			unset( $attrs['style'] );
		}

		return $attrs;
	}

	/**
	 * Whether a block gap gives a space: any value but a spacing preset
	 * the theme and WordPress do not define.
	 *
	 * @param string $gap Block gap, such as `var:preset|spacing|20` or `1rem`.
	 * @return bool
	 */
	private static function defined_gap( string $gap ): bool {
		if ( ! str_starts_with( $gap, 'var:preset|spacing|' ) ) {
			return '' !== trim( $gap );
		}

		$slug  = substr( $gap, strlen( 'var:preset|spacing|' ) );
		$sizes = function_exists( 'wp_get_global_settings' ) ? wp_get_global_settings( array( 'spacing', 'spacingSizes' ) ) : array();

		foreach ( is_array( $sizes ) ? $sizes : array() as $origin ) {
			foreach ( is_array( $origin ) ? $origin : array() as $size ) {
				if ( is_array( $size ) && ( $size['slug'] ?? null ) === $slug ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * A block's inner content with a place for one more inner block after
	 * the inner block at a position.
	 *
	 * @param array<mixed> $content  Inner content: strings and null for each inner block.
	 * @param int          $position Position of the inner block to insert after.
	 * @return array<mixed>
	 */
	private static function content_with_block_after( array $content, int $position ): array {
		$seen = -1;

		foreach ( $content as $index => $chunk ) {
			if ( null === $chunk && ++$seen === $position ) {
				array_splice( $content, (int) $index + 1, 0, array( null ) );

				return $content;
			}
		}

		$content[] = null;

		return $content;
	}

	/**
	 * The active theme's own header part (its file), or null.
	 *
	 * @return WP_Block_Template|null
	 */
	private function theme_header(): ?WP_Block_Template {
		$file = get_block_file_template( get_stylesheet() . '//header', 'wp_template_part' );

		return $file instanceof WP_Block_Template ? $file : null;
	}

	/**
	 * The saved header parts of the active theme, by edition ID.
	 *
	 * @return array<string,WP_Post>
	 */
	private function saved_headers(): array {
		return $this->reach()->saved_copies( 'wp_template_part', 'header' );
	}

	/**
	 * Which languages' pages show what was found.
	 *
	 * @return PlacementReach
	 */
	private function reach(): PlacementReach {
		return new PlacementReach( $this->editions(), $this->menus() );
	}

	/**
	 * The menu at the theme's first registered menu location, or null.
	 *
	 * @return int|null
	 */
	private function first_location_menu(): ?int {
		$locations = array_keys( get_registered_nav_menus() );
		$assigned  = get_nav_menu_locations();
		$first     = $locations[0] ?? null;
		$menu      = null === $first ? 0 : (int) ( $assigned[ $first ] ?? 0 );

		return $menu > 0 && wp_get_nav_menu_object( $menu ) instanceof WP_Term ? $menu : null;
	}

	/**
	 * Finder.
	 *
	 * @return Placements
	 */
	private function placements(): Placements {
		return $this->placements ?? new Placements();
	}

	/**
	 * Policy.
	 *
	 * @return Policy
	 */
	private function policy(): Policy {
		return $this->policy ?? new Policy();
	}

	/**
	 * Activity log.
	 *
	 * @return ActivityLog
	 */
	private function activity(): ActivityLog {
		return $this->activity ?? new ActivityLog();
	}

	/**
	 * Editions.
	 *
	 * @return EditionRegistry
	 */
	private function editions(): EditionRegistry {
		return $this->editions ?? new EditionRegistry();
	}

	/**
	 * Menu versions.
	 *
	 * @return MenuVersions
	 */
	private function menus(): MenuVersions {
		return $this->menus ?? new MenuVersions();
	}
}
