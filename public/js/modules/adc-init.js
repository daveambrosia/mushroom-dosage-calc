/**
 * Initialization — Part of calculator.js
 * Built by: bash public/js/build-js.sh
 * DO NOT edit calculator.js or calculator.min.js directly.
 * Edit the module files in public/js/modules/ then rebuild.
 */

	// ============================================================================
	// INITIALIZATION
	// ============================================================================

	async function init() {
		const calculator = document.getElementById( 'adc-calculator' );
	if ( ! calculator) {
		return;
	}
	if (typeof adcConfig !== 'undefined') {
		state.config  = adcConfig.settings || {};
		state.strains = adcConfig.strains || [];
		state.edibles = adcConfig.edibles || [];
		state.unitMap = adcConfig.unitMap || {};
	} else {
		state.config = { showEdibles: true, showMushrooms: true, showQuickConverter: true, showCompoundBreakdown: true, allowCustom: true, allowSubmit: true };
	}
		cacheElements();
		loadPreferences();
		loadLevelCollapseState();
		const link = new URL( window.location.href );
		const params = link.searchParams;
		// Some older printed links have a second question mark after page_id.
		const oldPage = params.get( 'page_id' )?.match( /^(\d+)\?code=(.*)$/ );
		if ( oldPage && ! params.has( 'code' ) && state.config.qrProduct ) {
			params.set( 'page_id', oldPage[1] );
			params.set( 'code', oldPage[2] );
			history.replaceState( history.state, document.title, link.href );
		}
		const typed = params.has( 'code' ) && ! params.has( 'd' ) && ! params.has( 'data' ) ? state.config.qrProduct : null;
		const missingCode = (params.get( 'error' ) === 'not_found' && params.has( 'code' )) || typed?.code === '';
		if ( missingCode ) {
			if ( typed?.type ) {
				state.activeTab = typed.type === 'edible' ? 'edibles' : 'mushrooms';
			}
			showMissingProduct();
		} else {
			// Apply admin-configured defaults if no saved preference exists (JS-005 fix).
			if ( ! state.strainId && state.config.defaultStrain ) {
				state.strainId = catalogProductId( state.config.defaultStrain );
			}
			if ( ! state.edibleId && state.config.defaultEdible ) {
				state.edibleId = catalogProductId( state.config.defaultEdible );
			}
			parseUrlParams( typed );
		}
		const urlTab = getTabFromUrl();
		// Ignore links to panels omitted by the shortcode, including hash overrides.
		if ( elements.contentEdibles && ! elements.contentMushrooms ) {
			state.activeTab = 'edibles';
		} else if ( elements.contentMushrooms && ! elements.contentEdibles ) {
			state.activeTab = 'mushrooms';
		} else if ( urlTab ) {
			state.activeTab = urlTab;
		}
		const typeParam       = typed?.type || params.get( 'type' ) || params.get( 't' );
		const urlSpecifiedTab = urlTab || typeParam === 'edible' || typeParam === 'strain' || typeParam === 'e' || typeParam === 'm';
		populateStrainSelect();
		populateEdibleSelect();
		// Bind events BEFORE the network round-trip: the UI is fully rendered
		// at this point, and binding after the awaits left every control dead
		// until both fetches resolved — permanently, if an endpoint hung.
		bindEvents();
		// Always lazy-load from REST (data no longer inlined in page)
		await Promise.all( [fetchStrains(), fetchEdibles()] );
		// Sync state.activeTab from DOM (PHP/inline script sets initial state, no flash)
		const domHasEdibles = elements.calculator?.classList.contains( 'adc-tab-edibles' );
		// Only use DOM state if URL params didnt specify a tab
	if ( ! urlSpecifiedTab) {
		state.activeTab = domHasEdibles ? 'edibles' : 'mushrooms';
	} else {
		handleTabChange( state.activeTab );
	}
		// Set hash if not already correct
		const currentHash  = window.location.hash;
		const expectedHash = state.activeTab === 'edibles' ? '#edibles' : '#mushrooms';
	if (currentHash !== expectedHash && currentHash !== '#edibles' && currentHash !== '#mushrooms') {
		history.replaceState( null, '', expectedHash );
	}
	if (state.strainId && elements.strainSelect) {
		elements.strainSelect.value = state.strainId;
	}
	if (state.edibleId && elements.edibleSelect) {
		elements.edibleSelect.value = state.edibleId;
	}
	if (elements.toleranceSelect) {
		elements.toleranceSelect.value = String( state.daysSinceLastDose );
	}
		elements.unitToggle?.forEach( b => { b.classList.toggle( 'active', b.dataset.unit === state.displayUnit ); b.setAttribute( 'aria-pressed', b.dataset.unit === state.displayUnit ? 'true' : 'false' ); } );
	if (elements.storageConsent) {
		elements.storageConsent.checked = state.storageConsent;
	}
		if ( ! missingCode ) {
			checkForSharedDose();
		}
		updateAll();
		initCollapsible();
		initLevelCollapse();
		initResizeListener();
	if (DEBUG) {
		console.log( 'ADC Calculator v' + (typeof adcData !== 'undefined' ? adcData.version : '2.1') + ' initialized' );
	}
	}

	async function fetchStrains() {
		if (typeof adcData === 'undefined') {
			return;
		}
		try {
			const response = await fetch( adcData.restUrl + 'strains' );
			if ( ! response.ok) {
				throw new Error( 'HTTP ' + response.status );
			}
			const data     = await response.json();
			state.strains  = data.strains || [];
		} catch (e) {
			console.error( 'Error fetching strains:', e );
			showLoadFailure( elements.strainSelect );
		}
		state._strainsLoaded = true;
		populateStrainSelect();
	}

	async function fetchEdibles() {
		if (typeof adcData === 'undefined') {
			return;
		}
		try {
			const response = await fetch( adcData.restUrl + 'edibles' );
			if ( ! response.ok) {
				throw new Error( 'HTTP ' + response.status );
			}
			const data     = await response.json();
			state.edibles  = data.edibles || [];
			state.unitMap  = data.unitMap || {};
		} catch (e) {
			console.error( 'Error fetching edibles:', e );
			showLoadFailure( elements.edibleSelect );
		}
		state._ediblesLoaded = true;
		populateEdibleSelect();
	}

	/**
	 * Surface a product-list load failure in the UI. Previously an HTTP 500
	 * was swallowed identically to success-with-no-data: the select just
	 * showed "Select a strain..." with nothing in it and no explanation.
	 */
	function showLoadFailure(selectEl) {
		if ( ! selectEl) {
			return;
		}
		const opt    = document.createElement( 'option' );
		opt.value    = '';
		opt.disabled = true;
		opt.selected = true;
		opt.textContent = 'Could not load the product list. Please refresh the page.';
		selectEl.innerHTML = '';
		selectEl.appendChild( opt );
	}

	if (document.readyState === 'loading') {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
