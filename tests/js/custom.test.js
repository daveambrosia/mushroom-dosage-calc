import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

// The zero-division fallback in math.test.js can't tell if an invalid product
// reaches the formatter. Exercise selection, including restored custom data.
const modules = ['constants', 'state', 'math']
    .map(name => fs.readFileSync(path.resolve(__dirname, '../../public/js/modules/adc-' + name + '.js'), 'utf8'));
const calculator = new Function(modules.join('\n') + `
    state.strainId = state.edibleId = 'custom';
    return { state, getCurrentStrain, getCurrentEdible };
`);

describe('BUG-003 custom products', () => {
    it.each([
        {}, { psilocybin: 0 }, { norpsilocin: 1200 }, { psilocybin: -1, psilocin: 100 },
        { psilocybin: 1.9 }, { psilocybin: Infinity }, { psilocybin: NaN, psilocin: 10 },
        { psilocybin: 1000, baeocystin: 0.9 },
    ])('rejects invalid compound values or missing active %j', fields => {
        const { state, getCurrentStrain, getCurrentEdible } = calculator();
        Object.assign(state.customStrain, fields);
        Object.assign(state.customEdible, fields, { piecesPerPackage: 1 });
        expect.soft(getCurrentStrain()).toBeNull();
        expect(getCurrentEdible()).toBeNull();
    });

    it.each([undefined, 0, -1, 1.5, Infinity, NaN])('rejects a package count of %s', piecesPerPackage => {
        const { state, getCurrentEdible } = calculator();
        Object.assign(state.customEdible, { psilocybin: 10000, piecesPerPackage });
        expect(getCurrentEdible()).toBeNull();
    });

    it('requires positive active after rounding each compound separately', () => {
        const { state, getCurrentStrain, getCurrentEdible } = calculator();
        state.customStrain.psilocin = 500;
        expect(getCurrentStrain()).toMatchObject({ psilocin: 500 });
        Object.assign(state.customEdible, { psilocybin: 4, psilocin: 4, piecesPerPackage: 10 });
        expect(getCurrentEdible()).toBeNull();
        Object.assign(state.customEdible, { psilocybin: 10000, psilocin: 5, baeocystin: 14 });
        expect(getCurrentEdible()).toMatchObject({
            psilocybin: 1000, psilocin: 1, baeocystin: 1, piecesPerPackage: 10,
        });
        expect(state.customEdible.psilocybin).toBe(10000);
    });

    it('rejects incomplete saved products and leaves valid per-piece data undivided', () => {
        const { state, getCurrentStrain, getCurrentEdible } = calculator();
        state.strainId = state.edibleId = 'user-1';
        state.customStrains['user-1'] = { name: 'Inactive', baeocystin: 100 };
        state.customEdibles['user-1'] = { name: 'Incomplete', psilocybin: 1000 };
        expect.soft(getCurrentStrain()).toBeNull();
        expect(getCurrentEdible()).toBeNull();
        state.customEdibles['user-1'].piecesPerPackage = 10;
        expect(getCurrentEdible()).toMatchObject({ psilocybin: 1000, piecesPerPackage: 10 });
    });
});
