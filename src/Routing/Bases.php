<?php
/**
 * Translated address bases.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use WP_Post_Type;
use WP_Taxonomy;

/**
 * Which address bases exist and what each edition calls them. The main
 * edition always uses WordPress's own permalink settings; other editions may
 * translate the base of each translatable taxonomy and post type, and the
 * author, search and pagination words (setting `bases`). Earlier values
 * (`bases_previous`) keep redirecting. Bases do nothing with plain
 * permalinks.
 *
 * The main bases come from WordPress's rewrite settings: a base keeps the
 * front part of the permalink structure (`blog/` in `/blog/%postname%/`)
 * when WordPress puts it in front, and only the base itself is translated.
 * The front itself can be translated too (`front`, the language's front
 * item): every address WordPress builds with it then starts with the
 * language's front, while WordPress's own front is never changed.
 *
 * @phpstan-import-type Item from BaseMap
 * @phpstan-import-type PreviousBases from \SiteChorus\Settings\Settings
 * @phpstan-type Definition array{group:string,name:string,single:string,archive:string,single_front:string,archive_front:string}
 */
final class Bases {

	/**
	 * Per-request instance.
	 *
	 * @var self|null
	 */
	private static ?self $current = null;

	/**
	 * What the per-request instance was built from.
	 *
	 * @var string
	 */
	private static string $current_key = '';

	/**
	 * Maps already built, by edition ID.
	 *
	 * @var array<string,BaseMap>
	 */
	private array $maps = array();

	/**
	 * Main bases, once read.
	 *
	 * @var list<Definition>|null
	 */
	private ?array $definitions = null;

	/**
	 * What the bases' addresses depend on, once worked out.
	 *
	 * @var string|null
	 */
	private ?string $fingerprint = null;

	/**
	 * Create the helper.
	 *
	 * @param Settings $settings Settings.
	 * @param bool     $pretty   Whether the site uses pretty permalinks.
	 */
	public function __construct( private readonly Settings $settings, private readonly bool $pretty ) {
	}

	/**
	 * The instance for the site's current settings.
	 *
	 * @return self
	 */
	public static function current(): self {
		global $wp_rewrite;

		$raw       = get_option( SettingsStore::OPTION, '' );
		$editions  = get_option( EditionsStore::OPTION, '' );
		$structure = (string) get_option( 'permalink_structure' );
		$front     = $wp_rewrite instanceof \WP_Rewrite ? (string) $wp_rewrite->front . '|' . $wp_rewrite->pagination_base . '|' . $wp_rewrite->author_base . '|' . $wp_rewrite->search_base : '';
		$key       = ( is_string( $raw ) ? $raw : '' ) . "\0" . ( is_string( $editions ) ? $editions : '' ) . "\0" . $structure . "\0" . $front . "\0" . did_action( 'init' );

		if ( null === self::$current || $key !== self::$current_key ) {
			self::$current     = new self( ( new SettingsStore() )->get(), EditionUrls::is_pretty_structure( $structure ) );
			self::$current_key = $key;
		}

		return self::$current;
	}

	/**
	 * Forget the per-request instance.
	 */
	public static function forget(): void {
		self::$current     = null;
		self::$current_key = '';
	}

	/**
	 * Whether bases have any effect: only with pretty permalinks.
	 *
	 * @return bool
	 */
	public function active(): bool {
		return $this->pretty;
	}

	/**
	 * The bases of an edition.
	 *
	 * @param Edition $edition Edition.
	 * @return BaseMap
	 */
	public function for_edition( Edition $edition ): BaseMap {
		if ( ! $this->pretty ) {
			return BaseMap::none();
		}

		if ( ! isset( $this->maps[ $edition->id ] ) ) {
			$this->maps[ $edition->id ] = $this->build( $edition->id );
		}

		return $this->maps[ $edition->id ];
	}

	/**
	 * The bases WordPress uses for the main edition: one per translatable
	 * taxonomy and post type with a rewrite base, plus author and search.
	 * The pagination word is separate (`page_word()`).
	 *
	 * @return list<Definition>
	 */
	public function definitions(): array {
		if ( null !== $this->definitions ) {
			return $this->definitions;
		}

		global $wp_rewrite;

		$definitions = array();

		if ( ! $wp_rewrite instanceof \WP_Rewrite ) {
			return $definitions;
		}

		$types = new TranslatableTypes( null, $this->settings );

		foreach ( $types->taxonomies() as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );
			$slug   = $object instanceof WP_Taxonomy ? self::rewrite_slug( $object->rewrite ) : '';

			if ( '' === $slug ) {
				continue;
			}

			$single = self::static_path( self::permastruct( $taxonomy ), $slug );

			$definitions[] = array(
				'group'         => 'taxonomies',
				'name'          => $taxonomy,
				'single'        => $single['path'],
				'archive'       => '',
				'single_front'  => $single['front'],
				'archive_front' => '',
			);
		}

		foreach ( $types->post_types() as $post_type ) {
			$definition = $this->post_type_definition( $post_type );

			if ( null !== $definition ) {
				$definitions[] = $definition;
			}
		}

		$author        = self::static_path( (string) $wp_rewrite->get_author_permastruct(), (string) $wp_rewrite->author_base );
		$definitions[] = array(
			'group'         => 'author',
			'name'          => '',
			'single'        => $author['path'],
			'archive'       => '',
			'single_front'  => $author['front'],
			'archive_front' => '',
		);

		$search        = self::static_path( (string) $wp_rewrite->get_search_permastruct(), (string) $wp_rewrite->search_base );
		$definitions[] = array(
			'group'         => 'search',
			'name'          => '',
			'single'        => $search['path'],
			'archive'       => '',
			'single_front'  => $search['front'],
			'archive_front' => '',
		);

		$this->definitions = array_values(
			array_filter(
				$definitions,
				static fn ( array $definition ): bool => '' !== $definition['single'] || '' !== $definition['archive']
			)
		);

		return $this->definitions;
	}

	/**
	 * WordPress's pagination word.
	 *
	 * @return string
	 */
	public static function page_word(): string {
		global $wp_rewrite;

		return $wp_rewrite instanceof \WP_Rewrite && '' !== (string) $wp_rewrite->pagination_base ? (string) $wp_rewrite->pagination_base : 'page';
	}

	/**
	 * The fixed words at the start of the permalink structure, which
	 * WordPress puts in front of posts, date archives and the archives
	 * whose rewrite uses it (`thema` of `/thema/%postname%`, `blog/artikel`
	 * of `/blog/artikel/%postname%/`), without slashes; empty when the
	 * structure starts with a tag or permalinks are plain.
	 *
	 * @return string
	 */
	public static function main_front(): string {
		global $wp_rewrite;

		if ( ! $wp_rewrite instanceof \WP_Rewrite || ! str_ends_with( (string) $wp_rewrite->front, '/' ) ) {
			return '';
		}

		$front = trim( (string) $wp_rewrite->front, '/' );
		$root  = trim( (string) $wp_rewrite->root, '/' );

		// Addresses through index.php carry it in front of the fixed words.
		if ( '' !== $root && ( $front === $root || str_starts_with( $front, $root . '/' ) ) ) {
			$front = ltrim( substr( $front, strlen( $root ) ), '/' );
		}

		return $front;
	}

	/**
	 * Every main base path an edition's address can start with, by its
	 * settings key (`taxonomies.category`, `post_types.product`, `author`,
	 * `search`, `page`), and `front`: the fixed start of the permalink
	 * structure, an empty list when it has none.
	 *
	 * @return array<string,list<string>>
	 */
	public function main_bases(): array {
		$bases = array( 'page' => array( self::page_word() ) );

		foreach ( $this->definitions() as $definition ) {
			$key           = self::key( $definition['group'], $definition['name'] );
			$bases[ $key ] = array_values( array_unique( array_filter( array( self::last_part( $definition['single'], $definition['single_front'] ), self::last_part( $definition['archive'], $definition['archive_front'] ) ) ) ) );
		}

		$front          = self::main_front();
		$bases['front'] = '' === $front ? array() : array( $front );

		return $bases;
	}

	/**
	 * What stands in front of each main base in its address, by settings
	 * key: the front part of the permalink structure (`thema/` of
	 * `thema/category`) when WordPress puts it in front, else empty. The
	 * pagination word and the front itself have nothing in front.
	 *
	 * @return array<string,string>
	 */
	public function base_fronts(): array {
		$fronts = array(
			'page'  => '',
			'front' => '',
		);

		foreach ( $this->definitions() as $definition ) {
			$fronts[ self::key( $definition['group'], $definition['name'] ) ] = '' !== $definition['single'] ? $definition['single_front'] : $definition['archive_front'];
		}

		return $fronts;
	}

	/**
	 * The main language's words by settings key, in the shape of one
	 * language's earlier bases (`bases_previous`): `taxonomies` and
	 * `post_types` by name (a post type with its single and its archive
	 * word), `author`, `search`, `page`, and `front`, an empty list when the
	 * permalink structure has no fixed start.
	 *
	 * @return PreviousBases
	 */
	public function main_entry(): array {
		$entry = array();

		foreach ( $this->main_bases() as $key => $words ) {
			$parts = explode( '.', $key, 2 );

			if ( isset( $parts[1] ) ) {
				$entry[ $parts[0] ][ $parts[1] ] = $words;
			} else {
				$entry[ $key ] = $words;
			}
		}

		/**
		 * Built from the main bases.
		 *
		 * @var PreviousBases $entry
		 */
		return $entry;
	}

	/**
	 * A short hash of what the editions' addresses depend on: the
	 * translated bases with their earlier values and WordPress's permalink
	 * settings. An address looked up before either changed is looked up
	 * again.
	 *
	 * @return string
	 */
	public function fingerprint(): string {
		if ( null === $this->fingerprint ) {
			$this->fingerprint = substr(
				md5(
					(string) wp_json_encode(
						array(
							$this->settings->bases,
							$this->settings->bases_previous,
							$this->pretty,
							(string) get_option( 'permalink_structure' ),
							(string) get_option( 'category_base' ),
							(string) get_option( 'tag_base' ),
						)
					)
				),
				0,
				12
			);
		}

		return $this->fingerprint;
	}

	/**
	 * The settings key of a base.
	 *
	 * @param string $group `taxonomies`, `post_types`, `author`, `search` or `page`.
	 * @param string $name  Taxonomy or post type, empty for the others.
	 * @return string
	 */
	public static function key( string $group, string $name ): string {
		return '' === $name ? $group : $group . '.' . $name;
	}

	/**
	 * Build an edition's map from the settings.
	 *
	 * @param string $edition Edition ID.
	 * @return BaseMap
	 */
	private function build( string $edition ): BaseMap {
		$bases    = $this->settings->bases_of( $edition );
		$previous = $this->settings->previous_bases_of( $edition );
		$items    = array();

		foreach ( $this->definitions() as $definition ) {
			$group = $definition['group'];
			$name  = $definition['name'];

			if ( in_array( $group, Settings::TYPE_BASES, true ) ) {
				$translated = $bases[ $group ][ $name ] ?? '';
				$earlier    = $previous[ $group ][ $name ] ?? array();
			} else {
				$translated = $bases[ $group ] ?? '';
				$earlier    = $previous[ $group ] ?? array();
			}

			if ( ! is_string( $translated ) || ! is_array( $earlier ) || ( '' === $translated && array() === $earlier ) ) {
				continue;
			}

			$items[] = array(
				'group'              => $group,
				'name'               => $name,
				'single'             => $definition['single'],
				'archive'            => $definition['archive'],
				'single_translated'  => '' === $translated || '' === $definition['single'] ? '' : $definition['single_front'] . $translated,
				'archive_translated' => '' === $translated || '' === $definition['archive'] ? '' : $definition['archive_front'] . $translated,
				'single_previous'    => '' === $definition['single'] ? array() : self::prefixed( $definition['single_front'], $earlier ),
				'archive_previous'   => '' === $definition['archive'] ? array() : self::prefixed( $definition['archive_front'], $earlier ),
			);
		}//end foreach

		$page  = $bases['page'] ?? '';
		$main  = self::main_front();
		$front = $bases['front'] ?? '';
		$front = is_string( $front ) && $front !== $main ? $front : '';

		return new BaseMap(
			$items,
			array(
				'main'       => self::page_word(),
				'translated' => is_string( $page ) ? $page : '',
				'previous'   => array_values( array_filter( $previous['page'] ?? array(), 'is_string' ) ),
			),
			array(
				'main'       => $main,
				'translated' => $front,
				'previous'   => array_values( array_filter( $previous['front'] ?? array(), static fn ( mixed $value ): bool => is_string( $value ) && '' !== $value && $value !== $main && $value !== $front ) ),
			)
		);
	}

	/**
	 * The main bases of a post type: its single base and, when it has an
	 * archive, the archive base, as WordPress builds them.
	 *
	 * @param string $post_type Post type.
	 * @return Definition|null
	 */
	private function post_type_definition( string $post_type ): ?array {
		global $wp_rewrite;

		$object = get_post_type_object( $post_type );

		if ( ! $object instanceof WP_Post_Type || $object->_builtin ) {
			return null;
		}

		$slug = self::rewrite_slug( $object->rewrite );

		if ( '' === $slug ) {
			return null;
		}

		$single  = self::static_path( self::permastruct( $post_type ), $slug );
		$archive = array(
			'path'  => '',
			'front' => '',
		);

		if ( $object->has_archive ) {
			$archive_slug = trim( true === $object->has_archive ? $slug : (string) $object->has_archive, '/' );
			$with_front   = is_array( $object->rewrite ) && ! empty( $object->rewrite['with_front'] );
			$front        = $with_front ? trim( (string) $wp_rewrite->front, '/' ) : trim( (string) $wp_rewrite->root, '/' );
			$front        = '' === $front ? '' : $front . '/';
			$archive      = array(
				'path'  => $front . $archive_slug,
				'front' => $front,
			);
		}

		return array(
			'group'         => 'post_types',
			'name'          => $post_type,
			'single'        => $single['path'],
			'archive'       => $archive['path'],
			'single_front'  => $single['front'],
			'archive_front' => $archive['front'],
		);
	}

	/**
	 * The rewrite base of a taxonomy or post type, or empty without one.
	 *
	 * @param mixed $rewrite Rewrite settings.
	 * @return string
	 */
	private static function rewrite_slug( mixed $rewrite ): string {
		return is_array( $rewrite ) && is_string( $rewrite['slug'] ?? null ) ? trim( $rewrite['slug'], '/' ) : '';
	}

	/**
	 * A taxonomy's or post type's permalink structure, or empty.
	 *
	 * @param string $name Taxonomy or post type.
	 * @return string
	 */
	private static function permastruct( string $name ): string {
		global $wp_rewrite;

		$struct = $wp_rewrite->get_extra_permastruct( $name );

		return is_string( $struct ) ? $struct : '';
	}

	/**
	 * The fixed start of a permalink structure (`blog/category` of
	 * `/blog/category/%category%`), and the part in front of the base. Without
	 * a structure (plain permalinks) the base alone.
	 *
	 * @param string $struct Permalink structure.
	 * @param string $slug   The base itself.
	 * @return array{path:string,front:string}
	 */
	private static function static_path( string $struct, string $slug ): array {
		$cut  = strpos( $struct, '%' );
		$path = trim( false === $cut ? $struct : substr( $struct, 0, $cut ), '/' );
		$slug = trim( $slug, '/' );

		// Plain permalinks have no structures; the base itself still names the
		// part, so bases can be set before pretty permalinks are turned on.
		if ( '' === $struct ) {
			$path = $slug;
		}

		if ( '' === $path ) {
			return array(
				'path'  => '',
				'front' => '',
			);
		}

		$front = '' !== $slug && str_ends_with( '/' . $path, '/' . $slug ) ? substr( $path, 0, strlen( $path ) - strlen( $slug ) ) : '';

		return array(
			'path'  => $path,
			'front' => $front,
		);
	}

	/**
	 * A main base path without its front part.
	 *
	 * @param string $path  Path.
	 * @param string $front Front part.
	 * @return string
	 */
	private static function last_part( string $path, string $front ): string {
		return '' !== $front && str_starts_with( $path, $front ) ? substr( $path, strlen( $front ) ) : $path;
	}

	/**
	 * Earlier values with the front part in front.
	 *
	 * @param string $front  Front part.
	 * @param mixed  $values Earlier values.
	 * @return list<string>
	 */
	private static function prefixed( string $front, mixed $values ): array {
		$paths = array();

		foreach ( is_array( $values ) ? $values : array() as $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$paths[] = $front . $value;
			}
		}

		return $paths;
	}
}
