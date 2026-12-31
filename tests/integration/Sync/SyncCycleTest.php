<?php
/**
 * The full sync cycle on blocks, classic HTML and LiveCanvas posts.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Sync\PartState;
use SiteChorus\Tests\Support\SyncTestCase;

final class SyncCycleTest extends SyncTestCase {

	/**
	 * Cycles per format. Markdown runs with Githuber MD active, in
	 * `MarkdownSyncCycleTest`.
	 *
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public function formats(): array {
		return array(
			'blocks'     => array(
				array(
					'fixture'   => 'blocks-post.html',
					'title'     => 'Watering tomatoes',
					'new_title' => 'Watering tomatoes properly',
					'hand'      => array(
						'blocks/2/0/li' => 'Eine Gießkanne mit langem Hals',
						'blocks/4/1/p'  => 'Deine Tomaten danken es dir.',
					),
					'deleted'   => array(
						'unit' => 'blocks/5',
						'key'  => 'blocks/5/0/text',
						'text' => 'Download the watering plan',
					),
					'edits'     => array(
						'A watering can with a long spout' => 'A watering can with a very long spout',
						"\n\n<!-- wp:paragraph -->\n<p>Your tomatoes will thank you.</p>\n<!-- /wp:paragraph -->" => '',
						'Rough amounts for a sunny bed'    => 'Rough amounts for a sunny bed in July',
						"\n\n<!-- wp:list-item -->\n<li>Patience</li>\n<!-- /wp:list-item -->" => '',
						"<!-- wp:list -->\n"               => "<!-- wp:image {\"id\":4127,\"sizeSlug\":\"large\",\"linkDestination\":\"none\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"https://garden.example/wp-content/uploads/tomato-bed.jpg\" alt=\"A bed of ripe tomatoes\" class=\"wp-image-4127\"/><figcaption class=\"wp-element-caption\">The bed in late <strong>August</strong></figcaption></figure>\n<!-- /wp:image -->\n\n<!-- wp:list -->\n",
						"<!-- wp:image {\"id\":4127,\"sizeSlug\":\"large\",\"linkDestination\":\"none\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"https://garden.example/wp-content/uploads/tomato-bed.jpg\" alt=\"A bed of ripe tomatoes\" class=\"wp-image-4127\"/><figcaption class=\"wp-element-caption\">The bed in late <strong>August</strong></figcaption></figure>\n<!-- /wp:image -->\n\n<!-- wp:search" => "<!-- wp:paragraph -->\n<p>Mulch saves water.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:search",
					),
					'changed'   => array( 'Watering tomatoes properly', 'Rough amounts for a sunny bed in July' ),
					'added'     => array( 'Mulch saves water.' ),
					'moved'     => 2,
					'removed'   => array( 'Patience' ),
					'conflicts' => array(
						PartState::DECISION_CHANGED => 'A watering can with a long spout',
						PartState::DECISION_REMOVED_IN_ORIGINAL => 'Your tomatoes will thank you.',
					),
					'order'     => array( 'DE A bed of ripe tomatoes', 'DE Spread it thinly' ),
				),
			),
			'classic'    => array(
				array(
					'fixture'   => 'classic-page.html',
					'title'     => 'Our allotment',
					'new_title' => 'Our allotment in town',
					'hand'      => array(
						'html/h3'         => 'Was wir anbauen',
						'html/blockquote' => 'Gärtnern macht glücklich.',
					),
					'deleted'   => array(
						'unit' => 'html/dl',
						'key'  => 'html/dt',
						'text' => 'DE Compost',
					),
					'edits'     => array(
						'What we grow'       => 'What we grow each year',
						"<blockquote>Gardening is a slow way to be happy.</blockquote>\n" => '',
						'Everyone is welcome on Saturdays.' => 'Everyone is welcome on Saturdays and Sundays.',
						"\t<li>Tomatoes and peppers</li>\n\t<li>Beans, peas &amp; lentils</li>\n\t<li>Herbs <em>(mostly basil)</em></li>" => "\t<li>Herbs <em>(mostly basil)</em></li>\n\t<li>Tomatoes and peppers</li>\n\t<li>Beans, peas &amp; lentils</li>",
						'<p>Find directions' => "<p>Bring gloves.</p>\n<p>Find directions",
						"<tr>\n<td>Contact</td>\n<td><a href=\"mailto:plot@allotment.example\">Write to us</a></td>\n</tr>\n" => '',
					),
					'changed'   => array( 'Our allotment in town', 'We grow vegetables on a shared plot at the edge of town. Everyone is welcome on Saturdays and Sundays.' ),
					'added'     => array( 'Bring gloves.' ),
					'moved'     => 1,
					'removed'   => array( 'Contact', '<1>Write to us</1>' ),
					'conflicts' => array(
						PartState::DECISION_CHANGED => 'What we grow',
						PartState::DECISION_REMOVED_IN_ORIGINAL => 'Gardening is a slow way to be happy.',
					),
					'order'     => array( 'DE Herbs', 'DE Tomatoes and peppers' ),
				),
			),
			'livecanvas' => array(
				array(
					'fixture'   => 'livecanvas-page.html',
					'title'     => 'Gardens',
					'new_title' => 'Gardens in the city',
					'hand'      => array(
						'html/h3/1' => 'Pflanzen',
						'html/p/1'  => 'Eine Zeichnung deines Gartens.',
					),
					'deleted'   => array(
						'unit' => 'html/p/3',
						'key'  => 'html/p/3',
						'text' => 'DE Call us',
					),
					'edits'     => array(
						'<h3>Plant</h3>' => '<h3>Planting</h3>',
						"\t\t\t\t\t<h3>Plan</h3>\n\t\t\t\t\t<p>A drawing of your garden with plants that suit the light.</p>\n" => '',
						'We bring the plants and put them in the ground.' => 'We bring the plants and plant them in the ground.',
						"<li>Perennials</li>\n\t\t\t\t\t\t<li>Climbers</li>" => "<li>Climbers</li>\n\t\t\t\t\t\t<li>Perennials</li>\n\t\t\t\t\t\t<li>Bulbs</li>",
					),
					'changed'   => array( 'Gardens in the city', 'We bring the plants and plant them in the ground.' ),
					'added'     => array( 'Bulbs' ),
					'moved'     => 1,
					'removed'   => array( 'Plan' ),
					'conflicts' => array(
						PartState::DECISION_CHANGED => 'Plant',
						PartState::DECISION_REMOVED_IN_ORIGINAL => 'A drawing of your garden with plants that suit the light.',
					),
					'order'     => array( 'DE Climbers', 'DE Perennials' ),
				),
			),
		);
	}

	/**
	 * The full cycle.
	 *
	 * @dataProvider formats
	 *
	 * @param array<string,mixed> $sync_case Case.
	 */
	public function test_the_full_cycle( array $sync_case ): void {
		$this->run_cycle( $sync_case );
	}
}
