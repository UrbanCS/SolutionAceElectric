<?php
declare(strict_types=1);
defined('_JEXEC') || defined('ACE_INVOICE_PORTAL') or die;
require_once __DIR__.'/core.php';
require_once __DIR__.'/access.php';

function clientOwnsInvoice(array $invoice, string $customer): bool {
    return (string)($invoice['CustomerRef']['value'] ?? '') === $customer
        && (($invoice['EmailStatus'] ?? '') === 'EmailSent' || !empty($invoice['DeliveryInfo']['DeliveryTime']));
}

function clientPaymentUrl(array $invoice): ?string {
    $url = $invoice['InvoiceLink'] ?? '';
    $parts = parse_url($url);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return null;
    $host = strtolower($parts['host'] ?? '');
    return preg_match('/(?:^|\.)intuit\.(?:com|ca)$/D',$host) ? $url : null;
}

function visibleClientInvoice(array $doc, string $customer, ?string $recipient): bool {
    return clientOwnsInvoice($doc, $customer) && ($recipient === null ||
        hash_equals($recipient, hash('sha256', strtolower(trim($doc['BillEmail']['Address'] ?? '')))));
}

function clientInvoices($identity, ?array $emailGrant = null): void {
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; font-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    header('X-Content-Type-Options: nosniff');
    $route = $emailGrant === null ? '/index.php?option=com_users&view=profile&layout=billing' : 'invoices.php?view=history';
    ob_start();
    try {
        $userId = (string)($identity->id ?? '');
        $mapping = $emailGrant ?? (empty($identity->guest) && !empty($userId) ? (accessList()['clients'][$userId] ?? null) : null);
        $email = strtolower(trim($identity->email ?? ''));
        if ($emailGrant === null && (!$mapping || !$email || !hash_equals($mapping['email'],hash('sha256',$email)))) {
            echo '<p>Ask Ace Electric to link your Client Zone account to your billing account.</p>';
            if (!empty($userId) && empty($identity->guest)) echo '<p>Your Client Zone user ID: '.esc($userId).'</p>';
        } else {
            $customer = id($mapping['id']);
            $live = api('customer/'.$customer)['Customer'];
            $liveEmail = strtolower(trim($live['PrimaryEmailAddr']['Address'] ?? ''));
            if (empty($live['Active']) || $liveEmail === '' || !hash_equals($mapping['email'],hash('sha256',$liveEmail))) throw new DomainException();
            $recipient = $emailGrant['email'] ?? null;
            if (isset($_GET['invoice'])) {
                $docId = id($_GET['invoice']);
                $doc = api('invoice/'.$docId.'?include=invoiceLink')['Invoice'];
                if (!visibleClientInvoice($doc,$customer,$recipient)) throw new DomainException();
                if (($_GET['download'] ?? '') === 'pdf') {
                    $pdf = responseBody(companyUrl('invoice/'.$docId.'/pdf'), ['Authorization: Bearer '.companyToken(),'Accept: application/pdf']);
                    if (!str_starts_with($pdf,'%PDF-')) throw new RuntimeException();
                    ob_end_clean();
                    header('Content-Type: application/pdf');
                    header('Content-Disposition: attachment; filename="invoice-'.$docId.'.pdf"');
                    echo $pdf;
                    return;
                }
                echo '<h2>Invoice '.esc($doc['DocNumber'] ?? $docId).'</h2><p>'.esc($doc['TxnDate']).'</p><ul>';
                foreach ($doc['Line'] ?? [] as $line) if (isset($line['SalesItemLineDetail'])) echo '<li>'.esc($line['Description'] ?? $line['SalesItemLineDetail']['ItemRef']['name'] ?? '').' · '.money($line['Amount']).'</li>';
                echo '</ul><p>Total '.money($doc['TotalAmt']).' '.esc($doc['CurrencyRef']['value'] ?? '').' · Balance '.money($doc['Balance']).'</p>';
                echo '<p><a href="'.esc($route.'&invoice='.$docId.'&download=pdf').'">Download invoice PDF</a></p>';
                if ((float)$doc['Balance']>0) {
                    $payment = clientPaymentUrl($doc);
                    echo $payment ? '<a class="button" href="'.esc($payment).'">View payment options in QuickBooks</a>'
                        : '<p>Contact Ace Electric for payment arrangements.</p>';
                }
                echo '<p><a href="'.esc($route).'">All my invoices</a></p>';
            } else {
                $page = max(1,min(100000,(int)($_GET['p'] ?? 1)));
                $offset = ($page-1)*50 + 1;
                $query = "SELECT * FROM Invoice WHERE CustomerRef = '$customer' ORDERBY TxnDate DESC STARTPOSITION $offset MAXRESULTS 50";
                $rows = api('query?query='.rawurlencode($query))['QueryResponse']['Invoice'] ?? [];
                $visible = array_filter($rows,fn($doc)=>visibleClientInvoice($doc,$customer,$recipient));
                if (!$visible) echo '<p>No delivered invoices on this page.</p>';
                echo '<ul>';
                foreach ($visible as $doc) echo '<li><a href="'.esc($route.'&invoice='.id($doc['Id'])).'">Invoice '.esc($doc['DocNumber'] ?? $doc['Id']).'</a> · '.esc($doc['TxnDate']).' · Balance '.money($doc['Balance']).' '.esc($doc['CurrencyRef']['value'] ?? '').'</li>';
                echo '</ul>';
                pagination($page>1 ? $route.'&p='.($page-1) : null,
                    count($rows)===50 ? $route.'&p='.($page+1) : null);
            }
        }
    } catch (Throwable $e) {
        ob_clean(); http_response_code($e instanceof DomainException ? 403 : 503);
        echo '<p>Your invoice information is unavailable. Contact Ace Electric for help.</p>';
    }
    $body = ob_get_clean();
    ?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>My invoices | Ace Electric</title><link rel="stylesheet" href="/billing/billing.css?v=<?=filemtime(__DIR__.'/billing.css')?>">
    <?php billingHeader(); ?><main><h1>My invoices</h1><?=$body?>
    <?php if ($emailGrant !== null) { ?><form method="post" action="invoices.php"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><button>Sign out</button></form><?php } ?>
    <footer><nav aria-label="Billing information"><a href="/billing/">Back to Billing</a><a href="mailto:gaetan@aceelectric.ca">Billing support</a></nav></footer></main></html><?php
}
