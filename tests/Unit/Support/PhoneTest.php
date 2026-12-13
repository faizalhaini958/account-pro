<?php

namespace Tests\Unit\Support;

use App\Support\Phone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** E0-02 */
class PhoneTest extends TestCase
{
    public static function numbers(): array
    {
        return [
            'KL landline' => ['03-1234 5678', '+60312345678'],
            'mobile' => ['012-345 6789', '+60123456789'],
            '011 mobile' => ['011-1234 5678', '+601112345678'],
            'already E.164' => ['+60123456789', '+60123456789'],
            'country code without plus' => ['60 12 345 6789', '+60123456789'],
            'brackets' => ['(03) 1234-5678', '+60312345678'],
            'Singapore' => ['+65 6123 4567', '+6561234567'],
            '00 prefix' => ['0065 6123 4567', '+6561234567'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numbers_become_e164(string $input, string $expected): void
    {
        $this->assertSame($expected, Phone::toE164($input));
    }

    public function test_unreadable_numbers_give_null(): void
    {
        foreach ([null, '', '  ', '12345', '3-1234 5678', 'call me', '+60 0312345678', '+60 12'] as $input) {
            $this->assertNull(Phone::toE164($input), var_export($input, true));
        }
    }
}
