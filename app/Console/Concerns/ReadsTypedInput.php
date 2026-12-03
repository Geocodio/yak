<?php

namespace App\Console\Concerns;

/**
 * Narrows console input to the strings the signatures declare; integers passed programmatically count as their decimal text.
 */
trait ReadsTypedInput
{
    protected function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    protected function stringArgument(string $name): string
    {
        $value = $this->argument($name);

        return is_string($value) || is_int($value) ? (string) $value : '';
    }
}
