// Run with `npm run test:unsafe-html`; exits non-zero when a source file injects unsanitised HTML.
//
// `dangerouslySetInnerHTML` runs whatever it is given: a hint, a message, a customer's address or a tag
// title that holds `<img onerror=...>` becomes script in the administrator's session. The rule is
// `__html: sanitizeHTML( value )` (utils.js, DOMPurify) for every dynamic value. This test parses every
// file under admin/app/src and fails on:
//   - an `__html` property whose value is not a plain string literal and not a call to sanitizeHTML (or
//     the announcements purifier, which has its own stricter rules);
//   - an assignment to `innerHTML` / `outerHTML`, or `insertAdjacentHTML` / `document.write`, with a
//     dynamic value, unless it is listed in ALLOWED below with a reason.
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parse } from '@babel/parser';

// Lite stubs replace Pro files in the generated Lite app, so they are checked too.
const APP = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const ROOTS = [ 'src', 'lite-stubs' ];

// Short on purpose. Add an entry only for something that cannot carry user data: say why.
const ALLOWED = [
	{
		file: 'announcements/purify.js',
		match: /template\.innerHTML = html|sanitizeFeedHtml/,
		reason: 'the announcements feed purifier: DOMPurify plus host, path and iframe rules mirroring the server',
	},
	{
		file: 'components/bwf-header-menu/useStoreCheckoutMenu.js',
		match: /storeCheckoutMenu\.innerHTML/,
		reason: 'a translated label with a fixed <sup>, no user data',
	},
	{
		file: 'steps/modules/tabs/design/orderBump/index.js',
		match: /styleRef\.current\.innerHTML/,
		reason: 'CSS text assigned to a <style> element, which the browser does not parse as markup',
	},
	{
		file: 'steps/modules/tabs/design/settings/accordian.js',
		match: /styleRef\.current\.innerHTML/,
		reason: 'CSS text assigned to a <style> element, which the browser does not parse as markup',
	},
];

const walk = ( dir ) =>
	readdirSync( dir, { withFileTypes: true } ).flatMap( ( entry ) =>
		entry.isDirectory()
			? walk( join( dir, entry.name ) )
			: /\.jsx?$/.test( entry.name )
			? [ join( dir, entry.name ) ]
			: []
	);

const SANITISERS = /^(sanitizeHTML|sanitizePreviewHTML|purify|purifyAnnouncement|sanitizeAnnouncement)$/;

const isStatic = ( n ) =>
	'StringLiteral' === n.type ||
	( 'TemplateLiteral' === n.type && 0 === n.expressions.length );

const isSanitised = ( n ) =>
	'CallExpression' === n.type &&
	'Identifier' === n.callee.type &&
	SANITISERS.test( n.callee.name );

const visit = ( node, cb ) => {
	if ( ! node || 'string' !== typeof node.type ) {
		return;
	}
	cb( node );
	for ( const key of Object.keys( node ) ) {
		if ( 'loc' === key ) {
			continue;
		}
		const value = node[ key ];
		if ( Array.isArray( value ) ) {
			value.forEach( ( child ) => visit( child, cb ) );
		} else if ( value && 'string' === typeof value.type ) {
			visit( value, cb );
		}
	}
};

const sourceFiles = ROOTS.flatMap( ( root ) =>
	walk( join( APP, root ) ).map( ( file ) => ( { root, file } ) )
);

const findings = [];
for ( const { root, file } of sourceFiles ) {
	const rel = relative( join( APP, root ), file );
	const shown = 'src' === root ? rel : `${ root }/${ rel }`;
	const text = readFileSync( file, 'utf8' );
	const ast = parse( text, {
		sourceType: 'module',
		plugins: [ 'jsx', 'classProperties', 'optionalChaining', 'nullishCoalescingOperator' ],
	} );
	visit( ast.program, ( n ) => {
		const flag = ( why ) => {
			const source = text.slice( n.start, n.end ).replace( /\s+/g, ' ' ).slice( 0, 90 );
			if ( ALLOWED.some( ( a ) => a.file === rel && a.match.test( source ) ) ) {
				return;
			}
			findings.push(
				`${ shown }:${ n.loc.start.line } ${ why }: ${ source }`
			);
		};
		if (
			'ObjectProperty' === n.type &&
			( ( 'Identifier' === n.key.type && '__html' === n.key.name ) ||
				( 'StringLiteral' === n.key.type && '__html' === n.key.value ) ) &&
			! isStatic( n.value ) &&
			! isSanitised( n.value )
		) {
			flag( 'unsanitised __html' );
		}
		if (
			'AssignmentExpression' === n.type &&
			'MemberExpression' === n.left.type &&
			n.left.property &&
			/^(innerHTML|outerHTML)$/.test( n.left.property.name ) &&
			! isStatic( n.right ) &&
			! isSanitised( n.right )
		) {
			flag( 'unsanitised innerHTML' );
		}
		if (
			'CallExpression' === n.type &&
			'MemberExpression' === n.callee.type &&
			n.callee.property &&
			/^(insertAdjacentHTML|write)$/.test( n.callee.property.name ) &&
			n.arguments.some( ( a ) => ! isStatic( a ) && ! isSanitised( a ) && 'StringLiteral' !== a.type ) &&
			( 'insertAdjacentHTML' === n.callee.property.name ||
				( n.callee.object && 'document' === n.callee.object.name ) )
		) {
			flag( 'unsanitised HTML write' );
		}
	} );
}

if ( findings.length ) {
	console.error( findings.join( '\n' ) );
	console.error( `\nunsafe-html: ${ findings.length } unsanitised HTML site(s). Wrap the value in sanitizeHTML( ... ).` );
	process.exit( 1 );
}
console.log( 'unsafe-html: every dynamic __html and innerHTML value is sanitised' );
