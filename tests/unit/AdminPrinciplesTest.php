<?php
/**
 * The `ux.md` principles that a source check can prove: SiteChorus adds no
 * notices to wp-admin besides the welcome notice and its safety notices,
 * and the words people and tools read stay plain.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class AdminPrinciplesTest extends TestCase {

	/**
	 * WordPress's notice hooks.
	 */
	private const NOTICE_HOOKS = array( 'admin_notices', 'network_admin_notices', 'user_admin_notices', 'all_admin_notices' );

	/**
	 * The only notice hooks SiteChorus may add, by file: the welcome notice
	 * on the Plugins screen, and the three safety notices that only appear
	 * when something is wrong (the requirements guard, on a site and on a
	 * network, and the failed upgrade).
	 */
	private const ALLOWED_NOTICE_HOOKS = array(
		'src/Admin/PluginsScreen.php admin_notices',
		'sitechorus.php admin_notices',
		'sitechorus.php network_admin_notices',
		'src/Runtime/Upgrader.php admin_notices',
	);

	/**
	 * Words `ux.md` 2.4 bans from what people read.
	 */
	private const BANNED = '/\b(editions?|segments?|baselines?|provenance|payloads?|idempotent|dry run|tokens?|oauth|slugs?|hreflang|locales?|api|null|undefined|invalid|failed to|error occurred|oops|whoops|please|unfortunately|successfully)\b/i';

	/**
	 * Words allowed in some places, as `ux.md` 2.4 names them. Keys are a
	 * banned word, values the path prefixes where it may appear.
	 */
	private const ALLOWED_WORDS = array(
		// Personal access tokens are named on Connected tools; the OAuth server and its errors talk to tools.
		'token'    => array( 'src/Admin/ConnectionsTable.php', 'src/Admin/ProfileConnections.php', 'src/Admin/SettingsTools', 'assets/src/admin/settings.js', 'src/Auth/', 'src/Api/' ),
		'oauth'    => array( 'src/Admin/AuthorizeScreen.php', 'src/Admin/ConnectScreen.php', 'src/Auth/' ),
		// "API" on Connected tools, in the command-line disclosure of every footer and in answers to API callers;
		// "team API key" is UnSpar's own name for its keys, on the UnSpar card, in WP-CLI and in the Translate dialog's way to the key field (also on its page without JavaScript);
		// "DeepL API key", "API keys" in the DeepL account and the plan "DeepL API Free" are DeepL's own names, on the DeepL card and in its key's refusals.
		'api'      => array( 'src/Admin/Ui.php', 'src/Admin/ConnectionsTable.php', 'src/Admin/ProfileConnections.php', 'src/Admin/SettingsTools', 'src/Admin/UnSparCard.php', 'src/Sources/UnSpar/', 'src/Admin/DeepLCard.php', 'src/Sources/DeepL/', 'src/Cli/SourcesCommand.php', 'src/Api/', 'src/Auth/', 'assets/src/translate/logic.js', 'src/Admin/TranslatePage.php' ),
		// The agents' segments workflow and its commands are names for tools, as are the abilities that run it.
		'segment'  => array( 'src/Jobs/', 'src/Sources/AgentSource.php', 'src/Sync/', 'src/Api/', 'src/Abilities/' ),
		// The abilities' descriptions are the CLI's MCP tool descriptions word for word, read by agents:
		// they name a take's dry run, the editions of a run and the null that ends the parts of a page.
		'dry run'  => array( 'src/Abilities/AbilityTable.php' ),
		'edition'  => array( 'src/Abilities/AbilityTable.php' ),
		'null'     => array( 'src/Abilities/AbilityTable.php' ),
		'hreflang' => array( 'src/Seo/' ),
	);

	/**
	 * Gettext functions whose first text argument people read.
	 */
	private const GETTEXT = array( '__', '_e', '_n', '_x', '_nx', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e', 'esc_html_x', 'esc_attr_x' );

	public function test_only_the_welcome_notice_and_the_safety_notices_hook_into_wordpress_notices(): void {
		$found = array();

		foreach ( $this->php_files() as $file ) {
			$tokens = token_get_all( (string) file_get_contents( $this->root() . '/' . $file ) );

			foreach ( $tokens as $token ) {
				if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] && in_array( substr( $token[1], 1, -1 ), self::NOTICE_HOOKS, true ) ) {
					$found[] = $file . ' ' . substr( $token[1], 1, -1 );
				}
			}
		}

		sort( $found );
		$allowed = self::ALLOWED_NOTICE_HOOKS;
		sort( $allowed );

		$this->assertSame( $allowed, $found, 'A notice hook outside the allowed ones would show SiteChorus notices on other screens.' );

		$plugins = (string) file_get_contents( $this->root() . '/src/Admin/PluginsScreen.php' );
		$this->assertStringContainsString( "add_action( 'load-plugins.php', array( self::class, 'on_load' )", $plugins, 'The welcome notice is hooked only while the Plugins screen loads.' );
	}

	public function test_texts_people_and_tools_read_use_plain_words(): void {
		$problems = array();

		foreach ( $this->php_files() as $file ) {
			foreach ( $this->php_texts( $file ) as $line => $texts ) {
				foreach ( $texts as $text ) {
					$word = $this->banned_word( $file, $text );

					if ( null !== $word ) {
						$problems[] = $file . ':' . $line . ' "' . $word . '" in: ' . $text;
					}
				}
			}
		}

		foreach ( $this->js_files() as $file ) {
			foreach ( $this->js_texts( $file ) as $line => $texts ) {
				foreach ( $texts as $text ) {
					$word = $this->banned_word( $file, $text );

					if ( null !== $word ) {
						$problems[] = $file . ':' . $line . ' "' . $word . '" in: ' . $text;
					}
				}
			}
		}

		$this->assertSame( array(), $problems );
	}

	public function test_the_check_finds_banned_words_outside_quoted_names(): void {
		$this->assertSame( 'edition', $this->banned_word( 'src/Admin/X.php', 'Add an edition.' ) );
		$this->assertSame( 'successfully', $this->banned_word( 'src/Admin/X.php', 'Saved successfully.' ) );
		$this->assertSame( 'token', $this->banned_word( 'src/Admin/LanguagesScreen.php', 'Copy the token.' ) );
		$this->assertNull( $this->banned_word( 'src/Admin/ProfileConnections.php', 'Copy the token.' ) );
		$this->assertNull( $this->banned_word( 'src/Jobs/Selection.php', 'Name the languages with "editions".' ), 'Quoted parameter names are names, not words.' );
		$this->assertSame( 'null', $this->banned_word( 'src/Settings/SettingsService.php', 'Use a text, or null to go back to the default.' ), 'Not even in answers to API callers.' );
		$this->assertSame( 'null', $this->banned_word( 'src/Admin/SettingsScreen.php', 'Leave it null.' ) );
	}

	/**
	 * The first banned word in a text, unless that file may use it.
	 * Quoted names, code in backticks and placeholders are left out.
	 *
	 * @param string $file File, relative to the repository.
	 * @param string $text Text.
	 * @return string|null
	 */
	private function banned_word( string $file, string $text ): ?string {
		// Quoted names, code, JSON examples, commands and the name of a personal access token are not words people read as such.
		$text = (string) preg_replace( array( '/"[^"]*"/', '/`[^`]*`/', '/\{[^}]*\}/', '/sitechorus [a-z-]+ [a-z-]+[^.]*/', '/personal access tokens?/i' ), ' ', $text );

		if ( 0 === (int) preg_match_all( self::BANNED, $text, $matches ) ) {
			return null;
		}

		foreach ( $matches[1] as $match ) {
			$word = strtolower( (string) preg_replace( '/s$/', '', $match ) );

			foreach ( self::ALLOWED_WORDS[ $word ] ?? array() as $prefix ) {
				if ( str_starts_with( $file, $prefix ) ) {
					continue 2;
				}
			}

			return strtolower( $match );
		}

		return null;
	}

	/**
	 * Texts of the gettext calls in a PHP file, by line.
	 *
	 * @param string $file File, relative to the repository.
	 * @return array<int,list<string>>
	 */
	private function php_texts( string $file ): array {
		$tokens = token_get_all( (string) file_get_contents( $this->root() . '/' . $file ) );
		$texts  = array();
		$count  = count( $tokens );

		for ( $index = 0; $index < $count; $index++ ) {
			$token = $tokens[ $index ];

			if ( ! is_array( $token ) || T_STRING !== $token[0] || ! in_array( $token[1], self::GETTEXT, true ) ) {
				continue;
			}

			// The call's literal texts: the text, and the plural for _n().
			$depth = 0;

			for ( $next = $index + 1; $next < $count; $next++ ) {
				$part = $tokens[ $next ];

				if ( '(' === $part ) {
					++$depth;
				} elseif ( ')' === $part ) {
					--$depth;

					if ( 0 === $depth ) {
						break;
					}
				} elseif ( ',' === $part && 1 === $depth && ! in_array( $token[1], array( '_n', '_nx' ), true ) ) {
					break;
				} elseif ( is_array( $part ) && T_CONSTANT_ENCAPSED_STRING === $part[0] && 1 === $depth ) {
					$quote  = $part[1][0];
					$string = substr( $part[1], 1, -1 );

					if ( "'" === $quote ) {
						$string = str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $string );
					} else {
						$string = stripcslashes( $string );
					}

					if ( 'sitechorus' !== $string ) {
						$texts[ $part[2] ][] = $string;
					}

					if ( ! in_array( $token[1], array( '_n', '_nx' ), true ) ) {
						break;
					}
				}
			}//end for
		}//end for

		return $texts;
	}

	/**
	 * Texts of the `wp.i18n` calls in a JavaScript file, by line.
	 *
	 * @param string $file File, relative to the repository.
	 * @return array<int,list<string>>
	 */
	private function js_texts( string $file ): array {
		$source = (string) file_get_contents( $this->root() . '/' . $file );
		$texts  = array();

		preg_match_all( '/\b(?:__|_n|_x|_nx)\(\s*(\'|")((?:\\\\.|(?!\1).)*)\1(?:\s*,\s*(\'|")((?:\\\\.|(?!\3).)*)\3)?/s', $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		foreach ( $matches as $match ) {
			$line = substr_count( substr( $source, 0, (int) $match[0][1] ), "\n" ) + 1;

			foreach ( array( 2, 4 ) as $group ) {
				if ( isset( $match[ $group ] ) && '' !== $match[ $group ][0] && 'sitechorus' !== $match[ $group ][0] ) {
					$texts[ $line ][] = stripcslashes( $match[ $group ][0] );
				}
			}
		}

		return $texts;
	}

	/**
	 * The plugin's PHP files: the main file and `src/`.
	 *
	 * @return list<string>
	 */
	private function php_files(): array {
		return array_merge( array( 'sitechorus.php', 'uninstall.php' ), $this->files( 'src', 'php' ) );
	}

	/**
	 * The admin and editor scripts as written.
	 *
	 * @return list<string>
	 */
	private function js_files(): array {
		return $this->files( 'assets/src', 'js' );
	}

	/**
	 * Files with an extension below a folder, relative to the repository.
	 *
	 * @param string $folder    Folder.
	 * @param string $extension Extension.
	 * @return list<string>
	 */
	private function files( string $folder, string $extension ): array {
		$files    = array();
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->root() . '/' . $folder, RecursiveDirectoryIterator::SKIP_DOTS ) );

		foreach ( $iterator as $file ) {
			if ( $file->isFile() && $extension === $file->getExtension() ) {
				$files[] = substr( $file->getPathname(), strlen( $this->root() ) + 1 );
			}
		}

		sort( $files );

		return $files;
	}

	/**
	 * The repository root.
	 *
	 * @return string
	 */
	private function root(): string {
		return dirname( __DIR__, 2 );
	}
}
