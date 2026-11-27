<?php
declare(strict_types=1);

$config = require __DIR__ . '/config.php';
date_default_timezone_set($config['timezone'] ?? 'Africa/Addis_Ababa');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
session_name('dbu_registration');
session_set_cookie_params([
    'httponly' => true,
    'secure' => $https,
    'samesite' => 'Lax',
    'path' => '/',
]);
session_start();

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

function db(): PDO
{
    static $connection = null;
    global $config;
    if ($connection instanceof PDO) {
        return $connection;
    }
    $dsn = 'mysql:host=' . $config['db_host'] . ';port=' . $config['db_port']
        . ';dbname=' . $config['db_name'] . ';charset=utf8mb4';
    $connection = new PDO($dsn, $config['db_user'], $config['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $connection;
}

function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(string $message, int $status = 400): never
{
    respond(['error' => $message], $status);
}

function input(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_contains($contentType, 'application/json')) {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw === false ? '' : $raw, true);
        if (!is_array($data)) {
            fail('Invalid request data.');
        }
        return $data;
    }
    return $_POST;
}

function requiredString(array $data, string $key, int $maxLength, string $label): string
{
    $raw = $data[$key] ?? null;
    if (!is_string($raw)) {
        fail($label . ' must be text.');
    }
    $value = trim($raw);
    $length = preg_match_all('/./us', $value, $matches);
    if ($length === false) {
        fail($label . ' contains invalid text.');
    }
    if ($value === '' || $length > $maxLength) {
        fail($label . ' is required and must be no more than ' . $maxLength . ' characters.');
    }
    return $value;
}

function requireMethod(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
        header('Allow: ' . $method);
        fail('Method not allowed.', 405);
    }
}

function requireCsrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!isset($_SESSION['csrf_token']) || !is_string($sent) || !hash_equals($_SESSION['csrf_token'], $sent)) {
        fail('Your secure session has expired. Refresh the page and try again.', 419);
    }
}

function requireRole(string $role): array
{
    $user = $_SESSION['user'] ?? null;
    if (!is_array($user) || ($user['role'] ?? '') !== $role) {
        fail('Please sign in with an authorized account.', 401);
    }
    return $user;
}

function studentIdFor(PDO $pdo): string
{
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $candidate = 'DBU-' . date('Y') . '-' . str_pad((string)random_int(0, 99999), 5, '0', STR_PAD_LEFT);
        $check = $pdo->prepare('SELECT id FROM students WHERE student_id = ?');
        $check->execute([$candidate]);
        if (!$check->fetch()) {
            return $candidate;
        }
    }
    throw new RuntimeException('Could not generate a unique student ID.');
}

function csvCell(mixed $value): string
{
    $value = (string)$value;
    if (preg_match('/^[\s]*[=+\-@]/u', $value)) {
        return "'" . $value;
    }
    return $value;
}

$action = (string)($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($action === 'csrf') {
        requireMethod('GET');
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        respond(['token' => $_SESSION['csrf_token']]);
    }

    if ($action === 'departments') {
        requireMethod('GET');
        $rows = db()->query('SELECT id, name FROM departments ORDER BY name')->fetchAll();
        respond(['departments' => $rows]);
    }

    if ($action === 'academic-years') {
        requireMethod('GET');
        $rows = db()->query('SELECT id, name, is_active FROM academic_years ORDER BY name DESC')->fetchAll();
        respond(['academic_years' => $rows]);
    }

    if ($action === 'me') {
        requireMethod('GET');
        respond(['user' => $_SESSION['user'] ?? null]);
    }

    if ($action === 'register') {
        requireMethod('POST');
        requireCsrf();
        $data = input();
        $first = requiredString($data, 'first_name', 80, 'First name');
        $last = requiredString($data, 'last_name', 80, 'Last name');
        $gender = requiredString($data, 'gender', 30, 'Gender');
        if (!in_array($gender, ['Female', 'Male', 'Prefer not to say'], true)) {
            fail('Select a valid gender.');
        }
        $dob = requiredString($data, 'date_of_birth', 10, 'Date of birth');
        $date = DateTime::createFromFormat('!Y-m-d', $dob);
        if (!$date || $date->format('Y-m-d') !== $dob || $date >= new DateTime('today')) {
            fail('Enter a valid date of birth in the past.');
        }
        $departmentId = filter_var($data['department_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$departmentId || $departmentId < 1) {
            fail('Select a valid department.');
        }
        $address = requiredString($data, 'address', 240, 'Address');
        $phone = requiredString($data, 'phone', 30, 'Phone number');
        if (!preg_match('/^[0-9+().\-\s]{7,30}$/', $phone)) {
            fail('Enter a valid phone number.');
        }
        $email = strtolower(requiredString($data, 'email', 190, 'Email address'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            fail('Enter a valid email address.');
        }
        $password = $data['password'] ?? null;
        if (!is_string($password)) {
            fail('Password must be text.');
        }
        if (strlen($password) < 10 || strlen($password) > 200) {
            fail('Password must be between 10 and 200 characters.');
        }
        if (!isset($data['password_confirmation']) || !is_string($data['password_confirmation'])
            || !hash_equals($password, $data['password_confirmation'])) {
            fail('The passwords do not match.');
        }
        if (($data['confirm_accuracy'] ?? '') !== 'on') {
            fail('Please confirm that your information is accurate.');
        }
        $providedStudentId = $data['student_id'] ?? '';
        if (!is_string($providedStudentId)) {
            fail('Student ID must be text.');
        }
        $providedStudentId = trim($providedStudentId);
        $studentIdLength = preg_match_all('/./us', $providedStudentId, $matches);
        if ($studentIdLength === false || $studentIdLength > 40) {
            fail('Student ID must be no more than 40 characters.');
        }
        $departmentCheck = db()->prepare('SELECT id FROM departments WHERE id = ?');
        $departmentCheck->execute([$departmentId]);
        if (!$departmentCheck->fetch()) {
            fail('The selected department is no longer available.');
        }
        $statement = db()->prepare(
            'INSERT INTO students (student_id, first_name, last_name, gender, date_of_birth, department_id, address, phone, email, password_hash)
             VALUES (:student_id, :first_name, :last_name, :gender, :date_of_birth, :department_id, :address, :phone, :email, :password_hash)'
        );
        try {
            $statement->execute([
                'student_id' => $providedStudentId === '' ? null : $providedStudentId,
                'first_name' => $first, 'last_name' => $last, 'gender' => $gender, 'date_of_birth' => $dob,
                'department_id' => $departmentId, 'address' => $address, 'phone' => $phone,
                'email' => $email, 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                fail('That email address or Student ID is already registered.', 409);
            }
            throw $exception;
        }
        $reference = 'DBU-APP-' . date('Y') . '-' . str_pad((string)db()->lastInsertId(), 6, '0', STR_PAD_LEFT);
        respond(['message' => 'Application submitted for review.', 'reference' => $reference], 201);
    }

    if ($action === 'login') {
        requireMethod('POST');
        requireCsrf();
        $data = input();
        $identity = requiredString($data, 'identity', 100, 'Student ID or username');
        $password = $data['password'] ?? null;
        if (!is_string($password) || $password === '' || strlen($password) > 200) {
            fail('Enter your password.', 422);
        }
        $adminQuery = db()->prepare('SELECT id, username, password_hash FROM admins WHERE LOWER(username) = LOWER(?) LIMIT 1');
        $adminQuery->execute([$identity]);
        $admin = $adminQuery->fetch();
        if ($admin && password_verify($password, $admin['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => (int)$admin['id'], 'role' => 'admin', 'name' => $admin['username']];
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            respond(['user' => $_SESSION['user']]);
        }
        $studentQuery = db()->prepare(
            "SELECT id, student_id, first_name, last_name, email, password_hash, status
             FROM students WHERE UPPER(student_id) = UPPER(?) OR LOWER(email) = LOWER(?) LIMIT 1"
        );
        $studentQuery->execute([$identity, $identity]);
        $student = $studentQuery->fetch();
        if (!$student || !password_verify($password, $student['password_hash'])) {
            fail('The credentials are invalid.', 401);
        }
        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => (int)$student['id'], 'role' => 'student', 'name' => $student['first_name']];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        respond(['user' => $_SESSION['user']]);
    }

    if ($action === 'logout') {
        requireMethod('POST');
        requireCsrf();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], '', $params['secure'], $params['httponly']);
        }
        session_destroy();
        respond(['message' => 'Signed out.']);
    }

    if ($action === 'dashboard') {
        requireMethod('GET');
        $user = requireRole('student');
        $studentQuery = db()->prepare(
            "SELECT s.student_id, s.first_name, s.last_name, s.gender, s.date_of_birth, s.address, s.phone, s.email, s.status,
                    d.name AS department
             FROM students s JOIN departments d ON d.id = s.department_id WHERE s.id = ?"
        );
        $studentQuery->execute([$user['id']]);
        $student = $studentQuery->fetch();
        if (!$student) {
            fail('Student record could not be found.', 404);
        }
        $renewalQuery = db()->prepare(
            'SELECT a.name AS academic_year, r.status, r.submitted_at
             FROM renewals r JOIN academic_years a ON a.id = r.academic_year_id
             WHERE r.student_id = ? ORDER BY a.name DESC'
        );
        $renewalQuery->execute([$user['id']]);
        respond(['student' => $student, 'renewals' => $renewalQuery->fetchAll()]);
    }

    if ($action === 'renew') {
        requireMethod('POST');
        requireCsrf();
        $user = requireRole('student');
        $data = input();
        $yearId = filter_var($data['academic_year_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$yearId || $yearId < 1) {
            fail('Select a valid academic year.');
        }
        $yearQuery = db()->prepare('SELECT id, name, is_active FROM academic_years WHERE id = ?');
        $yearQuery->execute([$yearId]);
        $year = $yearQuery->fetch();
        if (!$year || (int)$year['is_active'] !== 1) {
            fail('Select the academic year currently open for registration.');
        }
        $studentQuery = db()->prepare('SELECT status FROM students WHERE id = ?');
        $studentQuery->execute([$user['id']]);
        $student = $studentQuery->fetch();
        if (!$student || $student['status'] !== 'approved') {
            fail('Only approved students can renew their registration.', 403);
        }
        try {
            $statement = db()->prepare('INSERT INTO renewals (student_id, academic_year_id) VALUES (?, ?)');
            $statement->execute([$user['id'], $yearId]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                fail('You have already submitted a registration for this academic year.', 409);
            }
            throw $exception;
        }
        respond(['message' => 'Your registration request for ' . $year['name'] . ' was submitted for review.'], 201);
    }

    if ($action === 'admin/summary') {
        requireMethod('GET');
        requireRole('admin');
        $result = db()->query(
            "SELECT
              (SELECT COUNT(*) FROM students WHERE status = 'approved') AS total_students,
              (SELECT COUNT(*) FROM departments) AS total_departments,
              (SELECT COUNT(*) FROM students WHERE status = 'pending') AS pending_applications,
              (SELECT COUNT(*) FROM renewals WHERE status = 'pending') AS pending_renewals"
        )->fetch();
        respond($result);
    }

    if ($action === 'admin/applications') {
        requireMethod('GET');
        requireRole('admin');
        $rows = db()->query(
            "SELECT s.id, s.first_name, s.last_name, s.email, s.created_at, d.name AS department
             FROM students s JOIN departments d ON d.id = s.department_id
             WHERE s.status = 'pending' ORDER BY s.created_at"
        )->fetchAll();
        respond(['applications' => $rows]);
    }

    if ($action === 'admin/application-review') {
        requireMethod('POST');
        requireCsrf();
        requireRole('admin');
        $data = input();
        $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $status = (string)($data['status'] ?? '');
        if (!$id || !in_array($status, ['approved', 'rejected'], true)) {
            fail('Select a valid application and review decision.');
        }
        $pdo = db();
        $pdo->beginTransaction();
        $query = $pdo->prepare('SELECT id, student_id, status FROM students WHERE id = ? FOR UPDATE');
        $query->execute([$id]);
        $application = $query->fetch();
        if (!$application || $application['status'] !== 'pending') {
            $pdo->rollBack();
            fail('This application has already been reviewed or no longer exists.', 409);
        }
        $studentId = $application['student_id'] ?: ($status === 'approved' ? studentIdFor($pdo) : null);
        $update = $pdo->prepare('UPDATE students SET student_id = ?, status = ? WHERE id = ?');
        $update->execute([$studentId, $status, $id]);
        $pdo->commit();
        respond(['message' => 'Application ' . $status . '.', 'student_id' => $studentId]);
    }

    if ($action === 'admin/renewals') {
        requireMethod('GET');
        requireRole('admin');
        $rows = db()->query(
            "SELECT r.id, r.submitted_at, s.student_id, s.first_name, s.last_name,
                    a.name AS academic_year
             FROM renewals r JOIN students s ON s.id = r.student_id
             JOIN academic_years a ON a.id = r.academic_year_id
             WHERE r.status = 'pending' ORDER BY r.submitted_at"
        )->fetchAll();
        respond(['renewals' => $rows]);
    }

    if ($action === 'admin/renewal-review') {
        requireMethod('POST');
        requireCsrf();
        requireRole('admin');
        $data = input();
        $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $status = (string)($data['status'] ?? '');
        if (!$id || !in_array($status, ['approved', 'rejected'], true)) {
            fail('Select a valid renewal and review decision.');
        }
        $statement = db()->prepare("UPDATE renewals SET status = ?, reviewed_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'pending'");
        $statement->execute([$status, $id]);
        if (!$statement->rowCount()) {
            fail('This renewal has already been reviewed or no longer exists.', 409);
        }
        respond(['message' => 'Renewal ' . $status . '.']);
    }

    if ($action === 'admin/students') {
        requireMethod('GET');
        requireRole('admin');
        $queryText = trim((string)($_GET['q'] ?? ''));
        if (strlen($queryText) > 100) {
            fail('Search text is too long.');
        }
        $like = '%' . $queryText . '%';
        $statement = db()->prepare(
            'SELECT s.id, s.student_id, s.first_name, s.last_name, s.email, s.status, d.name AS department
             FROM students s JOIN departments d ON d.id = s.department_id
             WHERE s.first_name LIKE ? OR s.last_name LIKE ? OR s.student_id LIKE ? OR s.email LIKE ?
             ORDER BY s.created_at DESC LIMIT 200'
        );
        $statement->execute([$like, $like, $like, $like]);
        respond(['students' => $statement->fetchAll()]);
    }

    if ($action === 'admin/student') {
        requireMethod('GET');
        requireRole('admin');
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            fail('A valid student record is required.');
        }
        $studentQuery = db()->prepare('SELECT id, first_name, last_name, department_id, email, phone, address FROM students WHERE id = ?');
        $studentQuery->execute([$id]);
        $student = $studentQuery->fetch();
        if (!$student) {
            fail('Student record not found.', 404);
        }
        respond(['student' => $student, 'departments' => db()->query('SELECT id, name FROM departments ORDER BY name')->fetchAll()]);
    }

    if ($action === 'admin/student-update') {
        requireMethod('POST');
        requireCsrf();
        requireRole('admin');
        $data = input();
        $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $departmentId = filter_var($data['department_id'] ?? null, FILTER_VALIDATE_INT);
        $first = requiredString($data, 'first_name', 80, 'First name');
        $last = requiredString($data, 'last_name', 80, 'Last name');
        $email = strtolower(requiredString($data, 'email', 190, 'Email address'));
        $phone = requiredString($data, 'phone', 30, 'Phone number');
        $address = requiredString($data, 'address', 240, 'Address');
        if (!$id || !$departmentId || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^[0-9+().\-\s]{7,30}$/', $phone)) {
            fail('Check the student details and try again.');
        }
        $statement = db()->prepare('UPDATE students SET first_name = ?, last_name = ?, department_id = ?, email = ?, phone = ?, address = ? WHERE id = ?');
        try {
            $statement->execute([$first, $last, $departmentId, $email, $phone, $address, $id]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                fail('That email address is already in use or the department is invalid.', 409);
            }
            throw $exception;
        }
        if (!$statement->rowCount()) {
            $check = db()->prepare('SELECT id FROM students WHERE id = ?');
            $check->execute([$id]);
            if (!$check->fetch()) {
                fail('Student record not found.', 404);
            }
        }
        respond(['message' => 'Student record updated.']);
    }

    if ($action === 'admin/department-create') {
        requireMethod('POST');
        requireCsrf();
        requireRole('admin');
        $name = requiredString(input(), 'name', 120, 'Department name');
        try {
            $statement = db()->prepare('INSERT INTO departments (name) VALUES (?)');
            $statement->execute([$name]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                fail('That department already exists.', 409);
            }
            throw $exception;
        }
        respond(['message' => 'Department added.'], 201);
    }

    if ($action === 'admin/department-delete') {
        requireMethod('POST');
        requireCsrf();
        requireRole('admin');
        $id = filter_var(input()['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            fail('A valid department is required.');
        }
        try {
            $statement = db()->prepare('DELETE FROM departments WHERE id = ?');
            $statement->execute([$id]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                fail('This department is assigned to student records and cannot be removed.', 409);
            }
            throw $exception;
        }
        if (!$statement->rowCount()) {
            fail('Department not found.', 404);
        }
        respond(['message' => 'Department removed.']);
    }

    if ($action === 'admin/academic-year-create') {
        requireMethod('POST');
        requireCsrf();
        requireRole('admin');
        $name = requiredString(input(), 'name', 40, 'Academic year');
        if (!preg_match('/^[0-9]{4}(\/[0-9]{4})?$/', $name)) {
            fail('Enter an academic year such as 2026/2027.');
        }
        try {
            $statement = db()->prepare('INSERT INTO academic_years (name) VALUES (?)');
            $statement->execute([$name]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                fail('That academic year already exists.', 409);
            }
            throw $exception;
        }
        respond(['message' => 'Academic year added.'], 201);
    }

    if ($action === 'admin/academic-year-active') {
        requireMethod('POST');
        requireCsrf();
        requireRole('admin');
        $id = filter_var(input()['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            fail('A valid academic year is required.');
        }
        $pdo = db();
        $pdo->beginTransaction();
        $exists = $pdo->prepare('SELECT id FROM academic_years WHERE id = ? FOR UPDATE');
        $exists->execute([$id]);
        if (!$exists->fetch()) {
            $pdo->rollBack();
            fail('Academic year not found.', 404);
        }
        $pdo->exec('UPDATE academic_years SET is_active = 0');
        $activate = $pdo->prepare('UPDATE academic_years SET is_active = 1 WHERE id = ?');
        $activate->execute([$id]);
        $pdo->commit();
        respond(['message' => 'Active academic year updated.']);
    }

    if ($action === 'admin/academic-year-delete') {
        requireMethod('POST');
        requireCsrf();
        requireRole('admin');
        $id = filter_var(input()['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            fail('A valid academic year is required.');
        }
        try {
            $statement = db()->prepare('DELETE FROM academic_years WHERE id = ?');
            $statement->execute([$id]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                fail('This academic year has registration records and cannot be removed.', 409);
            }
            throw $exception;
        }
        if (!$statement->rowCount()) {
            fail('Academic year not found.', 404);
        }
        respond(['message' => 'Academic year removed.']);
    }

    if ($action === 'admin/report') {
        requireMethod('GET');
        requireRole('admin');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="dbu-registration-report.csv"');
        $output = fopen('php://output', 'wb');
        if ($output === false) {
            fail('Could not create the report.', 500);
        }
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, ['Record type', 'Student ID', 'First name', 'Last name', 'Email', 'Department', 'Academic year', 'Status', 'Submitted at']);
        $rows = db()->query(
            "SELECT 'Student' AS record_type, s.student_id, s.first_name, s.last_name, s.email, d.name AS department,
                    '' AS academic_year, s.status, s.created_at AS submitted_at
             FROM students s JOIN departments d ON d.id = s.department_id
             UNION ALL
             SELECT 'Annual registration', s.student_id, s.first_name, s.last_name, s.email, d.name,
                    a.name, r.status, r.submitted_at
             FROM renewals r JOIN students s ON s.id = r.student_id
             JOIN departments d ON d.id = s.department_id
             JOIN academic_years a ON a.id = r.academic_year_id
             ORDER BY submitted_at DESC"
        );
        while ($row = $rows->fetch(PDO::FETCH_NUM)) {
            fputcsv($output, array_map('csvCell', $row));
        }
        fclose($output);
        exit;
    }

    fail('The requested endpoint does not exist.', 404);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('DBU registration API: ' . $exception->getMessage());
    fail('The server could not complete this request. Please try again later.', 500);
}
