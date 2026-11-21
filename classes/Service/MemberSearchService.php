<?php
declare(strict_types=1);

namespace WpUserSync\classes\Service;

use Admidio\Infrastructure\Database;
use Admidio\ProfileFields\ValueObjects\ProfileFields;

/**
 * Mitgliedersuche für WordPress (Namenssuche in Formularen, Zuordnung von Anmeldungen).
 *
 *   GET /core/members/search?q=…&limit=10&fields=FIRST_NAME,LAST_NAME,MEMBERNUMBER1&members=current
 *
 * - q:       Mitgliedsnummer (nur Ziffern, exakt, führende Nullen egal) oder Name; bei Namen muss jedes Wort
 *            (höchstens 4) im Vor- oder Nachnamen vorkommen, Groß-/Kleinschreibung egal. 2 bis 100 Zeichen
 *            (Mitgliedsnummer auch einstellig).
 * - limit:   1 bis 50 (Standard 10); "more": true, wenn es weitere Treffer gibt.
 * - fields:  Profilfelder (interne Namen) der Antwort, Standard FIRST_NAME, LAST_NAME, MEMBERNUMBER1. Ausgegeben
 *            werden nur Felder der Lese-Allowlist; nicht erlaubte oder unbekannte fallen ohne Hinweis weg.
 * - members: current (Standard) = heute Mitglied in einer Rolle der Organisation (ohne Veranstaltungsrollen),
 *            all = alle gültigen Benutzer.
 *
 * Antwort: {status, query, members, count, more, data: [{uuid, fields: {NAME: Wert}}]}
 * Sortierung: ganzer Name exakt, dann Vor- oder Nachname exakt, dann Nachname beginnt mit dem Suchtext, dann der
 * Rest; jeweils nach Nachname, Vorname.
 */
final class MemberSearchService
{
    public const MAX_LIMIT = 50;
    public const DEFAULT_LIMIT = 10;
    public const MAX_WORDS = 4;
    public const DEFAULT_FIELDS = array('FIRST_NAME', 'LAST_NAME', 'MEMBERNUMBER1');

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
     * @return array<string, mixed>
     */
    public function search(): array
    {
        $q = self::normalizeQuery($this->query['q'] ?? '');
        $limit = self::normalizeLimit($this->query['limit'] ?? null);
        $members = (string) ($this->query['members'] ?? 'current');
        if (!in_array($members, array('current', 'all'), true)) {
            throw new ApiException('Parameter "members" must be "current" or "all".', 'validation_failed', 422);
        }
        $fields = $this->resolveFields($this->query['fields'] ?? null);

        $firstId = (int) $this->profileFields->getProperty('FIRST_NAME', 'usf_id');
        $lastId = (int) $this->profileFields->getProperty('LAST_NAME', 'usf_id');
        $numberId = (int) $this->profileFields->getProperty('MEMBERNUMBER1', 'usf_id');

        $sql = 'SELECT u.usr_id, u.usr_uuid
                  FROM ' . TBL_USERS . ' AS u
             LEFT JOIN ' . TBL_USER_DATA . ' AS fn ON fn.usd_usr_id = u.usr_id AND fn.usd_usf_id = ?
             LEFT JOIN ' . TBL_USER_DATA . ' AS ln ON ln.usd_usr_id = u.usr_id AND ln.usd_usf_id = ?
             LEFT JOIN ' . TBL_USER_DATA . ' AS nr ON nr.usd_usr_id = u.usr_id AND nr.usd_usf_id = ?
                 WHERE u.usr_valid = true';
        $params = array($firstId, $lastId, $numberId);

        $number = self::memberNumber($q);
        if ($number !== null) {
            if ($numberId <= 0) {
                throw new ApiException('Profile field MEMBERNUMBER1 does not exist.', 'field_not_found', 500);
            }
            // Mitgliedsnummer exakt, führende Nullen egal (Werte sind als Text gespeichert)
            $sql .= ' AND TRIM(LEADING \'0\' FROM TRIM(nr.usd_value)) = ?';
            $params[] = $number;
        } else {
            foreach (self::words($q) as $word) {
                $like = '%' . self::escapeLike(mb_strtolower($word)) . '%';
                $sql .= ' AND (LOWER(fn.usd_value) LIKE ? OR LOWER(ln.usd_value) LIKE ?)';
                $params[] = $like;
                $params[] = $like;
            }
        }

        if ($members === 'current') {
            $sql .= ' AND EXISTS (SELECT 1
                          FROM ' . TBL_MEMBERS . ' AS mem
                    INNER JOIN ' . TBL_ROLES . ' AS rol ON rol.rol_id = mem.mem_rol_id AND rol.rol_valid = true
                    INNER JOIN ' . TBL_CATEGORIES . ' AS cat ON cat.cat_id = rol.rol_cat_id
                                AND (cat.cat_org_id = ? OR cat.cat_org_id IS NULL)
                         WHERE mem.mem_usr_id = u.usr_id
                           AND mem.mem_begin <= ? AND mem.mem_end >= ?
                           AND cat.cat_type = \'ROL\' AND cat.cat_name_intern <> \'EVENTS\')';
            $today = date('Y-m-d');
            array_push($params, $this->orgId, $today, $today);
        }

        // Rangfolge: ganzer Name exakt, Vor- oder Nachname exakt, Nachname beginnt mit dem Suchtext, Rest;
        // innerhalb nach Nachname, Vorname
        $lower = mb_strtolower($q);
        $sql .= ' ORDER BY CASE WHEN LOWER(CONCAT(COALESCE(fn.usd_value, \'\'), \' \', COALESCE(ln.usd_value, \'\'))) = ? THEN 0
                                WHEN LOWER(ln.usd_value) = ? OR LOWER(fn.usd_value) = ? THEN 1
                                WHEN LOWER(ln.usd_value) LIKE ? THEN 2
                                ELSE 3 END,
                           ln.usd_value, fn.usd_value, u.usr_id
                  LIMIT ' . ($limit + 1);
        array_push($params, $lower, $lower, $lower, self::escapeLike($lower) . '%');

        $hits = array();
        $statement = $this->db->queryPrepared($sql, $params);
        while ($row = $statement->fetch()) {
            $hits[(int) $row['usr_id']] = (string) $row['usr_uuid'];
        }
        $more = count($hits) > $limit;
        $hits = array_slice($hits, 0, $limit, true);

        $values = $this->fieldValues(array_keys($hits), $fields);
        $data = array();
        foreach ($hits as $usrId => $uuid) {
            $row = array();
            foreach ($fields as $name => $usfId) {
                $row[$name] = $values[$usrId][$usfId] ?? '';
            }
            $data[] = array('uuid' => $uuid, 'fields' => $row);
        }

        return array(
            'status' => 'success',
            'query' => $q,
            'members' => $members,
            'count' => count($data),
            'more' => $more,
            'data' => $data,
        );
    }

    /**
     * Suchtext prüfen: 2 bis 100 Zeichen, Leerraum zusammengefasst.
     */
    public static function normalizeQuery(mixed $q): string
    {
        if (!is_scalar($q)) {
            throw new ApiException('Parameter "q" must be a string.', 'validation_failed', 422);
        }
        $q = trim(preg_replace('/\s+/u', ' ', (string) $q) ?? '');
        $length = mb_strlen($q);
        // eine einzelne Ziffer ist eine gültige Mitgliedsnummer
        if (($length < 2 && !ctype_digit($q)) || $length < 1 || $length > 100) {
            throw new ApiException('Parameter "q" must have 2 to 100 characters (or be a member number).', 'validation_failed', 422);
        }
        return $q;
    }

    public static function normalizeLimit(mixed $limit): int
    {
        if ($limit === null || $limit === '') {
            return self::DEFAULT_LIMIT;
        }
        if (!is_scalar($limit) || !ctype_digit((string) $limit)) {
            throw new ApiException('Parameter "limit" must be an integer.', 'validation_failed', 422);
        }
        return max(1, min(self::MAX_LIMIT, (int) $limit));
    }

    /**
     * Mitgliedsnummer ohne führende Nullen, wenn der Suchtext nur aus Ziffern besteht (sonst null).
     */
    public static function memberNumber(string $q): ?string
    {
        if (!preg_match('/^[0-9]{1,10}$/', $q)) {
            return null;
        }
        $number = ltrim($q, '0');
        return $number === '' ? '0' : $number;
    }

    /**
     * Suchwörter (höchstens MAX_WORDS, doppelte entfernt).
     *
     * @return array<int, string>
     */
    public static function words(string $q): array
    {
        $words = array_values(array_unique(array_filter(explode(' ', $q), static fn (string $w): bool => $w !== '')));
        return array_slice($words, 0, self::MAX_WORDS);
    }

    public static function escapeLike(string $value): string
    {
        return strtr($value, array('\\' => '\\\\', '%' => '\\%', '_' => '\\_'));
    }

    /**
     * Angefragte Felder auf vorhandene und lesbare beschränken (andere fallen ohne Hinweis weg).
     *
     * @return array<string, int> Name => usf_id
     */
    private function resolveFields(mixed $requested): array
    {
        if ($requested === null || $requested === '') {
            $names = self::DEFAULT_FIELDS;
        } elseif (is_string($requested)) {
            $names = array_values(array_unique(array_filter(array_map(static fn (string $n): string => strtoupper(trim($n)), explode(',', $requested)))));
        } else {
            throw new ApiException('Parameter "fields" must be a comma separated list.', 'validation_failed', 422);
        }

        $fields = array();
        foreach ($names as $name) {
            $usfId = (int) $this->profileFields->getProperty($name, 'usf_id');
            if ($usfId > 0 && in_array($name, $this->readFieldAllowlist, true)) {
                $fields[$name] = $usfId;
            }
        }
        return $fields;
    }

    /**
     * Profilwerte (Datenbankformat) der Treffer.
     *
     * @param array<int, int>    $usrIds
     * @param array<string, int> $fields
     * @return array<int, array<int, string>> usr_id => usf_id => Wert
     */
    private function fieldValues(array $usrIds, array $fields): array
    {
        if (count($usrIds) === 0 || count($fields) === 0) {
            return array();
        }
        $usfIds = array_values($fields);
        $sql = 'SELECT usd_usr_id, usd_usf_id, usd_value FROM ' . TBL_USER_DATA . '
                 WHERE usd_usr_id IN (' . implode(',', array_fill(0, count($usrIds), '?')) . ')
                   AND usd_usf_id IN (' . implode(',', array_fill(0, count($usfIds), '?')) . ')';
        $values = array();
        $statement = $this->db->queryPrepared($sql, array_merge($usrIds, $usfIds));
        while ($row = $statement->fetch()) {
            $values[(int) $row['usd_usr_id']][(int) $row['usd_usf_id']] = (string) $row['usd_value'];
        }
        return $values;
    }
}
