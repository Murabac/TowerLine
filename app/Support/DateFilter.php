<?php

namespace App\Support;

class DateFilter
{
    /**
     * A date typed into a filter or URL, or null when it is not a real date.
     */
    public static function clean(mixed $value, string $format = 'Y-m-d'): ?string
    {
        return is_string($value) && validator(['date' => $value], ['date' => 'required|date_format:'.$format])->passes()
            ? $value
            : null;
    }
}
