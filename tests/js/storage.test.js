import { beforeEach, describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

// Exercise the calculator's own IIFE fragments with a fresh state per test.
const modules = ['constants', 'state', 'math', 'storage', 'collapse']
    .map(name => fs.readFileSync(path.resolve(__dirname, '../../public/js/modules/adc-' + name + '.js'), 'utf8'));
const calculator = new Function('window', 'showToast = () => {}', modules.join('\n') + `
    return { state, loadPreferences, savePreferences, getSavedCollapseState };
`);

beforeEach(() => {
    localStorage.clear();
    // Use the current version unless a test exercises the version check.
    localStorage.setItem('adc-storage-version', '1');
});

function restore(preferences) {
    localStorage.setItem('adc-preferences', JSON.stringify(preferences));
    const app = calculator(window);
    app.loadPreferences();
    return app.state;
}

describe('BUG-002 saved weights', () => {
    it.each(['lbs', 'kg'])('rejects invalid values while retaining other %s preferences', displayUnit => {
        for (const weightLbs of [999, 40, -20, '220', {}, [220]]) {
            expect(restore({ weightLbs, displayUnit, sensitivity: 75 })).toMatchObject({
                weightLbs: 150, displayUnit, sensitivity: 75,
            });
        }
    });

    it.each(['lbs', 'kg'])('preserves exact valid weights after switching to %s', displayUnit => {
        // 34 kg is just below 75 lb and 600 lb is just over 272 kg. Toggling
        // changes the rounded display, never the underlying weight in pounds.
        for (const weightLbs of [75, 600, 34 / 0.453592, 272 / 0.453592, 220]) {
            expect(restore({ weightLbs, displayUnit }).weightLbs).toBe(weightLbs);
        }
    });
});

describe('BUG-021 calculator storage recovery', () => {
    it.each(['null', '["bad"]', 'true', '"text"', '{bad json'])('ignores malformed containers (%s)', raw => {
        for (const key of ['adc-preferences', 'adc-custom-strains', 'adc-scanned-strains',
            'adc-custom-edibles', 'adc-scanned-edibles', 'adc-custom-strain-inline',
            'adc-custom-edible-inline', 'adc_section_collapse_state']) {
            localStorage.setItem(key, raw);
        }
        const app = calculator(window);
        const initial = { ...app.state };
        app.loadPreferences();
        expect(app.state).toEqual({ ...initial, storageConsent: true });
        expect(app.getSavedCollapseState()).toEqual({});
    });

    it('discards invalid preference fields independently', () => {
        expect(restore({
            weightLbs: 220, displayUnit: 'stones', sensitivity: 301,
            daysSinceLastDose: [], lastStrain: {}, lastEdible: 12,
        })).toMatchObject({
            weightLbs: 220, displayUnit: 'lbs', sensitivity: 100,
            daysSinceLastDose: 28, strainId: '', edibleId: '',
        });
        expect(restore({ sensitivity: 10, daysSinceLastDose: 1, lastStrain: 'user-1' }))
            .toMatchObject({ sensitivity: 10, daysSinceLastDose: 1, strainId: 'user-1' });
        expect(restore({ sensitivity: 300 }).sensitivity).toBe(300);
    });

    it('keeps good products beside broken entries without rewriting the collections', () => {
        const strain = { name: 'Test strain', psilocybin: 5000 };
        const edible = { name: 'Test edible', psilocybin: 1000, piecesPerPackage: 10 };
        const custom = JSON.stringify({ 'user-1': strain, 'user-2': null, 'user-3': [] });
        const scanned = JSON.stringify({ 'scan-1': false, 'scan-2': edible, 'scan-3': { name: [] } });
        localStorage.setItem('adc-custom-strains', custom);
        localStorage.setItem('adc-scanned-edibles', scanned);
        const state = restore({});
        expect(state.customStrains).toEqual({ 'user-1': strain });
        expect(state.scannedEdibles).toEqual({ 'scan-2': edible });
        expect(localStorage.getItem('adc-custom-strains')).toBe(custom);
        expect(localStorage.getItem('adc-scanned-edibles')).toBe(scanned);
    });

    it('does not read or save preferences when storage is opted out', () => {
        localStorage.setItem('adc-DONTKEEP', 'true');
        localStorage.setItem('adc-preferences', '{"weightLbs":220}');
        const app = calculator(window);
        app.loadPreferences();
        expect(app.state).toMatchObject({ storageConsent: false, weightLbs: 150 });
        app.savePreferences();
        expect(localStorage.getItem('adc-preferences')).toBe('{"weightLbs":220}');
        expect(localStorage.getItem('adc-DONTKEEP')).toBe('true');
    });

    it('can calculate in memory when the localStorage getter throws', () => {
        const feedback = vi.fn();
        const app = calculator({
            get localStorage() { throw new DOMException('Blocked', 'SecurityError'); },
        }, feedback);
        app.loadPreferences();
        expect(app.state.storageConsent).toBe(false);
        expect(app.state.weightLbs).toBe(150);
        app.state.weightLbs = 220;
        app.savePreferences();
        expect(app.state.weightLbs).toBe(220);
        expect(feedback).toHaveBeenCalledTimes(1);
    });

    it.each(['null', '2'])('keeps unrelated data and stays in memory for an unknown storage marker %s', version => {
        localStorage.setItem('adc-storage-version', version);
        const saved = '{"user-1":{"name":"Test","psilocybin":5000}}';
        localStorage.setItem('adc-custom-strains', saved);
        const feedback = vi.fn();
        const app = calculator(window, feedback);
        app.loadPreferences();
        app.state.weightLbs = 220;
        app.savePreferences();
        expect.soft(localStorage.getItem('adc-custom-strains')).toBe(saved);
        expect.soft(localStorage.getItem('adc-storage-version')).toBe(version);
        expect.soft(localStorage.getItem('adc-preferences')).toBeNull();
        expect(feedback).toHaveBeenCalledTimes(1);
    });

    it('does not delete existing products if reading the schema version fails', () => {
        const saved = '{"user-1":{"name":"Test","psilocybin":5000}}';
        localStorage.setItem('adc-custom-strains', saved);
        const app = calculator({
            localStorage: {
                getItem(key) {
                    if (key === 'adc-storage-version') throw new Error('Read failed');
                    return localStorage.getItem(key);
                },
                setItem: localStorage.setItem.bind(localStorage),
                removeItem: localStorage.removeItem.bind(localStorage),
            },
        });
        app.loadPreferences();
        expect(localStorage.getItem('adc-custom-strains')).toBe(saved);
    });

    it('retains the prior save and current in-memory settings when storage is full', () => {
        localStorage.setItem('adc-preferences', '{"weightLbs":220}');
        const feedback = vi.fn();
        const app = calculator(window, feedback);
        app.loadPreferences();
        const spy = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new DOMException('Full', 'QuotaExceededError');
        });
        try {
            app.state.weightLbs = 250;
            app.savePreferences();
            expect(spy).toHaveBeenCalled();
            expect(feedback).toHaveBeenCalledTimes(1);
            expect(app.state.weightLbs).toBe(250);
            expect(localStorage.getItem('adc-preferences')).toBe('{"weightLbs":220}');
        } finally {
            spy.mockRestore();
        }
    });
});
