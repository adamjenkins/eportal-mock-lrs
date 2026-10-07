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

use PDO;
use RuntimeException;

/**
 * SQLite storage for statements and bearer tokens.
 *
 * Statements are stored as the JSON text the LRS will return (with `stored`, `authority`
 * and `version` set). Only statements and tokens are stored: no State, Agents, Activities
 * or profile documents (相互運用標準モデル Ver. 6.00 Ⅱ-4.1.4, SPEC LRS-5).
 *
 * @package    eportal_mock_lrs
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class Store {
    /** @var PDO Connection. */
    private PDO $pdo;

    /**
     * Constructor.
     *
     * @param string $dsn e.g. `sqlite:/path/var/lrs.sqlite` or `sqlite::memory:` (tests).
     */
    public function __construct(string $dsn) {
        $this->pdo = new PDO($dsn, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->install();
    }

    /**
     * Open the store in the configured var/ directory.
     *
     * @param array<string,mixed> $config
     * @return self
     */
    public static function from_config(array $config): self {
        $dir = $config['var_dir'];
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create ' . $dir);
        }
        return new self('sqlite:' . $dir . '/lrs.sqlite');
    }

    /**
     * Create the tables if missing.
     */
    private function install(): void {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS statements (
            seq INTEGER PRIMARY KEY AUTOINCREMENT,
            id TEXT NOT NULL UNIQUE,
            stored TEXT NOT NULL,
            stored_us INTEGER NOT NULL,
            voided INTEGER NOT NULL DEFAULT 0,
            json TEXT NOT NULL
        )');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS tokens (
            token TEXT PRIMARY KEY,
            client TEXT NOT NULL,
            scope TEXT NOT NULL,
            expires INTEGER NOT NULL
        )');
    }

    /**
     * Run a callable inside a transaction (all-or-nothing batches).
     *
     * @param callable $fn
     * @return mixed The callable's result.
     */
    public function transaction(callable $fn): mixed {
        $this->pdo->beginTransaction();
        try {
            $result = $fn();
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * One statement row by id (lower-cased).
     *
     * @param string $id
     * @return array{seq:int,id:string,stored:string,stored_us:int,voided:int,json:string}|null
     */
    public function get(string $id): ?array {
        $st = $this->pdo->prepare('SELECT * FROM statements WHERE id = ?');
        $st->execute([strtolower($id)]);
        $row = $st->fetch();
        return $row ?: null;
    }

    /**
     * Insert a statement.
     *
     * @param string $id
     * @param string $json Final JSON text.
     * @param string $stored ISO 8601 `stored` value.
     * @param int $storedus `stored` in microseconds since the epoch.
     */
    public function insert(string $id, string $json, string $stored, int $storedus): void {
        $st = $this->pdo->prepare('INSERT INTO statements (id, stored, stored_us, voided, json) VALUES (?, ?, ?, 0, ?)');
        $st->execute([strtolower($id), $stored, $storedus, $json]);
    }

    /**
     * Mark a statement voided.
     *
     * @param string $id
     */
    public function void(string $id): void {
        $st = $this->pdo->prepare('UPDATE statements SET voided = 1 WHERE id = ?');
        $st->execute([strtolower($id)]);
    }

    /**
     * Every statement row, in insertion order.
     *
     * @param int|null $maxseq Only rows with seq <= this.
     * @return array<int,array{seq:int,id:string,stored:string,stored_us:int,voided:int,json:string}>
     */
    public function all(?int $maxseq = null): array {
        if ($maxseq === null) {
            return $this->pdo->query('SELECT * FROM statements ORDER BY seq')->fetchAll();
        }
        $st = $this->pdo->prepare('SELECT * FROM statements WHERE seq <= ? ORDER BY seq');
        $st->execute([$maxseq]);
        return $st->fetchAll();
    }

    /**
     * Highest seq so far (0 when empty).
     *
     * @return int
     */
    public function max_seq(): int {
        return (int) $this->pdo->query('SELECT COALESCE(MAX(seq), 0) FROM statements')->fetchColumn();
    }

    /**
     * Store a bearer token.
     *
     * @param string $token
     * @param string $client
     * @param string $scope Space-separated.
     * @param int $expires Unix time.
     */
    public function add_token(string $token, string $client, string $scope, int $expires): void {
        $this->pdo->prepare('DELETE FROM tokens WHERE expires < ?')->execute([time()]);
        $st = $this->pdo->prepare('INSERT INTO tokens (token, client, scope, expires) VALUES (?, ?, ?, ?)');
        $st->execute([hash('sha256', $token), $client, $scope, $expires]);
    }

    /**
     * Find an unexpired token.
     *
     * @param string $token
     * @return array{client:string,scope:string,expires:int}|null
     */
    public function find_token(string $token): ?array {
        $st = $this->pdo->prepare('SELECT client, scope, expires FROM tokens WHERE token = ? AND expires >= ?');
        $st->execute([hash('sha256', $token), time()]);
        $row = $st->fetch();
        return $row ?: null;
    }

    /**
     * Delete everything (`POST /_mock/reset`).
     */
    public function reset(): void {
        $this->pdo->exec('DELETE FROM statements');
        $this->pdo->exec('DELETE FROM tokens');
        $this->pdo->exec("DELETE FROM sqlite_sequence WHERE name = 'statements'");
    }
}
