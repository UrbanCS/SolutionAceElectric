<?php
declare(strict_types=1);

function jobDirectory(): string {
    global $private, $config;
    $scope = hash('sha256', $config['environment'].'/'.$config['realm']);
    $dir = $private.'/jobs-'.$scope;
    if (!is_dir($dir) && !mkdir($dir, 0700) && !is_dir($dir)) throw new RuntimeException();
    return $dir;
}

function jobFile(string $key): string {
    if (!preg_match('/^[a-f0-9]{32}$/D', $key)) throw new DomainException('Invalid job reference.');
    return jobDirectory().'/'.$key.'.json';
}

function readJob(string $key): array {
    $path = jobFile($key);
    if (!is_file($path)) throw new DomainException('This job could not be found.');
    return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}

function saleDocument(string $customerId, array $input, string $note, string $entity, string $number = ''): array {
    global $config;
    if (strlen($note) > 1000) throw new DomainException('Shorten the job description to 1,000 characters.');
    $customer = api('customer/'.id($customerId))['Customer'];
    if (empty($customer['Active'])) throw new DomainException('Choose an active customer.');
    $lines = salesLines($input, $config);
    $body = ['CustomerRef'=>['value'=>$customer['Id']], 'Line'=>$lines, 'GlobalTaxCalculation'=>'TaxExcluded'];
    $number = trim($number);
    if (customDocumentNumbers()) {
        if (!preg_match('/\A[^\p{C}]{1,21}\z/u', $number)) throw new DomainException('Enter a document number of up to 21 characters.');
        $body['DocNumber'] = $number;
    } elseif ($number !== '') {
        throw new DomainException('QuickBooks now assigns numbers automatically. Reopen the form to use its numbering.');
    }
    if ($note !== '') $body['CustomerMemo'] = ['value'=>$note];
    foreach (['PrimaryEmailAddr'=>'BillEmail','CurrencyRef'=>'CurrencyRef'] as $from=>$to) {
        if (isset($customer[$from])) $body[$to] = $customer[$from];
    }
    if ($entity === 'Invoice' && ($config['card_payments'] ?? false)) $body['AllowOnlineCreditCardPayment'] = true;
    return $body;
}

function changeJob(string $action, string $key, array $input): string {
    $path = jobFile($key);
    $lock = fopen($path.'.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException();
    try {
        $job = is_file($path) ? readJob($key) : ['id'=>$key, 'revision'=>0, 'state'=>'open'];
        if ($action === 'invoice-job' && $job['state'] === 'invoiced') return '?a=view&type=Invoice&id='.id($job['invoice']);
        if ((string)$job['revision'] !== ($input['revision'] ?? '')) throw new DomainException('This job has changed. Reopen it before continuing.');
        if ($action === 'save-job') {
            if ($job['state'] !== 'open') throw new DomainException('This job is already being invoiced.');
            $customer = api('customer/'.id($input['customer'] ?? ''))['Customer'];
            $note = trim($input['job'] ?? '');
            if ($note === '' || strlen($note) > 1000) throw new DomainException('Enter a job description of up to 1,000 characters.');
            $lines = array_values($input['lines'] ?? []);
            if (count($lines) > 100) throw new DomainException('Use up to 100 lines.');
            foreach ($lines as &$line) {
                $quantity = $line['quantity'] ?? '';
                $rate = $line['rate'] ?? '';
                if (!is_string($quantity) || !preg_match('/^\d{1,5}(?:\.\d{1,5})?$/D',$quantity) || (float)$quantity <= 0
                    || !is_string($rate) || !preg_match('/^\d{1,7}(?:\.\d{1,5})?$/D',$rate)) throw new DomainException('Check the quantities and prices.');
                $line = ['item'=>id($line['item'] ?? ''), 'quantity'=>$quantity, 'rate'=>$rate, 'tax'=>empty($line['tax']) ? '' : id($line['tax'])];
            }
            unset($line);
            $job['customer'] = id($customer['Id']);
            $job['clientName'] = $customer['DisplayName'];
            $job['note'] = $note;
            $job['lines'] = $lines;
            $job['revision']++;
            privateWrite($path, json_encode($job, JSON_THROW_ON_ERROR));
            return '?a=job&id='.$key;
        }
        if ($action !== 'invoice-job' || !$job['revision']) throw new RuntimeException();
        if ($job['state'] === 'open') {
            $job['payload'] = saleDocument($job['customer'], $job['lines'], $job['note'], 'Invoice', $input['document_number'] ?? '');
            $job['state'] = 'issuing';
            $job['started'] = time();
            privateWrite($path, json_encode($job, JSON_THROW_ON_ERROR));
        }
        if (time() - $job['started'] > 86400) throw new DomainException('Check this job against the QuickBooks invoice history before retrying.');
        $doc = api('invoice?requestid='.$key, json_encode($job['payload'], JSON_THROW_ON_ERROR))['Invoice'];
        $job['invoice'] = id($doc['Id']);
        $job['state'] = 'invoiced';
        unset($job['payload']);
        privateWrite($path, json_encode($job, JSON_THROW_ON_ERROR));
        return '?a=view&type=Invoice&id='.$job['invoice'];
    } finally { fclose($lock); }
}

function jobsPage(): void {
    echo '<h1>Jobs in progress</h1><nav><a class="button" href="?a=job">New job</a><a href="https://qbo.intuit.com/app/projects-list">QuickBooks Projects</a></nav><ul>';
    foreach (glob(jobDirectory().'/*.json') ?: [] as $path) {
        $job = readJob(basename($path, '.json'));
        echo '<li><a href="?a=job&amp;id='.esc($job['id']).'">'.esc($job['note']).'</a> · '.esc($job['clientName']).' · '.esc($job['state']).'</li>';
    }
    echo '</ul>';
}

function jobPage(?string $key): void {
    $job = $key === null ? ['id'=>bin2hex(random_bytes(16)), 'revision'=>0, 'state'=>'open', 'lines'=>[]] : readJob($key);
    if ($job['state'] === 'open') {
        documentForm('Invoice', '', catalog('Item'), catalog('Customer'), $job, catalog('TaxCode'));
    } else {
        echo '<h1>'.esc($job['note']).'</h1><p>'.esc($job['clientName']).'</p>';
    }
    if ($job['state'] === 'invoiced') {
        echo '<a class="button" href="?a=view&amp;type=Invoice&amp;id='.esc($job['invoice']).'">View invoice</a>';
    } elseif (!empty($job['lines'])) {
        echo '<form method="post" action="?a=invoice-job&amp;id='.esc($job['id']).'">'.formToken()
            .($job['state'] === 'open' ? documentNumberField('Invoice') : '')
            .'<input type="hidden" name="revision" value="'.esc($job['revision']).'"><button>'
            .($job['state'] === 'issuing' ? 'Resume invoice creation' : 'Create invoice from saved job').'</button></form>';
    }
}
