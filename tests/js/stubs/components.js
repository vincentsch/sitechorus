/**
 * A stand-in for @wordpress/components in the Jest tests (WordPress loads
 * the real package as `wp.components`). It renders what the real
 * components render where the tests look: a dialog with its title that
 * asks to close on Escape, buttons that honour `disabled` (links when they
 * have an address), a spinner, notices, and labelled form controls.
 */
const { createElement, forwardRef } = require( '@wordpress/element' );

function Modal( { title, onRequestClose, className, children } ) {
	return createElement(
		'div',
		{
			role: 'dialog',
			'aria-modal': 'true',
			'aria-label': title,
			className,
			onKeyDown: ( event ) => {
				if ( event.key === 'Escape' ) {
					onRequestClose();
				}
			},
		},
		createElement( 'h1', null, title ),
		children
	);
}

const Button = forwardRef( function StubButton(
	{
		variant,
		children,
		onClick,
		disabled,
		href,
		className,
		accessibleWhenDisabled,
		isDestructive,
		size,
		__next40pxDefaultSize,
		...rest
	},
	ref
) {
	const classes = [
		'components-button',
		`is-${ variant || 'default' }`,
		isDestructive ? 'is-destructive' : '',
		className || '',
	]
		.filter( Boolean )
		.join( ' ' );
	if ( href ) {
		return createElement(
			'a',
			{ ref, href, className: classes, onClick, ...rest },
			children
		);
	}
	return createElement(
		'button',
		{ ref, type: 'button', className: classes, onClick, disabled, ...rest },
		children
	);
} );

function Spinner() {
	return createElement( 'span', { className: 'components-spinner' } );
}

function Notice( { status, children } ) {
	return createElement(
		'div',
		{ className: `components-notice is-${ status }` },
		children
	);
}

/**
 * A label around a control, as the real controls render one.
 *
 * @param {string}  label   Label.
 * @param {Element} control Control.
 * @param {string}  help    Help text.
 * @return {Element} The field.
 */
function field( label, control, help ) {
	return createElement(
		'div',
		{ className: 'components-base-control' },
		createElement( 'label', null, label, control ),
		help ? createElement( 'p', { className: 'help' }, help ) : null
	);
}

function SelectControl( { label, value, options, onChange, help } ) {
	return field(
		label,
		createElement(
			'select',
			{ value, onChange: ( event ) => onChange( event.target.value ) },
			options.map( ( option ) =>
				createElement(
					'option',
					{ key: option.value, value: option.value },
					option.label
				)
			)
		),
		help
	);
}

function TextControl( { label, value, onChange, help, type = 'text' } ) {
	return field(
		label,
		createElement( 'input', {
			type,
			value,
			onChange: ( event ) => onChange( event.target.value ),
		} ),
		help
	);
}

function SearchControl( props ) {
	return TextControl( { ...props, type: 'search' } );
}

function CheckboxControl( { label, checked, onChange } ) {
	return field(
		label,
		createElement( 'input', {
			type: 'checkbox',
			checked,
			onChange: ( event ) => onChange( event.target.checked ),
		} )
	);
}

function PanelBody( { title, children } ) {
	return createElement(
		'div',
		{ className: 'components-panel__body' },
		createElement( 'h2', null, title ),
		children
	);
}

module.exports = {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	PanelBody,
	SearchControl,
	SelectControl,
	Spinner,
	TextControl,
};
