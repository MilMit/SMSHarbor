<?php
declare(strict_types=1);

use SMSHarbor\Server\Queue\QueueService;
use SMSHarbor\Server\Queue\StateMachine;
use SMSHarbor\Server\Support\ComplianceGuard;
use SMSHarbor\Server\Support\CostAndQuota;
use SMSHarbor\Server\Support\Crypto;
use SMSHarbor\Server\Support\JalaliAndQuietHours;
use SMSHarbor\Server\Support\PhoneNormalizer;
use SMSHarbor\Server\Support\SsrfGuard;
use SMSHarbor\Server\Support\Totp;
use SMSHarbor\Server\Support\Uuid;
use SMSHarbor\Server\Webhook\OutboxDispatcher;

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')]);
    session_start();
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
if (!headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}

$lang = ($_GET['lang'] ?? 'fa') === 'en' ? 'en' : 'fa';
$dir = $lang === 'fa' ? 'rtl' : 'ltr';
$theme = ($_GET['theme'] ?? 'light') === 'dark' ? 'dark' : 'light';
$rangeDays = in_array((int) ($_GET['range'] ?? 14), [1, 7, 14, 30], true) ? (int) ($_GET['range'] ?? 14) : 14;
$flash = null;
$flashErr = null;
$newSecretOnce = null;
$pairingUrlOnce = null;
$totpUriOnce = null;
$activeTz = 'Asia/Tehran';
$supportedTzs = ['Asia/Tehran', 'UTC', 'Asia/Dubai', 'Europe/Istanbul', 'Europe/London', 'America/New_York'];

if (isset($pdo) && $pdo instanceof PDO && !empty($_SESSION['tenant_id'])) {
    $tzSt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :k');
    $tzSt->execute([':k' => 'timezone:' . $_SESSION['tenant_id']]);
    $tzVal = $tzSt->fetchColumn();
    if (is_string($tzVal) && in_array($tzVal, $supportedTzs, true)) {
        $activeTz = $tzVal;
    }
}

if (isset($pdo) && $pdo instanceof PDO && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string) ($_POST['csrf'] ?? '');
    if (!hash_equals($_SESSION['csrf'], $csrf)) {
        $flashErr = 'Invalid CSRF token.';
    } elseif (($_POST['action'] ?? '') === 'login') {
        $email = trim((string) ($_POST['email'] ?? ''));
        $pass = (string) ($_POST['password'] ?? '');
        $totpCode = trim((string) ($_POST['totp_code'] ?? ''));
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $bucket = 'login:' . hash('sha256', $ip);
        $nowUtc = Uuid::nowUtc();
        $winCut = gmdate('Y-m-d H:i:s', time() - 900);

        $rlSt = $pdo->prepare('SELECT window_start, hit_count FROM rate_limits WHERE bucket_key = :k');
        $rlSt->execute([':k' => $bucket]);
        $rl = $rlSt->fetch();
        $hits = ($rl && $rl['window_start'] >= $winCut) ? (int) $rl['hit_count'] : 0;

        if ($hits >= 10) {
            $flashErr = $lang === 'fa' ? 'تعداد تلاش‌های ناموفق زیاد است. ۱۵ دقیقه بعد دوباره امتحان کنید.' : 'Too many failed login attempts. Try again in 15 minutes.';
        } else {
            $st = $pdo->prepare('SELECT u.id, u.password_hash, u.totp_enabled, u.totp_secret_enc, u.is_active, m.tenant_id FROM users u JOIN membership m ON m.user_id = u.id WHERE u.email = :e LIMIT 1');
            $st->execute([':e' => $email]);
            $u = $st->fetch();
            $passOk = ($u && (int) $u['is_active'] === 1 && password_verify($pass, $u['password_hash']));
            $totpOk = true;
            if ($passOk && !empty($u['totp_enabled']) && !empty($u['totp_secret_enc'])) {
                try {
                    $sec = Crypto::decrypt((string) $u['totp_secret_enc'], (string) ($config['encryption_key_b64'] ?? ''));
                    $totpOk = Totp::verify($sec, $totpCode, 1);
                } catch (\Throwable $e) {
                    $totpOk = false;
                }
            }
            if ($passOk && $totpOk) {
                $pdo->prepare('DELETE FROM rate_limits WHERE bucket_key = :k')->execute([':k' => $bucket]);
                session_regenerate_id(true);
                $_SESSION['user_id'] = $u['id'];
                $_SESSION['tenant_id'] = $u['tenant_id'];
                $_SESSION['user_email'] = $email;
                $flash = $lang === 'fa' ? 'خوش آمدید! ورود با موفقیت انجام شد.' : 'Signed in successfully.';
            } else {
                $newHits = $hits + 1;
                $winStart = ($rl && $rl['window_start'] >= $winCut) ? $rl['window_start'] : $nowUtc;
                if ($rl) {
                    $pdo->prepare('UPDATE rate_limits SET window_start = :ws, hit_count = :hc WHERE bucket_key = :k')
                        ->execute([':ws' => $winStart, ':hc' => $newHits, ':k' => $bucket]);
                } else {
                    $pdo->prepare('INSERT INTO rate_limits (bucket_key, window_start, hit_count) VALUES (:k, :ws, :hc)')
                        ->execute([':k' => $bucket, ':ws' => $winStart, ':hc' => $newHits]);
                }
                $flashErr = ($passOk && !$totpOk)
                    ? ($lang === 'fa' ? 'کد تایید دو مرحله‌ای (2FA) اشتباه یا وارد نشده است.' : 'Invalid or missing 2FA TOTP code.')
                    : ($lang === 'fa' ? 'ایمیل یا رمز عبور اشتباه است.' : 'Invalid email or password.');
            }
        }
    } elseif (($_POST['action'] ?? '') === 'logout') {
        session_destroy();
        header('Location: ?lang=' . $lang . '&theme=' . $theme);
        exit;
    } elseif (!empty($_SESSION['tenant_id'])) {
        $tenantId = (string) $_SESSION['tenant_id'];
        $act = (string) ($_POST['action'] ?? '');
        $q = new QueueService($pdo, (string) ($config['encryption_key_b64'] ?? ''));
        if ($act === 'send_sms') {
            try {
                $idem = trim((string) ($_POST['idempotency_key'] ?? '')) ?: ('dash_' . bin2hex(random_bytes(8)));
                $rawSch = trim((string) ($_POST['scheduled_at'] ?? ''));
                $schUtc = null;
                if ($rawSch !== '') {
                    $dt = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $rawSch, new \DateTimeZone($activeTz))
                        ?: new \DateTimeImmutable($rawSch, new \DateTimeZone($activeTz));
                    $schUtc = $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                }
                $res = $q->enqueue($tenantId, [
                    'recipient' => (string) ($_POST['recipient'] ?? ''),
                    'body' => (string) ($_POST['body'] ?? ''),
                    'device_id' => !empty($_POST['device_id']) ? (string) $_POST['device_id'] : null,
                    'sim_id' => !empty($_POST['sim_id']) ? (string) $_POST['sim_id'] : null,
                    'priority' => (string) ($_POST['priority'] ?? 'normal'),
                    'client_reference' => 'dashboard',
                    'scheduled_at' => $schUtc,
                    'respect_quiet_hours' => !empty($_POST['respect_quiet_hours']),
                    'timezone' => $activeTz,
                ], $idem);
                $flash = ($lang === 'fa' ? 'پیام در صف قرار گرفت (HTTP 202): ' : 'Message queued (HTTP 202): ') . ($res['body']['id'] ?? '');
            } catch (\Throwable $e) {
                $flashErr = $e->getMessage();
            }
        } elseif ($act === 'send_scheduled_now') {
            try {
                $q->releaseScheduledNow($tenantId, (string) ($_POST['message_id'] ?? ''), 'operator');
                $flash = $lang === 'fa' ? 'پیام زمان‌بندی‌شده به صف ارسال فوری منتقل شد.' : 'Scheduled message moved to immediate queue.';
            } catch (\Throwable $e) {
                $flashErr = $e->getMessage();
            }
        } elseif ($act === 'cancel_msg') {
            try {
                $q->cancelMessage($tenantId, (string) ($_POST['message_id'] ?? ''), 'operator');
                $flash = $lang === 'fa' ? 'پیام لغو شد.' : 'Message cancelled.';
            } catch (\Throwable $e) {
                $flashErr = $e->getMessage();
            }
        } elseif ($act === 'cancel_all_queued') {
            $now = Uuid::nowUtc();
            $st = $pdo->prepare("UPDATE messages SET state = 'CANCELLED', updated_at = :now WHERE tenant_id = :t AND state IN ('QUEUED', 'SCHEDULED', 'RETRY_PENDING')");
            $st->execute([':now' => $now, ':t' => $tenantId]);
            $pdo->prepare("DELETE FROM message_queue WHERE tenant_id = :t AND message_id IN (SELECT id FROM messages WHERE tenant_id = :t2 AND state = 'CANCELLED')")
                ->execute([':t' => $tenantId, ':t2' => $tenantId]);
            $flash = $lang === 'fa' ? 'تمام پیام‌های قدیمیِ در صف لغو شدند.' : 'All queued messages cancelled.';
        } elseif ($act === 'revoke_api_key') {
            $pdo->prepare('UPDATE api_keys SET revoked_at = :now WHERE id = :id AND tenant_id = :t')
                ->execute([':now' => Uuid::nowUtc(), ':id' => (string) ($_POST['key_id'] ?? ''), ':t' => $tenantId]);
            $flash = $lang === 'fa' ? 'کلید API باطل شد.' : 'API key revoked.';
        } elseif ($act === 'batch_csv') {
            $csv = trim((string) ($_POST['csv_lines'] ?? ''));
            $tpl = trim((string) ($_POST['batch_template'] ?? ''));
            $bDev = !empty($_POST['device_id']) ? (string) $_POST['device_id'] : null;
            $bSim = !empty($_POST['sim_id']) ? (string) $_POST['sim_id'] : null;
            $queuedCnt = 0; $skippedCnt = 0;
            foreach (preg_split('/\r?\n/', $csv) as $idx => $line) {
                $cols = array_map('trim', str_getcsv($line));
                if (empty($cols[0])) continue;
                $msgText = str_replace(['{name}', '{code}', '{col3}', '{col4}'], [$cols[1] ?? '', $cols[2] ?? '', $cols[3] ?? '', $cols[4] ?? ''], $tpl);
                try {
                    $q->enqueue($tenantId, ['recipient' => $cols[0], 'body' => $msgText, 'device_id' => $bDev, 'sim_id' => $bSim, 'client_reference' => 'csv_batch'], 'csv_' . bin2hex(random_bytes(6)) . '_' . $idx);
                    $queuedCnt++;
                } catch (\Throwable $e) {
                    $skippedCnt++;
                }
            }
            $flash = "CSV Batch: queued=$queuedCnt, skipped=$skippedCnt";
        } elseif ($act === 'create_pair_token') {
            $rawToken = 'sh_pair_' . bin2hex(random_bytes(12));
            $now = Uuid::nowUtc();
            $pdo->prepare('INSERT INTO pairing_tokens (id, tenant_id, token_hash, scopes_json, expires_at, created_at) VALUES (:id, :t, :h, :sc, :exp, :ca)')
                ->execute([':id' => Uuid::v4(), ':t' => $tenantId, ':h' => hash('sha256', $rawToken), ':sc' => '["gateway"]', ':exp' => Uuid::addSecondsUtc(600), ':ca' => $now]);
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? '';
            $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
            $baseUrlCfg = $host !== '' ? ($scheme . '://' . $host . ($scriptDir !== '/' ? $scriptDir : '')) : rtrim((string) ($config['base_url'] ?? 'https://gateway.example.invalid'), '/');
            $pairingUrlOnce = 'smsharbor://pair?url=' . rawurlencode($baseUrlCfg) . '&token=' . rawurlencode($rawToken);
            $flash = $lang === 'fa' ? 'کد QR جفت‌سازی ۱۰ دقیقه‌ای ساخته شد.' : 'One-time pairing QR generated (valid 10m).';
        } elseif ($act === 'create_api_key') {
            $name = trim((string) ($_POST['client_name'] ?? 'Web Client'));
            $clientId = Uuid::v4();
            $rawKey = 'shk_' . bin2hex(random_bytes(20));
            $now = Uuid::nowUtc();
            $pdo->prepare('INSERT INTO api_clients (id, tenant_id, name, scopes_json, created_at) VALUES (:id, :t, :n, :sc, :ca)')
                ->execute([':id' => $clientId, ':t' => $tenantId, ':n' => $name, ':sc' => '["messages:send","messages:read","devices:read"]', ':ca' => $now]);
            $pdo->prepare('INSERT INTO api_keys (id, client_id, tenant_id, key_prefix, key_hash, created_at) VALUES (:id, :cid, :t, :kp, :kh, :ca)')
                ->execute([':id' => Uuid::v4(), ':cid' => $clientId, ':t' => $tenantId, ':kp' => substr($rawKey, 0, 10), ':kh' => hash('sha256', $rawKey), ':ca' => $now]);
            $newSecretOnce = $rawKey;
            $flash = $lang === 'fa' ? 'کلید API ساخته شد.' : 'Scoped API key created.';
        } elseif ($act === 'add_webhook') {
            try {
                $url = trim((string) ($_POST['webhook_url'] ?? ''));
                SsrfGuard::validateWebhookUrl($url, (bool) ($config['security']['allow_private_webhooks'] ?? false));
                $sec = bin2hex(random_bytes(20));
                $pdo->prepare('INSERT INTO webhooks (id, tenant_id, url, events_json, secret_enc, created_at) VALUES (:id, :t, :u, :ej, :se, :ca)')
                    ->execute([':id' => Uuid::v4(), ':t' => $tenantId, ':u' => $url, ':ej' => '["sms.sent","sms.delivered","sms.failed","sms.unknown"]', ':se' => Crypto::encrypt($sec, (string) ($config['encryption_key_b64'] ?? '')), ':ca' => Uuid::nowUtc()]);
                $newSecretOnce = $sec;
                $flash = $lang === 'fa' ? 'وب‌هوک HTTPS ثبت شد.' : 'HTTPS webhook registered.';
            } catch (\Throwable $e) {
                $flashErr = $e->getMessage();
            }
        } elseif ($act === 'enable_2fa') {
            $sec = Totp::generateSecret();
            $enc = Crypto::encrypt($sec, (string) ($config['encryption_key_b64'] ?? ''));
            $pdo->prepare('UPDATE users SET totp_secret_enc = :se, totp_enabled = 1 WHERE id = :uid')->execute([':se' => $enc, ':uid' => $_SESSION['user_id']]);
            $newSecretOnce = "TOTP 2FA Secret: $sec";
            $totpUriOnce = 'otpauth://totp/SMSHarbor:' . rawurlencode((string) ($_SESSION['user_email'] ?? 'admin')) . '?secret=' . $sec . '&issuer=SMSHarbor';
            $flash = $lang === 'fa' ? 'تایید دو مرحله‌ای (2FA) فعال شد.' : '2FA TOTP enabled.';
        } elseif ($act === 'set_timezone') {
            $reqTz = trim((string) ($_POST['timezone'] ?? 'Asia/Tehran'));
            if (in_array($reqTz, $supportedTzs, true)) {
                $tzKey = 'timezone:' . $tenantId;
                $now = Uuid::nowUtc();
                $ex = $pdo->prepare('SELECT setting_key FROM system_settings WHERE setting_key = :k');
                $ex->execute([':k' => $tzKey]);
                if ($ex->fetch()) {
                    $pdo->prepare('UPDATE system_settings SET setting_value = :v, updated_at = :u WHERE setting_key = :k')->execute([':v' => $reqTz, ':u' => $now, ':k' => $tzKey]);
                } else {
                    $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, :u)')->execute([':k' => $tzKey, ':v' => $reqTz, ':u' => $now]);
                }
                $activeTz = $reqTz;
                $flash = $lang === 'fa' ? "منطقه زمانی روی $reqTz تنظیم شد." : "Timezone set to $reqTz.";
            }
        } elseif ($act === 'test_webhook') {
            try {
                $disp = new OutboxDispatcher($pdo, (string) ($config['encryption_key_b64'] ?? ''), (bool) ($config['security']['allow_private_webhooks'] ?? false));
                $disp->sendTestEvent($tenantId, (string) ($_POST['webhook_id'] ?? ''));
                $flash = $lang === 'fa' ? 'رویداد تست امضاشده ارسال شد.' : 'Signed test webhook dispatched.';
            } catch (\Throwable $e) {
                $flashErr = $e->getMessage();
            }
        } elseif ($act === 'toggle_webhook') {
            $pdo->prepare('UPDATE webhooks SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END WHERE id = :id AND tenant_id = :t')
                ->execute([':id' => (string) ($_POST['webhook_id'] ?? ''), ':t' => $tenantId]);
            $flash = $lang === 'fa' ? 'وضعیت وب‌هوک تغییر کرد.' : 'Webhook status toggled.';
        } elseif ($act === 'delete_webhook') {
            $pdo->prepare('DELETE FROM webhooks WHERE id = :id AND tenant_id = :t')
                ->execute([':id' => (string) ($_POST['webhook_id'] ?? ''), ':t' => $tenantId]);
            $flash = $lang === 'fa' ? 'وب‌هوک حذف شد.' : 'Webhook deleted.';
        } elseif ($act === 'change_password') {
            $cur = (string) ($_POST['current_password'] ?? '');
            $nxt = (string) ($_POST['new_password'] ?? '');
            $uSt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
            $uSt->execute([':id' => $_SESSION['user_id']]);
            $uRow = $uSt->fetch();
            if (!$uRow || !password_verify($cur, (string) $uRow['password_hash'])) {
                $flashErr = $lang === 'fa' ? 'رمز عبور فعلی اشتباه است.' : 'Current password is incorrect.';
            } elseif (strlen($nxt) < 8) {
                $flashErr = $lang === 'fa' ? 'رمز جدید باید حداقل ۸ کاراکتر باشد.' : 'New password must be at least 8 characters.';
            } else {
                $pdo->prepare('UPDATE users SET password_hash = :h WHERE id = :id')
                    ->execute([':h' => password_hash($nxt, PASSWORD_DEFAULT), ':id' => $_SESSION['user_id']]);
                $flash = $lang === 'fa' ? 'رمز عبور با موفقیت تغییر یافت.' : 'Password updated.';
            }
        } elseif ($act === 'run_retention') {
            $res = $q->runRetentionCleanup($tenantId, 90, true);
            $totalDel = (int) ($res['pairing_tokens'] ?? 0) + (int) ($res['idempotency_records'] ?? 0) + (int) ($res['message_events'] ?? 0) + (int) ($res['notifications'] ?? 0) + (int) ($res['webhook_deliveries'] ?? 0);
            $flash = ($lang === 'fa' ? 'پاکسازی انجام شد. رکوردهای حذف‌شده: ' : 'Retention cleanup complete. Removed rows: ') . $totalDel;
        } elseif ($act === 'add_suppression') {
            try {
                $num = PhoneNormalizer::normalize((string) ($_POST['suppress_phone'] ?? ''));
                ComplianceGuard::recordSuppression($pdo, $tenantId, $num, 'STOP');
                $flash = ($lang === 'fa' ? 'به لیست لغو اضافه شد: ' : 'Blocked: ') . $num;
            } catch (\Throwable $e) {
                $flashErr = $e->getMessage();
            }
        } elseif ($act === 'resolve_unknown') {
            $msgId = (string) ($_POST['message_id'] ?? '');
            $target = (string) ($_POST['target_state'] ?? '');
            try {
                $st = $pdo->prepare('SELECT state FROM messages WHERE id = :id AND tenant_id = :t');
                $st->execute([':id' => $msgId, ':t' => $tenantId]);
                $row = $st->fetch();
                if ($row) {
                    StateMachine::assertTransition($row['state'], $target, 'operator');
                    $now = Uuid::nowUtc();
                    $pdo->prepare('UPDATE messages SET state = :st, updated_at = :now WHERE id = :id')->execute([':st' => $target, ':now' => $now, ':id' => $msgId]);
                    $pdo->prepare('INSERT INTO message_events (id, message_id, tenant_id, actor, from_state, to_state, created_at) VALUES (:id, :mid, :t, :act, :fr, :to, :ca)')
                        ->execute([':id' => Uuid::v4(), ':mid' => $msgId, ':t' => $tenantId, ':act' => 'operator', ':fr' => $row['state'], ':to' => $target, ':ca' => $now]);
                    $flash = "Resolved $msgId -> $target";
                }
            } catch (\Throwable $e) {
                $flashErr = $e->getMessage();
            }
        } elseif ($act === 'update_per_sim_balance') {
            $devId = trim((string) ($_POST['device_id'] ?? ''));
            $simKey = trim((string) ($_POST['app_sim_key'] ?? 'slot_0')) ?: 'slot_0';
            $balAmt = max(0, (int) ($_POST['balance_amount'] ?? 0));
            $dChk = $pdo->prepare('SELECT id FROM devices WHERE id = :d AND tenant_id = :t');
            $dChk->execute([':d' => $devId, ':t' => $tenantId]);
            if ($dChk->fetch()) {
                CostAndQuota::recordSimBalance($pdo, $tenantId, $devId, $simKey, $balAmt, 'Toman');
                $flash = $lang === 'fa' ? 'شارژ سیم‌کارت بروزرسانی شد.' : 'SIM balance updated.';
            } else {
                $flashErr = $lang === 'fa' ? 'دستگاه یافت نشد.' : 'Device not found.';
            }
        } elseif ($act === 'create_template') {
            $tName = trim((string) ($_POST['template_name'] ?? ''));
            $tBody = trim((string) ($_POST['template_body'] ?? ''));
            if ($tName !== '' && $tBody !== '') {
                preg_match_all('/\{([a-zA-Z0-9_]+)\}/', $tBody, $vm);
                $varsJson = json_encode(array_values(array_unique($vm[1] ?? [])));
                $pdo->prepare('INSERT INTO templates (id, tenant_id, name, body, variables_json, created_at) VALUES (:id, :t, :n, :b, :v, :ca)')
                    ->execute([':id' => Uuid::v4(), ':t' => $tenantId, ':n' => $tName, ':b' => $tBody, ':v' => $varsJson, ':ca' => Uuid::nowUtc()]);
                $flash = $lang === 'fa' ? 'الگو ذخیره شد.' : 'Template saved.';
            }
        } elseif ($act === 'delete_template') {
            $pdo->prepare('DELETE FROM templates WHERE id = :id AND tenant_id = :t')
                ->execute([':id' => (string) ($_POST['template_id'] ?? ''), ':t' => $tenantId]);
            $flash = $lang === 'fa' ? 'الگو حذف شد.' : 'Template deleted.';
        } elseif ($act === 'save_contact') {
            try {
                $cPhone = PhoneNormalizer::normalize((string) ($_POST['contact_phone'] ?? ''));
                $cName = trim((string) ($_POST['contact_name'] ?? ''));
                $ex = $pdo->prepare('SELECT id FROM contacts WHERE tenant_id = :t AND phone_e164 = :p');
                $ex->execute([':t' => $tenantId, ':p' => $cPhone]);
                if ($row = $ex->fetch()) {
                    $pdo->prepare('UPDATE contacts SET display_name = :n WHERE id = :id')->execute([':n' => $cName ?: null, ':id' => $row['id']]);
                } else {
                    $pdo->prepare('INSERT INTO contacts (id, tenant_id, phone_e164, display_name, created_at) VALUES (:id, :t, :p, :n, :ca)')
                        ->execute([':id' => Uuid::v4(), ':t' => $tenantId, ':p' => $cPhone, ':n' => $cName ?: null, ':ca' => Uuid::nowUtc()]);
                }
                $flash = $lang === 'fa' ? 'مخاطب ذخیره شد.' : 'Contact saved.';
            } catch (\Throwable $e) {
                $flashErr = $e->getMessage();
            }
        } elseif ($act === 'delete_contact') {
            $pdo->prepare('DELETE FROM contacts WHERE id = :id AND tenant_id = :t')
                ->execute([':id' => (string) ($_POST['contact_id'] ?? ''), ':t' => $tenantId]);
            $flash = $lang === 'fa' ? 'مخاطب حذف شد.' : 'Contact deleted.';
        } elseif ($act === 'delete_device') {
            $delDevId = trim((string) ($_POST['device_id'] ?? ''));
            if ($delDevId !== '') {
                $pdo->prepare('UPDATE message_queue SET target_device_id = NULL WHERE tenant_id = :t AND target_device_id = :d')
                    ->execute([':t' => $tenantId, ':d' => $delDevId]);
                $pdo->prepare('DELETE FROM system_settings WHERE setting_key LIKE :p')
                    ->execute([':p' => 'sim_balance:' . $delDevId . ':%']);
                $pdo->prepare('DELETE FROM devices WHERE id = :id AND tenant_id = :t')
                    ->execute([':id' => $delDevId, ':t' => $tenantId]);
                $flash = $lang === 'fa' ? 'دستگاه با موفقیت حذف شد.' : 'Device deleted.';
            }
        } elseif ($act === 'add_routing_rule') {
            $rMatch = trim((string) ($_POST['rule_match'] ?? ''));
            $rDev = trim((string) ($_POST['rule_device_id'] ?? ''));
            $rSim = trim((string) ($_POST['rule_sim_id'] ?? ''));
            if ($rMatch !== '' && $rDev !== '') {
                $rKey = 'routing_rules:' . $tenantId;
                $cur = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :k');
                $cur->execute([':k' => $rKey]);
                $arr = json_decode((string) ($cur->fetchColumn() ?: '[]'), true);
                if (!is_array($arr)) $arr = [];
                $arr[] = ['match' => $rMatch, 'device_id' => $rDev, 'sim_id' => $rSim ?: null];
                $val = json_encode($arr, JSON_UNESCAPED_UNICODE);
                $now = Uuid::nowUtc();
                $ex = $pdo->prepare('SELECT setting_key FROM system_settings WHERE setting_key = :k');
                $ex->execute([':k' => $rKey]);
                if ($ex->fetch()) {
                    $pdo->prepare('UPDATE system_settings SET setting_value = :v, updated_at = :u WHERE setting_key = :k')->execute([':v' => $val, ':u' => $now, ':k' => $rKey]);
                } else {
                    $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, :u)')->execute([':k' => $rKey, ':v' => $val, ':u' => $now]);
                }
                $flash = $lang === 'fa' ? 'قانون تقسیم کار ذخیره شد.' : 'Routing rule added.';
            }
        } elseif ($act === 'delete_routing_rule') {
            $idx = (int) ($_POST['rule_idx'] ?? -1);
            $rKey = 'routing_rules:' . $tenantId;
            $cur = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :k');
            $cur->execute([':k' => $rKey]);
            $arr = json_decode((string) ($cur->fetchColumn() ?: '[]'), true);
            if (is_array($arr) && isset($arr[$idx])) {
                array_splice($arr, $idx, 1);
                $pdo->prepare('UPDATE system_settings SET setting_value = :v, updated_at = :u WHERE setting_key = :k')
                    ->execute([':v' => json_encode(array_values($arr), JSON_UNESCAPED_UNICODE), ':u' => Uuid::nowUtc(), ':k' => $rKey]);
                $flash = $lang === 'fa' ? 'قانون حذف شد.' : 'Routing rule deleted.';
            }
        } elseif ($act === 'update_sim_quota') {
            $sId = trim((string) ($_POST['sim_id'] ?? ''));
            $dq = max(1, (int) ($_POST['daily_quota'] ?? 300));
            $pdo->prepare('UPDATE sim_cards SET daily_quota = :dq WHERE id = :id AND tenant_id = :t')
                ->execute([':dq' => $dq, ':id' => $sId, ':t' => $tenantId]);
            $flash = $lang === 'fa' ? 'سهمیه روزانه سیم‌کارت ذخیره شد.' : 'SIM daily quota updated.';
        }
    }
}

$stats = ['QUEUED' => 0, 'RETRY_PENDING' => 0, 'SENT' => 0, 'DELIVERED' => 0, 'FAILED' => 0, 'UNKNOWN' => 0];
$devices = [];
$outboundMessages = [];
$inboundMessages = [];
$unknownMessages = [];
$conversations = [];
$apiKeysList = [];
$webhooksList = [];
$suppressionList = [];
$contactsList = [];
$customTemplates = [];
$alerts = [];
$chartDays = [];
$quotaInfo = ['used_today' => 0, 'daily_limit' => 500, 'percent' => 0];
$jalaliNow = JalaliAndQuietHours::formatJalaliNow($activeTz);
$loggedIn = !empty($_SESSION['tenant_id']);

if ($loggedIn && isset($pdo) && $pdo instanceof PDO) {
    $tId = (string) $_SESSION['tenant_id'];
    try {
        (new QueueService($pdo, (string) ($config['encryption_key_b64'] ?? '')))->releaseDueScheduled($tId, 25);
    } catch (\Throwable $e) {
        // Non-fatal pseudo-cron
    }

    if (($_GET['ajax'] ?? '') === 'msg_detail' && !empty($_GET['id'])) {
        $mSt = $pdo->prepare('SELECT id, direction, recipient_e164, sender_e164, state, segment_count, encoding, created_at FROM messages WHERE id = :id AND tenant_id = :t');
        $mSt->execute([':id' => (string) $_GET['id'], ':t' => $tId]);
        $msgRow = $mSt->fetch();
        $evRows = [];
        if ($msgRow) {
            $eSt = $pdo->prepare('SELECT actor, from_state, to_state, metadata_json, created_at FROM message_events WHERE message_id = :mid AND tenant_id = :t ORDER BY created_at ASC');
            $eSt->execute([':mid' => $msgRow['id'], ':t' => $tId]);
            $evRows = $eSt->fetchAll();
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['message' => $msgRow ?: null, 'events' => $evRows], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (($_GET['ajax'] ?? '') === 'conv_messages' && !empty($_GET['peer'])) {
        $peer = (string) $_GET['peer'];
        $cSt = $pdo->prepare(
            "SELECT id, direction, recipient_e164, sender_e164, body_enc, state, segment_count, created_at
             FROM messages
             WHERE tenant_id = :t AND (recipient_e164 = :p1 OR sender_e164 = :p2)
             ORDER BY created_at ASC LIMIT 40"
        );
        $cSt->execute([':t' => $tId, ':p1' => $peer, ':p2' => $peer]);
        $items = [];
        $encKey = (string) ($config['encryption_key_b64'] ?? '');
        foreach ($cSt->fetchAll() as $r) {
            $txt = '';
            try {
                $txt = Crypto::decrypt((string) $r['body_enc'], $encKey);
            } catch (\Throwable $e) {
                $txt = '[encrypted]';
            }
            $items[] = [
                'id' => $r['id'],
                'direction' => $r['direction'],
                'state' => $r['state'],
                'body' => $txt,
                'created_at' => $r['created_at'],
            ];
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['peer' => $peer, 'messages' => $items], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (($_GET['export'] ?? '') === 'csv') {
        $tariff = 1500;
        $fState = trim((string) ($_GET['state'] ?? ''));
        $fSim = trim((string) ($_GET['sim_id'] ?? ''));
        $sql = 'SELECT id, direction, state, recipient_e164, sender_e164, device_id, sim_id, segment_count, encoding, created_at FROM messages WHERE tenant_id = :t';
        $params = [':t' => $tId];
        if ($fState !== '') { $sql .= ' AND state = :st'; $params[':st'] = $fState; }
        if ($fSim !== '') { $sql .= ' AND sim_id = :sm'; $params[':sm'] = $fSim; }
        $sql .= ' ORDER BY created_at DESC LIMIT 2000';
        $exSt = $pdo->prepare($sql);
        $exSt->execute($params);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="smsharbor-report-' . gmdate('Y-m-d') . '.csv"');
        echo "\xEF\xBB\xBF";
        $outFp = fopen('php://output', 'w');
        fputcsv($outFp, ['id', 'direction', 'state', 'peer', 'device_id', 'sim_id', 'segment_count', 'encoding', 'estimated_cost_toman', 'created_at']);
        foreach ($exSt->fetchAll() as $row) {
            $segs = max(1, (int) $row['segment_count']);
            fputcsv($outFp, [
                $row['id'],
                $row['direction'],
                $row['state'],
                $row['direction'] === 'inbound' ? $row['sender_e164'] : $row['recipient_e164'],
                $row['device_id'] ?? '',
                $row['sim_id'] ?? '',
                $segs,
                $row['encoding'],
                $row['direction'] === 'outbound' ? ($segs * $tariff) : 0,
                $row['created_at'],
            ]);
        }
        fclose($outFp);
        exit;
    }

    $st = $pdo->prepare("SELECT state, COUNT(*) AS cnt FROM messages WHERE tenant_id = :t AND direction = 'outbound' GROUP BY state");
    $st->execute([':t' => $tId]);
    foreach ($st->fetchAll() as $row) {
        $stats[$row['state']] = (int) $row['cnt'];
    }

    $dst = $pdo->prepare(
        'SELECT d.id, d.name, d.platform, d.os_version, d.status, d.last_seen_at,
                h.health_state, h.battery_pct, h.is_charging, h.network_type, h.evidence_json
         FROM devices d LEFT JOIN device_health h ON h.device_id = d.id
         WHERE d.tenant_id = :t ORDER BY d.last_seen_at DESC LIMIT 20'
    );
    $dst->execute([':t' => $tId]);
    $devices = $dst->fetchAll();

    $simBalMap = [];
    $sbSt = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'sim_balance:%'");
    if ($sbSt) {
        foreach ($sbSt->fetchAll() as $sbRow) {
            $decoded = json_decode((string) $sbRow['setting_value'], true);
            if (is_array($decoded)) {
                $simBalMap[(string) $sbRow['setting_key']] = $decoded;
            }
        }
    }

    $simRowsByDev = [];
    $allSims = [];
    $smSt = $pdo->prepare('SELECT id, device_id, app_sim_key, slot_index, display_label, carrier_name, is_esim, is_active, daily_quota, updated_at FROM sim_cards WHERE tenant_id = :t ORDER BY slot_index ASC');
    $smSt->execute([':t' => $tId]);
    foreach ($smSt->fetchAll() as $sr) {
        $bKey = 'sim_balance:' . $sr['device_id'] . ':' . $sr['app_sim_key'];
        $bal = $simBalMap[$bKey] ?? null;
        $sr['balance_amount'] = $bal['amount'] ?? null;
        $sr['balance_currency'] = $bal['currency'] ?? 'Toman';
        $sr['balance_updated_at'] = $bal['updated_at'] ?? null;
        $simRowsByDev[$sr['device_id']][] = $sr;
        $allSims[] = $sr;
    }
    foreach ($devices as &$dvRef) {
        $dvRef['sims'] = $simRowsByDev[$dvRef['id']] ?? [];
        $lastTs = !empty($dvRef['last_seen_at']) ? strtotime((string) $dvRef['last_seen_at'] . ' UTC') : 0;
        if ($lastTs === false || $lastTs < (time() - 90)) {
            $dvRef['status'] = 'offline';
        }
    }
    unset($dvRef);

    $ost = $pdo->prepare("SELECT m.id, m.direction, m.recipient_e164, m.state, m.segment_count, m.encoding, m.device_id, d.name AS device_name, m.sim_id, s.carrier_name AS sim_carrier, m.client_reference AS source_ref, m.created_at FROM messages m LEFT JOIN devices d ON d.id = m.device_id LEFT JOIN sim_cards s ON s.id = m.sim_id WHERE m.tenant_id = :t AND m.direction = 'outbound' ORDER BY m.created_at DESC LIMIT 25");
    $ost->execute([':t' => $tId]);
    $outboundMessages = $ost->fetchAll();

    $ist = $pdo->prepare("SELECT m.id, m.direction, m.sender_e164, m.state, m.segment_count, m.encoding, m.device_id, d.name AS device_name, m.sim_id, s.carrier_name AS sim_carrier, m.client_reference AS source_ref, m.created_at FROM messages m LEFT JOIN devices d ON d.id = m.device_id LEFT JOIN sim_cards s ON s.id = m.sim_id WHERE m.tenant_id = :t AND m.direction = 'inbound' ORDER BY m.created_at DESC LIMIT 25");
    $ist->execute([':t' => $tId]);
    $inboundMessages = $ist->fetchAll();

    $ust = $pdo->prepare("SELECT m.id, m.direction, m.recipient_e164, m.state, m.segment_count, m.encoding, m.device_id, d.name AS device_name, m.sim_id, s.carrier_name AS sim_carrier, m.client_reference AS source_ref, m.created_at FROM messages m LEFT JOIN devices d ON d.id = m.device_id LEFT JOIN sim_cards s ON s.id = m.sim_id WHERE m.tenant_id = :t AND m.state = 'UNKNOWN' ORDER BY m.created_at DESC LIMIT 25");
    $ust->execute([':t' => $tId]);
    $unknownMessages = $ust->fetchAll();

    $routingRules = [];
    $rrSt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :k');
    $rrSt->execute([':k' => 'routing_rules:' . $tId]);
    $rrRaw = $rrSt->fetchColumn();
    if (is_string($rrRaw) && $rrRaw !== '') {
        $routingRules = json_decode($rrRaw, true) ?: [];
    }

    $schSt = $pdo->prepare("SELECT id, recipient_e164, state, segment_count, scheduled_at, created_at FROM messages WHERE tenant_id = :t AND state = 'SCHEDULED' ORDER BY scheduled_at ASC LIMIT 25");
    $schSt->execute([':t' => $tId]);
    $scheduledMessages = $schSt->fetchAll();

    $tplSt = $pdo->prepare('SELECT id, name, body FROM templates WHERE tenant_id = :t ORDER BY created_at DESC LIMIT 30');
    $tplSt->execute([':t' => $tId]);
    $customTemplates = $tplSt->fetchAll();
    $templatesList = $customTemplates;
    if (empty($templatesList)) {
        $templatesList = [
            ['id' => 'otp', 'name' => $lang === 'fa' ? 'کد تایید ورود' : 'OTP Verification', 'body' => $lang === 'fa' ? 'کد تایید شما: {code}' : 'Your verification code: {code}'],
            ['id' => 'pay', 'name' => $lang === 'fa' ? 'یادآور پرداخت' : 'Payment Reminder', 'body' => $lang === 'fa' ? 'مشتری گرامی، سفارش شماره {order} در انتظار پرداخت است.' : 'Dear customer, order #{order} is awaiting payment.'],
            ['id' => 'ship', 'name' => $lang === 'fa' ? 'اطلاع‌رسانی ارسال' : 'Order Shipped', 'body' => $lang === 'fa' ? 'سفارش شما ارسال شد. کد رهگیری: {tracking}' : 'Your order shipped. Tracking: {tracking}'],
        ];
    }

    $ctSt = $pdo->prepare('SELECT id, phone_e164, display_name, created_at FROM contacts WHERE tenant_id = :t ORDER BY created_at DESC LIMIT 50');
    $ctSt->execute([':t' => $tId]);
    $contactsList = $ctSt->fetchAll();

    $simCostSt = $pdo->prepare("SELECT COALESCE(sim_id, 'auto') AS sim_id, COUNT(*) AS msg_cnt, COALESCE(SUM(segment_count), 0) AS seg_cnt FROM messages WHERE tenant_id = :t AND direction = 'outbound' GROUP BY COALESCE(sim_id, 'auto') ORDER BY seg_cnt DESC");
    $simCostSt->execute([':t' => $tId]);
    $simCostBreakdown = $simCostSt->fetchAll();

    $cst = $pdo->prepare('SELECT peer_e164, profile_scope, last_message_at, unread_count FROM conversations WHERE tenant_id = :t ORDER BY last_message_at DESC LIMIT 15');
    $cst->execute([':t' => $tId]);
    $conversations = $cst->fetchAll();

    $akSt = $pdo->prepare('SELECT k.id, c.name, k.key_prefix, k.revoked_at, k.last_used_at, k.created_at FROM api_keys k JOIN api_clients c ON c.id = k.client_id WHERE k.tenant_id = :t ORDER BY k.created_at DESC LIMIT 20');
    $akSt->execute([':t' => $tId]);
    $apiKeysList = $akSt->fetchAll();

    $whSt = $pdo->prepare('SELECT id, url, is_active, failure_count, created_at FROM webhooks WHERE tenant_id = :t ORDER BY created_at DESC LIMIT 20');
    $whSt->execute([':t' => $tId]);
    $webhooksList = $whSt->fetchAll();

    $spSt = $pdo->prepare('SELECT recipient_e164, reason, created_at FROM suppression_lists WHERE tenant_id = :t ORDER BY created_at DESC LIMIT 30');
    $spSt->execute([':t' => $tId]);
    $suppressionList = $spSt->fetchAll();

    $nst = $pdo->prepare('SELECT severity, title, body_redacted, created_at FROM notifications WHERE tenant_id = :t ORDER BY created_at DESC LIMIT 3');
    $nst->execute([':t' => $tId]);
    $alerts = $nst->fetchAll();

    $sinceDate = gmdate('Y-m-d 00:00:00', time() - ($rangeDays * 86400));
    $chSt = $pdo->prepare("SELECT SUBSTR(created_at, 1, 10) AS d, SUM(CASE WHEN direction='outbound' AND state IN ('SENT','DELIVERED') THEN 1 ELSE 0 END) AS out_cnt, SUM(CASE WHEN direction='inbound' THEN 1 ELSE 0 END) AS in_cnt FROM messages WHERE tenant_id = :t AND created_at >= :since GROUP BY SUBSTR(created_at, 1, 10) ORDER BY d DESC LIMIT :lim");
    $chSt->bindValue(':t', $tId);
    $chSt->bindValue(':since', $sinceDate);
    $chSt->bindValue(':lim', $rangeDays, PDO::PARAM_INT);
    $chSt->execute();
    $chartDays = array_reverse($chSt->fetchAll());

    $quotaInfo = CostAndQuota::checkQuotaThreshold($pdo, $tId, 500);
}

if ($loggedIn && ($_GET['ajax'] ?? '') === 'live') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'jalali' => $jalaliNow,
        'stats' => $stats,
        'quota' => $quotaInfo,
        'devices' => $devices,
        'outbound' => $outboundMessages,
        'inbound' => $inboundMessages,
        'unknown' => $unknownMessages,
        'chartDays' => $chartDays,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$sentConfirmed = ($stats['SENT'] ?? 0) + ($stats['DELIVERED'] ?? 0);
$deliveredOnly = ($stats['DELIVERED'] ?? 0);
$queuedNow = ($stats['QUEUED'] ?? 0) + ($stats['RETRY_PENDING'] ?? 0);
$failedOnly = ($stats['FAILED'] ?? 0);

$onlineDevices = count(array_filter($devices, static fn($d) => ($d['status'] ?? '') === 'online'));
$totalDevices = count($devices);
$primaryDev = $devices[0] ?? null;
?>
<!DOCTYPE html>
<html lang="<?= $lang ?>" dir="<?= $dir ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>SMSHarbor — <?= $lang === 'fa' ? 'صفحه اصلی' : 'Dashboard' ?></title>
  <link rel="icon" type="image/svg+xml" href="assets/icon.svg">
  <link rel="stylesheet" href="assets/dashboard.css">
</head>
<body data-theme="<?= $theme ?>">
  <div class="bg-ribbons" aria-hidden="true"><div class="ribbon-blue"></div><div class="ribbon-cyan"></div></div>

<?php if (!$loggedIn): ?>
  <div class="outer-wrap" style="align-items:center;min-height:100vh">
    <form method="post" class="card" style="max-width:420px;width:100%;padding:28px">
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px">
        <svg width="32" height="32" viewBox="0 0 32 32" fill="none"><rect width="32" height="32" rx="10" fill="#1677D2"/><path d="M8 12.5C8 10.5 9.6 9 11.6 9h8.8C22.4 9 24 10.5 24 12.5v5c0 2-1.6 3.5-3.6 3.5H14l-4 3v-3c-1.1-.4-2-1.5-2-3.5v-5z" stroke="#fff" stroke-width="1.8"/><path d="M11 15.5c1.5-1.5 3.5 1.5 5 0s3.5 1.5 5 0" stroke="#0FAEB8" stroke-width="1.8" stroke-linecap="round"/></svg>
        <strong style="font-size:1.35rem">SMSHarbor</strong>
      </div>
      <p style="margin:0 0 18px;font-size:0.86rem;color:var(--text-sec)"><?= $lang === 'fa' ? 'سیم‌کارت شما. پیام‌های شما. کنترل شما.' : 'Your SIM. Your Messages. Your Control.' ?></p>
      <?php if ($flashErr): ?><div class="pill bad" style="margin-bottom:12px"><?= htmlspecialchars($flashErr) ?></div><?php endif; ?>
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
      <input type="hidden" name="action" value="login">
      <div style="margin-bottom:10px"><label class="sr-only" for="loginEmail">Email</label><input id="loginEmail" type="email" name="email" placeholder="admin@example.com" required autocomplete="email"></div>
      <div style="margin-bottom:10px"><label class="sr-only" for="loginPass">Password</label><input id="loginPass" type="password" name="password" placeholder="Password" required autocomplete="current-password"></div>
      <div style="margin-bottom:16px"><label class="sr-only" for="loginTotp">2FA Code</label><input id="loginTotp" type="text" name="totp_code" dir="ltr" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="<?= $lang === 'fa' ? 'کد ۶ رقمی 2FA (در صورت فعال بودن)' : '6-digit 2FA Code (if enabled)' ?>" autocomplete="one-time-code"></div>
      <button type="submit" class="btn-primary"><?= $lang === 'fa' ? 'ورود امن مدیر' : 'Sign In' ?></button>
    </form>
  </div>
<?php else: ?>
  <div class="outer-wrap">
    <div class="app-frame">
      <aside class="sidebar" id="sidebar" aria-label="Main navigation">
        <div class="brand-row">
          <svg width="30" height="30" viewBox="0 0 32 32" fill="none"><rect width="30" height="30" rx="9" fill="#1677D2"/><path d="M7.5 12C7.5 10.2 9 8.8 10.8 8.8h8.4c1.8 0 3.3 1.4 3.3 3.2v4.5c0 1.8-1.5 3.2-3.3 3.2H13l-3.6 2.7v-2.7c-1.1-.4-1.9-1.4-1.9-3.2V12z" stroke="#fff" stroke-width="1.8"/><path d="M10.5 14.5c1.4-1.3 3.1 1.3 4.5 0s3.1 1.3 4.5 0" stroke="#0FAEB8" stroke-width="1.8" stroke-linecap="round"/></svg>
          <span>SMSHarbor</span>
        </div>
        <button type="button" class="ws-select"><span><?= $lang === 'fa' ? 'فضای کاری پیش‌فرض' : 'Default Workspace' ?></span><span>▾</span></button>

        <button type="button" class="nav-item active" onclick="showPane('overview', this)">
          <svg viewBox="0 0 24 24"><path d="M3 10.5L12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1v-9.5z"/></svg>
          <span><?= $lang === 'fa' ? 'صفحه اصلی' : 'Overview' ?></span>
        </button>

        <div class="nav-grp-btn"><?= $lang === 'fa' ? 'سرویس‌ها' : 'Messaging' ?></div>
        <button type="button" class="nav-item" onclick="showPane('batch', this)">
          <svg viewBox="0 0 24 24"><path d="M22 2L11 13M22 2l-7 20-4-9-9-4 20-7z"/></svg>
          <span><?= $lang === 'fa' ? 'ارسال گروهی (CSV)' : 'Batch Send' ?></span>
        </button>
        <button type="button" class="nav-item" onclick="showPane('inbox', this)">
          <svg viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
          <span><?= $lang === 'fa' ? 'گفتگوها و صندوق ورودی' : 'Conversations' ?></span>
        </button>

        <div class="nav-grp-btn"><?= $lang === 'fa' ? 'مدیریت' : 'Management' ?></div>
        <button type="button" class="nav-item" onclick="showPane('devices', this)">
          <svg viewBox="0 0 24 24"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>
          <span><?= $lang === 'fa' ? 'دستگاه‌ها و سیم‌کارت‌ها' : 'Devices & SIMs' ?></span>
        </button>
        <button type="button" class="nav-item" onclick="showPane('templates', this)">
          <svg viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h10"/></svg>
          <span><?= $lang === 'fa' ? 'الگوها و مخاطبین' : 'Templates & Contacts' ?></span>
        </button>
        <button type="button" class="nav-item" onclick="showPane('pairing', this)">
          <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3zM17 17h4v4h-4z"/></svg>
          <span><?= $lang === 'fa' ? 'کلیدهای API و QR' : 'API Keys & QR' ?></span>
        </button>

        <div class="nav-grp-btn"><?= $lang === 'fa' ? 'سیستم و امنیت' : 'System' ?></div>
        <button type="button" class="nav-item" onclick="showPane('security', this)">
          <svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
          <span><?= $lang === 'fa' ? 'وب‌هوک، لیست لغو و 2FA' : 'Webhooks & 2FA' ?></span>
        </button>
      </aside>

      <div class="workspace">
        <header class="topbar">
          <div style="display:flex;align-items:center;gap:10px">
            <button type="button" class="ctrl-btn hamburger-btn" aria-label="Menu" onclick="toggleSidebar()">☰</button>
            <div>
              <h1 class="topbar-title"><?= $lang === 'fa' ? 'صفحه اصلی' : 'Dashboard' ?></h1>
              <div style="font-size:0.78rem;color:var(--text-sec)"><span id="jalaliClock"><?= htmlspecialchars($jalaliNow) ?></span> · <?= htmlspecialchars($activeTz) ?></div>
            </div>
          </div>
          <div class="topbar-actions">
            <button type="button" id="liveToggle" class="ctrl-btn" style="color:var(--ok)">● LIVE</button>
            <button type="button" class="ctrl-btn" onclick="showPane('security')">🔔 <?php if (count($alerts) > 0): ?><span class="badge-dot"><?= count($alerts) ?></span><?php endif; ?></button>
            <a class="ctrl-btn" href="?lang=<?= $lang === 'fa' ? 'en' : 'fa' ?>&theme=<?= $theme ?>&range=<?= $rangeDays ?>"><?= $lang === 'fa' ? 'EN' : 'فارسی' ?></a>
            <a class="ctrl-btn" href="?lang=<?= $lang ?>&theme=<?= $theme === 'dark' ? 'light' : 'dark' ?>&range=<?= $rangeDays ?>"><?= $theme === 'dark' ? '☀' : '☾' ?></a>
            <span class="ctrl-btn user-email-pill"><?= htmlspecialchars((string) ($_SESSION['user_email'] ?? 'Admin')) ?></span>
            <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="logout"><button type="submit" class="ctrl-btn"><?= $lang === 'fa' ? 'خروج' : 'Sign Out' ?></button></form>
          </div>
        </header>

        <?php if ($flash): ?><div class="card" role="status" style="border-inline-start:4px solid var(--ok);padding:10px 14px"><?= htmlspecialchars($flash) ?></div><?php endif; ?>
        <?php if ($flashErr): ?><div class="card" role="alert" style="border-inline-start:4px solid var(--bad);padding:10px 14px"><?= htmlspecialchars($flashErr) ?></div><?php endif; ?>
        <?php if ($newSecretOnce): ?><div class="card" style="border-inline-start:4px solid var(--warn)"><strong>Secret (copy now):</strong> <code dir="ltr"><?= htmlspecialchars($newSecretOnce) ?></code></div><?php endif; ?>
        <?php if ($pairingUrlOnce): ?>
          <div class="card" style="border-inline-start:4px solid var(--primary);display:flex;gap:16px;align-items:center;flex-wrap:wrap">
            <div id="qrBox" style="background:#fff;padding:10px;border-radius:12px;line-height:0"></div>
            <div style="flex:1;min-width:220px">
              <div style="font-weight:700;margin-bottom:6px"><?= $lang === 'fa' ? 'اسکن QR با آیفون ۵اس یا اندروید:' : 'Scan QR with iPhone/Android:' ?></div>
              <div style="margin-bottom:8px"><code id="pairLinkCode" dir="ltr" style="word-break:break-all"><?= htmlspecialchars($pairingUrlOnce) ?></code></div>
              <button type="button" class="ctrl-btn" onclick="navigator.clipboard.writeText(document.getElementById('pairLinkCode').textContent)">Copy Link</button>
            </div>
          </div>
        <?php endif; ?>

        <div class="main-grid" id="mainGrid">
          <div class="center-col">
            <div id="pane-overview" class="section-pane active">
              <div class="kpi-row">
                <a class="card kpi-card" href="#recentTbl" onclick="switchMsgTab('out')">
                  <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="1.8"><path d="M22 2L11 13M22 2l-7 20-4-9-9-4 20-7z"/></svg>
                  <div class="kpi-num" id="kpi-SENT"><?= $sentConfirmed ?></div>
                  <div class="kpi-lbl"><?= $lang === 'fa' ? 'ارسال‌شده' : 'Sent' ?></div>
                </a>
                <a class="card kpi-card" href="#recentTbl" onclick="switchMsgTab('out')">
                  <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="var(--ok)" stroke-width="1.8"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M9 12l2 2 4-4"/></svg>
                  <div class="kpi-num" id="kpi-DELIVERED" style="color:var(--ok)"><?= $deliveredOnly ?></div>
                  <div class="kpi-lbl"><?= $lang === 'fa' ? 'تحویل‌شده' : 'Delivered' ?></div>
                </a>
                <a class="card kpi-card" href="#recentTbl" onclick="switchMsgTab('all')">
                  <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#3B82F6" stroke-width="1.8"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/></svg>
                  <div class="kpi-num" id="kpi-QUEUED" style="color:#3B82F6"><?= $queuedNow ?></div>
                  <div class="kpi-lbl"><?= $lang === 'fa' ? 'در صف (اکنون)' : 'Queued (Now)' ?></div>
                </a>
                <a class="card kpi-card" href="#recentTbl" onclick="switchMsgTab('unk')">
                  <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="var(--bad)" stroke-width="1.8"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M10 10l4 4m0-4l-4 4"/></svg>
                  <div class="kpi-num" id="kpi-FAILED" style="color:var(--bad)"><?= $failedOnly ?></div>
                  <div class="kpi-lbl"><?= $lang === 'fa' ? 'ناموفق' : 'Failed' ?></div>
                </a>
              </div>

              <div class="card">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:10px">
                  <strong><?= $lang === 'fa' ? 'روند پیامک‌ها' : 'SMS Trends' ?></strong>
                  <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;font-size:0.8rem">
                    <button type="button" class="ctrl-btn" style="min-height:32px;padding:2px 8px" onclick="toggleChartSeries('out')"><span style="color:var(--bar-out)">●</span> <?= $lang === 'fa' ? 'خروجی تاییدشده' : 'Outbound' ?></button>
                    <button type="button" class="ctrl-btn" style="min-height:32px;padding:2px 8px" onclick="toggleChartSeries('in')"><span style="color:var(--bar-in)">●</span> <?= $lang === 'fa' ? 'ورودی مجاز' : 'Inbound' ?></button>
                    <select aria-label="Chart range" style="width:auto;min-height:32px;padding:2px 8px" onchange="location.href='?lang=<?= $lang ?>&theme=<?= $theme ?>&range='+this.value">
                      <option value="1" <?= $rangeDays===1?'selected':'' ?>><?= $lang === 'fa' ? 'امروز' : 'Today' ?></option>
                      <option value="7" <?= $rangeDays===7?'selected':'' ?>><?= $lang === 'fa' ? '۷ روز' : '7 Days' ?></option>
                      <option value="14" <?= $rangeDays===14?'selected':'' ?>><?= $lang === 'fa' ? '۱۴ روز' : '14 Days' ?></option>
                      <option value="30" <?= $rangeDays===30?'selected':'' ?>><?= $lang === 'fa' ? '۳۰ روز' : '30 Days' ?></option>
                    </select>
                  </div>
                </div>
                <div id="chartBox"></div>
                <table class="sr-only"><caption>SMS Trend Data</caption><thead><tr><th>Date</th><th>Outbound</th><th>Inbound</th></tr></thead><tbody id="chartSrBody"></tbody></table>
              </div>

              <div class="card" id="recentTbl">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;gap:8px;flex-wrap:wrap">
                  <strong><?= $lang === 'fa' ? 'پیام‌های اخیر' : 'Recent Messages' ?></strong>
                  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                    <input id="msgSearch" type="search" placeholder="<?= $lang === 'fa' ? 'جستجوی شماره یا شناسه...' : 'Search peer/ID...' ?>" style="width:170px;min-height:32px;padding:4px 10px;font-size:0.82rem">
                    <select id="exportStateSel" aria-label="Export filter" style="width:auto;min-height:32px;padding:2px 8px;font-size:0.82rem" onchange="var a=document.getElementById('csvExportLink');if(a)a.href='?export=csv&state='+encodeURIComponent(this.value);">
                      <option value=""><?= $lang === 'fa' ? 'همه وضعیت‌ها' : 'All States' ?></option>
                      <option value="DELIVERED">DELIVERED</option>
                      <option value="SENT">SENT</option>
                      <option value="FAILED">FAILED</option>
                      <option value="UNKNOWN">UNKNOWN</option>
                    </select>
                    <a id="csvExportLink" href="?export=csv" class="ctrl-btn" style="min-height:32px;padding:2px 10px">⬇ <?= $lang === 'fa' ? 'خروجی اکسل (CSV)' : 'Export CSV' ?></a>
                    <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="cancel_all_queued"><button type="submit" class="ctrl-btn" style="min-height:32px;padding:2px 10px;color:var(--bad)"><?= $lang === 'fa' ? 'لغو همه پیام‌های در صف' : 'Cancel All Queued' ?></button></form>
                  </div>
                </div>
                <div class="tabs">
                  <button type="button" class="tab-btn active" data-tab="all" onclick="switchMsgTab('all', this)"><?= $lang === 'fa' ? 'همه' : 'All' ?></button>
                  <button type="button" class="tab-btn" data-tab="out" onclick="switchMsgTab('out', this)"><?= $lang === 'fa' ? 'ارسالی' : 'Outbound' ?></button>
                  <button type="button" class="tab-btn" data-tab="in" onclick="switchMsgTab('in', this)"><?= $lang === 'fa' ? 'دریافتی' : 'Inbound' ?></button>
                  <button type="button" class="tab-btn" data-tab="sch" onclick="switchMsgTab('sch', this)"><?= $lang === 'fa' ? 'زمان‌بندی‌شده' : 'Scheduled' ?> (<?= count($scheduledMessages) ?>)</button>
                  <button type="button" class="tab-btn" data-tab="unk" onclick="switchMsgTab('unk', this)"><?= $lang === 'fa' ? 'نیازمند بررسی' : 'Review (UNKNOWN)' ?> (<span id="unkCnt"><?= count($unknownMessages) ?></span>)</button>
                </div>
                <div id="tab-all">
                  <div class="table-wrap desktop-table"><table><thead><tr><th>ID</th><th><?= $lang==='fa'?'شماره':'Peer' ?></th><th><?= $lang==='fa'?'وضعیت':'State' ?></th><th><?= $lang==='fa'?'دستگاه / منبع':'Device / Source' ?></th><th><?= $lang==='fa'?'بخش':'Seg' ?></th><th><?= $lang==='fa'?'زمان':'Time' ?></th></tr></thead><tbody id="allTbody"></tbody></table></div>
                  <div class="mobile-msg-cards" id="allMobile"></div>
                </div>
                <div id="tab-out" style="display:none">
                  <div class="table-wrap desktop-table"><table><thead><tr><th>ID</th><th><?= $lang==='fa'?'گیرنده':'Recipient' ?></th><th><?= $lang==='fa'?'وضعیت':'State' ?></th><th><?= $lang==='fa'?'دستگاه / منبع':'Device / Source' ?></th><th><?= $lang==='fa'?'بخش':'Seg' ?></th><th><?= $lang==='fa'?'زمان':'Time' ?></th></tr></thead><tbody id="outTbody"></tbody></table></div>
                  <div class="mobile-msg-cards" id="outMobile"></div>
                </div>
                <div id="tab-in" style="display:none">
                  <div class="table-wrap desktop-table"><table><thead><tr><th>ID</th><th><?= $lang==='fa'?'فرستنده':'Sender' ?></th><th><?= $lang==='fa'?'وضعیت':'State' ?></th><th><?= $lang==='fa'?'دستگاه / منبع':'Device / Source' ?></th><th><?= $lang==='fa'?'بخش':'Seg' ?></th><th><?= $lang==='fa'?'زمان':'Time' ?></th></tr></thead><tbody id="inTbody"></tbody></table></div>
                  <div class="mobile-msg-cards" id="inMobile"></div>
                </div>
                <div id="tab-sch" style="display:none">
                  <?php if (empty($scheduledMessages)): ?>
                    <p style="color:var(--text-sec);font-size:0.86rem"><?= $lang === 'fa' ? 'پیام زمان‌بندی‌شده‌ای در صف نیست.' : 'No scheduled messages.' ?></p>
                  <?php else: ?>
                    <div class="table-wrap"><table><thead><tr><th>ID</th><th><?= $lang==='fa'?'گیرنده':'Recipient' ?></th><th><?= $lang==='fa'?'زمان اجرا (UTC)':'Scheduled (UTC)' ?></th><th><?= $lang==='fa'?'عملیات':'Actions' ?></th></tr></thead><tbody>
                      <?php foreach ($scheduledMessages as $sm): ?>
                        <tr>
                          <td><code><?= htmlspecialchars(substr($sm['id'], 0, 8)) ?></code></td>
                          <td><bdi dir="ltr"><?= htmlspecialchars((string) $sm['recipient_e164']) ?></bdi></td>
                          <td><bdi dir="ltr"><?= htmlspecialchars((string) $sm['scheduled_at']) ?></bdi></td>
                          <td style="display:flex;gap:6px">
                            <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="send_scheduled_now"><input type="hidden" name="message_id" value="<?= htmlspecialchars($sm['id']) ?>"><button type="submit" class="ctrl-btn" style="min-height:30px;padding:2px 8px"><?= $lang==='fa'?'ارسال فوری':'Send Now' ?></button></form>
                            <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="cancel_msg"><input type="hidden" name="message_id" value="<?= htmlspecialchars($sm['id']) ?>"><button type="submit" class="ctrl-btn" style="min-height:30px;padding:2px 8px;color:var(--bad)"><?= $lang==='fa'?'لغو':'Cancel' ?></button></form>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody></table></div>
                  <?php endif; ?>
                </div>
                <div id="tab-unk" style="display:none">
                  <div class="table-wrap desktop-table"><table><thead><tr><th>ID</th><th><?= $lang==='fa'?'گیرنده':'Recipient' ?></th><th><?= $lang==='fa'?'وضعیت':'State' ?></th><th><?= $lang==='fa'?'بخش':'Seg' ?></th><th><?= $lang==='fa'?'زمان':'Time' ?></th></tr></thead><tbody id="unkTbody"></tbody></table></div>
                  <div class="mobile-msg-cards" id="unkMobile"></div>
                </div>
              </div>
            </div>

            <div id="pane-batch" class="section-pane">
              <div class="card">
                <h3 style="margin-top:0"><?= $lang === 'fa' ? 'ارسال گروهی امن (CSV Batch)' : 'CSV Safe Transactional Batcher' ?></h3>
                <form method="post">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                  <input type="hidden" name="action" value="batch_csv">
                  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px">
                    <select name="device_id" aria-label="Batch Device" style="flex:1;min-width:160px">
                      <option value=""><?= $lang === 'fa' ? 'انتخاب خودکار دستگاه' : 'Auto Device' ?></option>
                      <?php foreach ($devices as $dv): ?>
                        <option value="<?= htmlspecialchars($dv['id']) ?>"><?= htmlspecialchars($dv['name']) ?></option>
                      <?php endforeach; ?>
                    </select>
                    <?php if (!empty($allSims)): ?>
                    <select name="sim_id" aria-label="Batch SIM" style="flex:1;min-width:160px">
                      <option value=""><?= $lang === 'fa' ? 'سیم‌کارت پیش‌فرض' : 'Default SIM' ?></option>
                      <?php foreach ($allSims as $sm): ?>
                        <option value="<?= htmlspecialchars($sm['id']) ?>">SIM <?= (int) $sm['slot_index'] + 1 ?> · <?= htmlspecialchars($sm['carrier_name'] ?: $sm['display_label']) ?></option>
                      <?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                  </div>
                  <div style="margin-bottom:10px"><input type="text" name="batch_template" placeholder="سلام {name}، کد تایید شما: {code}" required></div>
                  <div style="margin-bottom:10px"><textarea name="csv_lines" rows="5" placeholder="09123456789,Ali,4821" required></textarea></div>
                  <button type="submit" class="btn-primary"><?= $lang === 'fa' ? 'ثبت در صف' : 'Queue Batch' ?></button>
                </form>
              </div>
            </div>

            <div id="pane-inbox" class="section-pane">
              <div class="card">
                <h3 style="margin-top:0"><?= $lang === 'fa' ? 'گفتگوهای ورودی مجاز و پاسخ سریع' : 'Authorized Conversations & Quick Reply' ?></h3>
                <?php if (empty($conversations)): ?><p style="color:var(--text-sec)"><?= $lang === 'fa' ? 'گفتگویی ثبت نشده است.' : 'No conversations yet.' ?></p><?php endif; ?>
                <?php foreach ($conversations as $c): ?>
                  <button type="button" class="ctrl-btn" style="width:100%;justify-content:space-between;margin-bottom:6px" onclick="openConversation('<?= htmlspecialchars($c['peer_e164'], ENT_QUOTES) ?>')">
                    <bdi dir="ltr"><code><?= htmlspecialchars($c['peer_e164']) ?></code></bdi>
                    <span class="pill info"><?= htmlspecialchars($c['profile_scope']) ?></span>
                  </button>
                <?php endforeach; ?>
                <div id="convThreadBox" style="display:none;margin-top:14px;padding-top:14px;border-top:1px solid var(--divider)">
                  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
                    <strong id="convPeerTitle" dir="ltr"></strong>
                    <span class="pill info"><?= $lang === 'fa' ? 'تاریخچه گفتگو' : 'Thread' ?></span>
                  </div>
                  <div id="convMessagesList" style="max-height:240px;overflow-y:auto;display:flex;flex-direction:column;gap:8px;margin-bottom:12px"></div>
                  <form method="post" style="display:flex;flex-direction:column;gap:8px">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                    <input type="hidden" name="action" value="send_sms">
                    <input type="hidden" name="recipient" id="convReplyPeer" value="">
                    <?php if (!empty($allSims)): ?>
                      <select name="sim_id" aria-label="Reply SIM">
                        <option value=""><?= $lang === 'fa' ? 'سیم‌کارت پیش‌فرض' : 'Default SIM' ?></option>
                        <?php foreach ($allSims as $sm): ?>
                          <option value="<?= htmlspecialchars($sm['id']) ?>">SIM <?= (int) $sm['slot_index'] + 1 ?> · <?= htmlspecialchars($sm['carrier_name'] ?: $sm['display_label']) ?></option>
                        <?php endforeach; ?>
                      </select>
                    <?php endif; ?>
                    <div style="display:flex;gap:8px">
                      <input type="text" name="body" placeholder="<?= $lang === 'fa' ? 'پاسخ سریع را بنویسید...' : 'Write quick reply...' ?>" required>
                      <button type="submit" class="ctrl-btn" style="background:var(--primary);color:#fff;border-color:var(--primary)"><?= $lang === 'fa' ? 'ارسال' : 'Reply' ?></button>
                    </div>
                  </form>
                </div>
              </div>
            </div>

            <div id="pane-devices" class="section-pane">
              <div class="card">
                <h3 style="margin-top:0"><?= $lang === 'fa' ? 'وضعیت زنده دستگاه‌ها و سیم‌کارت‌ها' : 'Live Devices & SIM Telemetry' ?></h3>
                <div class="table-wrap"><table><thead><tr><th><?= $lang==='fa'?'نام':'Name' ?></th><th><?= $lang==='fa'?'پلتفرم':'Platform' ?></th><th><?= $lang==='fa'?'وضعیت':'Status' ?></th><th><?= $lang==='fa'?'باتری / شبکه / رم':'Telemetry' ?></th><th><?= $lang==='fa'?'سیم‌کارت و شارژ':'SIMs & Balance' ?></th><th></th></tr></thead><tbody id="devTbody"></tbody></table></div>
                <?php if (!empty($devices)): ?>
                  <div class="sim-cards-grid">
                    <?php foreach ($devices as $dv): ?>
                      <?php
                        $fbBal = $simBalMap['sim_balance:' . $dv['id'] . ':slot_0'] ?? null;
                        $dvSims = !empty($dv['sims']) ? $dv['sims'] : [[
                            'app_sim_key' => 'slot_0',
                            'slot_index' => 0,
                            'carrier_name' => 'SIM 1',
                            'display_label' => 'Primary SIM',
                            'is_esim' => 0,
                            'balance_amount' => $fbBal['amount'] ?? null,
                            'balance_currency' => $fbBal['currency'] ?? 'Toman',
                        ]];
                      ?>
                      <?php foreach ($dvSims as $sm): ?>
                        <div class="sim-card">
                          <div class="sim-card-head">
                            <strong><?= htmlspecialchars($dv['name']) ?> · <?= htmlspecialchars($sm['display_label'] ?: ('SIM ' . ((int) $sm['slot_index'] + 1))) ?></strong>
                            <span class="pill info"><?= htmlspecialchars($sm['carrier_name'] ?: 'SIM') ?></span>
                          </div>
                          <div style="font-size:0.84rem;color:var(--text-sec)">
                            <?= $lang === 'fa' ? 'شارژ فعلی:' : 'Balance:' ?>
                            <strong style="color:var(--text)">
                              <?= $sm['balance_amount'] !== null ? number_format((int) $sm['balance_amount']) . ' ' . ($lang === 'fa' ? 'تومان' : htmlspecialchars((string) $sm['balance_currency'])) : ($lang === 'fa' ? 'ثبت نشده' : 'Not set') ?>
                            </strong>
                          </div>
                          <form method="post" class="sim-bal-form">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                            <input type="hidden" name="action" value="update_per_sim_balance">
                            <input type="hidden" name="device_id" value="<?= htmlspecialchars($dv['id']) ?>">
                            <input type="hidden" name="app_sim_key" value="<?= htmlspecialchars((string) $sm['app_sim_key']) ?>">
                            <input type="number" name="balance_amount" min="0" step="100" value="<?= $sm['balance_amount'] !== null ? (int) $sm['balance_amount'] : '' ?>" placeholder="<?= $lang === 'fa' ? 'مبلغ (تومان)' : 'Amount' ?>" required>
                            <button type="submit" class="ctrl-btn"><?= $lang === 'fa' ? 'ذخیره' : 'Save' ?></button>
                          </form>
                        </div>
                      <?php endforeach; ?>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
                <?php if (!empty($simCostBreakdown)): ?>
                  <h4 style="margin:18px 0 8px"><?= $lang === 'fa' ? 'تفکیک مصرف و هزینه بر اساس سیم‌کارت' : 'Cost & Segment Breakdown by SIM' ?></h4>
                  <div class="table-wrap"><table><thead><tr><th><?= $lang==='fa'?'سیم‌کارت':'SIM ID' ?></th><th><?= $lang==='fa'?'تعداد پیام':'Messages' ?></th><th><?= $lang==='fa'?'مجموع بخش':'Segments' ?></th><th><?= $lang==='fa'?'هزینه تخمینی (تومان)':'Est. Cost (Toman)' ?></th></tr></thead><tbody>
                    <?php foreach ($simCostBreakdown as $sc): ?>
                      <tr><td><code><?= htmlspecialchars((string) $sc['sim_id']) ?></code></td><td><?= (int) $sc['msg_cnt'] ?></td><td><?= (int) $sc['seg_cnt'] ?></td><td><?= number_format(((int) $sc['seg_cnt']) * 1500) ?></td></tr>
                    <?php endforeach; ?>
                  </tbody></table></div>
                <?php endif; ?>
                <h4 style="margin:18px 0 8px"><?= $lang === 'fa' ? 'قوانین تقسیم کار هوشمند بین دستگاه‌ها' : 'Smart Workload & Routing Rules' ?></h4>
                <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                  <input type="hidden" name="action" value="add_routing_rule">
                  <select name="rule_match" style="flex:1;min-width:140px">
                    <option value="high"><?= $lang === 'fa' ? 'پیام فوری / OTP (high)' : 'High / OTP' ?></option>
                    <option value="normal"><?= $lang === 'fa' ? 'پیام عادی (normal)' : 'Normal' ?></option>
                    <option value="low"><?= $lang === 'fa' ? 'پیام کم‌اولویت (low)' : 'Low Priority' ?></option>
                    <option value="wordpress"><?= $lang === 'fa' ? 'سایت وردپرس (wordpress)' : 'WordPress' ?></option>
                    <option value="csv_batch"><?= $lang === 'fa' ? 'ارسال گروهی (csv_batch)' : 'CSV Batch' ?></option>
                  </select>
                  <select name="rule_device_id" style="flex:1;min-width:140px" required>
                    <?php foreach ($devices as $dv): ?>
                      <option value="<?= htmlspecialchars($dv['id']) ?>"><?= htmlspecialchars($dv['name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <?php if (!empty($allSims)): ?>
                  <select name="rule_sim_id" style="flex:1;min-width:130px">
                    <option value=""><?= $lang === 'fa' ? 'هر سیم‌کارت' : 'Any SIM' ?></option>
                    <?php foreach ($allSims as $sm): ?>
                      <option value="<?= htmlspecialchars($sm['id']) ?>">SIM <?= (int) $sm['slot_index'] + 1 ?> · <?= htmlspecialchars($sm['carrier_name'] ?: $sm['display_label']) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <?php endif; ?>
                  <button type="submit" class="ctrl-btn"><?= $lang === 'fa' ? 'افزودن قانون' : 'Add Rule' ?></button>
                </form>
                <?php if (!empty($routingRules)): ?>
                  <div class="table-wrap" style="margin-bottom:14px"><table><thead><tr><th><?= $lang==='fa'?'نوع پیام':'Match' ?></th><th><?= $lang==='fa'?'دستگاه':'Device ID' ?></th><th><?= $lang==='fa'?'سیم‌کارت':'SIM ID' ?></th><th></th></tr></thead><tbody>
                    <?php foreach ($routingRules as $rIdx => $rr): ?>
                      <tr><td><code><?= htmlspecialchars((string) ($rr['match'] ?? '')) ?></code></td><td><code><?= htmlspecialchars(substr((string) ($rr['device_id'] ?? ''), 0, 8)) ?></code></td><td><code><?= htmlspecialchars((string) ($rr['sim_id'] ?: 'auto')) ?></code></td><td><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="delete_routing_rule"><input type="hidden" name="rule_idx" value="<?= (int) $rIdx ?>"><button type="submit" class="ctrl-btn" style="min-height:30px;padding:2px 8px;color:var(--bad)"><?= $lang==='fa'?'حذف':'Delete' ?></button></form></td></tr>
                    <?php endforeach; ?>
                  </tbody></table></div>
                <?php endif; ?>
              </div>
            </div>

            <div id="pane-templates" class="section-pane">
              <div class="card">
                <h3 style="margin-top:0"><?= $lang === 'fa' ? 'مدیریت الگوهای پیامک' : 'SMS Templates' ?></h3>
                <form method="post" style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                  <input type="hidden" name="action" value="create_template">
                  <input type="text" name="template_name" placeholder="<?= $lang === 'fa' ? 'نام الگو (مثلاً کد تایید)' : 'Template Name' ?>" required>
                  <textarea name="template_body" rows="2" placeholder="<?= $lang === 'fa' ? 'متن الگو با {code} یا {name}' : 'Body with {code}' ?>" required></textarea>
                  <button type="submit" class="btn-primary"><?= $lang === 'fa' ? 'افزودن الگو' : 'Save Template' ?></button>
                </form>
                <div class="table-wrap"><table><thead><tr><th><?= $lang==='fa'?'نام':'Name' ?></th><th><?= $lang==='fa'?'متن':'Body' ?></th><th></th></tr></thead><tbody>
                  <?php foreach ($customTemplates as $tp): ?>
                    <tr>
                      <td><strong><?= htmlspecialchars($tp['name']) ?></strong></td>
                      <td><?= htmlspecialchars($tp['body']) ?></td>
                      <td><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="delete_template"><input type="hidden" name="template_id" value="<?= htmlspecialchars($tp['id']) ?>"><button type="submit" class="ctrl-btn" style="min-height:30px;padding:2px 8px;color:var(--bad)"><?= $lang==='fa'?'حذف':'Delete' ?></button></form></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody></table></div>
              </div>

              <div class="card">
                <h3 style="margin-top:0"><?= $lang === 'fa' ? 'دفترچه مخاطبین' : 'Contacts Directory' ?></h3>
                <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                  <input type="hidden" name="action" value="save_contact">
                  <input type="text" name="contact_name" placeholder="<?= $lang === 'fa' ? 'نام مخاطب' : 'Name' ?>" style="flex:1;min-width:140px">
                  <input type="text" name="contact_phone" dir="ltr" placeholder="+98912..." required style="flex:1;min-width:160px">
                  <button type="submit" class="ctrl-btn"><?= $lang === 'fa' ? 'ذخیره مخاطب' : 'Save Contact' ?></button>
                </form>
                <div class="table-wrap"><table><thead><tr><th><?= $lang==='fa'?'نام':'Name' ?></th><th><?= $lang==='fa'?'شماره':'Phone' ?></th><th></th></tr></thead><tbody>
                  <?php foreach ($contactsList as $ct): ?>
                    <tr>
                      <td><?= htmlspecialchars((string) ($ct['display_name'] ?: '—')) ?></td>
                      <td><bdi dir="ltr"><code><?= htmlspecialchars($ct['phone_e164']) ?></code></bdi></td>
                      <td style="display:flex;gap:6px">
                        <button type="button" class="ctrl-btn" style="min-height:30px;padding:2px 8px" onclick="showPane('overview');var el=document.getElementById('quickRcpt');if(el){el.value='<?= htmlspecialchars($ct['phone_e164'], ENT_QUOTES) ?>';el.focus();}"><?= $lang==='fa'?'ارسال':'Send' ?></button>
                        <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="delete_contact"><input type="hidden" name="contact_id" value="<?= htmlspecialchars($ct['id']) ?>"><button type="submit" class="ctrl-btn" style="min-height:30px;padding:2px 8px;color:var(--bad)"><?= $lang==='fa'?'حذف':'Delete' ?></button></form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody></table></div>
              </div>
            </div>

            <div id="pane-pairing" class="section-pane">
              <div class="card">
                <h3 style="margin-top:0"><?= $lang === 'fa' ? 'ساخت QR جفت‌سازی و کلید API' : 'QR Pairing & API Keys' ?></h3>
                <form method="post" style="margin-bottom:12px"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="create_pair_token"><button type="submit" class="btn-primary"><?= $lang === 'fa' ? 'تولید QR جفت‌سازی ۱۰ دقیقه‌ای' : 'Generate 10m Pairing QR' ?></button></form>
                <form method="post" style="display:flex;gap:8px;margin-bottom:16px"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="create_api_key"><input type="text" name="client_name" placeholder="WooCommerce / App" required><button type="submit" class="ctrl-btn">Create Key</button></form>
                <div class="table-wrap"><table><thead><tr><th><?= $lang==='fa'?'کلاینت':'Client' ?></th><th><?= $lang==='fa'?'پیشوند کلید':'Prefix' ?></th><th><?= $lang==='fa'?'وضعیت':'Status' ?></th><th></th></tr></thead><tbody>
                  <?php foreach ($apiKeysList as $ak): ?>
                    <tr><td><?= htmlspecialchars($ak['name']) ?></td><td><code dir="ltr"><?= htmlspecialchars($ak['key_prefix']) ?>***</code></td><td><span class="pill <?= $ak['revoked_at'] ? 'bad' : 'ok' ?>"><?= $ak['revoked_at'] ? 'REVOKED' : 'ACTIVE' ?></span></td><td><?php if (!$ak['revoked_at']): ?><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="revoke_api_key"><input type="hidden" name="key_id" value="<?= htmlspecialchars($ak['id']) ?>"><button type="submit" class="ctrl-btn" style="min-height:30px;padding:2px 8px;color:var(--bad)">Revoke</button></form><?php endif; ?></td></tr>
                  <?php endforeach; ?>
                </tbody></table></div>
              </div>
            </div>

            <div id="pane-security" class="section-pane">
              <div class="card">
                <h3 style="margin-top:0"><?= $lang === 'fa' ? 'وب‌هوک‌ها، منطقه زمانی، لیست لغو و امنیت' : 'Webhooks, Timezone, STOP & Security' ?></h3>
                <form method="post" style="display:flex;gap:8px;align-items:center;margin-bottom:16px;flex-wrap:wrap">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                  <input type="hidden" name="action" value="set_timezone">
                  <label for="tzSel" style="font-size:0.86rem;font-weight:600"><?= $lang === 'fa' ? 'منطقه زمانی محلی:' : 'Local Timezone:' ?></label>
                  <select id="tzSel" name="timezone" style="width:auto;min-width:180px">
                    <?php foreach ($supportedTzs as $tzOpt): ?>
                      <option value="<?= htmlspecialchars($tzOpt) ?>" <?= $tzOpt === $activeTz ? 'selected' : '' ?>><?= htmlspecialchars($tzOpt) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <button type="submit" class="ctrl-btn"><?= $lang === 'fa' ? 'ذخیره ساعت محلی' : 'Save Timezone' ?></button>
                </form>

                <form method="post" style="display:flex;gap:8px;margin-bottom:12px"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="add_webhook"><input type="url" name="webhook_url" placeholder="https://your-site.example/hook" required><button type="submit" class="ctrl-btn">Add Hook</button></form>
                <div class="table-wrap" style="margin-bottom:16px"><table><thead><tr><th>Webhook URL</th><th>Status</th><th>Failures</th><th><?= $lang==='fa'?'عملیات':'Actions' ?></th></tr></thead><tbody>
                  <?php foreach ($webhooksList as $wh): ?>
                    <tr>
                      <td><code dir="ltr"><?= htmlspecialchars($wh['url']) ?></code></td>
                      <td><span class="pill <?= $wh['is_active'] ? 'ok' : 'bad' ?>"><?= $wh['is_active'] ? 'ACTIVE' : 'DISABLED' ?></span></td>
                      <td><?= (int) $wh['failure_count'] ?></td>
                      <td style="display:flex;gap:6px">
                        <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="test_webhook"><input type="hidden" name="webhook_id" value="<?= htmlspecialchars($wh['id']) ?>"><button type="submit" class="ctrl-btn" style="min-height:30px;padding:2px 8px">Test</button></form>
                        <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="toggle_webhook"><input type="hidden" name="webhook_id" value="<?= htmlspecialchars($wh['id']) ?>"><button type="submit" class="ctrl-btn" style="min-height:30px;padding:2px 8px"><?= $wh['is_active'] ? 'Disable' : 'Enable' ?></button></form>
                        <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="delete_webhook"><input type="hidden" name="webhook_id" value="<?= htmlspecialchars($wh['id']) ?>"><button type="submit" class="ctrl-btn" style="min-height:30px;padding:2px 8px;color:var(--bad)">Delete</button></form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody></table></div>

                <form method="post" style="display:flex;gap:8px;margin-bottom:12px"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="add_suppression"><input type="text" name="suppress_phone" placeholder="+98912..." required><button type="submit" class="ctrl-btn">Block STOP</button></form>
                <div class="table-wrap" style="margin-bottom:16px"><table><thead><tr><th>Blocked Number</th><th>Reason</th><th>Added</th></tr></thead><tbody>
                  <?php foreach ($suppressionList as $sp): ?>
                    <tr><td><bdi dir="ltr"><code><?= htmlspecialchars($sp['recipient_e164']) ?></code></bdi></td><td><?= htmlspecialchars($sp['reason']) ?></td><td><?= htmlspecialchars($sp['created_at']) ?></td></tr>
                  <?php endforeach; ?>
                </tbody></table></div>

                <form method="post" style="margin-bottom:14px"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="enable_2fa"><button type="submit" class="ctrl-btn"><?= $lang === 'fa' ? 'فعال‌سازی / چرخش 2FA TOTP' : 'Enable / Rotate 2FA TOTP' ?></button></form>
                <?php if ($totpUriOnce): ?>
                  <div style="display:flex;gap:14px;align-items:center;margin-bottom:16px;padding:12px;background:var(--surface-sub);border-radius:12px">
                    <div id="totpQrBox" style="background:#fff;padding:8px;border-radius:8px;line-height:0"></div>
                    <div style="font-size:0.82rem"><strong><?= $lang === 'fa' ? 'اسکن در Google Authenticator:' : 'Scan in Authenticator:' ?></strong><br><code dir="ltr" style="word-break:break-all"><?= htmlspecialchars($totpUriOnce) ?></code></div>
                  </div>
                <?php endif; ?>

                <h4 style="margin:12px 0 8px"><?= $lang === 'fa' ? 'تغییر رمز عبور مدیر و پاکسازی لاگ‌ها' : 'Admin Password & Log Retention' ?></h4>
                <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                  <input type="hidden" name="action" value="change_password">
                  <input type="password" name="current_password" placeholder="<?= $lang === 'fa' ? 'رمز فعلی' : 'Current Password' ?>" required style="flex:1;min-width:150px">
                  <input type="password" name="new_password" placeholder="<?= $lang === 'fa' ? 'رمز جدید (حداقل ۸ کاراکتر)' : 'New Password (8+ chars)' ?>" required minlength="8" style="flex:1;min-width:180px">
                  <button type="submit" class="ctrl-btn"><?= $lang === 'fa' ? 'بروزرسانی رمز' : 'Update Password' ?></button>
                </form>
                <form method="post"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="run_retention"><button type="submit" class="ctrl-btn"><?= $lang === 'fa' ? 'پاکسازی فوری لاگ‌ها و توکن‌های منقضی (Retention)' : 'Run Retention Cleanup Now' ?></button></form>
              </div>
            </div>
          </div>

          <aside class="tools-rail" id="toolsRail" aria-label="Quick tools and health">
            <div class="card health-card">
              <?php if ($totalDevices === 0): ?>
                <div style="font-weight:700;margin-bottom:8px"><?= $lang === 'fa' ? 'هیچ دستگاهی ثبت نیست' : 'No Devices Paired' ?></div>
                <button type="button" class="btn-primary" onclick="showPane('pairing')"><?= $lang === 'fa' ? 'افزودن دستگاه' : 'Add Device' ?></button>
              <?php else: ?>
                <?php $pctOnline = (int) round(($onlineDevices / max(1, $totalDevices)) * 100); $dashOff = max(0, 220 - (int) round(220 * ($pctOnline / 100))); ?>
                <svg width="180" height="100" viewBox="0 0 180 100" aria-hidden="true">
                  <path d="M 20 88 A 70 70 0 0 1 160 88" fill="none" stroke="rgba(18,38,58,0.1)" stroke-width="12" stroke-linecap="round"/>
                  <path d="M 20 88 A 70 70 0 0 1 160 88" fill="none" stroke="var(--cyan)" stroke-width="12" stroke-linecap="round" stroke-dasharray="220" stroke-dashoffset="<?= $dashOff ?>"/>
                </svg>
                <div style="margin-top:-30px;font-size:1.55rem;font-weight:900"><bdi dir="ltr"><?= $onlineDevices ?> / <?= $totalDevices ?></bdi></div>
                <div style="font-size:0.82rem;color:var(--text-sec);margin-bottom:10px"><?= $lang === 'fa' ? 'دستگاه آنلاین' : 'Online Gateways' ?></div>
                <?php if ($primaryDev): ?>
                  <div style="font-size:0.8rem;margin-bottom:10px;color:var(--text)">
                    <strong><?= htmlspecialchars($primaryDev['name']) ?></strong>
                    <?php if ($primaryDev['battery_pct'] !== null): ?> · <?= (int) $primaryDev['battery_pct'] ?>%<?php endif; ?>
                  </div>
                <?php endif; ?>
                <button type="button" class="btn-primary" onclick="showPane('devices')"><?= $lang === 'fa' ? 'بررسی دستگاه‌ها' : 'Inspect Devices' ?></button>
                <div style="margin-top:10px;font-size:0.78rem;color:var(--text-sec)"><?= $lang === 'fa' ? 'سهمیه امروز:' : 'Today Quota:' ?> <?= (int) $quotaInfo['used_today'] ?> / <?= (int) $quotaInfo['daily_limit'] ?></div>
              <?php endif; ?>
            </div>

            <div class="card">
              <strong style="display:block;margin-bottom:10px"><?= $lang === 'fa' ? 'ارسال سریع' : 'Quick Send' ?></strong>
              <form method="post" id="quickSendForm">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="send_sms">
                <input type="hidden" name="idempotency_key" id="quickIdem" value="">
                <div style="margin-bottom:8px">
                  <select name="device_id" aria-label="Device">
                    <option value=""><?= $lang === 'fa' ? 'انتخاب خودکار دستگاه مجاز' : 'Auto (Authorized Device)' ?></option>
                    <?php foreach ($devices as $dv): ?>
                      <option value="<?= htmlspecialchars($dv['id']) ?>"><?= htmlspecialchars($dv['name']) ?> (<?= htmlspecialchars($dv['status']) ?>)</option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <?php if (!empty($allSims)): ?>
                <div style="margin-bottom:8px">
                  <select name="sim_id" aria-label="SIM">
                    <option value=""><?= $lang === 'fa' ? 'سیم‌کارت پیش‌فرض' : 'Default SIM' ?></option>
                    <?php foreach ($allSims as $sm): ?>
                      <option value="<?= htmlspecialchars($sm['id']) ?>">SIM <?= (int) $sm['slot_index'] + 1 ?> · <?= htmlspecialchars($sm['carrier_name'] ?: $sm['display_label']) ?><?= $sm['balance_amount'] !== null ? ' (' . number_format((int) $sm['balance_amount']) . ' T)' : '' ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <?php endif; ?>
                <?php if (!empty($templatesList)): ?>
                <div style="margin-bottom:8px">
                  <select id="quickTemplateSel" aria-label="Template">
                    <option value=""><?= $lang === 'fa' ? 'انتخاب الگوی آماده (اختیاری)' : 'Choose Template (Optional)' ?></option>
                    <?php foreach ($templatesList as $tp): ?>
                      <option value="<?= htmlspecialchars((string) $tp['body'], ENT_QUOTES) ?>"><?= htmlspecialchars((string) $tp['name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <?php endif; ?>
                <div style="margin-bottom:8px"><input id="quickRcpt" dir="ltr" type="text" name="recipient" placeholder="+989123456789" required></div>
                <div style="margin-bottom:6px"><textarea id="smsBody" name="body" rows="3" placeholder="<?= $lang === 'fa' ? 'متن پیامک...' : 'Message text...' ?>" required></textarea></div>
                <div style="margin-bottom:8px">
                  <input type="datetime-local" name="scheduled_at" aria-label="Scheduled time" title="<?= $lang === 'fa' ? 'زمان ارسال (اختیاری)' : 'Schedule time (optional)' ?>">
                </div>
                <label style="display:flex;align-items:center;gap:6px;font-size:0.78rem;color:var(--text-sec);margin-bottom:8px;cursor:pointer">
                  <input type="checkbox" name="respect_quiet_hours" value="1" style="width:auto;min-height:auto">
                  <span><?= $lang === 'fa' ? 'رعایت ساعات سکوت شبانه (۲۲ تا ۸)' : 'Respect Quiet Hours (22:00-08:00)' ?></span>
                </label>
                <div id="segInfo" style="font-size:0.75rem;color:var(--text-sec);margin-bottom:8px"><?= $lang === 'fa' ? 'GSM-7 · 0 کاراکتر · 1 بخش' : 'GSM-7 · 0 chars · 1 segment' ?></div>
                <button type="submit" class="btn-primary"><?= $lang === 'fa' ? 'ارسال پیامک' : 'Send SMS' ?></button>
              </form>
            </div>

            <div class="card">
              <strong style="display:block;margin-bottom:8px"><?= $lang === 'fa' ? 'هشدارها' : 'Alerts' ?></strong>
              <?php if (empty($alerts)): ?>
                <div style="font-size:0.82rem;color:var(--text-sec)"><?= $lang === 'fa' ? 'هشدار فعالی وجود ندارد.' : 'No active alerts.' ?></div>
              <?php else: ?>
                <?php foreach ($alerts as $a): ?>
                  <div style="padding:6px 0;border-bottom:1px solid var(--divider);font-size:0.8rem">
                    <strong><?= htmlspecialchars($a['title']) ?></strong>
                    <div style="color:var(--text-sec)"><?= htmlspecialchars($a['body_redacted']) ?></div>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </aside>
        </div>
      </div>
    </div>
  </div>

  <nav class="mobile-nav" aria-label="Mobile quick navigation">
    <button type="button" onclick="showPane('overview')"><span>🏠</span><span><?= $lang==='fa'?'خانه':'Home' ?></span></button>
    <button type="button" onclick="showPane('inbox')"><span>💬</span><span><?= $lang==='fa'?'پیام‌ها':'Inbox' ?></span></button>
    <button type="button" class="send-fab" onclick="showPane('overview');document.getElementById('quickRcpt')?.focus()"><span>✉️</span><span><?= $lang==='fa'?'ارسال':'Send' ?></span></button>
    <button type="button" onclick="showPane('devices')"><span>📱</span><span><?= $lang==='fa'?'دستگاه‌ها':'Devices' ?></span></button>
    <button type="button" onclick="toggleSidebar()"><span>☰</span><span><?= $lang==='fa'?'بیشتر':'More' ?></span></button>
  </nav>

  <div class="drawer-backdrop" id="drawerBackdrop" onclick="closeMsgDrawer()"></div>
  <div class="drawer-panel" id="drawerPanel" role="dialog" aria-modal="true" aria-label="Message details">
    <div style="display:flex;justify-content:space-between;align-items:center">
      <strong><?= $lang === 'fa' ? 'جزئیات و خط زمانی پیام' : 'Message Details & Timeline' ?></strong>
      <button type="button" class="ctrl-btn" onclick="closeMsgDrawer()">✕</button>
    </div>
    <div id="drawerBody"></div>
  </div>

  <script>
    window.SMSHARBOR_BOOT = <?= json_encode([
        'lang' => $lang,
        'tz' => $activeTz,
        'pairingUrl' => $pairingUrlOnce,
        'totpUri' => $totpUriOnce,
        'csrf' => $_SESSION['csrf'],
        'outbound' => $outboundMessages,
        'inbound' => $inboundMessages,
        'unknown' => $unknownMessages,
        'devices' => $devices,
        'chartDays' => $chartDays,
    ], JSON_UNESCAPED_UNICODE) ?>;
  </script>
  <script src="assets/qrcode.js"></script>
  <script src="assets/dashboard.js"></script>
<?php endif; ?>
</body>
</html>
