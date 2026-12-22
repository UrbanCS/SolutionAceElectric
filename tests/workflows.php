<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('_JEXEC', 1);
// A separate process exercises the real handlers with an in-memory accounting service.
require_once dirname(__DIR__).'/billing/connection.php';
require_once dirname(__DIR__).'/billing/workspace.php';
require_once dirname(__DIR__).'/billing/jobs.php';
require_once dirname(__DIR__).'/billing/purchases.php';
function check(bool $result, string $case): void {
    if (!$result) throw new RuntimeException($case);
    echo "PASS $case\n";
}
function id($id): string {
    if (!is_string($id) || !ctype_digit($id)) throw new RuntimeException();
    return $id;
}
function formToken(): string { return ''; }
function esc($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function catalog(string $entity): array {
    return match ($entity) {
        'Customer' => [api('customer/1')['Customer']],
        'Item' => [api('item/2')['Item']],
        'TaxCode' => [api('taxcode/3')['TaxCode'] + ['Name'=>'Test tax']],
    };
}
function api(string $path, ?string $body=null): array {
    global $calls, $failOnce, $requestIds;
    if ($path === 'preferences') throw new LogicException('Numbering must not depend on company preferences');
    if ($path === 'customer/1') return ['Customer'=>['Id'=>'1','DisplayName'=>'Test client','Active'=>true,'PrimaryEmailAddr'=>['Address'=>'client@example.invalid']]];
    if ($path === 'item/2') return ['Item'=>['Id'=>'2','Name'=>'Test service','Type'=>'Service','Active'=>true,'UnitPrice'=>10]];
    if ($path === 'taxcode/3') return ['TaxCode'=>['Id'=>'3','Active'=>true]];
    if (str_starts_with($path,'invoice?requestid=')) {
        $calls++;
        $requestIds[] = [$path, $body];
        if ($failOnce) { $failOnce = false; throw new RuntimeException('Response interrupted'); }
        return ['Invoice'=>['Id'=>'42']];
    }
    throw new RuntimeException('Unexpected fixture request');
}
$private = sys_get_temp_dir().'/ace-fixture-'.bin2hex(random_bytes(8));
mkdir($private,0700);
$config = ['environment'=>'sandbox','realm'=>'999','card_payments'=>false];
$sandbox = true;
$key = bin2hex(random_bytes(16)); $calls=0; $requestIds=[]; $failOnce=true;
$form=['revision'=>'0','job'=>'Test job','customer'=>'1','lines'=>[['item'=>'2','quantity'=>'7.62','rate'=>'10','tax'=>'3']]];
try {
    changeJob('save-job',$key,$form);
    $draft = readJob($key);
    check($draft['revision'] === 1 && $draft['state'] === 'open','saved job keeps material and tax selection');
    ob_start();
    jobPage($key);
    $html = ob_get_clean();
    check(str_contains($html, 'Create invoice from saved job') && !str_contains($html, 'document_number'), 'job conversion has no manual number field');
    try { changeJob('save-job',$key,$form); throw new LogicException('Stale edit accepted'); } catch (DomainException $e) {}
    try { changeJob('invoice-job',$key,['revision'=>'1']); } catch (RuntimeException $e) {}
    $issuing = readJob($key);
    check($issuing['state']==='issuing','uncertain invoice is recorded before retry');
    $url = changeJob('invoice-job',$key,['revision'=>'1']);
    check($requestIds[0] === $requestIds[1] && str_contains($url,'id=42'),'retry reuses original invoice payload and request ID');
    check(changeJob('invoice-job',$key,['revision'=>'1']) === $url && $calls===2,'invoiced job opens existing invoice');
    $body=json_decode($requestIds[0][1], true, 512, JSON_THROW_ON_ERROR);
    check($body['Line'][0]['Amount']===76.2 && $body['Line'][0]['SalesItemLineDetail']['TaxCodeRef']['value']==='3','invoice amount and tax');
    check($body['AutoDocNumber'] === true && !array_key_exists('DocNumber', $body), 'job invoice requests the QuickBooks sequence');

    // A job interrupted before the upgrade must repeat its original request exactly.
    $legacyKey = bin2hex(random_bytes(16));
    $issuing['id'] = $legacyKey;
    unset($issuing['payload']['AutoDocNumber']);
    $issuing['payload']['DocNumber'] = 'LEGACY-007';
    privateWrite(jobFile($legacyKey), json_encode($issuing, JSON_THROW_ON_ERROR));
    changeJob('invoice-job', $legacyKey, ['revision'=>'1']);
    check(end($requestIds) === ['invoice?requestid='.$legacyKey, json_encode($issuing['payload'], JSON_THROW_ON_ERROR)],
        'retry preserves a previously submitted manual number and request ID');

    foreach (['Invoice', 'Estimate'] as $kind) {
        ob_start();
        documentForm($kind, $key, catalog('Item'), catalog('Customer'));
        $html = ob_get_clean();
        check(str_contains($html, 'New '.strtolower($kind)) && !str_contains($html, 'document_number'), $kind.' has no manual number field');
        $document = saleDocument('1', $form['lines'], '', $kind);
        check($document['AutoDocNumber'] === true && !array_key_exists('DocNumber', $document), $kind.' requests the QuickBooks sequence');
    }
    check(purchaseLine(['Line'=>[['Id'=>'6','ItemBasedExpenseLineDetail'=>['UnitPrice'=>4],'DetailType'=>'ItemBasedExpenseLineDetail']]],'6')['UnitPrice']===4,'purchase cost comes from selected line');
} finally {
    foreach (glob(jobDirectory().'/*') as $p) unlink($p);
    rmdir(jobDirectory());
    rmdir($private);
}
