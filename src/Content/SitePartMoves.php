<?php
/**
 * Site parts that move between editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Storage\IndexTable;
use WP_Post;

/**
 * Templates, template parts, synced patterns, navigation menus and other
 * posts of a type visitors cannot open have a slug but no address, so a
 * slug another one uses in the target edition is nothing a person could
 * settle: the moving one gets a free slug there. Pages, posts and terms,
 * which have an address, are refused instead (`AddressConflicts`).
 *
 * A template or template part gets its slug with the edition it leaves in
 * front ("de-header"), never with a number behind it: WordPress shows the
 * template `page-2` on the page with the ID 2. Everything else gets the
 * number WordPress would give it ("main-menu-2").
 *
 * When a whole edition's content moves because the edition goes
 * (`$set_aside`), the target edition also goes on showing the site parts
 * it shows today:
 *
 * - A template or template part whose slug the main edition, the theme or
 *   a plugin uses gets a free slug too, and so does a template WordPress
 *   picks by its name (`single-post`, `front-page`), which would otherwise
 *   take the place of the one the target edition uses.
 * - A published navigation menu takes a date before the target edition's
 *   own ones, because a navigation block without a menu shows the newest
 *   (`WP_Navigation_Fallback`), and a translation has its original's date.
 *
 * A part that stays the translation of one in the main edition, and so
 * becomes the target edition's version of it, keeps its slug and date: it
 * is what that edition shows from then on, as with pages.
 *
 * @phpstan-import-type Move from AddressConflicts
 */
final class SitePartMoves {

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Member loader.
	 *
	 * @var Members
	 */
	private Members $members;

	/**
	 * Create the planner.
	 *
	 * @param EditionRegistry $registry Editions.
	 * @param Members         $members  Member loader.
	 */
	public function __construct( EditionRegistry $registry, Members $members ) {
		$this->registry = $registry;
		$this->members  = $members;
	}

	/**
	 * Whether posts of a type have no address visitors can open. A type
	 * that is not registered, such as one of a plugin that is switched off,
	 * may have one.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function has_no_address( string $post_type ): bool {
		return post_type_exists( $post_type ) && ! is_post_type_viewable( $post_type );
	}

	/**
	 * What the site parts among a set of moves need to change, worked out
	 * before anything moves, so a dry run and the real call agree.
	 *
	 * @param array $moves     Objects and the editions they move to.
	 * @phpstan-param list<Move> $moves
	 * @param bool  $set_aside Whether the target editions go on showing the site parts they show today.
	 * @return array<string,array<string,string>> Object key (`post:12`) => post fields: `post_name`, or `post_date` and `post_date_gmt`.
	 */
	public function plan( array $moves, bool $set_aside = false ): array {
		$changes = array();
		$renamed = array();
		$kept    = array();

		if ( ! IndexTable::is_ready() ) {
			return array();
		}

		foreach ( $moves as $move ) {
			$post = $move['item']->ref->is_post() ? get_post( $move['item']->ref->id ) : null;

			if ( ! $post instanceof WP_Post || ! self::has_no_address( $post->post_type ) || in_array( $post->post_status, AddressConflicts::NO_ADDRESS, true ) ) {
				continue;
			}

			$aside = $set_aside && ! $this->becomes_version( $move['item'], $move['edition'] );

			if ( $aside && 'wp_navigation' === $post->post_type && 'publish' === $post->post_status ) {
				$changes[ $move['item']->ref->key() ] = $this->date_behind( $post, $move['edition'] );
			}

			if ( '' === $post->post_name ) {
				continue;
			}

			$place = self::place( $post, $post->post_name, $move['edition'] );

			if ( isset( $kept[ $place ] ) || PostSlugs::is_used( $post, $post->post_name, $move['edition'] ) || ( $aside && $this->would_show( $post ) ) ) {
				$renamed[] = $move;
			} else {
				$kept[ $place ] = true;
			}
		}//end foreach

		// Those that keep their slug have it before the others choose a free one.
		foreach ( $renamed as $move ) {
			$post = get_post( $move['item']->ref->id );

			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$fixed  = TranslatableTypes::has_fixed_slug( $post->post_type );
			$base   = $fixed ? $this->members->edition_of( $move['item'] ) . '-' . $post->post_name : $post->post_name;
			$number = $fixed ? 1 : 2;

			do {
				$slug  = self::numbered( $base, $number );
				$place = self::place( $post, $slug, $move['edition'] );
				++$number;
			} while ( isset( $kept[ $place ] ) || PostSlugs::is_used( $post, $slug, $move['edition'] ) || ( $fixed && self::is_in_theme( $post, $slug ) ) );

			$kept[ $place ]                                    = true;
			$changes[ $move['item']->ref->key() ]['post_name'] = $slug;
		}

		return array_filter( $changes );
	}

	/**
	 * Write what `plan()` found for one post. Only these fields change: the
	 * post is not saved again, which would filter its blocks and give it a
	 * new revision. `plan()` finds nothing for terms, so no fields, no change.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string,string> $fields  Post fields, empty for everything that moves as it is.
	 */
	public static function apply( int $post_id, array $fields ): void {
		global $wpdb;

		if ( array() === $fields ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sets a slug found free and a date, without saving the post again; the cache is cleared below.
		$wpdb->update( $wpdb->posts, $fields, array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}

	/**
	 * Whether a moving object becomes the target edition's version of a
	 * site part of the main edition: it stays in its group, which has a
	 * member in the main edition and none in the target edition.
	 *
	 * @param ContentObject $item    Object.
	 * @param string        $edition Target edition.
	 * @return bool
	 */
	private function becomes_version( ContentObject $item, string $edition ): bool {
		$editions = array_map( static fn ( Member $member ): string => $member->edition, $this->members->group_of( $this->members->of( $item ) ) );

		return in_array( $this->registry->main()->id, $editions, true ) && ! in_array( $edition, $editions, true );
	}

	/**
	 * Whether a template or template part would be shown in the target
	 * edition in place of another one. WordPress finds both by their slug:
	 * the edition's own, else the main edition's, else the theme's or a
	 * plugin's; and it picks a template by names such as `single-post`, `single`
	 * and `index`, the first that exists.
	 *
	 * @param WP_Post $post Template, template part or another site part.
	 * @return bool
	 */
	private function would_show( WP_Post $post ): bool {
		if ( ! TranslatableTypes::has_fixed_slug( $post->post_type ) ) {
			return false;
		}

		if ( PostSlugs::is_used( $post, $post->post_name, $this->registry->main()->id ) ) {
			return true;
		}

		foreach ( 'wp_template' === $post->post_type ? array_keys( get_default_block_template_types() ) : array() as $name ) {
			if ( $post->post_name === $name || str_starts_with( $post->post_name, $name . '-' ) ) {
				return true;
			}
		}

		return self::is_in_theme( $post, $post->post_name );
	}

	/**
	 * Whether a template's or template part's theme has a file for a slug,
	 * or a plugin registered a template with it. WordPress looks for files
	 * in the active theme only, so another theme's folder is looked at too:
	 * its parts are shown again once someone switches back to it.
	 *
	 * @param WP_Post $post Template or template part.
	 * @param string  $slug Slug.
	 * @return bool
	 */
	private static function is_in_theme( WP_Post $post, string $slug ): bool {
		$theme = PostSlugs::theme_of( $post->ID );
		$type  = 'wp_template' === $post->post_type ? 'wp_template' : 'wp_template_part';

		return null !== get_block_file_template( $theme . '//' . $slug, $type )
			|| is_file( wp_get_theme( $theme )->get_file_path( get_block_theme_folders( $theme )[ $type ] . '/' . $slug . '.html' ) );
	}

	/**
	 * The date fields that put a navigation menu behind the published ones
	 * an edition shows, its own and the main edition's; none when it is
	 * older already or there are none.
	 *
	 * @param WP_Post $post    Navigation menu.
	 * @param string  $edition Target edition.
	 * @return array<string,string>
	 */
	private function date_behind( WP_Post $post, string $edition ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Asked once per navigation menu, before a language is removed.
		$oldest = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN(p.post_date) FROM %i AS p
				LEFT JOIN %i AS ei ON ei.object_type = 'post' AND ei.object_id = p.ID
				WHERE p.post_type = 'wp_navigation' AND p.post_status = 'publish' AND ( ei.edition IN ( %s, %s ) OR ei.edition IS NULL )",
				$wpdb->posts,
				( new IndexTable() )->name(),
				$edition,
				$this->registry->main()->id
			)
		);

		if ( ! is_string( $oldest ) || $post->post_date < $oldest ) {
			return array();
		}

		$date = gmdate( 'Y-m-d H:i:s', (int) strtotime( $oldest . ' UTC' ) - 1 );

		return array(
			'post_date'     => $date,
			'post_date_gmt' => get_gmt_from_date( $date ),
		);
	}

	/**
	 * What two site parts of one edition may not share: the slug among
	 * posts of the type, with the same theme or the same parent.
	 *
	 * @param WP_Post $post    Site part.
	 * @param string  $slug    Slug.
	 * @param string  $edition Edition ID.
	 * @return string
	 */
	private static function place( WP_Post $post, string $slug, string $edition ): string {
		$within = TranslatableTypes::has_fixed_slug( $post->post_type ) ? PostSlugs::theme_of( $post->ID ) : ( is_post_type_hierarchical( $post->post_type ) ? (string) $post->post_parent : '' );

		return implode( '|', array( $edition, $post->post_type, $within, $slug ) );
	}

	/**
	 * A slug with WordPress's number behind it, from 2 on, within the
	 * length of a slug.
	 *
	 * @param string $slug   Slug.
	 * @param int    $number Number.
	 * @return string
	 */
	private static function numbered( string $slug, int $number ): string {
		$suffix = $number < 2 ? '' : '-' . $number;

		return _truncate_post_slug( $slug, 200 - strlen( $suffix ) ) . $suffix;
	}
}
