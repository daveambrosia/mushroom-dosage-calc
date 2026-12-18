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
