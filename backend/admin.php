<?php
/**
 * Direct Work Kuwait - Admin Portal
 * Full management dashboard aligned with backend/storage/direct_jobs_database.json
 */

session_start();

// Auto-detect Laravel storage/app when deployed into public/, or backend/storage when standalone
if (is_dir(dirname(__DIR__) . '/storage/app')) {
    $dbDir = dirname(__DIR__) . '/storage/app';
} else {
    $dbDir = __DIR__ . '/storage';
}
if (!is_dir($dbDir)) {
    mkdir($dbDir, 0775, true);
}
$dataFile = $dbDir . '/direct_jobs_database.json';
$adminConfigFile = $dbDir . '/admin_config.json';

// Initialize admin credentials file (bcrypt hashed, never plaintext)
if (!file_exists($adminConfigFile)) {
    $envEmail = getenv('ADMIN_EMAIL') ?: 'admin@directwork.site';
    $envPass = getenv('ADMIN_PASSWORD') ?: 'DirectWorkAdmin@2026!';
    $config = [
        'email' => strtolower(trim($envEmail)),
        'password_hash' => password_hash($envPass, PASSWORD_BCRYPT),
        'name' => 'Direct Work Admin',
        'updated_at' => date('Y-m-d H:i:s'),
    ];
    file_put_contents($adminConfigFile, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

$adminConfig = json_decode(file_get_contents($adminConfigFile), true) ?: [];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function loadDb($file) {
    if (!file_exists($file)) {
        return [
            'users' => [],
            'jobs' => [],
            'services' => [],
            'commercial_ads' => [],
            'chats' => [],
            'messages' => [],
            'applications' => [],
            'applicants' => [],
            'application_pricing' => [],
            'sessions' => [],
        ];
    }
    $decoded = json_decode(file_get_contents($file), true);
    return is_array($decoded) ? $decoded : [];
}

function saveAdminDb($data, $file) {
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function adminJson($payload, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function isAdminLoggedIn() {
    return !empty($_SESSION['dw_admin_logged_in']) && $_SESSION['dw_admin_logged_in'] === true;
}

function requireAdminCsrf($token) {
    if (empty($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        adminJson(['status' => 'error', 'message' => 'Invalid security token (CSRF). Refresh and try again.'], 403);
    }
}

function sanitizeUsersList($users) {
    return array_values(array_map(function ($u) {
        unset($u['password'], $u['otp_code'], $u['otp_expires_at']);
        return $u;
    }, is_array($users) ? $users : []));
}

// Handle Logout (GET or POST)
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header('Location: /admin.php');
    exit;
}

// Handle Login Form Submission
$loginError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_login'])) {
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $storedEmail = strtolower(trim($adminConfig['email'] ?? 'admin@directwork.site'));
    $storedHash = $adminConfig['password_hash'] ?? '';

    if ($email === $storedEmail && !empty($storedHash) && password_verify($password, $storedHash)) {
        session_regenerate_id(true);
        $_SESSION['dw_admin_logged_in'] = true;
        $_SESSION['dw_admin_email'] = $storedEmail;
        $_SESSION['dw_admin_name'] = $adminConfig['name'] ?? 'Admin';
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        header('Location: /admin.php');
        exit;
    } else {
        $loginError = 'Invalid admin email or password.';
    }
}

// Authenticated Downloads
if (isAdminLoggedIn() && isset($_GET['export'])) {
    $db = loadDb($dataFile);
    if ($_GET['export'] === 'db_json') {
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="direct_jobs_backup_' . date('Ymd_His') . '.json"');
        echo json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($_GET['export'] === 'users_csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="direct_work_users_' . date('Ymd_His') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['ID', 'Name', 'Company', 'Email', 'Phone', 'Role', 'Governorate', 'Verified', 'Created At']);
        foreach (sanitizeUsersList($db['users'] ?? []) as $u) {
            fputcsv($out, [
                $u['id'] ?? '',
                $u['full_name'] ?? '',
                $u['company_name'] ?? '',
                $u['email'] ?? '',
                $u['phone'] ?? '',
                $u['role'] ?? '',
                $u['governorate'] ?? '',
                !empty($u['is_verified']) ? 'Yes' : 'No',
                $u['created_at'] ?? '',
            ]);
        }
        fclose($out);
        exit;
    }
}

// Authenticated Admin JSON API Actions
if (isset($_GET['api'])) {
    if (!isAdminLoggedIn()) {
        adminJson(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    $apiAction = $_GET['api'];
    $db = loadDb($dataFile);

    if ($apiAction === 'overview') {
        $users = sanitizeUsersList($db['users'] ?? []);
        $jobs = array_values($db['jobs'] ?? []);
        $applicants = array_values($db['applicants'] ?? []);
        $applications = array_values($db['applications'] ?? []);
        $services = array_values($db['services'] ?? []);
        $ads = array_values($db['commercial_ads'] ?? []);
        $chats = $db['chats'] ?? [];
        $rooms = [];
        $messages = [];
        if (isset($chats['rooms']) && is_array($chats['rooms'])) {
            $rooms = array_values($chats['rooms']);
            $messages = array_values($chats['messages'] ?? ($db['messages'] ?? []));
        } elseif (is_array($chats)) {
            $rooms = array_values($chats);
            $messages = array_values($db['messages'] ?? []);
        }
        $sessions = array_values($db['sessions'] ?? []);
        $pricing = $db['application_pricing'] ?? [];

        adminJson([
            'status' => 'success',
            'data' => [
                'users' => $users,
                'jobs' => $jobs,
                'applicants' => $applicants,
                'applications' => $applications,
                'services' => $services,
                'commercial_ads' => $ads,
                'rooms' => $rooms,
                'messages' => $messages,
                'sessions_count' => count($sessions),
                'application_pricing' => $pricing,
                'admin_email' => $adminConfig['email'] ?? 'admin@directwork.site',
                'admin_updated_at' => $adminConfig['updated_at'] ?? '',
            ],
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        adminJson(['status' => 'error', 'message' => 'Method not allowed'], 405);
    }

    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    requireAdminCsrf($input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));

    // USER ACTIONS
    if ($apiAction === 'user_toggle_verify') {
        $id = $input['id'] ?? '';
        foreach ($db['users'] as &$u) {
            if (($u['id'] ?? '') === $id) {
                $u['is_verified'] = empty($u['is_verified']);
                saveAdminDb($db, $dataFile);
                adminJson(['status' => 'success', 'is_verified' => $u['is_verified']]);
            }
        }
        adminJson(['status' => 'error', 'message' => 'User not found'], 404);
    }

    if ($apiAction === 'user_reset_password') {
        $id = $input['id'] ?? '';
        $newPass = (string)($input['password'] ?? '');
        if (strlen($newPass) < 6) {
            adminJson(['status' => 'error', 'message' => 'Password must be at least 6 characters.'], 422);
        }
        foreach ($db['users'] as &$u) {
            if (($u['id'] ?? '') === $id) {
                $u['password'] = password_hash($newPass, PASSWORD_BCRYPT);
                saveAdminDb($db, $dataFile);
                adminJson(['status' => 'success', 'message' => 'User password updated (bcrypt).']);
            }
        }
        adminJson(['status' => 'error', 'message' => 'User not found'], 404);
    }

    if ($apiAction === 'user_delete') {
        $id = $input['id'] ?? '';
        $before = count($db['users'] ?? []);
        $db['users'] = array_values(array_filter($db['users'] ?? [], fn($u) => ($u['id'] ?? '') !== $id));
        if (count($db['users']) === $before) {
            adminJson(['status' => 'error', 'message' => 'User not found'], 404);
        }
        if (isset($db['sessions'])) {
            $db['sessions'] = array_values(array_filter($db['sessions'], fn($s) => ($s['user_id'] ?? '') !== $id));
        }
        if (isset($db['applications'])) {
            $db['applications'] = array_values(array_filter($db['applications'], fn($a) => ($a['user_id'] ?? '') !== $id));
        }
        saveAdminDb($db, $dataFile);
        adminJson(['status' => 'success', 'message' => 'User deleted permanently.']);
    }

    // JOB ACTIONS
    if ($apiAction === 'job_create') {
        $title = trim($input['title'] ?? '');
        $company = trim($input['company_name'] ?? '');
        if (!$title || !$company) {
            adminJson(['status' => 'error', 'message' => 'Title and company name are required.'], 422);
        }
        $job = [
            'id' => 'job_kw_' . bin2hex(random_bytes(4)),
            'title' => $title,
            'company_name' => $company,
            'sector_code' => trim($input['sector_code'] ?? 'general'),
            'sector_name' => trim($input['sector_name'] ?? 'General'),
            'profession_name' => trim($input['profession_name'] ?? ''),
            'governorate_id' => trim($input['governorate_id'] ?? 'capital'),
            'governorate_name' => trim($input['governorate_name'] ?? 'محافظة العاصمة'),
            'work_type' => trim($input['work_type'] ?? 'full_time'),
            'salary_kwd' => (float)($input['salary_kwd'] ?? 0),
            'description' => trim($input['description'] ?? ''),
            'whatsapp_number' => trim($input['whatsapp_number'] ?? ''),
            'phone_number' => trim($input['phone_number'] ?? ''),
            'is_pinned' => !empty($input['is_pinned']),
            'is_featured' => !empty($input['is_featured']),
            'views_count' => 0,
            'created_at' => date('Y-m-d H:i:s'),
            'is_applied' => false,
        ];
        if (!isset($db['jobs'])) $db['jobs'] = [];
        array_unshift($db['jobs'], $job);
        saveAdminDb($db, $dataFile);
        adminJson(['status' => 'success', 'data' => $job]);
    }

    if ($apiAction === 'job_toggle') {
        $id = $input['id'] ?? '';
        $field = $input['field'] ?? '';
        if (!in_array($field, ['is_pinned', 'is_featured'], true)) {
            adminJson(['status' => 'error', 'message' => 'Invalid toggle field'], 422);
        }
        foreach ($db['jobs'] as &$j) {
            if (($j['id'] ?? '') === $id) {
                $j[$field] = empty($j[$field]);
                saveAdminDb($db, $dataFile);
                adminJson(['status' => 'success', $field => $j[$field]]);
            }
        }
        adminJson(['status' => 'error', 'message' => 'Job not found'], 404);
    }

    if ($apiAction === 'job_delete') {
        $id = $input['id'] ?? '';
        $db['jobs'] = array_values(array_filter($db['jobs'] ?? [], fn($j) => ($j['id'] ?? '') !== $id));
        saveAdminDb($db, $dataFile);
        adminJson(['status' => 'success', 'message' => 'Job deleted.']);
    }

    // APPLICANT CV POOL ACTIONS
    if ($apiAction === 'applicant_delete') {
        $id = $input['id'] ?? '';
        $db['applicants'] = array_values(array_filter($db['applicants'] ?? [], fn($a) => ($a['id'] ?? '') !== $id));
        saveAdminDb($db, $dataFile);
        adminJson(['status' => 'success', 'message' => 'Applicant removed.']);
    }

    // JOB APPLICATION ACTIONS
    if ($apiAction === 'application_status') {
        $id = $input['id'] ?? '';
        $status = $input['status'] ?? 'pending';
        if (!in_array($status, ['pending', 'reviewed', 'approved', 'rejected'], true)) {
            adminJson(['status' => 'error', 'message' => 'Invalid status'], 422);
        }
        foreach ($db['applications'] as &$a) {
            if (($a['id'] ?? '') === $id) {
                $a['status'] = $status;
                saveAdminDb($db, $dataFile);
                adminJson(['status' => 'success', 'message' => 'Status updated.']);
            }
        }
        adminJson(['status' => 'error', 'message' => 'Application not found'], 404);
    }

    if ($apiAction === 'application_delete') {
        $id = $input['id'] ?? '';
        $db['applications'] = array_values(array_filter($db['applications'] ?? [], fn($a) => ($a['id'] ?? '') !== $id));
        saveAdminDb($db, $dataFile);
        adminJson(['status' => 'success', 'message' => 'Application deleted.']);
    }

    // SERVICES ACTIONS
    if ($apiAction === 'service_create') {
        $title = trim($input['title'] ?? '');
        if (!$title) {
            adminJson(['status' => 'error', 'message' => 'Service title is required.'], 422);
        }
        $svc = [
            'id' => 'srv_' . bin2hex(random_bytes(4)),
            'title' => $title,
            'category' => trim($input['category'] ?? 'General'),
            'provider_name' => trim($input['provider_name'] ?? ''),
            'phone' => trim($input['phone'] ?? ''),
            'price_kwd' => (float)($input['price_kwd'] ?? 0),
            'governorate' => trim($input['governorate'] ?? 'محافظة العاصمة'),
            'description' => trim($input['description'] ?? ''),
            'created_at' => date('Y-m-d H:i:s'),
        ];
        if (!isset($db['services'])) $db['services'] = [];
        array_unshift($db['services'], $svc);
        saveAdminDb($db, $dataFile);
        adminJson(['status' => 'success', 'data' => $svc]);
    }

    if ($apiAction === 'service_delete') {
        $id = $input['id'] ?? '';
        $db['services'] = array_values(array_filter($db['services'] ?? [], fn($s) => ($s['id'] ?? '') !== $id));
        saveAdminDb($db, $dataFile);
        adminJson(['status' => 'success', 'message' => 'Service deleted.']);
    }

    // COMMERCIAL ADS ACTIONS
    if ($apiAction === 'ad_create') {
        $title = trim($input['title'] ?? '');
        if (!$title) {
            adminJson(['status' => 'error', 'message' => 'Ad title is required.'], 422);
        }
        $ad = [
            'id' => 'ad_' . bin2hex(random_bytes(4)),
            'title' => $title,
            'company_name' => trim($input['company_name'] ?? ''),
            'phone' => trim($input['phone'] ?? ''),
            'whatsapp' => trim($input['whatsapp'] ?? ''),
            'image_url' => trim($input['image_url'] ?? ''),
            'link_url' => trim($input['link_url'] ?? ''),
            'description' => trim($input['description'] ?? ''),
            'is_active' => true,
            'created_at' => date('Y-m-d H:i:s'),
        ];
        if (!isset($db['commercial_ads'])) $db['commercial_ads'] = [];
        array_unshift($db['commercial_ads'], $ad);
        saveAdminDb($db, $dataFile);
        adminJson(['status' => 'success', 'data' => $ad]);
    }

    if ($apiAction === 'ad_delete') {
        $id = $input['id'] ?? '';
        $db['commercial_ads'] = array_values(array_filter($db['commercial_ads'] ?? [], fn($a) => ($a['id'] ?? '') !== $id));
        saveAdminDb($db, $dataFile);
        adminJson(['status' => 'success', 'message' => 'Ad deleted.']);
    }

    // CHAT ACTIONS
    if ($apiAction === 'chat_delete') {
        $id = $input['id'] ?? '';
        if (isset($db['chats']['rooms']) && is_array($db['chats']['rooms'])) {
            $db['chats']['rooms'] = array_values(array_filter($db['chats']['rooms'], fn($r) => ($r['id'] ?? '') !== $id));
            if (isset($db['chats']['messages'])) {
                $db['chats']['messages'] = array_values(array_filter($db['chats']['messages'], fn($m) => ($m['room_id'] ?? '') !== $id));
            }
        } else {
            $db['chats'] = array_values(array_filter($db['chats'] ?? [], fn($r) => ($r['id'] ?? '') !== $id));
        }
        saveAdminDb($db, $dataFile);
        adminJson(['status' => 'success', 'message' => 'Chat room deleted.']);
    }

    // PRICING SETTINGS
    if ($apiAction === 'pricing_update') {
        $pricing = $input['application_pricing'] ?? null;
        if (!is_array($pricing)) {
            adminJson(['status' => 'error', 'message' => 'Invalid pricing payload'], 422);
        }
        $db['application_pricing'] = $pricing;
        saveAdminDb($db, $dataFile);
        adminJson(['status' => 'success', 'message' => 'Pricing saved.']);
    }

    // ADMIN PASSWORD UPDATE
    if ($apiAction === 'admin_password') {
        $current = (string)($input['current_password'] ?? '');
        $newPass = (string)($input['new_password'] ?? '');
        if (!password_verify($current, $adminConfig['password_hash'] ?? '')) {
            adminJson(['status' => 'error', 'message' => 'Current admin password is incorrect.'], 401);
        }
        if (strlen($newPass) < 8) {
            adminJson(['status' => 'error', 'message' => 'New password must be at least 8 characters.'], 422);
        }
        $adminConfig['password_hash'] = password_hash($newPass, PASSWORD_BCRYPT);
        $adminConfig['updated_at'] = date('Y-m-d H:i:s');
        file_put_contents($adminConfigFile, json_encode($adminConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        adminJson(['status' => 'success', 'message' => 'Admin password updated successfully.']);
    }

    adminJson(['status' => 'error', 'message' => 'Unknown API action'], 400);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Direct Work — Admin Portal</title>
<style>
  :root {
    --primary: #1d4ed8;
    --primary-dark: #1e3a8a;
    --bg: #f1f5f9;
    --sidebar: #0f172a;
    --card: #ffffff;
    --text: #0f172a;
    --muted: #64748b;
    --border: #e2e8f0;
    --success: #16a34a;
    --warning: #d97706;
    --danger: #dc2626;
  }
  * { box-sizing: border-box; margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
  body { background: var(--bg); color: var(--text); min-height: 100vh; }

  /* Login screen */
  .login-wrap { min-height: 100vh; display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 100%); padding: 20px; }
  .login-card { width: 100%; max-width: 420px; background: #fff; border-radius: 18px; padding: 36px; box-shadow: 0 25px 60px rgba(0,0,0,0.35); }
  .login-logo { width: 56px; height: 56px; border-radius: 14px; background: var(--primary); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 22px; font-weight: 800; margin-bottom: 18px; }
  .login-card h1 { font-size: 22px; margin-bottom: 6px; }
  .login-card p { color: var(--muted); font-size: 13px; margin-bottom: 24px; }
  .field { margin-bottom: 14px; }
  .field label { display: block; font-size: 12px; font-weight: 600; color: #334155; margin-bottom: 6px; }
  .field input, .field select, .field textarea { width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 10px; font-size: 14px; outline: none; background: #fff; }
  .field input:focus, .field select:focus, .field textarea:focus { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(29,78,216,0.12); }
  .btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 9px 15px; border-radius: 9px; border: none; font-size: 13px; font-weight: 600; cursor: pointer; transition: 0.15s; text-decoration: none; }
  .btn-primary { background: var(--primary); color: #fff; }
  .btn-primary:hover { background: var(--primary-dark); }
  .btn-danger { background: #fee2e2; color: var(--danger); }
  .btn-danger:hover { background: #fecaca; }
  .btn-success { background: #dcfce7; color: var(--success); }
  .btn-warning { background: #fef3c7; color: var(--warning); }
  .btn-outline { background: #fff; color: var(--text); border: 1px solid var(--border); }
  .btn-outline:hover { background: #f8fafc; }
  .btn-sm { padding: 5px 10px; font-size: 12px; border-radius: 7px; }
  .error-box { background: #fee2e2; color: #b91c1c; padding: 10px 12px; border-radius: 9px; font-size: 13px; margin-bottom: 14px; }

  /* App Shell */
  .shell { display: flex; min-height: 100vh; }
  .sidebar { width: 250px; background: var(--sidebar); color: #e2e8f0; display: flex; flex-direction: column; position: fixed; inset: 0 auto 0 0; z-index: 40; }
  .brand { padding: 20px; display: flex; align-items: center; gap: 12px; border-bottom: 1px solid rgba(255,255,255,0.08); }
  .brand-badge { width: 38px; height: 38px; border-radius: 10px; background: var(--primary); color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 15px; }
  .brand-title { font-size: 15px; font-weight: 700; color: #fff; }
  .brand-sub { font-size: 11px; color: #94a3b8; }
  .nav { padding: 12px; flex: 1; overflow-y: auto; }
  .nav-item { display: flex; align-items: center; justify-content: space-between; width: 100%; padding: 10px 12px; margin-bottom: 4px; border-radius: 9px; border: none; background: transparent; color: #cbd5e1; font-size: 13.5px; font-weight: 500; cursor: pointer; text-align: left; }
  .nav-item:hover { background: rgba(255,255,255,0.07); color: #fff; }
  .nav-item.active { background: var(--primary); color: #fff; font-weight: 600; }
  .nav-count { font-size: 11px; background: rgba(255,255,255,0.14); padding: 2px 7px; border-radius: 99px; }
  .sidebar-footer { padding: 14px; border-top: 1px solid rgba(255,255,255,0.08); font-size: 12px; color: #94a3b8; }

  .main { flex: 1; margin-left: 250px; padding: 24px 28px; min-width: 0; }
  .topbar { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; margin-bottom: 22px; }
  .topbar h2 { font-size: 22px; font-weight: 700; }
  .topbar-actions { display: flex; gap: 8px; flex-wrap: wrap; }

  /* KPI Grid */
  .kpi-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 14px; margin-bottom: 22px; }
  .kpi { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 18px; cursor: pointer; transition: 0.15s; }
  .kpi:hover { border-color: var(--primary); transform: translateY(-1px); }
  .kpi-label { font-size: 12px; color: var(--muted); font-weight: 600; margin-bottom: 6px; }
  .kpi-val { font-size: 28px; font-weight: 800; color: var(--text); }
  .kpi-sub { font-size: 11.5px; color: var(--muted); margin-top: 4px; }

  /* Cards & Tables */
  .card { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 18px; margin-bottom: 18px; }
  .card-header { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
  .card-title { font-size: 15px; font-weight: 700; }
  .toolbar { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-bottom: 14px; }
  .toolbar input, .toolbar select { padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 9px; font-size: 13px; background: #fff; }
  .toolbar input { min-width: 220px; }
  .table-wrap { overflow-x: auto; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid var(--border); vertical-align: top; }
  th { font-size: 11.5px; text-transform: uppercase; letter-spacing: 0.03em; color: var(--muted); background: #f8fafc; }
  tr:hover td { background: #f8fafc; }
  .badge { display: inline-block; padding: 3px 8px; border-radius: 99px; font-size: 11px; font-weight: 600; }
  .badge-blue { background: #dbeafe; color: #1e40af; }
  .badge-green { background: #dcfce7; color: #166534; }
  .badge-amber { background: #fef3c7; color: #92400e; }
  .badge-red { background: #fee2e2; color: #991b1b; }
  .badge-slate { background: #f1f5f9; color: #334155; }
  .actions { display: flex; gap: 6px; flex-wrap: wrap; }
  .empty { text-align: center; padding: 36px; color: var(--muted); font-size: 13.5px; }
  .two-col { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
  .hidden { display: none !important; }

  /* Modal */
  .modal-bg { position: fixed; inset: 0; background: rgba(15,23,42,0.55); display: flex; align-items: center; justify-content: center; padding: 20px; z-index: 100; }
  .modal { width: 100%; max-width: 520px; max-height: 90vh; overflow-y: auto; background: #fff; border-radius: 16px; padding: 22px; box-shadow: 0 25px 60px rgba(0,0,0,0.3); }
  .modal h3 { font-size: 17px; margin-bottom: 14px; }
  .modal-footer { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }

  /* Toast */
  .toast { position: fixed; right: 22px; bottom: 22px; background: #0f172a; color: #fff; padding: 11px 16px; border-radius: 10px; font-size: 13px; box-shadow: 0 10px 25px rgba(0,0,0,0.2); z-index: 200; }

  @media (max-width: 900px) {
    .sidebar { position: static; width: 100%; }
    .shell { flex-direction: column; }
    .main { margin-left: 0; padding: 16px; }
    .two-col { grid-template-columns: 1fr; }
  }
</style>
</head>
<body>

<?php if (!isAdminLoggedIn()): ?>
  <div class="login-wrap">
    <form class="login-card" method="POST" action="/admin.php">
      <div class="login-logo">DW</div>
      <h1>Direct Work Admin</h1>
      <p>Sign in to manage users, jobs, candidates, ads, services, chats & pricing.</p>
      <?php if ($loginError): ?>
        <div class="error-box"><?= htmlspecialchars($loginError) ?></div>
      <?php endif; ?>
      <div class="field">
        <label>Admin Email</label>
        <input type="email" name="email" required value="admin@directwork.site" />
      </div>
      <div class="field">
        <label>Password</label>
        <input type="password" name="password" required placeholder="Enter admin password" />
      </div>
      <button class="btn btn-primary" type="submit" name="admin_login" value="1" style="width:100%;padding:12px;">Sign In</button>
    </form>
  </div>
<?php else: ?>
  <div class="shell">
    <aside class="sidebar">
      <div class="brand">
        <div class="brand-badge">DW</div>
        <div>
          <div class="brand-title">Direct Work</div>
          <div class="brand-sub">Admin Control Portal</div>
        </div>
      </div>
      <nav class="nav" id="sidebarNav">
        <button class="nav-item active" data-tab="dashboard"><span>Dashboard</span></button>
        <button class="nav-item" data-tab="users"><span>Users</span><span class="nav-count" id="cnt-users">0</span></button>
        <button class="nav-item" data-tab="jobs"><span>Jobs</span><span class="nav-count" id="cnt-jobs">0</span></button>
        <button class="nav-item" data-tab="applicants"><span>CV Pool</span><span class="nav-count" id="cnt-applicants">0</span></button>
        <button class="nav-item" data-tab="applications"><span>Applications</span><span class="nav-count" id="cnt-applications">0</span></button>
        <button class="nav-item" data-tab="services"><span>Services</span><span class="nav-count" id="cnt-services">0</span></button>
        <button class="nav-item" data-tab="ads"><span>Commercial Ads</span><span class="nav-count" id="cnt-ads">0</span></button>
        <button class="nav-item" data-tab="chats"><span>Chats</span><span class="nav-count" id="cnt-chats">0</span></button>
        <button class="nav-item" data-tab="settings"><span>Pricing & Settings</span></button>
      </nav>
      <div class="sidebar-footer">
        <div style="margin-bottom:8px;color:#fff;font-weight:600;"><?= htmlspecialchars($_SESSION['dw_admin_email'] ?? '') ?></div>
        <a href="/admin.php?action=logout" class="btn btn-danger btn-sm" style="width:100%;">Logout</a>
      </div>
    </aside>

    <main class="main">
      <div class="topbar">
        <h2 id="pageTitle">Dashboard</h2>
        <div class="topbar-actions">
          <button class="btn btn-outline btn-sm" onclick="loadAll()">Refresh Data</button>
          <a class="btn btn-outline btn-sm" href="/admin.php?export=users_csv">Export Users CSV</a>
          <a class="btn btn-outline btn-sm" href="/admin.php?export=db_json">Backup DB JSON</a>
        </div>
      </div>

      <!-- DASHBOARD TAB -->
      <section id="tab-dashboard">
        <div class="kpi-grid" id="kpiGrid"></div>
        <div class="two-col">
          <div class="card">
            <div class="card-header">
              <div class="card-title">Recent Users</div>
              <button class="btn btn-outline btn-sm" onclick="switchTab('users')">View All</button>
            </div>
            <div class="table-wrap" id="recentUsersBox"></div>
          </div>
          <div class="card">
            <div class="card-header">
              <div class="card-title">Recent Jobs</div>
              <button class="btn btn-outline btn-sm" onclick="switchTab('jobs')">View All</button>
            </div>
            <div class="table-wrap" id="recentJobsBox"></div>
          </div>
        </div>
      </section>

      <!-- USERS TAB -->
      <section id="tab-users" class="hidden">
        <div class="card">
          <div class="toolbar">
            <input type="text" id="userSearch" placeholder="Search name, email, phone, company..." oninput="renderUsers()" />
            <select id="userRoleFilter" onchange="renderUsers()">
              <option value="all">All Roles</option>
              <option value="applicant">Applicants</option>
              <option value="company">Companies</option>
            </select>
          </div>
          <div class="table-wrap" id="usersTable"></div>
        </div>
      </section>

      <!-- JOBS TAB -->
      <section id="tab-jobs" class="hidden">
        <div class="card">
          <div class="toolbar" style="justify-content:space-between;">
            <input type="text" id="jobSearch" placeholder="Search title, company, governorate..." oninput="renderJobs()" />
            <button class="btn btn-primary" onclick="openJobModal()">+ Post New Job</button>
          </div>
          <div class="table-wrap" id="jobsTable"></div>
        </div>
      </section>

      <!-- APPLICANTS CV POOL TAB -->
      <section id="tab-applicants" class="hidden">
        <div class="card">
          <div class="toolbar">
            <input type="text" id="applicantSearch" placeholder="Search candidate name, profession, nationality..." oninput="renderApplicants()" />
          </div>
          <div class="table-wrap" id="applicantsTable"></div>
        </div>
      </section>

      <!-- APPLICATIONS TAB -->
      <section id="tab-applications" class="hidden">
        <div class="card">
          <div class="toolbar">
            <input type="text" id="appSearch" placeholder="Search applicant or job..." oninput="renderApplications()" />
            <select id="appStatusFilter" onchange="renderApplications()">
              <option value="all">All Statuses</option>
              <option value="pending">Pending</option>
              <option value="reviewed">Reviewed</option>
              <option value="approved">Approved</option>
              <option value="rejected">Rejected</option>
            </select>
          </div>
          <div class="table-wrap" id="applicationsTable"></div>
        </div>
      </section>

      <!-- SERVICES TAB -->
      <section id="tab-services" class="hidden">
        <div class="card">
          <div class="toolbar" style="justify-content:space-between;">
            <input type="text" id="serviceSearch" placeholder="Search services..." oninput="renderServices()" />
            <button class="btn btn-primary" onclick="openServiceModal()">+ Add Service</button>
          </div>
          <div class="table-wrap" id="servicesTable"></div>
        </div>
      </section>

      <!-- COMMERCIAL ADS TAB -->
      <section id="tab-ads" class="hidden">
        <div class="card">
          <div class="toolbar" style="justify-content:space-between;">
            <input type="text" id="adSearch" placeholder="Search ads..." oninput="renderAds()" />
            <button class="btn btn-primary" onclick="openAdModal()">+ Add Commercial Ad</button>
          </div>
          <div class="table-wrap" id="adsTable"></div>
        </div>
      </section>

      <!-- CHATS TAB -->
      <section id="tab-chats" class="hidden">
        <div class="card">
          <div class="card-title" style="margin-bottom:12px;">Chat Rooms & Messages</div>
          <div class="table-wrap" id="chatsTable"></div>
        </div>
      </section>

      <!-- SETTINGS & PRICING TAB -->
      <section id="tab-settings" class="hidden">
        <div class="two-col">
          <div class="card">
            <div class="card-title" style="margin-bottom:12px;">Application Pricing (JSON)</div>
            <p style="font-size:12.5px;color:var(--muted);margin-bottom:10px;">Edit country pricing rules used by the mobile app.</p>
            <div class="field">
              <textarea id="pricingJson" rows="12" style="font-family:monospace;font-size:12.5px;"></textarea>
            </div>
            <button class="btn btn-primary" onclick="savePricing()">Save Pricing</button>
          </div>
          <div class="card">
            <div class="card-title" style="margin-bottom:12px;">Change Admin Password</div>
            <p style="font-size:12.5px;color:var(--muted);margin-bottom:14px;">For security, change the default password right after first login.</p>
            <div class="field">
              <label>Current Password</label>
              <input type="password" id="admCurPass" />
            </div>
            <div class="field">
              <label>New Password (min 8 chars)</label>
              <input type="password" id="admNewPass" />
            </div>
            <button class="btn btn-primary" onclick="changeAdminPassword()">Update Password</button>
            <hr style="margin:20px 0;border:none;border-top:1px solid var(--border);" />
            <div class="card-title" style="margin-bottom:8px;">System Info</div>
            <div id="systemInfo" style="font-size:12.5px;color:var(--muted);line-height:1.7;"></div>
          </div>
        </div>
      </section>
    </main>
  </div>

  <!-- MODAL ROOT -->
  <div id="modalRoot" class="hidden"></div>
  <div id="toast" class="toast hidden"></div>

  <script>
    const CSRF = <?= json_encode($csrfToken) ?>;
    let DB = null;

    const TAB_TITLES = {
      dashboard: 'Dashboard Overview',
      users: 'Users Management',
      jobs: 'Jobs Management',
      applicants: 'Applicants CV Pool',
      applications: 'Job Applications',
      services: 'Services Marketplace',
      ads: 'Commercial Ads',
      chats: 'Chats & Messages',
      settings: 'Pricing & Admin Settings',
    };

    function esc(s) {
      return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    }

    function showToast(msg) {
      const el = document.getElementById('toast');
      el.textContent = msg;
      el.classList.remove('hidden');
      setTimeout(() => el.classList.add('hidden'), 2800);
    }

    async function apiPost(action, body) {
      const res = await fetch('/admin.php?api=' + encodeURIComponent(action), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
        body: JSON.stringify({ ...body, csrf_token: CSRF }),
      });
      const json = await res.json();
      if (!res.ok || json.status === 'error') {
        throw new Error(json.message || 'Action failed');
      }
      return json;
    }

    function switchTab(tab) {
      document.querySelectorAll('.nav-item').forEach(btn => btn.classList.toggle('active', btn.dataset.tab === tab));
      Object.keys(TAB_TITLES).forEach(k => {
        document.getElementById('tab-' + k).classList.toggle('hidden', k !== tab);
      });
      document.getElementById('pageTitle').textContent = TAB_TITLES[tab] || tab;
    }

    document.querySelectorAll('.nav-item').forEach(btn => {
      btn.addEventListener('click', () => switchTab(btn.dataset.tab));
    });

    async function loadAll() {
      const res = await fetch('/admin.php?api=overview');
      const json = await res.json();
      if (json.status !== 'success') {
        showToast(json.message || 'Failed to load data');
        return;
      }
      DB = json.data;
      document.getElementById('cnt-users').textContent = DB.users.length;
      document.getElementById('cnt-jobs').textContent = DB.jobs.length;
      document.getElementById('cnt-applicants').textContent = DB.applicants.length;
      document.getElementById('cnt-applications').textContent = DB.applications.length;
      document.getElementById('cnt-services').textContent = DB.services.length;
      document.getElementById('cnt-ads').textContent = DB.commercial_ads.length;
      document.getElementById('cnt-chats').textContent = DB.rooms.length;

      renderDashboard();
      renderUsers();
      renderJobs();
      renderApplicants();
      renderApplications();
      renderServices();
      renderAds();
      renderChats();
      renderSettings();
    }

    function renderDashboard() {
      const companies = DB.users.filter(u => u.role === 'company').length;
      const seekers = DB.users.filter(u => u.role !== 'company').length;
      const pinned = DB.jobs.filter(j => j.is_pinned).length;
      const pendingApps = DB.applications.filter(a => (a.status || 'pending') === 'pending').length;

      const cards = [
        ['Total Users', DB.users.length, `${seekers} applicants · ${companies} companies`, 'users'],
        ['Active Jobs', DB.jobs.length, `${pinned} pinned listings`, 'jobs'],
        ['CV Pool', DB.applicants.length, 'Registered candidate CVs', 'applicants'],
        ['Applications', DB.applications.length, `${pendingApps} pending review`, 'applications'],
        ['Services', DB.services.length, 'Marketplace listings', 'services'],
        ['Commercial Ads', DB.commercial_ads.length, 'Banner & featured ads', 'ads'],
        ['Chat Rooms', DB.rooms.length, `${DB.messages.length} messages total`, 'chats'],
        ['Active Sessions', DB.sessions_count, 'Live app bearer tokens', 'settings'],
      ];
      document.getElementById('kpiGrid').innerHTML = cards.map(([l,v,s,t]) => `
        <div class="kpi" onclick="switchTab('${t}')">
          <div class="kpi-label">${esc(l)}</div>
          <div class="kpi-val">${v}</div>
          <div class="kpi-sub">${esc(s)}</div>
        </div>
      `).join('');

      const ru = DB.users.slice(-5).reverse();
      document.getElementById('recentUsersBox').innerHTML = ru.length ? `
        <table><thead><tr><th>Name</th><th>Email</th><th>Role</th></tr></thead><tbody>
        ${ru.map(u => `<tr><td dir="auto">${esc(u.full_name || u.company_name)}</td><td>${esc(u.email)}</td><td><span class="badge ${u.role === 'company' ? 'badge-blue' : 'badge-green'}">${esc(u.role || 'applicant')}</span></td></tr>`).join('')}
        </tbody></table>` : '<div class="empty">No users yet.</div>';

      const rj = DB.jobs.slice(0, 5);
      document.getElementById('recentJobsBox').innerHTML = rj.length ? `
        <table><thead><tr><th>Title</th><th>Company</th><th>Salary</th></tr></thead><tbody>
        ${rj.map(j => `<tr><td dir="auto">${esc(j.title)}</td><td dir="auto">${esc(j.company_name)}</td><td>${esc(j.salary_kwd)} KWD</td></tr>`).join('')}
        </tbody></table>` : '<div class="empty">No jobs yet.</div>';
    }

    function renderUsers() {
      const q = (document.getElementById('userSearch').value || '').toLowerCase();
      const role = document.getElementById('userRoleFilter').value;
      const list = DB.users.filter(u => {
        if (role !== 'all' && (u.role || 'applicant') !== role) return false;
        if (!q) return true;
        return [u.full_name, u.company_name, u.email, u.phone, u.governorate].some(x => String(x || '').toLowerCase().includes(q));
      });
      document.getElementById('usersTable').innerHTML = list.length ? `
        <table><thead><tr><th>User</th><th>Contact</th><th>Role</th><th>Status</th><th>Actions</th></tr></thead><tbody>
        ${list.map(u => `
          <tr>
            <td dir="auto"><strong>${esc(u.full_name || u.company_name)}</strong>${u.company_name && u.full_name ? `<br><span style="color:#64748b;font-size:12px">${esc(u.company_name)}</span>` : ''}<br><span style="color:#94a3b8;font-size:11px">${esc(u.id)}</span></td>
            <td>${esc(u.email)}<br><span style="color:#64748b">${esc(u.phone)}</span></td>
            <td><span class="badge ${u.role === 'company' ? 'badge-blue' : 'badge-slate'}">${esc(u.role || 'applicant')}</span></td>
            <td><span class="badge ${u.is_verified ? 'badge-green' : 'badge-amber'}">${u.is_verified ? 'Verified' : 'Unverified'}</span></td>
            <td class="actions">
              <button class="btn btn-outline btn-sm" onclick="toggleVerify('${esc(u.id)}')">${u.is_verified ? 'Unverify' : 'Verify'}</button>
              <button class="btn btn-warning btn-sm" onclick="resetUserPass('${esc(u.id)}','${esc(u.email)}')">Reset Pass</button>
              <button class="btn btn-danger btn-sm" onclick="deleteUser('${esc(u.id)}','${esc(u.email)}')">Delete</button>
            </td>
          </tr>`).join('')}
        </tbody></table>` : '<div class="empty">No matching users.</div>';
    }

    async function toggleVerify(id) {
      try { await apiPost('user_toggle_verify', { id }); showToast('Verification status updated'); loadAll(); } catch (e) { showToast(e.message); }
    }
    async function resetUserPass(id, email) {
      const password = prompt(`Enter new password (min 6 chars) for ${email}:`);
      if (!password) return;
      try { await apiPost('user_reset_password', { id, password }); showToast('Password reset (bcrypt)'); } catch (e) { showToast(e.message); }
    }
    async function deleteUser(id, email) {
      if (!confirm(`Permanently delete user ${email}? This also revokes their sessions and applications.`)) return;
      try { await apiPost('user_delete', { id }); showToast('User deleted'); loadAll(); } catch (e) { showToast(e.message); }
    }

    function renderJobs() {
      const q = (document.getElementById('jobSearch').value || '').toLowerCase();
      const list = DB.jobs.filter(j => !q || [j.title, j.company_name, j.governorate_name, j.sector_name].some(x => String(x || '').toLowerCase().includes(q)));
      document.getElementById('jobsTable').innerHTML = list.length ? `
        <table><thead><tr><th>Title</th><th>Company</th><th>Location</th><th>Salary</th><th>Flags</th><th>Actions</th></tr></thead><tbody>
        ${list.map(j => `
          <tr>
            <td dir="auto"><strong>${esc(j.title)}</strong><br><span style="color:#64748b;font-size:12px">${esc(j.sector_name)} · ${esc(j.work_type)}</span></td>
            <td dir="auto">${esc(j.company_name)}</td>
            <td dir="auto">${esc(j.governorate_name)}</td>
            <td>${esc(j.salary_kwd)} KWD</td>
            <td>
              ${j.is_pinned ? '<span class="badge badge-blue">Pinned</span> ' : ''}
              ${j.is_featured ? '<span class="badge badge-amber">Featured</span>' : ''}
            </td>
            <td class="actions">
              <button class="btn btn-outline btn-sm" onclick="toggleJob('${esc(j.id)}','is_pinned')">${j.is_pinned ? 'Unpin' : 'Pin'}</button>
              <button class="btn btn-outline btn-sm" onclick="toggleJob('${esc(j.id)}','is_featured')">${j.is_featured ? 'Unfeature' : 'Feature'}</button>
              <button class="btn btn-danger btn-sm" onclick="deleteJob('${esc(j.id)}')">Delete</button>
            </td>
          </tr>`).join('')}
        </tbody></table>` : '<div class="empty">No matching jobs.</div>';
    }

    async function toggleJob(id, field) {
      try { await apiPost('job_toggle', { id, field }); showToast('Job updated'); loadAll(); } catch (e) { showToast(e.message); }
    }
    async function deleteJob(id) {
      if (!confirm('Delete this job listing?')) return;
      try { await apiPost('job_delete', { id }); showToast('Job deleted'); loadAll(); } catch (e) { showToast(e.message); }
    }

    function renderApplicants() {
      const q = (document.getElementById('applicantSearch').value || '').toLowerCase();
      const list = DB.applicants.filter(a => !q || [a.name, a.full_name, a.profession, a.nationality, a.sector].some(x => String(x || '').toLowerCase().includes(q)));
      document.getElementById('applicantsTable').innerHTML = list.length ? `
        <table><thead><tr><th>Name</th><th>Profession / Sector</th><th>Nationality</th><th>Contact</th><th>Actions</th></tr></thead><tbody>
        ${list.map(a => `
          <tr>
            <td dir="auto"><strong>${esc(a.name || a.full_name)}</strong></td>
            <td dir="auto">${esc(a.profession)}<br><span style="color:#64748b;font-size:12px">${esc(a.sector)}</span></td>
            <td>${esc(a.nationality)}</td>
            <td>${esc(a.phone || a.whatsapp || a.email)}</td>
            <td><button class="btn btn-danger btn-sm" onclick="deleteApplicant('${esc(a.id)}')">Delete</button></td>
          </tr>`).join('')}
        </tbody></table>` : '<div class="empty">No candidates found.</div>';
    }
    async function deleteApplicant(id) {
      if (!confirm('Remove this applicant CV from the pool?')) return;
      try { await apiPost('applicant_delete', { id }); showToast('Applicant removed'); loadAll(); } catch (e) { showToast(e.message); }
    }

    function renderApplications() {
      const q = (document.getElementById('appSearch').value || '').toLowerCase();
      const st = document.getElementById('appStatusFilter').value;
      const list = DB.applications.filter(a => {
        if (st !== 'all' && (a.status || 'pending') !== st) return false;
        if (!q) return true;
        return JSON.stringify(a).toLowerCase().includes(q);
      });
      document.getElementById('applicationsTable').innerHTML = list.length ? `
        <table><thead><tr><th>ID</th><th>Applicant / Details</th><th>Job</th><th>Status</th><th>Actions</th></tr></thead><tbody>
        ${list.map(a => `
          <tr>
            <td>${esc(a.id)}</td>
            <td dir="auto">${esc(a.applicant_name || a.full_name || a.name)}<br><span style="color:#64748b;font-size:12px">${esc(a.phone || a.email)}</span></td>
            <td dir="auto">${esc(a.job_title || a.job_id || '—')}</td>
            <td>
              <select onchange="updateAppStatus('${esc(a.id)}', this.value)" style="padding:4px 8px;border-radius:7px;border:1px solid #cbd5e1;">
                ${['pending','reviewed','approved','rejected'].map(s => `<option value="${s}" ${(a.status||'pending')===s?'selected':''}>${s}</option>`).join('')}
              </select>
            </td>
            <td><button class="btn btn-danger btn-sm" onclick="deleteApplication('${esc(a.id)}')">Delete</button></td>
          </tr>`).join('')}
        </tbody></table>` : '<div class="empty">No job applications yet.</div>';
    }
    async function updateAppStatus(id, status) {
      try { await apiPost('application_status', { id, status }); showToast('Status updated'); loadAll(); } catch (e) { showToast(e.message); }
    }
    async function deleteApplication(id) {
      if (!confirm('Delete this application?')) return;
      try { await apiPost('application_delete', { id }); showToast('Application deleted'); loadAll(); } catch (e) { showToast(e.message); }
    }

    function renderServices() {
      const q = (document.getElementById('serviceSearch').value || '').toLowerCase();
      const list = DB.services.filter(s => !q || [s.title, s.category, s.provider_name].some(x => String(x || '').toLowerCase().includes(q)));
      document.getElementById('servicesTable').innerHTML = list.length ? `
        <table><thead><tr><th>Title</th><th>Category</th><th>Provider</th><th>Price</th><th>Actions</th></tr></thead><tbody>
        ${list.map(s => `
          <tr>
            <td dir="auto"><strong>${esc(s.title)}</strong></td>
            <td dir="auto">${esc(s.category)}</td>
            <td dir="auto">${esc(s.provider_name || s.phone)}</td>
            <td>${esc(s.price_kwd || 0)} KWD</td>
            <td><button class="btn btn-danger btn-sm" onclick="deleteService('${esc(s.id)}')">Delete</button></td>
          </tr>`).join('')}
        </tbody></table>` : '<div class="empty">No services yet.</div>';
    }
    async function deleteService(id) {
      if (!confirm('Delete this service?')) return;
      try { await apiPost('service_delete', { id }); showToast('Service deleted'); loadAll(); } catch (e) { showToast(e.message); }
    }

    function renderAds() {
      const q = (document.getElementById('adSearch').value || '').toLowerCase();
      const list = DB.commercial_ads.filter(a => !q || [a.title, a.company_name].some(x => String(x || '').toLowerCase().includes(q)));
      document.getElementById('adsTable').innerHTML = list.length ? `
        <table><thead><tr><th>Title</th><th>Company</th><th>Contact</th><th>Actions</th></tr></thead><tbody>
        ${list.map(a => `
          <tr>
            <td dir="auto"><strong>${esc(a.title)}</strong></td>
            <td dir="auto">${esc(a.company_name)}</td>
            <td>${esc(a.phone || a.whatsapp)}</td>
            <td><button class="btn btn-danger btn-sm" onclick="deleteAd('${esc(a.id)}')">Delete</button></td>
          </tr>`).join('')}
        </tbody></table>` : '<div class="empty">No commercial ads yet.</div>';
    }
    async function deleteAd(id) {
      if (!confirm('Delete this commercial ad?')) return;
      try { await apiPost('ad_delete', { id }); showToast('Ad deleted'); loadAll(); } catch (e) { showToast(e.message); }
    }

    function renderChats() {
      document.getElementById('chatsTable').innerHTML = DB.rooms.length ? `
        <table><thead><tr><th>Room ID</th><th>Participant</th><th>Last Message</th><th>Actions</th></tr></thead><tbody>
        ${DB.rooms.map(r => `
          <tr>
            <td>${esc(r.id)}</td>
            <td dir="auto">${esc(r.participant_name || r.name || '—')}</td>
            <td dir="auto">${esc(r.last_message || '—')}</td>
            <td><button class="btn btn-danger btn-sm" onclick="deleteChat('${esc(r.id)}')">Delete</button></td>
          </tr>`).join('')}
        </tbody></table>` : '<div class="empty">No chat rooms yet.</div>';
    }
    async function deleteChat(id) {
      if (!confirm('Delete this chat room and its messages?')) return;
      try { await apiPost('chat_delete', { id }); showToast('Chat deleted'); loadAll(); } catch (e) { showToast(e.message); }
    }

    function renderSettings() {
      document.getElementById('pricingJson').value = JSON.stringify(DB.application_pricing, null, 2);
      document.getElementById('systemInfo').innerHTML = `
        <strong>Admin Account:</strong> ${esc(DB.admin_email)}<br>
        <strong>Password Updated:</strong> ${esc(DB.admin_updated_at || 'Default')}<br>
        <strong>Database File:</strong> backend/storage/direct_jobs_database.json<br>
        <strong>API Endpoint:</strong> https://directwork.site/api/v1<br>
        <strong>Active Sessions:</strong> ${DB.sessions_count}
      `;
    }

    async function savePricing() {
      try {
        const parsed = JSON.parse(document.getElementById('pricingJson').value);
        await apiPost('pricing_update', { application_pricing: parsed });
        showToast('Pricing saved');
        loadAll();
      } catch (e) {
        showToast(e.message);
      }
    }

    async function changeAdminPassword() {
      try {
        const current_password = document.getElementById('admCurPass').value;
        const new_password = document.getElementById('admNewPass').value;
        await apiPost('admin_password', { current_password, new_password });
        document.getElementById('admCurPass').value = '';
        document.getElementById('admNewPass').value = '';
        showToast('Admin password updated!');
        loadAll();
      } catch (e) {
        showToast(e.message);
      }
    }

    function closeModal() {
      document.getElementById('modalRoot').classList.add('hidden');
      document.getElementById('modalRoot').innerHTML = '';
    }

    function openJobModal() {
      document.getElementById('modalRoot').classList.remove('hidden');
      document.getElementById('modalRoot').innerHTML = `
        <div class="modal-bg" onclick="if(event.target===this)closeModal()">
          <div class="modal">
            <h3>Post New Job</h3>
            <div class="field"><label>Job Title *</label><input id="mj_title" /></div>
            <div class="field"><label>Company Name *</label><input id="mj_company" /></div>
            <div class="field"><label>Sector Name</label><input id="mj_sector" value="General" /></div>
            <div class="field"><label>Governorate</label><input id="mj_gov" value="محافظة العاصمة" /></div>
            <div class="field"><label>Salary (KWD)</label><input id="mj_salary" type="number" value="400" /></div>
            <div class="field"><label>WhatsApp</label><input id="mj_wa" placeholder="965..." /></div>
            <div class="field"><label>Description</label><textarea id="mj_desc" rows="3"></textarea></div>
            <div style="display:flex;gap:14px;font-size:13px;">
              <label><input type="checkbox" id="mj_pin" /> Pin</label>
              <label><input type="checkbox" id="mj_feat" /> Featured</label>
            </div>
            <div class="modal-footer">
              <button class="btn btn-outline" onclick="closeModal()">Cancel</button>
              <button class="btn btn-primary" onclick="submitJob()">Create Job</button>
            </div>
          </div>
        </div>`;
    }

    async function submitJob() {
      try {
        await apiPost('job_create', {
          title: document.getElementById('mj_title').value,
          company_name: document.getElementById('mj_company').value,
          sector_name: document.getElementById('mj_sector').value,
          governorate_name: document.getElementById('mj_gov').value,
          salary_kwd: document.getElementById('mj_salary').value,
          whatsapp_number: document.getElementById('mj_wa').value,
          description: document.getElementById('mj_desc').value,
          is_pinned: document.getElementById('mj_pin').checked,
          is_featured: document.getElementById('mj_feat').checked,
        });
        closeModal();
        showToast('Job created');
        loadAll();
      } catch (e) { showToast(e.message); }
    }

    function openServiceModal() {
      document.getElementById('modalRoot').classList.remove('hidden');
      document.getElementById('modalRoot').innerHTML = `
        <div class="modal-bg" onclick="if(event.target===this)closeModal()">
          <div class="modal">
            <h3>Add Service</h3>
            <div class="field"><label>Title *</label><input id="ms_title" /></div>
            <div class="field"><label>Category</label><input id="ms_cat" value="General" /></div>
            <div class="field"><label>Provider Name</label><input id="ms_prov" /></div>
            <div class="field"><label>Phone</label><input id="ms_phone" /></div>
            <div class="field"><label>Price (KWD)</label><input id="ms_price" type="number" value="0" /></div>
            <div class="modal-footer">
              <button class="btn btn-outline" onclick="closeModal()">Cancel</button>
              <button class="btn btn-primary" onclick="submitService()">Create Service</button>
            </div>
          </div>
        </div>`;
    }

    async function submitService() {
      try {
        await apiPost('service_create', {
          title: document.getElementById('ms_title').value,
          category: document.getElementById('ms_cat').value,
          provider_name: document.getElementById('ms_prov').value,
          phone: document.getElementById('ms_phone').value,
          price_kwd: document.getElementById('ms_price').value,
        });
        closeModal();
        showToast('Service created');
        loadAll();
      } catch (e) { showToast(e.message); }
    }

    function openAdModal() {
      document.getElementById('modalRoot').classList.remove('hidden');
      document.getElementById('modalRoot').innerHTML = `
        <div class="modal-bg" onclick="if(event.target===this)closeModal()">
          <div class="modal">
            <h3>Add Commercial Ad</h3>
            <div class="field"><label>Title *</label><input id="ma_title" /></div>
            <div class="field"><label>Company</label><input id="ma_comp" /></div>
            <div class="field"><label>Phone / WhatsApp</label><input id="ma_phone" /></div>
            <div class="field"><label>Banner Image URL</label><input id="ma_img" /></div>
            <div class="field"><label>Target Link URL</label><input id="ma_link" /></div>
            <div class="modal-footer">
              <button class="btn btn-outline" onclick="closeModal()">Cancel</button>
              <button class="btn btn-primary" onclick="submitAd()">Create Ad</button>
            </div>
          </div>
        </div>`;
    }

    async function submitAd() {
      try {
        await apiPost('ad_create', {
          title: document.getElementById('ma_title').value,
          company_name: document.getElementById('ma_comp').value,
          phone: document.getElementById('ma_phone').value,
          whatsapp: document.getElementById('ma_phone').value,
          image_url: document.getElementById('ma_img').value,
          link_url: document.getElementById('ma_link').value,
        });
        closeModal();
        showToast('Ad created');
        loadAll();
      } catch (e) { showToast(e.message); }
    }

    loadAll();
  </script>
<?php endif; ?>
</body>
</html>
