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
        const total = getTotalPsilocybin(strain);
        const mcgVal = parseFloat(elements.mcgInput.value) || 0;
        const gramsVal = mcgVal / total;
        elements.gramsInput.value = gramsVal > 0 ? gramsVal.toFixed(3) : '';
        updateConverterBreakdown(gramsVal);
    }

    function handleConverterGrams() {
        if (!elements.mcgInput || !elements.gramsInput) return;
        const strain = getCurrentStrain();
        if (!strain) return;
        const total = getTotalPsilocybin(strain);
        const gramsVal = parseFloat(elements.gramsInput.value) || 0;
        const mcgVal = gramsVal * total;
        elements.mcgInput.value = mcgVal > 0 ? Math.round(mcgVal) : '';
        updateConverterBreakdown(gramsVal);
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
            'Choose a strain', 'Search by name or code', 'Strains', () => !state._strainsLoaded && !state.strains.length);
        elements.updateEdibleTrigger = initProductPicker(elements.edibleSelect, 'edible',
            'Choose an edible', 'Search by name, brand or code', 'Edibles', () => !state._ediblesLoaded && !state.edibles.length);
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
