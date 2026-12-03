/* Stream a browser download through bounded, authenticated requests. */
( function () {
    'use strict';

    const SEGMENT_BYTES = 1024 * 1024 * 1024;

    function planSegment( start, total = null, segmentBytes = SEGMENT_BYTES ) {
        if ( ! Number.isSafeInteger( start ) || start < 0 || ! Number.isSafeInteger( segmentBytes ) || segmentBytes < 1 || segmentBytes > SEGMENT_BYTES ||
            ( total !== null && ( ! Number.isSafeInteger( total ) || total <= start ) ) ) {
            throw new Error( 'Invalid download interval.' );
        }
        return { start, end: total === null ? start + segmentBytes - 1 : start + Math.min( segmentBytes, total - start ) - 1 };
    }

    function validateContentRange( header, requested, total = null ) {
        const match = /^bytes (\d+)-(\d+)\/(\d+)$/.exec( header || '' );
        if ( ! match ) throw new Error( 'Missing download range.' );
        const [ start, end, size ] = match.slice( 1 ).map( Number );
        if ( ! [ start, end, size ].every( Number.isSafeInteger ) || size <= 0 || start !== requested.start ||
            end !== Math.min( requested.end, size - 1 ) || end < start || ( total !== null && size !== total ) ) {
            throw new Error( 'Download range does not match the file.' );
        }
        return { start, end, total: size };
    }

    function downloadUrl( value, origin ) {
        const url = new URL( value, origin );
        if ( url.origin !== origin || ! /^https?:$/.test( url.protocol ) || url.username || url.password ||
            ! url.searchParams.get( 'mwpdl' ) || ! url.searchParams.get( 'sig' ) ) {
            throw new Error( 'Invalid download URL.' );
        }
        return url;
    }

    function attachmentHeaders( response, url, total ) {
        let filename = new URL( url ).searchParams.get( 'mwpdl' ).split( '/' ).pop();
        const disposition = /filename="([^"]*)"/i.exec( response.headers.get( 'Content-Disposition' ) || '' );
        if ( disposition ) filename = disposition[1];
        filename = filename.replace( /[\\/\x00-\x1f\x7f]/g, '_' ) || 'backup';
        const headers = new Headers( {
            'Content-Type': 'application/octet-stream',
            'Content-Disposition': 'attachment; filename="' + filename.replace( /[^\x20-\x7e]|["\\]/g, '_' ) + '"; filename*=UTF-8\'\'' + encodeURIComponent( filename ).replace( /['()*]/g, c => '%' + c.charCodeAt( 0 ).toString( 16 ) ),
            'Cache-Control': 'no-store'
        } );
        if ( total !== null ) headers.set( 'Content-Length', String( total ) );
        return headers;
    }

    async function downloadResponse( url, fetcher = fetch, segmentBytes = SEGMENT_BYTES ) {
        const abort = new AbortController();
        const get = range => fetcher( url, {
            headers: { Range: `bytes=${range.start}-${range.end}` },
            credentials: 'same-origin', mode: 'same-origin', redirect: 'error', cache: 'no-store', signal: abort.signal
        } );
        let requested = planSegment( 0, null, segmentBytes );
        let response = await get( requested );
        if ( response.status === 200 ) {
            // A refused link falls through to an ordinary admin page with status 200; never save that as the archive.
            if ( ! /^attachment/i.test( response.headers.get( 'Content-Disposition' ) || '' ) ) {
                if ( response.body ) await response.body.cancel();
                throw new Error( 'Download link is invalid or expired.' );
            }
            const length = response.headers.get( 'Content-Encoding' ) ? null : response.headers.get( 'Content-Length' );
            return new Response( response.body, { headers: attachmentHeaders( response, url, length ) } );
        }
        let range;
        try {
            if ( response.status !== 206 || ! response.body ) throw new Error( 'Download request failed.' );
            range = validateContentRange( response.headers.get( 'Content-Range' ), requested );
        } catch ( error ) {
            abort.abort();
            if ( response.body ) await response.body.cancel();
            throw error;
        }
        const total = range.total;
        const headers = attachmentHeaders( response, url, total );
        let reader = response.body.getReader();
        let received = 0;
        let canceled = false;
        const body = new ReadableStream( {
            async pull( controller ) {
                try {
                    while ( ! canceled ) {
                        const chunk = await reader.read();
                        if ( canceled ) return;
                        if ( ! chunk.done ) {
                            received += chunk.value.byteLength;
                            if ( received > range.end - range.start + 1 ) throw new Error( 'Download segment is too long.' );
                            // Downloads may finish as soon as Content-Length bytes arrive.
                            if ( received === range.end - range.start + 1 ) {
                                const ending = await reader.read();
                                if ( canceled ) return;
                                if ( ! ending.done ) throw new Error( 'Download segment is too long.' );
                            }
                            controller.enqueue( chunk.value );
                            return;
                        }
                        if ( received !== range.end - range.start + 1 ) throw new Error( 'Download segment is incomplete.' );
                        reader.releaseLock();
                        reader = null;
                        if ( range.end === total - 1 ) {
                            controller.close();
                            return;
                        }
                        requested = planSegment( range.end + 1, total, segmentBytes );
                        response = await get( requested );
                        if ( canceled ) return;
                        if ( response.status !== 206 || ! response.body ) throw new Error( 'Download request failed.' );
                        range = validateContentRange( response.headers.get( 'Content-Range' ), requested, total );
                        reader = response.body.getReader();
                        received = 0;
                    }
                } catch ( error ) {
                    if ( ! canceled ) controller.error( error );
                    abort.abort();
                    if ( reader ) await reader.cancel( error );
                    else if ( response.body ) await response.body.cancel( error );
                }
            },
            async cancel() {
                canceled = true;
                abort.abort();
                if ( reader ) await reader.cancel();
            }
        }, { highWaterMark: 0 } );
        return new Response( body, { headers } );
    }

    if ( typeof module !== 'undefined' && module.exports ) {
        module.exports = { planSegment, validateContentRange, downloadUrl, downloadResponse };
    } else {
        self.addEventListener( 'install', event => event.waitUntil( self.skipWaiting() ) );
        self.addEventListener( 'fetch', event => {
            const synthetic = new URL( event.request.url );
            if ( event.request.method !== 'GET' || event.request.mode !== 'navigate' || synthetic.href.split( '?' )[0] !== self.registration.scope + 'file' ) return;
            event.respondWith( ( async () => {
                try {
                    const url = downloadUrl( synthetic.searchParams.get( 'url' ), self.location.origin );
                    return await downloadResponse( url.href );
                } catch ( error ) {
                    // A rejected respondWith shows the browser's generic network error instead of the reason.
                    return new Response( error.message, { status: 502, headers: { 'Content-Type': 'text/plain; charset=utf-8' } } );
                }
            } )() );
        } );
    }
} )();
