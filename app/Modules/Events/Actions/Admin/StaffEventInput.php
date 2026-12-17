<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Catalog\Domain\FormAnswerValidator;
use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Customers\Domain\LeadSource;
use App\Modules\Events\Domain\BudgetMode;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\EventSetting;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventCoordinates;
use App\Modules\Files\Models\Attachment;

/**
 * Console `EventInput` parsing and validation (`validateEventInput`, spec
 * § 6.4). Always: event name and type. On submit: location, at least one
 * service, no past date, guest count 1–100,000, no service twice, and the
 * service answers (`{serviceCategoryId}.{fieldId}`, console messages). The
 * backend adds type, enum, length, time, service and budget checks.
 * Failure: 422 "Please correct the highlighted fields." with field errors.
 *
 * @phpstan-type Budget array{mode: BudgetMode, amount: int|null, min: int|null, max: int|null, flexible: bool}
 * @phpstan-type ServiceInput array{service: ServiceCategory, answers: array<string, mixed>, notes: string}
 * @phpstan-type Input array{
 *     name: string, categoryId: string|null, date: string|null, dateFlexible: bool, startTime: string|null, endTime: string|null,
 *     guestCount: int|null, location: string, locationLat: float|null, locationLng: float|null, locationPlaceId: string|null, venueName: string|null, setting: EventSetting, description: string, budget: Budget,
 *     preferences: list<string>, leadSource: LeadSource, priority: Priority, services: list<ServiceInput>, attachments: list<Attachment>,
 *     internalNote: string|null, customerVisibleNotes: string|null
 * }
 */
final class StaffEventInput
{
    public const MAX_GUESTS = 100000;

    public const MAX_MONEY = 10_000_000_000_000; // ₹1 lakh crore in paise: a sanity bound

    /**
     * @param  array<array-key, mixed>  $in
     * @return Input
     */
    public static function parse(array $in, bool $submit): array
    {
        $errors = [];

        $name = self::str($in['name'] ?? null);
        if ($name === '') {
            $errors['name'] = ['Event name is required'];
        } elseif (mb_strlen($name) > 160) {
            $errors['name'] = ['Use at most 160 characters'];
        }

        $categoryId = self::str($in['categoryId'] ?? null);
        if ($categoryId === '' || ! EventCategory::query()->whereKey($categoryId)->exists()) {
            $errors['categoryId'] = ['Choose an event type'];
        }

        $date = self::optionalStr($in['date'] ?? null);
        if ($date !== null && ! BusinessDate::isIsoDate($date)) {
            $errors['date'] = ['Choose a valid date'];
        }
        $start = self::optionalStr($in['startTime'] ?? null);
        $end = self::optionalStr($in['endTime'] ?? null);
        foreach (['startTime' => $start, 'endTime' => $end] as $k => $t) {
            if ($t !== null && ! BusinessDate::isTime($t)) {
                $errors[$k] = ['Use the format HH:mm'];
            }
        }

        $guestCount = null;
        $rawGuests = $in['guestCount'] ?? null;
        if ($rawGuests !== null && $rawGuests !== '') {
            if (! is_int($rawGuests) && ! (is_string($rawGuests) && ctype_digit($rawGuests))) {
                $errors['guestCount'] = ['Guest count must be 1–100,000'];
            } else {
                $guestCount = (int) $rawGuests;
                if ($guestCount < 0 || $guestCount > 1_000_000) {
                    $errors['guestCount'] = ['Guest count must be 1–100,000'];
                }
            }
        }

        $location = self::str($in['location'] ?? null);
        if (mb_strlen($location) > 200) {
            $errors['location'] = ['Use at most 200 characters'];
        }
        [$coordinates, $coordinateErrors] = EventCoordinates::parse($in);
        $errors = [...$errors, ...$coordinateErrors];
        $venueName = self::optionalStr($in['venueName'] ?? null);
        if ($venueName !== null && mb_strlen($venueName) > 160) {
            $errors['venueName'] = ['Use at most 160 characters'];
        }
        $description = self::str($in['description'] ?? null);
        if (mb_strlen($description) > 5000) {
            $errors['description'] = ['Use at most 5000 characters'];
        }

        $setting = EventSetting::tryFrom(is_string($in['setting'] ?? null) ? $in['setting'] : 'undecided');
        if ($setting === null) {
            $errors['setting'] = ['Choose indoor, outdoor, both or undecided'];
        }
        $priority = Priority::tryFrom(is_string($in['priority'] ?? null) ? $in['priority'] : 'normal');
        if ($priority === null) {
            $errors['priority'] = ['Choose low, normal, high or urgent'];
        }
        $leadSource = is_string($in['leadSource'] ?? null) ? LeadSource::tryFrom($in['leadSource']) : null;
        if ($leadSource === null) {
            $errors['leadSource'] = ['Choose a lead source'];
        }

        [$budget, $budgetError] = self::budget($in['budget'] ?? null);
        if ($budgetError !== null) {
            $errors['budget'] = [$budgetError];
        }

        $preferences = self::preferences($in['preferences'] ?? []);
        if ($preferences === null) {
            $errors['preferences'] = ['Use up to 30 preferences of at most 60 characters'];
        }

        [$services, $serviceErrors] = self::services($in['services'] ?? [], $submit);
        $errors = [...$errors, ...$serviceErrors];

        [$attachments, $attachmentError] = self::attachments($in['attachments'] ?? []);
        if ($attachmentError !== null) {
            $errors['attachments'] = [$attachmentError];
        }

        $internalNote = self::optionalStr($in['internalNote'] ?? null);
        if ($internalNote !== null && mb_strlen($internalNote) > 5000) {
            $errors['internalNote'] = ['Use at most 5000 characters'];
        }
        $visibleNotes = self::optionalStr($in['customerVisibleNotes'] ?? null);
        if ($visibleNotes !== null && mb_strlen($visibleNotes) > 2000) {
            $errors['customerVisibleNotes'] = ['Use at most 2000 characters'];
        }

        if ($submit) {
            $errors = [...$errors, ...self::submitErrors($location, $date, $guestCount, $services, isset($errors['services']))];
        }

        if ($errors !== []) {
            throw Errors::invalid($errors);
        }

        /** @var Input $out */
        $out = [
            'name' => $name,
            'categoryId' => $categoryId,
            'date' => $date,
            'dateFlexible' => filter_var($in['dateFlexible'] ?? false, FILTER_VALIDATE_BOOL),
            'startTime' => $start,
            'endTime' => $end,
            'guestCount' => $guestCount,
            'location' => $location,
            'locationLat' => $coordinates['locationLat'] ?? null,
            'locationLng' => $coordinates['locationLng'] ?? null,
            'locationPlaceId' => $coordinates['locationPlaceId'] ?? null,
            'venueName' => $venueName,
            'setting' => $setting,
            'description' => $description,
            'budget' => $budget,
            'preferences' => $preferences ?? [],
            'leadSource' => $leadSource,
            'priority' => $priority,
            'services' => $services,
            'attachments' => $attachments,
            'internalNote' => $internalNote,
            'customerVisibleNotes' => $visibleNotes,
        ];

        return $out;
    }

    /**
     * The submit-only rules, shared with "submit staff draft".
     *
     * @param  list<ServiceInput>  $services
     * @return array<string, list<string>>
     */
    public static function submitErrors(string $location, ?string $date, ?int $guestCount, array $services, bool $servicesAlreadyInvalid = false): array
    {
        $errors = [];
        if (trim($location) === '') {
            $errors['location'] = ['Location is required'];
        }
        if ($services === [] && ! $servicesAlreadyInvalid) {
            $errors['services'] = ['Select at least one service'];
        }
        if ($date !== null && BusinessDate::isIsoDate($date) && $date < BusinessDate::today()) {
            $errors['date'] = ['Event date cannot be in the past'];
        }
        if ($guestCount !== null && ($guestCount < 1 || $guestCount > self::MAX_GUESTS)) {
            $errors['guestCount'] = ['Guest count must be 1–100,000'];
        }

        $validator = new FormAnswerValidator;
        foreach ($services as $s) {
            $schema = FormSchema::latestPublished($s['service']->form_schema_key);
            $fieldErrors = $validator->validateSchema($schema, $s['answers'], $s['service']->name);
            foreach (FormAnswerValidator::prefixed($fieldErrors, $s['service']->id) as $key => $message) {
                $errors[$key] = [$message];
            }
        }

        return $errors;
    }

    /**
     * @return array{0: list<ServiceInput>, 1: array<string, list<string>>}
     */
    public static function services(mixed $raw, bool $submit): array
    {
        if ($raw === null) {
            return [[], []];
        }
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > 30) {
            return [[], ['services' => ['Send a list of at most 30 services']]];
        }

        $ids = [];
        foreach ($raw as $s) {
            $ids[] = is_array($s) && is_string($s['serviceCategoryId'] ?? null) ? $s['serviceCategoryId'] : '';
        }
        if (count(array_unique($ids)) !== count($ids)) {
            return [[], ['services' => ['A service is selected twice']]];
        }
        $known = ServiceCategory::query()->whereIn('id', array_filter($ids))->where('active', true)->get()->keyBy('id');

        $out = [];
        $errors = [];
        foreach ($raw as $i => $s) {
            $service = $known->get($ids[$i]);
            if (! is_array($s) || $service === null) {
                $errors['services'] = ['Choose an available service'];

                continue;
            }
            $answers = $s['answers'] ?? [];
            if (! is_array($answers) || ($answers !== [] && array_is_list($answers)) || count($answers) > 200) {
                $errors["services.{$i}.answers"] = ['Send the answers as an object keyed by field id'];

                continue;
            }
            $notes = self::str($s['notes'] ?? null);
            if (mb_strlen($notes) > 2000) {
                $errors["services.{$i}.notes"] = ['Use at most 2000 characters'];

                continue;
            }
            /** @var array<string, mixed> $answers */
            $out[] = ['service' => $service, 'answers' => $answers, 'notes' => $notes];
        }

        return [$out, $errors];
    }

    /**
     * @return array{0: Budget, 1: string|null}
     */
    public static function budget(mixed $raw): array
    {
        $default = ['mode' => BudgetMode::Undecided, 'amount' => null, 'min' => null, 'max' => null, 'flexible' => true];
        if ($raw === null) {
            return [$default, null];
        }
        if (! is_array($raw)) {
            return [$default, 'Send the budget as an object'];
        }
        $mode = BudgetMode::tryFrom(is_string($raw['mode'] ?? null) ? $raw['mode'] : 'undecided');
        if ($mode === null) {
            return [$default, 'Choose amount, range or undecided'];
        }
        $money = [];
        foreach (['amount' => 'amount', 'rangeMin' => 'min', 'rangeMax' => 'max'] as $key => $to) {
            $v = $raw[$key] ?? null;
            if ($v === null || $v === '') {
                $money[$to] = null;
            } elseif (is_int($v) && $v >= 0 && $v <= self::MAX_MONEY) {
                $money[$to] = $v;
            } else {
                return [$default, 'Enter amounts in paise as whole numbers'];
            }
        }
        if ($money['min'] !== null && $money['max'] !== null && $money['max'] < $money['min']) {
            return [$default, 'The maximum must be above the minimum.'];
        }

        return [[
            'mode' => $mode,
            'amount' => $money['amount'],
            'min' => $money['min'],
            'max' => $money['max'],
            'flexible' => filter_var($raw['flexible'] ?? true, FILTER_VALIDATE_BOOL),
        ], null];
    }

    /**
     * Attachments are sent as console `Attachment` objects (or ids); only `id` is read.
     *
     * @return array{0: list<Attachment>, 1: string|null}
     */
    public static function attachments(mixed $raw): array
    {
        if ($raw === null) {
            return [[], null];
        }
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > 30) {
            return [[], 'Attach at most 30 files.'];
        }
        $ids = [];
        foreach ($raw as $a) {
            $id = is_array($a) ? ($a['id'] ?? null) : $a;
            if (! is_string($id) || $id === '' || strlen($id) > 26) {
                return [[], 'One of the attachments could not be found.'];
            }
            $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));
        $found = Attachment::query()->whereIn('id', $ids)->get()->keyBy('id');
        $attachments = [];
        foreach ($ids as $id) {
            $attachment = $found->get($id);
            if ($attachment === null) {
                return [[], 'One of the attachments could not be found.'];
            }
            $attachments[] = $attachment;
        }

        return [$attachments, null];
    }

    /** @return list<string>|null */
    public static function preferences(mixed $value): ?array
    {
        if ($value === null) {
            return [];
        }
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $item) {
            if (! is_string($item) || mb_strlen(trim($item)) > 60) {
                return null;
            }
            $item = trim($item);
            if ($item !== '' && ! in_array($item, $out, true)) {
                $out[] = $item;
            }
        }

        return count($out) <= 30 ? $out : null;
    }

    public static function str(mixed $v): string
    {
        return is_string($v) ? trim($v) : '';
    }

    public static function optionalStr(mixed $v): ?string
    {
        $s = self::str($v);

        return $s === '' ? null : $s;
    }
}
