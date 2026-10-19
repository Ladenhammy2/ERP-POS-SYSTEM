import axios from 'axios';

/**
 * Fetch every page of a Laravel-paginated endpoint and return the
 * concatenated rows. Page 1 is fetched first, then the remaining pages are
 * requested in parallel batches (bounded concurrency to avoid hammering
 * the server).
 *
 * Intended for lookup data and exports. Data grids should use
 * `useServerTable` + DataTable's `serverSide` mode instead — fetching all
 * rows does not scale.
 *
 * Non-paginated responses ({data: [...]} with no meta) are returned as-is.
 */
export async function fetchAllPages(endpoint, params = {}, perPage = 200) {
    const maxPages = 100; // runaway guard on malformed meta
    const batchSize = 5;  // parallel requests per batch

    const first = await axios.get(endpoint, { params: { ...params, per_page: perPage, page: 1 } });
    const firstBody = first.data || {};
    const firstData = Array.isArray(firstBody.data) ? firstBody.data : [];
    const lastPage = Math.min(firstBody.last_page ?? 1, maxPages);

    if (lastPage <= 1 || firstData.length === 0) return firstData;

    const rows = [...firstData];
    for (let start = 2; start <= lastPage; start += batchSize) {
        const batch = [];
        for (let p = start; p < start + batchSize && p <= lastPage; p++) batch.push(p);
        const results = await Promise.all(
            batch.map((p) => axios.get(endpoint, { params: { ...params, per_page: perPage, page: p } }))
        );
        results.forEach((res) => {
            const data = Array.isArray(res.data?.data) ? res.data.data : [];
            rows.push(...data);
        });
    }
    return rows;
}
