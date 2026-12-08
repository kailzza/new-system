<?php
// BrightPath JSON API:  api/index.php?action=<name>
require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', // cookie only over HTTPS when the site uses it
]);
session_start();

const LEVELS = ['College', 'Senior High'];
const MUNICIPALITIES = ['All', 'Bayambang', 'Malasiqui', 'San Carlos', 'Lingayen', 'Dagupan', 'Urdaneta', 'Alaminos'];

function out($data, int $code = 200): void { http_response_code($code); echo json_encode($data); exit; }
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }
function currentUser(): ?array {
    $u = $_SESSION['user'] ?? null;
    if (!$u) return null;
    // Re-check the account every request, so an admin's suspension takes effect immediately.
    $st = db()->prepare('SELECT role, status FROM users WHERE id = ?');
    $st->execute([$u['id']]);
    $row = $st->fetch();
    if (!$row || in_array($row['status'], ['rejected', 'suspended'], true)) { $_SESSION = []; return null; }
    $u['role'] = $row['role'];
    $u['status'] = $row['status'];
    $_SESSION['user'] = $u;
    return $u;
}
function need(?string $role = null): array {
    $u = currentUser();
    if (!$u) fail('Please log in first.', 401);
    if ($role !== null && $u['role'] !== $role) fail('You are not allowed to do that.', 403);
    return $u;
}
function text($v, int $max): string { return mb_substr(trim((string)($v ?? '')), 0, $max); }

$action = $_GET['action'] ?? '';
$in = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Custom header + JSON body: a cross-site form post cannot send these (basic CSRF protection).
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') fail('Bad request.', 403);
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) $in = [];
}

function startSession(array $row): void {
    session_regenerate_id(true);
    $providerId = null;
    if ($row['role'] === 'provider') {
        $st = db()->prepare('SELECT id FROM providers WHERE user_id = ?');
        $st->execute([$row['id']]);
        $providerId = $st->fetchColumn() ?: null;
    }
    $_SESSION['user'] = ['id' => (int)$row['id'], 'name' => $row['name'], 'email' => $row['email'],
                         'role' => $row['role'], 'status' => $row['status'] ?? 'active', 'provider_id' => $providerId ? (int)$providerId : null];
}

try {
    switch ($action) {

    case 'bootstrap': {
        $pdo = db();
        $u = currentUser();
        // Scholarships/providers of grantors that are not approved (or are suspended) stay hidden from everyone but admins.
        $vis = ($u && $u['role'] === 'admin') ? '1 = 1' : "(pu.id IS NULL OR pu.status = 'active')";

        $reqs = [];
        foreach ($pdo->query('SELECT scholarship_id, name FROM scholarship_requirements ORDER BY id') as $r) {
            $reqs[$r['scholarship_id']][] = $r['name'];
        }
        $scholarships = $pdo->query(
            'SELECT s.id, s.provider_id, s.title, s.description, s.level, s.municipality, s.benefits, s.deadline, p.name AS provider
               FROM scholarships s JOIN providers p ON p.id = s.provider_id LEFT JOIN users pu ON pu.id = p.user_id WHERE ' . $vis . ' ORDER BY s.deadline, s.id'
        )->fetchAll();
        foreach ($scholarships as &$s) { $s['id'] = (int)$s['id']; $s['provider_id'] = (int)$s['provider_id']; $s['requirements'] = $reqs[$s['id']] ?? []; }
        unset($s);
        $providers = $pdo->query('SELECT p.id, p.name, p.`type`, p.description, p.email, p.phone, p.website FROM providers p LEFT JOIN users pu ON pu.id = p.user_id WHERE ' . $vis . ' ORDER BY p.id')->fetchAll();
        foreach ($providers as &$p) { $p['id'] = (int)$p['id']; }
        unset($p);

        $res = ['user' => null, 'scholarships' => $scholarships, 'providers' => $providers,
                'applications' => [], 'savedIds' => [], 'appliedIds' => [], 'checkedItems' => new stdClass()];

        if ($u) {
            // The UI treats a provider's user.id as their provider id, so send that for providers.
            $res['user'] = ['id' => $u['role'] === 'provider' ? (int)$u['provider_id'] : $u['id'],
                            'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'], 'status' => $u['status'] ?? 'active'];
            $appSql = 'SELECT a.id, a.scholarship_id, a.student_id, CONCAT(a.first_name, " ", a.last_name) AS student_name,
                              DATE(a.created_at) AS date, a.status, a.gwa, a.phone, a.address, a.school, a.course, a.year_level AS yearLevel
                         FROM applications a ';
            if ($u['role'] === 'student') {
                $st = $pdo->prepare('SELECT scholarship_id FROM student_scholarships WHERE student_id = ? AND saved = 1');
                $st->execute([$u['id']]);
                $res['savedIds'] = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

                $st = $pdo->prepare('SELECT scholarship_id FROM student_scholarships WHERE student_id = ? AND marked_applied = 1
                                     UNION SELECT scholarship_id FROM applications WHERE student_id = ?');
                $st->execute([$u['id'], $u['id']]);
                $res['appliedIds'] = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

                $st = $pdo->prepare('SELECT requirement FROM checklist_items WHERE student_id = ?');
                $st->execute([$u['id']]);
                $checked = [];
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $r) $checked[$r] = true;
                $res['checkedItems'] = (object)$checked;

                $st = $pdo->prepare($appSql . 'WHERE a.student_id = ?');
                $st->execute([$u['id']]);
                $res['applications'] = $st->fetchAll();
            } elseif ($u['role'] === 'admin') {
                $res['adminUsers'] = $pdo->query("SELECT u.id, u.name, u.email, u.role, u.status, DATE(u.created_at) AS joined,
                        (SELECT COUNT(*) FROM scholarships s JOIN providers p ON p.id = s.provider_id WHERE p.user_id = u.id) AS grants,
                        (SELECT COUNT(*) FROM applications a WHERE a.student_id = u.id) AS apps
                    FROM users u ORDER BY (u.status = 'pending') DESC, u.created_at DESC")->fetchAll();
                foreach ($res['adminUsers'] as &$au) { $au['id'] = (int)$au['id']; $au['grants'] = (int)$au['grants']; $au['apps'] = (int)$au['apps']; }
                unset($au);
            } else {
                $st = $pdo->prepare($appSql . 'JOIN scholarships s ON s.id = a.scholarship_id WHERE s.provider_id = ? ORDER BY a.created_at DESC');
                $st->execute([$u['provider_id']]);
                $res['applications'] = $st->fetchAll();
            }
            $docs = [];
            if ($res['applications']) {
                $ids = array_column($res['applications'], 'id');
                $st = $pdo->prepare('SELECT application_id, requirement FROM application_documents WHERE application_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
                $st->execute($ids);
                foreach ($st->fetchAll() as $d) $docs[$d['application_id']][$d['requirement']] = true;
            }
            foreach ($res['applications'] as &$a) {
                $a['id'] = (int)$a['id']; $a['scholarship_id'] = (int)$a['scholarship_id']; $a['student_id'] = (int)$a['student_id'];
                $a['documents'] = (object)($docs[$a['id']] ?? []);
            }
            unset($a);
        }
        out($res);
    }

    case 'register': {
        $name  = text($in['name'] ?? '', 120);
        $email = strtolower(text($in['email'] ?? '', 190));
        $pw    = (string)($in['password'] ?? '');
        $role  = ($in['role'] ?? '') === 'provider' ? 'provider' : 'student';
        if ($name === '') fail('Please enter your name.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Please enter a valid email address.');
        if (strlen($pw) < 8) fail('Password must be at least 8 characters.');
        if (strlen($pw) > 200) fail('Password is too long.');

        $pdo = db();
        $st = $pdo->prepare('SELECT 1 FROM users WHERE email = ?');
        $st->execute([$email]);
        if ($st->fetchColumn()) fail('An account with this email already exists. Please log in.');

        $status = $role === 'provider' ? 'pending' : 'active';   // grantors must be approved by an admin
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
            ->execute([$name, $email, password_hash($pw, PASSWORD_DEFAULT), $role, $status]);
        $uid = (int)$pdo->lastInsertId();
        if ($role === 'provider') {
            // Claim an existing unclaimed provider with this email, otherwise create a new one.
            $st = $pdo->prepare('SELECT id FROM providers WHERE LOWER(email) = ? AND user_id IS NULL');
            $st->execute([$email]);
            $pid = $st->fetchColumn();
            if ($pid) {
                $pdo->prepare('UPDATE providers SET user_id = ? WHERE id = ?')->execute([$uid, $pid]);
            } else {
                $pdo->prepare('INSERT INTO providers (user_id, name, `type`, description, email, phone, website) VALUES (?, ?, "Organization", "New scholarship provider.", ?, "N/A", "N/A")')
                    ->execute([$uid, $name, $email]);
            }
        }
        $pdo->commit();
        startSession(['id' => $uid, 'name' => $name, 'email' => $email, 'role' => $role, 'status' => $status]);
        out(['ok' => true]);
    }

    case 'login': {
        $email = strtolower(text($in['email'] ?? '', 190));
        $st = db()->prepare('SELECT id, name, email, password_hash, role, status FROM users WHERE email = ?');
        $st->execute([$email]);
        $row = $st->fetch();
        if (!$row || !password_verify((string)($in['password'] ?? ''), $row['password_hash'])) fail('Incorrect email or password.', 401);
        if (in_array($row['status'], ['rejected', 'suspended'], true)) fail('This account is ' . $row['status'] . '. Please contact the administrator.', 403);
        startSession($row);
        out(['ok' => true]);
    }

    case 'logout': {
        $_SESSION = [];
        session_destroy();
        out(['ok' => true]);
    }

    case 'toggle_save':
    case 'toggle_applied': {
        $u = need('student');
        $sid = (int)($in['scholarship_id'] ?? 0);
        $col = $action === 'toggle_save' ? 'saved' : 'marked_applied';
        $st = db()->prepare('SELECT 1 FROM scholarships WHERE id = ?');
        $st->execute([$sid]);
        if (!$st->fetchColumn()) fail('Scholarship not found.', 404);
        // $col is one of two fixed strings above, never user input.
        db()->prepare("INSERT INTO student_scholarships (student_id, scholarship_id, $col) VALUES (?, ?, 1)
                       ON DUPLICATE KEY UPDATE $col = 1 - $col")->execute([$u['id'], $sid]);
        out(['ok' => true]);
    }

    case 'toggle_check': {
        $u = need('student');
        $req = text($in['requirement'] ?? '', 160);
        if ($req === '') fail('Missing requirement.');
        $ins = db()->prepare('INSERT IGNORE INTO checklist_items (student_id, requirement) VALUES (?, ?)');
        $ins->execute([$u['id'], $req]);
        if ($ins->rowCount() === 0) {
            db()->prepare('DELETE FROM checklist_items WHERE student_id = ? AND requirement = ?')->execute([$u['id'], $req]);
        }
        out(['ok' => true]);
    }

    case 'submit_application': {
        $u = need('student');
        $pdo = db();
        $sid = (int)($in['scholarship_id'] ?? 0);
        $st = $pdo->prepare('SELECT id, deadline FROM scholarships WHERE id = ?');
        $st->execute([$sid]);
        $sch = $st->fetch();
        if (!$sch) fail('Scholarship not found.', 404);
        if ($sch['deadline'] < date('Y-m-d')) fail('This scholarship is already closed.');

        $f = ['first' => text($in['firstName'] ?? '', 80), 'last' => text($in['lastName'] ?? '', 80), 'phone' => text($in['phone'] ?? '', 40),
              'address' => text($in['address'] ?? '', 255), 'school' => text($in['school'] ?? '', 160),
              'course' => text($in['course'] ?? '', 160), 'year' => text($in['yearLevel'] ?? '', 60)];
        foreach ($f as $v) if ($v === '') fail('Please complete all required fields.');
        if (!preg_match('/^[0-9+\-\s()]{7,}$/', $f['phone'])) fail('Please enter a valid phone number.');
        $gwa = (float)($in['gwa'] ?? 0);
        if ($gwa < 1 || $gwa > 5) fail('GWA must be between 1.00 and 5.00.');

        $st = $pdo->prepare('SELECT name FROM scholarship_requirements WHERE scholarship_id = ?');
        $st->execute([$sid]);
        $required = $st->fetchAll(PDO::FETCH_COLUMN);
        $docs = is_array($in['documents'] ?? null) ? $in['documents'] : [];
        foreach ($required as $r) if (!in_array($r, $docs, true)) fail('Please upload all required documents.');

        $st = $pdo->prepare('SELECT 1 FROM applications WHERE scholarship_id = ? AND student_id = ?');
        $st->execute([$sid, $u['id']]);
        if ($st->fetchColumn()) fail('You have already applied to this scholarship.');

        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO applications (scholarship_id, student_id, first_name, last_name, phone, address, school, course, year_level, gwa)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$sid, $u['id'], $f['first'], $f['last'], $f['phone'], $f['address'], $f['school'], $f['course'], $f['year'], round($gwa, 2)]);
        $aid = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO application_documents (application_id, requirement) VALUES (?, ?)');
        foreach ($required as $r) $ins->execute([$aid, $r]);
        $pdo->commit();
        out(['ok' => true]);
    }

    case 'create_scholarship': {
        $u = need('provider');
        if ($u['status'] !== 'active') fail('Your grantor account is waiting for admin approval.', 403);
        if (!$u['provider_id']) fail('No provider profile found for this account.', 403);
        $title = text($in['title'] ?? '', 200);
        $level = $in['level'] ?? '';
        $muni  = $in['municipality'] ?? '';
        $deadline = (string)($in['deadline'] ?? '');
        $reqs = [];
        foreach ((is_array($in['requirements'] ?? null) ? $in['requirements'] : []) as $r) {
            $r = text($r, 160);
            if ($r !== '') $reqs[$r] = true;
        }
        if ($title === '') fail('Please enter a title.');
        if (!in_array($level, LEVELS, true)) fail('Invalid level.');
        if (!in_array($muni, MUNICIPALITIES, true)) fail('Invalid location.');
        $d = DateTime::createFromFormat('Y-m-d', $deadline);
        if (!$d || $d->format('Y-m-d') !== $deadline) fail('Please enter a valid deadline.');
        if ($deadline < date('Y-m-d')) fail('The deadline cannot be in the past.');
        if (!$reqs) fail('Please add at least one requirement.');

        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO scholarships (provider_id, title, description, level, municipality, benefits, deadline) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$u['provider_id'], $title, text($in['description'] ?? '', 5000), $level, $muni, text($in['benefits'] ?? '', 255), $deadline]);
        $sid = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO scholarship_requirements (scholarship_id, name) VALUES (?, ?)');
        foreach (array_keys($reqs) as $r) $ins->execute([$sid, (string)$r]);
        $pdo->commit();
        out(['ok' => true]);
    }

    case 'update_application_status': {
        $u = need('provider');
        if ($u['status'] !== 'active') fail('Your grantor account is waiting for admin approval.', 403);
        $status = $in['status'] ?? '';
        if (!in_array($status, ['pending', 'approved', 'rejected'], true)) fail('Invalid status.');
        $st = db()->prepare('UPDATE applications a JOIN scholarships s ON s.id = a.scholarship_id
                                SET a.status = ? WHERE a.id = ? AND s.provider_id = ?');
        $st->execute([$status, (int)($in['id'] ?? 0), $u['provider_id']]);
        out(['ok' => true]);
    }

    case 'admin_set_status': {
        need('admin');
        $status = $in['status'] ?? '';
        if (!in_array($status, ['active', 'suspended', 'rejected'], true)) fail('Invalid status.');
        // Admins cannot be changed here; only grantors can be rejected.
        $sql = "UPDATE users SET status = ? WHERE id = ? AND role <> 'admin'" . ($status === 'rejected' ? " AND role = 'provider'" : '');
        db()->prepare($sql)->execute([$status, (int)($in['user_id'] ?? 0)]);
        out(['ok' => true]);
    }

    case 'admin_delete_scholarship': {
        need('admin');
        db()->prepare('DELETE FROM scholarships WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
        out(['ok' => true]);
    }

    default:
        fail('Unknown action.', 404);
    }
} catch (PDOException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('BrightPath DB error: ' . $e->getMessage());
    fail((defined('APP_DEBUG') && APP_DEBUG)
        ? 'Database error: ' . $e->getMessage()
        : 'Database error. Make sure MySQL is running and api/config.php matches your database.', 500);
}