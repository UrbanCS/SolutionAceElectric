<?php
declare(strict_types=1);
define('ACE_INVOICE_PORTAL', true);
ini_set('display_errors','0');
require_once __DIR__.'/client-view.php';
require_once __DIR__.'/invoice-links.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; font-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
session_name('AceInvoiceCustomer');
session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Lax',
    'cookie_path'=>$_SERVER['SCRIPT_NAME'],'use_strict_mode'=>true,'use_only_cookies'=>true]);
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$message = '';
$delivery = null;
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $csrf = $_POST['csrf'] ?? null;
        if (!is_string($csrf) || !hash_equals($_SESSION['csrf'],$csrf)) {
            throw new DomainException('This page expired. Please try again.');
        }
        switch ($_POST['action'] ?? '') {
            case 'request':
                $delivery = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
                $message = 'If this address matches a billing account, you will receive a private link by email. Check your spam folder too.';
                break;
            case 'open':
                $grant = takeInvoiceLink(is_string($_POST['token'] ?? null) ? $_POST['token'] : '');
                if (!$grant) throw new DomainException('This link has expired or has already been used. Request a new link below.');
                session_regenerate_id(true);
                $_SESSION = ['csrf'=>bin2hex(random_bytes(32)),'grant'=>['id'=>$grant['id'],'email'=>$grant['email'],
                    'company'=>connectionContext(),'expires'=>time()+1200]];
                go('invoices.php?view=history');
            case 'logout':
                $_SESSION = [];
                session_destroy();
                go('invoices.php');
            default:
                throw new DomainException('Please request a new link below.');
        }
    } elseif (isset($_GET['view']) && $_GET['view'] === 'history') {
        $grant = $_SESSION['grant'] ?? null;
        if (!$grant || $grant['expires']<=time() || !hash_equals($grant['company'],connectionContext())) {
            unset($_SESSION['grant']);
            throw new DomainException('Your session has expired. Request a new link below.');
        }
        clientInvoices(null,$grant);
        exit;
    }
} catch (DomainException $e) {
    http_response_code(403);
    $message = $e->getMessage();
} catch (Throwable $e) {
    http_response_code(503);
    $message = 'Invoice access is temporarily unavailable. Please try again later.';
}
$csrf = $_SESSION['csrf'];
session_write_close();
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>My invoices | Ace Electric</title><link rel="stylesheet" href="billing.css?v=<?=filemtime(__DIR__.'/billing.css')?>"><script defer src="invoice-link.js"></script>
<?php billingHeader(); ?><main><h1>My invoices</h1>
<?php if ($message !== '') { ?><p role="status"><?=esc($message)?></p><?php } ?>
<section id="request-link"><h2>Get a secure link</h2>
<p>Enter the billing email address where you receive your Ace Electric invoices.</p>
<form method="post" action="invoices.php"><input type="hidden" name="action" value="request"><input type="hidden" name="csrf" value="<?=esc($csrf)?>">
<label>Billing email <input type="email" name="email" autocomplete="email" maxlength="254" required></label>
<button>Email me a link</button></form></section>
<section id="open-link" hidden><h2>Your private link</h2><p>Continue to view invoices sent to your billing email address.</p>
<form method="post" action="invoices.php"><input type="hidden" name="action" value="open"><input type="hidden" name="csrf" value="<?=esc($csrf)?>">
<input type="hidden" name="token"><button>View my invoices</button></form></section>
<noscript><p>Enable JavaScript to open a private email link.</p></noscript>
<p>Already have a Client Zone account? <a href="/index.php?option=com_users&amp;view=profile&amp;layout=billing">Sign in</a></p>
<footer><nav aria-label="Billing information"><a href="./">Back to Billing</a><a href="/index.php/contact">Contact Ace Electric</a></nav></footer></main></html>
<?php
if ($delivery !== null) {
    // Return the same response for all addresses before looking up a customer or contacting the mail server.
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    try {
        requestInvoiceEmail($delivery, $_SERVER['REMOTE_ADDR'] ?? '');
    } catch (Throwable $e) {
        error_log('Ace Billing: invoice-link request could not be processed.');
    }
}
