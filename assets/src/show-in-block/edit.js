import { __ } from '@wordpress/i18n';
import {
	InnerBlocks,
	InspectorControls,
	useBlockProps,
} from '@wordpress/block-editor';
import { CheckboxControl, PanelBody } from '@wordpress/components';

import { showInLabel, siteLanguages, toggleLanguage } from './languages';

export default function Edit( { attributes, setAttributes } ) {
	const chosen = attributes.editions || [];
	const languages = siteLanguages();
	const blockProps = useBlockProps();

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Languages', 'sitechorus' ) }>
					{ languages.map( ( language ) => (
						<CheckboxControl
							key={ language.id }
							__nextHasNoMarginBottom
							label={ language.name }
							checked={ chosen.includes( language.id ) }
							onChange={ ( checked ) =>
								setAttributes( {
									editions: toggleLanguage(
										chosen,
										language.id,
										checked
									),
								} )
							}
						/>
					) ) }
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<p
					className="sitechorus-show-in__label"
					style={ { opacity: 0.75, fontSize: '12px' } }
				>
					{ showInLabel( chosen, languages ) }
				</p>
				<InnerBlocks />
			</div>
		</>
	);
}
