<?php
declare(strict_types=1);
ini_set('display_errors','0');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Cache-Control: no-store, no-cache');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
session_name('AceBilling');
session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Lax','cookie_path'=>'/billing/','use_strict_mode'=>true]);
$private = dirname(__DIR__,2).'/ace-billing';
$config = is_file("$private/config.php") ? require "$private/config.php" : [];
$sandbox = ($config['environment'] ?? '') === 'sandbox';
$action = $_GET['a'] ?? '';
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
function api(string $path,?string $body=null): array {
    return request(companyUrl($path),[
        'Authorization: Bearer '.companyToken(),'Accept: application/json','Content-Type: application/json'
    ],$body);
}
function records(string $entity,int $page=1): array {
    $offset=1+($page-1)*50;
    $order=in_array($entity,['Invoice','Estimate'],true)?' ORDERBY TxnDate DESC':'';
    $result=api('query?query='.rawurlencode("SELECT * FROM $entity$order STARTPOSITION $offset MAXRESULTS 50"));
    return $result['QueryResponse'][$entity] ?? [];
}
function catalog(string $entity): array {
    if (!in_array($entity, ['Item', 'Customer'], true)) throw new LogicException();
    $all = [];
    for ($offset = 1; ; $offset += 1000) {
        $query = "SELECT * FROM $entity ORDERBY Id STARTPOSITION $offset MAXRESULTS 1000";
        $rows = api('query?query='.rawurlencode($query))['QueryResponse'][$entity] ?? [];
        foreach ($rows as $row) $all[$row['Id']] = $row;
        if (count($rows) < 1000) return $all;
    }
}
function id($value): string {
    if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,19}$/D',$value)) throw new RuntimeException();
    return $value;
}
function formToken(): string {
    return '<input type="hidden" name="csrf" value="'.esc($_SESSION['csrf']).'">';
}
function money($amount): string { return number_format((float)$amount,2,'.',','); }
require_once __DIR__.'/workspace.php';
$staff=isset($_SESSION['email']) && in_array($_SESSION['email'],$config['employees'] ?? [],true) && ($_SESSION['until'] ?? 0)>time();
$staff = $staff && hash_equals(connectionContext(), $_SESSION['company'] ?? '');
ob_start();
try {
    if ($_SERVER['REQUEST_METHOD']==='POST' && (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'],$_POST['csrf'] ?? ''))) throw new RuntimeException();
    if ($config && in_array($action,['login','connect'],true)) {
        $_SESSION['state']=bin2hex(random_bytes(32));
        $_SESSION['flow']=$action;
        $_SESSION['after_login'] = $action === 'login' && ($_GET['next'] ?? '') === 'disconnect' ? '?a=disconnect' : './';
        go('https://appcenter.intuit.com/connect/oauth2?'.http_build_query(['client_id'=>$config['id'],'redirect_uri'=>$config['callback'],'response_type'=>'code','scope'=>$action==='connect'?'openid email com.intuit.quickbooks.accounting':'openid email','state'=>$_SESSION['state']]));
    }
    if ($config && $action==='callback') {
        $state=$_SESSION['state'] ?? null;
        $flow=$_SESSION['flow'] ?? '';
        unset($_SESSION['state'],$_SESSION['flow']);
        if (!$state || !hash_equals($state,$_GET['state'] ?? '')) throw new RuntimeException();
        $data=token(['grant_type'=>'authorization_code','code'=>$_GET['code'] ?? '','redirect_uri'=>$config['callback']]);
        $identity=request('https://'.($sandbox?'sandbox-':'').'accounts.platform.intuit.com/v1/openid_connect/userinfo',['Authorization: Bearer '.$data['access_token'],'Accept: application/json']);
        $email=strtolower($identity['email'] ?? '');
        if (!filter_var($identity['emailVerified'] ?? $identity['email_verified'] ?? false,FILTER_VALIDATE_BOOLEAN) || !in_array($email,$config['employees'],true)) throw new RuntimeException();
        if ($flow==='connect') {
            if ($email!==$config['admin'] || ($_GET['realmId'] ?? '')!==$config['realm']) throw new RuntimeException();
            companyToken($data);
        }
        $returnTo = $_SESSION['after_login'] ?? './';
        session_regenerate_id(true);
        $_SESSION=['email'=>$email,'company'=>connectionContext(),'until'=>time()+3600,'csrf'=>bin2hex(random_bytes(32))];
        go($returnTo);
    }
    if ($action === 'callback-error') throw new DomainException('QuickBooks sign-in could not be completed. Verify your company and account, then try again.');
    if ($action === 'disconnect') {
        echo '<h1>Disconnect QuickBooks</h1>';
        if (!$config || !is_file($private.'/connection.json')) {
            echo '<p>Billing has no active company connection.</p>';
        } elseif (!$staff) {
            echo '<a class="button" href="?a=login&amp;next=disconnect">Sign in as the company administrator</a>';
        } elseif ($_SESSION['email'] !== $config['admin']) {
            http_response_code(403);
            echo '<p>Only the company administrator can disconnect QuickBooks.</p>';
        } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
            disconnectCompany();
            $_SESSION = [];
            session_destroy();
            go('?a=disconnect');
        } else {
            echo '<p>Disconnecting stops QuickBooks access for all employees using Billing. Your documents stay in QuickBooks.</p><form method="post" action="?a=disconnect">'.formToken().'<button>Disconnect company</button></form>';
        }
        echo '<p><a href="./">Back to Billing</a></p>';
    } elseif (!$staff && $action === 'calculator') {
        echo '<a class="no-print" href="./">Back to Billing</a>';
        calculator();
    } elseif (!$staff) { ?>
<h1>Billing</h1><section><h2>View or pay your invoice</h2><p>Open the invoice email from Ace Electric and select the link to view your balance. Available payment methods appear on your invoice.</p><a href="/index.php/contact">Request a copy from Ace Electric</a></section>
<section><h2>Employee access</h2><p>Use your own Intuit account to open the Ace Electric workspace.</p><a class="button" href="<?= $config?'?a=login':'https://qbo.intuit.com/' ?>">Sign in with QuickBooks</a><?php if (!$config) { ?><details><summary>QuickBooks shortcuts</summary><div class="shortcuts"><a href="https://qbo.intuit.com/app/invoices">Invoices</a><a href="https://qbo.intuit.com/app/estimates">Estimates</a><a href="https://qbo.intuit.com/app/projects-list">Jobs in progress</a><a href="https://qbo.intuit.com/app/items">Inventory</a><a href="https://qbo.intuit.com/app/customers">Clients</a><a href="?a=calculator">Calculator</a></div></details><?php } ?></section>
<?php } else {
    $entity=($_GET['type'] ?? '')==='Estimate'?'Estimate':'Invoice';
    $kind=strtolower($entity);
    if ($action === 'pdf' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $docId = id($_GET['id'] ?? '');
        $pdf = responseBody(companyUrl("$kind/$docId/pdf"), ['Authorization: Bearer '.companyToken(), 'Accept: application/pdf']);
        if (!str_starts_with($pdf, '%PDF-')) throw new RuntimeException();
        ob_end_clean();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="'.$kind.'-'.$docId.'.pdf"');
        echo $pdf;
        exit;
    }
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if ($action==='logout') { $_SESSION=[]; session_destroy(); go('./'); }
        $key=$_POST['key'] ?? '';
        if (!preg_match('/^[a-f0-9]{32}$/D',$key) || !isset($_SESSION['forms'][$key]) || $_SESSION['forms'][$key]!==[$action,$entity,$_GET['id'] ?? '']) throw new RuntimeException();
        if ($action==='send') {
            $docId=id($_GET['id'] ?? '');
            $doc=api("$kind/$docId")[$entity];
            if (!filter_var($doc['BillEmail']['Address'] ?? '',FILTER_VALIDATE_EMAIL)) throw new RuntimeException();
            api("$kind/$docId/send?requestid=$key",'');
        } elseif ($action==='create') {
            $customer=api('customer/'.id($_POST['customer'] ?? ''))['Customer'];
            $lines = salesLines($_POST['lines'] ?? [], $config);
            $body=['CustomerRef'=>['value'=>$customer['Id']],'Line'=>$lines,'GlobalTaxCalculation'=>'TaxExcluded'];
            $note = trim($_POST['job'] ?? '');
            if (strlen($note) > 1000) throw new DomainException('Shorten the job description to 1,000 characters.');
            if ($note !== '') $body['CustomerMemo'] = ['value'=>$note];
            foreach (['PrimaryEmailAddr'=>'BillEmail','CurrencyRef'=>'CurrencyRef'] as $from=>$to) if (isset($customer[$from])) $body[$to]=$customer[$from];
            if ($kind==='invoice' && ($config['card_payments'] ?? false)) $body['AllowOnlineCreditCardPayment']=true;
            $payload = json_encode($body, JSON_THROW_ON_ERROR);
            $digest = hash('sha256', $payload);
            if (isset($_SESSION['pending'][$key]) && $_SESSION['pending'][$key] !== $digest) {
                throw new DomainException('This submission has changed. Check the document history before starting a new document.');
            }
            $_SESSION['pending'][$key] = $digest;
            $doc=api("$kind?requestid=$key",$payload)[$entity];
            $docId=id($doc['Id']);
        } else throw new RuntimeException();
        unset($_SESSION['forms'][$key], $_SESSION['pending'][$key]);
        go('?a=view&type='.$entity.'&id='.$docId);
    }
    ?><nav aria-label="Billing workspace"><a href="./">Invoices</a><a href="?type=Estimate">Estimates</a><a href="?a=clients">Clients</a><a href="?a=prices">Inventory &amp; prices</a><a href="https://qbo.intuit.com/app/projects-list">Jobs in progress</a><a href="?a=calculator">Calculator</a><form method="post" action="?a=logout"><?=formToken()?><button>Sign out</button></form></nav><?php
    if ($action==='new' || $action==='view') {
        $key=bin2hex(random_bytes(16));
        $_SESSION['forms']=array_slice($_SESSION['forms'] ?? [],-19,null,true);
        $_SESSION['pending']=array_intersect_key($_SESSION['pending'] ?? [],$_SESSION['forms']);
        $_SESSION['forms'][$key]=[$action==='new'?'create':'send',$entity,$_GET['id'] ?? ''];
    }
    if ($action === 'calculator') {
        calculator();
    } elseif ($action === 'prices') {
        inventoryPage(catalog('Item'));
    } elseif ($action === 'new') {
        documentForm($entity, $key, catalog('Item'), catalog('Customer'));
    } elseif ($action==='view') {
        $docId=id($_GET['id'] ?? '');
        $doc=api("$kind/$docId")[$entity]; ?>
<h1><?=$entity?> <?=esc($doc['DocNumber'] ?? $docId)?></h1><p><?=esc($doc['CustomerRef']['name'])?> · <?=esc($doc['TxnDate'])?></p><ul><?php foreach ($doc['Line'] as $line) { if ($line['DetailType']!=='SalesItemLineDetail') continue; ?><li><?=esc($line['Description'] ?? $line['SalesItemLineDetail']['ItemRef']['name'] ?? '')?> · <?=money($line['Amount'])?></li><?php } ?></ul><p>Total <?=money($doc['TotalAmt'])?> <?=esc($doc['CurrencyRef']['value'] ?? '')?></p><?php if (isset($doc['Balance'])) { ?><p>Balance <?=money($doc['Balance'])?></p><?php } if (!empty($doc['BillEmail']['Address'])) { ?><form method="post" action="?a=send&amp;type=<?=$entity?>&amp;id=<?=$docId?>"><?=formToken()?><input type="hidden" name="key" value="<?=$key?>"><button>Send to <?=esc($doc['BillEmail']['Address'])?></button></form><?php }
        echo '<a class="button no-print" href="?a=pdf&amp;type='.$entity.'&amp;id='.$docId.'">Download PDF to print</a>';
        if (!empty($doc['CustomerMemo']['value'])) echo '<p>'.esc($doc['CustomerMemo']['value']).'</p>';
    } else {
        $list=match($action){'clients'=>'Customer','prices'=>'Item',default=>$entity};
        $page=max(1,min(100000,(int)($_GET['page'] ?? 1)));
        $rows=records($list,$page);
        ?><h1><?=esc(match($list){'Customer'=>'Clients','Item'=>'Price list',default=>$entity.'s'})?></h1><?php if ($list===$entity) { ?><a class="button" href="?a=new&amp;type=<?=$entity?>">New <?=$kind?></a><?php } ?><ul><?php foreach ($rows as $row) { ?><li><?php if ($list==='Customer') echo esc($row['DisplayName']); elseif ($list==='Item') echo esc($row['FullyQualifiedName']).' · '.money($row['UnitPrice'] ?? 0); else { ?><a href="?a=view&amp;type=<?=$entity?>&amp;id=<?=esc($row['Id'])?>"><?=esc($row['DocNumber'] ?? $row['Id'])?> · <?=esc($row['CustomerRef']['name'] ?? '')?></a> · <?=esc($row['TxnDate'])?> · <?=money($row['TotalAmt'])?><?php } ?></li><?php } ?></ul><?php if (!$rows) echo '<p>No records on this page.</p>';
        foreach (['Previous'=>$page-1,'Next'=>$page+1] as $label=>$target) if ($target>0 && ($target<$page || count($rows)===50)) echo '<a href="?'.esc(http_build_query(['a'=>$action,'type'=>$entity,'page'=>$target])).'">'.$label.'</a> ';
    }
}
} catch (Throwable $e) {
    ob_clean();
    if ($action === 'callback') go('?a=callback-error');
    http_response_code(400);
    echo '<h1>Billing request unavailable</h1><p>'.($e instanceof DomainException ? esc($e->getMessage()) : 'Check your access and the information entered. If you submitted a document, check its history before trying again.').'</p><a href="./">Return to billing</a>';
}
$content=ob_get_clean();
?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Billing | Ace Electric Inc.</title><link rel="stylesheet" href="billing.css?v=<?=filemtime(__DIR__.'/billing.css')?>"><script defer src="workspace.js?v=<?=filemtime(__DIR__.'/workspace.js')?>"></script><header><a href="/">Ace Electric Inc.</a></header><main><?=$content?>
<footer class="no-print"><nav aria-label="Billing information">
    <a href="privacy.html">Privacy notice</a>
    <a href="terms.html">Terms of use</a>
    <a href="mailto:gaetan@aceelectric.ca">Billing support</a>
</nav></footer>
</main></html>
