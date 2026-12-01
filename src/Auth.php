<?php

function authorizationHeader(): ?string
{
    if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        return $_SERVER['HTTP_AUTHORIZATION'];
    }

    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                return $value;
            }
        }
    }

    return null;
}

function authenticateUser(PDO $pdo): array
{
    $header = authorizationHeader();
    if ($header === null || !preg_match('/^Bearer ([a-f0-9]{64})$/i', $header, $matches)) {
        throw new ApiException(401, 'A valid bearer token is required.');
    }

    $tokenHash = hash('sha256', strtolower($matches[1]));
    $statement = $pdo->prepare(
        'SELECT u.user_id, u.username, u.role
         FROM api_tokens t
         JOIN users u ON u.user_id = t.user_id
         WHERE t.token_hash = :token_hash
           AND t.expires_at > :now
           AND u.account_status = \'active\''
    );
    $statement->execute([
        'token_hash' => $tokenHash,
        'now' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
    ]);

    $user = $statement->fetch();
    if ($user === false) {
        throw new ApiException(401, 'The bearer token is invalid or expired.');
    }

    return $user;
}

function authenticateDevice(PDO $pdo): array
{
    $deviceCode = trim($_SERVER['HTTP_X_DEVICE_CODE'] ?? '');
    $deviceSecret = $_SERVER['HTTP_X_DEVICE_SECRET'] ?? '';
    if ($deviceCode === '' || $deviceSecret === '') {
        throw new ApiException(401, 'Device credentials are required.');
    }

    $statement = $pdo->prepare(
        'SELECT device_id, device_code, device_secret_hash
         FROM devices
         WHERE device_code = :device_code
           AND device_status = \'active\''
    );
    $statement->execute(['device_code' => $deviceCode]);
    $device = $statement->fetch();

    if ($device === false || !hash_equals($device['device_secret_hash'], hash('sha256', $deviceSecret))) {
        throw new ApiException(401, 'The device credentials are invalid or inactive.');
    }

    return $device;
}

function createLoginToken(PDO $pdo, array $user): array
{
    $token = bin2hex(random_bytes(32));
    $expiresAt = (new DateTimeImmutable('+8 hours'))->format('Y-m-d H:i:s');
    $statement = $pdo->prepare(
        'INSERT INTO api_tokens (user_id, token_hash, expires_at)
         VALUES (:user_id, :token_hash, :expires_at)'
    );
    $statement->execute([
        'user_id' => $user['user_id'],
        'token_hash' => hash('sha256', $token),
        'expires_at' => $expiresAt,
    ]);

    return ['access_token' => $token, 'expires_at' => $expiresAt];
}
