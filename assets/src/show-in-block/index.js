/**
 * Registers the sitechorus/show-in block in the editor: a group of blocks
 * shown only on pages in the chosen languages. The stored markup is just
 * the inner blocks; the server's render callback prints them on pages in
 * those languages and leaves them out elsewhere.
 */
import { registerBlockType } from '@wordpress/blocks';
import { InnerBlocks } from '@wordpress/block-editor';

import metadata from './block.json';
import Edit from './edit';

registerBlockType( metadata.name, {
	edit: Edit,
	save: () => <InnerBlocks.Content />,
} );
