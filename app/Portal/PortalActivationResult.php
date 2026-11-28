<?php

namespace App\Portal;

class PortalActivationResult
{
    public function __construct(
        public readonly string $channel,
        public readonly string $username,
        public readonly ?string $temporaryPassword = null,
        public readonly ?string $maskedEmail = null,
    ) {}
}
