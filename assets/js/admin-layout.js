/**
 * JPKCom Post Filter – Layout Admin Page JS
 *
 * Handles:
 *  - Tab switching with URL hash (no page reload)
 *  - Bidirectional colorpicker sync (color swatch ↔ text input)
 *  - Color reset button
 *
 * Progressive enhancement: without JS all tab panels are visible.
 *
 * @package JPKCom_Post_Filter
 * @since   1.0.0
 */

( function () {
    'use strict';

    // -------------------------------------------------------------------------
    // Tab navigation
    // -------------------------------------------------------------------------

    /**
     * @param {NodeListOf<HTMLButtonElement>} buttons
     * @param {NodeListOf<HTMLElement>} panels
     * @param {string} targetId
     */
    function activateTab( buttons, panels, targetId ) {
        buttons.forEach( function ( btn ) {
            const isActive = btn.dataset.tab === targetId;
            btn.classList.toggle( 'is-active', isActive );
            btn.setAttribute( 'aria-selected', isActive ? 'true' : 'false' );
            btn.setAttribute( 'tabindex', isActive ? '0' : '-1' );
        } );

        panels.forEach( function ( panel ) {
            panel.classList.toggle( 'is-hidden', panel.id !== 'tab-' + targetId );
        } );
    }

    function initTabs() {
        const nav     = document.querySelector( '.jpkpf-tab-nav' );
        const buttons = document.querySelectorAll( '.jpkpf-tab-btn' );
        const panels  = document.querySelectorAll( '.jpkpf-tab-panel' );

        if ( ! nav || ! buttons.length || ! panels.length ) {
            return;
        }

        // Progressive enhancement: hide all panels initially, JS takes over
        panels.forEach( function ( panel ) {
            panel.classList.add( 'is-hidden' );
        } );

        // Set ARIA roles
        nav.setAttribute( 'role', 'tablist' );
        buttons.forEach( function ( btn ) {
            btn.setAttribute( 'role', 'tab' );
            btn.setAttribute( 'aria-controls', 'tab-' + btn.dataset.tab );
            btn.setAttribute( 'tabindex', '-1' );
        } );
        panels.forEach( function ( panel ) {
            panel.setAttribute( 'role', 'tabpanel' );
        } );

        // Determine initial active tab from URL hash
        const hash       = window.location.hash.replace( '#', '' );
        const tabFromHash = hash && document.getElementById( 'tab-' + hash ) ? hash : null;
        const firstTab   = buttons[ 0 ] ? buttons[ 0 ].dataset.tab : null;
        const initial    = tabFromHash || firstTab;

        if ( initial ) {
            activateTab( buttons, panels, initial );
        }

        // Button click handler
        buttons.forEach( function ( btn ) {
            btn.addEventListener( 'click', function () {
                const id = btn.dataset.tab;
                activateTab( buttons, panels, id );
                history.replaceState( null, '', '#' + id );
            } );
        } );

        // Keyboard navigation (arrow keys within tablist)
        nav.addEventListener( 'keydown', function ( e ) {
            const btns  = Array.from( buttons );
            const idx   = btns.indexOf( document.activeElement );
            if ( idx === -1 ) return;

            let next = -1;
            if ( e.key === 'ArrowRight' || e.key === 'ArrowDown' ) {
                next = ( idx + 1 ) % btns.length;
            } else if ( e.key === 'ArrowLeft' || e.key === 'ArrowUp' ) {
                next = ( idx - 1 + btns.length ) % btns.length;
            } else if ( e.key === 'Home' ) {
                next = 0;
            } else if ( e.key === 'End' ) {
                next = btns.length - 1;
            }

            if ( next !== -1 ) {
                e.preventDefault();
                btns[ next ].focus();
                btns[ next ].click();
            }
        } );
    }

    // -------------------------------------------------------------------------
    // Colorpicker sync
    // -------------------------------------------------------------------------

    /** @param {string} val @returns {boolean} */
    function isValidHex( val ) {
        return /^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/.test( val.trim() );
    }

    /**
     * Value for the swatch: input[type=color] only takes #rrggbb. Without a
     * hex color in the text field it shows the default, or white when that is
     * none either (transparent, currentColor). It is never disabled: a color
     * can always be picked.
     *
     * @param {string} val
     * @param {string} defaultVal
     * @returns {string}
     */
    function swatchColor( val, defaultVal ) {
        const hex = isValidHex( val ) ? val.trim() : ( isValidHex( defaultVal ) ? defaultVal.trim() : '#ffffff' );
        return hex.length === 4 ? hex.replace( /[0-9a-fA-F]/g, '$&$&' ) : hex;
    }

    /** @param {HTMLElement} field */
    function initColorField( field ) {
        const swatch = field.querySelector( '.jpkpf-color-swatch' );
        const text   = field.querySelector( '.jpkpf-color-text' );
        const reset  = field.querySelector( '.jpkpf-color-reset' );

        if ( ! swatch || ! text ) return;

        const defaultVal = text.getAttribute( 'placeholder' ) || '';

        function syncSwatch() {
            swatch.value = swatchColor( text.value, defaultVal );
        }

        text.addEventListener( 'input', syncSwatch );
        syncSwatch();

        // Only a picked color goes into the text field: an empty field means
        // "not set" and must stay empty.
        swatch.addEventListener( 'input', function () {
            text.value = swatch.value;
        } );

        if ( reset ) {
            reset.addEventListener( 'click', function () {
                text.value = '';
                syncSwatch();
            } );
        }
    }

    function initColorFields() {
        document.querySelectorAll( '.jpkpf-color-field' ).forEach( initColorField );
    }

    // -------------------------------------------------------------------------
    // Tab reset buttons
    // -------------------------------------------------------------------------

    function initTabResetButtons() {
        document.querySelectorAll( '.jpkpf-tab-reset-btn' ).forEach( function ( btn ) {
            btn.addEventListener( 'click', function () {
                var msg = btn.dataset.confirm || '';
                if ( ! window.confirm( msg ) ) {
                    return;
                }

                var tabId = btn.dataset.tab;
                var panel = document.getElementById( 'tab-' + tabId );
                if ( ! panel ) { return; }

                // 1. Click each individual color-reset button → clears text + syncs swatch
                panel.querySelectorAll( '.jpkpf-color-field .jpkpf-color-reset' ).forEach( function ( resetBtn ) {
                    resetBtn.click();
                } );

                // 2. Reset remaining css_vars inputs (text, number, select) outside color fields: empty = default
                panel.querySelectorAll( '[name*="css_vars"]' ).forEach( function ( el ) {
                    if ( el.closest( '.jpkpf-color-field' ) ) { return; }
                    el.value = '';
                } );
            } );
        } );
    }

    // -------------------------------------------------------------------------
    // Boot
    // -------------------------------------------------------------------------

    document.addEventListener( 'DOMContentLoaded', function () {
        initTabs();
        initColorFields();
        initTabResetButtons();
    } );

}() );
