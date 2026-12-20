/**
 * @jest-environment jsdom
 */
/**
 * Unit tests for getNewPath, the URL every in-app navigation is built with.
 *
 * Run: npm run test:unit
 */
import { getNewPath } from '../src/packages/navigation';
import { sanitizePath } from '../src/packages/navigation/history';

const paramsOf = ( url ) =>
	Object.fromEntries( new URL( url, 'https://shop.test/' ).searchParams );

describe( 'getNewPath', () => {
	test.each( [
		'/funnel-checkout/5078/products',
		'/funnel-bump/12/product',
		'/funnel-offer/13/product',
		'/funnel-thankyou/14/rules',
	] )( 'a step link from PHP opens %s with its funnel_id', ( route ) => {
		const params = paramsOf(
			getNewPath( {}, `${ route }&funnel_id=371`, {
				page: 'bwf',
				path: '/funnels/371/steps',
			} )
		);
		expect( params ).toEqual( {
			page: 'bwf',
			path: route,
			funnel_id: '371',
		} );
		expect( sanitizePath( params.path ) ).toBe( route );
	} );

	test( 'a store checkout link, which has no query, is unchanged', () => {
		const path = '/store-checkout/checkout/12/products';
		expect( paramsOf( getNewPath( {}, path, {} ) ) ).toEqual( {
			page: 'bwf',
			path,
		} );
	} );

	test( 'an encoded separator in the path stays in the path, which the router refuses', () => {
		const { path, ...rest } = paramsOf(
			getNewPath( {}, '/funnels/1%26_method=POST', {} )
		);
		expect( rest ).toEqual( { page: 'bwf' } );
		expect( sanitizePath( path ) ).toBe( '/' );
	} );
} );
