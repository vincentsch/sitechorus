<?php
/**
 * What the block editor's panel learns from the page, and how the editor's
 * inline scripts carry it.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editor;

use SiteChorus\Admin\TranslateDialog;
use SiteChorus\Content\ShowInLanguages;
use SiteChorus\Editions\EditionService;
use SiteChorus\Editor\EditorAssets;
use SiteChorus\Markets\MarketOutput;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\EditorScreensTestCase;

final class EditorAssetsTest extends EditorScreensTestCase {

	public function test_no_name_or_market_detail_reaches_the_editor_s_inline_scripts_as_markup(): void {
		// A language name may hold "&", and a market detail any text, even the end of a script.
		$detail = '</script><!--<script> Tee & <b>Kaffee</b>';
		( new EditionService() )->update(
			Actor::system(),
			'de',
			array(
				'name'   => 'Deutsch & Co',
				'market' => array(
					'country'  => 'DE',
					'currency' => 'EUR',
					'data'     => array( 'note' => $detail ),
				),
			)
		);
		$GLOBALS['post'] = get_post( $this->copy( $this->post( 'Watering tomatoes' ) ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The post the block editor edits.
		set_current_screen( 'post' );

		EditorAssets::enqueue();
		MarketOutput::enqueue_editor();
		ShowInLanguages::editor_config();

		$configs = array(
			EditorAssets::SCRIPT    => 'window.sitechorusEditorConfig = ',
			TranslateDialog::SCRIPT => 'window.sitechorusTranslateConfig = ',
			MarketOutput::SCRIPT    => 'window.sitechorusMarketBinding = ',
			generate_block_asset_handle( ShowInLanguages::BLOCK, 'editorScript' ) => 'window.sitechorusShowInConfig = ',
		);
		$decoded = array();

		foreach ( $configs as $handle => $start ) {
			$script = implode( "\n", array_filter( (array) wp_scripts()->get_data( $handle, 'before' ), 'is_string' ) );

			$this->assertStringStartsWith( $start, $script, $handle );
			$this->assertSame( 0, preg_match( '/[<>&]/', $script ), $handle . ': no "<", ">" or "&" is written as it is, so nothing in the data can end the script.' );
			$decoded[ $handle ] = json_decode( substr( $script, strlen( $start ), -1 ), true );
		}

		// The data itself is unchanged.
		$this->assertContains( 'Deutsch & Co', array_column( $decoded[ EditorAssets::SCRIPT ]['editions'], 'name' ) );
		$this->assertSame( 'Deutsch & Co', $decoded[ TranslateDialog::SCRIPT ]['editions']['de']['name'] ?? null );
		$this->assertSame( $detail, $decoded[ MarketOutput::SCRIPT ]['values']['note'] ?? null );
		$this->assertContains( 'Deutsch & Co', array_column( $decoded[ generate_block_asset_handle( ShowInLanguages::BLOCK, 'editorScript' ) ]['editions'], 'name' ) );
	}

	public function test_the_config_names_the_languages_rules_sources_and_addresses(): void {
		$post   = $this->post( 'Watering tomatoes' );
		$config = EditorAssets::config( get_post( $post ) );

		$this->assertSame( $post, $config['postId'] );
		$this->assertSame( 'post', $config['postType'] );
		$this->assertSame( 'en', $config['postEdition'] );
		$this->assertTrue( $config['canTranslate'] );
		$this->assertNull( $config['readOnly'] );
		$this->assertSame( array( 'en', 'de', 'fr' ), array_column( $config['editions'], 'id' ) );
		$this->assertSame(
			array(
				'id'        => 'fr',
				'name'      => 'French',
				'language'  => 'fr',
				'direction' => 'ltr',
				'live'      => false,
				'main'      => false,
				'rule'      => 'publish',
				'market'    => false,
			),
			$config['editions'][2]
		);
		$this->assertFalse( $config['hasMarkets'], 'No language has market details, so the panel offers neither roles nor equivalents.' );
		$this->assertSame( 'By hand', ( (array) $config['sources'] )['manual'] );
		// The way back from these screens reads "Back to the editor".
		$this->assertStringContainsString( 'page=sitechorus-compare&kind=post&id={id}&edition={edition}&from=editor', $config['urls']['compare'] );
		$this->assertStringContainsString( 'page=sitechorus-changes&kind=post&id={id}&edition={edition}&from=editor', $config['urls']['changes'] );
	}

	public function test_people_without_rights_get_the_rows_and_nothing_else(): void {
		$original = $this->post( 'Watering tomatoes' );
		$german   = $this->copy( $original );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$config = EditorAssets::config( get_post( $german ) );

		$this->assertFalse( $config['canTranslate'] );
		$this->assertSame( 'de', $config['postEdition'] );
		$this->assertSame(
			array(
				'rows' => array(
					array(
						'edition'  => 'en',
						'status'   => 'original',
						'role'     => 'original',
						'reason'   => '',
						'original' => 'German',
					),
					array(
						'edition'  => 'fr',
						'status'   => 'missing',
						'role'     => null,
						'reason'   => '',
						'original' => 'German',
					),
				),
			),
			$config['readOnly']
		);
	}
}
