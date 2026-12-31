/**
 * The block editor's half of the binding source sitechorus/market: what a
 * bound block shows for each kind of attribute, and the details a person can
 * bind to.
 */
import {
	address,
	boundValue,
	boundValues,
	detail,
	fields,
} from '../../assets/src/market-binding/logic';

const austria = {
	edition: 'de-at',
	values: {
		country: 'AT',
		currency: 'EUR',
		units: 'metric',
		partner_tag: 'mahlgrad-at-21',
		hotline: '+49 30 1234 5678',
		shop_url: 'https://shop.example/at/',
		note: 'Tea & <b>coffee</b>',
		port: '8080',
		text_us: 'sms:+43123456',
		files: 'ftp://files.example/at/',
		sale_url: 'https://shop.example/at/[sale]',
	},
	// The server's verdict: what the page writes into a link, by key.
	links: {
		shop_url: 'https://shop.example/at/',
		text_us: 'sms:+43123456',
		files: 'ftp://files.example/at/',
	},
};

describe( 'a detail of the post language', () => {
	test( 'reads its text, and nothing for missing, empty or invalid keys', () => {
		expect( detail( austria, 'partner_tag' ) ).toBe( 'mahlgrad-at-21' );
		expect( detail( austria, 'missing' ) ).toBeUndefined();
		expect( detail( austria, '' ) ).toBeUndefined();
		expect( detail( austria, 'Partner Tag' ) ).toBeUndefined();
		expect( detail( austria, undefined ) ).toBeUndefined();
		expect( detail( { values: { empty: '' } }, 'empty' ) ).toBeUndefined();
		expect( detail( {}, 'hotline' ) ).toBeUndefined();
	} );

	test( 'does not read keys inherited from objects', () => {
		expect( detail( austria, 'constructor' ) ).toBeUndefined();
		expect( detail( austria, 'toString' ) ).toBeUndefined();
	} );
} );

describe( 'a bound attribute', () => {
	test( 'rich text is escaped, so a detail stays text', () => {
		expect(
			boundValue( austria, 'core/paragraph', 'content', {
				key: 'note',
			} )
		).toBe( 'Tea &amp; &lt;b>coffee&lt;/b>' );
		expect(
			boundValue( austria, 'core/heading', 'content', {
				key: 'hotline',
			} )
		).toBe( '+49 30 1234 5678' );
		expect(
			boundValue( austria, 'core/button', 'text', { key: 'note' } )
		).toBe( 'Tea &amp; &lt;b>coffee&lt;/b>' );
		expect(
			boundValue( austria, 'core/image', 'caption', { key: 'note' } )
		).toBe( 'Tea &amp; &lt;b>coffee&lt;/b>' );
		expect(
			boundValue( austria, 'core/list-item', 'content', {
				key: 'partner_tag',
			} )
		).toBe( 'mahlgrad-at-21' );
	} );

	test( 'an image text is answered as stored', () => {
		expect(
			boundValue( austria, 'core/image', 'alt', { key: 'note' } )
		).toBe( 'Tea & <b>coffee</b>' );
		expect(
			boundValue( austria, 'core/image', 'title', { key: 'country' } )
		).toBe( 'AT' );
	} );

	test( 'a link takes the server’s verdict on each detail', () => {
		expect(
			boundValue( austria, 'core/button', 'url', { key: 'text_us' } )
		).toBe( 'sms:+43123456' );
		expect(
			boundValue( austria, 'core/navigation-link', 'url', {
				key: 'files',
			} )
		).toBe( 'ftp://files.example/at/' );
		expect(
			boundValue( austria, 'core/button', 'url', { key: 'sale_url' } )
		).toBeUndefined();
		expect( address( austria, 'shop_url' ) ).toBe(
			'https://shop.example/at/'
		);
		expect( address( austria, 'sale_url' ) ).toBeUndefined();
		expect( address( austria, 'constructor' ) ).toBeUndefined();
		expect(
			boundValue(
				{ values: { shop_url: 'https://shop.example/at/' } },
				'core/button',
				'url',
				{ key: 'shop_url' }
			)
		).toBeUndefined();
		expect(
			boundValue(
				{
					values: { shop_url: 'https://shop.example/at/' },
					links: [],
				},
				'core/button',
				'url',
				{ key: 'shop_url' }
			)
		).toBeUndefined();
	} );

	test( 'a link takes only an address', () => {
		expect(
			boundValue( austria, 'core/button', 'url', { key: 'shop_url' } )
		).toBe( 'https://shop.example/at/' );
		expect(
			boundValue( austria, 'core/navigation-link', 'url', {
				key: 'shop_url',
			} )
		).toBe( 'https://shop.example/at/' );
		expect(
			boundValue( austria, 'core/button', 'url', { key: 'partner_tag' } )
		).toBeUndefined();
		expect(
			boundValue( austria, 'core/image', 'url', { key: 'hotline' } )
		).toBeUndefined();
		expect(
			boundValue(
				{
					values: { link: 'javascript:alert(1)' },
					links: { other: 'https://shop.example/' },
				},
				'core/button',
				'url',
				{ key: 'link' }
			)
		).toBeUndefined();
	} );

	test( 'attributes that take no market detail keep the block’s own', () => {
		expect(
			boundValue( austria, 'core/image', 'id', { key: 'port' } )
		).toBeUndefined();
		expect(
			boundValue( austria, 'core/button', 'linkTarget', {
				key: 'partner_tag',
			} )
		).toBeUndefined();
		expect(
			boundValue( austria, 'core/post-date', 'datetime', {
				key: 'partner_tag',
			} )
		).toBeUndefined();
		expect(
			boundValue( austria, 'my/block', 'content', { key: 'hotline' } )
		).toBeUndefined();
	} );

	test( 'only attributes with a value are answered', () => {
		expect(
			boundValues( austria, 'core/button', {
				text: { source: 'sitechorus/market', args: { key: 'hotline' } },
				url: { source: 'sitechorus/market', args: { key: 'missing' } },
			} )
		).toEqual( { text: '+49 30 1234 5678' } );
		expect( boundValues( austria, 'core/button', undefined ) ).toEqual(
			{}
		);
	} );
} );

describe( 'the details a block can be bound to', () => {
	test( 'are the keys of the post language', () => {
		expect( fields( austria ).map( ( field ) => field.args.key ) ).toEqual(
			[
				'country',
				'currency',
				'units',
				'partner_tag',
				'hotline',
				'shop_url',
				'note',
				'port',
				'text_us',
				'files',
				'sale_url',
			]
		);
		expect( fields( austria )[ 0 ] ).toEqual( {
			label: 'country',
			args: { key: 'country' },
			type: 'string',
		} );
	} );

	test( 'are none on a site without market details', () => {
		expect( fields( { values: {} } ) ).toEqual( [] );
		expect( fields( undefined ) ).toEqual( [] );
	} );
} );
