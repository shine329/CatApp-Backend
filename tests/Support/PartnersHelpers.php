<?php

declare(strict_types=1);

use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Domain\DocumentStatus;
use App\Modules\Partners\Domain\DocumentType;
use App\Modules\Partners\Models\PartnerDocument;
use App\Modules\Partners\Models\PartnerService;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Service categories used by the partner tests: two active, one inactive. */
function partnersSeedServices(): void
{
    foreach ([['catering', 'Catering', true], ['photography', 'Photography', true], ['fireworks', 'Fireworks', false]] as $i => [$id, $name, $active]) {
        DB::table('service_categories')->insert([
            'id' => $id,
            'name' => json_encode(['en' => $name]),
            'description' => json_encode(['en' => '']),
            'form_schema_key' => $id,
            'sort_order' => $i,
            'active' => $active,
            'version' => 1,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }
}

/** A valid staff create body; override any key. */
function partnersInput(array $overrides = []): array
{
    return [
        'businessName' => 'Malabar Caterers',
        'contactName' => 'Anil Kumar',
        'phone' => '98470 12345',
        'email' => 'Hello@Malabar.test',
        'city' => 'Kochi',
        'address' => 'MG Road',
        'services' => [['serviceCategoryId' => 'catering', 'startingPrice' => 45000]],
        'serviceAreas' => [['city' => 'Thrissur', 'radiusKm' => 40]],
        'description' => 'Kerala sadya and more.',
        'yearsOfExperience' => 12,
        'dailyCapacity' => 3,
        ...$overrides,
    ];
}

/** Staff user holding exactly these permissions (through extra permissions). */
function partnersStaffWith(array $permissions): User
{
    $user = staffUser(['customer_care']);
    // customer_care already holds partners.view; strip roles so the test controls everything.
    $user->roles()->detach();
    $user->syncExtraPermissions($permissions);

    return $user->refresh();
}

/** A partner with services, via the factory (verified + active unless overridden). */
function partnersMake(array $attributes = [], array $services = ['catering']): ServicePartner
{
    $partner = ServicePartner::factory()->create($attributes);
    foreach ($services as $i => $id) {
        PartnerService::query()->insert(['partner_id' => $partner->id, 'service_category_id' => $id, 'sort_order' => $i]);
    }

    return $partner->refresh();
}

function partnersUserFor(ServicePartner $partner, UserStatus $status = UserStatus::Active): User
{
    return User::factory()->partner()->status($status)->withRoles(['service_partner'])->create(['partner_id' => $partner->id]);
}

/** Signs a partner user in through the real console login (they have no MFA). */
function partnersSignIn(User $user): void
{
    test()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])
        ->assertOk()
        ->assertJsonPath('data.mfaRequired', false);
}

function partnersFakeStorage(): void
{
    Storage::fake('s3_private');
}

/** An attachment row as an upload would create it. */
function partnersAttachment(string $purpose, ?User $owner = null, string $visibility = 'internal', string $mime = 'application/pdf', string $name = 'gst.pdf'): Attachment
{
    return Attachment::query()->create([
        'owner_type' => $owner !== null ? 'user' : null,
        'owner_id' => $owner?->id,
        'uploaded_by_label' => $owner?->name,
        'purpose' => $purpose,
        'visibility' => $visibility,
        'disk' => 's3_private',
        'path' => 'uploads/'.Str::ulid().'/'.$name,
        'original_name' => $name,
        'mime_type' => $mime,
        'size_bytes' => 1234,
        'sha256' => str_repeat('a', 64),
    ]);
}

function partnersDocument(ServicePartner $partner, DocumentType $type, DocumentStatus $status = DocumentStatus::Submitted): PartnerDocument
{
    return PartnerDocument::query()->create([
        'partner_id' => $partner->id,
        'type' => $type,
        'label' => strtoupper($type->value).' certificate',
        'attachment_id' => partnersAttachment('partner_document')->id,
        'status' => $status,
    ]);
}

function partnersPdf(string $name = 'gst.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF");
}

/** @return list<object> outbox rows of a type */
function partnersOutbox(string $type = 'partner_registration'): array
{
    return DB::table('outbox_events')->where('type', $type)->orderBy('created_at')->get()->all();
}
