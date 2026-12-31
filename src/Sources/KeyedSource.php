<?php
/**
 * A translation source that works with a key the site saved for it.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

use SiteChorus\Security\Actor;
use SiteChorus\Support\ServiceError;

/**
 * A source that translates with a key a person saved on this site (UnSpar's
 * team API key or OAuth connection, DeepL's API key). Every check that is
 * about such a key asks the source through this interface, never by its
 * ID: saving, replacing and removing the key (`PATCH /sources/{id}`,
 * `api_key`), the source test, the source's own fields in `GET
 * /sources/{id}`, the sentence that says why the source cannot be used,
 * and the action that repairs it in "Needs attention".
 */
interface KeyedSource extends Source {

	/**
	 * Why the source cannot be used now, in one sentence for people, from
	 * stored facts only ("DeepL no longer accepts the saved key."); empty
	 * when it can be used.
	 *
	 * @return string
	 */
	public function problem_sentence(): string;

	/**
	 * Save a new key, replace the saved one, or remove it (null). A key is
	 * checked with the provider first, and nothing is saved when the check
	 * fails. A dry run checks the input only: it contacts nobody and changes
	 * nothing.
	 *
	 * @param Actor       $actor   Who changes it.
	 * @param string|null $key     The key, or null to remove it.
	 * @param bool        $dry_run Only check the input.
	 * @throws ServiceError When the key is refused, the provider did not answer, or the source cannot take this change.
	 */
	public function change_key( Actor $actor, ?string $key, bool $dry_run ): void;

	/**
	 * What a key change did, after `change_key()`, or on a dry run would do,
	 * in one sentence for the answer's `summary`: "Saved the DeepL key ending
	 * in 3f9a.", "Would remove the DeepL key.". It names at most the key's
	 * last four characters, never more of it.
	 *
	 * @param string|null $key     The key sent, or null for a removal.
	 * @param bool        $dry_run Whether the change was only checked.
	 * @return string
	 */
	public function key_change_sentence( ?string $key, bool $dry_run ): string;

	/**
	 * The source test's real check of the key, which contacts the provider
	 * and stores what it learns.
	 *
	 * @return string|null What a good check found, in a sentence for people; null to say only whether the source is ready.
	 * @throws ServiceError When the provider did not answer.
	 */
	public function check_key(): ?string;

	/**
	 * The source's own fields in `GET /sources/{id}`, from stored facts
	 * only. Never the key.
	 *
	 * @return array<string,mixed>
	 */
	public function details(): array;

	/**
	 * What repairs the source when it cannot be used, for "Needs attention":
	 * the button's label and the API call that does it.
	 *
	 * @return array{label:string,api:string}
	 */
	public function repair_action(): array;

	/**
	 * What is left on the provider's plan as the last real readiness check
	 * of this request found it (`is_ready( true )`), for the estimate:
	 * `used`, `limit`, `left`, `unit` and `checked_at`. Null when the source
	 * has no such plan, the plan has no real limit, no check ran in this
	 * request, or the provider did not answer it.
	 *
	 * @return array{used:int,limit:int,left:int,unit:string,checked_at:string}|null
	 */
	public function allowance(): ?array;
}
