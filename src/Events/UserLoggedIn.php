<?php
// =====================================================
// src/Events/UserLoggedIn.php
// =====================================================
namespace Ruya\Events;

final class UserLoggedIn
{
    public const NAME = 'user.login';

    public function __construct(
        public readonly int    $userId,
        public readonly string $ip,
        public readonly string $userAgent,
        public readonly bool   $via2fa = false,
    ) {}

    public function toArray(): array
    {
        return [
            'user_id'    => $this->userId,
            'ip'         => $this->ip,
            'user_agent' => $this->userAgent,
            'via_2fa'    => $this->via2fa,
        ];
    }
}
