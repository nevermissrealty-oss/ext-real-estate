const root = 'https://www.loopnet.com';
const states = {
    AL: 'alabama', AK: 'alaska', AZ: 'arizona', AR: 'arkansas', CA: 'california', CO: 'colorado',
    CT: 'connecticut', DE: 'delaware', DC: 'district-of-columbia', FL: 'florida', GA: 'georgia', HI: 'hawaii',
    ID: 'idaho', IL: 'illinois', IN: 'indiana', IA: 'iowa', KS: 'kansas', KY: 'kentucky', LA: 'louisiana',
    ME: 'maine', MD: 'maryland', MA: 'massachusetts', MI: 'michigan', MN: 'minnesota', MS: 'mississippi',
    MO: 'missouri', MT: 'montana', NE: 'nebraska', NV: 'nevada', NH: 'new-hampshire', NJ: 'new-jersey',
    NM: 'new-mexico', NY: 'new-york', NC: 'north-carolina', ND: 'north-dakota', OH: 'ohio', OK: 'oklahoma',
    OR: 'oregon', PA: 'pennsylvania', RI: 'rhode-island', SC: 'south-carolina', SD: 'south-dakota',
    TN: 'tennessee', TX: 'texas', UT: 'utah', VT: 'vermont', VA: 'virginia', WA: 'washington',
    WV: 'west-virginia', WI: 'wisconsin', WY: 'wyoming',
};
const suffixes = {street: 'st', road: 'rd', avenue: 'ave', drive: 'dr', court: 'ct', boulevard: 'blvd',
    lane: 'ln', place: 'pl', parkway: 'pkwy', highway: 'hwy', terrace: 'ter'};
const normalize = value => String(value ?? '').trim().toLowerCase().replace(/[.,]/g, '').replace(/\s+/g, ' ')
    .replace(/\b([a-z]+)$/, word => suffixes[word] || word);
const slug = value => String(value).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^[-]+|[-]+$/g, '');
export const sameAddress = (actual, expected) =>
    ['street', 'town', 'state'].every(key => normalize(actual[key]) === normalize(expected[key])) &&
    (!expected.zip || actual.zip === expected.zip);

export function selectCandidate(candidates, expected, now = new Date()) {
    const exact = [...new Map(candidates.filter(item => sameAddress(item.address, expected)).map(item => [item.source, item])).values()];
    const active = exact.filter(item => item.kind === 'listing');
    const cutoff = new Date(now);
    cutoff.setUTCFullYear(cutoff.getUTCFullYear() - 3);
    const historical = exact.filter(item => item.kind === 'off-market');
    const recent = historical.filter(item => item.date > cutoff.toISOString().slice(0, 10) &&
        item.date <= now.toISOString().slice(0, 10));
    const chosen = active.length ? active : recent;
    if (chosen.length > 1) return {status: 'ambiguous'};
    if (chosen.length === 1) return {status: 'match', candidate: chosen[0]};
    return {status: historical.length ? 'stale' : 'no-match'};
}

class Blocked extends Error {}

async function read(url, signal, limit) {
    const response = await fetch(url, {credentials: 'omit', redirect: 'manual', cache: 'no-store',
        signal: AbortSignal.any([signal, AbortSignal.timeout(12000)])});
    if (response.type === 'opaqueredirect' || (response.status >= 300 && response.status < 400) ||
        [401, 403, 429].includes(response.status)) throw new Blocked();
    if (response.status === 404 || response.status === 410) return null;
    if (!response.ok || !response.body) throw new Error('Page unavailable.');
    const reader = response.body.getReader();
    const chunks = [];
    let size = 0;
    try {
        for (;;) {
            const {done, value} = await reader.read();
            if (done) break;
            size += value.byteLength;
            if (size > limit) throw new Error('Source is too large.');
            chunks.push(value);
        }
    } finally {
        await reader.cancel();
    }
    return new Blob(chunks, {type: response.headers.get('content-type')?.split(';')[0] || ''});
}

async function documentAt(url, signal) {
    const body = await read(url, signal, 3_000_000);
    if (!body) return null;
    // Keep provider markup in an inert template. Never attach it to the extension page.
    const template = document.createElement('template');
    template.innerHTML = await body.text();
    const page = template.content;
    if (/access denied|just a moment|verify you are human|unusual traffic|sign in to continue|^(?:sign in|log in|login)\b/i
        .test(page.querySelector('title')?.textContent || '') ||
        page.querySelector('form[action*="captcha"], #challenge-form, input[name="cf-turnstile-response"], main input[type="password"]')) throw new Blocked();
    return page;
}

function validAddress(input) {
    return input && typeof input.street === 'string' && input.street.length <= 150 &&
        /^\d+[a-z]?(?:-\d+[a-z]?)?\s+\S/i.test(input.street) && typeof input.town === 'string' && input.town.length <= 80 &&
        Object.hasOwn(states, input.state) && /^(?:\d{5})?$/.test(input.zip);
}

function listingLinks(page, expected) {
    const want = slug(normalize(expected.street));
    return [...page.querySelectorAll('a[href]')].flatMap(link => {
        try {
            const url = new URL(link.getAttribute('href'), root);
            const match = /^\/(listing|property)\/([^/]+)\/([\w%.-]+)\/?$/i.exec(url.pathname);
            if (!match || !['www.loopnet.com', 'loopnet.com'].includes(url.hostname) || url.protocol !== 'https:') return [];
            const path = slug(normalize(decodeURIComponent(match[2]).replace(/-/g, ' ')));
            const raw = slug(expected.street);
            const expanded = slug(expected.street.replace(/\b([a-z]+)$/i, word =>
                Object.keys(suffixes).find(key => suffixes[key] === word.toLowerCase()) || word));
            if (![want, raw, expanded].some(street => path === street || path.startsWith(street + '-')) &&
                !sameAddress(addressText(link.textContent) || {}, expected)) return [];
            return [root + url.pathname.replace(/\/$/, '')];
        } catch { return []; }
    });
}

function addressText(text) {
    const match = /^(\d[^,]{2,150}),\s*([^,]{1,80}),\s*([A-Z]{2})\s+(\d{5})(?:-\d{4})?$/i.exec(text.trim());
    return match ? {street: match[1], town: match[2], state: match[3].toUpperCase(), zip: match[4]} : null;
}

function structured(page) {
    const items = [];
    const visit = (value, level) => {
        if (!value || typeof value !== 'object' || level > 7) return;
        if (value.address && typeof value.address === 'object') items.push(value);
        for (const child of Object.values(value)) visit(child, level + 1);
    };
    for (const script of page.querySelectorAll('script[type="application/ld+json"]')) {
        try { visit(JSON.parse(script.textContent), 0); } catch { /* Other page data is irrelevant. */ }
    }
    return items;
}

function dateOnly(value) {
    if (typeof value !== 'string' || !/^(?:\d{4}-\d\d-\d\d(?:T.*)?|\d{1,2}\/\d{1,2}\/\d{4}|[A-Za-z]{3,9} \d{1,2}, \d{4})$/.test(value.trim())) return null;
    const timestamp = Date.parse(value);
    return Number.isFinite(timestamp) ? new Date(timestamp).toISOString().slice(0, 10) : null;
}

function facts(page) {
    const values = new Map();
    const add = (key, value) => {
        const name = key?.textContent.trim().replace(/:$/, '').toLowerCase();
        const text = value?.textContent.trim();
        if (!name || !text) return;
        if (!values.has(name)) values.set(name, new Set());
        values.get(name).add(text);
    };
    for (const row of page.querySelectorAll('tr')) {
        const cells = [...row.querySelectorAll(':scope > th, :scope > td')];
        for (let i = 0; i + 1 < cells.length; i += 2) add(cells[i], cells[i + 1]);
    }
    for (const term of page.querySelectorAll('dt')) if (term.nextElementSibling?.tagName === 'DD') add(term, term.nextElementSibling);
    return (...labels) => {
        const result = new Set(labels.flatMap(label => [...(values.get(label) ?? [])]));
        return result.size === 1 ? [...result][0] : '';
    };
}

export function parseCandidate(page, source, expected) {
    const items = structured(page);
    const structuredMatches = items.map(item => ({item, address: {street: item.address.streetAddress,
        town: item.address.addressLocality, state: item.address.addressRegion, zip: String(item.address.postalCode ?? '').slice(0, 5)}}))
        .filter(entry => sameAddress(entry.address, expected));
    const headings = [page.querySelector('meta[property="og:title"]')?.content, page.querySelector('title')?.textContent,
        ...[...page.querySelectorAll('h1, h2, [itemprop=address]')].slice(0, 18).map(node => node.textContent)];
    const exact = structuredMatches[0]?.address || headings.map(text => addressText((text || '').split('|')[0].trim()))
        .find(item => item && sameAddress(item, expected));
    if (!exact) return null;
    const provider = new URL(source).hostname.replace(/^www\./, '');
    const read = facts(page);
    const market = marketState(page, headings, read, provider === 'loopnet.com' && new URL(source).pathname.startsWith('/property/'));
    if (!market) return null;
    const kind = market === 'active' ? 'listing' : 'off-market';
    const numbers = (value, pattern) => {
        const matched = pattern.exec(value);
        return matched ? Number(matched[1].replaceAll(',', '')) : undefined;
    };
    const sf = /^([\d,]+)\s*(?:sf|sq\.?\s*ft\.?|square feet)$/i;
    const specs = {
        eliBuildingSf: numbers(read('building size', 'building sf'), sf),
        eliClearHeight: numbers(read('clear height', 'ceiling height'), /^([\d.]+)\s*(?:ft\.?|feet|')$/i),
        eliDocks: numbers(read('loading docks', 'dock-high doors', 'exterior dock doors'), /^(\d+)\s*(?:docks?)?$/i),
    };
    if (kind === 'listing') {
        specs.eliAvailableSf = numbers(read('available space', 'available sf', 'total space available'), sf);
        const rate = /^\$\s*([\d,.]+)\s*(\/sf\/yr|\/mo|\/yr)$/i.exec(read('rental rate', 'asking rent', 'lease rate'));
        if (rate) {
            specs.eliAskingRent = Number(rate[1].replaceAll(',', ''));
            specs.eliRentBasis = {'/sf/yr': 'USD/SF/year', '/mo': 'USD/month', '/yr': 'USD/year'}[rate[2].toLowerCase()];
        }
    }
    const updates = new Set([read('last updated', 'date updated', 'record updated'),
        ...structuredMatches.map(entry => entry.item.dateModified)].map(dateOnly).filter(Boolean));
    const images = [...new Set([page.querySelector('meta[property="og:image"]')?.content,
        ...structuredMatches.flatMap(entry => [].concat(entry.item.image || []).map(image => typeof image === 'string' ? image : image?.url))])]
        .filter(url => {
            try {
                const parsed = new URL(url);
                return parsed.protocol === 'https:' && !parsed.search && !parsed.hash && !parsed.username && !parsed.password && !parsed.port &&
                    (photoHosts.includes(parsed.hostname) || provider !== 'loopnet.com' && parsed.hostname.replace(/^www\./, '') === provider);
            } catch { return false; }
        }).slice(0, 3);
    if (kind === 'listing') {
        const price = /^\$\s*([\d,.]+)\s*(\/sf)?$/i.exec(read('sale price', 'asking price', 'price'));
        if (price) specs[price[2] ? 'eliSalePerSf' : 'eliSaleTotal'] = Number(price[1].replaceAll(',', ''));
    }
    return {source, kind, market, date: updates.size === 1 ? [...updates][0] : null, address: exact, specs, images};
}

function marketState(page, headings, read, propertyRecord) {
    const explicit = read('listing status', 'property status', 'availability', 'status');
    const selected = [explicit, ...headings, ...[...page.querySelectorAll('[data-listing-status], .listing-status, [itemprop=availability]')]
        .map(node => node.getAttribute('data-listing-status') || node.getAttribute('content') || node.textContent)].join('\n');
    if (/^(?:sold|leased|off[- ]market|unavailable)$/im.test(selected.trim())) {
        if (/^sold$/im.test(selected.trim())) return 'sold';
        if (/^leased$/im.test(selected.trim())) return 'leased';
        return 'off-market';
    }
    if (/this (?:property|listing) (?:is )?no longer (?:advertised|available)|this listing (?:is inactive|has expired)/i.test(page.textContent) ||
        propertyRecord) return 'off-market';
    if (/\bfor (?:lease|sale)\b/i.test(selected) || read('date on market', 'date listed')) return 'active';
    return null;
}

async function photo(url, signal) {
    const blob = await read(url, signal, 2_500_000);
    if (!blob || !['image/jpeg', 'image/png', 'image/webp'].includes(blob.type)) return null;
    const image = await createImageBitmap(blob);
    try {
        const canvas = document.createElement('canvas');
        const scale = Math.min(1, 1280 / Math.max(image.width, image.height));
        canvas.width = Math.max(1, Math.round(image.width * scale));
        canvas.height = Math.max(1, Math.round(image.height * scale));
        canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
        const cleaned = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.82));
        if (!cleaned || cleaned.size > 700000) return null;
        const data = await new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(String(reader.result).split(',')[1]);
            reader.onerror = reject;
            reader.readAsDataURL(cleaned);
        });
        return {url, data};
    } finally { image.close(); }
}

export async function lookup(expected, signal) {
    if (!validAddress(expected)) return {status: 'no-match'};
    const town = slug(expected.town);
    const location = `${town}-${expected.state.toLowerCase()}`;
    const records = `${root}/sitemap/property-records/${states[expected.state]}/${town}`;
    const links = new Set();
    const candidates = [];
    try {
        // Look only at public index routes. Never use an account, session cookie, private endpoint, or a proxy.
        for (const url of [`${root}/search/commercial-real-estate/${location}/for-lease/`,
            `${root}/search/commercial-real-estate/${location}/for-sale/`]) {
            const page = await documentAt(url, signal);
            if (page) listingLinks(page, expected).forEach(link => links.add(link));
        }
        const index = await documentAt(records, signal);
        if (index) {
            listingLinks(index, expected).forEach(link => links.add(link));
            const numbers = [...index.querySelectorAll('a[href]')].flatMap(link => {
                try {
                    const url = new URL(link.getAttribute('href'), root);
                    const page = url.pathname.slice(new URL(records).pathname.length);
                    return url.origin === root && (root + url.pathname).startsWith(records + '/') && /^\/[2-9]\d*\/?$/.test(page) ?
                        [Number(page.replaceAll('/', ''))] : [];
                } catch { return []; }
            });
            for (const number of [...new Set(numbers)].sort((a, b) => a - b).slice(0, 2)) {
                const page = await documentAt(`${records}/${number}`, signal);
                if (page) listingLinks(page, expected).forEach(link => links.add(link));
            }
        }
        if (links.size > 8) return {status: 'ambiguous'};
        for (const url of links) {
            const page = await documentAt(url, signal);
            const candidate = page && parseCandidate(page, url, expected);
            if (candidate) candidates.push(candidate);
        }
        const result = selectCandidate(candidates, expected);
        if (result.status !== 'match') return result;
        const {images, ...candidate} = result.candidate;
        const photos = [];
        for (const url of images) {
            const image = await photo(url, signal);
            if (image) photos.push(image);
        }
        if (!Object.values(candidate.specs).some(value => value !== undefined) && !photos.length) return {status: 'no-match'};
        return {status: 'match', candidate: {...candidate, photos}};
    } catch (error) {
        if (error instanceof Blocked) return {status: 'blocked'};
        if (signal.aborted) return {status: 'cancelled'};
        return {status: 'error'};
    }
}

function brokerLinks(page, base, filter) {
    const domain = new URL(base).hostname.replace(/^www\./, '');
    return [...new Set([...page.querySelectorAll('a[href]')].flatMap(link => {
        try {
            const url = new URL(link.getAttribute('href'), base);
            if (url.protocol !== 'https:' || url.username || url.password || url.port || url.search || !publicPath(url.pathname) ||
                !providerHosts.includes(url.hostname) || url.hostname.replace(/^www\./, '') !== domain || !filter(url, link)) return [];
            return [url.origin + url.pathname];
        } catch { return []; }
    }))];
}

async function scanBroker(domain, address, signal) {
    const base = `https://www.${domain}/`;
    try {
        const home = await documentAt(base, signal);
        if (!home) return {domain, status: 'no-match', candidates: []};
        const indices = brokerLinks(home, base, (url, link) => url.pathname !== '/' &&
            /^(?:properties|listings|availabilities|available properties|property search|find (?:a )?property)$/i.test(link.textContent.trim()))
            .slice(0, 1);
        const pages = [[home, base]];
        if (indices.length) {
            const index = await documentAt(indices[0], signal);
            if (index) pages.push([index, indices[0]]);
        }
        const expectedStreet = slug(normalize(address.street));
        const links = new Set();
        for (const [page, url] of pages) {
            brokerLinks(page, url, (target, link) => {
                const text = slug(normalize(link.textContent.trim()));
                const parts = target.pathname.toLowerCase().split('/');
                return text === expectedStreet || text.startsWith(`${expectedStreet}-`) ||
                    parts.some(part => part === expectedStreet || part.startsWith(`${expectedStreet}-`) ||
                        part === slug(address.street) || part.startsWith(`${slug(address.street)}-`));
            }).forEach(link => links.add(link));
        }
        if (links.size > 4) return {domain, status: 'ambiguous', candidates: []};
        const candidates = [];
        for (const url of links) {
            const page = await documentAt(url, signal);
            const candidate = page && parseCandidate(page, url, address);
            if (candidate) candidates.push(candidate);
        }
        const today = new Date();
        const cutoff = new Date(today);
        cutoff.setUTCFullYear(cutoff.getUTCFullYear() - 3);
        const dated = candidates.filter(item => item.date > cutoff.toISOString().slice(0, 10) && item.date <= today.toISOString().slice(0, 10));
        const result = selectCandidate(dated, address, today);
        return {domain, status: candidates.length && !dated.length ? 'stale' : result.status,
            candidates: result.status === 'match' ? [result.candidate] : []};
    } catch (error) {
        return {domain, status: error instanceof Blocked ? 'blocked' : signal.aborted ? 'cancelled' : 'error', candidates: []};
    }
}

export async function lookupAll(address, signal) {
    if (!validAddress(address)) return {status: 'no-match', outcomes: []};
    const loopnet = await lookup(address, signal);
    const outcomes = [{domain: 'loopnet.com', status: loopnet.status}];
    if (loopnet.candidate?.kind === 'listing' || loopnet.status === 'ambiguous' || signal.aborted) return {...loopnet, outcomes};
    const matches = loopnet.candidate ? [loopnet.candidate] : [];
    for (let start = 0; start < brokers.length && !signal.aborted; start += 3) {
        const scanned = await Promise.all(brokers.slice(start, start + 3).map(domain => scanBroker(domain, address, signal)));
        for (const {domain, status, candidates} of scanned) {
            outcomes.push({domain, status});
            matches.push(...candidates);
        }
    }
    if (signal.aborted) return {status: 'cancelled', outcomes};
    if (outcomes.some(row => row.status === 'ambiguous')) return {status: 'ambiguous', outcomes};
    const result = selectCandidate(matches, address);
    if (result.status !== 'match') return {status: outcomes.some(row => row.status === 'stale') && result.status === 'no-match' ? 'stale' : result.status, outcomes};
    const {images = [], photos = [], ...candidate} = result.candidate;
    for (const url of images) {
        try {
            const data = await photo(url, signal);
            if (data) photos.push(data);
        } catch (error) {
            if (error instanceof Blocked) outcomes.push({domain: new URL(candidate.source).hostname.replace(/^www\./, ''), status: 'blocked'});
            break;
        }
    }
    if (!Object.values(candidate.specs).some(value => value !== undefined) && !photos.length) return {status: 'no-match', outcomes};
    return {status: 'match', candidate: {...candidate, photos}, outcomes};
}

export async function observe(source, address, signal) {
    try {
        const url = new URL(source);
        if (url.protocol !== 'https:' || !providerHosts.includes(url.hostname) || !publicPath(url.pathname) ||
            url.username || url.password || url.port || url.search || url.hash || !validAddress(address)) return {status: 'no-match'};
        const page = await documentAt(source, signal);
        const candidate = page && parseCandidate(page, source, address);
        if (!candidate) return {status: 'no-match'};
        const {images, ...observation} = candidate;
        return {status: 'match', observation};
    } catch (error) {
        return {status: error instanceof Blocked ? 'blocked' : 'error'};
    }
}
import {brokers, photoHosts, providerHosts, publicPath} from './sources.mjs';
