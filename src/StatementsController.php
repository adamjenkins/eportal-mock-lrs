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

namespace MockLrs;

use DateTimeImmutable;
use DateTimeZone;
use MockLrs\Http\HttpError;
use MockLrs\Http\Request;
use MockLrs\Http\Response;
use stdClass;

/**
 * The Statement Resource (xAPI 1.0.3 Communication §2.1): PUT, POST, GET, HEAD.
 *
 * - PUT `?statementId=` stores one statement, 204. The same id with an equivalent body → 204;
 *   a different body → 409 (§2.1.1, Data §2.3.1 immutability exceptions ignored).
 * - POST stores one statement or an array, 200 with the ids in order. Any invalid statement,
 *   any conflict or a duplicate id inside the batch rejects the **whole** batch (§3.2).
 * - Voiding (`http://adlnet.gov/expapi/verbs/voided` + StatementRef) marks the target voided;
 *   a voiding statement cannot itself be voided (400). A missing target is accepted.
 * - GET by `statementId` / `voidedStatementId`, or a filtered StatementResult with a relative
 *   `more` IRL `/xapi/statements?more=<token>` (the token pins the result set, so later inserts
 *   do not shift pages). Default order is newest `stored` first.
 * - `X-Experience-API-Consistent-Through` on every response; `Last-Modified` on single GETs.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class StatementsController {
    /**
     * Constructor.
     *
     * @param array<string,mixed> $config
     * @param Store $store
     * @param StatementValidator $validator
     */
    public function __construct(private array $config, private Store $store, private StatementValidator $validator) {
    }

    /**
     * Headers every statements response carries.
     *
     * @return array<string,string>
     */
    private function headers(): array {
        return [
            'X-Experience-API-Version' => '1.0.3',
            'X-Experience-API-Consistent-Through' => self::now()['iso'],
        ];
    }

    /**
     * Current time as ISO 8601 (ms, UTC) and microseconds.
     *
     * @return array{iso:string,us:int}
     */
    private static function now(): array {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        // Microseconds are truncated to the milliseconds of the ISO string, so that a client
        // passing a returned `stored` value back as `since` gets exact exclusive semantics.
        return ['iso' => $now->format('Y-m-d\TH:i:s.v\Z'), 'us' => (int) $now->format('Uv') * 1000];
    }

    /**
     * Decode a JSON request body (objects as stdClass).
     *
     * @param Request $request
     * @return mixed
     */
    private function decode_body(Request $request): mixed {
        if (strlen($request->body) > $this->config['max_body_bytes']) {
            throw new HttpError(413, 'request body too large');
        }
        $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
        if ($type === 'multipart/mixed') {
            throw new HttpError(400, 'attachments (multipart/mixed) are not supported by this stub');
        }
        if ($type !== 'application/json') {
            throw new HttpError(400, 'Content-Type must be application/json');
        }
        try {
            return json_decode($request->body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new HttpError(400, 'body is not valid JSON: ' . $e->getMessage());
        }
    }

    /**
     * Strip the immutability exceptions so two versions of a statement can be compared
     * (Data §2.3.1): id, authority, stored, timestamp, version, verb display, activity
     * definitions, group member order and JSON key order.
     *
     * @param mixed $statement Decoded as objects or arrays.
     * @return string Comparable JSON.
     */
    public static function comparable(mixed $statement): string {
        $s = json_decode(json_encode($statement, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true);
        unset($s['id'], $s['authority'], $s['stored'], $s['timestamp'], $s['version']);
        $strip = function (array $node) use (&$strip): array {
            unset($node['verb']['display']);
            if (isset($node['object']) && ($node['object']['objectType'] ?? 'Activity') === 'Activity') {
                unset($node['object']['definition']);
            }
            if (($node['object']['objectType'] ?? '') === 'SubStatement') {
                unset($node['object']['timestamp']);
                $node['object'] = $strip($node['object']);
            }
            foreach ($node['context']['contextActivities'] ?? [] as $key => $list) {
                $list = array_is_list($list) ? $list : [$list];
                foreach ($list as $i => $activity) {
                    unset($list[$i]['definition']);
                }
                usort($list, fn($a, $b) => strcmp($a['id'] ?? '', $b['id'] ?? ''));
                $node['context']['contextActivities'][$key] = $list;
            }
            foreach (['actor', 'object'] as $who) {
                if (isset($node[$who]['member']) && is_array($node[$who]['member'])) {
                    usort($node[$who]['member'], fn($a, $b) => strcmp(json_encode($a), json_encode($b)));
                }
            }
            if (isset($node['context']['team']['member']) && is_array($node['context']['team']['member'])) {
                usort($node['context']['team']['member'], fn($a, $b) => strcmp(json_encode($a), json_encode($b)));
            }
            return $node;
        };
        $s = $strip($s);
        $ksort = function (mixed $v) use (&$ksort): mixed {
            if (!is_array($v)) {
                return $v;
            }
            if (!array_is_list($v)) {
                ksort($v);
            }
            return array_map($ksort, $v);
        };
        return json_encode($ksort($s), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Validate, then store a list of statements atomically.
     *
     * @param array<int,stdClass> $statements
     * @param array{type:string,name:string,scopes:array<int,string>} $principal
     * @return array<int,string> Stored (or already-present equivalent) statement ids, in order.
     */
    private function store_all(array $statements, array $principal): array {
        $errors = [];
        $ids = [];
        foreach ($statements as $i => $s) {
            foreach ($this->validator->validate($s) as $error) {
                $errors[] = (count($statements) > 1 ? "[{$i}] " : '') . $error;
            }
            if ($s instanceof stdClass) {
                if (!isset($s->id)) {
                    $s->id = self::uuid4();
                }
                $id = is_string($s->id) ? strtolower($s->id) : '';
                if (isset($ids[$id])) {
                    $errors[] = "[{$i}] duplicate statement id {$id} in the batch";
                }
                $ids[$id] = true;
            }
        }
        if ($errors) {
            throw new HttpError(400, 'invalid statement', [], $errors);
        }
        return $this->store->transaction(function () use ($statements, $principal): array {
            $out = [];
            foreach ($statements as $s) {
                $id = strtolower($s->id);
                $existing = $this->store->get($id);
                if ($existing !== null) {
                    if (self::comparable(json_decode($existing['json'])) !== self::comparable($s)) {
                        throw new HttpError(409, "statement {$id} already exists with different content");
                    }
                    $out[] = $id;
                    continue;
                }
                $voidtarget = null;
                if (($s->verb->id ?? null) === StatementValidator::VOIDED) {
                    $voidtarget = strtolower($s->object->id);
                    $target = $this->store->get($voidtarget);
                    if ($target !== null) {
                        $t = json_decode($target['json']);
                        if (($t->verb->id ?? null) === StatementValidator::VOIDED) {
                            throw new HttpError(400, 'a voiding statement cannot be voided');
                        }
                    }
                }
                $now = self::now();
                $s->id = $id;
                $s->stored = $now['iso'];
                $s->timestamp ??= $now['iso'];
                $s->version ??= '1.0.0';
                $s->authority = (object) [
                    'objectType' => 'Agent',
                    'account' => (object) ['homePage' => $this->config['base_url'], 'name' => $principal['name']],
                ];
                $this->store->insert($id, json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), $now['iso'], $now['us']);
                if ($voidtarget !== null) {
                    $this->store->void($voidtarget);
                }
                $out[] = $id;
            }
            return $out;
        });
    }

    /**
     * PUT /xapi/statements?statementId=…
     *
     * @param Request $request
     * @param array{type:string,name:string,scopes:array<int,string>} $principal
     * @return Response
     */
    public function put(Request $request, array $principal): Response {
        $params = $request->query();
        if (array_diff(array_keys($params), ['statementId'])) {
            throw new HttpError(400, 'PUT accepts only the statementId parameter');
        }
        if (!isset($params['statementId']) || !StatementValidator::is_uuid($params['statementId'])) {
            throw new HttpError(400, 'statementId is required and must be a UUID');
        }
        $statement = $this->decode_body($request);
        if (!$statement instanceof stdClass) {
            throw new HttpError(400, 'PUT takes a single statement object');
        }
        if (isset($statement->id) && (!is_string($statement->id)
                || strtolower($statement->id) !== strtolower($params['statementId']))) {
            throw new HttpError(400, 'statement id does not match statementId');
        }
        $statement->id = strtolower($params['statementId']);
        $this->store_all([$statement], $principal);
        return new Response(204, $this->headers());
    }

    /**
     * POST /xapi/statements
     *
     * @param Request $request
     * @param array{type:string,name:string,scopes:array<int,string>} $principal
     * @return Response
     */
    public function post(Request $request, array $principal): Response {
        if ($request->querylist) {
            throw new HttpError(400, 'POST takes no query parameters (alternate request syntax is not supported)');
        }
        $body = $this->decode_body($request);
        $statements = is_array($body) ? $body : [$body];
        if (!$statements) {
            throw new HttpError(400, 'empty batch');
        }
        $ids = $this->store_all($statements, $principal);
        return Response::json(200, $ids, $this->headers());
    }

    /**
     * GET or HEAD /xapi/statements
     *
     * @param Request $request
     * @return Response
     */
    public function get(Request $request): Response {
        $dups = $request->duplicate_query_names();
        if ($dups) {
            throw new HttpError(400, 'duplicate parameter(s): ' . implode(', ', $dups));
        }
        $params = $request->query();
        $languages = self::languages($request->header('Accept-Language'));
        if (isset($params['more'])) {
            if (count($params) > 1) {
                throw new HttpError(400, 'more cannot be combined with other parameters');
            }
            $cursor = self::decode_cursor($params['more']);
            $filters = QueryFilter::parse($cursor['p'], (int) $this->config['page_size']);
            return $this->result($filters, $cursor['p'], $cursor['max'], $cursor['after'], $languages);
        }
        $filters = QueryFilter::parse($params, (int) $this->config['page_size']);
        if ($filters['statementId'] !== null || $filters['voidedStatementId'] !== null) {
            $wantvoided = $filters['voidedStatementId'] !== null;
            $row = $this->store->get($wantvoided ? $filters['voidedStatementId'] : $filters['statementId']);
            if ($row === null || (bool) $row['voided'] !== $wantvoided) {
                throw new HttpError(404, 'statement not found', $this->headers());
            }
            $statement = QueryFilter::format(json_decode($row['json']), $filters['format'], $languages);
            $last = new DateTimeImmutable($row['stored']);
            return Response::json(200, $statement, $this->headers() + [
                'Last-Modified' => $last->setTimezone(new DateTimeZone('UTC'))->format('D, d M Y H:i:s') . ' GMT',
            ]);
        }
        return $this->result($filters, $params, $this->store->max_seq(), null, $languages);
    }

    /**
     * Build a StatementResult page.
     *
     * @param array<string,mixed> $filters Parsed filters.
     * @param array<string,string> $rawparams The query parameters the filters came from (kept in the cursor).
     * @param int $maxseq Pinned upper bound of the result set.
     * @param int|null $after Last seq returned by the previous page.
     * @param array<int,string> $languages
     * @return Response
     */
    private function result(array $filters, array $rawparams, int $maxseq, ?int $after, array $languages): Response {
        $rows = $this->store->all($maxseq);
        if (!$filters['ascending']) {
            $rows = array_reverse($rows);
        }
        $page = [];
        $lastseq = null;
        $more = false;
        foreach ($rows as $row) {
            if ($after !== null && ($filters['ascending'] ? $row['seq'] <= $after : $row['seq'] >= $after)) {
                continue;
            }
            if ((int) $row['voided'] === 1) {
                continue;
            }
            if (!QueryFilter::matches(json_decode($row['json'], true), (int) $row['stored_us'], $filters)) {
                continue;
            }
            if (count($page) >= $filters['limit']) {
                $more = true;
                break;
            }
            $page[] = QueryFilter::format(json_decode($row['json']), $filters['format'], $languages);
            $lastseq = (int) $row['seq'];
        }
        $morelink = '';
        if ($more) {
            $morelink = Config::path_prefix($this->config) . '/xapi/statements?more='
                . self::encode_cursor(['p' => $rawparams, 'max' => $maxseq, 'after' => $lastseq]);
        }
        return Response::json(200, ['statements' => $page, 'more' => $morelink], $this->headers());
    }

    /**
     * Encode a paging cursor.
     *
     * @param array<string,mixed> $cursor
     * @return string
     */
    private static function encode_cursor(array $cursor): string {
        return rtrim(strtr(base64_encode(json_encode($cursor, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * Decode a paging cursor.
     *
     * @param string $token
     * @return array{p:array<string,string>,max:int,after:int}
     */
    private static function decode_cursor(string $token): array {
        $json = base64_decode(strtr($token, '-_', '+/'), true);
        $cursor = $json === false ? null : json_decode($json, true);
        if (!is_array($cursor) || !is_array($cursor['p'] ?? null) || !is_int($cursor['max'] ?? null)
                || !is_int($cursor['after'] ?? null)) {
            throw new HttpError(400, 'invalid more token');
        }
        $cursor['p'] = array_map('strval', $cursor['p']);
        return $cursor;
    }

    /**
     * Language preferences from Accept-Language, in order.
     *
     * @param string|null $header
     * @return array<int,string>
     */
    private static function languages(?string $header): array {
        if ($header === null || trim($header) === '') {
            return [];
        }
        $weighted = [];
        foreach (explode(',', $header) as $i => $part) {
            $bits = explode(';', trim($part));
            $q = 1.0;
            foreach (array_slice($bits, 1) as $bit) {
                if (preg_match('/^\s*q=([0-9.]+)/', $bit, $m)) {
                    $q = (float) $m[1];
                }
            }
            if ($bits[0] !== '' && $bits[0] !== '*') {
                $weighted[] = [$q, -$i, $bits[0]];
            }
        }
        rsort($weighted);
        return array_column($weighted, 2);
    }

    /**
     * Random UUID v4 for statements posted without an id.
     *
     * @return string
     */
    public static function uuid4(): string {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-'
            . substr($h, 20);
    }
}
