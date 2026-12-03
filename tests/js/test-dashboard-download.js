'use strict';
const assert = require( 'node:assert/strict' );
const { test } = require( 'node:test' );
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );
const workerPath = '../../assets/js/mainwp-download-worker.js';

function worker() {
    assert.ok( fs.existsSync( require( 'node:path' ).join( __dirname, workerPath ) ), 'The segmented download worker must exist.' );
    return require( workerPath );
}

test( 'segments cover a large archive without exceeding 1 GiB', () => {
    const { planSegment } = worker();
    assert.deepEqual( planSegment( 0 ), { start: 0, end: 1073741823 } );
    assert.deepEqual( planSegment( 1073741824, 4030296064 ), { start: 1073741824, end: 2147483647 } );
    assert.deepEqual( planSegment( 3221225472, 4030296064 ), { start: 3221225472, end: 4030296063 } );
    assert.throws( () => planSegment( 0, 10, 1073741825 ) );
} );

test( 'Content-Range must match the requested interval and pinned total', () => {
    const { validateContentRange } = worker();
    const requested = { start: 0, end: 1073741823 };
    assert.deepEqual( validateContentRange( 'bytes 0-9/10', requested ), { start: 0, end: 9, total: 10 } );
    for ( const header of [ null, 'bytes */10', 'bytes 1-9/10', 'bytes 0-8/10', 'bytes 0-10/10', 'bytes 0-9/*', 'bytes 0-9/9007199254740992', 'bytes 0-9/10\nx' ] ) {
        assert.throws( () => validateContentRange( header, requested ), String( header ) );
    }
    assert.throws( () => validateContentRange( 'bytes 4-7/11', { start: 4, end: 7 }, 10 ) );
} );

test( 'worker accepts only same-origin signed download URLs', () => {
    const { downloadUrl } = worker();
    const origin = 'https://dashboard.test';
    assert.equal( downloadUrl( '/wp-admin/?mwpdl=sites%2F7%2Fa.zip&sig=x', origin ).origin, origin );
    for ( const url of [ 'https://other.test/?mwpdl=a&sig=x', '/?mwpdl=a', '/?sig=x', 'javascript:alert(1)', 'https://user:pass@dashboard.test/?mwpdl=a&sig=x', '/?mwpdl=&sig=x' ] ) {
        assert.throws( () => downloadUrl( url, origin ), url );
    }
} );

function ranged( bytes, range, total, options = {} ) {
    return new Response( bytes, { status: options.status || 206, headers: {
        'Content-Range': options.header || `bytes ${range.start}-${range.end}/${total}`,
        'Content-Disposition': 'attachment; filename="a backup.zip"'
    } } );
}

test( 'stream assembles sequential ranges with exact headers and credentials', async () => {
    const { downloadResponse } = worker();
    const calls = [];
    const response = await downloadResponse( 'https://dashboard.test/?mwpdl=a&sig=x', async ( url, options ) => {
        calls.push( options );
        const parts = [ [ 'abcd', { start: 0, end: 3 } ], [ 'efgh', { start: 4, end: 7 } ], [ 'ij', { start: 8, end: 9 } ] ];
        const [ bytes, range ] = parts[calls.length - 1];
        return ranged( bytes, range, 10 );
    }, 4 );
    assert.equal( response.status, 200 );
    assert.equal( response.headers.get( 'Content-Length' ), '10' );
    assert.match( response.headers.get( 'Content-Disposition' ), /a backup.zip/ );
    assert.equal( await response.text(), 'abcdefghij' );
    assert.deepEqual( calls.map( c => c.headers.Range ), [ 'bytes=0-3', 'bytes=4-7', 'bytes=8-9' ] );
    assert.ok( calls.every( c => c.credentials === 'same-origin' && c.mode === 'same-origin' && c.redirect === 'error' && c.cache === 'no-store' ) );
} );

test( 'first 200 passes through the original body without another fetch', async () => {
    const { downloadResponse } = worker();
    let calls = 0;
    const original = new Response( 'whole file', { headers: { 'Content-Length': '10', 'Content-Disposition': 'attachment; filename="file.zip"' } } );
    const response = await downloadResponse( 'https://dashboard.test/?mwpdl=file.zip&sig=x', async () => { calls++; return original; }, 4 );
    assert.equal( await response.text(), 'whole file' );
    assert.equal( calls, 1 );
    assert.match( response.headers.get( 'Content-Disposition' ), /file.zip/ );
} );

test( 'first 200 without an attachment is refused instead of saved as the archive', async () => {
    const { downloadResponse } = worker();
    const page = new Response( '<html>Dashboard</html>', { headers: { 'Content-Type': 'text/html' } } );
    await assert.rejects( downloadResponse( 'https://dashboard.test/?mwpdl=file.zip&sig=x', async () => page, 4 ), /invalid or expired/ );
} );

test( 'a compressed 200 does not declare its encoded length', async () => {
    const { downloadResponse } = worker();
    const original = new Response( 'whole file', { headers: { 'Content-Length': '4', 'Content-Encoding': 'gzip', 'Content-Disposition': 'attachment; filename="file.zip"' } } );
    const response = await downloadResponse( 'https://dashboard.test/?mwpdl=file.zip&sig=x', async () => original, 4 );
    assert.equal( response.headers.get( 'Content-Length' ), null );
} );

for ( const fault of [ 'short', 'long', 'wrong range', 'changed total', '200 later', '403 later', 'read error' ] ) {
    test( `stream fails on ${fault}`, async () => {
        const { downloadResponse } = worker();
        let calls = 0;
        const response = await downloadResponse( 'https://dashboard.test/?mwpdl=a&sig=x', async () => {
            calls++;
            if ( calls === 1 ) return ranged( 'abcd', { start: 0, end: 3 }, 10 );
            if ( fault === 'read error' ) return new Response( new ReadableStream( { start( c ) { c.error( new Error( 'broken connection' ) ); } } ), { status: 206, headers: { 'Content-Range': 'bytes 4-7/10' } } );
            return ranged( fault === 'short' ? 'efg' : fault === 'long' ? 'efghi' : 'efgh', { start: 4, end: 7 }, fault === 'changed total' ? 11 : 10,
                { header: fault === 'wrong range' ? 'bytes 5-8/10' : undefined, status: fault === '200 later' ? 200 : fault === '403 later' ? 403 : 206 } );
        }, 4 );
        await assert.rejects( response.text() );
        assert.equal( calls, 2 );
    } );
}

test( 'canceling a browser download aborts the current source request', async () => {
    const { downloadResponse } = worker();
    let signal;
    const response = await downloadResponse( 'https://dashboard.test/?mwpdl=a&sig=x', async ( url, options ) => {
        signal = options.signal;
        return ranged( 'abcd', { start: 0, end: 3 }, 10 );
    }, 4 );
    await response.body.cancel();
    assert.equal( signal.aborted, true );
} );

test( 'final bytes wait for EOF so the browser cannot finish before an overrun is detected', async () => {
    const { downloadResponse } = worker();
    const bytes = new ReadableStream( { start( c ) {
        c.enqueue( new TextEncoder().encode( 'abcd' ) );
        c.enqueue( new TextEncoder().encode( 'e' ) );
        c.close();
    } } );
    const response = await downloadResponse( 'https://dashboard.test/?mwpdl=a&sig=x', async () => new Response( bytes, {
        status: 206, headers: { 'Content-Range': 'bytes 0-3/4' }
    } ), 4 );
    await assert.rejects( response.body.getReader().read() );
} );

const CHROME_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';

function pageHarness( register, secure = true, userAgent = CHROME_UA ) {
    const listeners = {}, navigations = [];
    const context = {
        URL, Promise, setTimeout, clearTimeout,
        window: { isSecureContext: secure, mainwpDownload: { workerUrl: 'https://dashboard.test/plugin/assets/js/mainwp-download-worker.js' }, location: { href: 'https://dashboard.test/wp-admin/', origin: 'https://dashboard.test', assign: url => navigations.push( url ) } },
        navigator: { serviceWorker: { register }, userAgent },
        document: { addEventListener: ( name, callback ) => { listeners[name] = callback; } }
    };
    vm.runInNewContext( fs.readFileSync( require.resolve( '../../assets/js/mainwp-download.js' ), 'utf8' ), context );
    const href = 'https://dashboard.test/wp-admin/?mwpdl=sites%2F7%2Fa.zip&sig=x';
    let prevented = false;
    const click = () => listeners.click?.( { button: 0, target: { closest: () => ( { href } ) }, preventDefault() { prevented = true; } } );
    return { click, navigations, href, context, prevented: () => prevented };
}

test( 'click waits for the narrow worker registration and navigates to its download path', async () => {
    const calls = [];
    const page = pageHarness( async ( url, options ) => {
        calls.push( { url, scope: options.scope } );
        return { active: { state: 'activated' }, scope: options.scope };
    } );
    await page.click();
    assert.equal( page.prevented(), true );
    assert.equal( calls[0].scope, 'https://dashboard.test/plugin/assets/js/mainwp-download/' );
    const url = new URL( page.navigations[0] );
    assert.equal( url.pathname, '/plugin/assets/js/mainwp-download/file' );
    assert.equal( url.searchParams.get( 'url' ), page.href );
} );

test( 'registration failure falls back to the original signed URL', async () => {
    const page = pageHarness( async () => { throw new Error( 'registration blocked' ); } );
    await page.click();
    assert.deepEqual( page.navigations, [ page.href ] );
} );

test( 'a click during installation waits until the worker activates', async () => {
    const listeners = new Map();
    const installing = { state: 'installing', addEventListener: ( name, callback ) => listeners.set( name, callback ), removeEventListener: name => listeners.delete( name ) };
    const page = pageHarness( async ( url, options ) => ( { installing, scope: options.scope } ) );
    const pending = page.click();
    await new Promise( resolve => setImmediate( resolve ) );
    assert.deepEqual( page.navigations, [] );
    installing.state = 'activated';
    listeners.get( 'statechange' )();
    await pending;
    assert.equal( new URL( page.navigations[0] ).pathname, '/plugin/assets/js/mainwp-download/file' );
} );

test( 'insecure contexts keep the plain link', () => {
    const page = pageHarness( () => { assert.fail( 'must not register' ); }, false );
    page.click();
    assert.equal( page.prevented(), false );
    assert.deepEqual( page.navigations, [] );
} );

test( 'Safari and iOS browsers keep the plain link and the unredeemed snapshot token', () => {
    for ( const ua of [
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/140.0 Mobile/15E148 Safari/604.1',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/140.0 Mobile/15E148 Safari/605.1.15'
    ] ) {
        const page = pageHarness( () => { assert.fail( 'must not register' ); }, true, ua );
        page.click();
        assert.equal( page.prevented(), false, ua );
        assert.equal( page.context.window.mainwpDownload.startSnapshot, undefined, ua );
    }
} );

test( 'Chrome and Edge use the download worker while Firefox keeps the plain link and snapshot token', async () => {
    let registrations = 0;
    const register = async ( url, options ) => {
        registrations++;
        return { active: { state: 'activated' }, scope: options.scope };
    };
    for ( const ua of [
        CHROME_UA,
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36 Edg/140.0.0.0'
    ] ) {
        const page = pageHarness( register, true, ua );
        await page.click();
        assert.equal( page.prevented(), true, ua );
        assert.equal( new URL( page.navigations[0] ).pathname, '/plugin/assets/js/mainwp-download/file', ua );
    }
    const firefox = pageHarness( register, true, 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0' );
    await firefox.click();
    assert.equal( firefox.prevented(), false );
    assert.equal( firefox.context.window.mainwpDownload.startSnapshot, undefined );
    assert.deepEqual( firefox.navigations, [] );
    assert.equal( registrations, 2 );
} );

test( 'snapshot handoff redeems once before starting the signed download', async () => {
    const page = pageHarness( async ( url, options ) => ( { active: { state: 'activated' }, scope: options.scope } ) );
    const calls = [];
    page.context.fetch = async ( url, options ) => {
        calls.push( { url: new URL( url ), options } );
        return new Response( JSON.stringify( { url: page.href } ) );
    };
    await page.context.window.mainwpDownload.startSnapshot( 'https://dashboard.test/wp-admin/admin-post.php?action=mainwp_backup_snapshot_download&token=test' );
    assert.equal( calls.length, 1 );
    assert.equal( calls[0].url.searchParams.get( 'mainwp_download_prepare' ), '1' );
    assert.equal( calls[0].options.credentials, 'same-origin' );
    assert.equal( new URL( page.navigations[0] ).searchParams.get( 'url' ), page.href );
} );

test( 'snapshot handoff falls back before redeeming when registration fails', async () => {
    const page = pageHarness( async () => { throw new Error( 'blocked' ); } );
    page.context.fetch = () => assert.fail( 'must preserve the unused token' );
    const url = 'https://dashboard.test/wp-admin/admin-post.php?action=mainwp_backup_snapshot_download&token=test';
    await page.context.window.mainwpDownload.startSnapshot( url );
    assert.deepEqual( page.navigations, [ url ] );
} );
