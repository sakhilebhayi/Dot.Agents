<?php

namespace App\Services\Notifications;

use App\Models\PlatformNotification;
use App\Notifications\PlatformMessage;

/**
 * Writes one bell item for one person in one business. A repeat of the same item inside five minutes, or a second
 * delivery of the same notification id, stores nothing, so a retried job or tool call cannot double a message.
 */
class PlatformInbox
{
    public function deliver(int $userId, PlatformMessage $message, ?string $uuid = null): ?PlatformNotification
    {
        $query = PlatformNotification::withoutGlobalScope('organization');

        if ($uuid !== null && (clone $query)->where('uuid', $uuid)->exists()) {
            return null;
        }

        $repeat = (clone $query)->where('user_id', $userId)
            ->where('organization_id', $message->organizationId)
            ->where('type', $message->type)
            ->where('title', $message->title)
            ->where('body', $message->body)
            ->where('created_at', '>=', now()->subMinutes(5))
            ->exists();

        if ($repeat) {
            return null;
        }

        $url = self::safeUrl($message->actionUrl);

        return PlatformNotification::create([
            'uuid' => $uuid,
            'user_id' => $userId,
            'organization_id' => $message->organizationId,
            'type' => $message->type,
            'title' => mb_substr($message->title, 0, 255),
            'body' => $message->body,
            'priority' => match ($message->severity) {
                'critical' => 'urgent',
                'error', 'high' => 'high',
                'info', 'success' => 'low',
                default => 'normal',
            },
            'data' => $url === null || $message->actionLabel === null ? $message->data : [...$message->data, 'action_label' => $message->actionLabel],
            'action_url' => $url,
        ]);
    }

    /**
     * Only a link inside this application survives: a path, or a full URL on this app's own origin (kept as its path).
     * Anything else (javascript:, data:, another host, a protocol-relative //host) is dropped.
     */
    public static function safeUrl(?string $url): ?string
    {
        $url = trim((string) $url);

        if ($url === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $url)) {
            return null;
        }

        if (str_starts_with($url, '/')) {
            return str_starts_with($url, '//') ? null : $url;
        }

        $parts = parse_url($url);
        $own = parse_url((string) config('app.url'));

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        if (strtolower($parts['host']) !== strtolower($own['host'] ?? '') || ($parts['port'] ?? null) !== ($own['port'] ?? null)) {
            return null;
        }

        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];

        return $path.(isset($parts['query']) ? '?'.$parts['query'] : '').(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }
}
