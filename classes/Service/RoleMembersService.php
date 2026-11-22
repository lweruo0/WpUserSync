<?php
declare(strict_types=1);

namespace WpUserSync\classes\Service;

use Admidio\Infrastructure\Database;
use Admidio\ProfileFields\ValueObjects\ProfileFields;

/**
 * Mitglieder einer Rolle an einem Stichtag.
 *
 *   GET /core/roles/{role}/members?date=JJJJ-MM-TT&fields=FIRST_NAME,LAST_NAME,MEMBERNUMBER1&limit=1000&offset=0
 *
 * - role:   UUID der Rolle oder ihr Name (URL-kodiert); nur gültige Rollen der Organisation. Ist ein Name mehrdeutig,
 *           antwortet die API mit 409 und den passenden Rollen.
 * - date:   Stichtag, Standard heute. Mitglied ist, wessen Mitgliedschaft in der Rolle den Tag einschließt
 *           (Beginn ≤ Stichtag ≤ Ende).
 * - fields: Profilfelder der Antwort, Standard FIRST_NAME, LAST_NAME, BIRTHDAY (uuid immer); nur Felder der
 *           Lese-Allowlist.
 * - limit:  1 bis 2000 (Standard 1000), offset ab 0; "total" ist die Gesamtzahl.
 *
 * Antwort: {status, role: {uuid, name, category}, date, total, count, offset, limit,
 *           data: [{uuid, begin, end, leader, fields: {NAME: Wert}}]}, sortiert nach Nachname, Vorname.
 */
final class RoleMembersService
{
    public const MAX_LIMIT = 2000;
    public const DEFAULT_LIMIT = 1000;
    public const DEFAULT_FIELDS = array('FIRST_NAME', 'LAST_NAME', 'BIRTHDAY');

    /**
     * @param array<string, mixed> $query              GET-Parameter
     * @param array<int, string>   $readFieldAllowlist Profilfelder, die gelesen werden dürfen
     */
    public function __construct(
        private readonly Database $db,
        private readonly ProfileFields $profileFields,
        private readonly array $query,
        private readonly array $readFieldAllowlist,
        private readonly int $orgId,
    ) {
    }

    /**
     * @param string $role UUID oder Name der Rolle (Pfadparameter, URL-kodiert)
     * @return array<string, mixed>
     */
    public function members(string $role): array
    {
        $roleRow = $this->findRole(rawurldecode($role));
        $date = self::normalizeDate($this->query['date'] ?? null);
        $limit = self::normalizeInt($this->query['limit'] ?? null, 'limit', self::DEFAULT_LIMIT, 1, self::MAX_LIMIT);
        $offset = self::normalizeInt($this->query['offset'] ?? null, 'offset', 0, 0, PHP_INT_MAX);
        $fields = FieldSelection::resolve($this->profileFields, $this->query['fields'] ?? null, self::DEFAULT_FIELDS, $this->readFieldAllowlist);

        $from = ' FROM ' . TBL_MEMBERS . ' AS mem
            INNER JOIN ' . TBL_USERS . ' AS u ON u.usr_id = mem.mem_usr_id AND u.usr_valid = true
             LEFT JOIN ' . TBL_USER_DATA . ' AS fn ON fn.usd_usr_id = u.usr_id AND fn.usd_usf_id = ?
             LEFT JOIN ' . TBL_USER_DATA . ' AS ln ON ln.usd_usr_id = u.usr_id AND ln.usd_usf_id = ?
                 WHERE mem.mem_rol_id = ? AND mem.mem_begin <= ? AND mem.mem_end >= ?';
        $params = array(
            (int) $this->profileFields->getProperty('FIRST_NAME', 'usf_id'),
            (int) $this->profileFields->getProperty('LAST_NAME', 'usf_id'),
            (int) $roleRow['rol_id'],
            $date,
            $date,
        );

        $total = (int) $this->db->queryPrepared('SELECT COUNT(DISTINCT u.usr_id)' . $from, $params)->fetchColumn();

        $sql = 'SELECT u.usr_id, u.usr_uuid, MIN(mem.mem_begin) AS mem_begin, MAX(mem.mem_end) AS mem_end, MAX(CASE WHEN mem.mem_leader = true THEN 1 ELSE 0 END) AS leader,
                       MAX(ln.usd_value) AS last_name, MAX(fn.usd_value) AS first_name'
            . $from . '
              GROUP BY u.usr_id, u.usr_uuid
              ORDER BY last_name, first_name, u.usr_id
                 LIMIT ' . $limit . ' OFFSET ' . $offset;
        $rows = array();
        $statement = $this->db->queryPrepared($sql, $params);
        while ($row = $statement->fetch()) {
            $rows[(int) $row['usr_id']] = $row;
        }

        $values = FieldSelection::values($this->db, array_keys($rows), $fields);
        $data = array();
        foreach ($rows as $usrId => $row) {
            $data[] = array(
                'uuid' => (string) $row['usr_uuid'],
                'begin' => (string) $row['mem_begin'],
                'end' => (string) $row['mem_end'],
                'leader' => (int) $row['leader'] === 1,
                'fields' => $values[$usrId],
            );
        }

        return array(
            'status' => 'success',
            'role' => array('uuid' => (string) $roleRow['rol_uuid'], 'name' => (string) $roleRow['rol_name'], 'category' => (string) $roleRow['cat_name']),
            'date' => $date,
            'total' => $total,
            'count' => count($data),
            'offset' => $offset,
            'limit' => $limit,
            'data' => $data,
        );
    }

    /**
     * Rolle der Organisation nach UUID oder Name.
     *
     * @return array<string, mixed>
     */
    private function findRole(string $role): array
    {
        $role = trim($role);
        if ($role === '' || mb_strlen($role) > 100) {
            throw new ApiException('Role must be a UUID or a role name.', 'validation_failed', 422);
        }
        $isUuid = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $role) === 1;
        $sql = 'SELECT rol.rol_id, rol.rol_uuid, rol.rol_name, cat.cat_name
                  FROM ' . TBL_ROLES . ' AS rol
            INNER JOIN ' . TBL_CATEGORIES . ' AS cat ON cat.cat_id = rol.rol_cat_id AND (cat.cat_org_id = ? OR cat.cat_org_id IS NULL)
                 WHERE rol.rol_valid = true AND ' . ($isUuid ? 'rol.rol_uuid = ?' : 'rol.rol_name = ?');
        $rows = $this->db->queryPrepared($sql, array($this->orgId, $isUuid ? strtolower($role) : $role))->fetchAll();
        if (count($rows) === 0) {
            throw new ApiException('Role not found.', 'role_not_found', 404, array('role' => $role));
        }
        if (count($rows) > 1) {
            throw new ApiException('Role name is ambiguous, use the role UUID.', 'role_ambiguous', 409, array(
                'roles' => array_map(static fn (array $r): array => array('uuid' => (string) $r['rol_uuid'], 'name' => (string) $r['rol_name'], 'category' => (string) $r['cat_name']), $rows),
            ));
        }
        return $rows[0];
    }

    public static function normalizeDate(mixed $date): string
    {
        if ($date === null || $date === '') {
            return date('Y-m-d');
        }
        $date = is_scalar($date) ? trim((string) $date) : '';
        $parsed = \DateTime::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new ApiException('Parameter "date" must be a date (YYYY-MM-DD).', 'validation_failed', 422);
        }
        return $date;
    }

    public static function normalizeInt(mixed $value, string $name, int $default, int $min, int $max): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_scalar($value) || !ctype_digit((string) $value)) {
            throw new ApiException('Parameter "' . $name . '" must be an integer.', 'validation_failed', 422);
        }
        return max($min, min($max, (int) $value));
    }
}
