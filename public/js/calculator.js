/**
 * IIFE Open — Part of calculator.js
 * Built by: bash public/js/build-js.sh
 * DO NOT edit calculator.js or calculator.min.js directly.
 * Edit the module files in public/js/modules/ then rebuild.
 */

/**
 * Ambrosia Dosage Calculator v2.1
 *
 * Psilocybin dosage calculator for mushrooms and edibles.
 * Supports lab-tested products, custom entries, QR code scanning, and sharing.
 *
 * @package Ambrosia_Dosage_Calculator
 * @since 2.0.0
 */

(function () {
	'use strict';
/**
 * Constants — Part of calculator.js
 * Built by: bash public/js/build-js.sh
 * DO NOT edit calculator.js or calculator.min.js directly.
 * Edit the module files in public/js/modules/ then rebuild.
 */

	// ============================================================================
	// CONSTANTS
	// ============================================================================

	/**
	 * Experience levels with dosage ranges (mcg psilocybin per lb body weight)
	 */
	const EXPERIENCE_LEVELS = Object.freeze(
		[
		{ id: 'microdose', name: 'Microdose', icon: '○', mcgPerLbMin: 1, mcgPerLbMax: 10, description: 'Subtle effects without significant alterations in perception.' },
		{ id: 'perceivable', name: 'Perceivable', icon: '◐', mcgPerLbMin: 10, mcgPerLbMax: 50, description: 'Noticeable changes in perception of environment and self.' },
		{ id: 'intense', name: 'Intense', icon: '●', mcgPerLbMin: 50, mcgPerLbMax: 100, description: 'Stronger effects on perception and mood.' },
		{ id: 'profound', name: 'Profound', icon: '◉', mcgPerLbMin: 100, mcgPerLbMax: 180, description: 'Spiritual or deeply introspective experiences.' },
		{ id: 'breakthrough', name: 'Breakthrough', icon: '✦', mcgPerLbMin: 180, mcgPerLbMax: 200, description: 'Transformative spiritual visions and breakthrough experiences.' }
		]
	);

	// Unknown localStorage versions are left untouched until explicit reset.
	const STORAGE_VERSION     = '1';
	const STORAGE_VERSION_KEY = 'adc-storage-version';

	const STORAGE_KEYS = Object.freeze(
		{
			customStrains: 'adc-custom-strains',
			customEdibles: 'adc-custom-edibles',
			customStrain: 'adc-custom-strain-inline',
			customEdible: 'adc-custom-edible-inline',
			scannedStrains: 'adc-scanned-strains',
			scannedEdibles: 'adc-scanned-edibles',
			preferences: 'adc-preferences',
			dontkeep: 'adc-DONTKEEP'
		}
	);

	/**
	 * Compound names used throughout the calculator
	 */
	const COMPOUNDS = Object.freeze( ['psilocybin', 'psilocin', 'norpsilocin', 'baeocystin', 'norbaeocystin', 'aeruginascin'] );

	const COMPOUND_NAMES = Object.freeze(
		{
			psilocybin: 'Psilocybin',
			psilocin: 'Psilocin',
			norpsilocin: 'Norpsilocin',
			baeocystin: 'Baeocystin',
			norbaeocystin: 'Norbaeocystin',
			aeruginascin: 'Aeruginascin'
		}
	);

	/**
	 * Check if custom values are empty (all zeros or unset)
	 */
	const isCustomEmpty = (custom) => {
		return ! custom || COMPOUNDS.every( c => ! custom[c] || custom[c] === 0 );
	};

	/**
	 * Weight limits
	 */
	const WEIGHT_LIMITS = Object.freeze(
		{
			lbs: { min: 75, max: 600 },
			kg: { min: 34, max: 272 }
		}
	);

	/**
	 * Per-level collapse state
	 */
	const collapsedLevels    = { mushroom: new Set(), edible: new Set() };
	const LEVEL_COLLAPSE_KEY = 'adc_level_collapse_v1';
	const LEVEL_IDS          = ['microdose', 'perceivable', 'intense', 'profound', 'breakthrough'];

	/**
	 * Debug mode - set to true for verbose logging
	 */
	const DEBUG = false;
/**
 * State — Part of calculator.js
 * Built by: bash public/js/build-js.sh
 * DO NOT edit calculator.js or calculator.min.js directly.
 * Edit the module files in public/js/modules/ then rebuild.
 */

	// ============================================================================
	// FOCUS TRAP UTILITY (F-002: Accessibility)
	// ============================================================================

	let submitModalCleanup = null;
	let activeModalCleanup   = null;

	// ============================================================================
	// STATE
	// ============================================================================

	const state = {
		activeTab: 'mushrooms',
		converterSource: 'mcg',
		weightLbs: 150,
		displayUnit: 'lbs',
		daysSinceLastDose: 28,
		sensitivity: 100,
		suspendedSelections: null,
		strainId: '',
		customStrain: createEmptyCompounds(),
		edibleId: '',
		customEdible: { ...createEmptyCompounds(), piecesPerPackage: 0 },
		editingStrainId: null,
		editingEdibleId: null,
		strains: [],
		edibles: [],
		unitMap: {},
		customStrains: {},
		customEdibles: {},
		scannedStrains: {},
		scannedEdibles: {},
		storageConsent: false,
		config: {}
	};

	function createEmptyCompounds() {
		return { psilocybin: 0, psilocin: 0, norpsilocin: 0, baeocystin: 0, norbaeocystin: 0, aeruginascin: 0 };
	}
/**
 * Storage — Part of calculator.js
 * Built by: bash public/js/build-js.sh
 * DO NOT edit calculator.js or calculator.min.js directly.
 * Edit the module files in public/js/modules/ then rebuild.
 */

    // ============================================================================
    // STORAGE
    // ============================================================================

    // Browsers configured to block all cookies throw a SecurityError on ANY
    // access to window.localStorage — even reading the property — which used
    // to abort init() entirely and leave the calculator blank for those
    // members. Every direct localStorage touch goes through these guards.
    let storageWarningShown = false;

    function warnStorageUnavailable() {
        if (storageWarningShown) return;
        storageWarningShown = true;
        showToast('Browser storage is unavailable. Your changes may not be saved.', 5000);
    }

    function safeStorageGet(key) {
        try {
            return window.localStorage.getItem(key);
        } catch (e) {
            // A failed read must never be mistaken for an absent key (null).
            warnStorageUnavailable();
            return undefined;
        }
    }

    function safeStorageSet(key, value) {
        try {
            window.localStorage.setItem(key, value);
            return true;
        } catch (e) {
            warnStorageUnavailable();
            return false;
        }
    }

    function safeStorageRemove(key) {
        try {
            window.localStorage.removeItem(key);
        } catch (e) {
            warnStorageUnavailable();
        }
    }

    function isStoredObject(value) {
        return value !== null && typeof value === 'object' && !Array.isArray(value);
    }

    function loadFromStorage(key) {
        if (!state.storageConsent) return {};
        try {
            const data = safeStorageGet(key);
            const parsed = data && JSON.parse(data);
            return isStoredObject(parsed) ? parsed : {};
        } catch (e) {
            return {};
        }
    }

    // Keep intact siblings and leave the original collection untouched on read.
    function loadProducts(key) {
        return Object.fromEntries(Object.entries(loadFromStorage(key)).filter(([id, item]) =>
            /^(?:user|shared|scan)-[\w-]+$/.test(id) && isStoredObject(item) &&
            typeof item.name === 'string' &&
            ['brand', 'lab', 'batchNumber', 'productType'].every(k => item[k] == null || typeof item[k] === 'string') &&
            [...COMPOUNDS, 'piecesPerPackage'].every(k => !(k in item) || Number.isFinite(item[k]))
        ));
    }

    function loadInlineProduct(key, defaults) {
        const saved = loadFromStorage(key);
        const fields = Object.keys(defaults);
        if (fields.some(k => k in saved && !Number.isFinite(saved[k]))) return defaults;
        for (const field of fields) {
            if (field in saved) defaults[field] = saved[field];
        }
        return defaults;
    }

    function saveToStorage(key, data) {
        if (!state.storageConsent) return false;
        const dontkeep = safeStorageGet(STORAGE_KEYS.dontkeep);
        if (dontkeep === undefined || dontkeep === 'true') return false;
        try {
            return safeStorageSet(key, JSON.stringify(data));
        } catch (e) {
            warnStorageUnavailable();
            return false;
        }
    }

    function canUseStorageVersion() {
        const version = safeStorageGet(STORAGE_VERSION_KEY);
        if (version === undefined) return false;
        if (version === null) return safeStorageSet(STORAGE_VERSION_KEY, STORAGE_VERSION);
        if (version === STORAGE_VERSION) return true;
        // A damaged marker or a newer client must never cause a silent reset.
        showToast('Saved calculator data has an unrecognized format. Changes will stay in this tab.', 6000);
        return false;
    }

    function loadPreferences() {
        // Check consent before reading or initializing the version marker.
        const dontkeep = safeStorageGet(STORAGE_KEYS.dontkeep);
        state.storageConsent = dontkeep !== undefined && dontkeep !== 'true' && canUseStorageVersion();
        if (!state.storageConsent) return;

        const prefs = loadFromStorage(STORAGE_KEYS.preferences);
        // Weight is stored in pounds regardless of the displayed unit. The
        // exact endpoints of the two allowed ranges differ after conversion.
        const minLbs = Math.min(WEIGHT_LIMITS.lbs.min, kgToLbs(WEIGHT_LIMITS.kg.min));
        const maxLbs = Math.max(WEIGHT_LIMITS.lbs.max, kgToLbs(WEIGHT_LIMITS.kg.max));
        if (Number.isFinite(prefs.weightLbs) && prefs.weightLbs >= minLbs && prefs.weightLbs <= maxLbs) {
            state.weightLbs = prefs.weightLbs;
        }
        if (prefs.displayUnit === 'kg' || prefs.displayUnit === 'lbs') state.displayUnit = prefs.displayUnit;
        const days = prefs.daysSinceLastDose;
        if (Number.isInteger(days) && days >= 1 && days <= 28) state.daysSinceLastDose = days;
        if (Number.isInteger(prefs.sensitivity) && prefs.sensitivity >= 10 && prefs.sensitivity <= 300) {
            state.sensitivity = prefs.sensitivity;
        }
        if (typeof prefs.lastStrain === 'string') state.strainId = prefs.lastStrain;
        if (typeof prefs.lastEdible === 'string') state.edibleId = prefs.lastEdible;
        // activeTab is set from DOM in init(), not localStorage (URL params take precedence)
        state.customStrains = loadProducts(STORAGE_KEYS.customStrains);
        state.customEdibles = loadProducts(STORAGE_KEYS.customEdibles);
        state.customStrain = loadInlineProduct(STORAGE_KEYS.customStrain, state.customStrain);
        state.customEdible = loadInlineProduct(STORAGE_KEYS.customEdible, state.customEdible);
        state.scannedStrains = loadProducts(STORAGE_KEYS.scannedStrains);
        state.scannedEdibles = loadProducts(STORAGE_KEYS.scannedEdibles);
    }

    function savePreferences() {
        saveToStorage(STORAGE_KEYS.preferences, {
            weightLbs: state.weightLbs,
            displayUnit: state.displayUnit,
            daysSinceLastDose: state.daysSinceLastDose,
            sensitivity: state.sensitivity,
            // A failed QR lookup leaves the pickers blank. Changing weight
            // or switching tabs must not overwrite either remembered product.
            lastStrain: state.suspendedSelections?.strainId ?? state.strainId,
            lastEdible: state.suspendedSelections?.edibleId ?? state.edibleId
        });
    }

    function saveAllData() {
        // Save all current state to localStorage (used when "Remember settings" is checked)
        savePreferences();
        saveToStorage(STORAGE_KEYS.customStrains, state.customStrains);
        saveToStorage(STORAGE_KEYS.customEdibles, state.customEdibles);
        saveToStorage(STORAGE_KEYS.customStrain, state.customStrain);
        saveToStorage(STORAGE_KEYS.customEdible, state.customEdible);
        saveToStorage(STORAGE_KEYS.scannedStrains, state.scannedStrains);
        saveToStorage(STORAGE_KEYS.scannedEdibles, state.scannedEdibles);
    }

    // ============================================================================
    // PER-LEVEL COLLAPSE PERSISTENCE
    // ============================================================================

    function loadLevelCollapseState() {
        const saved = loadFromStorage(LEVEL_COLLAPSE_KEY);
        for (const type of ['mushroom', 'edible']) {
            const levels = Array.isArray(saved[type]) ? saved[type].filter(id => LEVEL_IDS.includes(id)) : LEVEL_IDS;
            collapsedLevels[type] = new Set(levels);
        }
    }

    function saveLevelCollapseState() {
        const consent = document.getElementById('adc-storage-consent');
        if (!consent || !consent.checked) return;
        saveToStorage(LEVEL_COLLAPSE_KEY, {
            mushroom: [...collapsedLevels.mushroom],
            edible:   [...collapsedLevels.edible],
        });
    }
/**
 * Math & Calculations — Part of calculator.js
 * Built by: bash public/js/build-js.sh
 * DO NOT edit calculator.js or calculator.min.js directly.
 * Edit the module files in public/js/modules/ then rebuild.
 */

    // ============================================================================
    // UTILITIES
    // ============================================================================
    
    const lbsToKg = (lbs) => lbs * 0.453592;
    const kgToLbs = (kg) => kg / 0.453592;
    const clamp = (val, min, max) => Math.min(Math.max(val, min), max);
    const formatNumber = (num) => Math.round(num).toLocaleString();
    
    /** Debounce utility: delays fn until ms after last call */
    function debounce(fn, ms) {
        let timer;
        return function(...args) {
            clearTimeout(timer);
            timer = setTimeout(() => fn.apply(this, args), ms);
        };
    }
    
    // Keep the decimal point suitable for the converter's number input.
    const gramDisplay = new Intl.NumberFormat('en-US', { useGrouping: false, maximumFractionDigits: 2 });
    const displayGrams = grams => gramDisplay.format(grams > 0 ? Math.max(0.01, grams) : 0);
    const formatGrams = grams => displayGrams(grams) + 'g';

    /**
     * Singular form of a plural unit name: gummies -> gummy, capsules ->
     * capsule, pieces -> piece. Naive s-stripping produced "gummie".
     */
    function singularizeUnit(unit) {
        if (unit.endsWith('ies')) return unit.slice(0, -3) + 'y';
        return unit.endsWith('s') ? unit.slice(0, -1) : unit;
    }

    function getUnitName(singular) {
        const edible = getCurrentEdible();
        if (!edible || !edible.productType) return singular ? 'piece' : 'pieces';
        const unit = (state.unitMap || {})[edible.productType];
        if (!unit) return singular ? 'piece' : 'pieces';
        return singular ? singularizeUnit(unit) : unit;
    }

    function formatPieces(p) {
        if (p < 0.125) return '< ⅛ ' + getUnitName(true);
        const rounded = Math.round(p * 8) / 8;
        const fractions = { 0: '', 0.125: '⅛', 0.25: '¼', 0.375: '⅜', 0.5: '½', 0.625: '⅝', 0.75: '¾', 0.875: '⅞' };
        const whole = Math.floor(rounded);
        const frac = rounded - whole;
        const fracStr = fractions[frac] || '';
        let result = whole === 0 ? fracStr : (fracStr === '' ? whole.toString() : whole + fracStr);
        return result + ' ' + (rounded <= 1 ? getUnitName(true) : getUnitName(false));
    }

    function getToleranceMultiplier(days) {
        // Linear: day 1 = 200%, day 27 = 101%, day 28+ = 100%
        if (days >= 28) return 100;
        if (days <= 1) return 200;
        // 99% drop over 26 steps (day 1 to day 27): 99/26 ≈ 3.808 per day
        return Math.max(100, Math.round(200 - ((days - 1) * (99 / 26))));
    }

    function groupBy(arr, keyFn) {
        return arr.reduce((acc, item) => {
            const key = keyFn(item);
            (acc[key] = acc[key] || []).push(item);
            return acc;
        }, {});
    }

    function formatCategoryLabel(slug) {
        return slug.replace(/-/g, ' ').replace(/\b\w/g, l => l.toUpperCase());
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;')
            .replace(/`/g, '&#96;');
    }

    // ============================================================================
    // CALCULATIONS
    // ============================================================================
    
    // Inline inputs and the editor collect package totals. Saved products
    // already contain rounded mcg per piece and must never be divided again.
    function validateCustomProduct(data, unit) {
        if (!data) return { product: null };
        for (const key of COMPOUNDS) {
            if (key in data && (!Number.isSafeInteger(data[key]) || data[key] < 0)) {
                return { product: null, error: `Enter ${COMPOUND_NAMES[key]} in whole mcg, zero or more.` };
            }
        }
        const pieces = data.piecesPerPackage;
        if (unit !== 'gram' && (!Number.isSafeInteger(pieces) || pieces < 1)) {
            return { product: null, error: 'Enter a positive whole number of pieces per package.' };
        }
        let product = data;
        if (unit === 'package') {
            product = { ...data };
            for (const key of COMPOUNDS) product[key] = Math.round((data[key] || 0) / pieces);
        }
        const total = equivalentTenths(product);
        if (!Number.isSafeInteger(total)) {
            return { product: null, error: 'The combined Psilocybin and Psilocin amount is too large.' };
        }
        if (total <= 0) {
            return { product: null, error: unit === 'package' && getTotalPsilocybin(data) > 0
                ? 'Psilocybin or Psilocin must round to at least 1 mcg per piece.'
                : 'Enter a positive amount of Psilocybin or Psilocin.' };
        }
        return { product };
    }

    function isLocalProductId(id) {
        return /^(user|scan|shared)-/.test(id);
    }

    // Printed codes allow letters, digits and hyphens. Escape only collisions
    // at catalog entry points so existing local preferences keep their meaning.
    function catalogProductId(code) {
        return code === 'custom' || isLocalProductId(code) ? 'catalog:' + code : code;
    }

    function findCatalogProduct(catalog, id) {
        return catalog.find(item => catalogProductId(item.shortCode) === id);
    }

    function getCustomSelection(type) {
        const edible = type === 'edible';
        const id = edible ? state.edibleId : state.strainId;
        if (!id) return null;
        if (id === 'custom') {
            const draft = edible ? state.customEdible : state.customStrain;
            return validateCustomProduct({ name: 'Custom', ...draft }, edible ? 'package' : 'gram');
        }
        if (id.startsWith('scan-')) {
            const saved = edible ? state.scannedEdibles[id] : state.scannedStrains[id];
            // Older scanners accepted missing active amounts and truncated decimals.
            // Revalidate in memory, leaving the stored record available for removal.
            const valid = saved && scanCompounds(saved, edible ? SCAN_EDIBLE_MAX : SCAN_STRAIN_MAX);
            if (!valid || (edible && !scanQuantity(saved.piecesPerPackage, SCAN_PIECES_MAX))) {
                return { product: null, error: 'This saved QR has invalid quantities. Rescan the original code or delete this entry.' };
            }
            return { product: saved };
        }
        if (id.startsWith('user-') || id.startsWith('shared-')) {
            const saved = edible ? state.customEdibles[id] : state.customStrains[id];
            return validateCustomProduct(saved, edible ? 'piece' : 'gram');
        }
        return null;
    }

    function getCurrentStrain() {
        if (!state.strainId) return null;
        const custom = getCustomSelection('strain');
        if (custom) return custom.product;
        const strain = findCatalogProduct(state.strains, state.strainId);
        if (strain) {
            return {
                name: strain.name,
                psilocybin: strain.compounds.psilocybin,
                psilocin: strain.compounds.psilocin,
                norpsilocin: strain.compounds.norpsilocin,
                baeocystin: strain.compounds.baeocystin,
                norbaeocystin: strain.compounds.norbaeocystin,
                aeruginascin: strain.compounds.aeruginascin,
                batchNumber: strain.batchNumber
            };
        }
        return null;
    }

    function getCurrentEdible() {
        if (!state.edibleId) return null;
        const custom = getCustomSelection('edible');
        if (custom) return custom.product;
        const edible = findCatalogProduct(state.edibles, state.edibleId);
        if (edible) {
            return {
                name: edible.name, brand: edible.brand, productType: edible.productType,
                psilocybin: edible.psilocybin || 0, psilocin: edible.psilocin || 0,
                norpsilocin: edible.norpsilocin || 0, baeocystin: edible.baeocystin || 0,
                norbaeocystin: edible.norbaeocystin || 0, aeruginascin: edible.aeruginascin || 0,
                piecesPerPackage: edible.piecesPerPackage || 1
            };
        }
        return null;
    }

    // Raw compounds stay in whole mcg. Work in tenths until the final
    // division so an exact whole equivalent never drifts across a ceiling.
    const equivalentTenths = p => (p.psilocybin || 0) * 10 + (p.psilocin || 0) * 14;
    const getTotalPsilocybin = p => equivalentTenths(p) / 10;
    const formatEquivalent = p => getTotalPsilocybin(p).toLocaleString();
    const calculateMushroomDose = (mcg, strain) => { const t = getTotalPsilocybin(strain); return t > 0 ? mcg / t : 0; };
    const calculateEdibleDose = (mcg, edible) => { const t = getTotalPsilocybin(edible); return t > 0 ? mcg / t : 0; };

    // Round converter output once, using the entered decimal and integer
    // tenths. Binary multiplication can turn e.g. 2.3 × 5 into 11.49999…
    function converterMicrograms(value, strain) {
        const grams = Number(value);
        if (value === '' || grams < 0 || !Number.isFinite(grams)) return '';
        if (grams === 0) return '0';
        // Normalize exponential notation and bound the work for long inputs.
        const decimal = value.length > 400 || /e/i.test(value) ? String(grams) : value;
        const [digits, exponent = 0] = decimal.split('e');
        const [whole, fraction = ''] = digits.split('.');
        const numerator = BigInt(whole + fraction) * BigInt(equivalentTenths(strain));
        const places = fraction.length + 1 - Number(exponent);
        if (places <= 0) return String(numerator * 10n ** BigInt(-places));
        const divisor = 10n ** BigInt(places);
        return String((numerator + divisor / 2n) / divisor);
    }

    function getCompoundBreakdown(product, amountMin, amountMax) {
        const compounds = COMPOUNDS;
        const names = COMPOUND_NAMES;
        return compounds.filter(c => product[c] > 0).map(c => ({ name: names[c], key: c, perUnit: product[c], min: product[c] * amountMin, max: product[c] * amountMax }));
    }
/**
 * DOM Elements — Part of calculator.js
 * Built by: bash public/js/build-js.sh
 * DO NOT edit calculator.js or calculator.min.js directly.
 * Edit the module files in public/js/modules/ then rebuild.
 */

	// ============================================================================
	// DOM ELEMENTS
	// ============================================================================

	let elements = {};

function cacheElements() {
	const $  = (sel) => document.querySelector( sel );
	const $$ = (sel) => document.querySelectorAll( sel );
	elements = {
		calculator: $( '#adc-calculator' ),
		tabMushrooms: $( '#adc-tab-mushrooms' ),
		tabEdibles: $( '#adc-tab-edibles' ),
		contentMushrooms: $( '#adc-content-mushrooms' ),
		contentEdibles: $( '#adc-content-edibles' ),
		weightInput: $( '#adc-weight' ),
		unitToggle: $$( '.adc-unit-toggle button' ),
		toleranceSelect: $( '#adc-tolerance' ),
		toleranceDisplay: $( '#adc-tolerance-display' ),
		sensitivitySlider: $( '#adc-sensitivity-slider' ),
		sensitivityInput: $( '#adc-sensitivity-input' ),
		strainSelect: $( '#adc-strain-select' ),
		strainPotency: $( '#adc-strain-potency' ),
		strainControls: $( '#adc-strain-controls' ),
		customStrainWrapper: $( '#adc-custom-strain-wrapper' ),
		edibleSelect: $( '#adc-edible-select' ),
		edibleInfo: $( '#adc-edible-info' ),
		edibleControls: $( '#adc-edible-controls' ),
		customEdibleWrapper: $( '#adc-custom-edible-wrapper' ),
		mushroomResults: $( '#adc-mushroom-results' ),
		edibleResults: $( '#adc-edible-results' ),
		mushroomSummary: $( '#adc-mushroom-summary' ),
		edibleSummary: $( '#adc-edible-summary' ),
		converterSection: $( '#adc-converter-section' ),
		converterStrain: $( '#adc-converter-strain' ),
		mcgInput: $( '#adc-mcg-input' ),
		gramsInput: $( '#adc-grams-input' ),
		converterBreakdown: $( '#adc-converter-breakdown' ),
		storageConsent: $( '#adc-storage-consent' ),
		strainModal: $( '#adc-strain-modal' ),
		edibleModal: $( '#adc-edible-modal' )
	};
}
/**
 * UI Rendering — Part of calculator.js
 * Built by: bash public/js/build-js.sh
 * DO NOT edit calculator.js or calculator.min.js directly.
 * Edit the module files in public/js/modules/ then rebuild.
 */

    // ============================================================================
    // UI RENDERING
    // ============================================================================
    
    function updateWeightDisplay() {
        if (!elements.weightInput) return;
        const limits = WEIGHT_LIMITS[state.displayUnit];
        elements.weightInput.min = limits.min;
        elements.weightInput.max = limits.max;
        if (weightEdited) return;
        elements.weightInput.value = state.displayUnit === 'lbs' ? Math.round(state.weightLbs) : Math.round(lbsToKg(state.weightLbs));
    }

    function updateToleranceDisplay() {
        if (!elements.toleranceDisplay) return;
        const tolMult = getToleranceMultiplier(state.daysSinceLastDose);
        const sensMult = state.sensitivity;
        // Combined: (tolerance% * sensitivity%) / 100
        const combined = Math.round((tolMult * sensMult) / 100);
        elements.toleranceDisplay.textContent = combined + '%';
        
        // Color based on the final combined percentage
        let level = 'low'; // 91% to 119% (Green)
        if (combined <= 90) {
            level = 'microdose'; // Under 90% (Blue)
        } else if (combined >= 150) {
            level = 'high'; // 150% and over (Red)
        } else if (combined >= 120) {
            level = 'medium'; // 120% to 149% (Yellow)
        }
        elements.toleranceDisplay.className = 'adc-tolerance-display ' + level;

        // Border on adjustments box: red when over 100%, blue when under
        const adjSection = document.querySelector('[data-section="adjustments"]');
        if (adjSection) {
            adjSection.classList.remove('adc-adj-over', 'adc-adj-under');
            if (combined > 100) {
                adjSection.classList.add('adc-adj-over');
            } else if (combined < 100) {
                adjSection.classList.add('adc-adj-under');
            }
        }

        // Toggle red background on results grid when any adjustment is active
        updateResultsGridWarning();
    }

    function updateResultsGridWarning() {
        const adjusted = state.daysSinceLastDose < 28 || state.sensitivity !== 100;
        document.querySelectorAll('.adc-results-grid').forEach(grid => {
            grid.classList.toggle('adc-tolerance-active', adjusted);
        });
    }

    function updateSensitivityDisplay() {
        if (elements.sensitivitySlider) {
            elements.sensitivitySlider.value = state.sensitivity;
            updateSensitivityAria(state.sensitivity);
        }
        if (elements.sensitivityInput && document.activeElement !== elements.sensitivityInput) {
            elements.sensitivityInput.value = state.sensitivity;
        }
    }

    function populateCustomInputs(wrapper, draft) {
        if (!wrapper) return;
        // A saved product may be selected on reload. Keep the hidden inline
        // fields in sync too, so selecting Custom reveals what is calculated.
        wrapper.querySelectorAll('input').forEach(input => {
            input.value = draft[input.dataset.field || input.dataset.compound] || '';
        });
    }

    // Build each group off-DOM. WordPress scans inserted groups for emoji and
    // would replace characters with images, losing them from option.text.
    function addProductGroup(select, label, products) {
        if (!products.length) return;
        const group = document.createElement('optgroup');
        group.label = label;
        for (const [value, name] of products) {
            const option = document.createElement('option');
            option.className = 'wp-exclude-emoji';
            option.value = value;
            option.textContent = name;
            group.append(option);
        }
        select.append(group);
    }

    // Keep the QR identifier in the option value. Distinguish matching labels
    // within a group using details a visitor can compare with the package.
    function catalogOptions(products, edible) {
        const labels = products.map(p => p.name + (edible && p.brand ? ' (' + p.brand + ')' : ''));
        const counts = new Map();
        for (const label of labels) counts.set(label, (counts.get(label) || 0) + 1);
        return products.map((product, index) => {
            let label = labels[index];
            if (counts.get(label) > 1) {
                const batch = String(product.batchNumber || '').trim();
                if (batch && batch.toLowerCase() !== product.shortCode.toLowerCase()) label += ' · Batch ' + batch;
                const potency = formatEquivalent(edible ? product : product.compounds);
                label += ' · ' + potency + (edible ? ' mcg/piece' : ' mcg/g');
            }
            return [catalogProductId(product.shortCode), label];
        });
    }

    function populateStrainSelect() {
        if (!elements.strainSelect) return;
        // Show loading state when data hasn't arrived yet
        if (state.strains.length === 0 && !state._strainsLoaded) {
            elements.strainSelect.innerHTML = '<option value="" disabled selected>Loading strains...</option>';
            return;
        }
        let html = '<option value="" disabled selected>Select a strain...</option>';
        if (state.config.allowCustom) html += '<option value="custom">Custom (Enter Values)</option>';
        elements.strainSelect.innerHTML = html;
        const grouped = groupBy(state.strains, s => s.category || 'uncategorized');
        for (const [cat, strains] of Object.entries(grouped)) {
            addProductGroup(elements.strainSelect, formatCategoryLabel(cat), catalogOptions(strains, false));
        }
        addProductGroup(elements.strainSelect, 'Scanned Strains (not verified by the church)',
            Object.entries(state.scannedStrains).map(([id, item]) => [id, scannedLabel(item)]));
        addProductGroup(elements.strainSelect, 'My Strains',
            Object.entries(state.customStrains).map(([id, item]) => [id, item.name]));
        populateCustomInputs(elements.customStrainWrapper, state.customStrain);
        if (state.strainId) {
            // If custom is selected but values are empty, revert to no selection
            if (state.strainId === 'custom' && isCustomEmpty(state.customStrain)) {
                state.strainId = '';
                elements.strainSelect.value = '';
                if (elements.customStrainWrapper) elements.customStrainWrapper.style.display = 'none';
            } else {
                elements.strainSelect.value = state.strainId;
                if (elements.customStrainWrapper) {
                    elements.customStrainWrapper.style.display = state.strainId === 'custom' ? '' : 'none';
                }
            }
        }
        elements.updateStrainTrigger?.();
    }

    function populateEdibleSelect() {
        if (!elements.edibleSelect) return;
        if (state.edibles.length === 0 && !state._ediblesLoaded) {
            elements.edibleSelect.innerHTML = '<option value="" disabled selected>Loading edibles...</option>';
            return;
        }
        let html = '<option value="" disabled selected>Select an edible...</option>';
        if (state.config.allowCustom) html += '<option value="custom">✏️ Custom (Enter Values)</option>';
        // Show helpful message when no preset edibles available
        if (state.edibles.length === 0 && Object.keys(state.scannedEdibles).length === 0 && Object.keys(state.customEdibles).length === 0) {
            html += '<option disabled>─ No preset edibles available ─</option>';
        }
        elements.edibleSelect.innerHTML = html;
        const grouped = groupBy(state.edibles, e => e.productType || 'other');
        for (const [type, edibles] of Object.entries(grouped)) {
            addProductGroup(elements.edibleSelect, formatCategoryLabel(type), catalogOptions(edibles, true));
        }
        addProductGroup(elements.edibleSelect, 'Scanned Edibles (not verified by the church)',
            Object.entries(state.scannedEdibles).map(([id, item]) => [id, scannedLabel(item)]));
        addProductGroup(elements.edibleSelect, 'My Edibles',
            Object.entries(state.customEdibles).map(([id, item]) => [id, scannedLabel(item)]));
        populateCustomInputs(elements.customEdibleWrapper, state.customEdible);
        if (state.edibleId) {
            // If custom is selected but values are empty, revert to no selection
            if (state.edibleId === 'custom' && isCustomEmpty(state.customEdible)) {
                state.edibleId = '';
                elements.edibleSelect.value = '';
                if (elements.customEdibleWrapper) elements.customEdibleWrapper.style.display = 'none';
            } else {
                elements.edibleSelect.value = state.edibleId;
                if (elements.customEdibleWrapper) {
                    elements.customEdibleWrapper.style.display = state.edibleId === 'custom' ? '' : 'none';
                }
            }
        }
        elements.updateEdibleTrigger?.();
    }

    function updateCustomFeedback(type, select, wrapper) {
        if (!select) return;
        const error = getCustomSelection(type)?.error;
        let message = select.parentElement.querySelector('.adc-input-error-msg');
        if (!error) {
            message?.remove();
            return;
        }
        const inline = select.value === 'custom';
        const target = inline && wrapper ? wrapper : select.parentElement;
        if (!message) {
            message = document.createElement('div');
            message.className = 'adc-input-error-msg';
            message.setAttribute('role', 'status');
            message.style.display = 'block';
        }
        if (message.parentElement !== target) target.appendChild(message);
        const text = inline || select.value.startsWith('scan-') ? error : 'Edit this product. ' + error;
        if (message.textContent !== text) message.textContent = text;
    }

    function updateStrainPotency() {
        elements.updateStrainTrigger?.();
        updateCustomFeedback('strain', elements.strainSelect, elements.customStrainWrapper);
        if (!elements.strainPotency) return;
        const strain = getCurrentStrain();
        if (!strain) { elements.strainPotency.innerHTML = ''; elements.strainPotency.style.display = 'none'; return; }
        elements.strainPotency.style.display = '';
        const compounds = [
            { name: 'Psilocybin', value: strain.psilocybin }, { name: 'Psilocin', value: strain.psilocin },
            { name: 'Norpsilocin', value: strain.norpsilocin }, { name: 'Baeocystin', value: strain.baeocystin },
            { name: 'Norbaeocystin', value: strain.norbaeocystin }, { name: 'Aeruginascin', value: strain.aeruginascin }
        ].filter(c => c.value > 0);
        // Compound rows — same structure as adc-tryptamine-breakdown
        const compoundRows = compounds.map(c =>
            `<div class="adc-tryptamine-row"><span class="adc-compound-name">${c.name}:</span><span class="adc-compound-value">${formatNumber(c.value)} mcg/g</span></div>`
        ).join('');
        // Total row using same pattern, with updated label
        const totalRow = `<div class="adc-tryptamine-row"><span class="adc-compound-name">Psilocybin equivalent:</span><span class="adc-compound-value">${formatEquivalent(strain)} mcg/g</span></div>`;
        // Wrap in adc-tryptamine-breakdown.visible so it uses the same 2-col grid layout
        elements.strainPotency.innerHTML = `<div class="adc-tryptamine-breakdown visible">${compoundRows}${totalRow}</div>`;
    }

    function updateEdibleInfo() {
        elements.updateEdibleTrigger?.();
        updateCustomFeedback('edible', elements.edibleSelect, elements.customEdibleWrapper);
        if (!elements.edibleInfo) return;
        const edible = getCurrentEdible();
        if (!edible) { elements.edibleInfo.innerHTML = ''; elements.edibleInfo.style.display = 'none'; return; }
        elements.edibleInfo.style.display = '';
        
        let html = '';
        if (edible.brand) html += `<div class="adc-edible-info-row"><span>Brand:</span><span>${escapeHtml(edible.brand)}</span></div>`;
        const unitLabel = getUnitName(false).charAt(0).toUpperCase() + getUnitName(false).slice(1);
        html += `<div class="adc-edible-info-row"><span>${unitLabel}/Pkg:</span><span>${edible.piecesPerPackage}</span></div>`;
        
        // Show individual compounds per piece
        if (edible.psilocybin) html += `<div class="adc-edible-info-row"><span>Psilocybin:</span><span>${formatNumber(edible.psilocybin)} mcg</span></div>`;
        if (edible.psilocin) html += `<div class="adc-edible-info-row"><span>Psilocin:</span><span>${formatNumber(edible.psilocin)} mcg</span></div>`;
        if (edible.norpsilocin) html += `<div class="adc-edible-info-row"><span>Norpsilocin:</span><span>${formatNumber(edible.norpsilocin)} mcg</span></div>`;
        if (edible.baeocystin) html += `<div class="adc-edible-info-row"><span>Baeocystin:</span><span>${formatNumber(edible.baeocystin)} mcg</span></div>`;
        if (edible.norbaeocystin) html += `<div class="adc-edible-info-row"><span>Norbaeocystin:</span><span>${formatNumber(edible.norbaeocystin)} mcg</span></div>`;
        if (edible.aeruginascin) html += `<div class="adc-edible-info-row"><span>Aeruginascin:</span><span>${formatNumber(edible.aeruginascin)} mcg</span></div>`;
        
        html += `<div class="adc-edible-info-row total"><span>Psilocybin equivalent:</span><span>${formatEquivalent(edible)} mcg</span></div>`;
        
        elements.edibleInfo.innerHTML = html;
    }

    function renderResultCard(level, doseMin, doseMax, mcgMin, mcgMax, breakdown, shareData, prefix = '', doseLabel = '', doseLabelShort = '') {
        let breakdownHtml = '';
        if (breakdown.length && state.config.showCompoundBreakdown) {
            breakdownHtml = `<div class="adc-tryptamine-breakdown adc-breakdown-visible">${breakdown.map(b => `<div class="adc-tryptamine-row"><span class="adc-compound-name">${b.name}:</span><span class="adc-compound-value">${formatNumber(b.min)} – ${formatNumber(b.max)} mcg</span></div>`).join('')}</div>`;
        }
        return `<div class="adc-result-card ${level.id}" data-level-id="${level.id}">
            <div class="adc-card-main">
                <div class="adc-card-left">
                    <div class="adc-level-name">
                        <span class="adc-level-icon" aria-hidden="true">${level.icon}</span>
                        <span class="adc-level-name-text">${level.name}</span>
                        <span class="adc-level-mcg-inline" aria-hidden="true"><span class="adc-nowrap"><b>EQUIV.:</b> ${formatNumber(mcgMin)}–${formatNumber(mcgMax)} mcg</span> <span class="adc-collapse-sep">·</span> <span class="adc-nowrap">${doseLabelShort ? '<b>' + doseLabelShort + ':</b> ' : ''}${doseMin} – ${doseMax}</span></span>
                        <button type="button" class="adc-level-collapse-btn" aria-expanded="true" aria-label="Collapse ${level.name}">&#9662;</button>
                    </div>
                    <div class="adc-dose-info">
                        <div class="adc-dosage">${doseLabel ? '<span class="adc-dose-label"><b>' + doseLabel + ':</b></span> ' : ''}<span class="adc-nowrap">${doseMin} – ${doseMax}</span></div>
                        <div class="adc-psilocybin-range"><b>EQUIV.:</b> <span class="adc-nowrap">${formatNumber(mcgMin)} – ${formatNumber(mcgMax)} mcg</span></div>
                    </div>
                </div>
            </div>
            <div class="adc-description">${level.description}</div>
            ${breakdownHtml}
            <div class="adc-card-footer">
                ${shareData
                    ? `<button type="button" class="adc-share-btn" data-share="${shareData}">📤&nbsp; Share</button>`
                    : '<span>Sharing unavailable for this product. Only supported saved products and presets can be shared.</span>'}
            </div>
        </div>`;
    }
    function createShareData(type, productName, level, doseMin, doseMax, mcgMin, mcgMax, breakdown, productId, productData) {
        // An inline draft is local to this browser. Do not expose new fields
        // or issue a link that would use the recipient's unrelated draft.
        if (productId === 'custom') return null;
        const isCustom = isLocalProductId(productId);
        const snapshot = isCustom ? sharedSnapshot(type, productData) : null;
        if (isCustom && !snapshot) return null;
        const data = {
            type, product: String(productName), level: level.name,
            dose: `${doseMin} to ${doseMax}`, mcg: `${formatNumber(mcgMin)} to ${formatNumber(mcgMax)} mcg`,
            breakdown: breakdown.map(b => ({ name: b.name, amount: `${formatNumber(b.min)} to ${formatNumber(b.max)} mcg` })),
            [type === 'mushroom' ? 'strainId' : 'edibleId']: productId,
            [type === 'mushroom' ? 'strainData' : 'edibleData']: snapshot
        };
        return btoa(encodeURIComponent(JSON.stringify(data)));
    }

    function reapplyLevelCollapseState(type) {
        const containerId = type === 'mushroom' ? 'adc-mushroom-results' : 'adc-edible-results';
        const container = document.getElementById(containerId);
        if (!container) return;
        container.querySelectorAll('.adc-result-card').forEach(card => {
            const levelId = card.dataset.levelId;
            if (!levelId) return;
            const btn = card.querySelector('.adc-level-collapse-btn');
            if (collapsedLevels[type].has(levelId)) {
                card.classList.add('adc-level-collapsed');
                // Add tooltip with description + "Click to expand"
                const descEl = card.querySelector('.adc-description');
                if (descEl) {
                    const descText = descEl.textContent.trim();
                    card.setAttribute('title', descText + '\n\nClick to expand.');
                }
                if (btn) {
                    btn.innerHTML = '&#9652;'; // ▴
                    btn.setAttribute('aria-expanded', 'false');
                    btn.setAttribute('aria-label', 'Expand ' + (card.querySelector('.adc-level-name-text')?.textContent || ''));
                }
            } else {
                card.classList.remove('adc-level-collapsed');
                // Remove tooltip when expanded
                card.removeAttribute('title');
                if (btn) {
                    btn.innerHTML = '&#9662;'; // ▾
                    btn.setAttribute('aria-expanded', 'true');
                }
            }
        });
        // Check if collapsed inline text wraps; hide bullet separator when it does
        updateCollapsedBullets(container);
    }

    /**
     * Hide the · bullet in collapsed cards when the text wraps to two lines.
     * Compares the top offset of the first and last .adc-nowrap spans.
     */
    function updateCollapsedBullets(container) {
        if (!container) return;
        container.querySelectorAll('.adc-result-card.adc-level-collapsed').forEach(card => {
            const spans = card.querySelectorAll('.adc-level-mcg-inline .adc-nowrap');
            const sep = card.querySelector('.adc-collapse-sep');
            if (!sep || spans.length < 2) return;
            // If the two spans have different top positions, they're on different lines
            const firstTop = spans[0].getBoundingClientRect().top;
            const lastTop = spans[spans.length - 1].getBoundingClientRect().top;
            sep.style.display = (Math.abs(firstTop - lastTop) > 2) ? 'none' : '';
        });
    }

    // Re-check bullets on window resize (called from init)
    function initResizeListener() {
        if (!document.getElementById('adc-calculator')) return;
        let resizeTimer;
        window.addEventListener('resize', function() {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(function() {
                ['adc-mushroom-results', 'adc-edible-results'].forEach(id => {
                    updateCollapsedBullets(document.getElementById(id));
                });
            }, 100);
        });
    }

    /**
     * Render tolerance/sensitivity adjustment summary into a target element.
     * Used by both mushroom and edible results.
     */
    function renderAdjustmentSummary(el) {
        if (!el) return;
        const tolMult = getToleranceMultiplier(state.daysSinceLastDose);
        const adj = [];
        if (tolMult !== 100) {
            const hint = tolMult < 100 ? ' (Need LESS than others)' : ' (Need MORE than others)';
            adj.push(`Tolerance: ${tolMult}%${hint}`);
        }
        if (state.sensitivity !== 100) {
            const hint = state.sensitivity < 100 ? ' (Need LESS than others)' : ' (Need MORE than others)';
            adj.push(`Sensitivity: ${state.sensitivity}%${hint}`);
        }
        el.innerHTML = adj.length > 0 ? adj.join(' &bull; ') : '';
        el.style.display = adj.length > 0 ? '' : 'none';
    }

    function updateMushroomResults(weightLbs = state.weightLbs) {
        if (!elements.mushroomResults) return;
        const strain = getCurrentStrain();
        const section = elements.mushroomResults.closest('.adc-results-section');
        if (!strain) {
            elements.mushroomResults.innerHTML = '';
            if (elements.mushroomSummary) elements.mushroomSummary.innerHTML = '';
            if (section) section.classList.add('adc-section-hidden');
            return;
        }
        if (section) section.classList.remove('adc-section-hidden');
        const tolMult = getToleranceMultiplier(state.daysSinceLastDose) / 100;
        const sensMult = state.sensitivity / 100;
        const totalMult = tolMult * sensMult;
        const html = EXPERIENCE_LEVELS.map(level => {
            const mcgMin = level.mcgPerLbMin * weightLbs * totalMult;
            const mcgMax = level.mcgPerLbMax * weightLbs * totalMult;
            const gramsMin = calculateMushroomDose(mcgMin, strain);
            const gramsMax = calculateMushroomDose(mcgMax, strain);
            const breakdown = getCompoundBreakdown(strain, gramsMin, gramsMax);
            const shareData = createShareData('mushroom', strain.name, level, formatGrams(gramsMin), formatGrams(gramsMax), mcgMin, mcgMax, breakdown, state.strainId, strain);
            return renderResultCard(level, formatGrams(gramsMin), formatGrams(gramsMax), mcgMin, mcgMax, breakdown, shareData, '', 'DRY WEIGHT 🍄', 'DW🍄');
        }).join('');
        elements.mushroomResults.innerHTML = html;
        // Summary
        renderAdjustmentSummary(elements.mushroomSummary);
        reapplyLevelCollapseState('mushroom');
    }

    function updateEdibleResults(weightLbs = state.weightLbs) {
        if (!elements.edibleResults) return;
        const edible = getCurrentEdible();
        const section = elements.edibleResults.closest('.adc-results-section');
        if (!edible) {
            elements.edibleResults.innerHTML = '';
            if (elements.edibleSummary) elements.edibleSummary.innerHTML = '';
            if (section) section.classList.add('adc-section-hidden');
            return;
        }
        if (section) section.classList.remove('adc-section-hidden');
        const tolMult = getToleranceMultiplier(state.daysSinceLastDose) / 100;
        const sensMult = state.sensitivity / 100;
        const totalMult = tolMult * sensMult;
        const html = EXPERIENCE_LEVELS.map(level => {
            const mcgMin = level.mcgPerLbMin * weightLbs * totalMult;
            const mcgMax = level.mcgPerLbMax * weightLbs * totalMult;
            const piecesMin = calculateEdibleDose(mcgMin, edible);
            const piecesMax = calculateEdibleDose(mcgMax, edible);
            const breakdown = getCompoundBreakdown(edible, piecesMin, piecesMax);
            const productName = edible.brand ? `${edible.brand} ${edible.name}` : edible.name;
            const shareData = createShareData('edible', productName, level, formatPieces(piecesMin), formatPieces(piecesMax), mcgMin, mcgMax, breakdown, state.edibleId, edible);
            return renderResultCard(level, formatPieces(piecesMin), formatPieces(piecesMax), mcgMin, mcgMax, breakdown, shareData, 'edible-', '');
        }).join('');
        elements.edibleResults.innerHTML = html;
        // Summary
        renderAdjustmentSummary(elements.edibleSummary);
        reapplyLevelCollapseState('edible');
    }

    function updateConverter() {
        if (!elements.converterStrain || !state.config.showQuickConverter) return;
        const strain = getCurrentStrain();
        if (!strain) {
            if (elements.converterSection) elements.converterSection.style.display = 'none';
            elements.converterStrain.textContent = '';
            if (elements.mcgInput) elements.mcgInput.value = '';
            if (elements.gramsInput) elements.gramsInput.value = '';
            if (elements.converterBreakdown) elements.converterBreakdown.textContent = '';
            return;
        }
        if (elements.converterSection) elements.converterSection.style.display = '';
        elements.converterStrain.textContent = `Using: ${strain.name} (${formatEquivalent(strain)} mcg/g)`;
        
        // Always recalculate from the field the user edited. The other
        // field is a rounded display and must never become an input here.
        if (state.converterSource === 'grams') handleConverterGrams();
        else handleConverterMcg();
    }

    function updateStrainControls() {
        if (!elements.strainControls) return;
        const editBtn = elements.strainControls.querySelector('.adc-edit-btn');
        const deleteBtn = elements.strainControls.querySelector('.adc-delete-btn');
        const isCustom = state.strainId.startsWith('user-') || state.strainId.startsWith('shared-');
        const isScanned = state.strainId.startsWith('scan-');
        if (editBtn) editBtn.style.display = isCustom ? '' : 'none';
        if (deleteBtn) deleteBtn.style.display = (isCustom || isScanned) ? '' : 'none';
    }

    function updateEdibleControls() {
        if (!elements.edibleControls) return;
        const editBtn = elements.edibleControls.querySelector('.adc-edit-btn');
        const deleteBtn = elements.edibleControls.querySelector('.adc-delete-btn');
        const isCustom = state.edibleId.startsWith('user-') || state.edibleId.startsWith('shared-');
        const isScanned = state.edibleId.startsWith('scan-');
        if (editBtn) editBtn.style.display = isCustom ? '' : 'none';
        if (deleteBtn) deleteBtn.style.display = (isCustom || isScanned) ? '' : 'none';
    }

    /**
     * Display label for a scanned (maker QR) entry: "Brand: Name (Lab)".
     * Maker QRs carry brand and testing-lab fields; showing them in the
     * dropdown is what distinguishes two products with the same name.
     */
    function scannedLabel(item) {
        if (!item) return '';
        return (item.brand ? item.brand + ': ' : '') +
            (item.name || '') +
            (item.lab ? ' (' + item.lab + ')' : '');
    }

    function updateAll() {
        updateWeightDisplay();
        updateToleranceDisplay();
        updateSensitivityDisplay();
        updateStrainPotency();
        updateStrainControls();
        updateEdibleInfo();
        updateEdibleControls();
        if (state.activeTab === 'mushrooms') { updateMushroomResults(); updateConverter(); }
        else { updateEdibleResults(); }
        announceUpdate();
    }

    /**
     * Concise screen-reader announcement after recalculation. The results
     * grids deliberately have no aria-live region: replacing all six cards
     * re-read the entire grid on every input change, flooding TTS users.
     */
    function announceUpdate(weightLbs = state.weightLbs) {
        const statusEl = document.getElementById('adc-sr-status');
        if (!statusEl) return;
        const product = state.activeTab === 'mushrooms' ? getCurrentStrain() : getCurrentEdible();
        if (!product) { statusEl.textContent = ''; return; }
        const lbs = Math.round(weightLbs);
        statusEl.textContent = 'Doses updated for ' + product.name + ' at ' + lbs + ' pounds.';
    }
/**
 * Searchable product picker — part of calculator.js.
 * Keep the select as the source of grouped options and the native fallback.
 */
    function initProductPicker(select, kind, title, searchBy, listLabel, isLoading) {
        const prefix = 'adc-' + kind;
        const dialog = document.createElement('dialog');
        if (!select || !dialog.showModal) return;

        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.id = prefix + '-trigger';
        trigger.className = 'adc-select adc-product-trigger';
        trigger.setAttribute('aria-haspopup', 'dialog');
        const label = select.labels[0];
        label.id = prefix + '-label';
        label.htmlFor = trigger.id;
        trigger.setAttribute('aria-labelledby', label.id + ' ' + trigger.id);
        select.hidden = true;
        // Update a persistent text node so the emoji observer never receives
        // a newly inserted text node as a separate parse target.
        const current = document.createElement('bdi');
        current.className = 'wp-exclude-emoji';
        const currentText = document.createTextNode('');
        current.append(currentText);
        trigger.append(current);
        select.after(trigger);

        function updateTrigger() {
            const option = select.selectedOptions[0] || select.options[0];
            currentText.data = option.text;
            trigger.disabled = isLoading();
        }
        updateTrigger();

        const searchLabel = 'Search by ' + searchBy;
        dialog.id = prefix + '-picker';
        dialog.className = 'adc-product-picker';
        dialog.setAttribute('aria-labelledby', prefix + '-picker-title');
        dialog.innerHTML = `
            <div class="adc-picker-header">
                <strong id="${prefix}-picker-title">${title}</strong>
                <button type="button" aria-label="Close ${kind} picker">×</button>
            </div>
            <div class="adc-picker-search">
                <input type="search" aria-label="${searchLabel}" placeholder="${searchLabel}" autocomplete="off" autofocus>
                <button type="button" aria-label="Clear search" hidden>Clear</button>
            </div>
            <div role="status"></div>
            <div class="adc-picker-list" role="region" aria-label="${listLabel}"></div>`;
        elements.calculator.append(dialog);
        const search = dialog.querySelector('input');
        const clear = dialog.querySelector('.adc-picker-search button');
        const status = dialog.querySelector('[role="status"]');
        const list = dialog.querySelector('.adc-picker-list');

        function render() {
            const query = search.value.trim().toLowerCase();
            clear.hidden = !search.value;
            const results = document.createDocumentFragment();
            let group;
            let heading;
            let count = 0;
            for (const option of select.options) {
                if (option.disabled || !option.text.toLowerCase().includes(query)) continue;
                if (option.parentElement !== select && option.parentElement !== group) {
                    group = option.parentElement;
                    heading = document.createElement('div');
                    heading.id = prefix + '-picker-group-' + count;
                    heading.className = 'adc-picker-group';
                    heading.textContent = group.label;
                    results.append(heading);
                }
                const row = document.createElement('button');
                row.type = 'button';
                row.value = option.value;
                const name = document.createElement('bdi');
                name.className = 'wp-exclude-emoji';
                name.textContent = option.text;
                row.append(name);
                if (heading) row.setAttribute('aria-describedby', heading.id);
                if (option.selected) row.setAttribute('aria-current', 'true');
                results.append(row);
                count++;
            }
            list.replaceChildren(results);
            list.scrollTop = 0;
            status.textContent = count ? count + (count === 1 ? ' result' : ' results')
                : query ? 'No matches. Try another ' + searchBy + '.' : 'No ' + listLabel.toLowerCase() + ' available.';
        }

        trigger.addEventListener('click', () => {
            search.value = '';
            render();
            dialog.showModal();
            list.querySelector('[aria-current]')?.scrollIntoView({ block: 'center' });
        });
        dialog.querySelector('.adc-picker-header button').addEventListener('click', () => dialog.close());
        dialog.addEventListener('click', e => {
            if (e.target !== dialog) return;
            const rect = dialog.getBoundingClientRect();
            if (e.clientX < rect.left || e.clientX > rect.right || e.clientY < rect.top || e.clientY > rect.bottom) dialog.close();
        });
        search.addEventListener('input', render);
        clear.addEventListener('click', () => {
            search.value = '';
            render();
            search.focus();
        });
        list.addEventListener('click', e => {
            const row = e.target.closest('button');
            if (!row) return;
            select.value = row.value;
            dialog.close();
            select.dispatchEvent(new window.Event('change', { bubbles: true }));
        });
        dialog.addEventListener('keydown', e => {
            if (e.isComposing) return;
            // A search input can consume Escape to clear just its text.
            if (e.key === 'Escape') {
                e.preventDefault();
                dialog.close();
                return;
            }
            if (e.target !== search && !list.contains(e.target)) return;
            if (e.key === 'Enter' && e.target === search) {
                e.preventDefault();
                const matches = list.querySelectorAll('button');
                if (matches.length === 1) matches[0].click();
                else matches[0]?.focus();
                return;
            }
            if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
            e.preventDefault();
            const rows = Array.from(list.querySelectorAll('button'));
            const index = rows.indexOf(e.target);
            if (e.key === 'ArrowDown') rows[index + 1]?.focus();
            else if (index === 0) search.focus();
            else rows[index < 0 ? rows.length - 1 : index - 1]?.focus();
        });
        return updateTrigger;
    }
/**
 * Modals & Sharing — Part of calculator.js
 * Built by: bash public/js/build-js.sh
 * DO NOT edit calculator.js or calculator.min.js directly.
 * Edit the module files in public/js/modules/ then rebuild.
 */

    // ============================================================================
    // FOCUS TRAP UTILITY (F-002: Accessibility)
    // ============================================================================
    
    /**
     * Trap focus within a modal element
     * @param {HTMLElement} modal - The modal element to trap focus in
     * @returns {Function} Cleanup function to remove event listeners
     */
    function trapFocus(modal) {
        const focusableSelector = 'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])';
        // Recompute on every keypress: the modals toggle field visibility and
        // swap footer buttons, so a one-time snapshot let Tab land on hidden
        // elements (focus appeared to vanish for keyboard users).
        const getFocusable = () => [...modal.querySelectorAll(focusableSelector)]
            .filter(el => !el.disabled && el.tabIndex >= 0 && el.offsetParent !== null);

        // Keep each layer's focus and inert state separate. On later opens
        // the editor has already made its existing submit overlay inert.
        const previousFocusElement = document.activeElement;
        const wasInert = modal.inert;
        modal.inert = false;
        getFocusable()[0]?.focus();

        // Handle keyboard navigation
        const handleKeydown = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                // Find and click the close button
                const closeBtn = modal.querySelector('.adc-modal-close');
                if (closeBtn) closeBtn.click();
                return;
            }

            if (e.key !== 'Tab') return;

            const focusable = getFocusable();
            if (focusable.length === 0) return;
            const firstFocusable = focusable[0];
            const lastFocusable = focusable[focusable.length - 1];

            if (e.shiftKey) {
                if (document.activeElement === firstFocusable) {
                    e.preventDefault();
                    lastFocusable.focus();
                }
            } else {
                if (document.activeElement === lastFocusable) {
                    e.preventDefault();
                    firstFocusable.focus();
                }
            }
        };

        modal.addEventListener('keydown', handleKeydown);

        // Hide the background from assistive tech WITHOUT hiding the modal:
        // the modal lives INSIDE #adc-calculator, so aria-hidden on the
        // calculator itself put the open modal inside a hidden subtree and
        // screen readers announced nothing at all (and aria-hidden on an
        // ancestor of the focused element violates the ARIA spec). Instead,
        // mark the calculator's other direct children inert.
        const calculator = document.getElementById('adc-calculator');
        const inerted = [];
        if (calculator) {
            [...calculator.children].forEach(child => {
                if (child !== modal && !child.contains(modal) && !child.inert) {
                    child.inert = true;
                    inerted.push(child);
                }
            });
        }

        // Return cleanup function
        return () => {
            modal.removeEventListener('keydown', handleKeydown);
            modal.inert = wasInert;
            inerted.forEach(child => { child.inert = false; });
            // Restore focus
            if (previousFocusElement && previousFocusElement.focus) {
                previousFocusElement.focus();
            }
        };
    }

    /**
     * F-007: Update sensitivity slider aria-valuetext
     */
    function updateSensitivityAria(value) {
        const slider = document.getElementById('adc-sensitivity-slider');
        if (!slider) return;
        let description;
        if (value < 50) description = 'Very sensitive (lower doses needed)';
        else if (value < 80) description = 'Sensitive';
        else if (value <= 120) description = 'Normal sensitivity';
        else if (value <= 180) description = 'Tolerant';
        else description = 'Very tolerant (higher doses needed)';
        slider.setAttribute('aria-valuetext', value + '% - ' + description);
    }

    /**
     * F-010: Enhanced share functionality with Web Share API
     */
    /**
     * Show a lightweight toast notification (auto-dismisses)
     */
    function showToast(message, duration = 2000) {
        const toast = document.createElement('div');
        toast.className = 'adc-toast';
        toast.setAttribute('role', 'status');
        toast.setAttribute('aria-live', 'polite');
        toast.textContent = message;
        (document.getElementById('adc-calculator') || document.body).appendChild(toast);
        requestAnimationFrame(() => toast.classList.add('adc-toast-show'));
        setTimeout(() => {
            toast.classList.remove('adc-toast-show');
            setTimeout(() => toast.remove(), 300);
        }, duration);
    }

    async function handleShareAction(data, encodedData) {
        const destination = new URL(window.location.pathname, window.location.origin);
        const query = new URLSearchParams(window.location.search);
        // Keep WordPress routing but never include unrelated query data.
        for (const key of ['page_id', 'pagename', 'p']) {
            if (query.has(key)) destination.searchParams.set(key, query.get(key));
        }
        destination.searchParams.set('share', encodedData);
        const shareUrl = destination.href;
        const shareText = `🍄 ${data.product || 'Mushroom'} Dose: ${data.dose} for ${data.level} experience (${data.mcg})`;
        
        // Create share modal
        const modal = document.createElement('div');
        modal.className = 'adc-share-modal-overlay';
        modal.innerHTML = `
            <div class="adc-share-modal">
                <div class="adc-share-modal-header">
                    <h3>📤 Share This Dose</h3>
                    <button type="button" class="adc-modal-close" aria-label="Close">X</button>
                </div>
                <div class="adc-share-modal-body">
                    <div class="adc-share-preview">
                        <div class="adc-share-product">${escapeHtml(data.product || 'Unknown')}</div>
                        <div class="adc-share-level">${escapeHtml(data.level)}</div>
                        <div class="adc-share-dose-display">${escapeHtml(data.dose)}</div>
                        <div class="adc-share-mcg">${escapeHtml(data.mcg)}</div>
                    </div>
                    <div class="adc-share-actions">
                        <button type="button" class="adc-btn adc-btn-primary adc-copy-text-btn">📋 Copy Text</button>
                        <button type="button" class="adc-btn adc-copy-link-btn">🔗 Copy Link</button>
                        ${navigator.share ? '<button type="button" class="adc-btn adc-native-share-btn">📤 Share...</button>' : ''}
                    </div>
                    <div class="adc-share-feedback" style="display:none;"></div>
                </div>
            </div>
        `;
        // Append inside the calculator container so the ID-prefixed CSS applies
        // (@scope itself was removed in v2.12.50 for Firefox support).
        (document.getElementById('adc-calculator') || document.body).appendChild(modal);
        
        // Set up focus trap
        const cleanup = trapFocus(modal);
        
        // Event handlers
        const closeModal = () => {
            cleanup();
            modal.remove();
        };
        
        modal.querySelector('.adc-modal-close').addEventListener('click', closeModal);
        modal.addEventListener('click', (e) => { if (e.target === modal) closeModal(); });
        
        modal.querySelector('.adc-copy-text-btn').addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(shareText);
                showToast('✓ Text copied!');
            } catch { showToast('Failed to copy'); }
        });
        
        modal.querySelector('.adc-copy-link-btn').addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(shareUrl);
                showToast('✓ Link copied!');
            } catch { showToast('Failed to copy'); }
        });
        
        const nativeBtn = modal.querySelector('.adc-native-share-btn');
        if (nativeBtn) {
            nativeBtn.addEventListener('click', async () => {
                try {
                    await navigator.share({
                        title: 'Mushroom Dose Calculator',
                        text: shareText,
                        url: shareUrl
                    });
                    closeModal();
                } catch (err) {
                    if (err.name !== 'AbortError') showToast('Share cancelled');
                }
            });
        }
    }

    // ============================================================================
    // MODALS
    // ============================================================================
    
    // Opening an editor fills fields programmatically, bypassing input events.
    // Start a fresh QR draft here, keeping the draft when a nested dialog closes.
    function resetEditorQR(modal, type) {
        const panel = modal.querySelector('[data-adc-modal-qr-panel]');
        if (!panel) return;
        panel.hidden = true;
        panel.querySelector('[data-adc-modal-qr-url]').value = '';
        const canvas = panel.querySelector('[data-adc-modal-qr-canvas]');
        canvas.getContext('2d')?.clearRect(0, 0, canvas.width, canvas.height);
        for (const key of ['brand', 'batch', 'lab']) {
            const field = modal.querySelector('#adc-modal-' + type + '-' + key);
            if (field) field.value = '';
        }
    }

    function openStrainModal(editId = null) {
        const modal = elements.strainModal;
        if (!modal) return;
        resetEditorQR(modal, 'strain');
        const title = modal.querySelector('#adc-strain-modal-title');
        const nameInput = modal.querySelector('#adc-modal-strain-name');
        const compounds = COMPOUNDS;
        if (editId && state.customStrains[editId]) {
            const strain = state.customStrains[editId];
            title.textContent = 'Edit Custom Strain';
            nameInput.value = strain.name || '';
            compounds.forEach(c => { const input = modal.querySelector(`#adc-modal-${c}`); if (input) input.value = strain[c] || ''; });
            state.editingStrainId = editId;
        } else if (state.strainId === 'custom') {
            // Copy values from inline custom form
            title.textContent = 'Add Custom Strain';
            nameInput.value = '';
            compounds.forEach(c => { const input = modal.querySelector(`#adc-modal-${c}`); if (input) input.value = state.customStrain[c] || ''; });
            state.editingStrainId = null;
        } else {
            title.textContent = 'Add Custom Strain';
            nameInput.value = '';
            compounds.forEach(c => { const input = modal.querySelector(`#adc-modal-${c}`); if (input) input.value = ''; });
            state.editingStrainId = null;
        }
        modal.classList.add('show');
        // F-002: Set up focus trap
        if (activeModalCleanup) activeModalCleanup();
        activeModalCleanup = trapFocus(modal);
    }

    function closeStrainModal() { 
        if (elements.strainModal) elements.strainModal.classList.remove('show');
        // F-002: Clean up focus trap and restore focus
        if (activeModalCleanup) { activeModalCleanup(); activeModalCleanup = null; }
    }

    function readEditorProduct(type) {
        const edible = type === 'edible';
        const modal = edible ? elements.edibleModal : elements.strainModal;
        if (!modal) return null;
        const name = modal.querySelector(`#adc-modal-${type}-name`).value.trim();
        if (!name) {
            adcError(edible ? 'Please enter a product name' : 'Please enter a strain name');
            return null;
        }
        const draft = { name };
        const prefix = edible ? '#adc-modal-edible-' : '#adc-modal-';
        for (const key of COMPOUNDS) {
            draft[key] = readCustomNumber(modal.querySelector(prefix + key));
        }
        if (edible) {
            draft.brand = modal.querySelector('#adc-modal-edible-brand').value.trim();
            draft.piecesPerPackage = readCustomNumber(modal.querySelector('#adc-modal-edible-pieces'));
        }
        const { product, error } = validateCustomProduct(draft, edible ? 'package' : 'gram');
        if (error) adcError(error);
        return product;
    }

    function saveStrain() {
        const strainData = readEditorProduct('strain');
        if (!strainData) return;
        const id = state.editingStrainId || ('user-' + Date.now());
        state.customStrains[id] = strainData;
        state.editingStrainId = null;
        saveToStorage(STORAGE_KEYS.customStrains, state.customStrains);
        populateStrainSelect();
        state.strainId = id;
        elements.strainSelect.value = id;
        handleStrainChange({ target: { value: id } });
        closeStrainModal();
    }

    async function deleteStrain() {
        const strainData = state.customStrains[state.strainId] || state.scannedStrains[state.strainId];
        if (!strainData) return;
        if (!await adcConfirm(`Delete "${strainData.name}"? This cannot be undone.`, { danger: true, title: "Delete Strain", confirmText: "Delete" })) return;
        if (state.strainId.startsWith('user-') || state.strainId.startsWith('shared-')) {
            delete state.customStrains[state.strainId];
            saveToStorage(STORAGE_KEYS.customStrains, state.customStrains);
        } else if (state.strainId.startsWith('scan-')) {
            delete state.scannedStrains[state.strainId];
            saveToStorage(STORAGE_KEYS.scannedStrains, state.scannedStrains);
        }
        state.strainId = '';
        populateStrainSelect();
        elements.strainSelect.value = '';
        updateStrainPotency();
        updateStrainControls();
        updateMushroomResults();
        updateConverter();
        announceUpdate();
    }

    function openEdibleModal(editId = null) {
        const modal = elements.edibleModal;
        if (!modal) return;
        resetEditorQR(modal, 'edible');
        const title = modal.querySelector('#adc-edible-modal-title');
        const nameInput = modal.querySelector('#adc-modal-edible-name');
        const brandInput = modal.querySelector('#adc-modal-edible-brand');
        const piecesInput = modal.querySelector('#adc-modal-edible-pieces');
        const compounds = COMPOUNDS;
        if (editId && state.customEdibles[editId]) {
            const edible = state.customEdibles[editId];
            // Without the original count, per-piece values cannot be turned
            // back into package totals. Ask for both instead of assuming one.
            const count = edible.piecesPerPackage;
            const pieces = Number.isSafeInteger(count) && count > 0 ? count : '';
            title.textContent = 'Edit Custom Edible';
            nameInput.value = edible.name || '';
            brandInput.value = edible.brand || '';
            piecesInput.value = pieces;
            compounds.forEach(c => { const input = modal.querySelector(`#adc-modal-edible-${c}`); if (input) input.value = pieces && edible[c] ? edible[c] * pieces : ''; });
            state.editingEdibleId = editId;
        } else if (state.edibleId === 'custom') {
            // Copy values from inline custom form
            title.textContent = 'Add Custom Edible';
            nameInput.value = '';
            brandInput.value = '';
            piecesInput.value = state.customEdible.piecesPerPackage || '';
            compounds.forEach(c => { const input = modal.querySelector(`#adc-modal-edible-${c}`); if (input) input.value = state.customEdible[c] || ''; });
            state.editingEdibleId = null;
        } else {
            title.textContent = 'Add Custom Edible';
            nameInput.value = '';
            brandInput.value = '';
            piecesInput.value = '';
            compounds.forEach(c => { const input = modal.querySelector(`#adc-modal-edible-${c}`); if (input) input.value = ''; });
            state.editingEdibleId = null;
        }
        modal.classList.add('show');
        // F-002: Set up focus trap
        if (activeModalCleanup) activeModalCleanup();
        activeModalCleanup = trapFocus(modal);
    }

    function closeEdibleModal() { 
        if (elements.edibleModal) elements.edibleModal.classList.remove('show');
        // F-002: Clean up focus trap and restore focus
        if (activeModalCleanup) { activeModalCleanup(); activeModalCleanup = null; }
    }

    function saveEdible() {
        const edibleData = readEditorProduct('edible');
        if (!edibleData) return;
        const id = state.editingEdibleId || ('user-' + Date.now());
        state.customEdibles[id] = edibleData;
        state.editingEdibleId = null;
        saveToStorage(STORAGE_KEYS.customEdibles, state.customEdibles);
        populateEdibleSelect();
        state.edibleId = id;
        elements.edibleSelect.value = id;
        handleEdibleChange({ target: { value: id } });
        closeEdibleModal();
    }

    async function deleteEdible() {
        const edibleData = state.customEdibles[state.edibleId] || state.scannedEdibles[state.edibleId];
        if (!edibleData) return;
        if (!await adcConfirm(`Delete "${edibleData.name}"? This cannot be undone.`, { danger: true, title: "Delete Edible", confirmText: "Delete" })) return;
        if (state.edibleId.startsWith('user-') || state.edibleId.startsWith('shared-')) {
            delete state.customEdibles[state.edibleId];
            saveToStorage(STORAGE_KEYS.customEdibles, state.customEdibles);
        } else if (state.edibleId.startsWith('scan-')) {
            delete state.scannedEdibles[state.edibleId];
            saveToStorage(STORAGE_KEYS.scannedEdibles, state.scannedEdibles);
        }
        state.edibleId = '';
        populateEdibleSelect();
        elements.edibleSelect.value = '';
        updateEdibleInfo();
        updateEdibleControls();
        updateEdibleResults();
        announceUpdate();
    }

    async function resetAllData() {
        if (!await adcConfirm('Clear calculator products and preferences, then reload? Your Remember choice and separate QR maker records will be kept.', { danger: true, title: 'Clear All Data', confirmText: 'Clear Everything' })) return;
        Object.values(STORAGE_KEYS).forEach(key => {
            if (key !== STORAGE_KEYS.dontkeep) safeStorageRemove(key);
        });
        safeStorageRemove(STORAGE_VERSION_KEY);
        safeStorageRemove(COLLAPSE_STORAGE_KEY);
        safeStorageRemove(LEVEL_COLLAPSE_KEY);
        window.location.reload();
    }

    // ============================================================================
    // SHARING
    // ============================================================================
    
    // Both ends of a link use the same existing 100000 ceiling. Copy only
    // fields needed to identify the product and reproduce its potency.
    function sharedSnapshot(type, data) {
        const edible = type === 'edible';
        if (!data || typeof data !== 'object' || Array.isArray(data)) return null;
        const { product } = validateCustomProduct(data, edible ? 'piece' : 'gram');
        if (!product || COMPOUNDS.some(key => product[key] > 100000)) return null;
        if (typeof product.name !== 'string' || !product.name.trim()) return null;
        const snapshot = { name: product.name.slice(0, 200) };
        for (const key of COMPOUNDS) snapshot[key] = product[key] || 0;
        if (edible) {
            if (product.piecesPerPackage > 100000) return null;
            snapshot.piecesPerPackage = product.piecesPerPackage;
            if (typeof product.brand === 'string') snapshot.brand = product.brand.slice(0, 200);
        }
        return snapshot;
    }

    function resolveSharedProduct(data) {
        if (!data || !['edible', 'mushroom'].includes(data.type)) return null;
        const edible = data.type === 'edible';
        if (edible ? !elements.edibleSelect : !elements.strainSelect) return null;
        const id = edible ? data.edibleId : data.strainId;
        const payload = edible ? data.edibleData : data.strainData;
        if (typeof id !== 'string' || !id || id === 'custom') return null;
        if (isLocalProductId(id)) {
            const snapshot = sharedSnapshot(data.type, payload);
            return snapshot ? { edible, snapshot } : null;
        }
        // Only a real catalog code can be resolved by ID alone.
        const catalog = edible ? state.edibles : state.strains;
        if (payload != null || !findCatalogProduct(catalog, id)) return null;
        return { edible, id };
    }

    function checkForSharedDose() {
        const url = new URL(window.location.href);
        const shareData = url.searchParams.get('share');
        if (shareData === null) return;
        url.searchParams.delete('share');
        history.replaceState(history.state, '', url.href);
        try {
            const data = JSON.parse(decodeURIComponent(atob(shareData)));
            const selection = resolveSharedProduct(data);
            if (selection) {
                showSharedDosePopup(data, selection);
                return;
            }
        } catch { /* Malformed links get the same explanation as incompatible ones. */ }
        adcError('This shared product is unavailable or contains unsupported values. Ask the sender for a new link.');
    }

    function showSharedDosePopup(data, selection) {
        let breakdownHtml = '';
        if (data.breakdown && data.breakdown.length > 0) {
            breakdownHtml = '<div class="adc-shared-breakdown">';
            data.breakdown.forEach(b => { breakdownHtml += `<div class="adc-shared-row"><span>${escapeHtml(b.name)}:</span><span>${escapeHtml(b.amount)}</span></div>`; });
            breakdownHtml += '</div>';
        }
        const popup = document.createElement('div');
        popup.className = 'adc-share-popup-overlay';
        popup.innerHTML = `<div class="adc-share-popup"><div class="adc-share-popup-header"><h3>🍄 Shared Dose</h3></div><div class="adc-share-popup-body"><p class="adc-shared-intro">Someone shared their recommended dose with you:</p><div class="adc-shared-product">${escapeHtml(data.product || 'Unknown')}</div><div class="adc-shared-level">${escapeHtml(data.level)}</div><div class="adc-shared-dose">${escapeHtml(data.dose)}</div><div class="adc-shared-mcg">${escapeHtml(data.mcg)}</div>${breakdownHtml}<p class="adc-shared-note">Note: Dosage varies by body weight. Calculate your personal dose below!</p></div><div class="adc-share-popup-footer"><button type="button" class="adc-btn adc-btn-primary" id="adc-close-share-popup">Calculate My Dose</button></div></div>`;
        // Append inside the calculator container so the ID-prefixed CSS applies
        // (@scope itself was removed in v2.12.50 for Firefox support).
        (document.getElementById('adc-calculator') || document.body).appendChild(popup);
        popup.querySelector('#adc-close-share-popup').addEventListener('click', () => {
            popup.remove();
            applySharedData(selection);
        });
    }

    function applySharedData({ edible, snapshot, id }) {
        if (snapshot) {
            id = 'shared-' + Date.now();
            const products = edible ? state.customEdibles : state.customStrains;
            products[id] = snapshot;
            saveToStorage(edible ? STORAGE_KEYS.customEdibles : STORAGE_KEYS.customStrains, products);
        }
        if (edible) {
            state.edibleId = id;
            populateEdibleSelect();
        } else {
            state.strainId = id;
            populateStrainSelect();
        }
        handleTabChange(edible ? 'edibles' : 'mushrooms');
    }

    // ============================================================================
    // URL PARSING
    // ============================================================================
    
    function getTabFromUrl() {
        const hash = window.location.hash.toLowerCase();
        if (hash === '#edibles' || hash === '#e') return 'edibles';
        if (hash === '#mushrooms' || hash === '#m') return 'mushrooms';
        const params = new URLSearchParams(window.location.search);
        const tabParam = (params.get('tab') || params.get('t') || '').toLowerCase();
        if (tabParam === 'edibles' || tabParam === 'e') return 'edibles';
        if (tabParam === 'mushrooms' || tabParam === 'm') return 'mushrooms';
        return null;
    }

    function showMissingProduct() {
        // Neither a saved selection nor another payload on the same URL
        // identifies the product that failed the short-code lookup.
        state.suspendedSelections = { strainId: state.strainId, edibleId: state.edibleId };
        state.strainId = '';
        state.edibleId = '';
        const notice = document.createElement('div');
        notice.id = 'adc-missing-product';
        notice.className = 'adc-input-group adc-box';
        notice.style.gridColumn = '1 / -1';
        notice.setAttribute('role', 'alert');
        document.getElementById('adc-input-section').prepend(notice);
        notice.textContent = 'Product not found. Check the QR code or select the correct product below to see results.';
    }

    function parseUrlParams(typed) {
        const params = new URLSearchParams(window.location.search);
        const original = params.get('code');
        // Match the stored spelling, without trusting a cached page's unrelated selection.
        const code = typed?.code && typed.code.toLowerCase() === original?.toLowerCase() ? typed.code : original;
        const kind = params.get('type') || params.get('t');
        const type = kind === 'trains' ? 'strain' : kind;
        if (code && (type === 'strain' || type === 'm')) { state.strainId = catalogProductId(code); state.activeTab = 'mushrooms'; }
        else if (code && (type === 'edible' || type === 'e')) { state.edibleId = catalogProductId(code); state.activeTab = 'edibles'; }
        const compact = params.get('d');
        const reject = () => adcError('Invalid QR product. Check the whole microgram amounts, allowed ranges and number of pieces. No record was added.');
        if (compact !== null) {
            const parsed = parseCompactData(compact);
            if (!parsed) return reject();
            const edible = parsed.type === 'edible';
            const product = edible ? compactToEdible(parsed) : compactToStrain(parsed);
            if (!product) return reject();
            // A compact scan also suppresses legacy parameters on the server.
            // Remove those stale parameters so reload cannot queue a second item.
            const keys = ['d', 'data', 'strain'];
            for (const key of ['type', 't']) {
                if (params.get(key) === 'edible') keys.push(key);
            }
            if (edible) addScannedEdible(product, keys);
            else addScannedStrain(product, keys);
            return;
        }
        if (params.has('data')) {
            const parsed = parseLegacyData(params.get('data'));
            if (!parsed) return reject();
            addScannedStrain(parsed, ['data']);
            return;
        }
        if (!code && type !== 'edible' && params.has('strain')) {
            const fields = { name: params.get('strain'), batch: params.get('batch') };
            for (const key of COMPOUNDS) fields[key] = params.get(key);
            const strain = compactToStrain(fields);
            if (!strain || !fields.name) return reject();
            addScannedStrain(strain, ['strain', 'batch', ...COMPOUNDS]);
            return;
        }
        if (!code && type === 'edible' && params.has('total_mg')) {
            const edible = parseEdibleLegacyParams(params);
            if (!edible) return reject();
            addScannedEdible(edible, [
                params.get('type') ? 'type' : 't',
                params.get('pname') ? 'pname' : 'name',
                'pieces', 'pieces_per_package',
                'total_mg', 'brand', 'batch'
            ]);
        }
    }

    const COMPACT_TO_KEY = {
        n: 'name', t: 'type',
        pb: 'psilocybin', pc: 'psilocin', npc: 'norpsilocin',
        b: 'baeocystin', nb: 'norbaeocystin', a: 'aeruginascin',
        tm: 'total_mg', pp: 'pieces',
        br: 'brand', bn: 'batch', lb: 'lab'
    };

    // Scanned QR data is unverified maker input: anyone can hand-write a ?d=
    // URL claiming any potency. Reject values outside the same ceilings
    // the generator enforces (ADC.MakerQR validate()), so a crafted code can
    // never push the calculator into recommending from an absurd potency.
    // Keep in sync with STRAIN_MAX / EDIBLE_MAX / PIECES_MAX in adc-maker-qr.js.
    const SCAN_STRAIN_MAX = 50000;   // mcg per gram
    const SCAN_EDIBLE_MAX = 500000;  // mcg per piece
    const SCAN_PIECES_MAX = 500;

    function parseCompactData(d) {
        const out = {};
        for (const part of d.split('~')) {
            const sep = part.indexOf('_');
            if (sep < 0) continue;
            const k = part.slice(0, sep);
            if (!Object.prototype.hasOwnProperty.call(COMPACT_TO_KEY, k)) continue;
            const key = COMPACT_TO_KEY[k];
            if (key in out) return null;
            // URLSearchParams already decoded the whole payload once.
            out[key] = part.slice(sep + 1);
        }
        if (out.type === 's') out.type = 'strain';
        else if (out.type === 'e') out.type = 'edible';
        else return null;
        return out;
    }

    // Validate the complete token before converting. Prefix parsing and
    // clamping can both create an apparently valid but different product.
    function scanQuantity(value, max) {
        if (!/^[0-9]+(?:\.0+)?$/.test(value)) return null;
        const amount = Number(value);
        return amount <= max ? amount : null;
    }

    function scanCompounds(p, max) {
        const compounds = {};
        for (const key of COMPOUNDS) {
            const amount = scanQuantity(p[key] ?? '0', max);
            if (amount === null) return null;
            compounds[key] = amount;
        }
        return compounds.psilocybin || compounds.psilocin ? compounds : null;
    }

    function compactToStrain(p) {
        const compounds = scanCompounds(p, SCAN_STRAIN_MAX);
        if (!compounds) return null;
        return {
            name: p.name || 'Scanned Strain', ...compounds,
            brand: p.brand || '', batchNumber: p.batch || '', lab: p.lab || ''
        };
    }

    function compactToEdible(p) {
        const compounds = scanCompounds(p, SCAN_EDIBLE_MAX);
        const pieces = scanQuantity(p.pieces, SCAN_PIECES_MAX);
        if (!p.name || !pieces || !compounds) return null;
        return {
            name: p.name, ...compounds, piecesPerPackage: pieces,
            brand: p.brand || '', batchNumber: p.batch || '', lab: p.lab || ''
        };
    }

    function parseLegacyData(dataString) {
        const fields = {};
        for (const pair of dataString.split(',')) {
            const at = pair.indexOf(':');
            if (at < 0) continue;
            const key = pair.slice(0, at).trim().toLowerCase();
            if (key !== 'name' && !COMPOUNDS.includes(key)) continue;
            if (key in fields) return null;
            fields[key] = pair.slice(at + 1).trim();
        }
        return compactToStrain(fields);
    }

    function parseEdibleLegacyParams(params) {
        const name = (params.get('pname') || params.get('name') || '').trim();
        const total = params.get('total_mg');
        const pieces = scanQuantity(params.get('pieces') ?? params.get('pieces_per_package'), SCAN_PIECES_MAX);
        if (params.has('pieces_per_package') && scanQuantity(params.get('pieces_per_package'), SCAN_PIECES_MAX) !== pieces) return null;
        if (!name || !pieces || !/^[0-9]+(?:\.[0-9]{1,3}0*)?$/.test(total)) return null;
        const psilocybin = Math.round(Math.round(Number(total) * 1000) / pieces);
        if (!psilocybin || psilocybin > SCAN_EDIBLE_MAX) return null;
        return {
            name, brand: (params.get('brand') || '').trim(),
            ...createEmptyCompounds(), psilocybin, piecesPerPackage: pieces,
            batchNumber: (params.get('batch') || '').trim()
        };
    }

    // Remove only the consumed scan fields. Plain WordPress permalinks need
    // page_id to reopen the calculator when the user refreshes.
    function clearScanFromUrl(keys, hash) {
        const url = new URL(window.location.href);
        keys.forEach(key => url.searchParams.delete(key));
        url.hash = hash;
        window.history.replaceState(window.history.state, document.title, url.href);
    }

    function addScannedStrain(strainData, scanKeys) {
        const id = 'scan-' + Date.now();
        strainData.scannedAt = Date.now();
        state.scannedStrains[id] = strainData;
        saveToStorage(STORAGE_KEYS.scannedStrains, state.scannedStrains);
        state.strainId = id;
        populateStrainSelect();
        state.activeTab = 'mushrooms';
        clearScanFromUrl(scanKeys, '#mushrooms');
    }

    function addScannedEdible(edibleData, scanKeys) {
        const id = 'scan-' + Date.now();
        edibleData.scannedAt = Date.now();
        state.scannedEdibles[id] = edibleData;
        saveToStorage(STORAGE_KEYS.scannedEdibles, state.scannedEdibles);
        state.edibleId = id;
        state.activeTab = 'edibles';
        populateEdibleSelect();
        clearScanFromUrl(scanKeys, '#edibles');
    }

    // ============================================================================
    // SUBMISSION TO CHURCH (moved inside IIFE in v2.12.50)
    // ============================================================================

    function showSubmitModal(type, data) {
        // The maker submits this same field. Keep batches distinct during review.
        const batch = document.getElementById('adc-modal-' + type + '-batch')?.value.trim();
        if (batch) data = { ...data, batch_number: batch };
        let modal = document.getElementById('adc-submit-modal');
        if (!modal) {
            modal = document.createElement('div');
            modal.id = 'adc-submit-modal';
            modal.className = 'adc-modal-overlay';
            modal.innerHTML = `
                <div class="adc-modal adc-submit-modal" role="dialog" aria-modal="true" aria-labelledby="adc-submit-title">
                    <div class="adc-modal-header">
                        <h3 id="adc-submit-title">Submit to Church of Ambrosia</h3>
                        <button type="button" class="adc-modal-close" aria-label="Close submission" data-action="close-submit-modal">X</button>
                    </div>
                    <div class="adc-modal-body">
                        <p class="adc-submit-intro">Help grow our database! Submit your strain or edible data for review. Once approved, it will be available to everyone.</p>
                        <div class="adc-modal-field" style="position:absolute;left:-9999px;opacity:0;height:0;overflow:hidden;" aria-hidden="true">
                            <label for="adc-submit-website">Website</label>
                            <input type="text" id="adc-submit-website" name="website" tabindex="-1" autocomplete="off">
                        </div>
                        <div class="adc-modal-field">
                            <label for="adc-submit-name">Your Name *</label>
                            <input type="text" id="adc-submit-name" placeholder="e.g., John Doe">
                        </div>
                        <div class="adc-modal-field">
                            <label for="adc-submit-email">Your Email *</label>
                            <input type="email" id="adc-submit-email" placeholder="e.g., john@example.com">
                            <p class="adc-field-hint">We'll notify you when your submission is reviewed.</p>
                        </div>
                        <div class="adc-modal-field">
                            <label for="adc-submit-notes">Additional Notes</label>
                            <textarea id="adc-submit-notes" rows="3" placeholder="Testing lab, batch number, or any other relevant info..."></textarea>
                        </div>
                        <div class="adc-submit-preview">
                            <h4>Submission Preview</h4>
                            <div id="adc-submit-preview-content"></div>
                        </div>
                    </div>
                    <div class="adc-modal-footer">
                        <button type="button" class="adc-btn adc-btn-secondary" data-action="close-submit-modal">Cancel</button>
                        <button type="button" class="adc-btn adc-btn-primary" id="adc-submit-btn" data-action="do-submit">Submit for Review</button>
                    </div>
                </div>
            `;
            (document.getElementById('adc-calculator') || document.body).appendChild(modal);
        }
        modal.dataset.type = type;
        modal.dataset.submitData = JSON.stringify(data);
        const previewEl = document.getElementById('adc-submit-preview-content');
        let previewHtml = `<strong>${escapeHtml(data.name)}</strong><br>`;
        if (type === 'strain') {
            previewHtml += `Psilocybin: ${data.psilocybin || 0} mcg/g<br>`;
            previewHtml += `Psilocin: ${data.psilocin || 0} mcg/g`;
        } else {
            previewHtml += `Psilocybin: ${data.psilocybin || 0} mcg/piece<br>`;
            previewHtml += `Psilocin: ${data.psilocin || 0} mcg/piece<br>`;
            previewHtml += `Pieces per Package: ${data.piecesPerPackage}`;
        }
        previewEl.innerHTML = previewHtml;
        modal.classList.add('show');
        submitModalCleanup = trapFocus(modal);
    }

    function closeSubmitModal() {
        const modal = document.getElementById('adc-submit-modal');
        if (modal) {
            modal.classList.remove('show');
            delete modal.dataset.submitData;
            modal.querySelector('#adc-submit-preview-content').textContent = '';
        }
        submitModalCleanup?.();
        submitModalCleanup = null;
    }

    async function doSubmit() {
        const modal = document.getElementById('adc-submit-modal');
        if (!modal?.classList.contains('show') || !modal.dataset.submitData) return;
        // Honeypot check: bots fill in the hidden website field
        const honeypot = document.getElementById('adc-submit-website');
        if (honeypot && honeypot.value) { closeSubmitModal(); return; }
        
        const name = document.getElementById('adc-submit-name').value.trim();
        const email = document.getElementById('adc-submit-email').value.trim();
        const notes = document.getElementById('adc-submit-notes').value.trim();
        if (!name || !email) { adcError('Please enter your name and email.'); return; }
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { adcError('Please enter a valid email address.'); return; }
        const type = modal.dataset.type;
        const data = JSON.parse(modal.dataset.submitData);
        const submitBtn = document.getElementById('adc-submit-btn');
        const originalText = submitBtn.textContent;
        submitBtn.disabled = true;
        submitBtn.textContent = 'Submitting...';
        try {
            const response = await fetch(adcData.restUrl + 'submit', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ type, data, name, email, notes })
            });
            const result = await response.json();
            if (response.ok && result.success) {
                closeSubmitModal();
                adcSuccess('Thank you! Your submission has been received and will be reviewed by our team.');
                document.getElementById('adc-submit-name').value = '';
                document.getElementById('adc-submit-email').value = '';
                document.getElementById('adc-submit-notes').value = '';
            } else {
                adcError(result.message || 'Submission failed. Please try again.');
            }
        } catch (error) {
            console.error('Submission error:', error);
            adcError('Network error. Please check your connection and try again.');
        } finally {
            submitBtn.disabled = false;
            submitBtn.textContent = originalText;
        }
    }

    function submitStrain() {
        const data = readEditorProduct('strain');
        if (data) showSubmitModal('strain', data);
    }

    function submitEdible() {
        const data = readEditorProduct('edible');
        if (data) showSubmitModal('edible', data);
    }

    function resetTolerance() {
        const select = document.getElementById('adc-tolerance');
        if (select) { select.value = '28'; select.dispatchEvent(new Event('change')); }
    }

    function resetSensitivity() {
        const slider = document.getElementById('adc-sensitivity-slider');
        const input = document.getElementById('adc-sensitivity-input');
        if (slider) { slider.value = 100; slider.dispatchEvent(new Event('input')); }
        if (input) { input.value = 100; }
    }

    function resetAdjustments() {
        resetTolerance();
        resetSensitivity();
    }

    // All action handlers are now dispatched via data-action delegation (no global exports needed)
/**
 * Collapsible Sections — Part of calculator.js
 * Built by: bash public/js/build-js.sh
 * DO NOT edit calculator.js or calculator.min.js directly.
 * Edit the module files in public/js/modules/ then rebuild.
 */

    // ============================================================================
    // COLLAPSIBLE SECTIONS
    // ============================================================================

    const COLLAPSE_STORAGE_KEY = 'adc_section_collapse_state';

    function getCollapseHeaderRow(section) {
        // Select-only mode: no dedicated header row — inject button into section directly
        if (section.dataset.collapseMode === 'select-only') {
            return section;
        }
        return section.querySelector('.adc-label-row')
            || section.querySelector('.adc-results-header')
            || section.querySelector('.adc-converter-header')
            || section.querySelector('h3');
    }

    function getCollapseHeaderLabel(section) {
        const el = section.querySelector('label, h2, h3');
        return el ? el.textContent.trim() : 'section';
    }

    function getToleranceLabel(days) {
        var labels = {
            28: '28+ days (No tolerance)',
            21: '21 days (3 weeks)',
            14: '14 days (2 weeks)',
            7:  '7 days (1 week)',
            1:  '1 day (yesterday)'
        };
        return labels[days] || days + ' days';
    }

    function getCollapseSummary(section) {
        const name = section.dataset.section;
        if (name === 'adjustments') {
            // Read from state directly to avoid DOM/state mismatch (BUG-005 fix)
            const days = state.daysSinceLastDose != null ? state.daysSinceLastDose : 28;
            const tolText = getToleranceLabel(days);
            const sensValue = state.sensitivity != null ? state.sensitivity : 100;
            let sensLabel = '';
            if (sensValue === 100) {
                sensLabel = '100% (Normal)';
            } else if (sensValue < 100) {
                sensLabel = sensValue + '% (Need LESS than others)';
            } else {
                sensLabel = sensValue + '% (Need MORE than others)';
            }
            // Two-line display with divider between them
            // sensLabel wraps as a unit after the label (never mid-phrase)
            return tolText && sensLabel ? '<span class="adc-adj-line"><strong>Days Since Last Dose:</strong> <span style="white-space:nowrap">' + tolText + '</span></span><hr class="adc-adj-divider"><span class="adc-adj-line"><strong>Personal Sensitivity:</strong> <span style="white-space:nowrap">' + sensLabel + '</span></span>' : '';
        }
        if (name === 'tolerance') {
            const days = state.daysSinceLastDose != null ? state.daysSinceLastDose : 28;
            return getToleranceLabel(days);
        }
        if (name === 'sensitivity') {
            const val = state.sensitivity != null ? state.sensitivity : 100;
            return val + '%';
        }
        if (name === 'mushroom-results') {
            const sel = document.getElementById('adc-strain-select');
            return sel && sel.value ? sel.options[sel.selectedIndex]?.textContent || '' : '';
        }
        if (name === 'edible-results') {
            const sel = document.getElementById('adc-edible-select');
            return sel && sel.value ? sel.options[sel.selectedIndex]?.textContent || '' : '';
        }
        return '';
    }

    function getSavedCollapseState() {
        return loadFromStorage(COLLAPSE_STORAGE_KEY);
    }

    function saveCollapseState() {
        const consent = document.getElementById('adc-storage-consent');
        if (!consent || !consent.checked) return;
        const sections = document.querySelectorAll('[data-collapsible]');
        const obj = {};
        sections.forEach(s => {
            obj[s.dataset.section] = s.classList.contains('adc-collapsed');
        });
        saveToStorage(COLLAPSE_STORAGE_KEY, obj);
    }

    function collapseSection(section, btn, animate) {
        section.classList.add('adc-collapsed');
        btn.innerHTML = '&#9652;'; // ▴
        btn.setAttribute('aria-expanded', 'false');
        btn.setAttribute('aria-label', 'Expand ' + getCollapseHeaderLabel(section));

        // Hide collapsed children from assistive tech (BUG-006 fix)
        setCollapsedAria(section, true);

        // No summary for select-only mode — there's no header row to append to
        if (section.dataset.collapseMode !== 'select-only') {
            const headerRow = getCollapseHeaderRow(section);
            if (headerRow) {
                removeSummary(headerRow);
                const summary = getCollapseSummary(section);
                if (summary) {
                    const span = document.createElement('span');
                    span.className = 'adc-collapse-summary';
                    span.innerHTML = summary;
                    // Adjustments: insert summary after the header row (block below title)
                    if (section.dataset.section === 'adjustments') {
                        headerRow.insertAdjacentElement('afterend', span);
                    } else {
                        headerRow.appendChild(span);
                    }
                }
            }
        }
    }

    function expandSection(section, btn) {
        section.classList.remove('adc-collapsed');
        btn.innerHTML = '&#9662;'; // ▾
        btn.setAttribute('aria-expanded', 'true');
        btn.setAttribute('aria-label', 'Collapse ' + getCollapseHeaderLabel(section));

        // Restore assistive tech visibility (BUG-006 fix)
        setCollapsedAria(section, false);

        if (section.dataset.collapseMode !== 'select-only') {
            const headerRow = getCollapseHeaderRow(section);
            if (headerRow) removeSummary(headerRow);
        }
    }

    /**
     * Set aria-hidden on children that are visually hidden when collapsed.
     * Prevents button titles/text from leaking into the accessibility tree.
     */
    function setCollapsedAria(section, hidden) {
        const headerRow = getCollapseHeaderRow(section);
        Array.from(section.children).forEach(child => {
            // Skip the header row, collapse button, and collapse summary
            if (child === headerRow) return;
            if (section.dataset.collapseMode === 'select-only' && child.matches('label, .adc-select')) return;
            if (child.classList && (child.classList.contains('adc-collapse-btn') || child.classList.contains('adc-collapse-summary'))) return;
            if (hidden) {
                child.setAttribute('aria-hidden', 'true');
            } else {
                child.removeAttribute('aria-hidden');
            }
        });
    }

    function removeSummary(headerRow) {
        // Remove from inside the header row
        const existing = headerRow.querySelector('.adc-collapse-summary');
        if (existing) existing.remove();
        // Also remove if placed after the header row (adjustments section)
        const sibling = headerRow.nextElementSibling;
        if (sibling && sibling.classList.contains('adc-collapse-summary')) sibling.remove();
    }

    function toggleSection(section, btn) {
        if (section.classList.contains('adc-collapsed')) {
            expandSection(section, btn);
        } else {
            collapseSection(section, btn, true);
        }
        saveCollapseState();
        if (section.dataset.section === 'adjustments') {
            updateTabStops();
        }
    }

    /**
     * Refresh the collapsed summary for the adjustments section.
     * Called when tolerance or sensitivity changes so the summary stays current
     * even when the panel is collapsed (BUG-005 fix).
     */
    function refreshAdjustmentsSummary() {
        const section = document.querySelector('[data-section="adjustments"]');
        if (!section || !section.classList.contains('adc-collapsed')) return;
        const btn = section.querySelector('.adc-collapse-btn');
        if (!btn) return;
        const headerRow = getCollapseHeaderRow(section);
        if (!headerRow) return;
        removeSummary(headerRow);
        const summary = getCollapseSummary(section);
        if (summary) {
            const span = document.createElement('span');
            span.className = 'adc-collapse-summary';
            span.innerHTML = summary;
            headerRow.insertAdjacentElement('afterend', span);
        }
    }

    function updateTabStops() {
        // Use tabIndex=0 (natural DOM order) for reachable inputs,
        // tabIndex=-1 for inputs hidden inside collapsed sections.
        // WCAG 2.4.3: positive tabindex values are prohibited.
        const adjustmentsSection = document.querySelector('[data-section="adjustments"]');
        if (!adjustmentsSection) return;
        const isCollapsed = adjustmentsSection.classList.contains('adc-collapsed');
        
        const weightInput = document.getElementById('adc-weight');
        const strainSelect = document.getElementById('adc-strain-select');
        const converterInput = document.getElementById('adc-mcg-input');
        const gramsInput = document.getElementById('adc-grams-input');
        const toleranceInput = document.getElementById('adc-tolerance');
        const sensitivityInput = document.getElementById('adc-sensitivity-input');
        
        if (weightInput) weightInput.tabIndex = 0;
        
        if (isCollapsed) {
            if (toleranceInput) toleranceInput.tabIndex = -1;
            if (sensitivityInput) sensitivityInput.tabIndex = -1;
            if (strainSelect) strainSelect.tabIndex = 0;
            if (converterInput) converterInput.tabIndex = 0;
            if (gramsInput) gramsInput.tabIndex = 0;
        } else {
            if (toleranceInput) toleranceInput.tabIndex = 0;
            if (sensitivityInput) sensitivityInput.tabIndex = 0;
            if (strainSelect) strainSelect.tabIndex = 0;
            if (converterInput) converterInput.tabIndex = 0;
            if (gramsInput) gramsInput.tabIndex = 0;
        }
    }

    function initCollapsible() {
        const sections = document.querySelectorAll('[data-collapsible]');
        sections.forEach(section => {
            // Skip if already initialized
            if (section.querySelector('.adc-collapse-btn')) return;

            const sectionName = section.dataset.section;
            const headerRow = getCollapseHeaderRow(section);
            if (!headerRow) return;

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'adc-collapse-btn';
            btn.setAttribute('aria-expanded', 'true');
            btn.setAttribute('aria-label', 'Collapse ' + getCollapseHeaderLabel(section));
            btn.innerHTML = '&#9662;'; // ▾

            // For h3 header (safety) or select-only mode, append to section itself
            if (headerRow.tagName === 'H3' || section.dataset.collapseMode === 'select-only') {
                section.appendChild(btn);
            } else {
                headerRow.appendChild(btn);
            }

            // Restore saved state (adjustments default to collapsed).
            // The HTML ships with adc-collapsed on adjustments to prevent FOUC,
            // so we must explicitly expand when saved state says expanded.
            const saved = getSavedCollapseState();
            if (saved[sectionName] === true || (saved[sectionName] !== false && sectionName === 'adjustments')) {
                collapseSection(section, btn, false);
            } else if (saved[sectionName] === false && section.classList.contains('adc-collapsed')) {
                expandSection(section, btn);
            }

            btn.addEventListener('click', () => toggleSection(section, btn));

            // Tap anywhere on a collapsed section to expand it;
            // tap the top 70px of an expanded section to collapse it.
            section.addEventListener('click', (e) => {
                const isCollapsed = section.classList.contains('adc-collapsed');
                // Don't intercept clicks on interactive elements
                if (e.target.closest('button, a, select, input, label, .adc-collapse-btn')) return;

                if (isCollapsed) {
                    expandSection(section, btn);
                } else {
                    // Only collapse when click is within the top 70px of the section
                    const rect = section.getBoundingClientRect();
                    if (e.clientY - rect.top > 70) return;
                    collapseSection(section, btn, true);
                }

                saveCollapseState();
                if (section.dataset.section === 'adjustments') {
                    updateTabStops();
                }
            });
        });
        
        updateTabStops();
    }
/**
 * Event Handlers — Part of calculator.js
 * Built by: bash public/js/build-js.sh
 * DO NOT edit calculator.js or calculator.min.js directly.
 * Edit the module files in public/js/modules/ then rebuild.
 */

    // ============================================================================
    // EVENT HANDLERS
    // ============================================================================
    
    function handleTabChange(tab) {
        if (tab === 'edibles' ? !elements.contentEdibles : !elements.contentMushrooms) return;
        if (elements.calculator) elements.calculator.classList.toggle('adc-tab-edibles', tab === 'edibles');
        state.activeTab = tab;
        const newHash = tab === 'edibles' ? '#edibles' : '#mushrooms';
        if (window.location.hash !== newHash) history.replaceState(null, '', newHash);
        savePreferences();
        elements.tabMushrooms?.classList.toggle('active', tab === 'mushrooms');
        elements.tabEdibles?.classList.toggle('active', tab === 'edibles');
        // F-001: Update ARIA states for accessibility
        elements.tabMushrooms?.setAttribute('aria-selected', tab === 'mushrooms' ? 'true' : 'false');
        elements.tabEdibles?.setAttribute('aria-selected', tab === 'edibles' ? 'true' : 'false');
        elements.tabMushrooms?.setAttribute('tabindex', tab === 'mushrooms' ? '0' : '-1');
        elements.tabEdibles?.setAttribute('tabindex', tab === 'edibles' ? '0' : '-1');
        if (elements.converterSection) elements.converterSection.style.display = tab === 'mushrooms' ? '' : 'none';
        updateAll();
        initCollapsible();
    }

    // A partial edit can itself be a valid number (e.g. 99 on the way to
    // 999). Preview it without changing what a preference save would store.
    const previewWeight = debounce(input => {
        if (!weightEdited || document.activeElement !== input) return;
        const limits = WEIGHT_LIMITS[state.displayUnit];
        const value = input.valueAsNumber;
        const valid = value >= limits.min && value <= limits.max;
        const lbs = valid ? (state.displayUnit === 'lbs' ? value : kgToLbs(value)) : state.weightLbs;
        if (state.activeTab === 'mushrooms') updateMushroomResults(lbs);
        else updateEdibleResults(lbs);
        announceUpdate(lbs);
    }, 150);

    let weightEdited = false;

    function handleWeightChange(e) {
        weightEdited = true;
        const value = e.target.valueAsNumber;
        const limits = WEIGHT_LIMITS[state.displayUnit];
        clearInputError(e.target);
        if (value < 0) {
            showInputError(e.target, 'Weight cannot be negative');
            e.target.value = '';
        } else if (value < limits.min) {
            showInputWarning(e.target, `Minimum: ${limits.min} ${state.displayUnit}`);
        } else if (value > limits.max) {
            showInputWarning(e.target, `Maximum: ${limits.max} ${state.displayUnit}`);
        }
        previewWeight(e.target);
    }

    function handleWeightBlur(e) {
        // Simply tabbing through a rounded conversion must keep its precision.
        if (!weightEdited) return;
        weightEdited = false;
        const value = e.target.valueAsNumber;
        const limits = WEIGHT_LIMITS[state.displayUnit];
        clearInputError(e.target);
        if (!Number.isFinite(value)) {
            updateAll();
            return;
        }
        const adjusted = clamp(value, limits.min, limits.max);
        state.weightLbs = state.displayUnit === 'lbs' ? adjusted : kgToLbs(adjusted);
        if (adjusted !== value) {
            const bound = value < limits.min ? 'minimum' : 'maximum';
            showInputError(e.target, `Adjusted to ${bound}: ${adjusted} ${state.displayUnit}`);
            setTimeout(() => clearInputError(e.target), 3000);
        }
        savePreferences();
        updateAll();
    }
    
    /**
     * Show error message on an input field
     */
    function showInputError(input, message) {
        input.classList.add('adc-input-error');
        input.classList.remove('adc-input-warning');
        let errorEl = input.parentElement.querySelector('.adc-input-error-msg');
        if (!errorEl) {
            errorEl = document.createElement('div');
            errorEl.className = 'adc-input-error-msg';
            input.parentElement.appendChild(errorEl);
        }
        errorEl.textContent = message;
        errorEl.style.display = 'block';
    }
    
    /**
     * Show warning message on an input field
     */
    function showInputWarning(input, message) {
        input.classList.add('adc-input-warning');
        input.classList.remove('adc-input-error');
        let errorEl = input.parentElement.querySelector('.adc-input-error-msg');
        if (!errorEl) {
            errorEl = document.createElement('div');
            errorEl.className = 'adc-input-error-msg adc-input-warning-msg';
            input.parentElement.appendChild(errorEl);
        }
        errorEl.textContent = message;
        errorEl.className = 'adc-input-error-msg adc-input-warning-msg';
        errorEl.style.display = 'block';
    }
    
    /**
     * Clear error/warning state from an input field
     */
    function clearInputError(input) {
        input.classList.remove('adc-input-error', 'adc-input-warning');
        const errorEl = input.parentElement.querySelector('.adc-input-error-msg');
        if (errorEl) errorEl.style.display = 'none';
    }

    function handleUnitToggle(e) {
        const unit = e.target.dataset.unit;
        if (unit === state.displayUnit) return;
        state.displayUnit = unit;
        elements.unitToggle.forEach(b => {
            const isActive = b.dataset.unit === unit;
            b.classList.toggle('active', isActive);
            b.setAttribute('aria-pressed', isActive ? 'true' : 'false'); // F-008: Update aria-pressed
        });
        updateWeightDisplay();
        savePreferences();
    }

    function handleToleranceChange(e) {
        state.daysSinceLastDose = parseInt(e.target.value);
        updateToleranceDisplay();
        updateAll();
        refreshAdjustmentsSummary();
        savePreferences();
    }

    function handleSensitivityChange(e) {
        const value = e.target.valueAsNumber;
        const next = Number.isFinite(value) ? clamp(Math.trunc(value), 10, 300) : state.sensitivity;
        e.target.value = next;
        if (next === state.sensitivity) return;
        state.sensitivity = next;
        updateAll();
        refreshAdjustmentsSummary();
        savePreferences();
    }

    function saveProductChoice(key) {
        if (state.suspendedSelections?.[key] !== undefined) {
            // A blank Custom draft or an invalid local record is not a recovery.
            const product = key === 'strainId' ? getCurrentStrain() : getCurrentEdible();
            if (!product) return;
            delete state.suspendedSelections[key];
            const notice = document.getElementById('adc-missing-product');
            if (notice) {
                notice.remove();
                // Don't replay a conflicting scan or share on the next reload.
                const keys = ['error', 'code', 'd', 'data', 'strain', 'share'];
                const params = new URLSearchParams(window.location.search);
                for (const alias of ['type', 't']) {
                    if (params.get(alias) === 'edible') keys.push(alias);
                }
                clearScanFromUrl(keys, window.location.hash);
            }
        }
        savePreferences();
    }

    function handleStrainChange(e) {
        state.strainId = e.target.value;
        if (elements.customStrainWrapper) elements.customStrainWrapper.style.display = state.strainId === 'custom' ? '' : 'none';
        // Auto-expand the strain section when Custom is selected
        if (state.strainId === 'custom') {
            const section = document.querySelector('[data-section="strain"]');
            if (section && section.classList.contains('adc-collapsed')) {
                const btn = section.querySelector('.adc-collapse-btn');
                if (btn) expandSection(section, btn);
            }
        }
        updateStrainControls();
        updateStrainPotency();
        updateMushroomResults();
        updateConverter();
        announceUpdate();
        saveProductChoice('strainId');
    }

    function handleEdibleChange(e) {
        state.edibleId = e.target.value;
        if (elements.customEdibleWrapper) elements.customEdibleWrapper.style.display = state.edibleId === 'custom' ? '' : 'none';
        // Auto-expand the edible section when Custom is selected
        if (state.edibleId === 'custom') {
            const section = document.querySelector('[data-section="edible-product"]');
            if (section && section.classList.contains('adc-collapsed')) {
                const btn = section.querySelector('.adc-collapse-btn');
                if (btn) expandSection(section, btn);
            }
        }
        updateEdibleControls();
        updateEdibleInfo();
        updateEdibleResults();
        announceUpdate();
        saveProductChoice('edibleId');
    }

    function readCustomNumber(input) {
        // Browsers also expose an unfinished number (e.g. "-") as an empty
        // string. Only a genuinely blank optional compound means zero.
        return input.value === '' && !input.validity.badInput ? 0 : input.valueAsNumber;
    }

    function bindCustomInputs(wrapper, draft, storageKey) {
        wrapper?.addEventListener('input', event => {
            const input = event.target;
            const field = input.dataset.field || input.dataset.compound;
            if (!field) return;
            // Retain the draft without substituting a different potency. The
            // selection validator gates every use, including after reload.
            draft[field] = readCustomNumber(input);
            saveToStorage(storageKey, draft);
            const key = wrapper === elements.customStrainWrapper ? 'strainId' : 'edibleId';
            if (state.suspendedSelections?.[key] !== undefined) saveProductChoice(key);
            updateAll();
        });
    }

    function handleConverterMcg() {
        if (!elements.mcgInput || !elements.gramsInput) return;
        const strain = getCurrentStrain();
        if (!strain) return;
        state.converterSource = 'mcg';
        const value = elements.mcgInput.value;
        const grams = calculateMushroomDose(Number(value), strain);
        elements.gramsInput.value = value === '' || Number(value) < 0 ? '' : displayGrams(grams);
        updateConverterBreakdown(grams);
    }

    function handleConverterGrams() {
        if (!elements.mcgInput || !elements.gramsInput) return;
        const strain = getCurrentStrain();
        if (!strain) return;
        state.converterSource = 'grams';
        const value = elements.gramsInput.value;
        elements.mcgInput.value = converterMicrograms(value, strain);
        updateConverterBreakdown(Number(value));
    }

    function updateConverterBreakdown(grams) {
        if (!elements.converterBreakdown) return;
        const strain = getCurrentStrain();
        if (!strain || grams <= 0) { elements.converterBreakdown.innerHTML = ''; return; }
        const compounds = getCompoundBreakdown(strain, grams, grams);
        elements.converterBreakdown.innerHTML = compounds.map(c => `<div class="adc-converter-compound">${c.name}: ${formatNumber(c.min)} mcg</div>`).join('');
    }

    // ============================================================================
    // EVENT BINDING
    // ============================================================================
    
    function bindEvents() {
        // ---- Data-action delegation (replaces all inline onclick handlers) ----
        document.addEventListener('click', function(e) {
            const el = e.target.closest('[data-action]');
            if (!el) return;
            const actionMap = {
                'open-strain-modal': () => openStrainModal(),
                'close-strain-modal': closeStrainModal,
                'save-strain': saveStrain,
                'edit-strain': () => openStrainModal(state.strainId),
                'delete-strain': deleteStrain,
                'open-edible-modal': () => openEdibleModal(),
                'close-edible-modal': closeEdibleModal,
                'save-edible': saveEdible,
                'edit-edible': () => openEdibleModal(state.edibleId),
                'delete-edible': deleteEdible,
                'reset-data': resetAllData,
                'reset-tolerance': resetTolerance,
                'reset-sensitivity': resetSensitivity,
                'reset-adjustments': resetAdjustments,
                'submit-strain': submitStrain,
                'submit-edible': submitEdible,
                'close-submit-modal': closeSubmitModal,
                'do-submit': doSubmit,
            };
            const handler = actionMap[el.dataset.action];
            if (handler) handler();
        });

        elements.tabMushrooms?.addEventListener('click', () => handleTabChange('mushrooms'));
        elements.tabEdibles?.addEventListener('click', () => handleTabChange('edibles'));
        // F-001: Keyboard navigation for tabs (WAI-ARIA pattern)
        const handleTabKeydown = (e) => {
            if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
                e.preventDefault();
                const nextTab = state.activeTab === 'mushrooms' ? 'edibles' : 'mushrooms';
                handleTabChange(nextTab);
                (nextTab === 'mushrooms' ? elements.tabMushrooms : elements.tabEdibles)?.focus();
            }
        };
        elements.tabMushrooms?.addEventListener('keydown', handleTabKeydown);
        elements.tabEdibles?.addEventListener('keydown', handleTabKeydown);
        elements.weightInput?.addEventListener('input', handleWeightChange);
        elements.weightInput?.addEventListener('blur', handleWeightBlur);
        elements.unitToggle?.forEach(btn => btn.addEventListener('click', handleUnitToggle));
        elements.toleranceSelect?.addEventListener('change', handleToleranceChange);
        // Sliders emit complete values. Leave the number field alone until
        // commit so the first digit of 125 isn't rewritten as 10.
        elements.sensitivitySlider?.addEventListener('input', handleSensitivityChange);
        elements.sensitivityInput?.addEventListener('change', handleSensitivityChange);
        elements.sensitivityInput?.addEventListener('blur', handleSensitivityChange);
        elements.updateStrainTrigger = initProductPicker(elements.strainSelect, 'strain',
            'Choose a strain', 'name', 'Strains', () => !state._strainsLoaded && !state.strains.length);
        elements.updateEdibleTrigger = initProductPicker(elements.edibleSelect, 'edible',
            'Choose an edible', 'name or brand', 'Edibles', () => !state._ediblesLoaded && !state.edibles.length);
        elements.strainSelect?.addEventListener('change', handleStrainChange);
        elements.edibleSelect?.addEventListener('change', handleEdibleChange);
        elements.mcgInput?.addEventListener('input', handleConverterMcg);
        elements.gramsInput?.addEventListener('input', handleConverterGrams);
        elements.storageConsent?.addEventListener('change', function() {
            if (this.checked && !canUseStorageVersion()) {
                state.storageConsent = this.checked = false;
                return;
            }
            state.storageConsent = this.checked;
            if (this.checked) {
                // User wants to remember settings - remove DONTKEEP and save ALL current data
                safeStorageRemove(STORAGE_KEYS.dontkeep);
                saveAllData();
            } else {
                // User doesn't want storage - wipe all data and set DONTKEEP
                Object.values(STORAGE_KEYS).forEach(key => {
                    if (key !== STORAGE_KEYS.dontkeep) safeStorageRemove(key);
                });
                safeStorageSet(STORAGE_KEYS.dontkeep, 'true');
            }
        });
        bindCustomInputs(elements.customStrainWrapper, state.customStrain, STORAGE_KEYS.customStrain);
        bindCustomInputs(elements.customEdibleWrapper, state.customEdible, STORAGE_KEYS.customEdible);
        document.addEventListener('click', function(e) {
            if (e.target.classList.contains('adc-details-toggle')) {
                const levelId = e.target.dataset.level;
                const breakdown = document.getElementById('adc-breakdown-' + levelId);
                if (breakdown) { breakdown.classList.toggle('visible'); const isExpanded = breakdown.classList.contains('visible'); e.target.textContent = isExpanded ? '▲ Hide' : '▼ Details'; e.target.classList.toggle('expanded', isExpanded); }
            }
            const shareBtn = e.target.closest('.adc-share-btn');
            if (shareBtn) {
                e.preventDefault();
                e.stopPropagation();
                const shareDataRaw = shareBtn.dataset.share;
                if (!shareDataRaw) { 
                    adcError('Share data not found'); 
                    return; 
                }
                try {
                    // Decode: atob then decodeURIComponent (matches btoa(encodeURIComponent(...)))
                    const decoded = decodeURIComponent(atob(shareDataRaw));
                    const data = JSON.parse(decoded);
                    handleShareAction(data, shareDataRaw);
                } catch (err) {
                    adcError('Share data is invalid. Please refresh the page.');
                }
            }
        });
        document.addEventListener('focusin', function(e) { if (e.target.matches('input[type="number"]') && e.target.value === '0') e.target.value = ''; });
    }

    // ============================================================================
    // GLOBAL API (for inline onclick handlers)
    // ============================================================================
    
    // Legacy global API removed in v2.12.50 — all actions now use data-action delegation

    // ============================================================================
    // PER-LEVEL COLLAPSE EVENT DELEGATION
    // ============================================================================

    function initLevelCollapse() {
        ['mushroom', 'edible'].forEach(type => {
            const containerId = type === 'mushroom' ? 'adc-mushroom-results' : 'adc-edible-results';
            const container = document.getElementById(containerId);
            if (!container) return;

            container.addEventListener('click', (e) => {
                // Always handle the dedicated toggle button (expand or collapse)
                const btn = e.target.closest('.adc-level-collapse-btn');
                if (btn) {
                    e.stopPropagation();
                    const card = btn.closest('.adc-result-card');
                    const levelId = card?.dataset.levelId;
                    if (!levelId) return;
                    if (collapsedLevels[type].has(levelId)) {
                        collapsedLevels[type].delete(levelId);
                    } else {
                        collapsedLevels[type].add(levelId);
                    }
                    saveLevelCollapseState();
                    reapplyLevelCollapseState(type);
                    return;
                }

                // Click anywhere on a collapsed card to expand it;
                // click the top 70px of an expanded card to collapse it.
                const card = e.target.closest('.adc-result-card');
                if (!card) return;
                if (e.target.closest('button, a, input, select, textarea')) return;

                const levelId = card.dataset.levelId;
                if (!levelId) return;

                if (card.classList.contains('adc-level-collapsed')) {
                    collapsedLevels[type].delete(levelId);
                } else {
                    const rect = card.getBoundingClientRect();
                    if (e.clientY - rect.top > 70) return;
                    collapsedLevels[type].add(levelId);
                }

                saveLevelCollapseState();
                reapplyLevelCollapseState(type);
            });
        });
    }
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
/**
 * IIFE Close — Part of calculator.js
 * Built by: bash public/js/build-js.sh
 * DO NOT edit calculator.js or calculator.min.js directly.
 * Edit the module files in public/js/modules/ then rebuild.
 */

})();
