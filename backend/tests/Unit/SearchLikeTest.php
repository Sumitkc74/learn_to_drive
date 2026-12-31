<?php

namespace Tests\Unit;

use App\Support\SearchLike;
use PHPUnit\Framework\TestCase;

class SearchLikeTest extends TestCase
{
    public function test_pattern_wraps_a_plain_term_as_contains(): void
    {
        $this->assertSame('%parking%', SearchLike::pattern('parking'));
        $this->assertSame('%%', SearchLike::pattern(''));
    }

    public function test_pattern_escapes_like_wildcards_and_the_escape_character(): void
    {
        // The term's own % and _ must match literally, not as
        // wildcards, and a backslash in the term must not escape the
        // character after it. Pairs with ESCAPE '\' at the call site.
        $this->assertSame('%100\%%', SearchLike::pattern('100%'));
        $this->assertSame('%a\_b%', SearchLike::pattern('a_b'));
        $this->assertSame('%a\\\\b%', SearchLike::pattern('a\\b'));
        $this->assertSame('%\%\_\\\\%', SearchLike::pattern('%_\\'));
    }
}
