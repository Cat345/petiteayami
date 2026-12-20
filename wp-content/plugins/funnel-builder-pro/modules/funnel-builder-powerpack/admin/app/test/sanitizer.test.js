/**
 * @jest-environment jsdom
 */
/**
 * Unit tests for the client-side payload sanitizer (patterns and the apiFetch middleware).
 *
 * Kept outside admin/app/src: generate:lite copies src into Lite and lints it
 * with jest's globals undefined.
 *
 * Run: npm run test:unit
 */
import { findDangerousPattern } from '../src/sanitizer/patterns';
import { sanitizerMiddleware } from '../src/sanitizer/middleware';
import { subscribeBlocked } from '../src/sanitizer/events';

describe( 'inline event handlers (FB-01)', () => {
	const blocked = [
		// Unquoted handlers are valid HTML and run.
		'<img src=x onerror=alert(1)>',
		'<svg/onload=alert(1)>',
		'<details open ontoggle=alert(1)>',
		'<body onload=alert(1)>',
		'<img src=x onerror = alert(1)>',
		'<img\nsrc=x\nonerror\n=\nalert(1)>',
		'<IMG SRC=x ONERROR=alert(1)>',
		'<input autofocus onfocus=alert(1)>',
		// Quoted ones, as before.
		'<img src="x" onerror="alert(1)">',
		"<a href='#' onclick='x()'>t</a>",
		'<a href="#"onclick="x()">t</a>',
		'<svg><animate onbegin=alert(1) attributeName=x dur=1s>',
	];
	test.each( blocked )( 'text bucket blocks %p', ( value ) => {
		expect( findDangerousPattern( value, 'text' ) ).not.toBeNull();
	} );
	test.each( blocked )( 'css bucket blocks %p', ( value ) => {
		expect(
			findDangerousPattern( `</style>${ value }`, 'css' )
		).not.toBeNull();
	} );
	test.each( [
		'<img src=x onerror=alert(1)>',
		'<svg/onload=alert(1)>',
		'<img src="x" onerror="alert(1)">',
	] )( 'script bucket blocks %p', ( value ) => {
		expect( findDangerousPattern( value, 'script' ) ).not.toBeNull();
	} );

	test.each( [
		'Plain text with onerror=alert(1) and no tag',
		'<p>Hello <b>world</b></p>',
		'<a href="https://example.com/?a=1&online=1&oncall=2">link</a>',
		'<a href="https://example.com/?a=1&amp;one=2" title="x">link</a>',
		'<a href="https://example.com/option=1">link</a>',
		'<a href="https://example.com/onboarding=1/">link</a>',
		'<div class="section" data-option="1" data-version=2>x</div>',
		'<p style="color:red;font-weight:bold">Order #{{order_id}}</p>',
		'{"option":"x","condition":"y"}',
		'Price < 5 and a > 3 option=2',
		'<table><tr><td>Total</td></tr></table>',
	] )( 'text bucket still passes %p', ( value ) => {
		expect( findDangerousPattern( value, 'text' ) ).toBeNull();
	} );

	test.each( [
		'<script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"A & B"}</script>',
		'<script async src="https://www.googletagmanager.com/gtag/js?id=G-1&l=x"></script>',
		'<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-1" height="0"></iframe></noscript>',
		'<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag("js",new Date());</script>',
		'<img height="1" width="1" style="display:none" src="https://www.facebook.com/tr?id=1&ev=PageView&noscript=1"/>',
	] )( 'script bucket still passes %p', ( value ) => {
		expect( findDangerousPattern( value, 'script' ) ).toBeNull();
	} );

	test( 'css bucket still passes plain CSS and ampersands', () => {
		expect(
			findDangerousPattern(
				'.a > .b { color: red } .c:hover { background: url("x.png") } @media (min-width: 5px) { .d { color: blue } }',
				'css'
			)
		).toBeNull();
	} );
} );

describe( 'sanitizerMiddleware', () => {
	let events;
	let unsubscribe;
	let consoleError;
	beforeEach( () => {
		events = [];
		unsubscribe = subscribeBlocked( ( e ) => events.push( e ) );
		consoleError = jest
			.spyOn( console, 'error' )
			.mockImplementation( () => {} );
	} );
	afterEach( () => {
		unsubscribe();
		consoleError.mockRestore();
	} );

	const run = ( options ) => {
		const next = jest.fn( () => Promise.resolve( 'sent' ) );
		return { next, result: sanitizerMiddleware( options, next ) };
	};

	test( 'blocks an unquoted handler in a JSON payload', async () => {
		const { next, result } = run( {
			path: 'funnelkit-app/funnels/12',
			method: 'POST',
			data: { title: '<img src=x onerror=alert(1)>' },
		} );
		await expect( result ).rejects.toMatchObject( {
			code: 'wffn_unsafe_payload',
		} );
		expect( next ).not.toHaveBeenCalled();
		expect( events ).toHaveLength( 1 );
	} );

	test( 'blocks an unquoted handler in a nested JSON string', async () => {
		const { next, result } = run( {
			path: 'funnelkit-app/funnels/12/settings',
			method: 'POST',
			data: {
				settings: JSON.stringify( { label: '<svg/onload=alert(1)>' } ),
			},
		} );
		await expect( result ).rejects.toMatchObject( {
			code: 'wffn_unsafe_payload',
		} );
		expect( next ).not.toHaveBeenCalled();
	} );

	test( 'blocks a payload in a string field of a FormData body', async () => {
		const body = new FormData();
		body.append( 'files', 'not scanned: a file part in the browser' );
		body.append( 'title', '<img src=x onerror=alert(1)>' );
		const { next, result } = run( {
			path: 'funnelkit-app/funnels/import',
			method: 'POST',
			body,
		} );
		await expect( result ).rejects.toMatchObject( {
			code: 'wffn_unsafe_payload',
		} );
		expect( next ).not.toHaveBeenCalled();
	} );

	test( 'passes a clean FormData body', async () => {
		const body = new FormData();
		body.append( 'title', 'My funnel & co' );
		body.append( 'override_existing', 'yes' );
		const { next, result } = run( {
			path: 'funnelkit-app/funnels/import',
			method: 'POST',
			body,
		} );
		await expect( result ).resolves.toBe( 'sent' );
		expect( next ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'scans a request made with the url option on the managed namespace', async () => {
		const { next, result } = run( {
			url: 'https://shop.example/wp-json/funnelkit-app/funnels/12',
			method: 'POST',
			data: { title: '<svg/onload=alert(1)>' },
		} );
		await expect( result ).rejects.toMatchObject( {
			code: 'wffn_unsafe_payload',
		} );
		expect( next ).not.toHaveBeenCalled();
	} );

	test( 'leaves other namespaces alone', async () => {
		const { next, result } = run( {
			path: '/wp/v2/posts/1',
			method: 'POST',
			data: { content: '<img src=x onerror=alert(1)>' },
		} );
		await expect( result ).resolves.toBe( 'sent' );
		expect( next ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'passes legitimate HTML bodies, links with & and JSON-LD', async () => {
		const { next, result } = run( {
			path: 'funnelkit-app/funnels/12/design/save-settings',
			method: 'POST',
			data: {
				title: 'Black Friday & more',
				email_body:
					'<p>Hi {{name}},</p><p><a href="https://shop.example/?a=1&online=1&utm_source=x">Open</a></p>',
				settings: {
					script: '<script type="application/ld+json">{"@type":"Product","name":"A & B"}</script>',
					custom_css: '.a > .b { color: red }',
				},
			},
		} );
		await expect( result ).resolves.toBe( 'sent' );
		expect( next ).toHaveBeenCalledTimes( 1 );
		expect( events ).toHaveLength( 0 );
	} );
} );
