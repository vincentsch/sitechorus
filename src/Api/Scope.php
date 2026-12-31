<?php
/**
 * OAuth scopes of the API.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

/**
 * What a token may do. A WordPress login (cookie with REST nonce, or an
 * application password) counts as holding every scope, so it is bounded
 * only by the user's capabilities.
 */
enum Scope: string {

	case Read      = 'read';
	case Write     = 'write';
	case Translate = 'translate';
	case Manage    = 'manage';

	/**
	 * Every scope name.
	 *
	 * @return list<string>
	 */
	public static function names(): array {
		return array_map( static fn ( self $scope ): string => $scope->value, self::cases() );
	}

	/**
	 * What the scope allows, in one sentence for agents and developers: the
	 * security scheme of the OpenAPI document, the guide and the scope table
	 * of the API notes say the same. Each matches the routes that declare
	 * the scope (`x-sitechorus-scope`). A login never does more than the
	 * person's WordPress role allows.
	 *
	 * @return string
	 */
	public function description(): string {
		return match ( $this ) {
			self::Read      => 'Reads everything SiteChorus shows (languages, content and its translation state, parts and what changed, coverage and status, runs and estimates, sources with this month\'s spending, theme and plugin texts and the scan\'s state, menus, site texts, media texts, the language switcher\'s placement, what a page tells search engines, the SEO check\'s findings, settings without secrets, imports, activity and your own connections) and changes nothing.',
			self::Write     => 'Changes translations without a translation source: sends parts, copies a page, links and unlinks, moves an unlinked page or term to another language, leaves an original untranslated, marks as up to date, settles a decision with `keep` or `text`, applies or discards a waiting update, translates menus, site texts, media texts and theme and plugin texts, and ends your own connections. It never starts a run and never spends money.',
			self::Translate => 'Starts, estimates, cancels and retries runs with any source, including paid ones, still bound by an estimate the person approved and by the monthly cap, and reads the UnSpar team\'s balance. Translating one page with a source, updating it with a source and settling a decision with `take` are runs too. Also starts the SEO check, which is free and changes nothing on the site.',
			self::Manage    => 'Covers languages (add, change, launch, hide, reorder and delete), settings, translation sources (change, test, and connect and disconnect UnSpar), the strings scan, the switcher\'s placement, imports, the export of everything SiteChorus knows, personal access tokens and every connected tool.',
		};
	}
}
