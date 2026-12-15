<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;

/**
 * Checks and normalises the `fields` of a form draft (spec § 2.4 "Save form
 * draft", mock `saveFormDraft`), returning the canonical `DynamicFormField`
 * list that is stored in `form_schemas.fields`.
 *
 * Mock rules and messages, in the mock's order:
 *   field keys match ^[a-zA-Z][a-zA-Z0-9_]*$, keys are unique, every field has
 *   a label, select fields have ≥ 2 non-blank options, `visibleWhen` refers to
 *   another existing field.
 * Backend additions: `type` is one of the ten codes, `min ≤ max`, typed
 * optional properties, `visibleWhen.equals` is set, and no circular
 * `visibleWhen` chains.
 *
 * Errors are keyed `fields.{index}.{property}`; the response message is the
 * first one.
 */
final class FormFieldDefinitions
{
    public const MAX_FIELDS = 200;

    public const MAX_OPTIONS = 100;

    public const KEY_PATTERN = '/^[a-zA-Z][a-zA-Z0-9_]*$/';

    /**
     * @param  mixed  $raw  the request's `fields`
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    public static function normalize(mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw ValidationException::withMessages(['fields' => ['Send the fields as a list.']]);
        }
        if (count($raw) > self::MAX_FIELDS) {
            throw ValidationException::withMessages(['fields' => ['A form can have at most '.self::MAX_FIELDS.' fields.']]);
        }

        // An object, not a by-reference array: `$fail` fills it from inside
        // closures, so every check below must re-read it.
        $errors = new MessageBag;
        $fail = function (string $key, string $message) use ($errors): void {
            if (! $errors->has($key)) {
                $errors->add($key, $message);
            }
        };

        // Pass 1: shape and keys. An invalid field gets no entry; pass 1 then
        // throws, so from here on every index has a valid key.
        $ids = [];
        foreach ($raw as $i => $field) {
            if (! is_array($field)) {
                $fail("fields.{$i}", 'Each field must be an object.');

                continue;
            }
            $id = $field['id'] ?? null;
            if (! is_string($id) || strlen($id) > 64 || preg_match(self::KEY_PATTERN, $id) !== 1) {
                $fail("fields.{$i}.id", 'Field keys must start with a letter and use letters, numbers or _.');

                continue;
            }
            $ids[$i] = $id;
        }
        if ($errors->isNotEmpty()) {
            throw ValidationException::withMessages($errors->toArray());
        }

        $seen = [];
        foreach ($ids as $i => $id) {
            if (isset($seen[$id])) {
                // Flag the repeat, not the first use.
                $fail("fields.{$i}.id", 'Field keys must be unique.');
            }
            $seen[$id] = true;
        }
        if ($errors->isNotEmpty()) {
            throw ValidationException::withMessages($errors->toArray());
        }

        // Pass 2: every property.
        $out = [];
        /** @var list<array<string, mixed>> $raw */
        foreach ($raw as $i => $field) {
            $p = "fields.{$i}";
            $label = is_string($field['label'] ?? null) ? trim($field['label']) : '';
            if ($label === '') {
                $fail("{$p}.label", 'Every field needs a label.');
                $label = $ids[$i];
            } elseif (mb_strlen($label) > 200) {
                $fail("{$p}.label", 'Keep labels under 200 characters.');
            }

            $type = FormFieldType::tryFrom(is_string($field['type'] ?? null) ? $field['type'] : '');
            if ($type === null) {
                $fail("{$p}.type", 'Choose one of the field types: '.implode(', ', FormFieldType::codes()).'.');
            }

            $options = [];
            $rawOptions = $field['options'] ?? [];
            if (! is_array($rawOptions) || count($rawOptions) > self::MAX_OPTIONS) {
                $fail("{$p}.options", 'Options must be a list of at most '.self::MAX_OPTIONS.' texts.');
            } else {
                foreach ($rawOptions as $o) {
                    if ($o === null) {
                        continue;
                    }
                    if (! is_string($o) && ! is_int($o) && ! is_float($o)) {
                        $fail("{$p}.options", 'Options must be texts.');

                        continue;
                    }
                    $o = trim((string) $o);
                    if ($o === '') {
                        continue;
                    }
                    if (mb_strlen($o) > 200) {
                        $fail("{$p}.options", 'Keep options under 200 characters.');
                    }
                    $options[] = $o;
                }
            }
            if ($type !== null && $type->isSelect() && count($options) < 2) {
                $fail("{$p}.options", "“{$label}” needs at least two options.");
            }

            $canonical = [
                'id' => $ids[$i],
                'label' => $label,
                'type' => $type?->value,
                'required' => self::bool($field, 'required', false, $p, $fail),
                'options' => $options,
            ];

            foreach (['hint', 'helpText', 'placeholder'] as $textKey) {
                $v = $field[$textKey] ?? null;
                if ($v === null) {
                    continue;
                }
                if (! is_string($v) || mb_strlen($v) > 500) {
                    $fail("{$p}.{$textKey}", 'Must be a text of at most 500 characters.');

                    continue;
                }
                $canonical[$textKey] = $v;
            }

            $default = $field['defaultValue'] ?? null;
            if ($default !== null) {
                if (is_string($default) || is_bool($default) || is_int($default) || is_float($default)) {
                    $canonical['defaultValue'] = $default;
                } else {
                    $fail("{$p}.defaultValue", 'The default must be a text, number or true/false.');
                }
            }

            foreach (['min', 'max'] as $numKey) {
                $v = $field[$numKey] ?? null;
                if ($v === null) {
                    continue;
                }
                if (! is_int($v) && ! is_float($v)) {
                    $fail("{$p}.{$numKey}", 'Must be a number.');

                    continue;
                }
                $canonical[$numKey] = $v;
            }
            if (isset($canonical['min'], $canonical['max']) && $canonical['min'] > $canonical['max']) {
                $fail("{$p}.min", "“{$label}”: the minimum is above the maximum.");
            }

            foreach (['maxLength' => [1, 100000], 'maxFiles' => [1, 50]] as $intKey => [$lo, $hi]) {
                $v = $field[$intKey] ?? null;
                if ($v === null) {
                    continue;
                }
                if (! is_int($v) || $v < $lo || $v > $hi) {
                    $fail("{$p}.{$intKey}", "Must be a whole number from {$lo} to {$hi}.");

                    continue;
                }
                $canonical[$intKey] = $v;
            }

            $when = $field['visibleWhen'] ?? null;
            if ($when !== null) {
                $dependsOn = is_array($when) ? ($when['fieldId'] ?? null) : null;
                $equals = is_array($when) ? ($when['equals'] ?? null) : null;
                if (! is_string($dependsOn) || ! in_array($dependsOn, $ids, true)) {
                    $fail("{$p}.visibleWhen", "“{$label}” depends on a field that does not exist.");
                } elseif ($dependsOn === $ids[$i]) {
                    $fail("{$p}.visibleWhen", "“{$label}” cannot depend on itself.");
                } elseif (! is_string($equals) && ! is_bool($equals) && ! is_int($equals) && ! is_float($equals)) {
                    $fail("{$p}.visibleWhen", "“{$label}”: choose the value it depends on.");
                } else {
                    $canonical['visibleWhen'] = ['fieldId' => $dependsOn, 'equals' => $equals];
                }
            }

            if (array_key_exists('allowUndecided', $field) && $field['allowUndecided'] !== null) {
                $canonical['allowUndecided'] = self::bool($field, 'allowUndecided', false, $p, $fail);
            }
            $canonical['active'] = self::bool($field, 'active', true, $p, $fail);

            $out[] = $canonical;
        }

        $loop = self::circular($out);
        if ($loop !== []) {
            // One message per form: every field in the loop would say the same.
            $fail("fields.{$loop[0]}.visibleWhen", "“{$out[$loop[0]]['label']}” is part of a circular condition.");
        }

        if ($errors->isNotEmpty()) {
            throw ValidationException::withMessages($errors->toArray());
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  callable(string, string): void  $fail
     */
    private static function bool(array $field, string $key, bool $default, string $prefix, callable $fail): bool
    {
        $v = $field[$key] ?? null;
        if ($v === null) {
            return $default;
        }
        if (! is_bool($v)) {
            $fail("{$prefix}.{$key}", 'Must be true or false.');

            return $default;
        }

        return $v;
    }

    /**
     * Indexes of fields whose `visibleWhen` chain loops back on itself.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<int>
     */
    private static function circular(array $fields): array
    {
        $parent = [];
        $index = [];
        foreach ($fields as $i => $f) {
            $index[$f['id']] = $i;
            if (isset($f['visibleWhen']) && is_array($f['visibleWhen'])) {
                $parent[$f['id']] = $f['visibleWhen']['fieldId'];
            }
        }

        $bad = [];
        foreach ($parent as $id => $_) {
            $seen = [$id => true];
            $cur = $id;
            while (isset($parent[$cur])) {
                $cur = $parent[$cur];
                if (isset($seen[$cur])) {
                    if ($cur === $id) {
                        $bad[] = $index[$id];
                    }
                    break;
                }
                $seen[$cur] = true;
            }
        }
        sort($bad);

        return $bad;
    }
}
