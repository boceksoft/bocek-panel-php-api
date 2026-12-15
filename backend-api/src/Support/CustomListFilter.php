<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\HttpException;

/*
 * Ozel listenin kayitli filtresi (CustomList.FilterJson).
 * FilterJson NULL ise liste elle eklenen villalardan (CustomListHomes) olusur; doluysa sitede villalar bu filtreyle
 * listelenir ve elle ekleme kapalidir. Site API'leri (orn. hepsivilla-api app/helper/custom-list-filter.php) ayni
 * anahtarlari okur; anahtar eklenirse oraya da eklenmeli.
 *   bolge, tip, ozellik: kimlik dizileri (bolge alt bolgeleri de kapsar, tiplerden biri yeter, ozelliklerin hepsi olmali)
 *   kisiMin, kisiMax: kapasite araligi (0 = sinir yok), yatakOdasi: en az yatak odasi (0 = sinir yok)
 *   anindaOnay: sadece aninda onayli villalar, orderBy: sitedeki order_by (0 varsayilan sira)
 *   tarih1, tarih2: 'Y-m-d' giris/cikis ('' tarih yok); sitede ziyaretci tarih secmediyse bu tarihlerde musait villalar
 *     gelir. Cikis tarihi gecmisse tarih yok sayilir (activeDates).
 *   indirimli: tarih varsa o tarihlerde, yoksa bitmemis herhangi bir indirimi olan villalar (sitedeki "indirimli")
 */
final class CustomListFilter
{
    /** Sitedeki filter.php order_by degerleri: 1 id artan, 2 id azalan, 3/4 fiyat, 5/6 kisi */
    private const ORDER_BY = [0, 1, 2, 3, 4, 5, 6];

    private const MAX_IDS = 200;

    /**
     * Panelden gelen filtreyi dogrular, bilinmeyen anahtarlari atar.
     *
     * @param mixed $raw
     * @return array{bolge:int[],tip:int[],ozellik:int[],kisiMin:int,kisiMax:int,yatakOdasi:int,anindaOnay:bool,orderBy:int,tarih1:string,tarih2:string,indirimli:bool}
     */
    public static function normalize($raw): array
    {
        if (!is_array($raw)) throw new HttpException('Filtre gecersiz.', 'VALIDATION', 422);

        $filter = [
            'bolge' => self::ids($raw['bolge'] ?? [], 'Bolge'),
            'tip' => self::ids($raw['tip'] ?? [], 'Tip'),
            'ozellik' => self::ids($raw['ozellik'] ?? [], 'Ozellik'),
            'kisiMin' => self::count($raw['kisiMin'] ?? 0, 'Kisi'),
            'kisiMax' => self::count($raw['kisiMax'] ?? 0, 'Kisi'),
            'yatakOdasi' => self::count($raw['yatakOdasi'] ?? 0, 'Yatak odasi'),
            'anindaOnay' => filter_var($raw['anindaOnay'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'orderBy' => (int) ($raw['orderBy'] ?? 0),
            'tarih1' => self::date($raw['tarih1'] ?? ''),
            'tarih2' => self::date($raw['tarih2'] ?? ''),
            'indirimli' => filter_var($raw['indirimli'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
        if (($filter['tarih1'] === '') !== ($filter['tarih2'] === '')) {
            throw new HttpException('Tarih icin giris ve cikisi birlikte secin.', 'VALIDATION', 422);
        }
        if ($filter['tarih1'] !== '' && $filter['tarih2'] <= $filter['tarih1']) {
            throw new HttpException('Cikis tarihi giristen sonra olmali.', 'VALIDATION', 422);
        }
        if (!in_array($filter['orderBy'], self::ORDER_BY, true)) {
            throw new HttpException('Siralama gecersiz.', 'VALIDATION', 422);
        }
        if ($filter['kisiMax'] > 0 && $filter['kisiMin'] > $filter['kisiMax']) {
            throw new HttpException('En az kisi, en fazla kisiden buyuk olamaz.', 'VALIDATION', 422);
        }
        return $filter;
    }

    /**
     * Kayitli JSON'u okur. NULL/bos ise null (elle eklenen liste). Bozuk JSON da elle eklenen liste sayilir.
     *
     * @param mixed $json
     */
    public static function fromJson($json): ?array
    {
        if (!is_string($json) || trim($json) === '') return null;
        $data = json_decode($json, true);
        if (!is_array($data)) return null;
        try {
            return self::normalize($data);
        } catch (HttpException $e) {
            return null;
        }
    }

    /**
     * Gecerli (cikisi bugun ya da sonra) tarih araligi; yoksa null.
     *
     * @return array{0:string,1:string}|null
     */
    public static function activeDates(array $filter): ?array
    {
        if ($filter['tarih1'] === '' || $filter['tarih2'] < date('Y-m-d')) return null;
        return [$filter['tarih1'], $filter['tarih2']];
    }

    public static function toJson(array $filter): string
    {
        return (string) json_encode($filter, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Sitedeki filtre kosullarinin panel karsiligi (" AND ..."). Tum degerler tam sayi oldugu icin parametresizdir.
     * Bolge kosulu villanin bolgesi ve ust bolgelerine bakar; $destAliases en alttan yukari destinations alias'lari.
     *
     * @param array<int,string> $destAliases
     */
    public static function whereSql(array $filter, array $destAliases): string
    {
        $sql = '';
        if ($filter['bolge'] !== []) {
            $in = implode(',', $filter['bolge']);
            $parts = array_map(static function (string $a) use ($in): string {
                return $a . '.id IN (' . $in . ')';
            }, $destAliases);
            $sql .= ' AND (' . implode(' OR ', $parts) . ')';
        }
        if ($filter['tip'] !== []) {
            $parts = array_map(static function (int $id): string {
                return "(',' + REPLACE(ISNULL(h.kategori, ''), ' ', '') + ',' LIKE '%," . $id . ",%' OR h.emlak_tipi = " . $id . ')';
            }, $filter['tip']);
            $sql .= ' AND (' . implode(' OR ', $parts) . ')';
        }
        foreach ($filter['ozellik'] as $id) {
            $sql .= " AND ('#' + REPLACE(ISNULL(h.ozellikler, ''), ' ', '') + '#' LIKE '%#" . $id . "#%')";
        }
        if ($filter['kisiMin'] > 0) $sql .= ' AND h.kisi >= ' . $filter['kisiMin'];
        if ($filter['kisiMax'] > 0) $sql .= ' AND h.kisi <= ' . $filter['kisiMax'];
        if ($filter['yatakOdasi'] > 0) $sql .= ' AND h.yatak_odasi >= ' . $filter['yatakOdasi'];
        if ($filter['anindaOnay']) {
            $sql .= ' AND EXISTS (SELECT 1 FROM KiralamaTakvimi.CalendarHomes ch WHERE ch.homesId = h.id AND ch.BookableDirectly = 1)';
        }
        // Tarihler regex ile dogrulandigi icin dogrudan yazilir. Cikis gunu baska rezervasyonun giris gunu olabilir.
        $dates = self::activeDates($filter);
        if ($dates !== null) {
            [$d1, $d2] = $dates;
            $sql .= " AND NOT EXISTS (SELECT 1 FROM dbo.dolu du WHERE du.emlak = h.id AND du.durum = 3
                AND " . self::dateSql('du.tarih') . " < '" . $d2 . "' AND " . self::dateSql('du.tarih2') . " > '" . $d1 . "')";
        }
        if ($filter['indirimli']) {
            // Sitedeki gibi: indirim baslamamis olmali; tarih varsa araligi tarihlerle kesismeli.
            $sql .= ' AND EXISTS (SELECT 1 FROM dbo.indirimler ix WHERE ix.emlak = h.id AND ix.oran > 0
                AND ' . self::dateSql('ix.tarih1') . ' >= CAST(GETDATE() AS date)'
                . ($dates !== null ? " AND " . self::dateSql('ix.tarih1') . " <= '" . $dates[1] . "' AND " . self::dateSql('ix.tarih2') . " >= '" . $dates[0] . "'" : '')
                . ')';
        }
        return $sql;
    }

    /**
     * @param mixed $raw dizi ya da "1,2,3"
     * @return array<int,int>
     */
    private static function ids($raw, string $label): array
    {
        if (is_string($raw)) $raw = $raw === '' ? [] : explode(',', $raw);
        if (!is_array($raw)) throw new HttpException($label . ' secimi gecersiz.', 'VALIDATION', 422);
        if (count($raw) > self::MAX_IDS) throw new HttpException($label . ' icin en fazla ' . self::MAX_IDS . ' secim yapilabilir.', 'VALIDATION', 422);
        $ids = [];
        foreach ($raw as $value) {
            $id = filter_var(is_string($value) ? trim($value) : $value, FILTER_VALIDATE_INT);
            if ($id === false || $id <= 0) throw new HttpException($label . ' secimi gecersiz.', 'VALIDATION', 422);
            $ids[$id] = $id;
        }
        return array_values($ids);
    }

    // Eski tablolarda tarih metin (dd.mm.yyyy) ya da date olabilir.
    private static function dateSql(string $column): string
    {
        return 'COALESCE(TRY_CONVERT(date, ' . $column . ', 104), TRY_CONVERT(date, ' . $column . ', 23), TRY_CONVERT(date, ' . $column . '))';
    }

    /** @param mixed $raw 'Y-m-d' ya da bos */
    private static function date($raw): string
    {
        $value = is_string($raw) ? trim($raw) : '';
        if ($value === '') return '';
        $parsed = \DateTime::createFromFormat('!Y-m-d', $value);
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new HttpException('Tarih gecersiz.', 'VALIDATION', 422);
        }
        return $value;
    }

    /** @param mixed $raw */
    private static function count($raw, string $label): int
    {
        if ($raw === '' || $raw === null) return 0;
        $value = filter_var($raw, FILTER_VALIDATE_INT);
        if ($value === false || $value < 0 || $value > 1000) throw new HttpException($label . ' gecersiz.', 'VALIDATION', 422);
        return $value;
    }
}
