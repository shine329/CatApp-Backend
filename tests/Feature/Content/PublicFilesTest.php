<?php

declare(strict_types=1);

use App\Modules\Content\Models\InspirationItem;
use Illuminate\Http\UploadedFile;

/*
 * Decision 6: GET /api/v1/public/files/{id} redirects to a signed URL only for
 * shared content_image / partner_portfolio images. Content writes store such
 * uploads as that public route.
 */

beforeEach(function () {
    catalogFakeStorage();
});

it('redirects to a short-lived signed URL for a shared content image', function () {
    $attachment = catalogUploadImage(catalogAdmin());
    forgetGuards();

    $res = $this->get("/api/v1/public/files/{$attachment->id}")->assertRedirect();
    $location = (string) $res->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $q);

    expect($location)->toStartWith('https://signed.test/content_image/')
        ->and((int) $q['expires'])->toBeLessThanOrEqual(now()->addMinutes(5)->getTimestamp())
        ->and($res->headers->get('Cache-Control'))->toContain('public')
        ->and($res->headers->get('Cache-Control'))->toContain('max-age=240');
});

it('serves shared partner portfolio images too', function () {
    $attachment = catalogUploadImage(catalogAdmin(), 'partner_portfolio', 'shared');
    forgetGuards();

    $this->get("/api/v1/public/files/{$attachment->id}")->assertRedirect();
});

it('returns 404 for anything that is not a shared content or portfolio image', function () {
    $admin = catalogAdmin();
    $internalPortfolio = catalogUploadImage($admin, 'partner_portfolio', 'internal');
    $sharedGeneral = catalogUploadImage($admin, 'general', 'shared');

    $pdf = UploadedFile::fake()->create('menu.pdf', 10, 'application/pdf');
    file_put_contents($pdf->getRealPath(), "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    $sharedPdf = $this->actingAs($admin, 'staff')
        ->post('/api/v1/admin/uploads', ['file' => $pdf, 'purpose' => 'content_image'], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.id');
    forgetGuards();

    foreach ([$internalPortfolio->id, $sharedGeneral->id, $sharedPdf, '01KCJ6S0Z00000000000000099'] as $id) {
        $this->getJson("/api/v1/public/files/{$id}")->assertNotFound();
    }
});

it('stores an uploaded content image as the public route and returns an absolute URL', function () {
    catalogSeed();
    $admin = catalogAdmin();
    $attachment = catalogUploadImage($admin);

    $item = $this->actingAs($admin, 'staff')
        ->postJson('/api/v1/admin/content/inspiration', [
            'title' => 'Our own stage',
            'imageUrl' => "/api/v1/admin/files/{$attachment->id}",
            'credit' => 'CatApp photo',
        ])
        ->assertCreated()
        ->json('data');

    expect(InspirationItem::query()->findOrFail($item['id'])->image_url)->toBe("/api/v1/public/files/{$attachment->id}")
        ->and($item['imageUrl'])->toBe(url("/api/v1/public/files/{$attachment->id}"));

    // The absolute URL the API returned is accepted back unchanged.
    $this->actingAs($admin, 'staff')
        ->putJson("/api/v1/admin/content/inspiration/{$item['id']}", ['title' => 'Our own stage', 'imageUrl' => $item['imageUrl'], 'credit' => 'CatApp photo'])
        ->assertOk()
        ->assertJsonPath('data.imageUrl', $item['imageUrl']);

    // Category images work the same way.
    $this->actingAs($admin, 'staff')
        ->putJson('/api/v1/admin/catalog/service-categories/catering', ['name' => 'Catering', 'imageUrl' => "/api/v1/admin/files/{$attachment->id}"])
        ->assertOk()
        ->assertJsonPath('data.imageUrl', url("/api/v1/public/files/{$attachment->id}"));
    forgetGuards();

    $public = collect($this->getJson('/api/v1/public/catalog/service-categories')->json('data'))->firstWhere('id', 'catering');
    expect($public['imageUrl'])->toBe(url("/api/v1/public/files/{$attachment->id}"));
});

it('refuses an upload that cannot be served publicly as a content image', function () {
    $admin = catalogAdmin();
    $internal = catalogUploadImage($admin, 'general', 'internal');

    $this->actingAs($admin, 'staff')
        ->postJson('/api/v1/admin/content/inspiration', ['title' => 'Private', 'imageUrl' => "/api/v1/admin/files/{$internal->id}", 'credit' => 'x'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.imageUrl.0', 'Upload the image as a shared content image, or use an https:// address.');
});
