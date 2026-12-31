<?php
/**
 * The SEO check in wp-admin.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\SeoCheckFindings;
use SiteChorus\Seo\SeoCheckState;
use SiteChorus\Support\ServiceError;

/**
 * "Search engines" (`ux.md` 5.19): the Overview's side card with the last
 * check in one sentence, and the screen behind it
 * (`admin.php?page=sitechorus&view=seo-check`) with every finding and its
 * next step. For people who may translate. Server-rendered; works without
 * JavaScript: "Check now" and "Check again" post a form, and "Refresh"
 * loads the screen again while a check runs. With it, the script follows
 * the check and puts the new result in place of the marked part.
 *
 * It shows what `Seo\SeoCheck` stored, the check of `GET /seo/check` and
 * `wp sitechorus seo check`; looking at it starts none. A check has no
 * user, so the stored links are for everyone: the screen shows each one
 * only to people who may open it. A check that stopped before its end
 * says so above the last result, with "Check again"; a start that is
 * refused because WordPress's background tasks are not ready shows the
 * refusal and the WP-CLI command that checks without them.
 *
 * @phpstan-import-type View from SeoCheck
 * @phpstan-import-type Finding from SeoCheckFindings
 * @phpstan-import-type Item from SeoCheckFindings
 */
final class SeoCheckScreen {

	public const VIEW = 'seo-check';

	private const NONCE_ACTION = 'sitechorus_seo_check';
	private const NONCE_FIELD  = 'sitechorus_seo_check_nonce';

	/**
	 * Findings whose link opens a language's launch, a language's page or
	 * SiteChorus's settings, for people who manage SiteChorus.
	 */
	private const MANAGED = array(
		SeoCheckFindings::X_DEFAULT_MISSING,
		SeoCheckFindings::X_DEFAULT_HIDDEN,
		SeoCheckFindings::EDITION_HIDDEN,
		SeoCheckFindings::HIDDEN_LANGUAGE_LINKED,
		SeoCheckFindings::MARKET_CURRENCY_UNUSUAL,
		SeoCheckFindings::MARKET_PAGES_NO_KINDS,
		SeoCheckFindings::MARKET_PAGES_NO_SOURCE,
	);

	/**
	 * Findings whose action names its subject itself ("Edit German
	 * (Austria)", "Choose kinds of pages"), so screen readers get no
	 * language after it.
	 */
	private const NAMED_ACTIONS = array(
		SeoCheckFindings::X_DEFAULT_HIDDEN,
		SeoCheckFindings::MARKET_CURRENCY_UNUSUAL,
		SeoCheckFindings::MARKET_PAGES_NO_KINDS,
		SeoCheckFindings::MARKET_PAGES_NO_SOURCE,
	);

	/**
	 * Findings whose command lists every one of their pages or images.
	 */
	private const LISTED = array(
		SeoCheckFindings::IMAGES_ALT_MISSING,
		SeoCheckFindings::IMAGES_VERSION_MISSING,
		SeoCheckFindings::TITLES_SHARED,
	);

	/**
	 * Why "Check now" or "Check again" started nothing in this request.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * The screen's address.
	 *
	 * @return string
	 */
	public static function url(): string {
		return Screens::url( Screens::OVERVIEW, array( 'view' => self::VIEW ) );
	}

	/**
	 * Handle "Check now" and "Check again". Checks the nonce and the
	 * capability before it starts anything.
	 *
	 * @return string|null Address to redirect to, null when nothing was posted here or the start was refused, which the screen then shows.
	 */
	public static function handle(): ?string {
		self::$error = null;

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			self::refuse();
		}

		try {
			// One that is queued or running goes on; the screen shows it either way.
			( new SeoCheck() )->request( Actor::current(), false );
		} catch ( ServiceError $error ) {
			self::$error = $error;
			return null;
		}

		return self::url();
	}

	/**
	 * The Overview's side card, once the site has a language besides the
	 * main one: the last check in one sentence and the way to its screen.
	 * Reads the stored check only.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	public static function render_card( EditionRegistry $registry ): void {
		if ( ! current_user_can( Capabilities::TRANSLATE ) || count( $registry->all() ) < 2 ) {
			return;
		}

		$view = ( new SeoCheck() )->read( Actor::current() );

		Ui::padded_card_start( __( 'Search engines', 'sitechorus' ), 'sitechorus-seo-card-title' );
		echo '<p>' . esc_html(
			match ( $view['status'] ) {
				SeoCheck::NEVER => __( 'Not checked yet.', 'sitechorus' ),
				// The card does not follow the check, so it names no numbers.
				SeoCheckState::QUEUED, SeoCheckState::RUNNING => __( 'Checking your pages…', 'sitechorus' ),
				// The card shows no findings, so it does not say from when they are.
				SeoCheckState::FAILED => SeoCheck::failed_sentence( null ),
				default => $view['sentence'],
			}
		) . '</p>';
		echo '<div class="sc-row">';
		Ui::link( self::url(), __( 'Open the check', 'sitechorus' ), 'link' );
		echo '</div>';
		Ui::card_end();
	}

	/**
	 * Render the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			self::refuse();
		}

		// While a check runs, opening the screen keeps it going, as reading it over the API does.
		$view = ( new SeoCheck() )->follow( Actor::current() );

		Ui::page_start(
			__( 'Search engines', 'sitechorus' ),
			array(
				'back'       => Screens::url( Screens::OVERVIEW ),
				'back_label' => __( 'Overview', 'sitechorus' ),
				'intro'      => null === SeoPlugins::active()
					? __( 'What search engines may get wrong about your languages, from what SiteChorus stores. Checking changes nothing.', 'sitechorus' )
					: __( 'What search engines may get wrong about your languages, from what SiteChorus and your SEO plugin store. Checking changes nothing.', 'sitechorus' ),
			)
		);

		if ( null !== self::$error ) {
			self::render_refusal( self::$error );
			self::$error = null;
		}

		// The script replaces this part once the check it follows is done.
		echo '<div class="sc-stack" data-sitechorus-seo-check="' . esc_attr( $view['status'] ) . '">';
		self::render_state( $view );
		self::render_findings( $view );
		echo '</div>';

		Ui::page_end( array( SeoCheck::CHECK_AGAIN ), array( 'GET /wp-json/sitechorus/v1/seo/check' ) );
	}

	/**
	 * Why "Check now" or "Check again" started nothing, and, when WordPress's
	 * background tasks are not ready, the command that checks without them.
	 *
	 * @param ServiceError $error The refusal.
	 */
	private static function render_refusal( ServiceError $error ): void {
		echo '<div class="notice notice-error sitechorus-notice"><p>' . esc_html( $error->getMessage() ) . '</p>';

		if ( SeoCheck::UNAVAILABLE === $error->error_code ) {
			echo '<p>' . esc_html__( 'Check from the server\'s command line instead, which needs no background tasks:', 'sitechorus' ) . ' ';
			self::render_command( SeoCheck::CHECK_AGAIN );
			echo '</p>';
		}

		echo '</div>';
	}

	/**
	 * The check in one sentence with its one button, or its progress.
	 *
	 * @param array $view The check.
	 * @phpstan-param View $view
	 */
	private static function render_state( array $view ): void {
		echo '<section class="sc-card sc-card--pad" aria-labelledby="sitechorus-seo-state-title"><h2 id="sitechorus-seo-state-title" class="screen-reader-text">' . esc_html__( 'The check', 'sitechorus' ) . '</h2>';

		if ( self::is_running( $view ) ) {
			echo '<div class="sc-callout sc-callout--info"><p><span class="sc-spin" aria-hidden="true"></span> <span data-sitechorus-progress>' . esc_html( $view['sentence'] ) . '</span></p>';
			echo '<div class="sc-row" data-sitechorus-no-js><a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Refresh', 'sitechorus' ) . '</a></div></div>';
		} elseif ( SeoCheckState::FAILED === $view['status'] ) {
			// The findings below say from when they are, as while a check runs.
			echo '<div class="sc-callout sc-callout--warn"><p>' . esc_html( SeoCheck::failed_sentence( null ) ) . ' ' . esc_html( $view['next_step']['text'] ?? '' ) . '</p>';
			echo '<div class="sc-row">';
			Ui::button_form( self::url(), self::NONCE_ACTION, self::NONCE_FIELD, array(), __( 'Check again', 'sitechorus' ), 'primary' );
			echo '</div></div>';
		} else {
			$never    = null === $view['checked_at'];
			$problems = $view['counts']['error'] + $view['counts']['warning'] > 0;

			echo '<div class="sc-row"><p>';
			echo esc_html(
				$problems && ! $never
					/* translators: %s: When, such as "today at 09:12" or "on 12 December 2026 at 09:12". */
					? sprintf( __( 'Checked %s.', 'sitechorus' ), SeoCheck::when( $view['checked_at'] ) )
					: $view['sentence']
			);
			echo '</p>';
			Ui::button_form( self::url(), self::NONCE_ACTION, self::NONCE_FIELD, array(), $never ? __( 'Check now', 'sitechorus' ) : __( 'Check again', 'sitechorus' ), $never ? 'primary' : 'secondary' );
			echo '</div>';
		}//end if

		echo '</section>';
	}

	/**
	 * The findings in up to three cards, the most urgent first.
	 *
	 * @param array $view The check.
	 * @phpstan-param View $view
	 */
	private static function render_findings( array $view ): void {
		$findings = $view['findings'] ?? array();

		if ( array() === $findings ) {
			return;
		}

		if ( ( self::is_running( $view ) || SeoCheckState::FAILED === $view['status'] ) && null !== $view['checked_at'] ) {
			echo '<p class="sc-muted sc-seo-earlier">' . esc_html( SeoCheck::earlier_sentence( $view['checked_at'] ) ) . '</p>';
		}

		self::load_items( $findings );

		foreach ( array(
			SeoCheckFindings::ERROR   => __( 'Problems', 'sitechorus' ),
			SeoCheckFindings::WARNING => __( 'Worth a look', 'sitechorus' ),
			SeoCheckFindings::NOTICE  => __( 'Good to know', 'sitechorus' ),
		) as $severity => $title ) {
			$group = array_filter( $findings, static fn ( array $finding ): bool => $severity === $finding['severity'] );

			if ( array() === $group ) {
				continue;
			}

			Ui::card_start( $title, 'sitechorus-seo-' . $severity . '-title' );
			// Under 782 px each row's action goes under its sentence (sc-attention-list).
			echo '<ul class="sc-list sc-attention-list sc-seo-findings" aria-labelledby="' . esc_attr( 'sitechorus-seo-' . $severity . '-title' ) . '">';

			foreach ( $group as $finding ) {
				self::render_finding( $finding );
			}

			echo '</ul>';
			Ui::card_end();
		}
	}

	/**
	 * One finding: what it is, what to do, its language and source, the
	 * pages it is about and one action.
	 *
	 * @param array $finding Finding.
	 * @phpstan-param Finding $finding
	 */
	private static function render_finding( array $finding ): void {
		$source = self::source( $finding['source'] );

		echo '<li><div><div class="sc-list-title">' . esc_html( $finding['message'] ) . '</div>';
		echo '<p class="sc-seo-step">' . esc_html( $finding['next_step']['text'] ) . '</p>';
		echo '<div class="sc-list-meta">';

		if ( null !== $finding['edition'] ) {
			Ui::pill( 'main', Labels::language( $finding['edition'] ) );
		}

		if ( '' !== $source ) {
			echo '<span>' . esc_html( $source ) . '</span>';
		}

		echo '</div>';
		self::render_items( $finding );
		echo '</div><div>';
		self::render_action( $finding );
		echo '</div></li>';
	}

	/**
	 * The finding's one action: the next step's link, for people who may
	 * open it, or its command when there is no page to open.
	 *
	 * @param array $finding Finding.
	 * @phpstan-param Finding $finding
	 */
	private static function render_action( array $finding ): void {
		$code = $finding['code'];
		$step = $finding['next_step'];

		if ( ! isset( $step['link'] ) ) {
			// "Check again" is on this screen already.
			if ( isset( $step['wp_cli'] ) && SeoCheckFindings::INDEX_BUILDING !== $code ) {
				self::render_command( $step['wp_cli'] );
			}

			return;
		}

		[ 'label' => $label, 'url' => $url ] = $step['link'];

		// Opens the first page or image, for people who may edit it.
		if ( in_array( $code, SeoCheckFindings::OPENS_FIRST, true ) ) {
			$first = $finding['items'][0] ?? null;

			if ( null !== $first && self::may_edit( $first ) ) {
				Ui::link( $url, $label, 'secondary', self::title( $first ) );
			}

			return;
		}

		if ( ( in_array( $code, self::MANAGED, true ) && ! current_user_can( Capabilities::MANAGE ) ) || ( SeoCheckFindings::SITE_NOT_PUBLIC === $code && ! current_user_can( 'manage_options' ) ) ) {
			return;
		}

		// Names the language of "Go live" and "Translate the image texts"; "Choose a language" is about another one, and "Edit German (Austria)" names its own.
		$language = null === $finding['edition'] || in_array( $code, self::NAMED_ACTIONS, true ) ? '' : Labels::language( $finding['edition'] );

		if ( SeoCheckFindings::IMAGES_ALT_MISSING === $code && null !== $finding['edition'] ) {
			// The Translate dialog with exactly these images, as under the Overview's coverage.
			TranslateButton::render( $label, TranslateRequest::missing_media( array( $finding['edition'] ) ), 'secondary', '', $language );
			return;
		}

		// An explanation on the website opens in a second tab.
		Ui::link( $url, $label, 'secondary', $language, false, ! str_starts_with( $url, admin_url() ) );
	}

	/**
	 * The pages or images a finding is about, behind a closed disclosure,
	 * each linked to its edit screen when the reader may edit it.
	 *
	 * @param array $finding Finding.
	 * @phpstan-param Finding $finding
	 */
	private static function render_items( array $finding ): void {
		if ( array() === $finding['items'] ) {
			return;
		}

		$is_titles = SeoCheckFindings::TITLES_SHARED === $finding['code'];
		$is_image  = SeoCheckFindings::MEDIA === $finding['items'][0]['kind'];
		$count     = $finding['count'];

		Ui::disclosure_start(
			'seo-' . $finding['code'] . '-' . ( $finding['edition'] ?? 'site' ),
			match ( true ) {
				$is_titles  => __( 'Show the pages', 'sitechorus' ),
				1 === $count => $is_image ? __( 'Show the image', 'sitechorus' ) : __( 'Show the page', 'sitechorus' ),
				$is_image   => sprintf(
					/* translators: %s: Number of images. */
					_n( 'Show the %s image', 'Show the %s images', $count, 'sitechorus' ),
					number_format_i18n( $count )
				),
				default     => sprintf(
					/* translators: %s: Number of pages. */
					_n( 'Show the %s page', 'Show the %s pages', $count, 'sitechorus' ),
					number_format_i18n( $count )
				),
			}
		);
		echo '<ul class="ul-disc">';

		foreach ( $finding['items'] as $item ) {
			$title = self::title( $item );

			echo '<li>' . ( self::may_edit( $item ) ? '<a href="' . esc_url( SeoCheckFindings::edit_url( $item ) ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) );

			if ( $is_titles && null !== $item['url'] ) {
				// Pages with one title differ by their address.
				echo ' <span class="sc-muted">' . esc_html( Labels::readable_address( urldecode( $item['url'] ) ) ) . '</span>';
			}

			echo '</li>';
		}

		echo '</ul>';

		// Titles are counted, not their pages: those of the first ones are listed.
		$left = $count - ( $is_titles ? count( array_unique( array_map( static fn ( array $item ): string => mb_strtolower( trim( $item['title'] ) ), $finding['items'] ) ) ) : count( $finding['items'] ) );

		if ( $left > 0 ) {
			self::render_left( $finding, $left, $is_titles );
		}

		Ui::disclosure_end();
	}

	/**
	 * How many of a finding's pages are not listed, and how to find them.
	 *
	 * @param array $finding   Finding.
	 * @phpstan-param Finding $finding
	 * @param int   $left      How many are not listed.
	 * @param bool  $is_titles Whether titles are counted.
	 */
	private static function render_left( array $finding, int $left, bool $is_titles ): void {
		$number = number_format_i18n( $left );

		echo '<p>';

		if ( in_array( $finding['code'], self::LISTED, true ) && isset( $finding['next_step']['wp_cli'] ) ) {
			echo esc_html(
				$is_titles
					/* translators: %s: Number of titles not listed. A command that lists them follows. */
					? sprintf( _n( 'and %s more title:', 'and %s more titles:', $left, 'sitechorus' ), $number )
					/* translators: %s: Number of images not listed. A command that lists them follows. */
					: sprintf( _n( 'and %s more:', 'and %s more:', $left, 'sitechorus' ), $number )
			) . ' ';
			self::render_command( $finding['next_step']['wp_cli'] );
		} else {
			/* translators: %s: Number of pages not listed. A command that checks again follows. */
			echo esc_html( sprintf( _n( 'and %s more. Once these are fixed, check again for the next ones:', 'and %s more. Once these are fixed, check again for the next ones:', $left, 'sitechorus' ), $number ) ) . ' ';
			self::render_command( 'wp sitechorus seo check --again' );
		}

		echo '</p>';
	}

	/**
	 * A command to copy.
	 *
	 * @param string $command Command.
	 */
	private static function render_command( string $command ): void {
		echo '<code>' . esc_html( $command ) . '</code>';
	}

	/**
	 * An object's title as the check stored it, or what stands in for an
	 * empty one.
	 *
	 * @param array $item Object.
	 * @phpstan-param Item $item
	 * @return string
	 */
	private static function title( array $item ): string {
		return '' === $item['title'] ? ( new ObjectRef( ObjectRef::TERM === $item['kind'] ? ObjectRef::TERM : ObjectRef::POST, $item['id'] ) )->label() : $item['title'];
	}

	/**
	 * Where a finding's fact comes from, in words.
	 *
	 * @param string $source Source.
	 * @return string
	 */
	private static function source( string $source ): string {
		$plugin = SeoPlugins::active();

		return match ( $source ) {
			SeoCheckFindings::WORDPRESS       => __( 'From WordPress\'s settings', 'sitechorus' ),
			SeoCheckFindings::SETTINGS        => __( 'From your SiteChorus settings', 'sitechorus' ),
			SeoCheckFindings::LANGUAGES       => __( 'From your languages', 'sitechorus' ),
			/* translators: %s: SEO plugin name. */
			SeoCheckFindings::SEO_PLUGIN      => null === $plugin ? __( 'From your SEO plugin', 'sitechorus' ) : sprintf( __( 'From %s', 'sitechorus' ), $plugin->name() ),
			SeoCheckFindings::LINK_INDEX      => __( 'From the links SiteChorus found in your pages', 'sitechorus' ),
			SeoCheckFindings::IMAGE_LISTS     => __( 'From the images SiteChorus found in your pages', 'sitechorus' ),
			SeoCheckFindings::PAGE_TITLES     => __( 'From the titles of your pages', 'sitechorus' ),
			SeoCheckFindings::SCHEDULED_TASKS => __( 'From WordPress\'s scheduled tasks', 'sitechorus' ),
			default                           => '',
		};
	}

	/**
	 * Whether the reader may edit an object, which also means that it is
	 * still there.
	 *
	 * @param array $item Object.
	 * @phpstan-param Item $item
	 * @return bool
	 */
	private static function may_edit( array $item ): bool {
		return ObjectRef::TERM === $item['kind'] ? current_user_can( 'edit_term', $item['id'] ) : current_user_can( 'edit_post', $item['id'] );
	}

	/**
	 * Load the pages, terms and images of every finding together, for their
	 * edit links.
	 *
	 * @param array $findings Findings.
	 * @phpstan-param list<Finding> $findings
	 */
	private static function load_items( array $findings ): void {
		$ids = array(
			ObjectRef::POST => array(),
			ObjectRef::TERM => array(),
		);

		foreach ( array_merge( array(), ...array_column( $findings, 'items' ) ) as $item ) {
			$ids[ ObjectRef::TERM === $item['kind'] ? ObjectRef::TERM : ObjectRef::POST ][] = $item['id'];
		}

		_prime_post_caches( $ids[ ObjectRef::POST ], false, false );
		_prime_term_caches( $ids[ ObjectRef::TERM ], false );
	}

	/**
	 * Whether a check is queued or running.
	 *
	 * @param array $view The check.
	 * @phpstan-param View $view
	 * @return bool
	 */
	private static function is_running( array $view ): bool {
		return in_array( $view['status'], array( SeoCheckState::QUEUED, SeoCheckState::RUNNING ), true );
	}

	/**
	 * Refuse someone who may not translate.
	 *
	 * @return never
	 */
	private static function refuse(): never {
		wp_die( esc_html__( 'You do not have permission to check what search engines see.', 'sitechorus' ), '', array( 'response' => 403 ) );
	}
}
