/* Keep the Dashboard outside the download worker's scope. */
( function () {
    'use strict';
    if ( ! window.isSecureContext || ! ( 'serviceWorker' in navigator ) || ! window.mainwpDownload ) return;
    // Chromium saves the streamed attachment. WebKit can open it as a page, including in Chrome on iOS.
    if ( ! /\b(?:Chrome|Chromium)\//.test( navigator.userAgent || '' ) ) return;

    const workerUrl = new URL( window.mainwpDownload.workerUrl, window.location.href );
    if ( workerUrl.origin !== window.location.origin ) return;
    const scope = new URL( 'mainwp-download/', workerUrl ).href;
    const ready = navigator.serviceWorker.register( workerUrl.href, { scope } ).then( registration => {
        if ( registration.active?.state === 'activated' ) return registration;
        const worker = registration.installing || registration.waiting || registration.active;
        if ( ! worker ) throw new Error( 'Download worker is unavailable.' );
        return new Promise( ( resolve, reject ) => {
            const timer = setTimeout( () => reject( new Error( 'Download worker did not activate.' ) ), 10000 );
            function changed() {
                if ( worker.state === 'activated' || worker.state === 'redundant' ) {
                    clearTimeout( timer );
                    worker.removeEventListener( 'statechange', changed );
                    if ( worker.state === 'activated' ) resolve( registration );
                    else reject( new Error( 'Download worker is unavailable.' ) );
                }
            }
            worker.addEventListener( 'statechange', changed );
            changed();
        } );
    } ).catch( () => null );

    async function start( value ) {
        const url = new URL( value, window.location.href );
        if ( url.origin !== window.location.origin || url.username || url.password || ! url.searchParams.get( 'mwpdl' ) || ! url.searchParams.get( 'sig' ) ) {
            throw new Error( 'Invalid download URL.' );
        }
        if ( ! await ready ) {
            window.location.assign( url.href );
            return;
        }
        const synthetic = new URL( 'file', scope );
        synthetic.searchParams.set( 'url', url.href );
        window.location.assign( synthetic.href );
    }

    window.mainwpDownload.startSnapshot = async value => {
        const url = new URL( value, window.location.href );
        if ( url.origin !== window.location.origin || url.username || url.password || url.searchParams.get( 'action' ) !== 'mainwp_backup_snapshot_download' ) {
            throw new Error( 'Invalid snapshot download URL.' );
        }
        if ( ! await ready ) {
            window.location.assign( url.href );
            return;
        }
        url.searchParams.set( 'mainwp_download_prepare', '1' );
        const response = await fetch( url.href, { credentials: 'same-origin', mode: 'same-origin', redirect: 'error', cache: 'no-store' } );
        if ( ! response.ok ) throw new Error( 'Snapshot download was refused.' );
        const result = await response.json();
        if ( ! result || ! result.url ) throw new Error( 'Missing snapshot download URL.' );
        return start( result.url );
    };

    document.addEventListener( 'click', async event => {
        if ( event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ) return;
        const link = event.target.closest( 'a[href]' );
        if ( ! link ) return;
        const url = new URL( link.href, window.location.href );
        if ( url.origin !== window.location.origin || ! url.searchParams.get( 'mwpdl' ) || ! url.searchParams.get( 'sig' ) ) return;
        event.preventDefault();
        return start( url.href );
    } );
} )();
