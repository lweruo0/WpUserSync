<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap-admidio.php';
require_once __DIR__ . '/../bootstrap-plugin.php';

use WpUserSync\classes\Service\ApiException;
use WpUserSync\classes\Service\BuchhaltungInvoiceService;
use WpUserSync\classes\Service\FieldAllowlist;
use WpUserSync\classes\Service\ApiRouter;
use WpUserSync\classes\Service\ApiUser;
use WpUserSync\classes\Service\NonceValidator;
use WpUserSync\classes\Service\ProfilePhotoService;
use WpUserSync\classes\Service\RoleMembersService;
use WpUserSync\classes\Service\JsonResponder;
use WpUserSync\classes\Service\MemberInvoiceService;
use WpUserSync\classes\Service\MemberSearchService;
use WpUserSync\classes\Service\MembershipTypeService;
use WpUserSync\classes\Service\UserReadService;
use WpUserSync\classes\Service\UserWriteService;
use WpUserSync\classes\Service\WorkHoursService;

global $plg_wpusersync_enabled;
global $plg_wpusersync_api_secret;
global $plg_wpusersync_nonce_max_age;
global $plg_wpusersync_require_https;
global $plg_wpusersync_api_user_uuid;
global $plg_wpusersync_admhistory_dir;
global $plg_wpusersync_membershipfee_dir;
global $plg_wpusersync_buchhaltung_dir;

try {

    if (!($plg_wpusersync_enabled ?? true)) {
        throw new ApiException('Plugin is disabled.', 'plugin_disabled', 403);
    }

    $maxBodyBytes = 1024 * 1024;
    $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;

    if (
        $contentLength !== null
        && ctype_digit((string) $contentLength)
        && (int) $contentLength > $maxBodyBytes
    ) {
        throw new ApiException('Request body too large.', 'payload_too_large', 413);
    }

    // Höchstens ein Byte über dem Limit lesen, damit ein zu großer Body erkannt wird.
    $rawBody = file_get_contents(
        'php://input',
        false,
        null,
        0,
        $maxBodyBytes + 1
    );

    if ($rawBody === false) {
        throw new ApiException('Could not read request body.', 'request_body_read_failed', 400);
    }

    if (strlen($rawBody) > $maxBodyBytes) {
        throw new ApiException('Request body too large.', 'payload_too_large', 413);
    }

    NonceValidator::assertValidSignature(
        (string) ($plg_wpusersync_api_secret ?? ''),
        (int) ($plg_wpusersync_nonce_max_age ?? 300),
        $rawBody
    );

    if ($plg_wpusersync_require_https && (!isset($_SERVER['HTTPS']) || $_SERVER['HTTPS'] !== 'on')) {
        throw new ApiException('HTTPS is required.', 'https_required', 400);
    }

    // Technischen API-Benutzer als angemeldeten Benutzer setzen (Änderungsprotokoll, Rechteprüfung).
    // Schreibende Anfragen sind ohne konfigurierten API-Benutzer gesperrt; lesende laufen dann als Gast.
    $requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $apiUserUuid = trim((string) ($plg_wpusersync_api_user_uuid ?? ''));
    if ($apiUserUuid !== '' || $requestMethod !== 'GET') {
        ApiUser::activate($apiUserUuid);
    }

    $payload = $rawBody !== '' ? json_decode($rawBody, true) : array();
    if (!is_array($payload)) {
        $payload = array();
    }    
    global $gDb, $gProfileFields; // Assuming $gDb is defined in the bootstrap files
    $allowlists = (new FieldAllowlist(FieldAllowlist::getSettingsPath(dirname(__DIR__))))->load();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') == 'GET') {
        $Service = new UserReadService($gDb, $gProfileFields, $_GET, $allowlists['read']);
    } else if (($_SERVER['REQUEST_METHOD'] ?? 'GET') == 'POST') {
        $Service = new UserWriteService($gDb, $gProfileFields, $_POST, $payload, $allowlists['write']);
    } else if (($_SERVER['REQUEST_METHOD'] ?? 'GET') == 'DELETE') {
        $Service = new UserWriteService($gDb, $gProfileFields, $_POST, $payload, $allowlists['write']);
    }
     else {
        throw new ApiException('Only GET/POST/DELETE methods are allowed.', 'method_not_allowed', 405);
    }


    // Mitgliedsart-Wechsel über das Plugin adm-history (wird nur bei Bedarf geladen)
    $membershipTypeService = static function () use ($payload): MembershipTypeService {
        global $plg_wpusersync_admhistory_dir;
        return new MembershipTypeService(
            $payload,
            (string) ($plg_wpusersync_admhistory_dir ?? dirname(__DIR__, 2) . '/adm-history')
        );
    };

    // Arbeitsdienst-Stunden über das Plugin Mitgliedsbeitrag (wird nur bei Bedarf geladen)
    $workHoursService = static function () use ($payload): WorkHoursService {
        global $plg_wpusersync_membershipfee_dir;
        return new WorkHoursService($payload, (string) ($plg_wpusersync_membershipfee_dir ?? ''));
    };

    // Rechnungen eines Mitglieds aus dem Plugin Mitgliedsbeitrag (wird nur bei Bedarf geladen)
    $memberInvoiceService = static function (): MemberInvoiceService {
        global $plg_wpusersync_membershipfee_dir;
        return new MemberInvoiceService((string) ($plg_wpusersync_membershipfee_dir ?? ''));
    };

    // Rechnungen der WordPress-Seite an das Plugin Buchhaltung (wird nur bei Bedarf geladen)
    $invoiceService = static function () use ($payload): BuchhaltungInvoiceService {
        global $plg_wpusersync_buchhaltung_dir;
        return new BuchhaltungInvoiceService($payload, (string) ($plg_wpusersync_buchhaltung_dir ?? ''));
    };

    // Profilfoto in 600 × 770 px (statt der 130 × 170 px der Admidio-Oberfläche)
    $profilePhotoService = static function () use ($payload): ProfilePhotoService {
        global $gDb, $gProfileFields;
        return new ProfilePhotoService($gDb, $gProfileFields, $payload);
    };

    $result = null;
    $statusCode = 200;
    $router = new ApiRouter();

    // ganzzahliger Pfadparameter (z. B. Jahr, ID); sonst 422
    $pathInt = static function (string $name) use ($router): int {
        $value = (string) $router->getPathParam($name);
        if (!ctype_digit($value)) {
            throw new ApiException('Path parameter "' . $name . '" must be an integer.', 'validation_failed', 422);
        }
        return (int) $value;
    };
    if ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/categories')) {
        $result = $Service->listCategories();
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/categories/{type}')) {
        $type = (string) $router->getPathParam('type');
        $result = $Service->listCategories($type);
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/roles/{role}/members')) {
        global $gCurrentOrgId;
        $result = (new RoleMembersService($gDb, $gProfileFields, $_GET, $allowlists['read'], (int) $gCurrentOrgId))->members((string) $router->getPathParam('role'));
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/roles')) {
        $result = $Service->listRoles();
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/members/search')) {
        global $gCurrentOrgId;
        $result = (new MemberSearchService($gDb, $gProfileFields, $_GET, $allowlists['read'], (int) $gCurrentOrgId))->search();
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/search')) {
        $result = $Service->searchUser();
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/users')) {
        $result = $Service->listUsers();
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $Service->getUser($uuid);
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/fields')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $Service->getUserFields($uuid);
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/fields/{name}')) {
        $uuid = (string) $router->getPathParam('uuid');
        $name = (string) $router->getPathParam('name');
        $result = $Service->getUserField($uuid, $name);
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/memberships')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $Service->getUserMemberships($uuid);
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/memberships/{year}')) {
        $uuid = (string) $router->getPathParam('uuid');
        $year = (int) $router->getPathParam('year');
        $result = $Service->getUserMemberships($uuid, $year);
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/arbeitsdienst/{year}')) {
        $result = $workHoursService()->overview($pathInt('year'), $gDb, $gProfileFields, $_GET, $allowlists['read']);
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/arbeitsdienst')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $workHoursService()->read($uuid);
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/arbeitsdienst/{year}')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $workHoursService()->read($uuid, $pathInt('year'));
    } elseif ($router->match('POST', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/mitgliedschaftbfv')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $Service->MitgliedschaftBFV($uuid);    
    } elseif ($router->match('POST', '/adm_plugins/wpusersync/api/v1/core/users/new')) {
        $result = $Service->createUser();
    } elseif ($router->match('POST', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/fields')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $Service->setUserField($uuid);
    } elseif ($router->match('POST', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/fields/{name}')) {
        $uuid = (string) $router->getPathParam('uuid');
        $name = (string) $router->getPathParam('name');
        $result = $Service->setUserFieldByName($uuid, $name);
    } elseif ($router->match('POST', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/memberships')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $Service->updateMemberships($uuid);
    } elseif ($router->match('POST', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/arbeitsdienst')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $workHoursService()->write($uuid);
    } elseif ($router->match('POST', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/arbeitsdienst/soll')) {
        // vor der Route mit {year}, sonst würde "soll" als Jahr gelesen
        $uuid = (string) $router->getPathParam('uuid');
        $result = $workHoursService()->writeTarget($uuid);
    } elseif ($router->match('POST', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/arbeitsdienst/{year}')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $workHoursService()->write($uuid, $pathInt('year'));
    } elseif ($router->match('DELETE', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/arbeitsdienst/{id}')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $workHoursService()->delete($uuid, $pathInt('id'));
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/photo')) {
        $result = $profilePhotoService()->read((string) $router->getPathParam('uuid'));
    } elseif ($router->match('POST', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/photo')) {
        $result = $profilePhotoService()->write((string) $router->getPathParam('uuid'));
    } elseif ($router->match('DELETE', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/photo')) {
        $result = $profilePhotoService()->delete((string) $router->getPathParam('uuid'));
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/mitgliedsarten')) {
        $result = $membershipTypeService()->listMembershipTypes();
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/mitgliedsart')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $membershipTypeService()->getMembershipOptions($uuid);
    } elseif ($router->match('POST', '/adm_plugins/wpusersync/api/v1/core/users/{uuid}/mitgliedsart')) {
        $uuid = (string) $router->getPathParam('uuid');
        $result = $membershipTypeService()->changeMembershipType($uuid);
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/mf/users/{uuid}/invoices')) {
        $result = $memberInvoiceService()->listInvoices((string) $router->getPathParam('uuid'));
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/mf/users/{uuid}/invoices/{type}/{number}')) {
        $result = $memberInvoiceService()->document((string) $router->getPathParam('uuid'), (string) $router->getPathParam('type'), (string) $router->getPathParam('number'));
    } elseif ($router->match('POST', '/adm_plugins/wpusersync/api/v1/buchhaltung/rechnungen')) {
        [$result, $statusCode] = $invoiceService()->receive();
    } elseif ($router->match('GET', '/adm_plugins/wpusersync/api/v1/buchhaltung/rechnungen/{nummer}')) {
        $result = $invoiceService()->status((string) $router->getPathParam('nummer'));
    } else {
        throw new ApiException('Endpoint not found.', 'not_found', 404, array('path' => $router->getPath(), 'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    JsonResponder::send($result, $statusCode);
} catch (ApiException $e) {
    JsonResponder::sendError($e);
} catch (Throwable $e) {
    JsonResponder::send(array(
        'status' => 'error',
        'code' => 'server_error',
        'message' => $e->getMessage(),
    ), 500);
}