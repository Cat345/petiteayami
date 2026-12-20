/**
 * @jest-environment jsdom
 */
/**
 * Unit tests for sanitizeHTML, which every dynamic dangerouslySetInnerHTML value goes through.
 *
 * Run: npm run test:unit
 */
import { sanitizeHTML } from '../src/sanitizer/sanitize-html';

describe( 'sanitizeHTML', () => {
	test( 'keeps the order bump skin CSS, a string of <style> tags', () => {
		const css =
			'<style>.wfob_bump{color:red}</style><style>@media (max-width: 767px) {.wfob_bump{width:10px}}</style>';
		expect( sanitizeHTML( css ) ).toBe( css );
	} );

	test( 'still removes scripts and event handlers around a <style>', () => {
		const html = sanitizeHTML(
			'<style>.a{color:red}</style><script>alert(1)</script><img src="x" onerror="alert(1)"><style></style><svg onload="alert(1)"></svg>'
		);
		expect( html ).toContain( '<style>.a{color:red}</style>' );
		expect( html ).not.toMatch( /script|onerror|onload|alert/ );
	} );
} );
