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

use RuntimeException;

/**
 * Configuration.
 *
 * Path: the `MOCK_CONFIG` environment variable, else `config/config.json`, else (with a
 * warning on STDERR / the PHP log) `config/config.dist.json`.
 *
 * config.dist.json ships the published password and client secret `change-me`. While any Basic
 * password or OAuth client secret still equals it, loading logs a warning and App refuses every
 * client that is not on the loopback interface (HTTP 500), so local runs keep working.
 *
 * Keys: base_url, basic_users {user: password}, oauth_clients {id: {secret, scope}},
 * strict_actor (bool, default true), page_size (int, default 100), plus the optional
 * var_dir (default `<repo>/var`), token_ttl (seconds, default 3600) and max_body_bytes
 * (default 10 MiB).
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class Config {
    /** @var array<string,mixed> Defaults for optional keys. */
    public const DEFAULTS = [
        'base_url' => 'http://127.0.0.1:8302',
        'basic_users' => [],
        'oauth_clients' => [],
        'strict_actor' => true,
        'page_size' => 100,
        'var_dir' => null,
        'token_ttl' => 3600,
        'max_body_bytes' => 10485760,
    ];

    /** The published placeholder password and secret of config.dist.json. */
    public const DEFAULT_SECRET = 'change-me';

    /**
     * Load the configuration file.
     *
     * @param string|null $path Explicit path (else MOCK_CONFIG / default locations).
     * @return array<string,mixed>
     */
    public static function load(?string $path = null): array {
        $root = dirname(__DIR__);
        $path ??= getenv('MOCK_CONFIG') ?: null;
        if ($path === null) {
            $path = $root . '/config/config.json';
            if (!is_file($path)) {
                $path = $root . '/config/config.dist.json';
                error_log('eportal-mock-lrs: config/config.json missing, using config.dist.json');
            }
        }
        if (!is_file($path)) {
            throw new RuntimeException('Config file not found: ' . $path);
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data)) {
            throw new RuntimeException('Config file is not a JSON object: ' . $path);
        }
        $config = self::from_array($data);
        if (self::uses_default_credentials($config)) {
            error_log('eportal-mock-lrs: WARNING: ' . $path . ' still holds the published password or client secret '
                . '"' . self::DEFAULT_SECRET . '". Requests from other hosts than 127.0.0.1 / ::1 are refused '
                . 'with HTTP 500 until you set your own in config/config.json.');
        }
        return $config;
    }

    /**
     * Whether any Basic password or OAuth client secret is still the published `change-me`.
     *
     * @param array<string,mixed> $config From from_array().
     * @return bool
     */
    public static function uses_default_credentials(array $config): bool {
        foreach ($config['basic_users'] as $password) {
            if ($password === self::DEFAULT_SECRET) {
                return true;
            }
        }
        foreach ($config['oauth_clients'] as $client) {
            if (is_array($client) && ($client['secret'] ?? null) === self::DEFAULT_SECRET) {
                return true;
            }
        }
        return false;
    }

    /**
     * Merge defaults and normalise types.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function from_array(array $data): array {
        $c = array_merge(self::DEFAULTS, $data);
        $c['base_url'] = rtrim((string) $c['base_url'], '/');
        $c['strict_actor'] = (bool) $c['strict_actor'];
        $c['page_size'] = max(1, (int) $c['page_size']);
        $c['token_ttl'] = max(1, (int) $c['token_ttl']);
        $c['max_body_bytes'] = max(1024, (int) $c['max_body_bytes']);
        $c['var_dir'] ??= dirname(__DIR__) . '/var';
        $c['basic_users'] = is_array($c['basic_users']) ? $c['basic_users'] : [];
        $c['oauth_clients'] = is_array($c['oauth_clients']) ? $c['oauth_clients'] : [];
        return $c;
    }

    /**
     * Path prefix of base_url ('' when the mock is served at the root).
     *
     * @param array<string,mixed> $config
     * @return string
     */
    public static function path_prefix(array $config): string {
        return rtrim((string) parse_url($config['base_url'], PHP_URL_PATH), '/');
    }
}
