<?php
declare(strict_types=1);

namespace WpUserSync\classes\Service;

use InvalidArgumentException;
use Plugins\MembershipFee\classes\Invoices\MemberInvoicesApi;
use Plugins\MembershipFee\classes\Work\WorkApiException;

/**
 * Rechnungen eines Mitglieds aus dem Plugin Mitgliedsbeitrag (ab 7.0.0) für die WordPress-Seite.
 *
 * Die fachlichen Regeln (welche Belege, welche Datei, Zuordnung zum Mitglied) stehen ausschließlich in
 * Plugins\MembershipFee\classes\Invoices\MemberInvoicesApi. Diese Klasse lädt das Plugin, reicht die Anfrage weiter
 * und setzt dessen Fehler in ApiException um.
 *
 * Ob der Anfragende das Mitglied ist, prüft WordPress (angemeldeter Benutzer mit dieser UUID). WordPress speichert
 * die PDFs nicht, sondern reicht sie beim Herunterladen nur durch.
 *
 * Endpunkte:
 *   GET /mf/users/{uuid}/invoices                    – Rechnungen mit Belegen (Rechnung, Mahnung, Stornorechnungen)
 *   GET /mf/users/{uuid}/invoices/{type}/{number}    – ein Beleg als PDF (Base64), type rechnung|mahnung|storno
 */
final class MemberInvoiceService
{
    /** Ordnernamen des Beitragsplugins, die ohne Konfiguration gesucht werden */
    private const PLUGIN_FOLDERS = array('MembershipFee', 'Mitgliedsbeitrag', 'mitgliedsbeitrag', 'membershipfee');

    private const API_FILE = '/classes/Invoices/MemberInvoicesApi.php';

    /**
     * @param string $pluginDir Ordner des Plugins Mitgliedsbeitrag ('' = automatisch suchen)
     */
    public function __construct(string $pluginDir = '')
    {
        $pluginDir = rtrim($pluginDir !== '' ? $pluginDir : self::findPluginDir(), '/\\');
        if ($pluginDir === '' || !is_dir($pluginDir . '/classes')) {
            throw new ApiException('Plugin Mitgliedsbeitrag is not installed.', 'membershipfee_missing', 501, array('path' => $pluginDir));
        }
        if (!is_file($pluginDir . self::API_FILE)) {
            throw new ApiException('Plugin Mitgliedsbeitrag is too old (needs 7.0.0 for invoices).', 'membershipfee_outdated', 501);
        }

        spl_autoload_register(static function (string $class) use ($pluginDir): void {
            $prefix = 'Plugins\\MembershipFee\\';
            if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
                return;
            }
            $file = $pluginDir . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }

    /**
     * GET /mf/users/{uuid}/invoices
     *
     * @return array<string, mixed>
     */
    public function listInvoices(string $uuid): array
    {
        $result = $this->call(static fn (): array => MemberInvoicesApi::listInvoices($uuid));
        return array('status' => 'success', 'count' => count($result['invoices'])) + $result;
    }

    /**
     * GET /mf/users/{uuid}/invoices/{type}/{number}
     *
     * @return array<string, mixed>
     */
    public function document(string $uuid, string $type, string $number): array
    {
        return array('status' => 'success') + $this->call(static fn (): array => MemberInvoicesApi::document($uuid, strtolower($type), $number));
    }

    /**
     * Ordner des Beitragsplugins neben WpUserSync suchen.
     */
    public static function findPluginDir(): string
    {
        $pluginsDir = dirname(__DIR__, 3);
        foreach (self::PLUGIN_FOLDERS as $folder) {
            if (is_file($pluginsDir . '/' . $folder . self::API_FILE)) {
                return $pluginsDir . '/' . $folder;
            }
        }
        return '';
    }

    /**
     * @param callable(): array<string, mixed> $callback
     * @return array<string, mixed>
     */
    private function call(callable $callback): array
    {
        try {
            return $callback();
        } catch (WorkApiException $e) {
            throw new ApiException($e->getMessage(), $e->getErrorCode(), $e->getHttpStatus(), $e->getDetails());
        } catch (InvalidArgumentException $e) {
            throw new ApiException($e->getMessage(), 'validation_failed', 422);
        }
    }
}
