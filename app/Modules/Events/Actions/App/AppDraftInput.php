<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\App;

use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Events\Actions\Admin\StaffEventInput;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\EventSetting;
use App\Modules\Events\Domain\VenueKind;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventAttachments;
use App\Modules\Events\Support\EventCoordinates;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\CustomerAccount;

/**
 * Draft-level checks for `PUT|PATCH /app/events/{id}` (spec § 6.6 "Save
 * draft"): types, enums, lengths (name 160, location 200, description 5000),
 * formats, existing active category and services, at most 10 alternative
 * dates, attachments that are this account's uploads with an event purpose.
 * Completeness is checked on submit. Only keys present in the body are
 * returned; server-owned keys are ignored.
 */
final class AppDraftInput
{
    /** Upload purposes that may be attached to an event from the app (§ 6.8). */
    public const EVENT_PURPOSES = [
        'event_reference', 'decoration_reference', 'menu_reference', 'venue_photo', 'supporting_document', 'form_field', 'event_inspiration',
    ];

    public const MAX_SERVICES = 30;

    /**
     * @param  array<array-key, mixed>  $b
     * @return array<string, mixed>
     */
    public static function parse(array $b, CustomerAccount $account): array
    {
        $out = [];
        $errors = [];

        $text = function (string $key, int $max, bool $nullable) use ($b, &$out, &$errors): void {
            if (! array_key_exists($key, $b)) {
                return;
            }
            $v = $b[$key];
            if ($v !== null && ! is_string($v)) {
                $errors[$key] = ['Enter text'];

                return;
            }
            $v = trim((string) $v);
            if (mb_strlen($v) > $max) {
                $errors[$key] = ["Use at most {$max} characters"];

                return;
            }
            $out[$key] = $nullable && $v === '' ? null : $v;
        };
        $bool = function (string $key) use ($b, &$out, &$errors): void {
            if (array_key_exists($key, $b)) {
                if (is_bool($b[$key])) {
                    $out[$key] = $b[$key];
                } else {
                    $errors[$key] = ['Choose true or false'];
                }
            }
        };

        $text('name', 160, false);
        $text('customCategoryName', 120, true);
        $text('location', 200, false);
        $text('venueName', 160, true);
        $text('venueAddress', 500, false);
        $text('otherServicesNote', 2000, false);
        $text('description', 5000, false);
        foreach (['dateUndecided', 'dateFlexible', 'locationUndecided', 'needsServiceHelp'] as $k) {
            $bool($k);
        }
        [$coordinates, $coordinateErrors] = EventCoordinates::parse($b);
        $errors = [...$errors, ...$coordinateErrors];
        if ($coordinates !== null) {
            $out = [...$out, ...$coordinates];
        }

        if (array_key_exists('categoryId', $b)) {
            $c = $b['categoryId'];
            if ($c === null || $c === '') {
                $out['categoryId'] = null;
            } elseif (! is_string($c) || ! EventCategory::query()->whereKey($c)->where('active', true)->exists()) {
                $errors['categoryId'] = ['Choose an event type.'];
            } else {
                $out['categoryId'] = $c;
            }
        }
        if (array_key_exists('date', $b)) {
            $d = $b['date'];
            if ($d === null || $d === '') {
                $out['date'] = null;
            } elseif (! BusinessDate::isIsoDate($d)) {
                $errors['date'] = ['Choose a valid date.'];
            } else {
                $out['date'] = $d;
            }
        }
        foreach (['startTime', 'endTime'] as $k) {
            if (array_key_exists($k, $b)) {
                $t = $b[$k];
                if ($t === null || $t === '') {
                    $out[$k] = null;
                } elseif (! BusinessDate::isTime($t)) {
                    $errors[$k] = ['Use the format HH:mm.'];
                } else {
                    $out[$k] = $t;
                }
            }
        }
        if (array_key_exists('guestCount', $b)) {
            $g = $b['guestCount'];
            if ($g === null) {
                $out['guestCount'] = null;
            } elseif (! is_int($g) || $g < 0 || $g > 1_000_000) {
                $errors['guestCount'] = ['Enter a guest count between 1 and 100000.'];
            } else {
                $out['guestCount'] = $g;
            }
        }
        if (array_key_exists('wizardStep', $b)) {
            $w = $b['wizardStep'];
            if (is_int($w) && $w >= 0 && $w <= 50) {
                $out['wizardStep'] = $w;
            } else {
                $errors['wizardStep'] = ['Invalid step'];
            }
        }
        if (array_key_exists('setting', $b)) {
            $s = is_string($b['setting']) ? EventSetting::tryFrom($b['setting']) : null;
            if ($s === null) {
                $errors['setting'] = ['Choose indoor, outdoor, both or undecided.'];
            } else {
                $out['setting'] = $s;
            }
        }
        if (array_key_exists('venueKind', $b)) {
            $k = VenueKind::parse($b['venueKind']);
            if ($k === null) {
                $errors['venueKind'] = ['Choose a venue option.'];
            } else {
                $out['venueKind'] = $k;
            }
        }
        if (array_key_exists('alternativeDates', $b)) {
            $dates = $b['alternativeDates'];
            if (! is_array($dates) || ! array_is_list($dates) || count($dates) > 10 || array_filter($dates, fn ($d) => ! BusinessDate::isIsoDate($d)) !== []) {
                $errors['alternativeDates'] = ['Share up to 10 dates.'];
            } else {
                /** @var list<string> $dates */
                $out['alternativeDates'] = array_values(array_unique($dates));
            }
        }
        if (array_key_exists('budget', $b)) {
            [$budget, $error] = StaffEventInput::budget($b['budget']);
            if ($error !== null) {
                $errors['budget'] = [$error];
            } else {
                $out['budget'] = $budget;
            }
        }
        if (array_key_exists('categoryAnswers', $b)) {
            $a = $b['categoryAnswers'] ?? [];
            if (self::isAnswerMap($a)) {
                $out['categoryAnswers'] = $a;
            } else {
                $errors['categoryAnswers'] = ['Send the answers as an object keyed by field id.'];
            }
        }

        if (array_key_exists('serviceCategoryIds', $b)) {
            $ids = $b['serviceCategoryIds'] ?? [];
            if (! is_array($ids) || ! array_is_list($ids) || count($ids) > self::MAX_SERVICES || array_filter($ids, fn ($i) => ! is_string($i)) !== []) {
                $errors['serviceCategoryIds'] = ['Choose up to '.self::MAX_SERVICES.' services.'];
            } else {
                /** @var list<string> $ids */
                $ids = array_values(array_unique($ids));
                $known = ServiceCategory::query()->whereIn('id', $ids)->where('active', true)->count();
                if ($known !== count($ids)) {
                    $errors['serviceCategoryIds'] = ['Choose an available service.'];
                } else {
                    $out['serviceCategoryIds'] = $ids;
                }
            }
        }
        if (array_key_exists('serviceAnswers', $b)) {
            $map = $b['serviceAnswers'] ?? [];
            $ok = is_array($map) && ($map === [] || ! array_is_list($map)) && count($map) <= self::MAX_SERVICES;
            foreach ($ok ? $map : [] as $answers) {
                $ok = $ok && self::isAnswerMap($answers);
            }
            if ($ok) {
                $out['serviceAnswers'] = $map;
            } else {
                $errors['serviceAnswers'] = ['Send the answers per service as objects keyed by field id.'];
            }
        }

        if (array_key_exists('attachments', $b)) {
            [$links, $error] = self::attachments($b['attachments'], $account);
            if ($error !== null) {
                $errors['attachments'] = [$error];
            } else {
                $out['attachments'] = $links;
            }
        }

        if ($errors !== []) {
            throw Errors::invalid($errors);
        }

        return $out;
    }

    /**
     * Attachments sent as mobile `Attachment` objects (`id`, optional
     * `serviceCategoryId`) or plain ids.
     *
     * @return array{0: list<array{attachment: Attachment, serviceCategoryId: string|null}>, 1: string|null}
     */
    public static function attachments(mixed $raw, CustomerAccount $account): array
    {
        if ($raw === null) {
            return [[], null];
        }
        if (! is_array($raw) || ! array_is_list($raw)) {
            return [[], 'Send the attachments as a list.'];
        }
        if (count($raw) > EventAttachments::MAX_PER_EVENT) {
            return [[], 'Attach at most 30 files.'];
        }
        $wanted = [];
        foreach ($raw as $a) {
            $id = is_array($a) ? ($a['id'] ?? null) : $a;
            $service = is_array($a) && is_string($a['serviceCategoryId'] ?? null) && strlen($a['serviceCategoryId']) <= 26 ? $a['serviceCategoryId'] : null;
            if (! is_string($id) || $id === '' || strlen($id) > 26) {
                return [[], 'One of the files could not be found.'];
            }
            $wanted[$id] = $service;
        }
        $found = self::ownUploads($account, array_keys($wanted));
        if (count($found) !== count($wanted)) {
            return [[], 'One of the files could not be found.'];
        }

        $out = [];
        foreach ($wanted as $id => $service) {
            $out[] = ['attachment' => $found[$id], 'serviceCategoryId' => $service];
        }

        return [$out, null];
    }

    /**
     * This account's uploads with an event purpose and `customer` visibility.
     *
     * @param  list<string>  $ids
     * @return array<string, Attachment>
     */
    public static function ownUploads(CustomerAccount $account, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Attachment::query()
            ->whereIn('id', $ids)
            ->where('owner_type', $account->getMorphClass())
            ->where('owner_id', $account->id)
            ->whereIn('purpose', self::EVENT_PURPOSES)
            ->where('visibility', 'customer')
            ->get()
            ->keyBy('id')
            ->all();
    }

    private static function isAnswerMap(mixed $a): bool
    {
        return is_array($a) && ($a === [] || ! array_is_list($a)) && count($a) <= 200;
    }
}
