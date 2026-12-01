<?php

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Database.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This command can only be run from the command line.\n");
    exit(1);
}

$csvPath = $argv[1] ?? '';
if ($csvPath === '' || !is_file($csvPath) || !is_readable($csvPath)) {
    fwrite(STDERR, "Usage: php bin/import_students.php <readable-csv-file>\n");
    exit(1);
}

$file = fopen($csvPath, 'rb');
if ($file === false) {
    fwrite(STDERR, "Could not open the CSV file.\n");
    exit(1);
}

try {
    $headers = fgetcsv($file, 0, ',', '"', '');
    if ($headers === false) {
        throw new RuntimeException('The CSV file is empty.');
    }
    $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
    $requiredHeaders = ['university_id', 'full_name', 'department', 'study_year'];
    if ($headers !== $requiredHeaders) {
        throw new RuntimeException(
            'CSV header must be exactly: university_id,full_name,department,study_year'
        );
    }

    $pdo = Database::connect(loadAppConfig());
    $insert = $pdo->prepare(
        'INSERT INTO students (university_id, full_name, department, study_year)
         VALUES (:university_id, :full_name, :department, :study_year)'
    );
    $pdo->beginTransaction();
    $lineNumber = 1;
    $imported = 0;

    while (($row = fgetcsv($file, 0, ',', '"', '')) !== false) {
        $lineNumber++;
        if ($row === [null] || $row === []) {
            continue;
        }
        if (count($row) !== count($requiredHeaders)) {
            throw new RuntimeException("CSV line {$lineNumber} has the wrong number of columns.");
        }

        $values = array_map(static fn ($value): string => trim((string) $value), $row);
        if ($values[0] === '' || $values[1] === '') {
            throw new RuntimeException("CSV line {$lineNumber} is missing a university ID or full name.");
        }
        if (strlen($values[0]) > 50 || strlen($values[1]) > 150
            || strlen($values[2]) > 120 || strlen($values[3]) > 30) {
            throw new RuntimeException("CSV line {$lineNumber} contains a value that exceeds the database limit.");
        }

        try {
            $insert->execute([
                'university_id' => $values[0],
                'full_name' => $values[1],
                'department' => $values[2] === '' ? null : $values[2],
                'study_year' => $values[3] === '' ? null : $values[3],
            ]);
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) === 1062) {
                throw new RuntimeException(
                    "CSV line {$lineNumber} repeats a university ID already in the file or database.",
                    0,
                    $exception
                );
            }
            throw $exception;
        }
        $imported++;
    }

    $audit = $pdo->prepare(
        'INSERT INTO audit_logs (action, details)
         VALUES (\'students.imported\', :details)'
    );
    $audit->execute([
        'details' => json_encode(['student_count' => $imported], JSON_THROW_ON_ERROR),
    ]);
    $pdo->commit();
    fwrite(STDOUT, "Imported {$imported} student(s).\n");
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Import failed; no students were imported. " . $exception->getMessage() . "\n");
    exit(1);
} finally {
    fclose($file);
}
