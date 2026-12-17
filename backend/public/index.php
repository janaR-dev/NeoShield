<?php
declare(strict_types=1);

use NeoShield\Controllers\AdminController;
use NeoShield\Controllers\AiController;
use NeoShield\Controllers\AlertController;
use NeoShield\Controllers\AuthController;
use NeoShield\Controllers\ClinicalController;
use NeoShield\Controllers\DashboardController;
use NeoShield\Controllers\InvestigationController;
use NeoShield\Controllers\LabController;
use NeoShield\Controllers\NotificationController;
use NeoShield\Controllers\PatientController;
use NeoShield\Controllers\PreventionController;
use NeoShield\Controllers\ReportController;
use NeoShield\Controllers\SurveillanceController;
use NeoShield\Core\Auth;
use NeoShield\Core\Config;
use NeoShield\Core\Database;
use NeoShield\Core\Http;
use NeoShield\Core\Router;

$root = dirname(__DIR__, 2);
require $root . '/backend/src/Core/Config.php';
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'NeoShield\\')) {
        $path = $root . '/backend/src/' . str_replace('\\', '/', substr($class, strlen('NeoShield\\'))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
});

http_response_code(200);
header_remove('X-Powered-By');
ini_set('display_errors', '0');
error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('error_log', $root . '/backend/storage/php-error.log');

Config::load($root);
Http::$ip = $_SERVER['REMOTE_ADDR'] ?? null;

$corsOrigin = (string) Config::get('cors_origin', '*');
header('Access-Control-Allow-Origin: ' . $corsOrigin);
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$rawBody = file_get_contents('php://input') ?: '';
Http::$query = $_GET;
Http::$body = [];
if ($rawBody !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        Http::$body = $decoded;
    } elseif (str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/x-www-form-urlencoded')) {
        Http::$body = $_POST;
    }
}

set_exception_handler(static function (Throwable $e): void {
    error_log('[NeoShield] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    Http::error('The server could not complete this request. Try again or contact an administrator.', 500);
});

if (!Database::isInstalled()) {
    Http::json([
        'error' => 'The database is not installed.',
        'hint' => 'Run: php database/seed.php',
    ], 503);
    exit;
}

$router = new Router();
$auth = new AuthController();

/** @param callable():void $handler */
$public = static function (string $method, string $path, callable $handler) use ($router): void {
    $router->add($method, $path, static function () use ($handler): void {
        $handler();
    });
};

/** @param callable():void $handler */
$guard = static function (string $method, string $path, ?string $permission, callable $handler) use ($router): void {
    $router->add($method, $path, static function () use ($permission, $handler): void {
        if (!Auth::authenticate(Http::bearer())) {
            Http::error('Authentication required. Sign in again.', 401);
            return;
        }
        if ($permission !== null && !Auth::hasPermission($permission)) {
            Http::error('Your role does not allow this action.', 403);
            return;
        }
        $handler();
    });
};

// Authentication
$public('POST', '/api/auth/login', fn () => $auth->login());
$public('POST', '/api/auth/forgot-password', fn () => $auth->forgotPassword());
$public('POST', '/api/auth/reset-password', fn () => $auth->resetPassword());
$public('GET', '/api/health', static function (): void {
    Http::json([
        'status' => 'ok',
        'service' => 'NeoShield API',
        'time' => gmdate('c'),
        'ai' => (new \NeoShield\Services\AiClient())->health(),
    ]);
});

// Wall display feed: read-only device key, aggregate counts only.
$device = new \NeoShield\Controllers\DeviceController();
$public('GET', '/api/device/summary', fn () => $device->summary());

$guard('POST', '/api/auth/logout', null, fn () => $auth->logout());
$guard('GET', '/api/auth/me', null, fn () => $auth->me());
$guard('GET', '/api/auth/login-history', null, fn () => $auth->loginHistory());
$guard('POST', '/api/auth/change-password', null, fn () => $auth->changePassword());

// Dashboard
$dashboard = new DashboardController();
$guard('GET', '/api/dashboard/overview', 'dashboard.read', fn () => $dashboard->overview());
$guard('GET', '/api/dashboard/activity', 'dashboard.read', fn () => $dashboard->activity());

// Patients
$patients = new PatientController();
$guard('GET', '/api/patients', 'patients.read', fn () => $patients->index());
$guard('GET', '/api/patients/{id}', 'patients.read', fn () => $patients->show(Http::$params['id']));
$guard('GET', '/api/patients/{id}/timeline', 'patients.read', fn () => $patients->timeline(Http::$params['id']));
$guard('POST', '/api/patients', 'patients.write', fn () => $patients->store());
$guard('PUT', '/api/patients/{id}', 'patients.write', fn () => $patients->update(Http::$params['id']));

// Laboratory
$labs = new LabController();
$guard('GET', '/api/labs', 'labs.read', fn () => $labs->index());
$guard('GET', '/api/labs/{id}', 'labs.read', fn () => $labs->show(Http::$params['id']));
$guard('POST', '/api/labs', 'labs.write', fn () => $labs->store());
$guard('POST', '/api/labs/import', 'labs.write', fn () => $labs->import());
$guard('POST', '/api/labs/{id}/status', 'labs.verify', fn () => $labs->updateStatus(Http::$params['id']));

// Clinical and nursing
$clinical = new ClinicalController();
$guard('GET', '/api/observations', 'observations.read', fn () => $clinical->observations());
$guard('POST', '/api/observations', 'observations.write', fn () => $clinical->storeObservation());
$guard('GET', '/api/nursing', 'observations.read', fn () => $clinical->nursing());
$guard('POST', '/api/nursing', 'observations.write', fn () => $clinical->storeNursing());
$guard('GET', '/api/incidents', 'observations.read', fn () => $clinical->incidents());
$guard('POST', '/api/incidents', 'observations.write', fn () => $clinical->storeIncident());
$guard('GET', '/api/handovers', 'observations.read', fn () => $clinical->handovers());
$guard('POST', '/api/handovers', 'observations.write', fn () => $clinical->storeHandover());

// Surveillance
$surveillance = new SurveillanceController();
$guard('GET', '/api/surveillance/overview', 'surveillance.read', fn () => $surveillance->overview());
$guard('GET', '/api/surveillance/events', 'surveillance.read', fn () => $surveillance->events());
$guard('GET', '/api/surveillance/rules', 'surveillance.read', fn () => $surveillance->rules());
$guard('PUT', '/api/surveillance/rules/{id}', 'surveillance.configure', fn () => $surveillance->updateRule(Http::$params['id']));
$guard('POST', '/api/surveillance/run', 'surveillance.run', fn () => $surveillance->run());
$guard('POST', '/api/surveillance/events/{id}/review', 'alerts.review', fn () => $surveillance->reviewEvent(Http::$params['id']));

// Prevention and quality
$prevention = new PreventionController();
$guard('GET', '/api/prevention/summary', 'prevention.read', fn () => $prevention->summary());
$guard('POST', '/api/prevention/hand-hygiene', 'prevention.write', fn () => $prevention->storeHandHygiene());
$guard('POST', '/api/prevention/bundles', 'prevention.write', fn () => $prevention->storeBundle());
$guard('POST', '/api/prevention/cleaning', 'prevention.write', fn () => $prevention->storeCleaning());
$guard('POST', '/api/prevention/exposures', 'prevention.write', fn () => $prevention->storeExposure());
$guard('PUT', '/api/prevention/exposures/{id}/isolation', 'prevention.write', fn () => $prevention->updateExposureIsolation(Http::$params['id']));
$guard('POST', '/api/prevention/antimicrobials', 'prevention.write', fn () => $prevention->storeAntimicrobial());
$guard('POST', '/api/prevention/lines/{id}/review', 'prevention.write', fn () => $prevention->reviewLine(Http::$params['id']));

// Alerts
$alerts = new AlertController();
$guard('GET', '/api/alerts', 'alerts.read', fn () => $alerts->index());
$guard('GET', '/api/alerts/categories', 'alerts.read', fn () => $alerts->categories());
$guard('GET', '/api/alerts/{id}', 'alerts.read', fn () => $alerts->show(Http::$params['id']));
$guard('POST', '/api/alerts/{id}/assign', 'alerts.review', fn () => $alerts->assign(Http::$params['id']));
$guard('POST', '/api/alerts/{id}/review', 'alerts.review', fn () => $alerts->review(Http::$params['id']));
$guard('POST', '/api/alerts/{id}/notes', 'alerts.read', fn () => $alerts->addNote(Http::$params['id']));

// Investigations
$investigations = new InvestigationController();
$guard('GET', '/api/investigations', 'investigations.read', fn () => $investigations->index());
$guard('GET', '/api/investigations/{id}', 'investigations.read', fn () => $investigations->show(Http::$params['id']));
$guard('POST', '/api/investigations', 'investigations.write', fn () => $investigations->store());
$guard('PUT', '/api/investigations/{id}', 'investigations.write', fn () => $investigations->update(Http::$params['id']));
$guard('POST', '/api/investigations/{id}/assign', 'investigations.write', fn () => $investigations->assign(Http::$params['id']));
$guard('POST', '/api/investigations/{id}/actions', 'investigations.write', fn () => $investigations->addAction(Http::$params['id']));
$guard('PUT', '/api/investigations/{id}/actions/{actionId}', 'investigations.write', fn () => $investigations->updateAction(Http::$params['id'], Http::$params['actionId']));

// AI
$ai = new AiController();
$guard('GET', '/api/ai/analytics', 'ai.read', fn () => $ai->analytics());
$guard('GET', '/api/ai/model-status', 'ai.read', fn () => $ai->modelStatus());
$guard('POST', '/api/ai/run', 'ai.run', fn () => $ai->run());
$guard('POST', '/api/ai/investigations/{id}/summarize', 'ai.read', fn () => $ai->summarize(Http::$params['id']));

// Reports
$reports = new ReportController();
$guard('GET', '/api/reports/catalog', 'reports.read', fn () => $reports->catalog());
$guard('GET', '/api/reports/history', 'reports.read', fn () => $reports->history());
$guard('GET', '/api/reports/{type}/summary', 'reports.read', fn () => $reports->summarize(Http::$params['type']));
$guard('GET', '/api/reports/{type}', 'reports.generate', fn () => $reports->show(Http::$params['type']));

// Admin
$admin = new AdminController();
$guard('GET', '/api/admin/users', 'users.manage', fn () => $admin->users());
$guard('POST', '/api/admin/users', 'users.manage', fn () => $admin->storeUser());
$guard('PUT', '/api/admin/users/{id}', 'users.manage', fn () => $admin->updateUser(Http::$params['id']));
$guard('GET', '/api/admin/facilities', 'facilities.manage', fn () => $admin->facilities());
$guard('POST', '/api/admin/facilities', 'facilities.manage', fn () => $admin->storeFacility());
$guard('POST', '/api/admin/units', 'facilities.manage', fn () => $admin->storeUnit());
$guard('GET', '/api/admin/settings', 'settings.manage', fn () => $admin->settings());
$guard('PUT', '/api/admin/settings', 'settings.manage', fn () => $admin->updateSettings());
$guard('GET', '/api/admin/audit-logs', 'audit.read', fn () => $admin->auditLogs());
$guard('GET', '/api/admin/platform', 'settings.manage', fn () => $admin->platform());

// Notifications and lookups
$notifications = new NotificationController();
$guard('GET', '/api/notifications', null, fn () => $notifications->index());
$guard('POST', '/api/notifications/{id}/read', null, fn () => $notifications->markRead(Http::$params['id']));
$guard('POST', '/api/notifications/read-all', null, fn () => $notifications->markAllRead());
$guard('GET', '/api/meta/units', null, fn () => $notifications->units());
$guard('GET', '/api/meta/admissions', null, fn () => $notifications->admissionsLookup());

$router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $path);
