<?php
/**
 * Actions of the permission policy.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Security;

/**
 * The actions in the permission policy table. API routes declare the action
 * they perform, so the route check and the service check use the same rule.
 */
enum PolicyAction: string {

	case ListEditions      = 'list_editions';
	case ManageEditions    = 'manage_editions';
	case DeleteEdition     = 'delete_edition';
	case LinkObjects       = 'link_objects';
	case UnlinkObject      = 'unlink_object';
	case CopyPost          = 'copy_post';
	case CopyTerm          = 'copy_term';
	case ReadContent       = 'read_content';
	case ReadSync          = 'read_sync';
	case UpdateTranslation = 'update_translation';
	case LeaveUntranslated = 'leave_untranslated';
	case ChangeRole        = 'change_role';
	case SetEquivalents    = 'set_equivalents';
	case UpdateMediaTexts  = 'update_media_texts';
	case TranslateMenus    = 'translate_menus';
	case ChangeSiteTexts   = 'change_site_texts';
	case PlaceSwitcher     = 'place_switcher';
	case ReadSettings      = 'read_settings';
	case ChangeSettings    = 'change_settings';
	case RebuildIndex      = 'rebuild_index';
	case ReadActivity      = 'read_activity';
	case ConnectTools      = 'connect_tools';
	case OwnConnections    = 'own_connections';
	case AllConnections    = 'all_connections';
	case RunTranslations   = 'run_translations';
	case ReadJobs          = 'read_jobs';
	case ReadSources       = 'read_sources';
	case ManageSources     = 'manage_sources';
	case ReadStrings       = 'read_strings';
	case TranslateStrings  = 'translate_strings';
	case ScanStrings       = 'scan_strings';
	case CheckSeo          = 'check_seo';
	case ImportPolylang    = 'import_polylang';
	case ExportData        = 'export_data';

	/**
	 * The action as the policy table names it, for developer documentation.
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::ListEditions   => 'List editions, including hidden ones',
			self::ManageEditions => 'Create, update, launch, hide or reorder editions',
			self::DeleteEdition  => 'Delete an edition',
			self::LinkObjects    => 'Link objects (including assigning their edition)',
			self::UnlinkObject   => 'Unlink an object',
			self::CopyPost       => 'Copy a post into another edition',
			self::CopyTerm       => 'Copy a term into another edition',
			self::ReadContent    => 'Read content and translation state',
			self::ReadSync       => 'Read sync state, segments and change sets',
			self::UpdateTranslation => 'Apply parts, settle a decision, mark as up to date',
			self::LeaveUntranslated => 'Leave an original untranslated in a language on purpose, or translate it after all',
			self::ChangeRole     => 'Make a version an adapted version or a translation, or keep a post only in its own language',
			self::SetEquivalents => 'Set the equivalents of a post in other languages',
			self::UpdateMediaTexts => 'Change the texts of a media file in another language',
			self::TranslateMenus => 'Make and unlink menu versions and change their texts',
			self::ChangeSiteTexts => 'Change site texts',
			self::PlaceSwitcher  => 'Add the language switcher to the header or a menu',
			self::ReadSettings   => 'Read settings',
			self::ChangeSettings => 'Change settings',
			self::RebuildIndex   => 'Rebuild the index',
			self::ReadActivity   => 'Read activity',
			self::ConnectTools   => 'Approve a tool or create a personal access token',
			self::OwnConnections => 'List and end your own connections',
			self::AllConnections => 'List and end every connection and manage registered clients',
			self::RunTranslations => 'Estimate, start and cancel translation runs',
			self::ReadJobs       => 'Read translation runs',
			self::ReadSources    => 'Read translation sources',
			self::ManageSources  => 'Change and test translation sources',
			self::ReadStrings    => 'Read theme and plugin texts and their translations',
			self::TranslateStrings => 'Translate theme and plugin texts',
			self::ScanStrings    => 'Scan the theme and plugins for texts',
			self::CheckSeo       => 'Start a check of what search engines see',
			self::ImportPolylang => 'Preview, start and read imports from Polylang',
			self::ExportData     => 'Export everything SiteChorus knows about the site',
		};//end match
	}
}
