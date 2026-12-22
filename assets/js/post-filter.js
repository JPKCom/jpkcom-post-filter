/**
 * JPKCom Post Filter – Frontend JavaScript
 *
 * Handles:
 * - AJAX filter requests with DOM-swap
 * - URL updates via history.pushState (no full page reload)
 * - No-JS fallback: terms that carry an href work as normal anchor navigation
 *   (which terms do is decided server-side, see jpkcom_postfilter_term_href())
 * - Accessibility: aria-live region, aria-pressed (buttons) / aria-current (links), focus management
 * - prefers-reduced-motion: disables animations
 *
 * Two integration modes:
 *   Auto-inject:  [data-jpkpf-wrapper] wraps both filter bar and results.
 *   Shortcode:    [data-jpkpf-filter-bar][data-jpkpf-post-type] and
 *                 [data-jpkpf-results][data-jpkpf-post-type] are paired by JS.
 *
 * @package   JPKCom_Post_Filter
 * @since     1.0.0
 */

/* global jpkcomPostFilter */

( function () {
	'use strict';

	// Guard: only run when data is available (i.e., plugin is active on page)
	if ( typeof window.jpkcomPostFilter === 'undefined' ) {
		return;
	}

	const cfg = window.jpkcomPostFilter;

	// Result zone => AbortController of its in-flight request.
	const pendingRequests = new WeakMap();

	// Controllers of requests started by back/forward (not by a click).
	const popstateRequests = new WeakSet();

	// Result zone => the URL whose results it currently shows. Not always the
	// address bar: back/forward moves the address bar before the zone follows.
	const shownUrls = new WeakMap();

	/**
	 * Initialize all filter UIs on the page.
	 *
	 * Auto-inject mode: find [data-jpkpf-wrapper] elements.
	 * Shortcode mode:   pair [data-jpkpf-filter-bar][data-jpkpf-post-type]
	 *                   with [data-jpkpf-results][data-jpkpf-post-type].
	 */
	function init() {
		// Auto-inject: wrapper contains both filter bar and results
		document.querySelectorAll( '[data-jpkpf-wrapper]' ).forEach( initWrapper );

		// Shortcode / Block: standalone filter bar paired with results by post type
		document.querySelectorAll( '[data-jpkpf-filter-bar][data-jpkpf-post-type]' ).forEach( function ( filterBar ) {
			// Skip filter bars already inside a wrapper (handled above)
			if ( filterBar.closest( '[data-jpkpf-wrapper]' ) ) {
				return;
			}

			const postType = filterBar.getAttribute( 'data-jpkpf-post-type' );
			const baseUrl  = filterBar.getAttribute( 'data-jpkpf-base-url' ) || '';
			const results  = document.querySelector(
				'[data-jpkpf-results][data-jpkpf-post-type="' + CSS.escape( postType ) + '"]'
			);

			if ( results ) {
				initShortcodeFilter( filterBar, results, baseUrl );
			}
		} );
	}

	/**
	 * Initialize a single auto-inject filter wrapper.
	 *
	 * @param {HTMLElement} wrapper
	 */
	function initWrapper( wrapper ) {
		const filterBar  = wrapper.querySelector( '[data-jpkpf-filter-bar]' );
		const resultZone = wrapper.querySelector( '[data-jpkpf-results]' );
		const liveRegion = wrapper.querySelector( '[data-jpkpf-live-region]' );
		const baseUrl    = wrapper.getAttribute( 'data-jpkpf-base-url' ) || '';

		if ( ! filterBar || ! resultZone ) {
			return;
		}

		initFilterUI( filterBar, resultZone, liveRegion, baseUrl );
	}

	/**
	 * Initialize a shortcode-mode filter bar/results pair.
	 *
	 * @param {HTMLElement} filterBar
	 * @param {HTMLElement} resultZone
	 * @param {string}      baseUrl
	 */
	function initShortcodeFilter( filterBar, resultZone, baseUrl ) {
		const liveRegion = filterBar.querySelector( '[data-jpkpf-live-region]' );
		initFilterUI( filterBar, resultZone, liveRegion, baseUrl );
	}

	/**
	 * Wire up filter buttons, reset, dropdowns, and popstate for a
	 * filter bar / results zone pair.
	 *
	 * @param {HTMLElement}      filterBar
	 * @param {HTMLElement}      resultZone
	 * @param {HTMLElement|null} liveRegion
	 * @param {string}           baseUrl
	 */
	function initFilterUI( filterBar, resultZone, liveRegion, baseUrl ) {
		// 1.7.1 list-partial overrides still print aria-live/aria-atomic on the
		// result zone (the script swaps innerHTML only): drop them so screen readers
		// hear the status line instead of the whole list. Never the live region.
		resultZone.removeAttribute( 'aria-live' );
		resultZone.removeAttribute( 'aria-atomic' );

		// Enhance filter terms with their state attribute and click handlers
		const filterBtns = filterBar.querySelectorAll( '.jpkpf-filter-btn[data-filter-term]' );
		filterBtns.forEach( function ( btn ) {
			// Normalise the state attribute to the element type (also markup
			// from theme overrides: a link with aria-pressed becomes aria-current)
			setTermActive( btn, isTermActive( btn ) );

			btn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				if ( cfg.plusMinusMode ) {
					handlePlusMinusClick( btn, false, filterBar, resultZone, liveRegion, baseUrl );
				} else {
					toggleFilter( btn, filterBar, resultZone, liveRegion, baseUrl );
				}
			} );
		} );

		// Reset button
		const resetBtn = filterBar.querySelector( '.jpkpf-filter-reset' );
		if ( resetBtn ) {
			resetBtn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				resetFilters( filterBar, resultZone, liveRegion, baseUrl );
			} );
		}

		// Dropdown: toggle open/close
		const dropdownTriggers = filterBar.querySelectorAll( '.jpkpf-filter-dropdown-trigger' );
		dropdownTriggers.forEach( function ( trigger ) {
			trigger.addEventListener( 'click', function () {
				const expanded = trigger.getAttribute( 'aria-expanded' ) === 'true';
				trigger.setAttribute( 'aria-expanded', expanded ? 'false' : 'true' );
				const panel = dropdownPanel( trigger );
				if ( panel ) {
					panel.classList.toggle( 'is-open', ! expanded );
				}
			} );
		} );

		// Close dropdowns on outside click
		document.addEventListener( 'click', function ( e ) {
			dropdownTriggers.forEach( function ( trigger ) {
				const panel = dropdownPanel( trigger );
				if ( panel && ! trigger.contains( e.target ) && ! panel.contains( e.target ) ) {
					trigger.setAttribute( 'aria-expanded', 'false' );
					panel.classList.remove( 'is-open' );
				}
			} );
		} );

		// Handle browser back/forward navigation.
		//
		// The history entry created by the *initial* page load carries no state
		// at all, so a plain `if ( e.state && e.state.jpkpf )` did nothing when
		// the user went back to it: the address bar returned to the unfiltered
		// archive while the results zone kept showing the filtered list, and the
		// filter buttons stayed pressed. Falling back to location.href re-fetches
		// whatever URL the entry actually points at, which is correct for both
		// the initial entry and any entry pushed by another script.
		shownUrls.set( resultZone, absoluteUrl( location.href ) );

		window.addEventListener( 'popstate', function ( e ) {
			const url = ( e.state && e.state.jpkpf ) ? e.state.url : location.href;

			// An in-page anchor or a back step between two #hash entries of the
			// same page fires popstate too. The zone already shows that page;
			// fetching it again was pointless, and when the fetch failed the
			// reload onto the same URL was another hash navigation - another
			// popstate, an endless loop (measured: ~60 requests a second).
			if ( withoutHash( url ) === withoutHash( shownUrls.get( resultZone ) || '' ) ) {
				// Back where the zone already is - but a request started by an
				// earlier back/forward step may still be on its way, and its
				// answer (or its failure) belongs to an entry the user has
				// already left. Cancel it and put the buttons back on this one.
				//
				// Only such a request: a click still loading when the user
				// follows an in-page #anchor (a theme's "back to top") fires
				// popstate for the same page too, and must not be undone.
				const pending = pendingRequests.get( resultZone );
				if ( pending && popstateRequests.has( pending ) ) {
					pending.abort();
					pendingRequests.delete( resultZone );
					resultZone.classList.remove( 'jpkpf-loading' );
					resultZone.setAttribute( 'aria-busy', 'false' );
					if ( liveRegion ) {
						liveRegion.textContent = '';
					}
					syncButtonsToUrl( filterBar, baseUrl );
				}
				return;
			}

			syncButtonsToUrl( filterBar, baseUrl );
			fetchResults( url, resultZone, liveRegion, false, filterBar, baseUrl );
		} );

		// Feature: +/- mode — add the toggles after all listeners are set
		if ( cfg.plusMinusMode ) {
			initPlusMinus( filterBar, resultZone, liveRegion, baseUrl );
		}

		// Feature: show-more threshold
		if ( cfg.showMore && cfg.showMore.enabled ) {
			initShowMore( filterBar );
		}

		// Apply initial group limits (e.g. when filters are pre-selected server-side)
		enforceLimits( filterBar );
	}

	/**
	 * The panel a dropdown trigger opens.
	 *
	 * Looked up in the trigger's own group: two filter bars with a shared
	 * taxonomy had the same panel id until 1.7.3 (theme overrides of the
	 * template still do), and getElementById() finds the first one only.
	 *
	 * @param {HTMLElement} trigger
	 * @return {HTMLElement|null}
	 */
	function dropdownPanel( trigger ) {
		const group = trigger.closest( '.jpkpf-filter-dropdown-group' );

		return ( group && group.querySelector( '.jpkpf-filter-dropdown-panel' ) )
			|| document.getElementById( trigger.getAttribute( 'aria-controls' ) );
	}

	/**
	 * Toggle a filter button's active state and fetch new results.
	 *
	 * @param {HTMLElement}      btn
	 * @param {HTMLElement}      filterBar
	 * @param {HTMLElement}      resultZone
	 * @param {HTMLElement|null} liveRegion
	 * @param {string}           baseUrl
	 */
	function toggleFilter( btn, filterBar, resultZone, liveRegion, baseUrl ) {
		if ( btn.getAttribute( 'aria-disabled' ) === 'true' ) { return; }

		const isActive = isTermActive( btn );

		setTermActive( btn, ! isActive );

		enforceLimits( filterBar );
		updateResetButton( filterBar );
		updateDropdownTriggers( filterBar );

		const url = buildFilterUrl( filterBar, baseUrl );
		fetchResults( url, resultZone, liveRegion, true, filterBar, baseUrl );
	}

	/**
	 * Set the filter buttons to match the current address-bar URL.
	 *
	 * Used on back/forward: the results zone is re-fetched from the URL, and the
	 * buttons have to follow, or the bar claims a selection the list no longer
	 * shows.
	 *
	 * @param {HTMLElement} filterBar
	 * @param {string}      baseUrl
	 */
	function syncButtonsToUrl( filterBar, baseUrl ) {
		let basePath = '/';
		try {
			basePath = new URL( baseUrl, location.origin ).pathname;
		} catch ( err ) {
			// baseUrl unparseable — take the pathname as it is.
		}

		const active = activeFiltersFromPath( location.pathname, basePath, cfg );

		filterBar.querySelectorAll( '.jpkpf-filter-btn[data-filter-term]' ).forEach( function ( btn ) {
			const tax  = btn.getAttribute( 'data-filter-taxonomy' );
			const term = btn.getAttribute( 'data-filter-term' );
			const on   = !! ( active[ tax ] && active[ tax ].indexOf( decodeSlug( term ) ) !== -1 );

			setTermActive( btn, on );
		} );

		enforceLimits( filterBar );
		updateResetButton( filterBar );
		updateDropdownTriggers( filterBar );
		refreshShowMore( filterBar );
	}

	/**
	 * A slug or path segment without percent-encoding, for comparing.
	 *
	 * WordPress stores non-Latin slugs percent-encoded in lower case; an address
	 * typed or copied from elsewhere may have them in upper case, and the
	 * server accepts both.
	 *
	 * @param {string} text
	 * @return {string}
	 */
	function decodeSlug( text ) {
		try {
			return decodeURIComponent( text );
		} catch ( err ) {
			return String( text ).toLowerCase();
		}
	}

	/**
	 * Read the selection out of a filter URL's path, the same way the PHP side
	 * does: segments in filter-group order, '_' meaning "no selection in this
	 * group".
	 *
	 * Kept free of the DOM so it can be lifted out and tested.
	 *
	 * @param {string} pathname The path of the page.
	 * @param {string} basePath The path of the archive the filter belongs to.
	 * @param {Object} config   The localised config (endpoint, filterGroupOrder).
	 * @return {Object<string, string[]>} Taxonomy => decoded term slugs.
	 */
	function activeFiltersFromPath( pathname, basePath, config ) {
		const segments = function ( path ) {
			return path.split( '/' ).filter( Boolean ).map( decodeSlug );
		};
		const groups = config.filterGroupOrder || [];
		const base   = segments( basePath );
		let parts    = segments( pathname );
		const active = {};

		if ( base.every( function ( segment, index ) { return parts[ index ] === segment; } ) ) {
			parts = parts.slice( base.length );
		}

		if ( parts[ 0 ] !== decodeSlug( config.endpoint || 'filter' ) ) {
			return active;
		}

		parts.slice( 1 ).forEach( function ( segment, index ) {
			if ( segment !== '_' && groups[ index ] ) {
				active[ groups[ index ] ] = segment.split( '+' );
			}
		} );

		return active;
	}

	/**
	 * Whether a filter term (button or link) is selected. The class is the one
	 * source of truth; the state attribute is derived from it.
	 *
	 * @param {HTMLElement} el
	 * @return {boolean}
	 */
	function isTermActive( el ) {
		return el.classList.contains( 'is-active' );
	}

	/**
	 * Set a filter term's state. Mirrors jpkcom_postfilter_term_link_attributes():
	 * a button carries aria-pressed, a link aria-current="true" while active
	 * (aria-pressed is not valid on a link).
	 *
	 * @param {HTMLElement} el
	 * @param {boolean}     active
	 */
	function setTermActive( el, active ) {
		el.classList.toggle( 'is-active', !! active );
		if ( el.tagName === 'BUTTON' ) {
			el.setAttribute( 'aria-pressed', active ? 'true' : 'false' );
			el.removeAttribute( 'aria-current' );
		} else {
			el.removeAttribute( 'aria-pressed' );
			if ( active ) {
				el.setAttribute( 'aria-current', 'true' );
			} else {
				el.removeAttribute( 'aria-current' );
			}
		}
	}

	/**
	 * Reset all active filters and fetch unfiltered results.
	 *
	 * @param {HTMLElement}      filterBar
	 * @param {HTMLElement}      resultZone
	 * @param {HTMLElement|null} liveRegion
	 * @param {string}           baseUrl
	 */
	function resetFilters( filterBar, resultZone, liveRegion, baseUrl ) {
		filterBar.querySelectorAll( '.jpkpf-filter-btn[data-filter-term]' ).forEach( function ( btn ) {
			setTermActive( btn, false );
		} );

		enforceLimits( filterBar );
		updateResetButton( filterBar );
		updateDropdownTriggers( filterBar );
		refreshShowMore( filterBar );

		fetchResults( baseUrl, resultZone, liveRegion, true, filterBar, baseUrl );
	}

	/**
	 * Sync dropdown trigger active state and count badge with current selection.
	 *
	 * Called after every filter toggle and reset so the trigger button reflects
	 * how many items are selected inside its panel without a page reload.
	 *
	 * @param {HTMLElement} filterBar
	 */
	function updateDropdownTriggers( filterBar ) {
		filterBar.querySelectorAll( '.jpkpf-filter-dropdown-group' ).forEach( function ( group ) {
			var trigger = group.querySelector( '.jpkpf-filter-dropdown-trigger' );
			if ( ! trigger ) {
				return;
			}

			var activeCount = group.querySelectorAll( '.jpkpf-filter-btn.is-active[data-filter-term]' ).length;
			trigger.classList.toggle( 'is-active', activeCount > 0 );

			var badge = trigger.querySelector( '.jpkpf-filter-count' );

			if ( activeCount > 0 ) {
				if ( ! badge ) {
					badge = document.createElement( 'span' );
					badge.className = 'jpkpf-filter-count';
					trigger.appendChild( badge );
				}
				badge.textContent = String( activeCount );
			} else if ( badge ) {
				badge.remove();
			}
		} );
	}

	/**
	 * Show or hide the reset button based on whether any filter is active.
	 *
	 * The button is always present in the DOM (rendered with the `hidden`
	 * attribute when no filters are active on initial load). This function
	 * keeps its visibility in sync after JS-driven filter toggles.
	 * When data-jpkpf-reset-mode="always" the button is never hidden by JS.
	 *
	 * @param {HTMLElement} filterBar
	 */
	function updateResetButton( filterBar ) {
		const resetBtn = filterBar.querySelector( '.jpkpf-filter-reset' );
		if ( ! resetBtn ) {
			return;
		}
		if ( resetBtn.getAttribute( 'data-jpkpf-reset-mode' ) === 'always' ) {
			return;
		}
		const hasActive = !! filterBar.querySelector( '.jpkpf-filter-btn.is-active[data-filter-term]' );
		resetBtn.hidden = ! hasActive;
	}

	/**
	 * Build the filter URL from currently active filter buttons in a filter bar.
	 *
	 * @param {HTMLElement} filterBar
	 * @param {string}      baseUrl
	 * @returns {string}
	 */
	function buildFilterUrl( filterBar, baseUrl ) {
		// Collect active filters grouped by taxonomy
		const active = {};
		filterBar.querySelectorAll( '.jpkpf-filter-btn.is-active[data-filter-term]' ).forEach( function ( btn ) {
			const taxonomy = btn.getAttribute( 'data-filter-taxonomy' );
			const term     = btn.getAttribute( 'data-filter-term' );
			if ( taxonomy && term ) {
				if ( ! active[ taxonomy ] ) {
					active[ taxonomy ] = [];
				}
				active[ taxonomy ].push( term );
			}
		} );

		return buildFilterUrlFromMap( active, cfg, baseUrl );
	}

	/**
	 * Build a filter URL from a taxonomy => slugs map.
	 *
	 * Mirrors jpkcom_postfilter_get_filter_url() in includes/url-routing.php,
	 * and tests/test-filter-url.php holds the two to the same case list. Slugs
	 * are de-duplicated and sorted with the default sort, which for slugs is
	 * the byte order PHP's sort( SORT_STRING ) uses. The server answers any
	 * other spelling of a selection with a redirect (or, for a fragment, as
	 * the same selection), so a drift here costs every visitor a redirect.
	 *
	 * Kept free of the DOM so it can be lifted out and tested.
	 *
	 * @param {Object<string, string[]>} active  Taxonomy => term slugs.
	 * @param {Object}                   config  The localised config (endpoint, maxFilterCombos, filterGroupOrder).
	 * @param {string}                   baseUrl Archive base URL.
	 * @returns {string}
	 */
	function buildFilterUrlFromMap( active, config, baseUrl ) {
		const endpoint = config.endpoint || 'filter';
		const base     = baseUrl.endsWith( '/' ) ? baseUrl : baseUrl + '/';

		const map = {};
		Object.keys( active ).forEach( function ( taxonomy ) {
			const seen  = {};
			const slugs = ( active[ taxonomy ] || [] ).filter( function ( slug ) {
				if ( ! slug || seen[ slug ] ) {
					return false;
				}
				seen[ slug ] = true;
				return true;
			} );
			if ( slugs.length > 0 ) {
				map[ taxonomy ] = slugs.sort();
			}
		} );

		if ( Object.keys( map ).length === 0 ) {
			return base;
		}

		const groupOrder = ( config.filterGroupOrder && config.filterGroupOrder.length )
			? config.filterGroupOrder
			: Object.keys( map );

		// Enforce max_filter_combos: limit number of active taxonomy groups
		const maxCombos = parseInt( String( config.maxFilterCombos || 0 ), 10 );
		if ( maxCombos > 0 && Object.keys( map ).length > maxCombos ) {
			let kept = 0;
			groupOrder.forEach( function ( taxonomy ) {
				if ( map[ taxonomy ] ) {
					if ( kept < maxCombos ) {
						kept++;
					} else {
						delete map[ taxonomy ];
					}
				}
			} );
		}

		// Build segments positionally, matching the configured group order.
		// Empty positions get a '_' placeholder (same logic as PHP's get_filter_url).
		const segments = [];
		let lastNonEmpty = -1;

		groupOrder.forEach( function ( taxonomy, index ) {
			if ( map[ taxonomy ] ) {
				segments.push( map[ taxonomy ].join( '+' ) );
				lastNonEmpty = index;
			} else {
				segments.push( '_' );
			}
		} );

		// Trim trailing '_' placeholders (same as PHP)
		const trimmed = segments.slice( 0, lastNonEmpty + 1 );

		if ( trimmed.length === 0 ) {
			return base;
		}

		return base + endpoint + '/' + trimmed.join( '/' ) + '/';
	}

	/**
	 * Text for the live region after a swap.
	 *
	 * @param {HTMLElement} newZone    Results zone of the response.
	 * @param {HTMLElement} resultZone Results zone in the page.
	 * @return {string}
	 */
	function resultsAnnouncement( newZone, resultZone ) {
		const status = newZone.getAttribute( 'data-jpkpf-status' );
		if ( status ) {
			return status;
		}
		if ( resultZone.querySelector( '.jpkpf-no-results' ) ) {
			return cfg.i18n.noResults || 'No posts found.';
		}
		return cfg.i18n.filterActive || 'Filter active';
	}

	/**
	 * Fetch filtered results via AJAX and update the DOM.
	 *
	 * @param {string}           url
	 * @param {HTMLElement}      resultZone
	 * @param {HTMLElement|null} liveRegion
	 * @param {boolean}          pushState Whether to update browser history.
	 * @param {HTMLElement}      [filterBar] Bar to re-sync when the request fails.
	 * @param {string}           [baseUrl]   Its archive base URL.
	 */
	function fetchResults( url, resultZone, liveRegion, pushState, filterBar, baseUrl ) {
		// A newer click supersedes an unfinished request for the same zone.
		// Without this, two quick clicks raced and the slower answer won.
		const previous = pendingRequests.get( resultZone );
		if ( previous ) {
			previous.abort();
		}
		const controller = typeof AbortController === 'function' ? new AbortController() : null;
		if ( controller ) {
			pendingRequests.set( resultZone, controller );
			if ( ! pushState ) {
				popstateRequests.add( controller );
			}
		}

		// Show loading state
		resultZone.classList.add( 'jpkpf-loading' );
		resultZone.setAttribute( 'aria-busy', 'true' );

		if ( liveRegion ) {
			liveRegion.textContent = cfg.i18n.loading || 'Loading…';
		}

		const requestUrl = fragmentUrl( url );

		fetch( requestUrl, {
			method: 'GET',
			headers: {
				'X-Requested-With': 'XMLHttpRequest',
			},
			credentials: 'same-origin',
			signal: controller ? controller.signal : undefined,
		} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					const error      = new Error( 'Network response was not ok: ' + response.status );
					error.httpStatus = response.status;
					error.rejected   = response.headers.has( 'X-Jpkpf-Reject' );
					throw error;
				}
				return response.text();
			} )
			.then( function ( html ) {
				// Parse the returned HTML and extract the results zone
				const parser  = new DOMParser();
				const doc     = parser.parseFromString( html, 'text/html' );
				const newZone = doc.querySelector( '[data-jpkpf-results]' );

				if ( ! newZone ) {
					// A response without a results zone never means "no posts".
					// Every list template renders the zone first and puts its
					// empty-state message inside it, and in auto-inject mode
					// render_zero_results_fallback() guarantees one — so a zero
					// result arrives here as a zone containing that message.
					//
					// This branch means the fragment did not survive the way
					// out. An HTML minifier that strips comments used to be
					// enough (Autoptimize, stock settings: 18 300 B became 0 B);
					// the server names what it found in
					// [data-jpkpf-fragment-error]. Until 1.4.4 this wrote the
					// no-results message into the zone, which turned a broken
					// response into a plausible wrong answer: the filter looked
					// like it worked and reported no matches on every click.
					//
					// Reloading is slower than a swap and always correct — it is
					// the server-rendered answer for the very same URL.
					if ( cfg.debug ) {
						const reason = doc.querySelector( '[data-jpkpf-fragment-error]' );
						// eslint-disable-next-line no-console
						console.warn(
							'[jpkcom-post-filter] No results zone in fragment response' +
							( reason ? ' (' + reason.getAttribute( 'data-jpkpf-fragment-error' ) + ')' : '' ) +
							' — falling back to a full page load:',
							requestUrl
						);
					}

					loadUrl( url );
					return;
				}

				// Swap content
				resultZone.innerHTML = newZone.innerHTML;
				shownUrls.set( resultZone, absoluteUrl( url ) );
				clearFetchError( resultZone );

				// Swap standalone pagination blocks (outside [data-jpkpf-results])
				swapPagination( doc, resultZone );

				// Update history
				if ( pushState ) {
					history.pushState( { jpkpf: true, url }, document.title, url );
				}

				// Announce to screen readers: the zone's own status line (1.7.2).
				// Without one (a theme override of a list partial) the message
				// is "No posts found." only when the zone says so, otherwise
				// "Filter active" - a count taken from the DOM was wrong for
				// the theme's own loop and for block themes (1.5.0, 1.7.1).
				//
				// The zone that stays in the page carries the status line too,
				// and loses a stale one when the response has none.
				const status = newZone.getAttribute( 'data-jpkpf-status' );
				if ( status ) {
					resultZone.setAttribute( 'data-jpkpf-status', status );
				} else {
					resultZone.removeAttribute( 'data-jpkpf-status' );
				}

				if ( liveRegion ) {
					liveRegion.textContent = resultsAnnouncement( newZone, resultZone );
				}

				// Move focus to results for screen reader users
				resultZone.setAttribute( 'tabindex', '-1' );
				resultZone.focus( { preventScroll: true } );
			} )
			.catch( function ( error ) {
				// Superseded by a newer click - that request owns the zone now.
				if ( error && error.name === 'AbortError' ) {
					return;
				}

				if ( cfg.debug ) {
					// eslint-disable-next-line no-console
					console.error( '[jpkcom-post-filter] Fetch error:', error );
				}

				const status = ( error && error.httpStatus ) ? error.httpStatus : 0;

				// Back/forward has already moved the address bar, so there is
				// no "last state that worked" to stay on: load the popped URL,
				// as every error did before 1.5.0. Keeping the old list under
				// the new address and buttons would contradict both.
				if ( ! pushState ) {
					loadUrl( url );
					return;
				}

				// A click can also land here after superseding a back/forward
				// request whose swap never happened: the address bar then names
				// a page the zone does not show. Load that page.
				if ( withoutHash( shownUrls.get( resultZone ) || '' ) !== withoutHash( location.href ) ) {
					loadUrl( location.href );
					return;
				}

				// For a click, two answers keep the page as it is - results,
				// buttons and address bar all back on the last state that
				// worked - and say why. Before 1.5.0 any non-2xx reloaded the
				// page.
				//
				//  - The request guard rejected this selection (combinations
				//    beyond the configured limits answer 404/410, marked with
				//    X-Jpkpf-Reject). A reload would land on that error page.
				//    Only the marked answer: a plain 404 still means a broken
				//    fragment route and keeps the reload below.
				//  - Rate-limited or failing server: a reload would be a
				//    second, heavier request against a server already
				//    struggling.
				//
				// The buttons were switched before the request; left alone they
				// would claim a selection the list does not show, and the next
				// click would build its URL from it.
				if ( ( error && error.rejected ) || status === 429 || status >= 500 ) {
					if ( filterBar ) {
						syncButtonsToUrl( filterBar, baseUrl );
					}
					showFetchError(
						resultZone,
						liveRegion,
						error.rejected
							? ( cfg.i18n.notAvailable || 'This filter combination is not available.' )
							: ( cfg.i18n.tryAgain || 'The filter could not be applied. Please try again.' )
					);
					return;
				}

				// Network failure or anything unexpected: the server-rendered
				// page for the same URL is slower but always correct.
				loadUrl( url );
			} )
			.finally( function () {
				if ( controller && pendingRequests.get( resultZone ) !== controller ) {
					return; // A newer request is still loading.
				}
				pendingRequests.delete( resultZone );
				resultZone.classList.remove( 'jpkpf-loading' );
				resultZone.setAttribute( 'aria-busy', 'false' );
			} );
	}

	/**
	 * Resolve a URL against the current page.
	 *
	 * @param {string} url
	 * @returns {string}
	 */
	function absoluteUrl( url ) {
		try {
			return new URL( url, location.href ).href;
		} catch ( err ) {
			return url;
		}
	}

	/**
	 * A URL without its #fragment, resolved against the current page.
	 *
	 * @param {string} url
	 * @returns {string}
	 */
	function withoutHash( url ) {
		return absoluteUrl( url ).split( '#' )[ 0 ];
	}

	/**
	 * Fall back to a full page load of a URL.
	 *
	 * Assigning location.href a URL that differs from the current one only in
	 * its #fragment is a same-document navigation, not a load - so for the
	 * current page, reload instead.
	 *
	 * @param {string} url
	 */
	function loadUrl( url ) {
		if ( withoutHash( url ) === withoutHash( location.href ) ) {
			window.location.reload();
		} else {
			window.location.href = url;
		}
	}

	/**
	 * Show a visible, announced error above the (unchanged) results.
	 *
	 * @param {HTMLElement}      resultZone
	 * @param {HTMLElement|null} liveRegion
	 * @param {string}           message
	 */
	function showFetchError( resultZone, liveRegion, message ) {
		let notice = resultZone.querySelector( '.jpkpf-fetch-error' );

		if ( ! notice ) {
			notice           = document.createElement( 'p' );
			notice.className = 'jpkpf-fetch-error';
			notice.setAttribute( 'role', 'alert' );
			resultZone.insertBefore( notice, resultZone.firstChild );
		}
		notice.textContent = message;

		if ( liveRegion ) {
			liveRegion.textContent = '';
		}
	}

	/**
	 * Remove a previous fetch error notice.
	 *
	 * @param {HTMLElement} resultZone
	 */
	function clearFetchError( resultZone ) {
		const notice = resultZone.querySelector( '.jpkpf-fetch-error' );
		if ( notice ) {
			notice.remove();
		}
	}

	// -------------------------------------------------------------------------
	// Feature: Plus/Minus Mode
	// -------------------------------------------------------------------------

	/**
	 * Put a +/– button next to every filter term and mark the nav.
	 *
	 * A button of its own, next to the term and not inside it: the term is a
	 * link or button itself, and until 1.7.3 the icon was a part of it that
	 * only a pointer could hit, so nobody using a keyboard or a screen reader
	 * could add a second term.
	 *
	 * @param {HTMLElement}      filterBar
	 * @param {HTMLElement}      resultZone
	 * @param {HTMLElement|null} liveRegion
	 * @param {string}           baseUrl
	 */
	function initPlusMinus( filterBar, resultZone, liveRegion, baseUrl ) {
		filterBar.classList.add( 'jpkpf-pm-mode' );
		filterBar.querySelectorAll( '.jpkpf-filter-btn[data-filter-term]' ).forEach( function ( btn ) {
			const item = document.createElement( 'span' );
			item.className = 'jpkpf-pm-item';
			btn.parentNode.insertBefore( item, btn );
			item.appendChild( btn );

			// No data-filter-term: the toggle is not a term.
			const toggle = document.createElement( 'button' );
			toggle.type = 'button';
			toggle.className = 'jpkpf-filter-btn jpkpf-pm-toggle';

			const icon = document.createElement( 'span' );
			icon.className = 'jpkpf-pm-icon';
			icon.setAttribute( 'aria-hidden', 'true' );
			toggle.appendChild( icon );
			item.appendChild( toggle );

			toggle.addEventListener( 'click', function () {
				handlePlusMinusClick( btn, true, filterBar, resultZone, liveRegion, baseUrl );
			} );
		} );
	}

	/**
	 * Bring the +/– buttons in line with their terms: icon, name, colours and
	 * whether they can be used. Does nothing outside plus/minus mode.
	 *
	 * @param {HTMLElement} filterBar
	 */
	function updatePlusMinus( filterBar ) {
		const i18n = cfg.i18n || {};

		filterBar.querySelectorAll( '.jpkpf-pm-item' ).forEach( function ( item ) {
			const btn    = item.querySelector( '[data-filter-term]' );
			const toggle = item.querySelector( '.jpkpf-pm-toggle' );
			if ( ! btn || ! toggle ) { return; }

			const active = isTermActive( btn );
			const name   = active
				? ( i18n.removeTerm || 'Remove %s from the selection' )
				: ( i18n.addTerm || 'Add %s to the selection' );

			toggle.querySelector( '.jpkpf-pm-icon' ).textContent = active ? '\u2212' : '+';
			toggle.classList.toggle( 'is-active', active );
			toggle.setAttribute( 'aria-label', name.replace( '%s', function () { return termName( btn ); } ) );

			if ( btn.getAttribute( 'aria-disabled' ) === 'true' ) {
				toggle.setAttribute( 'aria-disabled', 'true' );
			} else {
				toggle.removeAttribute( 'aria-disabled' );
			}
		} );
	}

	/**
	 * The name of a term as shown, without the count for screen readers.
	 *
	 * @param {HTMLElement} btn
	 * @return {string}
	 */
	function termName( btn ) {
		const copy = btn.cloneNode( true );
		copy.querySelectorAll( '.jpkpf-sr-only' ).forEach( function ( el ) { el.remove(); } );

		return copy.textContent.replace( /\s+/g, ' ' ).trim();
	}

	/**
	 * Click handler used in Plus/Minus Mode.
	 *
	 * Rules:
	 *   – Active term (label or − button)  → remove this filter.
	 *   – + button of an inactive term     → additive: keep others, add this.
	 *   – Label of an inactive term        → exclusive: this one only.
	 *
	 * @param {HTMLElement}      btn      The term.
	 * @param {boolean}          additive Whether its +/– button was used.
	 * @param {HTMLElement}      filterBar
	 * @param {HTMLElement}      resultZone
	 * @param {HTMLElement|null} liveRegion
	 * @param {string}           baseUrl
	 */
	function handlePlusMinusClick( btn, additive, filterBar, resultZone, liveRegion, baseUrl ) {
		// Group limit guard: disabled buttons may not be activated
		if ( btn.getAttribute( 'aria-disabled' ) === 'true' ) { return; }

		const isActive = isTermActive( btn );

		if ( ! isActive && ! additive ) {
			filterBar.querySelectorAll( '.jpkpf-filter-btn[data-filter-term]' ).forEach( function ( b ) {
				setTermActive( b, false );
			} );
		}
		setTermActive( btn, ! isActive );

		enforceLimits( filterBar );
		updateResetButton( filterBar );
		updateDropdownTriggers( filterBar );

		const url = buildFilterUrl( filterBar, baseUrl );
		fetchResults( url, resultZone, liveRegion, true, filterBar, baseUrl );
	}


	// -------------------------------------------------------------------------
	// Feature: Max. Filters per Group + Max. Filter Combinations
	// -------------------------------------------------------------------------

	/**
	 * Run both limit checks in the correct order.
	 *
	 * @param {HTMLElement} filterBar
	 */
	function enforceLimits( filterBar ) {
		// Start from a clean slate: each step below only disables, and a step
		// that is switched off (limit 0) would otherwise never re-enable what
		// another step disabled earlier.
		filterBar.querySelectorAll( '.jpkpf-filter-btn[data-filter-term]' ).forEach( function ( btn ) {
			btn.removeAttribute( 'aria-disabled' );
		} );

		enforceGroupLimits( filterBar );
		enforceComboLimit( filterBar );
		enforceTotalLimit( filterBar );
		updatePlusMinus( filterBar );
	}

	/**
	 * Disable every unselected term once the total number of selected terms
	 * reaches cfg.maxTermsTotal (0 = no limit). The server rejects a selection
	 * above it, so the UI must not offer one.
	 *
	 * @param {HTMLElement} filterBar
	 */
	function enforceTotalLimit( filterBar ) {
		const max = parseInt( String( cfg.maxTermsTotal || 0 ), 10 );
		if ( ! max || max <= 0 ) { return; }

		const btns   = filterBar.querySelectorAll( '.jpkpf-filter-btn[data-filter-term]' );
		const active = filterBar.querySelectorAll( '.jpkpf-filter-btn.is-active[data-filter-term]' ).length;

		if ( active < max ) { return; }

		btns.forEach( function ( btn ) {
			if ( ! isTermActive( btn ) ) {
				btn.setAttribute( 'aria-disabled', 'true' );
			}
		} );
	}

	/**
	 * Disable non-selected buttons in any taxonomy group that has reached the
	 * configured selection limit. Re-enables them when selections drop below
	 * the limit. Has no effect when cfg.maxFiltersPerGroup is 0 (unlimited).
	 *
	 * Uses aria-disabled so the state is communicated to assistive technologies.
	 * pointer-events:none in CSS prevents mouse clicks; the JS guards in
	 * toggleFilter / handlePlusMinusClick prevent keyboard activation.
	 *
	 * @param {HTMLElement} filterBar
	 */
	function enforceGroupLimits( filterBar ) {
		var max = parseInt( String( cfg.maxFiltersPerGroup || 0 ), 10 );
		if ( ! max || max <= 0 ) { return; }

		// Collect buttons by taxonomy
		var byTaxonomy = {};
		filterBar.querySelectorAll( '.jpkpf-filter-btn[data-filter-term]' ).forEach( function ( btn ) {
			var tax = btn.getAttribute( 'data-filter-taxonomy' );
			if ( ! tax ) { return; }
			if ( ! byTaxonomy[ tax ] ) { byTaxonomy[ tax ] = []; }
			byTaxonomy[ tax ].push( btn );
		} );

		Object.keys( byTaxonomy ).forEach( function ( tax ) {
			var btns         = byTaxonomy[ tax ];
			var activeCount  = btns.filter( function ( b ) {
				return isTermActive( b );
			} ).length;
			var limitReached = activeCount >= max;

			btns.forEach( function ( btn ) {
				var isActive      = isTermActive( btn );
				var shouldDisable = limitReached && ! isActive;
				if ( shouldDisable ) {
					btn.setAttribute( 'aria-disabled', 'true' );
				} else {
					btn.removeAttribute( 'aria-disabled' );
				}
			} );
		} );
	}


	/**
	 * Disable all buttons in taxonomy groups that have no active selection once
	 * the configured max-combos limit is reached. Re-enables them when the
	 * number of active groups drops below the limit.
	 *
	 * Runs after enforceGroupLimits so per-group limits are never overridden.
	 * Only acts on groups with zero active selections (groups with at least one
	 * active button are left untouched — their per-item limits are already
	 * handled by enforceGroupLimits).
	 *
	 * Has no effect when cfg.maxFilterCombos is 0 (unlimited).
	 *
	 * @param {HTMLElement} filterBar
	 */
	function enforceComboLimit( filterBar ) {
		var maxCombos = parseInt( String( cfg.maxFilterCombos || 0 ), 10 );
		if ( ! maxCombos || maxCombos <= 0 ) { return; }

		// Collect buttons by taxonomy
		var byTaxonomy = {};
		filterBar.querySelectorAll( '.jpkpf-filter-btn[data-filter-term]' ).forEach( function ( btn ) {
			var tax = btn.getAttribute( 'data-filter-taxonomy' );
			if ( ! tax ) { return; }
			if ( ! byTaxonomy[ tax ] ) { byTaxonomy[ tax ] = []; }
			byTaxonomy[ tax ].push( btn );
		} );

		// Count taxonomy groups that already have at least one active selection
		var activeGroupCount = Object.keys( byTaxonomy ).filter( function ( tax ) {
			return byTaxonomy[ tax ].some( function ( btn ) {
				return isTermActive( btn );
			} );
		} ).length;

		var limitReached = activeGroupCount >= maxCombos;

		Object.keys( byTaxonomy ).forEach( function ( tax ) {
			var btns      = byTaxonomy[ tax ];
			var hasActive = btns.some( function ( btn ) {
				return isTermActive( btn );
			} );

			// Only act on groups with no active selection
			if ( ! hasActive ) {
				btns.forEach( function ( btn ) {
					if ( limitReached ) {
						btn.setAttribute( 'aria-disabled', 'true' );
					} else {
						btn.removeAttribute( 'aria-disabled' );
					}
				} );
			}
		} );
	}


	// -------------------------------------------------------------------------
	// Feature: Show More (…) Button
	// -------------------------------------------------------------------------

	/**
	 * Apply show-more threshold to each filter group.
	 * Hides terms beyond the threshold and inserts a toggle "…" button.
	 * Not applied to Dropdown layout.
	 *
	 * @param {HTMLElement} filterBar
	 */
	function initShowMore( filterBar ) {
		// Dropdown layout: skip entirely
		if ( filterBar.classList.contains( 'jpkpf-filter-dropdown' ) ) {
			return;
		}

		const threshold = parseInt( String( cfg.showMore.threshold ), 10 ) || 10;

		filterBar.querySelectorAll( '.jpkpf-filter-group, .jpkpf-filter-columns-group' ).forEach( function ( group ) {
			// In plus/minus mode a term and its +/– button are one item.
			const items = Array.from( group.querySelectorAll( '.jpkpf-filter-btn[data-filter-term]' ) ).map( function ( btn ) {
				return btn.closest( '.jpkpf-pm-item' ) || btn;
			} );
			if ( items.length <= threshold ) {
				return;
			}

			items.slice( threshold ).forEach( function ( item ) {
				item.classList.add( 'jpkpf-overflow-item' );
			} );

			// Create toggle button and insert after the last visible button
			const moreBtn = document.createElement( 'button' );
			moreBtn.type = 'button';
			moreBtn.className = 'jpkpf-filter-btn jpkpf-show-more-btn';
			moreBtn.setAttribute( 'aria-expanded', 'false' );
			items[ threshold - 1 ].insertAdjacentElement( 'afterend', moreBtn );

			moreBtn.addEventListener( 'click', function () {
				moreBtn.setAttribute( 'aria-expanded', moreBtn.getAttribute( 'aria-expanded' ) === 'true' ? 'false' : 'true' );
				refreshShowMore( filterBar );
			} );
		} );

		refreshShowMore( filterBar );
	}

	/**
	 * Show or hide the terms beyond the threshold.
	 *
	 * A selected term always stays visible, or the bar would not show what the
	 * list is filtered by. Not called after a click on a term: one that was
	 * just switched off must not disappear under the pointer or the focus.
	 *
	 * @param {HTMLElement} filterBar
	 */
	function refreshShowMore( filterBar ) {
		const i18n = cfg.i18n || {};

		filterBar.querySelectorAll( '.jpkpf-show-more-btn' ).forEach( function ( moreBtn ) {
			const group    = moreBtn.closest( '.jpkpf-filter-group, .jpkpf-filter-columns-group' );
			const expanded = moreBtn.getAttribute( 'aria-expanded' ) === 'true';
			let hidden     = 0;

			group.querySelectorAll( '.jpkpf-overflow-item' ).forEach( function ( item ) {
				const btn = item.matches( '[data-filter-term]' ) ? item : item.querySelector( '[data-filter-term]' );
				item.hidden = ! expanded && ! isTermActive( btn );
				hidden += item.hidden ? 1 : 0;
			} );

			const label = group.querySelector( '.jpkpf-filter-group-label, .jpkpf-filter-columns-label' );
			const of    = label ? label.textContent.trim() : ( group.getAttribute( 'data-filter-taxonomy' ) || '' );
			const name  = expanded ? ( i18n.showLessOf || 'Show fewer: %s' ) : ( i18n.showMoreOf || 'Show more: %s' );

			moreBtn.textContent = expanded ? ( i18n.showLess || '\u00ab' ) : ( i18n.showMore || '\u2026' );
			moreBtn.setAttribute( 'aria-label', name.replace( '%s', function () { return of; } ) );
			moreBtn.hidden = ! expanded && hidden === 0;
		} );
	}


	/**
	 * Swap standalone pagination elements (Block / Shortcode mode).
	 *
	 * In auto-inject mode pagination lives inside [data-jpkpf-results] and is
	 * swapped together with it. In block/shortcode mode however, the pagination
	 * is a separate element outside the results zone. This function finds all
	 * [data-jpkpf-pagination] elements in both the current DOM and the AJAX
	 * response and replaces them, so pagination links stay filter-aware.
	 *
	 * @param {Document}    doc        Parsed AJAX response document.
	 * @param {HTMLElement} resultZone Current results zone (used to skip
	 *                                 pagination already inside results).
	 */
	function swapPagination( doc, resultZone ) {
		// Determine post type from the results zone to match the right pagination
		var postType = resultZone.getAttribute( 'data-jpkpf-post-type' ) || '';

		// Build selector: match by post type when available, otherwise any pagination
		var selector = postType
			? '[data-jpkpf-pagination][data-jpkpf-post-type="' + CSS.escape( postType ) + '"]'
			: '[data-jpkpf-pagination]';

		// Find pagination elements in the current page that are NOT inside the results zone
		var currentPaginations = document.querySelectorAll( selector );
		var newPaginations     = doc.querySelectorAll( selector );

		currentPaginations.forEach( function ( currentNav ) {
			// Skip pagination inside the results zone (already swapped)
			if ( resultZone.contains( currentNav ) ) {
				return;
			}

			if ( newPaginations.length > 0 ) {
				// Replace with the first matching pagination from the response
				currentNav.outerHTML = newPaginations[ 0 ].outerHTML;
			} else {
				// No pagination in response (≤ 1 page) — hide but keep as
				// placeholder so it can be restored when filters change back
				currentNav.innerHTML = '';
				currentNav.hidden    = true;
			}
		} );

		// If no current pagination exists outside the results zone and we are NOT
		// in auto-inject mode (wrapper), insert a new pagination after the results.
		// In auto-inject mode pagination lives inside [data-jpkpf-results] and is
		// already swapped with the results content — no extra insertion needed.
		var isWrapperMode = !! resultZone.closest( '[data-jpkpf-wrapper]' );

		if ( ! isWrapperMode ) {
			if ( currentPaginations.length === 0 || allInsideResults( currentPaginations, resultZone ) ) {
				if ( newPaginations.length > 0 ) {
					resultZone.insertAdjacentHTML( 'afterend', newPaginations[ 0 ].outerHTML );
				}
			}
		}
	}

	/**
	 * Check whether all elements in a NodeList are inside a container.
	 *
	 * @param {NodeList}    nodes
	 * @param {HTMLElement} container
	 * @returns {boolean}
	 */
	function allInsideResults( nodes, container ) {
		for ( var i = 0; i < nodes.length; i++ ) {
			if ( ! container.contains( nodes[ i ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Turn a filter URL into its fragment URL.
	 *
	 * The segment goes into the path, not the query string: a full-page cache
	 * keys on the URL and several common setups drop query parameters they do
	 * not recognise. A dropped parameter would collapse this onto the real page
	 * URL and let the cache hand a bare, theme-less fragment to a normal
	 * visitor. A path segment cannot collapse that way.
	 *
	 * Mirrors jpkcom_postfilter_fragment_url() in includes/fragment-response.php.
	 *
	 * @param {string} url Filter URL, possibly with query string and/or hash.
	 * @return {string} URL with the fragment segment appended to the path.
	 */
	function fragmentUrl( url ) {
		const segment = cfg.fragmentSegment || 'jpkpf-fragment';

		let hash = '';
		const hashAt = url.indexOf( '#' );

		if ( hashAt !== -1 ) {
			hash = url.slice( hashAt );
			url  = url.slice( 0, hashAt );
		}

		let query = '';
		const queryAt = url.indexOf( '?' );

		if ( queryAt !== -1 ) {
			query = url.slice( queryAt );
			url   = url.slice( 0, queryAt );
		}

		return url.replace( /\/+$/, '' ) + '/' + segment + '/' + query + hash;
	}

	// Initialize when DOM is ready
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

} () );
