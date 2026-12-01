<?php

namespace App\Support;

use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;

/**
 * Ties a validation message to its field (EA-6, A-01). The message carries a stable id, and an invalid field carries
 * aria-invalid="true" and aria-describedby pointing at that id, so a screen reader reads the error with the field.
 *
 * Used by <x-input-error> (the message), <x-input error="..."> and the @invalid('key') directive (the field).
 */
final class FieldError
{
    /** The id of the message for a validation key: "settings.start_date" becomes "error-settings-start-date". */
    public static function id(string $key): string
    {
        return 'error-'.Str::slug(str_replace(['.', '_', '*'], '-', $key));
    }

    /**
     * The attributes for a field, as an array. A field may answer to several keys; without an error only the given
     * description ids are kept.
     *
     * @param  string|list<string>  $keys
     * @return array<string, string>
     */
    public static function attributes(ViewErrorBag|MessageBag|null $errors, string|array $keys, ?string $describedBy = null): array
    {
        $ids = array_values(array_filter(explode(' ', (string) $describedBy)));
        $invalid = false;

        foreach ((array) $keys as $key) {
            if ($errors !== null && $errors->has($key)) {
                $ids[] = self::id($key);
                $invalid = true;
            }
        }

        $attributes = $invalid ? ['aria-invalid' => 'true'] : [];

        if ($ids !== []) {
            $attributes['aria-describedby'] = implode(' ', array_unique($ids));
        }

        return $attributes;
    }

    /**
     * The same attributes rendered for a raw element, with a leading space, escaped.
     *
     * @param  string|list<string>  $keys
     */
    public static function render(ViewErrorBag|MessageBag|null $errors, string|array $keys, ?string $describedBy = null): string
    {
        $html = '';

        foreach (self::attributes($errors, $keys, $describedBy) as $name => $value) {
            $html .= ' '.$name.'="'.e($value).'"';
        }

        return $html;
    }
}
