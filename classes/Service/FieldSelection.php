<?php
declare(strict_types=1);

namespace WpUserSync\classes\Service;

use Admidio\Infrastructure\Database;
use Admidio\ProfileFields\ValueObjects\ProfileFields;

/**
 * Auswahl und Werte von Profilfeldern für Listen-Antworten (Mitgliedersuche, Rollenmitglieder).
 *
 * Angefragt wird per Parameter "fields" (interne Namen, durch Komma getrennt). Ausgegeben werden nur vorhandene
 * Felder der Lese-Allowlist; andere fallen ohne Hinweis weg.
 */
final class FieldSelection
{
    /**
     * @param mixed                $requested Parameter "fields" (null/'' = Standard)
     * @param array<int, string>   $defaults  Standardfelder
     * @param array<int, string>   $allowlist Lese-Allowlist
     * @return array<string, int> Name => usf_id
     */
    public static function resolve(ProfileFields $profileFields, mixed $requested, array $defaults, array $allowlist): array
    {
        if ($requested === null || $requested === '') {
            $names = $defaults;
        } elseif (is_string($requested)) {
            $names = array_values(array_unique(array_filter(array_map(static fn (string $n): string => strtoupper(trim($n)), explode(',', $requested)))));
        } else {
            throw new ApiException('Parameter "fields" must be a comma separated list.', 'validation_failed', 422);
        }

        $fields = array();
        foreach ($names as $name) {
            $usfId = (int) $profileFields->getProperty($name, 'usf_id');
            if ($usfId > 0 && in_array($name, $allowlist, true)) {
                $fields[$name] = $usfId;
            }
        }
        return $fields;
    }

    /**
     * Profilwerte (Datenbankformat) mehrerer Benutzer.
     *
     * @param array<int, int>    $usrIds
     * @param array<string, int> $fields Name => usf_id
     * @return array<int, array<string, string>> usr_id => Name => Wert (fehlende als '')
     */
    public static function values(Database $db, array $usrIds, array $fields): array
    {
        $out = array();
        foreach ($usrIds as $usrId) {
            $out[(int) $usrId] = array_fill_keys(array_keys($fields), '');
        }
        if (count($usrIds) === 0 || count($fields) === 0) {
            return $out;
        }
        $names = array_flip($fields);
        foreach (array_chunk(array_values($usrIds), 500) as $chunk) {
            $usfIds = array_values($fields);
            $sql = 'SELECT usd_usr_id, usd_usf_id, usd_value FROM ' . TBL_USER_DATA . '
                     WHERE usd_usr_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
                       AND usd_usf_id IN (' . implode(',', array_fill(0, count($usfIds), '?')) . ')';
            $statement = $db->queryPrepared($sql, array_merge($chunk, $usfIds));
            while ($row = $statement->fetch()) {
                $name = $names[(int) $row['usd_usf_id']] ?? null;
                if ($name !== null) {
                    $out[(int) $row['usd_usr_id']][$name] = (string) $row['usd_value'];
                }
            }
        }
        return $out;
    }
}
