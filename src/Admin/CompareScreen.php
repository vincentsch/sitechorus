<?php
/**
 * Side by side.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationState;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Security\ErrorForReader;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\Ulid;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SyncState;

/**
 * Side by side (`sitechorus-compare&kind=post&id=…&edition=…`, `ux.md`
 * 5.5): a translation next to its original, part by part, with the
 * changes of the original as word diffs, an editor in every translation
 * cell, and the decisions with their three choices. A server screen that
 * works without JavaScript; the `compare` script saves in place, adds the
 * keyboard shortcuts, the bar for several parts being edited and the
 * announcements.
 *
 * @phpstan-import-type Row from TranslationParts
 */
final class CompareScreen {

	/**
	 * The translation read on screen load, by `<id>|<edition>`, so the
	 * render does not read it again.
	 *
	 * @var array<string,TranslationParts|null>
	 */
	private static array $loaded = array();

	/**
	 * Screen load: a form, or a translation that is missing, which opens
	 * the Translate dialog's page for this item.
	 */
	public static function on_load(): void {
		$GLOBALS['title'] = __( 'Side by side', 'sitechorus' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Hidden screens have no menu entry to take the title from.

		$redirect = PartForms::handle( Screens::COMPARE ) ?? self::missing_redirect();

		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Where a missing translation leads: the Translate dialog's page for
	 * this item and language.
	 *
	 * @return string|null Null when the translation exists or the request is not about one.
	 */
	public static function missing_redirect(): ?string {
		$id      = (int) Ui::query_arg( 'id' );
		$edition = Ui::query_arg( 'edition' );

		if ( $id < 1 || ! ( new EditionRegistry() )->has( $edition ) || ! current_user_can( Capabilities::TRANSLATE ) ) {
			return null;
		}

		try {
			$parts = TranslationParts::load( Actor::current(), $id, $edition );
		} catch ( ServiceError $error ) {
			unset( $error );
			return null;
		}

		self::$loaded = array( $id . '|' . $edition => $parts );

		return null === $parts ? TranslateRequest::objects( array( ObjectRef::post( $id ) ), array( $edition ), 'translations' )->url() : null;
	}

	/**
	 * Render the screen or one of its confirms.
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			wp_die( esc_html__( 'You do not have permission to see the translations of this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$parts = self::load( __( 'Side by side', 'sitechorus' ) );

		if ( null === $parts ) {
			return;
		}

		match ( Ui::query_arg( 'view' ) ) {
			'mark'    => PartForms::render_mark( Screens::COMPARE, $parts ),
			'carry'   => PartForms::render_carry( Screens::COMPARE, $parts ),
			'publish' => PartForms::render_publish( Screens::COMPARE, $parts ),
			default   => self::render_parts( $parts ),
		};
	}

	/**
	 * Read the translation, or show why it cannot be shown.
	 *
	 * @param string $title Title of the screen for the problem page.
	 * @return TranslationParts|null
	 */
	public static function load( string $title ): ?TranslationParts {
		$parts = null;

		if ( '' !== Ui::query_arg( 'kind' ) && ObjectRef::POST !== Ui::query_arg( 'kind' ) ) {
			// Terms have no change tracking; nothing links them here.
			$problem = __( 'Terms are translated once and then edited directly, so they have no side by side view. Open the term to edit its translation.', 'sitechorus' );
		} else {
			try {
				$key   = (int) Ui::query_arg( 'id' ) . '|' . Ui::query_arg( 'edition' );
				$parts = self::$loaded[ $key ] ?? TranslationParts::load( Actor::current(), (int) Ui::query_arg( 'id' ), Ui::query_arg( 'edition' ) );
				// Read once per request; a later read in the same request (tests) reads again.
				self::$loaded = array();
				$problem      = null === $parts ? __( 'This language has no version of the post yet. Translate it first.', 'sitechorus' ) : '';
			} catch ( ServiceError $error ) {
				$problem = ErrorForReader::of( $error, Actor::current() )->getMessage();
			}
		}

		if ( null !== $parts ) {
			return $parts;
		}

		Ui::page_start(
			$title,
			array(
				'back'       => Screens::url( Screens::TRANSLATIONS ),
				'back_label' => __( 'Translations', 'sitechorus' ),
			)
		);
		Ui::notice( 'error', $problem );
		Ui::page_end();

		return null;
	}

	/**
	 * The screen.
	 *
	 * @param TranslationParts $parts The translation.
	 */
	private static function render_parts( TranslationParts $parts ): void {
		$filter   = in_array( Ui::query_arg( 'filter' ), TranslationParts::FILTERS, true ) ? Ui::query_arg( 'filter' ) : TranslationParts::FILTER_ALL;
		$rows     = $parts->filtered( $filter );
		$counts   = $parts->counts();
		$total    = count( $rows );
		$paged    = $total > TranslationParts::ONE_PAGE;
		$start    = $paged ? max( 0, min( (int) Ui::query_arg( 'start' ), $total - 1 ) ) : 0;
		$start    = $start - $start % TranslationParts::PAGE_SIZE;
		$shown    = $paged ? array_slice( $rows, $start, TranslationParts::PAGE_SIZE ) : $rows;
		$name     = $parts->edition->name;
		$original = null === $parts->source_edition ? __( 'Original', 'sitechorus' ) : sprintf( /* translators: %s: Language name. */ __( '%s (original)', 'sitechorus' ), $parts->source_edition->name );

		Ui::page_start( TranslationParts::title_of( $parts->translation ), self::header( $parts ) );
		echo '<p class="sc-intro" data-sitechorus-swap="intro">' . esc_html( self::intro( $parts ) ) . '</p>';

		Ui::result_notice( PartForms::notices( $parts ) );

		// A refused part shows its sentence under its editor, or here when the screen no longer has its row.
		if ( ! PartForms::refused_in_place( array_column( $shown, 'key' ) ) ) {
			PartForms::last_error_notice();
		}

		if ( null !== $parts->pending ) {
			/* translators: %s: Language name. */
			Ui::notice( 'info', sprintf( __( 'An update is waiting to be applied. %s does not have it yet.', 'sitechorus' ), $name ), PartForms::url( Screens::CHANGES, $parts ), __( 'Review it under What changed', 'sitechorus' ) );
		}

		self::render_tabs( $parts );

		$filters = array();
		$labels  = array(
			TranslationParts::FILTER_ALL      => __( 'All parts', 'sitechorus' ),
			TranslationParts::FILTER_CHANGED  => __( 'Changed', 'sitechorus' ),
			TranslationParts::FILTER_DECISION => __( 'Needs a decision', 'sitechorus' ),
			TranslationParts::FILTER_HAND     => __( 'Edited by hand', 'sitechorus' ),
		);

		// Not checked yet, SiteChorus cannot know what changed or needs a decision, so it does not count them.
		if ( $parts->unchecked() ) {
			unset( $labels[ TranslationParts::FILTER_CHANGED ], $labels[ TranslationParts::FILTER_DECISION ] );
		}

		// Nothing in an adapted version waits for a decision: the parts its person wrote are among the changed ones.
		if ( $parts->adapted() ) {
			unset( $labels[ TranslationParts::FILTER_DECISION ] );
		}

		foreach ( $labels as $chip => $label ) {
			$filters[] = array(
				'label'   => $label,
				'count'   => $counts[ $chip ],
				'url'     => Screens::url( Screens::COMPARE, $parts->args() + ( TranslationParts::FILTER_ALL === $chip ? array() : array( 'filter' => $chip ) ) + ( '' === Ui::query_arg( 'from' ) ? array() : array( 'from' => Ui::query_arg( 'from' ) ) ) ),
				'current' => $chip === $filter,
			);
		}

		echo '<div data-sitechorus-swap="chips">';
		Ui::chip_filters( __( 'Filter parts', 'sitechorus' ), $filters );
		echo '</div>';

		$data = array(
			'id'      => $parts->source->ID,
			'edition' => $parts->edition->id,
			'batch'   => Ulid::generate()->to_string(),
			'name'    => $name,
		);

		echo '<section class="sc-card" aria-labelledby="sitechorus-parts-title" data-sitechorus-parts><h2 id="sitechorus-parts-title" class="screen-reader-text">' . esc_html__( 'Parts', 'sitechorus' ) . '</h2>';
		echo '<div class="sc-compare" data-sitechorus-compare="' . esc_attr( (string) wp_json_encode( $data ) ) . '">';
		echo '<div class="sc-compare-head" aria-hidden="true"><span></span><span';
		PartRenderer::lang( $parts->source_edition );
		echo '>' . esc_html( $original ) . '</span><span>' . esc_html( $name ) . '</span></div>';

		foreach ( $shown as $row ) {
			self::render_row( $parts, $row );
		}

		if ( array() === $shown ) {
			Ui::empty_state(
				TranslationParts::FILTER_DECISION === $filter ? __( 'No part needs a decision.', 'sitechorus' ) : __( 'No parts here.', 'sitechorus' ),
				TranslationParts::FILTER_DECISION === $filter ? __( 'When the original changes a part you edited by hand, it shows up here.', 'sitechorus' ) : __( 'Parts with this state show up here.', 'sitechorus' ),
				Screens::url( Screens::COMPARE, $parts->args() + ( '' === Ui::query_arg( 'from' ) ? array() : array( 'from' => Ui::query_arg( 'from' ) ) ) ),
				__( 'Show all parts', 'sitechorus' )
			);
		}

		echo '</div>';

		if ( $paged ) {
			self::render_pages( $parts, $filter, $start, $total );
		}

		echo '</section>';

		// Shown by the compare script while more than one part is being edited.
		echo '<div class="sc-sticky-bar" role="region" aria-label="' . esc_attr__( 'Parts being edited', 'sitechorus' ) . '" data-sitechorus-edit-bar hidden><strong data-sitechorus-edit-count></strong><span class="sc-grow"></span>';
		echo '<button type="button" class="button" data-sitechorus-cancel-all>' . esc_html__( 'Cancel all', 'sitechorus' ) . '</button>';
		echo '<button type="button" class="button" data-sitechorus-save-all>' . esc_html__( 'Save all', 'sitechorus' ) . '</button></div>';

		$id = $parts->source->ID;
		$ed = $parts->edition->id;
		Ui::page_end(
			array(
				'wp sitechorus sync ' . $id . ' --edition=' . $ed,
				'wp sitechorus segments get ' . $id . ' --edition=' . $ed . ' --only=changed',
				'wp sitechorus conflicts resolve ' . $id . ' --edition=' . $ed . ' --part=<part> --keep',
			),
			array(
				'GET /wp-json/sitechorus/v1/content/post/' . $id . '/segments?edition=' . $ed,
				'PUT /wp-json/sitechorus/v1/content/post/' . $id . '/translations/' . $ed . '/segments {"batch_id":"…","segments":[{"key":"…","hash":"…","text":"…"}],"edited_by_hand":true}',
				'POST /wp-json/sitechorus/v1/content/post/' . $id . '/conflicts {"edition":"' . $ed . '","key":"…","resolution":"keep"}',
			)
		);
	}

	/**
	 * The header's options: back link, title in its language, the status
	 * chip and the actions of the state (`ux.md` 5.5).
	 *
	 * @param TranslationParts $parts The translation.
	 * @return array<string,mixed>
	 */
	private static function header( TranslationParts $parts ): array {
		$editor  = (string) get_edit_post_link( $parts->translation->ID, 'raw' );
		$options = array(
			'back'           => 'editor' === Ui::query_arg( 'from' ) && '' !== $editor ? $editor : Screens::url( Screens::TRANSLATIONS, array( 'edition' => $parts->edition->id ) ),
			'back_label'     => 'editor' === Ui::query_arg( 'from' ) && '' !== $editor ? __( 'Back to the editor', 'sitechorus' ) : __( 'Translations', 'sitechorus' ),
			'chip'           => $parts->chip(),
			'title_language' => $parts->edition,
		);
		$open    = '' === $editor ? array() : array(
			array(
				'url'   => $editor,
				'label' => __( 'Open in editor', 'sitechorus' ),
			),
		);
		$status  = $parts->state->status;

		if ( $parts->decisions() > 0 ) {
			return $options + array( 'actions' => $open );
		}

		if ( $parts->unchecked() ) {
			return $options + array(
				'actions'       => $open,
				'action'        => PartForms::url( Screens::COMPARE, $parts, array( 'view' => 'mark' ) ),
				'action_label'  => __( 'Mark as up to date', 'sitechorus' ),
				'action_dialog' => true,
			);
		}

		if ( SyncState::STATUS_DRAFT === $status ) {
			return $options + array(
				'actions'       => $open,
				'action'        => PartForms::url( Screens::COMPARE, $parts, array( 'view' => 'publish' ) ),
				'action_label'  => __( 'Publish', 'sitechorus' ),
				'action_dialog' => true,
			);
		}

		// While an update waits, What changed applies it; no second update is offered.
		if ( $parts->state->needs_update && $parts->update_work() > 0 && null === $parts->pending ) {
			$first = $parts->filtered( TranslationParts::FILTER_CHANGED )[0] ?? null;
			$hand  = null === $first ? '' : PartForms::url( Screens::COMPARE, $parts ) . '#' . PartForms::anchor( $first['key'] );
			$mark  = array(
				'url'    => PartForms::url( Screens::COMPARE, $parts, array( 'view' => 'mark' ) ),
				'label'  => __( 'Mark as up to date', 'sitechorus' ),
				'dialog' => true,
			);

			if ( $parts->adapted() ) {
				return $options + PartForms::by_hand_actions( $hand, $editor, $mark );
			}

			return $options + array(
				'actions' => array_merge(
					'' === $hand ? array() : array(
						array(
							'url'   => $hand,
							'label' => __( 'Edit by hand', 'sitechorus' ),
						),
					),
					array( $mark )
				),
			) + PartForms::update_action( Screens::COMPARE, $parts, 'compare' );
		}//end if

		$view = 'publish' === $parts->translation->post_status ? get_permalink( $parts->translation ) : false;

		return $options + array(
			'actions' => array_merge(
				$open,
				false === $view ? array() : array(
					array(
						'url'     => $view,
						'label'   => __( 'View page', 'sitechorus' ),
						'new_tab' => true,
					),
				)
			),
		);
	}

	/**
	 * The line under the header.
	 *
	 * @param TranslationParts $parts The translation.
	 * @return string
	 */
	private static function intro( TranslationParts $parts ): string {
		$line      = $parts->provenance();
		$decisions = $parts->decisions();
		$left      = $parts->left_to_you();

		if ( $parts->unchecked() ) {
			return $line . ' ' . __( 'SiteChorus does not know which version this translation was made from. Compare both versions, then mark it as up to date. SiteChorus starts tracking changes from now.', 'sitechorus' );
		}

		if ( $decisions > 0 ) {
			/* translators: %s: Number of parts. */
			return trim( $line . ' ' . sprintf( _n( '%s part needs your decision below.', '%s parts need your decision below.', $decisions, 'sitechorus' ), number_format_i18n( $decisions ) ) . ' ' . $left );
		}

		if ( $parts->settled() && SyncState::STATUS_UP_TO_DATE === $parts->state->status ) {
			/* translators: %s: Language name. */
			return $line . ' ' . sprintf( __( '%s is up to date.', 'sitechorus' ), $parts->edition->name );
		}

		if ( $parts->only_markup() ) {
			return $line . ' ' . __( 'No text changed. "What changed" lists what did, such as code, an image or the layout.', 'sitechorus' );
		}

		return trim( $line . ' ' . $left );
	}

	/**
	 * Language tabs, when the site has more than two languages: the
	 * original's other versions, each with its status. A missing one opens
	 * the Translate dialog.
	 *
	 * @param TranslationParts $parts The translation.
	 */
	private static function render_tabs( TranslationParts $parts ): void {
		$registry = new EditionRegistry();
		$hidden   = ( new Policy() )->can_see_hidden_editions( Actor::current() );
		$members  = is_object( $parts->item['translations'] ?? null ) || is_array( $parts->item['translations'] ?? null ) ? (array) $parts->item['translations'] : array();
		$tabs     = array_values(
			array_filter(
				$registry->all(),
				static fn ( Edition $edition ): bool => $edition->id !== $parts->source_edition?->id && ( $hidden || $edition->is_live() || $edition->id === $parts->edition->id )
			)
		);

		if ( count( $registry->all() ) < 3 || count( $tabs ) < 2 ) {
			return;
		}

		echo '<nav class="sc-lang-tabs" aria-label="' . esc_attr__( 'Language', 'sitechorus' ) . '">';

		foreach ( $tabs as $edition ) {
			$entry  = (array) ( $members[ $edition->id ] ?? array() );
			$status = (string) ( $entry['status'] ?? 'missing' );
			$chip   = (int) ( $entry['conflicts'] ?? 0 ) > 0 ? 'decision' : $status;
			$chip   = TranslationState::STATUS_LEFT_UNTRANSLATED === $chip && LeftUntranslated::BY_MARKET === ( $entry['left_untranslated_by'] ?? null ) ? TranslationsScreen::CHIP_NOT_IN_MARKET : $chip;
			$tone   = TranslationsScreen::chip_tone( $chip );
			$label  = TranslationState::STATUS_LEFT_UNTRANSLATED === $chip && null !== $parts->source_edition ? Labels::left_in( $parts->source_edition->name ) : TranslationsScreen::chip_label( $chip );

			// No translation there, also when it is left untranslated on purpose or not in the market: the tab translates it.
			if ( in_array( $chip, array( 'missing', TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationsScreen::CHIP_NOT_IN_MARKET ), true ) ) {
				$request = TranslateRequest::objects( array( ObjectRef::post( $parts->source->ID ) ), array( $edition->id ), 'compare' );
				echo '<a href="' . esc_url( $request->url() ) . '" data-sitechorus-translate="' . esc_attr( (string) wp_json_encode( $request->dialog_data( TranslationParts::title_of( $parts->source ) ) ) ) . '" aria-haspopup="dialog">';
			} else {
				$args = array(
					'kind'    => ObjectRef::POST,
					'id'      => (string) $parts->source->ID,
					'edition' => $edition->id,
				);
				echo '<a href="' . esc_url( Screens::url( Screens::COMPARE, $args ) ) . '"' . ( $edition->id === $parts->edition->id ? ' aria-current="page"' : '' ) . '>';
			}

			echo esc_html( $edition->name ) . ' ';

			if ( GroupMeta::ROLE_ADAPTATION === ( $entry['role'] ?? null ) ) {
				echo '<span class="sc-muted sc-small">' . esc_html( Labels::role( GroupMeta::ROLE_ADAPTATION ) ) . '</span> ';
			}

			Ui::chip( $tone, $label );
			echo '</a>';
		}//end foreach

		echo '</nav>';
	}

	/**
	 * "Next 200 parts" and "Previous 200 parts" for long posts.
	 *
	 * @param TranslationParts $parts  The translation.
	 * @param string           $filter Filter.
	 * @param int              $start  First row shown.
	 * @param int              $total  Rows of the filter.
	 */
	private static function render_pages( TranslationParts $parts, string $filter, int $start, int $total ): void {
		$base = $parts->args() + ( TranslationParts::FILTER_ALL === $filter ? array() : array( 'filter' => $filter ) ) + ( '' === Ui::query_arg( 'from' ) ? array() : array( 'from' => Ui::query_arg( 'from' ) ) );
		$size = TranslationParts::PAGE_SIZE;

		echo '<div class="sc-actions-bar">';
		/* translators: 1: First part shown, 2: Last part shown, 3: Number of parts. */
		echo '<span class="sc-muted">' . esc_html( sprintf( __( 'Parts %1$s to %2$s of %3$s.', 'sitechorus' ), number_format_i18n( $start + 1 ), number_format_i18n( min( $total, $start + $size ) ), number_format_i18n( $total ) ) ) . '</span><span class="sc-grow"></span>';

		if ( $start > 0 ) {
			/* translators: %s: Number of parts. */
			Ui::link( Screens::url( Screens::COMPARE, $base + array( 'start' => (string) max( 0, $start - $size ) ) ), sprintf( __( 'Previous %s parts', 'sitechorus' ), number_format_i18n( $size ) ) );
		}

		if ( $start + $size < $total ) {
			$next = min( $size, $total - $start - $size );
			/* translators: %s: Number of parts. */
			Ui::link( Screens::url( Screens::COMPARE, $base + array( 'start' => (string) ( $start + $size ) ) ), sprintf( _n( 'Next %s part', 'Next %s parts', $next, 'sitechorus' ), number_format_i18n( $next ) ) );
		}

		echo '</div>';
	}

	/**
	 * One part as a row: the marker, the original and the translation, or
	 * the decision. A part of an adapted version that its person wrote has
	 * the same choices, marked as changed, as nothing waits for them.
	 *
	 * @param TranslationParts $parts The translation.
	 * @param array            $row   Row.
	 * @phpstan-param Row $row
	 */
	public static function render_row( TranslationParts $parts, array $row ): void {
		$changed = TranslationParts::is_changed( $row );
		$class   = 'sc-part' . ( $changed ? ' sc-part--changed' : '' ) . ( $row['waits'] ? ' sc-part--decision' : '' );

		echo '<div class="' . esc_attr( $class ) . '" id="' . esc_attr( PartForms::anchor( $row['key'] ) ) . '" tabindex="-1" data-sitechorus-part="' . esc_attr( $row['key'] ) . '"' . ( $changed || $row['waits'] ? ' data-sitechorus-attention' : '' ) . ' data-sitechorus-markers="' . esc_attr( $row['markers'] ) . '">';
		echo '<span class="sc-marker" aria-hidden="true"></span>';

		if ( null !== $row['decision'] ) {
			self::render_decision( $parts, $row );
		} else {
			self::render_original( $parts, $row );
			self::render_translation( $parts, $row );
		}

		echo '</div>';
	}

	/**
	 * The original's cell.
	 *
	 * @param TranslationParts $parts The translation.
	 * @param array            $row   Row.
	 * @phpstan-param Row $row
	 */
	private static function render_original( TranslationParts $parts, array $row ): void {
		// A part the last run could not translate is not new in the original.
		$added = PartState::ADDED === $row['state'] && ! $row['failed'];
		$note  = match ( true ) {
			PartState::CHANGED === $row['state'] => __( 'changed', 'sitechorus' ),
			$added                               => __( 'new', 'sitechorus' ),
			PartState::REMOVED === $row['state'] => __( 'removed', 'sitechorus' ),
			$row['moved']                        => __( 'moved', 'sitechorus' ),
			default                              => '',
		};

		echo '<div class="sc-orig"';
		PartRenderer::lang( $parts->source_edition );
		echo '>';
		PartRenderer::kind( $row['kind'], $row['field'], $note );

		if ( PartState::REMOVED === $row['state'] ) {
			echo '<div class="sc-missing">' . esc_html__( 'Removed from the original.', 'sitechorus' ) . '</div>';
			echo '<div class="sc-text sc-muted"><del><span class="screen-reader-text">' . esc_html__( 'removed:', 'sitechorus' ) . ' </span>';
			PartRenderer::text( (string) $row['before'] );
			echo '</del></div></div>';
			return;
		}

		echo '<div class="' . esc_attr( PartRenderer::text_class( $row['kind'] ) ) . '">';

		if ( PartState::CHANGED === $row['state'] && null !== $row['before'] ) {
			PartRenderer::diff( $row['before'], (string) $row['after'] );
		} elseif ( $added ) {
			PartRenderer::added( (string) $row['after'] );
		} else {
			PartRenderer::text( (string) $row['after'] );
		}

		echo '</div>';

		if ( $row['moved'] ) {
			echo '<p class="sc-help">' . esc_html__( 'Moved, translation kept.', 'sitechorus' ) . '</p>';
		}

		if ( PartState::CHANGED === $row['state'] && null !== $row['before'] ) {
			// Opening it shows the old text in place of the marked one (CSS), without JavaScript.
			echo '<details class="sc-was"><summary><span class="sc-was-closed">' . esc_html__( 'Show the version the translation was made from', 'sitechorus' ) . '</span><span class="sc-was-open">' . esc_html__( 'Show the changes', 'sitechorus' ) . '</span></summary>';
			echo '<div class="' . esc_attr( PartRenderer::text_class( $row['kind'] ) ) . '">';
			PartRenderer::text( $row['before'] );
			echo '</div></details>';
		}

		echo '</div>';
	}

	/**
	 * The translation's cell, with its editor.
	 *
	 * @param TranslationParts $parts The translation.
	 * @param array            $row   Row.
	 * @phpstan-param Row $row
	 */
	private static function render_translation( TranslationParts $parts, array $row ): void {
		$note = PartState::LOCK_EDITED === $row['lock'] ? __( 'edited by hand', 'sitechorus' ) : '';

		echo '<div class="sc-trans"';
		PartRenderer::lang( $parts->edition );
		echo '>';
		PartRenderer::kind( $row['kind'], $row['field'], $note );

		if ( Segment::KIND_SLUG === $row['kind'] ) {
			echo '<div class="sc-text sc-mono">' . esc_html( (string) $row['translation'] ) . '</div>';

			if ( '' !== $row['address'] ) {
				// An address reads left to right, wherever it sits.
				echo '<p class="sc-help"><span dir="ltr">' . esc_html( $row['address'] ) . '</span></p>';
			} elseif ( 'publish' !== $parts->translation->post_status ) {
				echo '<p class="sc-help"';
				PartRenderer::ui_lang();
				echo '>' . esc_html__( 'Not published yet', 'sitechorus' ) . '</p>';
			}

			echo '</div>';
			return;
		}

		if ( PartState::REMOVED === $row['state'] ) {
			echo '<div class="sc-text sc-muted">';
			PartRenderer::text( (string) $row['translation'] );
			echo '</div><p class="sc-help"';
			PartRenderer::ui_lang();
			echo '>' . esc_html( $parts->adapted() ? __( 'Remove it in the editor if it should go here too.', 'sitechorus' ) : __( 'Removed on update.', 'sitechorus' ) ) . '</p></div>';
			return;
		}

		if ( $row['failed'] ) {
			self::render_failed_part( $parts, $row );
			echo '</div>';
			return;
		}

		if ( null === $row['translation'] ) {
			echo '<div class="sc-missing" data-sitechorus-text';
			PartRenderer::ui_lang();
			echo '>' . esc_html(
				PartState::LOCK_REMOVED === $row['lock']
					? __( 'You removed this part by hand.', 'sitechorus' )
					/* translators: %s: Language name. */
					: sprintf( __( 'Not in %s yet.', 'sitechorus' ), $parts->edition->name )
			) . '</div>';
			self::render_editor( $parts, $row, __( 'Write it', 'sitechorus' ), PartForms::SAVE );
			echo '</div>';
			return;
		}

		echo '<div class="' . esc_attr( PartRenderer::text_class( $row['kind'] ) ) . '" data-sitechorus-text>';
		PartRenderer::text( $row['translation'] );
		echo '</div>';
		self::render_editor( $parts, $row, __( 'Edit', 'sitechorus' ), PartForms::SAVE );
		echo '</div>';
	}

	/**
	 * A part the last run could not translate (`ux.md` 5.5): what the
	 * translation holds now, the sentence, "Retry" (a run of the failed
	 * items with the same source and options) and the editor.
	 *
	 * @param TranslationParts $parts The translation.
	 * @param array            $row   Row.
	 * @phpstan-param Row $row
	 */
	private static function render_failed_part( TranslationParts $parts, array $row ): void {
		if ( null !== $row['translation'] ) {
			echo '<div class="' . esc_attr( PartRenderer::text_class( $row['kind'] ) ) . '" data-sitechorus-text>';
			PartRenderer::text( $row['translation'] );
			echo '</div>';
		}

		echo '<div class="sc-callout sc-callout--bad sc-row"';
		PartRenderer::ui_lang();
		echo '><span>' . esc_html__( 'This part could not be translated.', 'sitechorus' ) . '</span>';

		if ( '' !== $parts->failed_run && current_user_can( Capabilities::TRANSLATE ) ) {
			TranslateButton::render( __( 'Retry', 'sitechorus' ), TranslateRequest::failed_of( $parts->failed_run, 'compare' ), 'secondary', TranslationParts::title_of( $parts->source ), Labels::part_name( $row['kind'], $row['field'], $row['number'] ) );
		}

		echo '</div>';
		self::render_editor( $parts, $row, null === $row['translation'] ? __( 'Write it', 'sitechorus' ) : __( 'Edit', 'sitechorus' ), PartForms::SAVE );
	}

	/**
	 * A row that needs a decision (`ux.md` 5.7): the original now, the
	 * person's text, and the choices. In an adapted version the part only
	 * says that it changed.
	 *
	 * @param TranslationParts $parts The translation.
	 * @param array            $row   Row.
	 * @phpstan-param Row $row
	 */
	private static function render_decision( TranslationParts $parts, array $row ): void {
		$removed = PartState::DECISION_REMOVED_IN_ORIGINAL === $row['decision'];
		$url     = PartForms::url( Screens::COMPARE, $parts );
		$subject = Labels::part_name( $row['kind'], $row['field'], $row['number'] );

		echo '<div class="sc-decision">';

		if ( $row['waits'] ) {
			echo '<h3>' . esc_html__( 'Needs a decision', 'sitechorus' ) . ' ';
			PartRenderer::kind( $row['kind'], $row['field'] );
			echo '</h3>';
		} else {
			PartRenderer::kind( $row['kind'], $row['field'], $removed ? __( 'removed', 'sitechorus' ) : __( 'changed', 'sitechorus' ) );
		}

		echo '<p>' . esc_html( self::decision_sentence( $parts, $row ) ) . '</p>';

		// Runs keep no new translation of a part edited by hand, so two texts stand side by side.
		echo '<div class="sc-decision-grid sc-decision-grid--two"><div';
		PartRenderer::lang( $parts->source_edition );
		echo '><span class="sc-kind"';
		PartRenderer::ui_lang();
		echo '>' . esc_html__( 'Original now', 'sitechorus' ) . '</span><div class="sc-text">';

		if ( $removed ) {
			echo '<span class="sc-muted">' . esc_html__( 'Removed from the original.', 'sitechorus' ) . '</span> <del><span class="screen-reader-text">' . esc_html__( 'removed:', 'sitechorus' ) . ' </span>';
			PartRenderer::text( (string) $row['before'] );
			echo '</del>';
		} elseif ( null !== $row['before'] ) {
			PartRenderer::diff( $row['before'], (string) $row['after'] );
		} else {
			PartRenderer::added( (string) $row['after'] );
		}

		echo '</div>';
		PartRenderer::links( $row['links'][0] );
		echo '</div><div class="sc-mine"';
		PartRenderer::lang( $parts->edition );
		echo '><span class="sc-kind"';
		PartRenderer::ui_lang();
		echo '>' . esc_html__( 'Your text', 'sitechorus' ) . '</span><div class="sc-text" data-sitechorus-text>';

		if ( null === $row['translation'] ) {
			echo '<span class="sc-muted"';
			PartRenderer::ui_lang();
			echo '>' . esc_html__( 'You removed this part by hand.', 'sitechorus' ) . '</span>';
		} else {
			PartRenderer::text( $row['translation'] );
		}

		echo '</div>';
		PartRenderer::links( $row['links'][1] );
		echo '</div></div><div class="sc-row">';

		PartForms::form_start( $url, PartForms::KEEP, array( 'key' => $row['key'] ), 'sc-inline-form', array( 'data-sitechorus-resolve' => 'keep' ) );
		echo '<button type="submit" class="button">' . esc_html__( 'Keep mine', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html( $subject ) . '</span></button></form>';

		if ( $removed ) {
			PartForms::form_start( $url, PartForms::REMOVE, array( 'key' => $row['key'] ), 'sc-inline-form', array( 'data-sitechorus-resolve' => 'remove' ) );
			echo '<button type="submit" class="button">' . esc_html__( 'Remove it', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html( $subject ) . '</span></button></form>';
		} else {
			// No run keeps a new translation of a part edited by hand, so the new translation is made now, as a one-part run.
			TranslateButton::render( __( 'Translate this part', 'sitechorus' ), PartForms::take_request( $parts, $row['key'], 'compare' ), 'secondary', TranslationParts::title_of( $parts->source ), $subject );
		}

		echo '</div>';

		if ( ! $removed ) {
			self::render_editor( $parts, $row, __( 'Edit', 'sitechorus' ), PartForms::TEXT );
		}

		echo '</div>';
	}

	/**
	 * Why a part needs a decision, in one or two sentences.
	 *
	 * @param TranslationParts $parts The translation.
	 * @param array            $row   Row.
	 * @phpstan-param Row $row
	 * @return string
	 */
	private static function decision_sentence( TranslationParts $parts, array $row ): string {
		if ( PartState::DECISION_REMOVED_IN_ORIGINAL === $row['decision'] ) {
			return __( 'This part is no longer in the original. Keep it as your own text, or remove it.', 'sitechorus' );
		}

		$edited  = '' === $row['locked_at'] ? '' : TranslationParts::day( $row['locked_at'] );
		$changed = TranslationParts::day( $parts->source->post_modified_gmt );

		if ( PartState::DECISION_REMOVED_BY_HAND === $row['decision'] ) {
			return '' === $edited
				/* translators: %s: Date. */
				? sprintf( __( 'You removed this part. The original changed on %s, so SiteChorus left it out and did not put it back.', 'sitechorus' ), $changed )
				/* translators: 1: Date, 2: Date. */
				: sprintf( __( 'You removed this part on %1$s. The original changed on %2$s, so SiteChorus left it out and did not put it back.', 'sitechorus' ), $edited, $changed );
		}

		$sentence = '' === $edited
			/* translators: %s: Date. */
			? sprintf( __( 'You edited this part. The original changed on %s, so SiteChorus kept your text and did not update it.', 'sitechorus' ), $changed )
			/* translators: 1: Date, 2: Date. */
			: sprintf( __( 'You edited this part on %1$s. The original changed on %2$s, so SiteChorus kept your text and did not update it.', 'sitechorus' ), $edited, $changed );

		return array() === $row['links'][0] ? $sentence : $sentence . ' ' . __( 'Its words are the same, but a link leads to another address.', 'sitechorus' );
	}

	/**
	 * A part's editor: a disclosure with the form that saves the part by
	 * hand (or, in a decision, as the person's own text). The compare
	 * script turns it into an editor in place and adds the keyboard help
	 * ("Ctrl+Enter saves, Escape cancels."), which is true only with it.
	 * Its "Edit" is a button; beside a translation on a wide screen it
	 * looks like a link (CSS). A refusal that repeats the markers
	 * sentence takes its place in the help.
	 *
	 * @param TranslationParts $parts   The translation.
	 * @param array            $row     Row.
	 * @phpstan-param Row $row
	 * @param string           $summary "Edit" or "Write it".
	 * @param string           $action  `save` or `text`.
	 */
	private static function render_editor( TranslationParts $parts, array $row, string $summary, string $action ): void {
		$id    = 'sitechorus-text-' . PartForms::anchor( $row['key'] );
		$part  = Labels::part_name( $row['kind'], $row['field'], $row['number'] );
		$error = PartForms::row_error( $row );
		$value = PartForms::submitted_text( $row ) ?? (string) $row['translation'];
		$help  = trim( $row['markers'] );
		$said  = '' !== $help && $error === $help;
		$lines = max( 3, min( 16, (int) ceil( mb_strlen( $value ) / 70 ) + substr_count( $value, "\n" ) ) );
		/* translators: 1: Language name, 2: The part, such as "paragraph 7". */
		$label  = sprintf( __( '%1$s text of %2$s', 'sitechorus' ), $parts->edition->name, $part );
		$fields = array( 'key' => $row['key'] );

		if ( PartForms::SAVE === $action ) {
			$fields += array(
				'hash'        => (string) $row['hash'],
				'target_hash' => (string) $row['target_hash'],
			);
		}

		// The editor's words are the admin's; its textarea takes the language's.
		echo '<details class="sc-edit" data-sitechorus-editor' . ( '' === $error ? '' : ' open' );
		PartRenderer::ui_lang();
		echo '>';
		/* translators: 1: Language name, 2: The part, such as "paragraph 7". */
		echo '<summary class="button">' . esc_html( $summary ) . '<span class="screen-reader-text"> ' . esc_html( sprintf( __( '%1$s %2$s', 'sitechorus' ), $parts->edition->name, $part ) ) . '</span></summary>';
		PartForms::form_start( PartForms::url( Screens::COMPARE, $parts ), $action, $fields, 'sc-edit-form', array( 'data-sitechorus-save' => $action ) );
		echo '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<textarea id="' . esc_attr( $id ) . '" name="text" rows="' . esc_attr( (string) $lines ) . '"';
		PartRenderer::lang( $parts->edition );
		echo ' aria-describedby="' . esc_attr( $id . '-help' . ( '' === $error ? '' : ' ' . $id . '-error' ) ) . '"' . ( '' === $error ? '' : ' aria-invalid="true"' ) . '>' . esc_textarea( $value ) . '</textarea>';
		echo '<p class="sc-error" id="' . esc_attr( $id . '-error' ) . '" data-sitechorus-error' . ( '' === $error ? ' hidden' : '' ) . '>' . esc_html( $error ) . '</p>';
		echo '<p class="sc-help" id="' . esc_attr( $id . '-help' ) . '" data-sitechorus-help' . ( '' === $help ? ' hidden' : '' ) . '>';

		// A refusal that says the same takes the help's place, so the sentence shows once.
		if ( '' !== $help ) {
			echo '<span data-sitechorus-markers-help' . ( $said ? ' hidden' : '' ) . '>' . esc_html( $help ) . '</span>';
		}

		echo '</p>';
		echo '<div class="sc-cell-actions"><button type="submit" class="button">' . esc_html__( 'Save', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html( $label ) . '</span></button>';
		echo '<button type="button" class="button" data-sitechorus-cancel hidden>' . esc_html__( 'Cancel', 'sitechorus' ) . '</button></div>';
		echo '</form></details>';
	}
}
