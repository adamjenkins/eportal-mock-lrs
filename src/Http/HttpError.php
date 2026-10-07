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

use RuntimeException;

/**
 * An error that maps to an HTTP status and a JSON body `{"error": message}`.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class HttpError extends RuntimeException {
    /**
     * Constructor.
     *
     * @param int $status HTTP status.
     * @param string $message Error text for the JSON body.
     * @param array<string,string> $headers Extra response headers.
     * @param array<int,string> $details Extra detail lines (e.g. validation errors).
     */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly array $headers = [],
        public readonly array $details = [],
    ) {
        parent::__construct($message, $status);
    }

    /**
     * As a response.
     *
     * @return Response
     */
    public function response(): Response {
        $body = ['error' => $this->getMessage()];
        if ($this->details) {
            $body['details'] = $this->details;
        }
        return Response::json($this->status, $body, $this->headers);
    }
}
