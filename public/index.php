<?php

require_once dirname(__DIR__) . '/src/ApiException.php';
require_once dirname(__DIR__) . '/src/Http.php';
require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/Auth.php';
require_once dirname(__DIR__) . '/src/AttendanceService.php';
require_once dirname(__DIR__) . '/src/StudentService.php';
require_once dirname(__DIR__) . '/config/bootstrap.php';

try {
    $config = loadAppConfig();
    $pdo = Database::connect($config);

    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($path === '/api/v1/health' && $method === 'GET') {
        jsonResponse(200, ['ok' => true, 'database' => 'connected']);
    }

    if ($path === '/api/v1/auth/login' && $method === 'POST') {
        $body = readJsonBody();
        $username = $body['username'] ?? null;
        $password = $body['password'] ?? null;
        if (!is_string($username) || !is_string($password) || $username === '' || $password === '') {
            throw new ApiException(422, 'username and password are required.');
        }

        $statement = $pdo->prepare(
            'SELECT user_id, username, password_hash, role
             FROM users
             WHERE username = :username
               AND account_status = \'active\''
        );
        $statement->execute(['username' => $username]);
        $user = $statement->fetch();
        if ($user === false || !password_verify($password, $user['password_hash'])) {
            throw new ApiException(401, 'The username or password is incorrect.');
        }

        $token = createLoginToken($pdo, $user);
        jsonResponse(200, [
            'ok' => true,
            'token_type' => 'Bearer',
            'access_token' => $token['access_token'],
            'expires_at' => $token['expires_at'],
            'user' => ['username' => $user['username'], 'role' => $user['role']],
        ]);
    }

    if ($path === '/api/v1/attendance' && $method === 'POST') {
        $user = authenticateUser($pdo);
        $device = authenticateDevice($pdo);
        $result = AttendanceService::record($pdo, $user, $device, readJsonBody());
        jsonResponse(200, ['ok' => true] + $result);
    }

    if ($path === '/api/v1/students') {
        if ($method === 'GET') {
            $user = authenticateUser($pdo);
            $students = StudentService::search($pdo, $user, $_GET['search'] ?? null);
            jsonResponse(200, ['ok' => true, 'students' => $students]);
        }

        if ($method === 'POST') {
            $user = authenticateUser($pdo);
            $student = StudentService::register($pdo, $user, readJsonBody());
            jsonResponse(201, ['ok' => true, 'student' => $student]);
        }

        throw new ApiException(405, 'This HTTP method is not supported for the endpoint.');
    }

    if (preg_match('~^/api/v1/students/([0-9]+)$~D', $path, $matches) === 1) {
        if ($method !== 'PUT') {
            throw new ApiException(405, 'This HTTP method is not supported for the endpoint.');
        }

        $user = authenticateUser($pdo);
        $student = StudentService::update($pdo, $user, $matches[1], readJsonBody());
        jsonResponse(200, ['ok' => true, 'student' => $student]);
    }

    if (in_array($path, ['/api/v1/health', '/api/v1/auth/login', '/api/v1/attendance'], true)) {
        throw new ApiException(405, 'This HTTP method is not supported for the endpoint.');
    }

    throw new ApiException(404, 'Endpoint not found.');
} catch (ApiException $exception) {
    jsonResponse($exception->httpStatus, [
        'ok' => false,
        'error' => $exception->getMessage(),
    ] + $exception->extra);
} catch (Throwable $exception) {
    error_log((string) $exception);
    jsonResponse(500, ['ok' => false, 'error' => 'An unexpected server error occurred.']);
}
