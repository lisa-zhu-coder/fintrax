<?php

namespace App\Services\Workforce;

final class PunchTransitionResult
{
    /**
     * @param  list<string>  $allowedIntents
     */
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $eventType = null,
        public readonly ?string $nextStatus = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
        public readonly bool $requiresChoice = false,
        public readonly array $allowedIntents = [],
        public readonly bool $opensNewWorkday = false,
        public readonly bool $closesWorkday = false,
    ) {
    }

    public static function accept(
        string $eventType,
        string $nextStatus,
        bool $opensNewWorkday = false,
        bool $closesWorkday = false,
    ): self {
        return new self(
            ok: true,
            eventType: $eventType,
            nextStatus: $nextStatus,
            opensNewWorkday: $opensNewWorkday,
            closesWorkday: $closesWorkday,
        );
    }

    public static function reject(string $code, string $message): self
    {
        return new self(ok: false, errorCode: $code, errorMessage: $message);
    }

    public static function choice(array $allowedIntents, string $message): self
    {
        return new self(
            ok: false,
            errorCode: 'choice_required',
            errorMessage: $message,
            requiresChoice: true,
            allowedIntents: $allowedIntents,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'event_type' => $this->eventType,
            'next_status' => $this->nextStatus,
            'error_code' => $this->errorCode,
            'error_message' => $this->errorMessage,
            'requires_choice' => $this->requiresChoice,
            'allowed_intents' => $this->allowedIntents,
            'opens_new_workday' => $this->opensNewWorkday,
            'closes_workday' => $this->closesWorkday,
        ];
    }
}
