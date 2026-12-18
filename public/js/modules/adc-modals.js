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
