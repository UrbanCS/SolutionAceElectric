<?php
declare(strict_types=1);
global $private, $config, $sandbox;
$private = dirname(__DIR__,2).'/ace-billing';
$config = is_file("$private/config.php") ? require "$private/config.php" : [];
$sandbox = ($config['environment'] ?? '') === 'sandbox';
function esc($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); }
function go(string $url): never { header("Location: $url",true,303); exit; }
function responseBody(string $url,array $headers,?string $body=null): string {
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>25,CURLOPT_HTTPHEADER=>$headers]);
    if ($body!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,$body);
    $result=curl_exec($ch);
    $status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    if ($status<200 || $status>=300 || !is_string($result)) throw new RuntimeException("Service unavailable");
    return $result;
}
function request(string $url,array $headers,?string $body=null): array {
    return json_decode(responseBody($url,$headers,$body),true,512,JSON_THROW_ON_ERROR);
}
function token(array $fields): array {
    global $config;
    return request('https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer',[
        'Authorization: Basic '.base64_encode($config['id'].':'.$config['secret']),
        'Accept: application/json','Content-Type: application/x-www-form-urlencoded'
    ],http_build_query($fields));
}
require_once __DIR__.'/connection.php';
function companyUrl(string $path): string {
    global $sandbox,$config;
    $host=$sandbox?'sandbox-quickbooks.api.intuit.com':'quickbooks.api.intuit.com';
    return 'https://'.$host.'/v3/company/'.rawurlencode($config['realm']).'/'.$path;
}
function api(string $path,?string $body=null,string $contentType='application/json'): array {
    return request(companyUrl($path),[
        'Authorization: Bearer '.companyToken(),'Accept: application/json','Content-Type: '.$contentType
    ],$body);
}
function records(string $entity,int $page=1): array {
    $offset=1+($page-1)*50;
    $order=in_array($entity,['Invoice','Estimate','PurchaseOrder'],true)?' ORDERBY TxnDate DESC':'';
    $result=api('query?query='.rawurlencode("SELECT * FROM $entity$order STARTPOSITION $offset MAXRESULTS 50"));
    return $result['QueryResponse'][$entity] ?? [];
}
function catalog(string $entity, bool $includeInactive = false): array {
    if (!in_array($entity, ['Item', 'Customer', 'TaxCode'], true)) throw new LogicException();
    $where = $includeInactive && $entity === 'Customer' ? ' WHERE Active IN (true, false)' : '';
    $all = [];
    for ($offset = 1; ; $offset += 1000) {
        $order = $entity === 'TaxCode' ? '' : ' ORDERBY Id';
        $query = "SELECT * FROM $entity$where$order STARTPOSITION $offset MAXRESULTS 1000";
        $rows = api('query?query='.rawurlencode($query))['QueryResponse'][$entity] ?? [];
        foreach ($rows as $row) $all[$row['Id']] = $row;
        if (count($rows) < 1000) return $all;
    }
}
function id($value): string {
    if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,19}$/D',$value)) throw new RuntimeException();
    return $value;
}
function money($amount): string { return number_format((float)$amount,2,'.',','); }

function billingHeader(): void {
    ?>
<header class="billing-header"><div class="billing-brand">
    <a href="/"><img src="/templates/webaction_ace/assets/logo-header.png" width="319" height="113" alt="Ace Electric Inc. home"></a>
    <a class="billing-home" href="/billing/">Billing</a>
</div></header>
    <?php
}

function pagination(?string $previous, ?string $next): void {
    if ($previous === null && $next === null) return;
    echo '<nav class="pagination" aria-label="Pagination">';
    if ($previous !== null) echo '<a rel="prev" href="'.esc($previous).'">Previous</a>';
    if ($next !== null) echo '<a rel="next" href="'.esc($next).'">Next</a>';
    echo '</nav>';
}
