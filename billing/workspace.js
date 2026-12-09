'use strict';

const one = selector => document.querySelector(selector);
const cents = value => Math.round((value + Number.EPSILON) * 100) / 100;

const moreTools = one('.workspace-more');
if (moreTools) {
    document.addEventListener('click', event => {
        if (moreTools.open && !moreTools.contains(event.target)) moreTools.open = false;
    });
    moreTools.addEventListener('focusout', event => {
        if (event.relatedTarget && !moreTools.contains(event.relatedTarget)) moreTools.open = false;
    });
    moreTools.addEventListener('keydown', event => {
        if (event.key === 'Escape' && moreTools.open) {
            moreTools.open = false;
            moreTools.querySelector('summary').focus();
        }
    });
}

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
        legacy: option.dataset.legacy, cost: option.dataset.cost, tax: option.dataset.tax, description: option.textContent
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
    const saved = one('#saved-lines');
    function subtotal() {
        const amounts = Array.from(lines.querySelectorAll('fieldset'), row => {
            const [quantity, rate] = row.querySelectorAll('input[type=number]');
            return cents(quantity.valueAsNumber * rate.valueAsNumber);
        });
        one('#document-subtotal').textContent = amounts.length && amounts.every(Number.isFinite)
            ? 'Subtotal before tax: ' + amounts.reduce((a, b) => a + b, 0).toFixed(2) : '';
    }
    function addLine(item, initial) {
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
        function field(label, key, value, min, max, parent = row) {
            const wrapper = document.createElement('label');
            wrapper.textContent = label;
            const input = document.createElement('input');
            Object.assign(input, {type: 'number', min, max, step: '0.00001', value, required: !!key});
            if (key) input.name = prefix + '[' + key + ']';
            wrapper.append(input);
            parent.append(wrapper);
            return input;
        }
        const qty = field('Quantity', 'quantity', initial?.quantity ?? '1', '0.00001', '99999.99999');
        const rate = field('Unit price before tax', 'rate', initial?.rate ?? item.price, '0', '9999999.99999');
        if (!item.tax) {
            const taxLabel = document.createElement('label');
            taxLabel.textContent = 'Sales tax';
            const tax = document.createElement('select');
            tax.name = prefix + '[tax]';
            tax.required = !saved;
            tax.append(one('#tax-options').content.cloneNode(true));
            tax.value = initial?.tax ?? '';
            taxLabel.append(tax);
            row.append(taxLabel);
        }
        function tool(title) {
            const details = document.createElement('details');
            const summary = document.createElement('summary');
            summary.textContent = title;
            details.append(summary);
            row.append(details);
            return details;
        }
        function command(parent, title, apply) {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = title;
            button.addEventListener('click', apply);
            parent.append(button);
        }
        const conversion = tool('Convert wire length');
        const length = field('Measured length', '', '', '0.00001', '9999999', conversion);
        const direction = document.createElement('select');
        direction.setAttribute('aria-label', 'Wire conversion');
        direction.add(new Option('Feet to metres', 'ft'));
        direction.add(new Option('Metres to feet', 'm'));
        const conversionActions = document.createElement('div');
        conversionActions.className = 'actions';
        conversionActions.append(direction);
        conversion.append(conversionActions);
        command(conversionActions, 'Use converted quantity', () => {
            if (!Number.isFinite(length.valueAsNumber) || !length.reportValidity()) return;
            const result = direction.value === 'ft' ? length.valueAsNumber * 0.3048 : length.valueAsNumber / 0.3048;
            qty.value = String(Number(result.toFixed(5)));
            qty.reportValidity();
            subtotal();
        });
        qty.addEventListener('keydown', event => {
            if (event.code === 'Space') { event.preventDefault(); conversion.open = true; length.focus(); }
        });
        if (one('#document-form').dataset.estimate === '1') {
            const pricing = tool('Calculate unit selling price');
            const cost = field('Unit cost in this estimate’s currency', '', item.cost ?? '', '0', '9999999', pricing);
            const overhead = field('Overhead (%)', '', '0', '0', '1000', pricing);
            const margin = field('Gross margin (%)', '', '0', '0', '99.99', pricing);
            command(pricing, 'Apply price to estimate', () => {
                if (![cost, overhead, margin].every(f => Number.isFinite(f.valueAsNumber) && f.reportValidity())) return;
                rate.value = bidAmounts(cost.valueAsNumber, 0, 0, overhead.valueAsNumber, margin.valueAsNumber, 0).price.toFixed(2);
                rate.reportValidity();
                subtotal();
            });
        }
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.textContent = 'Remove line';
        remove.addEventListener('click', () => {
            row.remove();
            one('#create-document').disabled = !saved && lines.childElementCount === 0;
            subtotal();
            search.focus();
        });
        row.append(remove);
        lines.append(row);
        subtotal();
        one('#create-document').disabled = false;
        search.value = '';
        lookup();
        qty.focus();
        qty.select();
        qty.addEventListener('keydown', event => {
            if (event.key === 'Enter') { event.preventDefault(); search.focus(); }
        });
    }
    function add() {
        const item = items.find(candidate => candidate.id === matches.value);
        if (item) addLine(item);
    }
    search.addEventListener('input', lookup);
    for (const input of [search, matches]) input.addEventListener('keydown', event => {
        if (event.key === 'Enter') { event.preventDefault(); add(); }
    });
    one('#add-item').addEventListener('click', add);
    matches.addEventListener('dblclick', add);
    lines.addEventListener('input', subtotal);
    if (saved) {
        for (const line of JSON.parse(saved.dataset.rows)) {
            const item = items.find(candidate => candidate.id === line.item);
            addLine(item ?? {id:line.item, name:'Unavailable item — remove or replace', price:'', legacy:'', description:''}, line);
        }
        const issue = document.querySelector('form[action*="invoice-job"] button');
        if (issue) {
            const markDirty = () => { issue.disabled = true; issue.textContent = 'Save changes before invoicing'; };
            one('#document-form').addEventListener('input', event => {
                if (event.target.name) markDirty();
            });
            one('#document-form').addEventListener('click', event => {
                if (event.target.closest('#add-item,#document-lines button')) markDirty();
            });
            new MutationObserver(markDirty).observe(lines, {childList:true});
        }
    }
    lookup();
}

for (const button of document.querySelectorAll('[data-print]')) button.addEventListener('click', () => window.print());
if (one('#bid')) {
    for (const area of [one('#bid'), one('#length')]) area.addEventListener('input', updateCalculator);
    updateCalculator();
}
if (one('#document-form')) startEditor();
