<?php
// This file is part of eportal-mock-lrs.
//
// eportal-mock-lrs is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// eportal-mock-lrs is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with eportal-mock-lrs.  If not, see <http://www.gnu.org/licenses/>.

namespace MockLrs\Tests;

use MockLrs\StatementValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for StatementValidator.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(StatementValidator::class)]
final class StatementValidatorTest extends TestCase {
    /**
     * The six V6 資料8 samples.
     *
     * @return array<string,array{0:string}>
     */
    public static function sample_files(): array {
        $out = [];
        foreach (glob(__DIR__ . '/fixtures/v6-appx8_*.json') as $file) {
            $out[basename($file)] = [$file];
        }
        return $out;
    }

    /**
     * Test: all v6 samples valid.
     */
    #[DataProvider('sample_files')]
    public function test_all_v6_samples_valid(string $file): void {
        $statement = json_decode((string) file_get_contents($file));
        $this->assertSame([], (new StatementValidator(true))->validate($statement));
    }

    /**
     * Test: sample count.
     */
    public function test_sample_count(): void {
        $this->assertCount(6, self::sample_files());
    }

    /**
     * A valid base statement as objects.
     *
     * @return \stdClass
     */
    private static function base(): \stdClass {
        return json_decode('{"actor":{"objectType":"Agent","account":{"homePage":"https://p.example","name":"u-1"}},'
            . '"verb":{"id":"http://adlnet.gov/expapi/verbs/answered"},"object":{"id":"http://x.example/a"}}');
    }

    /**
     * Test: strict actor rejects personal identifiers.
     */
    public function test_strict_actor_rejects_personal_identifiers(): void {
        foreach (['"mbox":"mailto:taro@example.jp"', '"mbox_sha1sum":"0123456789abcdef0123456789abcdef01234567"',
                '"openid":"https://id.example/taro"'] as $ifi) {
            $s = json_decode('{"actor":{' . $ifi . '},"verb":{"id":"http://v.example/x"},"object":{"id":"http://x.example/a"}}');
            $this->assertNotSame([], (new StatementValidator(true))->validate($s), $ifi);
            $this->assertSame([], (new StatementValidator(false))->validate($s), $ifi);
        }
        $s = self::base();
        $s->actor->name = '山田太郎';
        $errors = (new StatementValidator(true))->validate($s);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('actor.name', $errors[0]);
        $this->assertSame([], (new StatementValidator(false))->validate($s));
    }

    /**
     * Invalid statements (JSON) and a fragment of the expected error.
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function invalid(): array {
        $a = '"actor":{"account":{"homePage":"https://p.example","name":"u"}}';
        $v = '"verb":{"id":"http://v.example/x"}';
        $o = '"object":{"id":"http://x.example/a"}';
        return [
            'missing verb' => ["{{$a},{$o}}", "'verb' is required"],
            'unknown key' => ["{{$a},{$v},{$o},\"Verb\":1}", "unknown property 'Verb'"],
            'null value' => ["{{$a},{$v},{$o},\"result\":{\"response\":null}}", 'null is not allowed'],
            'bad uuid' => ["{\"id\":\"nope\",{$a},{$v},{$o}}", 'must be a UUID'],
            'verb not iri' => ["{{$a},\"verb\":{\"id\":\"answered\"},{$o}}", 'must be an IRI'],
            'two ifis' => ['{"actor":{"account":{"homePage":"https://p","name":"u"},"openid":"https://o"},'
                . "{$v},{$o}}", 'exactly one'],
            'score string' => ["{{$a},{$v},{$o},\"result\":{\"score\":{\"raw\":\"5\"}}}", 'must be a number'],
            'scaled range' => ["{{$a},{$v},{$o},\"result\":{\"score\":{\"scaled\":1.5}}}", 'between -1 and 1'],
            'raw above max' => ["{{$a},{$v},{$o},\"result\":{\"score\":{\"raw\":7,\"max\":5}}}", 'above max'],
            'bad duration' => ["{{$a},{$v},{$o},\"result\":{\"duration\":\"5 seconds\"}}", 'ISO 8601 duration'],
            'bad timestamp' => ["{{$a},{$v},{$o},\"timestamp\":\"yesterday\"}", 'ISO 8601 timestamp'],
            'negative zero offset' => ["{{$a},{$v},{$o},\"timestamp\":\"2026-01-01T00:00:00-00:00\"}", '-00:00'],
            'bad version' => ["{{$a},{$v},{$o},\"version\":\"2.0.0\"}", '1.0.x'],
            'void needs ref' => ["{{$a},\"verb\":{\"id\":\"http://adlnet.gov/expapi/verbs/voided\"},{$o}}",
                'StatementRef'],
            'bad interaction' => ["{{$a},{$v},\"object\":{\"id\":\"http://x/a\",\"definition\":"
                . "{\"interactionType\":\"essay\"}}}", 'unknown interaction type'],
            'platform with agent object' => ["{{$a},{$v},\"object\":{\"objectType\":\"Agent\",\"account\":"
                . "{\"homePage\":\"https://p\",\"name\":\"v\"}},\"context\":{\"platform\":\"X\"}}", 'only allowed'],
            'nested substatement' => ["{{$a},{$v},\"object\":{\"objectType\":\"SubStatement\",{$a},{$v},"
                . "\"object\":{\"objectType\":\"SubStatement\",{$a},{$v},{$o}}}}", 'cannot contain'],
            'bad language tag' => ["{{$a},\"verb\":{\"id\":\"http://v/x\",\"display\":{\"no such\":\"x\"}},{$o}}",
                'not a language tag'],
            'extension key not iri' => ["{{$a},{$v},{$o},\"context\":{\"extensions\":{\"plain\":1}}}", 'must be an IRI'],
        ];
    }

    /**
     * Test: invalid.
     */
    #[DataProvider('invalid')]
    public function test_invalid(string $json, string $fragment): void {
        $statement = json_decode($json);
        $this->assertNotNull($statement, 'test JSON is well-formed');
        $errors = (new StatementValidator(true))->validate($statement);
        $this->assertNotSame([], $errors);
        $this->assertStringContainsString($fragment, implode("\n", $errors));
    }

    /**
     * Test: null allowed inside extensions and voiding valid.
     */
    public function test_null_allowed_inside_extensions_and_voiding_valid(): void {
        $s = self::base();
        $s->result = json_decode('{"extensions":{"http://e.example/x":null}}');
        $this->assertSame([], (new StatementValidator(true))->validate($s));
        $void = json_decode('{"actor":{"account":{"homePage":"https://p","name":"u"}},'
            . '"verb":{"id":"http://adlnet.gov/expapi/verbs/voided"},'
            . '"object":{"objectType":"StatementRef","id":"b2d52f2c-cc4d-42d0-bd9e-78329b1ee00f"}}');
        $this->assertSame([], (new StatementValidator(true))->validate($void));
    }

    /**
     * Test: helpers.
     */
    public function test_helpers(): void {
        $this->assertTrue(StatementValidator::is_duration('PT1.8S'));
        $this->assertTrue(StatementValidator::is_duration('P1DT2H'));
        $this->assertFalse(StatementValidator::is_duration('PT'));
        $this->assertTrue(StatementValidator::is_language_tag('ja-jp'));
        $this->assertTrue(StatementValidator::is_iri('https://example.platform.jp '));
        $this->assertFalse(StatementValidator::is_iri('example.platform.jp'));
        $this->assertSame(1780275600000000, StatementValidator::parse_timestamp('2026-06-01T01:00:00.000+00:00'));
    }
}
