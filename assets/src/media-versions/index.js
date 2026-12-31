/**
 * "Image for … pages" in a media file's Languages box: "Choose another
 * image" and "Change" open WordPress's media library to pick an image
 * version, and "Remove" goes back to the same image. The choice is written
 * into the number field the box posts with the file's own "Update", so the
 * box works the same without JavaScript (the field is then shown instead
 * of the buttons). Every text comes from the box's markup, in the site's
 * language.
 */

/**
 * The thumbnail address of an image the media library returned.
 *
 * @param {Object} image The attachment as JSON.
 * @return {string} Address.
 */
export function thumbnailOf( image ) {
	const sizes = image && image.sizes ? image.sizes : {};
	const small = sizes.thumbnail || sizes.medium || sizes.full;

	return small && small.url
		? small.url
		: String( ( image && image.url ) || '' );
}

/**
 * Shows a choice in a box: the version's thumbnail and title, or "The same
 * image".
 *
 * @param {HTMLElement}                              box   The box.
 * @param {{id:number,title:string,url:string}|null} image The version, or null for the image itself.
 */
export function showChoice( box, image ) {
	const input = box.querySelector( '[data-sitechorus-media-version-id]' );
	const preview = box.querySelector(
		'[data-sitechorus-media-version-preview]'
	);
	const choose = box.querySelector(
		'[data-sitechorus-media-version-choose]'
	);
	const remove = box.querySelector(
		'[data-sitechorus-media-version-remove]'
	);

	input.value = image ? String( image.id ) : '';
	preview.textContent = '';

	if ( image ) {
		if ( image.url ) {
			const thumbnail = box.ownerDocument.createElement( 'img' );
			thumbnail.src = image.url;
			thumbnail.alt = '';
			thumbnail.width = 48;
			thumbnail.height = 48;
			preview.append( thumbnail, ' ' );
		}

		const title = box.ownerDocument.createElement( 'strong' );
		title.textContent = image.title;
		preview.append( title );
	} else {
		preview.textContent = box.dataset.same || '';
	}

	choose.textContent = image ? box.dataset.change : box.dataset.choose;
	remove.hidden = ! image;
}

/**
 * Enhances every version box: the buttons replace the number field.
 *
 * @param {Document|Element} root  Where to look.
 * @param {Function}         media `wp.media`, which makes a media library frame.
 */
export function enhanceMediaVersions( root, media ) {
	if ( typeof media !== 'function' ) {
		return;
	}

	root.querySelectorAll( '[data-sitechorus-media-version]' ).forEach(
		( box ) => {
			const field = box.querySelector(
				'[data-sitechorus-media-version-field]'
			);
			const actions = box.querySelector(
				'[data-sitechorus-media-version-actions]'
			);
			const choose = box.querySelector(
				'[data-sitechorus-media-version-choose]'
			);
			const remove = box.querySelector(
				'[data-sitechorus-media-version-remove]'
			);

			if ( ! field || ! actions || ! choose || ! remove ) {
				return;
			}

			field.hidden = true;
			actions.hidden = false;

			let frame = null;

			choose.addEventListener( 'click', () => {
				if ( ! frame ) {
					frame = media( {
						title: box.dataset.title,
						button: { text: box.dataset.use },
						library: { type: 'image' },
						multiple: false,
					} );
					frame.on( 'select', () => {
						const chosen = frame
							.state()
							.get( 'selection' )
							.first()
							.toJSON();
						showChoice( box, {
							id: chosen.id,
							title: chosen.title,
							url: thumbnailOf( chosen ),
						} );
					} );
					// The images to choose from, not WordPress's upload tab,
					// which it opens first until a person picked the library once.
					frame.on( 'open', () => {
						if ( frame.content && frame.content.mode ) {
							frame.content.mode( 'browse' );
						}
					} );
					// Back to the button that opened the library.
					frame.on( 'close', () => choose.focus() );
				}
				frame.open();
			} );

			remove.addEventListener( 'click', () => {
				showChoice( box, null );
				choose.focus();
			} );
		}
	);
}

if ( typeof document !== 'undefined' && typeof window !== 'undefined' ) {
	const start = () =>
		enhanceMediaVersions(
			document,
			window.wp && window.wp.media ? window.wp.media : null
		);

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}
