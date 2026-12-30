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
