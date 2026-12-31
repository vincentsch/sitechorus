<?php
/**
 * A DeepL that lives inside the WordPress process.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Sources\DeepL\DeepLSource;
use WP_Error;
use WpOrg\Requests\Utility\CaseInsensitiveDictionary;

/**
 * Answers every request SiteChorus makes to DeepL's API through the
 * `pre_http_request` filter, as DeepL's API reference describes it
 * (developers.deepl.com, read on 2026-12-16), and no friendlier:
 *
 * - **Hosts and keys.** Free keys (ending in `:fx`) work only on
 *   `https://api-free.deepl.com`, other keys only on `https://api.deepl.com`;
 *   another base (a lab's `SITECHORUS_DEEPL_URL`) takes both. A key is read
 *   only from the header `Authorization: DeepL-Auth-Key <key>`; a missing,
 *   unknown or revoked key, or a key on the other host, is `403`. Every
 *   answer has DeepL's error shape `{ "message": … }`.
 * - **`GET /v2/usage`**: `character_count` and `character_limit` of the
 *   key's plan in the current period, `1000000000000` for a plan without a
 *   limit; a paid key also reports its own `api_key_character_count` and
 *   `api_key_character_limit`.
 * - **`GET /v3/languages?resource=translate_text`**: languages with BCP 47
 *   codes, `usable_as_source`, `usable_as_target`, `status` and `features`
 *   (`formality`, `glossary`, `style_rules` for the targets that take
 *   custom instructions, `tag_handling`); `resource=glossary` lists the
 *   languages of glossaries.
 * - **`POST /v2/translate`** with a JSON body: more than 128 KiB is `413`;
 *   then `text` (a list of strings), `target_lang` (a target),
 *   `source_lang` (a source, optional), `tag_handling`, `formality` (`more`
 *   and `less` fail for a target without formality, `prefer_more` and
 *   `prefer_less` never do), `custom_instructions` (at most 10 of at most
 *   300 characters, only for targets with `style_rules`; together with a
 *   glossary they are fine) and `glossary_id` (an unknown or foreign ID is
 *   `404`, a glossary without a dictionary for the pair `400`) are checked
 *   in that order and a wrong one is `400`. Then the characters are
 *   counted: those of each text without its XML elements, plus
 *   `count_more()` per text (`context` is free). A plan, or a paid key's own
 *   limit, that they would pass is `456` and nothing is translated.
 *   Translated texts are `[DE] ` (the target code) before the text, with
 *   every XML element kept as it came; a text that is not well-formed XML
 *   under `tag_handling: "xml"` is `400`.
 * - **Glossaries (v3)**: `POST /v3/glossaries` (`201`), `GET` and `DELETE
 *   /v3/glossaries/{id}` and `PUT /v3/glossaries/{id}/dictionaries` (`200`;
 *   replaces a pair's entries or adds the pair). Entries are TSV; an empty
 *   term, a line without exactly one tab, a duplicate term, a phrase over
 *   1,024 bytes, or a glossary that mixes a base target with its variants
 *   is `400`; an unknown or foreign ID `404`. A dictionary with a base
 *   target (`de`) serves every variant of it (`DE`, `EN-GB` for `en`).
 *
 * Tests script it: `fail()` (a status such as 403, 413, 429, 456, 500,
 * 503, 504 or 529; `timeout`, a timeout after the request was sent;
 * `refused`, a connection refused before anything was sent; `malformed`, a
 * `200` that is not DeepL's JSON; `short`, a translation missing), with
 * the characters of a translation counted where DeepL may have worked
 * (504, `timeout`, `malformed`, `short`); `go_down()` (every translation is
 * 503 or 500, with a `Retry-After` if wanted, until `come_back()`);
 * `set_usage()`, `revoke_key()`, `count_more()`, `delete_glossary()` and
 * `delete_dictionary()` as a person would in the DeepL account.
 *
 * It contains no SiteChorus code, so it cannot agree with the plugin by
 * accident.
 */
final class FakeDeepL {

	public const FREE = 'https://api-free.deepl.com';
	public const PAID = 'https://api.deepl.com';

	/**
	 * A Free key (DeepL API Free, 500,000 characters, 20,000 used) and a
	 * paid key (no character limit). Labs document the Free key.
	 */
	public const FREE_KEY = 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b3f9a:fx';
	public const PAID_KEY = 'b2c3d4e5-f6a7-4b8c-9d0e-1f2a3b4c7c2e';

	/**
	 * What DeepL answers as the limit of a plan without one.
	 */
	public const NO_LIMIT = 1000000000000;

	/**
	 * Option the lab keeps the state in.
	 */
	public const LAB_OPTION = 'sitechorus_lab_fake_deepl';

	/**
	 * The largest request body, in bytes.
	 */
	public const MAX_BODY = 131072;

	/**
	 * Languages for text translation: name, source, target and features.
	 */
	private const LANGUAGES = array(
		'ar'      => array( 'Arabic', true, true, array( 'glossary' ) ),
		'cs'      => array( 'Czech', true, true, array( 'glossary' ) ),
		'da'      => array( 'Danish', true, true, array( 'glossary' ) ),
		'de'      => array( 'German', true, true, array( 'formality', 'glossary', 'style_rules' ) ),
		'el'      => array( 'Greek', true, true, array( 'glossary' ) ),
		'en'      => array( 'English', true, false, array( 'glossary' ) ),
		'en-GB'   => array( 'English (British)', false, true, array( 'glossary', 'style_rules' ) ),
		'en-US'   => array( 'English (American)', false, true, array( 'glossary', 'style_rules' ) ),
		'es'      => array( 'Spanish', true, true, array( 'formality', 'glossary', 'style_rules' ) ),
		'es-419'  => array( 'Spanish (Latin American)', false, true, array( 'formality', 'glossary', 'style_rules' ) ),
		'fi'      => array( 'Finnish', true, true, array( 'glossary' ) ),
		'fr'      => array( 'French', true, true, array( 'formality', 'glossary', 'style_rules' ) ),
		'it'      => array( 'Italian', true, true, array( 'formality', 'glossary', 'style_rules' ) ),
		'ja'      => array( 'Japanese', true, true, array( 'formality', 'glossary', 'style_rules' ) ),
		'ko'      => array( 'Korean', true, true, array( 'glossary', 'style_rules' ) ),
		'nb'      => array( 'Norwegian (Bokmål)', true, true, array( 'glossary' ) ),
		'nl'      => array( 'Dutch', true, true, array( 'formality', 'glossary' ) ),
		'pl'      => array( 'Polish', true, true, array( 'formality', 'glossary' ) ),
		'pt'      => array( 'Portuguese', true, false, array( 'glossary' ) ),
		'pt-BR'   => array( 'Portuguese (Brazilian)', false, true, array( 'formality', 'glossary' ) ),
		'pt-PT'   => array( 'Portuguese (European)', false, true, array( 'formality', 'glossary' ) ),
		'ru'      => array( 'Russian', true, true, array( 'formality', 'glossary' ) ),
		'sv'      => array( 'Swedish', true, true, array( 'glossary' ) ),
		'th'      => array( 'Thai', true, true, array() ),
		'tr'      => array( 'Turkish', true, true, array( 'glossary' ) ),
		'uk'      => array( 'Ukrainian', true, true, array( 'glossary' ) ),
		'zh'      => array( 'Chinese', true, false, array( 'glossary' ) ),
		'zh-Hans' => array( 'Chinese (simplified)', false, true, array( 'glossary', 'style_rules' ) ),
		'zh-Hant' => array( 'Chinese (traditional)', false, true, array( 'glossary', 'style_rules' ) ),
	);

	/**
	 * Variant targets a glossary dictionary may name besides base codes.
	 */
	private const GLOSSARY_VARIANTS = array( 'de-ch', 'de-de', 'en-gb', 'en-us', 'es-419', 'es-es', 'fr-ca', 'fr-fr', 'pt-br', 'pt-pt', 'zh-hans', 'zh-hant' );

	/**
	 * Most custom instructions, and their length.
	 */
	private const MAX_INSTRUCTIONS       = 10;
	private const MAX_INSTRUCTION_LENGTH = 300;

	/**
	 * Most bytes of a glossary's name or one of its phrases.
	 */
	private const MAX_PHRASE_BYTES = 1024;

	/**
	 * Requests seen, in order.
	 *
	 * @var list<array<string,mixed>>
	 */
	public array $requests = array();

	/**
	 * Whether translations come back without their tags, as when DeepL
	 * drops the markers of a link.
	 *
	 * @var bool
	 */
	public bool $drop_tags = false;

	/**
	 * Keys, usage and glossaries.
	 *
	 * @var array<string,mixed>
	 */
	private array $state;

	/**
	 * Scripted failures.
	 *
	 * @var list<array{match:string,with:string|int,times:int}>
	 */
	private array $failures = array();

	/**
	 * What every translation is answered with while DeepL is down, null while it works.
	 *
	 * @var array{status:int,retry_after:int|null}|null
	 */
	private ?array $outage = null;

	/**
	 * Characters counted per text beyond its own.
	 *
	 * @var int
	 */
	private int $more = 0;

	/**
	 * Base address other than DeepL's own, or empty.
	 *
	 * @var string
	 */
	private string $base;

	/**
	 * Whether the state is kept in the lab option.
	 *
	 * @var bool
	 */
	private bool $persist;

	/**
	 * Create the fake.
	 *
	 * @param string $base    A base address other than DeepL's two hosts, or empty for those.
	 * @param bool   $persist Keep the state in the lab option.
	 */
	public function __construct( string $base = '', bool $persist = false ) {
		$this->base    = rtrim( $base, '/' );
		$this->persist = $persist;
		$stored        = $persist ? get_option( self::LAB_OPTION ) : null;
		$this->state   = is_array( $stored ) ? $stored + self::fresh_state() : self::fresh_state();
	}

	/**
	 * The two documented keys and no glossaries.
	 *
	 * @return array<string,mixed>
	 */
	public static function fresh_state(): array {
		return array(
			'keys'       => array(
				self::FREE_KEY => self::account( 20000, 500000 ),
				self::PAID_KEY => self::account( 1234567, self::NO_LIMIT ),
			),
			'glossaries' => array(),
			'sequence'   => 0,
		);
	}

	/**
	 * Answer DeepL's requests from now on.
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
	 * A new key.
	 *
	 * @param bool $free  Whether it is a Free key.
	 * @param int  $used  Characters used.
	 * @param int  $limit The plan's limit.
	 * @return string
	 */
	public function add_key( bool $free = true, int $used = 0, int $limit = 500000 ): string {
		$key = wp_generate_uuid4() . ( $free ? ':fx' : '' );

		$this->state['keys'][ $key ] = self::account( $used, $limit );
		$this->save();

		return $key;
	}

	/**
	 * Revoke a key, as a person does in the DeepL account.
	 *
	 * @param string $key Key.
	 */
	public function revoke_key( string $key ): void {
		$this->state['keys'][ $key ]['revoked'] = true;
		$this->save();
	}

	/**
	 * Set what a key's plan used and allows; for a paid key also the
	 * key's own limit.
	 *
	 * @param string   $key       Key.
	 * @param int      $used      Characters used.
	 * @param int      $limit     The plan's limit.
	 * @param int|null $key_limit The key's own limit, null for none.
	 */
	public function set_usage( string $key, int $used, int $limit, ?int $key_limit = null ): void {
		$this->state['keys'][ $key ]['used']      = $used;
		$this->state['keys'][ $key ]['limit']     = $limit;
		$this->state['keys'][ $key ]['key_used']  = $used;
		$this->state['keys'][ $key ]['key_limit'] = $key_limit ?? self::NO_LIMIT;
		$this->save();
	}

	/**
	 * What a key's plan used and allows.
	 *
	 * @param string $key Key.
	 * @return array{used:int,limit:int}
	 */
	public function usage( string $key ): array {
		return array(
			'used'  => (int) $this->state['keys'][ $key ]['used'],
			'limit' => (int) $this->state['keys'][ $key ]['limit'],
		);
	}

	/**
	 * Count this many characters more per text than the text has, as a
	 * DeepL that counts differently from SiteChorus would.
	 *
	 * @param int $characters Characters.
	 */
	public function count_more( int $characters ): void {
		$this->more = max( 0, $characters );
	}

	/**
	 * Fail the next requests whose path matches.
	 *
	 * @param string     $pattern Regular expression on the path.
	 * @param string|int $with    An HTTP status, `timeout`, `refused`, `malformed` or `short`.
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
	 * DeepL translates nothing until `come_back()`: every translation is
	 * answered with a server error.
	 *
	 * @param int      $status      503 (DeepL asks to try again) or 500.
	 * @param int|null $retry_after Seconds of the answer's `Retry-After` header, null for none.
	 */
	public function go_down( int $status = 503, ?int $retry_after = null ): void {
		$this->outage = array(
			'status'      => $status,
			'retry_after' => $retry_after,
		);
	}

	/**
	 * DeepL translates again.
	 */
	public function come_back(): void {
		$this->outage = null;
	}

	/**
	 * Let a minute pass for the plan's use as the site stored it: its last
	 * answer and its last try become older than
	 * `DeepLSource::USAGE_REUSE_SECONDS`, so the next estimate asks DeepL
	 * again instead of reusing them.
	 */
	public static function let_a_minute_pass(): void {
		$stored = get_option( Account::OPTION );

		if ( ! is_array( $stored ) ) {
			return;
		}

		$before = gmdate( 'Y-m-d\TH:i:s\Z', time() - DeepLSource::USAGE_REUSE_SECONDS - 1 );

		if ( is_array( $stored['usage'] ?? null ) ) {
			$stored['usage']['checked_at'] = $before;
		}

		if ( isset( $stored['usage_asked_at'] ) ) {
			$stored['usage_asked_at'] = $before;
		}

		update_option( Account::OPTION, $stored, false );
	}

	/**
	 * The glossaries, by ID.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function glossaries(): array {
		return $this->state['glossaries'];
	}

	/**
	 * Delete a glossary, as a person does in the DeepL account.
	 *
	 * @param string $id Glossary ID.
	 */
	public function delete_glossary( string $id ): void {
		unset( $this->state['glossaries'][ $id ] );
		$this->save();
	}

	/**
	 * Delete a glossary's dictionary, as a person does in the DeepL account.
	 *
	 * @param string $id     Glossary ID.
	 * @param string $source Source language.
	 * @param string $target Target language.
	 */
	public function delete_dictionary( string $id, string $source, string $target ): void {
		unset( $this->state['glossaries'][ $id ]['dictionaries'][ strtolower( $source ) . '>' . strtolower( $target ) ] );
		$this->save();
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
	 * The `pre_http_request` filter.
	 *
	 * @param mixed  $preempt Answer so far.
	 * @param mixed  $args    Request arguments.
	 * @param string $url     Address.
	 * @return mixed
	 */
	public function answer( $preempt, $args, $url ) {
		$url  = (string) $url;
		$host = $this->host_of( $url );

		if ( null === $host ) {
			return $preempt;
		}

		$args    = is_array( $args ) ? $args : array();
		$rest    = substr( $url, strlen( $host ) );
		$path    = (string) wp_parse_url( $rest, PHP_URL_PATH );
		$method  = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$headers = array_change_key_case( is_array( $args['headers'] ?? null ) ? $args['headers'] : array() );
		$body    = (string) ( $args['body'] ?? '' );
		$input   = str_contains( (string) ( $headers['content-type'] ?? '' ), 'json' ) ? json_decode( $body, true ) : null;
		$auth    = (string) ( $headers['authorization'] ?? '' );
		$key     = str_starts_with( $auth, 'DeepL-Auth-Key ' ) ? substr( $auth, strlen( 'DeepL-Auth-Key ' ) ) : '';

		parse_str( (string) wp_parse_url( $rest, PHP_URL_QUERY ), $query );

		$this->requests[] = array(
			'method'     => $method,
			'host'       => $host,
			'path'       => $path,
			'query'      => $query,
			'url'        => $url,
			'key'        => $key,
			'body'       => $input,
			'bytes'      => strlen( $body ),
			'timeout'    => $args['timeout'] ?? null,
			'user_agent' => (string) ( $headers['user-agent'] ?? '' ),
		);

		$scripted = $this->scripted( $path, $key, $input );

		if ( null !== $scripted ) {
			$this->save();

			return $scripted;
		}

		if ( strlen( $body ) > self::MAX_BODY ) {
			return self::json( 413, array( 'message' => 'Request Entity Too Large' ) );
		}

		$refusal = $this->refusal( $host, $key );

		if ( null !== $refusal ) {
			return $refusal;
		}

		$is_json = is_array( json_decode( $body, true ) );
		$input   = is_array( $input ) ? $input : array();
		$answer  = match ( true ) {
			'GET' === $method && '/v2/usage' === $path => $this->usage_answer( $key ),
			'GET' === $method && '/v3/languages' === $path => self::languages( is_string( $query['resource'] ?? null ) ? $query['resource'] : '' ),
			'POST' === $method && '/v2/translate' === $path => $this->translate( $key, $input, $is_json ),
			'POST' === $method && '/v3/glossaries' === $path => $this->create_glossary( $key, $input ),
			'GET' === $method && '/v3/glossaries' === $path => $this->list_glossaries( $key ),
			1 === preg_match( '#^/v3/glossaries/([^/]+)$#', $path, $id ) && 'GET' === $method => $this->glossary_answer( $key, rawurldecode( $id[1] ) ),
			1 === preg_match( '#^/v3/glossaries/([^/]+)$#', $path, $id ) && 'DELETE' === $method => $this->delete_glossary_answer( $key, rawurldecode( $id[1] ) ),
			1 === preg_match( '#^/v3/glossaries/([^/]+)/dictionaries$#', $path, $id ) && 'PUT' === $method => $this->replace_dictionary( $key, rawurldecode( $id[1] ), $input ),
			default => self::json( 404, array( 'message' => 'Not found' ) ),
		};

		$this->save();

		return $answer;
	}

	/**
	 * The base of an address the fake answers, or null.
	 *
	 * @param string $url Address.
	 * @return string|null
	 */
	private function host_of( string $url ): ?string {
		foreach ( '' === $this->base ? array( self::FREE, self::PAID ) : array( $this->base ) as $base ) {
			if ( str_starts_with( $url, $base . '/' ) ) {
				return $base;
			}
		}

		return null;
	}

	/**
	 * A scripted failure for this request, or null.
	 *
	 * @param string $path  Path.
	 * @param string $key   Key.
	 * @param mixed  $input Body.
	 * @return array<string,mixed>|WP_Error|null
	 */
	private function scripted( string $path, string $key, mixed $input ): array|WP_Error|null {
		if ( null !== $this->outage && '/v2/translate' === $path ) {
			$answer = self::json( $this->outage['status'], array( 'message' => self::message( $this->outage['status'] ) ) );

			if ( null !== $this->outage['retry_after'] ) {
				$answer['headers']['Retry-After'] = (string) $this->outage['retry_after'];
			}

			return $answer;
		}

		foreach ( $this->failures as $index => $failure ) {
			if ( $failure['times'] < 1 || 1 !== preg_match( $failure['match'], $path ) ) {
				continue;
			}

			--$this->failures[ $index ]['times'];
			$with        = $failure['with'];
			$translating = '/v2/translate' === $path && is_array( $input ) && is_array( $input['text'] ?? null );

			// Where DeepL may have worked, its characters count.
			if ( $translating && in_array( $with, array( 504, 'timeout', 'malformed', 'short' ), true ) && isset( $this->state['keys'][ $key ] ) ) {
				$this->bill( $key, $this->characters( $input['text'] ) );
			}

			return match ( $with ) {
				'timeout' => new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received' ),
				'refused' => new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to api.deepl.com port 443 after 3 ms: Could not connect to server' ),
				'malformed' => array(
					'headers'  => self::headers( array( 'Content-Type' => 'text/html' ) ),
					'body'     => '<html><body>upstream answered</body></html>',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				),
				'short' => self::json( 200, array( 'translations' => array_slice( self::echoed( $translating ? $input['text'] : array() ), 1 ) ) ),
				default => self::json( (int) $with, array( 'message' => self::message( (int) $with ) ) ),
			};
		}//end foreach

		return null;
	}

	/**
	 * Texts as translations that are their own text.
	 *
	 * @param array<mixed> $texts Texts.
	 * @return list<array{detected_source_language:string,text:string}>
	 */
	private static function echoed( array $texts ): array {
		$translations = array();

		foreach ( $texts as $text ) {
			$translations[] = array(
				'detected_source_language' => 'EN',
				'text'                     => (string) $text,
			);
		}

		return $translations;
	}

	/**
	 * DeepL's message for a status.
	 *
	 * @param int $status Status.
	 * @return string
	 */
	private static function message( int $status ): string {
		return match ( $status ) {
			400 => 'Bad request.',
			403 => 'Authorization failure, check auth_key',
			404 => 'Not found',
			413 => 'Request Entity Too Large',
			429, 529 => 'Too many requests',
			456 => 'Quota Exceeded',
			503 => 'Service unavailable',
			504 => 'Resource currently unavailable. Try again later.',
			default => 'Internal error',
		};
	}

	/**
	 * A refused key, or null.
	 *
	 * @param string $host Base the request went to.
	 * @param string $key  Key.
	 * @return array<string,mixed>|null
	 */
	private function refusal( string $host, string $key ): ?array {
		$account = $this->state['keys'][ $key ] ?? null;

		if ( '' === $key || ! is_array( $account ) || true === $account['revoked'] ) {
			return self::json( 403, array( 'message' => 'Authorization failure, check auth_key' ) );
		}

		$free = str_ends_with( $key, ':fx' );

		if ( '' === $this->base && ( self::FREE === $host ) !== $free ) {
			return self::json( 403, array( 'message' => 'Wrong endpoint. Use ' . ( $free ? self::FREE : self::PAID ) ) );
		}

		return null;
	}

	/**
	 * `GET /v2/usage`.
	 *
	 * @param string $key Key.
	 * @return array<string,mixed>
	 */
	private function usage_answer( string $key ): array {
		$account = $this->state['keys'][ $key ];
		$body    = array(
			'character_count' => (int) $account['used'],
			'character_limit' => (int) $account['limit'],
		);

		if ( ! str_ends_with( $key, ':fx' ) ) {
			$body['api_key_character_count'] = (int) $account['key_used'];
			$body['api_key_character_limit'] = (int) $account['key_limit'];
		}

		return self::json( 200, $body );
	}

	/**
	 * `GET /v3/languages`.
	 *
	 * @param string $kind Resource, such as `translate_text`.
	 * @return array<string,mixed>
	 */
	private static function languages( string $kind ): array {
		if ( 'translate_text' !== $kind && 'glossary' !== $kind ) {
			return self::json( 400, array( 'message' => "Value for 'resource' not supported." ) );
		}

		$list = array();

		foreach ( self::LANGUAGES as $code => $language ) {
			$features = array();

			foreach ( 'glossary' === $kind ? array() : array_merge( $language[3], array( 'tag_handling' ) ) as $feature ) {
				$features[ $feature ] = array( 'status' => 'stable' );
			}

			if ( 'glossary' === $kind && ! in_array( 'glossary', $language[3], true ) ) {
				continue;
			}

			$list[] = array(
				'lang'             => $code,
				'name'             => $language[0],
				'usable_as_source' => $language[1],
				'usable_as_target' => $language[2],
				'status'           => 'stable',
				'features'         => (object) $features,
			);
		}

		return self::json( 200, $list );
	}

	/**
	 * `POST /v2/translate`.
	 *
	 * @param string              $key   Key.
	 * @param array<string,mixed> $input Body.
	 * @param bool                $json  Whether the body was JSON.
	 * @return array<string,mixed>
	 */
	private function translate( string $key, array $input, bool $json ): array {
		$texts = $input['text'] ?? null;

		if ( ! $json || ! is_array( $texts ) || ! array_is_list( $texts ) || array() === $texts || array() !== array_filter( $texts, static fn ( mixed $text ): bool => ! is_string( $text ) ) ) {
			return self::bad( "Value for 'text' not supported." );
		}

		$target = self::find_language( $input['target_lang'] ?? null, 'target' );

		if ( null === $target ) {
			return self::bad( "Value for 'target_lang' not supported." );
		}

		$source = null;

		if ( array_key_exists( 'source_lang', $input ) ) {
			$source = self::find_language( $input['source_lang'], 'source' );

			if ( null === $source ) {
				return self::bad( "Value for 'source_lang' not supported." );
			}
		}

		$tags = $input['tag_handling'] ?? null;

		if ( null !== $tags && 'xml' !== $tags && 'html' !== $tags ) {
			return self::bad( "Value for 'tag_handling' not supported." );
		}

		$features  = self::LANGUAGES[ $target ][3];
		$formality = $input['formality'] ?? 'default';

		if ( ! in_array( $formality, array( 'default', 'more', 'less', 'prefer_more', 'prefer_less' ), true ) ) {
			return self::bad( "Value for 'formality' not supported." );
		}

		if ( ( 'more' === $formality || 'less' === $formality ) && ! in_array( 'formality', $features, true ) ) {
			return self::bad( "'formality' is not supported for given 'target_lang'." );
		}

		if ( array_key_exists( 'custom_instructions', $input ) ) {
			$instructions = $input['custom_instructions'];

			if ( ! is_array( $instructions ) || ! array_is_list( $instructions ) || count( $instructions ) > self::MAX_INSTRUCTIONS ) {
				return self::bad( "Value for 'custom_instructions' not supported." );
			}

			foreach ( $instructions as $instruction ) {
				if ( ! is_string( $instruction ) || '' === trim( $instruction ) || mb_strlen( $instruction ) > self::MAX_INSTRUCTION_LENGTH ) {
					return self::bad( 'Each custom instruction can contain a maximum of 300 characters.' );
				}
			}

			if ( ! in_array( 'style_rules', $features, true ) ) {
				return self::bad( "'custom_instructions' is not supported for given 'target_lang'." );
			}
		}

		$detected = $source ?? 'en';

		if ( array_key_exists( 'glossary_id', $input ) ) {
			$glossary = is_string( $input['glossary_id'] ) ? ( $this->state['glossaries'][ $input['glossary_id'] ] ?? null ) : null;

			if ( ! is_array( $glossary ) || $glossary['owner'] !== $key ) {
				return self::json( 404, array( 'message' => 'Glossary not found' ) );
			}

			if ( null === self::dictionary_for( $glossary, $detected, $target ) ) {
				return self::bad( 'The glossary has no dictionary for this language pair.' );
			}
		}

		if ( 'xml' === $tags ) {
			foreach ( $texts as $text ) {
				if ( ! self::well_formed( $text ) ) {
					return self::bad( 'Tag handling parsing failed, please check input.' );
				}
			}
		}

		$characters = $this->characters( $texts );

		if ( ! $this->bill( $key, $characters ) ) {
			return self::json( 456, array( 'message' => 'Quota Exceeded' ) );
		}

		$prefix = '[' . strtoupper( $target ) . '] ';
		$drop   = $this->drop_tags;

		return self::json(
			200,
			array(
				'translations' => array_map(
					static fn ( string $text ): array => array(
						'detected_source_language' => strtoupper( $detected ),
						'text'                     => '' === $text ? '' : $prefix . ( $drop ? (string) preg_replace( '#</?x[0-9]+/?>#', '', $text ) : $text ),
					),
					$texts
				),
			)
		);
	}

	/**
	 * Count characters against a key's plan and the key's own limit.
	 *
	 * @param string $key        Key.
	 * @param int    $characters Characters.
	 * @return bool Whether they fit, and were counted.
	 */
	private function bill( string $key, int $characters ): bool {
		$account = $this->state['keys'][ $key ];

		if ( $account['used'] + $characters > $account['limit'] || $account['key_used'] + $characters > $account['key_limit'] ) {
			return false;
		}

		$this->state['keys'][ $key ]['used']     = $account['used'] + $characters;
		$this->state['keys'][ $key ]['key_used'] = $account['key_used'] + $characters;

		return true;
	}

	/**
	 * The characters DeepL counts for texts: each without its XML
	 * elements, plus what `count_more()` adds.
	 *
	 * @param array<mixed> $texts Texts.
	 * @return int
	 */
	private function characters( array $texts ): int {
		$count = 0;

		foreach ( $texts as $text ) {
			$plain  = html_entity_decode( (string) preg_replace( '#<[^>]*>#', '', (string) $text ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
			$count += mb_strlen( $plain ) + $this->more;
		}

		return $count;
	}

	/**
	 * Whether a text is well-formed XML content: every element closed in
	 * order, every `&` an entity.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private static function well_formed( string $text ): bool {
		$open = array();

		if ( 1 === preg_match( '/&(?!(?:amp|lt|gt|quot|apos|#[0-9]+|#x[0-9a-fA-F]+);)/', $text ) ) {
			return false;
		}

		preg_match_all( '#<(/?)([A-Za-z_][A-Za-z0-9_.-]*)\s*(/?)>|<|>#', $text, $matches, PREG_SET_ORDER );

		foreach ( $matches as $match ) {
			if ( ! isset( $match[2] ) ) {
				return false;
			}

			if ( '/' === $match[3] ) {
				continue;
			}

			if ( '/' === $match[1] ) {
				if ( array_pop( $open ) !== $match[2] ) {
					return false;
				}

				continue;
			}

			$open[] = $match[2];
		}

		return array() === $open;
	}

	/**
	 * A language code DeepL lists for a role, as its key in `LANGUAGES`.
	 *
	 * @param mixed  $code Code, in any case.
	 * @param string $role `source` or `target`.
	 * @return string|null
	 */
	private static function find_language( mixed $code, string $role ): ?string {
		if ( ! is_string( $code ) ) {
			return null;
		}

		foreach ( self::LANGUAGES as $known => $language ) {
			if ( strtolower( $known ) === strtolower( $code ) && ( 'source' === $role ? $language[1] : $language[2] ) ) {
				return $known;
			}
		}

		return null;
	}

	/**
	 * The dictionary of a glossary that serves a pair: the exact target, or
	 * the base of a variant target.
	 *
	 * @param array<string,mixed> $glossary Glossary.
	 * @param string              $source   Source language.
	 * @param string              $target   Target language.
	 * @return array<string,mixed>|null
	 */
	private static function dictionary_for( array $glossary, string $source, string $target ): ?array {
		$source = strtolower( explode( '-', $source )[0] );
		$target = strtolower( $target );
		$base   = explode( '-', $target )[0];

		return $glossary['dictionaries'][ $source . '>' . $target ] ?? $glossary['dictionaries'][ $source . '>' . $base ] ?? null;
	}

	/**
	 * `POST /v3/glossaries`.
	 *
	 * @param string              $key   Key.
	 * @param array<string,mixed> $input Body.
	 * @return array<string,mixed>
	 */
	private function create_glossary( string $key, array $input ): array {
		$name = $input['name'] ?? null;

		if ( ! is_string( $name ) || '' === trim( $name ) || strlen( $name ) > self::MAX_PHRASE_BYTES ) {
			return self::bad( "Value for 'name' not supported." );
		}

		if ( ! is_array( $input['dictionaries'] ?? null ) || array() === $input['dictionaries'] ) {
			return self::bad( "Value for 'dictionaries' not supported." );
		}

		$dictionaries = array();

		foreach ( $input['dictionaries'] as $dictionary ) {
			$read = is_array( $dictionary ) ? self::read_dictionary( $dictionary ) : 'Value for \'dictionaries\' not supported.';

			if ( is_string( $read ) ) {
				return self::bad( $read );
			}

			$dictionaries[ $read['source_lang'] . '>' . $read['target_lang'] ] = $read;
		}

		$mixed = self::mixes_variants( $dictionaries );

		if ( null !== $mixed ) {
			return self::bad( $mixed );
		}

		$owned = array_filter( $this->state['glossaries'], static fn ( array $glossary ): bool => $glossary['owner'] === $key );

		if ( count( $owned ) >= 1000 ) {
			return self::json( 456, array( 'message' => 'Quota Exceeded' ) );
		}

		$this->state['sequence'] = (int) $this->state['sequence'] + 1;
		$id                      = sprintf( 'def3a26b-3e84-45b3-84ae-0c0aaf3%05d', (int) $this->state['sequence'] );

		$this->state['glossaries'][ $id ] = array(
			'owner'         => $key,
			'name'          => $name,
			'dictionaries'  => $dictionaries,
			'creation_time' => gmdate( 'Y-m-d\TH:i:s.v\Z' ),
		);

		return self::json( 201, self::describe( $id, $this->state['glossaries'][ $id ] ) );
	}

	/**
	 * `GET /v3/glossaries`.
	 *
	 * @param string $key Key.
	 * @return array<string,mixed>
	 */
	private function list_glossaries( string $key ): array {
		$list = array();

		foreach ( $this->state['glossaries'] as $id => $glossary ) {
			if ( $glossary['owner'] === $key ) {
				$list[] = self::describe( (string) $id, $glossary );
			}
		}

		return self::json( 200, array( 'glossaries' => $list ) );
	}

	/**
	 * `GET /v3/glossaries/{id}`.
	 *
	 * @param string $key Key.
	 * @param string $id  Glossary ID.
	 * @return array<string,mixed>
	 */
	private function glossary_answer( string $key, string $id ): array {
		$glossary = $this->state['glossaries'][ $id ] ?? null;

		if ( ! is_array( $glossary ) || $glossary['owner'] !== $key ) {
			return self::json( 404, array( 'message' => 'Glossary not found' ) );
		}

		return self::json( 200, self::describe( $id, $glossary ) );
	}

	/**
	 * `DELETE /v3/glossaries/{id}`.
	 *
	 * @param string $key Key.
	 * @param string $id  Glossary ID.
	 * @return array<string,mixed>
	 */
	private function delete_glossary_answer( string $key, string $id ): array {
		$glossary = $this->state['glossaries'][ $id ] ?? null;

		if ( ! is_array( $glossary ) || $glossary['owner'] !== $key ) {
			return self::json( 404, array( 'message' => 'Glossary not found' ) );
		}

		unset( $this->state['glossaries'][ $id ] );

		return array(
			'headers'  => self::headers( array() ),
			'body'     => '',
			'response' => array(
				'code'    => 204,
				'message' => 'No Content',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * `PUT /v3/glossaries/{id}/dictionaries`: replace a pair's entries, or
	 * add the pair.
	 *
	 * @param string              $key   Key.
	 * @param string              $id    Glossary ID.
	 * @param array<string,mixed> $input Body.
	 * @return array<string,mixed>
	 */
	private function replace_dictionary( string $key, string $id, array $input ): array {
		$glossary = $this->state['glossaries'][ $id ] ?? null;

		if ( ! is_array( $glossary ) || $glossary['owner'] !== $key ) {
			return self::json( 404, array( 'message' => 'Glossary not found' ) );
		}

		$read = self::read_dictionary( $input );

		if ( is_string( $read ) ) {
			return self::bad( $read );
		}

		$dictionaries = $glossary['dictionaries'];
		$dictionaries[ $read['source_lang'] . '>' . $read['target_lang'] ] = $read;
		$mixed = self::mixes_variants( $dictionaries );

		if ( null !== $mixed ) {
			return self::bad( $mixed );
		}

		$this->state['glossaries'][ $id ]['dictionaries'] = $dictionaries;

		return self::json(
			200,
			array(
				'source_lang' => $read['source_lang'],
				'target_lang' => $read['target_lang'],
				'entry_count' => count( $read['entries'] ),
			)
		);
	}

	/**
	 * A dictionary as DeepL takes it, or why not.
	 *
	 * @param array<string,mixed> $dictionary Dictionary.
	 * @return array{source_lang:string,target_lang:string,entries:array<string,string>}|string
	 */
	private static function read_dictionary( array $dictionary ): array|string {
		$source = is_string( $dictionary['source_lang'] ?? null ) ? strtolower( $dictionary['source_lang'] ) : '';
		$target = is_string( $dictionary['target_lang'] ?? null ) ? strtolower( $dictionary['target_lang'] ) : '';
		$bases  = array();

		foreach ( self::LANGUAGES as $code => $language ) {
			if ( ! str_contains( $code, '-' ) && in_array( 'glossary', $language[3], true ) ) {
				$bases[] = $code;
			}
		}

		if ( ! in_array( $source, $bases, true ) ) {
			return "Value for 'source_lang' not supported.";
		}

		if ( ! in_array( $target, $bases, true ) && ! in_array( $target, self::GLOSSARY_VARIANTS, true ) ) {
			return "Value for 'target_lang' not supported.";
		}

		if ( 'tsv' !== ( $dictionary['entries_format'] ?? 'tsv' ) || ! is_string( $dictionary['entries'] ?? null ) ) {
			return "Value for 'entries' not supported.";
		}

		$entries = array();

		$lines = preg_split( '/\r?\n/', $dictionary['entries'] );

		foreach ( false === $lines ? array() : $lines as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}

			$fields = explode( "\t", $line );

			if ( 2 !== count( $fields ) || '' === trim( $fields[0] ) || '' === trim( $fields[1] ) || trim( $fields[0] ) !== $fields[0] || trim( $fields[1] ) !== $fields[1] ) {
				return 'Invalid glossary entries provided.';
			}

			if ( strlen( $fields[0] ) > self::MAX_PHRASE_BYTES || strlen( $fields[1] ) > self::MAX_PHRASE_BYTES ) {
				return 'Glossary entries are too long.';
			}

			if ( isset( $entries[ $fields[0] ] ) ) {
				return 'Duplicate source entries in the glossary.';
			}

			$entries[ $fields[0] ] = $fields[1];
		}

		if ( array() === $entries ) {
			return 'Invalid glossary entries provided.';
		}

		return array(
			'source_lang' => $source,
			'target_lang' => $target,
			'entries'     => $entries,
		);
	}

	/**
	 * Why a glossary's dictionaries mix a base target with its variants,
	 * or null.
	 *
	 * @param array<string,array<string,mixed>> $dictionaries Dictionaries.
	 * @return string|null
	 */
	private static function mixes_variants( array $dictionaries ): ?string {
		$forms = array();

		foreach ( $dictionaries as $dictionary ) {
			$target = (string) $dictionary['target_lang'];
			$family = $dictionary['source_lang'] . '>' . explode( '-', $target )[0];

			$forms[ $family ][ str_contains( $target, '-' ) ? 'variant' : 'base' ] = true;
		}

		foreach ( $forms as $form ) {
			if ( count( $form ) > 1 ) {
				return 'A glossary uses either a base target language or its variants, not both.';
			}
		}

		return null;
	}

	/**
	 * A glossary as DeepL describes it.
	 *
	 * @param string              $id       ID.
	 * @param array<string,mixed> $glossary Glossary.
	 * @return array<string,mixed>
	 */
	private static function describe( string $id, array $glossary ): array {
		return array(
			'glossary_id'   => $id,
			'name'          => $glossary['name'],
			'dictionaries'  => array_values(
				array_map(
					static fn ( array $dictionary ): array => array(
						'source_lang' => $dictionary['source_lang'],
						'target_lang' => $dictionary['target_lang'],
						'entry_count' => count( $dictionary['entries'] ),
					),
					$glossary['dictionaries']
				)
			),
			'creation_time' => $glossary['creation_time'],
		);
	}

	/**
	 * A new account's facts.
	 *
	 * @param int $used  Characters used.
	 * @param int $limit The plan's limit.
	 * @return array<string,mixed>
	 */
	private static function account( int $used, int $limit ): array {
		return array(
			'used'      => $used,
			'limit'     => $limit,
			'key_used'  => $used,
			'key_limit' => self::NO_LIMIT,
			'revoked'   => false,
		);
	}

	/**
	 * A `400` with DeepL's message.
	 *
	 * @param string $message Message.
	 * @return array<string,mixed>
	 */
	private static function bad( string $message ): array {
		return self::json( 400, array( 'message' => $message ) );
	}

	/**
	 * A JSON answer as `WP_Http` returns it.
	 *
	 * @param int   $status Status.
	 * @param mixed $body   Body.
	 * @return array<string,mixed>
	 */
	private static function json( int $status, mixed $body ): array {
		return array(
			'headers'  => self::headers( array( 'Content-Type' => 'application/json' ) ),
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
	 * Headers as WordPress gives them for a real answer: an object that
	 * takes every spelling of a name, never a plain array.
	 *
	 * @param array<string,string> $headers Headers.
	 * @return CaseInsensitiveDictionary
	 */
	private static function headers( array $headers ): CaseInsensitiveDictionary {
		return new CaseInsensitiveDictionary( $headers );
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
