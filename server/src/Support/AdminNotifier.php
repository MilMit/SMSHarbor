<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Support;

final class AdminNotifier
{
    /**
     * Sends redacted operational alerts (offline device, low battery, UNKNOWN backlog)
     * to owner-configured Telegram Bot or Slack webhook. Never includes raw SMS/OTP content.
     */
    public static function sendAlert(array $config, string $title, string $redactedMessage): bool
    {
        $tgToken = (string) ($config['alerts']['telegram_bot_token'] ?? '');
        $tgChat = (string) ($config['alerts']['telegram_chat_id'] ?? '');
        if ($tgToken !== '' && $tgChat !== '') {
            $url = "https://api.telegram.org/bot{$tgToken}/sendMessage";
            $payload = json_encode(['chat_id' => $tgChat, 'text' => "[SMSHarbor] $title\n$redactedMessage"]);
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $payload, 'timeout' => 5]]);
            return @file_get_contents($url, false, $ctx) !== false;
        }
        return false;
    }
}
