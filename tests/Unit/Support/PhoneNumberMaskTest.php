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

    public function test_values_below_seven_digits_are_not_personal_data_and_stay_readable(): void
    {
        $this->assertSame('8000', PhoneNumberMask::mask('8000'));
        $this->assertSame('123456', PhoneNumberMask::mask('123456'));
        $this->assertSame('***4567', PhoneNumberMask::mask('1234567'));
    }

    public function test_short_values_that_are_not_a_bare_number_are_masked(): void
    {
        $this->assertSame('+1 234', PhoneNumberMask::mask('+1 234'));
        $this->assertSame('***', PhoneNumberMask::mask('Alice 12'));
        $this->assertSame('***', PhoneNumberMask::mask('sip:1002@pbx.example'));
    }

    public function test_values_without_digits_are_fully_masked(): void
    {
        $this->assertSame('***', PhoneNumberMask::mask('anonymous'));
    }

    public function test_mask_in_text_masks_percent_encoded_separators(): void
    {
        $this->assertSame('n=***0123&m=***0123', PhoneNumberMask::maskInText('n=+1%20202%20555%200123&m=1%2d202%2D555%2D0123'));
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

    public function test_mask_in_text_stays_fast_on_long_encoded_separator_runs(): void
    {
        $text = str_repeat(str_repeat('%20', 5000).'a', 5);

        $start = hrtime(true);
        $masked = PhoneNumberMask::maskInText($text);
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        $this->assertSame($text, $masked);
        $this->assertLessThan(100, $elapsedMs);
    }

    public function test_mask_in_text_keeps_the_text_and_masks_the_number_when_a_byte_is_invalid_utf8(): void
    {
        $this->assertSame('a?b ***0123', PhoneNumberMask::maskInText("a\xffb 5550100123"));
    }

    public function test_mask_in_text_redacts_when_the_regex_engine_fails(): void
    {
        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $this->assertSame('[redacted]', PhoneNumberMask::maskInText('call 5550100123 now'));
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }
    }
}
