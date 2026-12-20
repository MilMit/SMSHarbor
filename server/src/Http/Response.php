<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Http;

use SMSHarbor\Server\Support\Uuid;

final class Response
{
    public static function json(int $status, array $data, array $headers = []): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        foreach ($headers as $k => $v) {
            header("$k: $v");
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function error(int $status, string $code, string $message, array $fields = []): void
    {
        $err = [
            'code' => $code,
            'message' => $message,
            'request_id' => Uuid::v4(),
        ];
        if (!empty($fields)) {
            $err['fields'] = $fields;
        }
        self::json($status, ['error' => $err]);
    }
}
