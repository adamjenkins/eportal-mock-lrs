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

use MockLrs\Http\Response;

/**
 * 403 for the xAPI resources the 相互運用標準モデル forbids storing in an LRS:
 * State, Agents, Activities, Agent Profile, Activity Profile (Ver. 6.00 Ⅱ-4.1.4 p.104,
 * SPEC LRS-5). Any method, any parameters.
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ForbiddenController {
    /** @var array<int,string> Forbidden resource paths (relative to the base path). */
    public const PATHS = [
        '/xapi/activities/state',
        '/xapi/agents',
        '/xapi/agents/profile',
        '/xapi/activities',
        '/xapi/activities/profile',
    ];

    /** Error text (dev-docs/gakushu-e-portal/RELATIONS.md §7.4). */
    public const MESSAGE = 'forbidden by 相互運用標準モデル Ver.6.00 Ⅱ-4.1.4';

    /**
     * Whether a path is forbidden.
     *
     * @param string $path
     * @return bool
     */
    public static function is_forbidden(string $path): bool {
        return in_array(rtrim($path, '/'), self::PATHS, true);
    }

    /**
     * The 403 response.
     *
     * @return Response
     */
    public function respond(): Response {
        return Response::json(403, ['error' => self::MESSAGE], ['X-Experience-API-Version' => '1.0.3']);
    }
}
