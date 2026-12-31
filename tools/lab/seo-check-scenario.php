<?php
/**
 * The SEO check on a lab with the bilingual seed. Runs inside WordPress
 * through `wp eval-file` with the ID of the lab's SEO plugin as the first
 * argument, or `none` on a lab without one:
 *
 * 1. `plant`: pages of its own with one problem of each kind, written the
 *    way the plugin stores it: a German page that redirects elsewhere (The
 *    SEO Framework and Yoast SEO, which keep a redirect with the page), one
 *    whose canonical address is its English original, one kept out of search
 *    engines, one with the English SEO description, one that links to a
 *    page of the hidden French language, two with one title and one whose
 *    image has no German alt text; and French as the default version for
 *    search engines. `none` leaves out what only an SEO plugin stores. Then
 *    it completes the link index and the image lists, checks with `wp
 *    sitechorus seo check --again` and looks for every problem: its
 *    finding, its page among the finding's pages and a next step. `GET
 *    /seo/check` has to answer the same findings.
 * 2. `remove`: takes all of it away again, completes the lists, checks
 *    again, and none of those problems may be left.
 *
 * Both run unless the second argument names one; `plant` alone leaves the
 * problems there, to look at them on the screen "Search engines".
 *
 * `market` runs on the market lab instead (`tools/crawl.sh market-tsf`).
 * It exports the seeded site with `wp sitechorus export` and validates the
 * file against `docs/export-schema.json`: every language's market details,
 * the adapted guide, the posts kept only in German (Austria), the reviews
 * that are each other's equivalent and both market page settings. Then it
 * plants German pages without versions, which German (Austria) shows as
 * market pages: one whose canonical address is elsewhere, which has to be
 * one finding on German, and one that redirects (with The SEO Framework
 * and Yoast SEO), which may be none; and a market gap, German
 * (Switzerland) without a currency of its own, which has to be found with
 * its next step. It checks, takes all of it away and checks again.
 *
 * Three more put the screen "Search engines" into a state for the browser
 * tests and the screenshots:
 *
 * - `never`: no check is stored and none waits, as before the first one;
 * - `halfway`: a check that has looked at some pages waits for its next
 *   step, with the last result still below it;
 * - `stopped`: a check stopped after its first piece of work, as one whose
 *   step threw, with the last result still below it.
 *
 * Prints a JSON summary and fails with the problems found.
 *
 * @package SiteChorus\Tools
 */

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\SeoCheckState;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Sync\WordCounts;

$sitechorus_plugin  = isset( $args[0] ) ? (string) $args[0] : '';
$sitechorus_steps   = isset( $args[1] ) ? array( (string) $args[1] ) : array( 'plant', 'remove' );
$sitechorus_seo     = SeoPlugins::active();
$sitechorus_option  = 'sitechorus_lab_seo_check_planted';
$sitechorus_issues  = array();
$sitechorus_summary = array( 'plugin' => $sitechorus_plugin );

if ( ( null === $sitechorus_seo ? 'none' : $sitechorus_seo->id() ) !== $sitechorus_plugin ) {
	WP_CLI::error( sprintf( 'The first argument names the active SEO plugin, or none without one. Active: %s.', null === $sitechorus_seo ? 'none' : $sitechorus_seo->id() ) );
}

if ( array() !== array_diff( $sitechorus_steps, array( 'plant', 'remove', 'market', 'never', 'halfway', 'stopped' ) ) ) {
	WP_CLI::error( 'The second argument is plant, remove, market, never, halfway or stopped, or left out for plant and remove.' );
}

wp_set_current_user( 1 );

/**
 * Publish a page in a language, linked to its original when it has one.
 *
 * @param string $edition  Language.
 * @param string $title    Title.
 * @param string $content  Content.
 * @param int    $original Its original, 0 for none.
 * @return int
 */
$sitechorus_page = static function ( string $edition, string $title, string $content = '', int $original = 0 ): int {
	$id = EditionContext::creating_in(
		$edition,
		static fn (): int => (int) wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => '' === $content ? "<!-- wp:paragraph -->\n<p>{$title}.</p>\n<!-- /wp:paragraph -->" : $content,
			)
		)
	);

	if ( 0 !== $original ) {
		( new TranslationGroups() )->link( Actor::command_line(), 'post', array( array( 'id' => $original ), array( 'id' => $id ) ) );
	}

	return $id;
};

/**
 * Store a page's redirect, canonical address or noindex the way the plugin
 * does.
 *
 * @param int    $post_id Page.
 * @param string $what    `redirect`, `canonical` or `noindex`.
 * @param string $value   The address, or '1'.
 */
$sitechorus_store = static function ( int $post_id, string $what, string $value ) use ( $sitechorus_plugin ): void {
	switch ( $sitechorus_plugin ) {
		case 'tsf':
			$key = array(
				'redirect'  => 'redirect',
				'canonical' => '_genesis_canonical_uri',
				'noindex'   => '_genesis_noindex',
			)[ $what ];
			tsf()->data()->plugin()->post()->update_single_meta_item( $key, 'noindex' === $what ? 1 : $value, $post_id );
			break;
		case 'yoast':
			WPSEO_Meta::set_value( 'noindex' === $what ? 'meta-robots-noindex' : $what, $value, $post_id );
			break;
		case 'rank-math':
			// Its editor sends the fields in a request of their own.
			$request = new WP_REST_Request( 'POST', '/rankmath/v1/updateMeta' );
			$request->set_body_params(
				array(
					'objectID'   => $post_id,
					'objectType' => 'post',
					'meta'       => 'noindex' === $what ? array( 'rank_math_robots' => array( 'noindex' ) ) : array( 'rank_math_canonical_url' => $value ),
				)
			);
			rest_do_request( $request );
			break;
	}//end switch
};

/**
 * Complete the link index and the image lists, which background work
 * otherwise does within minutes, then check, and return the findings.
 *
 * @return list<array<string,mixed>>
 */
$sitechorus_check = static function () use ( &$sitechorus_issues ): array {
	( new LinkIndex() )->run_to_end();

	do {
		( new WordCounts() )->run_batch();
	} while ( ( new WordCounts() )->remaining() > 0 );

	$result = WP_CLI::runcommand(
		'sitechorus seo check --again --format=json',
		array(
			'return'     => 'all',
			'launch'     => false,
			'exit_error' => false,
		)
	);
	$stdout = (string) $result->stdout;
	$answer = json_decode( substr( $stdout, (int) strpos( $stdout, '{' ) ), true );

	if ( 0 !== $result->return_code || ! is_array( $answer ) || 'done' !== ( $answer['status'] ?? '' ) ) {
		WP_CLI::error( sprintf( '`wp sitechorus seo check --again` failed: %s %s', $stdout, (string) $result->stderr ) );
	}

	$api = rest_do_request( new WP_REST_Request( 'GET', '/sitechorus/v1/seo/check' ) )->get_data();

	if ( wp_json_encode( $api['findings'] ?? null ) !== wp_json_encode( $answer['findings'] ) ) {
		$sitechorus_issues[] = '`GET /seo/check` answers other findings than `wp sitechorus seo check`.';
	}

	if ( in_array( 'index_building', array_column( $answer['findings'], 'code' ), true ) ) {
		$sitechorus_issues[] = 'The check says an index is still being built, although both are complete.';
	}

	return $answer['findings'];
};

/**
 * The finding about a planted problem: its code, its language and, when it
 * is about a page or an image, that one among its items.
 *
 * @param list<array<string,mixed>>                                  $findings Findings.
 * @param array{code:string,edition:string,kind:string,ids:list<int>} $planted  Planted problem.
 * @return array<string,mixed>|null
 */
$sitechorus_find = static function ( array $findings, array $planted ): ?array {
	foreach ( $findings as $finding ) {
		$items = array_column( array_filter( $finding['items'], static fn ( array $item ): bool => $planted['kind'] === $item['kind'] ), 'id' );

		if ( $planted['code'] === $finding['code'] && $planted['edition'] === $finding['edition'] && array() === array_diff( $planted['ids'], $items ) ) {
			return $finding;
		}
	}

	return null;
};

/**
 * Export the site with `wp sitechorus export`, validate the file against
 * the committed `docs/export-schema.json` and look for what the market lab
 * stores: every language's market details, the adapted guide, the posts
 * kept only in German (Austria), the reviews that are each other's
 * equivalent and both market page settings. Returns a summary.
 *
 * @return array<string,mixed>
 */
$sitechorus_export = static function () use ( &$sitechorus_issues ): array {
	$result = WP_CLI::runcommand(
		'sitechorus export',
		array(
			'return'     => 'all',
			'launch'     => false,
			'exit_error' => false,
		)
	);
	$stdout = (string) $result->stdout;
	$json   = substr( $stdout, (int) strpos( $stdout, '{' ) );
	$export = json_decode( $json, true );

	if ( 0 !== $result->return_code || ! is_array( $export ) ) {
		WP_CLI::error( sprintf( '`wp sitechorus export` failed: %s', (string) $result->stderr ) );
	}

	// The lab runs SiteChorus from the repository, whose development packages include the validator the tests use.
	$schema    = 'https://sitechorus.invalid/export-schema.json';
	$validator = new Validator();
	$validator->setMaxErrors( 10 );
	$validator->parser()->setOption( 'allowDefaults', false );
	$validator->resolver()->registerRaw( (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/export-schema.json' ), $schema ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The committed schema.
	$checked = $validator->validate( json_decode( $json ), $schema );

	if ( ! $checked->isValid() ) {
		$sitechorus_issues[] = 'The export does not match docs/export-schema.json: ' . wp_json_encode( ( new ErrorFormatter() )->format( $checked->error() ) );
	}

	$manifest = json_decode( (string) file_get_contents( WP_CONTENT_DIR . '/sitechorus-lab-seed.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The lab's manifest.
	$ids      = is_array( $manifest ) ? (array) ( $manifest['ids'] ?? array() ) : array();
	$editions = array_column( $export['editions'], null, 'id' );
	$members  = array_merge( array(), ...array_column( $export['groups'], 'members' ) );
	$named    = static fn ( array $entries, int $id ): array => array_values( array_filter( $entries, static fn ( array $entry ): bool => 'post' === $entry['kind'] && $id === $entry['id'] ) );

	foreach ( array(
		'de'    => 'DE',
		'de-at' => 'AT',
		'de-ch' => 'CH',
	) as $edition => $country ) {
		$market = $editions[ $edition ]['market'] ?? null;

		if ( ! is_array( $market ) || $country !== $market['country'] || array( 'country', 'currency', 'units', 'data' ) !== array_keys( $market ) ) {
			$sitechorus_issues[] = "The export does not carry the market details of {$edition} with all four fields.";
		}
	}

	if ( 'adaptation' !== ( $named( $members, (int) ( $ids['guide_at'] ?? 0 ) )[0]['role'] ?? null ) ) {
		$sitechorus_issues[] = 'The export does not name the adapted guide of German (Austria) with the role adaptation.';
	}

	foreach ( array( 'impressum_at', 'review_at' ) as $name ) {
		if ( 'market_only' !== ( $named( $export['market_only'], (int) ( $ids[ $name ] ?? 0 ) )[0]['role'] ?? null ) ) {
			$sitechorus_issues[] = "The export does not list {$name} among the posts kept only in German (Austria).";
		}
	}

	foreach ( array(
		array( 'review', 'de-at', 'review_at' ),
		array( 'review_at', 'de', 'review' ),
	) as list( $from, $edition, $to ) ) {
		if ( (int) ( $ids[ $to ] ?? 0 ) !== ( $named( $export['equivalents'], (int) ( $ids[ $from ] ?? 0 ) )[0]['equivalents'][ $edition ]['id'] ?? null ) ) {
			$sitechorus_issues[] = "The export does not name {$to} as the equivalent of {$from} in {$edition}.";
		}
	}

	if ( array( 'page', 'product' ) !== $export['settings']['market_page_post_types'] || array( 'category', 'mill_type' ) !== $export['settings']['market_page_taxonomies'] ) {
		$sitechorus_issues[] = 'The export does not carry both market page settings as the lab chose them.';
	}

	return array(
		'format'      => $export['format'],
		'markets'     => array_map( static fn ( array $edition ): ?string => $edition['market']['country'] ?? null, $editions ),
		'roles'       => array_count_values( array_column( $members, 'role' ) ),
		'market_only' => count( $export['market_only'] ),
		'equivalents' => count( $export['equivalents'] ),
		'valid'       => $checked->isValid(),
	);
};

if ( in_array( 'plant', $sitechorus_steps, true ) ) {
	$sitechorus_ids   = array();
	$sitechorus_plant = array();

	/**
	 * An English page and its German version.
	 *
	 * @param string $english English title.
	 * @param string $german  German title.
	 * @param string $content German content.
	 * @return array{int,int}
	 */
	$sitechorus_pair  = static function ( string $english, string $german, string $content = '' ) use ( &$sitechorus_ids, $sitechorus_page ): array {
		$original         = $sitechorus_page( 'en', $english );
		$version          = $sitechorus_page( 'de', $german, $content, $original );
		$sitechorus_ids[] = $original;
		$sitechorus_ids[] = $version;

		return array( $original, $version );
	};
	$sitechorus_about = static function ( string $code, array $ids, string $edition = 'de', string $kind = 'post' ) use ( &$sitechorus_plant ): void {
		$sitechorus_plant[] = array(
			'code'    => $code,
			'edition' => $edition,
			'kind'    => $kind,
			'ids'     => $ids,
		);
	};

	// Rank Math keeps its redirects in a table of its own, which the check does not read.
	if ( in_array( $sitechorus_plugin, array( 'tsf', 'yoast' ), true ) ) {
		list( , $sitechorus_version ) = $sitechorus_pair( 'Opening hours', 'Öffnungszeiten' );
		$sitechorus_store( $sitechorus_version, 'redirect', home_url( '/de/blog/' ) );
		$sitechorus_about( 'alternate_redirects', array( $sitechorus_version ) );
	}

	if ( null !== $sitechorus_seo ) {
		list( $sitechorus_original, $sitechorus_version ) = $sitechorus_pair( 'Garden tours', 'Gartenführungen' );
		$sitechorus_store( $sitechorus_version, 'canonical', (string) get_permalink( $sitechorus_original ) );
		$sitechorus_about( 'canonical_conflict', array( $sitechorus_version ) );

		list( , $sitechorus_version ) = $sitechorus_pair( 'Volunteering', 'Mithelfen' );
		$sitechorus_store( $sitechorus_version, 'noindex', '1' );
		$sitechorus_about( 'version_noindex', array( $sitechorus_version ) );

		list( $sitechorus_original, $sitechorus_version ) = $sitechorus_pair( 'Our tools', 'Unsere Werkzeuge' );
		foreach ( array( $sitechorus_original, $sitechorus_version ) as $sitechorus_id ) {
			$sitechorus_seo->write_post( $sitechorus_id, array( 'description' => 'Which tools we use in the garden, and why.' ) );
		}
		$sitechorus_about( 'seo_text_untranslated', array( $sitechorus_version ) );
	}

	// A French page without versions, so the link is not led to the German one.
	$sitechorus_french            = $sitechorus_page( 'fr', 'Nos graines' );
	$sitechorus_ids[]             = $sitechorus_french;
	list( , $sitechorus_version ) = $sitechorus_pair( 'Seed list', 'Samenliste', '<!-- wp:paragraph --><p>Auch <a href="' . esc_url( (string) get_permalink( $sitechorus_french ) ) . '">auf Französisch</a>.</p><!-- /wp:paragraph -->' );
	$sitechorus_about( 'hidden_language_linked', array( $sitechorus_version ), 'fr' );

	list( , $sitechorus_first )  = $sitechorus_pair( 'Directions by train', 'So finden Sie uns' );
	list( , $sitechorus_second ) = $sitechorus_pair( 'Directions by bike', 'So finden Sie uns' );
	$sitechorus_about( 'titles_shared', array( $sitechorus_first, $sitechorus_second ) );

	$sitechorus_image = (int) wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => 'Rain barrel',
			'post_status'    => 'inherit',
		),
		'rain-barrel.png'
	);
	update_post_meta( $sitechorus_image, '_wp_attachment_image_alt', 'A wooden rain barrel next to the greenhouse' );
	$sitechorus_ids[]             = $sitechorus_image;
	list( , $sitechorus_version ) = $sitechorus_pair( 'Saving water', 'Wasser sparen' );
	set_post_thumbnail( $sitechorus_version, $sitechorus_image );
	$sitechorus_about( 'images_alt_missing', array( $sitechorus_image ), 'de', 'media' );

	( new SettingsService() )->update( Actor::command_line(), array( 'x_default' => 'fr' ) );
	$sitechorus_about( 'x_default_hidden', array(), 'fr' );

	update_option(
		$sitechorus_option,
		array(
			'ids'      => $sitechorus_ids,
			'problems' => $sitechorus_plant,
		),
		false
	);

	$sitechorus_findings = $sitechorus_check();

	foreach ( $sitechorus_plant as $sitechorus_problem ) {
		$sitechorus_finding = $sitechorus_find( $sitechorus_findings, $sitechorus_problem );

		if ( null === $sitechorus_finding ) {
			$sitechorus_issues[] = "The check did not find {$sitechorus_problem['code']} on " . wp_json_encode( $sitechorus_problem['ids'] ) . '.';
			continue;
		}

		if ( '' === ( $sitechorus_finding['next_step']['text'] ?? '' ) || ( ! isset( $sitechorus_finding['next_step']['link'] ) && ! isset( $sitechorus_finding['next_step']['wp_cli'] ) ) ) {
			$sitechorus_issues[] = "{$sitechorus_problem['code']} has no next step.";
		}

		$sitechorus_summary['found'][] = array(
			'code'     => $sitechorus_finding['code'],
			'severity' => $sitechorus_finding['severity'],
			'edition'  => $sitechorus_finding['edition'],
			'message'  => $sitechorus_finding['message'],
			'next'     => $sitechorus_finding['next_step']['link']['url'] ?? $sitechorus_finding['next_step']['wp_cli'],
		);
	}
}//end if

if ( in_array( 'remove', $sitechorus_steps, true ) ) {
	$sitechorus_planted = (array) get_option( $sitechorus_option, array() );

	foreach ( (array) ( $sitechorus_planted['ids'] ?? array() ) as $sitechorus_id ) {
		wp_delete_post( (int) $sitechorus_id, true );
	}

	( new SettingsService() )->update( Actor::command_line(), array( 'x_default' => null ) );
	delete_option( $sitechorus_option );

	$sitechorus_findings = $sitechorus_check();

	foreach ( (array) ( $sitechorus_planted['problems'] ?? array() ) as $sitechorus_problem ) {
		if ( null !== $sitechorus_find( $sitechorus_findings, $sitechorus_problem ) ) {
			$sitechorus_issues[] = "The check still finds {$sitechorus_problem['code']} after it was fixed.";
		}
	}

	$sitechorus_summary['left'] = array_column( $sitechorus_findings, 'code' );
}//end if

if ( in_array( 'market', $sitechorus_steps, true ) ) {
	$sitechorus_registry = new EditionRegistry();
	$sitechorus_austria  = $sitechorus_registry->find( 'de-at' );
	$sitechorus_swiss    = $sitechorus_registry->find( 'de-ch' );

	if ( null === $sitechorus_seo || null === $sitechorus_austria || null === $sitechorus_swiss || null === $sitechorus_swiss->market ) {
		WP_CLI::error( 'The market step runs on a market lab with an SEO plugin, such as `tools/crawl.sh market-tsf`.' );
	}

	$sitechorus_summary['export'] = $sitechorus_export();

	// German pages without versions, which German (Austria) shows as market pages.
	$sitechorus_canonical = $sitechorus_page( 'de', 'Mühlen richtig reinigen' );
	$sitechorus_store( $sitechorus_canonical, 'canonical', 'https://elsewhere.example/muehlen-reinigen/' );
	$sitechorus_market    = array( $sitechorus_canonical );
	$sitechorus_redirects = 0;

	// Rank Math keeps its redirects in a table of its own, which the check does not read.
	if ( in_array( $sitechorus_plugin, array( 'tsf', 'yoast' ), true ) ) {
		$sitechorus_redirects = $sitechorus_page( 'de', 'Mahlgrade im Überblick' );
		$sitechorus_store( $sitechorus_redirects, 'redirect', home_url( '/mahlgrade/' ) );
		$sitechorus_market[] = $sitechorus_redirects;
	}

	foreach ( $sitechorus_market as $sitechorus_id ) {
		$sitechorus_post = get_post( $sitechorus_id );

		if ( ! $sitechorus_post instanceof WP_Post || ! ( new MarketPages() )->is_shown( $sitechorus_post, $sitechorus_austria, false ) ) {
			$sitechorus_issues[] = "German (Austria) does not show the German page {$sitechorus_id} as a market page.";
		}
	}

	// A market gap: German (Switzerland) without a currency of its own takes German's euro.
	$sitechorus_swiss_market = $sitechorus_swiss->market;
	( new EditionService() )->set_market( Actor::command_line(), 'de-ch', array( 'currency' => null ) + $sitechorus_swiss_market );

	/**
	 * Whether a finding names a page among its items.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @param int                 $id      Page.
	 * @return bool
	 */
	$sitechorus_names = static fn ( array $finding, int $id ): bool => in_array( $id, array_column( array_filter( $finding['items'], static fn ( array $item ): bool => 'post' === $item['kind'] ), 'id' ), true );

	$sitechorus_findings = $sitechorus_check();
	$sitechorus_found    = array_values( array_filter( $sitechorus_findings, static fn ( array $finding ): bool => 'canonical_conflict' === $finding['code'] && $sitechorus_names( $finding, $sitechorus_canonical ) ) );

	if ( array( 'de' ) !== array_column( $sitechorus_found, 'edition' ) ) {
		$sitechorus_issues[] = 'The canonical address of a German page German (Austria) shows is not one finding on German but ' . wp_json_encode( array_column( $sitechorus_found, 'edition' ) ) . '.';
	}

	foreach ( $sitechorus_findings as $sitechorus_finding ) {
		if ( 0 !== $sitechorus_redirects && $sitechorus_names( $sitechorus_finding, $sitechorus_redirects ) ) {
			$sitechorus_issues[] = "The redirect of a German page that only the market page of German (Austria) lists gives {$sitechorus_finding['code']}.";
		}
	}

	$sitechorus_gap = $sitechorus_find(
		$sitechorus_findings,
		array(
			'code'    => 'market_currency_unusual',
			'edition' => 'de-ch',
			'kind'    => 'post',
			'ids'     => array(),
		)
	);

	if ( null === $sitechorus_gap ) {
		$sitechorus_issues[] = 'The check did not find market_currency_unusual on de-ch.';
	} elseif ( '' === ( $sitechorus_gap['next_step']['text'] ?? '' ) || ! isset( $sitechorus_gap['next_step']['link'], $sitechorus_gap['next_step']['api'] ) ) {
		$sitechorus_issues[] = 'market_currency_unusual has no next step with a link and an API call.';
	}

	foreach ( array_merge( $sitechorus_found, array_filter( array( $sitechorus_gap ) ) ) as $sitechorus_finding ) {
		$sitechorus_summary['found'][] = array(
			'code'     => $sitechorus_finding['code'],
			'severity' => $sitechorus_finding['severity'],
			'edition'  => $sitechorus_finding['edition'],
			'message'  => $sitechorus_finding['message'],
			'next'     => $sitechorus_finding['next_step']['link']['url'] ?? $sitechorus_finding['next_step']['wp_cli'],
		);
	}

	// Taken away again, none of it is left, and no other market gap either.
	foreach ( $sitechorus_market as $sitechorus_id ) {
		wp_delete_post( $sitechorus_id, true );
	}

	( new EditionService() )->set_market( Actor::command_line(), 'de-ch', $sitechorus_swiss_market );
	$sitechorus_findings = $sitechorus_check();

	foreach ( $sitechorus_findings as $sitechorus_finding ) {
		if ( str_starts_with( $sitechorus_finding['code'], 'market_' ) || $sitechorus_names( $sitechorus_finding, $sitechorus_canonical ) ) {
			$sitechorus_issues[] = "The check still finds {$sitechorus_finding['code']} on {$sitechorus_finding['edition']} after it was taken away.";
		}
	}

	$sitechorus_summary['left'] = array_column( $sitechorus_findings, 'code' );
}//end if

if ( in_array( 'never', $sitechorus_steps, true ) ) {
	as_unschedule_all_actions( SeoCheck::HOOK );
	delete_option( SeoCheckState::OPTION );
}

if ( in_array( 'halfway', $sitechorus_steps, true ) ) {
	$sitechorus_id = SeoCheckState::begin( true, true )['running']['id'];

	// Without time to spend, every step does one piece of the work, until some pages are looked at.
	do {
		( new SeoCheck( null, null, null, 0.0 ) )->step( $sitechorus_id );
		$sitechorus_progress = SeoCheck::view( SeoCheckState::get() )['progress'];
	} while ( null !== $sitechorus_progress && 0 === $sitechorus_progress['done'] );

	// Each step scheduled the next one; a single one waits, as on a site.
	as_unschedule_all_actions( SeoCheck::HOOK );
	( new SeoCheck() )->start( Actor::command_line() );
	$sitechorus_summary['progress'] = $sitechorus_progress;
}

if ( in_array( 'stopped', $sitechorus_steps, true ) ) {
	$sitechorus_id = SeoCheckState::begin( true, true )['running']['id'];

	// One piece of the work, then the check stops as one whose next step threw.
	( new SeoCheck( null, null, null, 0.0 ) )->step( $sitechorus_id );
	as_unschedule_all_actions( SeoCheck::HOOK );
	SeoCheckState::fail( $sitechorus_id );
	$sitechorus_summary['status'] = SeoCheck::view( SeoCheckState::get() )['status'];

	if ( SeoCheckState::FAILED !== $sitechorus_summary['status'] ) {
		$sitechorus_issues[] = 'The stopped check reads as ' . $sitechorus_summary['status'] . ', not failed.';
	}
}

WP_CLI::line(
	(string) wp_json_encode(
		$sitechorus_summary + array( 'problems' => $sitechorus_issues ),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
	)
);

if ( array() !== $sitechorus_issues ) {
	WP_CLI::error( 'The SEO check scenario found problems.' );
}
