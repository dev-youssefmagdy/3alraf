import TomSelect from 'tom-select';

// Arabic is typed in more ways than a list spells it (مدينة / مدينه, أبو / ابو, حدائق / حداءق, 15 / ١٥): a select with data-fold finds all of them.
const fold = (s) => s.toLowerCase().replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي').replace(/[ؤئء]/g, '').replace(/[٠-٩]/g, (d) => d.charCodeAt(0) - 0x660);
const foldScore = (query) => {
    const words = fold(query).split(' ').filter(Boolean);
    return (option) => (words.every((w) => fold(option.text).includes(w)) ? 1 : 0);
};

// Any <select data-search> becomes a searchable dropdown. The native <select> stays the source of truth
// (value + "change" event), so forms and existing scripts keep working unchanged.
const init = (root = document) => {
    root.querySelectorAll('select[data-search]:not(.tomselected)').forEach((el) => {
        new TomSelect(el, {
            allowEmptyOption: true,
            maxOptions: null,
            create: false,
            ...(el.hasAttribute('data-fold') && { score: foldScore }),
            controlInput: '<input>',
            plugins: el.multiple ? ['remove_button'] : [],
            render: { no_results: () => `<div class="no-results">${document.documentElement.lang === 'ar' ? 'لا توجد نتائج' : 'No results'}</div>` },
        });
    });
};

document.addEventListener('DOMContentLoaded', () => init());
window.initSearchSelect = init;
