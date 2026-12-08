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
 * Router.
 *
 * While the configuration still holds the published `change-me` credentials, every request from a
 * client that is not on the loopback interface gets HTTP 500 with an explanation (see Config).
 *
 * | Method   | Path                    | Handler |
 * |----------|-------------------------|---------|
 * | GET/HEAD | /xapi/about             | `{"version":["1.0.3"]}`, no auth, no version header needed |
 * | any      | forbidden resources     | 403 (ForbiddenController) |
 * | PUT/POST/GET/HEAD | /xapi/statements | StatementsController (version header + auth) |
 * | POST     | /oauth/token            | TokenController |
 * | GET      | /_mock/statements       | every stored statement with seq/stored/voided |
 * | POST     | /_mock/reset            | clear statements and tokens |
 * | GET      | /                       | short JSON description |
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class App {
    /** @var Auth */
    private Auth $auth;

    /**
     * Constructor.
     *
     * @param array<string,mixed> $config From Config::load() / Config::from_array().
     * @param Store $store
     */
    public function __construct(private array $config, private Store $store) {
        $this->auth = new Auth($config, $store);
    }

    /**
     * Build from the configuration file and the var/ store.
     *
     * @return self
     */
    public static function from_environment(): self {
        $config = Config::load();
        return new self($config, Store::from_config($config));
    }

    /**
     * Handle a request.
     *
     * @param Request $request
     * @return Response
     */
    public function handle(Request $request): Response {
        try {
            if (!$request->is_loopback() && Config::uses_default_credentials($this->config)) {
                $response = Response::json(500, ['error' => 'refusing to serve: the configuration still holds the '
                    . 'published credentials "' . Config::DEFAULT_SECRET . '". Set your own passwords and client '
                    . 'secrets in config/config.json, or call the stub from 127.0.0.1 only.']);
            } else {
                $response = $this->route($request);
            }
        } catch (HttpError $e) {
            $response = $e->response();
        } catch (\Throwable $e) {
            error_log('eportal-mock-lrs: ' . $e);
            $response = Response::json(500, ['error' => 'internal error']);
        }
        if (str_starts_with($this->local_path($request), '/xapi/')) {
            $response->headers['X-Experience-API-Version'] = '1.0.3';
        }
        if ($request->method === 'HEAD') {
            $response->headers['Content-Length'] = (string) strlen($response->body);
            $response->body = '';
        }
        return $response;
    }

    /**
     * Request path relative to the base_url path.
     *
     * @param Request $request
     * @return string
     */
    private function local_path(Request $request): string {
        $prefix = Config::path_prefix($this->config);
        $path = $request->path;
        if ($prefix !== '' && str_starts_with($path, $prefix)) {
            $path = substr($path, strlen($prefix));
        }
        $path = '/' . ltrim($path, '/');
        return $path === '/' ? $path : rtrim($path, '/');
    }

    /**
     * Dispatch.
     *
     * @param Request $request
     * @return Response
     */
    private function route(Request $request): Response {
        $path = $this->local_path($request);
        $method = $request->method;

        if ($path === '/xapi/about') {
            $this->allow($method, ['GET', 'HEAD']);
            return Response::json(200, ['version' => ['1.0.3']]);
        }
        if (ForbiddenController::is_forbidden($path)) {
            return (new ForbiddenController())->respond();
        }
        if ($path === '/xapi/statements') {
            $this->allow($method, ['GET', 'HEAD', 'PUT', 'POST']);
            $this->check_version($request);
            $principal = $this->auth->authenticate($request);
            $write = in_array($method, ['PUT', 'POST'], true);
            Auth::require_scope($principal, $write);
            $controller = new StatementsController($this->config, $this->store,
                new StatementValidator((bool) $this->config['strict_actor']));
            return match ($method) {
                'PUT' => $controller->put($request, $principal),
                'POST' => $controller->post($request, $principal),
                default => $controller->get($request),
            };
        }
        if (str_starts_with($path, '/xapi/')) {
            throw new HttpError(404, 'resource not provided by this stub');
        }
        if ($path === '/oauth/token') {
            $this->allow($method, ['POST']);
            return (new TokenController($this->config, $this->store, $this->auth))->token($request);
        }
        if ($path === '/_mock/statements') {
            $this->allow($method, ['GET', 'HEAD']);
            $rows = array_map(fn($row) => [
                'seq' => (int) $row['seq'],
                'stored' => $row['stored'],
                'voided' => (bool) $row['voided'],
                'statement' => json_decode($row['json']),
            ], $this->store->all());
            return Response::json(200, $rows);
        }
        if ($path === '/_mock/reset') {
            $this->allow($method, ['POST']);
            $this->store->reset();
            return new Response(204);
        }
        if ($path === '/') {
            $this->allow($method, ['GET', 'HEAD']);
            return Response::json(200, [
                'name' => 'eportal-mock-lrs',
                'status' => 'a stub for testing, not a conformant xAPI LRS',
                'xapi' => $this->config['base_url'] . '/xapi/',
                'token' => $this->config['base_url'] . '/oauth/token',
                'strict_actor' => (bool) $this->config['strict_actor'],
            ]);
        }
        throw new HttpError(404, 'not found');
    }

    /**
     * 405 unless the method is allowed.
     *
     * @param string $method
     * @param array<int,string> $allowed
     */
    private function allow(string $method, array $allowed): void {
        if (!in_array($method, $allowed, true)) {
            throw new HttpError(405, 'method not allowed', ['Allow' => implode(', ', $allowed)]);
        }
    }

    /**
     * Require X-Experience-API-Version 1.0 or 1.0.x (Communication §3.3).
     *
     * @param Request $request
     */
    private function check_version(Request $request): void {
        $version = $request->header('X-Experience-API-Version');
        if ($version === null || !preg_match('/^1\.0(\.\d+)?$/', trim($version))) {
            throw new HttpError(400, 'X-Experience-API-Version 1.0.x header required');
        }
    }
}
