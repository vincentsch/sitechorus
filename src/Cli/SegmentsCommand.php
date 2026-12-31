<?php
/**
 * `wp sitechorus segments`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Api\NextStep;
use SiteChorus\Content\InheritedStatus;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Security\Actor;
use SiteChorus\Support\ErrorKind;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\SegmentPages;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TermParts;
use SiteChorus\Sync\TranslationActions;
use WP_CLI;

/**
 * Translate a post or a term yourself: fetch its parts as a
 * `sitechorus.segments.v1` batch, translate them, and send them back.
 *
 * Without `--user` the command line is trusted, as with every WP-CLI
 * command; with `--user` the command runs as that user and their
 * permissions apply. Exit codes: 0 success or dry run, 1 invalid
 * arguments, 2 refused (including when no part could be applied), 3 not found.
 */
final class SegmentsCommand {

	/**
	 * Print the parts of a post or term to translate into a language, as JSON.
	 *
	 * Prints the whole batch, every page joined, as `GET
	 * /content/<kind>/<id>/segments` serves it page by page. Translate every
	 * part that is not `locked`, keep the `<n>…</n>` markers, and send the
	 * file back with `segments apply`.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The post or term to translate from, usually the original.
	 *
	 * --edition=<edition>
	 * : The language to translate into.
	 *
	 * [--kind=<kind>]
	 * : Whether the ID is a post's or a term's.
	 * ---
	 * default: post
	 * options:
	 *   - post
	 *   - term
	 * ---
	 *
	 * [--only=<filter>]
	 * : Only what an update needs (`changed`), the parts never delivered (`missing`), or the decisions (`conflicts`).
	 * ---
	 * options:
	 *   - changed
	 *   - missing
	 *   - conflicts
	 * ---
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
	 *     wp sitechorus segments get 41 --edition=en > todo.json
	 *     wp sitechorus segments get 41 --edition=en --only=changed
	 *     wp sitechorus segments get 7 --kind=term --edition=en > category.json
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function get( array $args, array $assoc_args ): void {
		$kind    = self::kind( $assoc_args );
		$id      = self::object_id( $args[0] ?? '', $kind );
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$only    = isset( $assoc_args['only'] ) ? (string) $assoc_args['only'] : null;

		Output::run( static fn (): array => self::batch( $id, $edition, $only, $kind ) );
	}

	/**
	 * Send translated parts of a post or term back from a JSON file.
	 *
	 * The file is a batch from `segments get` with its texts translated, or
	 * `{ "batch_id", "source_fingerprint", "segments": [ { "key", "hash",
	 * "text" } ] }`, or a list of parts. Decisions about removed parts in a
	 * batch are left out. Parts are sent 200 at a time, as the API takes them. Prints the parts applied, skipped (edited by hand)
	 * and rejected, the structure result and the translation's status.
	 * A missing term translation is created from the parts; an existing one
	 * gets the parts sent and keeps the others.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The post or term the parts were fetched for.
	 *
	 * --edition=<edition>
	 * : The language of the translation.
	 *
	 * [--kind=<kind>]
	 * : Whether the ID is a post's or a term's.
	 * ---
	 * default: post
	 * options:
	 *   - post
	 *   - term
	 * ---
	 *
	 * --file=<path>
	 * : The JSON file, or `-` to read it from standard input.
	 *
	 * [--status=<status>]
	 * : Status of the translation afterwards; overrides the file's `status`. A new translation is a draft unless `publish`.
	 * ---
	 * options:
	 *   - draft
	 *   - publish
	 * ---
	 *
	 * [--edited-by-hand]
	 * : The texts are a person's own: they are locked, and locked parts may be overwritten.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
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
	 *     wp sitechorus segments apply 41 --edition=en --file=done.json --status=publish
	 *     cat done.json | wp sitechorus segments apply 41 --edition=en --file=- --dry-run
	 *     wp sitechorus segments apply 7 --kind=term --edition=en --file=category.json
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function apply( array $args, array $assoc_args ): void {
		$kind    = self::kind( $assoc_args );
		$id      = self::object_id( $args[0] ?? '', $kind );
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$request = self::read_file( (string) ( $assoc_args['file'] ?? '' ) );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		if ( isset( $assoc_args['status'] ) ) {
			$request['status'] = (string) $assoc_args['status'];
		}

		if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'edited-by-hand', false ) ) {
			$request['edited_by_hand'] = true;
		}

		Output::run( static fn (): array => self::apply_in_chunks( $id, $edition, $request, $dry_run, $kind ) );
	}

	/**
	 * Every page of the batch, joined.
	 *
	 * @param int         $id      Source post or term ID.
	 * @param string      $edition Edition ID.
	 * @param string|null $only    Filter.
	 * @param string      $kind    `post` or `term`.
	 * @return array<string,mixed>
	 */
	public static function batch( int $id, string $edition, ?string $only, string $kind = ObjectRef::POST ): array {
		$pages = ObjectRef::TERM === $kind ? new TermParts() : new SegmentPages();
		$after = null;
		$batch = null;
		$parts = array();

		do {
			$page  = $pages->page( Actor::command_line(), $id, $edition, $only, SegmentPages::LIMIT_MAX, $after );
			$batch = $page['batch'];
			$parts = array_merge( $parts, $batch['segments'] );
			$after = $page['next'];
		} while ( null !== $after );

		$batch['segments']    = $parts;
		$batch['next_cursor'] = null;

		return $batch;
	}

	/**
	 * Send the parts 200 at a time and join the answers.
	 *
	 * @param int                 $id      Source post or term ID.
	 * @param string              $edition Edition ID.
	 * @param array<string,mixed> $request Request from the file.
	 * @param bool                $dry_run Only report.
	 * @param string              $kind    `post` or `term`.
	 * @return array<string,mixed>
	 * @throws ServiceError When no part could be applied, or the request is refused.
	 */
	public static function apply_in_chunks( int $id, string $edition, array $request, bool $dry_run, string $kind = ObjectRef::POST ): array {
		// A batch from `segments get` lists decisions about parts removed from the original, which have no text to send.
		if ( is_array( $request['segments'] ?? null ) && array_is_list( $request['segments'] ) ) {
			$request['segments'] = array_values( array_filter( $request['segments'], array( self::class, 'has_text' ) ) );
		}

		// The whole file is checked before the first part is sent, so a malformed file changes nothing.
		TranslationActions::check_request( $request, false );

		$segments = $request['segments'];
		$chunks   = array() === $segments ? array( array() ) : array_chunk( $segments, SegmentPages::LIMIT_MAX );
		$actions  = ObjectRef::TERM === $kind ? new TermParts() : new TranslationActions();
		$context  = array(
			'site'    => home_url(),
			'kind'    => $kind,
			'id'      => $id,
			'edition' => $edition,
		);
		// Read before the first chunk creates the translation, which ends it.
		$only    = PostRoles::only_in( new ObjectRef( $kind, $id ) );
		$joined  = null;
		$refused = null;
		// Only one chunk of the real call gives an existing translation the status asked for; a dry run says it in each.
		$status = is_string( $request['status'] ?? null ) && ObjectRef::POST === $kind ? InheritedStatus::capped( $request['status'], (string) get_post_status( $id ) ) : null;
		$given  = false;
		$change = null === $status ? '' : TranslationActions::status_sentence( $edition, $status, ! $dry_run );

		foreach ( $chunks as $chunk ) {
			try {
				$report = $actions->apply_segments( Actor::command_line(), $id, $edition, array( 'segments' => $chunk ) + $request, $dry_run );
			} catch ( ServiceError $error ) {
				if ( 'sitechorus_segments_rejected' !== $error->error_code || 1 === count( $chunks ) ) {
					throw $error;
				}

				$refused = self::joined( $refused, $error->details );
				continue;
			}

			$joined = null === $joined ? $report : self::joined( $joined, $report ) + $report;
			$given  = $given || in_array( $change, $report['summary'], true );
		}

		if ( null === $joined ) {
			$details = self::joined( null, (array) $refused );

			$refusal = new ServiceError( 'sitechorus_segments_rejected', __( 'None of the parts sent could be applied, so nothing was changed.', 'sitechorus' ), ErrorKind::Refused, $details );
			throw $refusal;
		}

		if ( null !== $refused ) {
			$joined = self::joined( $joined, $refused ) + $joined;
		}

		// One summary for every chunk, built from the joined lists; a new translation is named with the status it got.
		$translation       = is_array( $joined['translation'] ?? null ) ? $joined['translation'] : array();
		$joined['summary'] = TranslationActions::parts_summary(
			new ObjectRef( $kind, $id ),
			$edition,
			array(
				'created'   => ! empty( $joined['created'] ),
				'applied'   => count( (array) $joined['applied'] ),
				'skipped'   => count( (array) $joined['skipped'] ),
				'rejected'  => count( (array) $joined['rejected'] ),
				'removed'   => (int) ( $joined['structure_changes']['removed'] ?? 0 ),
				'moved'     => (int) ( $joined['structure_changes']['moved'] ?? 0 ),
				'markup'    => (int) ( $joined['structure_changes']['markup'] ?? 0 ),
				'structure' => isset( $joined['html_removed'] ) ? Sync::STRUCTURE_NONE : (string) ( $joined['structure'] ?? Sync::STRUCTURE_NONE ),
			),
			$dry_run || ! is_string( $translation['post_status'] ?? null ) ? ( ! isset( $joined['html_removed'] ) && array() === $joined['rejected'] ? $status : null ) : $translation['post_status'],
			! $dry_run,
			$only
		);

		if ( $given && empty( $joined['created'] ) ) {
			$joined['summary'][] = $change;
		}

		if ( isset( $joined['html_removed'] ) ) {
			$joined['summary'][] = $joined['html_removed']['message'];
		}

		$joined['skipped']  = NextStep::for_entries( $joined['skipped'], $context );
		$joined['rejected'] = NextStep::for_entries( $joined['rejected'], $context );

		return $joined;
	}

	/**
	 * Whether a part of a file is one to send: decisions about parts removed
	 * from the original (`removed/<key>`, without hash and text) are not.
	 *
	 * @param mixed $part Part from the file.
	 * @return bool
	 */
	private static function has_text( mixed $part ): bool {
		return ! is_array( $part ) || ! str_starts_with( (string) ( $part['key'] ?? '' ), 'removed/' ) || null !== ( $part['hash'] ?? null ) || null !== ( $part['text'] ?? null );
	}

	/**
	 * Two answers joined: their part lists added up, the structure applied
	 * when either applied it, and its removed and moved parts counted once.
	 *
	 * @param array<string,mixed>|null $first  First answer.
	 * @param array<string,mixed>      $second Second answer.
	 * @return array<string,mixed>
	 */
	private static function joined( ?array $first, array $second ): array {
		if ( null === $first ) {
			return $second;
		}

		$joined = array();

		foreach ( array( 'applied', 'skipped', 'rejected' ) as $list ) {
			$joined[ $list ] = array_merge( (array) ( $first[ $list ] ?? array() ), (array) ( $second[ $list ] ?? array() ) );
		}

		$joined['structure'] = Sync::STRUCTURE_APPLIED === ( $first['structure'] ?? null ) ? Sync::STRUCTURE_APPLIED : ( $second['structure'] ?? Sync::STRUCTURE_NONE );
		// Removed and moved parts and changes outside the texts belong to the whole post, not to a chunk: a dry run plans the same ones in every chunk, and the real call applies them in the first one that may.
		$joined['structure_changes'] = array(
			'removed' => max( (int) ( $first['structure_changes']['removed'] ?? 0 ), (int) ( $second['structure_changes']['removed'] ?? 0 ) ),
			'moved'   => max( (int) ( $first['structure_changes']['moved'] ?? 0 ), (int) ( $second['structure_changes']['moved'] ?? 0 ) ),
			'markup'  => max( (int) ( $first['structure_changes']['markup'] ?? 0 ), (int) ( $second['structure_changes']['markup'] ?? 0 ) ),
		);

		if ( isset( $first['created'] ) || isset( $second['created'] ) ) {
			$joined['created'] = ! empty( $first['created'] ) || ! empty( $second['created'] );
			$joined['changed'] = ! empty( $first['changed'] ) || ! empty( $second['changed'] );
		}

		if ( array_key_exists( 'html_removed', $second ) ) {
			$joined['html_removed'] = $first['html_removed'] ?? $second['html_removed'];
		}

		// The chunk that created the translation says what is next; the later ones only add parts to it.
		if ( array_key_exists( 'next_step', $first ) || array_key_exists( 'next_step', $second ) ) {
			$joined['next_step'] = $first['next_step'] ?? ( $second['next_step'] ?? null );
		}

		return $joined;
	}

	/**
	 * The request in a JSON file: a batch or request object, or a list of parts.
	 *
	 * @param string $path Path, or `-` for standard input.
	 * @return array<string,mixed>
	 */
	private static function read_file( string $path ): array {
		if ( '' === $path ) {
			WP_CLI::error( 'Name the file with --file=<path>, or --file=- for standard input.' );
		}

		$json = '-' === $path ? (string) file_get_contents( 'php://stdin' ) : ( is_readable( $path ) ? (string) file_get_contents( $path ) : '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file or standard input of the command line.

		if ( '' === $json && '-' !== $path ) {
			WP_CLI::error( sprintf( 'Cannot read %s.', $path ) );
		}

		$data = json_decode( $json, true );

		if ( ! is_array( $data ) ) {
			WP_CLI::error( 'The file is not valid JSON.' );
		}

		return array_is_list( $data ) ? array( 'segments' => $data ) : $data;
	}

	/**
	 * The kind of object named: `post` (the default) or `term`.
	 *
	 * @param array<string,string|bool> $assoc_args Options.
	 * @return string
	 */
	private static function kind( array $assoc_args ): string {
		$kind = (string) ( $assoc_args['kind'] ?? ObjectRef::POST );

		if ( ! in_array( $kind, ObjectRef::KINDS, true ) ) {
			WP_CLI::error( 'Use --kind=post or --kind=term.' );
		}

		return $kind;
	}

	/**
	 * A post or term ID argument.
	 *
	 * @param string $arg  Argument.
	 * @param string $kind `post` or `term`.
	 * @return int
	 */
	private static function object_id( string $arg, string $kind ): int {
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $arg ) ) {
			WP_CLI::error( ObjectRef::TERM === $kind ? 'Name the term by its ID, for example 7.' : 'Name the post by its ID, for example 41.' );
		}

		return (int) $arg;
	}
}
