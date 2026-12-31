<?php
/**
 * The supported SEO plugins.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

/**
 * Finds the active supported SEO plugin once every plugin has loaded
 * (`plugins_loaded` 20): The SEO Framework, Yoast SEO or Rank Math, the
 * first one present in that order. Detection reads the plugin's version
 * constant and loads nothing.
 *
 * The adapter of a present plugin works only when the plugin offers every
 * public API it uses (`SeoPlugin::missing()`); otherwise it stays off, the
 * site behaves as without the integration (SiteChorus prints its own
 * search engine tags), and Site Health reports it. A working adapter is
 * the `sitechorus_indexability_adapter`, hooks the plugin's output and
 * registers the plugin's homepage texts as site texts.
 */
final class SeoPlugins {

	/**
	 * Prefix of the parts and fields an SEO plugin gives the sync engine.
	 */
	public const FIELD_PREFIX = 'seo/';

	/**
	 * Site Health test ID.
	 */
	private const HEALTH_TEST = 'sitechorus_seo_plugin';

	/**
	 * The working adapter.
	 *
	 * @var SeoPlugin|null
	 */
	private static ?SeoPlugin $active = null;

	/**
	 * A present plugin whose adapter is off, with what it lacks.
	 *
	 * @var array{plugin:SeoPlugin,missing:list<string>}|null
	 */
	private static ?array $off = null;

	/**
	 * Whether detection ran.
	 *
	 * @var bool
	 */
	private static bool $detected = false;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'plugins_loaded', array( self::class, 'detect' ), 20, 0 );
		add_filter( 'sitechorus_indexability_adapter', array( self::class, 'adapter' ), 10, 1 );
		add_filter( 'sitechorus_translatable_options', array( self::class, 'site_texts' ), 10, 1 );
		add_filter( 'site_status_tests', array( self::class, 'health_tests' ), 10, 1 );
	}

	/**
	 * The adapters SiteChorus has, in the order they are looked for.
	 *
	 * @return list<SeoPlugin>
	 */
	public static function supported(): array {
		return array( new Tsf(), new Yoast(), new RankMath() );
	}

	/**
	 * Find the active SEO plugin and hook its adapter.
	 */
	public static function detect(): void {
		if ( self::$detected ) {
			return;
		}

		self::$detected = true;
		self::choose( self::supported() );
	}

	/**
	 * Use the first present plugin of a list whose adapter can work, or
	 * note why it cannot. Nothing is used when none is present.
	 *
	 * @param SeoPlugin[] $plugins Adapters, in order.
	 * @phpstan-param list<SeoPlugin> $plugins
	 */
	public static function choose( array $plugins ): void {
		self::$active = null;
		self::$off    = null;

		foreach ( $plugins as $plugin ) {
			if ( ! self::present( $plugin->id() ) ) {
				continue;
			}

			$missing = $plugin->missing();

			if ( array() !== $missing ) {
				self::$off = array(
					'plugin'  => $plugin,
					'missing' => $missing,
				);
				return;
			}

			self::$active = $plugin;
			$plugin->register_hooks();
			return;
		}
	}

	/**
	 * Whether an SEO plugin is loaded, from its version constant.
	 *
	 * @param string $id Adapter ID.
	 * @return bool
	 */
	public static function present( string $id ): bool {
		return match ( $id ) {
			'tsf' => defined( 'THE_SEO_FRAMEWORK_VERSION' ),
			'yoast' => defined( 'WPSEO_VERSION' ),
			'rank-math' => defined( 'RANK_MATH_VERSION' ),
			default => false,
		};
	}

	/**
	 * The working adapter, or null.
	 *
	 * @return SeoPlugin|null
	 */
	public static function active(): ?SeoPlugin {
		return self::$active;
	}

	/**
	 * Use an adapter, or none, in place of detection (tests).
	 *
	 * @param SeoPlugin|null $plugin Adapter, hooked when given.
	 */
	public static function use( ?SeoPlugin $plugin ): void {
		self::$detected = true;
		self::$active   = $plugin;
		self::$off      = null;

		$plugin?->register_hooks();
	}

	/**
	 * The working adapter as the indexability adapter.
	 *
	 * @param mixed $adapter Adapter from earlier filters.
	 * @return mixed
	 */
	public static function adapter( mixed $adapter ): mixed {
		return self::$active ?? $adapter;
	}

	/**
	 * Add the SEO plugin's homepage texts to the site texts.
	 *
	 * @param mixed $options Registered site texts.
	 * @return mixed
	 */
	public static function site_texts( mixed $options ): mixed {
		if ( ! is_array( $options ) || null === self::$active ) {
			return $options;
		}

		return array_merge( $options, self::$active->site_texts() );
	}

	/**
	 * What discovery (`GET /`) says: the working integration and its text
	 * fields, so agents know which `seo/*` parts to expect.
	 *
	 * @return array{integration:?string,fields:list<string>}
	 */
	public static function feature(): array {
		return array(
			'integration' => self::$active?->id(),
			'fields'      => null === self::$active ? array() : self::$active->fields(),
		);
	}

	/**
	 * Add the Site Health test.
	 *
	 * @param mixed $tests Tests.
	 * @return mixed
	 */
	public static function health_tests( mixed $tests ): mixed {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}

		$tests['direct'][ self::HEALTH_TEST ] = array(
			'label' => __( 'SiteChorus and your SEO plugin', 'sitechorus' ),
			'test'  => array( self::class, 'health' ),
		);

		return $tests;
	}

	/**
	 * The Site Health result: good with a working integration, recommended
	 * when the SEO plugin's version lacks what SiteChorus needs.
	 *
	 * @return array<string,mixed>
	 */
	public static function health(): array {
		$badge = array(
			'label' => __( 'Search engines', 'sitechorus' ),
			'color' => 'blue',
		);

		if ( null !== self::$off ) {
			$plugin = self::$off['plugin'];

			return array(
				'label'       => sprintf(
					/* translators: 1: SEO plugin name, 2: Its version. */
					__( 'SiteChorus cannot work with %1$s %2$s', 'sitechorus' ),
					$plugin->name(),
					$plugin->version()
				),
				'status'      => 'recommended',
				'badge'       => $badge,
				'description' => '<p>' . esc_html(
					sprintf(
						/* translators: %s: SEO plugin name. */
						__( 'This version of %s lacks something SiteChorus needs, so SiteChorus leaves it alone: its sitemaps, titles and descriptions are the same in every language, and SiteChorus prints the language links itself. Update both plugins to their latest versions.', 'sitechorus' ),
						$plugin->name()
					)
				) . '</p><p>' . esc_html(
					sprintf(
						/* translators: %s: List of names. */
						__( 'Missing: %s', 'sitechorus' ),
						implode( ', ', self::$off['missing'] )
					)
				) . '</p>',
				'actions'     => '',
				'test'        => self::HEALTH_TEST,
			);
		}//end if

		if ( null !== self::$active ) {
			return array(
				'label'       => sprintf(
					/* translators: %s: SEO plugin name. */
					__( 'SiteChorus works with %s', 'sitechorus' ),
					self::$active->name()
				),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'Each language has its own sitemap, homepage title and description, and the search fields of your SEO plugin are translated with the rest of each post.', 'sitechorus' ) . '</p>',
				'actions'     => '',
				'test'        => self::HEALTH_TEST,
			);
		}

		return array(
			'label'       => __( 'SiteChorus prints the language links for search engines', 'sitechorus' ),
			'status'      => 'good',
			'badge'       => $badge,
			'description' => '<p>' . esc_html__( 'No supported SEO plugin is active, so SiteChorus prints the language links, canonical addresses and language sitemaps itself.', 'sitechorus' ) . '</p>',
			'actions'     => '',
			'test'        => self::HEALTH_TEST,
		);
	}
}
