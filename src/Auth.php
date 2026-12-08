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
use MockLrs\Http\Request;

/**
 * Authentication for /xapi/*: HTTP Basic (config `basic_users`) or an OAuth 2.0 bearer token
 * issued by `/oauth/token` (相互運用標準モデル Ver. 6.00 Ⅱ-4.1.2, V6 p.102; RFC 6749 §4.4).
 *
 * Basic users may read and write. A bearer token may do what its scope allows:
 * read = `statements/read`, `all/read` or `all`; write = `statements/write` or `all`.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class Auth {
    /** Realm for WWW-Authenticate. */
    public const REALM = 'eportal-mock-lrs';

    /**
     * Constructor.
     *
     * @param array<string,mixed> $config
     * @param Store $store
     */
    public function __construct(private array $config, private Store $store) {
    }

    /**
     * Parse an `Authorization: Basic` header (RFC 7617).
     *
     * @param string|null $header
     * @return array{0:string,1:string}|null [user, password]
     */
    public static function parse_basic(?string $header): ?array {
        if ($header === null || !preg_match('/^Basic\s+([A-Za-z0-9+\/=]+)\s*$/i', $header, $m)) {
            return null;
        }
        $decoded = base64_decode($m[1], true);
        if ($decoded === false || !str_contains($decoded, ':')) {
            return null;
        }
        return explode(':', $decoded, 2);
    }

    /**
     * Parse an `Authorization: Bearer` header (RFC 6750).
     *
     * @param string|null $header
     * @return string|null
     */
    public static function parse_bearer(?string $header): ?string {
        if ($header === null || !preg_match('/^Bearer\s+([A-Za-z0-9\-._~+\/]+=*)\s*$/i', $header, $m)) {
            return null;
        }
        return $m[1];
    }

    /**
     * Authenticate a request.
     *
     * @param Request $request
     * @return array{type:string,name:string,scopes:array<int,string>}
     * @throws HttpError 401 when credentials are missing or wrong.
     */
    public function authenticate(Request $request): array {
        $header = $request->header('Authorization');
        $basic = self::parse_basic($header);
        if ($basic !== null) {
            [$user, $password] = $basic;
            $expected = $this->config['basic_users'][$user] ?? null;
            if (is_string($expected) && hash_equals($expected, $password)) {
                return ['type' => 'basic', 'name' => $user, 'scopes' => ['all']];
            }
            throw $this->unauthorised('invalid credentials');
        }
        $token = self::parse_bearer($header);
        if ($token !== null) {
            $row = $this->store->find_token($token);
            if ($row !== null) {
                return ['type' => 'bearer', 'name' => $row['client'],
                    'scopes' => preg_split('/\s+/', trim($row['scope'])) ?: []];
            }
            throw new HttpError(401, 'invalid or expired token',
                ['WWW-Authenticate' => 'Bearer realm="' . self::REALM . '", error="invalid_token"']);
        }
        throw $this->unauthorised('authentication required');
    }

    /**
     * Check the principal may do this.
     *
     * @param array{type:string,name:string,scopes:array<int,string>} $principal
     * @param bool $write
     * @throws HttpError 403 when the scope does not allow it.
     */
    public static function require_scope(array $principal, bool $write): void {
        $allowed = $write ? ['all', 'statements/write'] : ['all', 'all/read', 'statements/read'];
        if (!array_intersect($allowed, $principal['scopes'])) {
            throw new HttpError(403, 'token scope does not allow ' . ($write ? 'writing' : 'reading') . ' statements');
        }
    }

    /**
     * Authenticate an OAuth client with client_secret_basic (RFC 6749 §2.3.1).
     *
     * @param Request $request
     * @return array{id:string,secret:string,scope:string}|null
     */
    public function client(Request $request): ?array {
        $basic = self::parse_basic($request->header('Authorization'));
        if ($basic === null) {
            return null;
        }
        // RFC 6749 §2.3.1: client id and secret are form-urlencoded before Basic encoding.
        $id = urldecode($basic[0]);
        $secret = urldecode($basic[1]);
        $client = $this->config['oauth_clients'][$id] ?? null;
        if (!is_array($client) || !is_string($client['secret'] ?? null) || !hash_equals($client['secret'], $secret)) {
            return null;
        }
        return ['id' => $id, 'secret' => $client['secret'], 'scope' => (string) ($client['scope'] ?? '')];
    }

    /**
     * 401 with a Basic challenge.
     *
     * @param string $message
     * @return HttpError
     */
    private function unauthorised(string $message): HttpError {
        return new HttpError(401, $message, ['WWW-Authenticate' => 'Basic realm="' . self::REALM . '"']);
    }
}
