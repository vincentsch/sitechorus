<?php
/**
 * `wp sitechorus translate`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\RunRequest;
use SiteChorus\Jobs\Selection;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Translate posts, terms, theme and plugin texts and the texts of images
 * with a translation source as a background run.
 */
final class TranslateCommand {

	/**
	 * Translate posts, terms or theme and plugin texts into one or more
	 * languages with a translation source.
	 *
	 * Estimates first. For a paid source (WordPress AI spends the site's
	 * key) it asks before it starts, unless --yes; the run then starts with
	 * that estimate. Without IDs, --status selects what to translate, posts
	 * and terms (one run per language). With --kind=string the IDs are texts
	 * from `wp sitechorus strings list`, or --status=untranslated selects
	 * every untranslated text (one run for all languages). With --kind=media
	 * the IDs are images (attachment IDs), or --status=missing selects the
	 * images that miss a text in each language (one run for all languages);
	 * a run fills only the texts an image does not have in the language yet.
	 * A run of posts also fills the empty texts of their images when the
	 * source translates image texts. Terms are created first, so the new
	 * posts carry them; a term that already has a translation is not
	 * updated. With --again the versions that exist are translated again,
	 * every part with today's notes and glossary, keeping their addresses
	 * and the parts edited by hand (unless --include-edited); with IDs it
	 * takes those posts, without IDs one run per language of every post
	 * that has a version there (--status any by default). Prints JSON; exit
	 * codes: 0 success or dry run, 1 invalid arguments, 2 refused, 3 not
	 * found.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Posts (or with --kind=term, terms; with --kind=string, theme and plugin texts; with --kind=media, images) to translate, each the original of its translations.
	 *
	 * [--kind=<kind>]
	 * : What the IDs are. Without IDs, only this kind is selected.
	 * ---
	 * options:
	 *   - post
	 *   - term
	 *   - string
	 *   - media
	 * ---
	 *
	 * --edition=<edition>
	 * : Languages to translate into, separated by commas.
	 *
	 * --source=<source>
	 * : Translation source: manual (copies drafts), wordpress-ai, deepl or unspar.
	 *
	 * [--quality=<quality>]
	 * : UnSpar only: economy (one pass) or standard (adds a review pass). Default: the quality of the UnSpar card.
	 * ---
	 * options:
	 *   - economy
	 *   - standard
	 * ---
	 *
	 * [--status=<status>]
	 * : Without IDs: what to translate (`untranslated` with --kind=string, `missing` with --kind=media; with --again `any`, the default, `up_to_date`, `outdated` or `draft`).
	 * ---
	 * options:
	 *   - missing
	 *   - outdated
	 *   - draft
	 *   - untranslated
	 *   - up_to_date
	 *   - any
	 * ---
	 *
	 * [--again]
	 * : Translate the versions that exist again, every part, with today's notes and glossary. Pages and posts only.
	 *
	 * [--include-edited]
	 * : With --again: also translate the parts edited by hand again, which then lose their lock.
	 *
	 * [--publish]
	 * : Publish new translations (the default for translating sources).
	 *
	 * [--draft]
	 * : Save new translations as drafts.
	 *
	 * [--dry-run]
	 * : Show the estimate without starting anything.
	 *
	 * [--yes]
	 * : Start a paid run without asking.
	 *
	 * [--wait]
	 * : Work through the run here and show progress until it ends. A run that pauses while its source cannot translate ends the wait with exit code 1.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus translate --edition=en --status=missing --source=wordpress-ai --dry-run
	 *     wp sitechorus translate 41 42 --edition=en,fr --source=wordpress-ai --yes --wait
	 *     wp sitechorus translate 7 --kind=term --edition=en --source=wordpress-ai --yes
	 *     wp sitechorus translate --edition=de --status=missing --source=manual
	 *     wp sitechorus translate --edition=en --status=missing --source=unspar --quality=standard --dry-run
	 *     wp sitechorus translate --kind=string --status=untranslated --edition=de --source=wordpress-ai --yes
	 *     wp sitechorus translate 412 413 --kind=string --edition=de --source=wordpress-ai --dry-run
	 *     wp sitechorus translate --kind=media --status=missing --edition=en --source=unspar --dry-run
	 *     wp sitechorus translate 1201 1202 --kind=media --edition=en --source=wordpress-ai --yes
	 *     wp sitechorus translate --again --edition=en --source=unspar --dry-run
	 *     wp sitechorus translate --edition=de --status=missing --source=deepl --dry-run
	 *     wp sitechorus translate 41 42 --again --include-edited --edition=en --source=wordpress-ai --yes
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$editions = array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $assoc_args['edition'] ?? '' ) ) ) ) );
		$source   = (string) ( $assoc_args['source'] ?? '' );
		$status   = isset( $assoc_args['status'] ) ? (string) $assoc_args['status'] : '';
		$publish  = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'publish', false );
		$draft    = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'draft', false );
		$dry_run  = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$yes      = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'yes', false );
		$wait     = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'wait', false );
		$kind     = isset( $assoc_args['kind'] ) ? (string) $assoc_args['kind'] : '';
		$options  = isset( $assoc_args['quality'] ) ? array( 'quality' => (string) $assoc_args['quality'] ) : array();
		$again    = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'again', false );
		$included = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'include-edited', false );
		$ids      = array();

		if ( '' !== $kind && ! in_array( $kind, array_merge( ObjectRef::KINDS, array( JobItem::KIND_STRING, JobItem::KIND_MEDIA ) ), true ) ) {
			WP_CLI::error( 'Use --kind=post, --kind=term, --kind=string or --kind=media.' );
		}

		$problem = self::again_problem( $again, $included, $kind, $status );

		if ( null !== $problem ) {
			WP_CLI::error( $problem );
		}

		if ( $again && array() === $args && '' === $status ) {
			// Every post that has a version in the language.
			$status = 'any';
		}

		if ( '' !== $status && ( 'untranslated' === $status ) !== ( JobItem::KIND_STRING === $kind ) ) {
			WP_CLI::error( 'Select theme and plugin texts with --kind=string --status=untranslated, and posts and terms with --status=missing, outdated or draft.' );
		}

		if ( JobItem::KIND_MEDIA === $kind && '' !== $status && 'missing' !== $status ) {
			WP_CLI::error( 'Select images with --kind=media --status=missing: the images that miss a text in the language.' );
		}

		foreach ( $args as $arg ) {
			if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $arg ) ) {
				WP_CLI::error( 'Name the posts, terms or texts by their IDs, for example 41 42.' );
			}

			$ids[] = (int) $arg;
		}

		if ( array() === $editions || '' === $source ) {
			WP_CLI::error( 'Name the languages with --edition and the translation source with --source.' );
		}

		if ( $publish && $draft ) {
			WP_CLI::error( 'Use either --publish or --draft.' );
		}

		if ( array() === $ids && '' === $status && ! in_array( $kind, array( JobItem::KIND_STRING, JobItem::KIND_MEDIA ), true ) ) {
			WP_CLI::error( 'Name the posts or terms by their IDs, or choose what to translate with --status=missing, outdated or draft.' );
		}

		$creation  = $publish ? 'publish' : ( $draft ? 'draft' : null );
		$operation = $again ? ( $included ? Job::OPERATION_AGAIN_ALL : Job::OPERATION_AGAIN ) : Job::OPERATION_RUN;

		Output::run(
			static function () use ( $ids, $kind, $editions, $source, $status, $creation, $dry_run, $yes, $wait, $options, $operation ): array {
				$runs = array();

				foreach ( self::requests( $ids, $kind, $editions, $source, $status, $creation, $options, $operation ) as $request ) {
					$runs[] = RunFlow::run(
						static fn ( bool $dry, ?string $estimate ): array => ( new JobService() )->start( Actor::command_line(), $request( $estimate ), $dry ),
						$dry_run,
						$yes,
						$wait
					);
				}

				return 1 === count( $runs ) ? $runs[0] : array( 'runs' => $runs );
			},
			RunFlow::exit_code( ... )
		);
	}

	/**
	 * What is wrong with the options of translating again, null when
	 * nothing is: --include-edited needs --again, translating again takes
	 * pages and posts only, and its statuses are any, up_to_date, outdated
	 * and draft, which only it takes `any` and `up_to_date` from.
	 *
	 * @param bool   $again    --again.
	 * @param bool   $included --include-edited.
	 * @param string $kind     --kind, empty for none.
	 * @param string $status   --status, empty for none.
	 * @return string|null
	 */
	public static function again_problem( bool $again, bool $included, string $kind, string $status ): ?string {
		if ( $included && ! $again ) {
			return 'Use --include-edited together with --again: it includes the parts edited by hand when pages are translated again.';
		}

		if ( $again && '' !== $kind && ObjectRef::POST !== $kind ) {
			return 'Translate again works on pages and posts. Leave out --kind, or use --kind=post.';
		}

		if ( $again && '' !== $status && ! in_array( $status, array( 'any', 'up_to_date', 'outdated', 'draft' ), true ) ) {
			return 'With --again, choose what to translate again with --status=any, up_to_date, outdated or draft.';
		}

		if ( ! $again && in_array( $status, array( 'any', 'up_to_date' ), true ) ) {
			return 'Use --status=any and --status=up_to_date together with --again.';
		}

		return null;
	}

	/**
	 * The runs a command asks for, each as a request with the estimate that
	 * confirms it: one run for the IDs given (posts, or terms with
	 * `--kind=term`), else one per language selecting by status (posts and
	 * terms, or only the `--kind` given).
	 *
	 * @param array       $ids      Post or term IDs.
	 * @phpstan-param list<int> $ids
	 * @param string      $kind     `post`, `term`, `string`, `media` or empty.
	 * @param array       $editions Editions.
	 * @phpstan-param list<string> $editions
	 * @param string      $source   Source ID.
	 * @param string      $status   `missing`, `outdated` or `draft`, without IDs.
	 * @param string|null $creation Creation status.
	 * @param array       $options  The source's run options, such as `quality`.
	 * @phpstan-param array<string,string> $options
	 * @param string      $operation `run`, or `again` and `again_all` to translate again.
	 * @return list<callable(?string):RunRequest>
	 */
	public static function requests( array $ids, string $kind, array $editions, string $source, string $status, ?string $creation, array $options = array(), string $operation = Job::OPERATION_RUN ): array {
		if ( JobItem::KIND_STRING === $kind ) {
			$selection = array() === $ids ? Selection::strings_filter( array( 'status' => '' === $status ? 'untranslated' : $status ) ) : Selection::strings( $ids );

			return array( static fn ( ?string $estimate ): RunRequest => new RunRequest( $selection, $editions, $source, $creation, $estimate, Job::OPERATION_RUN, '', $options ) );
		}

		if ( JobItem::KIND_MEDIA === $kind ) {
			// Without IDs, the images that miss a text in each language, in one run.
			$selection = array() === $ids ? Selection::media_filter( array( 'status' => 'missing' ) ) : Selection::media( $ids );

			return array( static fn ( ?string $estimate ): RunRequest => new RunRequest( $selection, $editions, $source, $creation, $estimate, Job::OPERATION_RUN, '', $options ) );
		}

		if ( array() !== $ids ) {
			$selection = ObjectRef::TERM === $kind
				? Selection::objects( array_map( array( ObjectRef::class, 'term' ), $ids ) )
				: Selection::ids( $ids );

			return array( static fn ( ?string $estimate ): RunRequest => new RunRequest( $selection, $editions, $source, $creation, $estimate, $operation, '', $options ) );
		}

		$requests = array();
		$flags    = Job::translates_again( $operation ) ? array(
			'again'          => true,
			'include_edited' => Job::OPERATION_AGAIN_ALL === $operation,
		) : array();

		foreach ( $editions as $edition ) {
			$filter = array(
				'edition' => $edition,
				'status'  => $status,
			);

			if ( '' !== $kind ) {
				$filter['kind'] = $kind;
			}

			$requests[] = static fn ( ?string $estimate ): RunRequest => RunRequest::from_body(
				array(
					'selection'        => array( 'filter' => $filter ),
					'editions'         => array( $edition ),
					'source'           => $source,
					'status'           => $creation,
					'confirm_estimate' => $estimate,
				) + $flags + ( array() === $options ? array() : array( 'source_options' => $options ) )
			);
		}

		return $requests;
	}
}
