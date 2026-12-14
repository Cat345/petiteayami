import assert from 'node:assert/strict';
import { isUnsafeApiPath } from '../src/utils/api-path-guard.js';

const blocked = [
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

const allowed = [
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

let failed = 0;
const check = ( path, expected ) => {
	if ( isUnsafeApiPath( path ) !== expected ) {
		failed++;
		console.error(
			`FAIL ${
				expected ? 'not blocked' : 'wrongly blocked'
			}: ${ JSON.stringify( path ) }`
		);
	}
};
blocked.forEach( ( path ) => check( path, true ) );
allowed.forEach( ( path ) => check( path, false ) );

assert.equal( failed, 0, `${ failed } api-path-guard case(s) failed` );
console.log(
	`PASS api-path-guard: ${ blocked.length } blocked, ${ allowed.length } allowed`
);
