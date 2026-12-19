<?php

namespace Tests\Unit;

use App\Modules\EBooks\Support\MyanmarAlphabet;
use PHPUnit\Framework\TestCase;

/**
 * The author index promises Myanmar ordering, which no database collation gives: MySQL sorts
 * the whole script after Latin, and the block's codepoints are not the order a reader recites.
 * So the order lives here, and these are the claims the shelves depend on.
 */
class MyanmarAlphabetTest extends TestCase
{
    public function test_a_name_is_filed_under_the_letter_it_opens_with(): void
    {
        $this->assertSame('က', MyanmarAlphabet::initial('ကျော်သူ'));
        $this->assertSame('န', MyanmarAlphabet::initial('နဂါး'));
        $this->assertSame('ဝ', MyanmarAlphabet::initial('ဝင်း'));
    }

    /**
     * The letters past U+101D are the ones a codepoint-range check loses: သ ဟ အ and the
     * independent vowels are ordinary ways to begin a byline, and ဦးပုည is the example the
     * feature is named after.
     */
    public function test_the_tail_of_the_consonant_block_and_the_independent_vowels_stay_native(): void
    {
        $this->assertSame('သ', MyanmarAlphabet::initial('သုဇာ'));
        $this->assertSame('ဟ', MyanmarAlphabet::initial('ဟန်လင်'));
        $this->assertSame('အ', MyanmarAlphabet::initial('အောင်သာ'));
        $this->assertSame('ဦ', MyanmarAlphabet::initial('ဦးပုည'));
        $this->assertSame('ဧ', MyanmarAlphabet::initial('ဧ'));
        $this->assertSame('ဩ', MyanmarAlphabet::initial('ဩဂါ'));
    }

    public function test_latin_names_keep_their_capital_and_nothing_else_lands_in_a_letter(): void
    {
        $this->assertSame('M', MyanmarAlphabet::initial('Mya Tan'));
        $this->assertSame('T', MyanmarAlphabet::initial('tin ko'));
        $this->assertSame(MyanmarAlphabet::OTHER, MyanmarAlphabet::initial('12 မြို့'));
        $this->assertSame(MyanmarAlphabet::OTHER, MyanmarAlphabet::initial(''));
        $this->assertSame(MyanmarAlphabet::OTHER, MyanmarAlphabet::initial(null));
    }

    /**
     * A copied byline arrives with quotes, brackets and zero-width joiners in front of it, and
     * the joiners are what silently break first-letter detection when they survive the paste.
     */
    public function test_punctuation_and_invisible_joiners_in_front_of_a_name_are_stepped_over(): void
    {
        $this->assertSame('အ', MyanmarAlphabet::initial('  "အောင်သာ"'));
        $this->assertSame('က', MyanmarAlphabet::initial("\u{FEFF}ကျော်သူ"));
        $this->assertSame('မ', MyanmarAlphabet::initial('“မခင်”'));
    }

    public function test_groups_come_out_in_recitation_order_then_latin_then_the_rest(): void
    {
        $groups = MyanmarAlphabet::group([
            'ဦးပုည', 'Zawgyi Fan', '12 မြို့', 'အောင်သာ', 'Mya Tan', 'ကျော်သူ', 'သုဇာ', 'ခင်အေး',
        ]);

        $this->assertSame(
            ['က', 'ခ', 'သ', 'အ', 'ဦ', 'M', 'Z', MyanmarAlphabet::OTHER],
            array_keys($groups),
            'the recited alphabet, not the codepoints, decides the headings',
        );
    }

    public function test_names_inside_a_group_are_ordered_by_the_folded_spelling(): void
    {
        $groups = MyanmarAlphabet::group(['ကMA', 'ကာ', 'က']);

        // The two spellings of the same word tie and keep the order they arrived in; the one
        // with Latin letters trailing it is a different word and sorts after them.
        $this->assertSame(['ကာ', 'က', 'ကMA'], $groups['က']);
    }

    public function test_spacings_that_a_reader_reads_as_one_word_compare_equal(): void
    {
        $this->assertSame(MyanmarAlphabet::normalize('က'), MyanmarAlphabet::normalize('ကာ'));
        $this->assertSame(0, MyanmarAlphabet::compare('ကာ', 'က'));
        $this->assertSame('mya tan', MyanmarAlphabet::normalize('  Mya   TAN '));
    }

    public function test_sorting_rows_leaves_an_already_ordered_run_untouched(): void
    {
        $rows = [
            ['name' => 'ကျော်သူ'],
            ['name' => 'နဂါး'],
            ['name' => 'ဦးပုည'],
            ['name' => 'Mya Tan'],
            ['name' => '12 မြို့'],
        ];

        $this->assertSame(
            ['ကျော်သူ', 'နဂါး', 'ဦးပုည', 'Mya Tan', '12 မြို့'],
            array_column(MyanmarAlphabet::sortRows($rows, fn (array $row): string => $row['name']), 'name'),
        );
    }
}
