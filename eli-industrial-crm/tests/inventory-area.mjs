import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';

const prefix = 'eli-industrial-crm:views/';
const dependencies = {view: class {}, [prefix + 'lease-expiration']: class {}};
const load = name => runInNewContext(readFileSync(new URL(
    `../src/files/client/custom/modules/eli-industrial-crm/src/views/${name}.js`, import.meta.url), 'utf8'),
{define: (id, deps, factory) => { dependencies[id] = factory(...deps.map(x => dependencies[x])); }});
load('inventory-filters');
load('inventory-area');
const areas = dependencies[prefix + 'inventory-area'];

const shapes = [
    areas.create('circle', [[40.50, -74.40], [40.54, -74.40]]),
    areas.create('rectangle', [[40.47, -74.47], [40.54, -74.35]]),
    areas.create('polygon', [[40.47, -74.47], [40.54, -74.47], [40.54, -74.35], [40.47, -74.35]]),
];
let checks = 0;
const check = (actual, expected) => {
    assert.deepEqual(actual, expected);
    checks++;
};
for (const area of shapes) {
    check(areas.contains(area, [40.50, -74.40]), true);
    check(areas.contains(area, [40.62, -74.40]), false);
    check(areas.contains(area, [NaN, -74.40]), false);
}
check(areas.contains(shapes[0], [40.54, -74.40]), true);
check(areas.contains(shapes[1], [40.54, -74.35]), true);
check(areas.contains(shapes[2], [40.54, -74.35]), true);
check(areas.create('rectangle', [[40.50, -74.40], [40.52, -74.40]]), null);
check(areas.create('circle', [[40.50, -74.40], [40.50, -74.40]]), null);
check(areas.create('polygon', [[40, -74], [41, -74], [42, -74]]), null);
const concave = areas.create('polygon', [[40, -74], [40, -73], [40.5, -73.5], [41, -73], [41, -74]]);
check(areas.contains(concave, [40.5, -73.2]), false);
check(areas.contains(concave, [40.5, -73.7]), true);

const rows = [
    {id: 'inside', eliLatitude: 40.51, eliLongitude: -74.39, addressCity: 'Edison', eliAvailableSf: 25000, eliOffering: 'Lease',
        officeSf: 0, warehouseSf: 25000},
    {id: 'inside-small', eliLatitude: 40.51, eliLongitude: -74.41, addressCity: 'Edison', eliAvailableSf: 5000, eliOffering: 'Lease'},
    {id: 'inside-sale', eliLatitude: 40.51, eliLongitude: -74.42, addressCity: 'Edison', eliAvailableSf: 25000, eliOffering: 'Sale'},
    {id: 'inside-town', eliLatitude: 40.51, eliLongitude: -74.44, addressCity: 'Metuchen', eliAvailableSf: 25000, eliOffering: 'Lease'},
    {id: 'outside', eliLatitude: 40.61, eliLongitude: -74.44, addressCity: 'Edison', eliAvailableSf: 25000, eliOffering: 'Lease'},
    {id: 'unknown', eliLatitude: null, eliLongitude: '', addressCity: 'Edison', eliAvailableSf: 25000, eliOffering: 'Lease'},
].map(row => ({...row, status: 'Available', name: `FAKE ${row.id}`}));
load('inventory');
const inventory = new dependencies[prefix + 'inventory']();
Object.assign(inventory, {rows, filter: {}, query: '', tab: 'all', mapArea: shapes[1]});
const ids = () => Array.from(inventory.currentRows(), row => row.id);
check(ids(), ['inside', 'inside-small', 'inside-sale', 'inside-town']);
inventory.filter = {towns: ['Edison'], sfMin: 20000};
inventory.query = 'FAKE';
inventory.tab = 'lease';
check(ids(), ['inside']);
inventory.mapArea = null;
check(ids(), ['inside', 'outside', 'unknown']);
inventory.filter = {officeMax: 0};
check(ids(), ['inside']);
inventory.filter = {warehouseMin: 25000, warehouseMax: 25000};
check(ids(), ['inside']);
inventory.filter = {warehouseMin: 25001};
check(ids(), []);
console.log(`PASS: ${checks} inventory area and filter checks.`);
