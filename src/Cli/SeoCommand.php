<?php
/**
 * `wp sitechorus seo`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Security\Actor;
use SiteChorus\Seo\ImageReport;
use SiteChorus\Seo\LinkReport;
use SiteChorus\Seo\PageReport;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\SeoCheckState;
use SiteChorus\Seo\TitleReport;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Support\ServiceError;
use WP_CLI;

/**
 * What search engines may get wrong, and what front-end pages tell them.
 *
 * Every command prints JSON with `schema_version`. Exit codes: 0 success,
 * 1 invalid arguments, 2 refused by a rule, 3 not found. Without `--user`
 * the command line is trusted, as with every WP-CLI command, and sees
 * hidden languages; with `--user` the command runs as that user and their
 * permissions apply.
 */
final class SeoCommand {

	/**
	 * Show what search engines may get wrong about the site's languages, as `GET /seo/check` does.
	 *
	 * Prints the last finished SEO check: its `sentence`, `counts` by
	 * severity and `findings`, each with a `severity` (`error`, `warning`
	 * or `notice`), a `message`, the pages, images or titles it is about
	 * (`count`, and up to 20 of them in `items`) and one `next_step`.
	 * Before the first check `status` is `never` and `findings` is null.
	 * The check reads what SiteChorus, WordPress and the active SEO plugin
	 * store; it opens no page and changes nothing. Once a day it runs by
	 * itself while the site has a second language. Findings do not change
	 * the exit code. A check that stopped before its end reads `failed`,
	 * with a `next_step`; the findings are then the check's before. With
	 * `--again`, a check that stops before its end exits with 1.
	 *
	 * ## OPTIONS
	 *
	 * [--again]
	 * : Check now, in this command, and print the new result. Takes the place of a check that is queued or running. Progress goes to STDERR.
	 *
	 * [--format=<format>]
	 * : Output format. The table has one row per finding, with the command or the sentence of its next step.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus seo check
	 *     wp sitechorus seo check --again --format=table
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function check( array $args, array $assoc_args ): void {
		unset( $args );

		$again = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'again', false );
		$table = 'table' === ( $assoc_args['format'] ?? 'json' );

		Output::run(
			static function () use ( $again, $table ): ?array {
				$check  = new SeoCheck();
				$failed = false;

				if ( $again ) {
					$shown   = '';
					$outcome = $check->run(
						Actor::command_line(),
						static function ( string $line ) use ( &$shown ): void {
							if ( $line !== $shown ) {
								RunFlow::say( $line );
								$shown = $line;
							}
						}
					);

					if ( SeoCheck::REPLACED === $outcome ) {
						WP_CLI::warning( 'Another check took the place of this one before it finished. This is the stored result.' );
					}

					$failed = SeoCheckState::FAILED === $outcome;
				}

				$result = $check->read( Actor::command_line() );

				if ( $failed && ! $table ) {
					// The document says it too, with its next step; this is for whoever watches the command.
					RunFlow::say( $result['sentence'] );
				}

				if ( ! $table ) {
					return $result;
				}

				$rows = array_map(
					static fn ( array $finding ): array => array(
						'severity'  => $finding['severity'],
						'language'  => $finding['edition'] ?? '',
						'finding'   => $finding['message'],
						'next_step' => $finding['next_step']['wp_cli'] ?? $finding['next_step']['text'],
					),
					$result['findings'] ?? array()
				);

				if ( array() !== $rows ) {
					WP_CLI\Utils\format_items( 'table', $rows, array( 'severity', 'language', 'finding', 'next_step' ) );
				}

				// The sentence of a failed check says it itself.
				if ( array() !== $rows && in_array( $result['status'], array( SeoCheckState::QUEUED, SeoCheckState::RUNNING ), true ) && null !== $result['checked_at'] ) {
					WP_CLI::log( SeoCheck::earlier_sentence( $result['checked_at'] ) );
				}

				WP_CLI::log( $result['sentence'] );

				if ( null !== $result['next_step'] ) {
					WP_CLI::log( $result['next_step']['text'] );
				}

				if ( $failed ) {
					WP_CLI::halt( Output::EXIT_NOT_FINISHED );
				}

				return null;
			},
			// The check this command ran stopped before its end.
			static fn ( array $result ): int => $again && SeoCheckState::FAILED === $result['status'] ? Output::EXIT_NOT_FINISHED : 0
		);
	}

	/**
	 * Show what a front-end page tells search engines, as `GET /seo/alternates` does.
	 *
	 * The site serves the address inside the command, without an HTTP
	 * request. `indexable` and `reason` say whether search engines may index
	 * the page; `hreflang` and `hreflang_reason` whether its head prints
	 * hreflang links (`alternates`, with `x_default`); `canonical` is its
	 * canonical address. With several addresses the reports are listed in
	 * `pages`, and an address that is not a page of the site gets an
	 * `error` there instead.
	 *
	 * ## OPTIONS
	 *
	 * <url>...
	 * : Front-end address of this site, in any language.
	 *
	 * [--as-public]
	 * : On a site that asks search engines not to index it ("Discourage search engines"), report the hreflang links and x-default the page would carry if the site were public. Writes nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus seo alternates https://example.test/de/tomaten/
	 *     wp sitechorus seo alternates https://example.test/ https://example.test/de/
	 *     wp sitechorus seo alternates https://staging.example.test/de/ --as-public
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function alternates( array $args, array $assoc_args ): void {
		if ( array() === $args ) {
			WP_CLI::error( 'Name at least one address.' );
		}

		$reports   = new PageReport();
		$as_public = isset( $assoc_args['as-public'] ) && false !== $assoc_args['as-public'];

		if ( 1 === count( $args ) ) {
			Output::run( static fn (): array => $reports->for_url( Actor::command_line(), $args[0], $as_public ) );
			return;
		}

		Output::run(
			static function () use ( $reports, $args, $as_public ): array {
				$pages = array();

				foreach ( $args as $url ) {
					try {
						$pages[] = $reports->for_url( Actor::command_line(), $url, $as_public );
					} catch ( ServiceError $error ) {
						if ( 'sitechorus_url_not_found' !== $error->error_code ) {
							throw $error;
						}

						$pages[] = array(
							'url'   => $url,
							'error' => $error->to_array(),
						);
					}
				}

				return array( 'pages' => $pages );
			}
		);
	}

	/**
	 * Count where the links in a language's pages and posts lead, as `GET /seo/links` does.
	 *
	 * Counts, from the link index, the links to this site in the language's
	 * published pages and posts (content, excerpts and translated custom
	 * fields): `own_language` (to pages of this language), `mapped` (to
	 * another language's page with a published version in this language,
	 * which visitors get instead), `other_language` (to another language's
	 * page without such a version), `other_addresses` (to addresses that
	 * show no page, post or term archive) and `not_checked` (not resolved
	 * yet, or answered 404 when last tried), with a `sentence`. `index` says
	 * whether the link index is complete: while its `state` is `building`,
	 * the counts are too low, and the `sentence` says so first.
	 *
	 * ## OPTIONS
	 *
	 * --edition=<id>
	 * : The language whose pages and posts are counted.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus seo links --edition=en
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function links( array $args, array $assoc_args ): void {
		unset( $args );

		$edition = isset( $assoc_args['edition'] ) && is_string( $assoc_args['edition'] ) ? $assoc_args['edition'] : '';

		if ( '' === $edition ) {
			WP_CLI::error( 'Name the language with --edition.' );
		}

		Output::run( static fn (): array => ( new LinkReport() )->for_edition( Actor::command_line(), $edition ) );
	}

	/**
	 * List the images on a language's pages whose alt text or image version is missing, as `GET /seo/images` does, with every item.
	 *
	 * Counts the images the language's own published pages and posts show
	 * (featured images, `[gallery]` images and images in content whose alt
	 * text is not written in the content), from the lists stored with the
	 * posts: `alt_missing` (no alt text in this language), `version_missing`
	 * (an image version in another language but not in this one), with a
	 * `sentence`. `items` lists every image with something missing, in ID
	 * order: `alt` is `translated`, `main_language` or `none`; `version` is
	 * the image version this language shows, or null. `index` says whether
	 * the images of every post are listed; while its `state` is `building`,
	 * the counts are too low, and the `sentence` says so first.
	 *
	 * ## OPTIONS
	 *
	 * --edition=<id>
	 * : The language whose pages and posts are counted.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus seo images --edition=en
	 *     wp sitechorus seo images --edition=en --format=table
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function images( array $args, array $assoc_args ): void {
		unset( $args );

		$edition = isset( $assoc_args['edition'] ) && is_string( $assoc_args['edition'] ) ? $assoc_args['edition'] : '';
		$table   = 'table' === ( $assoc_args['format'] ?? 'json' );

		if ( '' === $edition ) {
			WP_CLI::error( 'Name the language with --edition.' );
		}

		Output::run(
			static function () use ( $edition, $table ): ?array {
				$report = self::all_images( $edition );

				if ( ! $table ) {
					return $report;
				}

				WP_CLI\Utils\format_items(
					'table',
					array_map(
						static fn ( array $item ): array => array(
							'id'              => (string) $item['id'],
							'title'           => $item['title'],
							'alt'             => $item['alt'],
							'version'         => null === $item['version'] ? '' : (string) $item['version'],
							'version_missing' => $item['version_missing'] ? 'yes' : 'no',
						),
						$report['items']
					),
					array( 'id', 'title', 'alt', 'version', 'version_missing' )
				);
				WP_CLI::log( $report['sentence'] );

				return null;
			}
		);
	}

	/**
	 * The images report of a language with every item, page by page.
	 *
	 * @param string $edition Edition ID.
	 * @return array{edition:string,images:int,alt_missing:int,version_missing:int,index:array{state:string,left:int|null},sentence:string,items:list<array{id:int,title:string,alt:string,version:int|null,version_missing:bool}>}
	 */
	private static function all_images( string $edition ): array {
		$reports = new ImageReport();
		$after   = 0;
		$items   = array();

		do {
			$page  = $reports->for_edition( Actor::command_line(), $edition, 200, $after );
			$items = array_merge( $items, $page['items'] );
			$after = $page['next'] ?? 0;
		} while ( null !== $page['next'] );

		unset( $page['next'] );
		$page['items'] = $items;

		return $page;
	}

	/**
	 * List the titles that more than one of a language's pages use, as `GET /seo/titles` does, with every item.
	 *
	 * Compares the titles of the language's own published pages and posts
	 * (for the main language its originals, for the others their
	 * translations and the posts written in them), trimmed, as the database
	 * compares them: on WordPress's usual collations, titles that differ
	 * only in case are one title. `titles` counts the shared titles and
	 * `pages` the pages that use them, with a `sentence`. `items` lists
	 * every shared title in title order, with its pages in ID order; each
	 * page names its translation group's `original`, whose `title` is null
	 * when the `--user` you name may not read it, and `originals_differ` is
	 * true when at least two of the pages come from published originals
	 * with different titles.
	 *
	 * ## OPTIONS
	 *
	 * --edition=<id>
	 * : The language whose pages and posts are compared.
	 *
	 * [--format=<format>]
	 * : Output format. The table has one row per page.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus seo titles --edition=en
	 *     wp sitechorus seo titles --edition=en --format=table
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function titles( array $args, array $assoc_args ): void {
		unset( $args );

		$edition = isset( $assoc_args['edition'] ) && is_string( $assoc_args['edition'] ) ? $assoc_args['edition'] : '';
		$table   = 'table' === ( $assoc_args['format'] ?? 'json' );

		if ( '' === $edition ) {
			WP_CLI::error( 'Name the language with --edition.' );
		}

		Output::run(
			static function () use ( $edition, $table ): ?array {
				$report = self::all_titles( $edition );

				if ( ! $table ) {
					return $report;
				}

				$rows = array();

				foreach ( $report['items'] as $item ) {
					foreach ( $item['pages'] as $page ) {
						$rows[] = array(
							'shared_title' => $item['title'],
							'id'           => (string) $page['id'],
							'type'         => $page['type'],
							'title'        => $page['title'],
							'original'     => null === $page['original'] ? '' : ( $page['original']['title'] ?? '(from an original you may not read)' ) . ' (' . $page['original']['id'] . ')',
						);
					}
				}

				WP_CLI\Utils\format_items( 'table', $rows, array( 'shared_title', 'id', 'type', 'title', 'original' ) );
				WP_CLI::log( $report['sentence'] );

				return null;
			}
		);
	}

	/**
	 * The titles report of a language with every item, page by page.
	 *
	 * @param string $edition Edition ID.
	 * @return array{edition:string,titles:int,pages:int,sentence:string,items:list<array{title:string,originals_differ:bool,pages:list<array{id:int,type:string,title:string,url:string,original:array{id:int,title:string|null}|null}>}>}
	 */
	private static function all_titles( string $edition ): array {
		$reports = new TitleReport();
		$after   = '';
		$items   = array();

		do {
			$page  = $reports->for_edition( Actor::command_line(), $edition, 200, $after );
			$items = array_merge( $items, $page['items'] );
			$after = $page['next'] ?? '';
		} while ( null !== $page['next'] );

		unset( $page['next'] );
		$page['items'] = $items;

		return $page;
	}

	/**
	 * Turn on or off telling search engines about new and changed pages through IndexNow, as `PATCH /settings` does with `indexnow`.
	 *
	 * While it is on, SiteChorus sends the addresses of pages that are
	 * published or change in a live language, and a language's addresses
	 * when it goes live, to IndexNow a few minutes later, from a background
	 * action. Prints the change's `summary` and the `indexnow` state as
	 * `wp sitechorus settings get indexnow` shows it.
	 *
	 * ## OPTIONS
	 *
	 * --notify=<notify>
	 * : Whether search engines are told.
	 * ---
	 * options:
	 *   - on
	 *   - off
	 * ---
	 *
	 * [--dry-run]
	 * : Show the change without making it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus seo indexnow --notify=on --dry-run
	 *     wp sitechorus seo indexnow --notify=on
	 *     wp sitechorus settings get indexnow
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function indexnow( array $args, array $assoc_args ): void {
		unset( $args );

		$notify  = $assoc_args['notify'] ?? null;
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		if ( 'on' !== $notify && 'off' !== $notify ) {
			WP_CLI::error( 'Say --notify=on or --notify=off.' );
		}

		Output::run(
			static function () use ( $notify, $dry_run ): array {
				$report = ( new SettingsService() )->update( Actor::command_line(), array( 'indexnow' => array( 'enabled' => 'on' === $notify ) ), $dry_run );

				return array(
					'action'   => $report['action'],
					'dry_run'  => $report['dry_run'],
					'changed'  => $report['changed'],
					'summary'  => $report['summary'],
					'indexnow' => $report['settings']['indexnow'],
				);
			}
		);
	}
}
