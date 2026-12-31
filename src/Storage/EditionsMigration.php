<?php
/**
 * Schema step: editions, the index and the activity log.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Content\Backfill;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Editions\SiteLanguage;
use SiteChorus\Routing\RequestLocale;

/**
 * Creates the index and activity tables and the main edition from the
 * site's current language (root address, live), so the site keeps working
 * exactly as before. Existing posts and terms are then assigned to the main
 * edition in the background.
 */
final class EditionsMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 1;
	}

	/**
	 * Tables this migration creates.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array(
			IndexTable::SUFFIX  => IndexTable::DEFINITION,
			ActivityLog::SUFFIX => ActivityLog::DEFINITION,
		);
	}

	/**
	 * Create the main edition and start assigning existing content to it.
	 */
	public function setup(): void {
		EditionTerms::register();

		$store    = new EditionsStore();
		$document = $store->load();

		if ( null === $document ) {
			$main     = SiteLanguage::main_edition( RequestLocale::site_locale() );
			$document = new EditionsDocument( $main->id, array( $main ) );
			$store->save( $document );
		}

		$terms = new EditionTerms();
		foreach ( $document->all() as $edition ) {
			$terms->ensure( $edition );
		}

		EditionTerms::attach_post_types();
		( new Backfill() )->start_for_new_types();
	}
}
