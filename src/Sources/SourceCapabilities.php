<?php
/**
 * What a translation source can do.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

/**
 * The capabilities of a translation source: the languages and formats it
 * handles, whether it answers later (asynchronous), whether it uses the
 * glossary, how large one call may be, whether a run can use it, and
 * whether it spends money and in which unit, whether it translates the
 * texts of themes and plugins (`strings`) and the texts of images (`media`:
 * alt text, caption, title and description); both are off unless a source
 * says so.
 */
final class SourceCapabilities {

	/**
	 * Create capabilities.
	 *
	 * @param list<string>|null $languages      Target languages it translates into, null for any.
	 * @param list<string>|null $formats        Content formats it handles, null for all.
	 * @param bool              $async          Whether it answers later through `poll()`.
	 * @param bool              $glossary       Whether it follows the glossary and translation notes.
	 * @param int               $max_batch      Most parts in one call.
	 * @param int               $max_characters Most characters of text in one call.
	 * @param bool              $runnable       Whether a background run can use it.
	 * @param bool              $paid           Whether it spends money (a key, credits or a plan).
	 * @param string            $unit           Unit of its estimates and its monthly cap, such as `words`.
	 * @param bool              $strings        Whether runs over theme and plugin texts may use it.
	 * @param bool              $media          Whether runs may give it the texts of images.
	 */
	public function __construct(
		public readonly ?array $languages = null,
		public readonly ?array $formats = null,
		public readonly bool $async = false,
		public readonly bool $glossary = false,
		public readonly int $max_batch = 50,
		public readonly int $max_characters = 8000,
		public readonly bool $runnable = true,
		public readonly bool $paid = false,
		public readonly string $unit = 'words',
		public readonly bool $strings = false,
		public readonly bool $media = false
	) {
	}

	/**
	 * The capabilities as data.
	 *
	 * @return array{languages:list<string>|null,formats:list<string>|null,async:bool,glossary:bool,max_batch:int,max_characters:int,runnable:bool,paid:bool,unit:string,strings:bool,media:bool}
	 */
	public function to_array(): array {
		return array(
			'languages'      => $this->languages,
			'formats'        => $this->formats,
			'async'          => $this->async,
			'glossary'       => $this->glossary,
			'max_batch'      => $this->max_batch,
			'max_characters' => $this->max_characters,
			'runnable'       => $this->runnable,
			'paid'           => $this->paid,
			'unit'           => $this->unit,
			'strings'        => $this->strings,
			'media'          => $this->media,
		);
	}
}
