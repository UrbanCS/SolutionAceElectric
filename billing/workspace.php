<?php
declare(strict_types=1);

function billable(array $item): bool {
    return ($item['Active'] ?? false) && in_array($item['Type'] ?? '', ['Inventory', 'NonInventory', 'Service'], true);
}

function salesLines(array $input, array $config): array {
    if (!$input || count($input) > 100) throw new DomainException('Choose between one and 100 lines.');
    $lines = [];
    $items = [];
    foreach ($input as $line) {
        $itemId = id($line['item'] ?? '');
        $qty = $line['quantity'] ?? '';
        $rate = $line['rate'] ?? '';
        if (!is_string($qty) || !preg_match('/^\d{1,5}(?:\.\d{1,5})?$/D', $qty) || (float)$qty <= 0) {
            throw new DomainException('Enter a positive quantity with up to five decimal places.');
        }
        $item = $items[$itemId] ??= api('item/'.$itemId)['Item'];
        if (!billable($item)) throw new DomainException('This item is no longer available for sale.');
        if ($rate === '') {
            if (!isset($item['UnitPrice']) || !empty($item['SalesTaxIncluded'])) throw new DomainException('Enter the unit price before tax for this line.');
            $rate = (string)$item['UnitPrice'];
        }
        if (!is_string($rate) || !preg_match('/^\d{1,7}(?:\.\d{1,5})?$/D', $rate)) {
            throw new DomainException('Enter a valid unit price with up to five decimal places.');
        }
        $tax = $item['SalesTaxCodeRef']['value'] ?? ($config['sales_tax_code'] ?? '');
        if ($tax === '') throw new DomainException('A sales tax code is required for this item. Check its QuickBooks settings.');
        $lines[] = [
            'DetailType' => 'SalesItemLineDetail',
            'Amount' => round((float)$qty * (float)$rate, 2),
            'Description' => $item['Description'] ?? $item['Name'],
            'SalesItemLineDetail' => [
                'ItemRef' => ['value' => $itemId], 'Qty' => (float)$qty,
                'UnitPrice' => (float)$rate, 'TaxCodeRef' => ['value' => $tax],
            ],
        ];
    }
    return $lines;
}

function legacyNumbers(): array {
    global $private, $config, $sandbox;
    // The reviewed map belongs to one specific company, never to a sandbox or another tenant.
    if ($sandbox || !isset($config['legacy_realm']) || $config['legacy_realm'] !== $config['realm']) return [];
    $file = $private.'/legacy-items.json';
    if (!is_file($file)) return [];
    return array_flip(json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
}

function documentForm(string $entity, string $key, array $items, array $customers): void {
    $aliases = legacyNumbers();
    ?>
    <h1>New <?=esc(strtolower($entity))?></h1>
    <form method="post" action="?a=create&amp;type=<?=esc($entity)?>" id="document-form">
        <?=formToken()?><input type="hidden" name="key" value="<?=esc($key)?>">
        <label>Client <select name="customer" required><option value="">Choose a client</option>
            <?php foreach ($customers as $customer) { ?><option value="<?=esc($customer['Id'])?>"><?=esc($customer['DisplayName'])?></option><?php } ?>
        </select></label>
        <label>Job description <input name="job" maxlength="1000" placeholder="Work performed or quoted"></label>
        <section><h2>Materials and services</h2>
            <label>Find an item <input id="find-item" type="search" placeholder="Item number, SKU or description" autocomplete="off"></label>
            <select id="item-matches" size="5" aria-label="Matching items"></select>
            <button type="button" id="add-item">Add selected item</button>
            <output id="line-status" role="status"></output>
            <div id="document-lines"></div>
        </section>
        <noscript>Enable JavaScript to select items, or enter the document directly in QuickBooks.</noscript>
        <button id="create-document" disabled>Create <?=esc(strtolower($entity))?></button>
    </form>
    <template id="item-data"><?php foreach ($items as $item) {
        if (!billable($item)) continue;
        $name = $item['FullyQualifiedName'] ?? $item['Name'];
        ?><option value="<?=esc($item['Id'])?>" data-legacy="<?=esc($aliases[$name] ?? '')?>" data-code="<?=esc($item['Sku'] ?? '')?>" data-price="<?=esc(empty($item['SalesTaxIncluded']) ? ($item['UnitPrice'] ?? '') : '')?>" data-name="<?=esc($name)?>"><?=esc($item['Description'] ?? '')?></option><?php
    } ?></template>
    <?php
}

function inventoryPage(array $items): void {
    $query = trim((string)($_GET['q'] ?? ''));
    $aliases = legacyNumbers();
    $rows = [];
    foreach ($items as $item) {
        if (!billable($item)) continue;
        $name = $item['FullyQualifiedName'] ?? $item['Name'];
        $values = [$aliases[$name] ?? '', $name, $item['Sku'] ?? '', $item['Description'] ?? ''];
        if ($query === '' || stripos(implode(' ', $values), $query) !== false) $rows[] = [$values, $item];
    }
    $pages = max(1, (int)ceil(count($rows) / 50));
    $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
    ?>
    <h1>Inventory &amp; prices</h1>
    <form class="no-print"><input type="hidden" name="a" value="prices"><label>Find an item
        <input type="search" name="q" value="<?=esc($query)?>" placeholder="Item number, SKU or description"></label><button>Search</button></form>
    <p><?=count($rows)?> items · Page <?=$page?> of <?=$pages?></p>
    <div class="table-wrap"><table><thead><tr><th>Item</th><th>Description</th><th>On hand</th><th>Cost</th><th>Sale price</th></tr></thead><tbody>
    <?php foreach (array_slice($rows, ($page-1)*50, 50) as [[$legacy, $name, $sku, $description], $item]) { ?>
      <tr><td><strong><?=esc($name)?></strong><br><?=esc(implode(' · ', array_filter([$legacy ? '#'.$legacy : '', $sku])))?></td>
      <td><?=esc($description)?></td><td><?=esc($item['QtyOnHand'] ?? '—')?></td>
      <td><?=isset($item['PurchaseCost']) ? money($item['PurchaseCost']) : '—'?></td>
      <td><?=isset($item['UnitPrice']) ? money($item['UnitPrice']) : '—'?></td></tr>
    <?php } ?></tbody></table></div>
    <nav aria-label="Inventory pages"><?php foreach (['Previous'=>$page-1,'Next'=>$page+1] as $label=>$n) {
        if ($n>=1 && $n<=$pages) echo '<a href="?'.esc(http_build_query(['a'=>'prices','q'=>$query,'page'=>$n])).'">'.$label.'</a>';
    } ?></nav><button type="button" data-print>Print this page</button><?php
}

function calculator(): void {
    ?>
    <h1>Calculator</h1>
    <section id="bid"><h2>Bid calculator</h2>
        <label>Materials cost <input data-field="materials" type="number" min="0" step="0.01" value="0"></label>
        <label>Labour hours <input data-field="hours" type="number" min="0" step="0.01" value="0"></label>
        <label>Hourly labour cost <input data-field="hourly" type="number" min="0" step="0.01" value="0"></label>
        <label>Overhead (%) <input data-field="overhead" type="number" min="0" step="0.01" value="0"></label>
        <label>Gross margin (%) <input data-field="margin" type="number" min="0" max="99.99" step="0.01" value="0"></label>
        <label>Sales tax (%) <input data-field="tax" type="number" min="0" step="0.01" value="0"></label>
        <output id="bid-result" aria-live="polite"></output>
    </section>
    <section id="length"><h2>Wire length</h2>
        <label>Length <input id="length-value" type="number" min="0" step="any" value="1"></label>
        <label>Convert <select id="length-unit"><option value="ft">Feet to metres</option><option value="m">Metres to feet</option></select></label>
        <output id="length-result" aria-live="polite"></output>
    </section><button type="button" data-print>Print calculation</button>
    <?php
}
