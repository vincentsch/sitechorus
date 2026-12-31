<?php
/**
 * Lab steps for side by side and What changed, for the browser tests and
 * the screenshots. Runs inside WordPress through `wp eval-file`, on a lab
 * seeded with the bilingual blog. Steps:
 *
 * - wp eval-file tools/lab/parts-scenario.php post
 *       An English post "Watering tomatoes properly" (a heading, three
 *       paragraphs, one with a link, and a list). Prints its ID.
 * - wp eval-file tools/lab/parts-scenario.php translated <edition> [draft]
 *       The same post with a translation made by WordPress AI from the
 *       texts below (German or Arabic), published or as a draft. Prints
 *       `{ "post": …, "translation": … }`.
 * - wp eval-file tools/lab/parts-scenario.php change <post> <step>
 *       The original changes as a person changes it: step `1` rewrites
 *       the first paragraph and adds one at the end, step `2` rewrites the
 *       third paragraph and the list item, step `3` the first paragraph
 *       again (after step 1), step `structure` removes the third paragraph
 *       and moves the heading in its place, step `markup` changes a link's
 *       address and adds a divider, and no text.
 * - wp eval-file tools/lab/parts-scenario.php hand <post> <edition> <phrase> <text>
 *       A person rewrites the translation's part that contains the phrase
 *       in the editor, which locks it.
 * - wp eval-file tools/lab/parts-scenario.php waiting <post> <edition>
 *       An update of the changed parts waits under "Save updates as
 *       drafts" (the language's rule is set back afterwards).
 * - wp eval-file tools/lab/parts-scenario.php unchecked <post> <edition>
 *       The translation is Not checked yet: its tracking is forgotten.
 *
 * Fictional content only; no request leaves the lab.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\FormatWriter;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Sync;

require_once __DIR__ . '/lab-person.php';

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- WP-CLI passes the step's arguments in $args.

$sitechorus_step  = (string) ( $args[0] ?? '' );
$sitechorus_sync  = new Sync();
$sitechorus_admin = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
$sitechorus_admin = (int) ( $sitechorus_admin[0] ?? 1 );

/**
 * The English original's content.
 *
 * @return string
 */
function sitechorus_parts_content(): string {
	return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">How much water</h2>\n<!-- /wp:heading -->\n\n"
		. "<!-- wp:paragraph -->\n<p>Tomatoes need a lot of water, but at the right time. Water them early in the morning.</p>\n<!-- /wp:paragraph -->\n\n"
		. "<!-- wp:paragraph -->\n<p>A layer of <a href=\"https://garden.example/mulch\">grass-clipping mulch</a> keeps the soil moist for longer.</p>\n<!-- /wp:paragraph -->\n\n"
		. "<!-- wp:paragraph -->\n<p>Water the root area directly, never over the leaves.</p>\n<!-- /wp:paragraph -->\n\n"
		. "<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Check pots every day.</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->";
}

/**
 * Translations of the original's parts, by language.
 *
 * @param string $language Language.
 * @return array<string,string>
 */
function sitechorus_parts_texts( string $language ): array {
	return 'ar' === $language
		? array(
			'Watering tomatoes properly' => 'ري الطماطم بشكل صحيح',
			'How much water'             => 'كم من الماء',
			'Tomatoes need a lot of water, but at the right time. Water them early in the morning.' => 'تحتاج الطماطم إلى الكثير من الماء، ولكن في الوقت المناسب. اسقها في الصباح الباكر.',
			'A layer of <1>grass-clipping mulch</1> keeps the soil moist for longer.' => 'طبقة من <1>نشارة العشب</1> تحافظ على رطوبة التربة لفترة أطول.',
			'Water the root area directly, never over the leaves.' => 'اسقِ منطقة الجذور مباشرة، ولا تسقِ الأوراق أبدًا.',
			'Check pots every day.'      => 'افحص الأصص كل يوم.',
		)
		: array(
			'Watering tomatoes properly' => 'Tomaten richtig gießen',
			'How much water'             => 'Wie viel Wasser',
			'Tomatoes need a lot of water, but at the right time. Water them early in the morning.' => 'Tomaten brauchen viel Wasser, aber zur richtigen Zeit. Gießen Sie früh am Morgen.',
			'A layer of <1>grass-clipping mulch</1> keeps the soil moist for longer.' => 'Eine Schicht <1>Mulch aus Rasenschnitt</1> hält den Boden länger feucht.',
			'Water the root area directly, never over the leaves.' => 'Gießen Sie direkt an den Wurzelbereich, nie über die Blätter.',
			'Check pots every day.'      => 'Prüfen Sie Kübel jeden Tag.',
		);
}

/**
 * Create the English original.
 *
 * @param int $author Its author.
 * @return int
 */
function sitechorus_parts_post( int $author ): int {
	$post = wp_insert_post(
		array(
			'post_title'   => 'Watering tomatoes properly',
			'post_status'  => 'publish',
			'post_author'  => $author,
			'post_content' => sitechorus_parts_content(),
		),
		true
	);

	if ( is_wp_error( $post ) ) {
		WP_CLI::error( $post->get_error_message() );
	}

	// The site's main language is English.
	update_post_meta( (int) $post, '_edit_last', $author );

	return (int) $post;
}

/**
 * The original changes the way a person saves it in the editor.
 *
 * @param int                  $post   The original.
 * @param array<string,string> $edits  Search and replace pairs.
 * @param int                  $author Who changes it.
 */
function sitechorus_parts_change( int $post, array $edits, int $author ): void {
	$content = (string) get_post_field( 'post_content', $post );
	wp_set_current_user( $author );
	wp_update_post(
		array(
			'ID'           => $post,
			'post_content' => strtr( $content, $edits ),
		)
	);
	update_post_meta( $post, '_edit_last', $author );
}

switch ( $sitechorus_step ) {
	case 'post':
		echo (int) sitechorus_parts_post( $sitechorus_admin );
		break;

	case 'translated':
		$sitechorus_edition = ( new EditionRegistry() )->get( (string) ( $args[1] ?? 'de' ) );
		$sitechorus_post    = sitechorus_parts_post( $sitechorus_admin );
		$sitechorus_texts   = sitechorus_parts_texts( $sitechorus_edition->language );
		$sitechorus_parts   = array();

		foreach ( ( new PostSegmenter() )->segment( get_post( $sitechorus_post ), false )->segments() as $sitechorus_segment ) {
			$sitechorus_parts[] = array(
				'key'  => $sitechorus_segment->key,
				'hash' => $sitechorus_segment->hash,
				'text' => $sitechorus_texts[ $sitechorus_segment->text ] ?? $sitechorus_segment->text,
			);
		}

		$sitechorus_result = $sitechorus_sync->apply_parts(
			sitechorus_lab_person(),
			$sitechorus_post,
			$sitechorus_edition->id,
			$sitechorus_parts,
			array(
				'status' => 'draft' === ( $args[2] ?? '' ) ? 'draft' : 'publish',
				'source' => 'wordpress-ai',
			)
		);

		echo wp_json_encode(
			array(
				'post'        => $sitechorus_post,
				'translation' => $sitechorus_result['post_id'],
			)
		);
		break;

	case 'change':
		$sitechorus_post = (int) ( $args[1] ?? 0 );
		$sitechorus_set  = match ( (string) ( $args[2] ?? '1' ) ) {
			'2'         => array(
				'Water the root area directly, never over the leaves.' => 'Water the root area directly in the morning, never over the leaves.',
				'Check pots every day.' => 'Check pots twice a day in July.',
			),
			'3'         => array(
				'Water them in the morning, not in the evening.' => 'Water them in the morning, never in the evening.',
			),
			'structure' => array(
				"<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">How much water</h2>\n<!-- /wp:heading -->\n\n" => '',
				"<!-- wp:paragraph -->\n<p>Water the root area directly, never over the leaves.</p>\n<!-- /wp:paragraph -->\n\n" => "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">How much water</h2>\n<!-- /wp:heading -->\n\n",
			),
			'markup'    => array(
				'garden.example/mulch"' => 'garden.example/lawn-mulch"',
				"<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-" => "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->\n\n<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-",
			),
			default     => array(
				'Water them early in the morning.' => 'Water them in the morning, not in the evening.',
				"</ul>\n<!-- /wp:list -->"         => "</ul>\n<!-- /wp:list -->\n\n<!-- wp:paragraph -->\n<p>In pots, check daily; in beds every two to three days.</p>\n<!-- /wp:paragraph -->",
			),
		};//end match

		sitechorus_parts_change( $sitechorus_post, $sitechorus_set, $sitechorus_admin );
		echo 'changed';
		break;

	case 'hand':
		$sitechorus_member = $sitechorus_sync->member_for( (int) ( $args[1] ?? 0 ), (string) ( $args[2] ?? 'de' ) );
		$sitechorus_target = (int) $sitechorus_member?->ref->id;
		$sitechorus_split  = ( new PostSegmenter() )->segment( get_post( $sitechorus_target ), false );
		$sitechorus_texts  = array();

		foreach ( $sitechorus_split->segments() as $sitechorus_segment ) {
			if ( str_contains( $sitechorus_segment->text, (string) ( $args[3] ?? '' ) ) ) {
				$sitechorus_texts[ $sitechorus_segment->key ] = (string) ( $args[4] ?? '' );
			}
		}

		$sitechorus_changes = $sitechorus_split->rebuild( $sitechorus_texts );
		wp_set_current_user( $sitechorus_admin );
		( new FormatWriter() )->save( Actor::user( $sitechorus_admin ), $sitechorus_target, $sitechorus_split->format, $sitechorus_changes['fields'], $sitechorus_changes['meta'] );
		echo count( $sitechorus_texts );
		break;

	case 'waiting':
		$sitechorus_edition = (string) ( $args[2] ?? 'de' );
		$sitechorus_member  = $sitechorus_sync->member_for( (int) ( $args[1] ?? 0 ), $sitechorus_edition );
		$sitechorus_target  = (int) $sitechorus_member?->ref->id;
		$sitechorus_rule    = ( new EditionRegistry() )->get( $sitechorus_edition )->update_rule;
		$sitechorus_service = new EditionService();

		$sitechorus_service->update( sitechorus_lab_person(), $sitechorus_edition, array( 'update_rule' => Edition::UPDATE_DRAFT ) );
		$sitechorus_plan = $sitechorus_sync->plan_update( sitechorus_lab_person(), $sitechorus_target, true );
		$sitechorus_sync->apply(
			sitechorus_lab_person(),
			$sitechorus_plan,
			array_fill_keys( $sitechorus_plan->translate, 'Gießen Sie morgens, nicht abends.' ),
			array(
				'use_rule' => true,
				'source'   => 'wordpress-ai',
			)
		);
		$sitechorus_service->update( sitechorus_lab_person(), $sitechorus_edition, array( 'update_rule' => $sitechorus_rule ) );
		echo null === $sitechorus_sync->pending( sitechorus_lab_person(), $sitechorus_target ) ? 'none' : 'waiting';
		break;

	case 'unchecked':
		$sitechorus_member = $sitechorus_sync->member_for( (int) ( $args[1] ?? 0 ), (string) ( $args[2] ?? 'de' ) );
		$sitechorus_sync->tracking()->forget( (int) $sitechorus_member?->ref->id );
		echo 'unchecked';
		break;

	default:
		WP_CLI::error( 'Name a step: post, translated, change, hand, waiting or unchecked.' );
}//end switch
