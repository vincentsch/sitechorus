<?php
/**
 * The site's glossary as a DeepL glossary.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\DeepL;

use SiteChorus\Sources\SourceFailure;
use WP_Error;

/**
 * Makes and keeps the DeepL glossary that carries the site's glossary
 * (Settings → General): one multilingual glossary (DeepL's v3 glossary
 * API, which DeepL recommends for all glossary work) with one dictionary
 * per language pair a run needs, the site's terms in the main language
 * with their translation. Dictionaries use base codes (`en`, `pt`), so
 * one applies to every variant of its target language (EN-GB and EN-US).
 * It is made or changed only while a run translates, never when settings
 * are saved, and its ID is kept in `sitechorus_deepl` with a fingerprint
 * of each pair's entries: unchanged entries reuse it, changed ones replace
 * the pair's dictionary in place (`PUT …/dictionaries`, which also adds a
 * pair the glossary does not have yet). A glossary someone deleted in the
 * DeepL account is made again, and a dictionary removed there is added
 * again (`repair()`). One glossary for the whole site also keeps well
 * under DeepL's limit of glossaries per account.
 */
final class Glossaries {

	/**
	 * The name of the glossary in the DeepL account.
	 */
	public const NAME = 'SiteChorus';

	/**
	 * Stored glossary.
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
	 * Create the glossaries.
	 *
	 * @param Account|null $account Stored glossary.
	 * @param Client|null  $client  Transport.
	 */
	public function __construct( ?Account $account = null, ?Client $client = null ) {
		$this->account = $account ?? new Account();
		$this->client  = $client ?? new Client();
	}

	/**
	 * The longest term or translation DeepL takes in a glossary, in bytes.
	 */
	private const MAX_ENTRY_BYTES = 1024;

	/**
	 * The entries of a batch's glossary as DeepL takes them: one
	 * tab-separated line per term, without empty terms, terms with tabs or
	 * line breaks, terms longer than DeepL takes, or a second entry for the
	 * same term.
	 *
	 * @param array<mixed> $glossary A batch's `glossary` (`source`, `target`, `note`).
	 * @return string Empty when no entry is left.
	 */
	public static function entries( array $glossary ): string {
		$lines = array();

		foreach ( $glossary as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$from = trim( (string) ( $entry['source'] ?? '' ) );
			$to   = trim( (string) ( $entry['target'] ?? '' ) );

			if ( '' === $from || '' === $to || strlen( $from ) > self::MAX_ENTRY_BYTES || strlen( $to ) > self::MAX_ENTRY_BYTES || 1 === preg_match( '/[\t\r\n]/', $from . $to ) || isset( $lines[ $from ] ) ) {
				continue;
			}

			$lines[ $from ] = $from . "\t" . $to;
		}

		return implode( "\n", $lines );
	}

	/**
	 * The glossary ID to send for a pair, making or changing the glossary
	 * first when its entries are new or changed.
	 *
	 * @param string $key     Key.
	 * @param string $source  The source language, a lowercase base code.
	 * @param string $target  The target language, a lowercase base code.
	 * @param string $entries Entries (`entries()`); empty sends no glossary.
	 * @return string|null Null when there is nothing to send.
	 * @throws SourceFailure When DeepL refused or did not answer.
	 */
	public function id_for( string $key, string $source, string $target, string $entries ): ?string {
		if ( '' === $entries ) {
			return null;
		}

		$pair        = $source . '>' . $target;
		$fingerprint = hash( 'sha256', $entries );
		$stored      = $this->account->glossary();

		if ( null !== $stored && ( $stored['pairs'][ $pair ] ?? null ) === $fingerprint ) {
			return $stored['id'];
		}

		if ( null !== $stored ) {
			$answer = $this->client->request( $key, 'PUT', '/v3/glossaries/' . rawurlencode( $stored['id'] ) . '/dictionaries', self::dictionary( $source, $target, $entries ) );

			if ( ! $answer instanceof WP_Error && 404 === $answer['status'] ) {
				$this->account->forget_glossary();

				return $this->make( $key, $pair, $source, $target, $entries, $fingerprint );
			}

			self::require_success( $answer );

			$pairs          = $stored['pairs'];
			$pairs[ $pair ] = $fingerprint;
			$this->account->store_glossary( $stored['id'], $pairs );

			return $stored['id'];
		}

		return $this->make( $key, $pair, $source, $target, $entries, $fingerprint );
	}

	/**
	 * After DeepL refused a request that carried the glossary (400 or 404):
	 * whether the glossary is gone, or lacks the pair's dictionary, because
	 * someone deleted or changed it in the DeepL account. What is gone is
	 * forgotten, so the next request makes it again. False when the glossary
	 * is as SiteChorus left it, or DeepL did not answer.
	 *
	 * @param string $key    Key.
	 * @param string $source The source language, a lowercase base code.
	 * @param string $target The target language, a lowercase base code.
	 * @return bool
	 */
	public function repair( string $key, string $source, string $target ): bool {
		$stored = $this->account->glossary();

		if ( null === $stored ) {
			return false;
		}

		$answer = $this->client->request( $key, 'GET', '/v3/glossaries/' . rawurlencode( $stored['id'] ) );

		if ( $answer instanceof WP_Error ) {
			return false;
		}

		if ( 404 === $answer['status'] ) {
			$this->account->forget_glossary();

			return true;
		}

		$dictionaries = 200 === $answer['status'] && is_array( $answer['data'] ) && is_array( $answer['data']['dictionaries'] ?? null ) ? $answer['data']['dictionaries'] : null;

		if ( null === $dictionaries ) {
			return false;
		}

		foreach ( $dictionaries as $dictionary ) {
			if ( is_array( $dictionary ) && strtolower( (string) ( $dictionary['source_lang'] ?? '' ) ) === $source && strtolower( (string) ( $dictionary['target_lang'] ?? '' ) ) === $target ) {
				return false;
			}
		}

		$pairs = $stored['pairs'];
		unset( $pairs[ $source . '>' . $target ] );
		$this->account->store_glossary( $stored['id'], $pairs );

		return true;
	}

	/**
	 * Make a new glossary with one pair.
	 *
	 * @param string $key         Key.
	 * @param string $pair        Pair such as `en>de`.
	 * @param string $source      Source language.
	 * @param string $target      Target language.
	 * @param string $entries     Entries.
	 * @param string $fingerprint Fingerprint of the entries.
	 * @return string The glossary ID.
	 * @throws SourceFailure When DeepL refused or did not answer.
	 */
	private function make( string $key, string $pair, string $source, string $target, string $entries, string $fingerprint ): string {
		$answer = $this->client->request(
			$key,
			'POST',
			'/v3/glossaries',
			array(
				'name'         => self::NAME,
				'dictionaries' => array( self::dictionary( $source, $target, $entries ) ),
			)
		);

		self::require_success( $answer );

		$id = is_array( $answer['data'] ) && is_string( $answer['data']['glossary_id'] ?? null ) ? $answer['data']['glossary_id'] : '';

		if ( '' === $id ) {
			$failure = SourceFailure::not_charged( 'sitechorus_source_failed', __( 'DeepL did not make the glossary, so nothing was translated.', 'sitechorus' ), true, array( 'reason' => SourceFailure::REASON_NO_ANSWER ) );
			throw $failure;
		}

		$this->account->store_glossary( $id, array( $pair => $fingerprint ) );

		return $id;
	}

	/**
	 * A dictionary of a glossary.
	 *
	 * @param string $source  Source language.
	 * @param string $target  Target language.
	 * @param string $entries Entries.
	 * @return array<string,string>
	 */
	private static function dictionary( string $source, string $target, string $entries ): array {
		return array(
			'source_lang'    => $source,
			'target_lang'    => $target,
			'entries'        => $entries,
			'entries_format' => 'tsv',
		);
	}

	/**
	 * Throw unless a glossary call succeeded. Nothing was translated, so
	 * nothing counted; DeepL not answering may be retried.
	 *
	 * @param array|WP_Error $answer Answer.
	 * @phpstan-param array{status:int,data:mixed,headers:array<string,string>}|WP_Error $answer
	 * @phpstan-assert array{status:int,data:mixed,headers:array<string,string>} $answer
	 * @throws SourceFailure When it did not.
	 */
	private static function require_success( array|WP_Error $answer ): void {
		if ( ! $answer instanceof WP_Error && $answer['status'] >= 200 && $answer['status'] < 300 ) {
			return;
		}

		$failure = $answer instanceof WP_Error
			? SourceFailure::not_charged( 'sitechorus_source_failed', __( 'DeepL did not answer while SiteChorus prepared the glossary, so nothing was translated.', 'sitechorus' ), true, array( 'reason' => SourceFailure::REASON_NO_ANSWER ) )
			: DeepLSource::failure_of( $answer['status'], false, $answer['headers'] );
		throw $failure;
	}
}
