<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\PhoneNumberMask;
use PHPUnit\Framework\TestCase;

class PhoneNumberMaskTest extends TestCase
{
    public function test_keeps_only_the_last_four_digits(): void
    {
        $this->assertSame('***0123', PhoneNumberMask::mask('+15550100123'));
    }

    public function test_short_values_are_fully_masked(): void
    {
        $this->assertSame('***', PhoneNumberMask::mask('8000'));
        $this->assertSame('***', PhoneNumberMask::mask('12'));
    }

    public function test_null_and_empty_pass_through(): void
    {
        $this->assertNull(PhoneNumberMask::mask(null));
        $this->assertSame('', PhoneNumberMask::mask(''));
    }

    public function test_mask_in_text_masks_each_long_digit_run_and_keeps_extensions(): void
    {
        $text = '<Dial callerId="+15550100123">sip:+442071234567@x.io</Dial> ext 8000';

        $this->assertSame(
            '<Dial callerId="***0123">sip:***4567@x.io</Dial> ext 8000',
            PhoneNumberMask::maskInText($text)
        );
    }

    public function test_mask_in_text_masks_numbers_with_separators(): void
    {
        $this->assertSame('a ***0123 b ***0123', PhoneNumberMask::maskInText('a +1 555 010 0123 b (555) 010-0123'));
    }

    public function test_mask_accepts_non_strings(): void
    {
        $this->assertSame('***0123', PhoneNumberMask::mask(15550100123));
        $this->assertSame('[redacted]', PhoneNumberMask::mask(['x']));
    }

    public function test_mask_in_text_redacts_when_the_regex_engine_fails(): void
    {
        $this->assertSame('[redacted]', PhoneNumberMask::maskInText("\xff"));
    }
}
