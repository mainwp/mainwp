'use strict';

const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );
const test = require( 'node:test' );

const source = fs.readFileSync( require.resolve( '../../assets/js/mainwp-plugins-themes.js' ), 'utf8' );
const start = source.indexOf( '// Unavailable activations explain their requirements' );
const end = source.indexOf( '//Ignore plugin', start );
assert.ok( start >= 0 && end > start );
const setup = source.slice( start, end );
const buttonSelector = '.mainwp-incompatible-activation[aria-disabled="true"]';
const popupSelector = '.mainwp-activation-compatibility-tooltip';

function harness() {
    const handlers = [];
    const timers = new Map();
    const elements = new Map();
    let timerId = 0;
    const document = { activeElement: null, getElementById: id => elements.get( id ) };
    const window = {};
    const eventTarget = owner => ( {
        on( events, selector, handler ) {
            if ( typeof selector === 'function' ) { handler = selector; selector = null; }
            for ( const event of events.split( ' ' ) ) handlers.push( { owner, event: event.split( '.' )[ 0 ], selector, handler } );
            return this;
        }
    } );
    const targets = new Map( [ [ document, eventTarget( document ) ], [ window, eventTarget( window ) ] ] );
    const jQuery = element => {
        if ( typeof element === 'function' ) { element(); return; }
        if ( targets.has( element ) ) return targets.get( element );
        return {
            element,
            data( key, ...values ) {
                if ( values.length ) { element.data[ key ] = values[ 0 ]; return this; }
                return element.data[ key ];
            },
            popup( action ) {
                if ( typeof action === 'object' ) {
                    element.initializations.push( action );
                    element.popup = action.popup.element;
                } else {
                    element.actions.push( action );
                    element.popup.visible = action === 'show';
                }
                return this;
            }
        };
    };
    vm.runInNewContext( setup, {
        jQuery, document, window,
        setTimeout: callback => { timers.set( ++timerId, callback ); return timerId; },
        clearTimeout: id => timers.delete( id )
    } );
    function control( id ) {
        const element = () => ( {
            data: {}, hover: false,
            contains( target ) { return target === this || target?.parent === this; },
            matches() { return this.hover; }
        } );
        const popup = element();
        const button = Object.assign( element(), {
            actions: [], initializations: [],
            getAttribute: () => id,
            focus() { document.activeElement = this; }
        } );
        elements.set( id, popup );
        return { button, popup };
    }
    function fire( event, target, selector = buttonSelector, extra = {} ) {
        const value = {
            target, prevented: false, stopped: false,
            preventDefault() { this.prevented = true; },
            stopPropagation() { this.stopped = true; },
            ...extra
        };
        for ( const item of handlers ) {
            if ( item.event === event && item.selector === selector && item.owner === ( selector === 'window' ? window : document ) ) {
                item.handler.call( target, value );
            }
        }
        return value;
    }
    return {
        document, control, fire,
        outside( target = {} ) { return fire( 'pointerdown', target, null ); },
        escape() { return fire( 'keydown', document, null, { key: 'Escape' } ); },
        flush() { for ( const [ id, callback ] of timers ) { timers.delete( id ); callback(); } },
        windowEvent( event ) {
            for ( const item of handlers.filter( item => item.owner === window && item.event === event ) ) item.handler();
        }
    };
}

test( 'keyboard focus opens the associated reason and initializes its popup once', () => {
    const h = harness();
    const { button, popup } = h.control( 'reason-1' );
    button.focus();
    h.fire( 'focusin', button );
    h.fire( 'mouseenter', button );
    assert.equal( popup.visible, true );
    assert.equal( button.initializations.length, 1 );
    assert.equal( button.popup, popup );
} );

for ( const key of [ 'Enter', ' ' ] ) {
    test( `${ JSON.stringify( key ) } reveals the reason and blocks activation`, () => {
        const h = harness();
        const { button, popup } = h.control( 'reason-1' );
        const event = h.fire( 'keydown', button, buttonSelector, { key } );
        assert.equal( popup.visible, true );
        assert.equal( event.prevented, true );
        assert.equal( event.stopped, true );
    } );
}

test( 'tap/click focuses the unavailable button and blocks its default action', () => {
    const h = harness();
    const { button, popup } = h.control( 'reason-1' );
    const event = h.fire( 'click', button );
    assert.equal( h.document.activeElement, button );
    assert.equal( popup.visible, true );
    assert.equal( event.prevented, true );
    assert.equal( event.stopped, true );
} );

test( 'Escape dismisses the reason while retaining keyboard focus', () => {
    const h = harness();
    const { button, popup } = h.control( 'reason-1' );
    button.focus();
    h.fire( 'focusin', button );
    const event = h.escape();
    assert.equal( popup.visible, false );
    assert.equal( h.document.activeElement, button );
    assert.equal( event.prevented, true );
    assert.equal( h.escape().prevented, false );
} );

test( 'the reason remains open while its button or popup is hovered or focused', () => {
    const h = harness();
    const { button, popup } = h.control( 'reason-1' );
    h.fire( 'mouseenter', button );
    for ( const target of [ button, popup ] ) {
        target.hover = true;
        h.fire( 'mouseleave', button );
        h.flush();
        assert.equal( popup.visible, true );
        target.hover = false;
    }
    button.focus();
    h.fire( 'mouseleave', button );
    h.flush();
    assert.equal( popup.visible, true );
    h.document.activeElement = null;
    h.fire( 'focusout', button );
    h.flush();
    assert.equal( popup.visible, false );
} );

test( 'crossing into the popup cancels delayed dismissal', () => {
    const h = harness();
    const { button, popup } = h.control( 'reason-1' );
    h.fire( 'mouseenter', button );
    h.fire( 'mouseleave', button );
    h.fire( 'mouseenter', popup, popupSelector );
    h.flush();
    assert.equal( popup.visible, true );
    h.fire( 'mouseleave', popup, popupSelector );
    h.flush();
    assert.equal( popup.visible, false );
} );

test( 'outside taps dismiss, while button and popup taps retain the reason', () => {
    const h = harness();
    const { button, popup } = h.control( 'reason-1' );
    h.fire( 'click', button );
    for ( const target of [ button, popup, { parent: popup } ] ) {
        h.outside( target );
        assert.equal( popup.visible, true );
    }
    h.outside();
    assert.equal( popup.visible, false );
} );

test( 'newly rendered controls work and opening another reason closes the first', () => {
    const h = harness();
    const first = h.control( 'reason-1' );
    h.fire( 'focusin', first.button );
    const second = h.control( 'reason-2' );
    h.fire( 'focusin', second.button );
    assert.equal( first.popup.visible, false );
    assert.equal( second.popup.visible, true );
} );

for ( const event of [ 'resize', 'scroll' ] ) {
    test( `${ event } dismisses a popup that could otherwise become detached from its control`, () => {
        const h = harness();
        const { button, popup } = h.control( 'reason-1' );
        h.fire( 'click', button );
        h.windowEvent( event );
        assert.equal( popup.visible, false );
    } );
}
