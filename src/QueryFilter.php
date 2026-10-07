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

use MockLrs\Http\HttpError;
use stdClass;

/**
 * GET /xapi/statements query parameters: parsing, matching and output formats.
 *
 * xAPI 1.0.3 Communication §2.1.3 filters plus the 相互運用標準モデル Ver. 6.00 Ⅱ-4.1.1
 * (p.100-101, SPEC LRS-2) additions:
 *  - `agent` matches `actor.account.name` and/or `actor.account.homePage` (either alone, or
 *    both together), unlike base xAPI which needs the whole identifier;
 *  - `categoryId` matches any `context.contextActivities.category[*].id`;
 *  - `categoryType` matches any `context.contextActivities.category[*].definition.type`.
 *
 * Not implemented: matching statements that target a matching statement through a
 * StatementRef (xAPI §2.1.3 "filter conditions … StatementRefs"); the stub returns direct
 * matches only.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class QueryFilter {
    /** @var array<int,string> Every accepted parameter name (case-sensitive). */
    public const ALLOWED = [
        'statementId', 'voidedStatementId', 'agent', 'verb', 'activity', 'registration', 'related_activities',
        'related_agents', 'since', 'until', 'limit', 'format', 'attachments', 'ascending', 'categoryId',
        'categoryType', 'more',
    ];

    /**
     * Validate and normalise query parameters.
     *
     * @param array<string,string> $params
     * @param int $pagesize Server page size (limit 0 or above it → this).
     * @return array<string,mixed>
     */
    public static function parse(array $params, int $pagesize): array {
        foreach (array_keys($params) as $name) {
            if (!in_array($name, self::ALLOWED, true)) {
                throw new HttpError(400, "unknown parameter '{$name}'");
            }
        }
        $f = [
            'statementId' => null, 'voidedStatementId' => null, 'agent' => null, 'verb' => null, 'activity' => null,
            'registration' => null, 'related_activities' => false, 'related_agents' => false, 'since' => null,
            'until' => null, 'limit' => $pagesize, 'format' => 'exact', 'attachments' => false, 'ascending' => false,
            'categoryId' => null, 'categoryType' => null,
        ];
        foreach (['statementId', 'voidedStatementId', 'registration'] as $uuid) {
            if (isset($params[$uuid])) {
                if (!StatementValidator::is_uuid($params[$uuid])) {
                    throw new HttpError(400, "{$uuid} must be a UUID");
                }
                $f[$uuid] = strtolower($params[$uuid]);
            }
        }
        if ($f['statementId'] !== null && $f['voidedStatementId'] !== null) {
            throw new HttpError(400, 'statementId and voidedStatementId cannot be used together');
        }
        if ($f['statementId'] !== null || $f['voidedStatementId'] !== null) {
            $other = array_diff(array_keys($params), ['statementId', 'voidedStatementId', 'format', 'attachments']);
            if ($other) {
                throw new HttpError(400, 'only format and attachments may accompany statementId/voidedStatementId');
            }
        }
        foreach (['related_activities', 'related_agents', 'attachments', 'ascending'] as $bool) {
            if (isset($params[$bool])) {
                if (!in_array($params[$bool], ['true', 'false'], true)) {
                    throw new HttpError(400, "{$bool} must be true or false");
                }
                $f[$bool] = $params[$bool] === 'true';
            }
        }
        foreach (['verb', 'activity', 'categoryId', 'categoryType'] as $iri) {
            if (isset($params[$iri])) {
                if (!StatementValidator::is_iri($params[$iri])) {
                    throw new HttpError(400, "{$iri} must be an IRI");
                }
                $f[$iri] = $params[$iri];
            }
        }
        if (isset($params['agent'])) {
            $agent = json_decode($params['agent'], true);
            if (!is_array($agent)) {
                throw new HttpError(400, 'agent must be a JSON object');
            }
            $ok = isset($agent['mbox']) || isset($agent['mbox_sha1sum']) || isset($agent['openid'])
                || (isset($agent['account']) && is_array($agent['account'])
                    && (isset($agent['account']['name']) || isset($agent['account']['homePage'])));
            if (!$ok) {
                throw new HttpError(400, 'agent needs an identifier (account.name and/or account.homePage, mbox, '
                    . 'mbox_sha1sum or openid)');
            }
            $f['agent'] = $agent;
        }
        foreach (['since', 'until'] as $time) {
            if (isset($params[$time])) {
                $us = StatementValidator::parse_timestamp($params[$time]);
                if ($us === null) {
                    throw new HttpError(400, "{$time} must be an ISO 8601 timestamp");
                }
                $f[$time] = $us;
            }
        }
        if (isset($params['limit'])) {
            if (!preg_match('/^\d+$/', $params['limit'])) {
                throw new HttpError(400, 'limit must be a non-negative integer');
            }
            $limit = (int) $params['limit'];
            $f['limit'] = ($limit === 0 || $limit > $pagesize) ? $pagesize : $limit;
        }
        if (isset($params['format'])) {
            if (!in_array($params['format'], ['ids', 'exact', 'canonical'], true)) {
                throw new HttpError(400, 'format must be ids, exact or canonical');
            }
            $f['format'] = $params['format'];
        }
        return $f;
    }

    /**
     * Whether a stored statement row matches the filters (voided rows are excluded by the caller).
     *
     * @param array<string,mixed> $s Statement decoded as an associative array.
     * @param int $storedus The row's stored time in microseconds.
     * @param array<string,mixed> $f Parsed filters.
     * @return bool
     */
    public static function matches(array $s, int $storedus, array $f): bool {
        if ($f['since'] !== null && $storedus <= $f['since']) {
            return false;
        }
        if ($f['until'] !== null && $storedus > $f['until']) {
            return false;
        }
        $targets = [$s];
        if (($s['object']['objectType'] ?? '') === 'SubStatement') {
            $targets[] = $s['object'];
        }
        if ($f['verb'] !== null && ($s['verb']['id'] ?? null) !== $f['verb']) {
            return false;
        }
        if ($f['registration'] !== null && strtolower($s['context']['registration'] ?? '') !== $f['registration']) {
            return false;
        }
        if ($f['activity'] !== null) {
            $ids = [];
            foreach ($f['related_activities'] ? $targets : [$s] as $t) {
                $ids = array_merge($ids, self::activity_ids($t, $f['related_activities']));
            }
            if (!in_array($f['activity'], $ids, true)) {
                return false;
            }
        }
        if ($f['agent'] !== null) {
            $found = false;
            foreach (self::agents($s, $f['related_agents']) as $agent) {
                if (self::agent_matches($agent, $f['agent'])) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }
        if ($f['categoryId'] !== null || $f['categoryType'] !== null) {
            $categories = self::as_list($s['context']['contextActivities']['category'] ?? []);
            if ($f['categoryId'] !== null
                    && !in_array($f['categoryId'], array_map(fn($c) => $c['id'] ?? null, $categories), true)) {
                return false;
            }
            if ($f['categoryType'] !== null && !in_array($f['categoryType'],
                    array_map(fn($c) => $c['definition']['type'] ?? null, $categories), true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Normalise a contextActivities value (Activity or list) to a list.
     *
     * @param mixed $value
     * @return array<int,array<string,mixed>>
     */
    private static function as_list(mixed $value): array {
        if (!is_array($value)) {
            return [];
        }
        return array_is_list($value) ? $value : [$value];
    }

    /**
     * Activity ids of a statement (object only, or also context activities).
     *
     * @param array<string,mixed> $s
     * @param bool $related
     * @return array<int,string>
     */
    private static function activity_ids(array $s, bool $related): array {
        $ids = [];
        $type = $s['object']['objectType'] ?? 'Activity';
        if ($type === 'Activity' && isset($s['object']['id'])) {
            $ids[] = $s['object']['id'];
        }
        if ($related) {
            foreach ($s['context']['contextActivities'] ?? [] as $list) {
                foreach (self::as_list($list) as $activity) {
                    if (isset($activity['id'])) {
                        $ids[] = $activity['id'];
                    }
                }
            }
        }
        return $ids;
    }

    /**
     * Agents/Groups to compare with the `agent` filter.
     *
     * @param array<string,mixed> $s
     * @param bool $related Include authority, instructor, team, SubStatement and group members.
     * @return array<int,array<string,mixed>>
     */
    private static function agents(array $s, bool $related): array {
        $out = [];
        $add = function (mixed $a) use (&$out, $related, &$add): void {
            if (!is_array($a)) {
                return;
            }
            $type = $a['objectType'] ?? 'Agent';
            if ($type !== 'Agent' && $type !== 'Group') {
                return;
            }
            $out[] = $a;
            if ($related && $type === 'Group') {
                foreach ($a['member'] ?? [] as $m) {
                    $add($m);
                }
            }
        };
        // A statement object without objectType is an Activity, so only explicit Agents/Groups count.
        $addobject = function (mixed $o) use ($add): void {
            if (is_array($o) && in_array($o['objectType'] ?? '', ['Agent', 'Group'], true)) {
                $add($o);
            }
        };
        $add($s['actor'] ?? null);
        $addobject($s['object'] ?? null);
        if ($related) {
            $add($s['authority'] ?? null);
            $add($s['context']['instructor'] ?? null);
            $add($s['context']['team'] ?? null);
            if (($s['object']['objectType'] ?? '') === 'SubStatement') {
                $add($s['object']['actor'] ?? null);
                $addobject($s['object']['object'] ?? null);
                $add($s['object']['context']['instructor'] ?? null);
                $add($s['object']['context']['team'] ?? null);
            }
        }
        return $out;
    }

    /**
     * Compare one Agent with the filter (V6 LRS-2 partial account match).
     *
     * @param array<string,mixed> $agent
     * @param array<string,mixed> $filter
     * @return bool
     */
    private static function agent_matches(array $agent, array $filter): bool {
        foreach (['mbox', 'mbox_sha1sum', 'openid'] as $ifi) {
            if (isset($filter[$ifi])) {
                return ($agent[$ifi] ?? null) === $filter[$ifi];
            }
        }
        if (!isset($filter['account']) || !isset($agent['account'])) {
            return false;
        }
        foreach (['name', 'homePage'] as $key) {
            if (isset($filter['account'][$key])
                    && rtrim((string) ($agent['account'][$key] ?? '')) !== rtrim((string) $filter['account'][$key])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Apply the `format` parameter to a statement decoded as objects.
     *
     * @param stdClass $s
     * @param string $format ids|exact|canonical
     * @param array<int,string> $languages Preferred language tags (Accept-Language order).
     * @return stdClass
     */
    public static function format(stdClass $s, string $format, array $languages = []): stdClass {
        if ($format === 'exact') {
            return $s;
        }
        $s = json_decode(json_encode($s, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        return $format === 'ids' ? self::ids($s) : self::canonical($s, $languages);
    }

    /**
     * `format=ids`: Agents/Groups reduced to their identifiers, Activities to their ids,
     * verbs to their ids.
     *
     * @param stdClass $s
     * @return stdClass
     */
    private static function ids(stdClass $s): stdClass {
        $agent = function (mixed $a) use (&$agent): mixed {
            if (!$a instanceof stdClass) {
                return $a;
            }
            $out = new stdClass();
            if (isset($a->objectType)) {
                $out->objectType = $a->objectType;
            }
            foreach (['mbox', 'mbox_sha1sum', 'openid', 'account'] as $ifi) {
                if (isset($a->$ifi)) {
                    $out->$ifi = $a->$ifi;
                }
            }
            $identified = isset($out->mbox) || isset($out->mbox_sha1sum) || isset($out->openid) || isset($out->account);
            if (isset($a->member) && !$identified) {
                $out->member = array_map($agent, $a->member);
            }
            return $out;
        };
        $activity = function (mixed $a): mixed {
            if (!$a instanceof stdClass) {
                return $a;
            }
            $out = new stdClass();
            if (isset($a->objectType)) {
                $out->objectType = $a->objectType;
            }
            $out->id = $a->id ?? null;
            return $out;
        };
        $body = function (stdClass $st) use ($agent, $activity, &$body): stdClass {
            if (isset($st->actor)) {
                $st->actor = $agent($st->actor);
            }
            if (isset($st->verb->display)) {
                unset($st->verb->display);
            }
            if (isset($st->object)) {
                $type = $st->object->objectType ?? 'Activity';
                if ($type === 'Activity') {
                    $st->object = $activity($st->object);
                } else if ($type === 'Agent' || $type === 'Group') {
                    $st->object = $agent($st->object);
                } else if ($type === 'SubStatement') {
                    $st->object = $body($st->object);
                }
            }
            if (isset($st->authority)) {
                $st->authority = $agent($st->authority);
            }
            if (isset($st->context)) {
                foreach (['instructor', 'team'] as $who) {
                    if (isset($st->context->$who)) {
                        $st->context->$who = $agent($st->context->$who);
                    }
                }
                if (isset($st->context->contextActivities)) {
                    foreach (get_object_vars($st->context->contextActivities) as $key => $list) {
                        $st->context->contextActivities->$key = is_array($list)
                            ? array_map($activity, $list) : $activity($list);
                    }
                }
            }
            return $st;
        };
        return $body($s);
    }

    /**
     * `format=canonical`: every language map reduced to the single best language.
     *
     * @param stdClass $s
     * @param array<int,string> $languages
     * @return stdClass
     */
    private static function canonical(stdClass $s, array $languages): stdClass {
        $reduce = function (stdClass $map) use ($languages): stdClass {
            $tags = array_keys(get_object_vars($map));
            if (count($tags) <= 1) {
                return $map;
            }
            $pick = $tags[0];
            foreach ($languages as $wanted) {
                foreach ($tags as $tag) {
                    if (strcasecmp($tag, $wanted) === 0) {
                        $pick = $tag;
                        break 2;
                    }
                }
                $primary = strtolower(explode('-', $wanted)[0]);
                foreach ($tags as $tag) {
                    if (strtolower(explode('-', $tag)[0]) === $primary) {
                        $pick = $tag;
                        break 2;
                    }
                }
            }
            $out = new stdClass();
            $out->$pick = $map->$pick;
            return $out;
        };
        $walk = function (mixed $node, string $key = '') use (&$walk, $reduce): mixed {
            if ($node instanceof stdClass) {
                if (in_array($key, ['display', 'name', 'description'], true) && self::is_language_map($node)) {
                    return $reduce($node);
                }
                foreach (get_object_vars($node) as $k => $child) {
                    if ($k === 'extensions') {
                        continue;
                    }
                    $node->$k = $walk($child, (string) $k);
                }
                return $node;
            }
            if (is_array($node)) {
                return array_map(fn($child) => $walk($child), $node);
            }
            return $node;
        };
        return $walk($s);
    }

    /**
     * Whether an object looks like a language map (all values strings).
     *
     * @param stdClass $node
     * @return bool
     */
    private static function is_language_map(stdClass $node): bool {
        foreach (get_object_vars($node) as $tag => $value) {
            if (!is_string($value) || !StatementValidator::is_language_tag((string) $tag)) {
                return false;
            }
        }
        return true;
    }
}
