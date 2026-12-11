/**
 * The editor page named by a location hash ("#outputs2"), or the fallback when no page of that name exists, so
 * back and forward land on a known page.
 */
export function pageFor(hash, pages, fallback = 'gain') {
    const page = String(hash ?? '').replace(/^#/, '');
    return pages.includes(page) ? page : fallback;
}
