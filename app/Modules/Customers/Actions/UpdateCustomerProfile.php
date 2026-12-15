<?php

declare(strict_types=1);

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Domain\AppLanguage;
use App\Modules\Customers\Domain\NotificationPreferences;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Support\ContactRedaction;
use App\Modules\Customers\Support\CustomerFields;
use App\Modules\Customers\Support\ErrorResponse;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\CustomerAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `PUT /app/me` (M1 spec § 4.4, mobile mock `updateProfile`). The body is the
 * whole `CustomerProfile`; `userId`, `countryCode`, `phone` and
 * `deletionRequestedAt` are server-owned and ignored. Ensures the CRM record
 * (§ 4.2), writes name, email, city, language and photo, replaces the
 * addresses, stores the notification switches, touches `last_interaction_at`
 * and audits `customer.profile_updated` (actor: the customer).
 *
 * @phpstan-import-type AddressInput from CustomerFields
 */
final class UpdateCustomerProfile
{
    private const EMAIL_PATTERN = '/^[^@\s]+@[^@\s]+\.[^@\s]+$/u';

    public function __construct(private readonly EnsureCustomerForAccount $ensure) {}

    /** @param array<array-key, mixed> $input */
    public function __invoke(CustomerAccount $account, array $input): Customer
    {
        $profile = $this->validate($account, $input);

        return DB::transaction(function () use ($account, $profile): Customer {
            $ensured = ($this->ensure)($account, $profile['fullName'], $profile['city']);

            /** @var Customer $c */
            $c = Customer::query()->lockForUpdate()->findOrFail($ensured->id);
            $before = [];
            $after = [];

            foreach (['name' => 'fullName', 'city' => 'city', 'language' => 'language', 'photo_attachment_id' => 'photoAttachmentId'] as $column => $key) {
                if (! array_key_exists($key, $profile) || $c->getAttribute($column) === $profile[$key]) {
                    continue;
                }
                $label = $key === 'photoAttachmentId' ? 'photo' : $key;
                $before[$label] = $c->getAttribute($column);
                $after[$label] = $profile[$key];
                $c->setAttribute($column, $profile[$key]);
            }

            if ($profile['email'] !== $c->email) {
                $before['email'] = ContactRedaction::email($c->email);
                $after['email'] = ContactRedaction::email($profile['email']);
                $c->setEmail($profile['email']);
            }

            if (array_key_exists('notificationPreferences', $profile)) {
                $current = NotificationPreferences::resolve($c->app_notification_preferences);
                $next = NotificationPreferences::resolve([...$current, ...$profile['notificationPreferences']]);
                if ($next !== $current) {
                    $before['notificationPreferences'] = $current;
                    $after['notificationPreferences'] = $next;
                }
                $c->app_notification_preferences = $next;
            }

            if (array_key_exists('addresses', $profile)) {
                $change = SyncCustomerAddresses::apply($c, $profile['addresses']);
                if ($change !== null) {
                    [$before['addresses'], $after['addresses']] = $change;
                    $c->setUpdatedAt($c->freshTimestamp());
                }
            }

            $c->last_interaction_at = Carbon::now();
            $c->save();

            if ($after !== []) {
                Audit::record('customer.profile_updated', $c, before: $before, after: $after, actor: $account, entityLabel: $c->reference);
            }

            return $c;
        });
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array{fullName: string, email: string|null, city: string, language?: string, photoAttachmentId?: string|null, notificationPreferences?: array<string, bool>, addresses?: list<AddressInput>}
     */
    private function validate(CustomerAccount $account, array $input): array
    {
        $errors = [];
        $out = [];

        $name = is_string($input['fullName'] ?? null) ? trim($input['fullName']) : '';
        if (mb_strlen($name) < 2) {
            $errors['fullName'] = ['Enter your full name.'];
        } elseif (mb_strlen($name) > 120) {
            $errors['fullName'] = ['Use at most 120 characters.'];
        }
        $out['fullName'] = $name;

        $emailRaw = $input['email'] ?? null;
        $email = is_string($emailRaw) ? trim($emailRaw) : '';
        if (($emailRaw !== null && ! is_string($emailRaw)) || ($email !== '' && (mb_strlen($email) > 254 || preg_match(self::EMAIL_PATTERN, $email) !== 1))) {
            $errors['email'] = ['Enter a valid email address.'];
        }
        $out['email'] = $email === '' ? null : $email;

        $city = is_string($input['city'] ?? null) ? trim($input['city']) : '';
        if (mb_strlen($city) > 120) {
            $errors['city'] = ['Use at most 120 characters.'];
        }
        $out['city'] = $city;

        if (array_key_exists('language', $input)) {
            $language = $input['language'];
            if (! is_string($language) || ! in_array($language, AppLanguage::ALL, true)) {
                $errors['language'] = ['Choose English, Malayalam or Hindi.'];
            } else {
                $out['language'] = $language;
            }
        }

        if (array_key_exists('photoUrl', $input)) {
            $photo = $this->photoAttachmentId($account, $input['photoUrl']);
            if ($photo === false) {
                $errors['photoUrl'] = ['Upload the photo first, then send the URL it returned.'];
            } else {
                $out['photoAttachmentId'] = $photo;
            }
        }

        if (array_key_exists('notificationPreferences', $input) && $input['notificationPreferences'] !== null) {
            $prefs = $input['notificationPreferences'];
            if (! is_array($prefs)) {
                $errors['notificationPreferences'] = ['Send the notification switches as an object.'];
            } else {
                $known = [];
                foreach (NotificationPreferences::DEFAULTS as $key => $_) {
                    if (array_key_exists($key, $prefs)) {
                        if (! is_bool($prefs[$key])) {
                            $errors["notificationPreferences.{$key}"] = ['Use true or false.'];
                        } else {
                            $known[$key] = $prefs[$key];
                        }
                    }
                }
                $out['notificationPreferences'] = $known;
            }
        }

        if (array_key_exists('addresses', $input)) {
            [$addresses, $addressErrors] = CustomerFields::addresses($input['addresses']);
            $errors = [...$errors, ...$addressErrors];
            $out['addresses'] = $addresses;
        }

        if ($errors !== []) {
            $first = array_values($errors)[0][0];

            throw ErrorResponse::invalid($errors, $first);
        }

        return $out;
    }

    /**
     * `photoUrl` → attachment id. Null or blank clears the photo; otherwise it
     * must be the URL of an image this account uploaded (`/api/v1/app/files/{id}`).
     * Returns false when it is not.
     */
    private function photoAttachmentId(CustomerAccount $account, mixed $url): string|null|false
    {
        if ($url === null || $url === '') {
            return null;
        }
        if (! is_string($url) || preg_match('#/files/([0-9A-Za-z]{26})(?:[/?\#]|$)#', $url, $m) !== 1) {
            return false;
        }

        $attachment = Attachment::query()
            ->whereIn('id', array_unique([$m[1], strtoupper($m[1]), strtolower($m[1])]))
            ->where('owner_type', $account->getMorphClass())
            ->where('owner_id', $account->id)
            ->first();

        return $attachment !== null && $attachment->isImage() ? $attachment->id : false;
    }
}
