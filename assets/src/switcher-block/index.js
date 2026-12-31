/**
 * Registers the sitechorus/switcher block in the editor. The server renders
 * it (save returns null), so the editor and the site show the same markup.
 */
import { registerBlockType } from '@wordpress/blocks';

import metadata from './block.json';
import Edit from './edit';

registerBlockType( metadata.name, {
	edit: Edit,
	save: () => null,
} );
