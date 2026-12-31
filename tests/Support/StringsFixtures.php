<?php
/**
 * The fictional Birkenhof theme and texts for the string catalogue's tests.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\Scanner;
use SiteChorus\Strings\StringsService;
use WP_Translation_Controller;

/**
 * Activates the Birkenhof fixture theme (`tests/fixtures/strings/theme`),
 * registers "Texts you added", runs scans to the end, installs a fake
 * German language pack and cleans every file and option up again.
 */
trait StringsFixtures {

	/**
	 * The theme that was active before.
	 *
	 * @var string
	 */
	private string $previous_theme = '';

	/**
	 * Language pack files a test installed.
	 *
	 * @var list<string>
	 */
	private array $pack_files = array();

	/**
	 * The folder of the fixtures.
	 *
	 * @return string
	 */
	protected static function strings_fixtures(): string {
		return dirname( __DIR__ ) . '/fixtures/strings';
	}

	/**
	 * Activate the Birkenhof theme and register the site's own texts.
	 */
	protected function use_birkenhof(): void {
		global $wp_theme_directories;

		$this->previous_theme = get_stylesheet();
		register_theme_directory( self::strings_fixtures() );
		search_theme_directories( true );
		wp_clean_themes_cache();
		switch_theme( 'theme' );

		add_filter( 'sitechorus_strings', array( self::class, 'site_texts' ) );

		$this->assertSame( 'Birkenhof', wp_get_theme()->get( 'Name' ) );
		$this->assertContains( self::strings_fixtures(), (array) $wp_theme_directories );
	}

	/**
	 * Texts the site adds.
	 *
	 * @param mixed $texts Texts.
	 * @return array<int,mixed>
	 */
	public static function site_texts( mixed $texts ): array {
		$texts   = is_array( $texts ) ? $texts : array();
		$texts[] = array( 'text' => 'Opening hours' );
		$texts[] = array(
			'text'    => 'Closed',
			'context' => 'opening hours',
		);

		return $texts;
	}

	/**
	 * Put back the theme and remove files, options and loaded translations.
	 */
	protected function clean_up_strings(): void {
		global $wp_theme_directories;

		remove_filter( 'sitechorus_strings', array( self::class, 'site_texts' ) );

		if ( '' !== $this->previous_theme ) {
			switch_theme( $this->previous_theme );
		}

		$wp_theme_directories = array_values( array_diff( (array) $wp_theme_directories, array( self::strings_fixtures() ) ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Takes the fixtures' theme folder back out.
		wp_clean_themes_cache();

		// A file a test put where the site's folder belongs goes first, so the `sitechorus` folder around it goes too.
		if ( file_exists( Compiler::directory() ) && ! is_dir( Compiler::directory() ) ) {
			unlink( Compiler::directory() );
		}

		Compiler::remove_all();

		foreach ( $this->pack_files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}

		$this->pack_files = array();

		foreach ( array( 'birkenhof', 'sitechorus-site', 'garden-shop' ) as $domain ) {
			// Reloadable, so the next test loads the domain just in time again.
			unload_textdomain( $domain, true );
			WP_Translation_Controller::get_instance()->unload_textdomain( $domain );
			unset( $GLOBALS['l10n_unloaded'][ $domain ] );
		}

		delete_option( Scanner::STATE_OPTION );
		delete_option( Scanner::PACKS_OPTION );
	}

	/**
	 * Run a scan to its end as the administrator.
	 *
	 * @return array<string,mixed> The scan as `GET /strings/scan` shows it.
	 */
	protected function scan_now(): array {
		return ( new StringsService() )->scan_now( \SiteChorus\Security\Actor::command_line() );
	}

	/**
	 * Install a fake German language pack for the Birkenhof theme.
	 *
	 * @param array<string,string> $messages Translations by key.
	 */
	protected function install_german_pack( array $messages ): void {
		$file = WP_LANG_DIR . '/themes/birkenhof-de_DE.l10n.php';
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A test fixture.
			$file,
			'<?php return ' . var_export( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- A test fixture.
				array(
					'domain'       => 'birkenhof',
					'plural-forms' => 'nplurals=2; plural=(n != 1);',
					'language'     => 'de_DE',
					'messages'     => $messages,
				),
				true
			) . ';'
		);
		$this->pack_files[] = $file;
		wp_cache_delete( md5( WP_LANG_DIR . '/themes/' ), 'translation_files' );
	}
}
