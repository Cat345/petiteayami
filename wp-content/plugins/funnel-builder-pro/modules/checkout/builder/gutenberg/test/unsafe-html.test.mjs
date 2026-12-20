// Run with `npm run test:unsafe-html`; exits non-zero when a source file injects unsanitised HTML.
//
// `dangerouslySetInnerHTML` runs whatever it is given: the checkout form, the mini cart and the section
// notice are server output, and a product name or a field label that holds `<img onerror=...>` becomes
// script in the editor session. The rule is `__html: sanitizeHTML( value )` (src/utils/sanitize.js,
// DOMPurify) for every dynamic value. This test parses every file under src and fails on:
//   - an `__html` property whose value is not a plain string literal and not a call to sanitizeHTML;
//   - an assignment to `innerHTML` / `outerHTML`, or `insertAdjacentHTML` / `document.write` /
//     jQuery `.html( value )`, with a dynamic value, unless it is listed in ALLOWED below with a reason.
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parse } from '@babel/parser';

const PACKAGE = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const ROOTS = [ 'src' ];

// Short on purpose. Add an entry only for something that cannot carry user data: say why.
const ALLOWED = [];

const walk = ( dir ) =>
	readdirSync( dir, { withFileTypes: true } ).flatMap( ( entry ) =>
		entry.isDirectory()
			? walk( join( dir, entry.name ) )
			: /\.jsx?$/.test( entry.name ) && ! /\.min\.js$/.test( entry.name )
			? [ join( dir, entry.name ) ]
			: []
	);

const SANITISERS = /^(sanitizeHTML)$/;

const isStatic = ( n ) =>
	'StringLiteral' === n.type ||
	( 'TemplateLiteral' === n.type && 0 === n.expressions.length );

const isSanitised = ( n ) =>
	'CallExpression' === n.type &&
	'Identifier' === n.callee.type &&
	SANITISERS.test( n.callee.name );

const isSafe = ( n ) => isStatic( n ) || isSanitised( n );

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

const findings = [];
for ( const root of ROOTS ) {
	for ( const file of walk( join( PACKAGE, root ) ) ) {
		const rel = relative( join( PACKAGE, root ), file );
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
				findings.push( `${ root }/${ rel }:${ n.loc.start.line } ${ why }: ${ source }` );
			};
			if (
				'ObjectProperty' === n.type &&
				( ( 'Identifier' === n.key.type && '__html' === n.key.name ) ||
					( 'StringLiteral' === n.key.type && '__html' === n.key.value ) ) &&
				! isSafe( n.value )
			) {
				flag( 'unsanitised __html' );
			}
			if (
				'AssignmentExpression' === n.type &&
				'MemberExpression' === n.left.type &&
				n.left.property &&
				/^(innerHTML|outerHTML)$/.test( n.left.property.name ) &&
				! isSafe( n.right )
			) {
				flag( 'unsanitised innerHTML' );
			}
			if (
				'CallExpression' === n.type &&
				'MemberExpression' === n.callee.type &&
				n.callee.property &&
				n.arguments.some( ( a ) => ! isSafe( a ) ) &&
				( 'insertAdjacentHTML' === n.callee.property.name ||
					'html' === n.callee.property.name ||
					( 'write' === n.callee.property.name && n.callee.object && 'document' === n.callee.object.name ) )
			) {
				flag( 'unsanitised HTML write' );
			}
		} );
	}
}

if ( findings.length ) {
	console.error( findings.join( '\n' ) );
	console.error( `\nunsafe-html: ${ findings.length } unsanitised HTML site(s). Wrap the value in sanitizeHTML( ... ).` );
	process.exit( 1 );
}
console.log( 'unsafe-html: every dynamic __html and innerHTML value is sanitised' );
