<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Files\Models\Attachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('s3_private');
    Storage::disk('s3_private')->buildTemporaryUrlsUsing(
        fn (string $path, DateTimeInterface $expiration, array $options) => 'https://signed.test/'.$path.'?expires='.$expiration->getTimestamp().'&disposition='.urlencode($options['ResponseContentDisposition'] ?? 'inline')
    );
});

function pdf(string $name = 'proof.pdf'): UploadedFile
{
    $file = UploadedFile::fake()->create($name, 10, 'application/pdf');
    file_put_contents($file->getRealPath(), "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

    return $file;
}

it('stores a customer upload privately and forces customer visibility', function () {
    $session = customerSignIn();

    $data = $this->withToken($session['token'])->post('/api/v1/app/uploads', [
        'file' => UploadedFile::fake()->image('receipt.png', 400, 300),
        'purpose' => 'payment_proof',
    ], ['Accept' => 'application/json'])->assertCreated()->json('data');

    expect($data)->toMatchArray([
        'name' => 'receipt.png',
        'mimeType' => 'image/png',
        'kind' => 'image',
        'purpose' => 'payment_proof',
        'visibility' => 'customer',
        'url' => '/api/v1/app/files/'.$data['id'],
    ]);

    $attachment = Attachment::query()->findOrFail($data['id']);
    Storage::disk('s3_private')->assertExists($attachment->path);
    expect($attachment->path)->toStartWith('payment_proof/')
        ->and($attachment->owner_type)->toBe('customer_account')
        ->and(AuditLog::query()->where('action', 'file.uploaded')->exists())->toBeTrue();
});

it('refuses visibilities a surface may not set', function () {
    $session = customerSignIn();

    $this->withToken($session['token'])->post('/api/v1/app/uploads', [
        'file' => UploadedFile::fake()->image('x.png'),
        'purpose' => 'payment_proof',
        'visibility' => 'internal',
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['visibility']);
});

it('refuses purposes that are not allowed on the surface', function () {
    $session = customerSignIn();

    $this->withToken($session['token'])->post('/api/v1/app/uploads', [
        'file' => UploadedFile::fake()->image('x.png'),
        'purpose' => 'content_image',
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['purpose']);
});

it('enforces the type allow-list, size limit and content sniffing', function (callable $make, string $field) {
    $user = staffUser();
    $this->actingAs($user, 'staff')->post('/api/v1/admin/uploads', [
        'file' => $make(),
        'purpose' => 'general',
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'exe' => [fn () => UploadedFile::fake()->create('tool.exe', 10, 'application/octet-stream'), 'file'],
    'too big' => [fn () => UploadedFile::fake()->create('big.pdf', 11 * 1024, 'application/pdf'), 'file'],
    'text pretending to be png' => [function () {
        $f = UploadedFile::fake()->create('fake.png', 1, 'image/png');
        file_put_contents($f->getRealPath(), 'not really an image');

        return $f;
    }, 'file'],
]);

it('redirects the owner to a 5-minute signed URL, with attachment disposition for documents', function () {
    $user = staffUser();
    $id = $this->actingAs($user, 'staff')->post('/api/v1/admin/uploads', ['file' => pdf(), 'purpose' => 'general'], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');

    $res = $this->actingAs($user, 'staff')->get("/api/v1/admin/files/{$id}")->assertRedirect();
    $location = $res->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $q);

    expect($location)->toStartWith('https://signed.test/general/')
        ->and((int) $q['expires'])->toBeLessThanOrEqual(now()->addMinutes(5)->getTimestamp())
        ->and($q['disposition'])->toStartWith('attachment;');
    $res->assertHeader('Cache-Control', 'no-store, private');
});

it('hides another customer\'s file with 404', function () {
    $owner = customerSignIn('9876543210', ['installationId' => 'i-1', 'platform' => 'android']);
    $id = $this->withToken($owner['token'])->post('/api/v1/app/uploads', [
        'file' => UploadedFile::fake()->image('mine.jpg'),
        'purpose' => 'event_inspiration',
    ], ['Accept' => 'application/json'])->json('data.id');
    forgetGuards();

    $other = customerSignIn('9876543211', ['installationId' => 'i-2', 'platform' => 'android']);
    $this->withToken($other['token'])->getJson("/api/v1/app/files/{$id}")->assertNotFound();
    forgetGuards();

    $this->withToken($owner['token'])->get("/api/v1/app/files/{$id}")->assertRedirect();
});

it('lets staff read any file', function () {
    $session = customerSignIn();
    $id = $this->withToken($session['token'])->post('/api/v1/app/uploads', [
        'file' => UploadedFile::fake()->image('proof.jpg'),
        'purpose' => 'payment_proof',
    ], ['Accept' => 'application/json'])->json('data.id');
    forgetGuards();

    $this->actingAs(staffUser(), 'staff')->get("/api/v1/admin/files/{$id}")->assertRedirect();
});

it('accepts public uploads only for partner registration, stored as internal', function () {
    $this->post('/api/v1/public/uploads', ['file' => pdf('gst.pdf'), 'purpose' => 'partner_registration'], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.visibility', 'internal')
        ->assertJsonPath('data.url', null);

    $this->post('/api/v1/public/uploads', ['file' => pdf(), 'purpose' => 'payment_proof'], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['purpose']);
});

it('stores console purpose aliases as content images', function () {
    $this->actingAs(staffUser(['super_admin']), 'staff');

    $response = $this->postJson('/api/v1/admin/uploads', [
        'file' => UploadedFile::fake()->image('cover.jpg', 40, 40),
        'purpose' => 'event_category',
    ])->assertCreated();

    expect(Attachment::query()->findOrFail($response->json('data.id'))->purpose)->toBe('content_image');
});
