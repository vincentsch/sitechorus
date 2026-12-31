<?php
/**
 * What changed.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Security\Capabilities;
use SiteChorus\Sync\MarkupChanges;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\SyncReport;
use SiteChorus\Sync\SyncState;

/**
 * What changed (`sitechorus-changes&kind=post&id=…&edition=…`, `ux.md`
 * 5.6): before deciding anything, exactly what changed in the original
 * since the translation was made. One card per changed part, also for a text
 * written anew, with Before, Now and the translation now; moved parts behind a disclosure; the
 * summary with the words to translate. "Update N parts" opens the
 * Translate dialog for this item, "Edit by hand" side by side filtered to
 * Changed. The chip, the intro and "Update N parts" count the same parts:
 * changed, new and removed parts without a decision; moves never count. An
 * update waiting under "Save updates as drafts" is applied or discarded
 * here, and each of its parts shows a fourth block, the translation after
 * the update with its changes against the translation now marked. A Not checked yet translation leads to side by side and offers
 * "Mark as up to date", never an update: a source would overwrite text a
 * person may have written. An adapted version has no update either, because
 * runs leave it to the person: "Edit by hand" is its primary action, and
 * the sentences say what the person does instead.
 *
 * @phpstan-import-type Row from TranslationParts
 */
final class ChangesScreen {

	/**
	 * Screen load: a form, or a translation that is missing.
	 */
	public static function on_load(): void {
		$GLOBALS['title'] = __( 'What changed', 'sitechorus' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Hidden screens have no menu entry to take the title from.

		$redirect = PartForms::handle( Screens::CHANGES ) ?? CompareScreen::missing_redirect();

		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Render the screen or its confirm.
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			wp_die( esc_html__( 'You do not have permission to see the translations of this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$parts = CompareScreen::load( __( 'What changed', 'sitechorus' ) );

		if ( null === $parts ) {
			return;
		}

		match ( Ui::query_arg( 'view' ) ) {
			'mark'  => PartForms::render_mark( Screens::CHANGES, $parts ),
			'carry' => PartForms::render_carry( Screens::CHANGES, $parts ),
			default => self::render_changes( $parts ),
		};
	}

	/**
	 * The screen.
	 *
	 * @param TranslationParts $parts The translation.
	 */
	private static function render_changes( TranslationParts $parts ): void {
		$name    = $parts->edition->name;
		$compare = static fn ( array $more = array() ): string => Screens::url( Screens::COMPARE, $parts->args() + $more + ( '' === Ui::query_arg( 'from' ) ? array() : array( 'from' => Ui::query_arg( 'from' ) ) ) );
		$mark    = PartForms::url( Screens::CHANGES, $parts, array( 'view' => 'mark' ) );
		$editor  = (string) get_edit_post_link( $parts->translation->ID, 'raw' );
		$cards   = $parts->cards();
		$moved   = array_values( array_filter( $parts->rows, static fn ( array $row ): bool => $row['moved'] ) );
		$markup  = $parts->markup();
		$nothing = ! $parts->unchecked() && array() === $cards && array() === $moved && array() === $markup;
		/* translators: %s: Title of the original. */
		$title   = sprintf( __( 'What changed in "%s"', 'sitechorus' ), TranslationParts::title_of( $parts->source ) );
		$options = array(
			'back'       => 'editor' === Ui::query_arg( 'from' ) && '' !== $editor ? $editor : Screens::url( Screens::TRANSLATIONS, array( 'edition' => $parts->edition->id ) ),
			'back_label' => 'editor' === Ui::query_arg( 'from' ) && '' !== $editor ? __( 'Back to the editor', 'sitechorus' ) : __( 'Translations', 'sitechorus' ),
			'chip'       => $parts->chip(),
		);

		if ( $parts->unchecked() ) {
			// Compare first, then mark: the primary leads to the comparison the screen asks for.
			$options += array(
				'actions'      => array(
					array(
						'url'    => $mark,
						'label'  => __( 'Mark as up to date', 'sitechorus' ),
						'dialog' => true,
					),
				),
				'action'       => $compare(),
				'action_label' => __( 'Open side by side', 'sitechorus' ),
			);
		} elseif ( $parts->state->needs_update && $parts->update_work() > 0 && null === $parts->pending && $parts->adapted() ) {
			$options += PartForms::by_hand_actions(
				array() === $parts->filtered( TranslationParts::FILTER_CHANGED ) ? '' : $compare( array( 'filter' => TranslationParts::FILTER_CHANGED ) ),
				$editor,
				array(
					'url'    => $mark,
					'label'  => __( 'Mark as up to date', 'sitechorus' ),
					'dialog' => true,
				)
			);
		} elseif ( $parts->state->needs_update && $parts->update_work() > 0 && null === $parts->pending ) {
			// What changed outside the texts is no part to edit side by side.
			$hand     = $parts->only_markup() ? $editor : $compare( array( 'filter' => TranslationParts::FILTER_CHANGED ) );
			$options += array(
				'actions' => '' === $hand ? array() : array(
					array(
						'url'   => $hand,
						'label' => $parts->only_markup() ? __( 'Open in editor', 'sitechorus' ) : __( 'Edit by hand', 'sitechorus' ),
					),
				),
			) + PartForms::update_action( Screens::CHANGES, $parts, 'changes' );
		} elseif ( $parts->decisions() > 0 ) {
			$options += array(
				'action'       => $compare( array( 'filter' => TranslationParts::FILTER_DECISION ) ),
				'action_label' => __( 'Open side by side', 'sitechorus' ),
			);
		} elseif ( $nothing ) {
			// Back to the translation itself.
			$options += array(
				'action'       => $compare(),
				'action_label' => __( 'Open side by side', 'sitechorus' ),
			);
		}//end if

		Ui::page_start( $title, $options );
		self::render_intro( $parts, $mark );
		Ui::result_notice( PartForms::notices( $parts ) );

		if ( null !== PartForms::error() ) {
			PartForms::error_notice( PartForms::error() );
		}

		if ( null !== $parts->pending ) {
			self::render_pending( $parts );
		}

		if ( $parts->unchecked() ) {
			echo '<section class="sc-card">';
			Ui::empty_state(
				__( 'Not checked yet', 'sitechorus' ),
				__( 'SiteChorus does not know which version this translation was made from. Compare both versions side by side, then mark it as up to date.', 'sitechorus' )
			);
			echo '</section>';
		} elseif ( $nothing ) {
			echo '<section class="sc-card">';
			Ui::empty_state(
				__( 'Nothing changed', 'sitechorus' ),
				SyncState::STATUS_UP_TO_DATE === $parts->state->status
					/* translators: %s: Language name. */
					? sprintf( __( 'Nothing changed since the translation was made. %s is up to date.', 'sitechorus' ), $name )
					: __( 'Nothing changed since the translation was made.', 'sitechorus' )
			);
			echo '</section>';
		} elseif ( $parts->only_markup() ) {
			echo '<section class="sc-card" aria-labelledby="sitechorus-changes-title"><div class="sc-section"><h2 id="sitechorus-changes-title">' . esc_html( self::markup_title( count( $markup ) ) ) . '</h2>';
			self::render_markup( $parts, $markup );
			echo '</div>';

			if ( array() !== $moved ) {
				echo '<div class="sc-actions-bar">';
				self::render_moved( $parts, $moved );
				echo '</div>';
			}

			echo '</section>';
		} else {
			echo '<section class="sc-card" aria-labelledby="sitechorus-changes-title"><h2 id="sitechorus-changes-title" class="screen-reader-text">' . esc_html__( 'Changed parts', 'sitechorus' ) . '</h2>';

			$prepared = self::prepared_texts( $parts );

			foreach ( $cards as $row ) {
				self::render_card( $parts, $row, $prepared );
			}

			echo '<div class="sc-actions-bar">';

			if ( array() !== $moved ) {
				self::render_moved( $parts, $moved );
			}

			if ( array() !== $markup ) {
				Ui::disclosure_start( 'markup-changes', self::markup_title( count( $markup ) ) );
				self::render_markup( $parts, $markup );
				Ui::disclosure_end();
			}

			echo '<span class="sc-grow"></span><span class="sc-muted">' . esc_html( self::summary( $parts ) ) . '</span></div></section>';
		}//end if

		$id = $parts->source->ID;
		$ed = $parts->edition->id;
		Ui::page_end(
			array_merge(
				array( 'wp sitechorus sync ' . $id . ' --edition=' . $ed ),
				$parts->adapted() ? array() : array( 'wp sitechorus sync ' . $id . ' --edition=' . $ed . ' --update --dry-run' )
			),
			array(
				'GET /wp-json/sitechorus/v1/content/post/' . $id . '/sync?edition=' . $ed,
				'POST /wp-json/sitechorus/v1/content/post/' . $id . '/mark-up-to-date {"edition":"' . $ed . '"}',
			)
		);
	}

	/**
	 * The intro: since when and how many parts of the original changed (the
	 * parts the chip and "Update N parts" count), the decisions, and the
	 * next step besides the header's: the waiting update when there is
	 * one, else marking as up to date.
	 *
	 * @param TranslationParts $parts The translation.
	 * @param string           $mark  Address of the mark confirm.
	 */
	private static function render_intro( TranslationParts $parts, string $mark ): void {
		$name = $parts->edition->name;

		// The compare script reads the whole screen again after a run starts.
		echo '<p class="sc-intro" data-sitechorus-changes>';

		if ( $parts->unchecked() ) {
			/* translators: %s: Language name. */
			echo esc_html( sprintf( __( 'The %s version was imported or linked by hand.', 'sitechorus' ), $name ) ) . '</p>';
			return;
		}

		if ( ! $parts->state->needs_update ) {
			/* translators: 1: Language name, 2: Date. */
			echo esc_html( sprintf( __( 'The %1$s version was made on %2$s.', 'sitechorus' ), $name, $parts->made_on() ) ) . '</p>';
			return;
		}

		$changed   = $parts->outstanding();
		$decisions = $parts->decisions();
		$user      = $parts->changed_by();

		if ( $parts->only_markup() ) {
			echo esc_html(
				null === $user
					/* translators: 1: Language name, 2: Date. */
					? sprintf( __( 'Since the %1$s version was made on %2$s, the original changed, but none of its texts.', 'sitechorus' ), $name, $parts->made_on() )
					/* translators: 1: Language name, 2: Date, 3: Person's name. */
					: sprintf( __( 'Since the %1$s version was made on %2$s, %3$s changed the original, but none of its texts.', 'sitechorus' ), $name, $parts->made_on(), $user->display_name )
			);
		} elseif ( $changed > 0 ) {
			// "Places", so that "changed" below means only the changed parts of the summary.
			echo esc_html(
				null === $user
					/* translators: 1: Language name, 2: Date, 3: Number of places (changed, new or removed parts). */
					? sprintf( _n( 'Since the %1$s version was made on %2$s, the original changed in %3$s place.', 'Since the %1$s version was made on %2$s, the original changed in %3$s places.', $changed, 'sitechorus' ), $name, $parts->made_on(), number_format_i18n( $changed ) )
					/* translators: 1: Language name, 2: Date, 3: Person's name, 4: Number of places (changed, new or removed parts). */
					: sprintf( _n( 'Since the %1$s version was made on %2$s, %3$s changed the original in %4$s place.', 'Since the %1$s version was made on %2$s, %3$s changed the original in %4$s places.', $changed, 'sitechorus' ), $name, $parts->made_on(), $user->display_name, number_format_i18n( $changed ) )
			);
		} elseif ( $decisions > 0 ) {
			/* translators: 1: Language name, 2: Date. */
			echo esc_html( sprintf( __( 'Since the %1$s version was made on %2$s, parts of the original changed.', 'sitechorus' ), $name, $parts->made_on() ) );
		} else {
			/* translators: 1: Language name, 2: Date. */
			echo esc_html( sprintf( __( 'Since the %1$s version was made on %2$s, parts of the original moved.', 'sitechorus' ), $name, $parts->made_on() ) );
		}//end if

		if ( $decisions > 0 ) {
			/* translators: %s: Number of parts. */
			echo ' ' . esc_html( sprintf( _n( '%s part you edited by hand needs your decision.', '%s parts you edited by hand need your decision.', $decisions, 'sitechorus' ), number_format_i18n( $decisions ) ) );
		}

		echo ' ' . esc_html(
			$parts->only_markup()
				/* translators: %s: Language name. */
				? sprintf( __( '%s does not have this yet.', 'sitechorus' ), $name )
				/* translators: %s: Language name. */
				: sprintf( __( '%s still shows the old text.', 'sitechorus' ), $name )
		);

		if ( null !== $parts->pending ) {
			// The waiting update is the next step, not marking as up to date.
			echo ' <a href="#sitechorus-pending">' . esc_html__( 'Apply the waiting update', 'sitechorus' ) . '</a> ';
			/* translators: %s: Language name. Follows the link "Apply the waiting update". */
			echo esc_html( sprintf( $parts->only_markup() ? __( 'to bring %s up to date.', 'sitechorus' ) : __( 'to show the new %s text.', 'sitechorus' ), $name ) );
		} elseif ( $parts->adapted() ) {
			// The header has "Mark as up to date".
			echo ' ' . esc_html( $parts->left_to_you() );
		} elseif ( $parts->update_work() > 0 ) {
			echo ' <a href="' . esc_url( $mark ) . '" data-sitechorus-dialog aria-haspopup="dialog">' . esc_html__( 'Mark as up to date', 'sitechorus' ) . '</a> ';
			/* translators: %s: Language name. Follows the link "Mark as up to date". */
			echo esc_html( sprintf( $parts->only_markup() ? __( 'if %s is fine as it is.', 'sitechorus' ) : __( 'if the %s text is fine as it is.', 'sitechorus' ), $name ) );
		}

		echo '</p>';
	}

	/**
	 * The waiting update: "An update of 3 parts is waiting." with "Apply
	 * update" and "Discard".
	 *
	 * @param TranslationParts $parts The translation.
	 */
	private static function render_pending( TranslationParts $parts ): void {
		$plan  = null === $parts->pending || ! is_array( $parts->pending->payload['plan'] ?? null ) ? array() : $parts->pending->payload['plan'];
		$count = is_array( $plan['translate'] ?? null ) ? count( $plan['translate'] ) : 0;
		$url   = PartForms::url( Screens::CHANGES, $parts );

		// The intro's "Apply the waiting update" leads here.
		echo '<div class="notice notice-info sitechorus-notice sc-pending" id="sitechorus-pending" tabindex="-1"><p>';
		echo esc_html(
			$count > 0
				/* translators: 1: Number of parts, 2: Language name. */
				? sprintf( _n( 'An update of %1$s part is waiting. %2$s still shows the old text.', 'An update of %1$s parts is waiting. %2$s still shows the old text.', $count, 'sitechorus' ), number_format_i18n( $count ), $parts->edition->name )
				/* translators: %s: Language name. */
				: sprintf( __( 'An update is waiting. %s does not have it yet.', 'sitechorus' ), $parts->edition->name )
		);
		// A div, not a p: forms cannot sit in a paragraph, and the row's gap keeps the buttons apart.
		echo '</p><div class="sc-row">';
		PartForms::form_start( $url, PartForms::APPLY_PENDING );
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Apply update', 'sitechorus' ) . '</button></form>';
		PartForms::form_start( $url, PartForms::DISCARD_PENDING );
		echo '<button type="submit" class="button">' . esc_html__( 'Discard', 'sitechorus' ) . '</button></form>';
		echo '</div></div>';
	}

	/**
	 * The texts a waiting update prepared, by the original's part key;
	 * empty without a waiting update.
	 *
	 * @param TranslationParts $parts The translation.
	 * @return array<string,string>
	 */
	private static function prepared_texts( TranslationParts $parts ): array {
		if ( null === $parts->pending ) {
			return array();
		}

		$texts = array();

		foreach ( SyncReport::pending_texts( $parts->pending, $parts->state ) as $text ) {
			$texts[ $text['key'] ] = $text['text'];
		}

		return $texts;
	}

	/**
	 * One changed part: Before, Now and the translation now, and under a
	 * waiting update a fourth block with the translation after the update,
	 * its changes against the translation now marked.
	 *
	 * @param TranslationParts     $parts    The translation.
	 * @param array                $row      Row.
	 * @phpstan-param Row $row
	 * @param array<string,string> $prepared Texts of a waiting update by the original's part key.
	 */
	private static function render_card( TranslationParts $parts, array $row, array $prepared = array() ): void {
		$name    = $parts->edition->name;
		$added   = PartState::ADDED === $row['state'] && null === $row['decision'];
		$removed = PartState::REMOVED === $row['state'];
		$note    = match ( true ) {
			$added   => __( 'new', 'sitechorus' ),
			$removed => __( 'removed', 'sitechorus' ),
			default  => __( 'changed', 'sitechorus' ),
		};

		$after = $prepared[ $row['source_key'] ] ?? null;

		echo '<div class="sc-change" id="' . esc_attr( PartForms::anchor( $row['key'] ) ) . '">';
		PartRenderer::kind( $row['kind'], $row['field'], $note );
		echo '<div class="sc-change-grid' . ( null === $after ? '' : ' sc-change-grid--pending' ) . '">';

		// Before.
		if ( $added || null === $row['before'] ) {
			echo '<div></div>';
		} else {
			echo '<div';
			PartRenderer::lang( $parts->source_edition );
			echo '><span class="sc-kind"';
			PartRenderer::ui_lang();
			echo '>' . esc_html__( 'Before', 'sitechorus' ) . '</span><div class="sc-text">';

			if ( $removed ) {
				echo '<del><span class="screen-reader-text">' . esc_html__( 'removed:', 'sitechorus' ) . ' </span>';
				PartRenderer::text( $row['before'] );
				echo '</del>';
			} else {
				PartRenderer::diff( $row['before'], (string) $row['after'], PartRenderer::SHOW_REMOVED );
			}

			echo '</div></div>';
		}

		// Now.
		if ( $removed ) {
			echo '<div></div>';
		} else {
			echo '<div';
			PartRenderer::lang( $parts->source_edition );
			echo '><span class="sc-kind"';
			PartRenderer::ui_lang();
			echo '>' . esc_html__( 'Now', 'sitechorus' ) . '</span><div class="sc-text">';

			if ( null === $row['before'] ) {
				PartRenderer::added( (string) $row['after'] );
			} else {
				PartRenderer::diff( $row['before'], (string) $row['after'], PartRenderer::SHOW_ADDED );
			}

			echo '</div>';
			PartRenderer::links( $row['links'][0] );
			echo '</div>';
		}

		// The translation now.
		echo '<div';
		PartRenderer::lang( $parts->edition );
		echo '><span class="sc-kind"';
		PartRenderer::ui_lang();
		/* translators: %s: Language name. */
		echo '>' . esc_html( sprintf( __( 'In %s now', 'sitechorus' ), $name ) ) . '</span>';

		if ( null === $row['translation'] ) {
			echo '<div class="sc-missing"';
			PartRenderer::ui_lang();
			echo '>' . esc_html( PartState::LOCK_REMOVED === $row['lock'] ? __( 'You removed this part by hand.', 'sitechorus' ) : __( 'Not there yet.', 'sitechorus' ) ) . '</div>';
		} else {
			echo '<div class="sc-text">';
			PartRenderer::text( $row['translation'] );
			echo '</div>';
			PartRenderer::links( $row['links'][1] );
		}

		if ( $removed && ! $row['waits'] ) {
			echo '<p class="sc-help"';
			PartRenderer::ui_lang();
			echo '>' . esc_html(
				$parts->adapted()
					/* translators: %s: Language name, such as "German (Austria)". */
					? sprintf( __( '%s keeps this part until you remove it.', 'sitechorus' ), $name )
					/* translators: %s: Language name. */
					: sprintf( __( 'This part is removed from %s on update.', 'sitechorus' ), $name )
			) . '</p>';
		} elseif ( $row['waits'] ) {
			Ui::callout(
				'warn',
				PartState::DECISION_REMOVED_IN_ORIGINAL === $row['decision']
					/* translators: %s: Language name. */
					? sprintf( __( 'You edited the %s text of this part. Side by side asks you whether to keep it or remove it.', 'sitechorus' ), $name )
					/* translators: %s: Language name. */
					: sprintf( __( 'You edited the %s text of this part. An update asks you before changing it.', 'sitechorus' ), $name ),
				Screens::url( Screens::COMPARE, $parts->args() ) . '#' . PartForms::anchor( $row['key'] ),
				__( 'Decide side by side', 'sitechorus' )
			);
		} elseif ( PartState::DECISION_CHANGED === $row['decision'] ) {
			// A part of an adapted version that its person wrote: no update changes it, so nothing is asked.
			echo '<p class="sc-help"';
			PartRenderer::ui_lang();
			/* translators: %s: Language name, such as "German (Austria)". */
			echo '>' . esc_html( sprintf( __( 'You edited the %s text of this part.', 'sitechorus' ), $name ) ) . '</p>';
		}//end if

		echo '</div>';

		// The waiting update: what the translation reads once it is applied.
		if ( null !== $after ) {
			echo '<div data-sitechorus-pending-text';
			PartRenderer::lang( $parts->edition );
			echo '><span class="sc-kind"';
			PartRenderer::ui_lang();
			/* translators: %s: Language name. */
			echo '>' . esc_html( sprintf( __( 'In %s after the update', 'sitechorus' ), $name ) ) . '</span><div class="sc-text">';

			if ( null === $row['translation'] ) {
				PartRenderer::added( $after );
			} else {
				PartRenderer::diff( $row['translation'], $after, PartRenderer::SHOW_ADDED );
			}

			echo '</div></div>';
		}

		echo '</div></div>';
	}

	/**
	 * "5 parts moved. Their translations are kept." with the moved parts.
	 *
	 * @param TranslationParts $parts The translation.
	 * @param array            $moved Moved rows.
	 * @phpstan-param list<Row> $moved
	 */
	private static function render_moved( TranslationParts $parts, array $moved ): void {
		$count = count( $moved );

		/* translators: %s: Number of parts. */
		Ui::disclosure_start( 'moved-parts', sprintf( _n( '%s part moved. Its translation is kept.', '%s parts moved. Their translations are kept.', $count, 'sitechorus' ), number_format_i18n( $count ) ) );
		echo '<ul class="sc-muted"';
		PartRenderer::lang( $parts->source_edition );
		echo '>';

		foreach ( $moved as $row ) {
			echo '<li>';
			PartRenderer::kind( $row['kind'], $row['field'] );
			echo ' ';
			PartRenderer::text( (string) $row['after'] );
			echo '</li>';
		}

		echo '</ul><p class="sc-muted">' . esc_html__( 'Moving a part never changes its translation.', 'sitechorus' ) . '</p>';
		Ui::disclosure_end();
	}

	/**
	 * "2 changes outside the texts".
	 *
	 * @param int $count How many.
	 * @return string
	 */
	private static function markup_title( int $count ): string {
		/* translators: %s: Number of changes. */
		return sprintf( _n( '%s change outside the texts', '%s changes outside the texts', $count, 'sitechorus' ), number_format_i18n( $count ) );
	}

	/**
	 * What changed outside the texts: an update carries it over, and
	 * nothing is translated for it.
	 *
	 * @param TranslationParts $parts  The translation.
	 * @param array[]          $markup What changed.
	 * @phpstan-param list<array{change:string,what:string,about:string,words:bool}> $markup
	 */
	private static function render_markup( TranslationParts $parts, array $markup ): void {
		echo '<ul class="sc-muted"';
		PartRenderer::lang( $parts->source_edition );
		echo '>';

		foreach ( $markup as $change ) {
			$element = MarkupChanges::OTHER === $change['what'] ? Labels::element( $change['about'] ) : '';
			$about   = '' === $element ? $change['about'] : '';

			echo '<li>';
			PartRenderer::label(
				'' === $element ? Labels::markup_kind( $change['what'] ) : $element,
				match ( $change['change'] ) {
					MarkupChanges::ADDED   => __( 'new', 'sitechorus' ),
					MarkupChanges::REMOVED => __( 'removed', 'sitechorus' ),
					MarkupChanges::MOVED   => __( 'moved', 'sitechorus' ),
					default                => __( 'changed', 'sitechorus' ),
				}
			);
			echo '' === $about ? '' : ' <span' . ( $change['words'] ? '' : ' class="sc-mono" dir="ltr"' ) . '>' . esc_html( $about ) . '</span>';
			echo '</li>';
		}

		echo '</ul><p class="sc-muted">' . esc_html__( 'An update carries this over without translating anything. What someone changed in the translation stays.', 'sitechorus' ) . '</p>';
	}

	/**
	 * "3 parts changed, 1 added, 0 removed, 5 moved. About 180 words to
	 * translate.", with the words rounded as "about" says. Nothing
	 * translates an adapted version, so it counts no words.
	 *
	 * @param TranslationParts $parts The translation.
	 * @return string
	 */
	public static function summary( TranslationParts $parts ): string {
		$counts = $parts->change_counts();
		$words  = $parts->adapted() ? 0 : $parts->state->words;

		$line = sprintf(
			/* translators: 1: Parts changed, 2: Parts added, 3: Parts removed, 4: Parts moved. */
			_n( '%1$s part changed, %2$s added, %3$s removed, %4$s moved.', '%1$s parts changed, %2$s added, %3$s removed, %4$s moved.', $counts['changed'], 'sitechorus' ),
			number_format_i18n( $counts['changed'] ),
			number_format_i18n( $counts['added'] ),
			number_format_i18n( $counts['removed'] ),
			number_format_i18n( $counts['moved'] )
		);

		$rounded = Labels::rounded( $words );

		/* translators: %s: Number of words, rounded, such as "790". */
		return $line . ( $words > 0 ? ' ' . sprintf( _n( 'About %s word to translate.', 'About %s words to translate.', $rounded, 'sitechorus' ), number_format_i18n( $rounded ) ) : '' );
	}
}
