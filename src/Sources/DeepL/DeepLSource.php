<?php
/**
 * Translating with DeepL and the site's own key.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\DeepL;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\Estimate;
use SiteChorus\Sources\KeyedSource;
use SiteChorus\Sources\SourceCapabilities;
use SiteChorus\Sources\SourceFailure;
use SiteChorus\Sources\SourceReadiness;
use SiteChorus\Sources\Submission;
use SiteChorus\Sources\TranslationBatch;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;
use WP_Error;

/**
 * DeepL (`deepl`): DeepL's text translation with an API key a person saved
 * on this site, Free or paid. DeepL bills the site's DeepL plan in
 * characters, so estimates, the monthly cap, each run's reservation and
 * what a run spent count the characters SiteChorus sends; SiteChorus knows
 * no price (`cost` is null).
 *
 * A plain source, not a remote job: DeepL answers at once, so `submit()`
 * translates one chunk with one call and `poll()` refuses.
 *
 * Readiness without `$verify` uses stored facts only (`no_key`,
 * `key_unreadable`, `key_refused`, else ready). With it, which `JobService`
 * asks before every estimate, dry run and start, DeepL's usage endpoint is
 * asked once and the plan's use stored: only a refused key (403) makes the
 * source not ready; no answer or another error leaves the stored state.
 *
 * @phpstan-import-type Languages from Account
 */
final class DeepLSource implements KeyedSource {

	public const ID = 'deepl';

	public const REASON_NO_KEY         = 'no_key';
	public const REASON_KEY_UNREADABLE = 'key_unreadable';
	public const REASON_KEY_REFUSED    = 'key_refused';

	/**
	 * Most texts in one translation request (DeepL's limit).
	 */
	public const MAX_BATCH = 50;

	/**
	 * Most characters of text in one translation request: with the markers,
	 * escaping, instructions and context, a full chunk stays well under
	 * DeepL's 128 KiB request body in any script.
	 */
	public const MAX_CHARACTERS = 25000;

	/**
	 * Seconds an answer about the plan's use, or a try that got none, is
	 * reused before an estimate asks DeepL again.
	 */
	public const USAGE_REUSE_SECONDS = 60;

	/**
	 * The longest key SiteChorus takes.
	 */
	private const MAX_KEY_LENGTH = 512;

	/**
	 * DeepL's target codes SiteChorus uses while no language list is
	 * stored, such as when DeepL did not answer the list at the key check.
	 */
	private const DEFAULT_TARGETS = array( 'AR', 'BG', 'CS', 'DA', 'DE', 'EL', 'EN-GB', 'EN-US', 'ES', 'ES-419', 'ET', 'FI', 'FR', 'HE', 'HU', 'ID', 'IT', 'JA', 'KO', 'LT', 'LV', 'NB', 'NL', 'PL', 'PT-BR', 'PT-PT', 'RO', 'RU', 'SK', 'SL', 'SV', 'TH', 'TR', 'UK', 'VI', 'ZH', 'ZH-HANS', 'ZH-HANT' );

	/**
	 * Stored key and facts.
	 *
	 * @var Account
	 */
	private Account $account;

	/**
	 * Transport.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * The site's glossary in DeepL.
	 *
	 * @var Glossaries
	 */
	private Glossaries $glossaries;

	/**
	 * Languages.
	 *
	 * @var EditionRegistry|null
	 */
	private ?EditionRegistry $editions;

	/**
	 * Settings.
	 *
	 * @var SettingsStore|null
	 */
	private ?SettingsStore $settings;

	/**
	 * What the last `is_ready( true )` of this request found left on the
	 * plan; null before it, when it got no answer, or when the plan has no
	 * limit.
	 *
	 * @var array{used:int,limit:int,left:int,unit:string,checked_at:string}|null
	 */
	private ?array $allowance = null;

	/**
	 * Create the source.
	 *
	 * @param Account|null         $account    Stored key and facts.
	 * @param Client|null          $client     Transport.
	 * @param EditionRegistry|null $editions   Languages.
	 * @param SettingsStore|null   $settings   Settings.
	 */
	public function __construct( ?Account $account = null, ?Client $client = null, ?EditionRegistry $editions = null, ?SettingsStore $settings = null ) {
		$this->account    = $account ?? new Account();
		$this->client     = $client ?? new Client();
		$this->glossaries = new Glossaries( $this->account, $this->client );
		$this->editions   = $editions;
		$this->settings   = $settings;
	}

	/**
	 * Source ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Name for people.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'DeepL';
	}

	/**
	 * Capabilities: runs, the glossary, theme and image texts; paid in
	 * characters; the target languages stored at the last key check.
	 *
	 * @return SourceCapabilities
	 */
	public function capabilities(): SourceCapabilities {
		return new SourceCapabilities( $this->target_bases(), null, false, true, self::MAX_BATCH, self::MAX_CHARACTERS, true, true, 'characters', true, true );
	}

	/**
	 * Whether DeepL can be used.
	 *
	 * @param bool $verify Whether to ask DeepL for the plan's use first.
	 * @return SourceReadiness
	 */
	public function is_ready( bool $verify = false ): SourceReadiness {
		if ( $verify && Account::KEY_NONE !== $this->account->state() && Account::KEY_UNREADABLE !== $this->account->state() ) {
			$this->check_usage();
		}

		return $this->readiness();
	}

	/**
	 * The readiness from the stored facts alone.
	 *
	 * @return SourceReadiness
	 */
	private function readiness(): SourceReadiness {
		$reason = match ( $this->account->state() ) {
			Account::KEY_NONE => self::REASON_NO_KEY,
			Account::KEY_UNREADABLE => self::REASON_KEY_UNREADABLE,
			Account::KEY_REFUSED => self::REASON_KEY_REFUSED,
			default => '',
		};

		$checked_at = $this->account->usage()['checked_at'] ?? null;
		$checked_at = '' === $checked_at ? null : $checked_at;

		return '' === $reason ? new SourceReadiness( true, '', '', $checked_at ) : new SourceReadiness( false, $reason, self::next_step_for( $reason ), self::REASON_NO_KEY === $reason ? null : $checked_at );
	}

	/**
	 * The next step of a readiness reason.
	 *
	 * @param string $reason Reason.
	 * @return string
	 */
	public static function next_step_for( string $reason ): string {
		return self::REASON_NO_KEY === $reason
			? __( 'Add your key in Translation sources.', 'sitechorus' )
			: __( 'Replace the key in Translation sources.', 'sitechorus' );
	}

	/**
	 * Why DeepL cannot be used now, in one sentence; empty when it can.
	 *
	 * @return string
	 */
	public function problem_sentence(): string {
		return match ( $this->account->state() ) {
			Account::KEY_NONE => __( 'No DeepL key is saved.', 'sitechorus' ),
			Account::KEY_UNREADABLE => __( 'SiteChorus can no longer read the saved DeepL key.', 'sitechorus' ),
			Account::KEY_REFUSED => __( 'DeepL no longer accepts the saved key.', 'sitechorus' ),
			default => '',
		};
	}

	/**
	 * The words, parts and characters that would be sent. DeepL bills a
	 * plan, not a price SiteChorus knows.
	 *
	 * @param TranslationBatch $batch Parts.
	 * @return Estimate
	 */
	public function estimate( TranslationBatch $batch ): Estimate {
		return new Estimate( $batch->words(), count( $batch->keys() ), null, 'characters', true, $batch->characters() );
	}

	/**
	 * Translate one chunk of parts with one call.
	 *
	 * @param TranslationBatch $batch Parts, at most one chunk.
	 * @return Submission
	 * @throws SourceFailure When the call failed or nothing usable came back.
	 */
	public function submit( TranslationBatch $batch ): Submission {
		if ( $batch->is_empty() ) {
			return Submission::completed( array() );
		}

		$key = $this->usable_key();

		try {
			$plan     = $this->plan( $key, $batch );
			$response = $this->client->request( $key, 'POST', '/v2/translate', $plan['body'] );

			// A glossary someone deleted or changed in the DeepL account: nothing was translated, so it is made again once and the request repeated.
			if ( null !== $plan['pair'] && ! $response instanceof WP_Error && ( 400 === $response['status'] || 404 === $response['status'] ) && $this->glossaries->repair( $key, $plan['pair'][0], $plan['pair'][1] ) ) {
				$plan     = $this->plan( $key, $batch );
				$response = $this->client->request( $key, 'POST', '/v2/translate', $plan['body'] );
			}
		} catch ( SourceFailure $failure ) {
			$this->note_refusal( $failure );
			throw $failure;
		}

		if ( $response instanceof WP_Error ) {
			$failure = self::failure_of_error( $response, true );
			throw $failure;
		}

		if ( $response['status'] < 200 || $response['status'] >= 300 ) {
			$failure = self::failure_of( $response['status'], true, $response['headers'] );
			$this->note_refusal( $failure );
			throw $failure;
		}

		// DeepL counts what it translated against the plan, also when the answer cannot be used.
		$this->account->count_spent( $batch->characters() );

		return Request::read_answer( $batch, $response['data'] );
	}

	/**
	 * DeepL answers at once; there is nothing to poll.
	 *
	 * @param string $reference Reference.
	 * @return Submission
	 * @throws SourceFailure Always.
	 */
	public function poll( string $reference ): Submission {
		unset( $reference );

		return self::nothing_to_collect();
	}

	/**
	 * Refuse polling: DeepL answers at once.
	 *
	 * @return never
	 * @throws SourceFailure Always.
	 */
	private static function nothing_to_collect(): never {
		$failure = SourceFailure::not_charged( 'sitechorus_source_failed', __( 'DeepL answers at once; there is no earlier request to collect.', 'sitechorus' ) );
		throw $failure;
	}

	/**
	 * Save, replace or remove the key. A key is checked with DeepL's usage
	 * endpoint first and saved only when DeepL accepts it, with the plan's
	 * use and DeepL's languages; removing it forgets everything on this
	 * site without contacting DeepL.
	 *
	 * @param Actor       $actor   Who changes it.
	 * @param string|null $key     The key, or null to remove it.
	 * @param bool        $dry_run Only check the input.
	 * @throws ServiceError `sitechorus_deepl_key_invalid` or `sitechorus_deepl_unreachable`.
	 */
	public function change_key( Actor $actor, ?string $key, bool $dry_run ): void {
		if ( null === $key ) {
			$had = null !== $this->account->key_facts();

			if ( ! $dry_run && $had ) {
				Account::forget();
				self::record_key_change( $actor, 'removed' );
			}

			return;
		}

		$key = trim( $key );

		if ( '' === $key || strlen( $key ) > self::MAX_KEY_LENGTH || 1 === preg_match( '/\s/', $key ) ) {
			self::key_refused( __( 'Paste the DeepL API key as your DeepL account shows it, under API keys.', 'sitechorus' ) );
		}

		if ( $dry_run ) {
			return;
		}

		$usage = $this->client->request( $key, 'GET', '/v2/usage' );

		if ( $usage instanceof WP_Error || $usage['status'] >= 500 || 429 === $usage['status'] ) {
			self::unreachable();
		}

		if ( 200 !== $usage['status'] ) {
			self::key_refused( __( 'DeepL did not accept this key. Copy it again from your DeepL account, under API keys.', 'sitechorus' ) );
		}

		$replaced = null !== $this->account->key_facts();

		$this->account->save_key( $key, $actor->user_id, self::usage_of( $usage['data'] ), $this->read_languages( $key ) );
		$this->allowance = null;

		self::record_key_change( $actor, $replaced ? 'replaced' : 'added' );
	}

	/**
	 * "Saved the DeepL key ending in 3f9a." (a new or a replaced key) or
	 * "Removed the DeepL key."; on a dry run "Would save …" and "Would
	 * remove …". The last four characters are those `Account` keeps.
	 *
	 * @param string|null $key     The key sent, or null for a removal.
	 * @param bool        $dry_run Whether the change was only checked.
	 * @return string
	 */
	public function key_change_sentence( ?string $key, bool $dry_run ): string {
		if ( null === $key ) {
			return $dry_run ? __( 'Would remove the DeepL key.', 'sitechorus' ) : __( 'Removed the DeepL key.', 'sitechorus' );
		}

		$end = Account::ends_with_of( trim( $key ) );

		return $dry_run
			/* translators: %s: The last four characters of the key, such as "3f9a". */
			? sprintf( __( 'Would save the DeepL key ending in %s.', 'sitechorus' ), $end )
			/* translators: %s: The last four characters of the key, such as "3f9a". */
			: sprintf( __( 'Saved the DeepL key ending in %s.', 'sitechorus' ), $end );
	}

	/**
	 * The source test's own check: the plan's use and DeepL's languages,
	 * which use no characters, stored for later reads.
	 *
	 * @return string|null "DeepL accepted the key. 480,000 characters left on your DeepL plan."; null when DeepL refused the key, which the readiness then says.
	 * @throws ServiceError `sitechorus_deepl_unreachable` when DeepL did not answer; nothing is changed then.
	 */
	public function check_key(): ?string {
		$key = $this->account->key();

		if ( null === $key ) {
			return null;
		}

		$usage = $this->client->request( $key, 'GET', '/v2/usage' );

		if ( $usage instanceof WP_Error || $usage['status'] >= 500 || 429 === $usage['status'] ) {
			self::unreachable();
		}

		if ( 403 === $usage['status'] || 401 === $usage['status'] ) {
			$this->account->mark_refused();

			return null;
		}

		$found = self::usage_of( $usage['data'] );

		if ( 200 !== $usage['status'] || null === $found ) {
			self::unreachable();
		}

		$this->account->store_usage( $found['used'], $found['limit'] );

		$languages = $this->read_languages( $key );

		if ( null !== $languages ) {
			$this->account->store_languages( $languages );
		}

		if ( ! Account::has_limit( $found['limit'] ) ) {
			return __( 'DeepL accepted the key. Your DeepL plan has no character limit.', 'sitechorus' );
		}

		return sprintf(
			/* translators: %s: Number of characters, such as "480,000 characters". */
			__( 'DeepL accepted the key. %s left on your DeepL plan.', 'sitechorus' ),
			self::characters( max( 0, $found['limit'] - $found['used'] ) )
		);
	}

	/**
	 * What `GET /sources/deepl` adds, from stored facts only: the saved key
	 * (never the key itself), the plan's use as DeepL last reported it, and
	 * per language which of the translation notes DeepL follows.
	 *
	 * @return array<string,mixed>
	 */
	public function details(): array {
		$facts = $this->account->key_facts();
		$usage = $this->account->usage();
		$state = $this->account->state();

		return array(
			'key'        => array(
				'saved'     => null !== $facts,
				'ends_with' => null === $facts ? null : $facts['ends_with'],
				'plan'      => null === $facts ? null : $facts['plan'],
				'state'     => $state,
				'saved_at'  => null === $facts || '' === $facts['saved_at'] ? null : $facts['saved_at'],
			),
			'plan_usage' => null === $usage ? null : array(
				'used'       => $usage['used'],
				'limit'      => Account::has_limit( $usage['limit'] ) ? $usage['limit'] : null,
				'left'       => Account::has_limit( $usage['limit'] ) ? max( 0, $usage['limit'] - $usage['used'] ) : null,
				'unit'       => 'characters',
				'checked_at' => '' === $usage['checked_at'] ? null : $usage['checked_at'],
			),
			'notes'      => null === $facts ? (object) array() : (object) $this->notes(),
		);
	}

	/**
	 * Which translation notes DeepL follows, per language that is not the
	 * main one, from stored facts only.
	 *
	 * @return array<string,array{followed:list<string>,not_followed:list<string>,sentence:string,left_out:bool}>
	 */
	public function notes(): array {
		$registry = $this->editions ?? new EditionRegistry();
		$settings = ( $this->settings ?? new SettingsStore() )->get();
		$main     = $registry->main();
		$notes    = array();

		foreach ( $registry->all() as $edition ) {
			if ( $edition->id === $main->id ) {
				continue;
			}

			$notes[ $edition->id ] = Notes::facts( $edition, $main, $settings, $this->account->languages() );
		}

		return $notes;
	}

	/**
	 * "Add a DeepL key" or "Replace the DeepL key", for "Needs attention".
	 *
	 * @return array{label:string,api:string}
	 */
	public function repair_action(): array {
		return array(
			'label' => Account::KEY_NONE === $this->account->state() ? __( 'Add a DeepL key', 'sitechorus' ) : __( 'Replace the DeepL key', 'sitechorus' ),
			'api'   => 'PATCH /sources/deepl',
		);
	}

	/**
	 * What is left on the plan, as the `is_ready( true )` of this request
	 * found it.
	 *
	 * @return array{used:int,limit:int,left:int,unit:string,checked_at:string}|null
	 */
	public function allowance(): ?array {
		return $this->allowance;
	}

	/**
	 * The failure of an error answer. A refused key (403) and a used-up
	 * plan (456) are not retried; rate limits (429, and 529 which DeepL
	 * also uses for "too many requests") and an unavailable service (503)
	 * are. A gateway timeout (504) during a translation may have been
	 * translated and counted, so it is unclear and never sent again. A
	 * server error keeps the seconds of `Retry-After`, so a paused run does
	 * not ask again earlier.
	 *
	 * @param int                  $status      HTTP status.
	 * @param bool                 $translating Whether the request translated texts.
	 * @param array<string,string> $headers     Headers of the answer, by lowercase name.
	 * @return SourceFailure
	 */
	public static function failure_of( int $status, bool $translating, array $headers = array() ): SourceFailure {
		$details = array( 'status' => $status );
		$after   = $headers['retry-after'] ?? '';
		$wait    = ctype_digit( $after ) ? array( 'retry_after' => (int) $after ) : array();

		return match ( true ) {
			403 === $status, 401 === $status => SourceFailure::not_charged( 'sitechorus_source_failed', __( 'DeepL no longer accepts the saved key.', 'sitechorus' ), false, array( 'reason' => SourceFailure::REASON_REFUSED ) + $details ),
			456 === $status => SourceFailure::not_charged( 'sitechorus_source_failed', __( 'Your DeepL plan has no characters left.', 'sitechorus' ), false, array( 'reason' => SourceFailure::REASON_QUOTA_EXCEEDED ) + $details ),
			429 === $status, 529 === $status => SourceFailure::not_charged( 'sitechorus_rate_limited', __( 'DeepL asked to slow down, so nothing was translated.', 'sitechorus' ), true, $details ),
			413 === $status => SourceFailure::not_charged( 'sitechorus_source_failed', __( 'DeepL did not accept a request this large, so nothing was translated.', 'sitechorus' ), false, array( 'reason' => SourceFailure::REASON_TOO_LARGE ) + $details ),
			504 === $status && $translating => SourceFailure::unclear( __( 'DeepL did not answer in time. The texts may have been translated and counted against your DeepL plan, so they are not sent again.', 'sitechorus' ), $details ),
			$status >= 500 => SourceFailure::not_charged( 'sitechorus_source_failed', __( 'DeepL did not answer.', 'sitechorus' ), 503 === $status, array( 'reason' => SourceFailure::REASON_NO_ANSWER ) + $details + $wait ),
			default => SourceFailure::not_charged( 'sitechorus_source_failed', __( 'DeepL refused the request, so nothing was translated.', 'sitechorus' ), false, array( 'reason' => SourceFailure::REASON_REFUSED ) + $details ),
		};
	}

	/**
	 * The failure of a request that got no answer: one that never left is
	 * retried; a translation that timed out or broke after it was sent may
	 * have been translated and counted, so it is unclear.
	 *
	 * @param WP_Error $error       The error.
	 * @param bool     $translating Whether the request translated texts.
	 * @return SourceFailure
	 */
	public static function failure_of_error( WP_Error $error, bool $translating ): SourceFailure {
		if ( $translating && Client::may_have_arrived( $error ) ) {
			return SourceFailure::unclear( __( 'The connection to DeepL timed out or broke after the texts were sent. They may have been translated and counted against your DeepL plan, so they are not sent again.', 'sitechorus' ) );
		}

		return SourceFailure::not_charged( 'sitechorus_source_failed', __( 'SiteChorus could not reach DeepL, so nothing was sent.', 'sitechorus' ), true, array( 'reason' => SourceFailure::REASON_NO_ANSWER ) );
	}

	/**
	 * "480,000 characters".
	 *
	 * @param int $characters Characters.
	 * @return string
	 */
	public static function characters( int $characters ): string {
		/* translators: %s: Number of characters. */
		return sprintf( _n( '%s character', '%s characters', $characters, 'sitechorus' ), number_format_i18n( $characters ) );
	}

	/**
	 * The key to translate with, or the failure that says why there is
	 * none. A key DeepL refused is not sent again.
	 *
	 * @return string
	 * @throws SourceFailure When there is no usable key.
	 */
	private function usable_key(): string {
		$state = $this->account->state();
		$key   = $this->account->key();

		if ( Account::KEY_REFUSED === $state ) {
			$failure = SourceFailure::not_charged( 'sitechorus_source_failed', __( 'DeepL no longer accepts the saved key.', 'sitechorus' ), false, array( 'reason' => SourceFailure::REASON_REFUSED ) );
			throw $failure;
		}

		if ( null === $key ) {
			$failure = SourceFailure::not_charged( 'sitechorus_source_unavailable', '' === $this->problem_sentence() ? __( 'No DeepL key is saved.', 'sitechorus' ) : $this->problem_sentence(), false, array( 'reason' => Account::KEY_NONE === $state ? self::REASON_NO_KEY : self::REASON_KEY_UNREADABLE ) );
			throw $failure;
		}

		return $key;
	}

	/**
	 * The request for a chunk: DeepL's codes of the languages, the glossary
	 * (made or changed first when needed) and the body.
	 *
	 * @param string           $key   Key.
	 * @param TranslationBatch $batch Parts.
	 * @return array{body:array<string,mixed>,pair:array{0:string,1:string}|null}
	 * @throws SourceFailure When DeepL does not translate into the language, or the glossary could not be prepared.
	 */
	private function plan( string $key, TranslationBatch $batch ): array {
		$document  = $batch->document;
		$registry  = $this->editions ?? new EditionRegistry();
		$target_id = is_string( $document['target_edition'] ?? null ) ? $document['target_edition'] : '';
		$edition   = $registry->find( $target_id );
		$tag       = is_string( $document['target_language'] ?? null ) ? $document['target_language'] : '';
		$languages = $this->account->languages();
		$targets   = null === $languages ? array() : array_column( $languages['target'], 'code' );
		$sources   = null === $languages ? array() : array_column( $languages['source'], 'code' );
		$target    = null === $languages ? LanguageCodes::target( $tag, null === $edition ? '' : $edition->locale, self::DEFAULT_TARGETS ) : LanguageCodes::target( $tag, null === $edition ? '' : $edition->locale, $targets );

		if ( null === $target ) {
			$failure = SourceFailure::not_charged(
				'sitechorus_unsupported_language',
				/* translators: %s: Language name. */
				sprintf( __( 'DeepL does not translate into %s, so nothing was sent.', 'sitechorus' ), null === $edition ? $tag : $edition->name ),
				false,
				array( 'editions' => array( $target_id ) )
			);
			throw $failure;
		}

		$from     = is_string( $document['source_language'] ?? null ) ? $document['source_language'] : '';
		$source   = array() === $sources ? strtoupper( LanguageCodes::base( $from ) ) : LanguageCodes::source( $from, $sources );
		$source   = '' === $source ? null : $source;
		$features = Notes::features( $target, $source, $languages );
		$glossary = null;
		$pair     = null;

		// The glossary's terms are in the main language, so only originals in it get one.
		if ( null !== $source && $features['glossary'] && $this->from_main_language( $document, $registry ) ) {
			$pair     = array( LanguageCodes::base( $source ), LanguageCodes::base( $target ) );
			$glossary = $this->glossaries->id_for( $key, $pair[0], $pair[1], Glossaries::entries( is_array( $document['glossary'] ?? null ) ? $document['glossary'] : array() ) );
			$pair     = null === $glossary ? null : $pair;
		}

		return array(
			'body' => Request::body( $batch, $target, $source, $glossary, $features['instructions'], $features['formality'] ),
			'pair' => $pair,
		);
	}

	/**
	 * Whether a batch translates from the main language: the source edition
	 * is the main one and the text is in its language (theme and plugin
	 * texts are in English whatever the main language is).
	 *
	 * @param array<string,mixed> $document Batch document.
	 * @param EditionRegistry     $registry Languages.
	 * @return bool
	 */
	private function from_main_language( array $document, EditionRegistry $registry ): bool {
		$main = $registry->main();

		return ( $document['source_edition'] ?? null ) === $main->id && LanguageCodes::base( (string) ( $document['source_language'] ?? '' ) ) === LanguageCodes::base( $main->language );
	}

	/**
	 * Ask DeepL for the plan's use once and store it. Only a refused key
	 * changes the readiness; no answer or another error leaves the stored
	 * state, and the allowance unknown.
	 *
	 * DeepL is asked at most once a minute per site
	 * (`USAGE_REUSE_SECONDS`): an answer of the last minute, also the one
	 * that saving or testing the key got, is reused with the characters
	 * this site had translated since added, and a try that got no
	 * answer waits the minute out too, so a slow DeepL never holds every
	 * estimate up. Saving a key and the card's Test always ask.
	 */
	private function check_usage(): void {
		$this->allowance = null;
		$key             = $this->account->key();

		if ( null === $key ) {
			return;
		}

		$stored = $this->account->usage();

		if ( null !== $stored && self::is_recent( $stored['checked_at'] ) ) {
			// What this site had translated since that answer is used too.
			$this->allowance = self::allowance_of( $stored['used'] + $stored['spent'], $stored['limit'], $stored['checked_at'] );
			return;
		}

		if ( self::is_recent( $this->account->usage_asked_at() ) ) {
			return;
		}

		$this->account->note_usage_asked();
		$usage = $this->client->request( $key, 'GET', '/v2/usage' );

		if ( $usage instanceof WP_Error ) {
			return;
		}

		if ( 403 === $usage['status'] || 401 === $usage['status'] ) {
			$this->account->mark_refused();
			return;
		}

		$found = 200 === $usage['status'] ? self::usage_of( $usage['data'] ) : null;

		if ( null === $found ) {
			return;
		}

		$this->account->store_usage( $found['used'], $found['limit'] );

		if ( null === $this->account->languages() ) {
			$languages = $this->read_languages( $key );

			if ( null !== $languages ) {
				$this->account->store_languages( $languages );
			}
		}

		$this->allowance = self::allowance_of( $found['used'], $found['limit'], $found['checked_at'] );
	}

	/**
	 * Whether a time is less than `USAGE_REUSE_SECONDS` ago.
	 *
	 * @param string $at ISO 8601 time, '' for never.
	 * @return bool
	 */
	private static function is_recent( string $at ): bool {
		$time = '' === $at ? false : strtotime( $at );

		if ( false === $time ) {
			return false;
		}

		$age = time() - $time;

		return $age >= 0 && $age < self::USAGE_REUSE_SECONDS;
	}

	/**
	 * What is left on a plan with a real limit; null for a plan without one.
	 *
	 * @param int    $used       Characters used.
	 * @param int    $limit      The plan's limit.
	 * @param string $checked_at When DeepL said so.
	 * @return array{used:int,limit:int,left:int,unit:string,checked_at:string}|null
	 */
	private static function allowance_of( int $used, int $limit, string $checked_at ): ?array {
		if ( ! Account::has_limit( $limit ) ) {
			return null;
		}

		return array(
			'used'       => $used,
			'limit'      => $limit,
			'left'       => max( 0, $limit - $used ),
			'unit'       => 'characters',
			'checked_at' => $checked_at,
		);
	}

	/**
	 * The plan's use in DeepL's usage answer: the characters used in the
	 * current billing period and its limit (DeepL answers 10^12 when no
	 * limit is set). A paid key may have a limit of its own
	 * (`api_key_character_limit`); the one that leaves less counts.
	 *
	 * @param mixed $data Answer.
	 * @return array{used:int,limit:int,checked_at:string}|null
	 */
	private static function usage_of( mixed $data ): ?array {
		if ( ! is_array( $data ) || ! is_numeric( $data['character_count'] ?? null ) || ! is_numeric( $data['character_limit'] ?? null ) ) {
			return null;
		}

		$used  = (int) $data['character_count'];
		$limit = (int) $data['character_limit'];

		if ( is_numeric( $data['api_key_character_count'] ?? null ) && is_numeric( $data['api_key_character_limit'] ?? null ) && Account::has_limit( (int) $data['api_key_character_limit'] ) ) {
			$key_used  = (int) $data['api_key_character_count'];
			$key_limit = (int) $data['api_key_character_limit'];

			if ( ! Account::has_limit( $limit ) || $key_limit - $key_used < $limit - $used ) {
				$used  = $key_used;
				$limit = $key_limit;
			}
		}

		return array(
			'used'       => $used,
			'limit'      => $limit,
			'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
	}

	/**
	 * DeepL's languages, read with a key; null when DeepL did not answer.
	 *
	 * @param string $key Key.
	 * @return Languages|null
	 */
	private function read_languages( string $key ): ?array {
		return Notes::read_languages( $this->client, $key );
	}

	/**
	 * The lowercase base codes of the stored target languages, or null
	 * while none are stored.
	 *
	 * @return list<string>|null
	 */
	private function target_bases(): ?array {
		$languages = $this->account->languages();

		if ( null === $languages || Account::KEY_NONE === $this->account->state() ) {
			return null;
		}

		return array_values( array_unique( array_map( static fn ( array $language ): string => LanguageCodes::base( $language['code'] ), $languages['target'] ) ) );
	}

	/**
	 * Remember a refused key, so later runs are refused before they start.
	 *
	 * @param SourceFailure $failure Failure.
	 */
	private function note_refusal( SourceFailure $failure ): void {
		$status = $failure->details['status'] ?? null;

		if ( 403 === $status || 401 === $status ) {
			$this->account->mark_refused();
		}
	}

	/**
	 * Refuse a key with `sitechorus_deepl_key_invalid` on the field `api_key`.
	 *
	 * @param string $message Sentence.
	 * @return never
	 * @throws ServiceError Always.
	 */
	private static function key_refused( string $message ): never {
		$refusal = ServiceError::validation(
			array(
				array(
					'code'    => 'sitechorus_deepl_key_invalid',
					'field'   => 'api_key',
					'message' => $message,
				),
			)
		);
		throw $refusal;
	}

	/**
	 * Refuse with `sitechorus_deepl_unreachable`: DeepL did not answer.
	 *
	 * @return never
	 * @throws ServiceError Always.
	 */
	private static function unreachable(): never {
		$refusal = ServiceError::refused( 'sitechorus_deepl_unreachable', __( 'DeepL did not answer. Try again in a minute.', 'sitechorus' ), array( 'source' => self::ID ) );
		throw $refusal;
	}

	/**
	 * Activity: "added a DeepL key", "replaced the DeepL key", "removed the
	 * DeepL key". Never the key.
	 *
	 * @param Actor  $actor  Who changed it.
	 * @param string $change `added`, `replaced` or `removed`.
	 */
	private static function record_key_change( Actor $actor, string $change ): void {
		// The log names who did it in front of the sentence (`Labels::activity_sentence()`), so it starts with its verb.
		( new ActivityLog() )->record(
			$actor,
			'source_key_changed',
			match ( $change ) {
				'replaced' => __( 'Replaced the DeepL key.', 'sitechorus' ),
				'removed' => __( 'Removed the DeepL key.', 'sitechorus' ),
				default => __( 'Added a DeepL key.', 'sitechorus' ),
			},
			null,
			'',
			'',
			array(
				'source' => self::ID,
				'change' => $change,
			)
		);
	}
}
