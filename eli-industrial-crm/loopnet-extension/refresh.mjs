export const schedule = 'eli-listing-weekly';
export const continuation = 'eli-listing-continuation';

export async function refreshBatch(origin, token, inspect, transport = fetch) {
    const headers = {'X-Eli-Listing-Token': token, 'Content-Type': 'application/json'};
    const request = async body => transport(`${origin}/api/v1/EliListingRefreshDevice`, {
        credentials: 'omit', redirect: 'error', cache: 'no-store', headers,
        signal: AbortSignal.timeout(15000), method: body ? 'POST' : 'GET',
        body: body ? JSON.stringify(body) : undefined,
    });
    const list = await request();
    if (list.status === 403) return {revoked: true};
    if (!list.ok) return {retry: true};
    const {items, more} = await list.json();
    if (!Array.isArray(items)) return {retry: true};
    const deadline = Date.now() + 90000;
    for (const item of items.slice(0, 20)) {
        if (Date.now() >= deadline) return {more: true};
        const report = await inspect(item);
        const response = await request({id: item.id, ...report});
        if (response.status === 403) return {revoked: true};
        if (!response.ok && response.status !== 404 && response.status !== 409) return {retry: true};
    }
    return {more: more === true};
}
