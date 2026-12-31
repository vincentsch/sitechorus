import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, SelectControl, ToggleControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';

export default function Edit( { attributes, setAttributes } ) {
	const { layout, names, flags, current, missing } = attributes;
	const blockProps = useBlockProps();

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Switcher', 'sitechorus' ) }>
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Layout', 'sitechorus' ) }
						value={ layout }
						options={ [
							{
								label: __( 'List', 'sitechorus' ),
								value: 'list',
							},
							{
								label: __( 'Dropdown', 'sitechorus' ),
								value: 'dropdown',
							},
							{
								label: __(
									'Other languages only',
									'sitechorus'
								),
								value: 'links',
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { layout: value } )
						}
					/>
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Names', 'sitechorus' ) }
						value={ names }
						options={ [
							{
								label: __(
									'In their own language',
									'sitechorus'
								),
								value: 'native',
							},
							{
								label: __(
									"In the page's language",
									'sitechorus'
								),
								value: 'translated',
							},
							{
								label: __( 'Language codes', 'sitechorus' ),
								value: 'code',
							},
							{
								label: __(
									'Title of the page in that language',
									'sitechorus'
								),
								value: 'title',
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { names: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show flags', 'sitechorus' ) }
						checked={ flags === 'on' }
						onChange={ ( checked ) =>
							setAttributes( { flags: checked ? 'on' : 'off' } )
						}
					/>
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Current language', 'sitechorus' ) }
						value={ current }
						options={ [
							{
								label: __( 'Show it', 'sitechorus' ),
								value: 'show',
							},
							{
								label: __( 'Hide it', 'sitechorus' ),
								value: 'hide',
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { current: value } )
						}
					/>
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __(
							'When a page is not translated',
							'sitechorus'
						) }
						value={ missing }
						options={ [
							{
								label: __(
									"Link to that language's home page",
									'sitechorus'
								),
								value: 'home',
							},
							{
								label: __(
									'Show the language greyed out',
									'sitechorus'
								),
								value: 'disabled',
							},
							{
								label: __(
									'Leave the language out',
									'sitechorus'
								),
								value: 'hide',
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { missing: value } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<ServerSideRender
					block="sitechorus/switcher"
					attributes={ attributes }
					skipBlockSupportAttributes
				/>
			</div>
		</>
	);
}
