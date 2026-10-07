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

/**
 * Dependency-free self-test (no PHPUnit, no server): runs requests through the App on an
 * in-memory SQLite store.
 *
 * Usage: php bin/self-test.php      (exit status 0 = all checks passed)
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use MockLrs\App;
use MockLrs\Config;
use MockLrs\Http\Request;
use MockLrs\Store;

require __DIR__ . '/../src/autoload.php';

$config = Config::from_array([
    'basic_users' => ['moodle' => 'secret'],
    'oauth_clients' => ['moodle' => ['secret' => 'csecret', 'scope' => 'statements/write statements/read']],
    'page_size' => 2,
    'var_dir' => sys_get_temp_dir(),
]);
$app = new App($config, new Store('sqlite::memory:'));
$basic = ['Authorization' => 'Basic ' . base64_encode('moodle:secret'), 'X-Experience-API-Version' => '1.0.3'];
$send = function (string $method, string $path, string $query = '', string $body = '', array $headers = [])
        use ($app) {
    return $app->handle(new Request($method, $path, $query, $headers, $body));
};

$failures = 0;
$check = function (string $label, bool $ok) use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL '), $label, PHP_EOL;
    $failures += $ok ? 0 : 1;
};

$samples = [];
foreach (glob(__DIR__ . '/../tests/fixtures/v6-appx8_*.json') as $file) {
    $samples[] = json_decode((string) file_get_contents($file));
}
$json = ['Content-Type' => 'application/json'];

$r = $send('GET', '/xapi/about');
$check('about: 200 without auth', $r->status === 200 && $r->data() === ['version' => ['1.0.3']]);
$r = $send('POST', '/xapi/statements', '', json_encode($samples), $basic + $json);
$check('POST the six 資料8 samples: 200 with 6 ids', $r->status === 200 && count((array) $r->data()) === 6);
$r = $send('POST', '/xapi/statements', '', json_encode($samples[0]), $basic + $json);
$check('re-POST an identical statement: 200', $r->status === 200);
$changed = json_decode(json_encode($samples[0]));
$changed->verb->id = 'http://adlnet.gov/expapi/verbs/completed';
$r = $send('PUT', '/xapi/statements', 'statementId=' . $samples[0]->id, json_encode($changed), $basic + $json);
$check('PUT a different statement with the same id: 409', $r->status === 409);
$bad = json_decode(json_encode($samples[1]));
$bad->actor = (object) ['mbox' => 'mailto:taro@example.jp'];
$r = $send('POST', '/xapi/statements', '', json_encode([$samples[2], $bad]), $basic + $json);
$check('batch with an mbox actor: 400 (strict_actor)', $r->status === 400);
$r = $send('GET', '/xapi/statements', '', '', ['Authorization' => $basic['Authorization']]);
$check('GET without version header: 400', $r->status === 400);
$agent = rawurlencode('{"account":{"name":"1fcdd088-66fc-11ec-b362-ebfd340b9cee"}}');
$r = $send('GET', '/xapi/statements', 'agent=' . $agent, '', $basic);
$check('agent filter by account.name: 2 per page + more', $r->status === 200
    && count($r->data()['statements']) === 2 && str_starts_with($r->data()['more'], '/xapi/statements?more='));
$r = $send('GET', '/xapi/agents', '', '', $basic);
$check('GET /xapi/agents: 403', $r->status === 403);
$r = $send('POST', '/oauth/token', '', 'grant_type=client_credentials', [
    'Authorization' => 'Basic ' . base64_encode('moodle:csecret'),
    'Content-Type' => 'application/x-www-form-urlencoded',
]);
$token = $r->data()['access_token'] ?? '';
$check('token endpoint: 200 bearer', $r->status === 200 && $token !== '');
$r = $send('GET', '/xapi/statements', 'limit=1', '', ['Authorization' => 'Bearer ' . $token,
    'X-Experience-API-Version' => '1.0.3']);
$check('GET with bearer token: 200', $r->status === 200);

echo $failures === 0 ? 'All checks passed.' : "{$failures} check(s) failed.", PHP_EOL;
exit($failures === 0 ? 0 : 1);
