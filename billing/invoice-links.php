<?php
declare(strict_types=1);

// Keep rate limits and one-use links outside public_html, isolated per company.
function invoiceLinkState(callable $change): mixed {
    global $private;
    return withConnectionLock(function () use ($private, $change) {
        $file = $private.'/invoice-links-'.connectionContext().'.json';
        $state = is_file($file) ? json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)
                                : ['limits'=>[], 'links'=>[]];
        $now = time();
        foreach (['limits','links'] as $group) {
            foreach ($state[$group] as $key=>$entry) {
                if ($entry['expires'] <= $now) unset($state[$group][$key]);
            }
        }
        $result = $change($state, $now);
        privateWrite($file, json_encode($state, JSON_THROW_ON_ERROR));
        return $result;
    });
}

function allowInvoiceEmail(string $email, string $ip): bool {
    return invoiceLinkState(function (&$state, $now) use ($email, $ip) {
        $limits = ['all'=>120, 'ip-'.hash('sha256',$ip)=>12, 'email-'.hash('sha256',$email)=>3];
        foreach ($limits as $key=>$maximum) {
            if (($state['limits'][$key]['count'] ?? 0) >= $maximum) return false;
        }
        foreach ($limits as $key=>$maximum) {
            $state['limits'][$key] ??= ['count'=>0,'expires'=>$now+3600];
            ++$state['limits'][$key]['count'];
        }
        return true;
    });
}

function invoiceEmailCustomer(array $customers, string $email): ?array {
    $match = null;
    foreach ($customers as $customer) {
        $address = trim($customer['PrimaryEmailAddr']['Address'] ?? '');
        if (empty($customer['Active']) || strtolower($address) !== $email) continue;
        if ($match !== null) return null; // A shared address cannot select a customer account.
        $match = ['id'=>id($customer['Id']), 'address'=>$address];
    }
    return $match;
}

function issueInvoiceLink(string $customer, string $email): string {
    $token = bin2hex(random_bytes(32));
    invoiceLinkState(function (&$state, $now) use ($token,$customer,$email) {
        $state['links'][hash('sha256',$token)] = ['id'=>$customer,'email'=>hash('sha256',$email),'expires'=>$now+900];
    });
    return $token;
}

function takeInvoiceLink(string $token): ?array {
    if (!preg_match('/\A[a-f0-9]{64}\z/D',$token)) return null;
    return invoiceLinkState(function (&$state) use ($token) {
        $key = hash('sha256',$token);
        $entry = $state['links'][$key] ?? null;
        unset($state['links'][$key]);
        return $entry;
    });
}

function invoiceLinkBase(): string {
    global $config;
    $callback = parse_url($config['callback'] ?? '');
    if (($callback['scheme'] ?? '') !== 'https' || empty($callback['host']) || isset($callback['user']) || isset($callback['pass'])) {
        throw new RuntimeException('Billing URL is unavailable.');
    }
    $path = $callback['path'] ?? '/';
    $dir = str_ends_with($path,'/') ? $path : dirname($path).'/';
    return 'https://'.$callback['host'].(isset($callback['port']) ? ':'.$callback['port'] : '').rtrim($dir,'/').'/invoices.php';
}

function mailInvoiceLink(string $address, string $url): void {
    // Use Joomla's configured sender and transport, including its mail-offline setting.
    define('_JEXEC', 1);
    define('JPATH_BASE', dirname(__DIR__));
    require_once JPATH_BASE.'/includes/defines.php';
    require_once JPATH_BASE.'/includes/framework.php';
    $container = \Joomla\CMS\Factory::getContainer();
    foreach (['session.web','session','JSession',\Joomla\CMS\Session\Session::class,
              \Joomla\Session\Session::class,\Joomla\Session\SessionInterface::class] as $alias) {
        $container->alias($alias, 'session.web.site');
    }
    \Joomla\CMS\Factory::$application = $container->get(\Joomla\CMS\Application\SiteApplication::class);
    $mailer = $container->get(\Joomla\CMS\Mail\MailerFactoryInterface::class)->createMailer();
    $mailer->addRecipient($address);
    $mailer->setSubject('Your secure invoice link | Ace Electric');
    $mailer->setBody("Use this private link to view your Ace Electric invoices:\n\n".$url
        ."\n\nThe link expires in 15 minutes and can be used once. Please keep it private."
        ." If you did not request it, you can ignore this email.");
    if (!$mailer->send()) throw new RuntimeException('Billing email delivery unavailable.');
}

function requestInvoiceEmail(string $email, string $ip): void {
    $email = strtolower(trim($email));
    if (strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL) || !allowInvoiceEmail($email,$ip)) return;
    $customer = invoiceEmailCustomer(catalog('Customer'),$email);
    if ($customer === null) return;
    $base = invoiceLinkBase();
    $token = issueInvoiceLink($customer['id'],$email);
    try {
        mailInvoiceLink($customer['address'], $base.'#'.$token);
    } catch (Throwable $e) {
        takeInvoiceLink($token);
        throw $e;
    }
}
