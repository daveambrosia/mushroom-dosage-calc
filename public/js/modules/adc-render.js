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
