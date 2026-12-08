'use strict';

const one = selector => document.querySelector(selector);
const cents = value => Math.round((value + Number.EPSILON) * 100) / 100;

function bidAmounts(materials, hours, hourly, overheadRate, marginRate, taxRate) {
    const cost = cents(materials + hours * hourly);
    const overhead = cents(cost * overheadRate / 100);
    const price = cents((cost + overhead) / (1 - marginRate / 100));
    const tax = cents(price * taxRate / 100);
    return {cost, overhead, price, profit: cents(price - cost - overhead), tax, total: cents(price + tax)};
}

function updateCalculator() {
    const inputs = Array.from(document.querySelectorAll('#bid input'));
    const result = one('#bid-result');
    if (inputs.some(input => !input.validity.valid || !Number.isFinite(input.valueAsNumber))) {
        result.textContent = 'Enter a valid number in each field. Gross margin must be below 100%.';
    } else {
        const bid = bidAmounts(...inputs.map(input => input.valueAsNumber));
        const amount = value => value.toLocaleString('en-CA', {style: 'currency', currency: 'CAD'});
        result.textContent = 'Cost ' + amount(bid.cost) + ' · Overhead ' + amount(bid.overhead) +
            ' · Profit ' + amount(bid.profit) + ' · Before tax ' + amount(bid.price) +
            ' · Sales tax ' + amount(bid.tax) + ' · Total ' + amount(bid.total);
    }
    const length = one('#length-value').valueAsNumber;
    const fromFeet = one('#length-unit').value === 'ft';
    one('#length-result').textContent = Number.isFinite(length) && length >= 0
        ? (fromFeet ? length * 0.3048 : length / 0.3048).toFixed(2) + (fromFeet ? ' m' : ' ft')
        : 'Enter a positive length or zero.';
}

function startEditor() {
    const items = Array.from(one('#item-data').content.querySelectorAll('option'), option => ({
        id: option.value, name: option.dataset.name, price: option.dataset.price, code: option.dataset.code,
        legacy: option.dataset.legacy, description: option.textContent
    }));
    const search = one('#find-item');
    const matches = one('#item-matches');
    const lines = one('#document-lines');
    let sequence = 0;
    function lookup() {
        const query = search.value.trim().toLowerCase();
        const isExact = item => query && [item.legacy, item.code, item.name].some(value => value.toLowerCase() === query);
        const exact = items.filter(isExact);
        const partial = items.filter(item => !isExact(item) &&
            [item.legacy, item.code, item.name, item.description].join(' ').toLowerCase().includes(query));
        const found = exact.concat(partial);
        matches.replaceChildren();
        for (const item of found.slice(0, 50)) {
            const label = [item.legacy && '#' + item.legacy, item.name, item.description].filter(Boolean).join(' · ');
            matches.add(new Option(label, item.id));
        }
        if (found.length) matches.selectedIndex = 0;
        one('#line-status').textContent = found.length > 50 ? 'Showing the first 50 matches. Refine your search.' :
            (found.length ? found.length + ' matching items' : 'No matching items');
    }
    function add() {
        const item = items.find(candidate => candidate.id === matches.value);
        if (!item) return;
        if (lines.childElementCount >= 100) {
            one('#line-status').textContent = 'This document already has 100 lines.';
            return;
        }
        const prefix = 'lines[' + sequence++ + ']';
        const row = document.createElement('fieldset');
        const legend = document.createElement('legend');
        legend.textContent = item.name + (item.description ? ' · ' + item.description : '');
        const itemId = document.createElement('input');
        itemId.type = 'hidden';
        itemId.name = prefix + '[item]';
        itemId.value = item.id;
        row.append(legend, itemId);
        function field(label, key, value, min, max) {
            const wrapper = document.createElement('label');
            wrapper.textContent = label;
            const input = document.createElement('input');
            Object.assign(input, {type: 'number', name: prefix + '[' + key + ']', min, max, step: '0.00001', value, required: true});
            wrapper.append(input);
            row.append(wrapper);
            return input;
        }
        const qty = field('Quantity', 'quantity', '1', '0.00001', '99999.99999');
        field('Unit price before tax', 'rate', item.price, '0', '9999999.99999');
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.textContent = 'Remove line';
        remove.addEventListener('click', () => {
            row.remove();
            one('#create-document').disabled = lines.childElementCount === 0;
            search.focus();
        });
        row.append(remove);
        lines.append(row);
        one('#create-document').disabled = false;
        search.value = '';
        lookup();
        qty.focus();
        qty.select();
        qty.addEventListener('keydown', event => {
            if (event.key === 'Enter') { event.preventDefault(); search.focus(); }
        });
    }
    search.addEventListener('input', lookup);
    for (const input of [search, matches]) input.addEventListener('keydown', event => {
        if (event.key === 'Enter') { event.preventDefault(); add(); }
    });
    one('#add-item').addEventListener('click', add);
    matches.addEventListener('dblclick', add);
    lookup();
}

for (const button of document.querySelectorAll('[data-print]')) button.addEventListener('click', () => window.print());
if (one('#bid')) {
    for (const area of [one('#bid'), one('#length')]) area.addEventListener('input', updateCalculator);
    updateCalculator();
}
if (one('#document-form')) startEditor();
