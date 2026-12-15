<?php

declare(strict_types=1);

namespace App\Controller;

use App\Support\LegacySql;
use PDO;

/*
 * Sitenin e-posta sabitleri (genel{dbtable}), sadece okuma.
 *   GET /backend-api/mail-site?site=1
 * Natsisa e-posta şablonu önizlemesinde {{site_*}} değişkenlerini workspace'in gerçek değerleriyle doldurmak için.
 * Değerler reservationdetail mailBilgileri.site ile aynı kurallarla üretilir (domain: web. -> www., cdn: app/ config Cdn sabiti, yoksa cdn.<alan adı>/).
 */
final class MailSiteController extends Controller
{
    use LegacySql;

    /**
     * @Get
     * @query site int Site kimliği
     * @query minimize int 1: sadece id ve domain döner
     */
    public function index(): void
    {
        $pdo = $this->db->pdo();
        $siteId = $this->siteId();
        $minimize = (int) ($this->request->query('minimize') ?? $this->request->input('minimize', 0)) === 1;
        $suffix = $this->tableSuffix($pdo, $siteId);

        $genel = [];
        try {
            $row = $pdo->query('SELECT TOP 1 * FROM genel' . $suffix)->fetch(PDO::FETCH_ASSOC);
            $genel = is_array($row) ? array_change_key_case($row, CASE_LOWER) : [];
        } catch (\PDOException $e) {
            $genel = [];
        }
        $g = function (string $key) use ($genel): string {
            $key = strtolower($key);
            return isset($genel[$key]) ? trim((string) $genel[$key]) : '';
        };
        $domain = rtrim($g('domain'), '/');
        $siteDomain = str_replace('web.', 'www.', $domain);

        if ($minimize) {
            $this->response->success([
                'site' => [
                    'id' => $siteId,
                    'domain' => $siteDomain,
                ],
            ]);
            return;
        }

        $cdn = $this->siteCdnConstant() ?: $this->cdn($domain);
        $mailConfig = isset($this->app['reservation_mail']) && is_array($this->app['reservation_mail']) ? $this->app['reservation_mail'] : [];
        $signature = trim((string) ($mailConfig['signature_url'] ?? ''));
        if ($signature !== '' && preg_match('#^https?://#i', $signature) !== 1) {
            $signature = $cdn !== '' ? rtrim($cdn, '/') . '/' . ltrim($signature, '/') : '';
        }

        $this->response->success([
            'site' => [
                'id' => $siteId,
                'adi' => $g('siteadi'),
                'domain' => $siteDomain,
                'cdn' => $cdn,
                'telefon' => $g('telefon'),
                'gsm' => $g('gsm'),
                'rezTel' => $g('rez_tel'),
                'whatsapp' => $g('whatsapp'),
                'mail' => $g('sitemail'),
                'instagram' => $g('instagram'),
                'facebook' => $g('facebook'),
                'youtube' => $g('youtube'),
                'twitter' => $g('twitter'),
                'adres' => $g('adres'),
                'unvan' => $g('unvan'),
                'acentaAdi' => $g('tursabAcentaAdi'),
                'sozlesmeIcerik' => str_replace('&nbsp;', ' ', $g('sozlesmeIcerik' . $suffix) !== '' ? $g('sozlesmeIcerik' . $suffix) : $g('sozlesmeIcerik')),
                // Belgelerdeki imza (reservation_mail.signature_url; reservationdetail ile aynı kural).
                'imza' => $signature,
                // Belge sayfaları (reservationdetail mailBilgileri.site ile aynı kural).
                'iptalSartlari' => $this->pageContent($pdo, $suffix, $this->pageId('reservation_cancellation_page_id', $siteId, $suffix)),
                'kiralamaSozlesmesi' => $this->pageContent($pdo, $suffix, $this->pageId('reservation_rental_agreement_page_id', $siteId, $suffix), [
                    '%kiralama-sozlesmesi%',
                    '%rental-agreement%',
                ]),
            ],
        ]);
    }

    /** Sayfa id ayarı: sayı ya da siteye göre [1 => 24, '_s2' => 30] (ReservationdetailController::pageIdSetting ile aynı). */
    private function pageId(string $key, int $siteId, string $suffix): int
    {
        $config = $this->app[$key] ?? 0;
        if (!is_array($config)) {
            return is_numeric($config) ? (int) $config : 0;
        }
        foreach ([$siteId, (string) $siteId, $suffix] as $k) {
            if (array_key_exists($k, $config) && is_numeric($config[$k])) {
                return (int) $config[$k];
            }
        }

        return 0;
    }

    /**
     * Sayfa içeriği (sayfalar{suffix}.icerik, HTML). Id yoksa url kalıplarıyla aranır. Bulunamazsa boş.
     *
     * @param array<int,string> $urlPatterns
     */
    private function pageContent(PDO $pdo, string $suffix, int $pageId, array $urlPatterns = []): string
    {
        try {
            $row = false;
            if ($pageId > 0) {
                $stmt = $pdo->prepare("SELECT icerik FROM sayfalar{$suffix} WHERE id = :id");
                $stmt->execute([':id' => $pageId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            } elseif ($urlPatterns !== []) {
                $where = [];
                $params = [];
                foreach (array_values($urlPatterns) as $i => $pattern) {
                    $where[] = 'url LIKE :u' . $i;
                    $params[':u' . $i] = $pattern;
                }
                $stmt = $pdo->prepare("SELECT TOP 1 icerik FROM sayfalar{$suffix} WHERE " . implode(' OR ', $where) . ' ORDER BY id');
                $stmt->execute($params);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        } catch (\PDOException $e) {
            return '';
        }

        return is_array($row) ? trim(str_replace('&nbsp;', ' ', (string) ($row['icerik'] ?? ''))) : '';
    }

    /** Sitenin app/ config'indeki Cdn sabiti (sonda "/"); tanımsız ya da boşsa "" (o zaman alan adından üretilir). */
    private function siteCdnConstant(): string
    {
        $url = defined('Cdn') ? trim((string) constant('Cdn')) : '';
        if ($url === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $url) !== 1) {
            $url = 'https://' . ltrim($url, '/');
        }

        return rtrim($url, '/') . '/';
    }

    /** sites.dbtable ("", "_s2" ...). Geçersiz sonek ya da tablo yoksa "". */
    private function tableSuffix(PDO $pdo, int $siteId): string
    {
        try {
            $stmt = $pdo->prepare('SELECT dbtable FROM sites WHERE id = :id');
            $stmt->execute([':id' => $siteId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return '';
        }
        $suffix = is_array($row) ? trim((string) ($row['dbtable'] ?? '')) : '';

        return $suffix === '' || preg_match('/^_[A-Za-z0-9]+$/', $suffix) === 1 ? $suffix : '';
    }

    /** "https://web.site.com" / "https://www.site.com" / "https://site.com" -> "https://cdn.site.com/" (reservationdetail ile aynı). */
    private function cdn(string $domain): string
    {
        $domain = trim($domain);
        if ($domain === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $domain) !== 1) {
            $domain = 'https://' . $domain;
        }
        $parts = parse_url($domain);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if ($host === '') {
            return '';
        }
        if (strpos($host, 'cdn.') !== 0) {
            $host = 'cdn.' . preg_replace('/^(www|web)\./', '', $host);
        }

        return ($parts['scheme'] ?? 'https') . '://' . $host . '/';
    }
}
