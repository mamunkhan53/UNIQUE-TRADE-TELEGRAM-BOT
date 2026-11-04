<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

use Novikov\AdminAuth;
use Novikov\AdminSession;
use Novikov\Database;

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'self' https://replit.com https://*.replit.dev");
header('Strict-Transport-Security: max-age=31536000');
$base = rtrim(getenv('BASE_PATH') ?: '', '/');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$route = substr((string)$path, strlen($base)) ?: '/';
$method = $_SERVER['REQUEST_METHOD'];
$redirect = static function (string $path) use ($base): never {
    header('Location: ' . $base . $path, true, 303);
    exit;
};
$stop = static function (int $status, string $message): never {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
};
try {
    if (!in_array($route, ['/', '/login', '/logout', '/audit'], true)) $stop(404, 'Not found. Financial operations are not available.');
    $allowed = $route === '/login' ? ['GET', 'POST'] : ($route === '/logout' ? ['POST'] : ['GET']);
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        $stop(405, 'Method not allowed.');
    }
    AdminSession::start($base);
    $db = Database::connect();
    $auth = new AdminAuth($db, getenv('SESSION_SECRET') ?: '');
    $admin = $auth->current();
    if ($method === 'POST' && !AdminSession::csrfValid($_POST['csrf'] ?? null)) {
        $auth->audit($admin ? (int)$admin['id'] : null, 'csrf_rejected', 'Invalid CSRF token');
        $stop(403, 'Invalid or expired form. Reload the page and try again.');
    }
    $error = null;
    $logs = [];
    $canAudit = $admin && AdminAuth::allowed($admin['role'], 'audit');
    if ($route === '/login') {
        if ($admin) $redirect('/');
        // An expired session was destroyed: obtain a new anonymous token on a fresh request.
        if (session_status() !== PHP_SESSION_ACTIVE) $redirect('/login');
        if ($method === 'POST') {
            $email = $_POST['email'] ?? '';
            $password = $_POST['password'] ?? '';
            if (!is_string($email) || !is_string($password) || strlen($email) > 254 || strlen($password) > 1024) {
                $stop(400, 'Invalid form input.');
            }
            // Never trust client-supplied forwarding headers. Behind an unconfigured proxy
            // the source bucket is deliberately shared rather than spoofable.
            $result = $auth->login($email, $password, $_SERVER['REMOTE_ADDR'] ?? 'unknown');
            if ($result === 'ok') $redirect('/');
            http_response_code($result === 'throttled' ? 429 : 401);
            if ($result === 'throttled') header('Retry-After: 900');
            $error = $result === 'throttled'
                ? 'Too many sign-in attempts. Please try again in 15 minutes.'
                : 'Unable to sign in. Check your credentials and account access.';
        }
        $page = 'login';
    } else {
        if (!$admin) $redirect('/login');
        if ($route === '/logout') {
            // Revoke locally even when the audit database is unavailable.
            AdminSession::clear();
            $auth->audit((int)$admin['id'], 'logout', 'Administrator signed out');
            $redirect('/login');
        }
        $page = $route === '/audit' ? 'audit' : 'dashboard';
        if ($page === 'audit') {
            if (!$canAudit) {
                $auth->audit((int)$admin['id'], 'access_denied', 'Audit permission required');
                $stop(403, 'You do not have permission to view audit logs.');
            }
            $auth->audit((int)$admin['id'], 'audit_viewed', 'Viewed latest 100 audit events');
            $logs = $db->query('SELECT l.id,u.email,l.action,l.reason,l.created_at FROM admin_activity_logs l LEFT JOIN admin_users u ON u.id=l.admin_id ORDER BY l.id DESC LIMIT 100')->fetchAll();
        }
    }
    $csrf = $_SESSION['csrf'];
    require dirname(__DIR__) . '/views/' . ($page === 'login' ? 'login' : 'dashboard') . '.php';
} catch (Throwable $e) {
    // Do not leak DSNs, SQL, request bodies, cookies, or credentials.
    error_log('NOVIKOV admin request failed: ' . get_class($e));
    $stop(503, 'Administrator service unavailable. Check database migrations and secure configuration. Real-money operations remain disabled.');
}
