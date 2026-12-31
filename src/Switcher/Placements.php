<?php
/**
 * Where the switcher is on the site.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

use SiteChorus\Compat\Polylang\Layer as PolylangLayer;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use WP_Block_Template;
use WP_Post;
use WP_Query;
use wpdb;

/**
 * Finds every switcher on the site: its block in templates and template
 * parts (saved ones and the active theme's files) and in published posts,
 * its menu item in any menu (and Polylang's switcher items while the
 * Polylang layer is active, so an imported switcher counts as placed), and
 * its shortcode in any published post. The answer is kept in a transient
 * and forgotten when posts, menus, plugins or the theme change.
 *
 * A switcher that a theme or a plugin prints from PHP is stored nowhere, so
 * front-end pages that ask for the switcher note it (`note()`): the
 * template function, `pll_the_languages()` through the Polylang layer, the
 * shortcode and the block, also where they print nothing because the
 * visitor can see only one language. The record (`seen()`) is one small
 * autoloaded option, written at most once a day, that counts while its
 * theme is active and for 30 days after it was last written. The switcher
 * is placed (`placed()`) when it is found or seen.
 */
final class Placements {

	public const CACHE = 'sitechorus_switcher_placements';

	/**
	 * The record of the last front-end page that asked for the switcher:
	 * `{ theme, how, url, at }`.
	 */
	public const SEEN = 'sitechorus_switcher_seen';

	/**
	 * The ways a page asks for the switcher.
	 */
	public const WAYS = array( 'template_function', 'polylang', 'shortcode', 'block' );

	/**
	 * How long a record counts after it was last written.
	 */
	private const SEEN_FOR = 30 * DAY_IN_SECONDS;

	/**
	 * How old a record gets before a page that asks writes it again.
	 */
	private const SEEN_EVERY = DAY_IN_SECONDS;

	/**
	 * The longest page address the record keeps; a longer one is recorded
	 * as the home of the page's language.
	 */
	private const ADDRESS_LENGTH = 300;

	/**
	 * Whether this request already noted the switcher.
	 *
	 * @var bool
	 */
	private static bool $noted = false;

	/**
	 * Marker of the block in saved content.
	 */
	private const BLOCK_MARKER = '<!-- wp:sitechorus/switcher';

	/**
	 * Marker of the shortcode in saved content.
	 */
	private const SHORTCODE_MARKER = '[sitechorus_switcher';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		foreach ( array( 'save_post', 'deleted_post', 'wp_update_nav_menu', 'wp_delete_nav_menu', 'switch_theme', 'activated_plugin', 'deactivated_plugin' ) as $hook ) {
			add_action( $hook, array( self::class, 'forget' ), 10, 0 );
		}
	}

	/**
	 * Forget the cached answer.
	 */
	public static function forget(): void {
		delete_transient( self::CACHE );
	}

	/**
	 * Note that a front-end page asked for the switcher: through the
	 * template function (`template_function`), `pll_the_languages()`
	 * (`polylang`), the shortcode (`shortcode`) or the block (`block`).
	 * It counts before the switcher decides what to show, so a page that
	 * shows this visitor nothing (they can see only one language) counts
	 * too.
	 *
	 * Only front-end pages count, and no feed or embed: never the admin,
	 * REST requests (the block editor's preview of the block), WP-Cron,
	 * WP-CLI, background work or a page served inside another request. The
	 * record is written at most once a day: when there is none, when it
	 * names another theme, or when it is more than a day old. A page that
	 * asks again writes nothing more.
	 *
	 * @param string $how How the page asked, one of `WAYS`.
	 */
	public static function note( string $how ): void {
		if ( self::$noted || ! in_array( $how, self::WAYS, true ) || ! self::on_page() ) {
			return;
		}

		self::$noted = true;

		$theme = get_stylesheet();
		$now   = time();

		if ( ! self::writes( self::read( self::stored() ), $theme, $now ) ) {
			return;
		}

		update_option(
			self::SEEN,
			array(
				'theme' => $theme,
				'how'   => $how,
				'url'   => self::page_address(),
				'at'    => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			),
			true
		);
	}

	/**
	 * Forget that this request noted the switcher, as a new request would.
	 */
	public static function forget_note(): void {
		self::$noted = false;
	}

	/**
	 * The last front-end page that asked for the switcher, while its record
	 * counts: it names the active theme and was written within the last
	 * 30 days. A theme that stops printing the switcher therefore stops
	 * counting by itself, and another theme makes it stale at once.
	 *
	 * @return array{how:string,url:string,at:string}|null How the page asked, its address and when (ISO 8601, UTC); null when no record counts.
	 */
	public function seen(): ?array {
		$stored = self::read( self::stored() );

		if ( null === $stored || ! self::counts( $stored, get_stylesheet(), time() ) ) {
			return null;
		}

		return array(
			'how' => $stored['how'],
			'url' => $stored['url'],
			'at'  => $stored['at'],
		);
	}

	/**
	 * Whether the switcher is placed: found anywhere (`found()`), or seen on
	 * a page within the last 30 days (`seen()`).
	 *
	 * @return bool
	 */
	public function placed(): bool {
		return null !== $this->seen() || array() !== $this->found();
	}

	/**
	 * Whether a page that asks for the switcher writes the record: when
	 * there is none, when it names another theme, or when it is more than a
	 * day old (or more than a day ahead, when clocks disagree).
	 *
	 * @param array{theme:string,time:int}|null $stored The stored record (`read()`).
	 * @param string                            $theme  The active theme's stylesheet.
	 * @param int                               $now    Now, as a timestamp.
	 * @return bool
	 */
	public static function writes( ?array $stored, string $theme, int $now ): bool {
		return null === $stored || $theme !== $stored['theme'] || abs( $now - $stored['time'] ) > self::SEEN_EVERY;
	}

	/**
	 * Whether a record counts: it names the active theme and was written
	 * within the last 30 days. A record from the future (clocks that
	 * disagree) counts like a new one, by up to a day.
	 *
	 * @param array{theme:string,time:int} $stored The stored record (`read()`).
	 * @param string                       $theme  The active theme's stylesheet.
	 * @param int                          $now    Now, as a timestamp.
	 * @return bool
	 */
	public static function counts( array $stored, string $theme, int $now ): bool {
		$age = $now - $stored['time'];

		return $theme === $stored['theme'] && $age <= self::SEEN_FOR && $age >= -self::SEEN_EVERY;
	}

	/**
	 * A stored record with its time, or null when there is none or it
	 * cannot be read.
	 *
	 * @param mixed $stored The option's value.
	 * @return array{theme:string,how:string,url:string,at:string,time:int}|null
	 */
	public static function read( mixed $stored ): ?array {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		$theme = $stored['theme'] ?? null;
		$how   = $stored['how'] ?? null;
		$url   = $stored['url'] ?? null;
		$at    = $stored['at'] ?? null;
		$time  = is_string( $at ) ? strtotime( $at ) : false;

		if ( ! is_string( $theme ) || ! is_string( $how ) || ! in_array( $how, self::WAYS, true ) || ! is_string( $url ) || ! is_string( $at ) || false === $time ) {
			return null;
		}

		return array(
			'theme' => $theme,
			'how'   => $how,
			'url'   => $url,
			'at'    => $at,
			'time'  => $time,
		);
	}

	/**
	 * The record as stored, read from the autoloaded options WordPress
	 * already loaded, so a page or a screen on a site without a record makes
	 * no query for it.
	 *
	 * @return mixed
	 */
	private static function stored(): mixed {
		$all = wp_load_alloptions();
		$raw = $all[ self::SEEN ] ?? null;

		return null === $raw ? null : maybe_unserialize( $raw );
	}

	/**
	 * Whether this request serves a front-end page people look at: no
	 * admin screen or admin AJAX, REST request, WP-Cron, WP-CLI, background
	 * work or page served inside another request, and a main query that is
	 * no feed or embed.
	 *
	 * @return bool
	 */
	private static function on_page(): bool {
		global $wp_the_query;

		if ( ! RequestContext::is_front() || RequestContext::is_trusted() || null !== RequestContext::page_run_viewer() ) {
			return false;
		}

		return ! $wp_the_query instanceof WP_Query || ( ! $wp_the_query->is_feed() && ! $wp_the_query->is_embed() );
	}

	/**
	 * The address of the page being served, without its query string and
	 * fragment, so the record holds nothing a visitor typed. Search results
	 * and pages that answer 404, whose address is whatever a visitor asked
	 * for, a host that is not the site's and an address longer than 300
	 * characters give the home of the page's language instead.
	 *
	 * @return string
	 */
	private static function page_address(): string {
		global $wp_the_query;

		$urls = EditionUrls::current();
		$home = $urls->home( CurrentRequest::edition() );

		if ( $wp_the_query instanceof WP_Query && ( $wp_the_query->is_search() || $wp_the_query->is_404() ) ) {
			return $home;
		}

		$host    = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$uri     = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$page    = '' === $host ? null : $urls->split_at_home( set_url_scheme( 'http://' . $host . '/' . ltrim( $uri, '/' ) ) );
		$address = null === $page ? $home : $page['head'] . $page['path'];

		return strlen( $address ) > self::ADDRESS_LENGTH ? $home : $address;
	}

	/**
	 * Every switcher found, in the order templates, template parts, theme
	 * files, menu items, posts.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function found(): array {
		$cached = get_transient( self::CACHE );

		$polylang = PolylangLayer::is_active();

		if ( is_array( $cached ) && ( $cached['theme'] ?? null ) === get_stylesheet() && ( $cached['polylang'] ?? false ) === $polylang && is_array( $cached['found'] ?? null ) ) {
			return array_values( $cached['found'] );
		}

		$found = array_merge( $this->saved_templates(), $this->theme_files(), $this->menu_items( $polylang ), $this->posts() );

		set_transient(
			self::CACHE,
			array(
				'theme'    => get_stylesheet(),
				'polylang' => $polylang,
				'found'    => $found,
			),
			DAY_IN_SECONDS
		);

		return $found;
	}

	/**
	 * Whether a menu has a switcher item.
	 *
	 * @param int $menu Menu term ID.
	 * @return bool
	 */
	public static function menu_has_switcher( int $menu ): bool {
		$items = wp_get_nav_menu_items( $menu, array( 'post_status' => 'publish,draft' ) );

		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( MenuItem::renders_switcher( $item ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether content holds the switcher block.
	 *
	 * @param string $content Block content.
	 * @return bool
	 */
	public static function has_block( string $content ): bool {
		return str_contains( $content, self::BLOCK_MARKER );
	}

	/**
	 * The block in saved templates and template parts of the active theme.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function saved_templates(): array {
		$db    = $this->db();
		$found = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A search of saved content, cached in a transient by found().
		$rows = $db->get_results(
			$db->prepare(
				"SELECT ID FROM %i WHERE post_type IN ( 'wp_template', 'wp_template_part' ) AND post_status = 'publish' AND post_content LIKE %s ORDER BY post_type, ID",
				$db->posts,
				'%' . $db->esc_like( self::BLOCK_MARKER ) . '%'
			)
		);

		$editions = new ObjectEditions();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$post = get_post( (int) $row->ID );

			if ( ! $post instanceof WP_Post || ! has_term( get_stylesheet(), 'wp_theme', $post ) ) {
				continue;
			}

			$kind    = 'wp_template' === $post->post_type ? 'template' : 'template_part';
			$found[] = array(
				'kind'    => 'block',
				$kind     => $post->post_name,
				'id'      => (int) $post->ID,
				'file'    => null,
				'edition' => $editions->of_post( $post ),
			);
		}

		return $found;
	}

	/**
	 * The block in the active theme's own template and template part files
	 * that no saved template replaces.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function theme_files(): array {
		if ( ! wp_is_block_theme() ) {
			return array();
		}

		$folders = get_block_theme_folders();
		$found   = array();

		foreach ( array(
			'wp_template'      => 'template',
			'wp_template_part' => 'template_part',
		) as $type => $kind ) {
			foreach ( get_block_templates( array(), $type ) as $template ) {
				if ( ! $template instanceof WP_Block_Template || 'theme' !== $template->source || ! self::has_block( (string) $template->content ) ) {
					continue;
				}

				$found[] = array(
					'kind'    => 'block',
					$kind     => $template->slug,
					'id'      => null,
					'file'    => $folders[ $type ] . '/' . $template->slug . '.html',
					'edition' => null,
				);
			}
		}

		return $found;
	}

	/**
	 * Switcher items in any menu: SiteChorus's own, and Polylang's while
	 * the Polylang layer renders them.
	 *
	 * @param bool $polylang Whether Polylang's switcher items count.
	 * @return list<array<string,mixed>>
	 */
	private function menu_items( bool $polylang ): array {
		$db = $this->db();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One query for every menu, cached in a transient by found().
		$rows  = $db->get_results(
			$db->prepare(
				"SELECT p.ID AS item, tt.term_id AS menu FROM %i AS p
				INNER JOIN %i AS m ON m.post_id = p.ID AND m.meta_key = '_menu_item_type'
				LEFT JOIN %i AS u ON u.post_id = p.ID AND u.meta_key = '_menu_item_url'
				INNER JOIN %i AS tr ON tr.object_id = p.ID
				INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'nav_menu'
				WHERE p.post_type = 'nav_menu_item' AND p.post_status = 'publish'
				AND ( m.meta_value = %s OR ( %d = 1 AND m.meta_value = 'custom' AND u.meta_value = %s ) )
				ORDER BY tt.term_id, p.menu_order",
				$db->posts,
				$db->postmeta,
				$db->postmeta,
				$db->term_relationships,
				$db->term_taxonomy,
				MenuItem::TYPE,
				$polylang ? 1 : 0,
				MenuItem::POLYLANG_URL
			)
		);
		$found = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[] = array(
				'kind' => 'menu_item',
				'menu' => (int) $row->menu,
				'item' => (int) $row->item,
			);
		}

		return $found;
	}

	/**
	 * The block and the shortcode in published posts of any type.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function posts(): array {
		$db = $this->db();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A search of saved content, cached in a transient by found().
		$rows  = $db->get_results(
			$db->prepare(
				"SELECT ID, post_content FROM %i WHERE post_status = 'publish' AND post_type NOT IN ( 'wp_template', 'wp_template_part', 'nav_menu_item', 'revision' ) AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID",
				$db->posts,
				'%' . $db->esc_like( self::BLOCK_MARKER ) . '%',
				'%' . $db->esc_like( self::SHORTCODE_MARKER ) . '%'
			)
		);
		$found = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$content = (string) $row->post_content;

			if ( self::has_block( $content ) ) {
				$found[] = array(
					'kind' => 'block',
					'post' => (int) $row->ID,
				);
			}

			if ( 1 === preg_match( '/' . get_shortcode_regex( array( Switcher::SHORTCODE ) ) . '/', $content ) ) {
				$found[] = array(
					'kind' => 'shortcode',
					'post' => (int) $row->ID,
				);
			}
		}

		return $found;
	}

	/**
	 * The database.
	 *
	 * @return wpdb
	 */
	private function db(): wpdb {
		global $wpdb;

		return $wpdb;
	}
}
