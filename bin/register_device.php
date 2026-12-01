<?php

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Database.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This command can only be run from the command line.\n");
    exit(1);
}

$code = trim($argv[1] ?? '');
$name = trim($argv[2] ?? '');
if ($code === '' || strlen($code) > 100 || $name === '' || strlen($name) > 100) {
    fwrite(STDERR, "Usage: php bin/register_device.php <device-code> <device-name>\n");
    exit(1);
}

try {
    $pdo = Database::connect(loadAppConfig());
    $secret = bin2hex(random_bytes(32));
    $pdo->beginTransaction();
    $statement = $pdo->prepare(
        'INSERT INTO devices (device_name, device_code, device_secret_hash)
         VALUES (:device_name, :device_code, :device_secret_hash)'
    );
    $statement->execute([
        'device_name' => $name,
        'device_code' => $code,
        'device_secret_hash' => hash('sha256', $secret),
    ]);
    $deviceId = (int) $pdo->lastInsertId();
    $audit = $pdo->prepare(
        'INSERT INTO audit_logs (device_id, action, details)
         VALUES (:device_id, \'device.registered\', :details)'
    );
    $audit->execute([
        'device_id' => $deviceId,
        'details' => json_encode(['device_code' => $code, 'device_name' => $name], JSON_THROW_ON_ERROR),
    ]);
    $pdo->commit();

    fwrite(STDOUT, "Device registered. Save this secret now; it cannot be retrieved later:\n{$secret}\n");
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Could not register device: " . $exception->getMessage() . "\n");
    exit(1);
}
