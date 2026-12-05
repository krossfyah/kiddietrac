<?php

declare(strict_types=1);

namespace App\Support;

/**
 * An ADP problem already in plain words (safe to show on screen), with a kind the caller can act on
 * (config, credentials, certificate, permission, network, timeout, rate, server, refused). App\Support\HrAdpApi.
 */
class AdpFriendly extends \RuntimeException
{
    public function __construct(string $message, public string $kind = 'refused', public int $detail = 0)
    {
        parent::__construct($message);
    }
}
