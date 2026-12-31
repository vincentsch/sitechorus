<?php
/**
 * The stored DeepL key and what SiteChorus learned with it.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\DeepL;

use SiteChorus\Security\SecretBox;

/**
 * Everything SiteChorus keeps about DeepL, in the option `sitechorus_deepl`
 * (never autoloaded):
 *
 * - `key`: the API key sealed with `Security\SecretBox`, its last four
 *   characters (without the `:fx` of a Free key), the plan its form says
 *   (`free` for a key that ends in `:fx`, else `paid`), who saved it and
 *   when, and when DeepL refused it in a call after it was saved;
 * - `usage`: the characters the plan has used and its limit as DeepL last
 *   reported them, and when;
 * - `usage_asked_at`: when SiteChorus last asked DeepL for them before an
 *   estimate, answered or not, so DeepL is asked at most once a minute;
 * - `languages`: DeepL's target languages (with whether each takes
 *   formality, custom instructions and glossaries) and source languages
 *   (with whether each takes glossaries), from the last key check;
 * - `glossary`: the DeepL glossary SiteChorus made for the site's
 *   glossary, with a fingerprint of the entries of each language pair it
 *   holds.
 *
 * Removing the key forgets all of it; uninstalling the plugin always does.
 * The key is opened only to call DeepL and is never shown again: `export()`
 * is the secret-free view.
 *
 * @phpstan-type Usage array{used:int,limit:int,checked_at:string}
 * @phpstan-type StoredUsage array{used:int,limit:int,checked_at:string,spent:int}
 * @phpstan-type TargetLanguage array{code:string,name:string,formality:bool,instructions:bool,glossary:bool}
 * @phpstan-type SourceLanguage array{code:string,name:string,glossary:bool}
 * @phpstan-type Languages array{target:list<TargetLanguage>,source:list<SourceLanguage>,checked_at:string}
 * @phpstan-type Glossary array{id:string,pairs:array<string,string>}
 */
final class Account {

	public const OPTION = 'sitechorus_deepl';

	public const PLAN_FREE = 'free';
	public const PLAN_PAID = 'paid';

	/**
	 * The states of the saved key.
	 */
	public const KEY_NONE       = 'none';
	public const KEY_UNREADABLE = 'unreadable';
	public const KEY_REFUSED    = 'refused';
	public const KEY_OK         = 'ok';

	/**
	 * DeepL reports a plan without a character limit with a limit this
	 * large or larger (one trillion characters).
	 */
	public const NO_LIMIT = 1000000000000;

	/**
	 * Seals and opens the key.
	 *
	 * @var SecretBox
	 */
	private SecretBox $box;

	/**
	 * Create the store.
	 *
	 * @param SecretBox|null $box Seals and opens the key.
	 */
	public function __construct( ?SecretBox $box = null ) {
		$this->box = $box ?? new SecretBox();
	}

	/**
	 * Whether a key is a Free key, by its form: DeepL's Free keys end in
	 * `:fx`.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function is_free_key( string $key ): bool {
		return str_ends_with( $key, ':fx' );
	}

	/**
	 * The last four characters of a key, without the `:fx` of a Free key.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function ends_with_of( string $key ): string {
		$body = self::is_free_key( $key ) ? substr( $key, 0, -3 ) : $key;

		return substr( $body, -4 );
	}

	/**
	 * The state of the saved key: none saved, saved but no longer readable
	 * (the site's security keys changed, or the database was copied to
	 * another site), refused by DeepL in a call after it was saved, or ok.
	 *
	 * @return string One of the `KEY_*` constants.
	 */
	public function state(): string {
		$key = $this->stored_key();

		if ( null === $key ) {
			return self::KEY_NONE;
		}

		if ( null === $this->box->open( $key['sealed'] ) ) {
			return self::KEY_UNREADABLE;
		}

		return '' === $key['refused_at'] ? self::KEY_OK : self::KEY_REFUSED;
	}

	/**
	 * The saved key, opened, or null when none is saved or it cannot be
	 * read.
	 *
	 * @return string|null
	 */
	public function key(): ?string {
		$key = $this->stored_key();

		return null === $key ? null : $this->box->open( $key['sealed'] );
	}

	/**
	 * What may be said about the saved key: its last four characters, the
	 * plan its form says, who saved it and when. Null when none is saved.
	 *
	 * @return array{ends_with:string,plan:string,saved_at:string,saved_by:int,refused_at:string}|null
	 */
	public function key_facts(): ?array {
		$key = $this->stored_key();

		if ( null === $key ) {
			return null;
		}

		unset( $key['sealed'] );

		return $key;
	}

	/**
	 * Save a key that DeepL just accepted, with what the check found. A new
	 * key replaces everything known about the old one, the glossary too: it
	 * may belong to another DeepL account.
	 *
	 * @param string         $key       Key.
	 * @param int            $user_id   Who saved it.
	 * @param Usage|null     $usage     The plan's use, as the check found it.
	 * @param Languages|null $languages DeepL's languages, as the check found them.
	 */
	public function save_key( string $key, int $user_id, ?array $usage, ?array $languages ): void {
		$data = array(
			'key' => array(
				'sealed'     => $this->box->seal( $key ),
				'ends_with'  => self::ends_with_of( $key ),
				'plan'       => self::is_free_key( $key ) ? self::PLAN_FREE : self::PLAN_PAID,
				'saved_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'saved_by'   => $user_id,
				'refused_at' => '',
			),
		);

		if ( null !== $usage ) {
			$data['usage'] = $usage;
		}

		if ( null !== $languages ) {
			$data['languages'] = $languages;
		}

		update_option( self::OPTION, $data, false );
	}

	/**
	 * Forget the key and everything learned with it, on this site only.
	 */
	public static function forget(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Forget who saved the key, for the erasure of their personal data; the
	 * key stays.
	 *
	 * @param int $user_id User ID.
	 * @return bool Whether the key was saved by them.
	 */
	public function forget_saver( int $user_id ): bool {
		$key = $this->stored_key();

		if ( null === $key || $user_id <= 0 || $user_id !== $key['saved_by'] ) {
			return false;
		}

		$key['saved_by'] = 0;
		$this->change( array( 'key' => $key ) );

		return true;
	}

	/**
	 * Remember that DeepL refused the saved key in a call.
	 */
	public function mark_refused(): void {
		$key = $this->stored_key();

		if ( null === $key || '' !== $key['refused_at'] ) {
			return;
		}

		$key['refused_at'] = gmdate( 'Y-m-d\TH:i:s\Z' );
		$this->change( array( 'key' => $key ) );
	}

	/**
	 * Store the plan's use DeepL just reported. An answer means the key
	 * works again, so a refusal is forgotten.
	 *
	 * @param int $used  Characters used.
	 * @param int $limit The plan's limit.
	 */
	public function store_usage( int $used, int $limit ): void {
		$changes = array(
			'usage' => array(
				'used'       => max( 0, $used ),
				'limit'      => max( 0, $limit ),
				'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
		);
		$key     = $this->stored_key();

		if ( null !== $key && '' !== $key['refused_at'] ) {
			$key['refused_at'] = '';
			$changes['key']    = $key;
		}

		$this->change( $changes );
	}

	/**
	 * The plan's use as DeepL last reported it, with `spent`: the
	 * characters this site sent DeepL to translate since (`count_spent()`).
	 *
	 * @return StoredUsage|null
	 */
	public function usage(): ?array {
		$usage = $this->raw()['usage'] ?? null;

		if ( ! is_array( $usage ) || ! is_int( $usage['used'] ?? null ) || ! is_int( $usage['limit'] ?? null ) ) {
			return null;
		}

		return array(
			'used'       => $usage['used'],
			'limit'      => $usage['limit'],
			'checked_at' => is_string( $usage['checked_at'] ?? null ) ? $usage['checked_at'] : '',
			'spent'      => is_int( $usage['spent'] ?? null ) ? max( 0, $usage['spent'] ) : 0,
		);
	}

	/**
	 * Count characters this site just had DeepL translate, against the
	 * plan's use DeepL last reported: an estimate that reuses that answer
	 * within its minute counts them too. The next answer replaces both.
	 * Nothing is counted while no answer is stored.
	 *
	 * @param int $characters Characters sent.
	 */
	public function count_spent( int $characters ): void {
		$usage = $this->raw( true )['usage'] ?? null;

		if ( $characters < 1 || ! is_array( $usage ) ) {
			return;
		}

		$usage['spent'] = ( is_int( $usage['spent'] ?? null ) ? max( 0, $usage['spent'] ) : 0 ) + $characters;

		$this->change( array( 'usage' => $usage ) );
	}

	/**
	 * When SiteChorus last asked DeepL for the plan's use before an
	 * estimate, whether DeepL answered or not.
	 *
	 * @return string ISO 8601 time, '' when never.
	 */
	public function usage_asked_at(): string {
		$at = $this->raw()['usage_asked_at'] ?? '';

		return is_string( $at ) ? $at : '';
	}

	/**
	 * Note that DeepL is asked for the plan's use now, before the answer
	 * comes, so a request in parallel waits for this one instead of asking
	 * too.
	 */
	public function note_usage_asked(): void {
		$this->change( array( 'usage_asked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ) ) );
	}

	/**
	 * Whether a reported limit is a real one: DeepL reports a plan without a
	 * limit with a huge number.
	 *
	 * @param int $limit Limit.
	 * @return bool
	 */
	public static function has_limit( int $limit ): bool {
		return $limit > 0 && $limit < self::NO_LIMIT;
	}

	/**
	 * Store DeepL's languages, as the last key check found them.
	 *
	 * @param array<string,mixed> $languages Languages.
	 * @phpstan-param Languages $languages
	 */
	public function store_languages( array $languages ): void {
		$this->change( array( 'languages' => $languages ) );
	}

	/**
	 * DeepL's languages from the last key check.
	 *
	 * @return Languages|null
	 */
	public function languages(): ?array {
		$languages = $this->raw()['languages'] ?? null;

		if ( ! is_array( $languages ) || ! is_array( $languages['target'] ?? null ) || array() === $languages['target'] ) {
			return null;
		}

		$target = array();

		foreach ( $languages['target'] as $language ) {
			if ( is_array( $language ) && is_string( $language['code'] ?? null ) ) {
				$target[] = array(
					'code'         => $language['code'],
					'name'         => is_string( $language['name'] ?? null ) ? $language['name'] : $language['code'],
					'formality'    => true === ( $language['formality'] ?? false ),
					'instructions' => true === ( $language['instructions'] ?? false ),
					'glossary'     => true === ( $language['glossary'] ?? false ),
				);
			}
		}

		$source = array();

		foreach ( is_array( $languages['source'] ?? null ) ? $languages['source'] : array() as $language ) {
			if ( is_array( $language ) && is_string( $language['code'] ?? null ) ) {
				$source[] = array(
					'code'     => $language['code'],
					'name'     => is_string( $language['name'] ?? null ) ? $language['name'] : $language['code'],
					'glossary' => true === ( $language['glossary'] ?? false ),
				);
			}
		}

		return array(
			'target'     => $target,
			'source'     => $source,
			'checked_at' => is_string( $languages['checked_at'] ?? null ) ? $languages['checked_at'] : '',
		);
	}

	/**
	 * The DeepL glossary SiteChorus made, with the fingerprint of each
	 * language pair it holds (`en>de`).
	 *
	 * @return Glossary|null
	 */
	public function glossary(): ?array {
		$glossary = $this->raw( true )['glossary'] ?? null;

		if ( ! is_array( $glossary ) || ! is_string( $glossary['id'] ?? null ) || '' === $glossary['id'] ) {
			return null;
		}

		return array(
			'id'    => $glossary['id'],
			'pairs' => is_array( $glossary['pairs'] ?? null ) ? array_map( 'strval', $glossary['pairs'] ) : array(),
		);
	}

	/**
	 * Store the glossary SiteChorus made or changed.
	 *
	 * @param string               $id    DeepL's glossary ID.
	 * @param array<string,string> $pairs Fingerprint of the entries by language pair.
	 */
	public function store_glossary( string $id, array $pairs ): void {
		$this->change(
			array(
				'glossary' => array(
					'id'    => $id,
					'pairs' => $pairs,
				),
			)
		);
	}

	/**
	 * Forget the glossary, after DeepL said it no longer knows it.
	 */
	public function forget_glossary(): void {
		$data = $this->raw( true );

		if ( ! isset( $data['glossary'] ) ) {
			return;
		}

		unset( $data['glossary'] );
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Everything stored, without the key: for debugging and support.
	 *
	 * @return array<string,mixed>
	 */
	public function export(): array {
		$data = $this->raw();

		if ( is_array( $data['key'] ?? null ) ) {
			$data['key']['sealed'] = '(sealed)';
		}

		return $data;
	}

	/**
	 * The stored key record.
	 *
	 * @return array{sealed:string,ends_with:string,plan:string,saved_at:string,saved_by:int,refused_at:string}|null
	 */
	private function stored_key(): ?array {
		$key = $this->raw()['key'] ?? null;

		if ( ! is_array( $key ) || ! is_string( $key['sealed'] ?? null ) || '' === $key['sealed'] ) {
			return null;
		}

		return array(
			'sealed'     => $key['sealed'],
			'ends_with'  => is_string( $key['ends_with'] ?? null ) ? $key['ends_with'] : '',
			'plan'       => self::PLAN_FREE === ( $key['plan'] ?? null ) ? self::PLAN_FREE : self::PLAN_PAID,
			'saved_at'   => is_string( $key['saved_at'] ?? null ) ? $key['saved_at'] : '',
			'saved_by'   => is_int( $key['saved_by'] ?? null ) ? $key['saved_by'] : 0,
			'refused_at' => is_string( $key['refused_at'] ?? null ) ? $key['refused_at'] : '',
		);
	}

	/**
	 * The stored data.
	 *
	 * @param bool $fresh Read past the object cache, for values a parallel run may have changed.
	 * @return array<string,mixed>
	 */
	private function raw( bool $fresh = false ): array {
		if ( $fresh ) {
			wp_cache_delete( self::OPTION, 'options' );
		}

		$data = get_option( self::OPTION, array() );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Merge changes into the stored data. Nothing is stored without a key.
	 *
	 * @param array<string,mixed> $changes Changes by field.
	 */
	private function change( array $changes ): void {
		$data = $this->raw( true );

		if ( ! is_array( $data['key'] ?? null ) && ! isset( $changes['key'] ) ) {
			return;
		}

		update_option( self::OPTION, array_merge( $data, $changes ), false );
	}
}
