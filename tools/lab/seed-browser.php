<?php
/**
 * Add what the browser tests need to a lab seeded with the bilingual blog.
 * Runs inside WordPress through `wp eval-file`, after
 * `tools/lab.sh create <name> --seed bilingual`:
 *
 * - a live right-to-left Arabic language at `/ar/`;
 * - a page "Language switcher" (`/switcher/`) with the three standalone
 *   layouts as shortcodes, with a German (`/de/sprachwahl/`) and an Arabic
 *   (`/ar/ikhtiyar/`) translation;
 * - a user `translator` (password `password`), an editor who can translate;
 * - a second administrator `night` (password `password`) with the Midnight
 *   colour scheme, for screenshots of the admin in a dark scheme;
 * - the suggestion bar, switched on, with Arabic texts as a site owner
 *   would write them (no Arabic translation of the plugin is installed).
 *
 * Prints the addresses the tests use as JSON. Fictional content only.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Switcher\MenuItem;

require_once __DIR__ . '/lab-person.php';

$sitechorus_person   = sitechorus_lab_person();
$sitechorus_editions = new EditionService();

$sitechorus_editions->create(
	$sitechorus_person,
	array(
		'id'          => 'ar',
		'language'    => 'ar',
		'locale'      => 'ar',
		'name'        => 'Arabic',
		'native_name' => 'العربية',
		'direction'   => 'rtl',
		'address'     => array(
			'mode'   => 'prefix',
			'prefix' => 'ar',
		),
	)
);
$sitechorus_editions->launch( $sitechorus_person, 'ar' );

/**
 * A page with a heading, a paragraph and the three standalone switcher
 * layouts, each under its own heading.
 *
 * @param string               $edition  Edition ID.
 * @param string               $title    Page title.
 * @param string               $slug     Page slug.
 * @param array<string,string> $texts    Texts: `intro`, `list`, `dropdown`, `links`.
 * @return int Page ID.
 */
function sitechorus_browser_switcher_page( string $edition, string $title, string $slug, array $texts ): int {
	$content = '<!-- wp:paragraph --><p>' . esc_html( $texts['intro'] ) . '</p><!-- /wp:paragraph -->';

	foreach ( array(
		'list'     => '[sitechorus_switcher]',
		'dropdown' => '[sitechorus_switcher layout="dropdown"]',
		'links'    => '[sitechorus_switcher layout="links" flags="on"]',
	) as $layout => $shortcode ) {
		$content .= '<!-- wp:heading --><h2 class="wp-block-heading">' . esc_html( $texts[ $layout ] ) . '</h2><!-- /wp:heading -->'
			. '<!-- wp:shortcode -->' . $shortcode . '<!-- /wp:shortcode -->';
	}

	$page_id = EditionContext::creating_in(
		$edition,
		static fn () => wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_title'   => $title,
				'post_name'    => $slug,
				'post_content' => $content,
				'post_status'  => 'publish',
				'post_author'  => 1,
			),
			true
		)
	);

	if ( ! is_int( $page_id ) ) {
		throw new RuntimeException( 'The page ' . $slug . ' could not be created: ' . $page_id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
	}

	return $page_id;
}

$sitechorus_pages = array(
	'en' => sitechorus_browser_switcher_page(
		'en',
		'Language switcher',
		'switcher',
		array(
			'intro'    => 'This page shows the language switcher in each of its layouts.',
			'list'     => 'List',
			'dropdown' => 'Dropdown',
			'links'    => 'Links with flags',
		)
	),
	'de' => sitechorus_browser_switcher_page(
		'de',
		'Sprachwahl',
		'sprachwahl',
		array(
			'intro'    => 'Diese Seite zeigt die Sprachwahl in jeder Darstellung.',
			'list'     => 'Liste',
			'dropdown' => 'Aufklappmenü',
			'links'    => 'Links mit Flaggen',
		)
	),
	'ar' => sitechorus_browser_switcher_page(
		'ar',
		'اختيار اللغة',
		'ikhtiyar',
		array(
			'intro'    => 'تعرض هذه الصفحة اختيار اللغة بكل أشكاله.',
			'list'     => 'قائمة',
			'dropdown' => 'قائمة منسدلة',
			'links'    => 'روابط مع أعلام',
		)
	),
);

( new TranslationGroups() )->link(
	$sitechorus_person,
	'post',
	array(
		array( 'id' => $sitechorus_pages['en'] ),
		array( 'id' => $sitechorus_pages['de'] ),
		array( 'id' => $sitechorus_pages['ar'] ),
	)
);

$sitechorus_translator = wp_insert_user(
	array(
		'user_login' => 'translator',
		'user_pass'  => 'password',
		'user_email' => 'translator@lab.invalid',
		'role'       => 'editor',
	)
);

if ( ! is_int( $sitechorus_translator ) ) {
	throw new RuntimeException( 'The translator could not be created: ' . $sitechorus_translator->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
}

// Editors get it with the plugin's grants; the tests rely on it, so say so.
( new WP_User( $sitechorus_translator ) )->add_cap( Capabilities::TRANSLATE );

$sitechorus_night = wp_insert_user(
	array(
		'user_login' => 'night',
		'user_pass'  => 'password',
		'user_email' => 'night@lab.invalid',
		'role'       => 'administrator',
	)
);

if ( ! is_int( $sitechorus_night ) ) {
	throw new RuntimeException( 'The dark-scheme user could not be created: ' . $sitechorus_night->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
}

update_user_meta( $sitechorus_night, 'admin_color', 'midnight' );

( new SettingsService() )->update(
	$sitechorus_person,
	array(
		'suggestion' => array(
			'enabled' => true,
			'texts'   => array(
				'ar' => array(
					'message'      => 'هذه الصفحة متوفرة أيضًا باللغة العربية.',
					'home_message' => 'هذا الموقع متوفر أيضًا باللغة العربية.',
					'go'           => 'الانتقال إلى العربية',
					'close'        => 'لا، شكرًا',
				),
			),
		),
	)
);

flush_rewrite_rules( false );

$sitechorus_path = static fn ( int $post_id ): string => (string) wp_parse_url( (string) get_permalink( $post_id ), PHP_URL_PATH );

// The classic theme's switcher menu items (the primary menu and its German version).
$sitechorus_menu_items = get_posts(
	array(
		'post_type'      => 'nav_menu_item',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_key'       => '_menu_item_type', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Lab seed, a handful of items.
		'meta_value'     => MenuItem::TYPE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Lab seed, a handful of items.
	)
);

echo wp_json_encode(
	array(
		'switcher'   => array_map( $sitechorus_path, $sitechorus_pages ),
		'tomatoes'   => array(
			'en' => '/tomatoes/',
			'de' => '/de/tomatoes/',
		),
		'home'       => array(
			'en' => '/',
			'de' => '/de/',
			'ar' => '/ar/',
		),
		'hidden'     => array( 'fr' ),
		'translator' => array(
			'login'    => 'translator',
			'password' => 'password',
		),
		'menu_items' => array_map( 'intval', $sitechorus_menu_items ),
		'admins'     => array(
			'default' => array(
				'login'    => 'admin',
				'password' => 'password',
			),
			'dark'    => array(
				'login'    => 'night',
				'password' => 'password',
			),
		),
	),
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
) . "\n";
