<?php
/**
 * Registers the WP-CLI commands.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use WP_CLI;

/**
 * `wp sitechorus <noun> <verb>`.
 */
final class Commands {

	/**
	 * Register the commands when WP-CLI runs.
	 */
	public static function register_hooks(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( WP_CLI::class ) ) {
			return;
		}

		WP_CLI::add_command( 'sitechorus editions', EditionsCommand::class );
		WP_CLI::add_command( 'sitechorus link', LinkCommand::class );
		WP_CLI::add_command( 'sitechorus unlink', UnlinkCommand::class );
		WP_CLI::add_command( 'sitechorus set-language', SetLanguageCommand::class );
		WP_CLI::add_command( 'sitechorus index', IndexCommand::class );
		WP_CLI::add_command( 'sitechorus status', StatusCommand::class );
		WP_CLI::add_command( 'sitechorus coverage', CoverageCommand::class );
		WP_CLI::add_command( 'sitechorus segments', SegmentsCommand::class );
		WP_CLI::add_command( 'sitechorus sync', SyncCommand::class );
		WP_CLI::add_command( 'sitechorus mark-up-to-date', MarkUpToDateCommand::class );
		WP_CLI::add_command( 'sitechorus leave-untranslated', LeaveUntranslatedCommand::class );
		WP_CLI::add_command( 'sitechorus market-pages', MarketPagesCommand::class );
		WP_CLI::add_command( 'sitechorus adapt', AdaptCommand::class );
		WP_CLI::add_command( 'sitechorus set-role', SetRoleCommand::class );
		WP_CLI::add_command( 'sitechorus equivalents', EquivalentsCommand::class );
		WP_CLI::add_command( 'sitechorus conflicts', ConflictsCommand::class );
		WP_CLI::add_command( 'sitechorus translate', TranslateCommand::class );
		WP_CLI::add_command( 'sitechorus jobs', JobsCommand::class );
		WP_CLI::add_command( 'sitechorus media', MediaCommand::class );
		WP_CLI::add_command( 'sitechorus menus', MenusCommand::class );
		WP_CLI::add_command( 'sitechorus switcher', SwitcherCommand::class );
		WP_CLI::add_command( 'sitechorus site-texts', SiteTextsCommand::class );
		WP_CLI::add_command( 'sitechorus strings', StringsCommand::class );
		WP_CLI::add_command( 'sitechorus seo', SeoCommand::class );
		WP_CLI::add_command( 'sitechorus import', ImportCommand::class );
		WP_CLI::add_command( 'sitechorus export', ExportCommand::class );
		WP_CLI::add_command( 'sitechorus settings', SettingsCommand::class );
		WP_CLI::add_command( 'sitechorus sources', SourcesCommand::class );
	}
}
