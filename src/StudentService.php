<?php

final class StudentService
{
    private const SEARCH_LIMIT = 50;

    public static function register(PDO $pdo, array $user, array $body): array
    {
        self::requireRole($user, ['admin']);
        self::requireAllowedFields($body, ['university_id', 'full_name', 'department', 'study_year']);

        $universityId = self::textValue($body['university_id'] ?? null, 'university_id', 50, true);
        $fullName = self::textValue($body['full_name'] ?? null, 'full_name', 150, true);
        $department = self::textValue($body['department'] ?? null, 'department', 120, false);
        $studyYear = self::textValue($body['study_year'] ?? null, 'study_year', 30, false);

        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare(
                'INSERT INTO students (university_id, full_name, department, study_year)
                 VALUES (:university_id, :full_name, :department, :study_year)'
            );
            $statement->execute([
                'university_id' => $universityId,
                'full_name' => $fullName,
                'department' => $department,
                'study_year' => $studyYear,
            ]);
            $studentId = $pdo->lastInsertId();

            self::writeAuditLog($pdo, $user, 'student.registered', [
                'student_id' => $studentId,
                'university_id' => $universityId,
            ]);

            $student = self::findStudent($pdo, $studentId);
            $pdo->commit();

            return $student;
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (($exception->errorInfo[1] ?? null) === 1062) {
                throw new ApiException(409, 'A student with this university_id already exists.');
            }
            throw $exception;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function update(PDO $pdo, array $user, string $studentId, array $body): array
    {
        self::requireRole($user, ['admin']);
        self::validateStudentId($studentId);
        self::requireAllowedFields($body, ['full_name', 'department', 'study_year', 'status']);
        if ($body === []) {
            throw new ApiException(422, 'At least one student field must be provided.');
        }

        $updates = [];
        if (array_key_exists('full_name', $body)) {
            $updates['full_name'] = self::textValue($body['full_name'], 'full_name', 150, true);
        }
        if (array_key_exists('department', $body)) {
            $updates['department'] = self::textValue($body['department'], 'department', 120, false);
        }
        if (array_key_exists('study_year', $body)) {
            $updates['study_year'] = self::textValue($body['study_year'], 'study_year', 30, false);
        }
        if (array_key_exists('status', $body)) {
            if (!is_string($body['status']) || !in_array($body['status'], ['active', 'inactive'], true)) {
                throw new ApiException(422, 'status must be active or inactive.');
            }
            $updates['status'] = $body['status'];
        }

        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare(
                'SELECT student_id, university_id, full_name, department, study_year, status, created_at
                 FROM students
                 WHERE student_id = :student_id
                 FOR UPDATE'
            );
            $statement->execute(['student_id' => $studentId]);
            $currentStudent = $statement->fetch();
            if ($currentStudent === false) {
                throw new ApiException(404, 'Student not found.');
            }

            $changedFields = [];
            $assignments = [];
            $parameters = ['student_id' => $studentId];
            foreach ($updates as $field => $value) {
                if ($currentStudent[$field] === $value) {
                    continue;
                }
                $changedFields[] = $field;
                $assignments[] = $field . ' = :' . $field;
                $parameters[$field] = $value;
            }

            if ($assignments !== []) {
                $updateStatement = $pdo->prepare(
                    'UPDATE students SET ' . implode(', ', $assignments) . ' WHERE student_id = :student_id'
                );
                $updateStatement->execute($parameters);

                self::writeAuditLog($pdo, $user, 'student.updated', [
                    'student_id' => $studentId,
                    'fields' => $changedFields,
                ]);
            }

            $student = self::findStudent($pdo, $studentId);
            $pdo->commit();

            return $student;
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function search(PDO $pdo, array $user, mixed $search): array
    {
        self::requireRole($user, ['admin', 'worker']);
        $search = self::textValue($search, 'search', 100, true);
        if (self::textLength($search) < 2) {
            throw new ApiException(422, 'search must contain at least 2 characters.');
        }

        $namePattern = strtr($search, ['=' => '==', '%' => '=%', '_' => '=_']) . '%';
        $statement = $pdo->prepare(
            'SELECT student_id, university_id, full_name, department, study_year, status, created_at
             FROM students
             WHERE university_id = :university_id
                OR full_name LIKE :name_pattern ESCAPE \'=\'
             ORDER BY full_name, university_id
             LIMIT ' . self::SEARCH_LIMIT
        );
        $statement->execute([
            'university_id' => $search,
            'name_pattern' => $namePattern,
        ]);
        $students = $statement->fetchAll();

        if ($user['role'] === 'worker') {
            return array_map(
                static fn (array $student): array => [
                    'university_id' => $student['university_id'],
                    'full_name' => $student['full_name'],
                    'status' => $student['status'],
                ],
                $students
            );
        }

        return $students;
    }

    private static function findStudent(PDO $pdo, string $studentId): array
    {
        $statement = $pdo->prepare(
            'SELECT student_id, university_id, full_name, department, study_year, status, created_at
             FROM students
             WHERE student_id = :student_id'
        );
        $statement->execute(['student_id' => $studentId]);
        $student = $statement->fetch();
        if ($student === false) {
            throw new RuntimeException('Student record could not be loaded after saving.');
        }

        return $student;
    }

    private static function writeAuditLog(PDO $pdo, array $user, string $action, array $details): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO audit_logs (user_id, device_id, action, details)
             VALUES (:user_id, NULL, :action, :details)'
        );
        $statement->execute([
            'user_id' => $user['user_id'],
            'action' => $action,
            'details' => json_encode($details, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }

    private static function requireRole(array $user, array $allowedRoles): void
    {
        if (!isset($user['role']) || !in_array($user['role'], $allowedRoles, true)) {
            throw new ApiException(403, 'This account does not have permission to manage student records.');
        }
    }

    private static function requireAllowedFields(array $body, array $allowedFields): void
    {
        foreach (array_keys($body) as $field) {
            if (!in_array($field, $allowedFields, true)) {
                throw new ApiException(422, 'Unsupported student field: ' . $field);
            }
        }
    }

    private static function textValue(mixed $value, string $field, int $maxLength, bool $required): ?string
    {
        if ($value === null && !$required) {
            return null;
        }
        if (!is_string($value)) {
            throw new ApiException(422, $field . ' must be a string.');
        }

        $value = trim($value);
        if ($value === '' && !$required) {
            return null;
        }
        if ($value === '' || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new ApiException(422, $field . ' is required and must not contain control characters.');
        }

        $length = self::textLength($value);
        if ($length > $maxLength) {
            throw new ApiException(422, $field . ' must be no more than ' . $maxLength . ' characters.');
        }

        return $value;
    }

    private static function textLength(string $value): int
    {
        $length = preg_match_all('/./us', $value);
        if ($length === false) {
            throw new ApiException(422, 'Text fields must contain valid UTF-8.');
        }

        return $length;
    }

    private static function validateStudentId(string $studentId): void
    {
        if (
            !preg_match('/^[1-9][0-9]{0,19}$/', $studentId)
            || (strlen($studentId) === 20 && strcmp($studentId, '18446744073709551615') > 0)
        ) {
            throw new ApiException(404, 'Student not found.');
        }
    }
}
