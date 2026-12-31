<?php
/**
 * The Translate dialog's page.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TermCopier;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Jobs\IndirectTranslations;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\JobView;
use SiteChorus\Jobs\PostRuns;
use SiteChorus\Jobs\RunChoices;
use SiteChorus\Jobs\RunRequest;
use SiteChorus\Jobs\Selection;
use SiteChorus\Jobs\SelectionResolver;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Security\ErrorForReader;
use SiteChorus\Sources\DeepL\DeepLSource;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Sources\SourceService;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\PendingResume;
use SiteChorus\Sources\UnSpar\UnSparService;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Sources\WordPressAiSource;
use SiteChorus\Support\ServiceError;
use WP_Post;
use WP_Term;

/**
 * The Translate dialog without JavaScript (`ux.md` 5.4):
 * `sitechorus-translations&view=translate&…` shows the same fields as the
 * dialog from the same services. Choosing another source or publish
 * behaviour and "Show the estimate" renders the estimate for it; the
 * primary button starts the run that estimate is for, and refuses when the
 * choice on screen changed since, so a run never starts without its
 * estimate on screen. Paid sources start with `confirm_estimate`.
 *
 * A `take` request (one part that needs a decision, from side by side)
 * estimates and starts through `PostRuns::take()`, the service of
 * `POST …/conflicts { resolution: "take" }`, and By hand is not offered:
 * it cannot write a new translation of a part.
 *
 * By hand copies up to `TranslateDialog::DIRECT_COPIES` items and
 * languages in the request itself and returns to Translations; a larger
 * selection becomes a run with the By hand source, and the page redirects
 * to its Job screen like every other run.
 *
 * UnSpar (`ux.md` 5.4 and 7): its card names the team and credits, or is
 * greyed with "Connect UnSpar" (a form post that sends the browser to
 * UnSpar and comes back to this page with `resume=<state>`, which reopens
 * it with the same choices) or with the sentence for a language it does
 * not translate into. Its quality is part of the choice on screen. When
 * credits are missing the page links UnSpar's purchase page in a new tab
 * and offers "Check again", which reads the balance once and shows a new
 * estimate; a free first run has its own button.
 *
 * @phpstan-type Choice array{id:string,label:string,ready:bool|null,reason:string,next_step:string,paid:bool,team:string,credits:int|null,allowance_left:int|null,allowance_state:string|null,left_out:string,quality:string}
 */
final class TranslatePage {

	public const NONCE_ACTION = 'sitechorus_translate';
	public const NONCE_FIELD  = 'sitechorus_translate_nonce';

	/**
	 * The fields of the request the form carries (`request_<name>`).
	 */
	private const REQUEST_FIELDS = array( 'editions', 'objects', 'failed_of', 'take', 'strings', 'media', 'source', 'edition', 'status', 'type', 'search', 'author', 'changed_after', 'source_edition', 'from', 'back', 'again', 'include_edited' );

	/**
	 * UnSpar's qualities.
	 */
	private const QUALITIES = array( 'economy', 'standard' );

	/**
	 * What the last submission asked for, to render it again.
	 *
	 * @var array{source?:string,status?:string,quality?:string,previous?:string,cancelled?:string,auto_translate_new?:string}
	 */
	private static array $submitted = array();

	/**
	 * "Translate again" and "Also translate parts edited by hand again" as
	 * the last submission ticked them, null when the form did not show
	 * them.
	 *
	 * @var array{again:bool,include_edited:bool}|null
	 */
	private static ?array $again = null;

	/**
	 * The balance "Check again" read, null when it was not asked for.
	 *
	 * @var array{credits:int|null,allowance_words:array{left:int,total:int}|null,checked_at:string}|null
	 */
	private static ?array $balance = null;

	/**
	 * The refusal of the last start, shown in the callout.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * A sentence about the last submission that is not a refusal of a
	 * service: the choice changed since the estimate, or nothing to do.
	 *
	 * @var string
	 */
	private static string $note = '';

	/**
	 * An estimate that replaced the one on screen (the content changed).
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $estimate = null;

	/**
	 * Handle the dialog's form: show the estimate for the chosen source, or
	 * start the run the estimate on screen is for. Checks the nonce and the
	 * capability before reading any input.
	 *
	 * @return string|null Address to redirect to after a start, null to render the page.
	 */
	public static function handle(): ?string {
		self::$submitted = array();
		self::$error     = null;
		self::$estimate  = null;
		self::$note      = '';
		self::$balance   = null;
		self::$again     = null;

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			wp_die( esc_html__( 'You do not have permission to translate on this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$text = static fn ( string $name ): string => isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';

		$source          = $text( 'source' );
		$status          = in_array( $text( 'publish' ), RunRequest::STATUSES, true ) ? $text( 'publish' ) : null;
		$quality         = UnSparSource::ID === $source && in_array( $text( 'quality' ), self::QUALITIES, true ) ? $text( 'quality' ) : '';
		$estimate        = '' === $text( 'estimate' ) ? null : $text( 'estimate' );
		self::$submitted = array_filter(
			array(
				'source'             => $source,
				'status'             => (string) $status,
				'quality'            => $quality,
				// A new UnSpar estimate names the one on screen, so it can say why the price changed.
				'previous'           => UnSparSource::ID === $source && UnSparSource::ID === $text( 'estimate_source' ) ? (string) $estimate : '',
				// "Also translate new pages and posts automatically" stays ticked when the page comes back.
				'auto_translate_new' => '1' === $text( 'auto_translate_new' ) ? '1' : '',
			)
		);

		$args = array();
		foreach ( self::REQUEST_FIELDS as $name ) {
			$args[ $name ] = $text( 'request_' . $name );
		}

		$registry = new EditionRegistry();
		$request  = TranslateRequest::from_args( $args, $registry, get_current_user_id() );
		$actor    = Actor::current();

		// The two checkboxes, when the form showed them: what is ticked now decides.
		if ( '1' === $text( 'again_shown' ) ) {
			$request     = $request->with_again( '1' === $text( 'again' ), '1' === $text( 'include_edited' ) );
			self::$again = array(
				'again'          => $request->again,
				'include_edited' => $request->include_edited,
			);
		}

		if ( isset( $_POST['unspar_connect'] ) ) {
			return self::connect( $actor, $request, null === $status ? '' : $status, $quality );
		}

		if ( isset( $_POST['check_balance'] ) ) {
			try {
				self::$balance = ( new UnSparService() )->balance( $actor );
			} catch ( ServiceError $error ) {
				self::$error = $error;
			}

			return null;
		}

		$free = isset( $_POST['start_free'] );

		if ( ! isset( $_POST['start'] ) && ! $free ) {
			return null;
		}

		// The run starts only as the estimate on screen showed it.
		if ( $text( 'estimate_source' ) !== $source || $text( 'estimate_status' ) !== (string) $status || $text( 'estimate_quality' ) !== $quality || $text( 'estimate_again' ) !== ( $request->again ? '1' : '' ) || $text( 'estimate_include_edited' ) !== ( $request->include_edited ? '1' : '' ) ) {
			self::$note = __( 'The choice changed since the estimate on screen. Check the new estimate, then click the button again.', 'sitechorus' );
			return null;
		}

		$part = $request->part();

		try {
			if ( $free ) {
				$result = ( new JobService() )->start( $actor, RunRequest::from_body( self::free_body( $request, $source, $status, $quality, $text( 'free_objects' ), $text( 'free_estimate' ) ) ), false );
			} elseif ( null !== $part ) {
				$result = ( new PostRuns() )->take( $actor, $part['id'], $part['edition'], $part['key'], $source, $estimate, false );
			} else {
				// By hand copies a few posts and terms itself; it never takes images, which it does not translate, and never translates again.
				if ( ManualSource::ID === $source && ! $request->again && ! in_array( $request->kind(), array( Selection::FAILED_OF, Selection::STRINGS, Selection::MEDIA ), true ) && ! $request->names_media() ) {
					$pairs = ( new SelectionResolver() )->resolve( $actor, Selection::parse( $request->body( $source, null )['selection'], $request->editions )['selection'], $request->editions )['pairs'];

					if ( count( $pairs ) <= TranslateDialog::DIRECT_COPIES && ! self::updates_by_hand( $actor, $request ) ) {
						return self::copy_directly( $actor, $request, $pairs );
					}
				}

				$result = ( new JobService() )->start( $actor, RunRequest::from_body( self::body( $request, $source, $status, $quality ) + array( 'confirm_estimate' => $estimate ) ), false );
			}
		} catch ( ServiceError $error ) {
			self::$error = ErrorForReader::of( $error, $actor );

			if ( 'sitechorus_estimate_changed' === $error->error_code && is_array( $error->details['new_estimate'] ?? null ) ) {
				self::$estimate = $error->details['new_estimate'];
			}

			return null;
		}//end try

		$job = is_array( $result['job'] ?? null ) ? $result['job'] : null;

		if ( null === $job ) {
			self::$note = (string) ( $result['note'] ?? JobView::nothing_matches() );
			return null;
		}

		$redirect = array(
			'job'    => (string) $job['id'],
			'notice' => 'started',
		);

		// "Also translate new pages and posts automatically", once the run started.
		if ( '1' === $text( 'auto_translate_new' ) && null === $part && Selection::STRINGS !== $request->kind() && ! $request->only_media() ) {
			$failed = self::turn_on_auto_translation( $actor, (string) $job['source'], is_array( $job['editions'] ?? null ) ? $job['editions'] : array() );

			if ( null !== $failed ) {
				$redirect['auto_translate'] = 'failed';
				$redirect['edition']        = $failed;
			}
		}

		return Screens::url( Screens::JOBS, $redirect );
	}

	/**
	 * Turn the automatic translation of new pages and posts on with the
	 * run's source for each language of the run besides the main one that
	 * has it off, through the editions service; a language that has it on
	 * with another source keeps it. A refusal does not stop the others.
	 *
	 * @param Actor  $actor    Who started the run.
	 * @param string $source  The run's source.
	 * @param array  $editions The run's languages.
	 * @phpstan-param array<mixed> $editions
	 * @return string|null The first language where it was refused, null when none was.
	 */
	private static function turn_on_auto_translation( Actor $actor, string $source, array $editions ): ?string {
		$registry = new EditionRegistry();
		$service  = new EditionService();
		$failed   = null;

		foreach ( $editions as $id ) {
			$edition = is_string( $id ) ? $registry->find( $id ) : null;

			if ( null === $edition || $registry->main()->id === $edition->id || null !== $edition->auto_translate_new ) {
				continue;
			}

			try {
				$service->update( $actor, $edition->id, array( 'auto_translate_new' => $source ) );
			} catch ( ServiceError $error ) {
				$failed ??= $edition->id;
			}
		}

		return $failed;
	}

	/**
	 * The body of an estimate or a start, with UnSpar's quality.
	 *
	 * @param TranslateRequest $request Request.
	 * @param string           $source  Source ID.
	 * @param string|null      $status  Creation status, null for the default.
	 * @param string           $quality UnSpar's quality, empty for other sources.
	 * @return array<string,mixed>
	 */
	private static function body( TranslateRequest $request, string $source, ?string $status, string $quality ): array {
		$body = $request->body( $source, $status );

		if ( UnSparSource::ID === $source && '' !== $quality ) {
			$body['source_options'] = array( 'quality' => $quality );
		}

		if ( UnSparSource::ID === $source && is_array( $body['editions'] ?? null ) ) {
			$body['editions'] = self::unspar_editions( $body['editions'] );
		}

		return $body;
	}

	/**
	 * The languages an UnSpar run covers: those UnSpar translates into.
	 * When it translates into none of them, all stay, so the refusal names
	 * them.
	 *
	 * @param array $ids Language IDs.
	 * @phpstan-param array<mixed> $ids
	 * @return list<string>
	 */
	private static function unspar_editions( array $ids ): array {
		$registry  = new EditionRegistry();
		$ids       = array_values( array_filter( $ids, 'is_string' ) );
		$supported = array_values( array_filter( $ids, static fn ( string $id ): bool => UnSparSource::translates( $registry->find( $id )->language ?? '' ) ) );

		return array() === $supported ? $ids : $supported;
	}

	/**
	 * The body that starts the free part of a run: its posts, the same
	 * languages and options, and its own stored estimate.
	 *
	 * @param TranslateRequest $request Request.
	 * @param string           $source  Source ID.
	 * @param string|null      $status  Creation status, null for the default.
	 * @param string           $quality UnSpar's quality.
	 * @param string           $objects The free part's objects, as `post:41,post:42`.
	 * @param string           $id      Its estimate.
	 * @return array<string,mixed>
	 */
	private static function free_body( TranslateRequest $request, string $source, ?string $status, string $quality, string $objects, string $id ): array {
		$refs = array();

		foreach ( explode( ',', $objects ) as $key ) {
			if ( 1 === preg_match( '/^(post|term|media):([1-9][0-9]*)$/', trim( $key ), $match ) ) {
				$refs[] = array(
					'kind' => $match[1],
					'id'   => (int) $match[2],
				);
			}
		}

		return array(
			'selection'        => array( Selection::OBJECTS => $refs ),
			'confirm_estimate' => '' === $id ? null : $id,
		) + self::body( $request, $source, $status, $quality );
	}

	/**
	 * "Connect UnSpar" from the page: start the approval with this page as
	 * the place to come back to, and send the browser to UnSpar in the
	 * same tab. A refusal (no HTTPS, no answer, no right) is shown in the
	 * callout.
	 *
	 * @param Actor            $actor   Who connects.
	 * @param TranslateRequest $request Request.
	 * @param string           $status  Publish behaviour, empty for the default.
	 * @param string           $quality UnSpar's quality, empty for the site's.
	 * @return string|null UnSpar's authorization address, null to render the refusal.
	 */
	private static function connect( Actor $actor, TranslateRequest $request, string $status, string $quality ): ?string {
		$options = array_filter(
			array(
				'editions' => $request->editions,
				'status'   => $status,
				'quality'  => $quality,
				'source'   => UnSparSource::ID,
			),
			static fn ( mixed $value ): bool => '' !== $value
		);

		try {
			$url = ( new UnSparService() )->connect(
				$actor,
				array(
					'screen'    => 'translate',
					'selection' => $request->body( UnSparSource::ID, null )['selection'],
					'options'   => $options,
					'filter'    => $request->args,
				)
			)['authorization_url'];
		} catch ( ServiceError $error ) {
			self::$error = $error;

			return null;
		}

		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		// UnSpar's own approval page, from its metadata; allowed for this redirect only.
		add_filter(
			'allowed_redirect_hosts',
			static fn ( mixed $hosts ): array => array_merge( is_array( $hosts ) ? $hosts : array(), array( $host ) ),
			10,
			1
		);

		return $url;
	}

	/**
	 * The choices a dialog reopened after connecting UnSpar had, taken once
	 * for the current user from `resume`; empty when there is none, it is
	 * used, too old or another person's. Back after "Cancel" on UnSpar's
	 * consent page it says so (`cancelled`) and chooses no source, since
	 * nothing was connected.
	 *
	 * @return array{source?:string,status?:string,quality?:string,cancelled?:string}
	 */
	private static function resumed(): array {
		$state = Ui::query_arg( 'resume' );

		if ( '' === $state ) {
			return array();
		}

		$resume = ( new PendingResume() )->take( $state, get_current_user_id() );

		if ( null === $resume ) {
			return array();
		}

		$options   = $resume['options'];
		$cancelled = $resume['cancelled'];

		return array_filter(
			array(
				'source'    => $cancelled ? '' : UnSparSource::ID,
				'cancelled' => $cancelled ? '1' : '',
				'status'    => in_array( $options['status'] ?? null, RunRequest::STATUSES, true ) ? (string) $options['status'] : '',
				'quality'   => in_array( $options['quality'] ?? null, self::QUALITIES, true ) ? (string) $options['quality'] : '',
			)
		);
	}

	/**
	 * Whether a run by hand also updates translations, which it can when
	 * an update needs no new text.
	 *
	 * @param Actor            $actor   Who starts it.
	 * @param TranslateRequest $request The request.
	 * @return bool
	 */
	private static function updates_by_hand( Actor $actor, TranslateRequest $request ): bool {
		try {
			$estimate = ( new JobService() )->preview( $actor, RunRequest::from_body( $request->body( ManualSource::ID, null ) ) );
		} catch ( ServiceError ) {
			// Copying needs less than a run, and says itself what it refuses.
			return false;
		}

		return (int) ( $estimate['items'][ JobItem::ACTION_UPDATE ] ?? 0 ) > 0;
	}

	/**
	 * By hand, for a small selection: one copy per item and language, as
	 * `POST /content/{kind}/{id}/translations { method: "copy" }` makes it.
	 *
	 * @param Actor            $actor   Who copies.
	 * @param TranslateRequest $request The request.
	 * @param array            $pairs   Items and languages.
	 * @phpstan-param list<array{kind:string,id:int,edition:string,depth:int}> $pairs
	 * @return string|null Address of Translations with the result, or null to show the refusal.
	 */
	private static function copy_directly( Actor $actor, TranslateRequest $request, array $pairs ): ?string {
		$copied   = 0;
		$skipped  = 0;
		$stripped = 0;
		$refusal  = null;

		foreach ( $pairs as $pair ) {
			try {
				if ( ObjectRef::TERM === $pair['kind'] ) {
					( new TermCopier() )->copy( $actor, $pair['id'], $pair['edition'] );
				} else {
					$copy      = ( new PostCopier() )->copy( $actor, $pair['id'], $pair['edition'] );
					$stripped += null === $copy['html_removed'] ? 0 : 1;
				}

				++$copied;
			} catch ( ServiceError $error ) {
				if ( 'sitechorus_edition_taken' === $error->error_code ) {
					++$skipped;
				} else {
					$refusal ??= $error;
				}
			}
		}

		RunChoices::remember( $actor->user_id, ManualSource::ID, $request->editions, null );

		if ( 0 === $copied && null !== $refusal ) {
			self::$error = $refusal;
			return null;
		}

		$args = array(
			'notice'  => null === $refusal ? 'copied' : 'copied_some',
			'copied'  => (string) $copied,
			'skipped' => (string) $skipped,
		);

		if ( null !== $refusal ) {
			$args['refused'] = (string) ( count( $pairs ) - $copied - $skipped );
		}

		if ( $stripped > 0 ) {
			$args['stripped'] = (string) $stripped;
		}

		if ( 1 === count( $request->editions ) ) {
			$args['edition'] = $request->editions[0];
		}

		return Screens::url( Screens::TRANSLATIONS, $args );
	}

	/**
	 * Render the page.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	public static function render( EditionRegistry $registry ): void {
		$actor = Actor::current();
		$args  = Ui::query_args( self::REQUEST_FIELDS );

		// The list to return to is a query string, whose percent-encoded characters sanitize_text_field() strips, so the filter that wrote it reads it instead: only what a list can filter by is left of it.
		if ( isset( $args['back'], $_GET['back'] ) && is_string( $_GET['back'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: the list to return to.
			$args['back'] = TranslationsFilter::from_back( wp_unslash( $_GET['back'] ), $registry )->back(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only; from_back() parses the query string and sanitizes each value.
		}

		$request = TranslateRequest::from_args( $args, $registry, get_current_user_id() );
		$close   = self::close_url( $request );

		if ( null !== self::$again ) {
			$request = $request->with_again( self::$again['again'], self::$again['include_edited'] );
		}

		Ui::page_start(
			__( 'Translate', 'sitechorus' ),
			array(
				'back'       => $close,
				'back_label' => self::back_label( $request ),
				'intro'      => __( 'See what this translates and what it costs, then start it. Nothing is translated until you click the button.', 'sitechorus' ),
			)
		);

		$part      = $request->part();
		$strings   = Selection::STRINGS === $request->kind();
		$images    = $request->only_media();
		$editions  = array_values( array_filter( array_map( array( $registry, 'find' ), $request->editions ) ) );
		$choices   = self::choices( $actor, $strings, $editions, $request->names_media() );
		$submitted = array() === self::$submitted ? self::resumed() : self::$submitted;
		// By hand cannot write a new translation of one part.
		$choices = null === $part ? $choices : array_values( array_filter( $choices, static fn ( array $choice ): bool => ManualSource::ID !== $choice['id'] ) );
		$choices = $request->again ? self::without_copies( $choices ) : $choices;
		$source  = self::chosen_source( $choices, $submitted['source'] ?? ( '' === Ui::query_arg( 'source' ) ? $request->source : Ui::query_arg( 'source' ) ), $actor );
		$status  = $submitted['status'] ?? self::remembered_status( $actor, $editions );
		// Translating again creates no translation, so there is nothing to publish or keep as a draft.
		$status   = ManualSource::ID === $source['id'] || null !== $part || $strings || $images || $request->again ? '' : $status;
		$quality  = UnSparSource::ID === $source['id'] && false !== $source['ready'] && null === $part ? ( $submitted['quality'] ?? $source['quality'] ) : '';
		$problem  = self::$error;
		$estimate = self::$estimate;

		// UnSpar's run leaves out the languages it does not translate into; the sentences name only the others.
		$chosen = $editions;

		if ( UnSparSource::ID === $source['id'] && '' !== $source['left_out'] ) {
			$editions = array_values( array_filter( $editions, static fn ( Edition $edition ): bool => UnSparSource::translates( $edition->language ) ) );
		}

		if ( null === $estimate && false !== $source['ready'] ) {
			try {
				$estimate = self::estimate( $actor, $request, $source, '' === $status ? null : $status, $quality, self::$submitted['previous'] ?? '' );
			} catch ( ServiceError $error ) {
				$problem ??= ErrorForReader::of( $error, $actor );
			}
		}

		$unspar = UnSparSource::ID === $source['id'] && is_int( $estimate['cost'] ?? null );
		$free   = $unspar && null === $part && is_array( $estimate['free_run'] ?? null ) && is_string( $estimate['free_run']['estimate']['id'] ?? null ) ? $estimate['free_run'] : null;
		$short  = null === $free && null !== $estimate && null !== self::missing( $estimate );
		// An update speaks of no new translations, and asks for no source when none of the texts changed, unless the chosen one leaves something outdated.
		$updating = null === $part && ! $strings && ! $images && ! $request->again && null !== $estimate && self::is_update( $estimate );
		$bare     = $updating && self::updates_only( $estimate ) && 0 === (int) ( $estimate['segments'] ?? 0 ) && null === ( $estimate['reused'] ?? null ) && 0 === (int) ( $estimate['items'][ JobItem::LEFT_OUTDATED ] ?? 0 );

		Ui::dialog_start( $updating ? __( 'Update', 'sitechorus' ) : __( 'Translate', 'sitechorus' ), 'sitechorus-translate-title', $close );
		echo '<form method="post" action="' . esc_url( $request->url() ) . '">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		foreach ( self::REQUEST_FIELDS as $name ) {
			if ( isset( $request->args[ $name ] ) ) {
				echo '<input type="hidden" name="' . esc_attr( 'request_' . $name ) . '" value="' . esc_attr( $request->args[ $name ] ) . '" />';
			}
		}

		echo '<input type="hidden" name="estimate" value="' . esc_attr( is_string( $estimate['id'] ?? null ) ? $estimate['id'] : '' ) . '" />';
		echo '<input type="hidden" name="estimate_source" value="' . esc_attr( null === $estimate ? '' : $source['id'] ) . '" />';
		echo '<input type="hidden" name="estimate_status" value="' . esc_attr( null === $estimate ? '' : $status ) . '" />';
		echo '<input type="hidden" name="estimate_quality" value="' . esc_attr( null === $estimate ? '' : $quality ) . '" />';
		echo '<input type="hidden" name="estimate_again" value="' . esc_attr( null !== $estimate && $request->again ? '1' : '' ) . '" />';
		echo '<input type="hidden" name="estimate_include_edited" value="' . esc_attr( null !== $estimate && $request->include_edited ? '1' : '' ) . '" />';

		if ( null !== $free ) {
			echo '<input type="hidden" name="free_estimate" value="' . esc_attr( (string) $free['estimate']['id'] ) . '" />';
			echo '<input type="hidden" name="free_objects" value="' . esc_attr( self::object_keys( $free['selection']['objects'] ?? array() ) ) . '" />';
		}

		echo '<div class="sc-dialog-body">';

		// What.
		echo '<p class="sc-translate-what"><strong>' . esc_html( self::what( $request, $editions, $estimate ) ) . '</strong>';

		if ( 'overview' === $request->from ) {
			echo ' ';
			Ui::link( Screens::url( Screens::TRANSLATIONS, array_diff_key( $request->args, array_flip( array( 'from', 'editions', 'objects', 'failed_of' ) ) ) ), __( 'Change', 'sitechorus' ), 'link', __( 'what to translate', 'sitechorus' ) );
		}

		echo '</p>';

		// The images that come along with the selected posts, in a sentence of their own (only sources that translate image texts take them).
		$along = null === $estimate ? '' : JobView::estimate_images_sentence( $estimate );

		if ( '' !== $along && null === $part ) {
			echo '<p class="sc-translate-images sc-muted" data-sitechorus-images>' . esc_html( $along ) . '</p>';
		}

		// What was selected and has nothing to translate: the sentence and the button do not count it.
		$others = null === $estimate || null !== $part || Selection::FAILED_OF === $request->kind() ? '' : JobView::left_as_is_sentence( $estimate );

		if ( '' !== $others ) {
			echo '<p class="sc-translate-others sc-muted" data-sitechorus-left-as-is>' . esc_html( $others ) . '</p>';
		}

		// Translate again: offered for versions that exist, or because the dialog opened with it.
		if ( $request->can_translate_again() && ( $request->again || (int) ( $estimate['existing'] ?? 0 ) > 0 ) ) {
			self::render_again( $request );
		}

		// How.
		if ( $bare ) {
			echo '<input type="hidden" name="source" value="' . esc_attr( $source['id'] ) . '" />';
		} else {
			self::render_sources( $choices, $source['id'], $chosen, $updating );
		}

		if ( '' !== $quality && $bare ) {
			echo '<input type="hidden" name="quality" value="' . esc_attr( $quality ) . '" />';
		} elseif ( '' !== $quality ) {
			Ui::choice_cards(
				'quality',
				__( 'Quality', 'sitechorus' ),
				array(
					array(
						'value' => 'economy',
						'title' => __( 'Economy', 'sitechorus' ),
						'help'  => __( 'One pass.', 'sitechorus' ),
					),
					array(
						'value' => 'standard',
						'title' => __( 'Standard', 'sitechorus' ),
						'help'  => __( 'Adds a review pass.', 'sitechorus' ),
					),
				),
				$quality
			);
		}//end if

		// Estimate and its problem.
		echo '<div class="sc-translate-estimate" aria-live="polite">';

		// Without words to send, the line about the translations left out says it all.
		$sized = null === $estimate || IndirectTranslations::only( $estimate ) ? null : $estimate;

		if ( null !== $sized && $unspar ) {
			self::render_unspar_estimate( $sized, $request, $source );
		} elseif ( null !== $sized && self::over_allowance( $sized ) ) {
			// The plan has fewer characters left than the run needs: a warning, and the run may still start.
			echo '<div class="sc-callout sc-callout--warn" data-sitechorus-allowance><p>' . esc_html( (string) ( $sized['sentence'] ?? '' ) ) . '</p></div>';
		} elseif ( null !== $sized ) {
			echo '<p>' . esc_html( (string) ( $sized['sentence'] ?? '' ) ) . '</p>';
		}

		if ( null !== $estimate && (int) ( $estimate['unpublished_left_out'] ?? 0 ) > 0 ) {
			$left = (int) $estimate['unpublished_left_out'];
			/* translators: %s: Number of items. */
			echo '<p class="sc-muted">' . esc_html( sprintf( _n( '%s unpublished item left out.', '%s unpublished items left out.', $left, 'sitechorus' ), number_format_i18n( $left ) ) ) . '</p>';
		}

		$adapted = null === $estimate ? '' : JobService::adapted_sentence( $estimate );

		if ( '' !== $adapted ) {
			echo '<p class="sc-muted" data-sitechorus-adapted>' . esc_html( $adapted ) . '</p>';
		}

		self::render_indirect( $estimate );

		if ( null !== $estimate ) {
			self::render_price_change( $estimate );

			if ( null === $free ) {
				self::render_credits( $estimate, self::$balance );
			}
		}

		if ( '1' === ( $submitted['cancelled'] ?? '' ) ) {
			Ui::callout( 'info', __( 'You cancelled in UnSpar. Nothing was connected.', 'sitechorus' ) );
		}

		if ( '' !== self::$note ) {
			Ui::callout( 'warn', self::$note );
		}

		if ( null !== $problem ) {
			self::render_problem( $problem );
		}

		echo '</div>';

		// Then.
		if ( $strings ) {
			echo '<div class="sc-translate-then"><p>' . esc_html__( 'Translations show on your site when the run ends. Texts you translated yourself are kept.', 'sitechorus' ) . '</p></div>';
		} elseif ( $images ) {
			echo '<div class="sc-translate-then"><p>' . esc_html( self::images_then_line() ) . '</p></div>';
		} elseif ( $request->again ) {
			self::render_again_then( $editions );
		} elseif ( null === $part ) {
			self::render_then( $editions, $status, $estimate, $source, $registry, $updating );
		} else {
			echo '<div class="sc-translate-then"><p>' . esc_html__( 'The new translation replaces your text in this part. The other parts stay as they are.', 'sitechorus' ) . '</p></div>';
		}

		// The free start has two actions: they stay together on the right, the other buttons on the left.
		echo '</div><div class="sc-dialog-foot' . ( null !== $free ? ' sc-dialog-foot--split' : '' ) . '">';

		if ( ! $bare && true === ( $estimate['paid'] ?? $source['paid'] ) && ManualSource::ID !== $source['id'] ) {
			echo '<span class="sc-grow">' . esc_html( self::sent_line( $source['id'], $updating ) ) . '</span>';
		}

		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		echo '<button type="submit" name="refresh" value="1" class="button sc-foot-refresh">' . esc_html__( 'Show the estimate', 'sitechorus' ) . '</button>';

		if ( null !== $free ) {
			$missing = (int) ( $estimate['credits_missing'] ?? 0 );
			$buy     = is_string( $estimate['purchase_url'] ?? null ) && $missing > 0 ? $estimate['purchase_url'] : '';
			$labels  = self::free_run_labels( $free, $missing );

			if ( '' !== $buy ) {
				echo '<button type="submit" name="check_balance" value="1" class="button">' . esc_html__( 'Check again', 'sitechorus' ) . '</button>';
			}

			echo '<span class="sc-dialog-actions">';

			if ( '' !== $buy ) {
				Ui::link( $buy, $labels['secondary'], 'secondary', '', false, true );
			}

			echo '<button type="submit" name="start_free" value="1" class="button button-primary"' . disabled( null !== $problem && null === self::$estimate, true, false ) . '>' . esc_html( $labels['primary'] ) . '</button></span>';
		} else {
			$label = self::primary_label( $source['id'], $estimate, null !== $part, $request->again );
			echo '<button type="submit" name="start" value="1" class="button button-primary"' . disabled( null === $label || $short || ( null !== $problem && null === self::$estimate ), true, false ) . '>' . esc_html( $label ?? ( $updating ? __( 'Update', 'sitechorus' ) : __( 'Translate', 'sitechorus' ) ) ) . '</button>';
		}

		echo '</div></form>';
		Ui::dialog_end();

		if ( null !== $part ) {
			$body = array(
				'edition'    => $part['edition'],
				'key'        => $part['key'],
				'resolution' => 'take',
				'source'     => $source['id'],
			);
			Ui::page_end(
				array( self::cli_command( $request, $source['id'] ) ),
				array( 'POST /wp-json/sitechorus/v1/content/post/' . $part['id'] . '/conflicts ' . (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) )
			);
			return;
		}

		$body = self::body( $request, $source['id'], '' === $status ? null : $status, $quality );
		Ui::page_end(
			array( self::cli_command( $request, $source['id'] ) ),
			array( 'POST /wp-json/sitechorus/v1/jobs/estimate ' . (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 'POST /wp-json/sitechorus/v1/jobs' )
		);
	}

	/**
	 * The sources the dialog offers, in the order of `ux.md` 5.4: By hand,
	 * WordPress AI, then the other registered sources; sources that are not
	 * ready last. Sources that cannot run (the coding agent) are left out,
	 * and for theme and plugin texts those that do not translate them.
	 *
	 * UnSpar is greyed for languages it does not translate into (reason
	 * `unsupported_language`, its sentence as the next step).
	 *
	 * @param Actor $actor    Who looks.
	 * @param bool  $strings  Whether the selection is of theme and plugin texts.
	 * @param array $editions The chosen languages.
	 * @phpstan-param list<Edition> $editions
	 * @param bool  $images   Whether the selection names images, which only sources that translate image texts take.
	 * @return list<Choice>
	 */
	public static function choices( Actor $actor, bool $strings = false, array $editions = array(), bool $images = false ): array {
		$sources = array();

		foreach ( ( new SourceService() )->list( $actor ) as $source ) {
			if ( true !== $source['runnable'] || ( $strings && true !== ( $source['capabilities']['strings'] ?? false ) ) || ( $images && true !== ( $source['capabilities']['media'] ?? false ) ) ) {
				continue;
			}

			$allowance = is_array( $source['allowance_words'] ?? null ) ? $source['allowance_words'] : array();
			$choice    = array(
				'id'              => (string) $source['id'],
				'label'           => (string) $source['label'],
				'ready'           => is_bool( $source['ready'] ) ? $source['ready'] : null,
				'reason'          => (string) ( $source['reason'] ?? '' ),
				'next_step'       => (string) ( $source['next_step'] ?? '' ),
				'paid'            => true === $source['paid'],
				'team'            => is_string( $source['team'] ?? null ) ? $source['team'] : '',
				'credits'         => is_int( $source['credits'] ?? null ) ? $source['credits'] : null,
				'allowance_left'  => is_int( $allowance['left'] ?? null ) ? $allowance['left'] : null,
				'allowance_state' => is_string( $source['allowance_state'] ?? null ) ? $source['allowance_state'] : null,
				'left_out'        => '',
				'quality'         => in_array( $source['quality'] ?? null, self::QUALITIES, true ) ? (string) $source['quality'] : 'economy',
			);

			if ( UnSparSource::ID === $choice['id'] && false !== $choice['ready'] ) {
				$missing = array_values( array_filter( $editions, static fn ( Edition $edition ): bool => ! UnSparSource::translates( $edition->language ) ) );

				if ( array() !== $missing && count( $missing ) < count( $editions ) ) {
					// It translates into the others: the run covers those, and one line names the rest.
					$choice['left_out'] = UnSparSource::left_out_sentence( array_map( static fn ( Edition $edition ): string => $edition->name, $missing ) );
				} elseif ( array() !== $missing ) {
					$choice['ready']     = false;
					$choice['reason']    = 'unsupported_language';
					$choice['next_step'] = UnSparSource::unsupported_sentence( array_map( static fn ( Edition $edition ): string => $edition->name, $missing ) );
				}
			}

			$sources[] = $choice;
		}//end foreach

		$rank = static fn ( array $source ): int => ( false === $source['ready'] ? 10 : 0 ) + match ( $source['id'] ) {
			ManualSource::ID       => 0,
			WordPressAiSource::ID  => 1,
			default                => 2,
		};

		// PHP's sort is stable, so other sources keep the registry's order.
		usort( $sources, static fn ( array $a, array $b ): int => $rank( $a ) <=> $rank( $b ) );

		return $sources;
	}

	/**
	 * The chosen source, in the order the dialog preselects one
	 * (`preselect()` in `assets/src/translate/logic.js`): the one asked
	 * for, then the last one used, each when it can be chosen; then the
	 * first source that translates and is known to be ready; then the
	 * first one not checked yet; then By hand. A source that is not ready
	 * is never chosen while another can be.
	 *
	 * @param array  $choices Sources.
	 * @phpstan-param list<Choice> $choices
	 * @param string $asked   Source asked for.
	 * @param Actor  $actor   Who looks.
	 * @return Choice
	 */
	private static function chosen_source( array $choices, string $asked, Actor $actor ): array {
		$usable = array_column( array_filter( $choices, static fn ( array $choice ): bool => false !== $choice['ready'] ), null, 'id' );
		$last   = RunChoices::of( $actor->user_id )['source'];

		foreach ( array( $asked, $last ) as $id ) {
			if ( isset( $usable[ $id ] ) ) {
				return $usable[ $id ];
			}
		}

		foreach ( $usable as $choice ) {
			if ( ManualSource::ID !== $choice['id'] && true === $choice['ready'] ) {
				return $choice;
			}
		}

		foreach ( $usable as $choice ) {
			if ( null === $choice['ready'] ) {
				return $choice;
			}
		}

		return $usable[ ManualSource::ID ] ?? $choices[0];
	}

	/**
	 * The publish choice remembered for the languages: drafts when the
	 * person chose drafts for one of them last time, else published.
	 *
	 * @param Actor $actor    Who looks.
	 * @param array $editions Languages.
	 * @phpstan-param list<Edition> $editions
	 * @return string
	 */
	private static function remembered_status( Actor $actor, array $editions ): string {
		$remembered = RunChoices::of( $actor->user_id )['status'];

		foreach ( $editions as $edition ) {
			if ( 'draft' === ( $remembered[ $edition->id ] ?? '' ) ) {
				return 'draft';
			}
		}

		return 'publish';
	}

	/**
	 * The estimate for a source: stored for a paid source, so the start can
	 * confirm it; computed without storing for the others.
	 *
	 * @param Actor            $actor   Who asks.
	 * @param TranslateRequest $request Request.
	 * @param array            $source  Source.
	 * @phpstan-param Choice $source
	 * @param string|null      $status  Creation status.
	 * @param string           $quality  UnSpar's quality, empty for other sources.
	 * @param string           $previous The estimate this one replaces, empty for none.
	 * @return array<string,mixed>
	 */
	private static function estimate( Actor $actor, TranslateRequest $request, array $source, ?string $status, string $quality = '', string $previous = '' ): array {
		$part = $request->part();

		if ( null !== $part ) {
			// A dry run of the take stores the estimate of a paid source, as the dialog's does.
			$result = ( new PostRuns() )->take( $actor, $part['id'], $part['edition'], $part['key'], $source['id'], null, true );

			return is_array( $result['estimate'] ?? null ) ? $result['estimate'] : array();
		}

		$run = RunRequest::from_body( self::body( $request, $source['id'], $status, $quality ) + ( '' === $previous ? array() : array( 'previous_estimate' => $previous ) ) );

		return $source['paid'] ? ( new JobService() )->estimate( $actor, $run ) : ( new JobService() )->preview( $actor, $run );
	}

	/**
	 * The footer line of a source that sends the texts to a service.
	 * "Items" also covers the images a run of posts brings along. UnSpar
	 * prices the texts themselves, so its estimate already sends them.
	 *
	 * @param string $source  Source ID.
	 * @param bool   $updates Whether the run only updates translations.
	 * @return string
	 */
	private static function sent_line( string $source, bool $updates ): string {
		if ( $updates ) {
			return UnSparSource::ID === $source ? __( 'Only the texts of these items go to UnSpar, with your glossary and translation notes, already for the estimate. Nothing is charged until you click Update.', 'sitechorus' ) : __( 'Only the texts of these items are sent, with your glossary and translation notes. No text is sent until you click Update.', 'sitechorus' );
		}

		return UnSparSource::ID === $source ? __( 'Only the texts of these items go to UnSpar, with your glossary and translation notes, already for the estimate. Nothing is charged until you click Translate.', 'sitechorus' ) : __( 'Only the texts of these items are sent, with your glossary and translation notes. No text is sent until you click Translate.', 'sitechorus' );
	}

	/**
	 * The dialog's first sentence: what is translated into which languages.
	 *
	 * @param TranslateRequest         $request  Request.
	 * @param array                    $editions Languages.
	 * @phpstan-param list<Edition> $editions
	 * @param array<string,mixed>|null $estimate Estimate, for the count.
	 * @return string
	 */
	public static function what( TranslateRequest $request, array $editions, ?array $estimate ): string {
		$names   = Labels::language_list( array_map( static fn ( Edition $edition ): string => $edition->name, $editions ) );
		$updates = null !== $estimate && ! $request->again && self::is_update( $estimate );

		if ( Selection::STRINGS === $request->kind() ) {
			$ids   = $request->selection[ Selection::STRINGS ][ Selection::IDS ] ?? array();
			$texts = null === $estimate ? ( is_array( $ids ) ? count( $ids ) : 0 ) : JobView::worked_of( $estimate, (int) ( $estimate['strings'] ?? 0 ) );

			/* translators: 1: Number of texts, 2: Language names. */
			return sprintf( _n( '%1$s theme or plugin text into %2$s.', '%1$s theme or plugin texts into %2$s.', $texts, 'sitechorus' ), number_format_i18n( $texts ), $names );
		}

		// A selection that names no objects has no count without an estimate: a sentence without a number, as the dialog says it before its estimate answers (`whatSentence()` in logic.js), never "0".
		if ( Selection::FAILED_OF === $request->kind() ) {
			if ( ! is_array( $estimate['items'] ?? null ) ) {
				return __( 'The failed items of this run, in the languages they were translated into.', 'sitechorus' );
			}

			$failed = (int) ( $estimate['items']['total'] ?? 0 );

			/* translators: %s: Number of items. */
			return sprintf( _n( '%s failed item, in the languages it was translated into.', '%s failed items, in the languages they were translated into.', $failed, 'sitechorus' ), number_format_i18n( $failed ) );
		}

		$refs = $request->refs();

		if ( Selection::MEDIA === $request->kind() ) {
			if ( null === $estimate ) {
				/* translators: %s: Language names. */
				return sprintf( __( 'Image texts missing in %s.', 'sitechorus' ), $names );
			}

			$images = JobView::worked_of( $estimate, (int) ( $estimate['media'] ?? 0 ) );

			/* translators: 1: Language names, 2: Number of images. */
			return sprintf( _n( 'Image texts missing in %1$s: %2$s image.', 'Image texts missing in %1$s: %2$s images.', $images, 'sitechorus' ), $names, number_format_i18n( $images ) );
		}

		if ( $request->only_media() && count( $refs ) > 1 ) {
			$images = null === $estimate ? count( $refs ) : JobView::worked_of( $estimate, (int) ( $estimate['media'] ?? count( $refs ) ) );

			/* translators: 1: Number of images, 2: Language names. */
			return sprintf( _n( '%1$s image into %2$s.', '%1$s images into %2$s.', $images, 'sitechorus' ), number_format_i18n( $images ), $names );
		}

		if ( null !== $request->part() ) {
			/* translators: 1: Title of a post, 2: Language name. */
			return sprintf( __( 'One part of "%1$s" into %2$s.', 'sitechorus' ), self::title( $refs[0] ), $names );
		}

		if ( 1 === count( $refs ) ) {
			$title = self::title( $refs[0] );

			if ( '' !== $title ) {
				return $updates
					/* translators: 1: Title of a post or term, 2: Language names. */
					? sprintf( __( '"%1$s" in %2$s.', 'sitechorus' ), $title, $names )
					/* translators: 1: Title of a post or term, 2: Language names. */
					: sprintf( __( '"%1$s" into %2$s.', 'sitechorus' ), $title, $names );
			}
		}

		$filter = is_object( $request->selection[ Selection::FILTER ] ?? null ) ? (array) $request->selection[ Selection::FILTER ] : null;

		// A selection by filter has no count without an estimate: a sentence without a number, as the dialog says it before its estimate answers (`whatSentence()` in logic.js), never "0 items".
		if ( null === $estimate && null !== $filter ) {
			if ( 'missing' === ( $filter['status'] ?? '' ) ) {
				/* translators: %s: Language names. */
				return sprintf( __( 'Everything missing in %s.', 'sitechorus' ), $names );
			}

			if ( 'outdated' === ( $filter['status'] ?? '' ) ) {
				/* translators: %s: Language names. */
				return sprintf( __( 'Everything outdated in %s.', 'sitechorus' ), $names );
			}

			/* translators: %s: Language names. */
			return sprintf( __( 'Everything selected, into %s.', 'sitechorus' ), $names );
		}

		// What the run works on, with the number of the button: what was selected, in the words of its types ("22 posts", "20 posts and 2 pages"), or the part of it with work ("6 items"). The images that come along have a sentence of their own.
		$what = null === $estimate
			/* translators: %s: Number of items. */
			? sprintf( _n( '%s item', '%s items', count( $refs ), 'sitechorus' ), number_format_i18n( count( $refs ) ) )
			: JobView::selection_phrase( $estimate );
		$filter ??= array();

		if ( 'missing' === ( $filter['status'] ?? '' ) ) {
			/* translators: 1: Language names, 2: What is missing, such as "22 posts" or "20 posts and 2 pages". */
			return sprintf( __( 'Everything missing in %1$s: %2$s.', 'sitechorus' ), $names, $what );
		}

		if ( 'outdated' === ( $filter['status'] ?? '' ) ) {
			/* translators: 1: Language names, 2: What is outdated, such as "22 posts" or "20 posts and 2 pages". */
			return sprintf( __( 'Everything outdated in %1$s: %2$s.', 'sitechorus' ), $names, $what );
		}

		return $updates
			/* translators: 1: What is updated, such as "22 posts" or "20 posts and 2 pages", 2: Language names. */
			? sprintf( __( '%1$s in %2$s.', 'sitechorus' ), $what, $names )
			/* translators: 1: What is translated, such as "22 posts" or "20 posts and 2 pages", 2: Language names. */
			: sprintf( __( '%1$s into %2$s.', 'sitechorus' ), $what, $names );
	}

	/**
	 * The "Then" line of a run of images alone.
	 *
	 * @return string
	 */
	public static function images_then_line(): string {
		return __( 'Each image\'s texts show on its pages in these languages as soon as they are translated. Texts the images already have in these languages are kept.', 'sitechorus' );
	}

	/**
	 * The primary button's label, which names what the run works on of the
	 * selection and, with several, the languages: "Translate 22 posts",
	 * "Translate 22 posts into 3 languages", "Translate 22 items" for a
	 * selection of two types or more, "Copy 12 pages" (By hand), "Update 3
	 * posts" (only updates, with the images whose texts the run fills,
	 * which make no translation) or "Translate 26 pages again". The images
	 * that come along with the posts are not counted, so the count never
	 * changes with the source, unless the posts are up to date and the
	 * images are all the run does: "Translate 2 images"
	 * (`JobView::work_phrase()`). Null when there is nothing to do.
	 *
	 * @param string                   $source   Source ID.
	 * @param array<string,mixed>|null $estimate Estimate.
	 * @param bool                     $one_part Whether the run translates one decided part ("Translate this part").
	 * @param bool                     $again    Whether the run translates again ("Translate 26 pages again").
	 * @return string|null
	 */
	public static function primary_label( string $source, ?array $estimate, bool $one_part = false, bool $again = false ): ?string {
		$estimate  = $estimate ?? array();
		$items     = is_array( $estimate['items'] ?? null ) ? $estimate['items'] : array();
		$create    = (int) ( $items[ JobItem::ACTION_CREATE ] ?? 0 );
		$update    = (int) ( $items[ JobItem::ACTION_UPDATE ] ?? 0 );
		$objects   = is_int( $estimate['work_objects'] ?? null ) ? $estimate['work_objects'] : $create + $update;
		$languages = is_int( $estimate['work_editions'] ?? null ) ? max( 1, $estimate['work_editions'] ) : 1;
		$what      = JobView::work_phrase( $objects, (int) ( $estimate['posts'] ?? 0 ), (int) ( $estimate['terms'] ?? 0 ), JobView::tally( $estimate['post_types'] ?? null ), JobView::tally( $estimate['taxonomies'] ?? null ), JobView::images_with_work( $estimate ) );
		$many      = $languages > 1;
		$number    = number_format_i18n( $languages );

		if ( $one_part ) {
			return $create + $update > 0 ? __( 'Translate this part', 'sitechorus' ) : null;
		}

		if ( $again ) {
			if ( $update < 1 ) {
				return null;
			}

			return $many
				/* translators: 1: What is translated again, such as "26 pages", 2: Number of languages. */
				? sprintf( _n( 'Translate %1$s again in %2$s language', 'Translate %1$s again in %2$s languages', $languages, 'sitechorus' ), $what, $number )
				/* translators: %s: What is translated again, such as "26 pages". */
				: sprintf( __( 'Translate %s again', 'sitechorus' ), $what );
		}

		if ( ManualSource::ID === $source && $create > 0 ) {
			return $many
				/* translators: 1: What is copied, such as "12 posts", 2: Number of languages. */
				? sprintf( _n( 'Copy %1$s into %2$s language', 'Copy %1$s into %2$s languages', $languages, 'sitechorus' ), $what, $number )
				/* translators: %s: What is copied, such as "12 posts". */
				: sprintf( __( 'Copy %s', 'sitechorus' ), $what );
		}

		if ( $create + $update < 1 ) {
			return null;
		}

		if ( self::updates_only( $estimate ) ) {
			return $many
				/* translators: 1: What is updated, such as "3 posts", 2: Number of languages. */
				? sprintf( _n( 'Update %1$s in %2$s language', 'Update %1$s in %2$s languages', $languages, 'sitechorus' ), $what, $number )
				/* translators: %s: What is updated, such as "3 posts". */
				: sprintf( __( 'Update %s', 'sitechorus' ), $what );
		}

		return $many
			/* translators: 1: What is translated, such as "22 posts", 2: Number of languages. */
			? sprintf( _n( 'Translate %1$s into %2$s language', 'Translate %1$s into %2$s languages', $languages, 'sitechorus' ), $what, $number )
			/* translators: %s: What is translated, such as "22 posts". */
			: sprintf( __( 'Translate %s', 'sitechorus' ), $what );
	}

	/**
	 * Whether a run only updates existing translations. Filling the texts
	 * of images makes no translation.
	 *
	 * @param array<string,mixed> $estimate Estimate.
	 * @return bool
	 */
	private static function updates_only( array $estimate ): bool {
		$items = is_array( $estimate['items'] ?? null ) ? $estimate['items'] : array();

		return (int) ( $items[ JobItem::ACTION_UPDATE ] ?? 0 ) > 0 && (int) ( $items[ JobItem::ACTION_CREATE ] ?? 0 ) <= (int) ( $estimate['media_items'] ?? 0 );
	}

	/**
	 * Whether the dialog speaks of an update: there is nothing to create,
	 * but versions that exist, also when all of them are up to date or the
	 * chosen source has nothing to do. A run that only translates the images
	 * of such posts is none.
	 *
	 * @param array<string,mixed> $estimate Estimate.
	 * @return bool
	 */
	private static function is_update( array $estimate ): bool {
		$items = is_array( $estimate['items'] ?? null ) ? $estimate['items'] : array();

		return self::updates_only( $estimate ) || ( 0 === (int) ( $items[ JobItem::ACTION_CREATE ] ?? 0 ) && (int) ( $estimate['existing'] ?? 0 ) > 0 );
	}

	/**
	 * The source cards.
	 *
	 * @param array  $choices  Sources.
	 * @phpstan-param list<Choice> $choices
	 * @param string $selected Chosen source.
	 * @param array  $editions Languages.
	 * @phpstan-param list<Edition> $editions
	 * @param bool   $updates  Whether the run only updates translations.
	 */
	private static function render_sources( array $choices, string $selected, array $editions, bool $updates ): void {
		$names = Labels::language_list( array_map( static fn ( Edition $edition ): string => $edition->name, $editions ) );

		echo '<fieldset class="sc-choices sc-choices--stack"><legend class="sc-label">' . esc_html__( 'How do you want to translate?', 'sitechorus' ) . '</legend>';

		foreach ( $choices as $choice ) {
			if ( UnSparSource::ID === $choice['id'] ) {
				self::render_unspar_card( $choice, $choice['id'] === $selected );
				continue;
			}

			$id    = 'sitechorus-source-' . sanitize_html_class( $choice['id'] );
			$off   = false === $choice['ready'];
			$help  = self::source_help( $choice, $names, $updates );
			$link  = $off ? self::source_link( $choice ) : null;
			$check = $choice['id'] === $selected && ! $off;

			echo '<label class="sc-choice' . ( $off ? ' sc-choice--off' : '' ) . '" for="' . esc_attr( $id ) . '"><input type="radio" id="' . esc_attr( $id ) . '" name="source" value="' . esc_attr( $choice['id'] ) . '"' . checked( $check, true, false ) . disabled( $off, true, false ) . ' />';
			echo '<span><b>' . esc_html( $choice['label'] ) . '</b>';

			if ( '' !== $help ) {
				echo '<span class="sc-choice-help">' . esc_html( $help );

				if ( null !== $link ) {
					echo ' <a href="' . esc_url( $link['url'] ) . '">' . esc_html( $link['label'] ) . '</a>';
				}

				echo '</span>';
			}

			echo '</span></label>';
		}//end foreach

		echo '</fieldset>';
	}

	/**
	 * The line of help on a source card.
	 *
	 * @param array  $choice  Source.
	 * @phpstan-param Choice $choice
	 * @param string $names   Language names.
	 * @param bool   $updates Whether the run only updates translations.
	 * @return string
	 */
	public static function source_help( array $choice, string $names, bool $updates = false ): string {
		if ( UnSparSource::ID === $choice['id'] ) {
			return UnSparSource::help( $choice['allowance_state'], false !== $choice['ready'] );
		}

		if ( DeepLSource::ID === $choice['id'] ) {
			return self::deepl_help( $choice );
		}

		if ( ManualSource::ID === $choice['id'] && 'again_unsupported' === $choice['reason'] ) {
			return $choice['next_step'];
		}

		if ( ManualSource::ID === $choice['id'] ) {
			return $updates
				/* translators: %s: Language names. */
				? sprintf( __( 'You change the texts in %s yourself, in the editor or side by side.', 'sitechorus' ), $names )
				/* translators: %s: Language names. */
				: sprintf( __( 'Copies the originals into %s as drafts. You translate in the editor or side by side.', 'sitechorus' ), $names );
		}

		if ( false === $choice['ready'] ) {
			return match ( $choice['reason'] ) {
				WordPressAiSource::NEEDS_WORDPRESS_7 => __( 'Needs WordPress 7.0.', 'sitechorus' ),
				WordPressAiSource::AI_UNAVAILABLE    => __( 'Not available on this site.', 'sitechorus' ),
				default                              => $choice['next_step'],
			};
		}

		if ( WordPressAiSource::ID === $choice['id'] ) {
			return __( 'Uses the key you saved in WordPress\'s AI settings.', 'sitechorus' );
		}

		return '';
	}

	/**
	 * DeepL's line on its card: "Uses your DeepL key." when it can run;
	 * otherwise why not and what to do, which for someone who may translate
	 * but not manage SiteChorus is to ask someone who may.
	 *
	 * @param array $choice DeepL.
	 * @phpstan-param Choice $choice
	 * @return string
	 */
	private static function deepl_help( array $choice ): string {
		if ( false !== $choice['ready'] ) {
			return __( 'Uses your DeepL key.', 'sitechorus' );
		}

		$manager = current_user_can( Capabilities::MANAGE );

		if ( DeepLSource::REASON_NO_KEY === $choice['reason'] ) {
			return $manager ? __( 'Add your key in Translation sources.', 'sitechorus' ) : __( 'Ask someone who manages SiteChorus to add a DeepL key.', 'sitechorus' );
		}

		$problem = DeepLSource::REASON_KEY_UNREADABLE === $choice['reason'] ? __( 'SiteChorus can no longer read the saved DeepL key.', 'sitechorus' ) : __( 'DeepL no longer accepts the saved key.', 'sitechorus' );

		return $problem . ' ' . ( $manager ? __( 'Replace the key in Translation sources.', 'sitechorus' ) : __( 'Ask someone who manages SiteChorus to replace the DeepL key.', 'sitechorus' ) );
	}

	/**
	 * Whether a run needs more characters than are left on the provider's
	 * plan (`allowance`), so its estimate line is a warning.
	 *
	 * @param array<string,mixed> $estimate Estimate.
	 * @return bool
	 */
	public static function over_allowance( array $estimate ): bool {
		$allowance = $estimate['allowance'] ?? null;

		return is_array( $allowance ) && is_int( $allowance['left'] ?? null ) && is_int( $estimate['characters'] ?? null ) && $estimate['characters'] > $allowance['left'];
	}

	/**
	 * Where a source that is not ready is set up, for people who may.
	 *
	 * @param array $choice Source.
	 * @phpstan-param Choice $choice
	 * @return array{url:string,label:string}|null
	 */
	private static function source_link( array $choice ): ?array {
		// By hand greyed while translating again: there is nothing to set up.
		if ( 'again_unsupported' === $choice['reason'] ) {
			return null;
		}

		if ( WordPressAiSource::ID === $choice['id'] ) {
			$url = TranslateDialog::config()['urls']['aiSettings'];

			return in_array( $choice['reason'], WordPressAiSource::CANNOT_RUN, true ) || '' === $url ? null : array(
				'url'   => $url,
				'label' => __( 'Open WordPress AI settings', 'sitechorus' ),
			);
		}

		return current_user_can( Capabilities::MANAGE ) ? array(
			'url'   => Screens::url( Screens::SETTINGS, array( 'tab' => 'sources' ) ),
			'label' => __( 'Set up', 'sitechorus' ),
		) : null;
	}

	/**
	 * The buttons of a free first run (`ux.md` 7.3), as the dialog says
	 * them (`freeRunLabels()`): "Translate 1 post for free", and "Buy 1
	 * credit and translate both" or "Buy 3 credits and translate all 12".
	 *
	 * @param array<string,mixed> $free    The free run of the estimate.
	 * @param int                 $missing Credits missing for the whole run.
	 * @return array{primary:string,secondary:string}
	 */
	public static function free_run_labels( array $free, int $missing ): array {
		$items    = is_int( $free['items'] ?? null ) ? $free['items'] : 0;
		$total    = is_int( $free['total'] ?? null ) ? $free['total'] : 0;
		$estimate = is_array( $free['estimate'] ?? null ) ? $free['estimate'] : array();

		return array(
			/* translators: %s: What is translated, such as "1 post" or "6 pages". */
			'primary'   => sprintf( __( 'Translate %s for free', 'sitechorus' ), JobView::work_phrase( $items, is_int( $estimate['posts'] ?? null ) ? $estimate['posts'] : $items, 0, JobView::tally( $estimate['post_types'] ?? null ) ) ),
			'secondary' => 2 === $total
				/* translators: %s: Number of credits. */
				? sprintf( _n( 'Buy %s credit and translate both', 'Buy %s credits and translate both', $missing, 'sitechorus' ), number_format_i18n( $missing ) )
				/* translators: 1: Number of credits, 2: Number of pages and posts. */
				: sprintf( _n( 'Buy %1$s credit and translate all %2$s', 'Buy %1$s credits and translate all %2$s', $missing, 'sitechorus' ), number_format_i18n( $missing ), number_format_i18n( $total ) ),
		);
	}

	/**
	 * The "not enough credits" sentence, built from the estimate's fields:
	 * an UnSpar estimate says what is missing (`credits_missing`); another
	 * source that reports what is left (`available`) and costs more says
	 * how much is missing. Null when nothing is missing, and empty when the
	 * estimate already says it ("This run needs 1 credit. You have none."),
	 * so only the way to buy credits remains.
	 *
	 * @param array<string,mixed> $estimate Estimate.
	 * @return string|null
	 */
	private static function missing( array $estimate ): ?string {
		if ( is_int( $estimate['credits_missing'] ?? null ) ) {
			$missing = $estimate['credits_missing'];

			if ( $missing <= 0 ) {
				return null;
			}

			/* translators: %s: Number of credits missing. */
			return 0 === ( $estimate['available'] ?? null ) ? '' : sprintf( _n( 'You need %s more credit for this run.', 'You need %s more credits for this run.', $missing, 'sitechorus' ), number_format_i18n( $missing ) );
		}

		if ( ! is_numeric( $estimate['available'] ?? null ) || ! is_numeric( $estimate['cost'] ?? null ) || (float) $estimate['cost'] <= (float) $estimate['available'] ) {
			return null;
		}

		$missing = (float) $estimate['cost'] - (float) $estimate['available'];

		/* translators: 1: Amount missing, 2: Unit, such as "credits". */
		return sprintf( __( 'You need %1$s more %2$s for this run.', 'sitechorus' ), number_format_i18n( $missing, floor( $missing ) === $missing ? 0 : 2 ), (string) ( $estimate['unit'] ?? '' ) );
	}

	/**
	 * The "not enough credits" callout with "Buy credits" (UnSpar's
	 * purchase page, in a new tab) and "Check again", which reads the
	 * balance and shows a new estimate. After "Check again" found enough
	 * credits, the green "25 credits are on your team." instead.
	 *
	 * @param array<string,mixed>                                                                           $estimate Estimate.
	 * @param array{credits:int|null,allowance_words:array{left:int,total:int}|null,checked_at:string}|null $balance  The balance "Check again" read.
	 */
	private static function render_credits( array $estimate, ?array $balance ): void {
		$missing = self::missing( $estimate );

		if ( null === $missing ) {
			if ( null !== $balance && is_int( $balance['credits'] ) ) {
				/* translators: %s: Number of credits. */
				Ui::callout( 'ok', sprintf( _n( '%s credit is on your team.', '%s credits are on your team.', $balance['credits'], 'sitechorus' ), number_format_i18n( $balance['credits'] ) ) );
			}

			return;
		}

		$buy = is_string( $estimate['purchase_url'] ?? null ) ? $estimate['purchase_url'] : '';

		// The estimate says what is missing: only the way to buy credits stays.
		if ( '' === $missing ) {
			if ( '' !== $buy ) {
				echo '<div class="sc-row" data-sitechorus-credits>';
				Ui::link( $buy, __( 'Buy credits', 'sitechorus' ), 'secondary', '', false, true );
				echo '<button type="submit" name="check_balance" value="1" class="button">' . esc_html__( 'Check again', 'sitechorus' ) . '</button>';
				echo '</div>';
			}

			return;
		}

		echo '<div class="sc-callout sc-callout--warn" data-sitechorus-credits><p>' . esc_html( $missing ) . '</p>';

		if ( '' !== $buy ) {
			echo '<div class="sc-row">';
			Ui::link( $buy, __( 'Buy credits', 'sitechorus' ), 'secondary', '', false, true );
			echo '<button type="submit" name="check_balance" value="1" class="button">' . esc_html__( 'Check again', 'sitechorus' ) . '</button>';
			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * The translations a run leaves out because they were made from another
	 * translation, with the link that compares and updates them. The run's
	 * page under Jobs says the same.
	 *
	 * @param array<string,mixed>|null $estimate Estimate.
	 */
	public static function render_indirect( ?array $estimate ): void {
		$indirect = $estimate['indirect_left_out'] ?? null;

		if ( ! is_array( $indirect ) ) {
			return;
		}

		echo '<p data-sitechorus-indirect>' . esc_html( (string) $indirect['sentence'] );

		if ( is_array( $indirect['link'] ) ) {
			echo ' ';
			Ui::link( (string) $indirect['link']['url'], (string) $indirect['link']['label'], 'link' );
		}

		echo '</p>';
	}

	/**
	 * A price that changed since the estimate before, with the reason.
	 * A change the person just made (the quality) needs no explanation.
	 *
	 * @param array<string,mixed> $estimate Estimate.
	 */
	private static function render_price_change( array $estimate ): void {
		$change = is_array( $estimate['price_change'] ?? null ) ? $estimate['price_change'] : null;

		if ( null !== $change && is_string( $change['sentence'] ?? null ) && '' !== $change['sentence'] && 'quality' !== ( $change['reason'] ?? '' ) ) {
			Ui::callout( 'warn', $change['sentence'] );
		}
	}

	/**
	 * UnSpar's estimate line (`ux.md` 5.4): "9,800 words. 1,900 words were
	 * translated before and are free. **4 credits** of your 25. Economy
	 * quality (one pass)." With a free first run, its sentence first.
	 *
	 * For a run that translates again it ends with what happens to the parts
	 * edited by hand, and for texts of an earlier run it reuses with their
	 * sentence ("186 parts use texts UnSpar sent on 23 November for an
	 * earlier run. They cost nothing.").
	 *
	 * With no credits, or with free words left that a Standard run cannot
	 * use, the credits get a sentence of their own that says so: "This run
	 * needs **1 credit**. You have none."
	 *
	 * @param array<string,mixed> $estimate UnSpar's estimate.
	 * @param TranslateRequest    $request  The request.
	 * @param array               $source   UnSpar, with the free words left.
	 * @phpstan-param Choice $source
	 */
	private static function render_unspar_estimate( array $estimate, TranslateRequest $request, array $source ): void {
		$int     = static fn ( string $name ): int => is_int( $estimate[ $name ] ?? null ) ? $estimate[ $name ] : 0;
		$free    = is_array( $estimate['free_run'] ?? null ) && is_string( $estimate['free_run']['sentence'] ?? null ) ? $estimate['free_run']['sentence'] : '';
		$outside = JobService::outside_free_start( is_string( $estimate['quality'] ?? null ) ? $estimate['quality'] : null, $int( 'free_words' ), $int( 'cost' ), $source['allowance_left'] );
		$quality = 'standard' === ( $estimate['quality'] ?? '' ) ? __( 'Standard adds a review pass.', 'sitechorus' ) : __( 'Economy quality (one pass).', 'sitechorus' );
		$reused  = is_array( $estimate['reused'] ?? null ) && is_string( $estimate['reused']['sentence'] ?? null ) ? $estimate['reused']['sentence'] : '';

		echo '<p data-sitechorus-estimate>';

		if ( '' !== $free ) {
			echo esc_html( implode( ' ', array_filter( array( $free, $quality, $reused ) ) ) ) . '</p>';
			return;
		}

		$words  = $int( 'words' );
		$memory = $int( 'memory_words' );
		$starts = $int( 'free_words' );
		$cost   = $int( 'cost' );

		/* translators: %s: Number of words. */
		$lead = sprintf( _n( '%s word.', '%s words.', $words, 'sitechorus' ), number_format_i18n( $words ) );

		if ( $memory > 0 ) {
			/* translators: %s: Number of words. */
			$lead .= ' ' . sprintf( _n( '%s word was translated before and is free.', '%s words were translated before and are free.', $memory, 'sitechorus' ), number_format_i18n( $memory ) );
		}

		if ( $starts > 0 ) {
			/* translators: %s: Number of words. */
			$lead .= ' ' . sprintf( _n( 'Your free start covers %s word.', 'Your free start covers %s words.', $starts, 'sitechorus' ), number_format_i18n( $starts ) );
		}

		/* translators: %s: Number of credits. */
		$credits   = sprintf( _n( '%s credit', '%s credits', $cost, 'sitechorus' ), number_format_i18n( $cost ) );
		$available = is_int( $estimate['available'] ?? null ) ? $estimate['available'] : null;

		if ( $outside || ( 0 === $available && $cost > 0 ) ) {
			echo esc_html( $lead ) . ' ' . wp_kses( JobService::credits_needed_sentence( $cost, $available, $outside, true ), array( 'strong' => array() ) );
		} elseif ( null !== $available ) {
			/* translators: %s: Credits of the team. */
			echo esc_html( $lead ) . ' <strong>' . esc_html( $credits ) . '</strong> ' . esc_html( sprintf( __( 'of your %s.', 'sitechorus' ), number_format_i18n( $available ) ) );
		} else {
			echo esc_html( $lead ) . ' <strong>' . esc_html( $credits ) . '</strong>.';
		}

		$hand = $request->again ? JobService::hand_edits_sentence( 0, $int( 'edited_by_hand' ), $request->include_edited ? Job::OPERATION_AGAIN_ALL : Job::OPERATION_AGAIN ) : '';

		echo ' ' . esc_html( implode( ' ', array_filter( array( $quality, $hand, $reused ) ) ) ) . '</p>';
	}

	/**
	 * "Translate again" and, once it is ticked, "Also translate parts edited
	 * by hand again" (`ux.md` 5.4). Without JavaScript, "Show the estimate"
	 * estimates the new choice.
	 *
	 * @param TranslateRequest $request The request.
	 */
	private static function render_again( TranslateRequest $request ): void {
		echo '<div class="sc-translate-again"><input type="hidden" name="again_shown" value="1" />';
		SettingsForm::checkbox( 'again', 'sitechorus-translate-again', __( 'Translate again', 'sitechorus' ), $request->again, __( 'Translate the versions that already exist again, every part, with today\'s notes and glossary.', 'sitechorus' ) );

		if ( $request->again ) {
			SettingsForm::checkbox( 'include_edited', 'sitechorus-translate-include-edited', __( 'Also translate parts edited by hand again', 'sitechorus' ), $request->include_edited, __( 'Parts you changed in a translation stay as they are unless you tick this.', 'sitechorus' ) );
		}

		echo '</div>';
	}

	/**
	 * The sources of a run that translates again: By hand greyed, since it
	 * copies pages, with a sentence that names the sources that can:
	 * "Translating again needs WordPress AI, DeepL or UnSpar."
	 *
	 * @param array $choices Sources.
	 * @phpstan-param list<Choice> $choices
	 * @return list<Choice>
	 */
	private static function without_copies( array $choices ): array {
		$names    = array_values( array_map( static fn ( array $choice ): string => $choice['label'], array_filter( $choices, static fn ( array $choice ): bool => ManualSource::ID !== $choice['id'] ) ) );
		$sentence = array() === $names
			? __( 'Translating again needs a source that translates.', 'sitechorus' )
			/* translators: %s: Source names, such as "WordPress AI, DeepL or UnSpar". */
			: sprintf( __( 'Translating again needs %s.', 'sitechorus' ), Labels::alternatives( $names ) );

		foreach ( $choices as $index => $choice ) {
			if ( ManualSource::ID === $choice['id'] ) {
				$choices[ $index ]['ready']     = false;
				$choices[ $index ]['reason']    = 'again_unsupported';
				$choices[ $index ]['next_step'] = $sentence;
			}
		}

		return $choices;
	}

	/**
	 * "Then" of a run that translates again: what each language's update
	 * rule does with the new texts, as for every update.
	 *
	 * @param array $editions Languages.
	 * @phpstan-param list<Edition> $editions
	 */
	private static function render_again_then( array $editions ): void {
		echo '<div class="sc-translate-then">';

		foreach ( self::again_then_lines( $editions ) as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * The lines of "Then" for a run that translates again: the pages keep
	 * their addresses, and each language's update rule decides.
	 *
	 * @param array $editions Languages.
	 * @phpstan-param list<Edition> $editions
	 * @return list<string>
	 */
	public static function again_then_lines( array $editions ): array {
		$lines = array( __( 'The pages keep their addresses.', 'sitechorus' ) );

		// Translating again makes no new translations.
		return array_merge( $lines, self::then_lines( $editions, 'publish', true, false ) );
	}

	/**
	 * UnSpar's card: the team and its credits when connected; greyed with
	 * "Connect UnSpar" (for people who may manage SiteChorus) while not
	 * connected, ended or made for another site; greyed with the sentence
	 * for a language it does not translate into.
	 *
	 * @param array $choice  UnSpar.
	 * @phpstan-param Choice $choice
	 * @param bool  $checked Whether it is chosen.
	 */
	private static function render_unspar_card( array $choice, bool $checked ): void {
		$id   = 'sitechorus-source-' . sanitize_html_class( $choice['id'] );
		$off  = false === $choice['ready'];
		$help = self::source_help( $choice, '' );

		if ( ! $off ) {
			echo '<label class="sc-choice" for="' . esc_attr( $id ) . '" data-sitechorus-source="unspar"><input type="radio" id="' . esc_attr( $id ) . '" name="source" value="' . esc_attr( $choice['id'] ) . '"' . checked( $checked, true, false ) . ' />';
			echo '<span><b>' . esc_html( $choice['label'] ) . '</b><span class="sc-choice-help">' . esc_html( $help ) . '</span><span class="sc-choice-help">' . esc_html( self::connected_line( $choice ) ) . '</span>';

			if ( Connection::ALLOWANCE_UNDER_REVIEW === $choice['allowance_state'] ) {
				echo '<span class="sc-choice-help" data-sitechorus-free-start-review>' . esc_html( UnSparSource::free_start_review_sentence() ) . '</span>';
			}

			if ( '' !== $choice['left_out'] ) {
				echo '<span class="sc-choice-help" data-sitechorus-left-out-languages>' . esc_html( $choice['left_out'] ) . '</span>';
			}

			echo '</span></label>';
			return;
		}

		$lines = array();

		if ( 'unsupported_language' === $choice['reason'] ) {
			$lines[] = $choice['next_step'];
		} elseif ( UnSparSource::REASON_CONNECTION_ENDED === $choice['reason'] ) {
			$lines[] = __( 'The UnSpar connection ended.', 'sitechorus' );
		} elseif ( UnSparSource::REASON_OTHER_SITE === $choice['reason'] ) {
			$lines[] = __( 'This UnSpar connection was made for another site address.', 'sitechorus' );
		}

		$connect = 'unsupported_language' !== $choice['reason'] && current_user_can( Capabilities::MANAGE );

		if ( 'unsupported_language' !== $choice['reason'] && ! $connect ) {
			$lines[] = __( 'Ask someone who manages SiteChorus to connect UnSpar.', 'sitechorus' );
		}

		echo '<div class="sc-choice sc-choice--off" data-sitechorus-source="unspar"><input type="radio" id="' . esc_attr( $id ) . '" name="source" value="' . esc_attr( $choice['id'] ) . '" disabled="disabled" aria-labelledby="' . esc_attr( $id . '-title' ) . '" />';
		echo '<span><b id="' . esc_attr( $id . '-title' ) . '">' . esc_html( $choice['label'] ) . '</b><span class="sc-choice-help">' . esc_html( $help ) . '</span>';

		foreach ( $lines as $line ) {
			echo '<span class="sc-choice-help">' . esc_html( $line ) . '</span>';
		}

		if ( $connect ) {
			echo '<span class="sc-row"><button type="submit" name="unspar_connect" value="1" class="button">' . esc_html__( 'Connect UnSpar', 'sitechorus' ) . '</button></span>';
		}

		echo '</span></div>';
	}

	/**
	 * "Connected to UnSpar (Birkenhof) · 25 credits", as the dialog says it
	 * (`connectedLine()`): the team's name stands in parentheses, never next
	 * to the word "team", as UnSpar names personal teams "Lena's Team".
	 * With no credits, the free words the starting allowance has left.
	 *
	 * @param array $choice UnSpar.
	 * @phpstan-param Choice $choice
	 * @return string
	 */
	public static function connected_line( array $choice ): string {
		if ( '' !== $choice['team'] && null !== $choice['credits'] ) {
			/* translators: 1: UnSpar team name, 2: Number of credits. */
			$line = sprintf( _n( 'Connected to UnSpar (%1$s) · %2$s credit', 'Connected to UnSpar (%1$s) · %2$s credits', $choice['credits'], 'sitechorus' ), $choice['team'], number_format_i18n( $choice['credits'] ) );
		} elseif ( '' !== $choice['team'] ) {
			/* translators: %s: UnSpar team name. */
			$line = sprintf( __( 'Connected to UnSpar (%s)', 'sitechorus' ), $choice['team'] );
		} else {
			$line = __( 'Connected', 'sitechorus' );
		}

		if ( ! $choice['credits'] && null !== $choice['allowance_left'] && $choice['allowance_left'] > 0 ) {
			/* translators: %s: Number of words. */
			$line .= ' · ' . sprintf( _n( '%s free word left', '%s free words left', $choice['allowance_left'], 'sitechorus' ), number_format_i18n( $choice['allowance_left'] ) );
		}

		return $line;
	}

	/**
	 * The objects of a selection as `post:41,post:42`.
	 *
	 * @param mixed $objects Objects.
	 * @return string
	 */
	private static function object_keys( mixed $objects ): string {
		$keys = array();

		foreach ( is_array( $objects ) ? $objects : array() as $object ) {
			if ( is_array( $object ) && is_string( $object['kind'] ?? null ) && is_int( $object['id'] ?? null ) ) {
				$keys[] = $object['kind'] . ':' . $object['id'];
			}
		}

		return implode( ',', $keys );
	}

	/**
	 * A problem in the callout: its sentence and next step. A one-click
	 * connection to UnSpar that cannot work on this site (no HTTPS, or the
	 * site and its admin on different hosts) is a calm warning with the way
	 * to the key field, as the Translate dialog shows it with JavaScript.
	 *
	 * @param ServiceError $problem Refusal.
	 */
	private static function render_problem( ServiceError $problem ): void {
		$next  = is_array( $problem->details['next_step'] ?? null ) && is_string( $problem->details['next_step']['text'] ?? null ) ? $problem->details['next_step']['text'] : '';
		$tone  = 'sitechorus_estimate_changed' === $problem->error_code ? 'warn' : 'bad';
		$link  = '';
		$label = '';

		if ( 'sitechorus_spending_cap_reached' === $problem->error_code && current_user_can( Capabilities::MANAGE ) ) {
			$link  = Screens::url( Screens::SETTINGS, array( 'tab' => 'sources' ) );
			$label = __( 'Change the cap', 'sitechorus' );
		}

		if ( in_array( $problem->error_code, array( 'sitechorus_unspar_address_mismatch', 'sitechorus_unspar_https_required' ), true ) ) {
			$tone = 'warn';

			if ( current_user_can( Capabilities::MANAGE ) ) {
				$link  = Screens::url( Screens::SETTINGS, array( 'tab' => 'sources' ) );
				$label = __( 'Paste a team API key', 'sitechorus' );
			}
		}

		$sentence = trim( $problem->getMessage() . ' ' . ( str_contains( $problem->getMessage(), $next ) ? '' : $next ) );

		Ui::callout( $tone, $sentence, $link, $label );
	}

	/**
	 * "Then": what happens with the translations, the choice for new ones
	 * (remembered per language), and when the run creates translations
	 * with a source that translates in runs, what happens with the next new
	 * page or post: the sentence of each language that translates them
	 * automatically, and "Also translate new pages and posts automatically"
	 * for the others, for people who may manage languages and start runs.
	 *
	 * @param array                    $editions Languages.
	 * @phpstan-param list<Edition> $editions
	 * @param string                   $status   `publish`, `draft`, or empty for By hand.
	 * @param array<string,mixed>|null $estimate Estimate.
	 * @param array                    $source   The chosen source.
	 * @phpstan-param Choice $source
	 * @param EditionRegistry          $registry Editions.
	 * @param bool                     $updating Whether the dialog speaks of an update: nothing is said of new translations or new posts.
	 */
	private static function render_then( array $editions, string $status, ?array $estimate, array $source, EditionRegistry $registry, bool $updating ): void {
		$items   = is_array( $estimate['items'] ?? null ) ? $estimate['items'] : array();
		$updates = (int) ( $items[ JobItem::ACTION_UPDATE ] ?? 0 ) > 0;
		$creates = ! $updating && ( null === $estimate || ! self::updates_only( $estimate ) );

		echo '<div class="sc-translate-then">';

		foreach ( self::then_lines( $editions, $status, $updates, $creates ) as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}

		if ( '' === $status ) {
			echo '</div>';
			return;
		}

		if ( $creates ) {
			Ui::choice_cards(
				'publish',
				__( 'New translations', 'sitechorus' ),
				array(
					array(
						'value' => 'publish',
						'title' => __( 'Publish right away', 'sitechorus' ),
					),
					array(
						'value' => 'draft',
						'title' => __( 'Save as drafts', 'sitechorus' ),
					),
				),
				$status
			);
		} else {
			// There is nothing new to publish; the choice stays as it is.
			echo '<input type="hidden" name="publish" value="' . esc_attr( $status ) . '" />';
		}

		if ( $updating ) {
			echo '</div>';
			return;
		}

		// The run creates translations with a source that translates in runs: what happens with the next new post.
		$document = $registry->document();

		foreach ( self::auto_translate_lines( $editions, $document ) as $line ) {
			echo '<p data-sitechorus-auto-translate-line>' . esc_html( $line ) . '</p>';
		}

		$help = current_user_can( Capabilities::MANAGE ) ? self::auto_translate_offer( $editions, $document, $source['label'] ) : null;

		if ( null !== $help ) {
			SettingsForm::checkbox( 'auto_translate_new', 'sitechorus-translate-auto-translate-new', __( 'Also translate new pages and posts automatically', 'sitechorus' ), '1' === ( self::$submitted['auto_translate_new'] ?? '' ), $help );
		}

		echo '</div>';
	}

	/**
	 * The publish behaviour in sentences (`ux.md` 5.4, "Then").
	 *
	 * @param array  $editions Languages.
	 * @phpstan-param list<Edition> $editions
	 * @param string $status   `publish`, `draft`, or empty for By hand.
	 * @param bool   $updates  Whether existing translations are updated too.
	 * @param bool   $creates  Whether new translations are made; false for a run that only updates, which has nothing to say about them.
	 * @return list<string>
	 */
	public static function then_lines( array $editions, string $status, bool $updates, bool $creates = true ): array {
		$lines = $creates ? array( self::created_line( $editions, $status ) ) : array();

		if ( $updates ) {
			foreach ( $editions as $edition ) {
				$lines[] = match ( $edition->update_rule ) {
					/* translators: %s: Language name. */
					'draft'     => sprintf( __( 'Updates in %s are saved as drafts for you to apply.', 'sitechorus' ), $edition->name ),
					/* translators: %s: Language name. */
					'flag_only' => sprintf( __( 'Updates in %s are only marked as outdated, as its settings say.', 'sitechorus' ), $edition->name ),
					/* translators: %s: Language name. */
					default     => sprintf( __( 'Updates in %s are published right away.', 'sitechorus' ), $edition->name ),
				};
			}
		}

		return $lines;
	}

	/**
	 * What happens to the new translations of a run, the first line of
	 * "Then".
	 *
	 * @param array  $editions Languages.
	 * @phpstan-param list<Edition> $editions
	 * @param string $status   `publish`, `draft`, or empty for By hand.
	 * @return string
	 */
	private static function created_line( array $editions, string $status ): string {
		if ( '' === $status ) {
			return __( 'Copies are saved as drafts.', 'sitechorus' );
		}

		if ( 'draft' === $status ) {
			return __( 'Translations are saved as drafts.', 'sitechorus' );
		}

		if ( array() === $editions ) {
			return __( 'Translations are published right away.', 'sitechorus' );
		}

		$name   = static fn ( Edition $edition ): string => $edition->name;
		$hidden = array_values( array_filter( $editions, static fn ( Edition $edition ): bool => ! $edition->is_live() ) );

		return array() === $hidden
			/* translators: %s: Language names. */
			? sprintf( _n( 'Translations are published right away. %s is live.', 'Translations are published right away. %s are live.', count( $editions ), 'sitechorus' ), Labels::language_list( array_map( $name, $editions ) ) )
			/* translators: %s: Language names. */
			: sprintf( _n( 'Translations are published right away. %s is hidden, so only you see them.', 'Translations are published right away. %s are hidden, so only you see them.', count( $hidden ), 'sitechorus' ), Labels::language_list( array_map( $name, $hidden ) ) );
	}

	/**
	 * The sentence of each language of the run that translates new pages
	 * and posts automatically, naming its own source (`ux.md` 5.4, "Then").
	 *
	 * @param array            $editions Languages of the run.
	 * @phpstan-param list<Edition> $editions
	 * @param EditionsDocument $document Editions.
	 * @return list<string>
	 */
	public static function auto_translate_lines( array $editions, EditionsDocument $document ): array {
		$lines = array();

		foreach ( $editions as $edition ) {
			if ( null !== $edition->auto_translate_new && ! $document->is_main( $edition->id ) ) {
				$lines[] = (string) EditionService::auto_translate_view( $document, $edition )['sentence'];
			}
		}

		return $lines;
	}

	/**
	 * The help of "Also translate new pages and posts automatically", for
	 * people who may start runs, when a language of the run besides the
	 * main one does not translate new pages and posts automatically yet:
	 * "From now on, new pages and posts in German are translated into
	 * English with UnSpar a few minutes after they are published. …", all
	 * such languages in one sentence. Null when there is none.
	 *
	 * @param array            $editions Languages of the run.
	 * @phpstan-param list<Edition> $editions
	 * @param EditionsDocument $document Editions.
	 * @param string           $source   The run's source, by name.
	 * @return string|null
	 */
	public static function auto_translate_offer( array $editions, EditionsDocument $document, string $source ): ?string {
		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			return null;
		}

		$names = array();

		foreach ( $editions as $edition ) {
			if ( null === $edition->auto_translate_new && ! $document->is_main( $edition->id ) ) {
				$names[] = $edition->name;
			}
		}

		if ( array() === $names ) {
			return null;
		}

		return sprintf(
			/* translators: 1: Main language name, such as "German", 2: Language names, such as "English and French", 3: Source name, such as "UnSpar". */
			__( 'From now on, new pages and posts in %1$s are translated into %2$s with %3$s a few minutes after they are published. Their translations are published like their originals. These runs start without asking you to confirm the estimate, and count against the monthly cap.', 'sitechorus' ),
			$document->main()->name,
			Labels::language_list( $names ),
			$source
		);
	}

	/**
	 * Where Cancel goes: back to the screen the dialog came from.
	 *
	 * @param TranslateRequest $request Request.
	 * @return string
	 */
	private static function close_url( TranslateRequest $request ): string {
		$part = $request->part();

		if ( null !== $part && in_array( $request->from, array( 'compare', 'changes' ), true ) ) {
			return Screens::url(
				'changes' === $request->from ? Screens::CHANGES : Screens::COMPARE,
				array(
					'kind'    => ObjectRef::POST,
					'id'      => (string) $part['id'],
					'edition' => $part['edition'],
				)
			);
		}

		$refs = $request->refs();

		if ( in_array( $request->from, array( 'compare', 'changes' ), true ) && 1 === count( $refs ) && 1 === count( $request->editions ) ) {
			return Screens::url(
				'changes' === $request->from ? Screens::CHANGES : Screens::COMPARE,
				array(
					'kind'    => $refs[0]->kind,
					'id'      => (string) $refs[0]->id,
					'edition' => $request->editions[0],
				)
			);
		}

		if ( in_array( $request->from, array( 'editor', 'posts' ), true ) && array() !== $refs ) {
			$first = $refs[0];

			if ( ObjectRef::TERM === $first->kind ) {
				$term = get_term( $first->id );

				return $term instanceof WP_Term ? ( 'editor' === $request->from ? admin_url( 'term.php?taxonomy=' . rawurlencode( $term->taxonomy ) . '&tag_ID=' . $term->term_id ) : admin_url( 'edit-tags.php?taxonomy=' . rawurlencode( $term->taxonomy ) ) ) : admin_url();
			}

			return 'editor' === $request->from ? (string) get_edit_post_link( $first->id, 'raw' ) : admin_url( 'edit.php?post_type=' . rawurlencode( (string) get_post_type( $first->id ) ) );
		}

		return match ( $request->from ) {
			'media'     => admin_url( 'upload.php?mode=list' ),
			'languages' => 1 === count( $request->editions )
				? Screens::url(
					Screens::LANGUAGES,
					array(
						'view'    => 'edit',
						'edition' => $request->editions[0],
					)
				)
				: Screens::url( Screens::LANGUAGES ),
			'strings'   => Screens::url( Screens::STRINGS, 1 === count( $request->editions ) ? array( 'edition' => $request->editions[0] ) : array() ),
			'overview'  => Screens::url( Screens::OVERVIEW ),
			'jobs'      => Selection::FAILED_OF === $request->kind() ? Screens::url( Screens::JOBS, array( 'job' => (string) $request->selection[ Selection::FAILED_OF ] ) ) : Screens::url( Screens::JOBS ),
			default     => isset( $request->args['back'] )
				? Screens::url( Screens::TRANSLATIONS, TranslationsFilter::from_back( $request->args['back'], new EditionRegistry() )->args() )
				: Screens::url( Screens::TRANSLATIONS, array_diff_key( $request->args, array_flip( array( 'from', 'editions', 'objects', 'failed_of' ) ) ) ),
		};
	}

	/**
	 * Label of the back link.
	 *
	 * @param TranslateRequest $request Request.
	 * @return string
	 */
	private static function back_label( TranslateRequest $request ): string {
		return match ( $request->from ) {
			'editor'    => __( 'Back to editing', 'sitechorus' ),
			'posts'     => __( 'Back to the list', 'sitechorus' ),
			'media'     => __( 'Media Library', 'sitechorus' ),
			'overview'  => __( 'Overview', 'sitechorus' ),
			'languages' => __( 'Languages', 'sitechorus' ),
			'jobs'      => __( 'Jobs', 'sitechorus' ),
			'compare'   => __( 'Side by side', 'sitechorus' ),
			'changes'   => __( 'What changed', 'sitechorus' ),
			'strings'   => __( 'Strings', 'sitechorus' ),
			default     => __( 'Translations', 'sitechorus' ),
		};
	}

	/**
	 * The title of a post, term or image, for people.
	 *
	 * @param ObjectRef $ref Object.
	 * @return string
	 */
	private static function title( ObjectRef $ref ): string {
		if ( JobItem::KIND_MEDIA === $ref->kind ) {
			$attachment = get_post( $ref->id );

			return $attachment instanceof WP_Post && 'attachment' === $attachment->post_type && current_user_can( 'read_post', $ref->id ) ? Labels::plain_text( $attachment->post_title ) : '';
		}

		if ( ObjectRef::TERM === $ref->kind ) {
			$term = get_term( $ref->id );

			return $term instanceof WP_Term && current_user_can( 'edit_term', $ref->id ) ? Labels::plain_text( $term->name ) : '';
		}

		return current_user_can( 'read_post', $ref->id ) ? (string) Labels::plain_title( $ref ) : '';
	}

	/**
	 * The WP-CLI command that estimates the same run.
	 *
	 * @param TranslateRequest $request Request.
	 * @param string           $source  Source ID.
	 * @return string
	 */
	private static function cli_command( TranslateRequest $request, string $source ): string {
		if ( Selection::STRINGS === $request->kind() ) {
			$ids = $request->selection[ Selection::STRINGS ][ Selection::IDS ] ?? array();

			return 'wp sitechorus translate ' . implode( ' ', is_array( $ids ) ? array_map( 'intval', $ids ) : array() ) . ' --kind=string --edition=' . implode( ',', $request->editions ) . ' --source=' . $source . ' --dry-run';
		}

		if ( Selection::FAILED_OF === $request->kind() ) {
			return 'wp sitechorus jobs retry ' . (string) $request->selection[ Selection::FAILED_OF ] . ' --dry-run';
		}

		if ( Selection::MEDIA === $request->kind() ) {
			return 'wp sitechorus translate --kind=media --status=missing --edition=' . implode( ',', $request->editions ) . ' --source=' . $source . ' --dry-run';
		}

		if ( $request->only_media() ) {
			return 'wp sitechorus translate ' . implode( ' ', array_map( static fn ( ObjectRef $ref ): int => $ref->id, $request->refs() ) ) . ' --kind=media --edition=' . implode( ',', $request->editions ) . ' --source=' . $source . ' --dry-run';
		}

		$part = $request->part();

		if ( null !== $part ) {
			return 'wp sitechorus conflicts resolve ' . $part['id'] . ' --edition=' . $part['edition'] . ' --part=' . $part['key'] . ' --take --source=' . $source . ' --dry-run';
		}

		$options = ' --edition=' . implode( ',', $request->editions ) . ' --source=' . $source . ( $request->again ? ' --again' . ( $request->include_edited ? ' --include-edited' : '' ) : '' ) . ' --dry-run';
		$refs    = $request->refs();

		if ( array() !== $refs ) {
			// Images come along with their posts; on their own the line above names them.
			$refs  = array_values( array_filter( $refs, static fn ( ObjectRef $ref ): bool => JobItem::KIND_MEDIA !== $ref->kind ) );
			$posts = array_filter( $refs, static fn ( ObjectRef $ref ): bool => ObjectRef::POST === $ref->kind );
			$kind  = array() === $posts ? ' --kind=term' : '';
			$ids   = array_map( static fn ( ObjectRef $ref ): int => $ref->id, array() === $posts ? $refs : array_values( $posts ) );

			return 'wp sitechorus translate ' . implode( ' ', $ids ) . $kind . $options;
		}

		$filter = is_object( $request->selection[ Selection::FILTER ] ?? null ) ? (array) $request->selection[ Selection::FILTER ] : array();
		$chosen = is_string( $filter['status'] ?? null ) ? $filter['status'] : '';

		// Translating again without --status takes every version, so the line keeps any other status as it is; one the command does not know is refused there, never run wider.
		$status = $request->again
			? ( '' !== $chosen && 'any' !== $chosen ? ' --status=' . $chosen : '' )
			: ( in_array( $chosen, array( 'missing', 'outdated', 'draft' ), true ) ? ' --status=' . $chosen : '' );

		return 'wp sitechorus translate' . $options . $status;
	}
}
