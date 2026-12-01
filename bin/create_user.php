<?php

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Database.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This command can only be run from the command line.\n");
    exit(1);
}

$username = trim($argv[1] ?? '');
$role = strtolower(trim($argv[2] ?? ''));
if ($username === '' || strlen($username) > 80 || !in_array($role, ['admin', 'worker'], true)) {
    fwrite(STDERR, "Usage: php bin/create_user.php <username> <admin|worker>\n");
    exit(1);
}

fwrite(STDOUT, "Password (input is visible in this terminal): ");
$password = trim((string) fgets(STDIN));
if (strlen($password) < 12) {
    fwrite(STDERR, "Use a password of at least 12 characters.\n");
    exit(1);
}

try {
    $pdo = Database::connect(loadAppConfig());
    $pdo->beginTransaction();
    $statement = $pdo->prepare(
        'INSERT INTO users (username, password_hash, role)
         VALUES (:username, :password_hash, :role)'
    );
    $statement->execute([
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'role' => $role,
    ]);
    $userId = (int) $pdo->lastInsertId();
    $audit = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action, details)
         VALUES (:user_id, \'user.created\', :details)'
    );
    $audit->execute([
        'user_id' => $userId,
        'details' => json_encode(['username' => $username, 'role' => $role], JSON_THROW_ON_ERROR),
    ]);
    $pdo->commit();
    fwrite(STDOUT, "Created {$role} account '{$username}'.\n");
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Could not create account: " . $exception->getMessage() . "\n");
    exit(1);
}
