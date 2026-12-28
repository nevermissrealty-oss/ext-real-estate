const sf = /^([\d,]+)\s*(?:sf|sq\.?\s*ft\.?|square feet)$/i;
const feet = /^(\d+(?:\.\d+)?)\s*(?:ft\.?|feet|')$/i;
const count = /^(\d+)\s*(?:doors?|docks?)?$/i;
const rate = /^\$\s*(\d+(?:\.\d{1,2})?)\s*(?:\/\s*sf\s*\/\s*(?:yr|year)|per\s+sf\s+per\s+year)$/i;

export function parseSpecs(read, active) {
    const specs = {};
    const notes = [];
    const readNumber = (field, label, labels, pattern) => {
        const values = read(...labels);
        if (!values.length) return;
        const parsed = values.map(text => pattern.exec(text)?.[1]).map(v => v && Number(v.replaceAll(',', '')));
        if (parsed.some(v => !Number.isFinite(v)) || new Set(parsed).size !== 1) {
            notes.push(`${label} held: ${values.join(' vs ')}. Requires a single, explicit value.`);
            return;
        }
        specs[field] = parsed[0];
    };
    readNumber('eliBuildingSf', 'Building SF', ['building size', 'building sf', 'total building area'], sf);
    if (active) readNumber('eliAvailableSf', 'Available SF', ['available space', 'available sf', 'total space available'], sf);
    const untyped = read('size', 'square footage', 'sf', 'total sf');
    if (untyped.length) notes.push(`Untyped area held: ${untyped.join(' vs ')}. Building or available SF is not stated.`);
    readNumber('eliClearHeight', 'Clear height', ['clear height', 'ceiling clear height'], feet);
    const docks = read('loading docks', 'dock-high doors', 'dock doors', 'loading doors');
    const exterior = ['exterior dock doors', 'exterior docks'];
    const interior = ['interior dock doors', 'interior docks'];
    const drive = ['drive-ins', 'drive-in doors', 'drive in doors'];
    if (docks.length) {
        notes.push(`Dock counts held: ${[...docks, ...read(...exterior, ...interior, ...drive)].join(' vs ')}. Combined or untyped loading counts need review.`);
    } else {
        readNumber('eliDocks', 'Exterior docks', exterior, count);
        readNumber('eliInteriorDocks', 'Interior docks', interior, count);
        readNumber('eliDriveIns', 'Drive-ins', drive, count);
    }
    if (active) {
        const retail = read('property type', 'space type', 'use').some(text => /\bretail\b/i.test(text));
        const lease = read('rental rate', 'asking rent', 'lease rate');
        const sale = read('sale price', 'asking price');
        if (sale.length) notes.push(`Sale price omitted from lease rent: ${sale.join(' vs ')}.`);
        if (retail && lease.length) notes.push(`Retail rent held: ${lease.join(' vs ')}.`);
        else {
            readNumber('eliAskingRent', 'Lease rent ($/SF/year)', ['rental rate', 'asking rent', 'lease rate'], rate);
            if (specs.eliAskingRent !== undefined) specs.eliRentBasis = 'USD/SF/year';
        }
    }
    if (specs.eliAvailableSf > specs.eliBuildingSf) {
        notes.push(`Area held: available ${specs.eliAvailableSf} SF exceeds building ${specs.eliBuildingSf} SF.`);
        delete specs.eliAvailableSf;
        delete specs.eliBuildingSf;
    }
    return {specs, notes};
}
