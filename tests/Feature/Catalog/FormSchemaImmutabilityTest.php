<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\FormSchemaStatus;
use App\Modules\Catalog\Domain\ImmutableFormSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Published and archived form versions never change (design § 6.2): a
 * PostgreSQL trigger plus a model guard. Each failing statement runs inside
 * DB::transaction (a savepoint), so the test's own transaction survives.
 */

beforeEach(function () {
    $this->published = catalogForm('catering', 1, FormSchemaStatus::Published, [catalogField('guests', 'number')], 'Catering');
    $this->draft = catalogForm('catering', 2, FormSchemaStatus::Draft, [catalogField('guests', 'number')], 'Catering');
});

function formTriggerRejects(callable $statement): void
{
    try {
        DB::transaction($statement);
    } catch (QueryException $e) {
        expect($e->getMessage())->toContain('form_schemas');

        return;
    }

    test()->fail('The trigger did not reject the statement.');
}

it('uses the PostgreSQL trigger', function () {
    expect(DB::getDriverName())->toBe('pgsql');
});

it('blocks changes to the content of a published row in the database', function (array $change) {
    formTriggerRejects(fn () => DB::table('form_schemas')->where('id', $this->published->id)->update($change));

    $row = DB::table('form_schemas')->where('id', $this->published->id)->first();
    expect($row->title)->toBe('Catering')
        ->and((int) $row->version)->toBe(1);
})->with([
    'fields' => [['fields' => json_encode([['id' => 'x', 'label' => 'X', 'type' => 'text']])]],
    'title' => [['title' => 'Renamed']],
    'version' => [['version' => 5]],
    'key' => [['schema_key' => 'photography']],
    'back to draft' => [['status' => 'draft']],
]);

it('lets a published row move to archived, and nothing else after that', function () {
    DB::transaction(fn () => DB::table('form_schemas')->where('id', $this->published->id)->update(['status' => 'archived', 'updated_at' => now()]));
    expect(DB::table('form_schemas')->where('id', $this->published->id)->value('status'))->toBe('archived');

    formTriggerRejects(fn () => DB::table('form_schemas')->where('id', $this->published->id)->update(['status' => 'published']));
    formTriggerRejects(fn () => DB::table('form_schemas')->where('id', $this->published->id)->update(['title' => 'Edited']));
});

it('blocks deleting published or archived rows but allows deleting drafts', function () {
    formTriggerRejects(fn () => DB::table('form_schemas')->where('id', $this->published->id)->delete());

    DB::transaction(fn () => DB::table('form_schemas')->where('id', $this->draft->id)->delete());
    expect(DB::table('form_schemas')->where('id', $this->draft->id)->exists())->toBeFalse();
});

it('lets drafts change freely', function () {
    DB::transaction(fn () => DB::table('form_schemas')->where('id', $this->draft->id)->update(['title' => 'Draft title']));
    expect(DB::table('form_schemas')->where('id', $this->draft->id)->value('title'))->toBe('Draft title');
});

it('has partial unique indexes for one draft and one published version', function () {
    foreach ([[3, FormSchemaStatus::Draft], [4, FormSchemaStatus::Published]] as [$version, $status]) {
        try {
            DB::transaction(fn () => catalogForm('catering', $version, $status, []));
            test()->fail("A second {$status->value} row was accepted.");
        } catch (QueryException $e) {
            expect($e->getMessage())->toContain('form_schemas_one_'.($status === FormSchemaStatus::Draft ? 'draft' : 'published'));
        }
    }
});

it('blocks the same changes in the model', function () {
    $model = $this->published->fresh();
    $model->title = 'Changed';
    expect(fn () => $model->save())->toThrow(ImmutableFormSchema::class);

    $model = $this->published->fresh();
    $model->status = FormSchemaStatus::Draft;
    expect(fn () => $model->save())->toThrow(ImmutableFormSchema::class);

    expect(fn () => $this->published->fresh()->delete())->toThrow(ImmutableFormSchema::class);

    $model = $this->published->fresh();
    $model->status = FormSchemaStatus::Archived;
    $model->save();
    expect($model->fresh()->status)->toBe(FormSchemaStatus::Archived);
});
