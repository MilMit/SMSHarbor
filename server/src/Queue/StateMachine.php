<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Queue;

final class StateMachine
{
    public const TRANSITIONS = [
        'QUEUED' => [
            'LEASED' => ['server'],
            'EXPIRED' => ['server'],
            'CANCELLED' => ['client', 'operator'],
        ],
        'SCHEDULED' => [
            'QUEUED' => ['server', 'operator'],
            'EXPIRED' => ['server'],
            'CANCELLED' => ['client', 'operator'],
        ],
        'LEASED' => [
            'ACCEPTED_BY_DEVICE' => ['device'],
            'QUEUED' => ['server'],
            'UNKNOWN' => ['server'],
            'EXPIRED' => ['server'],
            'CANCELLED' => ['client', 'operator'],
        ],
        'ACCEPTED_BY_DEVICE' => [
            'SENDING' => ['device'],
            'FAILED' => ['device'],
            'UNKNOWN' => ['server', 'device'],
            'CANCELLED' => ['operator'],
        ],
        'SENDING' => [
            'SENT' => ['device'],
            'DELIVERED' => ['device'],
            'PARTIALLY_SENT' => ['device'],
            'FAILED' => ['device'],
            'UNKNOWN' => ['server', 'device'],
        ],
        'SENT' => [
            'DELIVERED' => ['device'],
            'PARTIALLY_SENT' => ['device'],
            'FAILED' => ['device'],
        ],
        'PARTIALLY_SENT' => [
            'DELIVERED' => ['operator', 'device'],
            'FAILED' => ['operator'],
        ],
        'FAILED' => [
            'RETRY_PENDING' => ['server', 'operator'],
            'QUEUED' => ['operator'],
        ],
        'RETRY_PENDING' => [
            'QUEUED' => ['server'],
            'EXPIRED' => ['server'],
            'CANCELLED' => ['client', 'operator'],
        ],
        'UNKNOWN' => [
            'SENT' => ['device', 'operator'],
            'DELIVERED' => ['device', 'operator'],
            'PARTIALLY_SENT' => ['device', 'operator'],
            'FAILED' => ['device', 'operator'],
            'CANCELLED' => ['operator'],
        ],
        'DELIVERED' => [],
        'EXPIRED' => [],
        'CANCELLED' => [],
    ];

    public static function canTransition(string $from, string $to, string $actor): bool
    {
        $allowed = self::TRANSITIONS[$from][$to] ?? null;
        if ($allowed === null) {
            return false;
        }
        return in_array($actor, $allowed, true);
    }

    public static function assertTransition(string $from, string $to, string $actor): void
    {
        if (!self::canTransition($from, $to, $actor)) {
            throw new \DomainException("Forbidden state transition $from -> $to by $actor");
        }
    }
}
