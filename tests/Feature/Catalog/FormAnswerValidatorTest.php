<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\FormAnswerValidator;
use App\Modules\Catalog\Domain\FormSchemaStatus;

/** Spec § 2.2: the shared answer validator (mobile DynamicFormValidator + console rules). */
function answerFields(): array
{
    return [
        catalogField('guests', 'number', ['label' => 'Guests', 'required' => true, 'min' => 1, 'max' => 500, 'allowUndecided' => true]),
        catalogField('style', 'singleSelect', ['label' => 'Style', 'required' => true, 'options' => ['Buffet', 'Plated']]),
        catalogField('meals', 'multiSelect', ['label' => 'Meals', 'options' => ['Lunch', 'Dinner', 'Snacks'], 'max' => 2]),
        catalogField('live', 'boolean', ['label' => 'Live counters', 'required' => true]),
        catalogField('counters', 'multiSelect', ['label' => 'Counters', 'required' => true, 'options' => ['Dosa', 'Chaat'], 'visibleWhen' => ['fieldId' => 'live', 'equals' => true]]),
        catalogField('counterNote', 'text', ['label' => 'Counter note', 'required' => true, 'visibleWhen' => ['fieldId' => 'counters', 'equals' => 'Dosa']]),
        catalogField('notes', 'longText', ['label' => 'Notes', 'maxLength' => 10]),
        catalogField('setup', 'date', ['label' => 'Setup date']),
        catalogField('pickup', 'time', ['label' => 'Pickup']),
        catalogField('photos', 'image', ['label' => 'Photos', 'maxFiles' => 2]),
        catalogField('docs', 'file', ['label' => 'Docs']),
        catalogField('retired', 'text', ['label' => 'Retired', 'required' => true, 'active' => false]),
    ];
}

function answerErrors(array $answers, ?string $prefix = null): array
{
    return (new FormAnswerValidator)->validate(answerFields(), $answers, $prefix);
}

$valid = ['guests' => 120, 'style' => 'Buffet', 'live' => false];

it('accepts a complete answer set and skips inactive and hidden fields', function () use ($valid) {
    expect(answerErrors($valid))->toBe([]);
});

it('reports required fields with the mobile and console messages', function () {
    expect(answerErrors([]))->toBe([
        'guests' => 'Guests is required.',
        'style' => 'Style is required.',
        'live' => 'Live counters is required.',
    ])->and(answerErrors(['guests' => 3, 'live' => true], 'Catering'))->toBe([
        'style' => 'Catering: Style is required',
        'counters' => 'Catering: Counters is required',
    ]);
});

it('treats false as an answer and blank text or empty lists as missing', function () {
    expect(answerErrors(['guests' => 2, 'style' => '  ', 'live' => false]))->toBe(['style' => 'Style is required.'])
        ->and(answerErrors(['guests' => 2, 'style' => 'Buffet', 'live' => true, 'counters' => []]))->toBe(['counters' => 'Counters is required.']);
});

it('handles undecided answers', function () use ($valid) {
    expect(answerErrors([...$valid, 'guests' => '__undecided__']))->toBe([])
        ->and(answerErrors([...$valid, 'guests' => null]))->toBe([])
        ->and(answerErrors([...$valid, 'style' => '__undecided__']))->toBe(['style' => 'Style is required.'])
        ->and(answerErrors(['style' => 'Buffet', 'live' => true, 'counters' => ['Chaat']]))->toBe(['guests' => 'Guests is required.']);
});

it('applies visibleWhen, including list answers and chained conditions', function () use ($valid) {
    // live = true shows counters; counters containing "Dosa" shows counterNote.
    expect(answerErrors([...$valid, 'live' => true, 'counters' => ['Chaat', 'Dosa']]))->toBe(['counterNote' => 'Counter note is required.'])
        // live = false hides counters, so counterNote is hidden as well even with a stale "Dosa".
        ->and(answerErrors([...$valid, 'live' => false, 'counters' => ['Dosa']]))->toBe([]);
});

it('checks types and limits', function (array $answers, string $field, string $message) use ($valid) {
    expect(answerErrors([...$valid, ...$answers]))->toBe([$field => $message]);
})->with([
    'number text' => [['guests' => 'many'], 'guests', 'Enter a number.'],
    'number bool' => [['guests' => true], 'guests', 'Enter a number.'],
    'number min' => [['guests' => 0], 'guests', 'Must be at least 1.'],
    'number max' => [['guests' => '501'], 'guests', 'Must be at most 500.'],
    'single option' => [['style' => 'Picnic'], 'style', 'Choose one of the options.'],
    'multi not list' => [['meals' => 'Lunch'], 'meals', 'Choose one or more options.'],
    'multi option' => [['meals' => ['Lunch', 'Brunch']], 'meals', 'Choose from the listed options.'],
    'multi max' => [['meals' => ['Lunch', 'Dinner', 'Snacks']], 'meals', 'Choose at most 2.'],
    'boolean' => [['live' => 'yes'], 'live', 'Choose yes or no.'],
    'text type' => [['notes' => 42], 'notes', 'Enter text for Notes.'],
    'max length' => [['notes' => 'eleven char'], 'notes', 'Use at most 10 characters.'],
    'date format' => [['setup' => '12/03/2027'], 'setup', 'Choose a date.'],
    'impossible date' => [['setup' => '2027-02-30'], 'setup', 'Choose a date.'],
    'time' => [['pickup' => '9:30'], 'pickup', 'Choose a time.'],
    'files max' => [['photos' => ['a', 'b', 'c']], 'photos', 'Attach at most 2 files.'],
    'files default max' => [['docs' => ['1', '2', '3', '4', '5', '6']], 'docs', 'Attach at most 5 files.'],
    'files not list' => [['docs' => 'abc'], 'docs', 'Attach a file.'],
]);

it('accepts well-formed typed answers', function () use ($valid) {
    expect(answerErrors([...$valid, 'guests' => '250', 'meals' => ['Lunch'], 'notes' => 'short', 'setup' => '2027-03-12', 'pickup' => '09:30', 'photos' => ['01KCJ6S0000000000000000001']]))->toBe([]);
});

it('keeps only answers to visible, active fields', function () {
    $answers = ['guests' => 10, 'style' => 'Buffet', 'live' => false, 'counters' => ['Dosa'], 'retired' => 'x', 'unknown' => 1, 'notes' => 'hi'];

    expect((new FormAnswerValidator)->visibleAnswers(answerFields(), $answers))->toBe(['guests' => 10, 'style' => 'Buffet', 'live' => false, 'notes' => 'hi']);
});

it('prefixes error keys', function () {
    expect(FormAnswerValidator::prefixed(['guests' => 'Guests is required.'], 'catering'))->toBe(['catering.guests' => 'Guests is required.']);
});

it('validates against a stored schema, and requires nothing without one', function () {
    $schema = catalogForm('catering', 1, FormSchemaStatus::Published, answerFields());

    expect((new FormAnswerValidator)->validateSchema($schema, ['guests' => 5, 'style' => 'Buffet', 'live' => true, 'counters' => ['Chaat']]))->toBe([])
        ->and((new FormAnswerValidator)->validateSchema(null, []))->toBe([]);
});
