/**
 * Unit tests for the API path guard (isSafeApiPath), the path builders (apiPath, withQuery,
 * parsePositiveInt, sanitizePath) and the route pattern parser.
 *
 * Kept outside admin/app/src: generate:lite copies src into Lite and lints it
 * with jest's globals undefined.
 *
 * Run: npm run test:unit
 */
import fs from 'fs';
import path from 'path';
import {
	apiPath,
	CATEGORY_TYPES,
	EXPORT_TYPES,
	getApiPath,
	IMPORT_API_PREFIXES,
	InvalidPathValueError,
	isBlockedApiPath,
	isSafeApiPath,
	isSameOriginTarget,
	parseCategoryType,
	parseExportType,
	parseImportApiPrefix,
	parsePositiveInt,
	parseStepTab,
	parseStepType,
	pathEnum,
	pathId,
	pathIdOrNew,
	pathSlug,
	STEP_TABS,
	STEP_TYPES,
	withQuery,
} from '../src/utils/api-path';
import { sanitizePath } from '../src/packages/navigation/history';
import { parseRoutePattern } from '../src/utils/route-guard';

// route-guard renders this component; the tests only parse patterns.
jest.mock( '../src/components/error-404-component', () => () => null );

describe( 'isSafeApiPath', () => {
	test.each( [
		[ 'funnelkit-app/funnels/12/settings' ],
		[ 'funnelkit-app/funnels/12/' ],
		[
			'funnelkit-app/funnel-analytics/global/contacts?s=john%20doe&limit=5',
		],
		[ 'funnelkit-app/funnels?s=john doe&limit=5&offset=0' ],
		[ 'funnelkit-app/funnels?s=100%25' ],
		[ 'funnelkit-app/funnels?s=100%' ],
		[ 'funnelkit-app/funnels?s=a%23b' ],
		[
			'funnelkit-app/funnel-analytics/global/contacts?s=a+b&filters=%5B%7B%22a%22%3A1%7D%5D',
		],
		[ 'funnelkit-app/funnels/export/?ids=1,2,3' ],
		[ 'funnelkit-app/funnels?filters={"a":[1,2]}&funnel_id=3' ],
		[ 'funnelkit-app/funnel-checkout/12/form_fields?payment_method=cod' ],
		[ 'funnelkit-app/funnels?payment_method[]=cod&orderby=date' ],
		[ 'funnelkit-app/funnel-bump/save-state/12?funnel_id=3' ],
		[
			'funnelkit-app/funnels/activate-plugin/?slug=cart-for-woocommerce&init=cart-for-woocommerce%2Fplugin.php',
		],
		[ 'https://example.com/wp-json/funnelkit-app/funnels/12' ],
		[ '/wc/v3/products/attributes/5/terms' ],
	] )( 'allows %s', ( path ) => {
		expect( isSafeApiPath( path ) ).toBe( true );
	} );

	test.each( [
		[ 'funnelkit-app/funnels/12&rest_route=/wp/v2/users' ],
		[ 'funnelkit-app/funnels/12?rest_route=/wp/v2/users' ],
		[ 'funnelkit-app/funnels/12?a=1&_method=DELETE' ],
		[ 'funnelkit-app/funnels/12?x=1&_method%00junk=POST' ],
		[ 'funnelkit-app/funnels/12?rest_route%00=/wp/v2/users' ],
		[ 'funnelkit-app/funnels/12?%20_method=POST' ],
		[ 'funnelkit-app/funnels/12?%20rest_route=/wp/v2/users' ],
		[ 'funnelkit-app/funnels/12?a=1&rest.route=/x' ],
		[ 'funnelkit-app/funnels/12?a=1&%5Fmethod=PUT' ],
		[ 'funnelkit-app/funnels/12?a=1&%255Fmethod=PUT' ],
		[ 'funnelkit-app/funnels/12?a=1?b=2' ],
		[ 'funnelkit-app/funnels/12#x' ],
		[ 'funnelkit-app/funnels/../users' ],
		[ 'funnelkit-app/funnels/./12' ],
		[ 'funnelkit-app/funnels/%2e%2e/users' ],
		[ 'funnelkit-app/funnels/%252e%252e/users' ],
		[ 'funnelkit-app/funnels//12' ],
		[ 'funnelkit-app/funnels/12%2fusers' ],
		[ 'funnelkit-app/funnels/12%2Fusers' ],
		[ 'funnelkit-app/funnels/12%5cusers' ],
		[ 'funnelkit-app/funnels/12%252fusers' ],
		[ 'funnelkit-app/funnels/12%25252fusers' ],
		[ 'funnelkit-app/funnels/..%2fusers' ],
		[ 'funnelkit-app/funnels/12\\users' ],
		[ 'funnelkit-app/funnels/12 /users' ],
		[ 'funnelkit-app/funnels/12\n/users' ],
		[ 'funnelkit-app/funnels/12/<script>' ],
		[ 'funnelkit-app/funnels?a b=1' ],
		[ 42 ],
		[ null ],
	] )( 'blocks %j', ( path ) => {
		expect( isSafeApiPath( path ) ).toBe( false );
	} );
} );

describe( 'isSafeApiPath bracketed keys and malformed escapes (#10151)', () => {
	test.each( [
		[ 'funnelkit-app/funnels?rest_route]=/wp/v2/users' ],
		[ 'funnelkit-app/funnels?x=1&_met]hod=POST' ],
		[ 'funnelkit-app/funnels?rest_route[]=/wp/v2/users' ],
		[ 'funnelkit-app/funnels?_method[x]=POST' ],
		[ 'funnelkit-app/funnels?rest%5Froute]=/wp/v2/users' ],
		[ 'funnelkit-app/funnels?x=1&rest%5Froute=/wp/v2/users&y=%zz' ],
		[ 'funnelkit-app/funnels?%zz=1' ],
		[ 'funnelkit-app/funnels?rest_r%zzoute=1' ],
	] )( 'blocks %s', ( path ) => {
		expect( isSafeApiPath( path ) ).toBe( false );
	} );

	test.each( [
		[ 'funnelkit-app/funnels?s=100%zz&limit=5' ],
		[ 'funnelkit-app/funnels?payment_method[]=cod' ],
		[ 'funnelkit-app/funnels?restaurant=1&method=2' ],
	] )( 'still allows %s', ( path ) => {
		expect( isSafeApiPath( path ) ).toBe( true );
	} );
} );

describe( 'apiPath', () => {
	test( 'keeps the static text and accepts ids, slugs and `new`', () => {
		expect( apiPath`/funnels/${ 12 }/steps` ).toBe( '/funnels/12/steps' );
		expect( apiPath`/funnels/${ '12' }/steps` ).toBe( '/funnels/12/steps' );
		expect( apiPath`/funnel-${ 'wc_checkout' }/${ 'new' }` ).toBe(
			'/funnel-wc_checkout/new'
		);
		expect( apiPath`/x/${ 'optin-confirmation' }/` ).toBe(
			'/x/optin-confirmation/'
		);
		expect( apiPath`/static` ).toBe( '/static' );
	} );

	// Default deny: nothing that is not an id or a slug becomes a path value, so no site is "encode only".
	test.each( [
		[ '..' ],
		[ '.' ],
		[ '12&rest_route=/wp/v2/users' ],
		[ '12?x=1' ],
		[ '12#' ],
		[ '12 13' ],
		[ '../x' ],
		[ '12/13' ],
		[ '12\\13' ],
		[ '12%2f13' ],
		[ '%252e%252e' ],
		[ 'a.b' ],
		[ 'a:b' ],
		[ '\u00e9' ],
		[ '' ],
		[ null ],
		[ undefined ],
		[ 0 ],
		[ -1 ],
		[ 1.5 ],
		[ NaN ],
		[ Infinity ],
		[ {} ],
		[ [ 12 ] ],
		[ true ],
		[ { toString: () => '12' } ],
	] )( 'refuses the value %p with invalid_request_path', ( value ) => {
		let error;
		try {
			apiPath`/funnels/${ value }`;
		} catch ( e ) {
			error = e;
		}
		expect( error ).toBeInstanceOf( InvalidPathValueError );
		expect( error.code ).toBe( 'invalid_request_path' );
		expect( error.status ).toBe( 400 );
		expect( error.data.status ).toBe( 400 );
	} );

	test( 'refuses a bad value in any position', () => {
		expect( () => apiPath`/a/${ 12 }/${ '..' }` ).toThrow(
			InvalidPathValueError
		);
		expect( () => apiPath`/a/${ '' }/${ 12 }` ).toThrow(
			InvalidPathValueError
		);
	} );
} );

describe( 'pathId / pathIdOrNew / pathEnum / pathSlug', () => {
	test( 'pathId returns the canonical id string', () => {
		expect( pathId( 12 ) ).toBe( '12' );
		expect( pathId( '007' ) ).toBe( '7' );
		[
			0,
			'0',
			'',
			'new',
			'12abc',
			'12/1',
			null,
			undefined,
			{},
			1.5,
		].forEach( ( value ) => {
			expect( () => pathId( value ) ).toThrow( InvalidPathValueError );
		} );
	} );

	test( 'pathIdOrNew lets `new` through only', () => {
		expect( pathIdOrNew( 'new' ) ).toBe( 'new' );
		expect( pathIdOrNew( '5' ) ).toBe( '5' );
		expect( () => pathIdOrNew( 'New' ) ).toThrow( InvalidPathValueError );
		expect( () => pathIdOrNew( 'newer' ) ).toThrow( InvalidPathValueError );
	} );

	test( 'pathEnum accepts a listed value only', () => {
		expect( pathEnum( 'a', [ 'a', 'b' ] ) ).toBe( 'a' );
		[ 'c', 'A', '', null, 1, [ 'a' ] ].forEach( ( value ) => {
			expect( () => pathEnum( value, [ 'a', 'b' ] ) ).toThrow(
				InvalidPathValueError
			);
		} );
	} );

	test( 'pathSlug accepts letters, digits, _ and - up to 64', () => {
		expect( pathSlug( 'wc_checkout-2' ) ).toBe( 'wc_checkout-2' );
		expect( pathSlug( 'a'.repeat( 64 ) ) ).toBe( 'a'.repeat( 64 ) );
		[
			'a'.repeat( 65 ),
			'',
			'a.b',
			'a b',
			'a/b',
			'..',
			'a?b',
			null,
			5,
		].forEach( ( value ) => {
			expect( () => pathSlug( value ) ).toThrow( InvalidPathValueError );
		} );
	} );
} );

describe( 'known value lists', () => {
	test( 'parseExportType, parseCategoryType, parseStepTab, parseImportApiPrefix', () => {
		expect( parseExportType( 'orders' ) ).toBe( 'orders' );
		expect( parseExportType( 'cart-conversions' ) ).toBe(
			'cart-conversions'
		);
		expect( parseExportType( 'orders/../x' ) ).toBeNull();
		expect( parseCategoryType( 'funnels' ) ).toBe( 'funnels' );
		expect( parseCategoryType( 'funnels?x=1' ) ).toBeNull();
		expect( parseStepTab( 'optimizations' ) ).toBe( 'optimizations' );
		expect( parseStepTab( 'design/../x' ) ).toBeNull();
		expect( parseStepTab( undefined ) ).toBeNull();
		expect( parseImportApiPrefix( 'store-checkout' ) ).toBe(
			'store-checkout'
		);
		expect( parseImportApiPrefix( 'funnels/1' ) ).toBeNull();
	} );

	test( 'every listed value is a plain slug, so apiPath takes it', () => {
		[
			...STEP_TYPES,
			...STEP_TABS,
			...EXPORT_TYPES,
			...CATEGORY_TYPES,
			...IMPORT_API_PREFIXES,
		].forEach( ( value ) => {
			expect( () => apiPath`/x/${ value }` ).not.toThrow();
		} );
	} );
} );

describe( 'isSameOriginTarget (FB-03)', () => {
	const page = 'https://shop.example';
	const root = 'https://shop.example/wp-json/';

	test.each( [
		[ 'funnelkit-app/funnels/12' ],
		[ '/funnelkit-app/funnels/12?x=1' ],
		[ 'https://shop.example/wp-json/funnelkit-app/x' ],
	] )( 'allows %s', ( target ) => {
		expect( isSameOriginTarget( target, page, root ) ).toBe( true );
	} );

	test.each( [
		[ 'https://evil.example/x' ],
		[ '//evil.example/x' ],
		[ '\\\\evil.example\\x' ],
		[ '/\\evil.example/x' ],
		[ 'http://shop.example/x' ],
		[ 'https://shop.example.evil.example/x' ],
		[ 'https://shop.example@evil.example/x' ],
		[ 'javascript:alert(1)' ],
		[ 'data:text/html,x' ],
		[ null ],
		[ undefined ],
		[ 12 ],
	] )( 'refuses %p', ( target ) => {
		expect( isSameOriginTarget( target, page, root ) ).toBe( false );
	} );

	test( 'allows the REST root origin when it is not the page origin', () => {
		expect(
			isSameOriginTarget(
				'https://www.shop.example/wp-json/a',
				page,
				'https://www.shop.example/wp-json/'
			)
		).toBe( true );
		expect(
			isSameOriginTarget( 'https://evil.example/wp-json/a', page, root )
		).toBe( false );
	} );
} );

describe( 'withQuery', () => {
	test( 'appends encoded params and skips null and undefined', () => {
		expect(
			withQuery( '/funnels', { s: 'a b&c', n: null, u: undefined } )
		).toBe( '/funnels?s=a+b%26c' );
		expect( withQuery( '/funnels', {} ) ).toBe( '/funnels' );
	} );

	test( 'joins arrays with commas and extends an existing query', () => {
		expect( withQuery( '/funnels?a=1', { ids: [ 1, 2, 3 ] } ) ).toBe(
			'/funnels?a=1&ids=1%2C2%2C3'
		);
	} );

	test( 'a value cannot add a routing key', () => {
		const path = withQuery( '/funnels', {
			s: 'x&rest_route=/wp/v2/users',
		} );
		expect( path ).not.toMatch( /&rest_route/ );
		// The `&` stays encoded: the server reads `s` once and nothing decodes a value again.
		expect( path ).toBe( '/funnels?s=x%26rest_route%3D%2Fwp%2Fv2%2Fusers' );
		expect( isSafeApiPath( `funnelkit-app${ path }` ) ).toBe( true );
	} );
} );

describe( 'getApiPath', () => {
	let consoleError;
	beforeEach( () => {
		consoleError = jest
			.spyOn( console, 'error' )
			.mockImplementation( () => {} );
	} );
	afterEach( () => consoleError.mockRestore() );

	test( 'prefixes a safe path', () => {
		expect( getApiPath( '/funnels/12' ) ).toBe(
			'funnelkit-app/funnels/12'
		);
	} );

	test( 'replaces an unsafe path with a path the guard rejects', () => {
		const blocked = getApiPath( '/funnels/12&rest_route=/wp/v2/users' );
		expect( isSafeApiPath( blocked ) ).toBe( false );
	} );
} );

describe( 'parsePositiveInt', () => {
	test.each( [
		[ 12, 12 ],
		[ '12', 12 ],
		[ '007', 7 ],
	] )( 'accepts %j', ( value, expected ) => {
		expect( parsePositiveInt( value ) ).toBe( expected );
	} );

	test.each( [
		[ 0 ],
		[ '0' ],
		[ -1 ],
		[ 1.5 ],
		[ '12abc' ],
		[ '12?x=1' ],
		[ '12%2f' ],
		[ ' 12' ],
		[ '' ],
		[ null ],
		[ undefined ],
		[ {} ],
		[ [ 12 ] ],
		[ '9007199254740993' ],
		[ NaN ],
	] )( 'rejects %j', ( value ) => {
		expect( parsePositiveInt( value ) ).toBeUndefined();
	} );
} );

describe( 'sanitizePath', () => {
	test( 'keeps a plain router path', () => {
		expect( sanitizePath( '/funnels/12/settings' ) ).toBe(
			'/funnels/12/settings'
		);
	} );

	test( 'never returns a path that can reach another route', () => {
		[
			'/funnels/12&rest_route=/wp/v2/users',
			'/funnels/12?rest_route=/wp/v2/users',
			'/funnels/../users',
			'//evil.example',
			'/funnels/%2e%2e/users',
		].forEach( ( input ) => {
			expect( sanitizePath( input ) ).toBe( '/' );
		} );
		expect( sanitizePath( [ '/funnels' ] ) ).toBe( '/' );
	} );
} );

describe( 'parseRoutePattern', () => {
	test( 'splits a constraint out of the path', () => {
		const { path, rules } = parseRoutePattern(
			'/funnel-optin/:stepId([0-9]+)/settings'
		);
		expect( path ).toBe( '/funnel-optin/:stepId/settings' );
		expect( rules.stepId.test( '12' ) ).toBe( true );
		expect( rules.stepId.test( '12?' ) ).toBe( false );
		expect( rules.stepId.test( 'a12' ) ).toBe( false );
	} );

	test( 'keeps optional parameters and parameters without a constraint', () => {
		const { path, rules } = parseRoutePattern( '/funnels/:id/:tab?' );
		expect( path ).toBe( '/funnels/:id/:tab?' );
		expect( rules ).toEqual( {} );
		expect( parseRoutePattern( '/x/:id([0-9]+)?' ).path ).toBe( '/x/:id?' );
	} );

	test( 'accepts digits and underscores in parameter names', () => {
		const { path, rules } = parseRoutePattern(
			'/steps/:step_id2([0-9]+)/:tab_1'
		);
		expect( path ).toBe( '/steps/:step_id2/:tab_1' );
		expect( Object.keys( rules ) ).toEqual( [ 'step_id2' ] );
	} );

	test( 'anchors the constraint to the whole value', () => {
		const { rules } = parseRoutePattern( '/x/:id(a|b)' );
		expect( rules.id.test( 'a' ) ).toBe( true );
		expect( rules.id.test( 'ab' ) ).toBe( false );
	} );
} );

describe( 'parseStepType', () => {
	test.each( [
		[ 'checkout' ],
		[ 'wc_checkout' ],
		[ 'offer' ],
		[ 'bump' ],
		[ 'wc_upsells' ],
		[ 'optin-confirmation' ],
	] )( 'returns %s', ( type ) => {
		expect( parseStepType( type ) ).toBe( type );
	} );

	test.each( [
		[ '' ],
		[ 'checkout/../../x' ],
		[ 'checkout?rest_route=/wp/v2/users' ],
		[ 'checkout#' ],
		[ 'Checkout' ],
		[ '..' ],
		[ 'unknown' ],
		[ null ],
		[ undefined ],
		[ 12 ],
		[ [ 'checkout' ] ],
		[ { toString: () => 'checkout' } ],
	] )( 'rejects %p', ( type ) => {
		expect( parseStepType( type ) ).toBeNull();
	} );
} );

// Drift guards: a value an admin screen sends into a REST path must be on the list that guards the path,
// or the screen does nothing (the export buttons did, when `utms` and `referrers` were not listed).
const SRC = path.resolve( __dirname, '../src' );
const sourceFiles = ( dir = SRC ) =>
	fs.readdirSync( dir, { withFileTypes: true } ).flatMap( ( entry ) => {
		const full = path.join( dir, entry.name );
		if ( entry.isDirectory() ) {
			return sourceFiles( full );
		}
		return /\.js$/.test( entry.name ) ? [ full ] : [];
	} );
const collect = ( regex, group = 1 ) => {
	const found = new Set();
	sourceFiles().forEach( ( file ) => {
		const text = fs.readFileSync( file, 'utf8' );
		for ( const match of text.matchAll( regex ) ) {
			found.add( match[ group ] );
		}
	} );
	return [ ...found ];
};

describe( 'allow-lists cover every call site', () => {
	test( 'every <BWFExport type> literal is an export type', () => {
		const used = collect( /<BWFExport[^>]*?\btype=\{?\s*['"]([^'"]+)['"]/g );
		expect( used.length ).toBeGreaterThanOrEqual( 6 );
		used.forEach( ( type ) => expect( EXPORT_TYPES ).toContain( type ) );
	} );

	test( 'every export type used has a REST route in the PHP controller', () => {
		const php = fs.readFileSync(
			path.resolve( __dirname, '../../../includes/class-wffn-rest-import-export.php' ),
			'utf8'
		);
		const routed = [ ...php.matchAll( /\/([a-z-]+)\/export\/add'/g ) ].map(
			( m ) => m[ 1 ]
		);
		[ 'orders', 'contact', 'leads', 'utms', 'referrers' ].forEach( ( type ) =>
			expect( routed ).toContain( type )
		);
	} );

	test( 'every /funnel-<type>/ step route is a step type', () => {
		const used = collect( /['"`]\/funnel-([a-z][a-z-]*)\/:/g );
		expect( used.length ).toBeGreaterThanOrEqual( 8 );
		used.forEach( ( type ) => expect( STEP_TYPES ).toContain( type ) );
	} );

	test( 'every getStepSlug / getStepPath step type is a step type', () => {
		// The step types the funnel canvas and step lists switch on.
		const used = collect( /\btype === '(wc_[a-z_]+|landing|optin|optin_ty|offer|bump|upsell)'/g );
		used.filter( ( type ) => type !== 'wc_bump' ).forEach( ( type ) =>
			expect( STEP_TYPES ).toContain( type )
		);
	} );

	test( 'every fetchStep tab literal is a step tab', () => {
		const used = collect( /fetchStep\(\s*[A-Za-z']+,\s*stepId,\s*'([a-z]+)'/g );
		used.forEach( ( tab ) => expect( STEP_TABS ).toContain( tab ) );
	} );

	test( 'every useCategories / importApiPrefix literal is on its list', () => {
		const categories = collect( /useCategories\([^{]*\{\s*type:\s*'([^']+)'/g );
		expect( categories.length ).toBeGreaterThanOrEqual( 1 );
		categories.forEach( ( type ) => expect( CATEGORY_TYPES ).toContain( type ) );
		const prefixes = collect( /\bimportApiPrefix=\{[^}]*?'([a-z-]+)'/g );
		expect( prefixes.length ).toBeGreaterThanOrEqual( 1 );
		prefixes.forEach( ( prefix ) =>
			expect( IMPORT_API_PREFIXES ).toContain( prefix )
		);
	} );
} );

describe( 'query values are free text, keys are checked (#10151)', () => {
	const legit = [
		'/funnels?s=Tom%20%26%20Jerry%20100%25',
		'/funnels?s=R%26D%2050%25',
		'/funnels?s=Tom+%26+Jerry+100%25',
		'/funnels?s=100%',
		'/funnels?s=a%3Db',
		'/funnels?s=a+b',
		'/funnels?s=%23tag',
		'/funnels?s=%22quoted%22%20it%27s',
		'/funnels?s=caf%C3%A9%20%E2%9C%93',
		'/funnels?s=x%26rest_route%3D%2Fwp%2Fv2%2Fusers',
		'/funnels?s=x%26_method%3DPOST',
		'/funnels?s=%2526rest_route%253D1',
		'/funnels?s=a%26b&limit=5&page_no=1',
		'/funnels?s=%E0%A4%A',
	];
	test.each( legit )( 'passes %s', ( p ) => {
		expect( isBlockedApiPath( `funnelkit-app${ p }` ) ).toBe( false );
		expect( isSafeApiPath( `funnelkit-app${ p }` ) ).toBe( true );
	} );

	const refused = [
		'/funnels?rest_route=/wp/v2/users',
		'/funnels?s=1&rest_route=/wp/v2/users',
		'/funnels?s=1&_method=POST',
		'/funnels?s=1&%72est_route=1',
		'/funnels?s=1&rest%5Froute=1',
		'/funnels?s=1&rest%255Froute=1',
		'/funnels?s=1&rest.route=1',
		'/funnels?s=1&rest+route=1',
		'/funnels?s=1&_met]hod=1',
		'/funnels?s=1&rest_route[]=1',
		'/funnels?s=1&_method[x]=PUT',
		'/funnels?s=1&_method%5B%5D=PUT',
		'/funnels?s=1&%5Fmethod=POST',
		'/funnels?s=1&_method%00x=POST',
		'/funnels?s=1&rest_route%=1',
		'/funnels?s=1&%ZZ=1',
		'/funnels?a%26rest_route%3D1=x',
		'/funnels?a%2526_method%253DPOST=x',
		'/funnels/1%3Frest_route%3D/wp/v2/users',
		'/funnels/1%253Frest_route%253D1',
		'/funnels/1%3Fx%3D1%26_method%3DPOST',
		'/funnels/1%253Fx%253D1%2526rest_route%253D1',
	];
	test.each( refused )( 'refuses %s', ( p ) => {
		expect( isSafeApiPath( `funnelkit-app${ p }` ) ).toBe( false );
	} );

	test( 'a decoded & in a value never forms a pair', () => {
		expect(
			isBlockedApiPath( 'funnelkit-app/funnels?s=1%26rest_route%3D1' )
		).toBe( false );
		expect(
			isBlockedApiPath( 'funnelkit-app/funnels?s=1&rest_route=1' )
		).toBe( true );
	} );
} );

// The 3.19.0.4 quick-fix line (merged into master) guarded request paths with a separate, simpler
// check. isSafeApiPath replaces it, so every case that check was tested with must still hold here.
const quickGuardBlocked = [
	'/funnels/1?rest_route=/wp/v2/users&_method=POST',
	'/funnels/1&rest_route=/wp/v2/users&_method=POST',
	'/funnels/1&_method=POST',
	'/funnels/1=x',
	'/funnels/1%26rest_route%3D/wp/v2/users',
	'/funnels/1%2526rest_route%253D/wp/v2/users',
	'/funnels/1%3Frest_route=/wp/v2/users',
	'/funnels/1?x=1&REST_ROUTE=/wp/v2/users',
	'/funnels/1?x=1&rest-route=/wp/v2/users',
	'/funnels/1?x=1&%72est_route=/wp/v2/users',
	'/funnels/1?x=1&%255fmethod=POST',
	'/funnels/1?a=b&_method=DELETE',
	'/funnels/1?x=1&_method%00junk=POST',
	'/funnels/1?rest_route%00=/wp/v2/users',
	'/funnels/1?%20_method=POST',
	'/funnels/1?%20rest_route=/wp/v2/users',
	'/funnels/1?x=1& rest_route=/wp/v2/users',
	'/funnels/1?a=b?c=d',
	'/funnels/../../wp/v2/users',
	'/funnels/%2e%2e/users',
	'/funnels/%252e%252e/users',
	'/funnels/1/./analytics',
	'/funnels/1%2f..%2fusers',
	'/funnels/1%2Fusers',
	'/funnels/1%252fusers',
	'/funnels/1%5cusers',
	'/funnels/1%5Cusers',
	'/funnels/1%255Cusers',
	'/funnels/1\\users',
	'/funnels/1#frag',
	'/funnels/1%23frag',
	'/funnels/1\nHost: x',
];
const quickGuardAllowed = [
	'/funnels/1',
	'/funnels/1/analytics',
	'/funnels?search=red%20shoes',
	'/funnels?search=red shoes&page=2',
	'/funnels?search=100%25',
	'/funnels?search=a%23b',
	'/funnels?search=a%26b',
	'/funnels?search=a%3Db',
	'/orders?payment_method=stripe&per_page=20',
	'/orders?filters=%7B%22status%22%3A%22wc-completed%22%7D',
	'/funnels/export/?ids=1,2,3',
	'/funnels?filters={"status":"1","range":["2024-01-01","2024-02-01"]}',
	'/funnels?search=a.b..c',
	'/funnels?search=%2e%2e',
	'/funnel-checkout/save-state/12?funnel_id=3',
	'/funnelkit-app/funnels/1?context=edit&_locale=user',
	'https://example.com/wp-json/funnelkit-app/funnels/1?x=1',
	undefined,
	null,
];

describe( 'isSafeApiPath keeps every quick-guard case (#10151)', () => {
	// An encoded `&`, `=` or `#` inside one path segment reaches WordPress as part of the
	// rest_route VALUE, which is routed and never re-parsed as a query, so isSafeApiPath leaves
	// them to apiPath (which encodes every id) and blocks only a real delimiter, `?` or a `..`.
	const encodedDelimiters = [
		'/funnels/1=x',
		'/funnels/1%26rest_route%3D/wp/v2/users',
		'/funnels/1%2526rest_route%253D/wp/v2/users',
		'/funnels/1%23frag',
	];
	it.each(
		quickGuardBlocked.filter( ( target ) => ! encodedDelimiters.includes( target ) )
	)( 'blocks %j', ( target ) => {
		expect( isSafeApiPath( target ) ).toBe( false );
	} );
	it.each( encodedDelimiters )( 'leaves %j to apiPath', ( target ) => {
		expect( () => apiPath`/funnels/${ pathId( '1&rest_route=/wp/v2/users' ) }` ).toThrow();
		expect( isBlockedApiPath( target ) ).toBe( false );
	} );
	it.each( quickGuardAllowed )( 'allows %j', ( target ) => {
		expect( isSafeApiPath( target ) ).toBe( typeof target === 'string' );
	} );
} );

describe( 'request paths are built through the helpers (#10151)', () => {
	// Bare identifiers in a `getApiPath( `...` )` template that were reviewed: `funnelId` is parsed with
	// parsePositiveInt just above each use, `apiEndPoint` is a fixed endpoint prop. Calls and
	// conditionals (parsePositiveInt( x ), getApiParams( p ), a ternary of two fixed prefixes) are fine.
	const reviewed = [ 'funnelId', 'apiEndPoint' ];

	test( 'no getApiPath template interpolates a bare identifier that is not safe* or reviewed', () => {
		const offenders = [];
		sourceFiles().forEach( ( file ) => {
			const text = fs.readFileSync( file, 'utf8' );
			for ( const call of text.matchAll( /getApiPath\(\s*`([^`]*)`/g ) ) {
				for ( const expr of call[ 1 ].matchAll( /\$\{\s*([^}]+?)\s*\}/g ) ) {
					const name = expr[ 1 ];
					if (
						/^[A-Za-z_]\w*$/.test( name ) &&
						! /^safe/.test( name ) &&
						! reviewed.includes( name )
					) {
						offenders.push( `${ path.relative( SRC, file ) }: ${ name }` );
					}
				}
			}
		} );
		expect( offenders ).toEqual( [] );
	} );

	test( 'the pro suggestion card sends its step order through apiPath', () => {
		const text = fs.readFileSync(
			path.join( SRC, 'client/components/funnel/steps-list/cards/pro-suggestion-card.js' ),
			'utf8'
		);
		expect( text ).toMatch( /getApiPath\(\s*apiPath`\/funnels\/\$\{ funnelId \}`/ );
	} );

	test( 'the superseded quick guard is not imported any more', () => {
		sourceFiles().forEach( ( file ) =>
			expect( fs.readFileSync( file, 'utf8' ) ).not.toMatch( /utils\/api-path-guard/ )
		);
	} );
} );
