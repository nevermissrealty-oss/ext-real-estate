import assert from 'node:assert/strict';
import {readdir, readFile} from 'node:fs/promises';

const root = new URL('../src/files/custom/Espo/Modules/EliIndustrialCRM/', import.meta.url);
let count = 0;
for (const file of await readdir(root, {recursive: true})) {
    if (!file.endsWith('.php')) continue;
    const source = await readFile(new URL(file.replaceAll('\\', '/'), root), 'utf8');
    for (const [, expression] of source.matchAll(/['"]enum['"]\s*=>\s*(\[[^\]]*\]|\$\w+|[^\s,]+)/g)) {
        const variable = expression.startsWith('$') ? '\\' + expression : null;
        const declaration = variable
            ? source.match(new RegExp(variable + '\\s*=\\s*(\\[[^\\]]*\\])'))?.[1]
            : expression;
        const label = `${file}: ${expression}`;
        assert.ok(declaration && /^\[\s*(?:(?:'[^']*'|"[^"]*")\s*,?\s*)+\]$/.test(declaration),
            `Expected a non-empty enum of constant strings in ${label}; update the check for new schema forms.`);
        const values = [...declaration.matchAll(/'([^']*)'|"([^"]*)"/g)].map(value => value[1] ?? value[2]);
        assert.ok(values.every(value => value !== ''), `Empty provider tool enum value in ${label}`);
        count++;
    }
}
assert.ok(count >= 4, 'Expected the Quick Log and draft provider enums.');
console.log(`PASS: ${count} provider tool enums contain no empty values.`);
