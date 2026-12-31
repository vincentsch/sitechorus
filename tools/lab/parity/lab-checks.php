<?php
/**
 * The parity checks a crawl cannot make, on the parity lab only: they need
 * the lab's seed manifest and its WP-CLI.
 *
 * Usage: php tools/lab/parity/lab-checks.php <step> <site-address> <manifest.json> <result.json> --wp="<wp-cli command>" [--file=<input.json>]
 *
 * Steps:
 *
 * - `dry-run`: the importer's dry run (`--file`, the JSON of
 *   `wp sitechorus import polylang --dry-run`) counts what the seed made
 *   and names the services page that `tools/parity.sh` gave two languages;
 * - `import`: the import (`--file`, the JSON of `… --yes`) passed its
 *   verification, Polylang is off, and no post or term is left with two
 *   languages (the services page keeps English alone);
 * - `switch-back`: after going back to Polylang and switching to SiteChorus
 *   again, the imported data is all there without a second import;
 * - `site`: the read-only checks (new posts in English, no cookie and no
 *   browser-language redirect, the Classic Editor box, term screens and
 *   list filter, the link to the other version and the child listing on
 *   German pages), then the checks that write (a LiveCanvas page and a
 *   Markdown post copied into German, the German posts page renamed from
 *   `blog-2` to `blog`).
 *
 * Writes named results as tools/lab/parity/compare.php does, all marked
 * `lab`. Exits with 1 when a check found problems.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP's DOM properties.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Command-line output.

$sitechorus_positional = array();
$sitechorus_wp         = '';
$sitechorus_file       = '';

foreach ( array_slice( $argv, 1 ) as $sitechorus_argument ) {
	if ( str_starts_with( $sitechorus_argument, '--wp=' ) ) {
		$sitechorus_wp = substr( $sitechorus_argument, 5 );
	} elseif ( str_starts_with( $sitechorus_argument, '--file=' ) ) {
		$sitechorus_file = substr( $sitechorus_argument, 7 );
	} else {
		$sitechorus_positional[] = $sitechorus_argument;
	}
}

if ( count( $sitechorus_positional ) < 4 || '' === $sitechorus_wp ) {
	fwrite( STDERR, "Usage: php lab-checks.php <step> <site-address> <manifest.json> <result.json> --wp=\"<wp-cli command>\" [--file=<input.json>]\n" );
	exit( 1 );
}

list( $sitechorus_step, $sitechorus_site, $sitechorus_manifest_file, $sitechorus_out ) = $sitechorus_positional;

$sitechorus_site     = rtrim( $sitechorus_site, '/' );
$sitechorus_manifest = json_decode( (string) file_get_contents( $sitechorus_manifest_file ), true );

if ( ! is_array( $sitechorus_manifest ) || 'parity' !== ( $sitechorus_manifest['shape'] ?? '' ) ) {
	fwrite( STDERR, "The manifest $sitechorus_manifest_file is not the parity lab's.\n" );
	exit( 1 );
}

/**
 * Run a WP-CLI command on the lab and return its output (STDERR left out).
 *
 * @param string $arguments Arguments, already quoted.
 * @param int    $status    Exit status.
 * @return string
 */
function sitechorus_parity_wp( string $arguments, ?int &$status = null ): string {
	global $sitechorus_wp;

	$output = array();
	exec( $sitechorus_wp . ' ' . $arguments . ' 2>/dev/null', $output, $status );

	return trim( implode( "\n", $output ) );
}

/**
 * PHP evaluated on the lab, its output.
 *
 * @param string $code PHP code.
 * @return string
 */
function sitechorus_parity_eval( string $code ): string {
	return sitechorus_parity_wp( 'eval ' . escapeshellarg( $code ) );
}

/**
 * An HTTP request to the lab without following redirects.
 *
 * @param string              $path    Path.
 * @param array<string,mixed> $options `headers`, `cookies` (a cookie jar file), `method`, `body`, `user` (user:password).
 * @return array{status:int,location:string,cookies:list<string>,body:string}
 */
function sitechorus_parity_http( string $path, array $options = array() ): array {
	global $sitechorus_site;

	$found  = array();
	$handle = curl_init( str_starts_with( $path, 'http' ) ? $path : $sitechorus_site . $path );
	$setup  = array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_TIMEOUT        => 60,
		CURLOPT_HTTPHEADER     => $options['headers'] ?? array(),
		CURLOPT_HEADERFUNCTION => static function ( $curl, string $line ) use ( &$found ): int {
			$parts = explode( ':', $line, 2 );

			if ( isset( $parts[1] ) ) {
				$found[] = array( strtolower( trim( $parts[0] ) ), trim( $parts[1] ) );
			}

			return strlen( $line );
		},
	);

	if ( isset( $options['cookies'] ) ) {
		$setup[ CURLOPT_COOKIEJAR ]  = $options['cookies'];
		$setup[ CURLOPT_COOKIEFILE ] = $options['cookies'];
	}

	if ( isset( $options['method'] ) ) {
		$setup[ CURLOPT_CUSTOMREQUEST ] = $options['method'];
	}

	if ( isset( $options['body'] ) ) {
		$setup[ CURLOPT_POSTFIELDS ] = $options['body'];
	}

	if ( isset( $options['user'] ) ) {
		$setup[ CURLOPT_USERPWD ] = $options['user'];
	}

	curl_setopt_array( $handle, $setup );
	$body   = curl_exec( $handle );
	$status = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );

	$location = '';
	$cookies  = array();

	foreach ( $found as list( $name, $value ) ) {
		if ( 'location' === $name ) {
			$location = $value;
		} elseif ( 'set-cookie' === $name ) {
			$cookies[] = trim( explode( '=', $value, 2 )[0] );
		}
	}

	return array(
		'status'   => $status,
		'location' => $location,
		'cookies'  => $cookies,
		'body'     => is_string( $body ) ? $body : '',
	);
}

/**
 * The lab's SiteChorus answers on a page (between the `parity-helpers`
 * comments): the title-named switcher's links and the child listing.
 *
 * @param string $path Path.
 * @return array{switcher:list<array{href:string,text:string,note:string,hreflang:string,lang:string}>,children:list<string>}
 */
function sitechorus_parity_helpers( string $path ): array {
	global $sitechorus_site;

	$body  = sitechorus_parity_http( $path )['body'];
	$found = array(
		'switcher' => array(),
		'children' => array(),
	);

	if ( ! preg_match( '#<!--parity-helpers-->(.*?)<!--/parity-helpers-->#s', $body, $match ) ) {
		return $found;
	}

	$document = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="utf-8"?><div>' . $match[1] . '</div>', LIBXML_NOWARNING | LIBXML_NOERROR );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	$xpath = new DOMXPath( $document );

	foreach ( $xpath->query( '//nav[contains(@class, "sitechorus-switcher")]//a' ) as $link ) {
		if ( ! $link instanceof DOMElement ) {
			continue;
		}

		$note = '';

		foreach ( $xpath->query( './/*[contains(@class, "screen-reader-text")]', $link ) as $hidden ) {
			$note .= trim( (string) $hidden->textContent );
			$hidden->parentNode?->removeChild( $hidden );
		}

		$found['switcher'][] = array(
			'href'     => str_replace( $sitechorus_site, '', $link->getAttribute( 'href' ) ),
			'text'     => trim( (string) $link->textContent ),
			'note'     => $note,
			'hreflang' => $link->getAttribute( 'hreflang' ),
			'lang'     => $link->getAttribute( 'lang' ),
		);
	}

	foreach ( $xpath->query( '//ul[contains(@class, "parity-lc-posts")]//a' ) as $link ) {
		if ( $link instanceof DOMElement ) {
			$found['children'][] = str_replace( $sitechorus_site, '', $link->getAttribute( 'href' ) );
		}
	}

	return $found;
}

/**
 * The path of a post's permalink on the lab.
 *
 * @param int $post_id Post ID.
 * @return string
 */
function sitechorus_parity_path( int $post_id ): string {
	global $sitechorus_site;

	return str_replace( $sitechorus_site, '', sitechorus_parity_eval( 'echo get_permalink( ' . $post_id . ' );' ) );
}

/**
 * A check's result.
 *
 * @param string[] $items    Parity items.
 * @phpstan-param list<string> $items
 * @param string   $evidence Evidence.
 * @param string[] $problems Problems.
 * @phpstan-param list<string> $problems
 * @return array{items:list<string>,reuse:string,evidence:string,problems:list<string>,allowed:list<string>}
 */
function sitechorus_parity_result( array $items, string $evidence, array $problems ): array {
	return array(
		'items'    => $items,
		'reuse'    => 'lab',
		'evidence' => $evidence,
		'problems' => $problems,
		'allowed'  => array(),
	);
}

/**
 * A problem when two values differ.
 *
 * @param string[] $problems Problems so far.
 * @phpstan-param list<string> $problems
 * @param string   $what     What is compared.
 * @param mixed    $got      Value found.
 * @param mixed    $expected Value expected.
 */
function sitechorus_parity_expect( array &$problems, string $what, mixed $got, mixed $expected ): void {
	if ( $got !== $expected ) {
		$problems[] = sprintf( '%s: got %s, expected %s', $what, json_encode( $got, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), json_encode( $expected, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}

$sitechorus_posts   = $sitechorus_manifest['posts'];
$sitechorus_terms   = $sitechorus_manifest['terms'];
$sitechorus_results = array();
$sitechorus_input   = '' !== $sitechorus_file ? json_decode( (string) file_get_contents( $sitechorus_file ), true ) : null;

switch ( $sitechorus_step ) {
	case 'dry-run':
		$sitechorus_problems = array();
		$sitechorus_report   = is_array( $sitechorus_input ) ? ( $sitechorus_input['report'] ?? array() ) : array();
		$sitechorus_expected = $sitechorus_manifest['expected'];

		sitechorus_parity_expect( $sitechorus_problems, 'nothing blocks the import', $sitechorus_report['blocking'] ?? null, array() );
		sitechorus_parity_expect( $sitechorus_problems, 'Polylang is active', $sitechorus_report['polylang_active'] ?? null, true );

		$sitechorus_codes = array_map( static fn ( array $language ): string => (string) $language['code'], $sitechorus_report['languages'] ?? array() );
		sort( $sitechorus_codes );
		sitechorus_parity_expect( $sitechorus_problems, 'languages', $sitechorus_codes, $sitechorus_expected['languages'] );

		foreach ( $sitechorus_report['languages'] ?? array() as $sitechorus_language ) {
			sitechorus_parity_expect( $sitechorus_problems, 'edition ID of ' . $sitechorus_language['code'], $sitechorus_language['edition']['id'] ?? null, $sitechorus_language['code'] );
			sitechorus_parity_expect( $sitechorus_problems, 'main language ' . $sitechorus_language['code'], $sitechorus_language['main'] ?? null, $sitechorus_expected['main'] === $sitechorus_language['code'] );

			if ( 'de' === $sitechorus_language['code'] ) {
				sitechorus_parity_expect( $sitechorus_problems, 'German content policy', $sitechorus_language['edition']['content_policy'] ?? null, 'hide' );
				sitechorus_parity_expect( $sitechorus_problems, 'German address', $sitechorus_language['address'] ?? null, '/de/' );
			}
		}

		$sitechorus_counted = array();

		foreach ( $sitechorus_report['content']['types'] ?? array() as $sitechorus_type ) {
			$sitechorus_counted[ $sitechorus_type['type'] ] = $sitechorus_type;
		}

		foreach ( $sitechorus_expected['types'] as $sitechorus_name => $sitechorus_counts ) {
			foreach ( $sitechorus_counts as $sitechorus_what => $sitechorus_count ) {
				$sitechorus_got = 'groups' === $sitechorus_what ? ( $sitechorus_counted[ $sitechorus_name ]['groups'] ?? null ) : ( $sitechorus_counted[ $sitechorus_name ]['languages'][ $sitechorus_what ]['items'] ?? null );
				sitechorus_parity_expect( $sitechorus_problems, $sitechorus_name . ' ' . $sitechorus_what, $sitechorus_got, $sitechorus_count );
			}
		}

		$sitechorus_menu = $sitechorus_report['menus'][0] ?? array();
		sitechorus_parity_expect( $sitechorus_problems, 'menu at primary', $sitechorus_menu['menu'] ?? null, $sitechorus_manifest['menus']['main_en'] );
		sitechorus_parity_expect( $sitechorus_problems, 'German menu version', $sitechorus_menu['versions'][0]['menu'] ?? null, $sitechorus_manifest['menus']['main_de'] );
		sitechorus_parity_expect( $sitechorus_problems, 'switcher items', $sitechorus_menu['switcher_items'] ?? null, $sitechorus_expected['switcher_items'] );
		sitechorus_parity_expect( $sitechorus_problems, 'site texts', $sitechorus_report['strings']['site_texts'] ?? null, $sitechorus_expected['site_texts'] );
		sitechorus_parity_expect( $sitechorus_problems, 'theme texts', $sitechorus_report['strings']['catalogue'] ?? null, $sitechorus_expected['catalogue'] );
		sitechorus_parity_expect( $sitechorus_problems, 'the services page with two languages', in_array( '1 item has two languages. The import leaves it only one: its language in Polylang where the import takes it over or where that ends a duplicate, otherwise the one visitors see.', $sitechorus_report['changes'] ?? array(), true ), true );

		$sitechorus_results['import-dry-run'] = sitechorus_parity_result(
			array( '2', '14' ),
			sprintf( 'the dry run counts %d items in %d groups, %d menu version, %d site texts and %d theme texts, as the seed made them', (int) ( $sitechorus_report['content']['totals']['items'] ?? 0 ), (int) ( $sitechorus_report['content']['totals']['groups'] ?? 0 ), count( $sitechorus_menu['versions'] ?? array() ), (int) ( $sitechorus_report['strings']['site_texts'] ?? 0 ), (int) ( $sitechorus_report['strings']['catalogue'] ?? 0 ) ),
			$sitechorus_problems
		);
		break;

	case 'import':
		$sitechorus_problems = array();
		$sitechorus_import   = is_array( $sitechorus_input ) ? $sitechorus_input : array();

		sitechorus_parity_expect( $sitechorus_problems, 'import status', $sitechorus_import['status'] ?? null, 'done' );
		sitechorus_parity_expect( $sitechorus_problems, 'verification', $sitechorus_import['verification']['passed'] ?? null, true );
		sitechorus_parity_wp( 'plugin is-active polylang', $sitechorus_active );
		sitechorus_parity_expect( $sitechorus_problems, 'Polylang is switched off', 0 === $sitechorus_active ? 'active' : 'inactive', 'inactive' );
		sitechorus_parity_expect( $sitechorus_problems, 'the German posts page keeps its ID and slug', sitechorus_parity_eval( 'echo get_post_field( "post_name", ' . (int) $sitechorus_posts['blog_de'] . ' );' ), 'blog-2' );

		// The verification's own query: no post or term is left with two languages.
		$sitechorus_two = json_decode( sitechorus_parity_eval( 'echo wp_json_encode( ( new \\SiteChorus\\Import\\Polylang\\ContentState() )->with_two_languages() );' ), true );
		sitechorus_parity_expect( $sitechorus_problems, 'posts and terms with two languages', $sitechorus_two, array() );
		sitechorus_parity_expect( $sitechorus_problems, 'the services page keeps English alone', sitechorus_parity_eval( 'echo implode( ",", wp_get_object_terms( ' . (int) $sitechorus_posts['services_en'] . ', \\SiteChorus\\Content\\EditionTerms::POST_TAXONOMY, array( "fields" => "slugs" ) ) );' ), 'en' );

		$sitechorus_results['import'] = sitechorus_parity_result(
			array( '14' ),
			sprintf( 'import %s: verification %s with %d problems, %d posts and terms with two languages', (string) ( $sitechorus_import['status'] ?? '?' ), ( $sitechorus_import['verification']['passed'] ?? false ) ? 'passed' : 'failed', (int) ( $sitechorus_import['verification']['problem_count'] ?? 0 ), is_array( $sitechorus_two ) ? count( $sitechorus_two ) : -1 ),
			$sitechorus_problems
		);
		break;

	case 'switch-back':
		$sitechorus_problems = array();
		$sitechorus_preview  = json_decode( sitechorus_parity_wp( 'sitechorus import polylang --dry-run' ), true );

		sitechorus_parity_expect( $sitechorus_problems, 'nothing is left to import', $sitechorus_preview['report']['nothing_to_import'] ?? null, true );
		sitechorus_parity_wp( 'plugin is-active polylang', $sitechorus_active );
		sitechorus_parity_expect( $sitechorus_problems, 'Polylang is off', 0 === $sitechorus_active ? 'active' : 'inactive', 'inactive' );

		$sitechorus_editions = json_decode( sitechorus_parity_wp( 'sitechorus editions list --format=json' ), true );
		$sitechorus_ids      = array_map( static fn ( array $edition ): string => (string) $edition['id'], is_array( $sitechorus_editions ) ? ( $sitechorus_editions['editions'] ?? $sitechorus_editions ) : array() );
		sort( $sitechorus_ids );
		sitechorus_parity_expect( $sitechorus_problems, 'editions', $sitechorus_ids, array( 'de', 'en' ) );
		sitechorus_parity_expect( $sitechorus_problems, 'the German services page is linked', sitechorus_parity_eval( 'echo (int) pll_get_post( ' . (int) $sitechorus_posts['services_en'] . ', "de" );' ), (string) $sitechorus_posts['services_de'] );

		foreach ( array(
			'/de/'            => 200,
			'/de/leistungen/' => 200,
		) as $sitechorus_path => $sitechorus_status ) {
			sitechorus_parity_expect( $sitechorus_problems, $sitechorus_path, sitechorus_parity_http( $sitechorus_path )['status'], $sitechorus_status );
		}

		$sitechorus_results['switch-back'] = sitechorus_parity_result(
			array( '14' ),
			'SiteChorus active again without a second import: editions ' . implode( ', ', $sitechorus_ids ) . ', translations linked, nothing left to import',
			$sitechorus_problems
		);
		break;

	case 'site':
		// New content gets English: through REST with an application password, and a WP-CLI draft.
		$sitechorus_problems = array();
		$sitechorus_password = sitechorus_parity_wp( 'user application-password create admin ' . escapeshellarg( 'parity checks ' . time() ) . ' --porcelain' );
		$sitechorus_created  = sitechorus_parity_http(
			'/wp-json/wp/v2/posts',
			array(
				'method'  => 'POST',
				'user'    => 'admin:' . $sitechorus_password,
				'headers' => array( 'Content-Type: application/json' ),
				'body'    => (string) json_encode(
					array(
						'title'  => 'Written through the API',
						'status' => 'draft',
					)
				),
			)
		);
		$sitechorus_rest_id  = (int) ( json_decode( $sitechorus_created['body'], true )['id'] ?? 0 );
		$sitechorus_cli_id   = (int) sitechorus_parity_wp( 'post create --post_title=' . escapeshellarg( 'Written on the command line' ) . ' --porcelain' );

		sitechorus_parity_expect( $sitechorus_problems, 'the REST request', $sitechorus_created['status'], 201 );
		sitechorus_parity_expect( $sitechorus_problems, 'language of the REST-created post', sitechorus_parity_eval( 'echo pll_get_post_language( ' . $sitechorus_rest_id . ' );' ), 'en' );
		sitechorus_parity_expect( $sitechorus_problems, 'language of the WP-CLI draft', sitechorus_parity_eval( 'echo pll_get_post_language( ' . $sitechorus_cli_id . ' );' ), 'en' );
		sitechorus_parity_wp( 'post delete ' . $sitechorus_rest_id . ' ' . $sitechorus_cli_id . ' --force' );
		sitechorus_parity_wp( 'user application-password delete admin --all' );

		$sitechorus_results['new-content-english'] = sitechorus_parity_result( array( '12' ), 'a post created through REST and a WP-CLI draft are English', $sitechorus_problems );

		// No cookie and no redirect by browser language.
		$sitechorus_problems = array();

		foreach ( array( '/', '/de/', '/services/' ) as $sitechorus_path ) {
			$sitechorus_answer = sitechorus_parity_http( $sitechorus_path, array( 'headers' => array( 'Accept-Language: de-DE,de;q=0.9' ) ) );
			sitechorus_parity_expect( $sitechorus_problems, $sitechorus_path . ' with Accept-Language: de', array( $sitechorus_answer['status'], $sitechorus_answer['location'], $sitechorus_answer['cookies'] ), array( 200, '', array() ) );
		}

		$sitechorus_results['browser-language'] = sitechorus_parity_result( array( '13' ), '/, /de/ and /services/ asked in German answer 200 without a redirect or cookie', $sitechorus_problems );

		// The Classic Editor box, the term screen and the list filter, logged in.
		$sitechorus_problems = array();
		$sitechorus_jar      = tempnam( sys_get_temp_dir(), 'sitechorus-parity-' );
		sitechorus_parity_http( '/wp-login.php', array( 'cookies' => $sitechorus_jar ) );
		sitechorus_parity_http(
			'/wp-login.php',
			array(
				'cookies' => $sitechorus_jar,
				'method'  => 'POST',
				'body'    => http_build_query(
					array(
						'log'        => 'admin',
						'pwd'        => 'password',
						'testcookie' => '1',
					)
				),
			)
		);

		$sitechorus_edit = sitechorus_parity_http( '/wp-admin/post.php?post=' . (int) $sitechorus_posts['services_en'] . '&action=edit', array( 'cookies' => $sitechorus_jar ) )['body'];
		$sitechorus_box  = (string) strstr( $sitechorus_edit, 'id="sitechorus-translations"' );
		sitechorus_parity_expect( $sitechorus_problems, 'the classic editor opens the page', str_contains( $sitechorus_edit, 'id="post-body"' ) && str_contains( $sitechorus_edit, 'id="wp-content-wrap"' ), true );
		sitechorus_parity_expect( $sitechorus_problems, 'the Translations box in the classic editor', '' !== $sitechorus_box, true );
		sitechorus_parity_expect( $sitechorus_problems, 'the box names the page\'s language', (bool) preg_match( '#class="sc-box-lang"><strong>English#', $sitechorus_box ), true );
		sitechorus_parity_expect( $sitechorus_problems, 'the box lists the German version with its link', (bool) preg_match( '#<span class="sc-box-name">German</span>.*?edition=de#s', $sitechorus_box ), true );

		$sitechorus_term = sitechorus_parity_http( '/wp-admin/term.php?taxonomy=category&tag_ID=' . (int) $sitechorus_terms['design_en'], array( 'cookies' => $sitechorus_jar ) )['body'];
		sitechorus_parity_expect( $sitechorus_problems, 'the Translations section on the term screen', str_contains( $sitechorus_term, 'sitechorus-term-translations' ), true );
		sitechorus_parity_expect( $sitechorus_problems, 'the term screen links the German category', str_contains( $sitechorus_term, 'tag_ID=' . (int) $sitechorus_terms['design_de'] ), true );

		$sitechorus_list = sitechorus_parity_http( '/wp-admin/edit.php?post_type=page', array( 'cookies' => $sitechorus_jar ) )['body'];
		sitechorus_parity_expect( $sitechorus_problems, 'the language filter on the Pages list', str_contains( $sitechorus_list, 'name="sitechorus_language"' ), true );
		unlink( $sitechorus_jar );

		$sitechorus_results['admin-screens'] = sitechorus_parity_result( array( '12' ), 'the classic editor box, the category screen and the Pages filter show languages and links', $sitechorus_problems );

		// The link to the other version, named by its title, and the child listing.
		$sitechorus_problems = array();
		$sitechorus_titles   = array(
			'/services/'      => array( 'de', 'Leistungen', 'Deutsch', (int) $sitechorus_posts['services_de'] ),
			'/de/leistungen/' => array( 'en', 'Services', 'English', (int) $sitechorus_posts['services_en'] ),
			'/de/'            => array( 'en', 'Home', 'English', (int) $sitechorus_posts['home_en'] ),
			'/'               => array( 'de', 'Home – Deutsch', 'Deutsch', (int) $sitechorus_posts['home_de'] ),
		);

		foreach ( $sitechorus_titles as $sitechorus_path => list( $sitechorus_language, $sitechorus_title, $sitechorus_native, $sitechorus_target ) ) {
			$sitechorus_links = sitechorus_parity_helpers( $sitechorus_path )['switcher'];
			$sitechorus_link  = $sitechorus_links[0] ?? array();
			$sitechorus_href  = '/' === $sitechorus_path || '/de/' === $sitechorus_path ? ( 'de' === $sitechorus_language ? '/de/' : '/' ) : sitechorus_parity_path( $sitechorus_target );

			sitechorus_parity_expect( $sitechorus_problems, $sitechorus_path . ' title switcher entries', count( $sitechorus_links ), 1 );
			sitechorus_parity_expect( $sitechorus_problems, $sitechorus_path . ' title switcher name', $sitechorus_link['text'] ?? null, $sitechorus_title );
			sitechorus_parity_expect( $sitechorus_problems, $sitechorus_path . ' title switcher accessible note', $sitechorus_link['note'] ?? null, '(' . $sitechorus_native . ')' );
			sitechorus_parity_expect( $sitechorus_problems, $sitechorus_path . ' title switcher link', $sitechorus_link['href'] ?? null, $sitechorus_href );
			sitechorus_parity_expect( $sitechorus_problems, $sitechorus_path . ' title switcher language', $sitechorus_link['lang'] ?? null, $sitechorus_language );
		}

		// The snippet's link and SiteChorus's agree.
		$sitechorus_snippet = sitechorus_parity_http( '/services/' )['body'];
		preg_match( '#<p class="parity-other-version"><a href="([^"]+)"[^>]*>([^<]+)</a>#', $sitechorus_snippet, $sitechorus_match );
		sitechorus_parity_expect( $sitechorus_problems, 'the snippet and the switcher link the same version', str_replace( $sitechorus_site, '', $sitechorus_match[1] ?? '' ), sitechorus_parity_helpers( '/services/' )['switcher'][0]['href'] ?? '' );

		// A term archive's link reads the term's name in that language.
		$sitechorus_archive = sitechorus_parity_helpers( '/c/design/' )['switcher'][0] ?? array();
		sitechorus_parity_expect( $sitechorus_problems, '/c/design/ title switcher name', $sitechorus_archive['text'] ?? null, 'Gestaltung' );

		$sitechorus_results['other-version-link'] = sitechorus_parity_result( array( '9' ), 'the switcher with names: title links "Leistungen (Deutsch)" from /services/, the snippet\'s target, and the term and home titles', $sitechorus_problems );

		$sitechorus_problems = array();
		$sitechorus_children = array(
			'/de/leistungen/' => $sitechorus_manifest['german_services_children'],
			'/services/'      => $sitechorus_manifest['english_services_children'],
		);

		foreach ( $sitechorus_children as $sitechorus_path => $sitechorus_ids ) {
			$sitechorus_expected = array_map( static fn ( int $id ): string => sitechorus_parity_path( $id ), $sitechorus_ids );
			sitechorus_parity_expect( $sitechorus_problems, $sitechorus_path . ' children of the English services page', sitechorus_parity_helpers( $sitechorus_path )['children'], $sitechorus_expected );
		}

		$sitechorus_results['child-pages'] = sitechorus_parity_result( array( '4', '9' ), '[lc_get_posts post_parent="<English services page>" suppress_filters="0"] lists the German service pages on German pages and the English ones on English pages', $sitechorus_problems );

		// The checks that write: copies into German keep their format and are rebuilt.
		$sitechorus_problems = array();
		$sitechorus_copies   = array();

		foreach ( array(
			'livecanvas' => (int) $sitechorus_posts['process_en'],
			'markdown'   => (int) $sitechorus_posts['plain_text_en'],
		) as $sitechorus_format => $sitechorus_id ) {
			sitechorus_parity_wp( 'sitechorus translate ' . $sitechorus_id . ' --edition=de --source=manual --yes --wait', $sitechorus_status );
			sitechorus_parity_expect( $sitechorus_problems, 'the copy run of ' . $sitechorus_format, $sitechorus_status, 0 );
			$sitechorus_copy = (int) sitechorus_parity_eval( 'echo (int) ( pll_get_post_translations( ' . $sitechorus_id . ' )["de"] ?? 0 );' );

			if ( $sitechorus_copy <= 0 ) {
				$sitechorus_problems[] = 'the ' . $sitechorus_format . ' original has no German copy';
				continue;
			}

			$sitechorus_copies[] = $sitechorus_format . ' ' . $sitechorus_id . ' → ' . $sitechorus_copy;
			// The copy, rebuilt from the original's parts, is read in the same format with the same parts (a draft has no slug yet).
			$sitechorus_read  = static fn ( int $id ): string => sitechorus_parity_eval( '$s = ( new SiteChorus\Sync\PostSegmenter() )->segment( get_post( ' . $id . ' ) ); $k = array(); foreach ( $s->segments() as $g ) { if ( "slug" !== $g->key ) { $k[] = $g->key; } } echo $s->format->value, " ", implode( ",", $k );' );
			$sitechorus_parts = $sitechorus_read( $sitechorus_copy );

			sitechorus_parity_expect( $sitechorus_problems, 'format and parts of the ' . $sitechorus_format . ' copy', $sitechorus_parts, $sitechorus_read( $sitechorus_id ) );
			sitechorus_parity_expect( $sitechorus_problems, 'format of the ' . $sitechorus_format . ' copy', explode( ' ', $sitechorus_parts )[0], $sitechorus_format );

			if ( 'livecanvas' === $sitechorus_format ) {
				sitechorus_parity_expect( $sitechorus_problems, 'the copy keeps _lc_livecanvas_enabled', sitechorus_parity_wp( 'post meta get ' . $sitechorus_copy . ' _lc_livecanvas_enabled' ), '1' );
				sitechorus_parity_expect( $sitechorus_problems, 'the copy keeps its page template', sitechorus_parity_wp( 'post meta get ' . $sitechorus_copy . ' _wp_page_template' ), 'page-templates/empty.php' );
				sitechorus_parity_expect( $sitechorus_problems, 'the copy keeps the LiveCanvas markup', str_contains( sitechorus_parity_wp( 'post get ' . $sitechorus_copy . ' --field=post_content' ), 'class="lc-block' ), true );
			} else {
				sitechorus_parity_expect( $sitechorus_problems, 'the copy keeps _is_githuber_markdown', sitechorus_parity_wp( 'post meta get ' . $sitechorus_copy . ' _is_githuber_markdown' ), '1' );
				sitechorus_parity_expect( $sitechorus_problems, 'the copy keeps its Markdown', str_contains( sitechorus_parity_eval( 'echo get_post_field( "post_content_filtered", ' . $sitechorus_copy . ' );' ), '## ' ), true );
				sitechorus_parity_expect( $sitechorus_problems, 'the copy is rebuilt as HTML', str_contains( sitechorus_parity_wp( 'post get ' . $sitechorus_copy . ' --field=post_content' ), '<h2' ), true );
			}
		}//end foreach

		$sitechorus_results['format-copies'] = sitechorus_parity_result( array( '15' ), 'copied into German: ' . implode( ', ', $sitechorus_copies ), $sitechorus_problems );

		// The German posts page renamed from blog-2 to blog, with shared slugs.
		$sitechorus_problems = array();
		sitechorus_parity_wp( 'post update ' . (int) $sitechorus_posts['blog_de'] . ' --post_name=blog' );
		sitechorus_parity_expect( $sitechorus_problems, 'the German posts page slug', sitechorus_parity_eval( 'echo get_post_field( "post_name", ' . (int) $sitechorus_posts['blog_de'] . ' );' ), 'blog' );
		sitechorus_parity_expect( $sitechorus_problems, 'the English posts page slug', sitechorus_parity_eval( 'echo get_post_field( "post_name", ' . (int) $sitechorus_posts['blog_en'] . ' );' ), 'blog' );

		foreach ( array(
			'/de/blog/' => 'de-DE',
			'/blog/'    => 'en-US',
		) as $sitechorus_path => $sitechorus_unused ) {
			$sitechorus_answer = sitechorus_parity_http( $sitechorus_path );
			sitechorus_parity_expect( $sitechorus_problems, $sitechorus_path . ' after the rename', array( $sitechorus_answer['status'], $sitechorus_answer['location'] ), array( 200, '' ) );
			preg_match( '#<html[^>]*\slang="([^"]+)"#', $sitechorus_answer['body'], $sitechorus_match );
			sitechorus_parity_expect( $sitechorus_problems, $sitechorus_path . ' language after the rename', $sitechorus_match[1] ?? '', str_starts_with( $sitechorus_path, '/de/' ) ? 'de' : 'en' );
		}

		sitechorus_parity_expect( $sitechorus_problems, 'the German posts page link', sitechorus_parity_path( (int) $sitechorus_posts['blog_de'] ), '/de/blog/' );

		$sitechorus_results['posts-page-rename'] = sitechorus_parity_result( array( '3' ), 'the German posts page renamed from blog-2 to blog shares the slug with the English one; /de/blog/ and /blog/ answer 200 in their languages', $sitechorus_problems );
		break;

	default:
		fwrite( STDERR, "Unknown step $sitechorus_step.\n" );
		exit( 1 );
}//end switch

file_put_contents( $sitechorus_out, (string) json_encode( $sitechorus_results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

$sitechorus_failed = 0;

foreach ( $sitechorus_results as $sitechorus_name => $sitechorus_result ) {
	$sitechorus_failed += count( $sitechorus_result['problems'] );
	printf( "  %-24s %-5s %s\n", $sitechorus_name, 'lab', array() === $sitechorus_result['problems'] ? 'ok' : count( $sitechorus_result['problems'] ) . ' problem(s)' );

	foreach ( $sitechorus_result['problems'] as $sitechorus_problem ) {
		printf( "      %s\n", $sitechorus_problem );
	}
}

exit( 0 === $sitechorus_failed ? 0 : 1 );
