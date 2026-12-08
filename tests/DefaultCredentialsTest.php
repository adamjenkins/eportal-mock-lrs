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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the published `change-me` credentials of config.dist.json: they are refused to
 * clients that are not on the loopback interface, and loading them is logged loudly.
 *
 * The client address is passed as the sixth positional argument of Request so that these tests
 * run (and fail on the missing guard, not on a signature error) against a Request that does not
 * know about client addresses yet.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(App::class)]
#[CoversClass(Config::class)]
final class DefaultCredentialsTest extends TestCase {
    /** @var string|null Temporary files to remove. */
    private ?string $tmp = null;

    /** @var string|false Previous error_log ini value. */
    private string|false $errorlog = false;

    /**
     * Restore the error log and remove temporary files.
     */
    protected function tearDown(): void {
        if ($this->errorlog !== false) {
            ini_set('error_log', $this->errorlog);
        }
        if ($this->tmp !== null) {
            foreach (glob($this->tmp . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tmp);
        }
    }

    /**
     * An app configured with the given Basic password and OAuth secret.
     *
     * @param string $password
     * @return App
     */
    private static function app(string $password): App {
        $config = Config::from_array([
            'base_url' => 'http://127.0.0.1:8302',
            'basic_users' => ['moodle' => $password],
            'oauth_clients' => ['moodle' => ['secret' => $password, 'scope' => 'statements/write statements/read']],
            'var_dir' => sys_get_temp_dir(),
        ]);
        return new App($config, new Store('sqlite::memory:'));
    }

    /**
     * GET /xapi/statements with Basic credentials from the given client address.
     *
     * @param App $app
     * @param string $password
     * @param string|null $remote Client address; null = the Request default.
     * @return Response
     */
    private static function get(App $app, string $password, ?string $remote): Response {
        $headers = [
            'Authorization' => 'Basic ' . base64_encode('moodle:' . $password),
            'X-Experience-API-Version' => '1.0.3',
        ];
        $request = $remote === null
            ? new Request('GET', '/xapi/statements', '', $headers, '')
            : new Request('GET', '/xapi/statements', '', $headers, '', $remote);
        return $app->handle($request);
    }

    /**
     * Test: a non-loopback client gets HTTP 500 with a clear message while change-me is configured.
     */
    public function test_change_me_refused_from_non_loopback_client(): void {
        $app = self::app('change-me');
        foreach (['203.0.113.9', '192.0.2.10', '2001:db8::1', ''] as $remote) {
            $r = self::get($app, 'change-me', $remote);
            $this->assertSame(500, $r->status, 'client ' . $remote);
            $this->assertStringContainsString('change-me', (string) ($r->data()['error'] ?? ''), 'client ' . $remote);
        }
        // The token endpoint is refused too.
        $r = $app->handle(new Request('POST', '/oauth/token', '', [
            'Authorization' => 'Basic ' . base64_encode('moodle:change-me'),
            'Content-Type' => 'application/x-www-form-urlencoded',
        ], 'grant_type=client_credentials', '203.0.113.9'));
        $this->assertSame(500, $r->status);
    }

    /**
     * Test: loopback clients keep working with change-me (local development).
     */
    public function test_change_me_served_to_loopback_client(): void {
        $app = self::app('change-me');
        $this->assertSame(200, self::get($app, 'change-me', null)->status);
        foreach (['127.0.0.1', '127.1.2.3', '::1', '::ffff:127.0.0.1'] as $remote) {
            $this->assertSame(200, self::get($app, 'change-me', $remote)->status, 'client ' . $remote);
        }
    }

    /**
     * Test: once the credentials are changed, any client address is served.
     */
    public function test_own_credentials_served_to_any_client(): void {
        $app = self::app('a-real-secret');
        $this->assertSame(200, self::get($app, 'a-real-secret', '203.0.113.9')->status);
    }

    /**
     * Test: loading a config that still holds change-me writes a warning to the PHP error log.
     */
    public function test_loading_change_me_config_is_logged(): void {
        $this->tmp = sys_get_temp_dir() . '/mocklrs-cfg-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
        $path = $this->tmp . '/config.json';
        file_put_contents($path, json_encode(['basic_users' => ['moodle' => 'change-me']]));
        $log = $this->tmp . '/php-error.log';
        $this->errorlog = ini_get('error_log');
        ini_set('error_log', $log);
        Config::load($path);
        $this->assertFileExists($log);
        $this->assertStringContainsString('change-me', (string) file_get_contents($log));
    }
}
