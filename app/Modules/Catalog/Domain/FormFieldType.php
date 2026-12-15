<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

/**
 * `DynamicFormField.type`. The codes stay camelCase: schema content is shared
 * verbatim by both apps (spec § 2.1, decision 2).
 */
enum FormFieldType: string
{
    case Text = 'text';
    case LongText = 'longText';
    case Number = 'number';
    case SingleSelect = 'singleSelect';
    case MultiSelect = 'multiSelect';
    case Boolean = 'boolean';
    case Date = 'date';
    case Time = 'time';
    case File = 'file';
    case Image = 'image';

    public function isSelect(): bool
    {
        return $this === self::SingleSelect || $this === self::MultiSelect;
    }

    public function isUpload(): bool
    {
        return $this === self::File || $this === self::Image;
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(fn (self $t): string => $t->value, self::cases());
    }
}
