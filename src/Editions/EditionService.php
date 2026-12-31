<?php
/**
 * Changes the site's editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editions;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ContentObject;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\Equivalents;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\HideFacts;
use SiteChorus\Content\Index;
use SiteChorus\Content\LaunchFacts;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\Member;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\SitePartMoves;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Jobs\AutoTranslations;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Markets\Countries;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Options\SiteTexts;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Security\Policy;
use SiteChorus\Seo\IndexNow;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Sources\Registry;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\GithuberMarkdown;
use WP_Post;

/**
 * Create, update, launch, hide, reorder and delete editions. Every operation
 * checks the permission policy and the edition rules, supports a dry run
 * that reports what would happen without changing anything, and records
 * an activity entry when it changes something.
 *
 * Every edition an answer carries has `auto_translate_new` as an object
 * (`auto_translate_view()`), whatever is stored, so `on` is always a
 * boolean and `sentence` says it in words.
 *
 * @phpstan-import-type AutoTranslateNew from Edition
 * @phpstan-type AutoTranslateView array{on:bool,source:string|null,by:array{id:int,name:string|null}|null,since:string|null,sentence:string|null}
 */
final class EditionService {

	/**
	 * Document storage.
	 *
	 * @var EditionsStore
	 */
	private EditionsStore $store;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Edition taxonomies.
	 *
	 * @var EditionTerms
	 */
	private EditionTerms $terms;

	/**
	 * Member loader.
	 *
	 * @var Members
	 */
	private Members $members;

	/**
	 * Groups.
	 *
	 * @var TranslationGroups
	 */
	private TranslationGroups $groups;

	/**
	 * Edition assignment.
	 *
	 * @var EditionAssignments
	 */
	private EditionAssignments $assignments;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Create the service.
	 *
	 * @param EditionsStore|null     $store    Document storage.
	 * @param ActivityLog|null       $activity Activity log.
	 * @param Policy|null            $policy   Permission policy.
	 * @param EditionTerms|null      $terms    Edition taxonomies.
	 * @param TranslationGroups|null $groups   Groups.
	 */
	public function __construct( ?EditionsStore $store = null, ?ActivityLog $activity = null, ?Policy $policy = null, ?EditionTerms $terms = null, ?TranslationGroups $groups = null ) {
		$this->store       = $store ?? new EditionsStore();
		$this->registry    = new EditionRegistry( $this->store );
		$this->activity    = $activity ?? new ActivityLog();
		$this->policy      = $policy ?? new Policy();
		$this->terms       = $terms ?? new EditionTerms();
		$this->members     = new Members( null, $this->terms, $this->registry );
		$index             = new Index( null, $this->terms, null, $this->policy, $this->activity );
		$this->assignments = new EditionAssignments( $this->registry, $this->members, $this->terms, null, $index, $this->activity, $this->policy );
		$this->groups      = $groups ?? new TranslationGroups( $this->registry, $this->members, $this->assignments, $index, $this->activity, $this->policy );
	}

	/**
	 * Every edition, including hidden ones.
	 *
	 * @param Actor $actor Actor.
	 * @return array{main_edition:string,editions:list<array<string,mixed>>}
	 */
	public function list( Actor $actor ): array {
		$this->policy->require_list_editions( $actor );

		$document         = $this->registry->document();
		$data             = $document->to_array();
		$data['editions'] = array_map(
			static fn ( Edition $edition ): array => self::answer( $document, $edition ),
			$document->all()
		);

		return $data;
	}

	/**
	 * One edition.
	 *
	 * @param Actor  $actor Actor.
	 * @param string $id    Edition ID.
	 * @return array<string,mixed>
	 */
	public function get( Actor $actor, string $id ): array {
		$this->policy->require_list_editions( $actor );

		return $this->edition_data( $this->registry->document(), $this->registry->get( $id ) );
	}

	/**
	 * Add an edition. New editions start hidden. A new language has made no
	 * decisions yet, so the "left untranslated" marks with its ID are what a
	 * deleted language of the same ID left, and they go before it is saved
	 * (`LeftUntranslated::forget_edition()`); if that stops halfway, the
	 * language is not saved and adding it again goes on where it stopped.
	 *
	 * @param Actor               $actor   Actor.
	 * @param array<string,mixed> $input   Fields; `main` is refused.
	 * @param bool                $dry_run Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,edition:array<string,mixed>}
	 */
	public function create( Actor $actor, array $input, bool $dry_run = false ): array {
		$this->policy->require_manage_editions( $actor );
		$document = $this->registry->document();

		$this->refuse_main_change( $input, false );

		if ( isset( $input['state'] ) && Edition::STATE_HIDDEN !== $input['state'] ) {
			$refusal = ServiceError::refused( 'sitechorus_new_edition_hidden', __( 'New languages start hidden. Add the language first, then make it live when it is ready.', 'sitechorus' ) );
			throw $refusal;
		}

		if ( ! array_key_exists( 'order', $input ) ) {
			$input['order'] = $document->max_order() + 1;
		}

		$edition = EditionValidator::edition_from_input( $input );

		self::check_market_policy( $document, $edition, $input );

		if ( $document->has( $edition->id ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_edition_exists',
				/* translators: %s: Language ID. */
				sprintf( __( 'A language with the ID "%s" already exists.', 'sitechorus' ), $edition->id ),
				array( 'edition' => $edition->id )
			);
			throw $refusal;
		}

		$after = self::without_reused_addresses( $document->with( $edition ) );
		EditionValidator::check_document( $after );

		if ( ! $dry_run ) {
			LeftUntranslated::forget_edition( $edition->id );
			$this->terms->ensure( $edition );
			$this->store->save( $after );
			self::reopen_translate_step();
			$this->activity->record(
				$actor,
				'edition_created',
				/* translators: 1: Language name, 2: Language ID. */
				sprintf( __( 'Added the language %1$s (%2$s). It is hidden until you make it live.', 'sitechorus' ), $edition->name, $edition->id ),
				null,
				$edition->id,
				'',
				array( 'edition' => $edition->to_array() )
			);
		}

		return array(
			'action'  => 'create',
			'dry_run' => $dry_run,
			'changed' => true,
			'edition' => $this->edition_data( $after, $edition ),
		);
	}

	/**
	 * Change fields of an edition. The ID never changes, and the main edition
	 * stays the main edition.
	 *
	 * `auto_translate_new` turns the automatic translation of new pages and
	 * posts on with a source ID, or off with null (`with_auto_translate_new()`).
	 * Only this method changes it; every other change keeps it, with who
	 * turned it on and since when. Turning it off or choosing another source
	 * drops what the language had waiting, and any change of it clears what
	 * "Needs attention" said about the language's automatic translation.
	 *
	 * A saved change of `market` that gives the language other lines offers
	 * to translate its pages again (`offer_after_market_change()`); a dry run
	 * records nothing.
	 *
	 * @param Actor               $actor   Actor.
	 * @param string              $id      Edition ID.
	 * @param array<string,mixed> $changes Fields to change.
	 * @param bool                $dry_run Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,fields:list<string>,edition:array<string,mixed>,before:array<string,mixed>}
	 */
	public function update( Actor $actor, string $id, array $changes, bool $dry_run = false ): array {
		$this->policy->require_manage_editions( $actor );
		$document = $this->registry->document();
		$before   = $document->get( $id );

		$this->refuse_main_change( $changes, $document->is_main( $id ) );

		// Not a field the validator takes: it has its own checks, after the other fields.
		$auto_sent = array_key_exists( 'auto_translate_new', $changes );
		$auto      = $changes['auto_translate_new'] ?? null;
		unset( $changes['auto_translate_new'] );

		$after_edition = EditionValidator::edition_from_input( $changes, $before );

		// A language stored with an odd combination keeps saving its other fields.
		if ( array_key_exists( 'content_policy', $changes ) || array_key_exists( 'market', $changes ) ) {
			self::check_market_policy( $document, $after_edition, $changes );
		}

		if ( $auto_sent ) {
			$after_edition = $after_edition->with( array( 'auto_translate_new' => $this->with_auto_translate_new( $actor, $document, $before, $auto ) ) );
		}

		$report = $this->replace( $actor, $document, $before, $after_edition, 'update', $dry_run );

		if ( ! $dry_run && in_array( 'auto_translate_new', $report['fields'], true ) ) {
			( new AutoTranslations() )->setting_changed( $id, $before->auto_translate_new['source'] ?? null, $after_edition->auto_translate_new['source'] ?? null );
		}

		if ( ! $dry_run && in_array( 'market', $report['fields'], true ) ) {
			$this->offer_after_market_change( $actor, $document, $before, $after_edition );
		}

		return $report;
	}

	/**
	 * Set a language's market details as a whole (`PUT
	 * /editions/{id}/market`): `units` defaults to metric, `data` to none
	 * and `currency` to null. Answers like `update()`, with a summary, and
	 * like it offers to translate the language again when its lines change.
	 *
	 * @param Actor               $actor   Actor.
	 * @param string              $id      Edition ID.
	 * @param array<string,mixed> $market  `country`, `currency`, `units` and `data`.
	 * @param bool                $dry_run Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,fields:list<string>,edition:array<string,mixed>,before:array<string,mixed>,summary:list<string>}
	 */
	public function set_market( Actor $actor, string $id, array $market, bool $dry_run = false ): array {
		$market += array(
			'currency' => null,
			'units'    => 'metric',
			'data'     => array(),
		);

		$report  = $this->update( $actor, $id, array( 'market' => $market ), $dry_run );
		$edition = $this->registry->document()->find( $id );
		$after   = null === $edition ? null : EditionValidator::edition_from_input( array( 'market' => $market ), $edition );

		return $report + array( 'summary' => null === $after ? array() : self::market_summary( $after, $dry_run ) );
	}

	/**
	 * Remove a language's market details (`DELETE /editions/{id}/market`),
	 * refused while it shows market pages. Answers like `update()`, with a
	 * summary, and like it offers to translate the language again when its
	 * lines change.
	 *
	 * @param Actor  $actor   Actor.
	 * @param string $id      Edition ID.
	 * @param bool   $dry_run Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,fields:list<string>,edition:array<string,mixed>,before:array<string,mixed>,summary:list<string>}
	 */
	public function remove_market( Actor $actor, string $id, bool $dry_run = false ): array {
		$report = $this->update( $actor, $id, array( 'market' => null ), $dry_run );
		$name   = $this->registry->document()->get( $id )->name;

		return $report + array(
			'summary' => array(
				! $report['changed']
					/* translators: %s: Language name. */
					? sprintf( __( '%s has no market details.', 'sitechorus' ), $name )
					: ( $dry_run
						/* translators: %s: Language name. */
						? sprintf( __( 'The market details of %s would be removed.', 'sitechorus' ), $name )
						/* translators: %s: Language name. */
						: sprintf( __( 'Removed the market details of %s.', 'sitechorus' ), $name ) ),
			),
		);
	}

	/**
	 * What a language's market details are, in a sentence or two: "German
	 * (Austria) gets market details: Austria, Euro, metric units, and 2
	 * extra details." on a dry run, "German (Austria) now has market
	 * details: …" after the change, and a second sentence when the country
	 * differs from the region of the language's tag.
	 *
	 * @param Edition $edition Language with its new market details.
	 * @param bool    $dry_run Whether nothing changed yet.
	 * @return list<string>
	 */
	public static function market_summary( Edition $edition, bool $dry_run ): array {
		$market = $edition->market;

		if ( null === $market ) {
			/* translators: %s: Language name. */
			return array( sprintf( __( '%s has no market details.', 'sitechorus' ), $edition->name ) );
		}

		$parts = array( Countries::country_name( (string) $market['country'] ) );

		if ( null !== $market['currency'] ) {
			$parts[] = Countries::currency_name( (string) $market['currency'] );
		}

		$parts[] = 'imperial' === $market['units'] ? __( 'imperial units', 'sitechorus' ) : __( 'metric units', 'sitechorus' );
		$extra   = count( $market['data'] );

		if ( $extra > 0 ) {
			/* translators: %s: Number of extra details. */
			$parts[] = sprintf( _n( '%s extra detail', '%s extra details', $extra, 'sitechorus' ), number_format_i18n( $extra ) );
		}

		$sentences = array(
			$dry_run
				/* translators: 1: Language name, 2: Its market details, such as "Austria, Euro, metric units, and 2 extra details". */
				? sprintf( __( '%1$s gets market details: %2$s.', 'sitechorus' ), $edition->name, wp_sprintf_l( '%l', $parts ) )
				/* translators: 1: Language name, 2: Its market details, such as "Austria, Euro, metric units, and 2 extra details". */
				: sprintf( __( '%1$s now has market details: %2$s.', 'sitechorus' ), $edition->name, wp_sprintf_l( '%l', $parts ) ),
		);
		$region    = Countries::region_of( $edition->language );

		if ( null !== $region && $region !== $market['country'] ) {
			/* translators: 1: Country name, 2: Region of the language tag, as a country name. */
			$sentences[] = sprintf( __( 'The country, %1$s, differs from the language\'s region, %2$s.', 'sitechorus' ), Countries::country_name( (string) $market['country'] ), Countries::country_name( $region ) );
		}

		return $sentences;
	}

	/**
	 * After a saved change of a language's market details, offer to
	 * translate its pages again when its lines changed: the lines of its
	 * stored note (`TranslationNotes::lines()`) with the language before and
	 * after, which differ when the default readers (its market's country)
	 * or the market's units changed. Recorded through the entry point a
	 * change of the notes uses (`TranslateAgainOffers::record_changes()`,
	 * only for a language with translations with a baseline), with the
	 * cause `market`, so `GET /status` and the Overview show
	 * `notes_changed` and its sentence names the market details. The offer is for every
	 * translation of the language, whatever its original's language. A
	 * change of only the currency or the extra details changes no line and
	 * records nothing. As for a change of the notes, the main language is
	 * offered only when pages were translated into it. Nothing starts a run
	 * or contacts a source.
	 *
	 * @param Actor            $actor    Who changed the market details.
	 * @param EditionsDocument $document Editions before the change.
	 * @param Edition          $before   The language before.
	 * @param Edition          $after    The language after.
	 */
	private function offer_after_market_change( Actor $actor, EditionsDocument $document, Edition $before, Edition $after ): void {
		$note = ( new SettingsStore() )->get()->translation_note( $before->id );

		if ( TranslationNotes::lines( $note, $before ) !== TranslationNotes::lines( $note, $after ) ) {
			( new TranslateAgainOffers( $this->policy, $this->activity, $this->registry ) )->record_changes( $actor, array( $before->id => null ), array( $before->id => array( TranslateAgainOffers::CAUSE_MARKET ) ) );
		}
	}

	/**
	 * The market rules of a language's content policy: the main language
	 * never shows market pages, because they come from it, and market pages
	 * need market details. Checked only when a request changes
	 * `content_policy` or `market`, so a language stored with an odd
	 * combination keeps saving its other fields.
	 *
	 * @param EditionsDocument    $document Editions.
	 * @param Edition             $edition  The language after the change.
	 * @param array<string,mixed> $changes  The request's fields.
	 * @throws ServiceError When a rule is broken.
	 */
	private static function check_market_policy( EditionsDocument $document, Edition $edition, array $changes ): void {
		if ( $document->is_main( $edition->id ) ) {
			if ( 'market_pages' === ( $changes['content_policy'] ?? null ) ) {
				$refusal = ServiceError::validation(
					array(
						array(
							'code'    => 'sitechorus_invalid_setting',
							'field'   => 'content_policy',
							'message' => __( 'The main language cannot show market pages, because they come from it.', 'sitechorus' ),
						),
					)
				);
				throw $refusal;
			}

			return;
		}

		if ( 'market_pages' !== $edition->content_policy || null !== $edition->market ) {
			return;
		}

		$removing = array_key_exists( 'market', $changes ) && null === $changes['market'] && 'market_pages' !== ( $changes['content_policy'] ?? null );
		$refusal  = ServiceError::refused(
			'sitechorus_market_required',
			$removing
				/* translators: %s: Language name. */
				? sprintf( __( '%s shows market pages, which need market details. Choose another option under "When a page is not translated" first.', 'sitechorus' ), $edition->name )
				/* translators: %s: Language name. */
				: sprintf( __( '%s has no market details, so it cannot show market pages. Add its market details first.', 'sitechorus' ), $edition->name ),
			array(
				'edition' => $edition->id,
				'field'   => $removing ? 'market' : 'content_policy',
			)
		);
		throw $refusal;
	}

	/**
	 * The automatic translation of new pages and posts after a change, in
	 * the order automatic updates of a source check theirs
	 * (`SourceService::with_auto_update()`): null turns it off and is never
	 * refused; the source the language has already keeps it as it is, with
	 * who and since; any other source must be a source that translates in
	 * runs, for a language besides the main one, turned on by a WordPress
	 * user who may start runs, who becomes the person its runs start for.
	 * The source does not have to be ready yet.
	 *
	 * @param Actor            $actor    Who changes it.
	 * @param EditionsDocument $document Editions.
	 * @param Edition          $edition  The language before the change.
	 * @param mixed            $value    A source ID, or null.
	 * @return AutoTranslateNew|null
	 * @throws ServiceError When the value is not a source ID or null, the language is the main one, the source is unknown or does not translate in runs, or the person may not turn it on.
	 */
	private function with_auto_translate_new( Actor $actor, EditionsDocument $document, Edition $edition, mixed $value ): ?array {
		if ( null !== $value && ( ! is_string( $value ) || '' === $value ) ) {
			$refusal = self::invalid_setting( __( 'Send auto_translate_new as a source ID, such as "unspar", or without a value to turn it off.', 'sitechorus' ) );
			throw $refusal;
		}

		if ( null === $value ) {
			return null;
		}

		$current = $edition->auto_translate_new;

		if ( null !== $current && $value === $current['source'] ) {
			return $current;
		}

		if ( $document->is_main( $edition->id ) ) {
			$refusal = self::invalid_setting( __( 'The main language is where new pages and posts are written, so nothing is translated into it.', 'sitechorus' ) );
			throw $refusal;
		}

		try {
			$source = ( new Registry() )->get( $value );
		} catch ( ServiceError $error ) {
			$refusal = ServiceError::not_found( $error->error_code, $error->getMessage(), $error->details + array( 'field' => 'auto_translate_new' ) );
			throw $refusal;
		}

		if ( ! AutoUpdates::offered( $source ) ) {
			$refusal = self::invalid_setting( __( 'By hand and the coding agent do not translate by themselves. Choose a source that translates in runs, such as UnSpar or WordPress AI.', 'sitechorus' ) );
			throw $refusal;
		}

		if ( $actor->user_id < 1 ) {
			$refusal = self::invalid_setting( __( 'Automatic translation runs for the person who turns it on. Turn it on as a WordPress user (in WP-CLI with --user).', 'sitechorus' ) );
			throw $refusal;
		}

		if ( ! $actor->can( Capabilities::TRANSLATE ) ) {
			$refusal = ServiceError::forbidden( 'sitechorus_forbidden', __( 'You can turn on automatic translation only if you may start translation runs yourself.', 'sitechorus' ), array( 'field' => 'auto_translate_new' ) );
			throw $refusal;
		}

		return array(
			'source' => $source->id(),
			'by'     => $actor->user_id,
			'since'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
	}

	/**
	 * A refusal of `auto_translate_new` as a validation problem of the field.
	 *
	 * @param string $message Plain sentence.
	 * @return ServiceError
	 */
	private static function invalid_setting( string $message ): ServiceError {
		return ServiceError::validation(
			array(
				array(
					'code'    => 'sitechorus_invalid_setting',
					'field'   => 'auto_translate_new',
					'message' => $message,
				),
			)
		);
	}

	/**
	 * A language's automatic translation of new pages and posts as every
	 * answer about it shows it, always an object: the source, who turned it
	 * on (with their name, null when they no longer exist) and since when,
	 * or `on: false` with no source, no one and no time. `sentence` is the
	 * one sentence of `Labels::auto_translate_new_text()`, null for the main
	 * language, where new pages and posts are written.
	 *
	 * @param EditionsDocument $document Editions.
	 * @param Edition          $edition  Language.
	 * @return AutoTranslateView
	 */
	public static function auto_translate_view( EditionsDocument $document, Edition $edition ): array {
		$auto     = $edition->auto_translate_new;
		$sentence = $document->is_main( $edition->id ) ? null : Labels::auto_translate_new_text( $edition->name, $document->main()->name, null === $auto ? null : AutoUpdates::source_name( $auto['source'] ) );

		if ( null === $auto ) {
			return array(
				'on'       => false,
				'source'   => null,
				'by'       => null,
				'since'    => null,
				'sentence' => $sentence,
			);
		}

		$user = get_userdata( $auto['by'] );

		return array(
			'on'       => true,
			'source'   => $auto['source'],
			'by'       => array(
				'id'   => $auto['by'],
				'name' => false === $user ? null : $user->display_name,
			),
			'since'    => $auto['since'],
			'sentence' => $sentence,
		);
	}

	/**
	 * Make an edition live. The dry run and the launch itself say what going
	 * live changes, as `facts` (address, counts, switcher) and their
	 * sentences as `summary`; the launch says them as done, from the counts
	 * after saving. A launch of a live language changes nothing and has no
	 * facts.
	 *
	 * @param Actor  $actor   Actor.
	 * @param string $id      Edition ID.
	 * @param bool   $dry_run Only report.
	 * @return array<string,mixed> The change report, with `facts` and `summary` when it changes something.
	 */
	public function launch( Actor $actor, string $id, bool $dry_run = false ): array {
		$this->policy->require_manage_editions( $actor );
		$document = $this->registry->document();
		$before   = $document->get( $id );
		$after    = $before->with( array( 'state' => Edition::STATE_LIVE ) );
		$report   = $this->replace( $actor, $document, $before, $after, 'launch', $dry_run );

		if ( $report['changed'] ) {
			$facts             = ( new LaunchFacts( $this->registry ) )->of( $actor, $after, ! $dry_run );
			$report['facts']   = $facts;
			$report['summary'] = $facts['sentences'];
		} elseif ( ! $dry_run ) {
			$report['summary'] = array( __( 'Nothing changed.', 'sitechorus' ) );
		}

		return $report;
	}

	/**
	 * Hide an edition. The main edition cannot be hidden. The dry run and
	 * the hide itself say what hiding does, as `facts` (the home address,
	 * the pages and posts public in it now, and the sentences of the Hide
	 * dialog) and those sentences as `summary`, when it changes something.
	 *
	 * @param Actor  $actor   Actor.
	 * @param string $id      Edition ID.
	 * @param bool   $dry_run Only report.
	 * @return array<string,mixed> The change report, with `facts` and `summary` when it changes something.
	 */
	public function hide( Actor $actor, string $id, bool $dry_run = false ): array {
		$this->policy->require_manage_editions( $actor );
		$document = $this->registry->document();
		$before   = $document->get( $id );
		$after    = $before->with( array( 'state' => Edition::STATE_HIDDEN ) );
		$report   = $this->replace( $actor, $document, $before, $after, 'hide', $dry_run );

		if ( $report['changed'] ) {
			$facts             = ( new HideFacts( new LaunchFacts( $this->registry ) ) )->of( $actor, $after, ! $dry_run );
			$report['facts']   = $facts;
			$report['summary'] = $facts['sentences'];
		} elseif ( ! $dry_run ) {
			$report['summary'] = array( __( 'Nothing changed.', 'sitechorus' ) );
		}

		return $report;
	}

	/**
	 * Put the editions in a new order.
	 *
	 * @param Actor    $actor   Actor.
	 * @param string[] $ids     Every edition ID exactly once, in the new order.
	 * @phpstan-param list<string> $ids
	 * @param bool     $dry_run Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,editions:list<string>}
	 */
	public function reorder( Actor $actor, array $ids, bool $dry_run = false ): array {
		$this->policy->require_manage_editions( $actor );
		$document = $this->registry->document();
		$current  = $document->ids();
		$sorted   = $ids;
		$known    = $current;

		sort( $sorted );
		sort( $known );

		if ( $sorted !== $known ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_order',
				__( 'List every language ID exactly once, in the new order.', 'sitechorus' ),
				array( 'editions' => $current )
			);
			throw $refusal;
		}

		$after = $document;
		foreach ( array_values( $ids ) as $position => $id ) {
			$after = $after->with( $document->get( $id )->with( array( 'order' => $position ) ) );
		}

		$changed = $ids !== $current || array_map( static fn ( Edition $e ): int => $e->order, $document->all() ) !== array_keys( $current );

		if ( ! $dry_run && $changed ) {
			$this->store->save( $after );
			$this->activity->record(
				$actor,
				'editions_reordered',
				/* translators: %s: Language names in their new order, such as "English, German and French". */
				sprintf( __( 'Changed the order of languages to %s.', 'sitechorus' ), wp_sprintf_l( '%l', array_map( static fn ( string $id ): string => $after->get( $id )->name, array_values( $ids ) ) ) ),
				null,
				'',
				'',
				array( 'editions' => $ids )
			);
		}

		return array(
			'action'   => 'reorder',
			'dry_run'  => $dry_run,
			'changed'  => $changed,
			'editions' => $after->ids(),
		);
	}

	/**
	 * Delete an edition.
	 *
	 * Refused for the main edition, for an edition another edition falls back
	 * to, and while content exists in it, unless `reassign_to` names an edition
	 * to move that content to, or `delete_content` sends posts to the trash and
	 * deletes terms. Moved objects whose group already has a member in the
	 * target edition leave their group first. A page, post or term that would
	 * share its address with another one there refuses the whole move; a site
	 * part has no address and is set aside with a free slug, so the target
	 * edition goes on showing its own (`SitePartMoves`). Trashed posts leave
	 * their group and move to the main edition, so restoring one later gives
	 * an ordinary post in the main edition.
	 *
	 * Everything else kept for the edition goes with it in the same request:
	 * its notes for translators, its texts for the language suggestion, its
	 * address words, its texts on images, its image versions, its
	 * translate-again offers, the equivalents named for it and the marks of
	 * posts and terms left untranslated in it on purpose, so a new
	 * edition with the same ID starts without them. An `x_default` that names it goes back to the main
	 * edition. The summary says what goes, from `deleted_with()`.
	 *
	 * Activity gets one entry, about the edition: the objects that leave
	 * their groups on the way write none of their own.
	 *
	 * @param Actor       $actor          Actor.
	 * @param string      $id             Edition ID.
	 * @param string|null $reassign_to    Edition to move content to.
	 * @param bool        $delete_content Trash posts and delete terms instead.
	 * @param bool        $dry_run        Only report.
	 * @return array<string,mixed>
	 */
	public function delete( Actor $actor, string $id, ?string $reassign_to = null, bool $delete_content = false, bool $dry_run = false ): array {
		$this->policy->require_manage_editions( $actor );
		$document = $this->registry->document();
		$edition  = $document->get( $id );
		$main     = $document->main();

		if ( $document->is_main( $id ) ) {
			$refusal = ServiceError::refused( 'sitechorus_main_edition_delete_refused', __( 'The main language cannot be deleted.', 'sitechorus' ), array( 'edition' => $id ) );
			throw $refusal;
		}

		$dependents = array_values(
			array_map(
				static fn ( Edition $other ): string => $other->id,
				array_filter( $document->all(), static fn ( Edition $other ): bool => $other->fallback_edition === $id )
			)
		);

		if ( array() !== $dependents ) {
			$refusal = ServiceError::refused(
				'sitechorus_edition_is_fallback',
				/* translators: 1: Language name, 2: IDs of the languages that fall back to it. */
				sprintf( __( '%1$s is the fallback of %2$s. Choose another fallback there first.', 'sitechorus' ), $edition->name, implode( ', ', $dependents ) ),
				array(
					'edition'   => $id,
					'fallbacks' => $dependents,
				)
			);
			throw $refusal;
		}

		if ( null !== $reassign_to && '' !== $reassign_to && $delete_content ) {
			$refusal = ServiceError::invalid( 'sitechorus_delete_options_conflict', __( 'Choose either to move the content to another language or to delete it, not both.', 'sitechorus' ) );
			throw $refusal;
		}

		$target = null;
		if ( null !== $reassign_to && '' !== $reassign_to ) {
			$target = $document->get( $reassign_to );

			if ( $target->id === $id ) {
				$refusal = ServiceError::invalid( 'sitechorus_reassign_to_same', __( 'Move the content to a different language than the one you delete.', 'sitechorus' ) );
				throw $refusal;
			}
		}

		$content = $this->terms->objects_in( $id );
		$posts   = array_values( array_filter( $content, static fn ( ObjectRef $ref ): bool => $ref->is_post() ) );
		$terms   = array_values( array_filter( $content, static fn ( ObjectRef $ref ): bool => ! $ref->is_post() ) );

		if ( array() !== $content && null === $target && ! $delete_content ) {
			$refusal = ServiceError::refused(
				'sitechorus_edition_has_content',
				/* translators: 1: Language name, 2: Number of posts, 3: Number of terms. */
				sprintf( __( '%1$s still has %2$d posts and %3$d terms. Move them to another language or delete them together with the language.', 'sitechorus' ), $edition->name, count( $posts ), count( $terms ) ),
				array(
					'edition' => $id,
					'posts'   => count( $posts ),
					'terms'   => count( $terms ),
				)
			);
			throw $refusal;
		}

		$this->policy->require_delete_edition( $actor, null === $target ? array() : $content, $delete_content ? $content : array() );

		if ( $delete_content && array() !== $posts ) {
			self::require_trash( $edition );
		}

		$after = $document->without( $id );
		EditionValidator::check_document( $after );
		$parts = array();

		if ( null !== $target ) {
			$moves = array();

			foreach ( $content as $ref ) {
				$item = $this->members->objects()->find( $ref );

				if ( null !== $item ) {
					$moves[] = array(
						'item'    => $item,
						'edition' => $target->id,
					);
				}
			}

			$this->assignments->refuse_collisions( $moves );
			$parts = $this->assignments->site_part_changes( $moves, true );
		}

		$report = array(
			'action'         => 'delete',
			'dry_run'        => $dry_run,
			'changed'        => true,
			'edition'        => self::answer( $document, $edition ),
			'reassign_to'    => $target?->id,
			'delete_content' => $delete_content,
			'content'        => array(
				'posts' => count( $posts ),
				'terms' => count( $terms ),
			),
			'moved'          => array(),
			'trashed'        => array(),
			'deleted_terms'  => array(),
		);

		if ( $delete_content && ! $dry_run ) {
			// Before anything else changes: a post that stays public must also stay in its language.
			ActivityLog::without_translation_lines( fn () => $this->trash_posts( $actor, $edition, $posts ) );
		}

		foreach ( $content as $ref ) {
			$item = $this->members->objects()->find( $ref );

			if ( null === $item ) {
				continue;
			}

			// The entry about the deleted language says what happened to its content, so its posts and terms leave their translations without an entry each.
			if ( null !== $target ) {
				$report['moved'][] = ActivityLog::without_translation_lines( fn (): array => $this->move( $actor, $item, $target, $parts[ $ref->key() ] ?? array(), $dry_run ) );
			} elseif ( $ref->is_post() ) {
				$report['trashed'][] = ActivityLog::without_translation_lines( fn (): array => $this->unlink_trashed( $actor, $item, $main, $dry_run ) );
			} else {
				$report['deleted_terms'][] = ActivityLog::without_translation_lines( fn (): array => $this->delete_term( $actor, $item, $dry_run ) );
			}
		}

		$report['summary'] = self::delete_summary( $edition->name, $target?->name, count( $report['moved'] ), count( $report['trashed'] ), count( $report['deleted_terms'] ), ! $dry_run, count( array_column( $report['moved'], 'new_slug' ) ) );

		$visitors = null === $target || array() === $report['moved'] ? '' : self::visitors_sentence( $target, $report['moved'], ! $dry_run );

		if ( '' !== $visitors ) {
			$report['summary'][] = $visitors;
		}

		$goes = self::deleted_with( $id );

		if ( ! $dry_run ) {
			$this->terms->remove( $id );
			$this->store->save( $after );
			( new IndexTable() )->remove_edition( $id );
			self::forget_settings( $id );
			$goes['images'] = MediaTextsService::forget_edition( $id );
			MediaVersionsService::forget_edition( $id );
			TranslateAgainOffers::forget( $id );
			MarketPages::forget_edition( $id );
			Equivalents::forget_edition( $id );
			$goes['left_untranslated'] = LeftUntranslated::forget_edition( $id );

			$this->activity->record(
				$actor,
				'edition_deleted',
				null !== $target
					? sprintf(
						/* translators: 1: Language name, 2: Its pages and posts, such as "3 pages and posts", 3: Its categories and tags, such as "2 categories and tags", 4: Name of the language they moved to. */
						__( 'Deleted the language %1$s and moved its %2$s and its %3$s to %4$s.', 'sitechorus' ),
						$edition->name,
						/* translators: %s: Number of pages and posts. */
						sprintf( _n( '%s page or post', '%s pages and posts', count( $posts ), 'sitechorus' ), number_format_i18n( count( $posts ) ) ),
						/* translators: %s: Number of categories and tags. */
						sprintf( _n( '%s category or tag', '%s categories and tags', count( $terms ), 'sitechorus' ), number_format_i18n( count( $terms ) ) ),
						$target->name
					)
					: sprintf(
						/* translators: 1: Language name, 2: Its pages and posts, such as "3 pages and posts", 3: Its categories and tags, such as "2 categories and tags". */
						__( 'Deleted the language %1$s, moved its %2$s to the trash and deleted its %3$s.', 'sitechorus' ),
						$edition->name,
						/* translators: %s: Number of pages and posts. */
						sprintf( _n( '%s page or post', '%s pages and posts', count( $posts ), 'sitechorus' ), number_format_i18n( count( $posts ) ) ),
						/* translators: %s: Number of categories and tags. */
						sprintf( _n( '%s category or tag', '%s categories and tags', count( $terms ), 'sitechorus' ), number_format_i18n( count( $terms ) ) )
					),
				null,
				$id,
				'',
				array(
					'reassign_to'    => $target?->id,
					'delete_content' => $delete_content,
					'content'        => $report['content'],
				)
			);
		}//end if

		array_push( $report['summary'], ...self::deleted_with_sentences( $goes, $main->name, ! $dry_run ) );

		return $report;
	}

	/**
	 * What deleting a language did, or for a dry run would do, in
	 * sentences: the language, then how many posts and terms moved to
	 * another language, went to the trash or were deleted, counted from the
	 * report's lists, so the real call names what really happened.
	 *
	 * @param string      $name    Name of the language deleted.
	 * @param string|null $target  Name of the language the content moves to, if any.
	 * @param int         $moved   Posts and terms moved.
	 * @param int         $trashed Posts sent to the trash.
	 * @param int         $terms   Terms deleted.
	 * @param bool        $done    Whether the language was deleted (the real call).
	 * @param int         $renamed Those moved whose slug is taken there, so they get another.
	 * @return list<string>
	 */
	private static function delete_summary( string $name, ?string $target, int $moved, int $trashed, int $terms, bool $done, int $renamed ): array {
		$lines = array(
			$done
				/* translators: %s: Language name. */
				? sprintf( __( 'Deleted the language %s.', 'sitechorus' ), $name )
				/* translators: %s: Language name. */
				: sprintf( __( 'Delete the language %s.', 'sitechorus' ), $name ),
		);

		if ( $moved > 0 ) {
			$lines[] = $done
				/* translators: 1: Number of posts and terms, 2: Language name. */
				? sprintf( _n( 'Moved %1$d post or term to %2$s.', 'Moved %1$d posts and terms to %2$s.', $moved, 'sitechorus' ), $moved, (string) $target )
				/* translators: 1: Number of posts and terms, 2: Language name. */
				: sprintf( _n( 'Move %1$d post or term to %2$s.', 'Move %1$d posts and terms to %2$s.', $moved, 'sitechorus' ), $moved, (string) $target );
		}

		if ( $renamed > 0 ) {
			$lines[] = $done
				/* translators: 1: Number of posts and terms, 2: Language name. */
				? sprintf( _n( '%1$d of them got a new short name, because %2$s already uses the one it had.', '%1$d of them got new short names, because %2$s already uses the ones they had.', $renamed, 'sitechorus' ), $renamed, (string) $target )
				/* translators: 1: Number of posts and terms, 2: Language name. */
				: sprintf( _n( '%1$d of them gets a new short name, because %2$s already uses the one it has.', '%1$d of them get new short names, because %2$s already uses the ones they have.', $renamed, 'sitechorus' ), $renamed, (string) $target );
		}

		if ( $trashed > 0 ) {
			$lines[] = $done
				/* translators: %d: Number of posts. */
				? sprintf( _n( 'Moved %d post to the trash.', 'Moved %d posts to the trash.', $trashed, 'sitechorus' ), $trashed )
				/* translators: %d: Number of posts. */
				: sprintf( _n( 'Move %d post to the trash.', 'Move %d posts to the trash.', $trashed, 'sitechorus' ), $trashed );
		}

		if ( $terms > 0 ) {
			$lines[] = $done
				/* translators: %d: Number of terms. */
				? sprintf( _n( 'Deleted %d term.', 'Deleted %d terms.', $terms, 'sitechorus' ), $terms )
				/* translators: %d: Number of terms. */
				: sprintf( _n( 'Delete %d term.', 'Delete %d terms.', $terms, 'sitechorus' ), $terms );
		}

		return $lines;
	}

	/**
	 * What a language takes with it when it is deleted, besides its content:
	 * whether it has notes for translators and texts for the language
	 * suggestion (from the settings), on how many images it has texts and on
	 * how many posts and terms it is marked as left untranslated on purpose
	 * (both counted in one query, so the language's page keeps its query
	 * budget), and whether the default version for search engines names it.
	 *
	 * @param string $id Edition ID.
	 * @return array{notes:bool,suggestion_texts:bool,images:int,x_default:bool,left_untranslated:int}
	 */
	public static function deleted_with( string $id ): array {
		global $wpdb;

		$settings = ( new SettingsStore() )->get();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Two prepared counts in one query, once before a language is deleted. The cast lets Plugin Check's scan see that, it cannot follow it.
		$counts = (array) $wpdb->get_row( (string) ( 'SELECT ( ' . MediaTextsService::images_with_texts_query( $id ) . ' ) AS images, ( ' . LeftUntranslated::marked_in_query( $id ) . ' ) AS marks' ), ARRAY_A );

		return array(
			'notes'             => isset( $settings->translation_notes[ $id ] ),
			'suggestion_texts'  => array() !== $settings->suggestion_texts( $id ),
			'images'            => (int) ( $counts['images'] ?? 0 ),
			'x_default'         => $id === $settings->x_default,
			'left_untranslated' => (int) ( $counts['marks'] ?? 0 ),
		);
	}

	/**
	 * What a deleted language takes with it, in sentences: one that names
	 * only what exists, and one more when the default version for search
	 * engines named the language. None when it takes nothing. The delete's
	 * summary and the "Remove this language" card both show them.
	 *
	 * @param array{notes:bool,suggestion_texts:bool,images:int,x_default:bool,left_untranslated?:int} $goes What it takes, from `deleted_with()`.
	 * @param string                                                                                   $main Name of the main language.
	 * @param bool                                                                                     $done Whether the language was deleted (the real call).
	 * @return list<string>
	 */
	public static function deleted_with_sentences( array $goes, string $main, bool $done ): array {
		$parts = array();
		$left  = $goes['left_untranslated'] ?? 0;

		if ( $goes['notes'] ) {
			$parts[] = __( 'its notes for translators', 'sitechorus' );
		}

		if ( $goes['suggestion_texts'] ) {
			$parts[] = __( 'its texts for the language suggestion', 'sitechorus' );
		}

		if ( $goes['images'] > 0 ) {
			/* translators: %s: Number of images. */
			$parts[] = sprintf( _n( 'its texts on %s image', 'its texts on %s images', $goes['images'], 'sitechorus' ), number_format_i18n( $goes['images'] ) );
		}

		if ( $left > 0 ) {
			/* translators: %s: Number of pages, posts, categories and tags. */
			$parts[] = sprintf( _n( 'its mark on %s item left untranslated on purpose', 'its marks on %s items left untranslated on purpose', $left, 'sitechorus' ), number_format_i18n( $left ) );
		}

		$lines = array();

		if ( 1 === count( $parts ) && 1 === $left ) {
			// Its one mark is all it takes: one thing, so the sentence says "is", not "are".
			$lines[] = $done
				/* translators: %s: What the language had, such as "Its mark on 1 item left untranslated on purpose". */
				? sprintf( __( '%s was deleted with it.', 'sitechorus' ), ucfirst( $parts[0] ) )
				/* translators: %s: What the language has, such as "Its mark on 1 item left untranslated on purpose". */
				: sprintf( __( '%s is deleted with it.', 'sitechorus' ), ucfirst( $parts[0] ) );
		} elseif ( array() !== $parts ) {
			$what    = ucfirst( wp_sprintf_l( '%l', $parts ) );
			$lines[] = $done
				/* translators: %s: What the language had, such as "Its notes for translators and its texts on 12 images". */
				? sprintf( __( '%s were deleted with it.', 'sitechorus' ), $what )
				/* translators: %s: What the language has, such as "Its notes for translators and its texts on 12 images". */
				: sprintf( __( '%s are deleted with it.', 'sitechorus' ), $what );
		}

		if ( $goes['x_default'] ) {
			$lines[] = $done
				/* translators: %s: Name of the main language. */
				? sprintf( __( 'The default version for search engines went back to %s, the main language.', 'sitechorus' ), $main )
				/* translators: %s: Name of the main language. */
				: sprintf( __( 'The default version for search engines goes back to %s, the main language.', 'sitechorus' ), $main );
		}

		return $lines;
	}

	/**
	 * What visitors see of the posts and terms a deleted language moved to
	 * another language: in a live language the published pages and posts,
	 * and how many are not published (pending, scheduled and private posts
	 * move too, so they are never called drafts); in a hidden language
	 * none of them yet. On a dry run in the future tense. Site parts are not
	 * counted: nobody opens a template or a navigation menu, and the live
	 * language goes on showing its own. Empty when only those and
	 * categories and tags move to a live language.
	 *
	 * @param Edition $target The language they move to.
	 * @param array   $moved  The moved objects as listed.
	 * @phpstan-param list<array<string,mixed>> $moved
	 * @param bool    $done   Whether they moved (the real call).
	 * @return string
	 */
	private static function visitors_sentence( Edition $target, array $moved, bool $done ): string {
		if ( ! $target->is_live() ) {
			return $done
				/* translators: %s: Language name. */
				? sprintf( __( '%s is hidden, so visitors see none of them yet.', 'sitechorus' ), $target->name )
				/* translators: %s: Language name. */
				: sprintf( __( '%s is hidden, so visitors will see none of them yet.', 'sitechorus' ), $target->name );
		}

		$posts     = array_values( array_filter( $moved, static fn ( array $entry ): bool => ObjectRef::POST === ( $entry['kind'] ?? null ) && ! SitePartMoves::has_no_address( (string) ( $entry['type'] ?? '' ) ) ) );
		$published = count( array_filter( $posts, static fn ( array $entry ): bool => 'publish' === ( $entry['post_status'] ?? null ) ) );
		$others    = count( $posts ) - $published;
		$lines     = array();

		if ( $published > 0 ) {
			$lines[] = $done
				/* translators: 1: Language name, 2: Number of pages and posts. */
				? sprintf( _n( '%1$s visitors can see the %2$s published page or post.', '%1$s visitors can see the %2$s published pages and posts.', $published, 'sitechorus' ), $target->name, number_format_i18n( $published ) )
				/* translators: 1: Language name, 2: Number of pages and posts. */
				: sprintf( _n( '%1$s visitors will be able to see the %2$s published page or post.', '%1$s visitors will be able to see the %2$s published pages and posts.', $published, 'sitechorus' ), $target->name, number_format_i18n( $published ) );
		}

		if ( $others > 0 ) {
			$lines[] = 0 === $published
				/* translators: 1: Number of pages and posts, 2: Language name. */
				? sprintf( _n( 'The %1$s page or post is not published, so %2$s visitors do not see it.', 'The %1$s pages and posts are not published, so %2$s visitors do not see them.', $others, 'sitechorus' ), number_format_i18n( $others ), $target->name )
				/* translators: %s: Number of pages and posts. */
				: sprintf( _n( '%s is not published.', '%s are not published.', $others, 'sitechorus' ), number_format_i18n( $others ) );
		}

		return implode( ' ', $lines );
	}

	/**
	 * What a person made in SiteChorus that keeps the main edition's ID
	 * from changing: other editions, translation groups, sync records, site
	 * texts, string translations and menu versions. Empty when the ID may
	 * change.
	 *
	 * @return list<string> `editions`, `groups`, `records`, `site_texts`, `strings`, `menu_versions`.
	 */
	public function rename_blockers(): array {
		global $wpdb;

		$found      = array();
		$suppressed = $wpdb->suppress_errors( true );

		if ( count( $this->registry->document()->all() ) > 1 ) {
			$found[] = 'editions';
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence checks before the importer's one-time rename; a missing table reads as nothing.
		if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE meta_key = %s LIMIT 1', $wpdb->postmeta, GroupMeta::GROUP ) )
			|| null !== $wpdb->get_var( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE meta_key = %s LIMIT 1', $wpdb->termmeta, GroupMeta::GROUP ) ) ) {
			$found[] = 'groups';
		}

		if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1', ( new RecordsTable() )->name() ) ) ) {
			$found[] = 'records';
		}

		if ( ! SiteTexts::stored()->is_empty() ) {
			$found[] = 'site_texts';
		}

		if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1', ( new Catalogue() )->translations_table() ) ) ) {
			$found[] = 'strings';
		}

		if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE meta_key IN (%s, %s) LIMIT 1', $wpdb->termmeta, MenuVersions::VERSIONS_META, MenuVersions::OF_META ) ) ) {
			$found[] = 'menu_versions';
		}
		// phpcs:enable

		$wpdb->suppress_errors( $suppressed );

		return $found;
	}

	/**
	 * Give the main edition another ID: the one exception to fixed edition
	 * IDs, for the Polylang importer only (no route or command reaches it),
	 * so a site keeps the language codes its theme and snippets use.
	 *
	 * Runs only while SiteChorus holds nothing a person made
	 * (`rename_blockers()` is empty). Rewrites the editions document (the
	 * edition's `id` and `main_edition`), the edition's terms in both edition
	 * taxonomies (slug and name), the edition column of the index rows and
	 * the settings kept per edition. The edition stays the main edition.
	 *
	 * @param string $from Current ID of the main edition.
	 * @param string $to   New ID.
	 * @return bool Whether anything changed.
	 * @throws ServiceError When the edition is not the main one, the new ID is not valid, or a person made something already.
	 */
	public function rename_for_import( string $from, string $to ): bool {
		$document = $this->registry->document();

		if ( $from === $to ) {
			return false;
		}

		if ( ! $document->is_main( $from ) ) {
			$refusal = ServiceError::refused( 'sitechorus_main_edition_change_refused', __( 'Only the main language\'s ID can change, and only during an import.', 'sitechorus' ), array( 'edition' => $from ) );
			throw $refusal;
		}

		if ( ! EditionValidator::is_valid_id( $to ) ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_edition_id', EditionValidator::id_rule(), array( 'edition' => $to ) );
			throw $refusal;
		}

		if ( array() !== $this->rename_blockers() ) {
			$refusal = ServiceError::refused(
				'sitechorus_edition_id_immutable',
				__( 'The main language\'s ID cannot change any more: SiteChorus already holds languages, translations or texts a person made.', 'sitechorus' ),
				array(
					'edition'  => $from,
					'blockers' => $this->rename_blockers(),
				)
			);
			throw $refusal;
		}

		$edition = $document->get( $from );
		$renamed = new EditionsDocument( $to, array( $edition->with( array( 'id' => $to ) ) ) );
		EditionValidator::check_document( $renamed );

		foreach ( array( EditionTerms::POST_TAXONOMY, EditionTerms::TERM_TAXONOMY ) as $taxonomy ) {
			$this->rename_term( $taxonomy, $from, $to );
		}

		EditionTerms::forget_slugs();
		( new IndexTable() )->rename_edition( $from, $to );
		$this->store->save( $renamed );
		self::rename_settings( $from, $to );

		return true;
	}

	/**
	 * Rename an edition's term in one edition taxonomy. A leftover term with
	 * the new ID and no objects (from a language deleted earlier) is removed
	 * first.
	 *
	 * @param string $taxonomy Edition taxonomy.
	 * @param string $from     Current edition ID.
	 * @param string $to       New edition ID.
	 * @throws ServiceError When WordPress refuses the change.
	 */
	private function rename_term( string $taxonomy, string $from, string $to ): void {
		EditionTerms::register();

		$term     = get_term_by( 'slug', $from, $taxonomy );
		$leftover = get_term_by( 'slug', $to, $taxonomy );

		if ( $leftover instanceof \WP_Term ) {
			if ( $leftover->count > 0 || ( $term instanceof \WP_Term && $term->term_id === $leftover->term_id ) ) {
				$refusal = ServiceError::refused( 'sitechorus_edition_exists', sprintf( /* translators: %s: Language ID. */ __( 'A language with the ID "%s" already exists.', 'sitechorus' ), $to ), array( 'edition' => $to ) );
				throw $refusal;
			}

			wp_delete_term( $leftover->term_id, $taxonomy );
		}

		if ( ! $term instanceof \WP_Term ) {
			return;
		}

		$updated = wp_update_term(
			$term->term_id,
			$taxonomy,
			array(
				'name' => $to,
				'slug' => $to,
			)
		);

		if ( $updated instanceof \WP_Error ) {
			$refusal = ServiceError::refused( 'sitechorus_edition_exists', $updated->get_error_message(), array( 'edition' => $to ) );
			throw $refusal;
		}
	}

	/**
	 * Move the settings kept per edition to the new ID.
	 *
	 * @param string $from Current edition ID.
	 * @param string $to   New edition ID.
	 */
	private static function rename_settings( string $from, string $to ): void {
		$store = new SettingsStore();
		$data  = $store->get()->to_array();

		foreach ( array( 'translation_notes', 'bases', 'bases_previous' ) as $field ) {
			if ( isset( $data[ $field ][ $from ] ) ) {
				$data[ $field ][ $to ] = $data[ $field ][ $from ];
				unset( $data[ $field ][ $from ] );
			}
		}

		if ( isset( $data['suggestion']['texts'][ $from ] ) ) {
			$data['suggestion']['texts'][ $to ] = $data['suggestion']['texts'][ $from ];
			unset( $data['suggestion']['texts'][ $from ] );
		}

		if ( $from === $data['x_default'] ) {
			$data['x_default'] = $to;
		}

		$store->save( Settings::from_array( $data ) );
	}

	/**
	 * Move an object to another edition, leaving its group first when the
	 * group already has a member there. That member stays in the group, and
	 * the answer names it. The answer also says what the object is
	 * afterwards: its `post_status` (null for terms), its `role` in its
	 * group after the move (null when it is in no group), and for a
	 * translation or an adapted version the `original` it is now a version of.
	 * A site part that gets a free slug there has it as `new_slug`.
	 *
	 * @param Actor                $actor   Actor.
	 * @param ContentObject        $item    Object.
	 * @param Edition              $target  Target edition.
	 * @param array<string,string> $fields  The object's fields from `EditionAssignments::site_part_changes()`.
	 * @param bool                 $dry_run Only report.
	 * @return array<string,mixed>
	 */
	private function move( Actor $actor, ContentObject $item, Edition $target, array $fields, bool $dry_run ): array {
		$member   = $this->members->of( $item );
		$group    = $this->members->group_of( $member );
		$stays    = null;
		$original = null;

		foreach ( $group as $other ) {
			if ( ! $other->ref->equals( $member->ref ) && $other->edition === $target->id ) {
				$stays = $other;
			}

			if ( ! $other->ref->equals( $member->ref ) && $other->is_original() ) {
				$original = $other;
			}
		}

		// What it is afterwards: in no group when it leaves its group or had none, else its role there.
		$role   = null === $stays && null !== $member->group ? $member->role : null;
		$listed = $this->listed( $actor, $item, null !== $stays, null === $stays ? null : $this->group_member( $actor, $stays ) ) + array(
			'post_status' => $item->ref->is_post() && '' !== $item->status ? $item->status : null,
			'role'        => $role,
			'original'    => in_array( $role, array( GroupMeta::ROLE_TRANSLATION, GroupMeta::ROLE_ADAPTATION ), true ) && null !== $original ? $this->group_member( $actor, $original ) : null,
		) + EditionAssignments::new_slug( $fields );

		if ( ! $dry_run ) {
			if ( null !== $stays ) {
				$this->groups->leave( $actor, $member );
			}

			$this->assignments->move( $item, $target, $fields );
		}

		return $listed;
	}

	/**
	 * The member a moved object meets in the target edition, which stays in
	 * the group: its ID and its title as plain text, null for a reader who
	 * may not read it.
	 *
	 * @param Actor  $actor  Who deletes.
	 * @param Member $member The group's member in the target edition.
	 * @return array{id:int,title:string|null}
	 */
	private function group_member( Actor $actor, Member $member ): array {
		$object = $this->members->objects()->find( $member->ref );

		return array(
			'id'    => $member->ref->id,
			'title' => null !== $object && $this->policy->can_read( $actor, $object ) ? Labels::plain_title( $object ) : null,
		);
	}

	/**
	 * Refuse to delete a language with its posts on a site without a trash:
	 * WordPress would delete them for good.
	 *
	 * @param Edition $edition The language.
	 * @throws ServiceError `sitechorus_trash_refused`.
	 */
	private static function require_trash( Edition $edition ): void {
		if ( defined( 'EMPTY_TRASH_DAYS' ) && ! constant( 'EMPTY_TRASH_DAYS' ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_trash_refused',
				/* translators: %s: Language name. */
				sprintf( __( 'This site has no trash, so WordPress would delete the posts in %s for good. Move them to another language instead.', 'sitechorus' ), $edition->name ),
				array( 'edition' => $edition->id )
			);
			throw $refusal;
		}
	}

	/**
	 * Move a language's posts to the trash. Another plugin may keep one out
	 * of it, or take it out again while others go there, and WordPress says
	 * so only by the post's status.
	 *
	 * @param Actor   $actor   Actor.
	 * @param Edition $edition The language.
	 * @param array   $posts   Its posts.
	 * @phpstan-param list<ObjectRef> $posts
	 */
	private function trash_posts( Actor $actor, Edition $edition, array $posts ): void {
		foreach ( $posts as $ref ) {
			$post = get_post( $ref->id );

			if ( ! $post instanceof WP_Post || 'trash' === $post->post_status ) {
				continue;
			}

			HtmlFiltering::write( $actor, static fn (): mixed => GithuberMarkdown::without( static fn (): mixed => self::trash( $post->ID ) ) );
			self::require_trashed( $ref->id, $edition );
		}

		foreach ( $posts as $ref ) {
			self::require_trashed( $ref->id, $edition );
		}
	}

	/**
	 * Move a post to the trash as it is. WordPress saves all of it again for
	 * its new status: its filters for people who may not publish any HTML
	 * would take that from the post, and a page template that the active
	 * theme does not offer, such as a page builder's, would become the
	 * theme's default. Neither would come back with the post.
	 *
	 * @param int $post_id Post ID.
	 * @return mixed What WordPress or a plugin answers.
	 */
	private static function trash( int $post_id ): mixed {
		$as_it_is = static function ( mixed $data, mixed $given ) use ( $post_id ): mixed {
			$now = is_array( $data ) && is_array( $given ) && (int) ( $given['ID'] ?? 0 ) === $post_id && 'trash' === ( $data['post_status'] ?? '' ) ? get_post( $post_id ) : null;

			if ( ! $now instanceof WP_Post ) {
				return $data;
			}

			foreach ( array( 'post_title', 'post_content', 'post_content_filtered', 'post_excerpt' ) as $field ) {
				$data[ $field ] = wp_slash( (string) $now->$field );
			}

			return $data;
		};
		$template = static fn ( mixed $done, mixed $of, mixed $key ): mixed => (int) $of === $post_id && '_wp_page_template' === $key ? true : $done;

		add_filter( 'wp_insert_post_data', $as_it_is, PHP_INT_MAX, 2 );
		add_filter( 'wp_insert_attachment_data', $as_it_is, PHP_INT_MAX, 2 );
		add_filter( 'update_post_metadata', $template, 10, 3 );

		try {
			return wp_trash_post( $post_id );
		} finally {
			remove_filter( 'wp_insert_post_data', $as_it_is, PHP_INT_MAX );
			remove_filter( 'wp_insert_attachment_data', $as_it_is, PHP_INT_MAX );
			remove_filter( 'update_post_metadata', $template );
		}
	}

	/**
	 * Refuse to go on deleting a language with a post that is not in the
	 * trash.
	 *
	 * @param int     $post_id Post ID.
	 * @param Edition $edition The language.
	 * @throws ServiceError `sitechorus_trash_refused`.
	 */
	private static function require_trashed( int $post_id, Edition $edition ): void {
		if ( 'trash' !== ( get_post( $post_id )->post_status ?? 'trash' ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_trash_refused',
				/* translators: 1: Post ID, 2: Language name. */
				sprintf( __( 'WordPress did not move post %1$d to the trash, most likely because another plugin keeps it, so %2$s was not deleted. What went to the trash before it can be restored there. Or move the posts to another language instead.', 'sitechorus' ), $post_id, $edition->name ),
				array(
					'edition' => $edition->id,
					'post'    => $post_id,
				)
			);
			throw $refusal;
		}
	}

	/**
	 * Unlink a post that is in the trash and move it to the main edition.
	 *
	 * @param Actor         $actor   Actor.
	 * @param ContentObject $item  Post.
	 * @param Edition       $main    Main edition.
	 * @param bool          $dry_run Only report.
	 * @return array<string,mixed>
	 */
	private function unlink_trashed( Actor $actor, ContentObject $item, Edition $main, bool $dry_run ): array {
		$member = $this->members->of( $item );
		$leaves = null !== $member->group;

		if ( ! $dry_run ) {
			$this->groups->leave( $actor, $member );
			$this->assignments->set( $item, $main );
		}

		return $this->listed( $actor, $item, $leaves );
	}

	/**
	 * Unlink and delete a term.
	 *
	 * @param Actor         $actor   Actor.
	 * @param ContentObject $item  Term.
	 * @param bool          $dry_run Only report.
	 * @return array<string,mixed>
	 */
	private function delete_term( Actor $actor, ContentObject $item, bool $dry_run ): array {
		$member = $this->members->of( $item );
		$leaves = null !== $member->group;

		if ( ! $dry_run ) {
			$this->groups->leave( $actor, $member );
			wp_delete_term( $item->ref->id, $item->type );
		}

		return $this->listed( $actor, $item, $leaves );
	}

	/**
	 * An object as the lists of a deletion name it: its kind and ID, its
	 * post type or taxonomy, its title or name as loaded before anything
	 * changed (so a deleted term keeps its name), null for a reader who may
	 * not read it, whether it left its translations, and for a move that
	 * leaves its group the member that stays there (null otherwise, and
	 * always for trashed posts and deleted terms, whose groups can keep any
	 * number of members).
	 *
	 * @param Actor                                $actor        Who deletes.
	 * @param ContentObject                        $item         Object, as loaded before the change.
	 * @param bool                                 $leaves       Whether it leaves its group.
	 * @param array{id:int,title:string|null}|null $group_member The member that stays in the group it leaves by moving.
	 * @return array{kind:string,id:int,type:string,title:string|null,left_group:bool,group_member:array{id:int,title:string|null}|null}
	 */
	private function listed( Actor $actor, ContentObject $item, bool $leaves, ?array $group_member = null ): array {
		return $item->ref->to_array() + array(
			'type'         => $item->type,
			'title'        => $this->policy->can_read( $actor, $item ) ? Labels::plain_title( $item ) : null,
			'left_group'   => $leaves,
			'group_member' => $group_member,
		);
	}

	/**
	 * Replace an edition after validation, recording what changed.
	 *
	 * @param Actor            $actor    Actor.
	 * @param EditionsDocument $document Current document.
	 * @param Edition          $before   Current edition.
	 * @param Edition          $after    Changed edition.
	 * @param string           $action   `update`, `launch` or `hide`.
	 * @param bool             $dry_run  Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,fields:list<string>,edition:array<string,mixed>,before:array<string,mixed>}
	 */
	private function replace( Actor $actor, EditionsDocument $document, Edition $before, Edition $after, string $action, bool $dry_run ): array {
		$after            = self::remember_address( $before, $after );
		$changed_document = self::without_reused_addresses( $document->with( $after ) );
		$after            = $changed_document->get( $after->id );
		EditionValidator::check_document( $changed_document );

		$old = $before->to_array();
		$new = $after->to_array();
		// `auto_translate_new` is stored only while it is on, so either side may lack it.
		$fields  = array_values( array_filter( array_keys( $new + $old ), static fn ( string $field ): bool => 'previous_addresses' !== $field && ( $old[ $field ] ?? null ) !== ( $new[ $field ] ?? null ) ) );
		$details = array( 'fields' => $fields );

		if ( in_array( 'auto_translate_new', $fields, true ) ) {
			$details['source'] = $after->auto_translate_new['source'] ?? null;
		}

		if ( ! $dry_run && ( array() !== $fields || $changed_document->to_array() !== $document->to_array() ) ) {
			$this->store->save( $changed_document );
			$this->activity->record( $actor, 'edition_' . ( 'update' === $action ? 'updated' : ( 'launch' === $action ? 'launched' : 'hidden' ) ), $this->change_message( $action, $before, $after, $fields ), null, $after->id, '', $details );

			// Every way a language goes live, or a market language starts showing another's pages, saves here; search engines hear about it through IndexNow when that is on.
			IndexNow::editions_changed( $document, $changed_document );
		}

		return array(
			'action'  => $action,
			'dry_run' => $dry_run,
			'changed' => array() !== $fields,
			'fields'  => $fields,
			'edition' => $this->edition_data( $changed_document, $after ),
			'before'  => $this->edition_data( $document, $before ),
		);
	}

	/**
	 * Clear the "I will translate by hand" answer of the setup checklist,
	 * so its translate step asks again for a newly added language. The
	 * "Place it myself" answer stays: the switcher shows every language.
	 */
	private static function reopen_translate_step(): void {
		$store    = new SettingsStore();
		$settings = $store->get();

		if ( $settings->setup['translate_by_hand'] ) {
			$store->save( $settings->with_setup( array( 'translate_by_hand' => false ) + $settings->setup ) );
		}
	}

	/**
	 * Remove the settings kept per edition of a deleted edition, as
	 * `rename_settings()` moves them: its notes for translators, its texts
	 * for the language suggestion and its translated bases, so a new edition
	 * with the same ID starts without them and with the main bases. An
	 * `x_default` that names it goes back to the main edition. One save, and
	 * none when nothing was kept.
	 *
	 * @param string $id Edition ID.
	 */
	private static function forget_settings( string $id ): void {
		$store  = new SettingsStore();
		$before = $store->get()->to_array();
		$data   = $before;

		foreach ( array( 'translation_notes', 'bases', 'bases_previous' ) as $field ) {
			unset( $data[ $field ][ $id ] );
		}

		unset( $data['suggestion']['texts'][ $id ] );

		if ( $id === $data['x_default'] ) {
			$data['x_default'] = null;
		}

		if ( $data !== $before ) {
			$store->save( Settings::from_array( $data ) );
		}
	}

	/**
	 * An edition after an address change, with the address it leaves kept
	 * first in its previous addresses, so requests there redirect. Only
	 * prefixes and domains are kept: the root address has nothing to redirect.
	 *
	 * @param Edition $before Edition before the change.
	 * @param Edition $after  Edition after the change.
	 * @return Edition
	 */
	private static function remember_address( Edition $before, Edition $after ): Edition {
		if ( $before->address->to_array() === $after->address->to_array() || $before->address->is_root() ) {
			return $after;
		}

		$left = $before->address->to_array();

		$left['until'] = gmdate( 'Y-m-d\\TH:i:s\\Z' );

		return $after->with( array( 'previous_addresses' => array_merge( array( $left ), $after->previous_addresses ) ) );
	}

	/**
	 * Editions without previous addresses that an edition uses now, or that
	 * repeat a newer entry, at most five each.
	 *
	 * @param EditionsDocument $document Editions.
	 * @return EditionsDocument
	 */
	private static function without_reused_addresses( EditionsDocument $document ): EditionsDocument {
		$used = array();

		foreach ( $document->all() as $edition ) {
			$address = $edition->address;

			if ( EditionAddress::PREFIX === $address->mode || EditionAddress::DOMAIN === $address->mode ) {
				$used[ $address->mode . ':' . ( $address->prefix ?? $address->domain ) ] = true;
			}
		}

		foreach ( $document->all() as $edition ) {
			$kept = array();

			foreach ( $edition->previous_addresses as $previous ) {
				$key = $previous['mode'] . ':' . ( $previous['prefix'] ?? $previous['domain'] ?? '' );

				if ( ! isset( $used[ $key ] ) && ! isset( $kept[ $key ] ) ) {
					$kept[ $key ] = $previous;
				}
			}

			$kept = array_slice( array_values( $kept ), 0, Edition::PREVIOUS_ADDRESSES_LIMIT );

			if ( $kept !== $edition->previous_addresses ) {
				$document = $document->with( $edition->with( array( 'previous_addresses' => $kept ) ) );
			}
		}

		return $document;
	}

	/**
	 * Activity sentence for an edition change. A change of the automatic
	 * translation of new pages and posts says what it is now, after what
	 * else changed: "Turned on automatic translation of new pages and posts
	 * into English with UnSpar.", "Automatic translation of new pages and
	 * posts into English now uses WordPress AI." or "Turned off automatic
	 * translation of new pages and posts into English."
	 *
	 * @param string   $action  Action.
	 * @param Edition  $before  Edition before the change.
	 * @param Edition  $edition Edition after the change.
	 * @param string[] $fields  Changed fields.
	 * @phpstan-param list<string> $fields
	 * @return string
	 */
	private function change_message( string $action, Edition $before, Edition $edition, array $fields ): string {
		if ( 'update' === $action && in_array( 'auto_translate_new', $fields, true ) ) {
			$others = array_values( array_diff( $fields, array( 'auto_translate_new' ) ) );

			return ltrim( ( array() === $others ? '' : $this->change_message( $action, $before, $edition, $others ) . ' ' ) . self::auto_translate_change( $edition->name, $before->auto_translate_new['source'] ?? null, $edition->auto_translate_new['source'] ?? null ) );
		}

		if ( 'launch' === $action ) {
			/* translators: %s: Language name. */
			return sprintf( __( 'Made %s live. Visitors can see it now.', 'sitechorus' ), $edition->name );
		}

		if ( 'hide' === $action ) {
			/* translators: %s: Language name. */
			return sprintf( __( 'Hid %s. Only people who work on translations can see it now.', 'sitechorus' ), $edition->name );
		}

		if ( array() === $fields ) {
			/* translators: %s: Language name. */
			return sprintf( __( 'Changed the settings of %s.', 'sitechorus' ), $edition->name );
		}

		/* translators: %s: What changed, such as "how German is updated and the address of German". */
		return sprintf( __( 'Changed %s.', 'sitechorus' ), wp_sprintf_l( '%l', array_map( static fn ( string $field ): string => Labels::edition_field( $field, $edition->name ), $fields ) ) );
	}

	/**
	 * The change of a language's automatic translation of new pages and
	 * posts, in a sentence for the activity log, which shows who made it.
	 *
	 * @param string      $language Language name.
	 * @param string|null $from     The source before, null when it was off.
	 * @param string|null $to       The source after, null when it is off.
	 * @return string
	 */
	private static function auto_translate_change( string $language, ?string $from, ?string $to ): string {
		if ( null === $to ) {
			/* translators: %s: Language name, such as "English". */
			return sprintf( __( 'Turned off automatic translation of new pages and posts into %s.', 'sitechorus' ), $language );
		}

		return null === $from
			/* translators: 1: Language name, such as "English", 2: Source name, such as "UnSpar". */
			? sprintf( __( 'Turned on automatic translation of new pages and posts into %1$s with %2$s.', 'sitechorus' ), $language, AutoUpdates::source_name( $to ) )
			/* translators: 1: Language name, such as "English", 2: Source name, such as "WordPress AI". */
			: sprintf( __( 'Automatic translation of new pages and posts into %1$s now uses %2$s.', 'sitechorus' ), $language, AutoUpdates::source_name( $to ) );
	}

	/**
	 * Refuse a request to make a different edition the main one.
	 *
	 * @param array<string,mixed> $input   Input; `main` is removed.
	 * @param bool                $is_main Whether the edition is the main one now.
	 * @throws ServiceError When the request would change the main edition.
	 */
	private function refuse_main_change( array &$input, bool $is_main ): void {
		if ( ! array_key_exists( 'main', $input ) ) {
			return;
		}

		$wants_main = filter_var( $input['main'], FILTER_VALIDATE_BOOLEAN );
		unset( $input['main'] );

		if ( $wants_main !== $is_main ) {
			$refusal = ServiceError::refused( 'sitechorus_main_edition_change_refused', __( 'Choosing a different main language is not possible yet. The main language stays the same when you change its address.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Edition data with what its update rule and its content policy do and
	 * the main flag.
	 *
	 * @param EditionsDocument $document Document.
	 * @param Edition          $edition  Edition.
	 * @return array<string,mixed>
	 */
	private function edition_data( EditionsDocument $document, Edition $edition ): array {
		return self::answer( $document, $edition ) + array(
			'main' => $document->is_main( $edition->id ),
		);
	}

	/**
	 * An edition as the answers show it: its fields in the documented order,
	 * with `auto_translate_new` as its answer object right after
	 * `update_rule` instead of the stored value, then what its update rule
	 * and its content policy do, and the lines every translation source gets
	 * for it (`translator_lines`, from the autoloaded settings).
	 *
	 * @param EditionsDocument $document Document.
	 * @param Edition          $edition  Edition.
	 * @return array<string,mixed>
	 */
	private static function answer( EditionsDocument $document, Edition $edition ): array {
		$data = array();

		foreach ( $edition->to_array() as $field => $value ) {
			if ( 'auto_translate_new' === $field ) {
				continue;
			}

			$data[ $field ] = $value;

			// Extra market details are an object, also when there are none.
			if ( 'market' === $field && is_array( $value ) ) {
				$data['market']['data'] = (object) ( is_array( $value['data'] ?? null ) ? $value['data'] : array() );
			}

			if ( 'update_rule' === $field ) {
				$data['auto_translate_new'] = self::auto_translate_view( $document, $edition );
			}
		}

		return $data + self::texts( $document, $edition ) + array(
			'translator_lines' => TranslationNotes::lines( ( new SettingsStore() )->get()->translation_note( $edition->id ), $edition ),
		);
	}

	/**
	 * What a language's settings do, in the site's language: its update
	 * rule (`update_rule_text`, ending with what the rule does not cover:
	 * parts sent by people and agents and edits by hand), and what its
	 * pages show where a page has no version in it (`content_policy_text`,
	 * naming the language that stands in). The main language never falls
	 * back to another language, whatever policy is stored on it.
	 *
	 * @param EditionsDocument $document Document.
	 * @param Edition          $edition  Edition.
	 * @return array{update_rule_text:string,content_policy_text:string}
	 */
	private static function texts( EditionsDocument $document, Edition $edition ): array {
		return array(
			'update_rule_text'    => Labels::update_rule_text( $edition->update_rule ) . ' ' . Labels::update_rule_scope(),
			'content_policy_text' => Labels::policy_text( $edition, $document ),
		);
	}
}
