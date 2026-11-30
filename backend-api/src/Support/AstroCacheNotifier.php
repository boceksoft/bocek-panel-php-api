<?php

declare(strict_types=1);

namespace App\Support;

use PDO;

/*
 * Villa / fiyat / musaitlik degisikliginden sonra, musterinin YENI Astro on yuz
 * sitesine "su icerik degisti" bildirimi gonderir (POST {url}/__cache/purge).
 *
 * ONEMLI: Backend URL KURMAZ. Yalnizca "ne degisti"yi (tip + slug) gonderir;
 * tam adresi (/kiralik-villalar/..., /bolgeler/... vb.) her Astro sitesi KENDI
 * routeConfig'ine gore cozer. Boylece bu kod 400 musteride, farkli URL yapilari
 * olsa bile, site basina ayar gerektirmeden dogru calisir. Astro tarafi villa/
 * bolge/kategori/blog degisince anasayfayi da kendisi tazeler.
 *
 * Eski dosya-tabanli HtmlCache temizligiyle (HtmlCacheCleaner) ayni anda ama ondan
 * BAGIMSIZ calisir; onu degistirmez. Controller::runHtmlCacheClear cagirir.
 *
 * Yalnizca config 'astro_cache' TANIMLI musterilerde calisir; tanimli degilse hicbir
 * sey yapmaz (Astro kullanmayan siteler etkilenmez). Tum hatalar yutulur: bildirim
 * basarisiz olsa da panel islemi / yanit etkilenmez.
 *
 * Config (repo disi config/app.local.php):
 *   'astro_cache' => [
 *       // site id => Astro on yuz adresi + o sitenin HTML_CACHE_PURGE_TOKEN'i ile ayni token
 *       1 => ['url' => 'https://www.site.com', 'token' => '...'],
 *   ],
 */

final class AstroCacheNotifier
{
    /** Baglanti + toplam zaman asimi (sn): panel kaydini bekletmesin. */
    const TIMEOUT = 3;

    /**
     * Degisen villalarin Astro on yuz sayfalarini yeniletir.
     * Panel'e "kind=villa" + degisen slug'lar gonderilir; adresi Astro cozer.
     *
     * @param int[] $homeIds degisen villa id'leri
     */
    public static function notifyHomes(PDO $pdo, array $app, array $homeIds): void
    {
        $config = isset($app['astro_cache']) && is_array($app['astro_cache']) ? $app['astro_cache'] : [];
        if ($config === []) {
            return;
        }

        $homeIds = array_values(array_unique(array_filter(array_map('intval', $homeIds), function ($id) {
            return $id > 0;
        })));
        if ($homeIds === []) {
            return;
        }

        $dbtables = self::siteDbtables($pdo);

        foreach ($config as $siteId => $site) {
            $targets = self::siteTargets($site);
            if ($targets === []) {
                continue;
            }

            $column = 'url' . (string) ($dbtables[(string) $siteId] ?? '');
            $slugs = self::villaSlugs($pdo, $homeIds, $column);
            if ($slugs === []) {
                continue;
            }

            // Sadece "villa" tipi + degisen slug'lar. Tam adresi ve anasayfa
            // tazelemesini Astro tarafi kendi yapisina gore halleder. Ayni sitenin
            // tum hedeflerine (orn. test + canli) ayni bildirim gider.
            foreach ($targets as $t) {
                self::post($t['url'], $t['token'], 'villa', $slugs);
            }
        }
    }

    /**
     * Villa disi icerikler icin genel bildirim: verilen tip + slug'lari her
     * yapilandirilmis Astro sitesine yollar. Adresi (/blog/.., /bolgeler/..
     * vb.) site kendi routeConfig'ine gore cozer; backend URL bilmez.
     *
     * @param array<string,mixed> $app
     * @param string[] $slugs
     */
    public static function notifySlugs(array $app, string $kind, array $slugs): void
    {
        $kind = trim($kind);
        if ($kind === '') {
            return;
        }

        $config = isset($app['astro_cache']) && is_array($app['astro_cache']) ? $app['astro_cache'] : [];
        if ($config === []) {
            return;
        }

        $clean = [];
        foreach ($slugs as $slug) {
            $slug = ltrim(str_replace('\\', '/', trim((string) $slug)), '/');
            if ($slug !== '') {
                $clean[$slug] = true;
            }
        }
        $clean = array_keys($clean);
        if ($clean === []) {
            return;
        }

        foreach ($config as $site) {
            foreach (self::siteTargets($site) as $t) {
                self::post($t['url'], $t['token'], $kind, $clean);
            }
        }
    }

    /**
     * Bir site ayarini hedef listesine cevirir. Iki bicimi de destekler:
     *   tek:   ['url' => '...', 'token' => '...']
     *   coklu: [ ['url'=>'...','token'=>'...'], ['url'=>'...','token'=>'...'] ]
     * Boylece ayni site (orn. test + canli) birden cok adrese haber alabilir.
     *
     * @param mixed $site
     * @return array<int,array{url:string,token:string}>
     */
    private static function siteTargets($site): array
    {
        if (!is_array($site)) {
            return [];
        }
        // 0. anahtar varsa coklu liste; yoksa tek ['url'=>,'token'=>] kaydi.
        $entries = array_key_exists(0, $site) ? $site : [$site];
        $targets = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $url = trim((string) ($entry['url'] ?? ''));
            $token = (string) ($entry['token'] ?? '');
            if ($url !== '' && $token !== '') {
                $targets[] = ['url' => $url, 'token' => $token];
            }
        }

        return $targets;
    }

    /**
     * @return array<string,string> site id (string) => dbtable
     */
    private static function siteDbtables(PDO $pdo): array
    {
        $map = [];
        try {
            $rows = $pdo->query('SELECT id, dbtable FROM sites')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $row = array_change_key_case($row, CASE_LOWER);
                $map[(string) ($row['id'] ?? '')] = trim((string) ($row['dbtable'] ?? ''));
            }
        } catch (\Throwable $e) {
            // sites tablosu okunamazsa dbtable bos varsayilir (tek site: 'url').
        }

        return $map;
    }

    /**
     * Degisen villalarin slug'lari (onek/"/" olmadan; adresi Astro kurar).
     *
     * @param int[] $homeIds
     * @return string[]
     */
    private static function villaSlugs(PDO $pdo, array $homeIds, string $column): array
    {
        $slugs = [];
        try {
            $ids = implode(',', $homeIds);
            $rows = $pdo->query('SELECT [' . $column . '] AS u FROM homes WHERE id IN (' . $ids . ')')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $u = ltrim(str_replace('\\', '/', trim((string) ($row['u'] ?? ''))), '/');
                if ($u !== '') {
                    $slugs[$u] = true;
                }
            }
        } catch (\Throwable $e) {
            // url kolonu yoksa / okunamazsa bos doner.
        }

        return array_keys($slugs);
    }

    /**
     * Astro /__cache/purge'e tek POST: kind + slug listesi (kisa zaman asimi;
     * hata yutulur). Adresi Astro kendi routeConfig'ine gore cozer.
     *
     * @param string[] $slugs
     */
    private static function post(string $url, string $token, string $kind, array $slugs): void
    {
        $endpoint = rtrim($url, '/') . '/__cache/purge';
        $body = 'kind=' . rawurlencode($kind)
            . '&slug=' . rawurlencode(implode(',', $slugs))
            . '&delay=3';

        if (function_exists('curl_init')) {
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
                CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/x-www-form-urlencoded',
                    'x-cache-token: ' . $token,
                    'User-Agent: Natsisa-AstroCacheNotifier',
                ],
            ]);
            @curl_exec($ch);
            curl_close($ch);

            return;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nx-cache-token: " . $token . "\r\n",
                'content' => $body,
                'timeout' => self::TIMEOUT,
                'ignore_errors' => true,
            ],
        ]);
        @file_get_contents($endpoint, false, $context);
    }
}
