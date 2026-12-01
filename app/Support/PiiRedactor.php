<?php

namespace App\Support;

/**
 * Takes common personal details out of text before it goes to a model provider: email addresses, South African ID
 * numbers, card-like numbers and phone numbers (South African and international formats). A business switches this on
 * in its settings (settings.redact_pii); it is off by default because it changes what agents can see and do.
 *
 * Pattern matching, not understanding: it lowers what leaves the platform, it does not promise nothing personal does.
 * Names, addresses and anything written out in words pass through.
 */
final class PiiRedactor
{
    /** Message keys that carry structure, not content: a provider needs them as they are. */
    private const STRUCTURE = ['role', 'id', 'name'];

    /** @var array<string, string> In order: a 13-digit run is an ID number before it is a card number. */
    private const PATTERNS = [
        '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i' => '[email removed]',
        '/(?<![\d])\d{13}(?![\d])/' => '[ID number removed]',
        '/(?<![\d])(?:\d[ \-]?){12,18}\d(?![\d])/' => '[card number removed]',
        '/(?<![\w+])(?:\+\d{1,3}[\s.\-]?\(?\d{1,3}\)?|\(?0\d{1,2}\)?)[\s.\-]?\d{3,4}[\s.\-]?\d{3,4}(?!\w)/' => '[phone number removed]',
    ];

    public static function text(string $text): string
    {
        return (string) preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);
    }

    /**
     * Every string in a conversation (texts, tool arguments, tool results), leaving roles, call ids and tool names.
     *
     * @param  array<array-key, mixed>  $messages
     * @return array<array-key, mixed>
     */
    public static function messages(array $messages): array
    {
        foreach ($messages as $key => $value) {
            if (is_string($key) && in_array($key, self::STRUCTURE, true)) {
                continue;
            }

            $messages[$key] = match (true) {
                is_string($value) => self::text($value),
                is_array($value) => self::messages($value),
                default => $value,
            };
        }

        return $messages;
    }
}
