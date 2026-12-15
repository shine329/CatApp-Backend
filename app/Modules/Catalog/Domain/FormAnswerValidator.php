<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use App\Modules\Catalog\Models\FormSchema;
use DateTimeImmutable;

/**
 * Validates answers to a dynamic form (spec § 2.2). Shared by the app submit
 * and the console submit (Events module) and by event-level category
 * questions.
 *
 * A port of the mobile `DynamicFormValidator` (typed checks, messages) with the
 * console's rules added:
 *   1. fields with `active: false` are skipped;
 *   2. fields whose `visibleWhen` is not met are skipped (answer equals the
 *      value, or contains it when the answer is a list). A field whose
 *      controlling field is itself hidden is hidden too;
 *   3. undecided: `"__undecided__"` (mobile), or an explicit `null` with
 *      `allowUndecided` (console), is valid only when `allowUndecided`;
 *   4. empty = missing, null, blank text or empty list; `false` is an answer;
 *   5. type checks per field type;
 *   6. stored answers keep visible, active fields only (`visibleAnswers`).
 *
 * Usage (Events module):
 *
 *   $errors = $validator->validate($schema?->activeFields() ?? [], $answers);              // /app
 *   $errors = $validator->validate($fields, $answers, requiredPrefix: $service->name);    // /admin
 *   $errors = FormAnswerValidator::prefixed($errors, $serviceCategoryId);                 // "catering.guests"
 *   $store  = $validator->visibleAnswers($fields, $answers);
 */
final class FormAnswerValidator
{
    /** Mobile `kUndecided`. */
    public const UNDECIDED = '__undecided__';

    public const DEFAULT_MAX_FILES = 5;

    /**
     * @param  list<array<string, mixed>>  $fields  `DynamicFormField` list (e.g. FormSchema::activeFields())
     * @param  array<string, mixed>  $answers  fieldId => answer
     * @param  string|null  $requiredPrefix  console format "{prefix}: {label} is required"; null = mobile "{label} is required."
     * @return array<string, string> fieldId => message (first error per field)
     */
    public function validate(array $fields, array $answers, ?string $requiredPrefix = null): array
    {
        $errors = [];
        foreach ($this->visibleFields($fields, $answers) as $field) {
            $id = (string) $field['id'];
            $error = $this->validateField($field, array_key_exists($id, $answers), $answers[$id] ?? null, $requiredPrefix);
            if ($error !== null) {
                $errors[$id] = $error;
            }
        }

        return $errors;
    }

    /**
     * Validates against a stored schema; a missing schema (no published
     * version) has no fields, so nothing is required.
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, string>
     */
    public function validateSchema(?FormSchema $schema, array $answers, ?string $requiredPrefix = null): array
    {
        return $this->validate($schema?->activeFields() ?? [], $answers, $requiredPrefix);
    }

    /**
     * The answers to store: visible, active fields only, in field order
     * (mobile `visibleAnswers`). Answers to unknown or hidden fields are
     * dropped.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    public function visibleAnswers(array $fields, array $answers): array
    {
        $out = [];
        foreach ($this->visibleFields($fields, $answers) as $field) {
            $id = (string) $field['id'];
            if (array_key_exists($id, $answers)) {
                $out[$id] = $answers[$id];
            }
        }

        return $out;
    }

    /**
     * Prefixes error keys: `catering` + `guests` → `catering.guests`,
     * `category` + `theme` → `category.theme` (mobile key format).
     *
     * @param  array<string, string>  $errors
     * @return array<string, string>
     */
    public static function prefixed(array $errors, string $prefix): array
    {
        $out = [];
        foreach ($errors as $key => $message) {
            $out["{$prefix}.{$key}"] = $message;
        }

        return $out;
    }

    /**
     * Active fields whose condition is met, in schema order.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $answers
     * @return list<array<string, mixed>>
     */
    public function visibleFields(array $fields, array $answers): array
    {
        $byId = [];
        foreach ($fields as $f) {
            if (($f['active'] ?? true) !== false && isset($f['id'])) {
                $byId[(string) $f['id']] = $f;
            }
        }

        $visible = [];
        foreach ($byId as $id => $f) {
            if ($this->isVisible($id, $byId, $answers, [])) {
                $visible[] = $f;
            }
        }

        return $visible;
    }

    /**
     * @param  array<string, array<string, mixed>>  $byId
     * @param  array<string, mixed>  $answers
     * @param  array<string, true>  $seen
     */
    private function isVisible(string $id, array $byId, array $answers, array $seen): bool
    {
        $when = $byId[$id]['visibleWhen'] ?? null;
        if (! is_array($when)) {
            return true;
        }
        $parent = (string) ($when['fieldId'] ?? '');
        if (isset($seen[$id]) || ! isset($byId[$parent])) {
            // A loop or a condition on a missing/inactive field: never met.
            return false;
        }
        if (! self::conditionMet($answers[$parent] ?? null, $when['equals'] ?? null)) {
            return false;
        }

        return $this->isVisible($parent, $byId, $answers, $seen + [$id => true]);
    }

    private static function conditionMet(mixed $answer, mixed $equals): bool
    {
        if (is_array($answer)) {
            foreach ($answer as $item) {
                if (self::same($item, $equals)) {
                    return true;
                }
            }

            return false;
        }

        return self::same($answer, $equals);
    }

    /** Dart `==`: same type, except that 2 and 2.0 are equal. */
    private static function same(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b;
        }

        return $a === $b;
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function validateField(array $f, bool $present, mixed $value, ?string $requiredPrefix): ?string
    {
        $label = (string) ($f['label'] ?? $f['id']);
        $required = $requiredPrefix !== null ? "{$requiredPrefix}: {$label} is required" : "{$label} is required.";
        $allowUndecided = ($f['allowUndecided'] ?? false) === true;

        if ($value === self::UNDECIDED || ($present && $value === null && $allowUndecided)) {
            return $allowUndecided ? null : $required;
        }

        if (self::isEmpty($value)) {
            return ($f['required'] ?? false) === true ? $required : null;
        }

        $type = FormFieldType::tryFrom((string) ($f['type'] ?? ''));

        return match ($type) {
            FormFieldType::Text, FormFieldType::LongText, null => self::text($f, $value, $label),
            FormFieldType::Number => self::number($f, $value),
            FormFieldType::SingleSelect => self::single($f, $value),
            FormFieldType::MultiSelect => self::multi($f, $value),
            FormFieldType::Boolean => is_bool($value) ? null : 'Choose yes or no.',
            FormFieldType::Date => self::isIsoDate($value) ? null : 'Choose a date.',
            FormFieldType::Time => is_string($value) && preg_match('/^\d{2}:\d{2}$/', $value) === 1 ? null : 'Choose a time.',
            FormFieldType::File, FormFieldType::Image => self::files($f, $value),
        };
    }

    private static function isEmpty(mixed $v): bool
    {
        return $v === null || (is_string($v) && trim($v) === '') || $v === [];
    }

    /** @param array<string, mixed> $f */
    private static function text(array $f, mixed $value, string $label): ?string
    {
        if (! is_string($value)) {
            return "Enter text for {$label}.";
        }
        $max = $f['maxLength'] ?? null;
        if (is_int($max) && mb_strlen($value) > $max) {
            return "Use at most {$max} characters.";
        }

        return null;
    }

    /** @param array<string, mixed> $f */
    private static function number(array $f, mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $n = (float) $value;
        } elseif (is_string($value) && is_numeric(trim($value))) {
            $n = (float) trim($value);
        } else {
            return 'Enter a number.';
        }
        if (! is_finite($n)) {
            return 'Enter a number.';
        }

        $min = $f['min'] ?? null;
        $max = $f['max'] ?? null;
        if ((is_int($min) || is_float($min)) && $n < $min) {
            return 'Must be at least '.self::num($min).'.';
        }
        if ((is_int($max) || is_float($max)) && $n > $max) {
            return 'Must be at most '.self::num($max).'.';
        }

        return null;
    }

    /** @param array<string, mixed> $f */
    private static function single(array $f, mixed $value): ?string
    {
        $options = self::options($f);
        if ($options !== [] && ! in_array($value, $options, true)) {
            return 'Choose one of the options.';
        }
        if (! is_string($value)) {
            return 'Choose one of the options.';
        }

        return null;
    }

    /** @param array<string, mixed> $f */
    private static function multi(array $f, mixed $value): ?string
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return 'Choose one or more options.';
        }
        $options = self::options($f);
        foreach ($value as $v) {
            if (! is_string($v) || ($options !== [] && ! in_array($v, $options, true))) {
                return 'Choose from the listed options.';
            }
        }
        $max = $f['max'] ?? null;
        if ((is_int($max) || is_float($max)) && count($value) > $max) {
            return 'Choose at most '.self::num($max).'.';
        }

        return null;
    }

    /** @param array<string, mixed> $f */
    private static function files(array $f, mixed $value): ?string
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return 'Attach a file.';
        }
        foreach ($value as $id) {
            if (! is_string($id) || trim($id) === '') {
                return 'Attach a file.';
            }
        }
        $max = is_int($f['maxFiles'] ?? null) ? $f['maxFiles'] : self::DEFAULT_MAX_FILES;
        if (count($value) > $max) {
            return "Attach at most {$max} files.";
        }

        return null;
    }

    private static function isIsoDate(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value;
    }

    /**
     * @param  array<string, mixed>  $f
     * @return list<string>
     */
    private static function options(array $f): array
    {
        $o = $f['options'] ?? [];

        return is_array($o) ? array_values(array_filter($o, 'is_string')) : [];
    }

    /** Prints 1 as "1" and 1.5 as "1.5" (Dart `num.toString` for whole ints). */
    private static function num(int|float $n): string
    {
        return is_float($n) && floor($n) === $n && abs($n) < 1e15 ? (string) (int) $n : (string) $n;
    }
}
