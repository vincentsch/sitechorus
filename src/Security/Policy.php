<?php
/**
 * The permission policy.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Security;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ContentObject;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Support\ServiceError;

/**
 * Who may do what. Every service checks its action here, so the admin
 * screens, WP-CLI and the API share one set of rules:
 *
 * | Action                                         | SiteChorus capability     | WordPress checks on the objects |
 * | ---------------------------------------------- | ------------------------- | ------------------------------- |
 * | List editions, including hidden ones           | translate or manage       | none |
 * | Create, update, launch, hide, reorder editions | manage                    | none |
 * | Delete an edition                              | manage                    | edit on moved objects, delete on removed objects |
 * | Link objects (including assigning editions)    | translate                 | edit on every member |
 * | Unlink an object                               | translate                 | edit on the leaving member |
 * | Copy a post into another edition               | translate                 | read the source, create posts, publish when publishing; edit the translation in the trash it replaces |
 * | Copy a term into another edition               | translate                 | read the source, the taxonomy's edit_terms |
 * | Read content and translation state             | translate                 | published, or editable by the user |
 * | Read sync state, segments and change sets      | translate                 | read the source; edit an unpublished translation |
 * | Apply parts, settle a decision, mark up to date | translate                | edit the translation (edit_term for a term) |
 * | Leave an original untranslated, or translate it after all | translate      | edit the original (edit_term for a term) |
 * | Change a post's role: adapted version, translation, only in its own language | translate | edit the post |
 * | Set the equivalents of a post                  | translate                 | edit the post; a link back needs edit on the other post |
 * | Publish a translation not yet published        | translate                 | the post type's publish capability, in addition |
 * | Change the texts of a media file in another language | translate        | edit the file |
 * | Make and unlink menu versions, change their texts | translate               | WordPress's edit_theme_options |
 * | Change site texts                              | manage                    | none |
 * | Add the switcher to the header or a menu       | manage                    | WordPress's edit_theme_options |
 * | Read settings                                  | translate                 | none |
 * | Change settings, rebuild the index             | manage                    | none |
 * | Read activity                                  | manage                    | none |
 * | Approve a tool, create a personal access token | translate or manage       | scopes never exceed the person's capabilities |
 * | List and end your own connections              | none (any logged-in user) | the connection is your own |
 * | List and end every connection, manage clients  | manage                    | none |
 * | Estimate, start and cancel translation runs    | translate                 | per item the copy, update and publish rules, at the start and again when the item runs |
 * | Read translation runs                          | translate                 | item titles only for posts the user may read |
 * | Read translation sources                       | translate or manage       | none |
 * | Change and test translation sources            | manage                    | none |
 * | Read theme and plugin texts                    | translate or manage       | none |
 * | Translate theme and plugin texts               | translate                 | translations keep the HTML allowed in posts unless the person may post unfiltered HTML |
 * | Scan the theme and plugins for texts           | manage                    | none |
 * | Start a check of what search engines see       | translate                 | none; the check only reads |
 * | Preview, start and read imports from Polylang  | manage                    | none; the import's writes then run as SiteChorus |
 * | Export everything SiteChorus knows             | manage                    | none; it names unpublished objects too |
 */
final class Policy {

	/**
	 * The capability part of an action, before any object is known. API
	 * routes check this first; the services add the checks on the objects.
	 *
	 * @param Actor        $actor  Actor.
	 * @param PolicyAction $action Action.
	 * @throws ServiceError When the actor lacks the capability.
	 */
	public function require_action( Actor $actor, PolicyAction $action ): void {
		match ( $action ) {
			PolicyAction::ListEditions => $this->require_list_editions( $actor ),
			PolicyAction::ManageEditions, PolicyAction::DeleteEdition => $this->require_manage_editions( $actor ),
			PolicyAction::LinkObjects, PolicyAction::UnlinkObject, PolicyAction::CopyPost, PolicyAction::CopyTerm, PolicyAction::ReadSync, PolicyAction::UpdateTranslation, PolicyAction::LeaveUntranslated, PolicyAction::ChangeRole, PolicyAction::SetEquivalents => $this->require_translate( $actor ),
			PolicyAction::ReadContent => $this->require_read_content( $actor ),
			PolicyAction::ReadSettings => $this->require_read_settings( $actor ),
			PolicyAction::ChangeSettings => $this->require_change_settings( $actor ),
			PolicyAction::RebuildIndex => $this->require_rebuild_index( $actor ),
			PolicyAction::ReadActivity => $this->require_read_activity( $actor ),
			PolicyAction::ConnectTools => $this->require_connect_tools( $actor ),
			PolicyAction::OwnConnections => $this->require_own_connections( $actor ),
			PolicyAction::AllConnections => $this->require_manage_connections( $actor ),
			PolicyAction::RunTranslations, PolicyAction::ReadJobs => $this->require_translate( $actor ),
			PolicyAction::UpdateMediaTexts => $this->require_translate( $actor ),
			PolicyAction::TranslateMenus => $this->require_translate_menus( $actor ),
			PolicyAction::ChangeSiteTexts => $this->require_change_site_texts( $actor ),
			PolicyAction::PlaceSwitcher => $this->require_place_switcher( $actor ),
			PolicyAction::ReadSources => $this->require_read_settings( $actor ),
			PolicyAction::ManageSources => $this->require_manage_sources( $actor ),
			PolicyAction::ReadStrings => $this->require_read_strings( $actor ),
			PolicyAction::TranslateStrings => $this->require_translate_strings( $actor ),
			PolicyAction::ScanStrings => $this->require_scan_strings( $actor ),
			PolicyAction::CheckSeo => $this->require_check_seo( $actor ),
			PolicyAction::ImportPolylang => $this->require_import_polylang( $actor ),
			PolicyAction::ExportData => $this->require_export_data( $actor ),
		};//end match
	}

	/**
	 * Read content and translation state at all; each object is checked with can_read().
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_read_content( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::TRANSLATE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to see the translation state of this site.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * List editions, including hidden ones.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_list_editions( Actor $actor ): void {
		if ( ! $this->can_see_hidden_editions( $actor ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to see the languages of this site.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Whether the actor may see hidden editions.
	 *
	 * @param Actor $actor Actor.
	 * @return bool
	 */
	public function can_see_hidden_editions( Actor $actor ): bool {
		return $actor->can( Capabilities::TRANSLATE ) || $actor->can( Capabilities::MANAGE );
	}

	/**
	 * Create, update, launch, hide or reorder editions.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_manage_editions( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::MANAGE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to change the languages of this site.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Delete an edition, moving or removing its content.
	 *
	 * @param Actor       $actor   Actor.
	 * @param ObjectRef[] $moved   Objects moved to another edition.
	 * @phpstan-param list<ObjectRef> $moved
	 * @param ObjectRef[] $removed Objects sent to the trash or deleted.
	 * @phpstan-param list<ObjectRef> $removed
	 * @throws ServiceError Listing every object the actor may not change.
	 */
	public function require_delete_edition( Actor $actor, array $moved, array $removed ): void {
		$this->require_manage_editions( $actor );

		$failing = array();

		foreach ( $moved as $ref ) {
			if ( ! $this->can_edit( $actor, $ref ) ) {
				$failing[] = $ref->to_array() + array( 'needs' => $ref->is_post() ? 'edit_post' : 'edit_term' );
			}
		}

		foreach ( $removed as $ref ) {
			if ( ! $actor->can( $ref->is_post() ? 'delete_post' : 'delete_term', $ref->id ) ) {
				$failing[] = $ref->to_array() + array( 'needs' => $ref->is_post() ? 'delete_post' : 'delete_term' );
			}
		}

		if ( array() !== $failing ) {
			$refusal = ServiceError::forbidden(
				'sitechorus_forbidden_objects',
				__( 'You do not have permission to change some of the content in this language, so nothing was changed.', 'sitechorus' ),
				array( 'objects' => $failing )
			);
			throw $refusal;
		}
	}

	/**
	 * Link objects, including assigning their edition.
	 *
	 * @param Actor       $actor   Actor.
	 * @param ObjectRef[] $members Every member named.
	 * @phpstan-param list<ObjectRef> $members
	 */
	public function require_link( Actor $actor, array $members ): void {
		$this->require_translate( $actor );

		$failing = array_values( array_filter( $members, fn ( ObjectRef $ref ): bool => ! $this->can_edit( $actor, $ref ) ) );

		if ( array() !== $failing ) {
			$refusal = ServiceError::forbidden(
				'sitechorus_forbidden_objects',
				__( 'You can only link posts and terms you are allowed to edit.', 'sitechorus' ),
				array( 'objects' => array_map( static fn ( ObjectRef $ref ): array => $ref->to_array(), $failing ) )
			);
			throw $refusal;
		}
	}

	/**
	 * Leave an original untranslated in a language on purpose, or take
	 * that back: translate, and edit the original.
	 *
	 * @param Actor     $actor Actor.
	 * @param ObjectRef $ref   The original.
	 */
	public function require_leave_untranslated( Actor $actor, ObjectRef $ref ): void {
		$this->require_translate( $actor );

		if ( ! $this->can_edit( $actor, $ref ) ) {
			$refusal = ServiceError::forbidden(
				'sitechorus_forbidden_objects',
				__( 'You can only leave untranslated the posts and terms you are allowed to edit.', 'sitechorus' ),
				array( 'objects' => array( $ref->to_array() ) )
			);
			throw $refusal;
		}
	}

	/**
	 * Change a post's role (`Content\PostRoles`): translate, and edit the
	 * post.
	 *
	 * @param Actor     $actor Actor.
	 * @param ObjectRef $ref   The post.
	 * @throws ServiceError When the actor may not change it.
	 */
	public function require_change_role( Actor $actor, ObjectRef $ref ): void {
		$this->require_translate( $actor );

		if ( ! $this->can_edit( $actor, $ref ) ) {
			$refusal = ServiceError::forbidden(
				'sitechorus_forbidden_objects',
				__( 'You can only make adapted versions of posts you are allowed to edit, and keep only those in one language.', 'sitechorus' ),
				array( 'objects' => array( $ref->to_array() ) )
			);
			throw $refusal;
		}
	}

	/**
	 * Set the equivalents of a post (`Content\Equivalents`): translate, and
	 * edit the post. Whether the other posts get this one back is asked for
	 * each with `can_edit_post()`.
	 *
	 * @param Actor     $actor Actor.
	 * @param ObjectRef $ref   The post.
	 * @throws ServiceError When the actor may not change it.
	 */
	public function require_set_equivalents( Actor $actor, ObjectRef $ref ): void {
		$this->require_translate( $actor );

		if ( ! $this->can_edit( $actor, $ref ) ) {
			$refusal = ServiceError::forbidden(
				'sitechorus_forbidden_objects',
				__( 'You can only set the equivalents of posts you are allowed to edit.', 'sitechorus' ),
				array( 'objects' => array( $ref->to_array() ) )
			);
			throw $refusal;
		}
	}

	/**
	 * Whether the actor may edit a post.
	 *
	 * @param Actor $actor   Actor.
	 * @param int   $post_id Post ID.
	 * @return bool
	 */
	public function can_edit_post( Actor $actor, int $post_id ): bool {
		return $this->can_edit( $actor, ObjectRef::post( $post_id ) );
	}

	/**
	 * Change the edition of one object on its own.
	 *
	 * @param Actor     $actor Actor.
	 * @param ObjectRef $ref   Object.
	 */
	public function require_assign( Actor $actor, ObjectRef $ref ): void {
		$this->require_link( $actor, array( $ref ) );
	}

	/**
	 * Unlink an object.
	 *
	 * @param Actor     $actor Actor.
	 * @param ObjectRef $ref   Leaving member.
	 */
	public function require_unlink( Actor $actor, ObjectRef $ref ): void {
		$this->require_translate( $actor );

		if ( ! $this->can_edit( $actor, $ref ) ) {
			$refusal = ServiceError::forbidden(
				'sitechorus_forbidden_objects',
				__( 'You can only unlink posts and terms you are allowed to edit.', 'sitechorus' ),
				array( 'objects' => array( $ref->to_array() ) )
			);
			throw $refusal;
		}
	}

	/**
	 * Make a new translation in place of one in the trash, which leaves its
	 * group for it (`TrashedVersions`): the right to unlink that one. Runs
	 * check it before they send anything, so nobody pays for a translation
	 * they may not save.
	 *
	 * @param Actor     $actor   Actor.
	 * @param ObjectRef $ref     The translation in the trash.
	 * @param string    $edition Its edition ID.
	 * @throws ServiceError When the actor may not edit it.
	 */
	public function require_replace_trashed( Actor $actor, ObjectRef $ref, string $edition ): void {
		$this->require_translate( $actor );

		if ( ! $this->can_edit( $actor, $ref ) ) {
			$refusal = ServiceError::forbidden(
				'sitechorus_forbidden_objects',
				/* translators: %s: Language name, such as "English". */
				sprintf( __( 'The %s version is in the trash, and you do not have permission to edit it, so you cannot make a new one.', 'sitechorus' ), Labels::language( $edition ) ),
				array( 'objects' => array( $ref->to_array() ) )
			);
			throw $refusal;
		}
	}

	/**
	 * Copy a post into another edition.
	 *
	 * @param Actor  $actor     Actor.
	 * @param int    $source_id Source post ID.
	 * @param string $post_type Post type.
	 * @param bool   $publish   Whether the copy is published.
	 */
	public function require_copy( Actor $actor, int $source_id, string $post_type, bool $publish ): void {
		$this->require_translate( $actor );

		if ( ! $actor->can( 'read_post', $source_id ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to read this post.', 'sitechorus' ) );
			throw $refusal;
		}

		$type = get_post_type_object( $post_type );

		if ( null === $type || ! $actor->can( (string) $type->cap->create_posts ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to create posts of this type.', 'sitechorus' ) );
			throw $refusal;
		}

		if ( $publish && ! $actor->can( (string) $type->cap->publish_posts ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to publish posts of this type. Save the translation as a draft instead.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Copy a term into another edition, by copying it or from parts: the
	 * source must be readable (a term of a public taxonomy, or one the actor
	 * may edit), and the actor needs the taxonomy's `edit_terms` capability.
	 *
	 * @param Actor  $actor     Actor.
	 * @param int    $source_id Source term ID.
	 * @param string $taxonomy  Taxonomy.
	 * @throws ServiceError When the actor may not copy it.
	 */
	public function require_copy_term( Actor $actor, int $source_id, string $taxonomy ): void {
		$this->require_read_term( $actor, $source_id, $taxonomy );

		$type = get_taxonomy( $taxonomy );

		if ( false === $type || ! $actor->can( (string) $type->cap->edit_terms ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to add terms to this taxonomy.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Read a term to translate it, such as its parts: a term of a public
	 * taxonomy, or one the actor may edit. Terms have no publication state.
	 *
	 * @param Actor  $actor    Actor.
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @throws ServiceError When the actor may not read it.
	 */
	public function require_read_term( Actor $actor, int $term_id, string $taxonomy ): void {
		$this->require_translate( $actor );

		if ( ! is_taxonomy_viewable( $taxonomy ) && ! $actor->can( 'edit_term', $term_id ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to read this term.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Read a translation's sync state, its parts and its change set: the
	 * source must be readable, and an unpublished translation editable,
	 * because its draft text is shown. Edition-restricted translators would
	 * add one more check here.
	 *
	 * @param Actor $actor     Actor.
	 * @param int   $source_id Source post ID.
	 * @param int   $target_id Translation post ID, 0 when it does not exist yet.
	 * @throws ServiceError When the actor may not read it.
	 */
	public function require_read_sync( Actor $actor, int $source_id, int $target_id = 0 ): void {
		$this->require_translate( $actor );

		if ( ! $actor->can( 'read_post', $source_id ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to read the original of this translation.', 'sitechorus' ) );
			throw $refusal;
		}

		if ( $target_id > 0 && 'publish' !== get_post_status( $target_id ) && ! $actor->can( 'edit_post', $target_id ) ) {
			$refusal = $this->forbidden( __( 'This translation is not published, and you do not have permission to edit it.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Apply parts to a translation, settle a decision or mark it as up to date.
	 *
	 * @param Actor  $actor     Actor.
	 * @param int    $target_id Translation post ID, or term ID for a term.
	 * @param string $kind      `post` or `term`.
	 * @throws ServiceError When the actor may not change it.
	 */
	public function require_update_translation( Actor $actor, int $target_id, string $kind = ObjectRef::POST ): void {
		$this->require_translate( $actor );

		$ref = new ObjectRef( $kind, $target_id );

		if ( ! $this->can_edit( $actor, $ref ) ) {
			$refusal = ServiceError::forbidden(
				'sitechorus_forbidden_objects',
				__( 'You do not have permission to edit this translation.', 'sitechorus' ),
				array( 'objects' => array( $ref->to_array() ) )
			);
			throw $refusal;
		}
	}

	/**
	 * Publish a translation that is not published yet.
	 *
	 * @param Actor  $actor     Actor.
	 * @param string $post_type Post type.
	 * @throws ServiceError When the actor may not publish posts of the type.
	 */
	public function require_publish_translation( Actor $actor, string $post_type ): void {
		$type = get_post_type_object( $post_type );

		if ( null === $type || ! $actor->can( (string) $type->cap->publish_posts ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to publish posts of this type. Save the translation as a draft instead.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Change the texts of a media file in a language other than the main one.
	 *
	 * @param Actor $actor         Actor.
	 * @param int   $attachment_id Attachment ID.
	 * @throws ServiceError When the actor may not change the file.
	 */
	public function require_update_media_texts( Actor $actor, int $attachment_id ): void {
		$this->require_translate( $actor );

		if ( ! $actor->can( 'edit_post', $attachment_id ) ) {
			$refusal = ServiceError::forbidden(
				'sitechorus_forbidden_objects',
				__( 'You do not have permission to edit this media file.', 'sitechorus' ),
				array( 'objects' => array( ObjectRef::post( $attachment_id )->to_array() ) )
			);
			throw $refusal;
		}
	}

	/**
	 * Make and unlink menu versions and change their texts: translating, and
	 * WordPress's right to change menus (`edit_theme_options`).
	 *
	 * @param Actor $actor Actor.
	 * @throws ServiceError When the actor may not.
	 */
	public function require_translate_menus( Actor $actor ): void {
		$this->require_translate( $actor );

		if ( ! $actor->can( 'edit_theme_options' ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to change the menus of this site.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Add the language switcher to the header or a menu: managing
	 * SiteChorus, and WordPress's right to change the header and menus
	 * (`edit_theme_options`).
	 *
	 * @param Actor $actor Actor.
	 * @throws ServiceError When the actor may not.
	 */
	public function require_place_switcher( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::MANAGE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to change the SiteChorus settings of this site.', 'sitechorus' ) );
			throw $refusal;
		}

		if ( ! $actor->can( 'edit_theme_options' ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to change the header and menus of this site.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Change site texts, such as the site title in another language. These
	 * are site settings.
	 *
	 * @param Actor $actor Actor.
	 * @throws ServiceError When the actor may not.
	 */
	public function require_change_site_texts( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::MANAGE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to change the site title, tagline and other site texts.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Whether the actor may read an object and its translation state.
	 *
	 * @param Actor         $actor  Actor.
	 * @param ContentObject $item Object.
	 * @return bool
	 */
	public function can_read( Actor $actor, ContentObject $item ): bool {
		if ( ! $actor->can( Capabilities::TRANSLATE ) ) {
			return false;
		}

		return $item->is_published() || $this->can_edit( $actor, $item->ref );
	}

	/**
	 * Read an object and its translation state.
	 *
	 * @param Actor         $actor  Actor.
	 * @param ContentObject $item Object.
	 */
	public function require_read( Actor $actor, ContentObject $item ): void {
		if ( ! $this->can_read( $actor, $item ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to see this content.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Read settings.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_read_settings( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::TRANSLATE ) && ! $actor->can( Capabilities::MANAGE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to see the SiteChorus settings.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Change settings.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_change_settings( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::MANAGE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to change the SiteChorus settings.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Rebuild the index.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_rebuild_index( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::MANAGE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to rebuild the language index.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Read activity.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_read_activity( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::MANAGE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to see the SiteChorus activity.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Approve a tool's login or create a personal access token.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_connect_tools( Actor $actor ): void {
		if ( ! $this->can_connect_tools( $actor ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to connect tools to SiteChorus.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Whether the actor may approve tools and create personal access tokens.
	 *
	 * @param Actor $actor Actor.
	 * @return bool
	 */
	public function can_connect_tools( Actor $actor ): bool {
		return $actor->user_id > 0 && ( $actor->can( Capabilities::TRANSLATE ) || $actor->can( Capabilities::MANAGE ) );
	}

	/**
	 * List and end one's own connections: any logged-in user.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_own_connections( Actor $actor ): void {
		if ( $actor->user_id <= 0 && ! $actor->trusted ) {
			$refusal = $this->forbidden( __( 'Log in to see your connected tools.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Whether the actor may see and end everyone's connections and manage clients.
	 *
	 * @param Actor $actor Actor.
	 * @return bool
	 */
	public function can_manage_connections( Actor $actor ): bool {
		return $actor->can( Capabilities::MANAGE );
	}

	/**
	 * See and end everyone's connections, and manage registered clients.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_manage_connections( Actor $actor ): void {
		if ( ! $this->can_manage_connections( $actor ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to manage the tools connected to this site.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * End a connection: one's own, or anyone's with the manage capability.
	 *
	 * @param Actor $actor   Actor.
	 * @param int   $user_id Owner of the connection.
	 */
	public function require_end_connection( Actor $actor, int $user_id ): void {
		if ( ( $actor->user_id <= 0 || $actor->user_id !== $user_id ) && ! $this->can_manage_connections( $actor ) ) {
			$refusal = $this->forbidden( __( 'You can only disconnect your own tools.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Estimate, start and cancel translation runs. Each item is checked again
	 * against the copy, update and publish rules, when the run starts and
	 * again when the runner reaches it.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_run_translations( Actor $actor ): void {
		$this->require_translate( $actor );
	}

	/**
	 * Change and test translation sources.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_manage_sources( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::MANAGE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to change the translation sources of this site.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Read the texts of the theme and plugins and their translations.
	 *
	 * @param Actor $actor Actor.
	 * @throws ServiceError When the actor may not.
	 */
	public function require_read_strings( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::TRANSLATE ) && ! $actor->can( Capabilities::MANAGE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to see the texts of this site\'s theme and plugins.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Translate the texts of the theme and plugins, by hand or in a run.
	 *
	 * @param Actor $actor Actor.
	 * @throws ServiceError When the actor may not.
	 */
	public function require_translate_strings( Actor $actor ): void {
		$this->require_translate( $actor );
	}

	/**
	 * Scan the active theme and plugins for texts.
	 *
	 * @param Actor $actor Actor.
	 * @throws ServiceError When the actor may not.
	 */
	public function require_scan_strings( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::MANAGE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to scan the theme and plugins of this site.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Start a check of what search engines see. Reading its result is
	 * reading content (`require_read_content()`).
	 *
	 * @param Actor $actor Actor.
	 * @throws ServiceError When the actor may not.
	 */
	public function require_check_seo( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::TRANSLATE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to check what search engines see.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Preview, start and read imports from Polylang. The rights are checked
	 * when an import starts and again before each of its batches; its
	 * writes then go through the services as SiteChorus itself.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_import_polylang( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::MANAGE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to import from Polylang on this site.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Export everything SiteChorus knows about the site: hidden languages,
	 * unpublished posts and the settings included.
	 *
	 * @param Actor $actor Actor.
	 */
	public function require_export_data( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::MANAGE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to export the SiteChorus data.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Require the translate capability.
	 *
	 * @param Actor $actor Actor.
	 */
	private function require_translate( Actor $actor ): void {
		if ( ! $actor->can( Capabilities::TRANSLATE ) ) {
			$refusal = $this->forbidden( __( 'You do not have permission to work on translations.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Whether the actor may edit an object: WordPress's `edit_post`, or
	 * `edit_term` for a term. The view of one object says it for each
	 * version (`editable`), so its links lead to edit screens only where
	 * they open.
	 *
	 * @param Actor     $actor Actor.
	 * @param ObjectRef $ref   Object.
	 * @return bool
	 */
	public function can_edit( Actor $actor, ObjectRef $ref ): bool {
		return $actor->can( $ref->is_post() ? 'edit_post' : 'edit_term', $ref->id );
	}

	/**
	 * A permission error.
	 *
	 * @param string $message Plain sentence.
	 * @return ServiceError
	 */
	private function forbidden( string $message ): ServiceError {
		return ServiceError::forbidden( 'sitechorus_forbidden', $message );
	}
}
