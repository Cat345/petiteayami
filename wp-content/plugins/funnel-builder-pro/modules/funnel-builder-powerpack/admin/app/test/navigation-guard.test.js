/**
 * @jest-environment jsdom
 */
/**
 * Unit tests for the navigation guard's decision logic, run against the real history 5
 * browser history in jsdom (the back/forward revert-and-retry only exists there).
 *
 * Kept outside admin/app/src: generate:lite copies src into Lite.
 *
 * Run: npm run test:unit
 */
import { createBrowserHistory } from 'history';
import {
	chooseHeldNavigation,
	claimPendingNavigation,
	isRouteChange,
	letTransitionThrough,
} from '../src/navigation-guard-logic';

// One history for the file: a created history keeps listening to popstate for good.
const history = createBrowserHistory();
const wait = ( ms = 60 ) =>
	new Promise( ( resolve ) => setTimeout( resolve, ms ) );
const pathOf = () =>
	new URLSearchParams( window.location.search ).get( 'path' );

describe( 'claimPendingNavigation', () => {
	it( 'lets a held navigation be replayed once only', () => {
		const pending = { retry: () => {} };
		expect( claimPendingNavigation( pending ) ).toBe( true );
		expect( claimPendingNavigation( pending ) ).toBe( false );
	} );
	it( 'refuses nothing to replay', () => {
		expect( claimPendingNavigation( null ) ).toBe( false );
	} );
} );

describe( 'chooseHeldNavigation', () => {
	const pop = { isPop: true, retry: () => {} };
	const push = { isPop: false, retry: () => {} };
	it( 'holds the first navigation when nothing is held', () => {
		expect( chooseHeldNavigation( null, push ) ).toBe( push );
	} );
	it( 'keeps a held back step against a later push', () => {
		expect( chooseHeldNavigation( pop, push ) ).toBe( pop );
	} );
	it( 'lets a later push replace a held push or link click', () => {
		const link = { isPop: false };
		expect( chooseHeldNavigation( link, push ) ).toBe( push );
	} );
	it( 'drops a settled back step', () => {
		expect( chooseHeldNavigation( { ...pop, settled: true }, push ) ).toBe(
			push
		);
	} );
} );

describe( 'isRouteChange', () => {
	it( 'is false for the same path, whatever the other arguments', () => {
		expect(
			isRouteChange( '?page=bwf&path=/a&x=1', '?page=bwf&path=/a' )
		).toBe( false );
	} );
	it( 'is true for another path', () => {
		expect(
			isRouteChange( '?page=bwf&path=/b', '?page=bwf&path=/a' )
		).toBe( true );
	} );
	it( 'treats a missing or unsafe path as the dashboard', () => {
		expect( isRouteChange( '?page=bwf', '?page=bwf&path=/' ) ).toBe(
			false
		);
		expect(
			isRouteChange(
				'?page=bwf&path=/x?rest_route=/wp/v2/users',
				'?page=bwf'
			)
		).toBe( false );
		expect( isRouteChange( '?page=bwf&path=/a', '?page=bwf' ) ).toBe(
			true
		);
	} );
} );

/**
 * Wires the guard the way navigation-guard.js does, around a real browser history.
 *
 * @param {boolean} fixed Use letTransitionThrough (true) or the former synchronous re-block (false).
 */
let current = null;
function setup( fixed ) {
	const log = { blocked: 0, held: [] };
	let unblock = null;
	const block = () => {
		unblock = history.block( ( transition ) => {
			log.blocked++;
			if ( log.blocked > 50 ) {
				return; // runaway: stop feeding it so the test ends.
			}
			if (
				isRouteChange(
					transition.location.search,
					window.location.search
				)
			) {
				log.held.push( transition );
				return;
			}
			if ( fixed ) {
				letTransitionThrough(
					history,
					transition,
					() => unblock(),
					block
				);
			} else {
				unblock();
				transition.retry();
				block();
			}
		} );
	};
	const ctx = { history, log, block, release: () => unblock() };
	current = ctx;
	return ctx;
}

describe( 'guard with unsaved changes, real history 5', () => {
	afterEach( () => {
		if ( current ) {
			current.release();
		}
	} );

	beforeEach( () => {
		history.replace( '/wp-admin/admin.php?page=bwf&path=/a' );
	} );

	async function twoEntriesOfTheSameRoute( fixed ) {
		const ctx = setup( fixed );
		ctx.history.push( '/wp-admin/admin.php?page=bwf&path=/a&tab=1' );
		await wait();
		ctx.block();
		return ctx;
	}

	it( 'passes a same-path back step through once, without a loop', async () => {
		const ctx = await twoEntriesOfTheSameRoute( true );
		ctx.history.back();
		await wait( 150 );
		expect( ctx.log.blocked ).toBe( 1 ); // the reverted step, once.
		expect( window.location.search ).toBe( '?page=bwf&path=/a' );
		expect( ctx.log.held ).toHaveLength( 0 );
		ctx.release();
	} );

	it( 'passes a same-path forward step through once', async () => {
		const ctx = await twoEntriesOfTheSameRoute( true );
		ctx.history.back();
		await wait( 150 );
		const before = ctx.log.blocked;
		ctx.history.forward();
		await wait( 150 );
		expect( ctx.log.blocked - before ).toBe( 1 );
		expect( window.location.search ).toBe( '?page=bwf&path=/a&tab=1' );
		ctx.release();
	} );

	it( 'a same-path push passes and the block is back for the next transition', async () => {
		const ctx = await twoEntriesOfTheSameRoute( true );
		ctx.history.push( '/wp-admin/admin.php?page=bwf&path=/a&tab=2' );
		expect( window.location.search ).toBe( '?page=bwf&path=/a&tab=2' );
		ctx.history.push( '/wp-admin/admin.php?page=bwf&path=/b' );
		expect( pathOf() ).toBe( '/a' );
		expect( ctx.log.held ).toHaveLength( 1 ); // the route change is held.
		ctx.release();
	} );

	it( 'holds a back step to another route, and replays it exactly once', async () => {
		const ctx = setup( true );
		ctx.history.push( '/wp-admin/admin.php?page=bwf&path=/b' );
		await wait();
		ctx.block();
		ctx.history.back();
		await wait( 150 );
		expect( ctx.log.held ).toHaveLength( 1 );
		expect( pathOf() ).toBe( '/b' ); // held: still where we were.
		ctx.release();
		ctx.log.held[ 0 ].retry(); // Discard.
		await wait( 150 );
		expect( pathOf() ).toBe( '/a' );
		expect( ctx.log.blocked ).toBe( 1 );
	} );

	it( 'the former re-block loops on a back step to a same-path entry (the bug)', async () => {
		const ctx = await twoEntriesOfTheSameRoute( false );
		ctx.history.back();
		await wait( 150 );
		expect( ctx.log.blocked ).toBeGreaterThan( 10 );
		ctx.release();
	} );
} );
