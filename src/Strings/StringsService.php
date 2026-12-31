<?php
/**
 * Reading and translating the texts of the theme and plugins.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;
use SiteChorus\Support\SuccessNextStep;

/**
 * The one service the Strings screen, the API, WP-CLI and translation runs
 * call for the string catalogue: listing texts per edition with their
 * language pack and own translations, translating and removing by hand,
 * applying a run's results, scans and the state of the compiled files.
 *
 * - Translations keep the HTML allowed in posts (`wp_kses_post()`) unless
 *   the person may post unfiltered HTML (the trusted command line may),
 *   as media captions do. Each must keep the original's placeholders.
 * - A person's translation wins: runs never overwrite it.
 * - After each change the compiled file of the edition and text domain is
 *   written again (runs: once at their end).
 * - The activity log records scans and how many texts a person
 *   translated, never the texts.
 *
 * @phpstan-import-type ScanState from Scanner
 */
final class StringsService {

	public const ACTION_TRANSLATE = 'translate_string';
	public const ACTION_SCAN      = 'scan_strings';

	/**
	 * Texts per page.
	 */
	public const PAGE_SIZE = 100;

	/**
	 * Most characters of a translation.
	 */
	public const MAX_LENGTH = 5000;

	/**
	 * The catalogue.
	 *
	 * @var Catalogue
	 */
	private Catalogue $catalogue;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Installed language files.
	 *
	 * @var LanguagePacks
	 */
	private LanguagePacks $packs;

	/**
	 * Compiled files.
	 *
	 * @var Compiler
	 */
	private Compiler $compiler;

	/**
	 * Parts and plural forms.
	 *
	 * @var StringParts
	 */
	private StringParts $parts;

	/**
	 * Names of the theme and plugins, by kind and slug.
	 *
	 * @var array<string,string>|null
	 */
	private ?array $names = null;

	/**
	 * Create the service.
	 *
	 * @param Catalogue|null       $catalogue Catalogue.
	 * @param EditionRegistry|null $registry  Editions.
	 * @param Policy|null          $policy    Permission policy.
	 * @param ActivityLog|null     $activity  Activity log.
	 * @param LanguagePacks|null   $packs     Installed language files.
	 */
	public function __construct( ?Catalogue $catalogue = null, ?EditionRegistry $registry = null, ?Policy $policy = null, ?ActivityLog $activity = null, ?LanguagePacks $packs = null ) {
		$this->catalogue = $catalogue ?? new Catalogue();
		$this->registry  = $registry ?? new EditionRegistry();
		$this->policy    = $policy ?? new Policy();
		$this->activity  = $activity ?? new ActivityLog();
		$this->packs     = $packs ?? new LanguagePacks();
		$this->compiler  = new Compiler( $this->catalogue, $this->registry, $this->packs );
		$this->parts     = new StringParts( $this->registry, null, $this->packs );
	}

	/**
	 * One page of texts in an edition.
	 *
	 * @param Actor                $actor   Who reads.
	 * @param array<string,string> $filters `edition`, `status`, `domain`, `search`, `context` (words in the gettext context), `shown` (`visitors` or `all`, the default).
	 * @param int                  $limit   Most texts.
	 * @param int                  $after   Last ID of the previous page.
	 * @return array{edition:string,items:list<array<string,mixed>>,next:int|null,counts:array{untranslated:int,translated:int,all:int},next_step:array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string}}|null}
	 * @throws ServiceError When the edition does not exist or a filter is wrong.
	 */
	public function list( Actor $actor, array $filters, int $limit = self::PAGE_SIZE, int $after = 0 ): array {
		$this->policy->require_read_strings( $actor );

		$edition = $this->edition( $actor, $filters['edition'] ?? '' );
		$status  = $filters['status'] ?? 'all';
		$domain  = trim( $filters['domain'] ?? '' );
		$search  = trim( $filters['search'] ?? '' );
		$context = trim( $filters['context'] ?? '' );
		$shown   = $filters['shown'] ?? 'all';

		if ( ! in_array( $shown, Catalogue::SHOWN, true ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Shown is one of visitors or all.', 'sitechorus' ),
				array( 'params' => array( 'shown' => __( 'One of visitors or all.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		$visitors = 'visitors' === $shown;

		if ( ! in_array( $status, Catalogue::STATUSES, true ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'The status is one of untranslated, translated or all.', 'sitechorus' ),
				array( 'params' => array( 'status' => __( 'One of untranslated, translated or all.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		// Files that waited for the folder, or that went missing, are written again once it can be written.
		if ( ( Compiler::is_pending() || Compiler::is_missing_files() ) && Compiler::is_writable() ) {
			$this->compiler->compile();
		}

		$packs = Scanner::pack_ids( $edition->id );
		$rows  = $this->catalogue->page( $edition->id, $status, $domain, $search, $packs, $limit + 1, $after, $visitors, $context );
		$next  = null;

		if ( count( $rows ) > $limit ) {
			$rows = array_slice( $rows, 0, $limit );
			$next = $rows[ $limit - 1 ]['string']->id;
		}

		$packed = array_flip( $packs );
		$since  = self::last_scan();
		$items  = array();

		foreach ( $rows as $row ) {
			$items[] = $this->view( $row['string'], $edition, $row['translation'], isset( $packed[ $row['string']->id ] ), $since );
		}

		return array(
			'edition'   => $edition->id,
			'items'     => $items,
			'next'      => $next,
			'counts'    => $this->catalogue->counts( $edition->id, $domain, $search, $packs, $visitors, $context ),
			'next_step' => $this->list_next_step( array() !== $items ),
		);
	}

	/**
	 * What to do when the list cannot show the theme's and plugins' texts
	 * yet: before the first scan, with nothing stored, scan first (a caller
	 * without `manage` gets the same step; the scan then answers with the
	 * permission to ask for); while a scan collects texts, wait for it.
	 * Null otherwise, also for a list its filters leave empty.
	 *
	 * @param bool $listed Whether the page lists any text.
	 * @return array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string}}|null
	 */
	private function list_next_step( bool $listed ): ?array {
		$state = Scanner::state();

		if ( Scanner::is_busy( $state ) ) {
			return SuccessNextStep::of(
				__( 'A scan is still collecting texts, so this list may be incomplete. Wait until GET /strings/scan says it is done.', 'sitechorus' ),
				null,
				null,
				'GET',
				'/strings/scan'
			);
		}

		// A finished scan that found nothing, or texts stored without a scan (an import), need no scan first.
		if ( Scanner::DONE === $state['status'] || $listed || $this->catalogue->count() > 0 ) {
			return null;
		}

		return SuccessNextStep::of(
			__( 'No texts are collected yet. Scan the theme and plugins first. The scan runs in the background, and GET /strings/scan says when it is done.', 'sitechorus' ),
			'sitechorus strings scan',
			'wp sitechorus strings scan',
			'POST',
			'/strings/scan'
		);
	}

	/**
	 * Translate a text into an edition by hand, or remove its translation
	 * with an empty text.
	 *
	 * @param Actor               $actor   Who translates.
	 * @param int                 $id      Catalogue ID.
	 * @param string              $edition Edition ID.
	 * @param array<string,mixed> $body    `{ text }` or `{ plural: [...] }`.
	 * @param bool                $dry_run Only report.
	 * @return array<string,mixed> `{ action, dry_run, changed, string, files, summary }`: `summary` says what would happen on a dry run, and on the real call what happened and whether visitors see it.
	 * @throws ServiceError When the text or edition does not exist, or the translation is not valid.
	 */
	public function set( Actor $actor, int $id, string $edition, array $body, bool $dry_run = false ): array {
		$this->policy->require_translate_strings( $actor );

		$entry  = $this->string( $id );
		$target = $this->edition( $actor, $edition );
		$forms  = $this->forms_from_body( $entry, $target, $body );
		$change = $this->change( $actor, $entry, $target, $forms, StringTranslation::BY_PERSON, $dry_run );

		if ( ! $dry_run && $change['changed'] ) {
			$this->compiler->compile( array( self::pair( $target->id, $entry->domain ) ) );
			$this->record_edits( $actor, $target, 1 );
		}

		$translation = $dry_run ? $change['after'] : $this->catalogue->translation( $entry, $target->id );
		$report      = array(
			'action'  => self::ACTION_TRANSLATE,
			'dry_run' => $dry_run,
			'changed' => $change['changed'],
			'string'  => $this->view( $entry, $target, $translation, $this->in_pack( $entry, $target ) ),
			'files'   => $this->files(),
		);

		$report['summary'] = $dry_run
			? array( $this->summary( $entry, $target, $change ) )
			: $this->done_summary( $entry, $target, $change, $report['files'] );

		return $report;
	}

	/**
	 * Translate several texts of one edition by hand, as the screen's one
	 * Save does: each valid text is saved, each refused one reported, and
	 * the files are written once.
	 *
	 * @param Actor            $actor   Who translates.
	 * @param string           $edition Edition ID.
	 * @param array<int,mixed> $values  By catalogue ID: a text, or a list of plural forms.
	 * @return array{changed:int,errors:array<int,ServiceError>}
	 * @throws ServiceError When the edition does not exist or the actor may not translate.
	 */
	public function set_many( Actor $actor, string $edition, array $values ): array {
		$this->policy->require_translate_strings( $actor );

		$target  = $this->edition( $actor, $edition );
		$strings = $this->catalogue->find_many( array_map( 'intval', array_keys( $values ) ) );
		$changed = 0;
		$errors  = array();
		$pairs   = array();

		foreach ( $values as $id => $value ) {
			$entry = $strings[ (int) $id ] ?? null;

			if ( null === $entry ) {
				continue;
			}

			try {
				$forms  = $this->forms_from_body( $entry, $target, is_array( $value ) ? array( 'plural' => array_values( $value ) ) : array( 'text' => $value ) );
				$change = $this->change( $actor, $entry, $target, $forms, StringTranslation::BY_PERSON, false );

				if ( $change['changed'] ) {
					++$changed;
					$pairs[ $entry->domain ] = self::pair( $target->id, $entry->domain );
				}
			} catch ( ServiceError $error ) {
				$errors[ $entry->id ] = $error;
			}
		}

		if ( $changed > 0 ) {
			$this->compiler->compile( array_values( $pairs ) );
			$this->record_edits( $actor, $target, $changed );
		}

		return array(
			'changed' => $changed,
			'errors'  => $errors,
		);
	}

	/**
	 * Apply a run's translation of a text. A translation a person wrote is
	 * kept. The file is written when the run ends.
	 *
	 * @param Actor           $actor   Who started the run.
	 * @param CatalogueString $entry  Text.
	 * @param string          $edition Edition ID.
	 * @param array           $forms   The translation, or its plural forms.
	 * @phpstan-param list<string> $forms
	 * @return bool Whether it was applied (false: a person's translation was kept).
	 * @throws ServiceError When the translation loses a placeholder, or the actor may not translate.
	 */
	public function apply_run( Actor $actor, CatalogueString $entry, string $edition, array $forms ): bool {
		$this->policy->require_translate_strings( $actor );

		$current = $this->catalogue->translation( $entry, $edition );

		if ( null !== $current && $current->by_person() ) {
			return false;
		}

		$this->change( $actor, $entry, $this->registry->get( $edition ), $forms, StringTranslation::BY_RUN, false );

		return true;
	}

	/**
	 * Store an imported translation of a text (origin `import`), as the
	 * Polylang importer does. A translation a person wrote is kept; the
	 * placeholders and the cleaning are checked like a person's edit. The
	 * files are written once the import has stored every text.
	 *
	 * @param Actor           $actor   Who imports.
	 * @param CatalogueString $entry   Text.
	 * @param string          $edition Edition ID.
	 * @param string          $text    The translation.
	 * @return string `imported`, `unchanged` or `kept` (a person's translation stays).
	 * @throws ServiceError When the translation loses a placeholder or is too long.
	 */
	public function apply_import( Actor $actor, CatalogueString $entry, string $edition, string $text ): string {
		$current = $this->catalogue->translation( $entry, $edition );

		if ( null !== $current && $current->by_person() ) {
			return array( $text ) === $current->forms ? 'unchanged' : 'kept';
		}

		$change = $this->change( $actor, $entry, $this->registry->get( $edition ), array( $text ), StringTranslation::BY_IMPORT, false );

		return $change['changed'] ? 'imported' : 'unchanged';
	}

	/**
	 * Write the compiled files of the texts a run translated.
	 *
	 * @param array $ids      Catalogue IDs.
	 * @phpstan-param list<int> $ids
	 * @param array $editions Edition IDs.
	 * @phpstan-param list<string> $editions
	 */
	public function compile_for( array $ids, array $editions ): void {
		$pairs = array();

		foreach ( $this->catalogue->find_many( $ids ) as $entry ) {
			foreach ( $editions as $edition ) {
				$pairs[ $edition . '|' . $entry->domain ] = self::pair( $edition, $entry->domain );
			}
		}

		if ( array() !== $pairs ) {
			$this->compiler->compile( array_values( $pairs ) );
		}
	}

	/**
	 * Start a scan of the active theme and plugins in the background.
	 *
	 * @param Actor $actor   Who scans.
	 * @param bool  $dry_run Only report.
	 * @return array<string,mixed> `{ action, dry_run, changed, scan }`, with `summary` for a dry run.
	 */
	public function scan( Actor $actor, bool $dry_run = false ): array {
		$this->policy->require_scan_strings( $actor );

		$before = Scanner::state();
		$busy   = Scanner::is_busy( $before );
		$state  = $dry_run ? $before : ( new Scanner( $this->catalogue, $this->registry, $this->packs ) )->start( $actor );
		$report = array(
			'action'  => self::ACTION_SCAN,
			'dry_run' => $dry_run,
			'changed' => ! $busy,
			'scan'    => self::scan_view( $state ),
		);

		if ( $dry_run ) {
			$report['summary'] = array(
				$busy
					? __( 'A scan is already running; it would keep going.', 'sitechorus' )
					: __( 'Read the texts of the active theme and plugins, and the texts the site added, in the background.', 'sitechorus' ),
			);
		}

		return $report;
	}

	/**
	 * Run a whole scan now, as WP-CLI does.
	 *
	 * @param Actor $actor Who scans.
	 * @return array<string,mixed> The scan as `scan_state()` shows it.
	 */
	public function scan_now( Actor $actor ): array {
		$this->policy->require_scan_strings( $actor );

		return self::scan_view( ( new Scanner( $this->catalogue, $this->registry, $this->packs ) )->run( $actor ) );
	}

	/**
	 * The last or running scan.
	 *
	 * @param Actor $actor Who reads.
	 * @return array<string,mixed>
	 */
	public function scan_state( Actor $actor ): array {
		$this->policy->require_read_strings( $actor );

		return self::scan_view( Scanner::state() );
	}

	/**
	 * Where texts come from, for the "From" filter: the theme and plugins
	 * by name, then "Texts you added", each with its text domains.
	 *
	 * @param Actor $actor Who reads.
	 * @return list<array{kind:string,slug:string,name:string,domains:list<string>,count:int}>
	 */
	public function sources( Actor $actor ): array {
		$this->policy->require_read_strings( $actor );

		$sources = array();

		foreach ( $this->catalogue->sources() as $row ) {
			$key = $row['source_kind'] . ':' . $row['source_slug'];

			$sources[ $key ] ??= array(
				'kind'    => $row['source_kind'],
				'slug'    => $row['source_slug'],
				'name'    => $this->source_name( $row['source_kind'], $row['source_slug'] ),
				'domains' => array(),
				'count'   => 0,
			);

			$sources[ $key ]['domains'][] = $row['domain'];
			$sources[ $key ]['count']    += $row['count'];
		}

		$order = array_flip( CatalogueString::SOURCE_KINDS );
		$list  = array_values( $sources );
		usort( $list, static fn ( array $a, array $b ): int => array( $order[ $a['kind'] ] ?? 9, $a['name'] ) <=> array( $order[ $b['kind'] ] ?? 9, $b['name'] ) );

		return $list;
	}

	/**
	 * Whether the compiled files can be written, and what to do when not.
	 * The folder named is the one people and hosts make writable,
	 * `wp-content/languages/sitechorus`, never the site's own folder in it,
	 * so the table prefix is never shown.
	 *
	 * @return array{writable:bool,pending:bool,directory:string,next_step:string|null}
	 */
	public function files(): array {
		$writable  = Compiler::is_writable();
		$directory = wp_normalize_path( Compiler::base_directory() );
		$root      = wp_normalize_path( ABSPATH );
		$directory = str_starts_with( $directory, $root ) ? substr( $directory, strlen( $root ) ) : $directory;

		return array(
			'writable'  => $writable,
			'pending'   => Compiler::is_pending(),
			'directory' => $directory,
			'next_step' => $writable ? null : sprintf(
				/* translators: %s: Folder, such as "wp-content/languages/sitechorus". */
				__( 'Let the web server write to the folder %s. Your translations are saved and show on the site as soon as it can.', 'sitechorus' ),
				$directory
			),
		);
	}

	/**
	 * A scan as the API and the screen show it.
	 *
	 * @param array $state State.
	 * @phpstan-param ScanState $state
	 * @return array<string,mixed>
	 */
	public static function scan_view( array $state ): array {
		$running = in_array( $state['status'], array( Scanner::QUEUED, Scanner::RUNNING ), true );

		return array(
			'status'      => $state['status'],
			'sentence'    => match ( true ) {
				$running => Scanner::progress_sentence( $state ),
				Scanner::DONE === $state['status'] => Scanner::result_sentence( $state ),
				default => __( 'No texts yet. Scan your theme and plugins to collect the texts they show.', 'sitechorus' ),
			},
			'progress'    => array(
				'done'  => min( $state['next'], count( $state['sources'] ) ),
				'total' => count( $state['sources'] ),
			),
			'found'       => $state['found'],
			'from_packs'  => $state['from_packs'],
			'started_at'  => self::time( $state['started_at'] ),
			'finished_at' => self::time( $state['finished_at'] ),
		);
	}

	/**
	 * The texts' forms from a request body.
	 *
	 * @param CatalogueString     $entry Text.
	 * @param Edition             $target Edition.
	 * @param array<string,mixed> $body   Body.
	 * @return list<string> Empty to remove the translation.
	 * @throws ServiceError When the body does not fit the text.
	 */
	private function forms_from_body( CatalogueString $entry, Edition $target, array $body ): array {
		$unknown = array_diff( array_keys( $body ), array( 'text', 'plural', 'dry_run' ) );

		if ( array() !== $unknown ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				/* translators: %s: Field name. */
				sprintf( __( 'The field "%s" is not part of a translation. Send "text", or "plural" for a text with plural forms.', 'sitechorus' ), (string) reset( $unknown ) ),
				array( 'params' => array( (string) reset( $unknown ) => __( 'Leave it out.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		if ( $entry->has_plural() ) {
			$count  = $this->parts->forms_count( $entry, $target->id );
			$plural = $body['plural'] ?? null;

			if ( ! is_array( $plural ) || ! array_is_list( $plural ) || count( $plural ) !== $count || array() !== array_filter( $plural, static fn ( mixed $form ): bool => ! is_string( $form ) ) ) {
				$refusal = ServiceError::invalid(
					'sitechorus_invalid_parameter',
					/* translators: 1: Language name, 2: Number of plural forms. */
					sprintf( _n( 'This text has plural forms. Send "plural" with %2$d text for %1$s.', 'This text has plural forms. Send "plural" with %2$d texts for %1$s, one per plural form.', $count, 'sitechorus' ), $target->name, $count ),
					array(
						'params' => array( 'plural' => __( 'A list of texts, one per plural form.', 'sitechorus' ) ),
						'forms'  => $count,
					)
				);
				throw $refusal;
			}

			$forms = array_values( array_map( 'strval', $plural ) );

			return '' === trim( implode( '', $forms ) ) ? array() : $forms;
		}//end if

		$text = $body['text'] ?? null;

		if ( ! is_string( $text ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Send the translation as "text"; an empty text removes it.', 'sitechorus' ),
				array( 'params' => array( 'text' => __( 'A text.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		return '' === trim( $text ) ? array() : array( $text );
	}

	/**
	 * Save or remove a translation when it differs.
	 *
	 * @param Actor           $actor   Who writes it.
	 * @param CatalogueString $entry  Text.
	 * @param Edition         $target  Edition.
	 * @param array           $forms   Forms; empty removes.
	 * @phpstan-param list<string> $forms
	 * @param string          $origin  `person` or `run`.
	 * @param bool            $dry_run Only report.
	 * @return array{changed:bool,removed:bool,before:StringTranslation|null,after:StringTranslation|null}
	 * @throws ServiceError When a form is too long or loses a placeholder.
	 */
	private function change( Actor $actor, CatalogueString $entry, Edition $target, array $forms, string $origin, bool $dry_run ): array {
		$before = $this->catalogue->translation( $entry, $target->id );

		if ( array() === $forms ) {
			if ( ! $dry_run && null !== $before ) {
				$this->catalogue->remove( $entry->id, $target->id );
			}

			return array(
				'changed' => null !== $before,
				'removed' => true,
				'before'  => $before,
				'after'   => null,
			);
		}

		$forms = $this->clean( $actor, $forms );

		foreach ( $forms as $index => $form ) {
			if ( mb_strlen( $form ) > self::MAX_LENGTH ) {
				$refusal = ServiceError::invalid(
					'sitechorus_text_too_long',
					/* translators: %d: Most characters. */
					sprintf( __( 'A translation can have at most %d characters.', 'sitechorus' ), self::MAX_LENGTH ),
					array(
						'string'     => $entry->id,
						'form'       => $index,
						'max_length' => self::MAX_LENGTH,
					)
				);
				throw $refusal;
			}
		}

		PrintfPlaceholders::check( $entry, $forms );

		$after   = new StringTranslation( $entry->id, $target->id, $forms, $entry->has_plural(), $origin, $actor->user_id, gmdate( 'Y-m-d H:i:s' ) );
		$changed = null === $before || $before->forms !== $forms || $before->origin !== $origin;

		if ( ! $dry_run && $changed ) {
			$this->catalogue->save( $after );
		}

		return array(
			'changed' => $changed,
			'removed' => false,
			'before'  => $before,
			'after'   => $after,
		);
	}

	/**
	 * Clean a translation: the HTML allowed in posts, unless the actor may
	 * post unfiltered HTML.
	 *
	 * @param Actor $actor Who writes it.
	 * @param array $forms Forms.
	 * @phpstan-param list<string> $forms
	 * @return list<string>
	 */
	private function clean( Actor $actor, array $forms ): array {
		if ( $actor->can( 'unfiltered_html' ) ) {
			return $forms;
		}

		return array_map( static fn ( string $form ): string => wp_kses_post( $form ), $forms );
	}

	/**
	 * A text as the API and the screen list it.
	 *
	 * @param CatalogueString        $entry      Text.
	 * @param Edition                $edition     Edition.
	 * @param StringTranslation|null $translation Its translation there.
	 * @param bool                   $in_pack     Whether a language pack translates it there.
	 * @param string|null            $since       Start of the last finished scan, empty for none; null to read it.
	 * @return array<string,mixed>
	 */
	public function view( CatalogueString $entry, Edition $edition, ?StringTranslation $translation, bool $in_pack, ?string $since = null ): array {
		$pack  = $in_pack ? $this->packs->translation( $entry, $this->locale( $edition ) ) : null;
		$since = $since ?? self::last_scan();

		return array(
			'id'                => $entry->id,
			'domain'            => $entry->domain,
			'context'           => '' === $entry->context ? null : $entry->context,
			'text'              => $entry->original,
			'plural'            => $entry->plural,
			'source'            => array(
				'kind' => $entry->source_kind,
				'slug' => $entry->source_slug,
				'name' => $this->source_name( $entry->source_kind, $entry->source_slug ),
			),
			'placeholders'      => PrintfPlaceholders::of( $entry ),
			'forms'             => $this->parts->forms_count( $entry, $edition->id ),
			'seen'              => '' === $since || $entry->last_seen >= $since,
			'shown_to_visitors' => $entry->shown_to_visitors,
			'edition'           => $edition->id,
			'status'            => null !== $translation || null !== $pack ? 'translated' : 'untranslated',
			'translated_by'     => null !== $translation ? $translation->origin : ( null === $pack ? null : 'language_pack' ),
			'language_pack'     => null === $pack ? null : self::forms_view( $entry, $pack ),
			'translation'       => null === $translation ? null : self::forms_view( $entry, $translation->forms ) + array(
				'origin'     => $translation->origin,
				'updated_by' => $translation->updated_by > 0 ? $translation->updated_by : null,
				'updated_at' => self::time( $translation->updated_at ),
			),
		);
	}

	/**
	 * Forms as `{ text }` or `{ plural: [...] }`.
	 *
	 * @param CatalogueString $entry Text.
	 * @param array           $forms  Forms.
	 * @phpstan-param list<string> $forms
	 * @return array<string,mixed>
	 */
	private static function forms_view( CatalogueString $entry, array $forms ): array {
		return $entry->has_plural() ? array( 'plural' => array_values( $forms ) ) : array( 'text' => $forms[0] ?? '' );
	}

	/**
	 * A text that must exist.
	 *
	 * @param int $id Catalogue ID.
	 * @return CatalogueString
	 * @throws ServiceError `sitechorus_string_not_found`.
	 */
	public function string( int $id ): CatalogueString {
		$entry = $this->catalogue->find( $id );

		if ( null === $entry ) {
			$refusal = ServiceError::not_found(
				'sitechorus_string_not_found',
				/* translators: %d: Text ID. */
				sprintf( __( 'There is no text with the ID %d. Scan the theme and plugins, then list the texts.', 'sitechorus' ), $id ),
				array( 'string' => $id )
			);
			throw $refusal;
		}

		return $entry;
	}

	/**
	 * The edition to list or translate: the one named, else the first that
	 * is not the main one.
	 *
	 * @param Actor  $actor Who asks.
	 * @param string $id    Edition ID, empty for the default.
	 * @return Edition
	 * @throws ServiceError `sitechorus_edition_not_found`.
	 */
	public function edition( Actor $actor, string $id ): Edition {
		$document = $this->registry->document();

		if ( '' === $id ) {
			foreach ( $document->all() as $edition ) {
				if ( ! $document->is_main( $edition->id ) ) {
					return $edition;
				}
			}

			return $document->main();
		}

		$edition = $document->find( $id );

		if ( null === $edition || ( ! $edition->is_live() && ! $document->is_main( $id ) && ! $this->policy->can_see_hidden_editions( $actor ) ) ) {
			$refusal = ServiceError::not_found(
				'sitechorus_edition_not_found',
				/* translators: %s: Language ID the request named. */
				sprintf( __( 'There is no language with the ID "%s".', 'sitechorus' ), $id ),
				array( 'edition' => $id )
			);
			throw $refusal;
		}

		return $edition;
	}

	/**
	 * Whether a language pack translates a text in an edition, from the last scan.
	 *
	 * @param CatalogueString $entry  Text.
	 * @param Edition         $edition Edition.
	 * @return bool
	 */
	private function in_pack( CatalogueString $entry, Edition $edition ): bool {
		return in_array( $entry->id, Scanner::pack_ids( $edition->id ), true );
	}

	/**
	 * The dry run's sentence.
	 *
	 * @param CatalogueString                                                                             $entry Text.
	 * @param Edition                                                                                     $target Edition.
	 * @param array{changed:bool,removed:bool,before:StringTranslation|null,after:StringTranslation|null} $change Change.
	 * @return string
	 */
	private function summary( CatalogueString $entry, Edition $target, array $change ): string {
		if ( ! $change['changed'] ) {
			return __( 'Nothing would change.', 'sitechorus' );
		}

		$text = wp_html_excerpt( $entry->original, 60, '…' );

		if ( $change['removed'] ) {
			/* translators: 1: Language name, 2: Original text. */
			return sprintf( __( 'Remove the %1$s translation of "%2$s"; the language pack\'s or the original shows instead.', 'sitechorus' ), $target->name, $text );
		}

		/* translators: 1: Original text, 2: Language name. */
		return sprintf( __( 'Translate "%1$s" into %2$s.', 'sitechorus' ), $text, $target->name );
	}

	/**
	 * The real call's sentences: what happened and, after a saved text,
	 * whether visitors see it, by the first reason that applies.
	 *
	 * @param CatalogueString                                                                             $entry  Text.
	 * @param Edition                                                                                     $target Edition.
	 * @param array{changed:bool,removed:bool,before:StringTranslation|null,after:StringTranslation|null} $change Change.
	 * @param array{writable:bool,pending:bool,directory:string,next_step:string|null}                    $files  The language files, as `files()` reports them after the change.
	 * @return list<string>
	 */
	private function done_summary( CatalogueString $entry, Edition $target, array $change, array $files ): array {
		if ( ! $change['changed'] ) {
			return array( __( 'Nothing changed.', 'sitechorus' ) );
		}

		$text = wp_html_excerpt( $entry->original, 60, '…' );

		if ( $change['removed'] || null === $change['after'] ) {
			return array(
				/* translators: 1: Language name, 2: Original text. */
				sprintf( __( 'Removed the %1$s translation of "%2$s". The language pack\'s text or the original shows instead.', 'sitechorus' ), $target->name, $text ),
			);
		}

		/* translators: 1: The saved translation, 2: Language name, 3: Original text. */
		$saved = sprintf( __( 'Saved "%1$s" as the %2$s text of "%3$s".', 'sitechorus' ), wp_html_excerpt( $change['after']->text(), 60, '…' ), $target->name, $text );

		if ( ! $entry->shown_to_visitors ) {
			$visitors = __( 'Visitors do not see this text; it shows only in the admin.', 'sitechorus' );
		} elseif ( $files['pending'] || ! $files['writable'] ) {
			// The translation waits for a folder SiteChorus may write to; `files.next_step` says what to do.
			$visitors = __( 'Visitors do not see it yet, because SiteChorus cannot write its language files.', 'sitechorus' );
		} elseif ( ! $target->is_live() ) {
			/* translators: %s: Language name. */
			$visitors = sprintf( __( '%1$s is hidden, so visitors see it once %1$s goes live.', 'sitechorus' ), $target->name );
		} else {
			/* translators: %s: Language name. */
			$visitors = sprintf( __( 'Visitors of %s see it wherever the theme or plugin shows this text.', 'sitechorus' ), $target->name );
		}

		return array( $saved, $visitors );
	}

	/**
	 * Record how many texts a person translated.
	 *
	 * @param Actor   $actor  Who.
	 * @param Edition $target Edition.
	 * @param int     $count  Texts changed.
	 */
	private function record_edits( Actor $actor, Edition $target, int $count ): void {
		$this->activity->record(
			$actor,
			'strings_translated',
			/* translators: 1: Number of texts, 2: Language name. */
			sprintf( _n( 'Translated %1$s theme or plugin text into %2$s.', 'Translated %1$s theme or plugin texts into %2$s.', $count, 'sitechorus' ), number_format_i18n( $count ), $target->name ),
			null,
			$target->id,
			'',
			array( 'texts' => $count )
		);
	}

	/**
	 * The name of a source for people.
	 *
	 * @param string $kind Source kind.
	 * @param string $slug Source slug.
	 * @return string
	 */
	public function source_name( string $kind, string $slug ): string {
		if ( CatalogueString::FROM_SITE === $kind ) {
			return __( 'Texts you added', 'sitechorus' );
		}

		if ( null === $this->names ) {
			$this->names = array();

			foreach ( StringSource::active() as $source ) {
				$this->names[ $source->kind . ':' . $source->slug ] = $source->name;
			}
		}

		return $this->names[ $kind . ':' . $slug ] ?? $slug;
	}

	/**
	 * The locale of an edition's pages.
	 *
	 * @param Edition $edition Edition.
	 * @return string
	 */
	private function locale( Edition $edition ): string {
		return '' === $edition->locale ? get_locale() : $edition->locale;
	}

	/**
	 * An edition and text domain.
	 *
	 * @param string $edition Edition ID.
	 * @param string $domain  Text domain.
	 * @return array{edition:string,domain:string}
	 */
	private static function pair( string $edition, string $domain ): array {
		return array(
			'edition' => $edition,
			'domain'  => $domain,
		);
	}

	/**
	 * The start of the last finished scan, empty when none finished: texts
	 * it did not find are "not seen".
	 *
	 * @return string
	 */
	private static function last_scan(): string {
		$scan = Scanner::state();

		return Scanner::DONE === $scan['status'] ? $scan['started_at'] : '';
	}

	/**
	 * A stored time in ISO 8601.
	 *
	 * @param string $time Time (UTC, MySQL format).
	 * @return string|null
	 */
	private static function time( string $time ): ?string {
		return '' === $time || str_starts_with( $time, '0000' ) ? null : str_replace( ' ', 'T', $time ) . 'Z';
	}
}
