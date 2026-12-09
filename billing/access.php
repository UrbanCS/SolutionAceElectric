<?php
declare(strict_types=1);

function accessFile(): string {
    global $private, $config;
    return $private.'/access-'.hash('sha256', $config['environment'].'/'.$config['realm']).'.json';
}

function accessList(): array {
    $file = accessFile();
    return is_file($file) ? json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR) : [];
}

function staffEmails(): array {
    global $config;
    if (!$config) return [];
    return array_merge($config['employees'] ?? [], accessList()['employees'] ?? []);
}

function accessPage(bool $post): void {
    global $config, $private, $sandbox;
    if (($_SESSION['email'] ?? '') !== $config['admin']) throw new DomainException('Administrator access is required.');
    if ($post) {
        $command = $_POST['change'] ?? '';
        if ($command === 'aliases') {
            $upload = $_FILES['aliases'] ?? [];
            if ($sandbox || ($upload['error'] ?? -1) !== UPLOAD_ERR_OK || $upload['size']>2000000 || !is_uploaded_file($upload['tmp_name'])) {
                throw new DomainException('Select a verified production item map.');
            }
            $pairs = json_decode(file_get_contents($upload['tmp_name']),true,512,JSON_THROW_ON_ERROR);
            if (!is_array($pairs) || !$pairs || count($pairs)>20000) throw new DomainException('Invalid item map.');
            $names = [];
            foreach (catalog('Item') as $item) if (billable($item)) $names[$item['FullyQualifiedName'] ?? $item['Name']] = true;
            $verified = [];
            foreach ($pairs as $number=>$name) {
                if (!ctype_digit((string)$number) || !is_string($name)) throw new DomainException('Invalid item entry.');
                if (isset($names[$name])) $verified[$number] = $name;
            }
            if (!$verified || count(array_unique($verified)) !== count($verified)) throw new DomainException('Item map contains ambiguous or unavailable entries.');
            $path = $private.'/legacy-'.hash('sha256',$config['realm']).'.json';
            withConnectionLock(function () use ($path,$verified) {
                $old = is_file($path) ? json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR) : [];
                foreach ($verified as $id=>$name) if (isset($old[$id]) && $old[$id] !== $name) throw new DomainException('An installed item number points to a different item.');
                $all = $old + $verified;
                if (count(array_unique($all)) !== count($all)) throw new DomainException('Two numbers point to the same item.');
                privateWrite($path,json_encode($all,JSON_THROW_ON_ERROR));
            });
            $_SESSION['access_notice'] = count($verified).' verified item numbers available. '.(count($pairs)-count($verified)).' unmatched in the active catalogue.';
        } else {
            $email = strtolower(trim($_POST['email'] ?? ''));
            $websiteId = $customerId = null;
            if ($command === 'link' || $command === 'unlink') $websiteId = id($_POST['website_id'] ?? '');
            if ($command !== 'unlink' && !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new DomainException('Enter a valid email address.');
            if ($command === 'link') {
                $customer = api('customer/'.id($_POST['customer'] ?? ''))['Customer'];
                if (empty($customer['Active']) || strtolower(trim($customer['PrimaryEmailAddr']['Address'] ?? '')) !== $email) {
                    throw new DomainException('The confirmed email must match the QuickBooks billing contact.');
                }
                $customerId = id($customer['Id']);
            }
            withConnectionLock(function () use ($command,$websiteId,$customerId,$email,$config) {
                $access = accessList();
                if ($command === 'link') $access['clients'][$websiteId] = ['id'=>$customerId,'email'=>hash('sha256',$email)];
                elseif ($command === 'unlink') unset($access['clients'][$websiteId]);
                elseif ($command === 'employee') $access['employees'] = array_values(array_unique(array_merge($access['employees'] ?? [],[$email])));
                elseif ($command === 'remove-employee' && !in_array($email,$config['employees'] ?? [],true)) $access['employees'] = array_values(array_diff($access['employees'] ?? [],[$email]));
                else throw new DomainException('This access change is unavailable.');
                privateWrite(accessFile(),json_encode($access,JSON_THROW_ON_ERROR));
            });
            $_SESSION['access_notice'] = 'Access settings saved.';
        }
        go('?a=access');
    }
    $access = accessList();
    ?><h1>Billing access</h1>
    <?php if (!empty($_SESSION['access_notice'])) { echo '<p role="status">'.esc($_SESSION['access_notice']).'</p>'; unset($_SESSION['access_notice']); } ?>
    <section><h2>Employees</h2><ul><?php foreach (staffEmails() as $email) echo '<li>'.esc($email).'</li>'; ?></ul>
    <form method="post"><?=formToken()?><label>Verified Intuit email <input type="email" required name="email"></label>
    <div class="actions"><button name="change" value="employee">Grant employee access</button><button name="change" value="remove-employee">Remove employee access</button></div></form></section>
    <section><h2>Client accounts</h2><form method="post"><?=formToken()?>
    <label>Client Zone user ID <input required name="website_id" pattern="[1-9][0-9]*"></label>
    <label>Confirmed billing email <input name="email" type="email" required></label>
    <label>QuickBooks customer <select required name="customer"><option value="">Choose customer</option>
    <?php foreach (catalog('Customer') as $c) echo '<option value="'.esc($c['Id']).'">'.esc($c['DisplayName']).'</option>'; ?>
    </select></label><button name="change" value="link">Link client account</button></form>
    <form method="post"><?=formToken()?><label>Linked Client Zone user ID <input required name="website_id" pattern="[1-9][0-9]*"></label><button name="change" value="unlink">Remove client link</button></form></section>
    <?php if (!$sandbox) { ?><section><h2>Trade-Master item numbers</h2><p><?=count(legacyNumbers())?> numbers installed</p>
    <form method="post" enctype="multipart/form-data"><?=formToken()?><label>Verified item map <input required type="file" name="aliases" accept=".json"></label><button name="change" value="aliases">Install verified numbers</button></form></section><?php }
}
