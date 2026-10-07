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
 * HTTP response value object.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class Response {
    /**
     * Constructor.
     *
     * @param int $status
     * @param array<string,string> $headers
     * @param string $body
     */
    public function __construct(
        public int $status = 200,
        public array $headers = [],
        public string $body = '',
    ) {
    }

    /**
     * JSON response.
     *
     * @param int $status
     * @param mixed $data Arrays/objects to encode.
     * @param array<string,string> $headers
     * @return self
     */
    public static function json(int $status, mixed $data, array $headers = []): self {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
            | JSON_THROW_ON_ERROR);
        return new self($status, ['Content-Type' => 'application/json; charset=utf-8'] + $headers, $body);
    }

    /**
     * Decoded JSON body (tests and self-test).
     *
     * @return mixed
     */
    public function data(): mixed {
        return json_decode($this->body, true);
    }

    /**
     * Header value by case-insensitive name.
     *
     * @param string $name
     * @return string|null
     */
    public function header(string $name): ?string {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }
        return null;
    }

    /**
     * Send to the client (SAPI).
     *
     * @param bool $head Omit the body.
     */
    public function send(bool $head = false): void {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if (!$head && $this->status !== 204) {
            echo $this->body;
        }
    }
}
