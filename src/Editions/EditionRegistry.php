<?php
/**
 * Read access to the site's editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editions;

use SiteChorus\Routing\RequestLocale;

/**
 * The editions every part of SiteChorus reads. There is always a main
 * edition: before the first upgrade has stored the document, the site's
 * own language stands in for it.
 */
final class EditionRegistry {

	/**
	 * Document storage.
	 *
	 * @var EditionsStore
	 */
	private EditionsStore $store;

	/**
	 * Create the registry.
	 *
	 * @param EditionsStore|null $store Document storage.
	 */
	public function __construct( ?EditionsStore $store = null ) {
		$this->store = $store ?? new EditionsStore();
	}

	/**
	 * The current document.
	 *
	 * @return EditionsDocument
	 */
	public function document(): EditionsDocument {
		$document = $this->store->load();

		if ( null !== $document ) {
			return $document;
		}

		$main = SiteLanguage::main_edition( RequestLocale::site_locale() );

		return new EditionsDocument( $main->id, array( $main ) );
	}

	/**
	 * Every edition, in display order.
	 *
	 * @return list<Edition>
	 */
	public function all(): array {
		return $this->document()->all();
	}

	/**
	 * An edition, or null.
	 *
	 * @param string $id Edition ID.
	 * @return Edition|null
	 */
	public function find( string $id ): ?Edition {
		return $this->document()->find( $id );
	}

	/**
	 * An edition that must exist.
	 *
	 * @param string $id Edition ID.
	 * @return Edition
	 */
	public function get( string $id ): Edition {
		return $this->document()->get( $id );
	}

	/**
	 * Whether an edition exists.
	 *
	 * @param string $id Edition ID.
	 * @return bool
	 */
	public function has( string $id ): bool {
		return $this->document()->has( $id );
	}

	/**
	 * The main edition.
	 *
	 * @return Edition
	 */
	public function main(): Edition {
		return $this->document()->main();
	}

	/**
	 * Live editions, in display order.
	 *
	 * @return list<Edition>
	 */
	public function live(): array {
		return array_values( array_filter( $this->all(), static fn ( Edition $edition ): bool => $edition->is_live() ) );
	}
}
