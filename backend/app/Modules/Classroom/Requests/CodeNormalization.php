<?php

namespace App\Modules\Classroom\Requests;

/**
 * Trims text input, upper-cases codes and turns empty optional text into null.
 */
trait CodeNormalization
{
    protected function prepareForValidation(): void
    {
        $data = $this->all();

        foreach ($data as $field => $value) {
            if (! is_string($value)) {
                continue;
            }

            $value = trim($value);
            $data[$field] = match ($field) {
                'code' => mb_strtoupper($value),
                'name' => $value,
                default => $value === '' ? null : $value,
            };
        }

        $this->replace($data);
    }
}
