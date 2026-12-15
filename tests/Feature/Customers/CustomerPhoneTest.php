<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\CustomerPhone;
use App\Shared\Security\BlindIndex;

it('normalises phone numbers to E.164', function (string $input, ?string $expected) {
    expect(CustomerPhone::normalize($input))->toBe($expected);
})->with([
    ['9876543210', '+919876543210'],
    ['98765 43210', '+919876543210'],
    ['919876543210', '+919876543210'],
    ['+91 98765-43210', '+919876543210'],
    ['+971 50 123 4567', '+971501234567'],
    ['+1 415 555 0100', '+14155550100'],
    ['12345', null],
    ['+1234567', null],
    ['0987654321123', null],
    ['', null],
    ['abc', null],
]);

it('hashes like customer_accounts.phone_hash', function () {
    expect(CustomerPhone::hash('+919876543210'))->toBe(BlindIndex::hash('+919876543210'));
});

it('masks and splits phone numbers', function () {
    expect(CustomerPhone::mask('3210'))->toBe('•••••• 3210')
        ->and(CustomerPhone::mask(null))->toBe('••••')
        ->and(CustomerPhone::split('+919876543210'))->toBe(['+91', '9876543210'])
        ->and(CustomerPhone::split('+14155550100'))->toBe(['+1', '4155550100'])
        ->and(CustomerPhone::split('+971501234567'))->toBe(['+971', '501234567']);
});
