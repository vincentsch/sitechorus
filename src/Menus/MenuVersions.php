<?php
/**
 * The link between a menu and its versions in other editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Menus;

use WP_Term;

/**
 * A menu (a `nav_menu` term) can have one version per edition other than the
 * main one. The link is two term meta values and nothing else:
 *
 * - on the main menu, `_sitechorus_menu_versions`: edition ID => version menu ID;
 * - on each version, `_sitechorus_menu_of`: `{ menu, edition }`.
 *
 * Menus are not a translatable taxonomy and never join translation groups.
 * Deleting a version removes it from its main menu's list; deleting a main
 * menu removes the link from its versions, which stay as ordinary menus.
 */
final class MenuVersions {

	public const VERSIONS_META = '_sitechorus_menu_versions';

	public const OF_META = '_sitechorus_menu_of';

	public const TAXONOMY = 'nav_menu';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'pre_delete_term', array( self::class, 'forget_deleted' ), 10, 2 );
	}

	/**
	 * The versions of a main menu that still exist, by edition ID.
	 *
	 * @param int $menu Menu term ID.
	 * @return array<string,int>
	 */
	public function versions( int $menu ): array {
		$stored   = get_term_meta( $menu, self::VERSIONS_META, true );
		$versions = array();

		foreach ( is_array( $stored ) ? $stored : array() as $edition => $version ) {
			if ( is_string( $edition ) && is_numeric( $version ) && (int) $version > 0 && $this->is_menu( (int) $version ) ) {
				$versions[ $edition ] = (int) $version;
			}
		}

		return $versions;
	}

	/**
	 * The main menu and edition of a version, or null for a menu that is no
	 * version.
	 *
	 * @param int $menu Menu term ID.
	 * @return array{menu:int,edition:string}|null
	 */
	public function of( int $menu ): ?array {
		return self::read_of( get_term_meta( $menu, self::OF_META, true ) );
	}

	/**
	 * Link a version to its main menu.
	 *
	 * @param int    $main    Main menu term ID.
	 * @param string $edition Edition ID.
	 * @param int    $version Version menu term ID.
	 */
	public function link( int $main, string $edition, int $version ): void {
		$versions             = $this->versions( $main );
		$versions[ $edition ] = $version;

		update_term_meta( $main, self::VERSIONS_META, $versions );
		update_term_meta( $version, self::OF_META, self::of_value( $main, $edition ) );
	}

	/**
	 * Remove the link between a main menu and its version in an edition.
	 * Both menus stay.
	 *
	 * @param int    $main    Main menu term ID.
	 * @param string $edition Edition ID.
	 */
	public function unlink( int $main, string $edition ): void {
		$stored   = get_term_meta( $main, self::VERSIONS_META, true );
		$versions = is_array( $stored ) ? $stored : array();
		$version  = (int) ( $versions[ $edition ] ?? 0 );

		unset( $versions[ $edition ] );
		$this->store_versions( $main, $versions );

		if ( $version > 0 && $this->of( $version ) === self::of_value( $main, $edition ) ) {
			delete_term_meta( $version, self::OF_META );
		}
	}

	/**
	 * The stored `_sitechorus_menu_of` value of a version. Always written in
	 * this form, so a lookup can match it exactly.
	 *
	 * @param int    $main    Main menu term ID.
	 * @param string $edition Edition ID.
	 * @return array{menu:int,edition:string}
	 */
	public static function of_value( int $main, string $edition ): array {
		return array(
			'menu'    => $main,
			'edition' => $edition,
		);
	}

	/**
	 * A stored `_sitechorus_menu_of` value, or null when it is none.
	 *
	 * @param mixed $stored Stored value.
	 * @return array{menu:int,edition:string}|null
	 */
	public static function read_of( mixed $stored ): ?array {
		if ( ! is_array( $stored ) || ! is_numeric( $stored['menu'] ?? null ) || ! is_string( $stored['edition'] ?? null ) || (int) $stored['menu'] <= 0 ) {
			return null;
		}

		return self::of_value( (int) $stored['menu'], $stored['edition'] );
	}

	/**
	 * When a menu is deleted: a version leaves its main menu's list, and a
	 * main menu's versions lose their link and stay as ordinary menus.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $taxonomy Taxonomy.
	 */
	public static function forget_deleted( mixed $term_id, mixed $taxonomy ): void {
		if ( self::TAXONOMY !== $taxonomy || ! is_numeric( $term_id ) ) {
			return;
		}

		$menus = new self();
		$menu  = (int) $term_id;
		$of    = $menus->of( $menu );

		if ( null !== $of ) {
			$stored   = get_term_meta( $of['menu'], self::VERSIONS_META, true );
			$versions = is_array( $stored ) ? $stored : array();

			if ( (int) ( $versions[ $of['edition'] ] ?? 0 ) === $menu ) {
				unset( $versions[ $of['edition'] ] );
				$menus->store_versions( $of['menu'], $versions );
			}
		}

		$stored = get_term_meta( $menu, self::VERSIONS_META, true );

		foreach ( is_array( $stored ) ? $stored : array() as $edition => $version ) {
			if ( is_string( $edition ) && is_numeric( $version ) && $menus->of( (int) $version ) === self::of_value( $menu, $edition ) ) {
				delete_term_meta( (int) $version, self::OF_META );
			}
		}
	}

	/**
	 * Store a main menu's versions, or remove the meta when none are left.
	 *
	 * @param int                $main     Main menu term ID.
	 * @param array<mixed,mixed> $versions Edition ID => version menu ID.
	 */
	private function store_versions( int $main, array $versions ): void {
		if ( array() === $versions ) {
			delete_term_meta( $main, self::VERSIONS_META );
			return;
		}

		update_term_meta( $main, self::VERSIONS_META, $versions );
	}

	/**
	 * Whether a menu exists.
	 *
	 * @param int $menu Term ID.
	 * @return bool
	 */
	private function is_menu( int $menu ): bool {
		$term = get_term( $menu, self::TAXONOMY );

		return $term instanceof WP_Term;
	}
}
