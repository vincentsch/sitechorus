<?php
/**
 * Translating with UnSpar from the screens: the dialog stored under the
 * approval and reopened once by its person, the way back for each screen,
 * the purchase tab's return, the dialog's configuration and the dialog's
 * page without JavaScript.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\Screens;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Admin\SettingsSources;
use SiteChorus\Admin\TranslateDialog;
use SiteChorus\Admin\TranslatePage;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Admin\UnSparCallbackScreen;
use SiteChorus\Security\Actor;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\PendingApprovals;
use SiteChorus\Sources\UnSpar\PendingResume;
use SiteChorus\Sources\UnSpar\UnSparService;
use SiteChorus\Tests\Support\FakeUnSpar;
use SiteChorus\Tests\Support\UnSparTestCase;

final class UnSparTranslateTest extends UnSparTestCase {

	/**
	 * What the dialog had chosen.
	 *
	 * @var array<string,mixed>
	 */
	private const OPTIONS = array(
		'editions' => array( 'de' ),
		'status'   => 'draft',
		'quality'  => 'standard',
		'source'   => 'unspar',
	);

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$_GET  = array();
		$_POST = array();
		// Each test is a request of its own: nothing an earlier test submitted stays on the page.
		TranslatePage::handle();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		unset( $GLOBALS['post'], $GLOBALS['current_screen'] );

		parent::tear_down();
	}

	/**
	 * A selection of posts.
	 *
	 * @param list<int> $ids Post IDs.
	 * @return array<string,mixed>
	 */
	private static function selection( array $ids ): array {
		return array(
			'objects' => array_map(
				static fn ( int $id ): array => array(
					'kind' => 'post',
					'id'   => $id,
				),
				$ids
			),
		);
	}

	/**
	 * Connect from a screen, approve in UnSpar and come back.
	 *
	 * @param array<string,mixed> $back Where to come back to.
	 * @return array{state:string,back:string|null}
	 */
	private function connect_from( array $back ): array {
		$url   = ( new UnSparService() )->connect( Actor::current(), $back )['authorization_url'];
		$state = FakeUnSpar::query( $url )['state'];

		$this->come_back( $this->unspar->approve( $url ) );

		return array(
			'state' => $state,
			'back'  => UnSparCallbackScreen::back_url(),
		);
	}

	public function test_a_stored_dialog_is_taken_once_only_by_its_person_within_ten_minutes(): void {
		$resume = new PendingResume();
		$state  = PendingApprovals::new_state();
		$other  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$back   = array(
			'screen'    => 'overview',
			'selection' => self::selection( array( 41 ) ),
			'options'   => self::OPTIONS,
			'post_id'   => null,
			'filter'    => array(),
		);

		$this->assertFalse( $resume->store( 'short', $this->admin, $back ), 'A state of another shape is refused.' );
		$this->assertFalse( $resume->store( $state, 0, $back ), 'Nobody is refused.' );
		$this->assertFalse( $resume->store( $state, $this->admin, array( 'screen' => 'overview' ) ), 'Without a selection there is no dialog to reopen.' );
		$this->assertTrue( $resume->store( $state, $this->admin, $back ) );

		$timeout = (int) get_option( '_transient_timeout_' . PendingResume::PREFIX . $state );
		$this->assertEqualsWithDelta( time() + 10 * MINUTE_IN_SECONDS, $timeout, 5, 'It is kept for ten minutes.' );

		$this->assertNull( $resume->take( $state, $other ), 'Another person gets nothing.' );
		$this->assertNotFalse( get_transient( PendingResume::PREFIX . $state ), 'And it stays for its person.' );

		$taken = $resume->take( $state, $this->admin );
		$this->assertSame(
			array(
				'screen'    => 'overview',
				'selection' => self::selection( array( 41 ) ),
				'options'   => self::OPTIONS,
				'post_id'   => null,
				'filter'    => array(),
				'cancelled' => false,
			),
			$taken
		);
		$this->assertNull( $resume->take( $state, $this->admin ), 'It is taken once.' );

		// Older than ten minutes: nothing, and it is gone.
		$old = PendingApprovals::new_state();
		$resume->store( $old, $this->admin, $back );
		$stored               = get_transient( PendingResume::PREFIX . $old );
		$stored['created_at'] = time() - 11 * MINUTE_IN_SECONDS;
		set_transient( PendingResume::PREFIX . $old, $stored, 60 );
		$this->assertNull( $resume->take( $old, $this->admin ) );
		$this->assertFalse( get_transient( PendingResume::PREFIX . $old ) );
	}

	public function test_a_cancel_in_unspar_goes_straight_back_and_the_dialog_reopens_with_the_sentence(): void {
		$post      = self::factory()->post->create( array( 'post_title' => 'Tomaten richtig gießen' ) );
		$selection = self::selection( array( $post ) );

		// From the Translate dialog on the Overview: back at once, with the dialog kept as cancelled.
		$url   = $this->start(
			array(
				'screen'    => 'overview',
				'selection' => $selection,
				'options'   => self::OPTIONS,
			)
		);
		$state = FakeUnSpar::query( $url )['state'];
		$this->give_back( $this->unspar->deny( $url ) );
		$redirect = UnSparCallbackScreen::handle();

		$this->assertSame( Screens::url( Screens::OVERVIEW, array( 'resume' => $state ) ), $redirect, 'No holding page: straight back to where the person was.' );
		$this->assertNull( UnSparCallbackScreen::back_url() );
		$this->assertNull( $this->stored(), 'Nothing was connected.' );

		$_GET   = array(
			'page'   => Screens::OVERVIEW,
			'resume' => $state,
		);
		$config = TranslateDialog::config();
		$_GET   = array();
		$this->assertTrue( $config['resume']['cancelled'], 'The dialog reopens and says that nothing was connected.' );
		$this->assertSame( $selection, $config['resume']['selection'] );

		// From the editor: back to the post with sitechorus_resume.
		$url   = $this->start(
			array(
				'screen'    => 'editor',
				'selection' => $selection,
				'options'   => self::OPTIONS,
				'post_id'   => $post,
			)
		);
		$state = FakeUnSpar::query( $url )['state'];
		$this->give_back( $this->unspar->deny( $url ) );
		$this->assertSame( add_query_arg( 'sitechorus_resume', $state, (string) get_edit_post_link( $post, 'url' ) ), UnSparCallbackScreen::handle() );

		// From Translation sources: the tab with the sentence as its notice.
		$this->give_back( $this->unspar->deny( $this->start() ) );
		$this->assertSame(
			SettingsScreen::url(
				array(
					'tab'    => SettingsSources::TAB,
					'notice' => 'unspar_cancelled',
				)
			),
			UnSparCallbackScreen::handle()
		);
	}

	/**
	 * Put UnSpar's answer into the callback's address.
	 *
	 * @param array<string,string> $params `code`, `state`, `iss`, `error`.
	 */
	private function give_back( array $params ): void {
		unset( $_GET['code'], $_GET['state'], $_GET['iss'], $_GET['error'] );

		foreach ( $params as $name => $value ) {
			$_GET[ $name ] = $value;
		}
	}

	public function test_the_callback_returns_to_each_screen_with_the_dialog_to_reopen(): void {
		$post      = self::factory()->post->create( array( 'post_title' => 'Tomaten richtig gießen' ) );
		$selection = self::selection( array( $post ) );

		$overview = $this->connect_from(
			array(
				'screen'    => 'overview',
				'selection' => $selection,
				'options'   => self::OPTIONS,
			)
		);
		$this->assertSame( Screens::url( Screens::OVERVIEW, array( 'resume' => $overview['state'] ) ), $overview['back'] );
		$stored = get_transient( PendingResume::PREFIX . $overview['state'] );
		$this->assertSame( $this->admin, $stored['user_id'] );
		$this->assertSame( $selection, $stored['selection'] );
		$this->assertSame( self::OPTIONS, $stored['options'] );

		$translations = $this->connect_from(
			array(
				'screen'    => 'translations',
				'selection' => array(
					'filter' => array(
						'edition' => 'de',
						'status'  => 'missing',
					),
				),
				'options'   => self::OPTIONS,
				'filter'    => array(
					'edition' => 'de',
					'status'  => 'missing',
				),
			)
		);
		$this->assertSame( admin_url( 'admin.php?page=sitechorus-translations&edition=de&status=missing&resume=' . $translations['state'] ), $translations['back'] );

		$strings = $this->connect_from(
			array(
				'screen'    => 'strings',
				'selection' => array( 'strings' => array( 'ids' => array( 412 ) ) ),
				'options'   => self::OPTIONS,
			)
		);
		$this->assertSame( Screens::url( Screens::STRINGS, array( 'resume' => $strings['state'] ) ), $strings['back'] );

		$editor = $this->connect_from(
			array(
				'screen'    => 'editor',
				'selection' => $selection,
				'options'   => self::OPTIONS,
				'post_id'   => $post,
			)
		);
		$this->assertSame( add_query_arg( 'sitechorus_resume', $editor['state'], (string) get_edit_post_link( $post, 'url' ) ), $editor['back'] );

		$page = $this->connect_from(
			array(
				'screen'    => 'translate',
				'selection' => $selection,
				'options'   => self::OPTIONS,
				'filter'    => array(
					'objects'  => 'post:' . $post,
					'editions' => 'de',
					'from'     => 'overview',
				),
			)
		);
		$this->assertSame( admin_url( 'admin.php?page=sitechorus-translations&view=translate&objects=post%3A' . $post . '&editions=de&from=overview&resume=' . $page['state'] ), $page['back'] );

		// Built from the selection when the page's arguments are not there.
		$rebuilt = $this->connect_from(
			array(
				'screen'    => 'translate',
				'selection' => $selection,
				'options'   => self::OPTIONS,
			)
		);
		$this->assertSame( admin_url( 'admin.php?page=sitechorus-translations&view=translate&objects=post%3A' . $post . '&editions=de&resume=' . $rebuilt['state'] ), $rebuilt['back'] );

		// Settings keeps its notice and stores no dialog.
		$settings = $this->connect_from( array( 'screen' => 'settings' ) );
		$this->assertStringContainsString( 'notice=unspar_connected', (string) $settings['back'] );
		$this->assertStringNotContainsString( 'resume', (string) $settings['back'] );
		$this->assertFalse( get_transient( PendingResume::PREFIX . $settings['state'] ) );

		// Without a selection there is nothing to reopen.
		$plain = $this->connect_from( array( 'screen' => 'overview' ) );
		$this->assertSame( Screens::url( Screens::OVERVIEW ), $plain['back'] );
	}

	public function test_the_callback_page_refreshes_to_the_screen_with_resume(): void {
		$post  = self::factory()->post->create();
		$url   = ( new UnSparService() )->connect(
			Actor::current(),
			array(
				'screen'    => 'overview',
				'selection' => self::selection( array( $post ) ),
				'options'   => self::OPTIONS,
			)
		)['authorization_url'];
		$state = FakeUnSpar::query( $url )['state'];

		$_GET = $this->unspar->approve( $url ) + array( 'page' => 'sitechorus-unspar-callback' );
		remove_all_actions( 'admin_head' );
		UnSparCallbackScreen::on_load();
		ob_start();
		do_action( 'admin_head' );
		$head = (string) ob_get_clean();
		ob_start();
		UnSparCallbackScreen::render();
		$html = (string) ob_get_clean();

		$back = Screens::url( Screens::OVERVIEW, array( 'resume' => $state ) );
		$this->assertStringContainsString( '<meta http-equiv="refresh" content="1;url=' . esc_attr( $back ) . '" />', $head );
		$this->assertStringContainsString( 'Connected to UnSpar (Birkenhof). 25 credits. Taking you back…', $html );
		$this->assertNotFalse( get_transient( PendingResume::PREFIX . $state ), 'Rendering does not store it a second time or use it.' );
	}

	public function test_the_purchase_tab_says_the_credits_and_is_never_an_approval(): void {
		$this->connect_by_oauth();
		$tokens = count( $this->unspar->requests_to( '#^/mcp/oauth/token$#' ) );
		$this->unspar->set_balance( 0 );
		delete_transient( UnSparService::BALANCE_TRANSIENT );

		// Opened by hand, with no credits, no dialog waiting and no UnSpar run: nothing waits.
		$_GET = array(
			'page'     => 'sitechorus-unspar-callback',
			'purchase' => '1',
		);
		$this->assertNull( UnSparCallbackScreen::handle() );
		ob_start();
		UnSparCallbackScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Nothing is waiting here.', $html );
		$this->assertStringContainsString( 'href="' . esc_url( SettingsScreen::url( array( 'tab' => SettingsSources::TAB ) ) ) . '"', $html );
		$this->assertStringNotContainsString( 'credits are on your team', $html );
		$this->assertStringNotContainsString( 'UnSpar credit', $html );

		// A purchase no dialog waits for (from "Needs attention", the page without
		// JavaScript, or after the dialog stopped checking): the credits, without the other tab.
		$this->unspar->set_balance( 30 );
		delete_transient( UnSparService::BALANCE_TRANSIENT );
		$this->assertNull( UnSparCallbackScreen::handle() );
		ob_start();
		UnSparCallbackScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Birkenhof has 30 UnSpar credits.', $html );
		$this->assertStringNotContainsString( 'Nothing is waiting here.', $html );
		$this->assertStringNotContainsString( 'other tab', $html );
		$this->assertFalse( UnSparService::purchase_waits( $this->admin ) );

		// The Translate dialog waits for the purchase (it reads the balance meanwhile).
		$this->data( $this->api( 'GET', '/sources/unspar/balance' ) );
		$this->assertTrue( UnSparService::purchase_waits( $this->admin ) );
		delete_transient( UnSparService::BALANCE_TRANSIENT );

		$_GET = array(
			'page'     => 'sitechorus-unspar-callback',
			'purchase' => '1',
			// Whatever else the address holds, this is no OAuth answer.
			'code'     => 'abc',
			'state'    => str_repeat( 'a', 43 ),
		);
		$this->assertNull( UnSparCallbackScreen::handle() );
		$this->assertNull( UnSparCallbackScreen::outcome() );
		$this->assertNull( UnSparCallbackScreen::back_url() );
		ob_start();
		UnSparCallbackScreen::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Birkenhof has 30 UnSpar credits. Your translation continues in the other tab.', $html );
		$this->assertStringContainsString( 'href="' . esc_url( Screens::url( Screens::JOBS ) ) . '"', $html );
		$this->assertStringContainsString( 'href="' . esc_url( Screens::url( Screens::TRANSLATIONS ) ) . '"', $html );
		$this->assertStringNotContainsString( 'expired', $html );
		$this->assertCount( $tokens, $this->unspar->requests_to( '#^/mcp/oauth/token$#' ), 'No code is exchanged.' );

		// When UnSpar does not answer, the stored facts say it.
		delete_transient( UnSparService::BALANCE_TRANSIENT );
		$this->unspar->fail( '#/whoami$#', 'timeout', 5 );
		UnSparCallbackScreen::handle();
		ob_start();
		UnSparCallbackScreen::render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/Birkenhof has [0-9,]+ UnSpar credits?\. Your translation continues in the other tab\./', $html );
	}

	public function test_the_dialog_configuration_reopens_a_stored_dialog_once_for_its_person(): void {
		$post   = self::factory()->post->create();
		$state  = PendingApprovals::new_state();
		$resume = new PendingResume();
		$resume->store(
			$state,
			$this->admin,
			array(
				'screen'    => 'overview',
				'selection' => self::selection( array( $post ) ),
				'options'   => self::OPTIONS + array( 'title' => 'Tomaten' ),
			)
		);

		$_GET = array(
			'page'   => Screens::OVERVIEW,
			'resume' => $state,
		);

		$config = TranslateDialog::config();
		$this->assertSame( 'overview', $config['screen'] );
		$this->assertSame(
			array(
				'selection' => self::selection( array( $post ) ),
				'editions'  => array( 'de' ),
				'options'   => self::OPTIONS + array( 'title' => 'Tomaten' ),
				'cancelled' => false,
				'counts'    => array(
					'posts'      => 1,
					'terms'      => 0,
					'post_types' => array( 'post' => 1 ),
					'taxonomies' => array(),
				),
			),
			$config['resume']
		);
		$this->assertNull( TranslateDialog::config()['resume'], 'It reopens once.' );

		// The reopened dialog names the types of what was selected before its estimate answers.
		$page     = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$category = self::factory()->category->create();
		$state    = PendingApprovals::new_state();
		$resume->store(
			$state,
			$this->admin,
			array(
				'screen'    => 'overview',
				'selection' => array(
					'objects' => array(
						array(
							'kind' => 'post',
							'id'   => $post,
						),
						array(
							'kind' => 'post',
							'id'   => $page,
						),
						array(
							'kind' => 'term',
							'id'   => $category,
						),
					),
				),
				'options'   => self::OPTIONS,
			)
		);
		$_GET['resume'] = $state;
		$this->assertSame(
			array(
				'posts'      => 2,
				'terms'      => 1,
				'post_types' => array(
					'post' => 1,
					'page' => 1,
				),
				'taxonomies' => array( 'category' => 1 ),
			),
			TranslateDialog::config()['resume']['counts'] ?? null
		);

		// A selection by filter, or one with an object that is gone, has no counts.
		foreach ( array( array( 'filter' => array( 'status' => 'missing' ) ), self::selection( array( $post, 999999 ) ) ) as $selection ) {
			$state = PendingApprovals::new_state();
			$resume->store(
				$state,
				$this->admin,
				array(
					'screen'    => 'overview',
					'selection' => $selection,
					'options'   => self::OPTIONS,
				)
			);
			$_GET['resume'] = $state;
			$config         = TranslateDialog::config();
			$this->assertNotNull( $config['resume'] );
			$this->assertNull( $config['resume']['counts'] );
		}

		// Another person's state opens nothing and stays for its person.
		$state = PendingApprovals::new_state();
		$resume->store(
			$state,
			$this->admin,
			array(
				'screen'    => 'overview',
				'selection' => self::selection( array( $post ) ),
				'options'   => self::OPTIONS,
			)
		);
		$_GET['resume'] = $state;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNull( TranslateDialog::config()['resume'] );
		wp_set_current_user( $this->admin );

		// The editor reads `sitechorus_resume`, and names the post.
		$_GET = array( 'sitechorus_resume' => $state );
		set_current_screen( 'post' );
		$GLOBALS['post'] = get_post( $post ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The editor's post, as WordPress sets it.
		$config          = TranslateDialog::config();
		$this->assertSame( 'editor', $config['screen'] );
		$this->assertSame( $post, $config['postId'] );
		$this->assertSame( array( 'de' ), $config['resume']['editions'] ?? null );

		// Translations names its filter.
		unset( $GLOBALS['post'], $GLOBALS['current_screen'] );
		$_GET   = array(
			'page'    => Screens::TRANSLATIONS,
			'edition' => 'de',
			'status'  => 'missing',
		);
		$config = TranslateDialog::config();
		$this->assertSame( 'translations', $config['screen'] );
		$this->assertEquals(
			(object) array(
				'edition' => 'de',
				'status'  => 'missing',
			),
			$config['filter']
		);
		$this->assertNull( $config['resume'] );

		// The dialog's page reads its own.
		$state = PendingApprovals::new_state();
		$resume->store(
			$state,
			$this->admin,
			array(
				'screen'    => 'translate',
				'selection' => self::selection( array( $post ) ),
				'options'   => self::OPTIONS,
			)
		);
		$_GET = array(
			'page'   => Screens::TRANSLATIONS,
			'view'   => 'translate',
			'resume' => $state,
		);
		$this->assertNull( TranslateDialog::config()['resume'] );
		$this->assertNotFalse( get_transient( PendingResume::PREFIX . $state ) );
	}

	/**
	 * The dialog's page.
	 *
	 * @param array<string,string> $query Query.
	 * @return string HTML.
	 */
	private function page( array $query ): string {
		$_GET = $query + array(
			'page' => Screens::TRANSLATIONS,
			'view' => 'translate',
		);
		ob_start();

		try {
			TranslationsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Submit the dialog's page as it was printed, with changes.
	 *
	 * @param string               $html    The page.
	 * @param array<string,string> $changes Fields to change or add.
	 * @return string|null Redirect.
	 */
	private function submit( string $html, array $changes ): ?string {
		preg_match_all( '/<input type="hidden"[^>]* name="([^"]+)" value="([^"]*)"/', $html, $hidden, PREG_SET_ORDER );
		$fields = array();

		foreach ( $hidden as $field ) {
			$fields[ $field[1] ] = html_entity_decode( $field[2], ENT_QUOTES );
		}

		$_POST    = $changes + $fields + array( TranslatePage::NONCE_FIELD => wp_create_nonce( TranslatePage::NONCE_ACTION ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		return TranslatePage::handle();
	}

	public function test_the_page_without_javascript_connects_and_comes_back_with_the_same_choices(): void {
		$post = self::factory()->post->create( array( 'post_title' => 'Tomaten richtig gießen' ) );
		$args = array(
			'objects'  => 'post:' . $post,
			'editions' => 'de',
			'from'     => 'overview',
		);

		$html = $this->page( $args );
		$this->assertStringContainsString( 'data-sitechorus-source="unspar"', $html );
		$this->assertMatchesRegularExpression( '#<div class="sc-choice sc-choice--off" data-sitechorus-source="unspar"><input type="radio" id="sitechorus-source-unspar" name="source" value="unspar" disabled="disabled"#', $html );
		$this->assertStringContainsString( 'Paid service by UnSpar, free to start. A review pass with Standard.', $html );
		$this->assertStringContainsString( '<button type="submit" name="unspar_connect" value="1" class="button">Connect UnSpar</button>', $html );

		// A person who may translate but not manage is told whom to ask.
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$asked = $this->page( $args );
		$this->assertStringContainsString( 'Ask someone who manages SiteChorus to connect UnSpar.', $asked );
		$this->assertStringNotContainsString( 'name="unspar_connect"', $asked );
		wp_set_current_user( $this->admin );

		// "Connect UnSpar" goes to UnSpar with this page as the way back.
		$redirect = $this->submit(
			$html,
			array(
				'source'         => 'manual',
				'publish'        => 'draft',
				'unspar_connect' => '1',
			)
		);
		$this->assertIsString( $redirect );
		$this->assertStringStartsWith( 'https://app.unspar.com/mcp/oauth/authorize?', $redirect );
		$this->assertContains( 'app.unspar.com', apply_filters( 'allowed_redirect_hosts', array() ) );
		$state   = FakeUnSpar::query( $redirect )['state'];
		$pending = get_transient( PendingApprovals::PREFIX . $state );
		$this->assertSame( 'translate', $pending['return']['screen'] );
		$this->assertSame( array( 'de' ), $pending['return']['options']['editions'] );
		$this->assertSame( 'draft', $pending['return']['options']['status'] );
		$this->assertSame( 'unspar', $pending['return']['options']['source'] );

		$_POST = array();
		$this->come_back( $this->unspar->approve( $redirect ) );
		$back = (string) UnSparCallbackScreen::back_url();
		$this->assertStringContainsString( 'view=translate', $back );
		$this->assertStringContainsString( 'resume=' . $state, $back );

		// Back on the page: UnSpar is chosen, with the publish choice from before.
		wp_parse_str( (string) wp_parse_url( $back, PHP_URL_QUERY ), $query );
		$_POST = array();
		TranslatePage::handle();
		$html = $this->page( array_map( 'strval', $query ) );
		$this->assertMatchesRegularExpression( '#<label class="sc-choice" for="sitechorus-source-unspar" data-sitechorus-source="unspar"><input type="radio" id="sitechorus-source-unspar" name="source" value="unspar" checked=\'checked\' />#', $html );
		$this->assertStringContainsString( 'Connected to UnSpar (Birkenhof) · 25 credits', $html );
		$this->assertMatchesRegularExpression( '#name="publish" value="draft" checked=\'checked\'#', $html );
		$this->assertMatchesRegularExpression( '#name="quality" value="economy" checked=\'checked\'#', $html );
		$this->assertStringContainsString( 'Only the texts of these items go to UnSpar, with your glossary and translation notes, already for the estimate. Nothing is charged until you click Translate.', $html );
		$this->assertFalse( get_transient( PendingResume::PREFIX . $state ), 'The page took it.' );
	}

	public function test_the_page_without_javascript_warns_where_the_one_click_connection_cannot_work_and_links_to_the_key_field(): void {
		$post = self::factory()->post->create( array( 'post_title' => 'Tomaten richtig gießen' ) );
		$args = array(
			'objects'  => 'post:' . $post,
			'editions' => 'de',
		);
		// The way to the key field on Translation sources, in the admin's own address.
		$key = static fn (): string => '<div class="sc-row"><a class="button" href="' . esc_url( Screens::url( Screens::SETTINGS, array( 'tab' => 'sources' ) ) ) . '">Paste a team API key</a></div></div>';

		// The site and its admin on different hosts: refused before UnSpar, as the dialog shows it with JavaScript.
		update_option( 'siteurl', 'https://admin.example.org' );
		$this->assertNull( $this->submit( $this->page( $args ), array( 'unspar_connect' => '1' ) ) );
		$html = $this->page( $args );
		$this->assertStringContainsString( '<div class="sc-callout sc-callout--warn"><p>The one-click connection needs the site and its admin on one address. This site is at example.org, but its admin is at admin.example.org. Paste a team API key instead.</p>' . $key(), $html, 'Its own sentence, no API next step, and the way to the key field.' );
		$this->assertStringNotContainsString( 'sc-callout--bad', $html, 'A connection that cannot work here is no failure.' );
		$this->assertSame( array(), $this->unspar->requests );

		// A site without HTTPS reads as plainly.
		$this->use_http();
		$this->assertNull( $this->submit( $this->page( $args ), array( 'unspar_connect' => '1' ) ) );
		$html = $this->page( $args );
		$this->assertStringContainsString( '<div class="sc-callout sc-callout--warn"><p>The one-click connection needs HTTPS. Paste a team API key instead.</p>' . $key(), $html );
		$this->assertStringNotContainsString( 'sc-callout--bad', $html );
		$this->assertSame( array(), $this->unspar->requests );
	}

	public function test_the_page_leaves_out_a_language_unspar_does_not_translate_and_greys_it_for_only_such_languages(): void {
		$this->connect_by_oauth();
		$this->add_edition( 'fi', 'Finnish' );
		$post = self::factory()->post->create();

		// With German too, UnSpar translates into German and names Finnish as left out.
		$html = $this->page(
			array(
				'objects'  => 'post:' . $post,
				'editions' => 'de,fi',
				'source'   => 'unspar',
			)
		);
		$this->assertStringContainsString( 'UnSpar does not translate into Finnish yet, so Finnish is left out of this run.', $html );
		$this->assertMatchesRegularExpression( '#<label class="sc-choice" for="sitechorus-source-unspar" data-sitechorus-source="unspar">#', $html );
		$this->assertStringContainsString( '&quot;editions&quot;:[&quot;de&quot;]', $html, 'The estimate covers German only.' );
		$this->assertStringContainsString( 'into German.</strong>', $html );
		$this->assertStringNotContainsString( 'German and Finnish are live', $html );

		// Finnish alone: greyed with the languages it does translate into.
		$html = $this->page(
			array(
				'objects'  => 'post:' . $post,
				'editions' => 'fi',
				'source'   => 'unspar',
			)
		);

		$this->assertStringContainsString( esc_html( \SiteChorus\Sources\UnSpar\UnSparSource::unsupported_sentence( array( 'Finnish' ) ) ), $html );
		$this->assertStringContainsString( 'UnSpar does not translate into Finnish yet. It translates into English, German, Spanish, French, Italian, Dutch, Portuguese', $html );
		$this->assertMatchesRegularExpression( '#<div class="sc-choice sc-choice--off" data-sitechorus-source="unspar">#', $html );
		$this->assertStringNotContainsString( 'name="unspar_connect"', $html );
		$this->assertStringNotContainsString( 'name="quality"', $html );
	}

	public function test_the_page_shows_the_unspar_estimate_and_its_quality_is_part_of_the_choice(): void {
		$this->connect_by_oauth();
		$post = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Water the beds in the morning.</p><!-- /wp:paragraph -->',
			)
		);
		$args = array(
			'objects'  => 'post:' . $post,
			'editions' => 'de',
			'source'   => 'unspar',
		);

		$html = $this->page( $args );
		$this->assertMatchesRegularExpression( '#<p data-sitechorus-estimate>[0-9,]+ words?\..*<strong>[0-9,]+ credits?</strong> of your 25\. Economy quality \(one pass\)\.</p>#u', $html );
		$this->assertStringContainsString( 'name="estimate_quality" value="economy"', $html );

		// Another quality on screen than the estimate's: the start refuses.
		$this->assertNull(
			$this->submit(
				$html,
				array(
					'source'  => 'unspar',
					'publish' => 'publish',
					'quality' => 'standard',
					'start'   => '1',
				)
			)
		);
		$html = $this->page( $args );
		$this->assertStringContainsString( 'The choice changed since the estimate on screen. Check the new estimate, then click the button again.', $html );
		$this->assertStringContainsString( 'Standard adds a review pass.', $html );
		$this->assertStringContainsString( 'name="estimate_quality" value="standard"', $html );
	}

	public function test_the_page_offers_to_buy_credits_in_a_new_tab_and_check_again(): void {
		$this->connect_by_oauth();
		$this->unspar->set_balance( 0, 0 );
		delete_transient( UnSparService::BALANCE_TRANSIENT );
		$post = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>' . str_repeat( 'Water the beds in the morning. ', 40 ) . '</p><!-- /wp:paragraph -->',
			)
		);
		$args = array(
			'objects'  => 'post:' . $post,
			'editions' => 'de',
			'source'   => 'unspar',
		);

		$html = $this->page( $args );
		// The estimate says what the run needs; below it only the way to buy credits stays, so it is said once.
		$this->assertMatchesRegularExpression( '#<p data-sitechorus-estimate>[0-9,]+ words?\. This run needs <strong>[0-9,]+ credits?</strong>\. You have none\. Economy quality \(one pass\)\.</p>#', $html );
		$this->assertStringNotContainsString( 'of your 0', $html );
		$this->assertStringNotContainsString( 'more credit', $html );
		$this->assertStringContainsString( '<div class="sc-row" data-sitechorus-credits><a class="button"', $html );
		$this->assertMatchesRegularExpression( '#<a class="button" href="https://app\.unspar\.com/[^"]*" target="_blank" rel="noopener">Buy credits<span class="screen-reader-text"> \(opens in a new tab\)</span></a>#', $html );
		$this->assertStringContainsString( '<button type="submit" name="check_balance" value="1" class="button">Check again</button>', $html );
		$this->assertMatchesRegularExpression( '#<button type="submit" name="start" value="1" class="button button-primary" disabled=\'disabled\'>#', $html );

		// The purchase arrived: "Check again" reads the balance and shows a new estimate.
		$this->unspar->set_balance( 25 );
		delete_transient( UnSparService::BALANCE_TRANSIENT );
		$this->assertNull(
			$this->submit(
				$html,
				array(
					'source'        => 'unspar',
					'publish'       => 'publish',
					'quality'       => 'economy',
					'check_balance' => '1',
				)
			)
		);
		$html = $this->page( $args );
		$this->assertStringContainsString( '<div class="sc-callout sc-callout--ok"><p>25 credits are on your team.</p></div>', $html );
		$this->assertStringNotContainsString( 'data-sitechorus-credits', $html );
		$this->assertMatchesRegularExpression( '#<button type="submit" name="start" value="1" class="button button-primary">Translate 1 post</button>#', $html );
	}

	public function test_the_page_starts_the_free_part_first(): void {
		$this->connect_by_oauth();
		$this->unspar->set_balance( 0, 40 );
		delete_transient( UnSparService::BALANCE_TRANSIENT );
		$long  = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_date'    => '2026-01-01 10:00:00',
				'post_content' => '<!-- wp:paragraph --><p>' . str_repeat( 'Water the beds in the morning. ', 60 ) . '</p><!-- /wp:paragraph -->',
			)
		);
		$short = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_date'    => '2026-06-01 10:00:00',
				'post_content' => '<!-- wp:paragraph --><p>Water the beds.</p><!-- /wp:paragraph -->',
			)
		);
		$args  = array(
			'objects'  => 'post:' . $long . ',post:' . $short,
			'editions' => 'de',
			'source'   => 'unspar',
		);

		$html = $this->page( $args );
		$this->assertMatchesRegularExpression( '#<p data-sitechorus-estimate>[0-9,]+ words\. Your free start covers the newest post \([0-9,]+ words?\)\. The other post needs [0-9,]+ credits?\. Economy quality \(one pass\)\.</p>#', $html );
		// Cancel and the other buttons on the left, the two actions together on the right.
		$this->assertStringContainsString( '<div class="sc-dialog-foot sc-dialog-foot--split">', $html );
		$this->assertMatchesRegularExpression( '#<span class="sc-dialog-actions"><a class="button" href="https://app\.unspar\.com/[^"]*" target="_blank" rel="noopener">Buy [0-9,]+ credits? and translate both<span class="screen-reader-text"> \(opens in a new tab\)</span></a><button type="submit" name="start_free" value="1" class="button button-primary">Translate 1 post for free</button></span></div>#', $html );
		$this->assertStringContainsString( 'name="free_objects" value="post:' . $short . '"', $html );
		$this->assertStringNotContainsString( 'name="start" value="1"', $html );

		$redirect = $this->submit(
			$html,
			array(
				'source'     => 'unspar',
				'publish'    => 'publish',
				'quality'    => 'economy',
				'start_free' => '1',
			)
		);
		$this->assertIsString( $redirect );
		$this->assertStringContainsString( 'page=sitechorus-jobs', $redirect );
		$this->assertStringContainsString( 'notice=started', $redirect );
	}
}
