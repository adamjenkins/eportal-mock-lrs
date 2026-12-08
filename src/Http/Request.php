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

namespace MockLrs\Http;

/**
 * Immutable HTTP request (built from the PHP globals or directly in tests).
 *
 * Query parameters are kept as an ordered list so that duplicate and wrong-case names can be
 * rejected (xAPI Communication §3.2: unknown parameters MUST be rejected).
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class Request {
    /** @var array<int,array{0:string,1:string}> Query parameters as [name, value] pairs. */
    public readonly array $querylist;

    /** @var array<string,string> Headers with lower-case names. */
    public readonly array $headers;

    /**
     * Constructor.
     *
     * @param string $method Upper-case HTTP method.
     * @param string $path URL path without query string.
     * @param string $query Raw query string (no leading '?').
     * @param array<string,string> $headers Header name => value (any case).
     * @param string $body Raw request body.
     * @param string $remote Client IP address (REMOTE_ADDR); '' when unknown. In-process callers
     *     (tests, the self-test) default to the loopback address.
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        string $query = '',
        array $headers = [],
        public readonly string $body = '',
        public readonly string $remote = '127.0.0.1',
    ) {
        $this->querylist = self::parse_query($query);
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower((string) $name)] = (string) $value;
        }
        $this->headers = $lower;
    }

    /**
     * Build from the PHP globals (built-in server or any SAPI).
     *
     * @return self
     */
    public static function from_globals(): self {
        $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[str_replace('_', '-', substr($key, 5))] ??= $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'Content-Type', 'CONTENT_LENGTH' => 'Content-Length'] as $key => $name) {
            if (isset($_SERVER[$key])) {
                $headers[$name] ??= $_SERVER[$key];
            }
        }
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            rawurldecode($path),
            $_SERVER['QUERY_STRING'] ?? (string) parse_url($uri, PHP_URL_QUERY),
            $headers,
            (string) file_get_contents('php://input'),
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        );
    }

    /**
     * Whether the client is on the loopback interface (127.0.0.0/8, ::1 or ::ffff:127.0.0.0/104).
     *
     * An unknown ('') address is not loopback. Behind a reverse proxy on the same host every client
     * looks like loopback: do not put the stub behind one.
     *
     * @return bool
     */
    public function is_loopback(): bool {
        $addr = strtolower(trim($this->remote));
        if (str_starts_with($addr, '::ffff:')) {
            $addr = substr($addr, 7);
        }
        if (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return str_starts_with($addr, '127.');
        }
        return filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && inet_pton($addr) === inet_pton('::1');
    }

    /**
     * Parse a query string without PHP's name mangling.
     *
     * @param string $query
     * @return array<int,array{0:string,1:string}>
     */
    public static function parse_query(string $query): array {
        $out = [];
        if ($query === '') {
            return $out;
        }
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            $parts = explode('=', $pair, 2);
            $out[] = [urldecode($parts[0]), urldecode($parts[1] ?? '')];
        }
        return $out;
    }

    /**
     * Query parameters as name => value (the last one wins).
     *
     * @return array<string,string>
     */
    public function query(): array {
        $out = [];
        foreach ($this->querylist as [$name, $value]) {
            $out[$name] = $value;
        }
        return $out;
    }

    /**
     * Names that occur more than once in the query string.
     *
     * @return array<int,string>
     */
    public function duplicate_query_names(): array {
        $counts = array_count_values(array_column($this->querylist, 0));
        return array_keys(array_filter($counts, fn($n) => $n > 1));
    }

    /**
     * One header value.
     *
     * @param string $name Case-insensitive.
     * @return string|null
     */
    public function header(string $name): ?string {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Form-encoded body as name => value.
     *
     * @return array<string,string>
     */
    public function form(): array {
        $out = [];
        foreach (self::parse_query($this->body) as [$name, $value]) {
            $out[$name] = $value;
        }
        return $out;
    }
}
