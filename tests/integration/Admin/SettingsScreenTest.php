<?php
/**
 * SiteChorus → Settings.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use DOMDocument;
use DOMElement;
use DOMXPath;
use SiteChorus\Admin\ExportDownload;
use SiteChorus\Admin\ProfileConnections;
use SiteChorus\Admin\SettingsForm;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Auth\Clients;
use SiteChorus\Auth\TokenIssuer;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Routing\Bases;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\SourceChecks;
use SiteChorus\Sources\WordPressAiSource;
use SiteChorus\Tests\Support\FakeAiClient;
use SiteChorus\Tests\Support\OAuthTestCase;
use SiteChorus\Tests\Support\WooCommerceProducts;
use SiteChorus\Tests\Support\WpmlFixtures;
use WPDieException;

final class SettingsScreenTest extends OAuthTestCase {

	use WooCommerceProducts;
	use WpmlFixtures;

	private int $admin;

	private FakeAiClient $ai;

	/**
	 * The filter that puts the fake AI client behind WordPress AI.
	 *
	 * @var \Closure
	 */
	private \Closure $install;

	public function set_up(): void {
		parent::set_up();

		$this->ai      = new FakeAiClient();
		$ai            = $this->ai;
		$this->install = static function ( array $sources ) use ( $ai ): array {
			$sources[ WordPressAiSource::ID ] = new WordPressAiSource( $ai );

			return $sources;
		};
		add_filter( 'sitechorus_sources', $this->install );
		delete_option( SourceChecks::OPTION );

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		SettingsScreen::handle();
	}

	public function tear_down(): void {
		self::unregister_woocommerce_products();
		remove_filter( 'sitechorus_sources', $this->install );
		Capabilities::apply( Capabilities::rights( null ) );
		SettingsForm::reset();
		Bases::forget();
		$this->forget_wpml_rules();

		parent::tear_down();
	}

	/**
	 * Render the screen.
	 *
	 * @param array<string,string> $query Query.
	 * @return string
	 */
	private function render( array $query = array() ): string {
		$_GET = $query + array( 'page' => SettingsScreen::PAGE );
		ob_start();

		try {
			SettingsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Submit a tab's form.
	 *
	 * @param string              $tab      Tab.
	 * @param array<string,mixed> $fields   Fields.
	 * @param bool                $complete Whether the form arrived whole (its last field, `settings_complete`, came with it).
	 * @param string              $on       Tab in the address, when it is not the form's.
	 * @return string|null Redirect.
	 */
	private function submit( string $tab, array $fields, bool $complete = true, string $on = '' ): ?string {
		$_GET     = array(
			'page' => SettingsScreen::PAGE,
			'tab'  => '' === $on ? $tab : $on,
		);
		$_POST    = $fields + array( SettingsForm::nonce_field( $tab ) => wp_create_nonce( SettingsForm::nonce_action( $tab ) ) ) + ( $complete ? array( 'settings_complete' => '1' ) : array() );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.

		try {
			return SettingsScreen::handle();
		} finally {
			$_POST    = array();
			$_REQUEST = array();
		}
	}

	/**
	 * The fields a browser sends when the tab's form is submitted as it is
	 * shown: text fields, checked boxes and radios, selected options and
	 * hidden fields, without the nonce and the buttons.
	 *
	 * @param string $tab Tab.
	 * @return array<string,mixed>
	 */
	private function tab_form( string $tab ): array {
		$html = $this->render( array( 'tab' => $tab ) );
		$dom  = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();

		$form  = ( new DOMXPath( $dom ) )->query( '//form[contains(@class, "sc-settings-form")]' )->item( 0 );
		$pairs = array();

		$this->assertInstanceOf( DOMElement::class, $form, "{$tab} has its form." );

		foreach ( ( new DOMXPath( $dom ) )->query( './/input|.//select', $form ) as $field ) {
			$name = $field->getAttribute( 'name' );

			if ( '' === $name || str_contains( $name, 'ROWINDEX' ) || str_ends_with( $name, '_nonce' ) || '_wp_http_referer' === $name ) {
				continue;
			}

			if ( 'select' === $field->nodeName ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM's own property.
				$value = '';

				foreach ( $field->getElementsByTagName( 'option' ) as $index => $option ) {
					if ( 0 === $index || $option->hasAttribute( 'selected' ) ) {
						$value = $option->getAttribute( 'value' );
					}
				}

				$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $value );
				continue;
			}

			$type = $field->getAttribute( 'type' );

			if ( in_array( $type, array( 'checkbox', 'radio' ), true ) && ! $field->hasAttribute( 'checked' ) ) {
				continue;
			}

			$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $field->getAttribute( 'value' ) );
		}//end foreach

		parse_str( implode( '&', $pairs ), $fields );

		return $fields;
	}

	/**
	 * Submit the connected tools section's forms, as on the profile.
	 *
	 * @param array<string,mixed> $fields Fields.
	 * @return string|null Redirect.
	 */
	private function submit_own_tools( array $fields ): ?string {
		$_GET     = array(
			'page' => SettingsScreen::PAGE,
			'tab'  => 'tools',
		);
		$_POST    = $fields + array( 'sitechorus_connections_nonce' => wp_create_nonce( 'sitechorus_connections' ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.

		try {
			return SettingsScreen::handle();
		} finally {
			$_POST    = array();
			$_REQUEST = array();
		}
	}

	/**
	 * The redirect after a saved card.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	private function saved( string $tab ): string {
		return SettingsScreen::url(
			array(
				'tab'    => $tab,
				'notice' => 'saved',
			)
		);
	}

	/**
	 * Readable text of HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	/**
	 * Stored settings.
	 */
	private function stored(): Settings {
		return ( new SettingsStore() )->get();
	}

	/**
	 * Assert that a field is marked with the refusal's sentence under it.
	 *
	 * @param string $html    Page.
	 * @param string $id      Field ID.
	 * @param string $message Sentence.
	 */
	private function assert_marked( string $html, string $id, string $message ): void {
		$this->assertMatchesRegularExpression( '/id="' . preg_quote( $id, '/' ) . '"[^>]*aria-invalid="true"[^>]*aria-describedby="' . preg_quote( $id, '/' ) . '-error/', $html, "{$id} is marked." );
		$this->assertMatchesRegularExpression( '/<p class="sc-error" id="' . preg_quote( $id, '/' ) . '-error">[^<]*' . preg_quote( esc_html( $message ), '/' ) . '/', $html, "{$id} has its sentence." );
	}

	/**
	 * Every role with its default rights, as the roles card posts them.
	 *
	 * @param array<string,array{translate?:bool,manage?:bool}> $changes Rights to change.
	 * @return array<string,mixed>
	 */
	private function roles_form( array $changes ): array {
		$listed = array();
		$roles  = array();

		foreach ( array_replace_recursive( Capabilities::rights( null ), $changes ) as $role => $rights ) {
			$listed[] = $role;

			foreach ( $rights as $right => $granted ) {
				if ( $granted ) {
					$roles[ $role ][ $right ] = '1';
				}
			}
		}

		return array(
			'roles_listed' => $listed,
			'roles'        => $roles,
		);
	}

	public function test_people_who_manage_see_six_tabs_one_page_each_and_general_first(): void {
		$html = $this->render();
		$text = $this->text( $html );

		$this->assertSame( 1, preg_match( '#<nav class="sc-tabs" aria-label="Settings sections">(.*?)</nav>#', $html, $nav ) );
		$this->assertSame( 6, substr_count( $nav[1], '<a ' ) );
		$this->assertStringContainsString( 'tab=general" aria-current="page">General</a>', $nav[1] );
		$this->assertSame( 1, substr_count( $nav[1], 'aria-current' ) );

		foreach ( array( 'General', 'Addresses', 'Content', 'Translation sources', 'Connected tools', 'Data and privacy' ) as $label ) {
			$this->assertStringContainsString( '>' . $label . '</a>', $nav[1] );
		}

		$this->assertLessThan( strpos( $html, '<nav class="sc-tabs"' ), strpos( $html, 'class="sc-intro"' ), 'The tabs follow the intro.' );
		$this->assertStringContainsString( 'Who can translate', $text );
		$this->assertStringContainsString( 'Translation notes', $text );
		$this->assertStringContainsString( 'Glossary', $text );
		$this->assertStringContainsString( 'PATCH /wp-json/sitechorus/v1/settings', $html );
		$intros = array();

		foreach ( SettingsScreen::TABS as $tab ) {
			$page = $this->render( array( 'tab' => $tab ) );
			$this->assertStringContainsString( 'tab=' . $tab . '" aria-current="page"', $page );
			$this->assertSame( 1, preg_match( '#<p class="sc-intro">(.*?)</p>#', $page, $intro ), "{$tab} has an intro." );
			$intros[] = $intro[1];

			if ( 'tools' === $tab ) {
				$this->assertSame( 0, substr_count( $page, 'button-primary' ), 'Connected tools has actions, not settings: no Save.' );
				$this->assertStringNotContainsString( 'name="sitechorus_save"', $page );
			} else {
				$this->assertSame( 'privacy' === $tab ? 2 : 1, substr_count( $page, '<form ' ), "{$tab} is one form; only the export on Data and privacy has its own next to it." );
				$this->assertSame( 1, preg_match( '#<form [^>]*sc-settings-form[^>]*>.*?(<button type="submit"[^>]*>)#s', $page, $first ), "{$tab} has a submit button." );
				$this->assertStringContainsString( 'name="sitechorus_save" value="1" tabindex="-1" aria-hidden="true"', $first[1], "Enter in a field of {$tab} saves: the form's first submit button is a Save." );
				$this->assertSame( 1, substr_count( $page, 'button-primary' ), "{$tab} has one filled Save." );
				$this->assertMatchesRegularExpression( '#<button type="submit" class="button button-primary" name="sitechorus_save" value="1">Save</button></div></form>#', $page, "{$tab} ends its form with the Save." );
			}

			$this->assertDoesNotMatchRegularExpression( '/\b(edition|segment|slug|locale|invalid|please|successfully)\b/i', $this->text( $page ), "{$tab} uses plain words." );
			$this->assertStringNotContainsString( '—', $this->text( $page ) );
		}

		$this->assertCount( 6, array_unique( $intros ), 'Every tab has its own intro.' );
	}

	public function test_one_save_per_tab_saves_every_field_of_the_tab_and_keeps_the_other_tabs(): void {
		$this->add_edition( 'de', 'German' );
		$this->set_permalink_structure( '/%postname%/' );
		Bases::forget();

		// Something set on every tab first, as people would have it.
		( new SettingsService() )->update(
			Actor::system(),
			array(
				'x_default'                => 'none',
				'glossary'                 => array(
					array(
						'term'         => 'raised bed',
						'translations' => array( 'de' => 'Hochbeet' ),
					),
				),
				'translatable_meta_keys'   => array( 'subtitle' ),
				'delete_data_on_uninstall' => true,
			)
		);

		// Submitting each tab as it is shown changes nothing.
		$before = $this->stored()->to_array();

		foreach ( array( 'general', 'addresses', 'content', 'sources', 'privacy' ) as $tab ) {
			$this->assertSame( $this->saved( $tab ), $this->submit( $tab, $this->tab_form( $tab ) ), "{$tab} saves as shown." );
			$this->assertSame( $before, $this->stored()->to_array(), "{$tab} as shown changes nothing." );
		}

		// One Save on General changes a field of each of its three cards.
		$general                                 = $this->tab_form( 'general' );
		$general['roles']['author']['translate'] = '1';
		$general['translation_notes']['de']['form_of_address'] = 'informal';
		$general['glossary'][0]['note']                        = 'Garden term.';
		$this->assertSame( $this->saved( 'general' ), $this->submit( 'general', $general ) );

		$after = $this->stored();
		$this->assertTrue( $after->roles['author']['translate'] );
		$this->assertSame( 'informal', $after->translation_notes['de']['form_of_address'] );
		$this->assertSame( 'Garden term.', $after->glossary[0]['note'] );
		$this->assertSame( 'Hochbeet', $after->glossary[0]['translations']['de'] );

		foreach ( array( 'x_default', 'bases', 'suggestion', 'translatable_post_types', 'translatable_taxonomies', 'translatable_meta_keys', 'copied_meta_keys', 'delete_data_on_uninstall', 'run_paid_jobs_without_confirmation', 'sources' ) as $field ) {
			$this->assertSame( $before[ $field ] ?? null, $after->to_array()[ $field ] ?? null, "General keeps {$field} of the other tabs." );
		}

		// One Save on Addresses changes all four of its cards.
		$addresses                           = $this->tab_form( 'addresses' );
		$addresses['x_default']              = 'main';
		$addresses['indexnow_enabled']       = '1';
		$addresses['bases']['de']['author']  = 'autor';
		$addresses['suggestion_enabled']     = '1';
		$addresses['suggestion_texts']['de'] = 'Auch auf Deutsch.';
		$this->assertSame( $this->saved( 'addresses' ), $this->submit( 'addresses', $addresses ) );

		$latest = $this->stored();
		$this->assertNull( $latest->x_default );
		$this->assertTrue( $latest->indexnow );
		$this->assertSame( 'autor', $latest->bases['de']['author'] );
		$this->assertTrue( $latest->suggestion['enabled'] );
		$this->assertSame( 'Auch auf Deutsch.', $latest->suggestion['texts']['de']['message'] );
		$this->assertSame( $after->glossary, $latest->glossary, 'Addresses keeps the glossary.' );
		$this->assertSame( $after->roles, $latest->roles );
		$this->assertSame( array( 'subtitle' ), $latest->translatable_meta_keys );
		$this->assertTrue( $latest->delete_data_on_uninstall );
	}

	public function test_who_can_translate_saves_the_whole_table_and_refuses_to_lock_everyone_out(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'name="roles[editor][translate]" value="1" checked', $html );
		$this->assertStringContainsString( '<strong>Editor</strong>', $html );
		$this->assertStringContainsString( 'People who translate can create and update translations and start runs.', $html );
		$this->assertStringNotContainsString( 'Limit a person', $html );

		$this->assertSame( $this->saved( 'general' ), $this->submit( 'general', $this->roles_form( array( 'author' => array( 'translate' => true ) ) ) ) );
		$this->assertTrue( $this->stored()->roles['author']['translate'] );
		$this->assertFalse( $this->stored()->roles['author']['manage'] );
		$this->assertTrue( get_role( 'author' )->has_cap( Capabilities::TRANSLATE ) );
		$this->assertStringContainsString( 'Saved.', $this->render( array( 'notice' => 'saved' ) ) );

		// Unchecking every manage box would leave nobody able to change settings.
		$before = $this->stored()->roles;
		$this->assertNull(
			$this->submit(
				'general',
				$this->roles_form(
					array(
						'administrator' => array( 'manage' => false ),
						'author'        => array( 'translate' => true ),
					)
				)
			)
		);
		$this->assertSame( $before, $this->stored()->roles, 'Nothing was saved.' );
		$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );

		$html = $this->render();
		$this->assert_marked( $html, 'sitechorus-roles-administrator-manage', 'At least one role must manage languages and settings, or nobody could change them again. Give another role manage first.' );
		$this->assertStringContainsString( 'Nothing was saved. The marked fields below say why.', $html );
		$this->assertStringContainsString( 'name="roles[administrator][manage]" value="1" aria-invalid', $html, 'The submitted, unchecked box is shown again.' );
		$this->assertStringContainsString( 'name="roles[author][translate]" value="1" checked', $html );

		// An unknown role is said in the card.
		$this->assertNull( $this->submit( 'general', array( 'roles_listed' => array( 'ghost' ) ) ) );
		$this->assertStringContainsString( 'This site has no role called &quot;ghost&quot;.', $this->render() );
	}

	public function test_how_to_translate_saves_every_language_and_marks_a_refused_field(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );

		$html = $this->render();
		$this->assertStringContainsString( '<legend class="sc-label">German</legend>', $html );
		$this->assertStringContainsString( '<legend class="sc-label">French</legend>', $html );
		$this->assertStringContainsString( 'for example: Keep product names in English.', $html );

		$this->assertSame(
			$this->saved( 'general' ),
			$this->submit(
				'general',
				array(
					'translation_notes' => array(
						'de' => array(
							'form_of_address' => 'formal',
							'instructions'    => 'Keep product names in English.',
						),
						'fr' => array(
							'form_of_address' => 'default',
							'instructions'    => '',
						),
					),
				)
			)
		);
		$this->assertSame(
			array(
				'de' => array(
					'form_of_address' => 'formal',
					'instructions'    => 'Keep product names in English.',
					'measurements'    => 'original_first',
					'local_facts'     => 'explain',
				),
			),
			$this->stored()->translation_notes
		);
		$this->assertStringContainsString( '<option value="formal" selected', $this->render() );

		$long = str_repeat( 'a', 1001 );
		$this->assertNull(
			$this->submit(
				'general',
				array(
					'translation_notes' => array(
						'de' => array(
							'form_of_address' => 'polite',
							'instructions'    => '',
						),
						'fr' => array(
							'form_of_address' => 'default',
							'instructions'    => $long,
						),
					),
				)
			)
		);
		$this->assertSame( 'formal', $this->stored()->translation_notes['de']['form_of_address'], 'Nothing was saved.' );

		$html = $this->render();
		$this->assert_marked( $html, 'sitechorus-notes-de-form', 'The form of address must be "default", "formal" or "informal".' );
		$this->assert_marked( $html, 'sitechorus-notes-fr-instructions', 'The instructions can have at most 1000 characters.' );
		$this->assertStringContainsString( 'maxlength="1000">' . $long . '</textarea>', $html, 'What the person typed is kept, in a field that grows with it.' );
	}

	public function test_how_to_translate_saves_the_readers_choices_refuses_an_empty_place_and_shows_the_lines(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition(
			'en-gb',
			'English (UK)',
			true,
			array(
				'language' => 'en-GB',
				'locale'   => 'en_GB',
			)
		);

		$html = $this->render();

		// Each language's group, with its choices between the form of address and the instructions.
		$this->assertStringContainsString( '<fieldset class="sc-settings-group" id="sitechorus-notes-de">', $html );
		$this->assertStringContainsString( '<fieldset class="sc-settings-group" id="sitechorus-notes-en-gb">', $html );
		$start = (int) strpos( $html, 'id="sitechorus-notes-de"' );
		$group = substr( $html, $start, (int) strpos( $html, 'id="sitechorus-notes-en-gb"' ) - $start );
		$order = array_map( static fn ( string $text ): int => (int) strpos( $group, $text ), array( 'Form of address', 'Where your readers live', 'Measurements', 'Facts that hold in one country', 'Instructions', 'What SiteChorus asks the translator' ) );
		$this->assertSame( $order, array_values( array_unique( $order ) ) );
		$sorted = $order;
		sort( $sorted );
		$this->assertSame( $sorted, $order, 'The choices come after the form of address and before the instructions, the lines last.' );
		$this->assertStringContainsString( 'In many countries', $group );
		$this->assertStringContainsString( 'Mainly in one country or region', $group );
		$this->assertStringContainsString( 'Translation sources write for the readers you name here.', $group );
		$this->assertStringContainsString( 'Keep the original&#039;s values and add your readers&#039; units in brackets', $group );
		$this->assertStringContainsString( 'Doses, lab values and nutrients are never converted unless your instructions ask for it.', $group );
		$this->assertStringContainsString( 'Such as laws, health insurance, public offices, phone numbers and prices.', $group );
		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-de-readers-where-everywhere" name="translation_notes\[de\]\[readers_where\]" value="everywhere" checked/', $group, 'A plain tag\'s readers live in many countries.' );
		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-en-gb-readers-where-place" name="translation_notes\[en-gb\]\[readers_where\]" value="place" checked/', $html, 'A regional tag\'s readers live in its region.' );
		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-en-gb-readers" name="translation_notes\[en-gb\]\[readers\]" value="United Kingdom"/', $html, 'The place is filled in with the region.' );
		$this->assertStringContainsString( '<details class="sc-more" id="sitechorus-notes-lines-de" data-sitechorus-remember="notes-lines-de">', $group, 'The lines are in a closed disclosure.' );
		$this->assertStringContainsString( '<ul class="sc-settings-list sc-translator-lines" lang="en"><li>The readers live in many countries, so do not assume they live where the original was written.</li>', $group );
		$this->assertStringContainsString( 'Translation sources get these lines in English with every part they translate into German.', $group );

		// The form as shown saves nothing new: the defaults stay absent.
		$this->assertSame( $this->saved( 'general' ), $this->submit( 'general', $this->tab_form( 'general' ) ) );
		$this->assertSame( array(), $this->stored()->translation_notes );

		// The choices save.
		$form = $this->tab_form( 'general' );
		$form['translation_notes']['de']['readers_where']    = 'place';
		$form['translation_notes']['de']['readers']          = 'Austria';
		$form['translation_notes']['de']['measurements']     = 'readers_first';
		$form['translation_notes']['de']['local_facts']      = 'keep';
		$form['translation_notes']['en-gb']['readers_where'] = 'everywhere';
		$this->assertSame( $this->saved( 'general' ), $this->submit( 'general', $form ) );
		$this->assertSame(
			array(
				'de'    => array(
					'form_of_address' => 'default',
					'instructions'    => '',
					'readers'         => 'Austria',
					'measurements'    => 'readers_first',
					'local_facts'     => 'keep',
				),
				'en-gb' => array(
					'form_of_address' => 'default',
					'instructions'    => '',
					'readers'         => 'everywhere',
					'measurements'    => 'original_first',
					'local_facts'     => 'explain',
				),
			),
			$this->stored()->translation_notes
		);

		$html = $this->render();
		$this->assertStringContainsString( '<li>The readers live in this country or region: Austria.</li>', $html, 'The lines show what was saved.' );
		$this->assertStringContainsString( '<li>Translate facts that hold only in one country as the original states them, without adding hints.</li>', $html );
		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-en-gb-readers-where-everywhere" name="translation_notes\[en-gb\]\[readers_where\]" value="everywhere" checked/', $html );
		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-en-gb-readers" name="translation_notes\[en-gb\]\[readers\]" value="United Kingdom"/', $html, 'The region stays ready to choose.' );

		// An empty place is refused at its field, with everything kept as typed.
		$form = $this->tab_form( 'general' );
		$form['translation_notes']['de']['readers_where'] = 'place';
		$form['translation_notes']['de']['readers']       = '  ';
		$form['translation_notes']['de']['measurements']  = 'as_written';
		$this->assertNull( $this->submit( 'general', $form ) );
		$this->assertSame( 'readers_first', $this->stored()->translation_notes['de']['measurements'], 'Nothing was saved.' );

		$html = $this->render();
		$this->assert_marked( $html, 'sitechorus-notes-de-readers', 'Name the country or region where the readers live.' );
		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-de-readers-where-place" name="translation_notes\[de\]\[readers_where\]" value="place" checked/', $html );
		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-de-measurements-as_written" name="translation_notes\[de\]\[measurements\]" value="as_written" checked/', $html );
		$this->assertStringContainsString( '<li>The readers live in this country or region: Austria.</li>', $html, 'The lines still show what is saved.' );
	}

	public function test_where_your_readers_live_fills_in_a_market_language_s_country_and_saving_it_unchanged_stores_nothing(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
				'market'           => array(
					'country'  => 'AT',
					'currency' => 'EUR',
					'units'    => 'metric',
					'data'     => array( 'partner_tag' => 'at-21' ),
				),
				'content_policy'   => 'market_pages',
			)
		);
		$this->add_edition(
			'en-gb',
			'English (UK)',
			true,
			array(
				'language' => 'en-GB',
				'locale'   => 'en_GB',
				'market'   => array(
					'country' => 'IE',
					'units'   => 'imperial',
				),
			)
		);

		$html  = $this->render();
		$start = (int) strpos( $html, 'id="sitechorus-notes-de-at"' );
		$group = substr( $html, $start, (int) strpos( $html, 'id="sitechorus-notes-en-gb"' ) - $start );

		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-de-at-readers-where-place" name="translation_notes\[de-at\]\[readers_where\]" value="place" checked/', $group, 'A market language\'s readers live in its market\'s country.' );
		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-de-at-readers" name="translation_notes\[de-at\]\[readers\]" value="Austria"/', $group );
		$this->assertStringContainsString( 'Translation sources write for the readers you name here.', $group );
		$this->assertStringContainsString( '<ul class="sc-settings-list sc-translator-lines" lang="en"><li>The readers live in this country or region: Austria.</li><li>The readers use metric units.</li>', $group );
		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-en-gb-readers" name="translation_notes\[en-gb\]\[readers\]" value="Ireland"/', $html, 'The market\'s country, also where it differs from the region of the tag.' );
		$this->assertStringContainsString( '<li>The readers live in this country or region: Ireland.</li><li>The readers use imperial units.</li>', $html );
		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-de-readers-where-everywhere" name="translation_notes\[de\]\[readers_where\]" value="everywhere" checked/', $html, 'German, without market details, keeps readers in many countries.' );

		// The form as shown stores nothing: each country it fills in is the default.
		$this->assertSame( $this->saved( 'general' ), $this->submit( 'general', $this->tab_form( 'general' ) ) );
		$this->assertSame( array(), $this->stored()->translation_notes );

		// "In many countries" differs from a market language's default, so it is stored.
		$form = $this->tab_form( 'general' );
		$form['translation_notes']['de-at']['readers_where'] = 'everywhere';
		$this->assertSame( $this->saved( 'general' ), $this->submit( 'general', $form ) );
		$this->assertSame(
			array(
				'de-at' => array(
					'form_of_address' => 'default',
					'instructions'    => '',
					'readers'         => 'everywhere',
					'measurements'    => 'original_first',
					'local_facts'     => 'explain',
				),
			),
			$this->stored()->translation_notes
		);

		$html = $this->render();
		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-de-at-readers-where-everywhere" name="translation_notes\[de-at\]\[readers_where\]" value="everywhere" checked/', $html );
		$this->assertMatchesRegularExpression( '/id="sitechorus-notes-de-at-readers" name="translation_notes\[de-at\]\[readers\]" value="Austria"/', $html, 'The market\'s country stays ready to choose.' );
		$this->assertStringContainsString( '<li>The readers live in many countries, so do not assume they live where the original was written.</li><li>The readers use metric units.</li>', $html );

		// Choosing the country again stores nothing again.
		$form = $this->tab_form( 'general' );
		$form['translation_notes']['de-at']['readers_where'] = 'place';
		$this->assertSame( $this->saved( 'general' ), $this->submit( 'general', $form ) );
		$this->assertSame( array(), $this->stored()->translation_notes );
	}

	public function test_saving_the_tab_keeps_the_main_languages_notes_which_it_does_not_show(): void {
		$this->add_edition( 'de', 'German' );
		$main = ( new EditionRegistry() )->main()->id;

		// The main language's notes are set through the API (`PATCH /settings`), as its lines apply when a page written in another language is translated into it.
		( new SettingsService() )->update(
			Actor::system(),
			array(
				'translation_notes' => array(
					$main => array(
						'form_of_address' => 'formal',
						'readers'         => 'Canada',
						'measurements'    => 'readers_first',
					),
				),
			)
		);
		$before = $this->stored()->translation_notes[ $main ];
		$this->assertSame( 'Canada', $before['readers'] );

		// The tab as shown has no group for the main language; saving a change of German's notes and a glossary term keeps the main language's notes as they are.
		$form = $this->tab_form( 'general' );
		$this->assertArrayNotHasKey( $main, $form['translation_notes'], 'The tab shows no notes for the main language.' );
		$form['translation_notes']['de']['local_facts'] = 'keep';
		$form['glossary']                               = array(
			array(
				'term'         => 'mulch',
				'translations' => array( 'de' => 'Mulch' ),
				'note'         => '',
			),
		);
		$this->assertSame( $this->saved( 'general' ), $this->submit( 'general', $form ) );
		$this->assertSame( $before, $this->stored()->translation_notes[ $main ], 'The main language\'s notes stay.' );
		$this->assertSame( 'keep', $this->stored()->translation_notes['de']['local_facts'], 'German\'s change is saved.' );
		$this->assertSame( 'mulch', $this->stored()->glossary[0]['term'] ?? null );
	}

	public function test_the_glossary_drops_empty_rows_and_marks_the_row_a_problem_is_in(): void {
		$this->add_edition( 'de', 'German' );

		$html = $this->render();
		$this->assertStringNotContainsString( 'name="glossary[0]', $html, 'No blank rows until "Add a term".' );
		$this->assertStringContainsString( '<template id="sitechorus-glossary-template">', $html );
		$this->assertStringContainsString( 'name="glossary[ROWINDEX][translations][de]"', $html );
		$this->assertStringContainsString( 'No terms yet.', $html );
		$this->assertStringContainsString( '<button type="submit" class="button" name="sitechorus_add_term" value="1" data-sitechorus-add-row="sitechorus-glossary-template"', $html, 'Add a term works without JavaScript too.' );
		$this->assertStringContainsString( 'Terms that must always be translated the same way. Sources that support a glossary get them.', $html );

		// "Add a term" without JavaScript shows the tab again with one empty row, keeping what was typed and saving nothing.
		$this->assertNull(
			$this->submit(
				'general',
				$this->roles_form( array( 'author' => array( 'translate' => true ) ) ) + array(
					'glossary'            => array(
						array(
							'term'         => 'mulch',
							'translations' => array( 'de' => 'Mulch' ),
							'note'         => '',
						),
					),
					'sitechorus_add_term' => '1',
				)
			)
		);
		$this->assertSame( array(), $this->stored()->glossary, 'Nothing was saved.' );
		$this->assertNull( $this->stored()->roles );
		$html = $this->render();
		$this->assertStringContainsString( 'name="glossary[0][term]" value="mulch"', $html );
		$this->assertMatchesRegularExpression( '/name="glossary\[1\]\[term\]" value=""[^>]*autofocus/', $html, 'The new row takes the focus.' );
		$this->assertStringContainsString( 'name="roles[author][translate]" value="1" checked', $html, 'The other cards keep what was typed.' );
		$this->assertStringNotContainsString( 'No terms yet.', $html );
		$this->assertStringNotContainsString( 'notice-error', $html );
		SettingsForm::reset();

		$this->assertSame(
			$this->saved( 'general' ),
			$this->submit(
				'general',
				array(
					'glossary' => array(
						array(
							'term'         => 'raised bed',
							'translations' => array( 'de' => 'Hochbeet' ),
							'note'         => 'Garden term.',
						),
						array(
							'term'         => '',
							'translations' => array( 'de' => '' ),
							'note'         => '',
						),
						array(
							'term'         => 'compost',
							'translations' => array( 'de' => '' ),
							'note'         => '',
						),
					),
				)
			)
		);
		$this->assertSame(
			array(
				array(
					'term'         => 'raised bed',
					'translations' => array( 'de' => 'Hochbeet' ),
					'note'         => 'Garden term.',
				),
				array(
					'term'         => 'compost',
					'translations' => array(),
					'note'         => '',
				),
			),
			$this->stored()->glossary
		);

		$html = $this->render();
		$this->assertStringContainsString( 'value="Hochbeet"', $html );
		$this->assertStringContainsString( 'lang="de" dir="ltr"', $html );
		$this->assertStringContainsString( '2 terms', $html );

		// A translation without a term, and a term listed twice.
		$this->assertNull(
			$this->submit(
				'general',
				array(
					'glossary' => array(
						array(
							'term'         => '',
							'translations' => array( 'de' => 'Mulch' ),
						),
						array(
							'term' => 'Compost',
							'note' => 'Twice.',
						),
						array( 'term' => 'compost' ),
					),
				)
			)
		);
		$this->assertCount( 2, $this->stored()->glossary, 'Nothing was saved.' );

		$html = $this->render();
		$this->assert_marked( $html, 'sitechorus-glossary-0-term', 'This value cannot be empty.' );
		$this->assert_marked( $html, 'sitechorus-glossary-2-term', 'The glossary lists "compost" twice.' );
		$this->assertStringContainsString( 'value="Mulch"', $html );

		// A form the server cut short is never saved short.
		$this->assertNull( $this->submit( 'general', array( 'glossary' => array( array( 'term' => 'only' ) ) ), false ) );
		$this->assertCount( 2, $this->stored()->glossary );
		$this->assertStringContainsString( 'The settings arrived incomplete, so nothing was saved.', $this->render() );
	}

	public function test_the_glossary_card_posts_and_shows_the_full_list_of_500_terms(): void {
		$this->add_edition( 'de', 'German' );

		$rows = array();

		for ( $index = 0; $index < Settings::GLOSSARY_LIMIT; $index++ ) {
			$rows[] = array(
				'term'         => 'Term ' . $index,
				'translations' => array( 'de' => 'Begriff ' . $index ),
				'note'         => '',
			);
		}

		$rows[] = array(
			'term'         => '',
			'translations' => array( 'de' => '' ),
			'note'         => '',
		);

		$this->assertSame(
			$this->saved( 'general' ),
			$this->submit(
				'general',
				array(
					'glossary' => $rows,
				)
			)
		);
		$this->assertCount( 500, $this->stored()->glossary );
		$this->assertSame( 'Term 499', $this->stored()->glossary[499]['term'] );

		$html = $this->render();
		$this->assertSame( 500 + 1, substr_count( $html, '<tr data-sitechorus-settings-row>' ), 'Every term and the template: no pages, no blank rows.' );
		$this->assertStringContainsString( 'name="glossary[499][term]" value="Term 499"', $html );
		$this->assertStringContainsString( 'name="glossary[0][translations][de]" value="Begriff 0"', $html );
		$this->assertStringContainsString( '500 terms', $html );
		$this->assertStringNotContainsString( 'paged', $html );
	}

	public function test_the_default_version_for_search_engines_offers_every_language_and_none(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );

		$html = $this->render( array( 'tab' => 'addresses' ) );
		$this->assertStringContainsString( 'English (main language)', $html );
		$this->assertStringContainsString( 'value="main" checked', $html );
		$this->assertStringContainsString( 'name="x_default" value="de"', $html );
		$this->assertStringContainsString( 'name="x_default" value="none"', $html );
		$this->assertStringContainsString( '(x-default)', $html );

		// A hidden language comes after the live ones and says when it applies.
		$this->assertStringContainsString( 'name="x_default" value="fr"', $html );
		$this->assertStringContainsString( '<b>French (hidden)</b><span class="sc-choice-help">Applies when French goes live. Until then, pages have no x-default link.</span>', $html );
		$this->assertLessThan( strpos( $html, 'name="x_default" value="fr"' ), strpos( $html, 'name="x_default" value="de"' ) );
		$this->assertLessThan( strpos( $html, 'name="x_default" value="none"' ), strpos( $html, 'name="x_default" value="fr"' ) );

		$this->assertSame( $this->saved( 'addresses' ), $this->submit( 'addresses', array( 'x_default' => 'de' ) ) );
		$this->assertSame( 'de', $this->stored()->x_default );
		$this->assertSame( $this->saved( 'addresses' ), $this->submit( 'addresses', array( 'x_default' => 'fr' ) ) );
		$this->assertSame( 'fr', $this->stored()->x_default );
		$this->assertStringContainsString( 'id="sitechorus-x-default-fr" name="x_default" value="fr" checked', $this->render( array( 'tab' => 'addresses' ) ) );
		$this->assertSame( $this->saved( 'addresses' ), $this->submit( 'addresses', array( 'x_default' => 'main' ) ) );
		$this->assertNull( $this->stored()->x_default );

		$this->assertNull( $this->submit( 'addresses', array( 'x_default' => 'xx' ) ) );
		$this->assertNull( $this->stored()->x_default );
		$html = $this->render( array( 'tab' => 'addresses' ) );
		$this->assertStringContainsString( 'id="sitechorus-x-default-main" name="x_default" value="main" aria-invalid="true"', $html );
		$this->assertStringContainsString( '<p class="sc-error" id="sitechorus-x-default-error">Choose one of your languages for x-default', $html );
	}

	public function test_the_indexnow_card_says_that_it_needs_readable_addresses(): void {
		$this->set_permalink_structure( '' );
		( new SettingsService() )->update( Actor::system(), array( 'indexnow' => array( 'enabled' => true ) ) );

		$html = $this->render( array( 'tab' => 'addresses' ) );
		$this->assertStringContainsString( 'Readable addresses are off, so search engines cannot fetch the IndexNow key and SiteChorus sends nothing until you turn them on.', $html );
		$this->assertStringContainsString( '<a class="button" href="' . admin_url( 'options-permalink.php' ) . '">Open permalink settings</a>', $html );
		$this->assertStringNotContainsString( 'Key file:', $html, 'Nothing answers at that address.' );

		$this->set_permalink_structure( '/%postname%/' );
		$html = $this->render( array( 'tab' => 'addresses' ) );
		$this->assertStringNotContainsString( 'cannot fetch the IndexNow key', $html );
		$this->assertStringContainsString( 'Key file:', $html );
	}

	public function test_the_indexnow_card_turns_the_setting_on_and_shows_what_was_sent(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$html = $this->render( array( 'tab' => 'addresses' ) );
		$this->assertStringContainsString( 'Tell search engines about changes', $html );
		$this->assertStringContainsString( 'name="indexnow_enabled" value="1" aria-describedby="sitechorus-indexnow-enabled-help" /> Tell search engines about new and changed pages (IndexNow)', $html );
		$this->assertStringContainsString( 'SiteChorus sends only the addresses of public pages in live languages.', $html );
		$this->assertStringNotContainsString( 'Nothing sent yet.', $html, 'The state shows only while the setting is on.' );
		// The card follows the default version for search engines.
		$this->assertLessThan( strpos( $html, 'Tell search engines about changes' ), strpos( $html, 'Default version for search engines' ) );

		$form                     = $this->tab_form( 'addresses' );
		$form['indexnow_enabled'] = '1';
		$this->assertSame( $this->saved( 'addresses' ), $this->submit( 'addresses', $form ) );
		$this->assertTrue( $this->stored()->indexnow );

		$key  = \SiteChorus\Seo\IndexNowState::get()['key'];
		$html = $this->render( array( 'tab' => 'addresses' ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $key );
		$this->assertStringContainsString( 'name="indexnow_enabled" value="1" checked=\'checked\'', $html );
		$this->assertStringContainsString( '<p>Nothing sent yet.</p>', $html );
		$this->assertStringContainsString( 'Key file: <a href="http://example.org/' . $key . '.txt">http://example.org/' . $key . '.txt</a>', $html );

		// The last run's sentence, and why nothing goes out while the site discourages search engines.
		$state         = \SiteChorus\Seo\IndexNowState::get();
		$state['last'] = array(
			'at'        => '2026-12-16T09:40:12Z',
			'kind'      => 'changes',
			'edition'   => null,
			'host'      => 'example.org',
			'addresses' => 12,
			'result'    => 'accepted',
			'status'    => 202,
			'sentence'  => 'Told search engines about 12 new or changed pages.',
		);
		\SiteChorus\Seo\IndexNowState::save( $state );
		update_option( 'blog_public', '0' );
		$html = $this->render( array( 'tab' => 'addresses' ) );
		$this->assertStringContainsString( '<p>Told search engines about 12 new or changed pages.</p>', $html );
		$this->assertStringContainsString( 'Your site asks search engines not to index it (Settings, Reading), so SiteChorus sends nothing.', $html );

		// Unchecked, the setting goes off again and keeps its key.
		update_option( 'blog_public', '1' );
		unset( $form['indexnow_enabled'] );
		$this->assertSame( $this->saved( 'addresses' ), $this->submit( 'addresses', $form ) );
		$this->assertFalse( $this->stored()->indexnow );
		$this->assertSame( $key, \SiteChorus\Seo\IndexNowState::get()['key'] );
		$this->assertStringNotContainsString( 'Key file:', $this->render( array( 'tab' => 'addresses' ) ) );
	}

	public function test_translated_address_parts_show_the_main_parts_and_mark_a_refused_part(): void {
		$this->set_permalink_structure( '/%postname%/' );
		Bases::forget();
		$this->add_edition( 'de', 'German' );

		$html = $this->render( array( 'tab' => 'addresses' ) );
		// The example uses a language the site does not have yet: never /en/ on an English site.
		$this->assertStringContainsString( '/fr/category/ becomes /fr/topics/ for example. Old addresses redirect.', $html );
		$this->assertMatchesRegularExpression( '/name="bases\[de\]\[taxonomies\]\[category\]" value="" placeholder="category"/', $html );
		$this->assertStringContainsString( 'Category base', $html );
		$this->assertStringContainsString( 'Author base', $html );
		$this->assertStringContainsString( 'Search word', $html );
		$this->assertMatchesRegularExpression( '/name="bases\[de\]\[page\]" value="" placeholder="page"/', $html );

		$this->assertSame(
			$this->saved( 'addresses' ),
			$this->submit(
				'addresses',
				array(
					'bases' => array(
						'de' => array(
							'taxonomies' => array(
								'category' => 'themen',
								'post_tag' => '',
							),
							'author'     => 'autor',
							'search'     => '',
							'page'       => '',
						),
					),
				)
			)
		);
		$this->assertEquals(
			array(
				'taxonomies' => array( 'category' => 'themen' ),
				'author'     => 'autor',
			),
			$this->stored()->bases['de']
		);
		$this->assertStringContainsString( 'value="themen"', $this->render( array( 'tab' => 'addresses' ) ) );

		$this->assertNull(
			$this->submit(
				'addresses',
				array( 'bases' => array( 'de' => array( 'taxonomies' => array( 'category' => 'feed' ) ) ) )
			)
		);
		$this->assertSame( 'themen', $this->stored()->bases['de']['taxonomies']['category'], 'Nothing was saved.' );
		$html = $this->render( array( 'tab' => 'addresses' ) );
		$this->assertMatchesRegularExpression( '/id="sitechorus-bases-de-taxonomies-category"[^>]*value="feed"[^>]*aria-invalid="true"/', $html );
		$this->assertStringContainsString( 'id="sitechorus-bases-de-taxonomies-category-error"', $html );
	}

	public function test_the_start_of_post_addresses_is_the_first_row_and_a_hidden_row_keeps_its_value(): void {
		$this->set_permalink_structure( '/thema/%postname%/' );
		create_initial_taxonomies();
		$this->set_permalink_structure( '/thema/%postname%/' );
		Bases::forget();
		$this->add_edition( 'de', 'German' );

		$html = $this->render( array( 'tab' => 'addresses' ) );
		$this->assertStringContainsString( '<label class="sc-label" for="sitechorus-bases-de-front">Start of post addresses</label>', $html );
		$this->assertMatchesRegularExpression( '/name="bases\[de\]\[front\]" value="" aria-describedby="sitechorus-bases-de-front-help" placeholder="thema"/', $html );
		$this->assertStringContainsString( '/thema/my-post/ becomes /de/topic/my-post/ for example. Archives whose addresses start with it follow. Old addresses redirect.', $this->text( $html ) );
		$this->assertLessThan( strpos( $html, 'name="bases[de][taxonomies][category]"' ), strpos( $html, 'name="bases[de][front]"' ), 'It is the language\'s first row.' );

		$form                         = $this->tab_form( 'addresses' );
		$form['bases']['de']['front'] = 'artikel';
		$this->assertSame( $this->saved( 'addresses' ), $this->submit( 'addresses', $form ) );
		$this->assertSame( array( 'front' => 'artikel' ), $this->stored()->bases['de'] );
		$this->assertStringContainsString( '/thema/my-post/ becomes /de/artikel/my-post/ for example.', $this->text( $this->render( array( 'tab' => 'addresses' ) ) ), 'The example shows the language\'s own word.' );

		$form['bases']['de']['front'] = 'feed';
		$this->assertNull( $this->submit( 'addresses', $form ) );
		$this->assertSame( 'artikel', $this->stored()->bases['de']['front'], 'Nothing was saved.' );
		$this->assert_marked( $this->render( array( 'tab' => 'addresses' ) ), 'sitechorus-bases-de-front', 'WordPress uses "feed" in its own addresses. Choose another base.' );
		SettingsForm::reset();

		$this->set_permalink_structure( '/thema/%postname%' );
		Bases::forget();
		$this->assertStringContainsString( '/thema/my-post becomes /de/artikel/my-post for example.', $this->text( $this->render( array( 'tab' => 'addresses' ) ) ), 'The example follows the structure\'s trailing slash.' );

		foreach ( array( '/%postname%/', '' ) as $structure ) {
			$this->set_permalink_structure( $structure );
			Bases::forget();

			$html = $this->render( array( 'tab' => 'addresses' ) );
			$this->assertStringNotContainsString( 'Start of post addresses', $html, "Hidden with the structure \"{$structure}\"." );
			$this->assertStringContainsString( '<input type="hidden" name="bases[de][front]" value="artikel" />', $html );

			$this->assertSame( $this->saved( 'addresses' ), $this->submit( 'addresses', $this->tab_form( 'addresses' ) ) );
			$this->assertSame( 'artikel', $this->stored()->bases['de']['front'] ?? null, 'Saving the tab keeps the stored front.' );
		}
	}

	public function test_the_suggestion_bar_saves_its_switch_position_and_sentences_with_a_preview(): void {
		$this->add_edition( 'de', 'German' );

		$html = $this->render( array( 'tab' => 'addresses' ) );
		$this->assertStringContainsString( 'Never a redirect, never for search engines.', $html );
		$this->assertStringContainsString( 'placeholder="This page is also available in', $html );
		$this->assertStringContainsString( '<option value="bottom" selected', $html );

		$this->assertSame(
			$this->saved( 'addresses' ),
			$this->submit(
				'addresses',
				array(
					'suggestion_enabled'  => '1',
					'suggestion_position' => 'top',
					'suggestion_texts'    => array(
						'en' => '',
						'de' => 'Diese Seite gibt es auch auf Deutsch.',
					),
				)
			)
		);
		$suggestion = $this->stored()->suggestion;
		$this->assertTrue( $suggestion['enabled'] );
		$this->assertSame( 'top', $suggestion['position'] );
		$this->assertSame( array( 'de' => array( 'message' => 'Diese Seite gibt es auch auf Deutsch.' ) ), $suggestion['texts'] );

		$html = $this->render( array( 'tab' => 'addresses' ) );
		$this->assertStringContainsString( 'id="sitechorus-suggestion-enabled" name="suggestion_enabled" value="1" checked', $html );
		$this->assertStringContainsString( '<span lang="de" dir="ltr">Diese Seite gibt es auch auf Deutsch.</span>', $html, 'The preview shows the sentence.' );

		$this->assertNull(
			$this->submit(
				'addresses',
				array(
					'suggestion_position' => 'middle',
					'suggestion_texts'    => array( 'de' => str_repeat( 'x', 201 ) ),
				)
			)
		);
		$this->assertTrue( $this->stored()->suggestion['enabled'], 'Nothing was saved.' );
		$html = $this->render( array( 'tab' => 'addresses' ) );
		$this->assert_marked( $html, 'sitechorus-suggestion-position', 'Choose "top" or "bottom" for the suggestion bar.' );
		$this->assert_marked( $html, 'sitechorus-suggestion-de-message', 'Use at most 200 characters.' );
	}

	public function test_a_kind_can_be_kept_in_the_main_language(): void {
		self::factory()->post->create_many( 2, array( 'post_type' => 'page' ) );

		$html = $this->render( array( 'tab' => 'content' ) );
		$this->assertMatchesRegularExpression( '/<select id="sitechorus-keep-post-page" name="keep\[post\]\[page\]"[^>]*><option value="translate" selected=\'selected\'>Translate<\/option><option value="keep">Keep in English<\/option><\/select>/', $html );
		$this->assertStringContainsString( 'Kinds kept in English are not missing in other languages. You can still translate one of their items on purpose.', $html );
		$this->assertStringNotContainsString( 'name="keep[post][wp_template]"', $html, 'Site parts have no such choice.' );

		$defaults = array_values( array_diff( TranslatableTypes::default_post_types(), array( 'attachment' ) ) );
		$this->assertSame(
			$this->saved( 'content' ),
			$this->submit(
				'content',
				array(
					'translatable_post_types' => $defaults,
					'translatable_taxonomies' => array( 'category', 'post_tag' ),
					'keep'                    => array(
						'post'     => array(
							'page' => 'keep',
							'post' => 'translate',
						),
						'taxonomy' => array( 'post_tag' => 'keep' ),
					),
				)
			)
		);
		$this->assertSame( array( 'page' ), $this->stored()->untranslated_post_types );
		$this->assertSame( array( 'post_tag' ), $this->stored()->untranslated_taxonomies );
		$this->assertNull( $this->stored()->translatable_post_types, 'Keeping a kind in English does not change what is translatable.' );
		$this->assertMatchesRegularExpression( '/name="keep\[post\]\[page\]"[^>]*><option value="translate">Translate<\/option><option value="keep" selected=\'selected\'>Keep in English/', $this->render( array( 'tab' => 'content' ) ) );
		$this->assertStringContainsString( 'Changed which content, categories and tags stay in their own language.', ( new \SiteChorus\Storage\ActivityLog() )->recent( \SiteChorus\Security\Actor::command_line(), 1 )[0]['message'] );
	}

	public function test_what_gets_translated_saves_the_kinds_and_keeps_the_defaults_as_defaults(): void {
		self::factory()->post->create_many( 2, array( 'post_type' => 'page' ) );

		$html = $this->render( array( 'tab' => 'content' ) );
		$this->assertStringContainsString( 'Pages · 2', $html );
		$this->assertStringContainsString( 'Unchecked kinds have one version shown in every language.', $html );
		$this->assertStringContainsString( 'name="translatable_post_types[]" value="page" checked', $html );
		$this->assertStringNotContainsString( 'value="attachment"', $html, 'Media files are never offered.' );

		$this->assertSame(
			$this->saved( 'content' ),
			$this->submit(
				'content',
				array(
					'translatable_post_types' => array( 'post' ),
					'translatable_taxonomies' => array(),
				)
			)
		);
		$this->assertSame( array( 'post' ), $this->stored()->translatable_post_types );
		$this->assertSame( array(), $this->stored()->translatable_taxonomies );
		$this->assertStringContainsString( 'name="translatable_post_types[]" value="page" />', $this->render( array( 'tab' => 'content' ) ) );

		// Checking every default kind again follows the defaults.
		$defaults = array_values( array_diff( TranslatableTypes::default_post_types(), array( 'attachment' ) ) );
		$this->assertSame(
			$this->saved( 'content' ),
			$this->submit(
				'content',
				array(
					'translatable_post_types' => array_reverse( $defaults ),
					'translatable_taxonomies' => array( 'category', 'post_tag' ),
				)
			)
		);
		$this->assertNull( $this->stored()->translatable_post_types );
		$this->assertNull( $this->stored()->translatable_taxonomies );

		$this->assertNull( $this->submit( 'content', array( 'translatable_post_types' => array( 'post', 'attachment' ) ) ) );
		$this->assertNull( $this->stored()->translatable_post_types, 'Nothing was saved.' );
		$html = $this->render( array( 'tab' => 'content' ) );
		$this->assertStringContainsString( 'id="sitechorus-translatable-post-types-error"', $html );
		$this->assertStringContainsString( 'These types can never be translated: attachment.', $html );
		$this->assertStringContainsString( 'value="post" checked=\'checked\' aria-invalid="true"', $html );
	}

	public function test_woocommerces_products_come_last_unchecked_with_what_a_translation_does_not_get(): void {
		$this->assertStringNotContainsString( self::PRODUCT_NOTE, $this->text( $this->render( array( 'tab' => 'content' ) ) ), 'Nothing to say without WooCommerce.' );

		self::register_woocommerce_products();
		self::factory()->post->create_many( 2, array( 'post_type' => 'product' ) );

		$html = $this->render( array( 'tab' => 'content' ) );
		$this->assertMatchesRegularExpression( '/name="translatable_post_types\[\]" value="product" aria-describedby="sitechorus-translatable-post-types-help" \/> <span>Products · 2<\/span>/', $html, 'Offered, not checked, described by the sentence.' );
		$this->assertMatchesRegularExpression( '/name="translatable_taxonomies\[\]" value="pa_colour" aria-describedby="sitechorus-translatable-taxonomies-help" \/>/', $html );
		$this->assertStringContainsString( 'name="translatable_post_types[]" value="page" checked=\'checked\' />', $html, 'Other kinds are not described by it.' );
		$this->assertStringContainsString( '<p class="sc-help" id="sitechorus-translatable-post-types-help">' . self::PRODUCT_NOTE . '</p>', $html );
		$this->assertStringContainsString( '<p class="sc-help" id="sitechorus-translatable-taxonomies-help">' . self::PRODUCT_TERM_NOTE . '</p>', $html );
		$this->assertStringNotContainsString( 'value="product_variation"', $html );
		$this->assertStringNotContainsString( 'value="product_type"', $html );

		// Saved as it is shown, the lists stay the default ones.
		$form = $this->tab_form( 'content' );
		$this->assertNotContains( 'product', $form['translatable_post_types'] );
		$this->assertSame( $this->saved( 'content' ), $this->submit( 'content', $form ) );
		$this->assertNull( $this->stored()->translatable_post_types );
		$this->assertNull( $this->stored()->translatable_taxonomies );

		// Checked, products are translated, and the sentence stays next to them.
		$form['translatable_post_types'][] = 'product';
		$this->assertSame( $this->saved( 'content' ), $this->submit( 'content', $form ) );
		$this->assertContains( 'product', (array) $this->stored()->translatable_post_types );
		$this->assertNull( $this->stored()->translatable_taxonomies );
		$this->assertTrue( ( new TranslatableTypes() )->is_post_type( 'product' ) );

		$html = $this->render( array( 'tab' => 'content' ) );
		$this->assertStringContainsString( 'name="translatable_post_types[]" value="product" checked=\'checked\' aria-describedby="sitechorus-translatable-post-types-help" />', $html );
		$this->assertStringContainsString( self::PRODUCT_NOTE, $html );

		// Unchecked again, the default list is back.
		$form['translatable_post_types'] = array_values( array_diff( $form['translatable_post_types'], array( 'product' ) ) );
		$this->assertSame( $this->saved( 'content' ), $this->submit( 'content', $form ) );
		$this->assertNull( $this->stored()->translatable_post_types );
	}

	public function test_custom_fields_are_translated_copied_or_left_alone_in_one_change(): void {
		$html = $this->render( array( 'tab' => 'content' ) );
		$this->assertStringContainsString( 'search fields of your SEO plugin are always translated.', $html );
		$this->assertStringContainsString( 'name="meta[0][key]"', $html, 'One empty row without JavaScript.' );
		$this->assertStringContainsString( 'name="meta[ROWINDEX][key]"', $html );
		$this->assertStringContainsString( 'data-sitechorus-add-row="sitechorus-fields-template"', $html );

		$this->assertSame(
			$this->saved( 'content' ),
			$this->submit(
				'content',
				array(
					'meta' => array(
						array(
							'key'    => 'subtitle',
							'choice' => 'translate',
						),
						array(
							'key'    => 'sku',
							'choice' => 'copy',
						),
						array(
							'key'    => '',
							'choice' => 'translate',
						),
					),
				)
			)
		);
		$this->assertSame( array( 'subtitle' ), $this->stored()->translatable_meta_keys );
		$this->assertSame( array( 'sku' ), $this->stored()->copied_meta_keys );

		$html = $this->render( array( 'tab' => 'content' ) );
		$this->assertStringContainsString( '<code id="sitechorus-meta-0-key">subtitle</code>', $html );
		$this->assertStringContainsString( 'name="meta[1][choice]" value="copy" checked', $html );
		$this->assertStringContainsString( 'name="meta[2][key]" value=""', $html );

		// Leave alone takes a field out of both lists and remembers the choice.
		$this->assertSame(
			$this->saved( 'content' ),
			$this->submit(
				'content',
				array(
					'meta' => array(
						array(
							'key'    => 'subtitle',
							'choice' => 'copy',
						),
						array(
							'key'    => 'sku',
							'choice' => 'leave',
						),
					),
				)
			)
		);
		$this->assertSame( array(), $this->stored()->translatable_meta_keys );
		$this->assertSame( array( 'subtitle' ), $this->stored()->copied_meta_keys );
		$this->assertSame( array( 'sku' ), $this->stored()->ignored_meta_keys );
		$this->assertStringContainsString( 'name="meta[1][choice]" value="leave" checked', $this->render( array( 'tab' => 'content' ) ) );

		$this->assertNull(
			$this->submit(
				'content',
				array(
					'meta' => array(
						array(
							'key'    => 'subtitle',
							'choice' => 'copy',
						),
						array(
							'key'    => '_wp_page_template',
							'choice' => 'translate',
						),
					),
				)
			)
		);
		$this->assertSame( array( 'subtitle' ), $this->stored()->copied_meta_keys, 'Nothing was saved.' );
		$html = $this->render( array( 'tab' => 'content' ) );
		$this->assert_marked( $html, 'sitechorus-meta-1-key', 'The custom field "_wp_page_template" belongs to WordPress or SiteChorus and cannot be translated.' );
		$this->assertStringContainsString( 'value="_wp_page_template"', $html );
	}

	public function test_rules_from_a_plugins_wpml_settings_show_with_a_note_and_stay_out_of_the_settings(): void {
		$this->store_garden_shop_rules();

		$html = $this->render( array( 'tab' => 'content' ) );
		$this->assertStringContainsString( '<code id="sitechorus-meta-0-key">garden_shop_care</code><input type="hidden" name="meta[0][key]" value="garden_shop_care" /> <span class="sc-muted sc-rule-source">From Garden Shop Extras&#039;s WPML settings</span>', $html );
		$this->assertStringContainsString( 'name="meta[1][choice]" value="copy" checked', $html, 'garden_shop_price is copied, as the file says.' );
		$this->assertStringContainsString( 'name="meta[4][choice]" value="leave" checked', $html, 'garden_shop_views is left alone.' );
		$this->assertMatchesRegularExpression( '/value="garden_product" checked=\'checked\' \/> <span>[^<]+ <span class="sc-muted sc-rule-source">From Garden Shop Extras&#039;s WPML settings<\/span><\/span><\/label>/', $html );

		// Saving the tab as it is shown writes no file rule into the settings.
		$this->assertSame( $this->saved( 'content' ), $this->submit( 'content', $this->tab_form( 'content' ) ) );
		$this->assertSame( array(), $this->stored()->translatable_meta_keys );
		$this->assertSame( array(), $this->stored()->copied_meta_keys );
		$this->assertSame( array(), $this->stored()->ignored_meta_keys );
		$this->assertNull( $this->stored()->translatable_post_types, 'The file\'s type keeps following the defaults.' );

		// Changing a file's rule makes it the person's own.
		$form = $this->tab_form( 'content' );
		$this->assertSame( 'garden_shop_care', $form['meta'][0]['key'] );
		$form['meta'][0]['choice'] = 'leave';
		$form['meta'][1]['choice'] = 'translate';
		$this->assertSame( $this->saved( 'content' ), $this->submit( 'content', $form ) );
		$this->assertSame( array( 'garden_shop_care' ), $this->stored()->ignored_meta_keys );
		$this->assertSame( array( 'garden_shop_price' ), $this->stored()->translatable_meta_keys );
		$this->assertSame( array(), $this->stored()->copied_meta_keys );

		$html = $this->render( array( 'tab' => 'content' ) );
		$this->assertStringContainsString( '<code id="sitechorus-meta-0-key">garden_shop_price</code><input type="hidden" name="meta[0][key]" value="garden_shop_price" /></td>', $html, 'The person\'s own rules come first, without the note.' );
		$this->assertStringContainsString( 'value="garden_shop_care" /></td>', $html );
		$this->assertStringContainsString( 'value="garden_shop_sku" /> <span class="sc-muted sc-rule-source">', $html );
	}

	public function test_sources_save_the_cap_and_test_contacts_the_provider_only_on_click(): void {
		$html = $this->render( array( 'tab' => 'sources' ) );
		$text = $this->text( $html );

		$this->assertSame( 0, $this->ai->checks, 'Showing the sources contacts no provider.' );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertLessThan( strpos( $text, 'Coding agent' ), strpos( $text, 'By hand' ) );
		$this->assertLessThan( strpos( $text, 'WordPress AI' ), strpos( $text, 'Coding agent' ) );
		$this->assertStringContainsString( 'Always available. You translate in the editor or side by side.', $text );
		$this->assertStringContainsString( 'Not checked yet', $text );
		$this->assertStringContainsString( 'Uses the key WordPress holds. SiteChorus never sees it.', $text );
		$this->assertStringContainsString( 'Monthly cap', $text );
		$this->assertStringContainsString( 'In words.', $text );
		$this->assertStringNotContainsString( 'Running paid runs', $text, 'No paid source is ready yet.' );

		$this->assertSame(
			$this->saved( 'sources' ),
			$this->submit(
				'sources',
				array( 'monthly_cap' => array( 'wordpress-ai' => '50000' ) )
			)
		);
		$this->assertSame( 50000, $this->stored()->monthly_cap( 'wordpress-ai' ) );
		$this->assertStringContainsString( 'value="50000"', $this->render( array( 'tab' => 'sources' ) ) );
		$this->assertSame( 0, $this->ai->checks, 'Saving the cap contacts no provider.' );

		$this->assertSame(
			$this->saved( 'sources' ),
			$this->submit(
				'sources',
				array( 'monthly_cap' => array( 'wordpress-ai' => '' ) )
			)
		);
		$this->assertNull( $this->stored()->monthly_cap( 'wordpress-ai' ) );

		$this->assertNull(
			$this->submit(
				'sources',
				array( 'monthly_cap' => array( 'wordpress-ai' => 'lots' ) )
			)
		);
		$html = $this->render( array( 'tab' => 'sources' ) );
		$this->assert_marked( $html, 'sitechorus-source-wordpress-ai-cap', 'Use a whole number, or leave the field empty for no cap.' );
		$this->assertStringContainsString( 'value="lots"', $html );

		// Test: the one action that contacts the provider.
		$this->assertNull(
			$this->submit(
				'sources',
				array(
					'monthly_cap'     => array( 'wordpress-ai' => '1200' ),
					'sitechorus_test' => 'wordpress-ai',
				)
			)
		);
		$this->assertSame( 1, $this->ai->checks );
		$this->assertCount( 1, $this->ai->calls );
		$this->assertNull( $this->stored()->monthly_cap( 'wordpress-ai' ), 'A test saves nothing.' );
		$html = $this->render( array( 'tab' => 'sources' ) );
		$this->assertStringContainsString( 'value="1200"', $html, 'What the person typed stays in the field.' );
		$this->assertStringNotContainsString( 'Nothing was saved', $html );
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'WordPress AI is ready: a short test prompt was answered.', $html );
		$this->assertStringContainsString( 'Ready with the AI provider connected in WordPress.', $html );
		$this->assertStringContainsString( 'Running paid runs', $html, 'A paid source is ready now.' );
		$this->assertStringContainsString( 'For scripts and agents that run unattended.', $html );

		// One Save saves the cap and "Running paid runs" together.
		$this->assertSame(
			$this->saved( 'sources' ),
			$this->submit(
				'sources',
				array(
					'monthly_cap'                        => array( 'wordpress-ai' => '7000' ),
					'run_paid_jobs_without_confirmation_shown' => '1',
					'run_paid_jobs_without_confirmation' => '1',
				)
			)
		);
		$this->assertTrue( $this->stored()->run_paid_jobs_without_confirmation );
		$this->assertSame( 7000, $this->stored()->monthly_cap( 'wordpress-ai' ) );
		$this->assertSame(
			$this->saved( 'sources' ),
			$this->submit(
				'sources',
				array(
					'monthly_cap' => array( 'wordpress-ai' => '7000' ),
					'run_paid_jobs_without_confirmation_shown' => '1',
				)
			)
		);
		$this->assertFalse( $this->stored()->run_paid_jobs_without_confirmation );
		$this->assertSame( 7000, $this->stored()->monthly_cap( 'wordpress-ai' ) );

		// A failed test says what to do, and the card shows the next step.
		$this->ai->text_generation = false;
		$this->assertNull(
			$this->submit(
				'sources',
				array(
					'monthly_cap'     => array( 'wordpress-ai' => '1200' ),
					'sitechorus_test' => 'wordpress-ai',
				)
			)
		);
		$html = $this->render( array( 'tab' => 'sources' ) );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'Connect an AI provider that writes text in WordPress&#039;s AI settings, then test the source again.', $html );
		$this->assertStringNotContainsString( 'Running paid runs', $html );
		$this->assertSame( 2, $this->ai->checks );
	}

	public function test_the_sources_tab_shows_each_state_in_one_place_and_saves_only_what_it_shows(): void {
		$card = static fn ( string $html, string $id ): string => (string) strstr( (string) strstr( $html, 'id="sitechorus-source-' . $id . '-title"' ), '</section>', true );

		// WordPress AI cannot run here, DeepL has no key and UnSpar is not connected: no cap and nothing for the tab's Save.
		$this->ai->available = false;
		$this->ai->version   = '7.1.4';
		$html                = $this->render( array( 'tab' => 'sources' ) );
		$this->assertStringContainsString( '<p class="sc-intro">Set up who and what translates.</p>', $html );
		$this->assertStringNotContainsString( 'sc-settings-save', $html, 'The keys have their own buttons.' );
		$this->assertStringContainsString( 'name="deepl_api_key"', $html );

		// Every card shows its state in a pill at the end of its title row.
		$this->assertStringContainsString( '<div class="sc-row sc-row--between"><h2 id="sitechorus-source-manual-title">By hand</h2><span class="sc-pill sc-pill--connected">Ready</span></div>', $html );
		$this->assertStringContainsString( '<h2 id="sitechorus-source-wordpress-ai-title">WordPress AI</h2><span class="sc-pill sc-pill--hidden">Not set up</span></div><p>WordPress AI is not available on this site.</p>', $html );
		$this->assertStringContainsString( '<h2 id="sitechorus-source-deepl-title">DeepL</h2><span class="sc-pill sc-pill--hidden">Not set up</span>', $html );
		$this->assertStringNotContainsString( 'sc-chip', (string) strstr( $html, 'data-sitechorus-settings="sources"' ) );

		// The coding agent is ready as a source, but the screen says that no tool is connected yet, with the way to connect one.
		$agent = $card( $html, 'agent' );
		$this->assertStringContainsString( '<span class="sc-pill sc-pill--hidden">No tool connected</span>', $agent );
		$this->assertMatchesRegularExpression( '/href="[^"]*tab=tools"[^>]*>Connect a tool</', $agent );
		$this->assertStringNotContainsString( 'Connect it under Connected tools', $agent );
		$this->assertTrue( $this->data( $this->api( 'GET', '/sources/agent' ) )['ready'], 'The API stays as it is.' );

		// WordPress AI ready: its card has a cap, so the intro speaks of caps and the tab has its Save.
		$this->ai->available = true;
		( new SourceChecks() )->store( WordPressAiSource::ID, true );
		$html = $this->render( array( 'tab' => 'sources' ) );
		$this->assertStringContainsString( '<p class="sc-intro">Set up who and what translates, and how much paid services may use each month.</p>', $html );
		$this->assertStringContainsString( 'Monthly cap', $card( $html, 'wordpress-ai' ) );
		$this->assertStringContainsString( 'sc-settings-save', $html );

		// A tool whose tokens have all expired is not connected any more.
		global $wpdb;
		( new TokenIssuer() )->create_personal( $this->admin, 'Old script', array( 'read' ), 30, Actor::user( $this->admin ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %s', $wpdb->prefix . 'sitechorus_oauth_connections', gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lets the token expire.
		$this->assertStringContainsString( '<span class="sc-pill sc-pill--hidden">No tool connected</span>', $card( $this->render( array( 'tab' => 'sources' ) ), 'agent' ) );

		// A connected tool makes the coding agent ready.
		( new TokenIssuer() )->create_personal( $this->admin, 'Claude Code', array( 'read', 'write', 'translate' ), 30, Actor::user( $this->admin ) );
		$agent = $card( $this->render( array( 'tab' => 'sources' ) ), 'agent' );
		$this->assertStringContainsString( '<span class="sc-pill sc-pill--connected">Ready</span>', $agent );
		$this->assertStringNotContainsString( 'Connect a tool', $agent );
	}

	public function test_a_source_that_cannot_run_shows_only_its_reason(): void {
		$this->submit( 'sources', array( 'monthly_cap' => array( 'wordpress-ai' => '900' ) ) );
		$this->ai->available = false;

		// Before WordPress 7.0 the card asks for the update; on 7.0 and later without the AI client an update would not help.
		foreach ( array(
			'6.9.11' => 'Update WordPress to version 7.0 or later to use WordPress AI.',
			'7.1.4'  => 'WordPress AI is not available on this site.',
		) as $version => $sentence ) {
			$this->ai->version = $version;
			$html              = $this->render( array( 'tab' => 'sources' ) );
			$card              = (string) strstr( (string) strstr( $html, 'id="sitechorus-source-wordpress-ai-title"' ), '</section>', true );

			$this->assertStringContainsString( $sentence, $card, $version );
			$this->assertStringNotContainsString( 'Monthly cap', $card );
			$this->assertStringNotContainsString( 'Keep translations up to date automatically', $card );
			$this->assertStringNotContainsString( 'name="sitechorus_test"', $card );
			$this->assertStringNotContainsString( 'Uses the key WordPress holds', $card );
			$this->assertStringNotContainsString( 'Open WordPress AI settings', $card, 'No setting changes it.' );
		}

		$this->assertStringNotContainsString( 'Update WordPress', $card );

		// Saving the tab as it is shown leaves its cap alone.
		$this->assertSame( $this->saved( 'sources' ), $this->submit( 'sources', $this->tab_form( 'sources' ) ) );
		$this->assertSame( 900, $this->stored()->monthly_cap( 'wordpress-ai' ) );
	}

	public function test_deleting_data_with_the_plugin_is_one_switch(): void {
		$html = $this->render( array( 'tab' => 'privacy' ) );
		$text = $this->text( $html );
		$this->assertStringContainsString( 'What SiteChorus stores', $html );
		$this->assertStringContainsString( 'href="https://www.sitechorus.com/docs/"', $html );
		$this->assertStringContainsString( 'Translations stay as normal pages. Only SiteChorus&#039;s own tables, settings and links between versions are deleted.', $html );
		$this->assertStringContainsString( 'kept only in a form that cannot be turned back', $text );
		$this->assertStringNotContainsString( 'fingerprint', $text );
		$this->assertSame( 1, substr_count( $html, 'type="checkbox"' ), 'One switch for one setting.' );
		$this->assertStringNotContainsString( 'confirm_delete_data', $html );

		$this->assertSame( $this->saved( 'privacy' ), $this->submit( 'privacy', array( 'delete_data_on_uninstall' => '1' ) ) );
		$this->assertTrue( $this->stored()->delete_data_on_uninstall );
		$this->assertStringContainsString( 'id="sitechorus-delete-data-on-uninstall" name="delete_data_on_uninstall" value="1" checked', $this->render( array( 'tab' => 'privacy' ) ) );

		$this->assertSame( $this->saved( 'privacy' ), $this->submit( 'privacy', array() ) );
		$this->assertFalse( $this->stored()->delete_data_on_uninstall );
	}

	public function test_how_long_records_are_kept_is_chosen_on_the_tab_and_saved_with_it(): void {
		$html = $this->render( array( 'tab' => 'privacy' ) );
		$text = $this->text( $html );

		// Between the export and what happens when the plugin is deleted, in the tab's form.
		$at     = array_map( static fn ( string $title ): int|false => strpos( $text, $title ), array( 'What SiteChorus stores', 'Download the export', 'Keep activity for', 'Keep old change records for', 'When the plugin is deleted' ) );
		$sorted = $at;
		sort( $sorted );
		$this->assertNotContains( false, $at );
		$this->assertSame( $sorted, $at, 'The cards come in this order.' );
		$this->assertSame( 2, substr_count( $html, '<form' ), 'The tab\'s settings, and the export\'s button.' );
		$this->assertStringContainsString( 'What SiteChorus keeps on this site, for how long, and what happens to it when the plugin is deleted.', $text );

		// The card's title names each select; its label is there for screen readers.
		$this->assertStringContainsString( '<label class="screen-reader-text" for="sitechorus-keep-activity">Keep activity for</label>', $html );
		$this->assertStringContainsString( '<label class="screen-reader-text" for="sitechorus-keep-old-change-records">Keep old change records for</label>', $html );
		$this->assertMatchesRegularExpression( '/<select id="sitechorus-keep-activity" name="keep_activity"[^>]*aria-describedby="sitechorus-keep-activity-help"/', $html );
		$this->assertStringContainsString( '<option value="90_days">90 days</option><option value="1_year" selected=\'selected\'>1 year</option><option value="2_years">2 years</option><option value="forever">Forever</option>', $html );
		$this->assertStringContainsString( 'Older entries are deleted once a day.', $text );
		$this->assertMatchesRegularExpression( '/<select id="sitechorus-keep-old-change-records" name="keep_old_change_records"/', $html );
		$this->assertStringContainsString( '<option value="3_months">3 months</option><option value="1_year" selected=\'selected\'>1 year</option><option value="forever">Forever</option>', $html );
		$this->assertStringContainsString( 'SiteChorus keeps a copy of each translation\'s original as it was when the translation was last brought up to date, to show what changed since. This is about older copies; the current one is always kept.', $text );

		// The tab's Save saves both with the switch; the form as shown changes nothing.
		$this->assertSame(
			$this->saved( 'privacy' ),
			$this->submit(
				'privacy',
				array(
					'keep_activity'            => '2_years',
					'keep_old_change_records'  => '3_months',
					'delete_data_on_uninstall' => '1',
				)
			)
		);
		$this->assertSame( array( '2_years', '3_months', true ), array( $this->stored()->keep_activity, $this->stored()->keep_old_change_records, $this->stored()->delete_data_on_uninstall ) );
		$html = $this->render( array( 'tab' => 'privacy' ) );
		$this->assertStringContainsString( '<option value="2_years" selected=\'selected\'>2 years</option>', $html );
		$this->assertStringContainsString( '<option value="3_months" selected=\'selected\'>3 months</option>', $html );

		$before = $this->stored()->to_array();
		$this->assertSame( $this->saved( 'privacy' ), $this->submit( 'privacy', $this->tab_form( 'privacy' ) ) );
		$this->assertSame( $before, $this->stored()->to_array() );

		// A value the select does not offer is refused at its field, and nothing is saved.
		$this->assertNull(
			$this->submit(
				'privacy',
				array(
					'keep_activity'           => '6_months',
					'keep_old_change_records' => 'forever',
				)
			)
		);
		$html = $this->render( array( 'tab' => 'privacy' ) );
		$this->assert_marked( $html, 'sitechorus-keep-activity', 'Choose how long activity is kept: one of 90_days, 1_year, 2_years, forever.' );
		$this->assertStringContainsString( '<option value="forever" selected=\'selected\'>Forever</option></select>', $html, 'What was sent is shown again.' );
		$this->assertSame( array( '2_years', '3_months' ), array( $this->stored()->keep_activity, $this->stored()->keep_old_change_records ) );
	}

	public function test_the_export_is_a_button_of_its_own_next_to_the_tabs_settings(): void {
		$queries = 0;
		$count   = static function ( string $query ) use ( &$queries ): string {
			$queries += str_contains( $query, '_sitechorus_left_untranslated' ) ? 1 : 0;
			return $query;
		};

		add_filter( 'query', $count );
		$html = $this->render( array( 'tab' => 'privacy' ) );
		remove_filter( 'query', $count );
		$this->assertSame( 0, $queries, 'Opening the tab does not build the export.' );

		$this->assertSame( 1, preg_match( '#<section[^>]*aria-labelledby="sitechorus-settings-export-title".*?</section>#s', $html, $found ) );
		$card = $found[0];
		$text = $this->text( $card );
		$this->assertStringContainsString( 'Download what SiteChorus knows about your content as JSON: your languages, which pages are translations of each other and where they came from, the choices you made, translated texts and settings.', $text );
		$this->assertStringContainsString( 'Your pages, menus and images themselves are in WordPress\'s own export, under Tools → Export. Keys, passwords and the sign-ins of connected tools are never in this file. Runs, activity and change records are not in it either.', $text );

		// A form that posts by itself, with its nonce, and closed before the tab's settings begin.
		$this->assertStringContainsString( '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"', $card );
		$this->assertStringContainsString( '<input type="hidden" name="action" value="' . ExportDownload::ACTION . '"', $card );
		$this->assertStringContainsString( 'name="' . ExportDownload::NONCE_FIELD . '"', $card );
		$this->assertStringContainsString( '</form>', $card );
		$this->assertMatchesRegularExpression( '#<button type="submit" class="button"[^>]*>Download the export</button>#', $card );
		$this->assertLessThan( strpos( $html, 'sc-settings-form' ), strpos( $html, $card ) );
		$this->assertArrayNotHasKey( 'action', $this->tab_form( 'privacy' ) );

		// The footer names the command and the route.
		$this->assertStringContainsString( 'wp sitechorus export', $this->text( $html ) );
		$this->assertStringContainsString( 'GET /wp-json/sitechorus/v1/export', $this->text( $html ) );
	}

	public function test_a_tab_with_a_wrong_nonce_is_refused(): void {
		$_GET     = array(
			'page' => SettingsScreen::PAGE,
			'tab'  => 'general',
		);
		$_POST    = array(
			SettingsForm::nonce_field( 'general' ) => 'wrong',
			'roles_listed'                         => array( 'editor' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.

		$this->expectException( WPDieException::class );
		SettingsScreen::handle();
	}

	public function test_people_who_only_translate_see_connected_tools_and_nothing_else(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertTrue( current_user_can( Capabilities::TRANSLATE ) );
		$this->assertFalse( current_user_can( Capabilities::MANAGE ) );

		$html = $this->render();
		$text = $this->text( $html );
		$this->assertStringNotContainsString( 'class="sc-tabs"', $html );
		$this->assertStringContainsString( 'data-sitechorus-settings="tools"', $html );
		$this->assertStringContainsString( 'Your tools', $text );
		$this->assertStringContainsString( 'Create a personal access token', $text );
		$this->assertStringNotContainsString( 'Everyone\'s tools', $text );
		$this->assertStringNotContainsString( 'Registered tools', $text );
		$this->assertStringContainsString( 'data-sitechorus-settings="tools"', $this->render( array( 'tab' => 'tools' ) ) );

		foreach ( array_diff( SettingsScreen::TABS, array( 'tools' ) ) as $tab ) {
			try {
				$this->render( array( 'tab' => $tab ) );
				$this->fail( "The {$tab} tab is refused." );
			} catch ( WPDieException $refusal ) {
				$this->assertStringContainsString( 'You do not have permission', $refusal->getMessage() );
			}
		}

		// A post of a tab for people who manage is refused, and changes nothing.
		try {
			$this->submit( 'general', $this->roles_form( array( 'editor' => array( 'manage' => true ) ) ), true, 'tools' );
			$this->fail( 'The roles card is refused.' );
		} catch ( WPDieException $refusal ) {
			$this->assertStringContainsString( 'You do not have permission', $refusal->getMessage() );
		}

		$this->assertNull( $this->stored()->roles );
		$this->assertFalse( get_role( 'editor' )->has_cap( Capabilities::MANAGE ) );

		$this->expectException( WPDieException::class );
		$this->submit( 'privacy', array( 'delete_data_on_uninstall' => '1' ), true, 'tools' );
	}

	public function test_connected_tools_show_own_tools_to_everyone_and_everyones_to_managers(): void {
		$translator = $this->translator();
		$this->device_login( $translator );
		$this->device_login( $this->admin );
		$client = $this->data(
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name' => 'Agent "x"',
					'grant_types' => array( Clients::GRANT_DEVICE_CODE ),
				)
			)
		);

		wp_set_current_user( $translator );
		$html = $this->render();
		$this->assertSame( 1, substr_count( $html, 'name="sitechorus_disconnect"' ), 'Only their own tool.' );
		$this->assertStringContainsString( 'form="sitechorus-disconnect-form" name="sitechorus_disconnect"', $html );
		$this->assertStringContainsString( '<form id="sitechorus-disconnect-form" method="post" action="' . esc_url( SettingsScreen::url( array( 'tab' => 'tools' ) ) ) . '">', $html );
		$this->assertStringNotContainsString( 'name="sitechorus_remove_client"', $html );
		$this->assertStringContainsString( 'GET /wp-json/sitechorus/v1/connections', $html );

		wp_set_current_user( $this->admin );
		$html = $this->render( array( 'tab' => 'tools' ) );
		$text = $this->text( $html );
		$this->assertStringContainsString( 'Everyone\'s tools', $text );
		$this->assertStringContainsString( 'Registered tools', $text );
		$this->assertStringContainsString( get_userdata( $translator )->display_name, $text );
		$this->assertSame( 3, substr_count( $html, 'name="sitechorus_disconnect"' ), 'Their own in Your tools, both in Everyone\'s tools.' );
		$this->assertStringContainsString( 'Built in', $text );
		$this->assertStringContainsString( 'Agent &quot;x&quot;', $html );
		$this->assertStringContainsString( 'name="sitechorus_remove_client" value="' . $client['client_id'] . '"', $html );
		$this->assertStringContainsString( 'Disconnect<span class="screen-reader-text"> Laptop</span>', $html );

		// Disconnecting their own tool from the tab.
		wp_set_current_user( $translator );
		$this->assertSame( 1, preg_match( '/name="sitechorus_disconnect" value="([0-9A-Z]{26})"/', $this->render(), $own ) );
		$this->assertSame(
			SettingsScreen::url(
				array(
					'tab'    => 'tools',
					'notice' => 'disconnected',
				)
			),
			$this->submit_own_tools( array( 'sitechorus_disconnect' => $own[1] ) )
		);
		$this->assertStringContainsString( 'No tools are connected.', $this->render() );
		$this->assertStringContainsString( 'Disconnected. The tool can no longer use the account.', $this->render( array( 'notice' => 'disconnected' ) ) );

		// Someone else's tool is not found for them.
		wp_set_current_user( $this->admin );
		$this->assertSame( 1, preg_match( '/form="sitechorus-disconnect-form" name="sitechorus_disconnect" value="([0-9A-Z]{26})"/', $this->render( array( 'tab' => 'tools' ) ), $admins ) );
		wp_set_current_user( $translator );
		$this->assertNull( $this->submit_own_tools( array( 'sitechorus_disconnect' => $admins[1] ) ) );
		$this->assertStringContainsString( 'There is no connection with this ID.', $this->render() );
	}

	public function test_no_tools_shows_the_login_command(): void {
		$text = $this->text( $this->render( array( 'tab' => 'tools' ) ) );

		$this->assertStringContainsString( 'No tools are connected.', $text );
		$this->assertStringContainsString( 'Run sitechorus login ' . home_url() . ' in a terminal to connect the command-line tool.', $text );
		$this->assertStringContainsString( '<code>sitechorus login ' . esc_html( home_url() ) . '</code>', $this->render( array( 'tab' => 'tools' ) ) );
	}

	public function test_a_new_token_is_shown_once_in_the_same_section_as_on_the_profile(): void {
		$translator = $this->translator();
		wp_set_current_user( $translator );

		$this->assertNull(
			$this->submit_own_tools(
				array(
					'sitechorus_create_token' => '1',
					'sitechorus_token_name'   => 'Deploy "main"',
					'sitechorus_token_days'   => '30',
					'sitechorus_scopes'       => array( 'read' ),
				)
			)
		);

		$tab = $this->render( array( 'tab' => 'tools' ) );
		$this->assertSame( 1, preg_match( '/<input type="text" id="sitechorus-new-token" class="sitechorus-token code" readonly="readonly"[^>]* value="(sc_pat_[A-Za-z0-9_-]{43})"/', $tab, $token ) );
		$this->assertSame( 1, substr_count( $tab, $token[1] ), 'The token is in the page once.' );
		$this->assertStringContainsString( 'sc-callout sc-callout--ok', $tab );
		$this->assertStringNotContainsString( 'sc-callout--bad', $tab );
		$this->assertStringContainsString( 'Copy it now. SiteChorus cannot show it again.', $tab );
		$this->assertStringContainsString( 'data-sitechorus-copy="sitechorus-new-token"', $tab );
		$this->assertStringContainsString( 'Deploy &quot;main&quot;', $tab );

		// The profile draws the same section from the same state.
		wp_set_current_user( $translator );
		ob_start();
		ProfileConnections::render();
		$profile = (string) ob_get_clean();

		$this->assertStringContainsString( 'SiteChorus connected tools', $profile );
		$this->assertSame( 1, preg_match( '#<div class="sc-callout sc-callout--ok sitechorus-new-token".*?</section>\s*<section.*?</section>#s', $tab, $in_tab ) );
		$this->assertSame( 1, preg_match( '#<div class="sc-callout sc-callout--ok sitechorus-new-token".*?</section>\s*<section.*?</section>#s', $profile, $on_profile ) );
		$this->assertSame( $in_tab[0], $on_profile[0] );
		$this->assertSame( 200, $this->bearer( $token[1], 'GET', '/me' )->get_status() );
		wp_set_current_user( $translator );

		// The next page load lists the token and never shows it again.
		SettingsScreen::handle();
		$later = $this->render( array( 'tab' => 'tools' ) );
		$this->assertStringNotContainsString( $token[1], $later );
		$this->assertStringNotContainsString( 'Copy it now.', $later );
		$this->assertStringContainsString( 'Personal access token', $later );

		// A refused token marks the field and keeps what was typed.
		$this->assertNull(
			$this->submit_own_tools(
				array(
					'sitechorus_create_token' => '1',
					'sitechorus_token_name'   => 'No permissions',
					'sitechorus_token_days'   => '90',
				)
			)
		);
		$html = $this->render( array( 'tab' => 'tools' ) );
		$this->assertStringContainsString( 'value="No permissions"', $html );
		$this->assertStringContainsString( '<p class="sc-error" id="sitechorus-scopes-error">Choose at least one permission, and only permissions you have yourself.</p>', $html );
		$this->assertStringNotContainsString( 'sc_pat_', $html );
	}
}
