<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('_JEXEC', 1);
require dirname(__DIR__).'/billing/client-view.php';
$private = sys_get_temp_dir().'/ace-customer-'.bin2hex(random_bytes(8));
mkdir($private,0700);
$config = ['environment'=>'sandbox','realm'=>'100'];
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
} finally { rmdir($private); }
