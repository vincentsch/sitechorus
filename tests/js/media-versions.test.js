/**
 * "Image for … pages" in a media file's Languages box with JavaScript: the
 * buttons replace the number field, "Choose another image" opens the media
 * library and writes the chosen image into the field the box posts, and
 * "Remove" goes back to the same image.
 */
import {
	enhanceMediaVersions,
	showChoice,
	thumbnailOf,
} from '../../assets/src/media-versions';

const BOX = ( value, shown ) => `
<div class="sc-media-version" data-sitechorus-media-version data-title="Image for English pages" data-use="Use this image" data-change="Change" data-choose="Choose another image" data-same="The same image">
<p class="sc-label">Image for English pages</p>
<p data-sitechorus-media-version-preview aria-live="polite">${ shown }</p>
<p data-sitechorus-media-version-actions hidden><button type="button" data-sitechorus-media-version-choose>${
	value ? 'Change' : 'Choose another image'
}</button> <button type="button" data-sitechorus-media-version-remove${
	value ? '' : ' hidden'
}>Remove</button></p>
<p data-sitechorus-media-version-field><label for="v">ID of the image to show</label><input type="number" id="v" name="sitechorus_media_versions[en]" value="${ value }" data-sitechorus-media-version-id /></p>
</div>`;

/**
 * A stand-in for `wp.media` that remembers its frames and lets a test pick
 * an image.
 *
 * @return {Function} The factory, with `frames`.
 */
function fakeMedia() {
	const frames = [];
	const media = ( options ) => {
		const handlers = {};
		const frame = {
			options,
			opened: 0,
			chosen: null,
			mode: 'upload',
			content: {
				mode: ( mode ) => {
					frame.mode = mode;
				},
			},
			on: ( event, handler ) => {
				handlers[ event ] = handler;
			},
			open: () => {
				frame.opened += 1;
				frame.mode = 'upload';
				handlers.open();
			},
			state: () => ( {
				get: () => ( {
					first: () => ( { toJSON: () => frame.chosen } ),
				} ),
			} ),
			choose: ( image ) => {
				frame.chosen = image;
				handlers.select();
				handlers.close();
			},
		};
		frames.push( frame );
		return frame;
	};
	media.frames = frames;
	return media;
}

describe( 'image versions in the Languages box', () => {
	test( 'the buttons replace the number field, and nothing changes without the media library', () => {
		document.body.innerHTML = BOX( '', 'The same image' );
		enhanceMediaVersions( document, null );
		expect(
			document.querySelector( '[data-sitechorus-media-version-field]' )
				.hidden
		).toBe( false );

		enhanceMediaVersions( document, fakeMedia() );
		expect(
			document.querySelector( '[data-sitechorus-media-version-field]' )
				.hidden
		).toBe( true );
		expect(
			document.querySelector( '[data-sitechorus-media-version-actions]' )
				.hidden
		).toBe( false );
	} );

	test( 'choosing an image writes its ID, shows it and offers Change and Remove', () => {
		document.body.innerHTML = BOX( '', 'The same image' );
		const media = fakeMedia();
		enhanceMediaVersions( document, media );

		const choose = document.querySelector(
			'[data-sitechorus-media-version-choose]'
		);
		choose.click();

		expect( media.frames ).toHaveLength( 1 );
		expect( media.frames[ 0 ].options ).toEqual( {
			title: 'Image for English pages',
			button: { text: 'Use this image' },
			library: { type: 'image' },
			multiple: false,
		} );
		expect( media.frames[ 0 ].opened ).toBe( 1 );
		expect( media.frames[ 0 ].mode ).toBe( 'browse' );

		media.frames[ 0 ].choose( {
			id: 58,
			title: 'Logo <English>',
			url: 'https://example.test/logo-en.png',
			sizes: {
				thumbnail: { url: 'https://example.test/logo-en-150x150.png' },
			},
		} );

		expect( document.querySelector( '#v' ).value ).toBe( '58' );
		const preview = document.querySelector(
			'[data-sitechorus-media-version-preview]'
		);
		expect( preview.querySelector( 'strong' ).textContent ).toBe(
			'Logo <English>'
		);
		expect( preview.querySelector( 'img' ).getAttribute( 'src' ) ).toBe(
			'https://example.test/logo-en-150x150.png'
		);
		expect( preview.innerHTML ).not.toContain( '<English>' );
		expect( choose.textContent ).toBe( 'Change' );
		expect(
			document.querySelector( '[data-sitechorus-media-version-remove]' )
				.hidden
		).toBe( false );
		expect( document.activeElement ).toBe( choose );

		// The library opens again from the same frame.
		choose.click();
		expect( media.frames ).toHaveLength( 1 );
		expect( media.frames[ 0 ].opened ).toBe( 2 );
	} );

	test( 'Remove goes back to the same image and empties the field', () => {
		document.body.innerHTML = BOX( '58', '<strong>Logo</strong>' );
		enhanceMediaVersions( document, fakeMedia() );

		const remove = document.querySelector(
			'[data-sitechorus-media-version-remove]'
		);
		remove.click();

		expect( document.querySelector( '#v' ).value ).toBe( '' );
		expect(
			document.querySelector( '[data-sitechorus-media-version-preview]' )
				.textContent
		).toBe( 'The same image' );
		expect(
			document.querySelector( '[data-sitechorus-media-version-choose]' )
				.textContent
		).toBe( 'Choose another image' );
		expect( remove.hidden ).toBe( true );
		expect( document.activeElement ).toBe(
			document.querySelector( '[data-sitechorus-media-version-choose]' )
		);
	} );

	test( 'the thumbnail falls back to the medium size and the file', () => {
		expect(
			thumbnailOf( { url: 'a.png', sizes: { medium: { url: 'm.png' } } } )
		).toBe( 'm.png' );
		expect( thumbnailOf( { url: 'a.png' } ) ).toBe( 'a.png' );
		expect( thumbnailOf( null ) ).toBe( '' );

		document.body.innerHTML = BOX( '', 'The same image' );
		showChoice(
			document.querySelector( '[data-sitechorus-media-version]' ),
			{
				id: 7,
				title: 'Without a file',
				url: '',
			}
		);
		expect( document.querySelector( 'img' ) ).toBeNull();
		expect( document.querySelector( '#v' ).value ).toBe( '7' );
	} );
} );
