<?php

use App\Services\UserProvisioner;

it('hanya membenarkan domain tepat', function (?string $email, bool $expected) {
    expect(UserProvisioner::isAllowedEmail($email, 'moh.gov.my'))->toBe($expected);
})->with([
    ['ali@moh.gov.my', true],
    ['Ali.Bin.Abu@MOH.GOV.MY', true],
    ['  ali@moh.gov.my ', true],
    ['ali@gmail.com', false],
    ['ali@evil.moh.gov.my', false],
    ['ali@moh.gov.my.evil.com', false],
    ['ali@notmoh.gov.my', false],
    ['@moh.gov.my', false],
    ['a@b@moh.gov.my', false],
    ['', false],
    [null, false],
]);

it('menyokong beberapa domain', function (string $email, bool $expected) {
    expect(UserProvisioner::isAllowedEmail($email, ['moh.gov.my', 'gmail.com']))->toBe($expected);
})->with([
    ['ali@moh.gov.my', true],
    ['ALI@GMAIL.COM', true],
    ['ali@gmail.com.evil.com', false],
    ['ali@yahoo.com', false],
]);
