<?php
/**
 * The forms of side by side and What changed.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Content\InheritedStatus;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Security\Policy;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Applier;
use SiteChorus\Sync\Conflicts;
use SiteChorus\Sync\FormatDetector;
use SiteChorus\Sync\FormatWriter;
use SiteChorus\Sync\LostHtml;
use SiteChorus\Sync\SameAsOriginal;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncState;
use SiteChorus\Sync\Tracking;
use SiteChorus\Sync\TranslationActions;
use WP_Post;

/**
 * Every change the two screens make, as form posts that work without
 * JavaScript: saving a part by hand, settling a decision (keep, a text of
 * one's own, removing a part the original no longer has), marking as up
 * to date, publishing a draft, and applying or discarding a waiting
 * update. Each handler checks the nonce and the capability in the
 * function that reads the input and calls the service the API calls
 * (`TranslationActions`, which checks `edit_post` on the translation).
 * Publishing has no SiteChorus route: it checks the policy and saves the
 * post as published with `wp_update_post()`, as WordPress's own
 * `POST /wp/v2/posts/{id} { "status": "publish" }` does, so a draft that
 * never had an address gets one.
 *
 * After a change the screen redirects back to the same part with a result
 * notice. A refused part renders the screen again with the submitted text
 * in its editor and the refusal's sentence under it.
 *
 * @phpstan-import-type Row from TranslationParts
 */
final class PartForms {

	public const NONCE_ACTION = 'sitechorus_parts';
	public const NONCE_FIELD  = 'sitechorus_parts_nonce';

	public const SAVE            = 'save';
	public const TEXT            = 'text';
	public const KEEP            = 'keep';
	public const REMOVE          = 'remove';
	public const MARK            = 'mark';
	public const CARRY           = 'carry';
	public const PUBLISH         = 'publish';
	public const APPLY_PENDING   = 'apply_pending';
	public const DISCARD_PENDING = 'discard_pending';

	/**
	 * Query arguments a screen keeps across its forms.
	 */
	public const KEPT_ARGS = array( 'kind', 'id', 'edition', 'filter', 'from', 'start' );

	/**
	 * The refusal of the last submission.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * The part and text of the last refused submission.
	 *
	 * @var array{key:string,text:string}|null
	 */
	private static ?array $submitted = null;

	/**
	 * Handle a form of the screen. Checks the nonce and the capability
	 * before reading any input. The form posts to the screen's own address,
	 * so the post and the language it changes are that address's `id` and
	 * `edition`, read here like the form's fields.
	 *
	 * @param string $page Screen slug, to return to.
	 * @return string|null Address to redirect to after a change, null to render the screen.
	 */
	public static function handle( string $page ): ?string {
		self::$error     = null;
		self::$submitted = null;

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			wp_die( esc_html__( 'You do not have permission to translate on this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$field   = static fn ( string $name ): string => isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
		$action  = sanitize_key( $field( 'sitechorus_action' ) );
		$key     = $field( 'key' );
		$text    = isset( $_POST['text'] ) && is_string( $_POST['text'] ) ? str_replace( "\r\n", "\n", wp_check_invalid_utf8( wp_unslash( $_POST['text'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A part's text with markers such as <1>, which sanitize_text_field() would strip; the sync service checks its markup against the original's and escapes it for where it goes.
		$source  = isset( $_GET['id'] ) && is_string( $_GET['id'] ) ? (int) sanitize_text_field( wp_unslash( $_GET['id'] ) ) : 0;
		$edition = isset( $_GET['edition'] ) && is_string( $_GET['edition'] ) ? sanitize_text_field( wp_unslash( $_GET['edition'] ) ) : '';
		$actor   = Actor::current();
		$actions = new TranslationActions();
		$notice  = '';

		try {
			switch ( $action ) {
				case self::SAVE:
					$part = array(
						'key'  => $key,
						'hash' => $field( 'hash' ),
						'text' => $text,
					) + ( '' === $field( 'target_hash' ) ? array() : array( 'target_hash' => $field( 'target_hash' ) ) );

					self::$submitted = array(
						'key'  => $key,
						'text' => $text,
					);
					$actions->apply_segments(
						$actor,
						$source,
						$edition,
						array(
							'segments'       => array( $part ),
							'edited_by_hand' => true,
						),
						false
					);
					$notice = 'saved';
					break;
				case self::TEXT:
					self::$submitted = array(
						'key'  => $key,
						'text' => $text,
					);
					$actions->resolve_conflict( $actor, $source, $edition, $key, Conflicts::TEXT, $text, false );
					$notice = 'saved';
					break;
				case self::KEEP:
					$actions->resolve_conflict( $actor, $source, $edition, $key, Conflicts::KEEP, null, false );
					$notice = 'kept';
					break;
				case self::REMOVE:
					// `take` on a part removed from the original removes it; it needs no source.
					$actions->resolve_conflict( $actor, $source, $edition, $key, Conflicts::TAKE, null, false );
					$notice = 'removed';
					break;
				case self::MARK:
					$actions->mark_up_to_date( $actor, $source, $edition, false );
					$notice = 'marked';
					break;
				case self::CARRY:
					$actions->update_without_texts( $actor, $source, $edition, $field( 'fingerprint' ), false );
					$notice = 'carried';
					break;
				case self::PUBLISH:
					self::publish( $actor, $source, $edition );
					$notice = 'published';
					break;
				case self::APPLY_PENDING:
				case self::DISCARD_PENDING:
					$notice = self::pending( $actions, $actor, $source, $edition, self::APPLY_PENDING === $action );
					break;
				default:
					return null;
			}//end switch
		} catch ( ServiceError $error ) {
			self::$error = $error;
			return null;
		}//end try

		self::$submitted = null;
		$args            = array( 'notice' => $notice );

		foreach ( self::KEPT_ARGS as $name ) {
			if ( '' !== Ui::query_arg( $name ) ) {
				$args[ $name ] = Ui::query_arg( $name );
			}
		}

		$in_place = in_array( $action, array( self::SAVE, self::TEXT, self::KEEP, self::REMOVE ), true );

		return Screens::url( $page, $args ) . ( $in_place && '' !== $key ? '#' . self::anchor( $key ) : '' );
	}

	/**
	 * Apply or discard the waiting update. When the original or the
	 * translation changed since it was prepared, applying drops it, and
	 * the notice says so.
	 *
	 * @param TranslationActions $actions Services.
	 * @param Actor              $actor   Who acts.
	 * @param int                $source  The original.
	 * @param string             $edition Language.
	 * @param bool               $apply   Apply, or discard.
	 * @return string The notice.
	 * @throws ServiceError When the update cannot be handled.
	 */
	private static function pending( TranslationActions $actions, Actor $actor, int $source, string $edition, bool $apply ): string {
		try {
			$actions->handle_pending( $actor, $source, $edition, $apply ? TranslationActions::PENDING_APPLY : TranslationActions::PENDING_DISCARD, false );
		} catch ( ServiceError $error ) {
			if ( $apply && in_array( $error->error_code, array( 'sitechorus_source_changed', 'sitechorus_translation_changed' ), true ) ) {
				return 'pending_dropped';
			}

			throw $error;
		}

		return $apply ? 'applied' : 'discarded';
	}

	/**
	 * Publish a draft translation: the person must be allowed to edit it
	 * and to publish posts of its type, it must have back all HTML that
	 * WordPress took from it (`LostHtml`), and saving it for this person must
	 * take none again; then WordPress publishes it.
	 *
	 * @param Actor  $actor   Who publishes.
	 * @param int    $source  The original.
	 * @param string $edition Language.
	 * @throws ServiceError When it may not be published, or there is no translation.
	 */
	private static function publish( Actor $actor, int $source, string $edition ): void {
		$target = self::translation_id( $source, $edition );
		$post   = get_post( $target );
		$policy = new Policy();

		if ( ! $post instanceof WP_Post ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The translation no longer exists.', 'sitechorus' ), array( 'post' => $target ) );
			throw $refusal;
		}

		$policy->require_update_translation( $actor, $target );
		$policy->require_publish_translation( $actor, $post->post_type );

		if ( 'publish' === $post->post_status ) {
			return;
		}

		$tracking = new Tracking();
		$record   = $tracking->record( $target );
		$state    = null !== $record && array() !== ( $tracking->baseline( $record )->markup->lost ?? array() ) ? $tracking->state( $record ) : null;
		$missing  = null === $state ? array() : LostHtml::missing_from( $state );

		if ( null !== $state && array() !== $missing ) {
			$refusal = ServiceError::refused(
				LostHtml::CODE,
				LostHtml::note( $missing, $edition, true, $state->adapted )['message'],
				array(
					'post' => $target,
					'tags' => $missing,
				)
			);
			throw $refusal;
		}

		$fields = array( 'post_status' => 'publish' );
		Applier::require_whole( $actor, $target, $edition, null, $fields );

		try {
			// Unlike wp_publish_post(), a full save gives a draft without an address its slug.
			( new FormatWriter() )->save( $actor, $target, ( new FormatDetector() )->declared( $post ), $fields );
		} catch ( ServiceError $error ) {
			if ( 'sitechorus_save_failed' !== $error->error_code ) {
				throw $error;
			}

			$refusal = ServiceError::refused(
				'sitechorus_save_failed',
				__( 'WordPress could not publish this translation, so nothing was changed. Open it in the editor and publish it there.', 'sitechorus' ),
				array( 'post' => $target ) + $error->details
			);
			throw $refusal;
		}
	}

	/**
	 * The translation of a post in a language.
	 *
	 * @param int    $source  The original.
	 * @param string $edition Language.
	 * @return int
	 * @throws ServiceError When there is none.
	 */
	private static function translation_id( int $source, string $edition ): int {
		$member = ( new Sync() )->member_for( $source, $edition );

		if ( null === $member ) {
			$refusal = ServiceError::refused( 'sitechorus_translation_missing', __( 'This language has no version of the post yet.', 'sitechorus' ), array( 'post' => $source ) );
			throw $refusal;
		}

		return $member->ref->id;
	}

	/**
	 * The refusal of the last submission, or null.
	 *
	 * @return ServiceError|null
	 */
	public static function error(): ?ServiceError {
		return self::$error;
	}

	/**
	 * The refusal of the last submission when it was about one part's text,
	 * as the sentence shown under that part's editor; empty otherwise.
	 *
	 * @param array $row Row.
	 * @phpstan-param Row $row
	 * @return string
	 */
	public static function row_error( array $row ): string {
		if ( null === self::$error || null === self::$submitted || self::$submitted['key'] !== $row['key'] ) {
			return '';
		}

		return self::part_sentence( self::part_code( self::$error ), $row['markers'], self::refusal_sentence( self::$error ) );
	}

	/**
	 * A refusal's own sentence. A translation that is more public than its
	 * original takes no text at all, so its refusal also says what to do
	 * first.
	 *
	 * @param ServiceError $error Refusal.
	 * @return string
	 */
	private static function refusal_sentence( ServiceError $error ): string {
		$next = is_array( $error->details['next_step'] ?? null ) && is_string( $error->details['next_step']['text'] ?? null ) ? $error->details['next_step']['text'] : '';

		return InheritedStatus::NOT_PUBLIC === $error->error_code && '' !== $next ? $error->getMessage() . ' ' . $next : $error->getMessage();
	}

	/**
	 * The text the last refused submission sent for a part, or null.
	 *
	 * @param array $row Row.
	 * @phpstan-param Row $row
	 * @return string|null
	 */
	public static function submitted_text( array $row ): ?string {
		return null !== self::$error && null !== self::$submitted && self::$submitted['key'] === $row['key'] ? self::$submitted['text'] : null;
	}

	/**
	 * Whether the last refusal is shown under a part rather than as a
	 * notice: it was about one part, and that part's row is on the screen.
	 *
	 * @param string[] $keys Keys of the rows on the screen.
	 * @phpstan-param list<string> $keys
	 * @return bool
	 */
	public static function refused_in_place( array $keys ): bool {
		return null !== self::$error && null !== self::$submitted && in_array( self::$submitted['key'], $keys, true );
	}

	/**
	 * The code of a refusal about one part: a refused batch names the
	 * part's own code.
	 *
	 * @param ServiceError $error Refusal.
	 * @return string
	 */
	public static function part_code( ServiceError $error ): string {
		if ( 'sitechorus_segments_rejected' === $error->error_code ) {
			$rejected = is_array( $error->details['rejected'] ?? null ) ? $error->details['rejected'] : array();
			$first    = is_array( $rejected[0] ?? null ) ? $rejected[0] : array();

			return is_string( $first['code'] ?? null ) ? $first['code'] : $error->error_code;
		}

		return $error->error_code;
	}

	/**
	 * The sentence for a part that could not be saved.
	 *
	 * @param string $code     Refusal code.
	 * @param string $markers  The part's markers sentence; empty when it has none or is not known.
	 * @param string $fallback The refusal's own sentence.
	 * @return string
	 */
	public static function part_sentence( string $code, string $markers, string $fallback ): string {
		return match ( $code ) {
			'sitechorus_placeholder_mismatch' => '' === $markers ? __( 'This part has no markers such as <1>. Remove them.', 'sitechorus' ) : $markers,
			'sitechorus_target_changed'       => self::target_changed(),
			'sitechorus_source_changed', 'sitechorus_unknown_segment', 'sitechorus_conflict_not_found' => __( 'The original of this part changed since you opened the page. Reload to see the current text.', 'sitechorus' ),
			'sitechorus_text_too_long'        => __( 'This text is too long for this part. Shorten it.', 'sitechorus' ),
			default                           => $fallback,
		};
	}

	/**
	 * "This part changed since you opened the page. Reload to see the
	 * current text."
	 *
	 * @return string
	 */
	public static function target_changed(): string {
		return __( 'This part changed since you opened the page. Reload to see the current text.', 'sitechorus' );
	}

	/**
	 * The refusal of the last submission as a notice. A refused part whose
	 * row the screen no longer shows (the original changed meanwhile) gets
	 * its sentence here, with the text sent, so nothing typed is lost.
	 */
	public static function last_error_notice(): void {
		if ( null === self::$error ) {
			return;
		}

		if ( null === self::$submitted ) {
			self::error_notice( self::$error );
			return;
		}

		Ui::notice(
			'error',
			self::part_sentence( self::part_code( self::$error ), '', self::refusal_sentence( self::$error ) )
			/* translators: %s: The text that was not saved. */
			. ' ' . sprintf( __( 'Your text was not saved: "%s"', 'sitechorus' ), self::$submitted['text'] )
		);
	}

	/**
	 * A refusal as a notice: its sentence and its next step.
	 *
	 * @param ServiceError $error Refusal.
	 */
	public static function error_notice( ServiceError $error ): void {
		Ui::notice( 'error', self::refusal_text( $error ) );
	}

	/**
	 * A refusal's sentence and its next step.
	 *
	 * @param ServiceError $error Refusal.
	 * @return string
	 */
	private static function refusal_text( ServiceError $error ): string {
		$next = is_array( $error->details['next_step'] ?? null ) && is_string( $error->details['next_step']['text'] ?? null ) ? $error->details['next_step']['text'] : '';
		$text = $error->getMessage();

		return '' === $next || str_contains( $text, $next ) ? $text : $text . ' ' . $next;
	}

	/**
	 * The result notices of the two screens.
	 *
	 * @param TranslationParts $parts The translation.
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function notices( TranslationParts $parts ): array {
		$name = $parts->edition->name;

		return array(
			'saved'           => array( 'success', self::saved() ),
			'kept'            => array( 'success', __( 'Kept your text.', 'sitechorus' ) ),
			'removed'         => array( 'success', __( 'Removed the part.', 'sitechorus' ) ),
			/* translators: %s: Language name. */
			'marked'          => array( 'success', sprintf( __( 'Marked as up to date. SiteChorus tracks changes to the original from now on, and %s keeps its text.', 'sitechorus' ), $name ) ),
			/* translators: %s: Language name. */
			'carried'         => array( 'success', sprintf( __( 'Updated %s. Nothing had to be translated.', 'sitechorus' ), $name ) ),
			/* translators: %s: Language name. */
			'published'       => array( 'success', sprintf( __( 'Published the %s version.', 'sitechorus' ), $name ) ),
			/* translators: %s: Language name. */
			'applied'         => array( 'success', sprintf( __( 'Applied the update to %s.', 'sitechorus' ), $name ) ),
			/* translators: %s: Language name. */
			'discarded'       => array( 'success', sprintf( __( 'Discarded the update. %s keeps its text.', 'sitechorus' ), $name ) ),
			'pending_dropped' => array( 'warning', __( 'The original changed since this update was prepared. It was discarded; update the translation again.', 'sitechorus' ) ),
		);
	}

	/**
	 * "Saved. This part is now yours; automatic updates will not overwrite it."
	 *
	 * @return string
	 */
	public static function saved(): string {
		return __( 'Saved. This part is now yours; automatic updates will not overwrite it.', 'sitechorus' );
	}

	/**
	 * Open a form that posts one action to the screen.
	 *
	 * @param string               $url    The screen's address.
	 * @param string               $action One of the actions.
	 * @param array<string,string> $fields Hidden fields.
	 * @param string               $classes Classes of the form.
	 * @param array<string,string> $data   More attributes of the form, such as `data-sitechorus-resolve`.
	 */
	public static function form_start( string $url, string $action, array $fields = array(), string $classes = 'sc-inline-form', array $data = array() ): void {
		echo '<form method="post" action="' . esc_url( $url ) . '" class="' . esc_attr( $classes ) . '"';

		foreach ( $data as $attribute => $value ) {
			echo ' ' . esc_attr( $attribute ) . '="' . esc_attr( $value ) . '"';
		}

		echo '>';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, true, true );
		echo '<input type="hidden" name="sitechorus_action" value="' . esc_attr( $action ) . '" />';

		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}
	}

	/**
	 * The header's actions of an adapted version whose original changed
	 * (`ux.md` 5.5 and 5.6): "Edit by hand", because no run updates it, next
	 * to "Mark as up to date". When the original's parts only moved, there is
	 * no part to edit: the order changes in the editor.
	 *
	 * @param string              $hand   Where its changed parts are edited; empty when none changed.
	 * @param string              $editor The version's editor; empty without the right to edit it.
	 * @param array<string,mixed> $mark   "Mark as up to date".
	 * @return array<string,mixed> Options of `Ui::page_start()`.
	 */
	public static function by_hand_actions( string $hand, string $editor, array $mark ): array {
		$url = '' === $hand ? $editor : $hand;

		return array( 'actions' => array( $mark ) ) + ( '' === $url ? array() : array(
			'action'       => $url,
			'action_label' => '' === $hand ? __( 'Open in editor', 'sitechorus' ) : __( 'Edit by hand', 'sitechorus' ),
		) );
	}

	/**
	 * The screen's address with the arguments it keeps, and more.
	 *
	 * @param string               $page  Screen slug.
	 * @param TranslationParts     $parts The translation.
	 * @param array<string,string> $more  More arguments.
	 * @return string
	 */
	public static function url( string $page, TranslationParts $parts, array $more = array() ): string {
		$args = $parts->args();

		foreach ( array( 'filter', 'from', 'start' ) as $name ) {
			if ( '' !== Ui::query_arg( $name ) ) {
				$args[ $name ] = Ui::query_arg( $name );
			}
		}

		return Screens::url( $page, array_filter( array_merge( $args, $more ), static fn ( string $value ): bool => '' !== $value ) );
	}

	/**
	 * The ID of a part's row, for links to it.
	 *
	 * @param string $key Part key.
	 * @return string
	 */
	public static function anchor( string $key ): string {
		return 'sc-part-' . trim( (string) preg_replace( '/[^A-Za-z0-9_-]+/', '-', $key ), '-' );
	}

	/**
	 * "Mark as up to date?" with its confirm (`view=mark`).
	 *
	 * @param string           $page  Screen slug.
	 * @param TranslationParts $parts The translation.
	 */
	public static function render_mark( string $page, TranslationParts $parts ): void {
		$close = self::url( $page, $parts );
		$name  = $parts->edition->name;
		$title = __( 'Mark as up to date?', 'sitechorus' );

		Ui::page_start(
			$title,
			array(
				'back'       => $close,
				'back_label' => Screens::CHANGES === $page ? __( 'What changed', 'sitechorus' ) : __( 'Side by side', 'sitechorus' ),
			)
		);

		if ( null !== self::$error ) {
			self::error_notice( self::$error );
		}

		Ui::dialog_start( $title, 'sitechorus-mark-title', $close );
		echo '<div class="sc-dialog-body">';

		if ( $parts->unchecked() ) {
			/* translators: %s: Language name. */
			echo '<p>' . esc_html( sprintf( __( 'Mark the %s version as up to date with the original as it is now?', 'sitechorus' ), $name ) ) . '</p>';
			echo '<p class="sc-muted">' . esc_html__( 'SiteChorus starts tracking changes from now.', 'sitechorus' ) . '</p>';
		} else {
			/* translators: %s: Language name. */
			echo '<p>' . esc_html( sprintf( __( 'Mark as up to date without changing the %s text? SiteChorus records the original as it is now, so these changes no longer count as outdated.', 'sitechorus' ), $name ) ) . '</p>';
		}

		self::render_same_as_original( $parts->state );
		echo '</div>';
		self::form_start( $close, self::MARK, array(), 'sc-dialog-foot' );
		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Mark as up to date', 'sitechorus' ) . '</button></form>';
		Ui::dialog_end();

		Ui::page_end(
			array( 'wp sitechorus mark-up-to-date ' . $parts->source->ID . ' --edition=' . $parts->edition->id ),
			array( 'POST /wp-json/sitechorus/v1/content/post/' . $parts->source->ID . '/mark-up-to-date {"edition":"' . $parts->edition->id . '"}' )
		);
	}

	/**
	 * "Update German?" with its confirm (`view=carry`), for an update that
	 * needs no new text.
	 *
	 * @param string           $page  Screen slug.
	 * @param TranslationParts $parts The translation.
	 */
	public static function render_carry( string $page, TranslationParts $parts ): void {
		$close = self::url( $page, $parts );
		$print = $parts->state->source_fingerprint;
		/* translators: %s: Language name. */
		$title = sprintf( __( 'Update %s?', 'sitechorus' ), $parts->edition->name );

		Ui::page_start(
			$title,
			array(
				'back'       => $close,
				'back_label' => Screens::CHANGES === $page ? __( 'What changed', 'sitechorus' ) : __( 'Side by side', 'sitechorus' ),
			)
		);

		$refused = null;
		$steps   = array();
		$update  = false;

		try {
			$report = ( new TranslationActions() )->update_without_texts( Actor::current(), $parts->source->ID, $parts->edition->id, $print, true );
			$steps  = $report['summary'];
			$update = $report['changed'];
		} catch ( ServiceError $refusal ) {
			$refused = $refusal;
		}

		if ( null !== self::$error ) {
			self::error_notice( self::$error );
		}

		Ui::dialog_start( $title, 'sitechorus-carry-title', $close );
		echo '<div class="sc-dialog-body">';

		if ( null !== $refused ) {
			// In the dialog itself: opened over the screen, it shows nothing else of this page.
			Ui::callout( 'warn', self::refusal_text( $refused ) );
		} else {
			echo '<p>' . esc_html(
				'publish' === $parts->translation->post_status
					? __( 'Nothing has to be translated for this update, so it costs nothing. Visitors see it at once.', 'sitechorus' )
					: __( 'Nothing has to be translated for this update, so it costs nothing.', 'sitechorus' )
			) . '</p><ul class="sc-settings-list">';

			foreach ( $steps as $step ) {
				echo '<li>' . esc_html( $step ) . '</li>';
			}

			echo '</ul>';
		}

		echo '</div>';
		self::form_start( $close, self::CARRY, array( 'fingerprint' => $print ), 'sc-dialog-foot' );
		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		echo '<button type="submit" class="button button-primary"' . disabled( $update, false, false ) . '>' . esc_html__( 'Update', 'sitechorus' ) . '</button></form>';
		Ui::dialog_end();

		Ui::page_end(
			array( 'wp sitechorus sync ' . $parts->source->ID . ' --edition=' . $parts->edition->id ),
			array( 'PUT /wp-json/sitechorus/v1/content/post/' . $parts->source->ID . '/translations/' . $parts->edition->id . '/segments {"batch_id":"…","source_fingerprint":"' . $print . '","segments":[]}' )
		);
	}

	/**
	 * The header's primary action of an outdated translation: "Update 3
	 * parts" opens the Translate dialog, or a confirm when nothing needs a
	 * new text, since that takes no translation source.
	 *
	 * @param string           $page  Screen slug.
	 * @param TranslationParts $parts The translation.
	 * @param string           $from  The screen, as the Translate dialog names it.
	 * @return array<string,mixed> Options of `Ui::page_start()`.
	 */
	public static function update_action( string $page, TranslationParts $parts, string $from ): array {
		if ( $parts->needs_no_text() ) {
			return array(
				'action'        => self::url( $page, $parts, array( 'view' => 'carry' ) ),
				'action_label'  => $parts->update_label(),
				'action_dialog' => true,
			);
		}

		$request = self::update_request( $parts, $from );

		return array(
			'action'            => $request->url(),
			'action_label'      => $parts->update_label(),
			'action_attributes' => array(
				'data-sitechorus-translate' => (string) wp_json_encode( $request->dialog_data( TranslationParts::title_of( $parts->source ) ) + array( 'update' => true ) ),
				'aria-haspopup'             => 'dialog',
			),
		);
	}

	/**
	 * The warning of a confirm for one translation when parts still have the
	 * original's text: the dry run's sentence, then up to 3 of the texts in
	 * the original's language. Nothing when no part counts. The mark button
	 * stays.
	 *
	 * @param SyncState $state The translation as it stands.
	 */
	public static function render_same_as_original( SyncState $state ): void {
		$check    = new SameAsOriginal();
		$same     = $check->of( $state );
		$sentence = $check->sentence( $state, $same, false );

		if ( null === $sentence ) {
			return;
		}

		echo '<div class="sc-callout sc-callout--warn"><p>' . esc_html( $sentence ) . '</p><ul class="sc-settings-list"';
		PartRenderer::lang( $check->language( $state ) );
		echo '>';

		foreach ( array_slice( $same['parts'], 0, 3 ) as $part ) {
			echo '<li>' . esc_html( wp_html_excerpt( $part['text'], 60, '…' ) ) . '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * "Publish the English version?" with its confirm (`view=publish`).
	 *
	 * @param string           $page  Screen slug.
	 * @param TranslationParts $parts The translation.
	 */
	public static function render_publish( string $page, TranslationParts $parts ): void {
		$close = self::url( $page, $parts );
		/* translators: %s: Language name. */
		$title = sprintf( __( 'Publish the %s version?', 'sitechorus' ), $parts->edition->name );
		$type  = get_post_type_object( $parts->translation->post_type );
		$base  = null === $type ? 'posts' : ( is_string( $type->rest_base ) && '' !== $type->rest_base ? $type->rest_base : $type->name );

		Ui::page_start(
			$title,
			array(
				'back'       => $close,
				'back_label' => __( 'Side by side', 'sitechorus' ),
			)
		);

		if ( null !== self::$error ) {
			self::error_notice( self::$error );
		}

		Ui::dialog_start( $title, 'sitechorus-publish-title', $close );
		echo '<div class="sc-dialog-body">';

		echo '<p>' . esc_html(
			$parts->edition->is_live()
				/* translators: %s: Title of the translation. */
				? sprintf( __( 'Visitors can read "%s" as soon as it is published.', 'sitechorus' ), TranslationParts::title_of( $parts->translation ) )
				/* translators: 1: Title of the translation, 2: Language name. */
				: sprintf( __( '"%1$s" is published, but visitors see it only once %2$s is live.', 'sitechorus' ), TranslationParts::title_of( $parts->translation ), $parts->edition->name )
		) . '</p></div>';
		self::form_start( $close, self::PUBLISH, array(), 'sc-dialog-foot' );
		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Publish', 'sitechorus' ) . '</button></form>';
		Ui::dialog_end();

		Ui::page_end(
			array( 'wp post update ' . $parts->translation->ID . ' --post_status=publish' ),
			array( 'POST /wp-json/wp/v2/' . $base . '/' . $parts->translation->ID . ' {"status":"publish"}' )
		);
	}

	/**
	 * The language's last source, which "Translate this part" preselects:
	 * the source that last updated the translation, unless that was a
	 * person or an agent.
	 *
	 * @param TranslationParts $parts The translation.
	 * @return string Empty for the person's last one.
	 */
	public static function last_source( TranslationParts $parts ): string {
		$last = $parts->record->updated_by ?? '';

		return in_array( $last, array( '', 'manual', 'agent' ), true ) ? '' : $last;
	}

	/**
	 * The `take` request of a decided part for the Translate dialog.
	 *
	 * @param TranslationParts $parts The translation.
	 * @param string           $key   Decision key.
	 * @param string           $from  Screen.
	 * @return TranslateRequest
	 */
	public static function take_request( TranslationParts $parts, string $key, string $from ): TranslateRequest {
		return TranslateRequest::take( $parts->source->ID, $parts->edition->id, $key, self::last_source( $parts ), $from );
	}

	/**
	 * The request of "Update N parts": this item into this language.
	 *
	 * @param TranslationParts $parts The translation.
	 * @param string           $from  Screen.
	 * @return TranslateRequest
	 */
	public static function update_request( TranslationParts $parts, string $from ): TranslateRequest {
		return TranslateRequest::objects( array( ObjectRef::post( $parts->source->ID ) ), array( $parts->edition->id ), $from );
	}
}
