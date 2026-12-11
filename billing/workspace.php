<?php
declare(strict_types=1);

function workspaceNavigation(string $action, string $entity, bool $admin): void {
    $section = match ($action) {
        '', 'new', 'view' => $entity,
        'job' => 'jobs',
        'review-price' => 'purchases',
        default => $action,
    };
    $primary = [
        'Invoice' => ['Invoices', './'],
        'Estimate' => ['Estimates', '?type=Estimate'],
        'clients' => ['Clients', '?a=clients'],
    ];
    $more = [
        'prices' => ['Inventory & prices', '?a=prices'],
        'jobs' => ['Jobs in progress', '?a=jobs'],
        'purchases' => ['Purchase orders', '?a=purchases'],
        'calculator' => ['Calculator', '?a=calculator'],
    ];
    if ($admin) $more['access'] = ['Billing access', '?a=access'];

    $links = static function (array $items) use ($section, $action): void {
        foreach ($items as $key => [$label, $href]) {
            $current = '';
            if ($section === $key) {
                $current = in_array($action, ['new', 'view', 'job', 'review-price'], true)
                    ? ' aria-current="location"' : ' aria-current="page"';
            }
            echo '<a href="'.esc($href).'"'.$current.'>'.esc($label).'</a>';
        }
    };
    ?>
    <nav class="workspace-nav" aria-label="Billing workspace">
        <?php $links($primary); ?>
        <details class="workspace-more">
            <summary>More</summary>
            <div class="workspace-menu">
                <?php $links($more); ?>
                <form method="post" action="?a=logout"><?=formToken()?><button>Sign out</button></form>
            </div>
        </details>
    </nav>
    <?php
}

function billable(array $item): bool {
    return ($item['Active'] ?? false) && in_array($item['Type'] ?? '', ['Inventory', 'NonInventory', 'Service'], true);
}

function catalogTextKey(string $text): string {
    // Keep French names searchable on hosts both with and without PHP intl.
    $text = strtr($text, [
        'À'=>'a','Â'=>'a','Ä'=>'a','à'=>'a','â'=>'a','ä'=>'a','Ç'=>'c','ç'=>'c',
        'É'=>'e','È'=>'e','Ê'=>'e','Ë'=>'e','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
        'Î'=>'i','Ï'=>'i','î'=>'i','ï'=>'i','Ô'=>'o','Ö'=>'o','ô'=>'o','ö'=>'o',
        'Ù'=>'u','Û'=>'u','Ü'=>'u','ù'=>'u','û'=>'u','ü'=>'u','Ÿ'=>'y','ÿ'=>'y',
        'Œ'=>'oe','œ'=>'oe','Æ'=>'ae','æ'=>'ae','’'=>"'",
    ]);
    $text = preg_replace('/\p{Mn}+/u', '', trim($text)) ?? $text;
    return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
}

function alphabeticalCatalog(array $rows, string $field): array {
    $keys = [];
    foreach ($rows as $id => $row) $keys[$id] = catalogTextKey($row[$field] ?? $row['Name'] ?? '');
    asort($keys, SORT_NATURAL | SORT_FLAG_CASE);
    $sorted = [];
    foreach ($keys as $id => $name) $sorted[$id] = $rows[$id];
    return $sorted;
}

function clientDirectory(array $customers, bool $includeInactive): void {
    $query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    $needle = catalogTextKey($query);
    $matches = [];
    foreach ($customers as $id => $customer) {
        $names = [$customer['DisplayName'] ?? '', $customer['CompanyName'] ?? '',
            trim(($customer['GivenName'] ?? '').' '.($customer['FamilyName'] ?? ''))];
        if ($needle === '' || str_contains(catalogTextKey(implode(' ', $names)), $needle)) {
            $matches[$id] = $customer;
        }
    }
    $matches = alphabeticalCatalog($matches, 'DisplayName');
    ?>
    <form class="no-print" method="get" role="search" aria-label="Client directory">
        <input type="hidden" name="a" value="clients">
        <label>Find a client <input type="search" name="q" value="<?=esc($query)?>" placeholder="Client or company name"></label>
        <div class="actions">
            <label><input type="checkbox" name="inactive" value="1" <?=$includeInactive ? 'checked' : ''?>> Include inactive clients</label>
            <button>Search</button>
            <?php if ($query !== '' || $includeInactive) { ?><a href="?a=clients">Reset</a><?php } ?>
        </div>
    </form>
    <?php if (!$matches) { ?><p>No clients found.</p><?php return; } ?>
    <p><?=count($matches)?> <?=count($matches) === 1 ? 'client' : 'clients'?></p>
    <ul class="client-directory"><?php foreach ($matches as $customer) { ?>
        <li><?=esc($customer['DisplayName'])?><?=($customer['Active'] ?? true) ? '' : ' (inactive)'?></li>
    <?php } ?></ul>
    <?php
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
        if ($tax === '' && !empty($line['tax'])) {
            $code = api('taxcode/'.id($line['tax']))['TaxCode'];
            if (empty($code['Active'])) throw new DomainException('Choose an active sales tax code.');
            $tax = $code['Id'];
        }
        if ($tax === '') throw new DomainException('Choose the applicable sales tax code for this item.');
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
    if (!$sandbox && isset($config['realm'])) {
        $installed = $private.'/legacy-'.hash('sha256', $config['realm']).'.json';
        if (is_file($installed)) return array_flip(json_decode(file_get_contents($installed), true, 512, JSON_THROW_ON_ERROR));
    }
    // The reviewed map belongs to one specific company, never to a sandbox or another tenant.
    if ($sandbox || !isset($config['legacy_realm']) || $config['legacy_realm'] !== $config['realm']) return [];
    $file = $private.'/legacy-items.json';
    if (!is_file($file)) return [];
    return array_flip(json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
}

function customDocumentNumbers(): bool {
    $setting = api('preferences')['Preferences']['SalesFormsPrefs']['CustomTxnNumbers'] ?? null;
    if (!is_bool($setting)) throw new RuntimeException('QuickBooks numbering preferences are unavailable.');
    return $setting;
}

function documentNumberField(string $entity): string {
    if (!customDocumentNumbers()) return '';
    return '<label>'.$entity.' number <input name="document_number" maxlength="21" required></label>';
}

function documentForm(string $entity, string $key, array $items, array $customers, ?array $job = null, array $taxCodes = []): void {
    global $config;
    $aliases = legacyNumbers();
    $isJob = $job !== null;
    $action = $isJob ? '?a=save-job&id='.$job['id'] : '?a=create&type='.$entity;
    ?>
    <h1><?= $isJob ? 'Job in progress' : 'New '.esc(strtolower($entity)) ?></h1>
    <form method="post" action="<?=esc($action)?>" id="document-form" data-estimate="<?=$entity === 'Estimate' ? '1' : '0'?>">
        <?=formToken()?><input type="hidden" name="key" value="<?=esc($key)?>">
          <?= $isJob ? '' : documentNumberField($entity) ?>
        <label>Client <select name="customer" required><option value="">Choose a client</option>
            <?php foreach (alphabeticalCatalog($customers, 'DisplayName') as $customer) { ?><option value="<?=esc($customer['Id'])?>" <?=($job['customer'] ?? '') === $customer['Id'] ? 'selected' : ''?>><?=esc($customer['DisplayName'])?></option><?php } ?>
        </select></label>
        <label>Job description <input name="job" maxlength="1000" value="<?=esc($job['note'] ?? '')?>" placeholder="Work performed or quoted" <?=$isJob ? 'required' : ''?>></label>
        <?php if ($isJob) { ?><input type="hidden" name="revision" value="<?=esc($job['revision'])?>"><?php } ?>
        <section><h2>Materials and services</h2>
            <label>Find an item <input id="find-item" type="search" placeholder="Item number, SKU or description" autocomplete="off"></label>
            <select id="item-matches" size="5" aria-label="Matching items"></select>
            <button type="button" id="add-item">Add selected item</button>
            <output id="line-status" role="status"></output>
            <div id="document-lines"></div>
        </section>
        <noscript>Enable JavaScript to select items, or enter the document directly in QuickBooks.</noscript>
        <output id="document-subtotal"></output>
        <button id="create-document" <?=$isJob ? '' : 'disabled'?>><?=$isJob ? 'Save job' : 'Create '.esc(strtolower($entity))?></button>
    </form>
    <template id="item-data"><?php foreach (alphabeticalCatalog($items, 'FullyQualifiedName') as $item) {
        if (!billable($item)) continue;
        $name = $item['FullyQualifiedName'] ?? $item['Name'];
        ?><option value="<?=esc($item['Id'])?>" data-legacy="<?=esc($aliases[$name] ?? '')?>" data-code="<?=esc($item['Sku'] ?? '')?>" data-price="<?=esc(empty($item['SalesTaxIncluded']) ? ($item['UnitPrice'] ?? '') : '')?>" data-cost="<?=esc(empty($item['PurchaseTaxIncluded']) ? ($item['PurchaseCost'] ?? '') : '')?>" data-tax="<?=esc($item['SalesTaxCodeRef']['value'] ?? $config['sales_tax_code'] ?? '')?>" data-name="<?=esc($name)?>"><?=esc($item['Description'] ?? '')?></option><?php
    } ?></template>
    <template id="tax-options"><option value="">Choose tax code</option><?php foreach ($taxCodes as $code) if (!empty($code['Active'])) { ?><option value="<?=esc($code['Id'])?>"><?=esc($code['Name'])?></option><?php } ?></template>
    <?php if ($isJob) { ?><template id="saved-lines" data-rows="<?=esc(json_encode($job['lines'], JSON_THROW_ON_ERROR))?>"></template><?php } ?>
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
      <td><?=esc($description)?>
      <?php if (!empty($item['PrefVendorRef']['name'])) echo '<br>Supplier: '.esc($item['PrefVendorRef']['name']); ?>
      <?php if (!empty($item['PurchaseDesc']) && $item['PurchaseDesc'] !== $description) echo '<br>'.esc($item['PurchaseDesc']); ?>
      </td><td><?=esc($item['QtyOnHand'] ?? '—')?><?php if (isset($item['ReorderPoint'])) echo '<br>Reorder at '.esc($item['ReorderPoint']); ?></td>
      <td><?=isset($item['PurchaseCost']) ? money($item['PurchaseCost']) : '—'?></td>
      <td><?=isset($item['UnitPrice']) ? money($item['UnitPrice']) : '—'?></td></tr>
    <?php } ?></tbody></table></div>
    <div class="page-actions"><?php
        $url = fn(int $n) => '?'.http_build_query(['a'=>'prices','q'=>$query,'page'=>$n]);
        pagination($page > 1 ? $url($page-1) : null, $page < $pages ? $url($page+1) : null);
    ?><button type="button" data-print>Print this page</button></div><?php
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
