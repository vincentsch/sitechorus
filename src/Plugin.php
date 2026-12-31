<?php
/**
 * Plugin wiring.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus;

use SiteChorus\Abilities\AbilityHooks;
use SiteChorus\Admin\ExportDownload;
use SiteChorus\Admin\Menu;
use SiteChorus\Admin\PluginsScreen;
use SiteChorus\Admin\ProfileConnections;
use SiteChorus\Admin\Ui;
use SiteChorus\Api\RestApi;
use SiteChorus\Auth\AuthHooks;
use SiteChorus\Cli\Commands;
use SiteChorus\Compat\Polylang\Layer as PolylangLayer;
use SiteChorus\Compat\WooCommerce\ShopPages;
use SiteChorus\Compat\Wpml\Layer as WpmlLayer;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\BlockReferences;
use SiteChorus\Content\ContentHooks;
use SiteChorus\Content\ContentLinks;
use SiteChorus\Content\DefaultCategory;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\PostSlugs;
use SiteChorus\Content\PostTermNames;
use SiteChorus\Content\PostTerms;
use SiteChorus\Content\ShowInLanguages;
use SiteChorus\Content\TermMutationScope;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\OwnCounts;
use SiteChorus\Import\Polylang\ImportRunner;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Jobs\AutoTranslations;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\Runner;
use SiteChorus\Media\MediaHooks;
use SiteChorus\Media\MediaVersionHooks;
use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Markets\MarketHooks;
use SiteChorus\Markets\MarketOutput;
use SiteChorus\Menus\MenuRendering;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Menus\NavigationLinks;
use SiteChorus\Options\SiteTextFilters;
use SiteChorus\Privacy\PrivacyHooks;
use SiteChorus\CoreRest\HiddenEditions;
use SiteChorus\CoreRest\PostTermRequests;
use SiteChorus\CoreRest\RestWriteEdition;
use SiteChorus\Editor\AdminBar;
use SiteChorus\Editor\ClassicBox;
use SiteChorus\Editor\EditorAssets;
use SiteChorus\Editor\EditorForms;
use SiteChorus\Editor\MediaLibrary;
use SiteChorus\Editor\MediaScreen;
use SiteChorus\Editor\MenuVersionsSection;
use SiteChorus\Editor\PostList;
use SiteChorus\Editor\PostTermBoxes;
use SiteChorus\Editor\TermScreen;
use SiteChorus\Query\ChildPages;
use SiteChorus\Query\QueryFilter;
use SiteChorus\Routing\FallbackNotice;
use SiteChorus\Routing\FrontPages;
use SiteChorus\Routing\Links;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Routing\RequestLocale;
use SiteChorus\Routing\BaseLinks;
use SiteChorus\Routing\BaseRequests;
use SiteChorus\Routing\OldAddresses;
use SiteChorus\Routing\OldSlugs;
use SiteChorus\Routing\PagePaths;
use SiteChorus\Routing\PrefixedRewriteRules;
use SiteChorus\Routing\Router;
use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\DocumentLanguage;
use SiteChorus\Seo\HeadTags;
use SiteChorus\Seo\IndexNow;
use SiteChorus\Seo\Integrations\CoreSitemaps;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Strings\Loader;
use SiteChorus\Strings\Scanner;
use SiteChorus\Switcher\Assets;
use SiteChorus\Switcher\MenuItem;
use SiteChorus\Switcher\Placements;
use SiteChorus\Switcher\SuggestionBar;
use SiteChorus\Switcher\Switcher;
use SiteChorus\Switcher\VisitorTexts;
use SiteChorus\Sync\SyncHooks;

/**
 * Loads bundled libraries and registers every module's hooks. Wiring only.
 */
final class Plugin {

	/**
	 * Whether the plugin has been booted in this request.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Group of a module that runs on every request.
	 */
	private const ALWAYS = 'always';

	/**
	 * Group of a module that changes what visitors receive (routing,
	 * addresses, rewrite rules, queries, links, the locale, the document
	 * language, head tags, sitemaps, feeds, the switcher, the suggestion
	 * bar, the admin bar's Languages node) or how slugs and term names are
	 * shared between languages.
	 */
	private const VISITORS = 'visitors';

	/**
	 * Every module that registers hooks on every request, in the order they
	 * register, with its group. The `always` ones keep SiteChorus's own data,
	 * its background work, the import, the REST API and WP-CLI working.
	 */
	private const MODULES = array(
		// The request edition is detected first, before WordPress parses the
		// request and loads translation files.
		RequestContext::class       => self::VISITORS,
		Router::class               => self::VISITORS,
		PrefixedRewriteRules::class => self::VISITORS,
		BaseRequests::class         => self::VISITORS,
		OldAddresses::class         => self::VISITORS,
		OldSlugs::class             => self::VISITORS,
		PagePaths::class            => self::VISITORS,
		RequestLocale::class        => self::VISITORS,
		Loader::class               => self::VISITORS,
		// Polylang's public functions, defined on `plugins_loaded` while Polylang is not active.
		PolylangLayer::class        => self::ALWAYS,
		// WPML's language hooks on `plugins_loaded` while neither WPML nor Polylang is active, and the rules of wpml-config.xml files.
		WpmlLayer::class            => self::ALWAYS,
		Lifecycle::class            => self::ALWAYS,
		Upgrader::class             => self::ALWAYS,
		EditionTerms::class         => self::ALWAYS,
		GroupMeta::class            => self::ALWAYS,
		ContentHooks::class         => self::ALWAYS,
		PostSlugs::class            => self::VISITORS,
		TermMutationScope::class    => self::VISITORS,
		// The terms offered for a post and given to it by name are those of its language.
		PostTerms::class            => self::VISITORS,
		PostTermNames::class        => self::VISITORS,
		// A default category of another language gives way to one of the post's own.
		DefaultCategory::class      => self::VISITORS,
		Backfill::class             => self::ALWAYS,
		SyncHooks::class            => self::ALWAYS,
		LinkIndex::class            => self::ALWAYS,
		Runner::class               => self::ALWAYS,
		AutoUpdates::class          => self::ALWAYS,
		AutoTranslations::class     => self::ALWAYS,
		// Tells search engines about new and changed pages, from a background action, and serves the IndexNow key file.
		IndexNow::class             => self::ALWAYS,
		// The check of what search engines may get wrong: its background action and its daily start.
		SeoCheck::class             => self::ALWAYS,
		ImportRunner::class         => self::ALWAYS,
		PolylangDetector::class     => self::ALWAYS,
		FrontPages::class           => self::VISITORS,
		// WooCommerce's cart, checkout, account and shop pages in the visitor's language.
		ShopPages::class            => self::VISITORS,
		FallbackNotice::class       => self::VISITORS,
		OwnCounts::class            => self::ALWAYS,
		Links::class                => self::VISITORS,
		MarketHooks::class          => self::VISITORS,
		ContentLinks::class         => self::VISITORS,
		BaseLinks::class            => self::VISITORS,
		QueryFilter::class          => self::VISITORS,
		ChildPages::class           => self::VISITORS,
		BlockReferences::class      => self::VISITORS,
		MenuVersions::class         => self::ALWAYS,
		MenuRendering::class        => self::VISITORS,
		NavigationLinks::class      => self::VISITORS,
		SiteTextFilters::class      => self::VISITORS,
		Scanner::class              => self::ALWAYS,
		HiddenEditions::class       => self::VISITORS,
		// The terms core REST lists and makes for the post a request names.
		PostTermRequests::class     => self::VISITORS,
		// The language a site names for posts and terms that core REST creates without one.
		RestWriteEdition::class     => self::VISITORS,
		MediaHooks::class           => self::VISITORS,
		// The record of image versions follows deleted images and changed files on every request.
		MediaVersionsService::class => self::ALWAYS,
		MediaVersionHooks::class    => self::VISITORS,
		RestApi::class              => self::ALWAYS,
		AuthHooks::class            => self::ALWAYS,
		AbilityHooks::class         => self::ALWAYS,
		PrivacyHooks::class         => self::ALWAYS,
		DocumentLanguage::class     => self::VISITORS,
		Alternates::class           => self::VISITORS,
		HeadTags::class             => self::VISITORS,
		CoreSitemaps::class         => self::VISITORS,
		SeoPlugins::class           => self::VISITORS,
		Assets::class               => self::VISITORS,
		Switcher::class             => self::VISITORS,
		MenuItem::class             => self::VISITORS,
		Placements::class           => self::ALWAYS,
		VisitorTexts::class         => self::VISITORS,
		SuggestionBar::class        => self::VISITORS,
		ShowInLanguages::class      => self::VISITORS,
		// The market details shortcode and block binding source, and the binding's editor script.
		MarketOutput::class         => self::VISITORS,
		AdminBar::class             => self::VISITORS,
		Commands::class             => self::ALWAYS,
	);

	/**
	 * Admin screens that stay while SiteChorus waits for the import: the
	 * menu with the import, the Plugins screen, the profile's connections and
	 * the download of the export, which only reads.
	 */
	private const ADMIN_MODULES = array(
		Menu::class,
		Ui::class,
		PluginsScreen::class,
		ProfileConnections::class,
		ExportDownload::class,
	);

	/**
	 * What SiteChorus adds to WordPress's editing screens: the editor
	 * panel, the classic box, list columns, term screens, media and menus.
	 */
	private const EDITOR_MODULES = array(
		EditorForms::class,
		EditorAssets::class,
		ClassicBox::class,
		TermScreen::class,
		PostList::class,
		PostTermBoxes::class,
		MediaScreen::class,
		MediaLibrary::class,
		MenuVersionsSection::class,
	);

	/**
	 * Boot the plugin once per request.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}

		self::$booted = true;

		require_once SITECHORUS_DIR . '/vendor/woocommerce/action-scheduler/action-scheduler.php';
		require_once SITECHORUS_DIR . '/src/template-functions.php';

		// Decided once, from options WordPress loaded before the plugins.
		self::register_modules( PolylangDetector::decide_waiting() );
	}

	/**
	 * Register every module's hooks. While SiteChorus waits for the import
	 * from Polylang, the modules that change what visitors receive and the
	 * editing screens stay out: Polylang keeps the site as it was until the
	 * import starts, and nobody writes languages next to Polylang's.
	 *
	 * @param bool $waiting Whether SiteChorus waits for the import from Polylang.
	 */
	public static function register_modules( bool $waiting ): void {
		foreach ( self::MODULES as $module => $group ) {
			if ( ! $waiting || self::ALWAYS === $group ) {
				$module::register_hooks();
			}
		}

		if ( ! is_admin() ) {
			return;
		}

		foreach ( $waiting ? self::ADMIN_MODULES : array_merge( self::ADMIN_MODULES, self::EDITOR_MODULES ) as $module ) {
			$module::register_hooks();
		}
	}
}
