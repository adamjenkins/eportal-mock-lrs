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

use MockLrs\App;
use MockLrs\ForbiddenController;
use MockLrs\QueryFilter;
use MockLrs\StatementsController;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the statements resource, filters, paging, voiding and the forbidden resources.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(StatementsController::class)]
#[CoversClass(QueryFilter::class)]
#[CoversClass(ForbiddenController::class)]
#[CoversClass(App::class)]
final class StatementsControllerTest extends LrsTestCase {
    /** Ids used in the tests. */
    private const A = '11111111-1111-4111-8111-111111111111';
    private const B = '22222222-2222-4222-8222-222222222222';
    private const C = '33333333-3333-4333-8333-333333333333';

    /**
     * Stored statements via the inspection endpoint.
     *
     * @return array<int,array<string,mixed>>
     */
    private function dump(): array {
        return $this->call('GET', '/_mock/statements', '', '', [], false)->data();
    }

    /**
     * Test: about needs no auth.
     */
    public function test_about_needs_no_auth(): void {
        $r = $this->call('GET', '/xapi/about', '', '', [], false);
        $this->assertSame(200, $r->status);
        $this->assertSame(['version' => ['1.0.3']], $r->data());
        $this->assertSame('1.0.3', $r->header('X-Experience-API-Version'));
    }

    /**
     * Test: version header required.
     */
    public function test_version_header_required(): void {
        $r = $this->call('GET', '/xapi/statements', '', '', ['X-Experience-API-Version' => '']);
        $this->assertSame(400, $r->status);
        $r = $this->call('GET', '/xapi/statements', '', '', ['X-Experience-API-Version' => '1.1.0']);
        $this->assertSame(400, $r->status);
        $r = $this->call('GET', '/xapi/statements', '', '', ['X-Experience-API-Version' => '1.0']);
        $this->assertSame(200, $r->status);
    }

    /**
     * Test: put identical is 204 different is 409.
     */
    public function test_put_identical_is_204_different_is_409(): void {
        $s = self::statement(self::A);
        $this->assertSame(204, $this->call('PUT', '/xapi/statements', 'statementId=' . self::A, $s)->status);
        // Same content; immutability exceptions (timestamp, verb display) ignored.
        $same = $s;
        $same['timestamp'] = '2026-06-01T10:00:00.000+09:00';
        $same['verb']['display'] = ['ja' => '解答した'];
        $this->assertSame(204, $this->call('PUT', '/xapi/statements', 'statementId=' . self::A, $same)->status);
        $different = $s;
        $different['verb']['id'] = 'http://adlnet.gov/expapi/verbs/completed';
        $r = $this->call('PUT', '/xapi/statements', 'statementId=' . self::A, $different);
        $this->assertSame(409, $r->status);
        $this->assertCount(1, $this->dump());
    }

    /**
     * Test: put rules.
     */
    public function test_put_rules(): void {
        $this->assertSame(400, $this->call('PUT', '/xapi/statements', '', self::statement(self::A))->status);
        $this->assertSame(400, $this->call('PUT', '/xapi/statements', 'statementId=' . self::B,
            self::statement(self::A))->status, 'body id differs from statementId');
        $this->assertSame(400, $this->call('PUT', '/xapi/statements', 'statementId=' . self::A,
            json_encode(self::statement(self::A)), ['Content-Type' => 'text/plain'])->status);
        $nobodyid = self::statement(self::A);
        unset($nobodyid['id']);
        $this->assertSame(204, $this->call('PUT', '/xapi/statements', 'statementId=' . self::A, $nobodyid)->status);
    }

    /**
     * Test: post samples and get by id.
     */
    public function test_post_samples_and_get_by_id(): void {
        $samples = array_values(self::samples());
        $r = $this->call('POST', '/xapi/statements', '', $samples);
        $this->assertSame(200, $r->status, $r->body);
        $this->assertSame(array_map(fn($s) => $s->id, $samples), $r->data());

        $r = $this->call('GET', '/xapi/statements', 'statementId=' . $samples[0]->id);
        $this->assertSame(200, $r->status);
        $got = $r->data();
        $this->assertSame($samples[0]->id, $got['id']);
        $this->assertArrayHasKey('stored', $got);
        $this->assertSame('moodle', $got['authority']['account']['name']);
        $this->assertNotNull($r->header('Last-Modified'));
        $this->assertNotNull($r->header('X-Experience-API-Consistent-Through'));
        $this->assertSame(404, $this->call('GET', '/xapi/statements', 'statementId=' . self::C)->status);
    }

    /**
     * Test: post assigns missing id.
     */
    public function test_post_assigns_missing_id(): void {
        $s = self::statement(self::A);
        unset($s['id']);
        $r = $this->call('POST', '/xapi/statements', '', $s);
        $this->assertSame(200, $r->status);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $r->data()[0]);
    }

    /**
     * Test: batch is all or nothing.
     */
    public function test_batch_is_all_or_nothing(): void {
        $bad = self::statement(self::B);
        $bad['actor'] = ['mbox' => 'mailto:taro@example.jp'];
        $r = $this->call('POST', '/xapi/statements', '', [self::statement(self::A), $bad]);
        $this->assertSame(400, $r->status);
        $this->assertSame([], $this->dump(), 'nothing stored when one statement is invalid');

        $r = $this->call('POST', '/xapi/statements', '', [self::statement(self::A), self::statement(self::A)]);
        $this->assertSame(400, $r->status, 'duplicate id inside a batch');
        $this->assertSame([], $this->dump());

        // A conflict with a stored statement also rolls back the rest of the batch.
        $this->call('POST', '/xapi/statements', '', self::statement(self::C));
        $conflict = self::statement(self::C, '99999999-9999-4999-8999-999999999999');
        $r = $this->call('POST', '/xapi/statements', '', [self::statement(self::A), $conflict]);
        $this->assertSame(409, $r->status);
        $this->assertCount(1, $this->dump());
    }

    /**
     * Test: strict actor rejects mbox.
     */
    public function test_strict_actor_rejects_mbox(): void {
        $s = self::statement(self::A);
        $s['actor'] = ['objectType' => 'Agent', 'mbox' => 'mailto:hanako@example.jp'];
        $r = $this->call('POST', '/xapi/statements', '', $s);
        $this->assertSame(400, $r->status);
        $this->assertStringContainsString('strict_actor', $r->body);
    }

    /**
     * Test: voiding.
     */
    public function test_voiding(): void {
        $this->call('POST', '/xapi/statements', '', self::statement(self::A));
        $void = self::statement(self::B, '1fcdd088-66fc-41ec-b362-ebfd340b9cee', [
            'verb' => ['id' => 'http://adlnet.gov/expapi/verbs/voided'],
            'object' => ['objectType' => 'StatementRef', 'id' => self::A],
        ]);
        $this->assertSame(200, $this->call('POST', '/xapi/statements', '', $void)->status);
        $this->assertSame(404, $this->call('GET', '/xapi/statements', 'statementId=' . self::A)->status);
        $this->assertSame(200, $this->call('GET', '/xapi/statements', 'voidedStatementId=' . self::A)->status);
        $this->assertSame(404, $this->call('GET', '/xapi/statements', 'voidedStatementId=' . self::B)->status);
        $ids = array_column($this->call('GET', '/xapi/statements')->data()['statements'], 'id');
        $this->assertSame([self::B], $ids, 'voided statement hidden, voiding statement listed');
        // A voiding statement cannot be voided.
        $again = self::statement(self::C, '1fcdd088-66fc-41ec-b362-ebfd340b9cee', [
            'verb' => ['id' => 'http://adlnet.gov/expapi/verbs/voided'],
            'object' => ['objectType' => 'StatementRef', 'id' => self::B],
        ]);
        $this->assertSame(400, $this->call('POST', '/xapi/statements', '', $again)->status);
    }

    /**
     * Test: filters agent verb activity category since.
     */
    public function test_filters_agent_verb_activity_category_since(): void {
        $category = ['category' => [
            ['id' => 'http://id.tincanapi.com/activity/lrp/eportal/0.1', 'definition' => ['type' =>
                'http://id.tincanapi.com/activitytype/source']],
        ]];
        $one = self::statement(self::A, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            ['context' => ['contextActivities' => $category]]);
        $two = self::statement(self::B, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            ['verb' => ['id' => 'http://adlnet.gov/expapi/verbs/completed']]);
        $three = self::statement(self::C, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        $three['actor']['account']['homePage'] = 'https://other.example.jp';
        foreach ([$one, $two, $three] as $s) {
            $this->assertSame(200, $this->call('POST', '/xapi/statements', '', $s)->status);
            usleep(2000);
        }
        $ids = fn(string $q) => array_column($this->call('GET', '/xapi/statements', $q)->data()['statements'], 'id');

        // V6 p.100-101: account.name alone, account.homePage alone, or both.
        $byname = 'agent=' . rawurlencode('{"account":{"name":"aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa"}}');
        $this->assertEqualsCanonicalizing([self::A, self::C], $ids($byname));
        $byhome = 'agent=' . rawurlencode('{"account":{"homePage":"https://example.platform.jp"}}');
        $this->assertEqualsCanonicalizing([self::A, self::B], $ids($byhome));
        $both = 'agent=' . rawurlencode('{"account":{"homePage":"https://example.platform.jp",'
            . '"name":"aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa"}}');
        $this->assertSame([self::A], $ids($both));

        $this->assertSame([self::B], $ids('verb=' . rawurlencode('http://adlnet.gov/expapi/verbs/completed')));
        $this->assertCount(3, $ids('activity=' . rawurlencode('http://cbt.mock.local/tao.rdf#i0001')));
        $this->assertSame([self::A], $ids('categoryId=' . rawurlencode('http://id.tincanapi.com/activity/lrp/eportal/0.1')));
        $this->assertSame([self::A], $ids('categoryType=' . rawurlencode('http://id.tincanapi.com/activitytype/source')));

        // since is exclusive on stored; until inclusive.
        $stored = array_column(array_column($this->dump(), 'statement'), 'stored');
        $this->assertEqualsCanonicalizing([self::B, self::C], $ids('since=' . rawurlencode($stored[0])));
        $this->assertEqualsCanonicalizing([self::A], $ids('until=' . rawurlencode($stored[0])));
        // Default order: newest first; ascending=true reverses.
        $this->assertSame([self::C, self::B, self::A], $ids(''));
        $this->assertSame([self::A, self::B, self::C], $ids('ascending=true'));
    }

    /**
     * Test: more paging is relative and pinned.
     */
    public function test_more_paging_is_relative_and_pinned(): void {
        $batch = [];
        for ($i = 1; $i <= 7; $i++) {
            $batch[] = self::statement(sprintf('%08d-0000-4000-8000-000000000000', $i));
        }
        $this->call('POST', '/xapi/statements', '', $batch);
        $seen = [];
        $r = $this->call('GET', '/xapi/statements', 'ascending=true');
        $pages = 0;
        while (true) {
            $pages++;
            $data = $r->data();
            $seen = array_merge($seen, array_column($data['statements'], 'id'));
            if ($data['more'] === '') {
                break;
            }
            $this->assertStringStartsWith('/xapi/statements?more=', $data['more']);
            if ($pages === 1) {
                // Inserted after the first page: must not appear in this result set.
                $this->call('POST', '/xapi/statements', '', self::statement(self::A));
            }
            $query = substr($data['more'], strlen('/xapi/statements?'));
            $r = $this->call('GET', '/xapi/statements', $query);
            $this->assertSame(200, $r->status);
            $this->assertLessThan(10, $pages);
        }
        $this->assertSame(3, $pages, 'page_size 3 → 3 + 3 + 1');
        $this->assertSame(array_column($batch, 'id'), $seen);
        $this->assertSame(400, $this->call('GET', '/xapi/statements', 'more=garbage')->status);
    }

    /**
     * Test: limit and parameter rules.
     */
    public function test_limit_and_parameter_rules(): void {
        $this->call('POST', '/xapi/statements', '', [self::statement(self::A), self::statement(self::B)]);
        $this->assertCount(1, $this->call('GET', '/xapi/statements', 'limit=1')->data()['statements']);
        $this->assertSame(400, $this->call('GET', '/xapi/statements', 'Limit=1')->status, 'case-sensitive names');
        $this->assertSame(400, $this->call('GET', '/xapi/statements', 'foo=1')->status);
        $this->assertSame(400, $this->call('GET', '/xapi/statements', 'statementId=' . self::A . '&limit=1')->status);
        $this->assertSame(400, $this->call('GET', '/xapi/statements',
            'statementId=' . self::A . '&voidedStatementId=' . self::B)->status);
        $this->assertSame(400, $this->call('GET', '/xapi/statements', 'limit=1&limit=2')->status);
        $this->assertSame(400, $this->call('GET', '/xapi/statements', 'since=yesterday')->status);
        $this->assertSame(200, $this->call('GET', '/xapi/statements', 'statementId=' . self::A . '&format=ids')->status);
    }

    /**
     * Test: formats.
     */
    public function test_formats(): void {
        $s = self::statement(self::A, '1fcdd088-66fc-41ec-b362-ebfd340b9cee', [
            'object' => ['objectType' => 'Activity', 'id' => 'http://cbt.mock.local/tao.rdf#i0001',
                'definition' => ['name' => ['en' => 'Test', 'ja-jp' => 'テスト']]],
        ]);
        $this->call('POST', '/xapi/statements', '', $s);
        $ids = $this->call('GET', '/xapi/statements', 'statementId=' . self::A . '&format=ids')->data();
        $this->assertArrayNotHasKey('definition', $ids['object']);
        $this->assertArrayNotHasKey('display', $ids['verb']);
        $canonical = $this->call('GET', '/xapi/statements', 'statementId=' . self::A . '&format=canonical', '',
            ['Accept-Language' => 'ja'])->data();
        $this->assertSame(['ja-jp' => 'テスト'], $canonical['object']['definition']['name']);
    }

    /**
     * Test: head has headers no body.
     */
    public function test_head_has_headers_no_body(): void {
        $r = $this->call('HEAD', '/xapi/statements');
        $this->assertSame(200, $r->status);
        $this->assertSame('', $r->body);
        $this->assertNotNull($r->header('X-Experience-API-Consistent-Through'));
    }

    /**
     * Test: forbidden resources.
     */
    public function test_forbidden_resources(): void {
        foreach (ForbiddenController::PATHS as $path) {
            foreach (['GET', 'PUT', 'POST', 'DELETE'] as $method) {
                foreach ([true, false] as $auth) {
                    $r = $this->call($method, $path, 'activityId=http%3A%2F%2Fx', '{}', [], $auth);
                    $this->assertSame(403, $r->status, "{$method} {$path}");
                    $this->assertSame(['error' => ForbiddenController::MESSAGE], $r->data());
                }
            }
        }
        $this->assertSame(404, $this->call('GET', '/xapi/nothing')->status);
    }

    /**
     * Test: reset.
     */
    public function test_reset(): void {
        $this->call('POST', '/xapi/statements', '', self::statement(self::A));
        $this->assertSame(204, $this->call('POST', '/_mock/reset', '', '', [], false)->status);
        $this->assertSame([], $this->dump());
    }
}
