<?php

use App\Rules\PhoneNumber;

test('accepts Syrian and international numbers', function (string $number) {
    expect(PhoneNumber::isValid($number))->toBeTrue();
})->with([
    '0999123456',
    '0999 123 456',
    '+963999123456',
    '00963999123456',
    '011 1234567',
    '+966500000001',
    '+1 (415) 555-0132',
]);

test('rejects malformed numbers', function (string $number) {
    expect(PhoneNumber::isValid($number))->toBeFalse();
})->with([
    'abc',
    '12345',
    '0999',
    '+0123456789',
    '09991234567890',
    '',
]);
