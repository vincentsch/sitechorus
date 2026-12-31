<?php
/**
 * The site's editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editions;

use SiteChorus\Support\ServiceError;

/**
 * Every edition of the site and which one is the main edition. Immutable.
 */
final class EditionsDocument {

	/**
	 * Editions keyed by ID.
	 *
	 * @var array<string,Edition>
	 */
	private array $editions = array();

	/**
	 * Create a document.
	 *
	 * @param string    $main_edition ID of the main edition.
	 * @param Edition[] $editions     Editions.
	 * @phpstan-param list<Edition> $editions
	 */
	public function __construct( public readonly string $main_edition, array $editions ) {
		foreach ( $editions as $edition ) {
			$this->editions[ $edition->id ] = $edition;
		}
	}

	/**
	 * Every edition, in display order.
	 *
	 * @return list<Edition>
	 */
	public function all(): array {
		$editions = array_values( $this->editions );

		usort(
			$editions,
			static fn ( Edition $a, Edition $b ): int => array( $a->order, $a->id ) <=> array( $b->order, $b->id )
		);

		return $editions;
	}

	/**
	 * Edition IDs, in display order.
	 *
	 * @return list<string>
	 */
	public function ids(): array {
		return array_map( static fn ( Edition $edition ): string => $edition->id, $this->all() );
	}

	/**
	 * Whether an edition exists.
	 *
	 * @param string $id Edition ID.
	 * @return bool
	 */
	public function has( string $id ): bool {
		return isset( $this->editions[ $id ] );
	}

	/**
	 * An edition, or null.
	 *
	 * @param string $id Edition ID.
	 * @return Edition|null
	 */
	public function find( string $id ): ?Edition {
		return $this->editions[ $id ] ?? null;
	}

	/**
	 * An edition that must exist.
	 *
	 * @param string $id Edition ID.
	 * @return Edition
	 * @throws ServiceError When there is no such edition.
	 */
	public function get( string $id ): Edition {
		$edition = $this->find( $id );

		if ( null === $edition ) {
			$refusal = ServiceError::not_found(
				'sitechorus_edition_not_found',
				/* translators: %s: Language ID the request named. */
				sprintf( __( 'There is no language with the ID "%s".', 'sitechorus' ), $id ),
				array( 'edition' => $id )
			);
			throw $refusal;
		}

		return $edition;
	}

	/**
	 * The main edition. Falls back to the first edition for a damaged document.
	 *
	 * @return Edition
	 */
	public function main(): Edition {
		$main = $this->find( $this->main_edition ) ?? $this->all()[0] ?? null;

		if ( null === $main ) {
			return SiteLanguage::main_edition( 'en_US' );
		}

		return $main;
	}

	/**
	 * Whether an edition is the main edition.
	 *
	 * @param string $id Edition ID.
	 * @return bool
	 */
	public function is_main( string $id ): bool {
		return $id === $this->main_edition;
	}

	/**
	 * A copy with an edition added or replaced.
	 *
	 * @param Edition $edition Edition.
	 * @return self
	 */
	public function with( Edition $edition ): self {
		$editions                 = $this->editions;
		$editions[ $edition->id ] = $edition;

		return new self( $this->main_edition, array_values( $editions ) );
	}

	/**
	 * A copy without an edition.
	 *
	 * @param string $id Edition ID.
	 * @return self
	 */
	public function without( string $id ): self {
		$editions = $this->editions;
		unset( $editions[ $id ] );

		return new self( $this->main_edition, array_values( $editions ) );
	}

	/**
	 * Highest display order in use, or -1 without editions.
	 *
	 * @return int
	 */
	public function max_order(): int {
		$orders = array_map( static fn ( Edition $edition ): int => $edition->order, array_values( $this->editions ) );

		return array() === $orders ? -1 : max( $orders );
	}

	/**
	 * The document as plain data.
	 *
	 * @return array{main_edition:string,editions:list<array<string,mixed>>}
	 */
	public function to_array(): array {
		return array(
			'main_edition' => $this->main_edition,
			'editions'     => array_map( static fn ( Edition $edition ): array => $edition->to_array(), $this->all() ),
		);
	}
}
