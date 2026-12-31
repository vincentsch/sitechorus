<?php
/**
 * Translating with UnSpar.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\UnSpar;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\Estimate;
use SiteChorus\Sources\KeyedSource;
use SiteChorus\Sources\RemoteEstimate;
use SiteChorus\Sources\RemoteJob;
use SiteChorus\Sources\RemoteJobSource;
use SiteChorus\Sources\RemoteRequests;
use SiteChorus\Sources\SourceCapabilities;
use SiteChorus\Sources\SourceFailure;
use SiteChorus\Sources\SourceReadiness;
use SiteChorus\Sources\Submission;
use SiteChorus\Sources\TranslationBatch;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Support\ServiceError;

/**
 * UnSpar (`unspar`): an optional translation service the site connects
 * by OAuth or with a team API key. Paid in UnSpar credits.
 *
 * Readiness without `$verify` uses the stored facts only; with it (a
 * source test) it reads `whoami` and the site record and stores them.
 * Reasons: `not_connected`, `connection_ended` (the stored `why` says
 * `expired`, `revoked` or `secrets_unreadable`) and `other_site` (the
 * connection was made for another site address, such as the original of
 * a copied site). A connected UnSpar is ready also with no credits, so
 * an estimate can say what is missing.
 *
 * Runs translate with it as asynchronous UnSpar jobs (`RemoteJobSource`):
 * an estimate asks UnSpar for the price of each request (`POST
 * /translation-jobs/estimate`), the runner submits one request at a time
 * with an `Idempotency-Key`, polls it and applies each batch as soon as it
 * is complete. The per-batch `estimate()` stays local: the words, and the
 * credits approximated with the last rate UnSpar reported for the
 * quality, or no cost before the first estimate; it is used only where no
 * request is allowed, such as the Overview on page load.
 *
 * @phpstan-import-type RemoteBatch from RemoteJob
 * @phpstan-import-type RemotePart from RemoteJob
 */
final class UnSparSource implements RemoteJobSource, KeyedSource {

	public const ID = 'unspar';

	public const QUALITIES = array( 'economy', 'standard' );

	public const DEFAULT_QUALITY = 'economy';

	/**
	 * Whether texts UnSpar sent at one quality may fill parts of a run at
	 * another. Standard's texts may fill an Economy run: they are at least
	 * as good and already paid for. Economy's never fill a Standard run,
	 * which is paid for its review pass. A quality that is not known, such
	 * as that of a run that kept none, counts as the default.
	 *
	 * @param string|null $received_at The quality of the run that received the texts.
	 * @param string      $run_at      The quality of the run that would use them.
	 * @return bool
	 */
	public static function texts_fit( ?string $received_at, string $run_at ): bool {
		$rank = array_flip( self::QUALITIES );

		return ( $rank[ $received_at ?? '' ] ?? $rank[ self::DEFAULT_QUALITY ] ) >= ( $rank[ $run_at ] ?? $rank[ self::DEFAULT_QUALITY ] );
	}

	/**
	 * Base languages UnSpar translates, with any region.
	 */
	public const LANGUAGES = array( 'en', 'de', 'es', 'fr', 'it', 'nl', 'pt', 'pl' );

	/**
	 * UnSpar's limits per request and per part, and the most bytes of JSON
	 * one request body may have (`bytes`). UnSpar documents no body size;
	 * the limit comes from its web server, so the budget stays under the
	 * 1 MiB nginx accepts by default, and a request still refused as too
	 * large is split while the run is estimated.
	 */
	public const LIMITS = array(
		'batches'    => 200,
		'segments'   => 5000,
		'words'      => 250000,
		'bytes'      => 1000000,
		'characters' => 20000,
		'context'    => 4000,
	);

	/**
	 * Most characters of a batch's notes UnSpar accepts. The lines of the
	 * longest notes, with 1,000 characters of instructions
	 * (`Settings::INSTRUCTIONS_LIMIT`), stay well within it.
	 */
	private const NOTES_LIMIT = 2000;

	public const REASON_NOT_CONNECTED    = 'not_connected';
	public const REASON_CONNECTION_ENDED = 'connection_ended';
	public const REASON_OTHER_SITE       = 'other_site';

	/**
	 * The stored connection.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * The service behind a real check.
	 *
	 * @var UnSparService|null
	 */
	private ?UnSparService $service;

	/**
	 * The client, made when the source first calls UnSpar.
	 *
	 * @var Client|null
	 */
	private ?Client $client;

	/**
	 * Create the source.
	 *
	 * @param Connection|null    $connection Stored connection.
	 * @param SettingsStore|null $settings   Settings.
	 * @param UnSparService|null $service    Service for the real check.
	 * @param Client|null        $client     UnSpar client.
	 */
	public function __construct( ?Connection $connection = null, ?SettingsStore $settings = null, ?UnSparService $service = null, ?Client $client = null ) {
		$this->connection = $connection ?? new Connection();
		$this->settings   = $settings ?? new SettingsStore();
		$this->service    = $service;
		$this->client     = $client;
	}

	/**
	 * Stable ID.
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
		return 'UnSpar';
	}

	/**
	 * What the source can do.
	 *
	 * @return SourceCapabilities
	 */
	public function capabilities(): SourceCapabilities {
		return new SourceCapabilities( self::LANGUAGES, null, true, true, self::LIMITS['batches'], self::LIMITS['characters'], true, true, 'credits', true, true );
	}

	/**
	 * Whether UnSpar can be used. With `$verify` the real check runs first
	 * (it reads `whoami` and the site record); when UnSpar does not answer,
	 * the stored facts count.
	 *
	 * @param bool $verify Whether to run the check, which contacts UnSpar.
	 * @return SourceReadiness
	 */
	public function is_ready( bool $verify = false ): SourceReadiness {
		// Not connected, ended or not answering: the stored state says which.
		if ( $verify ) {
			( $this->service ?? new UnSparService() )->try_check();
		}

		return self::readiness( $this->connection );
	}

	/**
	 * The readiness from the stored connection alone.
	 *
	 * @param Connection $connection Stored connection.
	 * @return SourceReadiness
	 */
	public static function readiness( Connection $connection ): SourceReadiness {
		$stored     = $connection->connection();
		$checked_at = $connection->facts()['checked_at'] ?? null;
		$checked_at = '' === $checked_at ? null : $checked_at;

		if ( null === $stored ) {
			return null === $connection->ended()
				? new SourceReadiness( false, self::REASON_NOT_CONNECTED, self::next_step_for( self::REASON_NOT_CONNECTED ) )
				: new SourceReadiness( false, self::REASON_CONNECTION_ENDED, self::next_step_for( self::REASON_CONNECTION_ENDED ), $checked_at );
		}

		if ( ! Connection::belongs_here( $stored ) ) {
			return new SourceReadiness( false, self::REASON_OTHER_SITE, self::next_step_for( self::REASON_OTHER_SITE ), $checked_at );
		}

		return new SourceReadiness( true, '', '', $checked_at );
	}

	/**
	 * Why UnSpar cannot be used now, in one sentence, from the stored
	 * connection: "The UnSpar connection ended because it was not used for
	 * 30 days."; empty when it is ready.
	 *
	 * @return string
	 */
	public function problem_sentence(): string {
		$stored = $this->connection->connection();

		if ( null === $stored ) {
			$ended = $this->connection->ended();

			return null === $ended ? __( 'UnSpar is not connected.', 'sitechorus' ) : self::ended_sentence( $ended );
		}

		return Connection::belongs_here( $stored ) ? '' : self::other_site_sentence( $stored['site_url'] );
	}

	/**
	 * Connect with a team API key, which replaces any connection (the key
	 * is checked with UnSpar first). UnSpar's key is not removed this way:
	 * disconnecting ends the connection in UnSpar too.
	 *
	 * @param Actor       $actor   Who connects.
	 * @param string|null $key     Team API key; null is refused.
	 * @param bool        $dry_run Only check the input.
	 * @throws ServiceError When the key is missing, refused, or UnSpar did not answer.
	 */
	public function change_key( Actor $actor, ?string $key, bool $dry_run ): void {
		if ( null === $key ) {
			$refusal = ServiceError::validation(
				array(
					array(
						'code'    => 'sitechorus_invalid_setting',
						'field'   => 'api_key',
						'message' => __( 'UnSpar\'s key is not removed this way. Disconnect UnSpar instead.', 'sitechorus' ),
					),
				)
			);
			throw $refusal;
		}

		( $this->service ?? new UnSparService() )->connect_with_key( $actor, $key, $dry_run );
	}

	/**
	 * What connecting with a team key did, in the words the connection
	 * logs: "Connected UnSpar (Birkenhof) with a team key."; on a dry run,
	 * which contacts nobody and so knows no team, "Would connect UnSpar with
	 * a team key.".
	 *
	 * @param string|null $key     The key sent (UnSpar takes no removal here).
	 * @param bool        $dry_run Whether the change was only checked.
	 * @return string
	 */
	public function key_change_sentence( ?string $key, bool $dry_run ): string {
		unset( $key );
		$team = $this->connection->facts()['team'] ?? null;

		if ( $dry_run || null === $team ) {
			return $dry_run ? __( 'Would connect UnSpar with a team key.', 'sitechorus' ) : __( 'Connected UnSpar with a team key.', 'sitechorus' );
		}

		/* translators: %s: UnSpar team name. */
		return sprintf( __( 'Connected UnSpar (%s) with a team key.', 'sitechorus' ), $team );
	}

	/**
	 * The source test's check: it reads the team and the site record from
	 * UnSpar and stores them. A refusal turns the connection's state; no
	 * answer is said as such.
	 *
	 * @return string|null Always null: the readiness says the rest.
	 * @throws ServiceError When UnSpar did not answer.
	 */
	public function check_key(): ?string {
		( $this->service ?? new UnSparService() )->verify();

		return null;
	}

	/**
	 * "Connect again", for "Needs attention".
	 *
	 * @return array{label:string,api:string}
	 */
	public function repair_action(): array {
		return array(
			'label' => __( 'Connect again', 'sitechorus' ),
			'api'   => 'POST /sources/unspar/connect',
		);
	}

	/**
	 * UnSpar's estimates say what is missing in credits themselves.
	 *
	 * @return array{used:int,limit:int,left:int,unit:string,checked_at:string}|null Always null.
	 */
	public function allowance(): ?array {
		return null;
	}

	/**
	 * The next step of a readiness reason.
	 *
	 * @param string $reason Reason.
	 * @return string
	 */
	public static function next_step_for( string $reason ): string {
		return match ( $reason ) {
			self::REASON_CONNECTION_ENDED => __( 'Connect again in Translation sources.', 'sitechorus' ),
			self::REASON_OTHER_SITE       => __( 'Connect again for this site.', 'sitechorus' ),
			default                       => __( 'Connect UnSpar in Translation sources.', 'sitechorus' ),
		};
	}

	/**
	 * Why a connection ended, in a sentence.
	 *
	 * @param array{why:string,kind:string,at:string} $ended How it ended.
	 * @return string
	 */
	public static function ended_sentence( array $ended ): string {
		if ( Connection::ENDED_SECRETS === $ended['why'] ) {
			return __( 'SiteChorus can no longer read the saved UnSpar connection, probably because the site\'s security keys changed. Connect again.', 'sitechorus' );
		}

		if ( Connection::KIND_KEY === $ended['kind'] ) {
			return __( 'UnSpar no longer accepts the saved key.', 'sitechorus' );
		}

		return Connection::ENDED_EXPIRED === $ended['why']
			? __( 'The UnSpar connection ended because it was not used for 30 days.', 'sitechorus' )
			: __( 'The UnSpar connection was ended in UnSpar.', 'sitechorus' );
	}

	/**
	 * Why a connection ended, after "The UnSpar connection ended." on the
	 * card: "It was not used for 30 days." / "It was disconnected in
	 * UnSpar." (`ux.md` 7.6). A key or unreadable secrets keep their own
	 * sentence.
	 *
	 * @param array{why:string,kind:string,at:string} $ended How it ended.
	 * @return string
	 */
	public static function ended_reason( array $ended ): string {
		if ( Connection::ENDED_SECRETS === $ended['why'] || Connection::KIND_KEY === $ended['kind'] ) {
			return self::ended_sentence( $ended );
		}

		return Connection::ENDED_EXPIRED === $ended['why']
			? __( 'It was not used for 30 days.', 'sitechorus' )
			: __( 'It was disconnected in UnSpar.', 'sitechorus' );
	}

	/**
	 * "This connection belongs to example.com. Connect again for this site."
	 *
	 * @param string $site_url Address the connection was made for.
	 * @return string
	 */
	public static function other_site_sentence( string $site_url ): string {
		/* translators: %s: Address of the site the connection was made for, such as "example.com". */
		return sprintf( __( 'This connection belongs to %s. Connect again for this site.', 'sitechorus' ), self::readable_site( $site_url ) );
	}

	/**
	 * The address a connection was made for, as people read it: its host,
	 * port and path, without the scheme or a trailing slash ("example.com",
	 * "staging.example.com:8080/blog").
	 *
	 * @param string $site_url Address the connection was made for.
	 * @return string
	 */
	public static function readable_site( string $site_url ): string {
		$parts = wp_parse_url( $site_url );

		return is_array( $parts ) ? (string) ( $parts['host'] ?? $site_url ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . untrailingslashit( (string) ( $parts['path'] ?? '' ) ) : $site_url;
	}

	/**
	 * The quality runs use: the stored setting, else economy.
	 *
	 * @return string
	 */
	public function quality(): string {
		return $this->settings->get()->quality( self::ID ) ?? self::DEFAULT_QUALITY;
	}

	/**
	 * What `GET /sources` adds for UnSpar, from stored facts only: the
	 * team, credits, free words, this month's usage, the quality and the
	 * connection (who connected it in WordPress, when it was approved and
	 * ends, the site address it belongs to, and how it ended).
	 *
	 * @return array<string,mixed>
	 */
	public function details(): array {
		$facts      = $this->connection->facts();
		$stored     = $this->connection->connection();
		$ended      = $this->connection->ended();
		$connection = null;

		if ( null !== $stored ) {
			$user       = $stored['user_id'] > 0 ? get_userdata( $stored['user_id'] ) : false;
			$connection = array(
				'kind'        => $stored['kind'],
				'approved_by' => array(
					'id'   => $stored['user_id'],
					'name' => false === $user ? null : $user->display_name,
				),
				'approved_at' => $stored['approved_at'] ?? ( '' === $stored['connected_at'] ? null : $stored['connected_at'] ),
				'expires_at'  => Connection::KIND_OAUTH === $stored['kind'] ? $stored['expires_at'] : null,
				'site_url'    => $stored['site_url'],
				'ended'       => null,
			);
		} elseif ( null !== $ended ) {
			$connection = array(
				'kind'        => $ended['kind'],
				'approved_by' => null,
				'approved_at' => null,
				'expires_at'  => null,
				'site_url'    => null,
				'ended'       => array(
					'why' => $ended['why'],
					'at'  => '' === $ended['at'] ? null : $ended['at'],
				),
			);
		}//end if

		return array(
			'team'             => $facts['team'] ?? null,
			'credits'          => $facts['credits'] ?? null,
			'allowance_words'  => null === $facts || null === $facts['allowance_left'] ? null : array(
				'left'  => $facts['allowance_left'],
				'total' => (int) $facts['allowance_total'],
			),
			'allowance_state'  => $facts['allowance_state'] ?? null,
			'usage_this_month' => null === $facts || null === $facts['usage_words'] ? null : array(
				'words'   => $facts['usage_words'],
				'credits' => (int) $facts['usage_credits'],
			),
			'quality'          => $this->quality(),
			'connection'       => $connection,
		);
	}

	/**
	 * Whether UnSpar translates into or from a language tag: its base
	 * language is one UnSpar knows, with any region.
	 *
	 * @param string $tag Language tag, such as `de-AT`.
	 * @return bool
	 */
	public static function translates( string $tag ): bool {
		$base = strtolower( (string) strtok( str_replace( '_', '-', $tag ), '-' ) );

		return in_array( $base, self::LANGUAGES, true );
	}

	/**
	 * UnSpar's description in the Translate dialog (`ux.md` 7.9): a paid
	 * service of its own, free to start, with Standard's review pass. A
	 * connected team whose free start UnSpar holds for review, or that gets
	 * none, is not told it is free to start.
	 *
	 * @param string|null $allowance_state The free start's state, null when unknown.
	 * @param bool        $connected       Whether UnSpar is connected.
	 * @return string
	 */
	public static function help( ?string $allowance_state, bool $connected ): string {
		if ( $connected && in_array( $allowance_state, array( Connection::ALLOWANCE_UNDER_REVIEW, Connection::ALLOWANCE_NONE ), true ) ) {
			return __( 'Paid service by UnSpar. A review pass with Standard. Translates and keeps translations up to date, with your glossary and translation memory.', 'sitechorus' );
		}

		return __( 'Paid service by UnSpar, free to start. A review pass with Standard. Translates and keeps translations up to date, with your glossary and translation memory.', 'sitechorus' );
	}

	/**
	 * "Your free start is being checked.", with what that means and the
	 * purchase as the way to translate now.
	 *
	 * @return string
	 */
	public static function free_start_review_sentence(): string {
		return __( 'Your free start is being checked. UnSpar checks some new sign-ups before it grants the free words; until then, buy credits to translate now, or ask UnSpar\'s support to finish the check.', 'sitechorus' );
	}

	/**
	 * "UnSpar does not translate into Basque yet, so Basque is left out of
	 * this run."
	 *
	 * @param array $names Names of the languages left out.
	 * @phpstan-param list<string> $names
	 * @return string
	 */
	public static function left_out_sentence( array $names ): string {
		$list = self::name_list( $names );

		/* translators: 1: Language names, such as "Basque", 2: The same language names. */
		return sprintf( _n( 'UnSpar does not translate into %1$s yet, so %2$s is left out of this run.', 'UnSpar does not translate into %1$s yet, so %2$s are left out of this run.', count( $names ), 'sitechorus' ), $list, $list );
	}

	/**
	 * "UnSpar does not translate into Finnish yet. It translates into
	 * English, German, Spanish, French, Italian, Dutch, Portuguese and
	 * Polish."
	 *
	 * @param array $names Names of the languages it does not translate into.
	 * @phpstan-param list<string> $names
	 * @return string
	 */
	public static function unsupported_sentence( array $names ): string {
		$known = array(
			__( 'English', 'sitechorus' ),
			__( 'German', 'sitechorus' ),
			__( 'Spanish', 'sitechorus' ),
			__( 'French', 'sitechorus' ),
			__( 'Italian', 'sitechorus' ),
			__( 'Dutch', 'sitechorus' ),
			__( 'Portuguese', 'sitechorus' ),
			__( 'Polish', 'sitechorus' ),
		);

		return sprintf(
			/* translators: 1: Language names, such as "Finnish", 2: The languages UnSpar translates into, such as "English, German and French". */
			__( 'UnSpar does not translate into %1$s yet. It translates into %2$s.', 'sitechorus' ),
			self::name_list( $names ),
			self::name_list( $known )
		);
	}

	/**
	 * Names as one phrase: "English", "English and French", "English, French
	 * and Dutch".
	 *
	 * @param array $names Names.
	 * @phpstan-param list<string> $names
	 * @return string
	 */
	private static function name_list( array $names ): string {
		$last = array_pop( $names );

		if ( array() === $names ) {
			return (string) $last;
		}

		/* translators: 1: Names separated by commas, such as "English, German", 2: The last name, such as "French". */
		return sprintf( __( '%1$s and %2$s', 'sitechorus' ), implode( __( ', ', 'sitechorus' ), $names ), (string) $last );
	}

	/**
	 * UnSpar's limits per request and per part.
	 *
	 * @return array{batches:int,segments:int,words:int,bytes:int,characters:int,context:int}
	 */
	public function request_limits(): array {
		return self::LIMITS;
	}

	/**
	 * The bytes of one batch in a request body: its `batches` entry
	 * encoded exactly as every body is sent (`Client::encode()`).
	 *
	 * @param TranslationBatch $batch Batch.
	 * @return int
	 */
	public function batch_bytes( TranslationBatch $batch ): int {
		return strlen( Client::encode( self::batch_payload( $batch ) ) );
	}

	/**
	 * A run may choose its quality.
	 *
	 * @return array<string,list<string>>
	 */
	public function run_options(): array {
		return array( 'quality' => self::QUALITIES );
	}

	/**
	 * Without a choice, runs use the quality of the source card.
	 *
	 * @return array<string,string>
	 */
	public function default_run_options(): array {
		return array( 'quality' => $this->quality() );
	}

	/**
	 * The words and parts that would be sent, and the credits approximated
	 * with the last rate UnSpar reported for the site's quality (no cost
	 * before the first estimate). Never contacts UnSpar.
	 *
	 * @param TranslationBatch $batch Parts.
	 * @return Estimate
	 */
	public function estimate( TranslationBatch $batch ): Estimate {
		$credits = $this->approximate_credits( $batch->words() );

		return new Estimate( $batch->words(), count( $batch->keys() ), null === $credits ? null : (float) $credits, 'credits', true );
	}

	/**
	 * Credits for so many words at the last rate UnSpar reported, rounded
	 * up once; null before the first estimate. Never contacts UnSpar, and
	 * says nothing about memory or free words: it is an approximation.
	 *
	 * @param int         $words   Words.
	 * @param string|null $quality Quality, the site's when null.
	 * @return int|null
	 */
	public function approximate_credits( int $words, ?string $quality = null ): ?int {
		return RemoteEstimate::credits_for( $words, $this->connection->rate( $quality ?? $this->quality() ) );
	}

	/**
	 * Price the batches at UnSpar: one `POST /translation-jobs/estimate`
	 * per request (usually one), the requests grouped within UnSpar's
	 * limits and the byte budget. Each request is priced as if the whole
	 * free allowance were left, so the later requests of a run are
	 * adjusted for the free words the earlier ones use.
	 *
	 * With `$split`, a request answered with 413 (UnSpar's web server took
	 * no body that large, so nothing was accepted or charged) is replaced
	 * by its two halves, in order, asked for in turn; a single batch
	 * answered with 413 is left out (`too_large`). A body that got 413 is
	 * never sent again.
	 *
	 * @param array                $batches Batches.
	 * @phpstan-param list<TranslationBatch> $batches
	 * @param array<string,string> $options Run options.
	 * @param bool                 $split   Whether a request refused as too large is split.
	 * @return RemoteEstimate
	 * @throws SourceFailure When UnSpar refused or did not answer.
	 */
	public function estimate_requests( array $batches, array $options, bool $split = false ): RemoteEstimate {
		$quality   = $this->option_quality( $options );
		$requests  = array();
		$rate      = null;
		$missing   = 0;
		$purchase  = null;
		$too_large = array();
		$queue     = RemoteRequests::group( $batches, self::LIMITS, array( $this, 'batch_bytes' ) );

		while ( array() !== $queue ) {
			$group    = array_shift( $queue );
			$response = $this->client()->api( 'POST', '/translation-jobs/estimate', $this->payload( $group, null, $quality ) );

			if ( $split && 413 === $response['status'] ) {
				if ( count( $group ) > 1 ) {
					$half = intdiv( count( $group ) + 1, 2 );
					array_unshift( $queue, array_slice( $group, 0, $half ), array_slice( $group, $half ) );
				} else {
					$too_large[] = $group[0]->id();
				}

				continue;
			}

			if ( 200 !== $response['status'] ) {
				$failure = $this->refusal( $response, $group );
				throw $failure;
			}

			$data = is_array( $response['data']['data'] ?? null ) ? $response['data']['data'] : array();
			$int  = static fn ( string $name ): int => is_int( $data[ $name ] ?? null ) ? $data[ $name ] : 0;

			$requests[] = array(
				'batches'        => array_map( static fn ( TranslationBatch $batch ): string => $batch->id(), $group ),
				'source_words'   => $int( 'source_words' ),
				'billable_words' => $int( 'billable_words' ),
				'free_words'     => $int( 'allowance_words_applied' ),
				'credits'        => $int( 'credits_after_allowance' ),
				'estimate_id'    => is_string( $data['estimate_id'] ?? null ) ? $data['estimate_id'] : '',
				'expires_at'     => is_string( $data['expires_at'] ?? null ) ? gmdate( 'Y-m-d H:i:s', (int) strtotime( $data['expires_at'] ) ) : gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
				'fingerprint'    => self::fingerprint( $this->request_body( $group, null, array( 'quality' => $quality ) ) ),
			);

			$missing += $int( 'credits_missing' );
			$quality  = is_string( $data['quality'] ?? null ) && in_array( $data['quality'], self::QUALITIES, true ) ? $data['quality'] : $quality;
			$rate     = self::rate_of( $data['rate'] ?? null ) ?? $rate;

			if ( is_array( $data['purchase'] ?? null ) && is_string( $data['purchase']['url'] ?? null ) ) {
				$purchase = $data['purchase']['url'];
			}
		}//end while

		if ( null !== $rate ) {
			$this->connection->store_rate( $quality, $rate );
		}

		$facts     = $this->connection->facts();
		$available = $facts['credits'] ?? null;
		$purchase  = null === $purchase ? null : self::with_return( $purchase );

		if ( null !== $purchase ) {
			$this->connection->store_purchase_url( $purchase );
		}

		$estimate = new RemoteEstimate( $requests, $available, $missing, $purchase, $quality, $rate, $facts['allowance_left'] ?? null, $too_large );

		return $estimate->with_shared_allowance();
	}

	/**
	 * The body of one `POST /translation-jobs`.
	 *
	 * @param array                $batches     Batches.
	 * @phpstan-param list<TranslationBatch> $batches
	 * @param string|null          $estimate_id UnSpar's estimate, null for none.
	 * @param array<string,string> $options     Run options.
	 * @return string
	 */
	public function request_body( array $batches, ?string $estimate_id, array $options ): string {
		return Client::encode( $this->payload( $batches, $estimate_id, $this->option_quality( $options ) ) );
	}

	/**
	 * Submit a request body with its key. A refused estimate (expired, made
	 * for other inputs, or exceeded) is `sitechorus_estimate_changed`, so
	 * the runner asks for a fresh one; missing credits are
	 * `sitechorus_insufficient_credits`; a key UnSpar knows with another
	 * body is an unclear outcome.
	 *
	 * @param string $body            Body.
	 * @param string $idempotency_key Key.
	 * @return RemoteJob
	 * @throws SourceFailure When UnSpar refused or did not answer.
	 */
	public function send_request( string $body, string $idempotency_key ): RemoteJob {
		$response = $this->client()->api( 'POST', '/translation-jobs', $body, $idempotency_key );

		if ( 200 === $response['status'] || 201 === $response['status'] ) {
			return self::job( $response['data'] );
		}

		$failure = $this->refusal( $response, array() );
		throw $failure;
	}

	/**
	 * Build and submit a request.
	 *
	 * @param array                $batches         Batches.
	 * @phpstan-param list<TranslationBatch> $batches
	 * @param string|null          $estimate_id     UnSpar's estimate, null for none.
	 * @param array<string,string> $options         Run options.
	 * @param string               $idempotency_key Key.
	 * @return RemoteJob
	 * @throws SourceFailure When UnSpar refused or did not answer.
	 */
	public function submit_request( array $batches, ?string $estimate_id, array $options, string $idempotency_key ): RemoteJob {
		return $this->send_request( $this->request_body( $batches, $estimate_id, $options ), $idempotency_key );
	}

	/**
	 * `GET /translation-jobs/{id}`.
	 *
	 * @param string $reference UnSpar's job ID.
	 * @return RemoteJob
	 * @throws SourceFailure When UnSpar refused, did not answer or no longer knows the job.
	 */
	public function poll_request( string $reference ): RemoteJob {
		$response = $this->client()->api( 'GET', '/translation-jobs/' . rawurlencode( $reference ) );

		if ( 200 === $response['status'] ) {
			return self::job( $response['data'] );
		}

		$failure = $this->refusal( $response, array() );
		throw $failure;
	}

	/**
	 * `POST /translation-jobs/{id}/cancel`.
	 *
	 * @param string $reference UnSpar's job ID.
	 * @return RemoteJob
	 * @throws SourceFailure When UnSpar refused, did not answer or no longer knows the job.
	 */
	public function cancel_request( string $reference ): RemoteJob {
		$response = $this->client()->api( 'POST', '/translation-jobs/' . rawurlencode( $reference ) . '/cancel', array(), wp_generate_uuid4() );

		if ( 200 === $response['status'] ) {
			return self::job( $response['data'] );
		}

		$failure = $this->refusal( $response, array() );
		throw $failure;
	}

	/**
	 * A request settled: read the account facts again (`whoami` and the
	 * site record), so the card shows what was charged.
	 */
	public function after_settlement(): void {
		( $this->service ?? new UnSparService() )->try_check();
	}

	/**
	 * Runs send batches only through the request methods.
	 *
	 * @param TranslationBatch $batch Parts.
	 * @return Submission
	 * @throws SourceFailure Always.
	 */
	public function submit( TranslationBatch $batch ): Submission {
		unset( $batch );

		return self::runs_only();
	}

	/**
	 * Runs read answers only through the request methods.
	 *
	 * @param string $reference Reference.
	 * @return Submission
	 * @throws SourceFailure Always.
	 */
	public function poll( string $reference ): Submission {
		unset( $reference );

		return self::runs_only();
	}

	/**
	 * Refuse a call outside the request methods.
	 *
	 * @return never
	 * @throws SourceFailure Always.
	 */
	private static function runs_only(): never {
		$failure = SourceFailure::not_charged( 'sitechorus_source_failed', __( 'UnSpar translates in translation runs only.', 'sitechorus' ), false, array( 'reason' => SourceFailure::REASON_REFUSED ) );
		throw $failure;
	}

	/**
	 * The client.
	 *
	 * @return Client
	 */
	private function client(): Client {
		$this->client ??= new Client( null, $this->connection );

		return $this->client;
	}

	/**
	 * The quality of the options, else the site's.
	 *
	 * @param array<string,string> $options Run options.
	 * @return string
	 */
	private function option_quality( array $options ): string {
		$quality = $options['quality'] ?? null;

		return is_string( $quality ) && in_array( $quality, self::QUALITIES, true ) ? $quality : $this->quality();
	}

	/**
	 * The body of an estimate or a submission.
	 *
	 * @param array       $batches     Batches.
	 * @phpstan-param list<TranslationBatch> $batches
	 * @param string|null $estimate_id UnSpar's estimate.
	 * @param string      $quality     Quality.
	 * @return array<string,mixed>
	 * @throws SourceFailure When there is no usable connection.
	 */
	private function payload( array $batches, ?string $estimate_id, string $quality ): array {
		$stored  = $this->client()->usable();
		$payload = array(
			'connected_site_id' => $stored['connected_site_id'],
			'quality'           => $quality,
		);

		if ( null !== $estimate_id && '' !== $estimate_id ) {
			$payload['estimate_id'] = $estimate_id;
		}

		$payload['batches'] = array_map( array( self::class, 'batch_payload' ), $batches );

		return $payload;
	}

	/**
	 * One batch in UnSpar's `sitechorus.segments.v1` shape: the parts with
	 * their context, the notes and the glossary the sync engine builds for
	 * every source. Locked parts never get here.
	 *
	 * @param TranslationBatch $batch Batch.
	 * @return array<string,mixed>
	 */
	private static function batch_payload( TranslationBatch $batch ): array {
		$document = $batch->document;
		$object   = is_array( $document['object'] ?? null ) ? $document['object'] : array();
		$segments = array();

		foreach ( is_array( $document['segments'] ?? null ) ? $document['segments'] : array() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$context = is_array( $item['context'] ?? null ) ? $item['context'] : array();
			$segment = array(
				'key'     => (string) ( $item['key'] ?? '' ),
				'hash'    => (string) ( $item['hash'] ?? '' ),
				'text'    => (string) ( $item['text'] ?? '' ),
				'context' => array(
					'before'     => self::context_side( $context['before'] ?? null ),
					'after'      => self::context_side( $context['after'] ?? null ),
					'field'      => is_string( $context['field'] ?? null ) && '' !== $context['field'] ? mb_substr( $context['field'], 0, 100 ) : null,
					'max_length' => is_int( $context['max_length'] ?? null ) && $context['max_length'] > 0 ? $context['max_length'] : null,
				),
			);

			if ( is_string( $item['existing_translation'] ?? null ) ) {
				$segment['existing_translation'] = $item['existing_translation'];
			}

			$segments[] = $segment;
		}//end foreach

		$glossary = array();

		foreach ( is_array( $document['glossary'] ?? null ) ? $document['glossary'] : array() as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['source'] ?? null ) && is_string( $entry['target'] ?? null ) ) {
				$glossary[] = array(
					'source' => $entry['source'],
					'target' => $entry['target'],
					'note'   => is_string( $entry['note'] ?? null ) && '' !== $entry['note'] ? $entry['note'] : null,
				);
			}
		}

		// The lines of the language's notes, as the batch carries them for every source; never the sentence for people.
		// They stay within the limit (`TranslationNotes::lines()`), which is only a last guard.
		$lines = TranslationNotes::of_batch( is_array( $document['notes'] ?? null ) ? $document['notes'] : array() );
		$notes = array() === $lines ? null : mb_substr( implode( ' ', $lines ), 0, self::NOTES_LIMIT );

		return array(
			'format'          => 'sitechorus.segments.v1',
			'batch_id'        => $batch->id(),
			'source_language' => (string) ( $document['source_language'] ?? '' ),
			'target_language' => (string) ( $document['target_language'] ?? '' ),
			'object'          => array_intersect_key( $object, array_flip( array( 'kind', 'id', 'type', 'taxonomy', 'url' ) ) ),
			'segments'        => $segments,
			'glossary'        => array_slice( $glossary, 0, 200 ),
			'notes'           => $notes,
		);
	}

	/**
	 * One context side, at most as long as UnSpar accepts.
	 *
	 * @param mixed $text Context.
	 * @return string|null
	 */
	private static function context_side( mixed $text ): ?string {
		return is_string( $text ) && '' !== $text ? mb_substr( $text, 0, self::LIMITS['context'] ) : null;
	}

	/**
	 * A request's fingerprint as estimated, so a submission can tell
	 * whether it carries exactly these batches.
	 *
	 * @param string $body Body without an estimate.
	 * @return string
	 */
	public static function fingerprint( string $body ): string {
		return hash( 'sha256', $body );
	}

	/**
	 * UnSpar's purchase address with `return_to`: the callback screen with
	 * `purchase=1`, which tells the purchase tab where the translation goes
	 * on.
	 *
	 * @param string $url Purchase address.
	 * @return string
	 */
	public static function with_return( string $url ): string {
		$back = add_query_arg(
			array(
				'page'     => OAuthFlow::CALLBACK_PAGE,
				'purchase' => '1',
			),
			admin_url( 'admin.php' )
		);

		return add_query_arg( 'return_to', rawurlencode( $back ), $url );
	}

	/**
	 * A rate of an answer.
	 *
	 * @param mixed $rate `rate`.
	 * @return array{credits:int,per_words:int}|null
	 */
	private static function rate_of( mixed $rate ): ?array {
		if ( ! is_array( $rate ) || ! is_int( $rate['credits'] ?? null ) || ! is_int( $rate['per_words'] ?? null ) || $rate['per_words'] < 1 ) {
			return null;
		}

		return array(
			'credits'   => $rate['credits'],
			'per_words' => $rate['per_words'],
		);
	}

	/**
	 * The failure of an answer UnSpar refused, in SiteChorus's codes. A 413
	 * (the web server's refusal of a body that large) is
	 * `sitechorus_source_failed` with `details.reason` `too_large`, never
	 * the generic refusal that asks to connect again.
	 *
	 * @param array $response Answer.
	 * @phpstan-param array{status:int,data:array<string,mixed>,headers:array<string,string>} $response
	 * @param array $batches  Batches of the request, for naming languages.
	 * @phpstan-param list<TranslationBatch> $batches
	 * @return SourceFailure
	 */
	private function refusal( array $response, array $batches ): SourceFailure {
		if ( 413 === $response['status'] ) {
			// UnSpar's web server took no body this large: a definite refusal, before UnSpar saw the request.
			return SourceFailure::not_charged(
				'sitechorus_source_failed',
				__( 'UnSpar did not accept a request this large, so these items were not translated and nothing was charged. Retry the failed items.', 'sitechorus' ),
				false,
				array(
					'reason' => SourceFailure::REASON_TOO_LARGE,
					'status' => 413,
				)
			);
		}

		$code = Client::error_code( $response );

		if ( 402 === $response['status'] || 'insufficient_credits' === $code ) {
			$purchase = $this->connection->purchase_url();

			return SourceFailure::not_charged(
				'sitechorus_insufficient_credits',
				__( 'Not enough credits when this item\'s turn came.', 'sitechorus' ),
				false,
				array(
					'unspar_code'  => 'insufficient_credits',
					'purchase_url' => $purchase,
					'unspar_url'   => ( new Address() )->url( '/dashboard' ),
				)
			);
		}

		if ( in_array( $code, array( 'estimate_expired', 'estimate_mismatch', 'estimate_exceeded' ), true ) ) {
			return SourceFailure::not_charged( 'sitechorus_estimate_changed', __( 'The price for these items rose since the estimate. Retry failed items to see the new price.', 'sitechorus' ), false, array( 'unspar_code' => $code ) );
		}

		if ( 'idempotency_conflict' === $code ) {
			return SourceFailure::unclear( __( 'The run was interrupted while this item was being sent to UnSpar, and UnSpar could not confirm what it received. It may have been translated and paid for, so it is not sent again. Retry the item to translate it anew.', 'sitechorus' ), array( 'unspar_code' => $code ) );
		}

		if ( 'connected_site_disconnected' === $code ) {
			return $this->client()->end_connection( Connection::ENDED_REVOKED );
		}

		if ( 'unsupported_language' === $code ) {
			$names = array();

			foreach ( $batches as $batch ) {
				$tag = (string) ( $batch->document['target_language'] ?? '' );

				if ( ! self::translates( $tag ) ) {
					$names[ $tag ] = self::language_name( $batch );
				}
			}

			return SourceFailure::not_charged( 'sitechorus_unsupported_language', self::unsupported_sentence( array() === $names ? array( __( 'this language', 'sitechorus' ) ) : array_values( $names ) ), false, array( 'unspar_code' => $code ) );
		}

		if ( 404 === $response['status'] && array() === $batches ) {
			return SourceFailure::unclear( __( 'UnSpar no longer knows this request, so what it translated cannot be collected. Retry the item to translate it anew.', 'sitechorus' ), array( 'reason' => 'not_found' ) );
		}

		return Client::refused( $response );
	}

	/**
	 * The name of a batch's target language.
	 *
	 * @param TranslationBatch $batch Batch.
	 * @return string
	 */
	private static function language_name( TranslationBatch $batch ): string {
		$edition = ( new EditionRegistry() )->find( (string) ( $batch->document['target_edition'] ?? '' ) );

		return null === $edition ? (string) ( $batch->document['target_language'] ?? '' ) : $edition->name;
	}

	/**
	 * A job of an answer.
	 *
	 * @param array<string,mixed> $answer Answer body.
	 * @return RemoteJob
	 */
	private static function job( array $answer ): RemoteJob {
		$data    = is_array( $answer['data'] ?? null ) ? $answer['data'] : array();
		$credits = is_array( $data['credits'] ?? null ) ? $data['credits'] : array();
		$free    = is_array( $data['allowance'] ?? null ) ? $data['allowance'] : array();
		$batches = array();

		foreach ( is_array( $data['batches'] ?? null ) ? $data['batches'] : array() as $batch ) {
			if ( ! is_array( $batch ) || ! is_string( $batch['batch_id'] ?? null ) ) {
				continue;
			}

			$parts    = array();
			$complete = true;

			foreach ( is_array( $batch['segments'] ?? null ) ? $batch['segments'] : array() as $segment ) {
				if ( ! is_array( $segment ) || ! is_string( $segment['key'] ?? null ) ) {
					continue;
				}

				$status = is_string( $segment['status'] ?? null ) ? $segment['status'] : RemoteJob::PART_PENDING;
				$error  = is_array( $segment['error'] ?? null ) ? $segment['error'] : array();

				if ( RemoteJob::PART_PENDING === $status ) {
					$complete = false;
				}

				$parts[] = array(
					'key'     => $segment['key'],
					'hash'    => is_string( $segment['hash'] ?? null ) ? $segment['hash'] : '',
					'status'  => $status,
					'text'    => RemoteJob::PART_TRANSLATED === $status && is_string( $segment['text'] ?? null ) ? $segment['text'] : null,
					'code'    => is_string( $error['code'] ?? null ) ? $error['code'] : ( is_string( $segment['reason'] ?? null ) ? $segment['reason'] : null ),
					'message' => is_string( $error['message'] ?? null ) ? $error['message'] : null,
				);
			}//end foreach

			$batches[ $batch['batch_id'] ] = array(
				'complete' => $complete,
				'parts'    => $parts,
			);
		}//end foreach

		return new RemoteJob(
			is_string( $data['id'] ?? null ) ? $data['id'] : '',
			is_string( $data['status'] ?? null ) ? $data['status'] : RemoteJob::QUEUED,
			$batches,
			is_int( $credits['reserved'] ?? null ) ? $credits['reserved'] : 0,
			true === ( $credits['settled'] ?? null ) && is_int( $credits['charged'] ?? null ) ? $credits['charged'] : null,
			is_int( $free['words_held'] ?? null ) ? $free['words_held'] : 0,
			is_int( $free['words_used'] ?? null ) ? $free['words_used'] : null
		);
	}
}
