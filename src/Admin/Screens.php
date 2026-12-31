<?php
/**
 * Addresses of the SiteChorus screens.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

/**
 * The slugs of every SiteChorus screen in the menu order of `ux.md` 4.1,
 * and their addresses. Screens that later changes build already have their
 * final addresses here, so links into them never change.
 */
final class Screens {

	public const OVERVIEW     = 'sitechorus';
	public const LANGUAGES    = 'sitechorus-languages';
	public const TRANSLATIONS = 'sitechorus-translations';
	public const STRINGS      = 'sitechorus-strings';
	public const JOBS         = 'sitechorus-jobs';
	public const ACTIVITY     = 'sitechorus-activity';
	public const SETTINGS     = 'sitechorus-settings';
	public const COMPARE      = 'sitechorus-compare';
	public const CHANGES      = 'sitechorus-changes';

	/**
	 * Address of a screen.
	 *
	 * @param string                   $page Screen slug.
	 * @param array<string,string|int> $args Query arguments.
	 * @return string
	 */
	public static function url( string $page, array $args = array() ): string {
		return add_query_arg( array_map( 'rawurlencode', array_map( 'strval', array( 'page' => $page ) + $args ) ), admin_url( 'admin.php' ) );
	}
}
