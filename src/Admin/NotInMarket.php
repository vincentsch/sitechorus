<?php
/**
 * Why a page or term is not in a market, in rows.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Markets\MarketReasons;
use SiteChorus\Security\Capabilities;

/**
 * The line next to the chip "Not in this market" and the step that fits it
 * (`ux.md` 2.5), for the Translations screen, the classic editor box, the
 * term screens and the Languages column of WordPress's lists. Both read an
 * entry of `GET /content` (`market_reason`, `taken_by`). "Show in German
 * (Austria)" for a page someone left out is each screen's own button,
 * because it changes something.
 */
final class NotInMarket {

	/**
	 * The line, or an empty text for an entry no market leaves out.
	 *
	 * @param array<string,mixed> $entry  The entry of the market language.
	 * @param string              $kind   `post` or `term`.
	 * @param string              $type   Post type or taxonomy of the row.
	 * @param Edition             $market Market language.
	 * @return string
	 */
	public static function line( array $entry, string $kind, string $type, Edition $market ): string {
		$holder = self::holder( $entry );

		return is_string( $entry['market_reason'] ?? null )
			? Labels::market_reason( $entry['market_reason'], $market->name, Labels::content_type( $kind, $type ), null === $holder ? '' : Labels::title( $holder ) )
			: '';
	}

	/**
	 * The link that settles the reason: the card that chooses the kinds of
	 * market pages, for people who may change settings, or the page or term
	 * that has the address. Null where no link does.
	 *
	 * @param array<string,mixed> $entry The entry of the market language.
	 * @return array{url:string,label:string}|null
	 */
	public static function step( array $entry ): ?array {
		if ( MarketReasons::TYPE === ( $entry['market_reason'] ?? null ) && current_user_can( Capabilities::MANAGE ) ) {
			return array(
				'url'   => self::card(),
				'label' => __( 'Choose market pages', 'sitechorus' ),
			);
		}

		$holder = self::holder( $entry );
		$url    = null === $holder ? '' : self::address( $holder );

		return null === $holder || '' === $url ? null : array(
			'url'   => $url,
			/* translators: %s: Title in quotes, such as ""Contact"". */
			'label' => sprintf( __( 'Open %s', 'sitechorus' ), Labels::title( $holder ) ),
		);
	}

	/**
	 * Print the line, as muted text.
	 *
	 * @param string $line Line; nothing is printed for an empty one.
	 */
	public static function render_line( string $line ): void {
		if ( '' !== $line ) {
			echo '<span class="sc-reason">' . esc_html( $line ) . '</span>';
		}
	}

	/**
	 * The "Market pages" card of Settings → Content.
	 *
	 * @return string
	 */
	public static function card(): string {
		return SettingsScreen::url( array( 'tab' => SettingsContent::TAB ) ) . '#sitechorus-market-pages-title';
	}

	/**
	 * The page or term that has the address, when the reader may see it.
	 *
	 * @param array<string,mixed> $entry The entry of the market language.
	 * @return ObjectRef|null
	 */
	private static function holder( array $entry ): ?ObjectRef {
		$taken = $entry['taken_by'] ?? null;

		return is_array( $taken ) && in_array( $taken['kind'] ?? null, ObjectRef::KINDS, true ) && is_int( $taken['id'] ?? null ) ? new ObjectRef( $taken['kind'], $taken['id'] ) : null;
	}

	/**
	 * Where a page or term is opened: its editor, or its own page for people
	 * who may read it but not edit it.
	 *
	 * @param ObjectRef $ref Post or term.
	 * @return string
	 */
	private static function address( ObjectRef $ref ): string {
		$edit = (string) ( $ref->is_post() ? get_edit_post_link( $ref->id, 'raw' ) : get_edit_term_link( $ref->id ) );
		$view = '' !== $edit ? $edit : ( $ref->is_post() ? get_permalink( $ref->id ) : get_term_link( $ref->id ) );

		return is_string( $view ) ? $view : '';
	}
}
