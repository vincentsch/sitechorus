<?php
/**
 * An UnSpar that lives inside the WordPress process.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use WP_Error;

/**
 * Answers every request SiteChorus makes to UnSpar through the
 * `pre_http_request` filter, with the shapes, status codes and error bodies
 * of UnSpar's contract (`unspar-integration.md`) and its OpenAPI document
 * (`tests/fixtures/unspar/openapi.json`; a test validates every answer of
 * the API against it). It keeps state: registered OAuth clients,
 * authorization codes, access tokens (15 minutes) and rotating refresh
 * tokens, connector authorizations (30 days, moved on every refresh)
 * bound to one connected site, team API keys, connected sites and a team
 * with its credits and free words. As UnSpar, an approval remembers the
 * host of its redirect address (with a port other than 80 and 443) when
 * its code is exchanged, and its first registration must name a site on
 * that host (`409 conflict`, "This connection was approved for <host>.
 * Connect this site from its own WordPress admin."); keys bind no host.
 *
 * Tests script it: refuse a registration, expire or revoke a connection,
 * answer `409 conflict`, time out, answer `429` or a server error, change
 * the balance, or limit the size of request bodies as a web server does
 * (`limit_body()`: a longer body gets `413` with nginx's HTML page instead
 * of UnSpar's JSON envelope, before any of UnSpar's own checks; UnSpar's
 * code sets no size limit of its own, so a scripted `413` answers the
 * same way). The consent step is `approve()` / `deny()` (or, on a lab,
 * the consent page of `tools/lab/fake-unspar.php`).
 *
 * Translation jobs follow UnSpar's rules:
 *
 * - `POST /translation-jobs/estimate` and `POST /translation-jobs` check the
 *   site first (another site for an OAuth token, or an unknown one, is
 *   `404`; a disconnected site is `409 connected_site_disconnected`), then
 *   the body before anything is priced: `422 validation_failed`, or
 *   `422 unsupported_language` when a language tag names another base
 *   language than en, de, es, fr, it, nl, pt, pl, with `error.details` per
 *   field path such as `batches.0.segments.3.text` (the request limits,
 *   unique `batch_id` plus target language, unique keys per batch, well
 *   formed placeholders, no empty unlocked text, source and target differ).
 * - Pricing: words are counted without placeholder tags. Locked segments,
 *   memory hits (per site, by a fingerprint of source language, text, full
 *   context, target tag, notes, effective glossary and existing
 *   translation, made at the same or a higher quality; `batch_id` and the
 *   plugin's `hash` play no part) and repeats within the request are free.
 *   Credits are rounded up once per job at the quality's rate (economy 1
 *   per 2,000 words, standard 1 per 1,000; `set_rate()`). An economy job
 *   uses the team's free words first. The sites' saved glossary is always
 *   empty here, so the effective glossary is the batch's own.
 * - An estimate is valid for an hour and binds site, quality and every
 *   segment's key, fingerprint and lock. Submitting needs an
 *   `Idempotency-Key` (`422 validation_failed` with `details.idempotency_key`
 *   when it is missing); an estimate it names is refused when unknown or
 *   made for other inputs (`409 estimate_mismatch`), expired
 *   (`409 estimate_expired`) or cheaper than the submission would now be
 *   after the allowance (`409 estimate_exceeded`); then too few credits are
 *   `402 insufficient_credits`. A refused submission holds nothing; an
 *   accepted one holds the free words and reserves the credits at once.
 * - Every `POST` under `/translation-jobs` with an `Idempotency-Key` is
 *   replayed for 24 hours per credential (the API key, or the connector
 *   authorization, so also after a token refresh): the same body (JSON
 *   compared with object keys in any order) returns the first answer
 *   again, 2xx and 4xx alike except 429, with `Idempotent-Replayed: true`;
 *   another body is `409 idempotency_conflict`.
 * - Jobs run lazily on `GET /translation-jobs/{id}`: batches finish in
 *   submitted order, each at once; batch n (from 0) is done once
 *   `(n + 1) * batch_seconds` passed since submit, at most
 *   `batches_per_poll` batches more per read, never when `stall` is set
 *   (`script()`). A translation is `[German] ` (the target's English name,
 *   with the region as in `[Portuguese (BR)]`) before the source text, with
 *   its placeholders and its line breaks as "\n", as a model writes them. `fail_segment()` ends matching segments as errors,
 *   and while `outage` is set (`script()`) UnSpar's translation service is
 *   down: every segment a model would translate ends `provider_unavailable`
 *   and is never charged, and only remembered texts still come back;
 *   repeats share the outcome of their first segment. A job with nothing
 *   billable is `completed` at submit. When nothing is pending the job is
 *   `completed` (something translated, or nothing billable) or `failed`, and
 *   settles once: translated billable words use the held free words first,
 *   the rest is charged rounded up and capped at the reservation, and what
 *   is left goes back to the team. With `waive_charges()` a job settles as
 *   UnSpar waives a charge whose credits expired while it ran: nothing is
 *   charged and the whole reservation goes back. Translated segments go into memory at
 *   the job's quality; the team's usage this month counts translated words
 *   (memory reuse included) and charged credits.
 * - Cancelling (the endpoint, or disconnecting the site) ends every pending
 *   segment as `cancelled` and settles the job as `cancelled`; cancelling a
 *   finished job changes nothing. Nothing advances on a cancel.
 *
 * Test helpers: `script()`, `fail_segment()`, `finish_jobs()`, `jobs()`,
 * `job()`, `estimates()`, `expire_estimates()`, `expire_replays()`,
 * `set_rate()`, `team()`, `add_credits()`, `waive_charges()`,
 * `limit_body()`.
 *
 * It contains no SiteChorus code, so it cannot agree with the plugin by
 * accident.
 */
final class FakeUnSpar {

	public const PRODUCTION = 'https://app.unspar.com';

	/**
	 * Option the lab keeps the state in.
	 */
	public const LAB_OPTION = 'sitechorus_lab_fake_unspar';

	/**
	 * Base languages UnSpar translates, with their English names.
	 */
	private const LANGUAGES = array(
		'en' => 'English',
		'de' => 'German',
		'es' => 'Spanish',
		'fr' => 'French',
		'it' => 'Italian',
		'nl' => 'Dutch',
		'pt' => 'Portuguese',
		'pl' => 'Polish',
	);

	/**
	 * What one estimate or submission may contain.
	 */
	private const LIMITS = array(
		'batches'  => 200,
		'segments' => 5000,
		'words'    => 250000,
		'text'     => 20000,
		'context'  => 4000,
		'notes'    => 2000,
		'glossary' => 200,
	);

	/**
	 * Messages of segment errors.
	 */
	private const SEGMENT_ERRORS = array(
		'placeholder_mismatch' => 'The translation did not keep the placeholders, also after a retry.',
		'empty_output'         => 'The translation came back empty, also after a retry.',
		'provider_unavailable' => 'The translation service was unavailable. Send the segment again later.',
		'cancelled'            => 'The job was cancelled before this segment was translated.',
	);

	/**
	 * Messages of API error codes.
	 */
	private const MESSAGES = array(
		'validation_failed'           => 'The given data was invalid.',
		'unsupported_language'        => 'A source or target language is not supported.',
		'resource_not_found'          => 'The requested resource was not found.',
		'idempotency_conflict'        => 'The Idempotency-Key was used before with another request body.',
		'insufficient_credits'        => 'The team does not have enough credits for this operation.',
		'estimate_expired'            => 'The estimate has expired. Ask for a new estimate.',
		'estimate_mismatch'           => 'The estimate was made for other batches, another quality or another site. Ask for a new estimate.',
		'estimate_exceeded'           => 'The submission would now cost more than its estimate. Ask for a new estimate.',
		'connected_site_disconnected' => 'This site is disconnected. Connect it again to start new translations.',
		'unauthenticated'             => 'Unauthenticated.',
		'invalid_token'               => 'The provided API key is invalid.',
	);

	/**
	 * Base address the fake answers for.
	 *
	 * @var string
	 */
	public string $base;

	/**
	 * State: clients, codes, access and refresh tokens, authorizations,
	 * keys, sites and the team.
	 *
	 * @var array<string,mixed>
	 */
	public array $state;

	/**
	 * Every request: method, path, what authorized it, its body, its size in bytes, timeout and user agent.
	 *
	 * @var list<array<string,mixed>>
	 */
	public array $requests = array();

	/**
	 * The most bytes of a request body the web server in front of UnSpar
	 * accepts, null for no limit (`limit_body()`).
	 *
	 * @var int|null
	 */
	public ?int $body_limit = null;

	/**
	 * Every answer of the API (`/api/v1/...`): method, documented path, status and body.
	 *
	 * @var list<array{method:string,path:string,status:int,body:mixed}>
	 */
	public array $api_answers = array();

	/**
	 * Scripted failures: a path pattern, what to answer (`timeout` or a status) and how often.
	 *
	 * @var list<array{match:string,with:string|int,times:int}>
	 */
	public array $failures = array();

	/**
	 * Whether a registration is refused (`invalid_client_metadata`).
	 *
	 * @var bool
	 */
	public bool $refuse_registration = false;

	/**
	 * What the model answers for a segment's source text instead of
	 * `[German] …`, as a tampered or careless model might; null for the
	 * usual answer. It gets the source text and the usual answer.
	 *
	 * @var (\Closure(string,string):string)|null
	 */
	public ?\Closure $model = null;

	/**
	 * Whether the state is kept in the lab's option across requests.
	 *
	 * @var bool
	 */
	private bool $persist;

	/**
	 * Create the fake.
	 *
	 * @param string $base    Base address, such as `https://app.unspar.com`.
	 * @param bool   $persist Keep the state in the lab option.
	 */
	public function __construct( string $base = self::PRODUCTION, bool $persist = false ) {
		$this->base    = rtrim( $base, '/' );
		$this->persist = $persist;
		$stored        = $persist ? get_option( self::LAB_OPTION ) : null;
		$this->state   = is_array( $stored ) ? $stored + self::fresh_state() : self::fresh_state();
	}

	/**
	 * A new UnSpar with one team, Birkenhof: 25 credits, 3,200 of 5,000
	 * free words left, and 12,400 words and 7 credits used this month; no
	 * jobs, an empty translation memory and jobs that finish at the first read.
	 *
	 * @return array<string,mixed>
	 */
	public static function fresh_state(): array {
		return array(
			'clients'          => array(),
			'codes'            => array(),
			'access'           => array(),
			'refresh'          => array(),
			'authorizations'   => array(),
			'keys'             => array(),
			'sites'            => array(),
			'estimates'        => array(),
			'jobs'             => array(),
			'memory'           => array(),
			'replays'          => array(),
			'rates'            => array(
				'economy'  => array(
					'credits'   => 1,
					'per_words' => 2000,
				),
				'standard' => array(
					'credits'   => 1,
					'per_words' => 1000,
				),
			),
			'script'           => array(
				'batch_seconds'    => 0.0,
				'batches_per_poll' => null,
				'stall'            => false,
				'outage'           => false,
			),
			'segment_failures' => array(),
			// Jobs settle with nothing charged and their whole reservation given back (`waive_charges()`).
			'waive_charges'    => false,
			'team'             => array(
				'id'              => 'team_01',
				'name'            => 'Birkenhof',
				'credits'         => 25,
				'words_left'      => 3200,
				'words_total'     => 5000,
				'usage_words'     => 12400,
				'usage_credits'   => 7,
				'default_quality' => 'economy',
				// The free start's state in `whoami`: derived from the words when null,
				// `under_review` while UnSpar's sign-up check holds it, `omit` for an
				// UnSpar older than the field.
				'allowance_state' => null,
			),
			'sequence'         => 0,
		);
	}

	/**
	 * Answer UnSpar's requests from now on.
	 */
	public function install(): void {
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
	}

	/**
	 * Stop answering.
	 */
	public function uninstall(): void {
		remove_filter( 'pre_http_request', array( $this, 'answer' ), 10 );
	}

	/**
	 * Add a team API key.
	 *
	 * @param string $preset `translations` (may register sites) or `read_only`.
	 * @return string The key.
	 */
	public function add_key( string $preset = 'translations' ): string {
		$key = 'usk_' . $this->token();

		$this->state['keys'][ $key ] = array(
			'id'     => 'key_' . $this->next(),
			'preset' => $preset,
		);
		$this->save();

		return $key;
	}

	/**
	 * Revoke a team API key.
	 *
	 * @param string $key Key.
	 */
	public function revoke_key( string $key ): void {
		unset( $this->state['keys'][ $key ] );
		$this->save();
	}

	/**
	 * Change the team's balance and free words.
	 *
	 * @param int      $credits    Credits.
	 * @param int|null $words_left Free words left, unchanged when null.
	 */
	public function set_balance( int $credits, ?int $words_left = null ): void {
		$this->state['team']['credits'] = $credits;

		if ( null !== $words_left ) {
			$this->state['team']['words_left'] = $words_left;
		}

		$this->save();
	}

	/**
	 * Set the free start's state `whoami` reports: `granted`, `under_review`
	 * (held by UnSpar's sign-up check, with no words, as UnSpar reports it),
	 * `none`, null to derive it from the words again, or `omit` to leave the
	 * field out as an UnSpar from before it did.
	 *
	 * @param string|null $state State.
	 */
	public function set_allowance_state( ?string $state ): void {
		$this->state['team']['allowance_state'] = $state;

		if ( 'under_review' === $state ) {
			$this->state['team']['words_left']  = 0;
			$this->state['team']['words_total'] = 0;
		}

		$this->save();
	}

	/**
	 * Let every access token run out, as 15 minutes would.
	 */
	public function expire_access_tokens(): void {
		foreach ( array_keys( $this->state['access'] ) as $token ) {
			$this->state['access'][ $token ]['expires'] = time() - 1;
		}

		$this->save();
	}

	/**
	 * Let every connector authorization run out, as 30 days without use would.
	 */
	public function expire_connections(): void {
		foreach ( array_keys( $this->state['authorizations'] ) as $id ) {
			$this->state['authorizations'][ $id ]['expires'] = time() - 1;
		}

		$this->expire_access_tokens();
	}

	/**
	 * End every connector authorization, as UnSpar's Connected sites page does.
	 */
	public function revoke_connections(): void {
		foreach ( array_keys( $this->state['authorizations'] ) as $id ) {
			$this->state['authorizations'][ $id ]['revoked'] = true;
		}

		$this->save();
	}

	/**
	 * Fail the next requests whose path matches.
	 *
	 * @param string     $pattern Regular expression on the path.
	 * @param string|int $with    `timeout`, or an HTTP status such as 429 or 503.
	 * @param int        $times   How many requests.
	 */
	public function fail( string $pattern, string|int $with, int $times = 1 ): void {
		$this->failures[] = array(
			'match' => $pattern,
			'with'  => $with,
			'times' => $times,
		);
	}

	/**
	 * Accept request bodies up to this many bytes from now on, as the web
	 * server in front of UnSpar does (nginx accepts 1,048,576 bytes by
	 * default); null takes any size, the default. A longer body is answered
	 * `413` with the web server's HTML page before UnSpar sees it, and is
	 * recorded like every other request.
	 *
	 * @param int|null $bytes Most bytes of a body, null for no limit.
	 */
	public function limit_body( ?int $bytes ): void {
		$this->body_limit = null === $bytes ? null : max( 0, $bytes );
	}

	/**
	 * How jobs run from now on; options left out stay as they are. Kept in
	 * the state, so a lab keeps it across requests.
	 *
	 * @param array<string,mixed> $options `batch_seconds` (float, 0: batch n
	 *                                     from 0 is done once (n + 1) times this
	 *                                     many seconds passed since submit),
	 *                                     `batches_per_poll` (int|null: at most
	 *                                     this many more batches per read; null
	 *                                     is no limit), `stall` (bool: jobs never
	 *                                     move on), `outage` (bool: UnSpar's
	 *                                     translation service is down, so every
	 *                                     segment a model would translate ends
	 *                                     `provider_unavailable`, uncharged).
	 */
	public function script( array $options ): void {
		$script = $this->state['script'];

		if ( array_key_exists( 'batch_seconds', $options ) && is_numeric( $options['batch_seconds'] ) ) {
			$script['batch_seconds'] = max( 0.0, (float) $options['batch_seconds'] );
		}

		if ( array_key_exists( 'batches_per_poll', $options ) ) {
			$script['batches_per_poll'] = is_numeric( $options['batches_per_poll'] ) ? max( 0, (int) $options['batches_per_poll'] ) : null;
		}

		if ( array_key_exists( 'stall', $options ) ) {
			$script['stall'] = (bool) $options['stall'];
		}

		if ( array_key_exists( 'outage', $options ) ) {
			$script['outage'] = (bool) $options['outage'];
		}

		if ( $script !== $this->state['script'] ) {
			$this->state['script'] = $script;
			$this->save();
		}
	}

	/**
	 * Waive the charge of every job that settles from now on, as UnSpar
	 * does when a job's credits expired while it ran
	 * (`TranslationJobFinisher::waiveCharge()`): the job settles with
	 * `charged: 0` and the whole reservation goes back to the team. Its API
	 * says nothing more than `credits.settled: true` and `charged: 0`. Kept
	 * in the state, so a lab keeps waiving across requests.
	 *
	 * @param bool $waive Whether to waive.
	 */
	public function waive_charges( bool $waive = true ): void {
		$this->state['waive_charges'] = $waive;
		$this->save();
	}

	/**
	 * End segments whose key matches as errors when a model would translate them.
	 *
	 * @param string $key_regex Regular expression on the segment key.
	 * @param string $code      `placeholder_mismatch`, `empty_output` or `provider_unavailable`.
	 * @param int    $times     How many segments.
	 */
	public function fail_segment( string $key_regex, string $code, int $times = PHP_INT_MAX ): void {
		if ( ! in_array( $code, array( 'placeholder_mismatch', 'empty_output', 'provider_unavailable' ), true ) ) {
			throw new \InvalidArgumentException( "UnSpar has no segment error {$code}." );
		}

		$this->state['segment_failures'][] = array(
			'match' => $key_regex,
			'code'  => $code,
			'times' => $times,
		);
		$this->save();
	}

	/**
	 * Complete every pending batch of every running job now, as if all the
	 * time had passed, also when jobs stall. `fail_segment()` still applies.
	 */
	public function finish_jobs(): void {
		foreach ( array_keys( $this->state['jobs'] ) as $id ) {
			$this->advance( (string) $id, true );
		}

		$this->save();
	}

	/**
	 * Every job, keyed by ID, as the fake keeps it.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function jobs(): array {
		return $this->state['jobs'];
	}

	/**
	 * One job as the fake keeps it, null when there is none.
	 *
	 * @param string $id Job ID.
	 * @return array<string,mixed>|null
	 */
	public function job( string $id ): ?array {
		return $this->state['jobs'][ $id ] ?? null;
	}

	/**
	 * Every estimate, keyed by ID.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function estimates(): array {
		return $this->state['estimates'];
	}

	/**
	 * Let every estimate run out, as an hour would.
	 */
	public function expire_estimates(): void {
		foreach ( array_keys( $this->state['estimates'] ) as $id ) {
			$this->state['estimates'][ $id ]['expires'] = time() - 1;
		}

		$this->save();
	}

	/**
	 * Let every stored answer for replay run out, as 24 hours would.
	 */
	public function expire_replays(): void {
		foreach ( array_keys( $this->state['replays'] ) as $lookup ) {
			$this->state['replays'][ $lookup ]['expires'] = time() - 1;
		}

		$this->save();
	}

	/**
	 * Change the rate of a quality.
	 *
	 * @param string $quality   `economy` or `standard`.
	 * @param int    $credits   Credits ...
	 * @param int    $per_words ... per this many source words.
	 */
	public function set_rate( string $quality, int $credits, int $per_words ): void {
		$this->state['rates'][ $quality ] = array(
			'credits'   => max( 1, $credits ),
			'per_words' => max( 1, $per_words ),
		);
		$this->save();
	}

	/**
	 * The team: `credits` (net of reservations), `words_left` (free words
	 * net of holds), `words_total`, `usage_words`, `usage_credits`,
	 * `default_quality`.
	 *
	 * @return array<string,mixed>
	 */
	public function team(): array {
		return $this->state['team'];
	}

	/**
	 * Add credits to the team, as a bought pack does.
	 *
	 * @param int $credits Credits.
	 */
	public function add_credits( int $credits ): void {
		$this->state['team']['credits'] = (int) $this->state['team']['credits'] + $credits;
		$this->save();
	}

	/**
	 * The person approves on the consent page: the parameters UnSpar sends
	 * back to the redirect address.
	 *
	 * @param string $authorization_url The address SiteChorus sent the browser to.
	 * @return array<string,string> `code`, `state` and `iss`, or `error` for a request UnSpar refuses.
	 */
	public function approve( string $authorization_url ): array {
		$params = self::query( $authorization_url );
		$error  = $this->authorization_problem( $params );

		if ( '' !== $error ) {
			return array( 'error' => $error );
		}

		$code = $this->token();

		$this->state['codes'][ $code ] = array(
			'client_id'      => $params['client_id'],
			'redirect_uri'   => $params['redirect_uri'],
			'code_challenge' => $params['code_challenge'],
			'expires'        => time() + 600,
		);
		$this->save();

		return array(
			'code'  => $code,
			'state' => $params['state'] ?? '',
			'iss'   => $this->base,
		);
	}

	/**
	 * The person clicks "Cancel" on the consent page.
	 *
	 * @param string $authorization_url The address SiteChorus sent the browser to.
	 * @return array<string,string>
	 */
	public function deny( string $authorization_url ): array {
		$params = self::query( $authorization_url );

		return array(
			'error' => 'access_denied',
			'state' => $params['state'] ?? '',
			'iss'   => $this->base,
		);
	}

	/**
	 * Why UnSpar would refuse an authorization request, empty when it would not.
	 *
	 * @param array<string,string> $params Parameters of the authorization address.
	 * @return string
	 */
	public function authorization_problem( array $params ): string {
		$client = $this->state['clients'][ $params['client_id'] ?? '' ] ?? null;

		if ( ! is_array( $client ) || ! in_array( $params['redirect_uri'] ?? '', $client['redirect_uris'], true ) ) {
			return 'invalid_client';
		}

		if ( 'code' !== ( $params['response_type'] ?? '' ) || 'translations' !== ( $params['scope'] ?? '' ) || 'S256' !== ( $params['code_challenge_method'] ?? '' ) || '' === ( $params['code_challenge'] ?? '' ) ) {
			return 'invalid_request';
		}

		if ( isset( $params['resource'] ) && $this->resource() !== $params['resource'] ) {
			return 'invalid_target';
		}

		return '';
	}

	/**
	 * The `pre_http_request` filter.
	 *
	 * @param mixed  $preempt Answer so far.
	 * @param mixed  $args    Request arguments.
	 * @param string $url     Address.
	 * @return mixed
	 */
	public function answer( $preempt, $args, $url ) {
		$url = (string) $url;

		if ( ! str_starts_with( $url, $this->base . '/' ) ) {
			return $preempt;
		}

		$args    = is_array( $args ) ? $args : array();
		$path    = (string) wp_parse_url( substr( $url, strlen( $this->base ) ), PHP_URL_PATH );
		$method  = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$headers = array_change_key_case( is_array( $args['headers'] ?? null ) ? $args['headers'] : array() );
		$body    = (string) ( $args['body'] ?? '' );
		$type    = (string) ( $headers['content-type'] ?? '' );
		$input   = str_contains( $type, 'json' ) ? json_decode( $body, true ) : null;

		if ( str_contains( $type, 'x-www-form-urlencoded' ) ) {
			parse_str( $body, $input );
		}

		$bearer = str_starts_with( (string) ( $headers['authorization'] ?? '' ), 'Bearer ' ) ? substr( (string) $headers['authorization'], 7 ) : '';

		$this->requests[] = array(
			'method'          => $method,
			'path'            => $path,
			'auth'            => $this->credential_kind( $bearer ),
			'body'            => $input,
			'bytes'           => strlen( $body ),
			'timeout'         => $args['timeout'] ?? null,
			'user_agent'      => (string) ( $headers['user-agent'] ?? '' ),
			'idempotency_key' => (string) ( $headers['idempotency-key'] ?? '' ),
		);

		// The web server refuses a body that is too large before UnSpar sees the request.
		if ( null !== $this->body_limit && strlen( $body ) > $this->body_limit ) {
			return $this->too_large( $method, $path );
		}

		foreach ( $this->failures as $index => $failure ) {
			if ( $failure['times'] > 0 && 1 === preg_match( $failure['match'], $path ) ) {
				--$this->failures[ $index ]['times'];

				if ( 'timeout' === $failure['with'] ) {
					return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received' );
				}

				if ( 413 === (int) $failure['with'] ) {
					return $this->too_large( $method, $path );
				}

				$status = (int) $failure['with'];
				$code   = match ( $status ) {
					401 => 'unauthenticated',
					402 => 'insufficient_credits',
					404 => 'resource_not_found',
					409 => 'conflict',
					422 => 'validation_failed',
					429 => 'rate_limited',
					default => 'server_error',
				};

				return $this->api_error( $method, self::documented( $path ), $status, $code, array(), 429 === $status ? array( 'retry-after' => '30' ) : array() );
			}
		}

		$input  = is_array( $input ) ? $input : array();
		$answer = match ( true ) {
			'GET' === $method && '/.well-known/oauth-authorization-server' === $path => $this->metadata(),
			'POST' === $method && '/mcp/oauth/register' === $path => $this->register( $input ),
			'POST' === $method && '/mcp/oauth/token' === $path => $this->token_endpoint( $input ),
			str_starts_with( $path, '/api/v1/' ) => $this->api( $method, $path, $bearer, $input, $headers, $body ),
			default => self::json( 404, array( 'message' => 'Not Found' ) ),
		};

		$this->save();

		return $answer;
	}

	/**
	 * The connected sites, keyed by ID.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function sites(): array {
		return $this->state['sites'];
	}

	/**
	 * Requests whose path matches.
	 *
	 * @param string $pattern Regular expression on the path.
	 * @return list<array<string,mixed>>
	 */
	public function requests_to( string $pattern ): array {
		return array_values( array_filter( $this->requests, static fn ( array $request ): bool => 1 === preg_match( $pattern, (string) $request['path'] ) ) );
	}

	/**
	 * The resource the API tokens are for.
	 *
	 * @return string
	 */
	public function resource(): string {
		return $this->base . '/api/v1';
	}

	/**
	 * Authorization server metadata.
	 *
	 * @return array<string,mixed>
	 */
	private function metadata(): array {
		return self::json(
			200,
			array(
				'issuer'                                => $this->base,
				'authorization_endpoint'                => $this->base . '/mcp/oauth/authorize',
				'token_endpoint'                        => $this->base . '/mcp/oauth/token',
				'registration_endpoint'                 => $this->base . '/mcp/oauth/register',
				'authorization_response_iss_parameter_supported' => true,
				'response_types_supported'              => array( 'code' ),
				'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
				'code_challenge_methods_supported'      => array( 'S256' ),
				'scopes_supported'                      => array( 'translations' ),
				'token_endpoint_auth_methods_supported' => array( 'none', 'client_secret_basic', 'client_secret_post' ),
			)
		);
	}

	/**
	 * RFC 7591 registration of a site connector client.
	 *
	 * @param array<string,mixed> $input Body.
	 * @return array<string,mixed>
	 */
	private function register( array $input ): array {
		$uris = $input['redirect_uris'] ?? null;

		if ( $this->refuse_registration || 'translations' !== ( $input['scope'] ?? null ) ) {
			return self::json(
				400,
				array(
					'error'             => 'invalid_client_metadata',
					'error_description' => 'The scope field is required.',
				)
			);
		}

		if ( ! is_array( $uris ) || array() === $uris ) {
			return self::json( 400, array( 'error' => 'invalid_redirect_uri' ) );
		}

		foreach ( $uris as $uri ) {
			// Production accepts only https redirect addresses; other environments also plain http.
			if ( ! is_string( $uri ) || ( self::PRODUCTION === $this->base && ! str_starts_with( $uri, 'https://' ) ) ) {
				return self::json(
					400,
					array(
						'error'             => 'invalid_redirect_uri',
						'error_description' => 'The redirect URI is not safe.',
					)
				);
			}
		}

		$id = 'client_' . $this->next();

		$this->state['clients'][ $id ] = array(
			'name'          => (string) ( $input['client_name'] ?? '' ),
			'redirect_uris' => array_values( $uris ),
		);

		return self::json(
			201,
			array(
				'client_id'                  => $id,
				'client_name'                => $this->state['clients'][ $id ]['name'],
				'client_id_issued_at'        => time(),
				'redirect_uris'              => array_values( $uris ),
				'grant_types'                => array( 'authorization_code', 'refresh_token' ),
				'response_types'             => array( 'code' ),
				'scope'                      => 'translations',
				'token_endpoint_auth_method' => 'none',
			)
		);
	}

	/**
	 * The token endpoint: the code exchange and the refresh, with rotation.
	 *
	 * @param array<string,mixed> $input Form fields.
	 * @return array<string,mixed>
	 */
	private function token_endpoint( array $input ): array {
		$client_id = (string) ( $input['client_id'] ?? '' );

		if ( ! isset( $this->state['clients'][ $client_id ] ) ) {
			return self::json( 401, array( 'error' => 'invalid_client' ) );
		}

		if ( isset( $input['resource'] ) && $this->resource() !== $input['resource'] ) {
			return self::json( 400, array( 'error' => 'invalid_target' ) );
		}

		$grant = (string) ( $input['grant_type'] ?? '' );

		if ( 'authorization_code' === $grant ) {
			$code   = (string) ( $input['code'] ?? '' );
			$stored = $this->state['codes'][ $code ] ?? null;
			unset( $this->state['codes'][ $code ] );

			$verifier  = (string) ( $input['code_verifier'] ?? '' );
			$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE S256.

			$redirect = (string) ( $input['redirect_uri'] ?? '' );

			if ( ! is_array( $stored ) || $stored['expires'] < time() || $client_id !== $stored['client_id'] || $redirect !== $stored['redirect_uri'] || ! hash_equals( $stored['code_challenge'], $challenge ) ) {
				return self::invalid_grant();
			}

			$authorization = 'auth_' . $this->next();

			// As UnSpar, the approval remembers the host it was given for: the redirect address's.
			$this->state['authorizations'][ $authorization ] = array(
				'client_id'     => $client_id,
				'approved'      => time(),
				'expires'       => time() + 30 * DAY_IN_SECONDS,
				'revoked'       => false,
				'site'          => null,
				'redirect_host' => self::authority( $stored['redirect_uri'] ),
			);

			return $this->issue( $authorization );
		}

		if ( 'refresh_token' === $grant ) {
			$refresh = (string) ( $input['refresh_token'] ?? '' );
			$stored  = $this->state['refresh'][ $refresh ] ?? null;

			if ( ! is_array( $stored ) || $stored['used'] ) {
				return self::invalid_grant();
			}

			$this->state['refresh'][ $refresh ]['used'] = true;
			$authorization                              = $stored['authorization'];

			if ( ! $this->authorization_active( $authorization ) ) {
				return self::invalid_grant();
			}

			$this->state['authorizations'][ $authorization ]['expires'] = time() + 30 * DAY_IN_SECONDS;

			return $this->issue( $authorization );
		}

		return self::json( 400, array( 'error' => 'unsupported_grant_type' ) );
	}

	/**
	 * A new token pair of an authorization.
	 *
	 * @param string $authorization Authorization ID.
	 * @return array<string,mixed>
	 */
	private function issue( string $authorization ): array {
		$access  = 'acc_' . $this->token();
		$refresh = 'ref_' . $this->token();

		$this->state['access'][ $access ]   = array(
			'authorization' => $authorization,
			'expires'       => time() + 900,
		);
		$this->state['refresh'][ $refresh ] = array(
			'authorization' => $authorization,
			'used'          => false,
		);

		return self::json(
			200,
			array(
				'token_type'    => 'Bearer',
				'expires_in'    => 900,
				'access_token'  => $access,
				'refresh_token' => $refresh,
			)
		);
	}

	/**
	 * The API.
	 *
	 * @param string              $method HTTP method.
	 * @param string              $path   Path.
	 * @param string              $bearer  Bearer credential.
	 * @param array<string,mixed> $input   Body.
	 * @param array<string,mixed> $headers Request headers, lower case names.
	 * @param string              $raw     Body as sent.
	 * @return array<string,mixed>
	 */
	private function api( string $method, string $path, string $bearer, array $input, array $headers, string $raw ): array {
		$documented = self::documented( $path );
		$credential = $this->credential( $bearer );

		if ( null === $credential ) {
			// UnSpar answers an OAuth token it does not know (revoked, ended) with `invalid_token`.
			return $this->api_error( $method, $documented, 401, str_starts_with( $bearer, 'usk_' ) ? 'unauthenticated' : 'invalid_token' );
		}

		if ( 'GET' === $method && '/api/v1/whoami' === $path ) {
			return $this->api_answer( $method, $documented, 200, array( 'data' => $this->whoami( $credential ) ) );
		}

		if ( '/api/v1/connected-sites' === $path && 'POST' === $method ) {
			return $this->register_site( $credential, $input );
		}

		if ( '/api/v1/connected-sites/{connectedSite}' === $documented ) {
			$id   = substr( $path, strlen( '/api/v1/connected-sites/' ) );
			$site = $this->state['sites'][ $id ] ?? null;

			if ( ! is_array( $site ) || $site['disconnected'] || ( 'oauth' === $credential['kind'] && $this->state['authorizations'][ $credential['authorization'] ]['site'] !== $id ) ) {
				return $this->api_error( $method, $documented, 404, 'resource_not_found' );
			}

			if ( 'GET' === $method ) {
				return $this->api_answer( $method, $documented, 200, array( 'data' => $this->site_record( $id ) ) );
			}

			if ( 'DELETE' === $method ) {
				$this->state['sites'][ $id ]['disconnected'] = true;

				foreach ( $this->state['authorizations'] as $authorization => $record ) {
					if ( $id === $record['site'] ) {
						$this->state['authorizations'][ $authorization ]['revoked'] = true;
					}
				}

				// Disconnecting cancels the site's unfinished jobs.
				foreach ( $this->state['jobs'] as $job_id => $job ) {
					if ( $id === $job['site'] ) {
						$this->cancel_job( (string) $job_id );
					}
				}

				return $this->api_answer(
					$method,
					$documented,
					200,
					array(
						'data' => array(
							'id'           => $id,
							'disconnected' => true,
						),
					)
				);
			}
		}

		if ( str_starts_with( $documented, '/api/v1/translation-jobs' ) ) {
			$handle = fn (): array => $this->translation_jobs( $method, $path, $documented, $credential, $input, $headers );

			// Unsafe requests with an Idempotency-Key are replayed.
			if ( 'POST' === $method && array_key_exists( 'idempotency-key', $headers ) ) {
				return $this->idempotent( $method, $path, $documented, $credential, $headers['idempotency-key'], $raw, $handle );
			}

			return $handle();
		}

		return self::json( 404, array( 'message' => 'Not Found' ) );
	}

	/**
	 * The documented path of a request path, such as `/api/v1/translation-jobs/{translationJob}`.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function documented( string $path ): string {
		$patterns = array(
			'#^/api/v1/connected-sites/[^/]+$#'         => '/api/v1/connected-sites/{connectedSite}',
			'#^/api/v1/translation-jobs/estimate$#'     => '/api/v1/translation-jobs/estimate',
			'#^/api/v1/translation-jobs/[^/]+/cancel$#' => '/api/v1/translation-jobs/{translationJob}/cancel',
			'#^/api/v1/translation-jobs/[^/]+$#'        => '/api/v1/translation-jobs/{translationJob}',
		);

		foreach ( $patterns as $pattern => $documented ) {
			if ( 1 === preg_match( $pattern, $path ) ) {
				return $documented;
			}
		}

		return $path;
	}

	/**
	 * Run a request once per Idempotency-Key, credential and path; replay its answer for 24 hours.
	 *
	 * @param string              $method     HTTP method.
	 * @param string              $path       Path.
	 * @param string              $documented Documented path.
	 * @param array<string,mixed> $credential Who calls.
	 * @param mixed               $key        The Idempotency-Key header.
	 * @param string              $raw        Body as sent.
	 * @param callable            $handle     Runs the request.
	 * @return array<string,mixed>
	 */
	private function idempotent( string $method, string $path, string $documented, array $credential, $key, string $raw, callable $handle ): array {
		$key = is_scalar( $key ) ? (string) $key : '';

		if ( strlen( $key ) < 1 || strlen( $key ) > 255 || 1 !== preg_match( '/^[\x21-\x7e]+$/', $key ) ) {
			return $this->api_error( $method, $documented, 422, 'validation_failed', array( 'idempotency_key' => array( 'The Idempotency-Key header must be 1 to 255 visible ASCII characters.' ) ) );
		}

		// The connector authorization survives token refreshes; a key is itself.
		$who    = 'oauth' === $credential['kind'] ? 'authorization:' . $credential['authorization'] : 'key:' . $credential['id'];
		$lookup = hash( 'sha256', implode( '|', array( $who, $method, $path, $key ) ) );
		$hash   = self::body_hash( $raw );
		$stored = $this->state['replays'][ $lookup ] ?? null;

		if ( is_array( $stored ) && $stored['expires'] >= time() ) {
			if ( $stored['body_hash'] !== $hash ) {
				return $this->api_error( $method, $documented, 409, 'idempotency_conflict' );
			}

			$body = json_decode( (string) $stored['body'] );

			// A replayed error carries the request ID of the replay.
			if ( $body instanceof \stdClass && isset( $body->error, $body->request_id ) ) {
				$body->request_id = 'req_' . $this->next();
			}

			return $this->raw_answer( $method, $documented, (int) $stored['status'], (string) wp_json_encode( $body ), array( 'idempotent-replayed' => 'true' ) );
		}

		$answer = $handle();
		$status = (int) $answer['response']['code'];

		// Successes and client errors are kept, a rate limit is not.
		if ( ( $status >= 200 && $status < 300 ) || ( $status >= 400 && $status < 500 && 429 !== $status ) ) {
			$this->state['replays'][ $lookup ] = array(
				'body_hash' => $hash,
				'status'    => $status,
				'body'      => (string) $answer['body'],
				'expires'   => time() + DAY_IN_SECONDS,
			);
		}

		return $answer;
	}

	/**
	 * A hash of a JSON body that ignores the order of object keys and white space.
	 *
	 * @param string $raw Body.
	 * @return string
	 */
	private static function body_hash( string $raw ): string {
		$decoded = json_decode( $raw );

		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return hash( 'sha256', 'raw:' . $raw );
		}

		return hash( 'sha256', 'json:' . wp_json_encode( self::canonical( $decoded ) ) );
	}

	/**
	 * A decoded JSON value with the keys of every object sorted.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function canonical( $value ) {
		if ( $value instanceof \stdClass ) {
			$properties = get_object_vars( $value );
			ksort( $properties, SORT_STRING );

			return (object) array_map( array( self::class, 'canonical' ), $properties );
		}

		return is_array( $value ) ? array_map( array( self::class, 'canonical' ), $value ) : $value;
	}

	/**
	 * The translation job endpoints.
	 *
	 * @param string              $method     HTTP method.
	 * @param string              $path       Path.
	 * @param string              $documented Documented path.
	 * @param array<string,mixed> $credential Who calls.
	 * @param array<string,mixed> $input      Body.
	 * @param array<string,mixed> $headers    Request headers.
	 * @return array<string,mixed>
	 */
	private function translation_jobs( string $method, string $path, string $documented, array $credential, array $input, array $headers ): array {
		$known = in_array( $method . ' ' . $documented, array( 'POST /api/v1/translation-jobs/estimate', 'POST /api/v1/translation-jobs', 'GET /api/v1/translation-jobs/{translationJob}', 'POST /api/v1/translation-jobs/{translationJob}/cancel' ), true );

		if ( ! $known ) {
			return self::json( 404, array( 'message' => 'Not Found' ) );
		}

		if ( 'POST' === $method && 'key' === $credential['kind'] && ! in_array( $credential['preset'], array( 'translations', 'full_access' ), true ) ) {
			return $this->api_error( $method, $documented, 403, 'forbidden_ability' );
		}

		if ( '/api/v1/translation-jobs/estimate' === $documented ) {
			return $this->estimate( $credential, $input );
		}

		if ( '/api/v1/translation-jobs' === $documented ) {
			return array_key_exists( 'idempotency-key', $headers )
				? $this->submit( $credential, $input )
				: $this->api_error( $method, $documented, 422, 'validation_failed', array( 'idempotency_key' => array( 'Send an Idempotency-Key header with every submission.' ) ) );
		}

		$id  = (string) preg_replace( '#^/api/v1/translation-jobs/([^/]+).*$#', '$1', $path );
		$job = $this->state['jobs'][ $id ] ?? null;

		// A connector token reaches only its own site's jobs.
		if ( ! is_array( $job ) || ( 'oauth' === $credential['kind'] && $this->authorized_site( $credential ) !== $job['site'] ) ) {
			return $this->api_error( $method, $documented, 404, 'resource_not_found' );
		}

		if ( 'GET' === $method ) {
			$this->advance( $id, false );
		} else {
			$this->cancel_job( $id );
		}

		return $this->api_answer( $method, $documented, 200, array( 'data' => $this->present_job( $id ) ) );
	}

	/**
	 * The site an OAuth credential is bound to.
	 *
	 * @param array<string,mixed> $credential Who calls.
	 * @return string|null
	 */
	private function authorized_site( array $credential ): ?string {
		$site = $this->state['authorizations'][ (string) $credential['authorization'] ]['site'] ?? null;

		return is_string( $site ) ? $site : null;
	}

	/**
	 * `POST /translation-jobs/estimate`.
	 *
	 * @param array<string,mixed> $credential Who calls.
	 * @param array<string,mixed> $input      Body.
	 * @return array<string,mixed>
	 */
	private function estimate( array $credential, array $input ): array {
		$documented = '/api/v1/translation-jobs/estimate';
		$resolved   = $this->resolve( $documented, $credential, $input );

		if ( isset( $resolved['answer'] ) ) {
			return $resolved['answer'];
		}

		$request = $resolved['request'];
		$plan    = $this->plan( $request );
		$rate    = $this->rate( $request['quality'] );
		$applied = $this->allowance_for( $request['quality'], $plan['billable_words'] );
		$after   = self::credits( $plan['billable_words'] - $applied, $rate );
		$missing = max( 0, $after - (int) $this->state['team']['credits'] );
		$id      = 'est_' . substr( $this->token(), 0, 26 );
		$expires = time() + HOUR_IN_SECONDS;

		$this->state['estimates'][ $id ] = array(
			'site'                    => $request['site'],
			'quality'                 => $request['quality'],
			'binding'                 => $request['binding'],
			'rate'                    => $rate,
			'credits'                 => self::credits( $plan['billable_words'], $rate ),
			'allowance_words_applied' => $applied,
			'credits_after_allowance' => $after,
			'expires'                 => $expires,
		);

		$data = array(
			'estimate_id'             => $id,
			'connected_site_id'       => $request['site'],
			'quality'                 => $request['quality'],
			'segments'                => $plan['segments'],
			'locked_segments'         => $plan['locked'],
			'memory_hits'             => $plan['memory_hits'],
			'duplicate_segments'      => $plan['duplicates'],
			'source_words'            => $plan['source_words'],
			'billable_words'          => $plan['billable_words'],
			'credits'                 => $this->state['estimates'][ $id ]['credits'],
			'allowance_words_applied' => $applied,
			'credits_after_allowance' => $after,
			'credits_missing'         => $missing,
			'rate'                    => $rate,
			'expires_at'              => self::date( $expires ),
		);

		if ( $missing > 0 ) {
			$data['purchase'] = array(
				'url'               => $this->purchase_url( $request['site'], $missing ),
				'suggested_credits' => $missing,
			);
		}

		return $this->api_answer( 'POST', $documented, 200, array( 'data' => $data ) );
	}

	/**
	 * The purchase page for the team and a site, preset to some credits.
	 *
	 * @param string $site    Site ID.
	 * @param int    $credits Credits.
	 * @return string
	 */
	public function purchase_url( string $site, int $credits ): string {
		return $this->base . '/credits/purchase?' . http_build_query(
			array(
				'team'    => $this->state['team']['id'],
				'site'    => $site,
				'credits' => $credits,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * `POST /translation-jobs`, with an Idempotency-Key.
	 *
	 * @param array<string,mixed> $credential Who calls.
	 * @param array<string,mixed> $input      Body.
	 * @return array<string,mixed>
	 */
	private function submit( array $credential, array $input ): array {
		$documented = '/api/v1/translation-jobs';
		$resolved   = $this->resolve( $documented, $credential, $input );

		if ( isset( $resolved['answer'] ) ) {
			return $resolved['answer'];
		}

		$request  = $resolved['request'];
		$plan     = $this->plan( $request );
		$estimate = null;

		if ( null !== $request['estimate_id'] ) {
			$estimate = $this->state['estimates'][ $request['estimate_id'] ] ?? null;

			// An unknown estimate never matched these inputs.
			if ( ! is_array( $estimate ) ) {
				return $this->api_error( 'POST', $documented, 409, 'estimate_mismatch' );
			}

			if ( $estimate['expires'] < time() ) {
				return $this->api_error( 'POST', $documented, 409, 'estimate_expired' );
			}

			if ( $estimate['site'] !== $request['site'] || $estimate['quality'] !== $request['quality'] || $estimate['binding'] !== $request['binding'] ) {
				return $this->api_error( 'POST', $documented, 409, 'estimate_mismatch' );
			}
		}

		$rate     = $this->rate( $request['quality'] );
		$held     = $this->allowance_for( $request['quality'], $plan['billable_words'] );
		$reserved = self::credits( $plan['billable_words'] - $held, $rate );

		if ( is_array( $estimate ) && $reserved > (int) $estimate['credits_after_allowance'] ) {
			return $this->api_error( 'POST', $documented, 409, 'estimate_exceeded' );
		}

		if ( $reserved > (int) $this->state['team']['credits'] ) {
			return $this->api_error(
				'POST',
				$documented,
				402,
				'insufficient_credits',
				array(
					'required_credits'  => $reserved,
					'available_credits' => (int) $this->state['team']['credits'],
				)
			);
		}

		$this->state['team']['words_left'] = (int) $this->state['team']['words_left'] - $held;
		$this->state['team']['credits']    = (int) $this->state['team']['credits'] - $reserved;

		$id      = 'job_' . $this->next();
		$batches = array();

		foreach ( $request['batches'] as $b => $batch ) {
			$segments = array();

			foreach ( $batch['segments'] as $s => $segment ) {
				$kind       = $plan['kinds'][ $b ][ $s ];
				$segments[] = array(
					'key'         => $segment['key'],
					'hash'        => $segment['hash'],
					'source'      => $segment['text'],
					'words'       => $segment['words'],
					'fingerprint' => $segment['fingerprint'],
					'locked'      => $segment['locked'],
					'billable'    => 'billable' === $kind,
					'status'      => match ( $kind ) {
						'locked' => 'skipped',
						'memory' => 'translated',
						default => 'pending',
					},
					'text'        => 'memory' === $kind ? $plan['memory'][ $segment['fingerprint'] ] : null,
					'from_memory' => 'memory' === $kind,
					'error'       => null,
				);
			}

			$batches[] = array(
				'batch_id'        => $batch['batch_id'],
				'source_language' => $batch['source_language'],
				'target_language' => $batch['target_language'],
				'target_tag'      => $batch['target_tag'],
				'object'          => $batch['object'],
				'segments'        => $segments,
			);
		}

		$this->state['jobs'][ $id ] = array(
			'id'               => $id,
			'site'             => $request['site'],
			'quality'          => $request['quality'],
			'rate'             => $rate,
			'estimate_id'      => $request['estimate_id'],
			'status'           => 'queued',
			'segments'         => $plan['segments'],
			'source_words'     => $plan['source_words'],
			'billable_words'   => $plan['billable_words'],
			'reserved'         => $reserved,
			'charged'          => null,
			'words_held'       => $held,
			'words_used'       => null,
			'settled'          => false,
			'translated_words' => 0,
			'charged_words'    => 0,
			'created'          => microtime( true ),
			'started'          => null,
			'finished'         => null,
			'cancel_requested' => null,
			'batches_done'     => 0,
			'batches'          => $batches,
		);

		// Nothing billable: nothing is held, and the job is done at once.
		if ( 0 === $plan['billable_words'] ) {
			$this->finish_job( $id, false );
		}

		return $this->api_answer( 'POST', $documented, 201, array( 'data' => $this->present_job( $id ) ) );
	}

	/**
	 * The site and the validated request of an estimate or submission, or the refusal.
	 *
	 * @param string              $documented Documented path.
	 * @param array<string,mixed> $credential Who calls.
	 * @param array<string,mixed> $input      Body.
	 * @return array{request?:array<string,mixed>,answer?:array<string,mixed>}
	 */
	private function resolve( string $documented, array $credential, array $input ): array {
		$site_id = $input['connected_site_id'] ?? null;

		if ( ! is_string( $site_id ) || '' === $site_id ) {
			return array( 'answer' => $this->api_error( 'POST', $documented, 422, 'validation_failed', array( 'connected_site_id' => array( 'Name the connected site with its id.' ) ) ) );
		}

		$site = $this->state['sites'][ $site_id ] ?? null;

		if ( ! is_array( $site ) || ( 'oauth' === $credential['kind'] && $this->authorized_site( $credential ) !== $site_id ) ) {
			return array( 'answer' => $this->api_error( 'POST', $documented, 404, 'resource_not_found' ) );
		}

		if ( $site['disconnected'] ) {
			return array( 'answer' => $this->api_error( 'POST', $documented, 409, 'connected_site_disconnected' ) );
		}

		$normalized = $this->normalize( $input, $site_id );

		if ( array() !== $normalized['errors'] ) {
			return array( 'answer' => $this->api_error( 'POST', $documented, 422, $normalized['language'] ? 'unsupported_language' : 'validation_failed', $normalized['errors'] ) );
		}

		return array( 'request' => $normalized['request'] );
	}

	/**
	 * Check a body in `sitechorus.segments.v1` and build the request: tags,
	 * effective glossaries, fingerprints and the estimate binding.
	 *
	 * @param array<string,mixed> $input Body.
	 * @param string              $site  Site ID.
	 * @return array{request:array<string,mixed>,errors:array<string,list<string>>,language:bool}
	 */
	private function normalize( array $input, string $site ): array {
		$errors   = array();
		$language = false;
		$add      = static function ( string $field, string $message ) use ( &$errors ): void {
			if ( count( $errors ) < 50 || isset( $errors[ $field ] ) ) {
				$errors[ $field ][] = $message;
			}
		};
		$text_ok  = static fn ( $value, int $max ): bool => null === $value || ( is_string( $value ) && mb_strlen( $value ) <= $max );

		$quality = $input['quality'] ?? null;

		if ( null === $quality ) {
			$quality = (string) $this->state['team']['default_quality'];
		} elseif ( ! in_array( $quality, array( 'economy', 'standard' ), true ) ) {
			$add( 'quality', 'The quality must be economy or standard.' );
			$quality = 'economy';
		}

		$estimate_id = $input['estimate_id'] ?? null;

		if ( null !== $estimate_id && ( ! is_string( $estimate_id ) || strlen( $estimate_id ) > 64 ) ) {
			$add( 'estimate_id', 'This must be text of at most 64 characters.' );
			$estimate_id = null;
		}

		$batches = $input['batches'] ?? null;
		$request = array(
			'site'        => $site,
			'quality'     => $quality,
			'estimate_id' => $estimate_id,
			'batches'     => array(),
			'binding'     => '',
		);

		if ( ! is_array( $batches ) || ! array_is_list( $batches ) || array() === $batches || count( $batches ) > self::LIMITS['batches'] ) {
			$add( 'batches', 'This must be a list with 1 to ' . self::LIMITS['batches'] . ' entries.' );

			return array(
				'request'  => $request,
				'errors'   => $errors,
				'language' => $language,
			);
		}

		$identities = array();
		$segments   = 0;
		$words      = 0;

		foreach ( $batches as $b => $batch ) {
			$at = "batches.{$b}";

			if ( ! is_array( $batch ) || array_is_list( $batch ) ) {
				$add( $at, 'This must be an object.' );
				continue;
			}

			$before = count( $errors );

			if ( 'sitechorus.segments.v1' !== ( $batch['format'] ?? null ) ) {
				$add( "{$at}.format", 'The format must be sitechorus.segments.v1.' );
			}

			$batch_id = $batch['batch_id'] ?? null;

			if ( ! is_string( $batch_id ) || '' === trim( $batch_id ) || strlen( $batch_id ) > 100 ) {
				$add( "{$at}.batch_id", 'This must be text of at most 100 characters.' );
			}

			$tags = array();

			foreach ( array( 'source_language', 'target_language' ) as $field ) {
				$tags[ $field ] = self::language_tag( $batch[ $field ] ?? null );

				if ( null === $tags[ $field ] ) {
					$language = $language || is_string( $batch[ $field ] ?? null );
					$add( "{$at}.{$field}", sprintf( 'The language "%s" is not supported. Supported languages: %s (with or without a region, such as pt-BR).', is_string( $batch[ $field ] ?? null ) ? mb_substr( $batch[ $field ], 0, 35 ) : '', implode( ', ', array_keys( self::LANGUAGES ) ) ) );
				}
			}

			if ( null !== $tags['source_language'] && $tags['source_language'] === $tags['target_language'] ) {
				$add( "{$at}.target_language", 'The target language is the same as the source language.' );
			}

			$notes = $batch['notes'] ?? null;

			if ( ! $text_ok( $notes, self::LIMITS['notes'] ) ) {
				$add( "{$at}.notes", 'This must be text of at most ' . self::LIMITS['notes'] . ' characters.' );
			}

			$glossary = $this->batch_glossary( $at . '.glossary', $batch['glossary'] ?? null, $add );
			$list     = $batch['segments'] ?? null;

			if ( ! is_array( $list ) || ! array_is_list( $list ) || array() === $list || count( $list ) > self::LIMITS['segments'] ) {
				$add( "{$at}.segments", 'This must be a list with 1 to ' . self::LIMITS['segments'] . ' entries.' );
				continue;
			}

			if ( count( $errors ) > $before || null === $tags['source_language'] || null === $tags['target_language'] ) {
				continue;
			}

			$notes      = is_string( $notes ) && '' !== trim( $notes ) ? trim( $notes ) : null;
			$normalized = array();
			$keys       = array();

			foreach ( $list as $s => $segment ) {
				$segment = $this->segment( "{$at}.segments.{$s}", $segment, $add, $text_ok );

				if ( null === $segment ) {
					continue;
				}

				if ( isset( $keys[ $segment['key'] ] ) ) {
					$add( "{$at}.segments.{$s}.key", 'Another segment in this batch has the same key.' );
					continue;
				}

				$keys[ $segment['key'] ] = true;
				$segment['fingerprint']  = hash( 'sha256', (string) wp_json_encode( array( $tags['source_language'], $segment['text'], $segment['context'], $tags['target_language'], $notes, $glossary, $segment['existing_translation'] ) ) );
				$normalized[]            = $segment;
				$words                  += $segment['words'];
				++$segments;
			}

			$identity = trim( (string) $batch_id ) . "\0" . $tags['target_language'];

			if ( isset( $identities[ $identity ] ) ) {
				$add( "{$at}.batch_id", 'Another batch in this request has the same batch_id and target language.' );
			}

			$identities[ $identity ] = true;
			$object                  = array();

			foreach ( array( 'kind', 'id', 'type', 'url' ) as $field ) {
				$value = is_array( $batch['object'] ?? null ) ? ( $batch['object'][ $field ] ?? null ) : null;

				if ( is_int( $value ) || ( is_string( $value ) && mb_strlen( $value ) <= 2048 ) ) {
					$object[ $field ] = $value;
				}
			}

			$request['batches'][] = array(
				'batch_id'        => trim( (string) $batch_id ),
				'source_language' => (string) $batch['source_language'],
				'target_language' => (string) $batch['target_language'],
				'source_tag'      => $tags['source_language'],
				'target_tag'      => $tags['target_language'],
				'object'          => array() === $object ? null : $object,
				'segments'        => $normalized,
			);
		}

		if ( array() === $errors && $segments > self::LIMITS['segments'] ) {
			$add( 'batches', "The request has {$segments} segments; at most " . self::LIMITS['segments'] . ' are accepted per request. Send several jobs.' );
		}

		if ( array() === $errors && $words > self::LIMITS['words'] ) {
			$add( 'batches', "The request has {$words} source words; at most " . self::LIMITS['words'] . ' are accepted per request. Send several jobs.' );
		}

		$request['binding'] = hash(
			'sha256',
			(string) wp_json_encode(
				array(
					$site,
					$quality,
					array_map(
						static fn ( array $batch ): array => array(
							$batch['batch_id'],
							$batch['target_tag'],
							array_map( static fn ( array $segment ): array => array( $segment['key'], $segment['fingerprint'], $segment['locked'] ), $batch['segments'] ),
						),
						$request['batches']
					),
				)
			)
		);

		return array(
			'request'  => $request,
			'errors'   => $errors,
			'language' => $language,
		);
	}

	/**
	 * One segment of a batch, null when it is refused.
	 *
	 * @param string   $at      Field path.
	 * @param mixed    $segment Segment.
	 * @param callable $add     Records a problem: field path, message.
	 * @param callable $text_ok Whether a value is null or text of at most so many characters.
	 * @return array<string,mixed>|null
	 */
	private function segment( string $at, $segment, callable $add, callable $text_ok ): ?array {
		if ( ! is_array( $segment ) || array_is_list( $segment ) ) {
			$add( $at, 'This must be an object.' );

			return null;
		}

		$ok     = true;
		$refuse = static function ( string $field, string $message ) use ( $add, &$ok ): void {
			$add( $field, $message );
			$ok = false;
		};

		$key = $segment['key'] ?? null;

		if ( ! is_string( $key ) || '' === $key || strlen( $key ) > 255 ) {
			$refuse( "{$at}.key", 'This must be text of at most 255 characters.' );
		}

		$hash = $segment['hash'] ?? null;

		if ( null !== $hash && ( ! is_string( $hash ) || strlen( $hash ) > 255 ) ) {
			$refuse( "{$at}.hash", 'This must be text of at most 255 characters.' );
		}

		$locked = $segment['locked'] ?? false;

		if ( ! is_bool( $locked ) ) {
			$refuse( "{$at}.locked", 'This must be true or false.' );
			$locked = false;
		}

		$text = $segment['text'] ?? null;

		if ( ! is_string( $text ) || mb_strlen( $text ) > self::LIMITS['text'] ) {
			$refuse( "{$at}.text", 'This must be text of at most ' . self::LIMITS['text'] . ' characters.' );
		} elseif ( ! $locked && '' === trim( self::strip( $text ) ) ) {
			$refuse( "{$at}.text", 'The text is empty. Send only segments with text, or mark the segment as locked.' );
		} elseif ( ! self::placeholders_ok( $text ) ) {
			$refuse( "{$at}.text", 'The placeholders are not well formed: every <n> needs its </n>, properly nested, and each number may appear once.' );
		}

		$existing = $segment['existing_translation'] ?? null;

		if ( ! $text_ok( $existing, self::LIMITS['text'] ) ) {
			$refuse( "{$at}.existing_translation", 'This must be text of at most ' . self::LIMITS['text'] . ' characters.' );
		}

		$context    = $segment['context'] ?? null;
		$normalized = array(
			'before'     => null,
			'after'      => null,
			'field'      => null,
			'max_length' => null,
		);

		if ( null !== $context && ( ! is_array( $context ) || ( array() !== $context && array_is_list( $context ) ) ) ) {
			$refuse( "{$at}.context", 'This must be an object.' );
		} elseif ( is_array( $context ) ) {
			foreach ( array( 'before', 'after' ) as $side ) {
				$value = $context[ $side ] ?? null;

				if ( ! $text_ok( $value, self::LIMITS['context'] ) ) {
					$refuse( "{$at}.context.{$side}", 'This must be text of at most ' . self::LIMITS['context'] . ' characters.' );
				} elseif ( is_string( $value ) && '' !== trim( $value ) ) {
					$normalized[ $side ] = $value;
				}
			}

			$field = $context['field'] ?? null;

			if ( null !== $field && ( ! is_string( $field ) || strlen( $field ) > 100 ) ) {
				$refuse( "{$at}.context.field", 'This must be text of at most 100 characters.' );
			} elseif ( is_string( $field ) && '' !== $field ) {
				$normalized['field'] = $field;
			}

			$max_length = $context['max_length'] ?? null;

			if ( null !== $max_length && ( ! is_int( $max_length ) || $max_length < 1 ) ) {
				$refuse( "{$at}.context.max_length", 'This must be a positive whole number.' );
			} elseif ( is_int( $max_length ) ) {
				$normalized['max_length'] = $max_length;
			}
		}

		if ( ! $ok ) {
			return null;
		}

		return array(
			'key'                  => (string) $key,
			'hash'                 => $hash,
			'text'                 => (string) $text,
			'context'              => $normalized,
			'existing_translation' => is_string( $existing ) && '' !== trim( $existing ) ? $existing : null,
			'locked'               => $locked,
			'words'                => self::words( (string) $text ),
		);
	}

	/**
	 * The batch's glossary, sorted by source term; the last entry of a term wins.
	 *
	 * @param string   $at      Field path.
	 * @param mixed    $entries Entries.
	 * @param callable $add     Records a problem: field path, message.
	 * @return list<array{source:string,target:string,note:string|null}>
	 */
	private function batch_glossary( string $at, $entries, callable $add ): array {
		if ( null === $entries ) {
			return array();
		}

		if ( ! is_array( $entries ) || ! array_is_list( $entries ) || count( $entries ) > self::LIMITS['glossary'] ) {
			$add( $at, 'This must be a list with 0 to ' . self::LIMITS['glossary'] . ' entries.' );

			return array();
		}

		$by_term = array();

		foreach ( $entries as $index => $entry ) {
			$source = is_array( $entry ) ? ( $entry['source'] ?? null ) : null;
			$target = is_array( $entry ) ? ( $entry['target'] ?? null ) : null;
			$note   = is_array( $entry ) ? ( $entry['note'] ?? null ) : null;
			$valid  = is_string( $source ) && '' !== trim( $source ) && mb_strlen( $source ) <= 200
				&& is_string( $target ) && '' !== trim( $target ) && mb_strlen( $target ) <= 200
				&& ( null === $note || ( is_string( $note ) && mb_strlen( $note ) <= 500 ) );

			if ( ! $valid ) {
				$add( "{$at}.{$index}", 'Each glossary entry needs a source and a target of at most 200 characters, and an optional note of at most 500.' );
				continue;
			}

			$by_term[ mb_strtolower( trim( $source ) ) ] = array(
				'source' => trim( $source ),
				'target' => trim( $target ),
				'note'   => is_string( $note ) && '' !== trim( $note ) ? trim( $note ) : null,
			);
		}

		ksort( $by_term, SORT_STRING );

		return array_values( $by_term );
	}

	/**
	 * What a request costs now: per segment `locked`, `memory`, `duplicate`
	 * or `billable`, the memory texts and the counts.
	 *
	 * @param array<string,mixed> $request Request.
	 * @return array<string,mixed>
	 */
	private function plan( array $request ): array {
		$plan = array(
			'kinds'          => array(),
			'memory'         => array(),
			'segments'       => 0,
			'locked'         => 0,
			'memory_hits'    => 0,
			'duplicates'     => 0,
			'source_words'   => 0,
			'billable_words' => 0,
		);
		$seen = array();

		foreach ( $request['batches'] as $b => $batch ) {
			foreach ( $batch['segments'] as $s => $segment ) {
				$fingerprint = $segment['fingerprint'];
				$remembered  = $segment['locked'] ? null : $this->remembered( $request['site'], $fingerprint, $request['quality'] );
				$kind        = match ( true ) {
					$segment['locked'] => 'locked',
					null !== $remembered => 'memory',
					isset( $seen[ $fingerprint ] ) => 'duplicate',
					default => 'billable',
				};

				++$plan['segments'];
				$plan['source_words']     += $segment['words'];
				$plan['kinds'][ $b ][ $s ] = $kind;

				if ( 'billable' === $kind ) {
					$seen[ $fingerprint ]    = true;
					$plan['billable_words'] += $segment['words'];
				} elseif ( 'memory' === $kind ) {
					$plan['memory'][ $fingerprint ] = $remembered;
					++$plan['memory_hits'];
				} elseif ( 'duplicate' === $kind ) {
					++$plan['duplicates'];
				} else {
					++$plan['locked'];
				}
			}
		}

		return $plan;
	}

	/**
	 * A remembered translation of the site made at this quality or a higher one.
	 *
	 * @param string $site        Site ID.
	 * @param string $fingerprint Fingerprint.
	 * @param string $quality     Quality.
	 * @return string|null
	 */
	private function remembered( string $site, string $fingerprint, string $quality ): ?string {
		$entries = $this->state['memory'][ $site ][ $fingerprint ] ?? array();

		if ( isset( $entries['standard'] ) ) {
			return $entries['standard'];
		}

		return 'economy' === $quality && isset( $entries['economy'] ) ? $entries['economy'] : null;
	}

	/**
	 * Billable words the free words cover now: economy only.
	 *
	 * @param string $quality  Quality.
	 * @param int    $billable Billable words.
	 * @return int
	 */
	private function allowance_for( string $quality, int $billable ): int {
		if ( 'economy' !== $quality || $billable <= 0 ) {
			return 0;
		}

		return min( $billable, max( 0, (int) $this->state['team']['words_left'] ) );
	}

	/**
	 * The rate of a quality.
	 *
	 * @param string $quality Quality.
	 * @return array{credits:int,per_words:int}
	 */
	private function rate( string $quality ): array {
		$rate = $this->state['rates'][ $quality ];

		return array(
			'credits'   => (int) $rate['credits'],
			'per_words' => (int) $rate['per_words'],
		);
	}

	/**
	 * Credits for words at a rate, rounded up.
	 *
	 * @param int                                $words Words.
	 * @param array{credits:int,per_words:int}   $rate  Rate.
	 * @return int
	 */
	private static function credits( int $words, array $rate ): int {
		if ( $words <= 0 ) {
			return 0;
		}

		return intdiv( $words * $rate['credits'] + $rate['per_words'] - 1, $rate['per_words'] );
	}

	/**
	 * Move a job on as far as the script lets this read; `$all` finishes it.
	 *
	 * @param string $id  Job ID.
	 * @param bool   $all Complete every batch now.
	 */
	private function advance( string $id, bool $all ): void {
		$job    = $this->state['jobs'][ $id ];
		$script = $this->state['script'];

		if ( in_array( $job['status'], array( 'completed', 'failed', 'cancelled' ), true ) || ( ! $all && $script['stall'] ) ) {
			return;
		}

		$limit   = $all || null === $script['batches_per_poll'] ? PHP_INT_MAX : (int) $script['batches_per_poll'];
		$elapsed = microtime( true ) - (float) $job['created'];
		$count   = count( $job['batches'] );
		$moved   = 0;

		while ( $this->state['jobs'][ $id ]['batches_done'] < $count && $moved < $limit ) {
			$next = (int) $this->state['jobs'][ $id ]['batches_done'];

			if ( ! $all && $elapsed < ( $next + 1 ) * (float) $script['batch_seconds'] ) {
				break;
			}

			$this->translate_batch( $id, $next );
			$this->state['jobs'][ $id ]['batches_done'] = $next + 1;
			++$moved;
		}

		if ( $moved > 0 && 'queued' === $this->state['jobs'][ $id ]['status'] ) {
			$this->state['jobs'][ $id ]['status']  = 'running';
			$this->state['jobs'][ $id ]['started'] = time();
		}

		if ( 0 === $this->count_segments( $id )['pending'] ) {
			$this->finish_job( $id, false );
		}
	}

	/**
	 * Translate the billable segments of one batch, and give repeats the same outcome.
	 *
	 * @param string $id    Job ID.
	 * @param int    $batch Batch index.
	 */
	private function translate_batch( string $id, int $batch ): void {
		$job = $this->state['jobs'][ $id ];

		foreach ( $job['batches'][ $batch ]['segments'] as $s => $segment ) {
			if ( 'pending' !== $segment['status'] || ! $segment['billable'] ) {
				continue;
			}

			// Another job may have translated the same text meanwhile.
			$remembered = $this->remembered( $job['site'], $segment['fingerprint'], $job['quality'] );
			$down       = true === ( $this->state['script']['outage'] ?? false );
			$failure    = null === $remembered ? ( $down ? 'provider_unavailable' : $this->take_segment_failure( $segment['key'] ) ) : null;
			$outcome    = array(
				'status'      => null === $failure ? 'translated' : 'error',
				'text'        => null,
				'from_memory' => null !== $remembered,
				'error'       => $failure,
			);

			if ( null === $failure ) {
				// Like a real model, the answer writes line breaks as "\n" whatever the source used.
				$usual           = '[' . self::language_name( $job['batches'][ $batch ]['target_tag'] ) . '] ' . str_replace( "\r\n", "\n", $segment['source'] );
				$outcome['text'] = $remembered ?? ( null === $this->model ? $usual : ( $this->model )( (string) $segment['source'], $usual ) );
			}

			if ( null === $remembered && null === $failure ) {
				$this->state['memory'][ $job['site'] ][ $segment['fingerprint'] ][ $job['quality'] ] = $outcome['text'];
			}

			$this->state['jobs'][ $id ]['batches'][ $batch ]['segments'][ $s ] = $outcome + $segment;

			// Repeats in the job were not sent; they share this outcome.
			foreach ( $this->state['jobs'][ $id ]['batches'] as $b => $other ) {
				foreach ( $other['segments'] as $o => $repeat ) {
					if ( 'pending' === $repeat['status'] && ! $repeat['billable'] && $repeat['fingerprint'] === $segment['fingerprint'] ) {
						$this->state['jobs'][ $id ]['batches'][ $b ]['segments'][ $o ] = $outcome + $repeat;
					}
				}
			}
		}
	}

	/**
	 * The error code a scripted failure gives this segment, null when none does.
	 *
	 * @param string $key Segment key.
	 * @return string|null
	 */
	private function take_segment_failure( string $key ): ?string {
		foreach ( $this->state['segment_failures'] as $index => $failure ) {
			if ( $failure['times'] > 0 && 1 === preg_match( $failure['match'], $key ) ) {
				--$this->state['segment_failures'][ $index ]['times'];

				return (string) $failure['code'];
			}
		}

		return null;
	}

	/**
	 * Cancel a job: pending segments end as `cancelled`, and the job settles. A finished job stays as it is.
	 *
	 * @param string $id Job ID.
	 */
	private function cancel_job( string $id ): void {
		if ( in_array( $this->state['jobs'][ $id ]['status'], array( 'completed', 'failed', 'cancelled' ), true ) ) {
			return;
		}

		$this->state['jobs'][ $id ]['cancel_requested'] = time();
		$this->finish_job( $id, true );
	}

	/**
	 * End a job and settle it once.
	 *
	 * @param string $id        Job ID.
	 * @param bool   $cancelled Whether it was cancelled.
	 */
	private function finish_job( string $id, bool $cancelled ): void {
		$job = $this->state['jobs'][ $id ];

		if ( $job['settled'] ) {
			return;
		}

		$translated       = 0;
		$translated_words = 0;
		$charged_words    = 0;

		foreach ( $job['batches'] as $b => $batch ) {
			foreach ( $batch['segments'] as $s => $segment ) {
				if ( 'pending' === $segment['status'] ) {
					$segment['status']                      = 'error';
					$segment['error']                       = 'cancelled';
					$job['batches'][ $b ]['segments'][ $s ] = $segment;
				}

				if ( 'translated' === $segment['status'] ) {
					++$translated;
					$translated_words += $segment['words'];
					$charged_words    += $segment['billable'] && ! $segment['from_memory'] ? $segment['words'] : 0;
				}
			}
		}

		$used    = min( (int) $job['words_held'], $charged_words );
		$charged = min( (int) $job['reserved'], self::credits( max( 0, $charged_words - $used ), $job['rate'] ) );

		// A waived charge releases the hold: nothing is charged, and the reservation goes back below.
		if ( true === ( $this->state['waive_charges'] ?? false ) ) {
			$charged = 0;
		}

		$job['status'] = match ( true ) {
			$cancelled => 'cancelled',
			$translated > 0 || 0 === $job['billable_words'] => 'completed',
			default => 'failed',
		};
		$job['finished']         = time();
		$job['translated_words'] = $translated_words;
		$job['charged_words']    = $charged_words;
		$job['charged']          = $charged;
		$job['words_used']       = $used;
		$job['settled']          = true;

		$team                       = $this->state['team'];
		$team['credits']            = (int) $team['credits'] + (int) $job['reserved'] - $charged;
		$team['words_left']         = (int) $team['words_left'] + (int) $job['words_held'] - $used;
		$team['usage_words']        = (int) $team['usage_words'] + $translated_words;
		$team['usage_credits']      = (int) $team['usage_credits'] + $charged;
		$this->state['team']        = $team;
		$this->state['jobs'][ $id ] = $job;
	}

	/**
	 * Segments of a job by status.
	 *
	 * @param string $id Job ID.
	 * @return array{pending:int,translated:int,skipped:int,error:int}
	 */
	private function count_segments( string $id ): array {
		$counts = array(
			'pending'    => 0,
			'translated' => 0,
			'skipped'    => 0,
			'error'      => 0,
		);

		foreach ( $this->state['jobs'][ $id ]['batches'] as $batch ) {
			foreach ( $batch['segments'] as $segment ) {
				++$counts[ $segment['status'] ];
			}
		}

		return $counts;
	}

	/**
	 * A job as the API shows it.
	 *
	 * @param string $id Job ID.
	 * @return array<string,mixed>
	 */
	private function present_job( string $id ): array {
		$job     = $this->state['jobs'][ $id ];
		$batches = array();

		foreach ( $job['batches'] as $batch ) {
			$segments = array();

			foreach ( $batch['segments'] as $segment ) {
				$result = array(
					'key'    => $segment['key'],
					'hash'   => $segment['hash'],
					'status' => $segment['status'],
				);

				$segments[] = match ( $segment['status'] ) {
					'translated' => $result + array(
						'text'        => $segment['text'],
						'from_memory' => $segment['from_memory'],
						'warning'     => null,
					),
					'skipped' => $result + array( 'reason' => 'locked' ),
					'error' => $result + array(
						'error' => array(
							'code'    => $segment['error'],
							'message' => self::SEGMENT_ERRORS[ $segment['error'] ],
						),
					),
					default => $result,
				};
			}

			$batches[] = array(
				'batch_id'        => $batch['batch_id'],
				'source_language' => $batch['source_language'],
				'target_language' => $batch['target_language'],
				'object'          => $batch['object'],
				'segments'        => $segments,
			);
		}

		return array(
			'id'                  => $id,
			'connected_site_id'   => $job['site'],
			'status'              => $job['status'],
			'quality'             => $job['quality'],
			'segments'            => $job['segments'],
			'source_words'        => $job['source_words'],
			'billable_words'      => $job['billable_words'],
			'progress'            => $this->count_segments( $id ),
			'credits'             => array(
				'reserved' => $job['reserved'],
				'charged'  => $job['charged'],
				'settled'  => $job['settled'],
			),
			// Held words stay unsettled until the end; a job that held none has used none.
			'allowance'           => array(
				'words_held' => $job['words_held'],
				'words_used' => $job['settled'] || 0 === $job['words_held'] ? (int) $job['words_used'] : null,
			),
			'rate'                => $job['rate'],
			'estimate_id'         => $job['estimate_id'],
			'cancel_requested_at' => null === $job['cancel_requested'] ? null : self::date( (int) $job['cancel_requested'] ),
			'created_at'          => self::date( (int) $job['created'] ),
			'started_at'          => null === $job['started'] ? null : self::date( (int) $job['started'] ),
			'finished_at'         => null === $job['finished'] ? null : self::date( (int) $job['finished'] ),
			'batches'             => $batches,
		);
	}

	/**
	 * The canonical form of a supported language tag (`pt-br` is `pt-BR`), null for any other.
	 *
	 * @param mixed $tag Tag.
	 * @return string|null
	 */
	private static function language_tag( $tag ): ?string {
		if ( ! is_string( $tag ) || 1 !== preg_match( '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $tag ) ) {
			return null;
		}

		$parts = explode( '-', $tag );
		$base  = strtolower( (string) array_shift( $parts ) );

		if ( ! isset( self::LANGUAGES[ $base ] ) ) {
			return null;
		}

		foreach ( $parts as $index => $part ) {
			$parts[ $index ] = match ( strlen( $part ) ) {
				2 => strtoupper( $part ),
				4 => ucfirst( strtolower( $part ) ),
				default => strtolower( $part ),
			};
		}

		return implode( '-', array_merge( array( $base ), $parts ) );
	}

	/**
	 * The English name of a tag: `German`, `Portuguese (BR)`.
	 *
	 * @param string $tag Canonical tag.
	 * @return string
	 */
	private static function language_name( string $tag ): string {
		$parts = explode( '-', $tag );
		$name  = self::LANGUAGES[ $parts[0] ];

		return count( $parts ) > 1 ? $name . ' (' . implode( '-', array_slice( $parts, 1 ) ) . ')' : $name;
	}

	/**
	 * A text without its placeholder tags.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function strip( string $text ): string {
		return (string) preg_replace( '#</?\d{1,4}/?>#', '', $text );
	}

	/**
	 * Source words of a text, without placeholder tags.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private static function words( string $text ): int {
		$words = preg_split( '/\s+/u', trim( self::strip( $text ) ), -1, PREG_SPLIT_NO_EMPTY );

		return is_array( $words ) ? count( $words ) : 0;
	}

	/**
	 * Whether every `<n>` is closed by `</n>`, properly nested, `<n/>` stands alone and each number appears once.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private static function placeholders_ok( string $text ): bool {
		preg_match_all( '#<(/?)(\d{1,4})(/?)>#', $text, $tags, PREG_SET_ORDER );

		$open = array();
		$seen = array();

		foreach ( $tags as $tag ) {
			$closing = '' !== $tag[1];
			$single  = '' !== $tag[3];
			$number  = $tag[2];

			if ( $closing && $single ) {
				return false;
			}

			if ( $closing ) {
				if ( array_pop( $open ) !== $number ) {
					return false;
				}

				continue;
			}

			if ( isset( $seen[ $number ] ) ) {
				return false;
			}

			$seen[ $number ] = true;

			if ( ! $single ) {
				$open[] = $number;
			}
		}

		return array() === $open;
	}

	/**
	 * `POST /connected-sites`.
	 *
	 * @param array<string,mixed> $credential Who calls.
	 * @param array<string,mixed> $input      Body.
	 * @return array<string,mixed>
	 */
	private function register_site( array $credential, array $input ): array {
		$documented = '/api/v1/connected-sites';
		$url        = is_string( $input['url'] ?? null ) ? rtrim( $input['url'], '/' ) : '';

		if ( '' === $url || ! is_string( $input['name'] ?? null ) || '' === $input['name'] ) {
			return $this->api_error( 'POST', $documented, 422, 'validation_failed', array( 'url' => array( 'The url field is required.' ) ) );
		}

		if ( 'key' === $credential['kind'] && 'translations' !== $credential['preset'] && 'full_access' !== $credential['preset'] ) {
			return $this->api_error( 'POST', $documented, 403, 'forbidden_ability' );
		}

		$admin = $input['admin_url'] ?? null;

		if ( is_string( $admin ) && self::origin( $admin ) !== self::origin( $url ) ) {
			return $this->api_error( 'POST', $documented, 422, 'validation_failed', array( 'admin_url' => array( 'The admin url must have the same scheme, host and port as the url.' ) ) );
		}

		$existing = null;

		foreach ( $this->state['sites'] as $id => $site ) {
			if ( $site['url'] === $url ) {
				$existing = $id;
			}
		}

		if ( 'oauth' === $credential['kind'] ) {
			$authorization = $this->state['authorizations'][ $credential['authorization'] ];
			$bound         = $authorization['site'];

			if ( null !== $bound && ( $this->state['sites'][ $bound ]['url'] ?? null ) !== $url ) {
				return $this->api_error( 'POST', $documented, 409, 'conflict', array( 'url' => array( 'This approval belongs to another site.' ) ) );
			}

			// The first registration of an approval must be on the host it was approved for (keys bind no host).
			$approved = is_string( $authorization['redirect_host'] ?? null ) ? $authorization['redirect_host'] : '';

			if ( null === $bound && '' !== $approved && self::authority( $url ) !== $approved ) {
				return $this->api_error( 'POST', $documented, 409, 'conflict', array( 'url' => array( 'This connection was approved for ' . $approved . '. Connect this site from its own WordPress admin.' ) ) );
			}
		}

		$created = null === $existing || $this->state['sites'][ $existing ]['disconnected'];
		$id      = $existing ?? 'site_' . $this->next();
		$before  = $this->state['sites'][ $id ] ?? array();

		$this->state['sites'][ $id ] = array(
			'url'            => $url,
			'admin_url'      => array_key_exists( 'admin_url', $input ) ? ( is_string( $admin ) ? $admin : null ) : ( $before['admin_url'] ?? null ),
			'name'           => (string) $input['name'],
			'plugin_version' => is_string( $input['plugin_version'] ?? null ) ? $input['plugin_version'] : null,
			'editions'       => is_array( $input['editions'] ?? null ) ? array_values( $input['editions'] ) : array(),
			'method'         => 'oauth' === $credential['kind'] ? 'oauth' : 'api_key',
			'disconnected'   => false,
			'created'        => $before['created'] ?? time(),
		);

		foreach ( $this->state['authorizations'] as $authorization => $record ) {
			$other = 'oauth' !== $credential['kind'] || $authorization !== $credential['authorization'];

			// One approval covers one site: an older approval of the site, or any after a key took over, is revoked.
			if ( $id === $record['site'] && $other ) {
				$this->state['authorizations'][ $authorization ]['revoked'] = true;
			}
		}

		if ( 'oauth' === $credential['kind'] ) {
			$this->state['authorizations'][ $credential['authorization'] ]['site'] = $id;
		}

		return $this->api_answer( 'POST', $documented, $created ? 201 : 200, array( 'data' => $this->site_record( $id ) ) );
	}

	/**
	 * A connected site as the API shows it.
	 *
	 * @param string $id Site ID.
	 * @return array<string,mixed>
	 */
	private function site_record( string $id ): array {
		$site      = $this->state['sites'][ $id ];
		$languages = array();
		$expires   = null;

		foreach ( $site['editions'] as $edition ) {
			if ( is_array( $edition ) && is_string( $edition['language'] ?? null ) ) {
				$languages[] = $edition['language'];
			}
		}

		foreach ( $this->state['authorizations'] as $record ) {
			if ( $id === $record['site'] && ! $record['revoked'] ) {
				$expires = self::date( $record['expires'] );
			}
		}

		return array(
			'id'               => $id,
			'url'              => $site['url'],
			'admin_url'        => $site['admin_url'],
			'name'             => $site['name'],
			'plugin_version'   => $site['plugin_version'],
			'editions'         => $site['editions'],
			'languages'        => array_values( array_unique( $languages ) ),
			'default_quality'  => $this->state['team']['default_quality'],
			'glossary'         => array(),
			'connection'       => array(
				'method'     => $site['method'],
				'expires_at' => 'oauth' === $site['method'] ? $expires : null,
			),
			'usage_this_month' => array(
				'period_start'     => gmdate( 'Y-m-01\T00:00:00\Z' ),
				'words_translated' => $this->state['team']['usage_words'],
				'credits_charged'  => $this->state['team']['usage_credits'],
			),
			'last_seen_at'     => self::date( time() ),
			'created_at'       => self::date( (int) $site['created'] ),
			'updated_at'       => self::date( time() ),
		);
	}

	/**
	 * `whoami`'s `team.translation_allowance`: the words, and the state
	 * (set, or derived: `granted` while the team has free words, else
	 * `none`), left out only for an UnSpar older than the field.
	 *
	 * @param array<string,mixed> $team The team.
	 * @return array<string,mixed>
	 */
	private static function allowance( array $team ): array {
		$allowance = array(
			'words_left'  => $team['words_left'],
			'words_total' => $team['words_total'],
		);
		$state     = $team['allowance_state'] ?? null;

		if ( 'omit' === $state ) {
			return $allowance;
		}

		return array( 'state' => is_string( $state ) ? $state : ( (int) $team['words_total'] > 0 ? 'granted' : 'none' ) ) + $allowance;
	}

	/**
	 * `whoami`.
	 *
	 * @param array<string,mixed> $credential Who calls.
	 * @return array<string,mixed>
	 */
	private function whoami( array $credential ): array {
		$team  = $this->state['team'];
		$sites = array();

		foreach ( $this->state['sites'] as $id => $site ) {
			$visible = 'oauth' === $credential['kind'] ? $this->state['authorizations'][ $credential['authorization'] ]['site'] === $id : true;

			if ( $visible && ! $site['disconnected'] ) {
				$sites[] = array(
					'id'   => $id,
					'url'  => $site['url'],
					'name' => $site['name'],
				);
			}
		}

		$may_write = 'oauth' === $credential['kind'] || in_array( $credential['preset'], array( 'translations', 'full_access' ), true );
		$whoami    = array(
			'team'            => array(
				'id'                    => $team['id'],
				'display_id'            => 'T-' . strtoupper( substr( md5( $team['id'] ), 0, 6 ) ),
				'name'                  => $team['name'],
				'plan'                  => 'none',
				'plan_label'            => null,
				'api_access'            => true,
				'personal'              => false,
				'credits'               => array(
					'balance'          => $team['credits'],
					'expires_at'       => null,
					'expiring_credits' => null,
				),
				'translation_allowance' => self::allowance( $team ),
			),
			'connected_sites' => $sites,
			'capabilities'    => array(
				self::capability( 'translations', 'Translations', true, $may_write ),
				self::capability( 'connected_sites', 'Connected sites', true, $may_write ),
				self::capability( 'credits', 'Credits', true, false ),
			),
			'project_scope'   => array(
				'mode'                         => 'all_projects',
				'selected_count'               => 0,
				'selected_projects'            => array(
					'data'     => array(),
					'has_more' => false,
				),
				'applies_to_team_level_groups' => true,
			),
			'rollout'         => array(
				'api_v1_enabled'                   => true,
				'cli_device_authorization_enabled' => false,
			),
			'channel'         => array(
				'name'                       => 'public_api_v1',
				'authority_contract_version' => '1',
			),
			'channels'        => (object) array(),
		);

		if ( 'oauth' === $credential['kind'] ) {
			$record               = $this->state['authorizations'][ $credential['authorization'] ];
			$whoami['connection'] = array(
				'id'          => $credential['authorization'],
				'client_name' => (string) ( $this->state['clients'][ $record['client_id'] ]['name'] ?? '' ),
				'scopes'      => array( 'translations' ),
				'approved_at' => self::date( (int) $record['approved'] ),
				'expires_at'  => self::date( (int) $record['expires'] ),
			);
		} else {
			$whoami['key'] = array(
				'id'           => $credential['id'],
				'display_id'   => 'K-' . strtoupper( substr( md5( (string) $credential['id'] ), 0, 6 ) ),
				'name'         => 'SiteChorus',
				'preset'       => $credential['preset'],
				'expiration'   => array(
					'state'      => 'no_expiration',
					'expires_at' => null,
				),
				'last_used_at' => self::date( time() ),
				'created_at'   => self::date( time() - DAY_IN_SECONDS ),
			);
		}

		return $whoami;
	}

	/**
	 * One capability group of `whoami`.
	 *
	 * @param string $id    Group.
	 * @param string $label Label.
	 * @param bool   $read  Read.
	 * @param bool   $write Write.
	 * @return array<string,mixed>
	 */
	private static function capability( string $id, string $label, bool $read, bool $write ): array {
		return array(
			'id'             => $id,
			'label'          => $label,
			'description'    => $label . '.',
			'read'           => $read,
			'write'          => $write,
			'scope_type'     => 'team',
			'plan_available' => true,
		);
	}

	/**
	 * The credential a bearer value is, null when UnSpar refuses it.
	 *
	 * @param string $bearer Bearer value.
	 * @return array<string,mixed>|null
	 */
	private function credential( string $bearer ): ?array {
		$key = $this->state['keys'][ $bearer ] ?? null;

		if ( is_array( $key ) ) {
			return array(
				'kind'   => 'key',
				'id'     => $key['id'],
				'preset' => $key['preset'],
			);
		}

		$access = $this->state['access'][ $bearer ] ?? null;

		if ( ! is_array( $access ) || $access['expires'] < time() || ! $this->authorization_active( (string) $access['authorization'] ) ) {
			return null;
		}

		return array(
			'kind'          => 'oauth',
			'authorization' => (string) $access['authorization'],
		);
	}

	/**
	 * What kind of credential a request carried, for the request log (never the value).
	 *
	 * @param string $bearer Bearer value.
	 * @return string `key`, `access`, `unknown` or `none`.
	 */
	private function credential_kind( string $bearer ): string {
		if ( '' === $bearer ) {
			return 'none';
		}

		if ( isset( $this->state['keys'][ $bearer ] ) ) {
			return 'key';
		}

		return isset( $this->state['access'][ $bearer ] ) ? 'access' : 'unknown';
	}

	/**
	 * Whether an authorization may be used.
	 *
	 * @param string $id Authorization ID.
	 * @return bool
	 */
	private function authorization_active( string $id ): bool {
		$record = $this->state['authorizations'][ $id ] ?? null;

		return is_array( $record ) && ! $record['revoked'] && $record['expires'] >= time();
	}

	/**
	 * An API answer, recorded for the contract test.
	 *
	 * @param string              $method HTTP method.
	 * @param string              $path   Documented path.
	 * @param int                 $status Status.
	 * @param array<string,mixed> $body   Body.
	 * @param array<string,string> $headers Headers.
	 * @return array<string,mixed>
	 */
	private function api_answer( string $method, string $path, int $status, array $body, array $headers = array() ): array {
		return $this->raw_answer( $method, $path, $status, (string) wp_json_encode( $body ), $headers );
	}

	/**
	 * An API answer from its encoded body, recorded for the contract test.
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $path    Documented path.
	 * @param int                  $status  Status.
	 * @param string               $body    JSON body.
	 * @param array<string,string> $headers Headers.
	 * @return array<string,mixed>
	 */
	private function raw_answer( string $method, string $path, int $status, string $body, array $headers = array() ): array {
		$this->api_answers[] = array(
			'method' => $method,
			'path'   => $path,
			'status' => $status,
			'body'   => json_decode( $body ),
		);

		$answer         = self::json( $status, array(), $headers );
		$answer['body'] = $body;

		return $answer;
	}

	/**
	 * An API error in UnSpar's envelope.
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $path    Documented path.
	 * @param int                  $status  Status.
	 * @param string               $code    Error code.
	 * @param array<string,mixed>  $details Details.
	 * @param array<string,string> $headers Headers.
	 * @return array<string,mixed>
	 */
	private function api_error( string $method, string $path, int $status, string $code, array $details = array(), array $headers = array() ): array {
		$body = array(
			'error'      => array(
				'code'    => $code,
				'message' => self::MESSAGES[ $code ] ?? 'The request could not be completed (' . $code . ').',
			),
			'request_id' => 'req_' . $this->next(),
		);

		// UnSpar leaves `details` out when there are none.
		if ( array() !== $details ) {
			$body['error']['details'] = $details;
		}

		return str_starts_with( $path, '/api/v1/' ) ? $this->api_answer( $method, $path, $status, $body, $headers ) : self::json( $status, $body, $headers );
	}

	/**
	 * The web server's answer to a body larger than it accepts: `413` with
	 * nginx's HTML page, not UnSpar's JSON envelope. Recorded for the
	 * contract test as that page, the one documented answer without the
	 * envelope.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path.
	 * @return array<string,mixed>
	 */
	private function too_large( string $method, string $path ): array {
		$page = "<html>\r\n<head><title>413 Request Entity Too Large</title></head>\r\n<body>\r\n<center><h1>413 Request Entity Too Large</h1></center>\r\n<hr><center>nginx</center>\r\n</body>\r\n</html>\r\n";

		if ( str_starts_with( $path, '/api/v1/' ) ) {
			$this->api_answers[] = array(
				'method' => $method,
				'path'   => self::documented( $path ),
				'status' => 413,
				'body'   => $page,
			);
		}

		return array(
			'headers'  => array( 'content-type' => 'text/html' ),
			'body'     => $page,
			'response' => array(
				'code'    => 413,
				'message' => 'Request Entity Too Large',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * `invalid_grant` of the token endpoint.
	 *
	 * @return array<string,mixed>
	 */
	private static function invalid_grant(): array {
		return self::json(
			400,
			array(
				'error'             => 'invalid_grant',
				'error_description' => 'The provided authorization grant is invalid, expired or revoked.',
			)
		);
	}

	/**
	 * A JSON answer as `WP_Http` returns it.
	 *
	 * @param int                  $status  Status.
	 * @param array<string,mixed>  $body    Body.
	 * @param array<string,string> $headers Headers.
	 * @return array<string,mixed>
	 */
	private static function json( int $status, array $body, array $headers = array() ): array {
		return array(
			'headers'  => array( 'content-type' => 'application/json' ) + $headers,
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Query parameters of an address.
	 *
	 * @param string $url Address.
	 * @return array<string,string>
	 */
	public static function query( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $params );

		return array_map( 'strval', array_filter( $params, 'is_string' ) );
	}

	/**
	 * The host of an address with its port when that is not 80 or 443,
	 * lowercase and without trailing dots, as UnSpar records the host of an
	 * approval's redirect address and compares a site's address with it.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function authority( string $url ): string {
		$parts = wp_parse_url( $url );
		$host  = rtrim( strtolower( (string) ( is_array( $parts ) ? ( $parts['host'] ?? '' ) : '' ) ), '.' );
		$port  = is_array( $parts ) && isset( $parts['port'] ) ? (int) $parts['port'] : null;

		return null === $port || 80 === $port || 443 === $port ? $host : $host . ':' . $port;
	}

	/**
	 * Scheme, host and port of an address.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function origin( string $url ): string {
		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );

		return $scheme . '://' . strtolower( (string) ( $parts['host'] ?? '' ) ) . ':' . ( $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
	}

	/**
	 * An ISO 8601 time.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private static function date( int $time ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	/**
	 * A random token.
	 *
	 * @return string
	 */
	private function token(): string {
		return bin2hex( random_bytes( 20 ) );
	}

	/**
	 * The next number of an ID.
	 *
	 * @return int
	 */
	private function next(): int {
		$this->state['sequence'] = (int) $this->state['sequence'] + 1;

		return $this->state['sequence'];
	}

	/**
	 * Keep the state for the next request on a lab.
	 */
	public function save(): void {
		if ( $this->persist ) {
			update_option( self::LAB_OPTION, $this->state, false );
		}
	}
}
