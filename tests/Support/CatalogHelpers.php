<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\FormSchemaStatus;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\ContentSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Catalogue / content test helpers (Catalog and Content modules). */
function catalogSeed(): void
{
    test()->seed(CatalogSeeder::class);
}

function contentSeed(): void
{
    test()->seed(ContentSeeder::class);
}

/**
 * A staff user with a base role plus extra permissions.
 *
 * @param  list<string>  $extra
 * @param  list<string>  $roles
 */
function catalogStaff(array $extra = [], array $roles = ['customer_care']): User
{
    $user = staffUser($roles);
    if ($extra !== []) {
        $user->syncExtraPermissions($extra);
    }

    // Reload so columns with database defaults are set on the instance that
    // actingAs() puts on the guard.
    return $user->refresh();
}

/** A super admin (holds catalog.manage and content.manage). */
function catalogAdmin(): User
{
    return catalogStaff([], ['super_admin']);
}

/**
 * A DynamicFormField as the console sends it.
 *
 * @param  array<string, mixed>  $o
 * @return array<string, mixed>
 */
function catalogField(string $id, string $type = 'text', array $o = []): array
{
    return ['id' => $id, 'label' => ucfirst($id), 'type' => $type, 'required' => false, 'options' => [], 'active' => true, ...$o];
}

/**
 * Inserts a form version directly (bypassing the Actions).
 *
 * @param  list<array<string, mixed>>  $fields
 */
function catalogForm(string $key, int $version, FormSchemaStatus $status, array $fields, ?string $title = null): FormSchema
{
    return FormSchema::query()->create([
        'schema_key' => $key,
        'version' => $version,
        'status' => $status,
        'title' => $title,
        'fields' => $fields,
        'published_at' => $status === FormSchemaStatus::Draft ? null : now(),
        'published_by_name' => $status === FormSchemaStatus::Draft ? null : 'Test',
    ]);
}

/** Fakes the private bucket with predictable signed URLs. */
function catalogFakeStorage(): void
{
    Storage::fake('s3_private');
    Storage::disk('s3_private')->buildTemporaryUrlsUsing(
        fn (string $path, DateTimeInterface $expiration) => 'https://signed.test/'.$path.'?expires='.$expiration->getTimestamp()
    );
}

/** Uploads an image through the staff upload endpoint and returns the attachment. */
function catalogUploadImage(User $staff, string $purpose = 'content_image', ?string $visibility = null): Attachment
{
    $body = ['file' => UploadedFile::fake()->image('stage.jpg', 64, 64), 'purpose' => $purpose];
    if ($visibility !== null) {
        $body['visibility'] = $visibility;
    }
    $id = test()->actingAs($staff, 'staff')
        ->post('/api/v1/admin/uploads', $body, ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.id');

    return Attachment::query()->findOrFail($id);
}
