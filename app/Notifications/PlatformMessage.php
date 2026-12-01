<?php

namespace App\Notifications;

/** What a notification shows in the bell: always for one business, with an optional link and the words on it. */
final class PlatformMessage
{
    /** @param  array<string, mixed>  $data */
    public function __construct(
        public readonly int $organizationId,
        public readonly string $type,
        public readonly string $title,
        public readonly string $body,
        public readonly string $severity = 'info',
        public readonly ?string $actionUrl = null,
        public readonly ?string $actionLabel = null,
        public readonly array $data = [],
    ) {}
}
