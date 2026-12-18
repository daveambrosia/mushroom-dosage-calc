import { expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const source = ['constants', 'state', 'math', 'modals'].map(name =>
    fs.readFileSync(path.resolve(__dirname, '../../public/js/modules/adc-' + name + '.js'), 'utf8')).join('\n');
const calculator = new Function('window', source + '\nreturn {state, parseUrlParams, getCurrentStrain, getCurrentEdible};');

it.each(['scan-123', 'shared-123', 'user-123', 'custom', 'QA-STRAIN'])(
    'BUG-030 a QR for %s resolves only the catalog product on either tab', code => {
        for (const type of ['strain', 'edible']) {
            const { state, parseUrlParams, getCurrentStrain, getCurrentEdible } = calculator({
                location: { search: '?type=' + type + '&code=' + code },
            });
            const getProduct = type === 'strain' ? getCurrentStrain : getCurrentEdible;
            const id = type + 'Id';
            const fields = { name: 'Catalog', shortCode: code, psilocybin: 7890 };
            state[type + 's'] = [{ ...fields, compounds: fields }];
            if (code !== 'QA-STRAIN') {
                // An old preference with a missing local record must stay unresolved.
                state[id] = code;
                expect(getProduct()).toBeNull();
            }
            parseUrlParams();
            expect(getProduct()).toMatchObject({ name: 'Catalog', psilocybin: 7890 });
            if (code === 'QA-STRAIN') expect(state[id]).toBe(code);
        }
    }
);
