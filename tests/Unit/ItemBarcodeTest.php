<?php

namespace Tests\Unit;

use App\Modules\MarketPrices\Support\ItemBarcode;
use PHPUnit\Framework\TestCase;

/**
 * The barcode column is looked up by equality, so what matters is that two prints of
 * one product become one string — and that a camera mis-read does not become a
 * different product's price.
 */
class ItemBarcodeTest extends TestCase
{
    public function test_it_pads_a_code_to_the_gtin_14_form(): void
    {
        $this->assertSame('05901234123457', ItemBarcode::normalize('5901234123457'));
        $this->assertSame('00000096385005', ItemBarcode::normalize('96385005'));
        $this->assertSame('10036000291459', ItemBarcode::normalize('10036000291459'));
    }

    public function test_an_upc_a_and_its_ean_13_twin_become_one_code(): void
    {
        $this->assertSame(
            ItemBarcode::normalize('0614141000012'),
            ItemBarcode::normalize('614141000012'),
            'the same pack prints a 12-digit code in the US and a 13-digit one elsewhere',
        );
    }

    public function test_it_ignores_the_spaces_a_scanner_adds(): void
    {
        $this->assertSame('05901234123457', ItemBarcode::normalize(" 590 1234 123457\n"));
        $this->assertSame('05901234123457', ItemBarcode::normalize('590-1234-123457'));
    }

    public function test_a_wrong_check_digit_is_refused(): void
    {
        // 5901234123457 is a real code; changing one printed digit is the mis-read
        // this guard exists for, because the result would otherwise be another item.
        $this->assertNull(ItemBarcode::normalize('5901234123458'));
        $this->assertNull(ItemBarcode::normalize('5901234123417'));
    }

    public function test_a_value_that_is_not_a_printable_gtin_is_refused(): void
    {
        foreach (['', '   ', '1234567', '123456789', 'atutu://pay/wallet/ABC123', '590123412345X', null] as $value) {
            $this->assertNull(ItemBarcode::normalize($value), 'rejected: '.var_export($value, true));
        }

        // A 12-digit code whose printed check digit has been dropped is the shape a
        // bad camera read takes, and it must not resolve to anything.
        $this->assertNull(ItemBarcode::normalize('061414100001'));
    }

    public function test_the_check_digit_rule_holds_at_every_printed_length(): void
    {
        foreach (['96385005', '614141000012', '5901234123457', '10036000291459'] as $code) {
            $this->assertTrue(ItemBarcode::valid($code), $code);

            // Exactly one digit in the last place makes a body valid, so the next one
            // over can never be a different real code of the same length.
            $wrong = substr($code, 0, -1).(string) (((int) substr($code, -1) + 1) % 10);
            $this->assertFalse(ItemBarcode::valid($wrong), $wrong);
            $this->assertNull(ItemBarcode::normalize($wrong), $wrong);
        }
    }
}
