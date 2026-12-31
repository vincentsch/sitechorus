<?php
/**
 * Lab steps for the language switcher in the block theme's header, for the
 * browser test of the header on a phone (tests/browser/header-switcher.spec.js).
 * Runs inside WordPress through `wp eval-file`, on the block browser lab
 * (the bilingual seed plus tools/lab/seed-browser.php), whose header parts
 * (one per language) hold the site title, the navigation and the switcher
 * the setup added after it. Steps:
 *
 * - wp eval-file tools/lab/header-scenario.php switcher <list|dropdown|links>
 *       Every header part shows the switcher in that layout, and its
 *       navigation folds into a menu button on phones, as Twenty
 *       Twenty-Five's own header does (the seed's navigation never folds,
 *       which leaves no room beside it at 390 px). The parts as seeded are
 *       kept the first time, so `restore` can put them back.
 * - wp eval-file tools/lab/header-scenario.php row <shape> [codes]
 *       Every header part becomes one row of blocks with the dropdown
 *       switcher, for the open list's edge: `start-only`, a Row (left
 *       aligned, as WordPress's Row block is by default) that holds only
 *       the switcher; `start-after`, a left-aligned row with a short text
 *       first and the switcher last; `end`, a right-aligned row with a
 *       short text first; `one-line`, the lab's own header on one line
 *       (`space-between`, no wrapping) with the switcher last, as the
 *       `switcher dropdown` step leaves it; `wrapping`, a `space-between`
 *       header that may wrap, with the logo, the site title, the
 *       navigation folding into a menu button on phones and the switcher
 *       last, so on a phone the switcher wraps onto a line of its own;
 *       `twenty-twenty-four`, a header built like Twenty Twenty-Four's
 *       (the navigation in a left-aligned group that may wrap, at the end
 *       of a `space-between` row), with the switcher added where "Add to
 *       the header" adds it, right after the navigation;
 *       `twenty-twenty-four-short`, the same with a short title (a short
 *       paragraph stands in for the site title, which is one site option
 *       for every shape), so the navigation's group stays on the first
 *       line on a phone; `twenty-twenty-three`, a header built like Twenty
 *       Twenty-Three's (the site title and the navigation's group, no
 *       logo), with the switcher where "Add to the header" puts it;
 *       `twenty-twenty-five`, the theme's own header with the lab's
 *       navigation, with the switcher where "Add to the header" puts it.
 *       With `codes`, the three shapes named after a theme have the list
 *       of language codes in place of the dropdown, so the names are
 *       short ("EN", "DE"), and a menu of three plain links, which every
 *       language shows (the lab's menu has no page in Arabic).
 * - wp eval-file tools/lab/header-scenario.php restore
 *       The header parts as they were before the first `switcher` or
 *       `row` step.
 *
 * Fictional content only; no request leaves the lab.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- WP-CLI passes the step's arguments in $args.

/**
 * Writes a header part's content straight into its row, so no save hook
 * runs: the parts stay translations of each other as seeded, and nothing
 * becomes outdated.
 *
 * @param int    $id      Template part ID.
 * @param string $content Block markup.
 */
function sitechorus_lab_header_write( int $id, string $content ): void {
	global $wpdb;

	$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lab step that must not run save hooks.
	clean_post_cache( $id );
}

/**
 * The header parts' content as seeded, by post ID, kept in an option the
 * first time a step changes them, so `restore` can put them back.
 *
 * @param WP_Post[] $headers The header parts.
 * @param string    $option  Option that keeps them.
 * @return array<int,string>
 */
function sitechorus_lab_header_seeded( array $headers, string $option ): array {
	$saved = get_option( $option );

	if ( ! is_array( $saved ) ) {
		$saved = array();

		foreach ( $headers as $header ) {
			$saved[ $header->ID ] = $header->post_content;
		}

		update_option( $option, $saved, false );
	}

	return $saved;
}

/**
 * A header's content with the switcher where and as "Add to the header"
 * writes it, and more attributes on its block.
 *
 * @param string               $content    The header's content.
 * @param array<string,string> $attributes Attributes to add.
 * @return string
 */
function sitechorus_lab_header_placed( string $content, array $attributes ): string {
	return (string) preg_replace_callback(
		'#<!-- wp:sitechorus/switcher (?:(\{.*?\}) )?/-->#',
		static fn ( array $block ): string => '<!-- wp:sitechorus/switcher ' . wp_json_encode( $attributes + (array) json_decode( $block[1] ?? '{}', true ) ) . ' /-->',
		\SiteChorus\Switcher\PlacementService::with_switcher( $content )
	);
}

/**
 * A header's content with three plain links in its navigation in place of
 * the lab's menu.
 *
 * @param string $content The header's content.
 * @return string
 */
function sitechorus_lab_header_links( string $content ): string {
	$links = '';

	foreach ( array( 'Home', 'Journal', 'Garden club' ) as $label ) {
		$links .= '<!-- wp:navigation-link {"label":"' . $label . '","url":"#","kind":"custom"} /-->';
	}

	return (string) preg_replace_callback(
		'#<!-- wp:navigation (\{.*?\}) /-->#',
		static fn ( array $block ): string => '<!-- wp:navigation ' . wp_json_encode( array_diff_key( (array) json_decode( $block[1], true ), array( 'ref' => true ) ) ) . ' -->' . $links . '<!-- /wp:navigation -->',
		$content
	);
}

/**
 * One header part's content as one row of blocks with the dropdown
 * switcher (the shapes of the `row` step), built from the part as seeded:
 * its logo, site title and navigation (with the navigation's `ref`).
 *
 * @param string $shape  The row's shape.
 * @param string $seeded The part's content as seeded.
 * @param array  $placed More attributes of the switcher in the shapes named after a theme.
 * @phpstan-param array<string,string> $placed
 * @return string
 */
function sitechorus_lab_header_row( string $shape, string $seeded, array $placed = array( 'layout' => 'dropdown' ) ): string {
	$switcher   = '<!-- wp:sitechorus/switcher {"layout":"dropdown"} /-->';
	$short      = '<!-- wp:paragraph --><p>Notes</p><!-- /wp:paragraph -->';
	$navigation = preg_match( '#"ref":(\d+)#', $seeded, $found ) ? (int) $found[1] : 0;

	switch ( $shape ) {
		case 'start-only':
			// WordPress's Row block: a row that does not wrap, aligned to its start.
			return '<!-- wp:group {"align":"wide","layout":{"type":"flex","flexWrap":"nowrap"}} --><div class="wp-block-group alignwide">' . $switcher . '</div><!-- /wp:group -->';

		case 'start-after':
			return '<!-- wp:group {"align":"wide","layout":{"type":"flex","flexWrap":"nowrap","justifyContent":"left"}} --><div class="wp-block-group alignwide">' . $short . $switcher . '</div><!-- /wp:group -->';

		case 'end':
			return '<!-- wp:group {"align":"wide","layout":{"type":"flex","flexWrap":"nowrap","justifyContent":"right"}} --><div class="wp-block-group alignwide">' . $short . $switcher . '</div><!-- /wp:group -->';

		case 'one-line':
			$content = (string) preg_replace( '#<!-- wp:sitechorus/switcher(?: \{[^}]*\})? /-->#', $switcher, $seeded, 1 );

			return str_replace( '"overlayMenu":"never"', '"overlayMenu":"mobile"', $content );

		case 'wrapping':
			// As a theme's header row usually is: it wraps when its items do not fit on one line.
			return '<!-- wp:group {"align":"wide","layout":{"type":"flex","justifyContent":"space-between"}} --><div class="wp-block-group alignwide"><!-- wp:site-logo {"width":90} /--><!-- wp:site-title {"level":0} /--><!-- wp:navigation {"ref":' . $navigation . ',"overlayMenu":"mobile"} /-->' . $switcher . '</div><!-- /wp:group -->';

		case 'twenty-twenty-four':
		case 'twenty-twenty-four-short':
			// Twenty Twenty-Four's header part with the lab's navigation, then the switcher where "Add to the header" puts it.
			$title   = 'twenty-twenty-four' === $shape ? '<!-- wp:site-title {"level":0} /-->' : $short;
			$content = '<!-- wp:group {"align":"wide","style":{"spacing":{"padding":{"top":"20px","bottom":"20px"}}},"layout":{"type":"constrained"}} --><div class="wp-block-group alignwide" style="padding-top:20px;padding-bottom:20px">'
				. '<!-- wp:group {"align":"wide","layout":{"type":"flex","justifyContent":"space-between","flexWrap":"wrap"}} --><div class="wp-block-group alignwide">'
				. '<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|20"},"layout":{"selfStretch":"fit","flexSize":null}},"layout":{"type":"flex"}} --><div class="wp-block-group"><!-- wp:site-logo {"width":60} /--><!-- wp:group {"style":{"spacing":{"blockGap":"0px"}}} --><div class="wp-block-group">' . $title . '</div><!-- /wp:group --></div><!-- /wp:group -->'
				. '<!-- wp:group {"layout":{"type":"flex","flexWrap":"wrap","justifyContent":"left"}} --><div class="wp-block-group"><!-- wp:navigation {"ref":' . $navigation . ',"layout":{"type":"flex","justifyContent":"right","orientation":"horizontal"},"style":{"spacing":{"margin":{"top":"0"},"blockGap":"var:preset|spacing|20"},"layout":{"selfStretch":"fit","flexSize":null}}} /--></div><!-- /wp:group -->'
				. '</div><!-- /wp:group --></div><!-- /wp:group -->';

			return sitechorus_lab_header_placed( $content, $placed );

		case 'twenty-twenty-three':
			// Twenty Twenty-Three's header part (no logo) with the lab's navigation, then the switcher where "Add to the header" puts it.
			$content = '<!-- wp:group {"layout":{"type":"constrained"}} --><div class="wp-block-group">'
				. '<!-- wp:group {"align":"wide","style":{"spacing":{"padding":{"bottom":"var:preset|spacing|40"}}},"layout":{"type":"flex","justifyContent":"space-between"}} --><div class="wp-block-group alignwide" style="padding-bottom:var(--wp--preset--spacing--40)">'
				. '<!-- wp:site-title {"level":0} /-->'
				. '<!-- wp:group {"layout":{"type":"flex","flexWrap":"wrap","justifyContent":"left"}} --><div class="wp-block-group"><!-- wp:navigation {"ref":' . $navigation . ',"layout":{"type":"flex","setCascadingProperties":true,"justifyContent":"right"}} /--></div><!-- /wp:group -->'
				. '</div><!-- /wp:group --></div><!-- /wp:group -->';

			return sitechorus_lab_header_placed( $content, $placed );

		case 'twenty-twenty-five':
			// The theme's own header part with the lab's navigation, then the switcher where "Add to the header" puts it.
			$file = get_block_file_template( 'twentytwentyfive//header', 'wp_template_part' );

			if ( null === $file ) {
				WP_CLI::error( 'Twenty Twenty-Five is not the active theme.' );
			}

			return str_replace( '<!-- wp:navigation {', '<!-- wp:navigation {"ref":' . $navigation . ',', sitechorus_lab_header_placed( $file->content, $placed ) );
	}//end switch

	WP_CLI::error( 'Name a shape: start-only, start-after, end, one-line, wrapping, twenty-twenty-four, twenty-twenty-four-short, twenty-twenty-three or twenty-twenty-five.' );
}

$sitechorus_step    = (string) ( $args[0] ?? '' );
$sitechorus_kept    = 'sitechorus_lab_header_parts';
$sitechorus_headers = get_posts(
	array(
		'post_type'        => 'wp_template_part',
		'name'             => 'header',
		'post_status'      => 'any',
		'numberposts'      => -1,
		'suppress_filters' => true,
	)
);

if ( array() === $sitechorus_headers ) {
	WP_CLI::error( 'The lab has no saved header part. Run it on the block browser lab.' );
}

switch ( $sitechorus_step ) {
	case 'switcher':
		$sitechorus_layout = (string) ( $args[1] ?? 'list' );

		if ( ! in_array( $sitechorus_layout, array( 'list', 'dropdown', 'links' ), true ) ) {
			WP_CLI::error( 'Name a layout: list, dropdown or links.' );
		}

		$sitechorus_saved = sitechorus_lab_header_seeded( $sitechorus_headers, $sitechorus_kept );

		foreach ( $sitechorus_headers as $sitechorus_header ) {
			$sitechorus_content = (string) ( $sitechorus_saved[ $sitechorus_header->ID ] ?? $sitechorus_header->post_content );
			$sitechorus_block   = 'list' === $sitechorus_layout ? '<!-- wp:sitechorus/switcher /-->' : '<!-- wp:sitechorus/switcher {"layout":"' . $sitechorus_layout . '"} /-->';
			$sitechorus_content = (string) preg_replace( '#<!-- wp:sitechorus/switcher(?: \{[^}]*\})? /-->#', $sitechorus_block, $sitechorus_content, 1 );
			$sitechorus_content = str_replace( '"overlayMenu":"never"', '"overlayMenu":"mobile"', $sitechorus_content );

			sitechorus_lab_header_write( $sitechorus_header->ID, $sitechorus_content );
		}

		echo esc_html( $sitechorus_layout );
		break;

	case 'row':
		$sitechorus_shape = (string) ( $args[1] ?? '' );
		$sitechorus_saved = sitechorus_lab_header_seeded( $sitechorus_headers, $sitechorus_kept );

		foreach ( $sitechorus_headers as $sitechorus_header ) {
			$sitechorus_content = (string) ( $sitechorus_saved[ $sitechorus_header->ID ] ?? $sitechorus_header->post_content );
			$sitechorus_content = 'codes' === ( $args[2] ?? '' )
				? sitechorus_lab_header_links( sitechorus_lab_header_row( $sitechorus_shape, $sitechorus_content, array( 'names' => 'code' ) ) )
				: sitechorus_lab_header_row( $sitechorus_shape, $sitechorus_content );

			sitechorus_lab_header_write( $sitechorus_header->ID, $sitechorus_content );
		}

		echo esc_html( $sitechorus_shape );
		break;

	case 'restore':
		$sitechorus_saved = get_option( $sitechorus_kept );

		if ( is_array( $sitechorus_saved ) ) {
			foreach ( $sitechorus_saved as $sitechorus_id => $sitechorus_content ) {
				sitechorus_lab_header_write( (int) $sitechorus_id, (string) $sitechorus_content );
			}

			delete_option( $sitechorus_kept );
		}

		echo 'restored';
		break;

	default:
		WP_CLI::error( 'Name a step: switcher <list|dropdown|links>, row <shape> [codes] or restore.' );
}//end switch
