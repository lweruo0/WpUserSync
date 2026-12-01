# WpUserSync (Admidio 5.0 kompatibel)

Dieses Plugin ist eine klassische `adm_plugins`-Variante für **Admidio 5.0.x** ohne Abhängigkeit vom neuen Plugin-Manager-Stack.

## Enthalten

- `index.php` – Infoseite mit Konfigurationsstatus
- `api/api.php` – JSON-API für Benutzer, Felder, Rollen, Kategorien, Arbeitsdienste, Mitgliedsart-Wechsel und Rechnungen an die Buchhaltung (via `.htaccess`)
- `classes/Service/MembershipTypeService.php` – Mitgliedsart-Wechsel über `AdmHistory\MembershipApi`
- `classes/Service/WorkHoursService.php` – Arbeitsdienst-Stunden über das Plugin Mitgliedsbeitrag (`WorkHoursApi`)
- `classes/Service/MemberSearchService.php` – Mitgliedersuche nach Nummer oder Namensteil (`/core/members/search`)
- `classes/Service/RoleMembersService.php` – Mitglieder einer Rolle am Stichtag (`/core/roles/{role}/members`)
- `classes/Service/FieldSelection.php` – Auswahl der Profilfelder für Listen (Lese-Allowlist)
- `classes/Service/ProfilePhotoService.php` – Profilfoto in 600 × 770 px lesen, setzen und löschen
- `classes/Service/BuchhaltungInvoiceService.php` – Rechnungen der WordPress-Seite an das Plugin Buchhaltung (`InvoiceApi`)
- `classes/Service/ApiUser.php` – setzt den technischen API-Benutzer als angemeldeten Benutzer
- `bootstrap-admidio.php` – Bootstrap für klassische Admidio-Strukturen
- `bootstrap-plugin.php` – lokaler PSR-4-Autoloader

## Installation

1. Ordner `WpUserSync` nach `adm_plugins/` kopieren.
2. Konfiguration in `adm_my_files/config.php` ergänzen (siehe Plugin-Infoseite in Admidio).
3. Ein langes gemeinsames Secret (`$plg_wpusersync_api_secret`) setzen.


## Konfiguration .htaccess erweitern
```
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteRule ^adm_plugins/wpusersync/api/v1/(.*)$ /adm_plugins/wpusersync/api/api.php [QSA,L]
</IfModule>
```

## Beispiel: Konfiguration in adm_my_files/config.php

```php
$plg_wpusersync_enabled = true;
$plg_wpusersync_require_https = true;
$plg_wpusersync_assign_default_roles = true;
$plg_wpusersync_api_secret = 'mein-langes-zufaelliges-shared-secret';
$plg_wpusersync_nonce_max_age = 300;
// API-Benutzer für alle Änderungen (Pflicht für POST/DELETE, siehe unten)
$plg_wpusersync_api_user_uuid = '00000000-0000-0000-0000-000000000000';
// optional, Standard: adm_plugins/adm-history
// $plg_wpusersync_admhistory_dir = __DIR__ . '/../adm_plugins/adm-history';
// optional, Standard: Ordner MembershipFee bzw. Mitgliedsbeitrag neben WpUserSync
// $plg_wpusersync_membershipfee_dir = __DIR__ . '/../adm_plugins/MembershipFee';
// optional, Standard: Ordner buchhaltung neben WpUserSync
// $plg_wpusersync_buchhaltung_dir = __DIR__ . '/../adm_plugins/buchhaltung';
```

## API-Benutzer

Die API hat keine Admidio-Anmeldung. Nach erfolgreicher Signaturprüfung setzt `api/api.php` deshalb den Benutzer aus `$plg_wpusersync_api_user_uuid` als angemeldeten Benutzer (`$gCurrentUser`). Admidio trägt ihn bei allen Änderungen aus WordPress im Änderungsprotokoll ein.

- Schreibende Anfragen (POST, DELETE) werden ohne gültigen API-Benutzer mit `500` und `code: api_user_not_configured` bzw. `api_user_invalid` abgelehnt.
- Lesende Anfragen (GET) laufen mit dem API-Benutzer, falls konfiguriert, sonst als Gast.
- Rechte des API-Benutzers prüfen der Mitgliedsart-Wechsel (über adm-history), der Arbeitsdienst (über das Plugin Mitgliedsbeitrag) und die Rechnungen an die Buchhaltung (Recht „Belege einreichen“, auch beim Lesen). Das Profilfoto setzen und löschen darf er nur, wenn er das Profil des Mitglieds bearbeiten darf. Die übrigen Endpunkte schreiben weiterhin ohne Rechteprüfung.

Empfehlung: eigenen Admidio-Benutzer (z. B. „WordPress API“) ohne Login-Daten anlegen und ihm eine Rolle mit dem Recht „Rollen zuordnen“ für die betroffenen Rollen geben.

## API-Authentifizierung

```http
GET /adm_plugins/wpusersync/api/v1/core/users/{uuid}
X-Api-Client-Id: <feste_client_id>
X-Api-Timestamp: <unixzeit>
X-Api-Nonce: <zufaelliger_nonce>
X-Api-Body-Sha256: <sha256_hex_des_raw_json>
X-Api-Signature: <hmac_sha256_hex>
Content-Type: application/json
```

Signatur-Basis (jeweils mit `\n` getrennt):

```text
METHOD
PATH
CLIENT_ID
TIMESTAMP
NONCE
BODY_SHA256
```

## REST-API Endpunkte (v1)

**URLs verwenden das Routing-Pattern via .htaccess:**
```
/adm_plugins/wpusersync/api/v1/...
```

**Alle Endpunkte erfordern HMAC-Request-Signing** (siehe Authentifizierung oben).

### Profilfeld-Allowlist

Die Allowlist wird auf der Administratorseite `/adm_plugins/wpusersync/index.php` über getrennte Checkboxen für Lese- und Schreibzugriff gepflegt. Beim Speichern legt das Plugin `adm_my_files/wpusersync-profile-fields.json` an beziehungsweise aktualisiert diese Datei. Der PHP-Prozess muss Schreibrechte auf `adm_my_files` haben.

Eine fehlende Allowlist-Datei sperrt Profilfeld-Lese- und Schreibzugriffe standardmäßig (fail-closed). Für `POST /core/users/new` müssen `FIRST_NAME`, `LAST_NAME` und `BIRTHDAY` in der Schreib-Allowlist aktiviert sein. Benutzerlisten und Suchergebnisse geben diese Profilfelder nur zurück, wenn sie jeweils in der Lese-Allowlist stehen.

### Benutzer und Stammdaten

- `GET /core/users` – Liste aller Benutzer (mit `?limit=50&offset=0`)
- `GET /core/users/{uuid}` – Benutzer anhand seiner UUID auslesen
- `GET /core/search?firstName=...&lastName=...&birthday=...` – Benutzer anhand Name und Geburtstag suchen
- `GET /core/members/search?q=...&limit=10&fields=...&members=current` – Mitgliedersuche für WordPress (siehe unten)
- `POST /core/users/new` – Benutzer anlegen (erfordert `firstName`, `lastName` und `birthday`)
- `GET /core/roles` – Rollen auflisten
- `GET /core/roles/{role}/members?date=...` – Mitglieder einer Rolle am Stichtag (siehe unten)
- `GET /core/categories` – Kategorien auflisten
- `GET /core/categories/{type}` – Kategorien nach Typ auflisten

### Mitgliedersuche

`GET /core/members/search` – für die Namenssuche in WordPress-Formularen und die Zuordnung von Anmeldungen
(`classes/Service/MemberSearchService.php`).

- `q` (Pflicht): Mitgliedsnummer (nur Ziffern, exakt, führende Nullen egal) oder Name. Bei Namen muss jedes Wort
  (höchstens 4) im Vor- oder Nachnamen vorkommen, Groß-/Kleinschreibung egal. 2 bis 100 Zeichen, Nummern auch einstellig.
- `limit`: 1 bis 50, Standard 10. `more: true` heißt, es gibt weitere Treffer.
- `fields`: Profilfelder (interne Namen, durch Komma getrennt), Standard `FIRST_NAME,LAST_NAME,MEMBERNUMBER1`.
  Ausgegeben werden nur Felder der **Lese-Allowlist**; andere fallen ohne Hinweis weg.
- `members`: `current` (Standard) = heute Mitglied in einer Rolle der Organisation (ohne Veranstaltungsrollen),
  `all` = alle gültigen Benutzer.
- Reihenfolge: ganzer Name exakt, Vor- oder Nachname exakt, Nachname beginnt mit dem Suchtext, Rest; jeweils nach
  Nachname, Vorname.

```json
{"status": "success", "query": "Ott", "members": "current", "count": 2, "more": true,
 "data": [{"uuid": "…", "fields": {"FIRST_NAME": "Evelyn", "LAST_NAME": "Ott", "MEMBERNUMBER1": "614"}}]}
```

Fehler: `422 validation_failed` (Suchtext zu kurz/lang, `limit` oder `members` ungültig).

### Mitglieder einer Rolle am Stichtag

`GET /core/roles/{role}/members?date=JJJJ-MM-TT&fields=...&limit=1000&offset=0` (`classes/Service/RoleMembersService.php`)

- `role`: UUID der Rolle oder ihr Name (URL-kodiert); nur gültige Rollen der Organisation. Ein mehrdeutiger Name
  ergibt `409 role_ambiguous` mit den passenden Rollen in `details.roles`; unbekannt `404 role_not_found`.
- `date`: Stichtag, Standard heute. Mitglied ist, wessen Mitgliedschaft in der Rolle den Tag einschließt.
- `fields`: Standard `FIRST_NAME,LAST_NAME,BIRTHDAY` (die `uuid` kommt immer); nur Felder der Lese-Allowlist.
- `limit` 1 bis 2000 (Standard 1000), `offset`; `total` ist die Gesamtzahl. Sortiert nach Nachname, Vorname.

```json
{"status": "success", "role": {"uuid": "…", "name": "Aktiv", "category": "Mitgliedschaft"}, "date": "2026-12-31",
 "total": 430, "count": 430, "offset": 0, "limit": 1000,
 "data": [{"uuid": "…", "begin": "2011-07-01", "end": "9999-12-31", "leader": false,
           "fields": {"FIRST_NAME": "Roberto", "LAST_NAME": "Abate", "BIRTHDAY": "1987-01-20"}}]}
```

### Benutzerdefinierte Felder

- `GET /core/users/{uuid}/fields` – Profilfelder des Benutzers auslesen
- `GET /core/users/{uuid}/fields/{name}` – Einzelnes Profilfeld auslesen
- `POST /core/users/{uuid}/fields` – Profilfelder setzen (mit `{"data":{"FELDNAME":"Wert"}}`)
- `POST /core/users/{uuid}/fields/{name}` – Einzelnes Profilfeld setzen (mit `{"data":"Wert"}`)

### Mitgliedschaften und Arbeitsdienste

- `GET /core/users/{uuid}/memberships` – Mitgliedschaften des Benutzers auslesen
- `GET /core/users/{uuid}/memberships/{year}` – Mitgliedschaften für ein Jahr auslesen
- `POST /core/users/{uuid}/memberships` – Rollenmitgliedschaften zuweisen (mit `{"roles":{"Rollenname":{"start_date":"YYYY-MM-DD","end_date":"YYYY-MM-DD"}}}`)
- `POST /core/users/{uuid}/mitgliedschaftbfv` – BFV-Mitgliedschaft und Beitragsrollen verwalten
- Arbeitsdienst: siehe eigener Abschnitt unten.

### Arbeitsdienst (über Plugin Mitgliedsbeitrag)

Die Stunden stehen im Plugin Mitgliedsbeitrag (Tabelle `adm_plugin_membershipfee_workhours`, Seite „Arbeitsdienst erfassen“). WpUserSync ruft dessen Schnittstelle `Plugins\MembershipFee\classes\Work\WorkHoursApi` auf; alle Regeln stehen dort. Die frühere Tabelle `adm_user_arbeitsdienst` des alten Plugins „arbeitsdienst“ wird nicht mehr verwendet.

Voraussetzungen:
- Plugin Mitgliedsbeitrag ab der Version mit `classes/Work/WorkHoursApi.php` in `adm_plugins/MembershipFee` (oder `Mitgliedsbeitrag`, oder `$plg_wpusersync_membershipfee_dir`). Fehlt es, antworten die Endpunkte mit `501` und `code: membershipfee_missing`.
- Zum Schreiben braucht der API-Benutzer die Zugriffsrolle des Beitragsplugins oder muss den Menüpunkt „Arbeitsdienst erfassen“ sehen dürfen (in der Menüverwaltung unter „Sichtbar für“ eintragen). Sonst `403`, `code: forbidden`.

Endpunkte:
- `GET /core/users/{uuid}/arbeitsdienst` – alle Jahre mit Einträgen und das aktuelle Jahr
- `GET /core/users/{uuid}/arbeitsdienst/{year}` – ein Leistungsjahr
- `POST /core/users/{uuid}/arbeitsdienst` – Eintrag anlegen oder (mit `id`) ändern
- `POST /core/users/{uuid}/arbeitsdienst/{year}` – wie oben; das Datum muss im Jahr liegen
- `DELETE /core/users/{uuid}/arbeitsdienst/{id}` – Eintrag löschen
- `GET /core/arbeitsdienst/{year}?fields=...` – Jahresübersicht aller Mitglieder (ab Mitgliedsbeitrag 6.11.0): je Mitglied
  `user_uuid`, `target_hours`, `done_hours` (nur `teilgenommen`), `missing_hours`, `entries`, `status` (Anzahl je Status) und
  `fields` (Standard `FIRST_NAME,LAST_NAME,MEMBERNUMBER1`, nur Lese-Allowlist); dazu `year`, `locked`, `count`. Mitglieder
  sind alle, die im Jahr in einer Rolle der Organisation waren, und alle mit Einträgen im Jahr. Rechte wie beim Schreiben.
- `POST /core/users/{uuid}/arbeitsdienst/soll` – Sollstunden setzen (Profilfeld „Sollstunden Arbeitsdienst“), Body `{"target_hours": 10}`; `null` leert das Feld. Antwort wie beim Lesen des aktuellen Jahres mit `action: "target_updated"`. Hinweis: „Sollstunden abgleichen“ in Admidio kann den Wert später wieder nach den Regeln setzen.

Anlegen (Datum und Einsatz sind Pflicht, Stunden beim Status `teilgenommen`; `name` wird wie `activity` akzeptiert).
Ab Mitgliedsbeitrag 6.10.0 hat jeder Eintrag einen `status`: `angemeldet`, `teilgenommen` (Standard), `entschuldigt`,
`unentschuldigt`; nur `teilgenommen` hat Stunden und zählt für `done_hours`. Mit `status` prüft `check_duplicates`
nur Datum und Einsatz (Statuswechsel per `id` ändern).

```json
{"data": {"date": "2026-04-18", "hours": 2.5, "activity": "Gewässerputzete", "comment": "Ufer Nord"},
 "check_duplicates": true}
```

Ändern (nur die geänderten Felder): `{"data": {"id": 123, "hours": 4}}`

Mit `check_duplicates` (alt: `check_dublicates`) wird ein Eintrag mit gleichem Datum, Einsatz und Stunden nicht doppelt angelegt; die Antwort hat dann `action: "exists"` und den vorhandenen Eintrag. Wiederholtes Senden aus WordPress ist damit unschädlich. Die `id` aus der Antwort sollte WordPress speichern, um später zu ändern oder zu löschen.

Antwort (lesen und schreiben):

```json
{"status": "success", "action": "created",
 "entry": {"id": 123, "date": "2026-04-18", "year": 2026, "hours": 2.5, "activity": "Gewässerputzete", "comment": "Ufer Nord", "created_at": "…", "changed_at": null},
 "user_uuid": "…", "target_hours": 10,
 "years": [{"year": 2026, "done_hours": 2.5, "missing_hours": 7.5, "locked": false, "entries": [ … ]}]}
```

- `action` gibt es nur beim Schreiben: `created`, `updated`, `exists`, `deleted`.
- `target_hours` ist das Profilfeld „Sollstunden Arbeitsdienst“ (ein Wert, nicht je Jahr; `null`, wenn leer). `missing_hours` rechnet wie die Jahresübersicht mit diesem Wert.
- `locked: true` heißt: Das Jahr ist abgerechnet (Arbeitsdienst exportiert oder eingezogen). Schreiben und Löschen antworten dann mit `409`, `code: year_locked`; Korrekturen nur noch in Admidio.
- Weitere Fehler: `404 user_not_found`, `404 not_found` (Eintrag gehört nicht zum Mitglied), `422 not_member_in_year` (Mitglied im Leistungsjahr in keiner Rolle), `422 validation_failed`.
- Beträge (Ersatzbeitrag) gibt die API nicht aus.

### Profilfoto

Admidio verkleinert Profilfotos beim Hochladen über die Oberfläche fest auf höchstens 130 × 170 px. Über die API
wird das Foto stattdessen in **600 × 770 px** (Passbildformat 35 × 45) gespeichert, an derselben Stelle wie in
Admidio (Einstellung „Speicherort der Profilfotos“: Datenbank `usr_photo` oder Datei
`adm_my_files/user_profile_photos/{usr_id}.jpg`). Admidio zeigt es unverändert an; die Größe auf der Seite legt
das HTML fest.

- `GET /core/users/{uuid}/photo` – ob ein Foto vorhanden ist
- `POST /core/users/{uuid}/photo` – Foto setzen
- `DELETE /core/users/{uuid}/photo` – Foto löschen

```json
{"photo_base64": "/9j/4AAQ…", "sha256": "<sha256 der Bilddaten, optional>"}
```

- JPEG oder PNG, höchstens 25 Megapixel; die Anfrage darf höchstens 1 MB groß sein (Base64 eingerechnet),
  also vorher verkleinern. Das Bild wird mittig auf 600:770 zugeschnitten, auf genau 600 × 770 px gebracht
  (kleinere werden vergrößert) und als JPEG (Qualität 90) gespeichert.
- Antwort (alle drei): `{"status": "success", "action": "updated"|"deleted"|"not_found", "user_uuid": "…",
  "exists": true, "storage": "database"|"folder", "width": 600, "height": 770, "bytes": 81234, "sha256": "…"}`
  (`action` nur beim Schreiben und Löschen).
- Fehler: `404 user_not_found`, `422 validation_failed` (kein Bild, falsches Format, zu groß, Prüfsumme passt
  nicht), `403 forbidden` (API-Benutzer darf das Profil nicht bearbeiten), `413 payload_too_large`.

### Rechnungen eines Mitglieds (über Plugin Mitgliedsbeitrag)

Die WordPress-Seite zeigt dem angemeldeten Mitglied seine Beitrags- und Arbeitsdienstrechnungen. Regeln stehen im
Plugin Mitgliedsbeitrag (`Plugins\MembershipFee\classes\Invoices\MemberInvoicesApi`, ab 7.0.0); diese API reicht nur
weiter. Ob der Anfragende das Mitglied ist, prüft WordPress. Die PDFs bleiben in Admidio; WordPress reicht sie beim
Herunterladen nur durch und speichert nichts.

| Methode | Pfad | Zweck |
|---|---|---|
| GET | `/adm_plugins/wpusersync/api/v1/mf/users/{uuid}/invoices` | Rechnungen mit ihren Belegen, neueste zuerst |
| GET | `/adm_plugins/wpusersync/api/v1/mf/users/{uuid}/invoices/{type}/{number}` | ein Beleg als PDF |

Liste (je Rechnung):

```json
{"number": "2026-B-0012", "kind": "beitrag", "year": 2026, "date": "2026-02-01", "due_date": "2026-03-01",
 "amount": 85.0, "open_amount": 0.0, "status": "bezahlt", "method": "SEPA", "dunning": false,
 "documents": [
   {"type": "rechnung", "number": "2026-B-0012", "date": "2026-02-01", "amount": 85.0},
   {"type": "mahnung", "number": "2026-B-0012", "date": "2026-04-10", "due_date": "2026-04-24"},
   {"type": "storno", "number": "2026-BS-0001", "date": "2026-05-02", "amount": -20.0, "reason": "Nachlass"}]}
```

- `kind` `beitrag` oder `arbeitsdienst`; `status` `offen`, `im_einzug`, `bezahlt` oder `storniert`;
  `dunning` true, solange eine Mahnung läuft.
- Beleg: `type` `rechnung` oder `mahnung` mit der Rechnungsnummer, `storno` mit der Stornonummer
  (`JJJJ-BS|ADS-0000`). Antwort `{"type", "number", "invoice_no", "file_name", "mime", "size", "sha256",
  "content_base64"}`; fehlt die Datei in Admidio, wird sie dort erzeugt und abgelegt.
- Fehler: `404 user_not_found`, `404 document_not_found` (auch bei Belegen eines anderen Mitglieds),
  `422 validation_failed`, `501 membershipfee_missing` / `membershipfee_outdated`.

### Rechnungen an die Buchhaltung (über Plugin Buchhaltung)

Die WordPress-Seite sendet jede erzeugte Rechnung, Mahnung und Stornorechnung als PDF; die Buchhaltung legt sie ab, und
der Kassier hängt sie beim Buchen des Zahlungseingangs als Beleg an. Regeln und Antworten stehen im Plugin Buchhaltung
(`AdmBuchhaltung\Api\InvoiceApi`, dort KONZEPT_WORDPRESS_RECHNUNGEN.md); diese API reicht nur weiter.

| Methode | Pfad | Zweck |
|---|---|---|
| POST | `/adm_plugins/wpusersync/api/v1/buchhaltung/rechnungen` | Rechnung einliefern |
| GET | `/adm_plugins/wpusersync/api/v1/buchhaltung/rechnungen/{nummer}` | vorhandene Dokumente zu einer Nummer |

```json
{"nummer": "2026-P-0294", "art": "erlaubnis", "dokument": "rechnung", "datum": "2026-05-03",
 "name": "Max Muster", "betrag": "45.00", "pdf_base64": "JVBERi0x…", "sha256": "<sha256 des PDF>"}
```

- `nummer` `JJJJ-P|L|H-0000` bzw. `JJJJ-J-00000`; `dokument` `rechnung` (Standard), `mahnung` oder `storniert`.
- PDF höchstens 700 KB (die API nimmt höchstens 1 MB je Anfrage an).
- Antwort `201` neu (`action: created`), `200` schon vorhanden mit gleicher Prüfsumme (`action: exists`, Wiederholen ist
  gefahrlos), `409 conflict` andere Datei unter Nummer und Dokument, `422 validation_failed` mit `details.errors` je Feld,
  `403 forbidden` ohne Recht, `501 buchhaltung_missing` ohne Plugin.

Voraussetzungen: Plugin Buchhaltung ab Schema-Version 7 in `adm_plugins/buchhaltung` (oder
`$plg_wpusersync_buchhaltung_dir`); der API-Benutzer ist in der Buchhaltung unter Stammdaten → Zugriff bei
**„Belege einreichen“** eingetragen (über eine seiner Rollen).

### Mitgliedsart wechseln (über Plugin adm-history)

Voraussetzung: Das Plugin „Mitglieder-Historie“ liegt in `adm_plugins/adm-history` (oder in `$plg_wpusersync_admhistory_dir`). Erlaubte Wechsel, Pflicht- und optionale Beitragsrollen stehen ausschließlich in `adm-history/mitgliedsarten.php` und werden von `AdmHistory\MembershipApi` geprüft. Ein Wechsel gilt immer ab dem 1. Januar, nur für das aktuelle Jahr und das Folgejahr.

Geändert wird im Namen des API-Benutzers (siehe „API-Benutzer“). Für den Wechsel braucht er das Recht, Mitglieder aller Mitgliedsart-, gemeinsamen und Beitragsrollen zuzuordnen.

- `GET /core/mitgliedsarten` – konfigurierte Mitgliedsarten mit Rollen, Pflicht-/optionalen Beitragsrollen und erlaubten Zielen
- `GET /core/users/{uuid}/mitgliedsart` – je Jahr (aktuell, Folgejahr): Mitgliedsart am 31.12., Zusatzbeiträge und `options` (bisherige Art plus erlaubte Ziele mit ihren optionalen Beitragsrollen) – geeignet, um in WordPress die Auswahl aufzubauen
- `POST /core/users/{uuid}/mitgliedsart` – Mitgliedsart und Zusatzbeiträge setzen:
  - `year` (Pflicht): aktuelles Jahr oder Folgejahr
  - `art` (Pflicht): Kürzel oder Name, z. B. `"A"` oder `"Aktiv"`; `""` = Kündigung
  - `fee` (optional): genau diese optionalen Beitragsrollen gelten danach im Jahr, `[]` entfernt alle. Fehlt `fee`, bleiben bisherige Zusatzbeiträge, soweit sie zur neuen Mitgliedsart gehören.

```json
{"year": 2027, "art": "A", "fee": ["Bootsbeitrag"]}
```

Antwort: `art`, `name`, `fees`, `operations` (Anzahl Datenbankänderungen, `0` = nichts zu tun) und der neue Stand `years` wie beim GET. Fachliche Fehler (nicht erlaubter Wechsel, unpassender Zusatzbeitrag, fehlende Rechte) antworten mit `422` und `code: membership_change_failed`.

Schreibzugriffe verwenden JSON im Request-Body. Der Router unterstützt nur die oben aufgeführten HTTP-Methoden und Routen; nicht aufgeführte Routen antworten mit `404`.

### Beispiel-Requests

**Benutzer auslesen:**
```bash
curl -X GET https://example.org/adm_plugins/wpusersync/api/v1/core/users/00000000-0000-0000-0000-000000000000 \
  -H "X-Api-Client-Id: wordpress-prod" \
  -H "X-Api-Timestamp: $(date +%s)" \
  -H "X-Api-Nonce: $(openssl rand -hex 16)" \
  -H "X-Api-Body-Sha256: $(echo -n '' | sha256sum | cut -d' ' -f1)" \
  -H "X-Api-Signature: <HMAC-SHA256>" \
  -H "Content-Type: application/json"
```

**Custom-Field setzen:**
```bash
PAYLOAD='{"data":"neuer-wert"}'
curl -X POST https://example.org/adm_plugins/wpusersync/api/v1/core/users/00000000-0000-0000-0000-000000000000/fields/mein_feld \
  -H "X-Api-Client-Id: wordpress-prod" \
  -H "X-Api-Timestamp: $(date +%s)" \
  -H "X-Api-Nonce: $(openssl rand -hex 16)" \
  -H "X-Api-Body-Sha256: $(echo -n "$PAYLOAD" | sha256sum | cut -d' ' -f1)" \
  -H "X-Api-Signature: <HMAC-SHA256>" \
  -H "Content-Type: application/json" \
  -d "$PAYLOAD"
```
