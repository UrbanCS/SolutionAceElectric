<?php
declare(strict_types=1);
ini_set('display_errors','0');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; font-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Cache-Control: no-store, no-cache');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
session_name('AceBilling');
session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Lax','cookie_path'=>'/billing/','use_strict_mode'=>true]);
require_once __DIR__.'/core.php';
$action = $_GET['a'] ?? '';
function formToken(): string {
    return '<input type="hidden" name="csrf" value="'.esc($_SESSION['csrf']).'">';
}
require_once __DIR__.'/workspace.php';
require_once __DIR__.'/access.php';
require_once __DIR__.'/jobs.php';
require_once __DIR__.'/purchases.php';

// Only fixed support codes may leave the callback. Never forward the OAuth response or exception text.
function signInErrorPage(mixed $reference): void {
    $help = [
        'QB-00' => 'Start a new sign-in from Billing. If the problem continues, contact your Billing administrator.',
        'QB-01' => 'Your sign-in session is no longer available. Allow cookies for this site and start again in the same browser.',
        'QB-02' => 'This sign-in does not match your latest request. Close other Billing tabs and start again here.',
        'QB-03' => 'Intuit did not grant permission. Start again and review the permissions in Intuit.',
        'QB-04' => 'Intuit did not complete the sign-in request. Start again from Billing.',
        'QB-05' => 'Billing could not complete authorization with Intuit. Start a new sign-in instead of reopening a previous link.',
        'QB-06' => 'Billing could not retrieve your Intuit profile. Try again in a few minutes.',
        'QB-07' => 'Intuit did not return an email address. Check the email in your Intuit account settings.',
        'QB-08' => 'Intuit did not confirm that your email is verified. Check your email verification in your Intuit account settings.',
        'QB-09' => 'The verified email for this Intuit account does not match an authorized employee. Check your account or contact your Billing administrator.',
        'QB-10' => 'Billing could not check employee access. Contact your Billing administrator.',
        'QB-11' => 'Only the Billing administrator can connect a company. For employee access, use Sign in with QuickBooks.',
        'QB-12' => 'The company selection could not be confirmed. Ask your Billing administrator to check the QuickBooks company.',
        'QB-13' => 'Billing could not save the company connection. Contact your Billing administrator.',
        'QB-14' => 'Billing could not start your secure session. Try again in a few minutes.',
        'QB-15' => 'Intuit did not provide an email verification status. Check your Intuit profile and contact your Billing administrator.',
    ];
    if (!is_string($reference) || !isset($help[$reference])) $reference = 'QB-00';
    http_response_code(400);
    ?>
    <h1>QuickBooks sign-in incomplete</h1>
    <section aria-labelledby="sign-in-code">
        <h2 id="sign-in-code">Support code <?=esc($reference)?></h2>
        <p><?=esc($help[$reference])?></p>
        <p>For help, share only the support code with your Billing administrator. Never share your password or sign-in link.</p>
        <div class="actions"><a class="button" href="?a=login">Sign in with QuickBooks</a><a href="./">Return to Billing</a></div>
    </section>
    <?php
}

function completeIntuitSignIn(): never {
    global $config, $sandbox;
    $state = $_SESSION['state'] ?? null;
    $flow = $_SESSION['flow'] ?? '';
    $returnTo = $_SESSION['after_login'] ?? './';
    unset($_SESSION['state'], $_SESSION['flow'], $_SESSION['after_login']);
    if (!$state || !in_array($flow, ['login','connect'], true)) go('?a=callback-error&ref=QB-01');
    if (!is_string($_GET['state'] ?? null) || !hash_equals($state, $_GET['state'])) go('?a=callback-error&ref=QB-02');
    if (($_GET['error'] ?? null) === 'access_denied') go('?a=callback-error&ref=QB-03');
    if (isset($_GET['error']) || !is_string($_GET['code'] ?? null) || $_GET['code'] === '') go('?a=callback-error&ref=QB-04');

    $stage = 'QB-05';
    try {
        $data = token(['grant_type'=>'authorization_code','code'=>$_GET['code'],'redirect_uri'=>$config['callback']]);
        if (!is_string($data['access_token'] ?? null) || $data['access_token'] === '') go('?a=callback-error&ref=QB-05');
        $stage = 'QB-06';
        $identity = request('https://'.($sandbox?'sandbox-':'').'accounts.platform.intuit.com/v1/openid_connect/userinfo',
            ['Authorization: Bearer '.$data['access_token'],'Accept: application/json']);
        if (!is_string($identity['email'] ?? null) || $identity['email'] === '') go('?a=callback-error&ref=QB-07');
        $email = strtolower($identity['email']);
        $verified = $identity['emailVerified'] ?? $identity['email_verified'] ?? null;
        if ($verified === null) go('?a=callback-error&ref=QB-15');
        if (!filter_var($verified, FILTER_VALIDATE_BOOLEAN)) go('?a=callback-error&ref=QB-08');
        $stage = 'QB-10';
        if (!in_array($email, staffEmails(), true)) go('?a=callback-error&ref=QB-09');
        if ($flow === 'connect') {
            if ($email !== $config['admin']) go('?a=callback-error&ref=QB-11');
            if (($_GET['realmId'] ?? '') !== $config['realm']) go('?a=callback-error&ref=QB-12');
            $stage = 'QB-13';
            companyToken($data);
        }
        $stage = 'QB-14';
        if (!session_regenerate_id(true)) go('?a=callback-error&ref=QB-14');
        $_SESSION = ['email'=>$email,'company'=>connectionContext(),'until'=>time()+3600,'csrf'=>bin2hex(random_bytes(32))];
        go($returnTo);
    } catch (Throwable $e) {
        go('?a=callback-error&ref='.$stage);
    }
}

ob_start();
try {
    if ($_SERVER['REQUEST_METHOD']==='POST' && (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'],$_POST['csrf'] ?? ''))) throw new RuntimeException();
    if ($config && in_array($action,['login','connect'],true)) {
        $_SESSION['state']=bin2hex(random_bytes(32));
        $_SESSION['flow']=$action;
        $_SESSION['after_login'] = $action === 'login' && ($_GET['next'] ?? '') === 'disconnect' ? '?a=disconnect' : './';
        go('https://appcenter.intuit.com/connect/oauth2?'.http_build_query(['client_id'=>$config['id'],'redirect_uri'=>$config['callback'],'response_type'=>'code','scope'=>$action==='connect'?'openid email com.intuit.quickbooks.accounting':'openid email','state'=>$_SESSION['state']]));
    }
    if ($config && $action === 'callback') completeIntuitSignIn();
    $staff = $action !== 'callback-error' && isset($_SESSION['email']) && in_array($_SESSION['email'],staffEmails(),true) && ($_SESSION['until'] ?? 0)>time();
    $staff = $staff && hash_equals(connectionContext(), $_SESSION['company'] ?? '');
    if ($action === 'callback-error') {
        signInErrorPage($_GET['ref'] ?? null);
    } elseif ($action === 'disconnect') {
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
<h1>Billing</h1><section><h2>View or pay your invoice</h2><p>Get a secure link by email to view your invoices, or sign in to Client Zone.</p><div class="actions"><a class="button" href="invoices.php">My invoices</a><a href="/index.php?option=com_users&amp;view=profile&amp;layout=billing">Client Zone sign-in</a><a href="/index.php/contact">Request a copy</a></div></section>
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
    if ($_SERVER['REQUEST_METHOD']==='POST' && in_array($action,['save-job','invoice-job'],true)) go(changeJob($action,$_GET['id'] ?? '',$_POST));
    if ($_SERVER['REQUEST_METHOD']==='POST' && $action==='access') accessPage(true);
    if ($_SERVER['REQUEST_METHOD']==='POST' && $action==='review-price') {
        if ($_SESSION['email'] !== $config['admin']) throw new DomainException('Administrator access is required to change catalogue prices.');
        reviewPurchasePrice($_GET['id'] ?? '',$_GET['line'] ?? '',true);
    }
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if ($action==='logout') { $_SESSION=[]; session_destroy(); go('./'); }
        $key=$_POST['key'] ?? '';
        if (!preg_match('/^[a-f0-9]{32}$/D',$key) || !isset($_SESSION['forms'][$key]) || $_SESSION['forms'][$key]!==[$action,$entity,$_GET['id'] ?? '']) throw new RuntimeException();
        if ($action==='send') {
            $docId=id($_GET['id'] ?? '');
            $doc=api("$kind/$docId")[$entity];
            $recipient = trim($_POST['recipient'] ?? $doc['BillEmail']['Address'] ?? '');
            if (!filter_var($recipient,FILTER_VALIDATE_EMAIL)) throw new DomainException('Enter a valid delivery email.');
            $digest = hash('sha256',$recipient);
            if (isset($_SESSION['pending'][$key]) && $_SESSION['pending'][$key] !== $digest) throw new DomainException('Reopen this document to change the recipient.');
            $_SESSION['pending'][$key] = $digest;
            api("$kind/$docId/send?".http_build_query(['requestid'=>$key,'sendTo'=>$recipient]),'','application/octet-stream');
        } elseif ($action==='create') {
            $body=saleDocument($_POST['customer'] ?? '',$_POST['lines'] ?? [],trim($_POST['job'] ?? ''),$entity,$_POST['document_number'] ?? '');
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
    workspaceNavigation($action, $entity, $_SESSION['email'] === $config['admin']);
    if ($action==='new' || $action==='view') {
        $key=bin2hex(random_bytes(16));
        $_SESSION['forms']=array_slice($_SESSION['forms'] ?? [],-19,null,true);
        $_SESSION['pending']=array_intersect_key($_SESSION['pending'] ?? [],$_SESSION['forms']);
        $_SESSION['forms'][$key]=[$action==='new'?'create':'send',$entity,$_GET['id'] ?? ''];
    }
    if ($action === 'calculator') {
        calculator();
    } elseif ($action === 'jobs') {
        jobsPage();
    } elseif ($action === 'job') {
        jobPage($_GET['id'] ?? null);
    } elseif ($action === 'access') {
        accessPage(false);
    } elseif ($action === 'purchases') {
        purchasePage($_GET['id'] ?? null);
    } elseif ($action === 'review-price') {
        reviewPurchasePrice($_GET['id'] ?? '',$_GET['line'] ?? '',false);
    } elseif ($action === 'prices') {
        inventoryPage(catalog('Item'));
    } elseif ($action === 'new') {
        documentForm($entity, $key, catalog('Item'), catalog('Customer'), null, catalog('TaxCode'));
    } elseif ($action==='view') {
        $docId=id($_GET['id'] ?? '');
        $doc=api("$kind/$docId")[$entity]; ?>
<h1><?=$entity?> <?=esc($doc['DocNumber'] ?? $docId)?></h1><p><?=esc($doc['CustomerRef']['name'])?> · <?=esc($doc['TxnDate'])?></p><ul><?php foreach ($doc['Line'] as $line) { if ($line['DetailType']!=='SalesItemLineDetail') continue; ?><li><?=esc($line['Description'] ?? $line['SalesItemLineDetail']['ItemRef']['name'] ?? '')?> · <?=money($line['Amount'])?></li><?php } ?></ul><p>Total <?=money($doc['TotalAmt'])?> <?=esc($doc['CurrencyRef']['value'] ?? '')?></p><?php if (isset($doc['Balance'])) { ?><p>Balance <?=money($doc['Balance'])?></p><?php } ?>
<form method="post" action="?a=send&amp;type=<?=$entity?>&amp;id=<?=$docId?>"><?=formToken()?>
<input type="hidden" name="key" value="<?=$key?>"><label>Delivery email <input type="email" required name="recipient" value="<?=esc($doc['BillEmail']['Address'] ?? '')?>"></label>
<p>QuickBooks will send this document and record the delivery email on it.</p><button>Send <?=esc($kind)?></button></form><?php
        echo '<a class="button no-print" href="?a=pdf&amp;type='.$entity.'&amp;id='.$docId.'">Download PDF to print</a>';
        if (!empty($doc['CustomerMemo']['value'])) echo '<p>'.esc($doc['CustomerMemo']['value']).'</p>';
    } else {
        $list=match($action){'clients'=>'Customer','prices'=>'Item',default=>$entity};
        $page=max(1,min(100000,(int)($_GET['page'] ?? 1)));
        $rows=records($list,$page);
        ?><div class="list-heading">
            <h1><?=esc(match($list){'Customer'=>'Clients','Item'=>'Price list',default=>$entity.'s'})?></h1>
            <div class="document-actions no-print">
                <a class="button<?= $list === 'Estimate' ? ' secondary-action' : '' ?>" href="?a=new&amp;type=Invoice">New invoice</a>
                <a class="button<?= $list === 'Estimate' ? '' : ' secondary-action' ?>" href="?a=new&amp;type=Estimate">New estimate</a>
            </div>
        </div><ul><?php foreach ($rows as $row) { ?><li><?php if ($list==='Customer') echo esc($row['DisplayName']); elseif ($list==='Item') echo esc($row['FullyQualifiedName']).' · '.money($row['UnitPrice'] ?? 0); else { ?><a href="?a=view&amp;type=<?=$entity?>&amp;id=<?=esc($row['Id'])?>"><?=esc($row['DocNumber'] ?? $row['Id'])?> · <?=esc($row['CustomerRef']['name'] ?? '')?></a> · <?=esc($row['TxnDate'])?> · <?=money($row['TotalAmt'])?><?php } ?></li><?php } ?></ul><?php if (!$rows) echo '<p>No records on this page.</p>';
        $url = fn(int $n) => '?'.http_build_query(['a'=>$action,'type'=>$entity,'page'=>$n]);
        pagination($page>1 ? $url($page-1) : null, count($rows)===50 ? $url($page+1) : null);
    }
}
} catch (Throwable $e) {
    ob_clean();
    if ($action === 'callback') go('?a=callback-error');
    http_response_code(400);
    echo '<h1>Billing request unavailable</h1><p>'.($e instanceof DomainException ? esc($e->getMessage()) : 'Check your access and the information entered. If you submitted a document, check its history before trying again.').'</p><a href="./">Return to billing</a>';
}
$content=ob_get_clean();
?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Billing | Ace Electric Inc.</title><link rel="stylesheet" href="billing.css?v=<?=filemtime(__DIR__.'/billing.css')?>"><script defer src="workspace.js?v=<?=filemtime(__DIR__.'/workspace.js')?>"></script><?php billingHeader(); ?><main><?=$content?>
<footer class="no-print"><nav aria-label="Billing information">
    <a href="privacy.html?v=<?=filemtime(__DIR__.'/privacy.html')?>">Privacy notice</a>
    <a href="terms.html?v=<?=filemtime(__DIR__.'/terms.html')?>">Terms of use</a>
    <a href="mailto:gaetan@aceelectric.ca">Billing support</a>
</nav></footer>
</main></html>
