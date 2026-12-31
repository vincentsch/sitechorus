<?php
/**
 * One translatable piece of a post.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * A segment ("part" for people): its key in this snapshot of the post, the
 * text to translate with placeholders for inline markup and protected
 * content, a hash over the text and that markup, and where it sits in the
 * stored content so a translation can replace exactly its bytes.
 */
final class Segment {

	public const KIND_TITLE      = 'title';
	public const KIND_HEADING    = 'heading';
	public const KIND_PARAGRAPH  = 'paragraph';
	public const KIND_LIST_ITEM  = 'list_item';
	public const KIND_TABLE_CELL = 'table_cell';
	public const KIND_QUOTE      = 'quote';
	public const KIND_CAPTION    = 'caption';
	public const KIND_EXCERPT    = 'excerpt';
	public const KIND_SLUG       = 'slug';
	public const KIND_IMAGE_TEXT = 'image_text';
	public const KIND_FIELD      = 'field';

	/**
	 * Every kind, for people's labels.
	 */
	public const KINDS = array(
		self::KIND_TITLE,
		self::KIND_HEADING,
		self::KIND_PARAGRAPH,
		self::KIND_LIST_ITEM,
		self::KIND_TABLE_CELL,
		self::KIND_QUOTE,
		self::KIND_CAPTION,
		self::KIND_EXCERPT,
		self::KIND_SLUG,
		self::KIND_IMAGE_TEXT,
		self::KIND_FIELD,
	);

	/**
	 * Create a segment.
	 *
	 * @param string                 $key          Location in this snapshot of the post, such as `title` or `blocks/3/p`.
	 * @param string                 $kind         One of `KINDS`.
	 * @param string                 $field        The post field it belongs to: `title`, `excerpt`, `slug`, `content` or `meta/<key>`.
	 * @param string                 $text         Text to translate, with placeholders.
	 * @param string                 $hash         `sha256:` hash of the normalised text and the placeholders' markup.
	 * @param int                    $start        Byte offset where its text starts in the field's stored value.
	 * @param int                    $end          Byte offset where its text ends.
	 * @param Destination            $destination  How new text is escaped.
	 * @param array<int,Placeholder> $placeholders Placeholders by number.
	 * @param string                 $unit         Key of the unit it belongs to; empty for fields.
	 * @param int|null               $max_length   Most characters a translation may have, or null.
	 * @param string                 $line_prefix  Markdown only: what follows each line break inside the text (a quote marker or an indent).
	 */
	public function __construct(
		public readonly string $key,
		public readonly string $kind,
		public readonly string $field,
		public readonly string $text,
		public readonly string $hash,
		public readonly int $start,
		public readonly int $end,
		public readonly Destination $destination,
		public readonly array $placeholders = array(),
		public readonly string $unit = '',
		public readonly ?int $max_length = null,
		public readonly string $line_prefix = ''
	) {
	}

	/**
	 * A copy that belongs to another unit.
	 *
	 * @param string $unit Unit key.
	 * @return self
	 */
	public function in_unit( string $unit ): self {
		return new self( $this->key, $this->kind, $this->field, $this->text, $this->hash, $this->start, $this->end, $this->destination, $this->placeholders, $unit, $this->max_length, $this->line_prefix );
	}

	/**
	 * A copy with another key.
	 *
	 * @param string $key Segment key.
	 * @return self
	 */
	public function with_key( string $key ): self {
		return new self( $key, $this->kind, $this->field, $this->text, $this->hash, $this->start, $this->end, $this->destination, $this->placeholders, $this->unit, $this->max_length, $this->line_prefix );
	}

	/**
	 * The segment as exchanged with sources and agents, without context.
	 *
	 * @return array{key:string,hash:string,text:string,kind:string,context:array{field:string,max_length:int|null}}
	 */
	public function to_array(): array {
		return array(
			'key'     => $this->key,
			'hash'    => $this->hash,
			'text'    => $this->text,
			'kind'    => $this->kind,
			'context' => array(
				'field'      => $this->field,
				'max_length' => $this->max_length,
			),
		);
	}
}
