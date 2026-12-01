<?php

final class AttendanceService
{
    public static function record(PDO $pdo, array $user, array $device, array $body): array
    {
        if (!in_array($user['role'], ['admin', 'worker'], true)) {
            throw new ApiException(403, 'This account cannot record meal attendance.');
        }

        $cardToken = $body['card_token'] ?? null;
        $mealName = $body['meal_type'] ?? null;
        $requestId = $body['request_id'] ?? null;

        if (!is_string($cardToken) || strlen($cardToken) < 32 || strlen($cardToken) > 128) {
            throw new ApiException(422, 'card_token must be a valid card token.');
        }
        if (!is_string($mealName) || !in_array(strtolower($mealName), ['breakfast', 'lunch', 'dinner'], true)) {
            throw new ApiException(422, 'meal_type must be Breakfast, Lunch or Dinner.');
        }
        if (!is_string($requestId) || !preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $requestId
        )) {
            throw new ApiException(422, 'request_id must be a UUID.');
        }

        $pdo->beginTransaction();
        try {
            $cardStatement = $pdo->prepare(
                'SELECT s.student_id, s.university_id, s.full_name
                 FROM meal_cards c
                 JOIN students s ON s.student_id = c.student_id
                 WHERE c.token_hash = :token_hash
                   AND c.card_status = \'active\'
                   AND c.revoked_at IS NULL
                   AND s.status = \'active\''
            );
            $cardStatement->execute(['token_hash' => hash('sha256', $cardToken)]);
            $student = $cardStatement->fetch();
            if ($student === false) {
                throw new ApiException(404, 'The card or student is inactive or not registered.');
            }

            $now = new DateTimeImmutable('now');
            $mealStatement = $pdo->prepare(
                'SELECT ms.session_id, ms.start_time, ms.end_time
                 FROM meal_sessions ms
                 JOIN meal_types mt ON mt.meal_type_id = ms.meal_type_id
                 WHERE LOWER(mt.meal_name) = :meal_name
                   AND ms.service_date = :service_date
                   AND ms.session_status = \'open\''
            );
            $mealStatement->execute([
                'meal_name' => strtolower($mealName),
                'service_date' => $now->format('Y-m-d'),
            ]);
            $mealSession = $mealStatement->fetch();
            if (
                $mealSession === false
                || $now->format('H:i:s') < $mealSession['start_time']
                || $now->format('H:i:s') > $mealSession['end_time']
            ) {
                throw new ApiException(409, 'There is no open meal session at the current time.');
            }

            $existingStatement = $pdo->prepare(
                'SELECT attendance_id, student_id, session_id, request_id, recorded_at
                 FROM attendance
                 WHERE request_id = :request_id
                    OR (student_id = :student_id AND session_id = :session_id)
                 LIMIT 1'
            );
            $existingStatement->execute([
                'request_id' => strtolower($requestId),
                'student_id' => $student['student_id'],
                'session_id' => $mealSession['session_id'],
            ]);
            $existing = $existingStatement->fetch();

            if ($existing !== false) {
                $pdo->commit();
                if (
                    (int) $existing['student_id'] === (int) $student['student_id']
                    && (int) $existing['session_id'] === (int) $mealSession['session_id']
                    && strtolower($existing['request_id']) === strtolower($requestId)
                ) {
                    return self::attendanceResult($existing, $student, 'already_recorded');
                }

                throw new ApiException(409, 'Attendance has already been recorded for this student and meal.');
            }

            $insertStatement = $pdo->prepare(
                'INSERT INTO attendance (student_id, session_id, device_id, recorded_by, request_id)
                 VALUES (:student_id, :session_id, :device_id, :recorded_by, :request_id)'
            );
            $insertStatement->execute([
                'student_id' => $student['student_id'],
                'session_id' => $mealSession['session_id'],
                'device_id' => $device['device_id'],
                'recorded_by' => $user['user_id'],
                'request_id' => strtolower($requestId),
            ]);
            $attendanceId = (int) $pdo->lastInsertId();

            $auditStatement = $pdo->prepare(
                'INSERT INTO audit_logs (user_id, device_id, action, details)
                 VALUES (:user_id, :device_id, \'attendance.recorded\', :details)'
            );
            $auditStatement->execute([
                'user_id' => $user['user_id'],
                'device_id' => $device['device_id'],
                'details' => json_encode([
                    'attendance_id' => $attendanceId,
                    'student_id' => (int) $student['student_id'],
                    'session_id' => (int) $mealSession['session_id'],
                ], JSON_THROW_ON_ERROR),
            ]);

            $pdo->commit();
            return [
                'attendance_id' => $attendanceId,
                'status' => 'recorded',
                'student' => [
                    'university_id' => $student['university_id'],
                    'full_name' => $student['full_name'],
                ],
                'recorded_at' => $now->format(DateTimeInterface::ATOM),
            ];
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (($exception->errorInfo[1] ?? null) === 1062) {
                if (isset($student, $mealSession)) {
                    $retryStatement = $pdo->prepare(
                        'SELECT attendance_id, student_id, session_id, request_id, recorded_at
                         FROM attendance
                         WHERE request_id = :request_id'
                    );
                    $retryStatement->execute(['request_id' => strtolower($requestId)]);
                    $retry = $retryStatement->fetch();
                    if (
                        $retry !== false
                        && (int) $retry['student_id'] === (int) $student['student_id']
                        && (int) $retry['session_id'] === (int) $mealSession['session_id']
                    ) {
                        return self::attendanceResult($retry, $student, 'already_recorded');
                    }
                }
                throw new ApiException(409, 'Attendance has already been recorded for this student and meal.');
            }
            throw $exception;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function attendanceResult(array $attendance, array $student, string $status): array
    {
        return [
            'attendance_id' => (int) $attendance['attendance_id'],
            'status' => $status,
            'student' => [
                'university_id' => $student['university_id'],
                'full_name' => $student['full_name'],
            ],
            'recorded_at' => $attendance['recorded_at'],
        ];
    }
}
