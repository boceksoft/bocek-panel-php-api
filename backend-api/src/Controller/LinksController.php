<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;

/*
 * Kısa link (teklif linki) kaynağı.
 *   POST /api/links
 *   Body (JSON):
 *   {
 *     "ids":   [5648],
 *     "start": "2026-06-16",
 *     "end":   "2026-06-23",
 *     "sure":  3,
 *     "teklifId": 949715,
 *     "pool_fee": 1
 *   }
 * (Eski create-link.php'nin yeni iskelete taşınmış hâli — POST örneği.)
 */
final class LinksController extends Controller
{
    /**
     * Seçilen villalar için kısa yönlendirme linki oluşturur.
     *
     * @Post
     * @body ids array required Villa kimlikleri
     * @body start string Başlangıç tarihi (YYYY-MM-DD)
     * @body end string Bitiş tarihi (YYYY-MM-DD)
     * @body sure int Geçerlilik süresi (gün)
     * @body teklifId int Bağlı teklif kimliği
     * @body pool_fee bool Havuz ısıtma ücreti eklensin mi
     */
    public function create(): void
    {
        // 1) Gövdeyi oku (JSON; değilse $_POST'a düşer)
        $ids      = $this->request->input('ids', []);
        if (!is_array($ids)) {
            $ids = [];
        }
        $singleId = (int) $this->request->input('id', $this->request->input('home_id', 0));
        if ($singleId > 0) {
            $ids[] = $singleId;
        }
        $start    = trim((string) $this->request->input('start', ''));
        $end      = trim((string) $this->request->input('end', ''));
        $sure     = (int) $this->request->input('sure', 0);
        $siteId   = $this->siteId();
        $teklifId = $this->request->input('teklifId');
        $teklifId = !empty($teklifId) ? (int) $teklifId : null;
        $poolFee = (string) $this->request->input('pool_fee', $this->request->input('buyPool', ''));

        // 2) Doğrula
        $intIds = array_map('intval', $ids);
        $validIds = array_values(array_filter($intIds, function ($v) {
            return $v > 0;
        }));

        if ($validIds === []) {
            throw new HttpException('Lütfen listeden en az bir villa seçiniz.', 'VALIDATION', 422);
        }

        $pdo = $this->db->pdo();

        // 3) Sıradaki id'den eşsiz link üret
        $originalLink = $this->uniqueOriginalLink($pdo);

        // 4) Yönlendirme hedefini kur (site_search_url -> links_search_page_url -> query)
        $aramaSayfasi = $this->searchPageUrl($pdo, $siteId);
        if ($aramaSayfasi === '') {
            throw new HttpException('Link sayfa URL ayarı bulunamadı.', 'CONFIG_ERROR', 500);
        }
        $domain = $this->siteDomain($pdo, $siteId);
        $redirectTo = $this->reservationRedirectUrl($domain, $aramaSayfasi, $validIds, $start, $end, $poolFee, $siteId);

        // 5) Süre verildiyse son kullanma tarihini hesapla
        $expiredMode = 0;
        $expiredDate = null;
        if ($sure > 0) {
            $date = new \DateTime();
            $date->modify('+' . $sure . ' days');
            $expiredDate = $date->format('Y-m-d H:i:s');
            // Config links_expiry_enabled açıksa link bu tarihten sonra çalışmaz (site expiredMode=1 ise expiredDate'e bakar).
            // Kapalıysa eskisi gibi expiredMode=0: tarih kaydedilir ama link süresiz kalır.
            $expiredMode = !empty($this->app['links_expiry_enabled']) ? 1 : 0;
        }

        // 6) Kaydet
        $insertColumns = 'originalLink, teklifId, redirectTo';
        $insertValues = ':originalLink, :teklifId, :redirectTo';
        $insertParams = [
            ':originalLink' => $originalLink,
            ':teklifId'     => $teklifId,
            ':redirectTo'   => $redirectTo,
        ];

        // Süre kolonları her sitenin redirects tablosunda olmayabilir; sadece varsa yazılır.
        if ($this->redirectsHasColumn($pdo, 'expiredDate') && $this->redirectsHasColumn($pdo, 'expiredMode')) {
            $insertColumns .= ', expiredDate, expiredMode';
            $insertValues .= ', :expiredDate, :expiredMode';
            $insertParams[':expiredDate'] = $expiredDate;
            $insertParams[':expiredMode'] = $expiredMode;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO redirects (' . $insertColumns . ')
             VALUES (' . $insertValues . ')'
        );
        $stmt->execute($insertParams);

        // 7) Standart başarı zarfı
        $finalDomain = $domain;
        $finalLink = $finalDomain . '/' . $originalLink . '?v';

        $this->response->success([
            'link'         => $finalLink,
            'originalLink' => $originalLink,
            'teklifId'     => $teklifId,
        ], 201);
    }

    private function redirectsHasColumn(\PDO $pdo, string $column): bool
    {
        $stmt = $pdo->prepare('SELECT CASE WHEN COL_LENGTH(:tbl, :col) IS NULL THEN 0 ELSE 1 END');
        $stmt->execute([':tbl' => 'dbo.redirects', ':col' => $column]);

        return (int) $stmt->fetchColumn() === 1;
    }

    private function randomString(int $length = 4): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $max = strlen($chars) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $chars[random_int(0, $max)];
        }

        return $out;
    }

    private function uniqueOriginalLink(\PDO $pdo): string
    {
        $nextRow = $pdo->query('SELECT ISNULL(MAX(id), 0) + 1 AS nextId FROM redirects')->fetch();
        $nextId = (int) ($nextRow['nextId'] ?? 1);

        $stmt = $pdo->prepare('SELECT COUNT(1) AS linkCount FROM redirects WHERE originalLink = :originalLink');
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $originalLink = $this->randomString(4) . $nextId;
            $stmt->execute([':originalLink' => $originalLink]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ((int) ($row['linkCount'] ?? 0) === 0) {
                return $originalLink;
            }
        }

        throw new HttpException('Benzersiz link olusturulamadi.', 'LINK_COLLISION', 500);
    }

    private function searchPageUrl(\PDO $pdo, int $siteId): string
    {
        $searchUrls = $this->app['site_search_url'] ?? [];
        $searchUrl = '';
        if (is_array($searchUrls)) {
            $val = $searchUrls[$siteId] ?? ($searchUrls[(string) $siteId] ?? '');
            if (is_array($val)) {
                $searchUrl = (string) ($val['url'] ?? ($val['path'] ?? ''));
            } else {
                $searchUrl = (string) $val;
            }
        } elseif (is_string($searchUrls)) {
            $searchUrl = $searchUrls;
        }
        $searchUrl = trim($searchUrl);

        if ($searchUrl !== '') {
            return $searchUrl;
        }

        $directSearchPageUrl = trim((string) ($this->app['links_search_page_url'] ?? ''));
        if ($directSearchPageUrl !== '') {
            return $directSearchPageUrl;
        }

        $searchPageQuery = trim((string) ($this->app['links_search_page_query'] ?? 'SELECT url FROM tip WHERE id = 1'));
        try {
            $row = $pdo->query($searchPageQuery)->fetch(\PDO::FETCH_ASSOC);
            $url = trim((string) ($row['url'] ?? ''));
            if ($url !== '') {
                return $url;
            }
        } catch (\Throwable $e) {
        }

        return '';
    }

    /**
     * @param int[] $entityIds
     */
    private function reservationRedirectUrl(string $domain, string $pageUrl, array $entityIds, string $start, string $end, string $poolFee, int $siteId = 1): string
    {
        $domain = $this->normalizeDomain($domain);

        $config = is_array($this->app['links_reservation_url'] ?? null)
            ? $this->app['links_reservation_url']
            : [];
        $params = is_array($config['params'] ?? null) ? $config['params'] : [];

        // site_search_params (config/app.php:L160-L178)
        $searchParamsConfig = $this->app['site_search_params'] ?? ($this->app['site_search_queries'] ?? []);
        $siteCfg = [];
        if (is_array($searchParamsConfig)) {
            $siteCfg = $searchParamsConfig[$siteId] ?? ($searchParamsConfig[(string) $siteId] ?? []);
            if (!is_array($siteCfg)) {
                $siteCfg = [];
            }
        }

        $startKey = isset($siteCfg['start']) && trim((string) $siteCfg['start']) !== ''
            ? trim((string) $siteCfg['start'])
            : $this->queryParamName($params, 'start', 'start');

        $endKey = isset($siteCfg['end']) && trim((string) $siteCfg['end']) !== ''
            ? trim((string) $siteCfg['end'])
            : $this->queryParamName($params, 'end', 'end');

        $startFormat = trim((string) ($siteCfg['formatting']['start'] ?? ''));
        if ($startFormat === '') {
            $startFormat = trim((string) ($config['date_format'] ?? 'Y-m-d'));
        }
        if ($startFormat === '') {
            $startFormat = 'Y-m-d';
        }

        $endFormat = trim((string) ($siteCfg['formatting']['end'] ?? ''));
        if ($endFormat === '') {
            $endFormat = trim((string) ($config['date_format'] ?? 'Y-m-d'));
        }
        if ($endFormat === '') {
            $endFormat = 'Y-m-d';
        }

        $query = [
            'ids' => implode(',', $entityIds),
        ];

        if ($start !== '' && $startKey !== '') {
            $query[$startKey] = $this->formatDate($start, $startFormat);
        }
        if ($end !== '' && $endKey !== '') {
            $query[$endKey] = $this->formatDate($end, $endFormat);
        }
        if ($poolFee === '1') {
            $query[$this->queryParamName($params, 'pool_fee', 'buyPool')] = 1;
        }

        $queryString = urldecode(http_build_query($query, '', '&'));

        $pageUrl = $this->absolutizeSamePageUrl($domain, trim($pageUrl));

        if (preg_match('#^https?://#i', $pageUrl) === 1) {
            $baseUrl = rtrim($pageUrl, '?&');
            $separator = strpos($baseUrl, '?') === false ? '?' : '&';

            return $this->collapseDuplicateOrigin($baseUrl . $separator . $queryString);
        }

        return $this->collapseDuplicateOrigin($domain . '/' . ltrim($pageUrl, '/') . '?' . $queryString);
    }

    /**
     * Sayfa URL'si şemasız tam adres olarak girilmişse ("//www.site.com/arama", "www.site.com/arama",
     * "site.com/arama") başına https:// koyar; böylece domain'in önüne ikinci kez eklenmez.
     */
    private function absolutizeSamePageUrl(string $domain, string $pageUrl): string
    {
        if ($pageUrl === '' || preg_match('#^https?:/#i', $pageUrl) === 1) {
            return $pageUrl;
        }

        if (strpos($pageUrl, '//') === 0) {
            return 'https:' . $pageUrl;
        }

        $host = (string) parse_url($domain, PHP_URL_HOST);
        $bareHost = preg_replace('#^www\.#i', '', $host);
        if ($bareHost !== '' && preg_match('#^(www\.)?' . preg_quote($bareHost, '#') . '(?=[/?\#]|$)#i', ltrim($pageUrl, '/')) === 1) {
            return 'https://' . ltrim($pageUrl, '/');
        }

        return $pageUrl;
    }

    /**
     * "https://www.site.com/https://www.site.com/arama?..." gibi başına origin iki kez eklenmiş
     * adresleri içteki (asıl) adrese indirger. Tek eğik çizgili "https:/" varyantını da düzeltir.
     */
    private function collapseDuplicateOrigin(string $url): string
    {
        for ($i = 0; $i < 5; $i++) {
            if (preg_match('#^https?://[^/?\#]+/+(https?:/+[^/?\#].*)$#i', $url, $m) !== 1) {
                break;
            }
            $url = (string) preg_replace('#^(https?):/+#i', '$1://', $m[1]);
        }

        return $url;
    }

    private function siteId(): int
    {
        $keys = ['site', 'Site', 'site_id', 'SiteId', 'siteId', 'currentSite', 'currentSiteId'];
        foreach ($keys as $key) {
            $value = $this->request->query($key, '');
            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        foreach ($keys as $key) {
            $value = $this->request->input($key, '');
            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return defined('PRICE_SITE') ? max(1, (int) constant('PRICE_SITE')) : 1;
    }

    private function siteDomain(\PDO $pdo, int $siteId): string
    {
        if ($siteId === 2) {
            return $this->domainFromQuery($pdo, 'SELECT TOP 1 domain FROM genel_s2', $siteId);
        }

        if ($siteId <= 1) {
            return defined('Domain') ? $this->normalizeDomain((string) constant('Domain')) : '';
        }

        $queries = $this->app['links_site_domain_queries'] ?? ($this->app['homes_site_domain_queries'] ?? []);
        $query = is_array($queries)
            ? (string) ($queries[$siteId] ?? ($queries[(string) $siteId] ?? ''))
            : '';
        if (trim($query) === '') {
            throw new HttpException('Site domain sorgusu tanımlı değil. Site: ' . $siteId, 'CONFIG_ERROR', 500);
        }

        return $this->domainFromQuery($pdo, $query, $siteId);
    }

    private function domainFromQuery(\PDO $pdo, string $query, int $siteId): string
    {
        try {
            $row = $pdo->query($query)->fetch(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            throw new HttpException('Site domain sorgusu çalıştırılamadı. Site: ' . $siteId, 'CONFIG_ERROR', 500, $e);
        }

        if (!is_array($row)) {
            throw new HttpException('Site domain kaydı bulunamadı. Site: ' . $siteId, 'CONFIG_ERROR', 500);
        }

        $domain = trim((string) ($row['domain'] ?? reset($row)));

        if ($domain === '') {
            throw new HttpException('Site domain değeri boş. Site: ' . $siteId, 'CONFIG_ERROR', 500);
        }

        return $this->normalizeDomain($domain);
    }

    private function normalizeDomain(string $domain): string
    {
        $domain = rtrim(trim($domain), '/');
        if ($domain !== '' && preg_match('#^https?://#i', $domain) !== 1) {
            $domain = 'https://' . $domain;
        }

        $parts = parse_url($domain);
        if (!is_array($parts) || empty($parts['host'])) {
            return $domain;
        }

        $host = (string) $parts['host'];
        if (stripos($host, 'www.') !== 0) {
            $host = 'www.' . $host;
        }

        $normalized = ($parts['scheme'] ?? 'https') . '://' . $host;
        if (!empty($parts['port'])) {
            $normalized .= ':' . $parts['port'];
        }
        if (!empty($parts['path'])) {
            $normalized .= rtrim($parts['path'], '/');
        }

        return $normalized;
    }

    /**
     * @param array<string,mixed> $params
     */
    private function queryParamName(array $params, string $name, string $default): string
    {
        $value = trim((string) ($params[$name] ?? $default));

        return $value !== '' ? $value : $default;
    }

    private function formatDate(string $date, string $format): string
    {
        $date = trim($date);
        if ($date === '') {
            return '';
        }

        $dateTime = \DateTime::createFromFormat('Y-m-d', $date);
        if (!$dateTime instanceof \DateTime) {
            $dateTime = \DateTime::createFromFormat('d.m.Y', $date);
        }
        if (!$dateTime instanceof \DateTime) {
            $dateTime = \DateTime::createFromFormat('d-m-Y', $date);
        }
        if (!$dateTime instanceof \DateTime) {
            $ts = strtotime($date);
            if ($ts !== false) {
                $dateTime = (new \DateTime())->setTimestamp($ts);
            }
        }

        if (!$dateTime instanceof \DateTime) {
            return $date;
        }

        return $dateTime->format($format);
    }
}
