<?php
declare(strict_types=1);

function purchaseLine(array $order, string $lineId): array {
    foreach ($order['Line'] ?? [] as $line) {
        if ((string)($line['Id'] ?? '') === $lineId && ($line['DetailType'] ?? '') === 'ItemBasedExpenseLineDetail') {
            return $line['ItemBasedExpenseLineDetail'];
        }
    }
    throw new DomainException('This purchase order line is unavailable.');
}

function purchasePage(?string $orderId): void {
    echo '<h1>Purchase orders</h1>';
    if ($orderId === null) {
        $page = max(1,min(100000,(int)($_GET['page'] ?? 1)));
        $orders = records('PurchaseOrder',$page);
        echo '<ul>';
        foreach ($orders as $order) echo '<li><a href="?a=purchases&amp;id='.esc($order['Id']).'">'
            .esc($order['DocNumber'] ?? $order['Id']).' · '.esc($order['VendorRef']['name'] ?? '').'</a> · '.esc($order['TxnDate']).'</li>';
        echo '</ul>';
        if (!$orders) echo '<p>No purchase orders on this page.</p>';
        if ($page > 1) echo '<a href="?a=purchases&amp;page='.($page-1).'">Previous</a> ';
        if (count($orders) === 50) echo '<a href="?a=purchases&amp;page='.($page+1).'">Next</a>';
        return;
    }
    $order = api('purchaseorder/'.id($orderId))['PurchaseOrder'];
    echo '<h2>'.esc($order['DocNumber'] ?? $orderId).' · '.esc($order['VendorRef']['name'] ?? '').'</h2>';
    echo '<p>Recorded unit costs are shown in '.esc($order['CurrencyRef']['value'] ?? 'the company currency').'. Review a line to change a catalogue price.</p><ul>';
    foreach ($order['Line'] ?? [] as $line) {
        $detail = $line['ItemBasedExpenseLineDetail'] ?? [];
        if (!isset($detail['UnitPrice'],$detail['ItemRef']['value'],$line['Id'])) continue;
        echo '<li>'.esc($detail['ItemRef']['name'] ?? $line['Description'] ?? '').' · '.esc($detail['UnitPrice'])
            .' <a href="?a=review-price&amp;id='.esc($orderId).'&amp;line='.esc($line['Id']).'">Review catalogue price</a></li>';
    }
    echo '</ul>';
}

function reviewPurchasePrice(string $orderId, string $lineId, bool $save): void {
    $order = api('purchaseorder/'.id($orderId))['PurchaseOrder'];
    $line = purchaseLine($order, id($lineId));
    $item = api('item/'.id($line['ItemRef']['value']))['Item'];
    if (!billable($item) || !isset($line['UnitPrice'])) throw new DomainException('This item is unavailable.');
    $prefs = api('preferences')['Preferences'];
    $currency = $prefs['CurrencyPrefs']['HomeCurrency']['value'] ?? '';
    if ($save) {
        if ((string)$item['SyncToken'] !== ($_POST['version'] ?? '')) throw new DomainException('The catalogue price has changed. Review the latest values.');
        $update = ['Id'=>$item['Id'], 'SyncToken'=>$item['SyncToken'], 'sparse'=>true];
        foreach (['PurchaseCost'=>'cost','UnitPrice'=>'price'] as $property=>$field) {
            if (empty($_POST['change_'.$field])) continue;
            $v = $_POST[$field] ?? '';
            if (!is_string($v) || !preg_match('/^\d{1,7}(?:\.\d{1,5})?$/D',$v)) throw new DomainException('Enter a valid non-negative unit amount.');
            if ((float)($item[$property] ?? -1) !== (float)$v) $update[$property] = (float)$v;
        }
        if (count($update)>3) api('item?include=donotupdateaccountontxns', json_encode($update, JSON_THROW_ON_ERROR));
        go('?a=purchases&id='.$orderId);
    }
    echo '<h1>Review catalogue price</h1><h2>'.esc($item['FullyQualifiedName'] ?? $item['Name']).'</h2>';
    echo '<p>Purchase order unit cost: '.esc($line['UnitPrice']).' '.esc($order['CurrencyRef']['value'] ?? $currency).'</p>';
    echo '<form method="post">'.formToken().'<input type="hidden" name="version" value="'.esc($item['SyncToken']).'">';
    foreach (['cost'=>['PurchaseCost','Purchase cost'],'price'=>['UnitPrice','Sale price']] as $field=>[$property,$label]) {
        echo '<label><input type="checkbox" name="change_'.$field.'" value="1"> Update '.strtolower($label).'</label>'
            .'<label>'.$label.' '.esc($currency).'<input type="number" name="'.$field.'" min="0" step="0.00001" value="'.esc($item[$property] ?? '').'"></label>';
    }
    echo '<button>Save selected prices</button></form><a href="?a=purchases&amp;id='.esc($orderId).'">Keep current prices</a>';
}
