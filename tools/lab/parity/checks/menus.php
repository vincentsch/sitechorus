<?php
/**
 * Each language's `primary` menu shows the same items with the same IDs,
 * links, parents and the mega-menu marker the theme keys on two item IDs
 * (parity item 6).
 *
 * @package SiteChorus\Tools
 */

return array(
	'menus' => array(
		'items'  => array( '6' ),
		'reuse'  => 'http',
		'fields' => array( 'menu_items' ),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$marked = array();

			foreach ( $comparison->pages( 'after' ) as $page ) {
				foreach ( $page['menu_items'] ?? array() as $item ) {
					if ( $item['mega'] ) {
						$marked[ $item['id'] ] = true;
					}
				}
			}

			$problems = array();
			$expected = $comparison->manifest['mega_menu_items'] ?? null;

			if ( is_array( $expected ) ) {
				$ids = array_map( static fn ( int $id ): string => 'menu-item-' . $id, $expected );
				sort( $ids );
				$got = array_keys( $marked );
				sort( $got );

				if ( $ids !== $got ) {
					$problems[] = 'after the move: the mega menu marks ' . implode( ', ', $got ) . ', expected ' . implode( ', ', $ids );
				}
			}

			return array(
				'evidence' => 'mega menu on ' . implode( ', ', array_keys( $marked ) ),
				'problems' => $problems,
			);
		},
	),
);
