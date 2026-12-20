/**
 * Drift test for the store dispatchers: no value reaches an API path through a plain template literal
 * or string concatenation. A path value goes through apiPath (ids and slugs, default deny) and free
 * text through withQuery, so the encoding cannot be forgotten at one site (#10151).
 *
 * Kept outside admin/app/src: generate:lite copies src into Lite.
 *
 * Run: npm run test:unit
 */
import fs from 'fs';
import path from 'path';

const DIR = path.resolve( __dirname, '../src/store/dispatchers' );
const files = fs.readdirSync( DIR ).filter( ( f ) => f.endsWith( '.js' ) );

// A path-like template literal (starts with `/`) that interpolates, not tagged with apiPath.
const PLAIN_TEMPLATE = /(?<![A-Za-z])`\/[^`]*\$\{/;
// A path built by adding strings: '/funnel-analytics/' + id
const CONCATENATED = /['"`]\/[A-Za-z0-9_\-/]*['"`]\s*\+/;

describe( 'store dispatchers build API paths with apiPath and withQuery', () => {
	test.each( files )( '%s', ( file ) => {
		const text = fs
			.readFileSync( path.join( DIR, file ), 'utf8' )
			.split( '\n' )
			.filter( ( line ) => ! /^\s*(\/\/|\*|\/\*)/.test( line ) );
		const offenders = text.filter(
			( line ) => PLAIN_TEMPLATE.test( line ) || CONCATENATED.test( line )
		);
		expect( offenders ).toEqual( [] );
	} );
} );
