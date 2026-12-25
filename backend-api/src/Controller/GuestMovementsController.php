<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use DateTime;
use PDO;

/*
 * Gunluk misafir hareketleri.
 *   GET|POST /backend-api/guest-movements?startDate=2026-08-17&endDate=2026-08-18&type=all
 */
final class GuestMovementsController extends Controller
{
    /**
     * Secilen tarih araligina gore giris, cikis ve icerdeki misafirleri listeler.
     *
     * @Get
     * @Post
     * @query startDate string required Baslangic tarihi (YYYY-MM-DD, DD.MM.YYYY veya DD/MM/YYYY)
     * @query endDate string required Bitis tarihi, haric tutulur (YYYY-MM-DD, DD.MM.YYYY veya DD/MM/YYYY)
     * @query type string all|giris|cikis|icerde
     * @query mode string all|giris|cikis|icerde
     * @query site int Site kimligi, varsayilan 1
     * @query kelime string Villa, musteri veya telefon aramasi
     * @query search string Villa, musteri veya telefon aramasi
     * @query satis int Satis kanali filtresi: 0 = Site (kanal 0/NULL), diger = satis_kanallari.id (bos = tumu)
     */
    public function index(): void
    {
        $startDate = $this->parseDate($this->firstRequestValue(['startDate', 'start_date', 'date'], ''));
        if ($startDate === '') {
            $startDate = (new DateTime('today'))->format('Y-m-d');
        }

        $endDate = $this->parseDate($this->firstRequestValue(['endDate', 'end_date'], ''));
        if ($endDate === '') {
            $endDate = $this->nextDate($startDate);
        }
        if ($endDate <= $startDate) {
            throw new HttpException('endDate startDate tarihinden sonra olmali.', 'VALIDATION_ERROR', 422);
        }

        $type = strtolower(trim((string) $this->firstRequestValue(['type', 'mode', 'tur'], 'all')));
        if ($type === '') {
            $type = 'all';
        }
        if (!in_array($type, ['all', 'giris', 'cikis', 'icerde'], true)) {
            throw new HttpException('type all, giris, cikis veya icerde olmali.', 'VALIDATION_ERROR', 422);
        }

        $page = max(1, (int) $this->firstRequestValue(['page'], '1'));
        $perPage = max(1, (int) $this->firstRequestValue(['per_page', 'limit'], '50'));
        $search = $this->firstRequestValue(['kelime', 'search', 'q'], '');
        $siteId = $this->siteId();
        // site parametresi acikca gonderildiyse rezervasyonun geldigi siteye (kayitlar.site) gore filtrelenir.
        // Gonderilmezse eski davranis: tum siteler.
        $siteFilter = $this->hasSiteParam() ? $siteId : null;

        $salesChannel = $this->salesChannelFilter();

        $girisRows = $this->fetchRows('giris', $startDate, $endDate, $siteFilter, $salesChannel);
        $cikisRows = $this->fetchRows('cikis', $startDate, $endDate, $siteFilter, $salesChannel);
        $icerdeRows = $this->fetchRows('icerde', $startDate, $endDate, $siteFilter, $salesChannel);

        if ($search !== '') {
            $girisRows = $this->filterRowsBySearch($girisRows, $search);
            $cikisRows = $this->filterRowsBySearch($cikisRows, $search);
            $icerdeRows = $this->filterRowsBySearch($icerdeRows, $search);
        }

        $totals = [
            'total' => count($girisRows) + count($cikisRows) + count($icerdeRows),
            'giris' => count($girisRows),
            'cikis' => count($cikisRows),
            'icerde' => count($icerdeRows),
        ];

        if ($type === 'giris') {
            $items = $girisRows;
        } elseif ($type === 'cikis') {
            $items = $cikisRows;
        } elseif ($type === 'icerde') {
            $items = $icerdeRows;
        } else {
            $items = array_merge($girisRows, $icerdeRows, $cikisRows);
            usort($items, function (array $a, array $b): int {
                return [$a['hareket_sira'], $a['hareket_tarihi'], $a['villa_ismi'], $a['musteri_adi']]
                    <=> [$b['hareket_sira'], $b['hareket_tarihi'], $b['villa_ismi'], $b['musteri_adi']];
            });
        }

        $total = count($items);
        $offset = ($page - 1) * $perPage;
        $pagedItems = array_slice($items, $offset, $perPage);
        foreach ($pagedItems as &$row) {
            unset($row['hareket_sira']);
        }
        unset($row);

        $payload = [
            'date' => $startDate,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'type' => $type,
            'site' => $siteId,
            'satis' => $salesChannel,
            'total' => $totals['total'],
            'giris_count' => $totals['giris'],
            'cikis_count' => $totals['cikis'],
            'icerde_count' => $totals['icerde'],
            'totals' => $totals,
            'items' => $pagedItems,
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => (int) ceil($total / $perPage),
                'count' => count($pagedItems),
            ],
        ];

        $this->response->success($payload);
    }

    /**
     * @param string[] $keys
     */
    private function firstRequestValue(array $keys, string $default): string
    {
        foreach ($keys as $key) {
            $value = $this->request->query($key, null);
            if ($value === null) {
                $value = $this->request->input($key, null);
            }
            if ($value !== null && trim((string) $value) !== '') {
                return (string) $value;
            }
        }

        return $default;
    }

    /**
     * satis parametresi: 0 = Site (kanal 0/NULL), diger sayilar satis_kanallari.id. Gonderilmezse null (filtre yok).
     * satis_kanallari tablosunda olmayan id gonderilirse 422 doner.
     */
    private function salesChannelFilter(): ?int
    {
        $value = trim($this->firstRequestValue(['satis', 'satis_kanali', 'satisKanali'], ''));
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d+$/', $value) !== 1) {
            throw new HttpException('satis 0 (Site) veya satis_kanallari id olmali.', 'VALIDATION_ERROR', 422);
        }

        $channelId = (int) $value;
        if ($channelId === 0) {
            return 0;
        }

        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM satis_kanallari WHERE id = :id');
        $stmt->bindValue(':id', $channelId, PDO::PARAM_INT);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            throw new HttpException('satis kanali bulunamadi: ' . $channelId, 'VALIDATION_ERROR', 422);
        }

        return $channelId;
    }

    private function hasSiteParam(): bool
    {
        foreach (['site', 'Site', 'site_id', 'SiteId', 'siteId', 'currentSite', 'currentSiteId'] as $key) {
            $value = $this->request->query($key, null);
            if ($value === null) {
                $value = $this->request->input($key, null);
            }
            if ($value !== null && trim((string) $value) !== '') {
                return true;
            }
        }

        return false;
    }

    private function siteId(): int
    {
        $value = $this->firstRequestValue(['site', 'Site', 'site_id', 'SiteId', 'siteId', 'currentSite', 'currentSiteId'], '1');
        if (!is_numeric($value) || (int) $value < 1) {
            throw new HttpException('site pozitif sayi olmali.', 'VALIDATION_ERROR', 422);
        }

        return (int) $value;
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function filterRowsBySearch(array $rows, string $search): array
    {
        $tokens = preg_split('/\s+/', $this->normalizeSearchText($search)) ?: [];
        $tokens = array_values(array_filter($tokens, function (string $token): bool {
            return $token !== '';
        }));

        if (!$tokens) {
            return $rows;
        }

        return array_values(array_filter($rows, function (array $row) use ($tokens): bool {
            $haystack = $this->normalizeSearchText(implode(' ', [
                (string) ($row['villa_ismi'] ?? ''),
                (string) ($row['musteri_adi'] ?? ''),
                (string) ($row['musteri_teli'] ?? ''),
                (string) ($row['villa_sahibi_ismi'] ?? ''),
                (string) ($row['villa_sahibi_teli'] ?? ''),
                (string) ($row['satis_kanali'] ?? ''),
            ]));

            foreach ($tokens as $token) {
                if (strpos($haystack, $token) === false) {
                    return false;
                }
            }

            return true;
        }));
    }

    private function normalizeSearchText(string $value): string
    {
        $value = trim($value);
        $value = function_exists('mb_strtolower')
            ? mb_strtolower($value, 'UTF-8')
            : strtolower($value);

        return preg_replace('/\s+/', ' ', $value) ?? '';
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function fetchRows(string $type, string $startDate, string $endDate, ?int $siteId, ?int $salesChannel = null): array
    {
        $reservationIdSql = $this->doluReservationIdSql();
        $whereSql = $this->dateWhere($type);
        $externalFilterSql = $this->columnExists('dbo.dolu', 'IsExternal')
            ? 'AND ISNULL(d.IsExternal, 0) <> 1'
            : '';
        // Site bos olan eski kayitlar varsayilan site (1) sayilir; rapor filtreleriyle ayni mantik.
        $siteFilterSql = $siteId !== null && $this->columnExists('dbo.kayitlar', 'site')
            ? 'AND ISNULL(k.site, 1) = :siteId'
            : '';
        // satis=0: kanal secilmemis (0/NULL) rezervasyonlar, yani Site.
        $salesChannelFilterSql = $salesChannel === null
            ? ''
            : ($salesChannel === 0
                ? 'AND ISNULL(k.satis_kanallari_id, 0) = 0'
                : 'AND k.satis_kanallari_id = :salesChannel');

        $orderDateSql = $type === 'cikis'
            ? 'CONVERT(date, d.tarih2, 103)'
            : 'CONVERT(date, d.tarih, 103)';
        $movementStatusLabel = $this->movementStatusLabel($type);
        $movementSortValue = $this->movementSortValue($type);
        $ownerNameSql = $this->ownerNameSql();
        $ownerPhoneSql = $this->ownerPhoneSql();
        $homeIdSql = $this->guestMovementsHomeIdSql();
        $caretakerNameSql = $this->caretakerNameSql();
        $caretakerPhoneSql = $this->caretakerPhoneSql();
        [$notifyLabelSql, $notifyNameSql, $notifyPhoneSql] = $this->notifyPersonSql($caretakerNameSql, $caretakerPhoneSql);
        [$salesChannelSelectSql, $salesChannelJoinSql] = $this->salesChannelSql();
        $homeCodeSql = $this->homeCodeSql();

        $sql = "  
    
SELECT

    d.id AS dolu_id,

    {$reservationIdSql} AS rezid,

    N'{$movementStatusLabel}' AS durum,

    N'{$movementStatusLabel}' AS hareket_durumu,

    '{$type}' AS hareket_tipi,

    {$movementSortValue} AS hareket_sira,

    CONVERT(varchar(10), {$orderDateSql}, 23) AS hareket_tarihi,

    h.id AS villa_id,

    ISNULL(" . $this->homeTitleSql('h', 'h.baslik') . ", k.adi) AS villa_ismi,

    h.url AS full_villa_url,

    h.url AS villa_url,

CONCAT(h.enlem, ',', h.boylam, '/@', h.enlem, ',', h.boylam, ',17z') AS konum,

CONCAT(k.id, ISNULL(REPLACE(CONVERT(varchar(5), k.islem_tarihi, 108), ':', ''), '0000')) AS giris_bilgilendirme_kodu,

    CONCAT(k.id, ISNULL(REPLACE(CONVERT(varchar(5), k.islem_tarihi, 108), ':', ''), '0000'), '/evsahibi') AS giris_bilgilendirme_evsahibi_kodu,

LTRIM(RTRIM(CONCAT(ISNULL(es.ad, ''), ' ', ISNULL(es.soyad, '')))) AS villa_sahibi_ismi,

    REPLACE(ISNULL(es.tel, ''), ' ', '') AS villa_sahibi_teli,

    {$caretakerNameSql} AS bakimci_adi,

    {$caretakerPhoneSql} AS bakimci_teli,

    {$notifyLabelSql} AS bilgilendirme_kisisi,

    {$notifyNameSql} AS bilgilendirme_kisisi_ismi,

    {$notifyPhoneSql} AS bilgilendirme_kisisi_teli,

    k.musteri AS musteri_adi,

    LTRIM(RTRIM(ISNULL(k.telefon, ''))) AS musteri_teli,

    {$salesChannelSelectSql},

    CONVERT(varchar(10), d.tarih, 104) AS giris_tarihi,

    CONVERT(varchar(10), d.tarih2, 104) AS cikis_tarihi,
	
	CONCAT(CONVERT(varchar(10), d.tarih, 104), ' - ', CONVERT(varchar(10), d.tarih2, 104)) AS konaklama_tarih_araligi,
	
	CONCAT(h.url, '?rez=', k.id) AS villa_yorum_url,

    CONCAT(h.url, '?rez=', k.id) AS villa_yorum_linki,

    {$homeCodeSql} AS villa_kodu,

    LTRIM(RTRIM(ISNULL(CONVERT(nvarchar(500), " . $this->homeTitleSql('h', 'h.baslik') . "), N''))) AS villa_basligi,

    N'' AS google_yorum_linki,

    d.durum AS rezervasyon_durum,

    CASE d.durum

        WHEN 0 THEN N'Onay Bekliyor'

        WHEN 1 THEN N'Odeme Bekliyor'

        WHEN 2 THEN N'Sure Doldu'

        WHEN 3 THEN N'Onaylandi'

        WHEN 4 THEN N'Iptal Edildi'

        WHEN 5 THEN N'Silindi'

        WHEN 6 THEN N'Acik Rezervasyon'

        ELSE N'-'

    END AS rezervasyon_durum_text

FROM dolu d

INNER JOIN kayitlar k ON k.id = {$reservationIdSql}

LEFT JOIN homes h ON h.id = {$homeIdSql}

LEFT JOIN kullanici es ON es.id = h.evsahibi

{$salesChannelJoinSql}

WHERE {$whereSql}

  AND d.durum = 3

  AND ISNULL(k.musteri, '') <> ''

  AND {$reservationIdSql} IS NOT NULL

  {$externalFilterSql}

  {$siteFilterSql}

  {$salesChannelFilterSql}

ORDER BY

    {$orderDateSql} ASC,

    h.baslik ASC,

    k.musteri ASC";



        $stmt = $this->db->pdo()->prepare($sql);

        $this->bindDateWhereValues($stmt, $startDate, $endDate);
        if ($siteFilterSql !== '') {
            $stmt->bindValue(':siteId', $siteId, PDO::PARAM_INT);
        }
        if ($salesChannel !== null && $salesChannel !== 0) {
            $stmt->bindValue(':salesChannel', $salesChannel, PDO::PARAM_INT);
        }

        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $googleReviewUrl = $this->googleReviewUrl($siteId);
        foreach ($rows as &$row) {
            $row['google_yorum_linki'] = $googleReviewUrl;
            foreach (['dolu_id', 'rezid', 'villa_id', 'rezervasyon_durum', 'satis_kanali_id'] as $field) {
                if (array_key_exists($field, $row) && $row[$field] !== null && $row[$field] !== '') {
                    $row[$field] = (int) $row[$field];
                }
            }
            if (array_key_exists('hareket_sira', $row)) {
                $row['hareket_sira'] = (int) $row['hareket_sira'];
            }
            if (array_key_exists('full_villa_url', $row)) {
                $row['full_villa_url'] = $this->fullHomeUrl((string) $row['full_villa_url']);
            }
            // villa_yorum_url eski haliyle (goreli) kalir; villa_yorum_linki tam adres (WhatsApp butonu / mesaj icin).
            if (array_key_exists('villa_yorum_linki', $row)) {
                $row['villa_yorum_linki'] = $this->fullHomeUrl((string) $row['villa_yorum_linki']);
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * Rezervasyonun satis kanali (kayitlar.satis_kanallari_id -> satis_kanallari.baslik/color).
     * Kanal secilmemisse (0/NULL) veya bulunamazsa satis_kanali 'Site' doner.
     *
     * @return array{0:string,1:string} [select, join]
     */
    private function salesChannelSql(): array
    {
        $empty = ["NULL AS satis_kanali_id,\n\n    N'Site' AS satis_kanali,\n\n    NULL AS satis_kanali_renk", ''];
        if (!$this->columnExists('dbo.kayitlar', 'satis_kanallari_id')) {
            return $empty;
        }
        if (!$this->tableExists('dbo.satis_kanallari')) {
            $empty[0] = "k.satis_kanallari_id AS satis_kanali_id,\n\n    N'Site' AS satis_kanali,\n\n    NULL AS satis_kanali_renk";
            return $empty;
        }

        $colorSql = $this->columnExists('dbo.satis_kanallari', 'color')
            ? "NULLIF(LTRIM(RTRIM(CONVERT(nvarchar(50), sk.color))), N'')"
            : 'NULL';

        return [
            "k.satis_kanallari_id AS satis_kanali_id,\n\n    ISNULL(NULLIF(LTRIM(RTRIM(CONVERT(nvarchar(255), sk.baslik))), N''), N'Site') AS satis_kanali,\n\n    {$colorSql} AS satis_kanali_renk",
            'LEFT JOIN satis_kanallari sk ON sk.id = k.satis_kanallari_id',
        ];
    }

    /**
     * Villa kodu (homes.evkodu). Kolon yoksa veya bossa villa id'si doner.
     */
    private function homeCodeSql(): string
    {
        if (!$this->columnExists('dbo.homes', 'evkodu')) {
            return 'CONVERT(nvarchar(50), h.id)';
        }

        return "ISNULL(NULLIF(LTRIM(RTRIM(CONVERT(nvarchar(255), h.evkodu))), N''), CONVERT(nvarchar(50), h.id))";
    }

    /**
     * Sitenin Google yorum linki (config guest_movements_google_review_url). Tek adres (string) ya da
     * site id'sine gore adres ([1 => '...', 2 => '...']) olabilir. Bossa '' doner.
     */
    private function googleReviewUrl(?int $siteId): string
    {
        $value = $this->app['guest_movements_google_review_url'] ?? '';
        if (is_array($value)) {
            $value = $value[$siteId ?? 1] ?? ($value[1] ?? '');
        }

        return trim((string) $value);
    }

    /**
     * Villanin bakimci adi (homes.bakimciad). Kolon yoksa bos doner.
     */
    private function caretakerNameSql(): string
    {
        if (!$this->columnExists('dbo.homes', 'bakimciad')) {
            return "N''";
        }

        return "LTRIM(RTRIM(ISNULL(CONVERT(nvarchar(255), h.bakimciad), N'')))";
    }

    /**
     * Villanin bakimci telefonu (homes.bakimcitel, bosluklar silinir). Kolon yoksa bos doner.
     */
    private function caretakerPhoneSql(): string
    {
        if (!$this->columnExists('dbo.homes', 'bakimcitel')) {
            return "''";
        }

        return "REPLACE(LTRIM(RTRIM(ISNULL(CONVERT(varchar(50), h.bakimcitel), ''))), ' ', '')";
    }

    /**
     * Villa detayindaki "Bilgilendirme Kisisi" (homes.bilgilendirme_kisisi: 0/NULL = Ev sahibi, 1 = Bakimci).
     * Giris bilgilendirmesi gibi ev sahibi mesajlari alici olarak bilgilendirme_kisisi_teli kolonunu kullanir.
     * Bakimci secili ama bakimci telefonu bossa ev sahibine duser. Kolon yoksa hep ev sahibi.
     *
     * @return array{0:string,1:string,2:string} [etiket, isim, telefon]
     */
    private function notifyPersonSql(string $caretakerNameSql, string $caretakerPhoneSql): array
    {
        $ownerNameSql = "LTRIM(RTRIM(CONCAT(ISNULL(es.ad, ''), ' ', ISNULL(es.soyad, ''))))";
        $ownerPhoneSql = "REPLACE(ISNULL(es.tel, ''), ' ', '')";

        if (!$this->columnExists('dbo.homes', 'bilgilendirme_kisisi')) {
            return ["N'Ev sahibi'", $ownerNameSql, $ownerPhoneSql];
        }

        $useCaretakerSql = "ISNULL(h.bilgilendirme_kisisi, 0) = 1 AND NULLIF({$caretakerPhoneSql}, '') IS NOT NULL";

        return [
            "CASE WHEN {$useCaretakerSql} THEN N'Bakımcı' ELSE N'Ev sahibi' END",
            "CASE WHEN {$useCaretakerSql} THEN {$caretakerNameSql} ELSE {$ownerNameSql} END",
            "CASE WHEN {$useCaretakerSql} THEN {$caretakerPhoneSql} ELSE {$ownerPhoneSql} END",
        ];
    }

    private function ownerNameSql(): string
    {
        $ownerNameSql = "LTRIM(RTRIM(CONCAT(ISNULL(es.ad, ''), ' ', ISNULL(es.soyad, ''))))";
        if (empty($this->app['guest_movements_use_caretaker_owner_fallback'])) {
            return $ownerNameSql;
        }

        return "COALESCE(NULLIF({$ownerNameSql}, ''), NULLIF(LTRIM(RTRIM(ISNULL(h.BakimciAd, ''))), ''), '')";
    }

    private function ownerPhoneSql(): string
    {
        $ownerPhoneSql = "REPLACE(ISNULL(es.tel, ''), ' ', '')";
        if (empty($this->app['guest_movements_use_caretaker_owner_fallback'])) {
            return $ownerPhoneSql;
        }

        return "COALESCE(NULLIF({$ownerPhoneSql}, ''), NULLIF(REPLACE(ISNULL(h.BakimciTel, ''), ' ', ''), ''), '')";
    }

    private function dateWhere(string $type): string
    {
        if ($type === 'giris') {
            return 'CONVERT(date, d.tarih, 103) >= CONVERT(date, :startDate, 23)
                AND CONVERT(date, d.tarih, 103) < CONVERT(date, :endDate, 23)';
        }
        if ($type === 'cikis') {
            return 'CONVERT(date, d.tarih2, 103) >= CONVERT(date, :startDate, 23)
                AND CONVERT(date, d.tarih2, 103) < CONVERT(date, :endDate, 23)';
        }

        return 'CONVERT(date, d.tarih, 103) < CONVERT(date, :startDate, 23)
            AND CONVERT(date, d.tarih2, 103) >= CONVERT(date, :endDate, 23)';
    }

    private function bindDateWhereValues(\PDOStatement $stmt, string $startDate, string $endDate): void
    {
        $stmt->bindValue(':startDate', $startDate);
        $stmt->bindValue(':endDate', $endDate);
    }

    private function nextDate(string $date): string
    {
        return (new DateTime($date))->modify('+1 day')->format('Y-m-d');
    }

    private function movementStatusLabel(string $type): string
    {
        if ($type === 'giris') {
            return 'Giriş Yapacaklar';
        }
        if ($type === 'cikis') {
            return 'Çıkış Yapacaklar';
        }

        return 'İçerideki Misafirler';
    }

    private function movementSortValue(string $type): int
    {
        if ($type === 'giris') {
            return 1;
        }
        if ($type === 'icerde') {
            return 2;
        }

        return 3;
    }

    private function doluReservationIdSql(): string
    {
        foreach (['kayitid', 'kayitId'] as $column) {
            if ($this->columnExists('dbo.dolu', $column)) {
                return 'd.[' . $column . ']';
            }
        }

        throw new HttpException('Dolu kayit id kolonu bulunamadi.', 'CONFIG_ERROR', 500);
    }

    private function guestMovementsHomeIdSql(): string
    {
        $useKayitlarEvid = $this->configBool('guest_movements_home_id_column', false);

        return $useKayitlarEvid ? 'k.evid' : 'd.emlak';
    }

    private function configBool(string $key, bool $default): bool
    {
        if (!array_key_exists($key, $this->app)) {
            return $default;
        }

        $value = $this->app[$key];
        if (is_bool($value)) {
            return $value;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $parsed ?? $default;
    }

    private function tableExists(string $table): bool
    {
        $stmt = $this->db->pdo()->prepare("SELECT CASE WHEN OBJECT_ID(:table, 'U') IS NULL THEN 0 ELSE 1 END");
        $stmt->bindValue(':table', $table);
        $stmt->execute();

        return (int) $stmt->fetchColumn() === 1;
    }

    private function columnExists(string $table, string $column): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT CASE WHEN COL_LENGTH(:table, :column) IS NULL THEN 0 ELSE 1 END');
        $stmt->bindValue(':table', $table);
        $stmt->bindValue(':column', $column);
        $stmt->execute();

        return (int) $stmt->fetchColumn() === 1;
    }

    private function fullHomeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        $domain = defined('Domain') ? $this->normalizeDomain((string) constant('Domain')) : '';

        return $domain !== '' ? $domain . '/' . ltrim($url, '/') : $url;
    }

    private function normalizeDomain(string $domain): string
    {
        $domain = rtrim(trim($domain), '/');
        if ($domain !== '' && preg_match('#^https?://#i', $domain) !== 1) {
            $domain = 'https://' . $domain;
        }

        return $domain;
    }

    private function parseDate(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $formats = ['Y-m-d', 'd.m.Y', 'd/m/Y'];
        foreach ($formats as $format) {
            $date = DateTime::createFromFormat('!' . $format, $value);
            if ($date instanceof DateTime && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }

        throw new HttpException('tarih formati gecersiz. Ornek: 2026-08-17', 'VALIDATION_ERROR', 422);
    }
}
