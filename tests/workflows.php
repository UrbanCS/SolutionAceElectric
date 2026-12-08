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
function api(string $path, ?string $body=null): array {
    global $calls, $failOnce, $requestIds, $customNumbers;
    if ($path === 'preferences') return ['Preferences'=>['SalesFormsPrefs'=>['CustomTxnNumbers'=>$customNumbers]]];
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
$key = bin2hex(random_bytes(16)); $calls=0; $requestIds=[]; $failOnce=true; $customNumbers=false;
$form=['revision'=>'0','job'=>'Test job','customer'=>'1','lines'=>[['item'=>'2','quantity'=>'7.62','rate'=>'10','tax'=>'3']]];
try {
    changeJob('save-job',$key,$form);
    $draft = readJob($key);
    check($draft['revision'] === 1 && $draft['state'] === 'open','saved job keeps material and tax selection');
    try { changeJob('save-job',$key,$form); throw new LogicException('Stale edit accepted'); } catch (DomainException $e) {}
    try { changeJob('invoice-job',$key,['revision'=>'1']); } catch (RuntimeException $e) {}
    check(readJob($key)['state']==='issuing','uncertain invoice is recorded before retry');
    $url = changeJob('invoice-job',$key,['revision'=>'1']);
    check($requestIds[0] === $requestIds[1] && str_contains($url,'id=42'),'retry reuses original invoice payload and request ID');
    check(changeJob('invoice-job',$key,['revision'=>'1']) === $url && $calls===2,'invoiced job opens existing invoice');
    $body=json_decode($requestIds[0][1], true, 512, JSON_THROW_ON_ERROR);
    check($body['Line'][0]['Amount']===76.2 && $body['Line'][0]['SalesItemLineDetail']['TaxCodeRef']['value']==='3','invoice amount and tax');
    check(!isset($body['DocNumber']), 'automatic numbering uses the QuickBooks sequence');
    $customNumbers=true;
    foreach (['Invoice', 'Estimate'] as $kind) {
        $reference = $kind.'-007';
        $manual = saleDocument('1', $form['lines'], '', $kind, $reference);
        check($manual['DocNumber'] === $reference, $kind.' includes its printable number');
        try { saleDocument('1', $form['lines'], '', $kind); throw new LogicException('Blank custom number accepted'); } catch (DomainException $e) {}
    }
    check(purchaseLine(['Line'=>[['Id'=>'6','ItemBasedExpenseLineDetail'=>['UnitPrice'=>4],'DetailType'=>'ItemBasedExpenseLineDetail']]],'6')['UnitPrice']===4,'purchase cost comes from selected line');
} finally {
    foreach (glob(jobDirectory().'/*') as $p) unlink($p);
    rmdir(jobDirectory());
    rmdir($private);
}
