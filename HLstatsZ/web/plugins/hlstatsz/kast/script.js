document.getElementById('kast-ladder')?.addEventListener('fetch:loaded', (e) => {
    const sorted = new URL(e.detail.url, location.href).searchParams;
    document.querySelectorAll('.kast-periods a').forEach((a) => {
        const url = new URL(a.href, location.href);
        for (const key of ['sort', 'sortorder']) {
            if (sorted.has(key)) {
                url.searchParams.set(key, sorted.get(key));
            } else {
                url.searchParams.delete(key);
            }
        }
        a.href = url.href;
    });
});
