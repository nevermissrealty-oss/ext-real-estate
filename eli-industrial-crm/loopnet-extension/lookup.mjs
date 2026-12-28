import {parseSpecs} from './specs.mjs';
import {photoHosts, providerDomains, providerHosts, publicPath} from './sources.mjs';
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
    if ([401, 403, 429].includes(response.status)) throw new Blocked();
    // Never follow an unverified redirect. A redirect alone is not proof of a challenge.
    if (response.type === 'opaqueredirect' || (response.status >= 300 && response.status < 400)) return null;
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

function addressText(text) {
    const match = /^(\d[^,]{2,150}),\s*([^,]{1,80}),\s*([A-Z]{2})(?:\s+(\d{5})(?:-\d{4})?)?$/i.exec(text.trim());
    return match ? {street: match[1], town: match[2], state: match[3].toUpperCase(), zip: match[4] ?? ''} : null;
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
    return (...labels) => [...new Set(labels.flatMap(label => [...(values.get(label) ?? [])]))];
}

export function parseCandidate(page, source, expected) {
    const items = structured(page);
    const entries = items.map(item => ({item, address: {street: item.address.streetAddress,
        town: item.address.addressLocality, state: item.address.addressRegion, zip: String(item.address.postalCode ?? '').slice(0, 5)}}))
        .filter(entry => typeof entry.address.street === 'string' && /^\d/.test(entry.address.street.trim()));
    const structuredMatches = entries.filter(entry => sameAddress(entry.address, expected));
    const headings = [page.querySelector('meta[property="og:title"]')?.content, page.querySelector('title')?.textContent,
        ...[...page.querySelectorAll('h1, h2, [itemprop=address]')].slice(0, 18).map(node => node.textContent)];
    const headingAddresses = headings.map(text => addressText((text || '').split('|')[0].trim())).filter(Boolean);
    // Page-level specs cannot safely be assigned when the page identifies multiple properties.
    if (entries.some(entry => !sameAddress(entry.address, expected)) ||
        headingAddresses.some(address => !sameAddress(address, expected))) return null;
    const exact = structuredMatches[0]?.address || headingAddresses[0];
    if (!exact) return null;
    const provider = new URL(source).hostname.replace(/^www\./, '');
    const read = facts(page);
    const market = marketState(page, headings, read, provider === 'loopnet.com' && new URL(source).pathname.startsWith('/property/'));
    if (!market) return null;
    const kind = market === 'active' ? 'listing' : 'off-market';
    const sourceType = (...labels) => {
        const values = read(...labels);
        return labels.includes('property type') && headings.some(text => /\bretail\b/i.test(text || '')) ?
            [...values, 'Retail'] : values;
    };
    const {specs, notes} = parseSpecs(sourceType, kind === 'listing');
    const updates = new Set([...read('last updated', 'date updated', 'record updated'),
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
    return {source, kind, market, date: updates.size === 1 ? [...updates][0] : null, address: exact, specs, notes, images};
}

function marketState(page, headings, read, propertyRecord) {
    const explicit = read('listing status', 'property status', 'availability', 'status');
    const selected = [...explicit, ...headings, ...[...page.querySelectorAll('[data-listing-status], .listing-status, [itemprop=availability]')]
        .map(node => node.getAttribute('data-listing-status') || node.getAttribute('content') || node.textContent)].join('\n');
    if (/^(?:sold|leased|off[- ]market|unavailable)$/im.test(selected.trim())) {
        if (/^sold$/im.test(selected.trim())) return 'sold';
        if (/^leased$/im.test(selected.trim())) return 'leased';
        return 'off-market';
    }
    if (/this (?:property|listing) (?:is )?no longer (?:advertised|available)|this listing (?:is inactive|has expired)/i.test(page.textContent) ||
        propertyRecord) return 'off-market';
    if (/\bfor (?:lease|sale)\b/i.test(selected) || read('date on market', 'date listed').length) return 'active';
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

// Search and follow public, same-host links only. An access challenge ends the lookup.
export function searchUrl(domain, address) {
    const query = [address.street, address.town, address.state, address.zip].filter(Boolean).join(' ');
    const [path, parameter] = {
        'crexi.com': ['/properties', 'search'],
        'commercialsearch.com': ['/cre/', 'q'],
        'loopnet.com': ['/search/', 'sk'],
    }[domain] || ['/search/', 'q'];
    const url = new URL(path, `https://www.${domain}`);
    url.searchParams.set(parameter, query);
    return url.href;
}

function publicLink(href, base) {
    try {
        const url = new URL(href, base);
        const domain = host => host.replace(/^www\./, '');
        if (url.protocol !== 'https:' || url.port || url.username || url.password ||
            !providerHosts.includes(url.hostname) || domain(url.hostname) !== domain(new URL(base).hostname) ||
            !publicPath(url.pathname) || url.href.length > 1000) return null;
        url.hash = '';
        return url;
    } catch {
        return null;
    }
}

function advertisedSearches(page, base, address) {
    const query = [address.street, address.town, address.state, address.zip].filter(Boolean).join(' ');
    const urls = [];
    for (const form of page.querySelectorAll('form[role="search"], form[action*="search"]')) {
        if ((form.getAttribute('method') || 'get').toLowerCase() !== 'get') continue;
        const action = form.getAttribute('action') || base;
        const url = publicLink(action, base);
        const input = form.querySelector('input[type="search"][name], input[name="address"], input[name="q"], input[name="s"]');
        const name = input?.getAttribute('name');
        if (!url || !name || !/^[\w-]+$/.test(name)) continue;
        url.searchParams.set(name, query);
        urls.push(url.href);
    }
    return urls;
}

const wait = (ms, signal) => new Promise((resolve, reject) => {
    if (signal.aborted) return reject(signal.reason);
    const cancel = () => { clearTimeout(timer); reject(signal.reason); };
    const timer = setTimeout(() => {
        signal.removeEventListener('abort', cancel);
        resolve();
    }, ms);
    signal.addEventListener('abort', cancel, {once: true});
});

export const fetchDelay = (random = Math.random) => 8000 + Math.floor(random() * 7001);

export async function lookupAll(address, signal, {load = documentAt, pause = wait, random = Math.random,
    domains = providerDomains, loadPhoto = photo} = {}) {
    const outcomes = [];
    const log = (url, status, reason) => outcomes.push({domain: new URL(url).hostname.replace(/^www\./, ''),
        url, status, reason});
    const blocked = (domain, pending = []) => {
        for (const url of [...new Set(pending), ...domains.slice(domains.indexOf(domain) + 1).map(item => searchUrl(item, address))]) {
            if (!outcomes.some(row => row.url === url)) log(url, 'skipped', 'Lookup stopped at an access challenge.');
        }
        return {status: 'blocked', outcomes};
    };
    if (!validAddress(address)) {
        outcomes.push({status: 'skipped', reason: 'Complete street, town and state required.'});
        return {status: 'no-match', outcomes};
    }
    const street = slug(normalize(address.street));
    const rawStreet = slug(address.street);
    for (const domain of domains) {
        const search = searchUrl(domain, address);
        const location = `${slug(address.town)}-${address.state.toLowerCase()}`;
        const fallback = domain === 'loopnet.com' ? [
            `https://www.loopnet.com/search/commercial-real-estate/${location}/for-lease/`,
            `https://www.loopnet.com/search/commercial-real-estate/${location}/for-sale/`,
            `https://www.loopnet.com/sitemap/property-records/${states[address.state]}/${slug(address.town)}`,
        ] : [`https://www.${domain}/`];
        const queue = [search, ...fallback];
        const seen = new Set();
        while (queue.length && seen.size < 12 && !signal.aborted) {
            const url = queue.shift();
            if (seen.has(url)) continue;
            seen.add(url);
            try {
                await pause(fetchDelay(random), signal);
                const page = await load(url, signal);
                if (!page) {
                    log(url, 'rejected', 'Public page unavailable.');
                    continue;
                }
                const candidate = parseCandidate(page, url, address);
                const source = new URL(url);
                const isDetail = source.pathname !== '/' && !source.search && url !== search && !fallback.includes(url);
                const eligible = candidate && isDetail &&
                    selectCandidate([candidate], address).status === 'match';
                if (eligible) {
                    log(url, 'found', 'Exact street, town, state and recorded ZIP.');
                    for (const note of candidate.notes) log(url, 'rejected', note);
                    for (const item of queue.filter(item => !seen.has(item))) log(item, 'skipped', 'Exact source already found.');
                    for (const later of domains.slice(domains.indexOf(domain) + 1)) {
                        log(searchUrl(later, address), 'skipped', 'Exact source already found at a higher-priority provider.');
                    }
                    const {images, ...facts} = candidate;
                    const photos = [];
                    for (const image of images) {
                        try {
                            await pause(fetchDelay(random), signal);
                            const data = await loadPhoto(image, signal);
                            if (data) photos.push(data);
                            log(image, data ? 'found' : 'rejected', data ? 'Source photo read.' : 'Unsupported or unavailable photo.');
                        } catch (error) {
                            log(image, signal.aborted ? 'skipped' : error instanceof Blocked ? 'blocked' : 'rejected',
                                signal.aborted ? 'Lookup cancelled.' : 'Photo could not be read.');
                            if (error instanceof Blocked) return blocked(domain);
                        }
                    }
                    return {status: signal.aborted ? 'cancelled' : 'match', candidate: {...facts, photos}, outcomes};
                }
                const discovered = advertisedSearches(page, url, address).filter(target => !seen.has(target));
                for (const link of page.querySelectorAll('a[href]')) {
                    const target = publicLink(link.getAttribute('href'), url);
                    if (!target || seen.has(target.href) || queue.includes(target.href)) continue;
                    const text = link.textContent.trim();
                    const path = slug(decodeURIComponent(target.pathname));
                    const next = /\bnext\b/i.test(link.getAttribute('rel') || '') ||
                        /^(?:next(?: page)?|[›»]|\d{1,4})$/i.test(text);
                    const plausible = [street, rawStreet].some(value => path.includes(value) || slug(text).includes(value));
                    const index = /^(?:properties|listings|availabilities|available properties|property search)$/i.test(text);
                    if (next || plausible || index) discovered.push(target.href);
                    else if (/^\/(?:listing|property)\//i.test(target.pathname) && outcomes.length < 500) {
                        log(target.href, 'skipped', 'Link does not identify the requested street.');
                    }
                }
                queue.unshift(...new Set(discovered));
                log(url, 'rejected', candidate ? 'Exact address, but the source URL or off-market date is ineligible.' :
                    'No exact address with a confirmed listing status on this page.');
            } catch (error) {
                if (signal.aborted) {
                    log(url, 'skipped', 'Lookup cancelled.');
                    break;
                }
                log(url, error instanceof Blocked ? 'blocked' : 'rejected',
                    error instanceof Blocked ? 'Provider denied access or requested sign-in. Lookup stopped.' :
                        'Public page could not be read.');
                if (error instanceof Blocked) return blocked(domain, queue.filter(item => !seen.has(item)));
            }
        }
        for (const url of [...new Set(queue)].filter(url => !seen.has(url))) {
            log(url, 'skipped', signal.aborted ? 'Lookup cancelled.' : 'Reached the per-provider page limit.');
        }
        if (signal.aborted) return {status: 'cancelled', outcomes};
    }
    return {status: 'no-match', outcomes};
}
