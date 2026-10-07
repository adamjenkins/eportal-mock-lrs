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
use MockLrs\Config;
use MockLrs\Http\Request;
use MockLrs\Http\Response;
use MockLrs\Store;
use PHPUnit\Framework\TestCase;

/**
 * Base test case: an App on an in-memory SQLite store, plus request helpers.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class LrsTestCase extends TestCase {
    /** @var App */
    protected App $app;

    /** @var Store */
    protected Store $store;

    /** @var array<string,mixed> */
    protected array $config;

    /**
     * Fresh app per test.
     */
    protected function setUp(): void {
        $this->config = Config::from_array([
            'base_url' => 'http://127.0.0.1:8302',
            'basic_users' => ['moodle' => 'secret'],
            'oauth_clients' => [
                'moodle' => ['secret' => 'csecret', 'scope' => 'statements/write statements/read'],
                'reader' => ['secret' => 'rsecret', 'scope' => 'statements/read'],
            ],
            'strict_actor' => true,
            'page_size' => 3,
            'var_dir' => sys_get_temp_dir(),
        ]);
        $this->store = new Store('sqlite::memory:');
        $this->app = new App($this->config, $this->store);
    }

    /**
     * Send a request through the app.
     *
     * @param string $method
     * @param string $path
     * @param string $query
     * @param mixed $body Array/object (JSON-encoded) or raw string.
     * @param array<string,string> $headers Extra headers (override defaults).
     * @param bool $auth Add Basic credentials and the version header.
     * @return Response
     */
    protected function call(string $method, string $path, string $query = '', mixed $body = '', array $headers = [],
            bool $auth = true): Response {
        $defaults = [];
        if ($auth) {
            $defaults['Authorization'] = 'Basic ' . base64_encode('moodle:secret');
            $defaults['X-Experience-API-Version'] = '1.0.3';
        }
        if (!is_string($body)) {
            $body = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            $defaults['Content-Type'] = 'application/json';
        }
        return $this->app->handle(new Request($method, $path, $query, array_merge($defaults, $headers), $body));
    }

    /**
     * A minimal valid statement.
     *
     * @param string $id
     * @param string $uuid actor.account.name
     * @param array<string,mixed> $extra Top-level overrides.
     * @return array<string,mixed>
     */
    protected static function statement(string $id, string $uuid = '1fcdd088-66fc-41ec-b362-ebfd340b9cee',
            array $extra = []): array {
        return array_merge([
            'id' => $id,
            'actor' => ['objectType' => 'Agent', 'account' => ['homePage' => 'https://example.platform.jp',
                'name' => $uuid]],
            'verb' => ['id' => 'http://adlnet.gov/expapi/verbs/answered', 'display' => ['en' => 'answered']],
            'object' => ['objectType' => 'Activity', 'id' => 'http://cbt.mock.local/tao.rdf#i0001'],
            'timestamp' => '2026-06-01T01:00:00.000+00:00',
        ], $extra);
    }

    /**
     * The V6 資料8 samples, decoded as objects.
     *
     * @return array<string,\stdClass>
     */
    protected static function samples(): array {
        $out = [];
        foreach (glob(__DIR__ . '/fixtures/v6-appx8_*.json') as $file) {
            $out[basename($file)] = json_decode((string) file_get_contents($file));
        }
        return $out;
    }
}
