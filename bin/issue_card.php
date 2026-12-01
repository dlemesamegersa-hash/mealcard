<?php

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Database.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This command can only be run from the command line.\n");
    exit(1);
}

$universityId = trim($argv[1] ?? '');
if ($universityId === '') {
    fwrite(STDERR, "Usage: php bin/issue_card.php <university-id>\n");
    exit(1);
}

try {
    $pdo = Database::connect(loadAppConfig());
    $pdo->beginTransaction();

    $studentStatement = $pdo->prepare(
        'SELECT student_id FROM students
         WHERE university_id = :university_id AND status = \'active\'
         FOR UPDATE'
    );
    $studentStatement->execute(['university_id' => $universityId]);
    $student = $studentStatement->fetch();
    if ($student === false) {
        throw new RuntimeException('No active student was found with that university ID.');
    }

    $revokeStatement = $pdo->prepare(
        'UPDATE meal_cards
         SET card_status = \'revoked\', revoked_at = NOW()
         WHERE student_id = :student_id AND card_status = \'active\''
    );
    $revokeStatement->execute(['student_id' => $student['student_id']]);

    $token = bin2hex(random_bytes(32));
    $insertStatement = $pdo->prepare(
        'INSERT INTO meal_cards (student_id, token_hash)
         VALUES (:student_id, :token_hash)'
    );
    $insertStatement->execute([
        'student_id' => $student['student_id'],
        'token_hash' => hash('sha256', $token),
    ]);
    $audit = $pdo->prepare(
        'INSERT INTO audit_logs (action, details)
         VALUES (\'card.issued\', :details)'
    );
    $audit->execute([
        'details' => json_encode([
            'student_id' => (int) $student['student_id'],
            'university_id' => $universityId,
        ], JSON_THROW_ON_ERROR),
    ]);
    $pdo->commit();

    fwrite(STDOUT, "Card issued. Encode this token in the student's QR code and store it securely:\n{$token}\n");
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Could not issue card: " . $exception->getMessage() . "\n");
    exit(1);
}
