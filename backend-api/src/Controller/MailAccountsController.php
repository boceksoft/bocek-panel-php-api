<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\LegacySql;
use PDO;

/*
 * Sitelerin mail gönderim hesapları (panel inc/Functions.asp mailgonder: genel{dbtable}.sitemail / sitemailsifre /
 * smtp, port, ssl).
 *   GET  /backend-api/mail-accounts        hesaplar (şifreli) + siteler (şifresiz, hedef seçimi için)
 *   POST /backend-api/mail-accounts/apply  bir hesabı sitenin genel tablosuna yazar (site ön yüzü bu hesaptan gönderir)
 * Natsisa "Villa Kiralama sitesinden içe aktar" ve "Sitede kullan" için kullanır. ŞİFRE DÖNER / ALIR: yalnızca
 * Natsisa sunucusu çağırır (Bearer token + allowed_ips); Natsisa şifreyi tarayıcıya iletmez. Panelde IMAP bilgisi yoktur.
 */
final class MailAccountsController extends Controller
{
    use LegacySql;

    /**
     * @Get
     */
    public function index(): void
    {
        $pdo = $this->db->pdo();
        $accounts = [];
        $sites = [];

        foreach ($this->sites($pdo) as $site) {
            try {
                $row = $pdo->query('SELECT TOP 1 * FROM genel' . $site['dbtable'])->fetch(PDO::FETCH_ASSOC);
            } catch (\PDOException $e) {
                continue;
            }
            if (!is_array($row)) {
                continue;
            }
            $row = array_change_key_case($row, CASE_LOWER);
            $value = function (string $key) use ($row): string {
                return isset($row[$key]) ? trim((string) $row[$key]) : '';
            };

            $email = $value('sitemail');
            $sites[] = [
                'siteId' => $site['id'],
                'site' => $site['site'],
                'siteAdi' => $value('siteadi'),
                'email' => $email,
            ];
            if ($email === '') {
                continue;
            }
            $port = $value('port');
            $ssl = $value('ssl');

            $accounts[] = [
                'siteId' => $site['id'],
                'site' => $site['site'],
                'siteAdi' => $value('siteadi'),
                'email' => $email,
                'password' => $value('sitemailsifre'),
                'smtp' => $value('smtp'),
                // Panel: port boşsa Persits varsayılanı; ssl "1" / "0" / boş.
                'port' => is_numeric($port) ? (int) $port : null,
                'ssl' => $ssl === '' ? null : ($ssl === '1' || strtolower($ssl) === 'true'),
            ];
        }

        $this->response->success(['hesaplar' => $accounts, 'siteler' => $sites]);
    }

    /**
     * Mail hesabını sitenin genel{dbtable} satırına yazar: sitemail, sitemailsifre, smtp; kolon varsa port, ssl ve
     * smtp_secure. ssl: eski panel (Persits, genel_ayarlar.asp) "1" TLS var / "0" yok. smtp_secure: React sitelerin
     * PHP API'si (SendMail.php, PHPMailer) "ssl" = SMTPS (465), "tls" = STARTTLS (587), boş = şifresiz.
     * Gövde: {siteId, email, password, smtp, port, secure("ssl"|"tls"|"")}.
     *
     * @Post("apply")
     */
    public function apply(): void
    {
        $body = $this->request->json();
        $siteId = filter_var($body['siteId'] ?? null, FILTER_VALIDATE_INT);
        $email = trim((string) ($body['email'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        $smtp = trim((string) ($body['smtp'] ?? ''));
        $port = filter_var($body['port'] ?? null, FILTER_VALIDATE_INT);
        $secure = strtolower(trim((string) ($body['secure'] ?? '')));

        if ($siteId === false || $siteId <= 0) {
            throw new HttpException('Geçersiz site.', 'VALIDATION', 422);
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException('Geçersiz e-posta adresi.', 'VALIDATION', 422);
        }
        if ($password === '' || $smtp === '') {
            throw new HttpException('Şifre ve SMTP sunucusu gerekli.', 'VALIDATION', 422);
        }
        if (!in_array($secure, ['ssl', 'tls', ''], true)) {
            throw new HttpException('Geçersiz güvenlik türü (ssl / tls / boş).', 'VALIDATION', 422);
        }
        if ($port !== false && ($port <= 0 || $port > 65535)) {
            throw new HttpException('Geçersiz port.', 'VALIDATION', 422);
        }

        $pdo = $this->db->pdo();
        $target = null;
        foreach ($this->sites($pdo) as $site) {
            if ($site['id'] === $siteId) {
                $target = $site;
                break;
            }
        }
        if ($target === null) {
            throw new HttpException('Site bulunamadı.', 'SITE_NOT_FOUND', 404);
        }

        $table = 'genel' . $target['dbtable'];
        $columns = $this->tableColumns($pdo, $table);
        foreach (['sitemail', 'sitemailsifre', 'smtp'] as $required) {
            if (!in_array($required, $columns, true)) {
                throw new HttpException($table . ' tablosunda ' . $required . ' kolonu yok.', 'NOT_SUPPORTED', 422);
            }
        }

        $values = ['sitemail' => $email, 'sitemailsifre' => $password, 'smtp' => $smtp];
        if ($port !== false && in_array('port', $columns, true)) {
            $values['port'] = (string) $port;
        }
        if (in_array('ssl', $columns, true)) {
            $values['ssl'] = $secure !== '' ? '1' : '0';
        }
        if (in_array('smtp_secure', $columns, true)) {
            $values['smtp_secure'] = $secure;
        }

        $sets = array_map(static function (string $column): string {
            return '[' . $column . '] = :' . $column;
        }, array_keys($values));
        // genel tek satırlıdır; panel gibi ilk satır güncellenir.
        $sql = in_array('id', $columns, true)
            ? 'UPDATE dbo.[' . $table . '] SET ' . implode(', ', $sets) . ' WHERE id = (SELECT TOP 1 id FROM dbo.[' . $table . '] ORDER BY id)'
            : 'UPDATE TOP (1) dbo.[' . $table . '] SET ' . implode(', ', $sets);
        $this->execute($pdo->prepare($sql), $values);

        $this->response->success(['message' => 'Mail hesabı siteye kaydedildi.', 'site' => $target['site']]);
    }
}
