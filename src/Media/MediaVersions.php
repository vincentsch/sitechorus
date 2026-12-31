<?php
/**
 * Which images have a version in another language.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Media;

/**
 * The image versions of every language other than the main one, stored as
 * one small autoloaded option, `sitechorus_media_versions`:
 *
 *     { "version": 1,
 *       "files": { "123": "2026/11/infographic-scaled.png" },
 *       "editions": { "en": { "123": 456 } } }
 *
 * `editions` maps each language to the images that have a version there and
 * the version's attachment ID. `files` holds the attached file
 * (`_wp_attached_file`, relative to the uploads folder) of each image that
 * has a version, so an image written in content as an address is found
 * without a query; the versions' own files are not stored. The option
 * exists only while a version exists, and is read from the autoloaded
 * options, so a site without versions makes no query for it.
 *
 * The rules keep it plain which file a page shows and whose texts come with
 * it: one level only (a version has no versions of its own, and an image
 * with versions is nobody's version), and an image is the version of at
 * most one image in each language. Immutable.
 */
final class MediaVersions {

	public const OPTION = 'sitechorus_media_versions';

	public const VERSION = 1;

	/**
	 * Most bytes of the stored document: about 500 images with versions.
	 */
	public const MAX_BYTES = 32768;

	/**
	 * Why a version is refused: the image or the version is not an image.
	 */
	public const NOT_IMAGE = 'not_image';

	/**
	 * Why a version is refused: it is the image itself, or the same file.
	 */
	public const SAME_IMAGE = 'same_image';

	/**
	 * Why a version is refused: it would make a version of a version.
	 */
	public const CHAINED = 'chained';

	/**
	 * Why a version is refused: it is already another image's version in the language.
	 */
	public const TAKEN = 'taken';

	/**
	 * The last document read, by its stored form.
	 *
	 * @var array{raw:string,versions:self}|null
	 */
	private static ?array $read = null;

	/**
	 * Image files by their stem, once worked out: `2026/11/infographic.png`
	 * (the folder, the name without `-scaled`, the extension) => image ID.
	 *
	 * @var array<string,int>|null
	 */
	private ?array $stems = null;

	/**
	 * Create the record.
	 *
	 * @param array<int,string>            $files    Image ID => its attached file.
	 * @param array<string,array<int,int>> $editions Edition ID => image ID => version ID.
	 */
	public function __construct( private readonly array $files = array(), private readonly array $editions = array() ) {
	}

	/**
	 * The stored record. Read from the autoloaded options WordPress already
	 * loaded, so a site without versions makes no query for it.
	 *
	 * @return self
	 */
	public static function stored(): self {
		$all = wp_load_alloptions();
		$raw = $all[ self::OPTION ] ?? null;

		if ( ! is_string( $raw ) || '' === $raw ) {
			return new self();
		}

		if ( null === self::$read || self::$read['raw'] !== $raw ) {
			self::$read = array(
				'raw'      => $raw,
				'versions' => self::from_option( $raw ),
			);
		}

		return self::$read['versions'];
	}

	/**
	 * The stored record read with get_option(), for changes and reports: a
	 * record that someone stopped autoloading is still found, so a change
	 * never drops the other versions. Front-end pages use stored().
	 *
	 * @return self
	 */
	public static function current(): self {
		$raw = get_option( self::OPTION, '' );

		return false === $raw || '' === $raw ? new self() : self::from_option( $raw );
	}

	/**
	 * Forget the record read in this request.
	 */
	public static function forget(): void {
		self::$read = null;
	}

	/**
	 * The record from a stored value; anything unreadable counts as none,
	 * and entries without their image's file or with invalid IDs are left out.
	 *
	 * @param mixed $stored Stored option value.
	 * @return self
	 */
	public static function from_option( mixed $stored ): self {
		$document = is_string( $stored ) ? json_decode( $stored, true ) : $stored;

		if ( ! is_array( $document ) || self::VERSION !== ( $document['version'] ?? null ) ) {
			return new self();
		}

		$files = array();

		foreach ( is_array( $document['files'] ?? null ) ? $document['files'] : array() as $image => $file ) {
			if ( self::is_id( $image ) && is_string( $file ) && '' !== $file ) {
				$files[ (int) $image ] = $file;
			}
		}

		$editions = array();

		foreach ( is_array( $document['editions'] ?? null ) ? $document['editions'] : array() as $edition => $versions ) {
			if ( ! is_string( $edition ) || '' === $edition || ! is_array( $versions ) ) {
				continue;
			}

			foreach ( $versions as $image => $version ) {
				if ( self::is_id( $image ) && self::is_id( $version ) && isset( $files[ (int) $image ] ) && (int) $image !== (int) $version ) {
					$editions[ $edition ][ (int) $image ] = (int) $version;
				}
			}
		}

		return self::clean( $files, $editions );
	}

	/**
	 * Whether no image has a version.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return array() === $this->editions;
	}

	/**
	 * Whether any image has a version in a language.
	 *
	 * @param string $edition Edition ID.
	 * @return bool
	 */
	public function has_edition( string $edition ): bool {
		return isset( $this->editions[ $edition ] );
	}

	/**
	 * The version of an image in a language, or null.
	 *
	 * @param int    $image   Image (attachment) ID.
	 * @param string $edition Edition ID.
	 * @return int|null
	 */
	public function version_of( int $image, string $edition ): ?int {
		return $this->editions[ $edition ][ $image ] ?? null;
	}

	/**
	 * The versions of an image, by language.
	 *
	 * @param int $image Image ID.
	 * @return array<string,int>
	 */
	public function versions( int $image ): array {
		$versions = array();

		foreach ( $this->editions as $edition => $images ) {
			if ( isset( $images[ $image ] ) ) {
				$versions[ $edition ] = $images[ $image ];
			}
		}

		return $versions;
	}

	/**
	 * The images an attachment is the version of, by language.
	 *
	 * @param int $version Attachment ID.
	 * @return array<string,int>
	 */
	public function originals( int $version ): array {
		$originals = array();

		foreach ( $this->editions as $edition => $images ) {
			$image = array_search( $version, $images, true );

			if ( false !== $image ) {
				$originals[ $edition ] = (int) $image;
			}
		}

		return $originals;
	}

	/**
	 * The images that have a version in a language, with their versions.
	 *
	 * @param string $edition Edition ID.
	 * @return array<int,int> Image ID => version ID.
	 */
	public function in_edition( string $edition ): array {
		return $this->editions[ $edition ] ?? array();
	}

	/**
	 * The attached file of an image that has versions, or null.
	 *
	 * @param int $image Image ID.
	 * @return string|null
	 */
	public function file( int $image ): ?string {
		return $this->files[ $image ] ?? null;
	}

	/**
	 * The attached files of the images that have versions.
	 *
	 * @return array<int,string> Image ID => file.
	 */
	public function files(): array {
		return $this->files;
	}

	/**
	 * Why a version would break the rules, or null when it keeps them: one
	 * level only, and an image is the version of at most one image in each
	 * language. Whether both are images, and different files, is the
	 * caller's to check, since it needs WordPress.
	 *
	 * @param int    $image   Image ID.
	 * @param string $edition Edition ID.
	 * @param int    $version The version's attachment ID.
	 * @return array{reason:string,image?:int,edition?:string}|null `taken` names the image the version belongs to; `chained` the language where one of them is a version, when that is why.
	 */
	public function problem( int $image, string $edition, int $version ): ?array {
		if ( $image === $version ) {
			return array( 'reason' => self::SAME_IMAGE );
		}

		$of_image = $this->originals( $image );

		if ( array() !== $of_image ) {
			return array(
				'reason'  => self::CHAINED,
				'image'   => (int) reset( $of_image ),
				'edition' => (string) key( $of_image ),
			);
		}

		if ( array() !== $this->versions( $version ) ) {
			return array( 'reason' => self::CHAINED );
		}

		$owner = $this->originals( $version )[ $edition ] ?? null;

		if ( null !== $owner && $owner !== $image ) {
			return array(
				'reason' => self::TAKEN,
				'image'  => $owner,
			);
		}

		return null;
	}

	/**
	 * The record with an image's version in a language set.
	 *
	 * @param int    $image   Image ID.
	 * @param string $edition Edition ID.
	 * @param int    $version The version's attachment ID.
	 * @param string $file    The image's attached file.
	 * @return self
	 */
	public function with_version( int $image, string $edition, int $version, string $file ): self {
		$files                          = $this->files;
		$editions                       = $this->editions;
		$files[ $image ]                = $file;
		$editions[ $edition ][ $image ] = $version;

		return self::clean( $files, $editions );
	}

	/**
	 * The record without an image's version in a language.
	 *
	 * @param int    $image   Image ID.
	 * @param string $edition Edition ID.
	 * @return self
	 */
	public function without_version( int $image, string $edition ): self {
		$editions = $this->editions;
		unset( $editions[ $edition ][ $image ] );

		return self::clean( $this->files, $editions );
	}

	/**
	 * The record without a language's versions, for a language that was deleted.
	 *
	 * @param string $edition Edition ID.
	 * @return self
	 */
	public function without_edition( string $edition ): self {
		$editions = $this->editions;
		unset( $editions[ $edition ] );

		return self::clean( $this->files, $editions );
	}

	/**
	 * The record without an attachment, as an image and as a version, for
	 * an attachment that is deleted.
	 *
	 * @param int $id Attachment ID.
	 * @return self
	 */
	public function without_attachment( int $id ): self {
		$editions = array();

		foreach ( $this->editions as $edition => $images ) {
			unset( $images[ $id ] );
			$editions[ $edition ] = array_filter( $images, static fn ( int $version ): bool => $version !== $id );
		}

		return self::clean( $this->files, $editions );
	}

	/**
	 * The record with an image's new attached file, for an image whose file
	 * changed. An image without versions is not added.
	 *
	 * @param int    $image Image ID.
	 * @param string $file  Attached file.
	 * @return self
	 */
	public function with_file( int $image, string $file ): self {
		if ( ! isset( $this->files[ $image ] ) || '' === $file ) {
			return $this;
		}

		$files           = $this->files;
		$files[ $image ] = $file;

		return self::clean( $files, $this->editions );
	}

	/**
	 * The stored form.
	 *
	 * @return string
	 */
	public function to_option(): string {
		return (string) wp_json_encode(
			array(
				'version'  => self::VERSION,
				'files'    => (object) $this->files,
				'editions' => (object) array_map( static fn ( array $images ): object => (object) $images, $this->editions ),
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	/**
	 * Whether the stored form stays within its limit.
	 *
	 * @return bool
	 */
	public function fits(): bool {
		return strlen( $this->to_option() ) <= self::MAX_BYTES;
	}

	/**
	 * The image with versions whose file an address names, or null. The
	 * address is a path relative to the uploads folder, such as
	 * `2026/11/infographic-1024x768.png`. It names an image's file when it is
	 * in that file's folder, has the same extension, and its name is the
	 * file's name without `-scaled` (WordPress stores images wider than
	 * 2,560 pixels as `…-scaled`, while their sizes keep the original
	 * name), optionally followed by `-<width>x<height>`; the `-scaled` file
	 * itself matches too. The caller confirms the size in the image's
	 * metadata.
	 *
	 * @param string $path Path relative to the uploads folder.
	 * @return int|null
	 */
	public function match( string $path ): ?int {
		$parts = self::parts( $path );

		if ( null === $parts || array() === $this->files ) {
			return null;
		}

		$stems = $this->stems();

		foreach ( array_unique( array( $parts['name'], (string) preg_replace( '/-[0-9]+x[0-9]+$/', '', $parts['name'] ), (string) preg_replace( '/-scaled$/', '', $parts['name'] ) ) ) as $name ) {
			$key = $parts['folder'] . $name . '.' . $parts['extension'];

			if ( isset( $stems[ $key ] ) ) {
				return $stems[ $key ];
			}
		}

		return null;
	}

	/**
	 * The size of an image a file name stands for in the image's metadata:
	 * `full` for its main file (or the original of a `-scaled` image), the
	 * size's name for one of its sizes, null when it names none of them.
	 *
	 * @param array<mixed> $meta     The image's metadata (`_wp_attachment_metadata`).
	 * @param string       $basename File name, without its folder.
	 * @return string|null
	 */
	public static function size_of( array $meta, string $basename ): ?string {
		if ( '' === $basename ) {
			return null;
		}

		if ( is_string( $meta['file'] ?? null ) && self::basename( $meta['file'] ) === $basename ) {
			return 'full';
		}

		if ( is_string( $meta['original_image'] ?? null ) && self::basename( $meta['original_image'] ) === $basename ) {
			return 'full';
		}

		foreach ( is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array() as $size => $data ) {
			if ( is_array( $data ) && is_string( $data['file'] ?? null ) && $data['file'] === $basename ) {
				return (string) $size;
			}
		}

		return null;
	}

	/**
	 * The last part of a path.
	 *
	 * @param string $path Path or address, without a query.
	 * @return string
	 */
	public static function basename( string $path ): string {
		$slash = strrpos( $path, '/' );

		return false === $slash ? $path : substr( $path, $slash + 1 );
	}

	/**
	 * The stems of the stored files.
	 *
	 * @return array<string,int>
	 */
	private function stems(): array {
		if ( null !== $this->stems ) {
			return $this->stems;
		}

		$this->stems = array();

		foreach ( $this->files as $image => $file ) {
			$parts = self::parts( $file );

			if ( null !== $parts ) {
				$this->stems[ $parts['folder'] . (string) preg_replace( '/-scaled$/', '', $parts['name'] ) . '.' . $parts['extension'] ] ??= $image;
			}
		}

		return $this->stems;
	}

	/**
	 * A path's folder (with its slash), name and extension.
	 *
	 * @param string $path Path.
	 * @return array{folder:string,name:string,extension:string}|null
	 */
	private static function parts( string $path ): ?array {
		$path = ltrim( $path, '/' );

		if ( 1 !== preg_match( '/^(?<folder>(?:.*\/)?)(?<name>[^\/]+)\.(?<extension>[A-Za-z0-9]+)$/', $path, $found ) ) {
			return null;
		}

		return array(
			'folder'    => $found['folder'],
			'name'      => $found['name'],
			'extension' => $found['extension'],
		);
	}

	/**
	 * A record without empty languages and without the files of images
	 * that have no version left, sorted.
	 *
	 * @param array<int,string>            $files    Image ID => file.
	 * @param array<string,array<int,int>> $editions Edition ID => image ID => version ID.
	 * @return self
	 */
	private static function clean( array $files, array $editions ): self {
		$kept = array();

		foreach ( $editions as $edition => $images ) {
			if ( array() === $images ) {
				unset( $editions[ $edition ] );
				continue;
			}

			ksort( $images );
			$editions[ $edition ] = $images;

			foreach ( array_keys( $images ) as $image ) {
				$kept[ $image ] = true;
			}
		}

		ksort( $editions );
		$files = array_intersect_key( $files, $kept );
		ksort( $files );

		return new self( $files, $editions );
	}

	/**
	 * Whether a value is an attachment ID.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_id( mixed $value ): bool {
		return ( is_int( $value ) && $value > 0 ) || ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]*$/', $value ) );
	}
}
