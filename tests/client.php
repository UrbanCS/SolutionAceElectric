<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('_JEXEC', 1);
require dirname(__DIR__).'/billing/client-view.php';
require dirname(__DIR__).'/billing/invoice-links.php';
$private = sys_get_temp_dir().'/ace-customer-'.bin2hex(random_bytes(8));
mkdir($private,0700);
$config = ['environment'=>'sandbox','realm'=>'100','id'=>'fixture','callback'=>'https://example.invalid/billing/?a=callback'];
function verify(bool $ok,string $label): void { if (!$ok) throw new LogicException($label); echo "PASS $label\n"; }
$invoice = ['CustomerRef'=>['value'=>'1'],'EmailStatus'=>'EmailSent'];
verify(clientOwnsInvoice($invoice,'1') && !clientOwnsInvoice($invoice,'2'),'delivered invoice belongs to linked customer');
verify(!clientOwnsInvoice(['CustomerRef'=>['value'=>'1'],'EmailStatus'=>'NotSet'],'1'),'unreleased document stays private');
verify(clientPaymentUrl(['InvoiceLink'=>'https://connect.intuit.com/test']) === 'https://connect.intuit.com/test','Intuit payment link');
verify(clientPaymentUrl(['InvoiceLink'=>'https://example.invalid/']) === null,'external payment destination rejected');
try {
    ob_start();
    clientInvoices((object)['id'=>12,'guest'=>0,'email'=>'customer@example.invalid']);
    $html = ob_get_clean();
    verify(str_contains($html,'link your Client Zone account') && !str_contains($html,'Download invoice PDF'),'unlinked account sees no invoices');
    $email = 'client@example.invalid';
    $customer = ['Id'=>'7','Active'=>true,'PrimaryEmailAddr'=>['Address'=>'Client@example.invalid']];
    verify(invoiceEmailCustomer([$customer],$email)['id']==='7','exact billing address matches');
    verify(invoiceEmailCustomer([$customer,$customer],$email)===null,'ambiguous billing address requires assistance');
    verify(invoiceEmailCustomer([array_replace($customer,['Active'=>false])],$email)===null,'inactive customer excluded');
    $recipient=hash('sha256',$email);
    verify(visibleClientInvoice($invoice+['BillEmail'=>['Address'=>$email]],'1',$recipient),'email visitor sees their delivered invoice');
    verify(!visibleClientInvoice($invoice,'1',$recipient) && !visibleClientInvoice($invoice+['BillEmail'=>['Address'=>'other@example.invalid']],'1',$recipient),'email visitor cannot view a different or missing recipient');
    for ($i=0;$i<3;++$i) verify(allowInvoiceEmail($email,'127.0.0.1'),'billing email request admitted');
    verify(!allowInvoiceEmail($email,'127.0.0.2'),'billing address limit survives IP change');
    $token=issueInvoiceLink('7',$email);
    $stateFile=$private.'/invoice-links-'.connectionContext().'.json';
    $saved=file_get_contents($stateFile);
    verify(!str_contains($saved,$email) && !str_contains($saved,$token),'private ledger omits address and bearer token');
    $config['realm']='101';
    verify(takeInvoiceLink($token)===null,'link isolated to company');
    $config['realm']='100';
    $grant=takeInvoiceLink($token);
    verify($grant['id']==='7' && $grant['email']===$recipient && takeInvoiceLink($token)===null,'link can be redeemed only once');
    $expired=issueInvoiceLink('7',$email);
    invoiceLinkState(function (&$state,$now) use ($expired) { $state['links'][hash('sha256',$expired)]['expires']=$now-1; });
    verify(takeInvoiceLink($expired)===null,'expired link rejected');
    verify(invoiceLinkBase()==='https://example.invalid/billing/invoices.php','links originate at configured HTTPS site');
} finally {
    foreach (glob($private.'/*') as $file) unlink($file);
    rmdir($private);
}
