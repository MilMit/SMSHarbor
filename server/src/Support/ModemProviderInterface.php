<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Support;

/**
 * Experimental interface contract for future owner-operated USB/GSM/LTE cellular modems
 * (e.g., Gammu, ModemManager mmcli, or AT-command serial adapters).
 * Not implemented for production hardware in 0.9.0-pre.
 */
interface ModemProviderInterface
{
    public function providerName(): string;

    public function isHardwarePresent(): bool;

    /**
     * @return array{submitted: bool, error: ?string}
     */
    public function submitSms(string $recipientE164, string $body): array;
}
