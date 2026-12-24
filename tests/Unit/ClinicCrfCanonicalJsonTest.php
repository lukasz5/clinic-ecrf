<?php

namespace Tests\Unit;

use App\Services\Crf\ClinicCrfCanonicalJson;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ClinicCrfCanonicalJsonTest extends TestCase
{
    #[Test]
    public function it_matches_the_typescript_transport_vector_for_numbers_and_numeric_object_keys(): void
    {
        $document = json_decode(
            '{"tiny":1e-7,"negative_zero":-0,"decimal":0.1,"safe":9007199254740991,"terminology":{"10":"ten","2":"two","a":"letter"}}',
            false,
            128,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame(
            '["object",[["decimal",["number","3fb999999999999a"]],["negative_zero",["number","0000000000000000"]],["safe",["number","433fffffffffffff"]],["terminology",["object",[["10",["string","ten"]],["2",["string","two"]],["a",["string","letter"]]]]],["tiny",["number","3e7ad7f29abcaf48"]]]]',
            ClinicCrfCanonicalJson::encode($document),
        );
    }

    #[Test]
    public function it_sorts_unicode_keys_like_javascript_utf16_code_units(): void
    {
        $document = json_decode('{"terminology":{"𐀀":"astral","":"bmp"}}', false, 128, JSON_THROW_ON_ERROR);

        $this->assertSame(
            '["object",[["terminology",["object",[["𐀀",["string","astral"]],["",["string","bmp"]]]]]]]',
            ClinicCrfCanonicalJson::encode($document),
        );
    }

    #[Test]
    public function it_preserves_unicode_line_separators_like_javascript_json_stringify(): void
    {
        $document = json_decode('{"line":"a\u2028b\u2029c"}', false, 128, JSON_THROW_ON_ERROR);

        $this->assertSame(
            "[\"object\",[[\"line\",[\"string\",\"a\u{2028}b\u{2029}c\"]]]]",
            ClinicCrfCanonicalJson::encode($document),
        );
    }
}
