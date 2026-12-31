/* Birkenhof editor script fixture. */
import { __, _x, _n, _nx } from '@wordpress/i18n';

const title = __( 'Garden notes', 'birkenhof' );
const label = _x( 'Read more', 'link', "birkenhof" );
const count = ( n ) => sprintf( _n( '%d bed', '%d beds', n, 'birkenhof' ), n );
const kinds = ( n ) => _nx( 'One seed', '%d seeds', n, 'packet', 'birkenhof' );
const escaped = __( 'Rain\'s coming — cover the beds', 'birkenhof' );
const template = __( `Weekly harvest`, 'birkenhof' );
// __( 'In a comment', 'birkenhof' )
const skipped = __( `Hello ${ name }`, 'birkenhof' );
const joined = __( 'Hello ' + name, 'birkenhof' );
const variable = __( text, 'birkenhof' );
const core = __( 'Save' );
