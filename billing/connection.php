<?php
declare(strict_types=1);

// Callers hold the company lock while reading, migrating, rotating or revoking a token.
function withConnectionLock(callable $operation): mixed {
    global $private;
    $lock = fopen($private.'/connection.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Connection unavailable');
    try {
        return $operation();
    } finally {
        fclose($lock);
    }
}

function privateWrite(string $path, string $bytes): void {
    $tmp = tempnam(dirname($path), 'billing-');
    if ($tmp === false) throw new RuntimeException('Private storage unavailable');
    try {
        if (file_put_contents($tmp, $bytes) !== strlen($bytes) || !rename($tmp, $path)) {
            throw new RuntimeException('Private storage unavailable');
        }
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}

function connectionKey(bool $create): string {
    global $private;
    $file = $private.'/connection.key';
    if ($create && !is_file($file)) privateWrite($file, random_bytes(32));
    $key = is_file($file) ? file_get_contents($file) : false;
    if (!is_string($key) || strlen($key) !== 32) throw new RuntimeException('Private key unavailable');
    return $key;
}

function connectionContext(): string {
    global $config;
    return hash('sha256', json_encode([$config['environment'], $config['id'], $config['realm']], JSON_THROW_ON_ERROR));
}

function saveConnection(array $data): void {
    global $private;
    if (empty($data['access_token']) || empty($data['refresh_token']) || empty($data['expires'])) {
        throw new RuntimeException('Invalid connection');
    }
    $nonce = random_bytes(12);
    $ciphertext = openssl_encrypt(json_encode($data, JSON_THROW_ON_ERROR), 'aes-256-gcm',
        connectionKey(true), OPENSSL_RAW_DATA, $nonce, $tag, connectionContext());
    if ($ciphertext === false) throw new RuntimeException('Unable to protect connection');
    privateWrite($private.'/connection.json', json_encode(['version'=>1, 'sealed'=>base64_encode($nonce.$tag.$ciphertext)], JSON_THROW_ON_ERROR));
}

function getConnection(): array {
    global $private, $config;
    $file = $private.'/connection.json';
    if (!is_file($file)) throw new DomainException('The company administrator must connect QuickBooks first.');
    $saved = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if (($saved['version'] ?? null) === 1) {
        $bytes = base64_decode($saved['sealed'], true);
        if ($bytes === false || strlen($bytes) <= 28) throw new RuntimeException('Invalid connection');
        $plain = openssl_decrypt(substr($bytes, 28), 'aes-256-gcm', connectionKey(false),
            OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, 12, 16), connectionContext());
        if ($plain === false) throw new RuntimeException('Invalid company connection');
        return json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
    }
    // A connection from an older release has no tenant information. Check its company before migrating it.
    if (empty($saved['refresh_token']) || empty($saved['access_token'])) throw new RuntimeException('Invalid connection');
    if (($saved['expires'] ?? 0) <= time() + 90) $saved = refreshConnection($saved);
    $info = request(companyUrl('companyinfo/'.rawurlencode($config['realm'])), ['Authorization: Bearer '.$saved['access_token'], 'Accept: application/json']);
    if (empty($info['CompanyInfo']['CompanyName']) || empty($info['CompanyInfo']['Id'])) throw new RuntimeException('Invalid company');
    saveConnection($saved);
    return $saved;
}

function refreshConnection(array $saved): array {
    $data = token(['grant_type'=>'refresh_token','refresh_token'=>$saved['refresh_token']]);
    $data['expires'] = time() + (int)$data['expires_in'];
    return $data;
}

function companyToken(?array $initial=null): string {
    return withConnectionLock(function () use ($initial) {
        if ($initial !== null) {
            $initial['expires'] = time() + (int)$initial['expires_in'];
            saveConnection($initial);
            return $initial['access_token'];
        }
        $saved = getConnection();
        if ($saved['expires'] <= time() + 90) {
            $saved = refreshConnection($saved);
            saveConnection($saved);
        }
        return $saved['access_token'];
    });
}

function disconnectCompany(): void {
    global $config, $private;
    withConnectionLock(function () use ($config, $private) {
        $file = $private.'/connection.json';
        if (!is_file($file)) return;
        $data = getConnection();
        responseBody('https://developer.api.intuit.com/v2/oauth2/tokens/revoke', [
            'Authorization: Basic '.base64_encode($config['id'].':'.$config['secret']),
            'Content-Type: application/json', 'Accept: application/json'
        ], json_encode(['token'=>$data['refresh_token']], JSON_THROW_ON_ERROR));
        if (!unlink($file)) throw new RuntimeException('Unable to clear disconnected company');
    });
}
