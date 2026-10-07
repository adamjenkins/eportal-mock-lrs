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

use MockLrs\Auth;
use MockLrs\TokenController;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for Basic auth, the OAuth 2.0 token endpoint and bearer scopes.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(Auth::class)]
#[CoversClass(TokenController::class)]
final class AuthTest extends LrsTestCase {
    /**
     * Request a token.
     *
     * @param string $client
     * @param string $secret
     * @param string $form
     * @param string $type Content-Type.
     * @return \MockLrs\Http\Response
     */
    private function token(string $client, string $secret, string $form = 'grant_type=client_credentials',
            string $type = 'application/x-www-form-urlencoded'): \MockLrs\Http\Response {
        return $this->call('POST', '/oauth/token', '', $form, [
            'Authorization' => 'Basic ' . base64_encode(rawurlencode($client) . ':' . rawurlencode($secret)),
            'Content-Type' => $type,
        ], false);
    }

    /**
     * Test: basic auth.
     */
    public function test_basic_auth(): void {
        $this->assertSame(200, $this->call('GET', '/xapi/statements')->status);
        $r = $this->call('GET', '/xapi/statements', '', '', ['Authorization' => 'Basic '
            . base64_encode('moodle:wrong')]);
        $this->assertSame(401, $r->status);
        $this->assertStringStartsWith('Basic', (string) $r->header('WWW-Authenticate'));
        $r = $this->call('GET', '/xapi/statements', '', '', ['X-Experience-API-Version' => '1.0.3'], false);
        $this->assertSame(401, $r->status);
    }

    /**
     * Test: token flow and scopes.
     */
    public function test_token_flow_and_scopes(): void {
        $r = $this->token('moodle', 'csecret');
        $this->assertSame(200, $r->status, $r->body);
        $data = $r->data();
        $this->assertSame('bearer', $data['token_type']);
        $this->assertSame(3600, $data['expires_in']);
        $this->assertSame('statements/write statements/read', $data['scope']);
        $this->assertSame('no-store', $r->header('Cache-Control'));
        $bearer = ['Authorization' => 'Bearer ' . $data['access_token']];
        $this->assertSame(200, $this->call('POST', '/xapi/statements', '',
            self::statement('11111111-1111-4111-8111-111111111111'), $bearer)->status);
        $this->assertSame(200, $this->call('GET', '/xapi/statements', '', '', $bearer)->status);

        $reader = ['Authorization' => 'Bearer ' . $this->token('reader', 'rsecret')->data()['access_token']];
        $this->assertSame(200, $this->call('GET', '/xapi/statements', '', '', $reader)->status);
        $this->assertSame(403, $this->call('POST', '/xapi/statements', '',
            self::statement('22222222-2222-4222-8222-222222222222'), $reader)->status);

        // Narrower scope on request.
        $r = $this->token('moodle', 'csecret', 'grant_type=client_credentials&scope=statements%2Fread');
        $this->assertSame('statements/read', $r->data()['scope']);
    }

    /**
     * Test: token errors.
     */
    public function test_token_errors(): void {
        $this->assertSame(401, $this->token('moodle', 'wrong')->status);
        $this->assertSame('invalid_client', $this->token('nobody', 'x')->data()['error']);
        $this->assertSame('unsupported_grant_type', $this->token('moodle', 'csecret', 'grant_type=password')->data()['error']);
        $this->assertSame('invalid_request', $this->token('moodle', 'csecret', '')->data()['error']);
        $this->assertSame('invalid_scope', $this->token('reader', 'rsecret',
            'grant_type=client_credentials&scope=statements%2Fwrite')->data()['error']);
        $this->assertSame(400, $this->token('moodle', 'csecret', 'grant_type=client_credentials',
            'application/json')->status);
        $r = $this->call('GET', '/xapi/statements', '', '', ['Authorization' => 'Bearer not-a-token']);
        $this->assertSame(401, $r->status);
        $this->assertSame(405, $this->call('GET', '/oauth/token', '', '', [], false)->status);
    }

    /**
     * Test: header parsers.
     */
    public function test_header_parsers(): void {
        $this->assertSame(['a', 'b:c'], Auth::parse_basic('Basic ' . base64_encode('a:b:c')));
        $this->assertNull(Auth::parse_basic('Basic !!!'));
        $this->assertNull(Auth::parse_basic('Bearer abc'));
        $this->assertSame('abc.def', Auth::parse_bearer('Bearer abc.def'));
        $this->assertNull(Auth::parse_bearer(null));
    }
}
