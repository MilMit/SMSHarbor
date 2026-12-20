<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Autoloader.php';

use SMSHarbor\Server\Database\Connection;
use SMSHarbor\Server\Database\Migrator;
use SMSHarbor\Server\Support\Uuid;

$lockFile = __DIR__ . '/../storage/.installed.lock';
if (is_file($lockFile)) {
    http_response_code(403);
    echo 'SMSHarbor is already installed. Remove storage/.installed.lock only via CLI if re-installing.';
    exit;
}

$checks = [
    'php_version' => version_compare(PHP_VERSION, '8.2.0', '>='),
    'pdo' => extension_loaded('pdo'),
    'openssl' => extension_loaded('openssl'),
    'json' => extension_loaded('json'),
    'config_writable' => is_writable(__DIR__ . '/../config'),
    'storage_writable' => is_writable(__DIR__ . '/../storage'),
];

$error = null;
$success = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $driver = $_POST['db_driver'] ?? 'mysql';
    $host = trim((string) ($_POST['db_host'] ?? '127.0.0.1'));
    $port = (int) ($_POST['db_port'] ?? 3306);
    $dbName = trim((string) ($_POST['db_name'] ?? 'smsharbor'));
    $dbUser = trim((string) ($_POST['db_user'] ?? ''));
    $dbPass = (string) ($_POST['db_pass'] ?? '');
    $adminEmail = trim((string) ($_POST['admin_email'] ?? ''));
    $adminPass = (string) ($_POST['admin_pass'] ?? '');
    $baseUrl = rtrim(trim((string) ($_POST['base_url'] ?? '')), '/');

    if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL) || strlen($adminPass) < 12) {
        $error = 'Valid admin email and password (min 12 chars) are required.';
    } else {
        $encKey = base64_encode(random_bytes(32));
        $cfg = [
            'app_name' => 'SMSHarbor',
            'env' => 'production',
            'base_url' => $baseUrl,
            'encryption_key_b64' => $encKey,
            'db' => [
                'driver' => $driver === 'sqlite' ? 'sqlite' : 'mysql',
                'host' => $host,
                'port' => $port,
                'database' => $dbName,
                'username' => $dbUser,
                'password' => $dbPass,
                'sqlite_path' => __DIR__ . '/../storage/smsharbor.sqlite',
            ],
            'security' => [
                'trusted_proxies' => [],
                'hmac_skew_seconds' => 300,
                'allow_private_webhooks' => false,
                'session_ttl_seconds' => 43200,
            ],
            'queue' => [
                'lease_seconds' => 60,
                'max_claim_batch' => 10,
                'heartbeat_offline_seconds' => 180,
            ],
        ];
        try {
            $pdo = Connection::make($cfg['db']);
            Migrator::migrate($pdo, $cfg['db']['driver'], __DIR__ . '/../migrations');
            $tenantId = Uuid::v4();
            $userId = Uuid::v4();
            $roleId = Uuid::v4();
            $now = Uuid::nowUtc();
            $pdo->prepare('INSERT INTO tenants (id, name, slug, profile_mode, created_at) VALUES (:id, :n, :s, :pm, :ca)')
                ->execute([':id' => $tenantId, ':n' => 'Default Organization', ':s' => 'default', ':pm' => 'business', ':ca' => $now]);
            $pdo->prepare('INSERT INTO users (id, email, password_hash, created_at) VALUES (:id, :e, :p, :ca)')
                ->execute([':id' => $userId, ':e' => $adminEmail, ':p' => password_hash($adminPass, PASSWORD_DEFAULT), ':ca' => $now]);
            $pdo->prepare('INSERT INTO roles (id, tenant_id, name) VALUES (:id, :t, :n)')
                ->execute([':id' => $roleId, ':t' => $tenantId, ':n' => 'owner']);
            $pdo->prepare('INSERT INTO membership (id, tenant_id, user_id, role_id, created_at) VALUES (:id, :t, :u, :r, :ca)')
                ->execute([':id' => Uuid::v4(), ':t' => $tenantId, ':u' => $userId, ':r' => $roleId, ':ca' => $now]);

            $cfgContent = "<?php\ndeclare(strict_types=1);\nreturn " . var_export($cfg, true) . ";\n";
            file_put_contents(__DIR__ . '/../config/config.php', $cfgContent, LOCK_EX);
            file_put_contents($lockFile, 'installed:' . $now . "\n", LOCK_EX);
            $success = 'SMSHarbor installed and locked successfully.';
        } catch (\Throwable $e) {
            $error = 'Installation failed: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>SMSHarbor Web Installer</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <style>
    body { font-family: system-ui, sans-serif; max-width: 680px; margin: 2rem auto; padding: 0 1rem; background: #0f172a; color: #e2e8f0; }
    .card { background: #1e293b; padding: 1.5rem; border-radius: 10px; margin-bottom: 1rem; }
    label { display: block; margin-top: 0.75rem; font-size: 0.9rem; }
    input, select { width: 100%; padding: 0.5rem; margin-top: 0.25rem; border-radius: 6px; border: 1px solid #334155; background: #0f172a; color: #fff; box-sizing: border-box; }
    button { margin-top: 1.25rem; padding: 0.75rem 1.25rem; background: #0ea5e9; color: #fff; border: 0; border-radius: 6px; cursor: pointer; font-weight: 600; }
    .ok { color: #4ade80; } .bad { color: #f87171; }
  </style>
</head>
<body>
  <h1>SMSHarbor Installer</h1>
  <div class="card">
    <h3>Environment Checks</h3>
    <ul>
      <?php foreach ($checks as $name => $ok): ?>
        <li class="<?= $ok ? 'ok' : 'bad' ?>"><?= htmlspecialchars($name) ?>: <?= $ok ? 'PASS' : 'FAIL' ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php if ($error): ?><div class="card bad"><?= $error ?></div><?php endif; ?>
  <?php if ($success): ?><div class="card ok"><?= $success ?> <a href="/" style="color:#38bdf8">Open Dashboard</a></div><?php else: ?>
  <form method="post" class="card">
    <h3>Configuration</h3>
    <label>Base URL (HTTPS) <input name="base_url" value="https://<?= htmlspecialchars($_SERVER['HTTP_HOST'] ?? 'localhost') ?>"></label>
    <label>DB Driver <select name="db_driver"><option value="mysql">MySQL 8 / MariaDB</option><option value="sqlite">SQLite (Experimental Single-User)</option></select></label>
    <label>DB Host <input name="db_host" value="127.0.0.1"></label>
    <label>DB Port <input name="db_port" value="3306"></label>
    <label>DB Name <input name="db_name" value="smsharbor"></label>
    <label>DB User <input name="db_user" value="smsharbor"></label>
    <label>DB Password <input type="password" name="db_pass"></label>
    <label>Admin Email <input type="email" name="admin_email" required></label>
    <label>Admin Password (min 12 chars) <input type="password" name="admin_pass" minlength="12" required></label>
    <button type="submit">Install SMSHarbor</button>
  </form>
  <?php endif; ?>
</body>
</html>
