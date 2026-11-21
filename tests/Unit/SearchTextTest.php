<?php

namespace Tests\Unit;

use App\Modules\Shared\Support\SearchText;
use PHPUnit\Framework\TestCase;

class SearchTextTest extends TestCase
{
    public function test_it_collapses_the_spacing_a_member_cannot_see(): void
    {
        $this->assertSame('a b', SearchText::normalize("  a\u{200B} \u{200D} b "));
    }

    public function test_it_turns_myanmar_line_marks_into_word_breaks(): void
    {
        $this->assertSame('a b', SearchText::normalize("a\u{104A}b\u{104B}"));
    }

    public function test_it_disarms_the_wildcards_a_member_types(): void
    {
        $this->assertSame('%100\\% a\\_b%', SearchText::like('100% a_b'));
    }

    public function test_a_latin_term_never_reaches_the_zawgyi_converter(): void
    {
        $this->assertSame(['coffee'], SearchText::variants('coffee'));
        $this->assertFalse(SearchText::isMyanmar('coffee'));
    }

    public function test_an_empty_term_has_no_variants(): void
    {
        $this->assertSame([], SearchText::variants('   '));
        $this->assertSame('%%', SearchText::like('   '));
    }

    public function test_a_myanmar_term_is_offered_in_both_encodings(): void
    {
        // U+1039 is the sign a Zawgyi document carries where Unicode writes a
        // stacked consonant, so this term needs a second spelling to be findable.
        $term = 'မင်္ဂလာပါ';

        $variants = SearchText::variants($term);

        $this->assertTrue(SearchText::isMyanmar($term));
        $this->assertSame($term, $variants[0], 'The term as typed must always be tried first.');
        $this->assertCount(2, $variants, 'A stacked-consonant term must also be queried as Unicode.');
        $this->assertNotSame($variants[0], $variants[1]);
    }

    public function test_every_variant_becomes_an_escaped_pattern(): void
    {
        $likes = SearchText::likes('မင်္ဂလာပါ');

        $this->assertCount(2, $likes);

        foreach ($likes as $like) {
            $this->assertStringStartsWith('%', $like);
            $this->assertStringEndsWith('%', $like);
        }
    }

    public function test_normalising_twice_changes_nothing(): void
    {
        $once = SearchText::normalize("zero\u{200B}   width\u{104B}");

        $this->assertSame($once, SearchText::normalize($once));
    }
}
