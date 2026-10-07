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

use stdClass;

/**
 * xAPI 1.0.3 statement validation (Data §2, §4; Communication §3.0 Data Validation).
 *
 * Works on JSON decoded **as objects** (`json_decode($json)`), so a JSON object (stdClass)
 * and a JSON array (PHP list) stay distinguishable.
 *
 * Checked: required properties, unknown/wrong-case keys, null values outside extensions,
 * JSON types, UUIDs, IRIs (scheme present), language maps, Agent/Group inverse functional
 * identifiers (exactly one per Agent), Activity definitions, interaction types, result
 * score ranges, ISO 8601 durations and timestamps, `version` 1.0.x, voiding statements
 * (object must be a StatementRef), SubStatement rules, context `revision`/`platform` only
 * with an Activity object.
 *
 * `strict_actor` (相互運用標準モデル Ver. 6.00 Ⅱ-2.3.1.2 and Ⅱ-4.1.4; SPEC X-2, LRS-5): an
 * Agent or Group in the actor, the object, context.instructor, context.team or a
 * SubStatement must not carry `mbox`, `mbox_sha1sum`, `openid` or `name` — the only
 * identifier allowed is `account` (portal IRI + UUID). The LRS-set `authority` is exempt.
 *
 * Tolerance: IRI checks ignore trailing white space, because the V6 資料8 `completed` sample
 * has `"homePage": "https://example.platform.jp "`.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class StatementValidator {
    /** Verb IRI of a voiding statement. */
    public const VOIDED = 'http://adlnet.gov/expapi/verbs/voided';

    /** @var array<int,string> Allowed interactionType values (Data §2.4.4.1). */
    public const INTERACTION_TYPES = [
        'true-false', 'choice', 'fill-in', 'long-fill-in', 'matching', 'performance', 'sequencing', 'likert',
        'numeric', 'other',
    ];

    /** @var array<int,string> Errors of the current validation. */
    private array $errors = [];

    /**
     * Constructor.
     *
     * @param bool $strictactor Apply the 相互運用標準モデル actor rule.
     */
    public function __construct(private bool $strictactor = true) {
    }

    /**
     * Validate one statement.
     *
     * @param mixed $statement Decoded with json_decode($json) (objects as stdClass).
     * @return array<int,string> Error messages; empty = valid.
     */
    public function validate(mixed $statement): array {
        $this->errors = [];
        if (!$statement instanceof stdClass) {
            return ['statement must be a JSON object'];
        }
        $this->no_nulls($statement, 'statement');
        $this->statement($statement, 'statement', false);
        return $this->errors;
    }

    /**
     * Add an error.
     *
     * @param string $path
     * @param string $message
     */
    private function err(string $path, string $message): void {
        $this->errors[] = $path . ': ' . $message;
    }

    /**
     * Reject null anywhere except inside `extensions` (Data §2.2).
     *
     * @param mixed $value
     * @param string $path
     */
    private function no_nulls(mixed $value, string $path): void {
        if ($value === null) {
            $this->err($path, 'null is not allowed');
            return;
        }
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key => $child) {
                if ($key === 'extensions') {
                    continue;
                }
                $this->no_nulls($child, $path . '.' . $key);
            }
        } else if (is_array($value)) {
            foreach ($value as $i => $child) {
                $this->no_nulls($child, $path . '[' . $i . ']');
            }
        }
    }

    /**
     * Only these keys allowed.
     *
     * @param stdClass $obj
     * @param array<int,string> $allowed
     * @param string $path
     */
    private function keys(stdClass $obj, array $allowed, string $path): void {
        foreach (array_keys(get_object_vars($obj)) as $key) {
            if (!in_array($key, $allowed, true)) {
                $this->err($path, "unknown property '{$key}'");
            }
        }
    }

    /**
     * Statement or SubStatement body.
     *
     * @param stdClass $s
     * @param string $path
     * @param bool $sub Is a SubStatement.
     */
    private function statement(stdClass $s, string $path, bool $sub): void {
        $allowed = $sub
            ? ['objectType', 'actor', 'verb', 'object', 'result', 'context', 'timestamp', 'attachments']
            : ['id', 'actor', 'verb', 'object', 'result', 'context', 'timestamp', 'stored', 'authority', 'version',
                'attachments'];
        $this->keys($s, $allowed, $path);
        foreach (['actor', 'verb', 'object'] as $required) {
            if (!isset($s->$required)) {
                $this->err($path, "'{$required}' is required");
            }
        }
        if (isset($s->id) && !self::is_uuid($s->id)) {
            $this->err($path . '.id', 'must be a UUID');
        }
        if (isset($s->actor)) {
            $this->agent_or_group($s->actor, $path . '.actor', true);
        }
        $verbid = null;
        if (isset($s->verb)) {
            $verbid = $this->verb($s->verb, $path . '.verb');
        }
        $objecttype = null;
        if (isset($s->object)) {
            $objecttype = $this->object($s->object, $path . '.object', $sub);
        }
        if ($verbid === self::VOIDED) {
            if ($sub) {
                $this->err($path, 'a SubStatement cannot void');
            } else if ($objecttype !== 'StatementRef') {
                $this->err($path . '.object', 'a voiding statement must target a StatementRef');
            }
        }
        if (isset($s->result)) {
            $this->result($s->result, $path . '.result');
        }
        if (isset($s->context)) {
            $this->context($s->context, $path . '.context', $objecttype);
        }
        if (isset($s->timestamp)) {
            $this->timestamp($s->timestamp, $path . '.timestamp');
        }
        if (isset($s->stored)) {
            $this->timestamp($s->stored, $path . '.stored');
        }
        if (isset($s->authority)) {
            $this->agent_or_group($s->authority, $path . '.authority', false);
        }
        if (isset($s->version) && (!is_string($s->version) || !preg_match('/^1\.0(\.\d+)?$/', $s->version))) {
            $this->err($path . '.version', 'must be 1.0 or 1.0.x');
        }
        if (isset($s->attachments)) {
            $this->attachments($s->attachments, $path . '.attachments');
        }
    }

    /**
     * Agent or Group.
     *
     * @param mixed $a
     * @param string $path
     * @param bool $strict Apply strict_actor here.
     * @return void
     */
    private function agent_or_group(mixed $a, string $path, bool $strict): void {
        if (!$a instanceof stdClass) {
            $this->err($path, 'must be an object');
            return;
        }
        $type = $a->objectType ?? 'Agent';
        if ($type !== 'Agent' && $type !== 'Group') {
            $this->err($path . '.objectType', 'must be Agent or Group');
            return;
        }
        $ifis = array_values(array_intersect(array_keys(get_object_vars($a)), ['mbox', 'mbox_sha1sum', 'openid', 'account']));
        if ($type === 'Agent') {
            $this->keys($a, ['objectType', 'name', 'mbox', 'mbox_sha1sum', 'openid', 'account'], $path);
            if (count($ifis) !== 1) {
                $this->err($path, 'an Agent needs exactly one of mbox, mbox_sha1sum, openid, account');
            }
        } else {
            $this->keys($a, ['objectType', 'name', 'member', 'mbox', 'mbox_sha1sum', 'openid', 'account'], $path);
            if (count($ifis) > 1) {
                $this->err($path, 'a Group has at most one inverse functional identifier');
            }
            if (!$ifis && !isset($a->member)) {
                $this->err($path, "an anonymous Group needs 'member'");
            }
            if (isset($a->member)) {
                if (!is_array($a->member)) {
                    $this->err($path . '.member', 'must be an array');
                } else {
                    foreach ($a->member as $i => $m) {
                        if ($m instanceof stdClass && ($m->objectType ?? 'Agent') !== 'Agent') {
                            $this->err($path . ".member[{$i}]", 'members must be Agents');
                        }
                        $this->agent_or_group($m, $path . ".member[{$i}]", $strict);
                    }
                }
            }
        }
        if (isset($a->name) && !is_string($a->name)) {
            $this->err($path . '.name', 'must be a string');
        }
        if (isset($a->mbox) && (!is_string($a->mbox) || !preg_match('/^mailto:[^@\s]+@[^@\s]+$/', $a->mbox))) {
            $this->err($path . '.mbox', 'must be a mailto: IRI');
        }
        if (isset($a->mbox_sha1sum) && (!is_string($a->mbox_sha1sum) || !preg_match('/^[0-9a-f]{40}$/i', $a->mbox_sha1sum))) {
            $this->err($path . '.mbox_sha1sum', 'must be a SHA-1 hex string');
        }
        if (isset($a->openid) && !self::is_iri($a->openid)) {
            $this->err($path . '.openid', 'must be a URI');
        }
        if (isset($a->account)) {
            if (!$a->account instanceof stdClass) {
                $this->err($path . '.account', 'must be an object');
            } else {
                $this->keys($a->account, ['homePage', 'name'], $path . '.account');
                if (!isset($a->account->homePage) || !self::is_iri($a->account->homePage)) {
                    $this->err($path . '.account.homePage', 'is required and must be an IRL');
                }
                if (!isset($a->account->name) || !is_string($a->account->name) || $a->account->name === '') {
                    $this->err($path . '.account.name', 'is required and must be a string');
                }
            }
        }
        if ($strict && $this->strictactor) {
            foreach (['mbox', 'mbox_sha1sum', 'openid', 'name'] as $pii) {
                if (property_exists($a, $pii)) {
                    $this->err($path . '.' . $pii,
                        'not allowed (strict_actor: 相互運用標準モデル Ver.6.00 Ⅱ-2.3.1.2 / Ⅱ-4.1.4, use account only)');
                }
            }
        }
    }

    /**
     * Verb; returns its id.
     *
     * @param mixed $v
     * @param string $path
     * @return string|null
     */
    private function verb(mixed $v, string $path): ?string {
        if (!$v instanceof stdClass) {
            $this->err($path, 'must be an object');
            return null;
        }
        $this->keys($v, ['id', 'display'], $path);
        if (!isset($v->id) || !self::is_iri($v->id)) {
            $this->err($path . '.id', 'is required and must be an IRI');
        }
        if (isset($v->display)) {
            $this->language_map($v->display, $path . '.display');
        }
        return is_string($v->id ?? null) ? $v->id : null;
    }

    /**
     * Statement object; returns its objectType.
     *
     * @param mixed $o
     * @param string $path
     * @param bool $insub Inside a SubStatement.
     * @return string|null
     */
    private function object(mixed $o, string $path, bool $insub): ?string {
        if (!$o instanceof stdClass) {
            $this->err($path, 'must be an object');
            return null;
        }
        $type = $o->objectType ?? 'Activity';
        switch ($type) {
            case 'Activity':
                $this->activity($o, $path);
                break;
            case 'Agent':
            case 'Group':
                $this->agent_or_group($o, $path, true);
                break;
            case 'StatementRef':
                $this->keys($o, ['objectType', 'id'], $path);
                if (!isset($o->objectType)) {
                    $this->err($path . '.objectType', 'is required for a StatementRef');
                }
                if (!isset($o->id) || !self::is_uuid($o->id)) {
                    $this->err($path . '.id', 'must be a UUID');
                }
                break;
            case 'SubStatement':
                if ($insub) {
                    $this->err($path, 'a SubStatement cannot contain a SubStatement');
                    break;
                }
                $this->statement($o, $path, true);
                break;
            default:
                $this->err($path . '.objectType', 'unknown objectType');
                return null;
        }
        return $type;
    }

    /**
     * Activity.
     *
     * @param mixed $a
     * @param string $path
     */
    private function activity(mixed $a, string $path): void {
        if (!$a instanceof stdClass) {
            $this->err($path, 'must be an object');
            return;
        }
        $this->keys($a, ['objectType', 'id', 'definition'], $path);
        if (isset($a->objectType) && $a->objectType !== 'Activity') {
            $this->err($path . '.objectType', 'must be Activity');
        }
        if (!isset($a->id) || !self::is_iri($a->id)) {
            $this->err($path . '.id', 'is required and must be an IRI');
        }
        if (!isset($a->definition)) {
            return;
        }
        $d = $a->definition;
        if (!$d instanceof stdClass) {
            $this->err($path . '.definition', 'must be an object');
            return;
        }
        $components = ['choices', 'scale', 'source', 'target', 'steps'];
        $this->keys($d, array_merge(['name', 'description', 'type', 'moreInfo', 'extensions', 'interactionType',
            'correctResponsesPattern'], $components), $path . '.definition');
        foreach (['name', 'description'] as $map) {
            if (isset($d->$map)) {
                $this->language_map($d->$map, $path . '.definition.' . $map);
            }
        }
        foreach (['type', 'moreInfo'] as $iri) {
            if (isset($d->$iri) && !self::is_iri($d->$iri)) {
                $this->err($path . '.definition.' . $iri, 'must be an IRI');
            }
        }
        if (isset($d->extensions)) {
            $this->extensions($d->extensions, $path . '.definition.extensions');
        }
        if (isset($d->interactionType) && !in_array($d->interactionType, self::INTERACTION_TYPES, true)) {
            $this->err($path . '.definition.interactionType', 'unknown interaction type');
        }
        if (isset($d->correctResponsesPattern)) {
            if (!is_array($d->correctResponsesPattern)
                    || array_filter($d->correctResponsesPattern, fn($p) => !is_string($p))) {
                $this->err($path . '.definition.correctResponsesPattern', 'must be an array of strings');
            }
        }
        foreach ($components as $list) {
            if (!isset($d->$list)) {
                continue;
            }
            if (!isset($d->interactionType)) {
                $this->err($path . '.definition.' . $list, 'needs interactionType');
            }
            if (!is_array($d->$list)) {
                $this->err($path . '.definition.' . $list, 'must be an array');
                continue;
            }
            foreach ($d->$list as $i => $c) {
                $cp = $path . ".definition.{$list}[{$i}]";
                if (!$c instanceof stdClass) {
                    $this->err($cp, 'must be an object');
                    continue;
                }
                $this->keys($c, ['id', 'description'], $cp);
                if (!isset($c->id) || !is_string($c->id)) {
                    $this->err($cp . '.id', 'is required and must be a string');
                }
                if (isset($c->description)) {
                    $this->language_map($c->description, $cp . '.description');
                }
            }
        }
    }

    /**
     * Result.
     *
     * @param mixed $r
     * @param string $path
     */
    private function result(mixed $r, string $path): void {
        if (!$r instanceof stdClass) {
            $this->err($path, 'must be an object');
            return;
        }
        $this->keys($r, ['score', 'success', 'completion', 'response', 'duration', 'extensions'], $path);
        foreach (['success', 'completion'] as $bool) {
            if (isset($r->$bool) && !is_bool($r->$bool)) {
                $this->err($path . '.' . $bool, 'must be a boolean');
            }
        }
        if (isset($r->response) && !is_string($r->response)) {
            $this->err($path . '.response', 'must be a string');
        }
        if (isset($r->duration) && !self::is_duration($r->duration)) {
            $this->err($path . '.duration', 'must be an ISO 8601 duration');
        }
        if (isset($r->extensions)) {
            $this->extensions($r->extensions, $path . '.extensions');
        }
        if (isset($r->score)) {
            $s = $r->score;
            if (!$s instanceof stdClass) {
                $this->err($path . '.score', 'must be an object');
                return;
            }
            $this->keys($s, ['scaled', 'raw', 'min', 'max'], $path . '.score');
            foreach (['scaled', 'raw', 'min', 'max'] as $n) {
                if (isset($s->$n) && !is_int($s->$n) && !is_float($s->$n)) {
                    $this->err($path . '.score.' . $n, 'must be a number');
                    return;
                }
            }
            if (isset($s->scaled) && ($s->scaled < -1 || $s->scaled > 1)) {
                $this->err($path . '.score.scaled', 'must be between -1 and 1');
            }
            if (isset($s->min, $s->max) && $s->min >= $s->max) {
                $this->err($path . '.score', 'min must be less than max');
            }
            if (isset($s->raw, $s->min) && $s->raw < $s->min) {
                $this->err($path . '.score.raw', 'must not be below min');
            }
            if (isset($s->raw, $s->max) && $s->raw > $s->max) {
                $this->err($path . '.score.raw', 'must not be above max');
            }
        }
    }

    /**
     * Context.
     *
     * @param mixed $c
     * @param string $path
     * @param string|null $objecttype The statement's object type.
     */
    private function context(mixed $c, string $path, ?string $objecttype): void {
        if (!$c instanceof stdClass) {
            $this->err($path, 'must be an object');
            return;
        }
        $this->keys($c, ['registration', 'instructor', 'team', 'contextActivities', 'revision', 'platform',
            'language', 'statement', 'extensions'], $path);
        if (isset($c->registration) && !self::is_uuid($c->registration)) {
            $this->err($path . '.registration', 'must be a UUID');
        }
        if (isset($c->instructor)) {
            $this->agent_or_group($c->instructor, $path . '.instructor', true);
        }
        if (isset($c->team)) {
            if (!$c->team instanceof stdClass || ($c->team->objectType ?? null) !== 'Group') {
                $this->err($path . '.team', 'must be a Group');
            } else {
                $this->agent_or_group($c->team, $path . '.team', true);
            }
        }
        foreach (['revision', 'platform'] as $key) {
            if (!isset($c->$key)) {
                continue;
            }
            if (!is_string($c->$key)) {
                $this->err($path . '.' . $key, 'must be a string');
            }
            if ($objecttype !== null && $objecttype !== 'Activity') {
                $this->err($path . '.' . $key, 'only allowed when the object is an Activity');
            }
        }
        if (isset($c->language) && (!is_string($c->language) || !self::is_language_tag($c->language))) {
            $this->err($path . '.language', 'must be an RFC 5646 language tag');
        }
        if (isset($c->statement)) {
            $ref = $c->statement;
            if (!$ref instanceof stdClass || ($ref->objectType ?? null) !== 'StatementRef'
                    || !isset($ref->id) || !self::is_uuid($ref->id)) {
                $this->err($path . '.statement', 'must be a StatementRef');
            }
        }
        if (isset($c->extensions)) {
            $this->extensions($c->extensions, $path . '.extensions');
        }
        if (isset($c->contextActivities)) {
            $ca = $c->contextActivities;
            if (!$ca instanceof stdClass) {
                $this->err($path . '.contextActivities', 'must be an object');
                return;
            }
            $this->keys($ca, ['parent', 'grouping', 'category', 'other'], $path . '.contextActivities');
            foreach (get_object_vars($ca) as $key => $list) {
                $list = $list instanceof stdClass ? [$list] : $list;
                if (!is_array($list)) {
                    $this->err($path . '.contextActivities.' . $key, 'must be an Activity or an array of Activities');
                    continue;
                }
                foreach ($list as $i => $activity) {
                    $this->activity($activity, $path . ".contextActivities.{$key}[{$i}]");
                }
            }
        }
    }

    /**
     * Attachments (metadata only; this stub does not accept multipart bodies).
     *
     * @param mixed $list
     * @param string $path
     */
    private function attachments(mixed $list, string $path): void {
        if (!is_array($list)) {
            $this->err($path, 'must be an array');
            return;
        }
        foreach ($list as $i => $a) {
            $p = $path . "[{$i}]";
            if (!$a instanceof stdClass) {
                $this->err($p, 'must be an object');
                continue;
            }
            $this->keys($a, ['usageType', 'display', 'description', 'contentType', 'length', 'sha2', 'fileUrl'], $p);
            foreach (['usageType', 'display', 'contentType', 'length', 'sha2'] as $req) {
                if (!isset($a->$req)) {
                    $this->err($p, "'{$req}' is required");
                }
            }
            if (!isset($a->fileUrl)) {
                $this->err($p, 'attachments without fileUrl need a multipart body, which this stub does not support');
            }
        }
    }

    /**
     * Extensions object (keys are IRIs, values anything).
     *
     * @param mixed $e
     * @param string $path
     */
    private function extensions(mixed $e, string $path): void {
        if (!$e instanceof stdClass) {
            $this->err($path, 'must be an object');
            return;
        }
        foreach (array_keys(get_object_vars($e)) as $key) {
            if (!self::is_iri((string) $key)) {
                $this->err($path, "key '{$key}' must be an IRI");
            }
        }
    }

    /**
     * Language map.
     *
     * @param mixed $map
     * @param string $path
     */
    private function language_map(mixed $map, string $path): void {
        if (!$map instanceof stdClass) {
            $this->err($path, 'must be a language map object');
            return;
        }
        foreach (get_object_vars($map) as $tag => $text) {
            if (!self::is_language_tag((string) $tag)) {
                $this->err($path, "'{$tag}' is not a language tag");
            }
            if (!is_string($text)) {
                $this->err($path . '.' . $tag, 'must be a string');
            }
        }
    }

    /**
     * Timestamp (ISO 8601; offset -00:00 is forbidden).
     *
     * @param mixed $t
     * @param string $path
     */
    private function timestamp(mixed $t, string $path): void {
        if (!is_string($t) || self::parse_timestamp($t) === null) {
            $this->err($path, 'must be an ISO 8601 timestamp');
        } else if (str_ends_with($t, '-00:00') || str_ends_with($t, '-0000') || str_ends_with($t, '-00')) {
            $this->err($path, 'offset -00:00 is not allowed');
        }
    }

    /**
     * Parse an ISO 8601 date-time to microseconds since the epoch.
     *
     * @param string $t
     * @return int|null
     */
    public static function parse_timestamp(string $t): ?int {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}(:?\d{2})?)?$/', $t)) {
            return null;
        }
        try {
            $dt = new \DateTimeImmutable($t, new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            return null;
        }
        return (int) $dt->format('Uu');
    }

    /**
     * Whether a value is a UUID in standard string form.
     *
     * @param mixed $v
     * @return bool
     */
    public static function is_uuid(mixed $v): bool {
        return is_string($v) && (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v);
    }

    /**
     * Whether a value looks like an absolute IRI (scheme + non-blank rest).
     *
     * @param mixed $v
     * @return bool
     */
    public static function is_iri(mixed $v): bool {
        return is_string($v) && (bool) preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:\S+$/u', rtrim($v));
    }

    /**
     * Whether a value is an ISO 8601 duration.
     *
     * @param mixed $v
     * @return bool
     */
    public static function is_duration(mixed $v): bool {
        if (!is_string($v) || $v === 'P' || $v === 'PT' || str_ends_with($v, 'T')) {
            return false;
        }
        $n = '\d+(?:[.,]\d+)?';
        return (bool) preg_match("/^P(?:{$n}W|(?:{$n}Y)?(?:{$n}M)?(?:{$n}D)?(?:T(?:{$n}H)?(?:{$n}M)?(?:{$n}S)?)?)$/", $v);
    }

    /**
     * Whether a string is an RFC 5646 language tag (structural check).
     *
     * @param string $tag
     * @return bool
     */
    public static function is_language_tag(string $tag): bool {
        return (bool) preg_match('/^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$/', $tag) || $tag === 'und';
    }
}
