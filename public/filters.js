const search = document.querySelector('#search');
if (search) {
    const supplier = document.querySelector('#supplier');
    const sort = document.querySelector('#sort');
    const list = document.querySelector('#products');
    const cards = Array.from(list.children);
    const refresh = () => {
        const words = search.value.toLowerCase().trim().split(/\s+/);
        const direction = Number(sort.value);
        const ordered = direction
            ? [...cards].sort((a, b) => direction * (a.dataset.stock - b.dataset.stock))
            : cards;
        let found = false;
        for (const card of ordered) {
            card.hidden = !words.every(word => card.dataset.search.toLowerCase().includes(word)) ||
                (supplier.value !== '' && supplier.value !== card.dataset.supplier);
            found ||= !card.hidden;
            list.append(card);
        }
        document.querySelector('#no-results').hidden = found;
    };
    search.addEventListener('input', refresh);
    supplier.addEventListener('change', refresh);
    sort.addEventListener('change', refresh);
}
