<?php
/**
 * Schema step: the OAuth server.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Runtime\ScheduledEvents;

/**
 * Creates the tables of the OAuth server: registered clients, pending
 * authorization and device codes, connections (one login or one personal
 * access token each) and their tokens. Tokens and codes are stored only as
 * SHA-256 hashes. Schedules the daily cleanup of expired records.
 */
final class OAuthMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 3;
	}

	/**
	 * Tables this migration creates.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array(
			OAuthClientsTable::SUFFIX     => OAuthClientsTable::DEFINITION,
			OAuthCodesTable::SUFFIX       => OAuthCodesTable::DEFINITION,
			OAuthConnectionsTable::SUFFIX => OAuthConnectionsTable::DEFINITION,
			OAuthTokensTable::SUFFIX      => OAuthTokensTable::DEFINITION,
		);
	}

	/**
	 * Schedule the daily cleanup.
	 */
	public function setup(): void {
		ScheduledEvents::schedule();
	}
}
