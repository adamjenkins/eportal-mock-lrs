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
use MockLrs\Http\Response;

/**
 * `POST /oauth/token`: OAuth 2.0 client credentials grant (RFC 6749 §4.4) with
 * `client_secret_basic` client authentication.
 *
 * Response `{access_token, token_type: "bearer", expires_in: 3600, scope}` with
 * `Cache-Control: no-store`. Errors follow RFC 6749 §5.2.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class TokenController {
    /**
     * Constructor.
     *
     * @param array<string,mixed> $config
     * @param Store $store
     * @param Auth $auth
     */
    public function __construct(private array $config, private Store $store, private Auth $auth) {
    }

    /**
     * Handle a token request.
     *
     * @param Request $request
     * @return Response
     */
    public function token(Request $request): Response {
        $nostore = ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'];
        $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
        if ($type !== 'application/x-www-form-urlencoded') {
            return Response::json(400, ['error' => 'invalid_request',
                'error_description' => 'use application/x-www-form-urlencoded'], $nostore);
        }
        $client = $this->auth->client($request);
        if ($client === null) {
            return Response::json(401, ['error' => 'invalid_client'],
                $nostore + ['WWW-Authenticate' => 'Basic realm="' . Auth::REALM . '"']);
        }
        $form = $request->form();
        if (!isset($form['grant_type'])) {
            return Response::json(400, ['error' => 'invalid_request', 'error_description' => 'grant_type missing'],
                $nostore);
        }
        if ($form['grant_type'] !== 'client_credentials') {
            return Response::json(400, ['error' => 'unsupported_grant_type'], $nostore);
        }
        $granted = preg_split('/\s+/', trim($client['scope']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $scope = $granted;
        if (isset($form['scope']) && trim($form['scope']) !== '') {
            $scope = preg_split('/\s+/', trim($form['scope']), -1, PREG_SPLIT_NO_EMPTY);
            if (array_diff($scope, $granted)) {
                return Response::json(400, ['error' => 'invalid_scope'], $nostore);
            }
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $ttl = (int) $this->config['token_ttl'];
        $this->store->add_token($token, $client['id'], implode(' ', $scope), time() + $ttl);
        return Response::json(200, [
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => $ttl,
            'scope' => implode(' ', $scope),
        ], $nostore);
    }
}
