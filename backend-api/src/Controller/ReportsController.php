<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\ReservationDiscountModel;
use DateTime;
use PDO;

/*
 * Raporlar kaynağı.
 * Ön yüzdeki rapor sayfalarına (BocekSoftV26 /reports/...) veri sağlar.
 *
 *   GET /backend-api/reports/summary         -> bugünkü satışlar + genel ciro/komisyon/rezervasyon kartları
 *   GET /backend-api/reports/period          -> tarih aralığı raporu (giriş veya işlem tarihine göre)
 *   GET /backend-api/reports/today-completed -> bugün tamamlanan (onaylanan) rezervasyonlar
 *   GET /backend-api/reports/today-cancelled -> bugün iptal edilen / süresi dolan / silinen rezervasyonlar
 *   GET /backend-api/reports/potential       -> günlük talep ve fırsat dağılımı (potansiyel rapor)
 *   GET /backend-api/reports/potential-options -> potansiyel raporu villa/bölge filtreleri
 *   GET /backend-api/reports/sales-by-channel -> onaylı rezervasyonların satış kanalına (firmaya) göre dağılımı
 *   GET /backend-api/reports/promotion-codes -> promosyon kodları (değer, stok, geçerlilik) ve rezervasyonlardaki kullanımı
 *   GET /backend-api/reports/demand-periods  -> en çok talep alan dönemler, lead time ve gece dağılımı
 *   GET /backend-api/reports/occupancy       -> verilen konaklama aralıkları için portföy doluluğu (%)
 *   GET /backend-api/reports/monthlyperformance -> aylık performans raporu
 *   GET /backend-api/reports/paxperformance     -> misafir (pax) performans raporu
 *   GET /backend-api/reports/monthlyperformance/filters -> aylık performans / pax filtre seçenekleri
 *   GET /backend-api/reports/slugs -> verilen emlak ID'lerinin slug listesi
 *   GET /backend-api/reports/vault -> kasa ve ödeme raporu (Acenta & Ev Sahibi cari takibi)
 *   GET /backend-api/reports/vaultfilters -> kasa / ödeme raporu filtre seçenekleri
 *
 * Panel karşılığı: rapor-yonetimi.asp. Sadece okuma yapar.
 * Silinme kodu siteye özeldir (ayar: reservation_deleted_status); yanıtta her zaman 5 döner.
 */
final class ReportsController extends Controller
{
    /** Tarih aralığı raporunda kullanılan tarih tipleri (panel: dateType). */
    private const DATE_TYPE_CHECK_IN = 0;
    private const DATE_TYPE_TRANSACTION = 1;

    /** kayitlar.odeme değerleri. */
    private const PAYMENT_CREDIT_CARD = 1;
    private const PAYMENT_TRANSFER = 2;

    /** Aylık performans ve potansiyel raporu filtrelerindeki tarih tipleri (dateType). */
    private const REPORT_DATE_TYPES = [
        ['id' => 'islem_tarihi', 'name' => 'İşlem Tarihi (Kayıt / Rezervasyon Oluşturulma Tarihi)', 'value' => 'islem_tarihi'],
        ['id' => 'rez_tarihi', 'name' => 'Rezervasyon Tarihi (Giriş Tarihi)', 'value' => 'rez_tarihi'],
    ];

    /** Potansiyel raporunda izin verilen en uzun aralık (gün). */
    private const MAX_POTENTIAL_DAYS = 366;

    /** Lead time dağılımı aralıkları (gün): 0-3, 4-14, 15-45, 46+. Sırası SQL'deki CASE ile aynı. */
    private const LEAD_TIME_BUCKETS = [
        '0 - 3 Gün Kala (Son Dakika / Last-Minute)',
        '4 - 14 Gün Kala (Kısa Vade)',
        '15 - 45 Gün Kala (Standart Sezon Planı)',
        '46+ Gün Kala (Erken Rezervasyon)',
    ];

    /** DateTime::format('w') -> gün adı. */
    private const DAY_NAMES = ['Pazar', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi'];

    /** Durum etiketleri — ReservationStatusController ile aynı. */
    private const STATUS_LABELS = [
        2 => 'Süresi Doldu',
        3 => 'Onaylandı',
        4 => 'İptal Edildi',
        5 => 'Silindi',
    ];

    /** Rezervasyon listesindeki durum etiketleri (dolu.durum) — ReservationStatusController ile aynı. */
    private const RESERVATION_STATUS_LABELS = [
        0 => 'Onay Bekliyor',
        1 => 'Ödeme Bekliyor',
        2 => 'Süre Doldu',
        3 => 'Onaylandı',
        4 => 'İptal Edildi',
        5 => 'Silindi',
        6 => 'Açık Rezervasyon',
    ];

    /** Potansiyel raporu rezervasyon listesindeki en fazla kayıt. */
    private const MAX_POTENTIAL_RESERVATIONS = 5000;

    /** Satış kanalı raporu listesindeki en fazla kayıt (kanal toplamları sınırsızdır). */
    private const MAX_CHANNEL_SALES = 1000;

    /**
     * Bugünkü satışlar ile genel ciro, komisyon ve rezervasyon sayılarını döner.
     *
     * @Get("summary")
     */
    public function summary(): void
    {
        $deleted = $this->deletedStatus();
        $sql = "
SELECT
    (SELECT COUNT(k.id)
       FROM kayitlar k
       INNER JOIN dolu d ON d.kayitid = k.id
      WHERE k.islem_tarihi >= t.bugun AND k.islem_tarihi < t.yarin
        AND d.durum IN (0, 1, 3)) AS bugun_rez_adet,
    (SELECT ISNULL(SUM(k.tutar * ISNULL(k.kur, 1)), 0)
       FROM kayitlar k
       INNER JOIN dolu d ON d.kayitid = k.id
      WHERE k.islem_tarihi >= t.bugun AND k.islem_tarihi < t.yarin
        AND d.durum = 3) AS bugun_on_odeme,
    (SELECT ISNULL(SUM(ISNULL(TRY_CONVERT(float, dbo.fnTemizle(k.toplam_tutar)), 0) * ISNULL(k.kur, 1)), 0)
       FROM kayitlar k
       INNER JOIN dolu d ON d.kayitid = k.id
      WHERE d.durum = 3) AS toplam_ciro,
    (SELECT ISNULL(SUM((ISNULL(TRY_CONVERT(float, dbo.fnTemizle(k.toplam_tutar)), 0) / 100 * k.kazancOrani) * ISNULL(k.kur, 1)), 0)
       FROM kayitlar k
       INNER JOIN dolu d ON d.kayitid = k.id
      WHERE d.durum = 3) AS net_komisyon,
    (SELECT COUNT(k.id)
       FROM kayitlar k
       INNER JOIN dolu d ON d.kayitid = k.id
      WHERE d.durum = 3) AS toplam_kesinlesen,
    (SELECT COUNT(k.id)
       FROM kayitlar k
       INNER JOIN dolu d ON d.kayitid = k.id
      WHERE d.durum IN (2, 4, {$deleted})) AS toplam_iptal
FROM (SELECT CAST(GETDATE() AS date) AS bugun, DATEADD(day, 1, CAST(GETDATE() AS date)) AS yarin) AS t";

        $row = $this->fetchOne($sql, []);

        $this->response->success([
            'today' => [
                'reservation_count' => (int) $row['bugun_rez_adet'],
                'prepayment_total' => $this->money($row['bugun_on_odeme']),
            ],
            'overall' => [
                'revenue_total' => $this->money($row['toplam_ciro']),
                'commission_total' => $this->money($row['net_komisyon']),
                'confirmed_count' => (int) $row['toplam_kesinlesen'],
                'cancelled_count' => (int) $row['toplam_iptal'],
            ],
        ]);
    }

    /**
     * Seçilen tarih aralığının satış raporunu döner. Tutarlar TL'ye çevrilmiştir.
     *
     * @Get("period")
     * @query startDate string Başlangıç tarihi (YYYY-MM-DD veya DD.MM.YYYY), varsayılan bugün
     * @query endDate string Bitiş tarihi, dahil (YYYY-MM-DD veya DD.MM.YYYY), varsayılan bugün
     * @query dateType int 0 giriş tarihi, 1 işlem tarihi (varsayılan 1)
     */
    public function period(): void
    {
        $today = (new DateTime('today'))->format('Y-m-d');
        $startDate = $this->parseDate((string) $this->request->query('startDate', ''), $today);
        $endDate = $this->parseDate((string) $this->request->query('endDate', ''), $today);
        if ($endDate < $startDate) {
            throw new HttpException('endDate startDate tarihinden önce olamaz.', 'VALIDATION_ERROR', 422);
        }

        $dateType = (int) $this->request->query('dateType', (string) self::DATE_TYPE_TRANSACTION);
        if (!in_array($dateType, [self::DATE_TYPE_CHECK_IN, self::DATE_TYPE_TRANSACTION], true)) {
            throw new HttpException('dateType 0 (giriş) veya 1 (işlem) olmalı.', 'VALIDATION_ERROR', 422);
        }

        // İşlem tarihine göre: kayıtlar ve gelen rezervasyon sayısı işlem tarihine göre.
        // Giriş tarihine göre: ikisi de giriş tarihidir.
        if ($dateType === self::DATE_TYPE_TRANSACTION) {
            $filterColumn = 'k.islem_tarihi';
            $countColumn = 'k.islem_tarihi';
        } else {
            $filterColumn = 'k.rez_tarihi';
            $countColumn = 'k.rez_tarihi';
        }

        $deleted = $this->deletedStatus();
        $tl = "(CASE WHEN k.doviz = 'tl' THEN 1 ELSE k.kur END)";
        $toplamTutar = 'ISNULL(TRY_CONVERT(float, dbo.fnTemizle(k.toplam_tutar)), 0)';
        // Tarihler parseDate'ten yalnızca Y-m-d olarak gelir; panel gibi sabit yazılır. Parametreli halde
        // SQL Server değeri bilmeden plan kurup zaman aşımına düşüyordu.
        $range = $this->rangeLiterals($startDate, $endDate);
        $inRange = "{$countColumn} >= {$range['start']} AND {$countColumn} < {$range['end']}";

        $sql = "
SELECT
    ISNULL(SUM(CASE WHEN d.durum IN (0, 1, 3) AND {$inRange} THEN 1 ELSE 0 END), 0) AS rez_adet,
    ISNULL(SUM(CASE WHEN {$inRange} THEN 1 ELSE 0 END), 0) AS gelen_rez,
    ISNULL(SUM(CASE WHEN d.durum = 3 THEN {$toplamTutar} * {$tl} ELSE 0 END), 0) AS toplam_ciro,
    ISNULL(SUM(CASE WHEN d.durum = 3 THEN k.tutar * {$tl} ELSE 0 END), 0) AS toplam_on_odeme,
    ISNULL(SUM(CASE WHEN d.durum = {$deleted} THEN 1 ELSE 0 END), 0) AS silinen_rez,
    ISNULL(SUM(CASE WHEN d.durum = 3 THEN 1 ELSE 0 END), 0) AS kesinlesen_rez,
    ISNULL(SUM(CASE WHEN d.durum = 4 THEN 1 ELSE 0 END), 0) AS iptal_rez,
    ISNULL(SUM(CASE WHEN d.durum = 3 THEN ({$toplamTutar} / 100 * k.kazancorani) * {$tl} ELSE 0 END), 0) AS toplam_komisyon,
    ISNULL(SUM(CASE WHEN d.durum = 1 THEN 1 ELSE 0 END), 0) AS odeme_bekleyen_adet,
    ISNULL(SUM(CASE WHEN d.durum = 1 THEN k.tutar * {$tl} ELSE 0 END), 0) AS odeme_bekleyen_toplam
FROM kayitlar k
INNER JOIN dolu d ON d.kayitid = k.id
WHERE {$filterColumn} >= {$range['start']} AND {$filterColumn} < {$range['end']}";

        $row = $this->fetchOne($sql, []);

        $confirmed = (int) $row['kesinlesen_rez'];
        $incoming = (int) $row['gelen_rez'];

        $this->response->success([
            'startDate' => $startDate,
            'endDate' => $endDate,
            'dateType' => $dateType,
            'reservation_count' => (int) $row['rez_adet'],
            'revenue_total' => $this->money($row['toplam_ciro']),
            'prepayment_total' => $this->money($row['toplam_on_odeme']),
            'deleted_count' => (int) $row['silinen_rez'],
            'confirmed_count' => $confirmed,
            'conversion_rate' => $incoming > 0 ? (int) round($confirmed * 100 / $incoming) : 0,
            'credit_card_total' => $this->paymentTotal(self::PAYMENT_CREDIT_CARD, $range),
            'transfer_total' => $this->paymentTotal(self::PAYMENT_TRANSFER, $range),
            'cancelled_count' => (int) $row['iptal_rez'],
            'pending_payment_count' => (int) $row['odeme_bekleyen_adet'],
            'pending_payment_total' => $this->money($row['odeme_bekleyen_toplam']),
            'commission_total' => $this->money($row['toplam_komisyon']),
        ]);
    }

    /**
     * Günlük talep ve fırsat dağılımı (potansiyel rapor). Tutarlar rezervasyon kuru ile TL'dir.
     *   Talep/potansiyel: o gün açılan her rezervasyon kaydı (kayitlar.islem_tarihi).
     *   Gerçekleşen/kaçan: o gün durumu değişen kayıtlar (kayitlar.son_durum_guncelleme), panel raporu gibi;
     *   gerçekleşen dolu.durum 3, kaçan 2 (süresi doldu) + 4 (iptal) + silinen. Önceki günlerin talepleri de gelir.
     *   Alınan ön ödeme (prepaymentTotal): gerçekleşenlerle aynı küme (dolu.durum 3) ve gün; ön ödeme kayitlar.tutar.
     *   Panel rapor-yonetimi.asp "Toplam Alınan Ön Ödeme" kayitlar.kayit_durum'a bakar; kayit_durum dolu ile senkron
     *   olmayabildiği için (ör. 99568: kayit_durum 1, dolu.durum 3) burada dolu.durum kullanılır, panelden fazla çıkabilir.
     *   dateType=rez_tarihi verilirse tüm metrikler (talep, gerçekleşen/kaçan, ön ödeme, kurala uymayan) giriş
     *   tarihine (kayitlar.rez_tarihi) göre filtrelenir ve günlere dağıtılır: o gün girişli talepler ve sonuçları.
     *
     * @Get("potential")
     * @query startDate string Başlangıç tarihi (YYYY-MM-DD veya DD.MM.YYYY), varsayılan 6 gün önce
     * @query endDate string Bitiş tarihi, dahil (YYYY-MM-DD veya DD.MM.YYYY), varsayılan bugün
     * @query villaIds string Virgülle ayrılmış villa (homes.id) kimlikleri
     * @query regionIds string Virgülle ayrılmış bölge (destinations.id) kimlikleri
     * @query salesChannelIds string Virgülle ayrılmış satış kanalı (satis_kanallari.id) kimlikleri; 0 = Site (potential-options salesChannels)
     * @query dateType string islem_tarihi (varsayılan) veya rez_tarihi (giriş tarihi); potential-options dateTypes
     * Rezervasyon listesi ayrı endpoint'te: potential/reservations (aynı filtreler).
     */
    public function potential(): void
    {
        $f = $this->potentialFilters();
        $startDate = $f['startDate'];
        $endDate = $f['endDate'];
        $dateTypeStr = $f['dateType'];
        $requestDay = $f['requestDay'];
        $resultDay = $f['resultDay'];
        $range = $f['range'];
        $filter = $f['filter'];
        $joins = '';

        $deleted = $this->deletedStatus();
        $durum = 'd.durum';
        $lost = "{$durum} IN (2, 4, {$deleted})";
        $tutar = "ISNULL(TRY_CONVERT(float, dbo.fnTemizle(k.toplam_tutar)), 0) * (CASE WHEN k.doviz = 'tl' THEN 1 ELSE ISNULL(k.kur, 1) END)";
        $gece = 'ISNULL(DATEDIFF(day, k.rez_tarihi, k.gelecek_tarih), 0)';

        $from = "FROM kayitlar k\nINNER JOIN dolu d ON d.kayitid = k.id{$joins}";

        // Talepler: geldiği güne (dateType=rez_tarihi ise giriş tarihine) göre.
        $requestSql = "
SELECT
    CONVERT(varchar(10), CAST({$requestDay} AS date), 23) AS gun,
    COUNT(*) AS talep,
    SUM({$gece}) AS talep_gece,
    SUM({$tutar}) AS potansiyel
{$from}
WHERE {$requestDay} >= {$range['start']} AND {$requestDay} < {$range['end']}{$filter}
GROUP BY CAST({$requestDay} AS date)";

        // Sonuçlar: onaylandığı / kaçtığı (son durum değişikliği) güne (dateType=rez_tarihi ise giriş tarihine) göre.
        $resultSql = "
SELECT
    CONVERT(varchar(10), CAST({$resultDay} AS date), 23) AS gun,
    SUM(CASE WHEN {$durum} = 3 THEN 1 ELSE 0 END) AS gerceklesen,
    SUM(CASE WHEN {$durum} = 3 THEN {$gece} ELSE 0 END) AS gerceklesen_gece,
    SUM(CASE WHEN {$durum} = 3 THEN {$tutar} ELSE 0 END) AS gerceklesen_ciro,
    SUM(CASE WHEN {$lost} THEN 1 ELSE 0 END) AS kacan,
    SUM(CASE WHEN {$lost} THEN {$tutar} ELSE 0 END) AS kacan_ciro,
    SUM(CASE WHEN {$durum} = 2 THEN 1 ELSE 0 END) AS suresi_dolan,
    -- Alınan ön ödeme: gerçekleşenlerle aynı küme (dolu.durum = 3). kayitlar.kayit_durum dolu ile senkron
    -- olmayabiliyor (ör. kayit_durum 1, dolu.durum 3), o yüzden kullanılmaz. Kur boşsa dövizli tutar sayılmaz (panel gibi).
    SUM(CASE WHEN {$durum} = 3 THEN k.tutar * (CASE WHEN k.doviz = 'tl' THEN 1 ELSE k.kur END) ELSE 0 END) AS on_odeme
{$from}
WHERE {$resultDay} >= {$range['start']} AND {$resultDay} < {$range['end']}
  AND ({$durum} = 3 OR {$lost}){$filter}
GROUP BY CAST({$resultDay} AS date)";

        $byDay = [];
        foreach ([$requestSql, $resultSql] as $sql) {
            foreach ($this->db->pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = (string) $row['gun'];
                $byDay[$key] = array_merge($byDay[$key] ?? [], $row);
            }
        }

        $ruleViolations = $this->lostShortStayCounts($from, $filter, $range, $lost, $resultDay);

        // Talep gelmeyen günler de tabloda 0 ile görünsün.
        $days = [];
        $cursor = new DateTime($startDate);
        $last = new DateTime($endDate);
        while ($cursor <= $last) {
            $key = $cursor->format('Y-m-d');
            $row = $byDay[$key] ?? [];
            $days[] = [
                'date' => $key,
                'dayName' => self::DAY_NAMES[(int) $cursor->format('w')],
                'totalInquiries' => (int) ($row['talep'] ?? 0),
                'totalNightsRequested' => (int) ($row['talep_gece'] ?? 0),
                'potentialRevenue' => $this->money($row['potansiyel'] ?? 0),
                'prepaymentTotal' => $this->money($row['on_odeme'] ?? 0),
                'confirmedBookings' => (int) ($row['gerceklesen'] ?? 0),
                'confirmedNights' => (int) ($row['gerceklesen_gece'] ?? 0),
                'confirmedRevenue' => $this->money($row['gerceklesen_ciro'] ?? 0),
                'lostInquiries' => (int) ($row['kacan'] ?? 0),
                'lostRevenue' => $this->money($row['kacan_ciro'] ?? 0),
                // Süresi dolan dolu.durum'dan; kurala uymayan CalculateController'ın kısa konaklama kuralından.
                // Diğer nedenler için veri yok.
                'lostReasons' => [
                    'deadDaysGap' => 0,
                    'minStayNotMet' => $ruleViolations[$key] ?? 0,
                    'optionExpired' => (int) ($row['suresi_dolan'] ?? 0),
                    'ruleMismatch' => 0,
                    'priceNegotiation' => 0,
                ],
            ];
            $cursor->modify('+1 day');
        }

        $this->response->success([
            'startDate' => $startDate,
            'endDate' => $endDate,
            'dateType' => $dateTypeStr,
            'days' => $days,
            'meta' => ['count' => count($days)],
        ]);
    }

    /**
     * Potansiyel raporunun rezervasyon listesi (ayrı istek; rapor tablosu ile birlikte yüklenmez).
     * Panel rapor-yonetimi (genelRaporSayfasi.asp) gibi: dateType=islem_tarihi iken durumu (onay / iptal / süresi dolma)
     * aralıkta değişen kayıtlar (kayitlar.son_durum_guncelleme); dateType=rez_tarihi iken girişi aralıkta olanlar.
     * /potential'daki gerçekleşen / kaçan kayıtlarla aynı küme. Villa/bölge filtresi aynı.
     * Kolonlar ve tutarlar kasa raporu (vault) ile aynı hesaplanır. Silinen kayıtlar da listededir (durum 5).
     * Giriş tarihine göre sıralı, en fazla MAX_POTENTIAL_RESERVATIONS kayıt.
     *
     * @Get("potential/reservations")
     * @query startDate string Başlangıç tarihi (YYYY-MM-DD veya DD.MM.YYYY), varsayılan 6 gün önce
     * @query endDate string Bitiş tarihi, dahil (YYYY-MM-DD veya DD.MM.YYYY), varsayılan bugün
     * @query villaIds string Virgülle ayrılmış villa (homes.id) kimlikleri
     * @query regionIds string Virgülle ayrılmış bölge (destinations.id) kimlikleri
     * @query salesChannelIds string Virgülle ayrılmış satış kanalı (satis_kanallari.id) kimlikleri; 0 = Site (potential-options salesChannels)
     * @query dateType string islem_tarihi (varsayılan) veya rez_tarihi (giriş tarihi)
     * @query reservationStatus string Virgülle ayrılmış durumlar (0-6, silinen 5), varsayılan tümü
     */
    public function potentialReservations(): void
    {
        $f = $this->potentialFilters();

        $statusFilter = $this->request->query('reservationStatus');
        $statuses = ($statusFilter === null || $statusFilter === '' || $statusFilter === 'all')
            ? []
            : array_values(array_filter(array_map('intval', explode(',', (string) $statusFilter)), function (int $s): bool {
                return $s >= 0 && $s <= 6;
            }));

        $this->response->success([
            'startDate' => $f['startDate'],
            'endDate' => $f['endDate'],
            'dateType' => $f['dateType'],
        ] + $this->potentialReservationRows($f['filter'], $f['resultDay'], $f['range'], $statuses));
    }

    /**
     * /potential ve /potential/reservations ortak filtreleri: tarih aralığı, tarih tipi, villa/bölge/satış kanalı koşulları.
     *
     * @return array{startDate:string,endDate:string,dateType:string,requestDay:string,resultDay:string,range:array{start:string,end:string},filter:string}
     */
    private function potentialFilters(): array
    {
        $startDate = $this->parseDate(
            (string) $this->request->query('startDate', ''),
            (new DateTime('today'))->modify('-6 day')->format('Y-m-d')
        );
        $endDate = $this->parseDate((string) $this->request->query('endDate', ''), (new DateTime('today'))->format('Y-m-d'));
        if ($endDate < $startDate) {
            throw new HttpException('endDate startDate tarihinden önce olamaz.', 'VALIDATION_ERROR', 422);
        }
        if ((new DateTime($startDate))->diff(new DateTime($endDate))->days > self::MAX_POTENTIAL_DAYS) {
            throw new HttpException('Tarih aralığı en fazla ' . self::MAX_POTENTIAL_DAYS . ' gün olabilir.', 'VALIDATION_ERROR', 422);
        }

        $villaIds = $this->idList((string) $this->request->query('villaIds', ''));
        $regionIds = $this->idList((string) $this->request->query('regionIds', ''));

        // Tarih tipi: monthlyperformance ile aynı değerler (islem_tarihi | rez_tarihi).
        $isRezTarihi = $this->isRezTarihi($this->request->query('dateType') ?? $this->request->query('date_type'));

        $where = [];
        if ($villaIds) {
            $where[] = 'k.evid IN (' . implode(',', $villaIds) . ')';
        }
        if ($regionIds) {
            // HomesController'daki bölge filtresi: seçilen bölge villanın 3 seviyeli bölge ağacının herhangi biri.
            // Alt sorgu: rezervasyon listesi sorgusundaki homes/site join'leriyle alias çakışmasın.
            $regionList = implode(',', $regionIds);
            $where[] = "k.evid IN (
    SELECT rh.id
      FROM homes rh
     INNER JOIN destinations rd2 ON rd2.id = rh.emlak_bolgesi
      LEFT JOIN destinations rd1 ON rd1.id = rd2.cat
      LEFT JOIN destinations rd0 ON rd0.id = rd1.cat
     WHERE rd2.id IN ({$regionList}) OR rd1.id IN ({$regionList}) OR rd0.id IN ({$regionList}))";
        }
        $channelSql = $this->salesChannelSql();
        if ($channelSql !== '') {
            $where[] = $channelSql;
        }

        return [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'dateType' => $isRezTarihi ? 'rez_tarihi' : 'islem_tarihi',
            // İşlem tarihinde talepler geldiği güne, sonuçlar durum değişikliği gününe göre; giriş tarihinde hepsi girişe göre.
            // Onaylılar (dolu.durum 3) onay tarihine göre: açığa alınıp yeniden onaylanan kayıt ilk onay gününde kalır.
            'requestDay' => $isRezTarihi ? 'k.rez_tarihi' : 'k.islem_tarihi',
            'resultDay' => $isRezTarihi ? 'k.rez_tarihi' : $this->potentialResultDaySql(),
            'range' => $this->rangeLiterals($startDate, $endDate),
            'filter' => $where ? "\n  AND " . implode("\n  AND ", $where) : '',
        ];
    }

    /**
     * İşlem tarihi modunda sonuç günü: onaylı (dolu.durum 3) kayıtlarda onay tarihi
     * (onaylanmaTarihi2 varsa o, yoksa onaylanmaTarihi; YYYY-MM-DD veya DD.MM.YYYY), boşsa son_durum_guncelleme.
     * Onay tarihi ilk onayda bir kez yazılır ve rezervasyon detayından düzeltilebilir (reservation-operations/onay-tarihi).
     * İptal / süresi dolan / silinen kayıtlar son durum değişikliği gününe göre kalır. Sorguda k ve d alias'ı gerekir.
     */
    private function potentialResultDaySql(): string
    {
        $parsed = "(CASE WHEN CHARINDEX('-', k.onaylanmaTarihi) > 0 THEN TRY_CONVERT(date, k.onaylanmaTarihi, 102)"
            . " ELSE TRY_CONVERT(date, k.onaylanmaTarihi, 103) END)";
        $pdo = $this->db->pdo();
        if (!$this->hasColumn($pdo, 'kayitlar', 'onaylanmaTarihi')) {
            return 'k.son_durum_guncelleme';
        }
        $approval = $this->hasColumn($pdo, 'kayitlar', 'onaylanmaTarihi2')
            ? "COALESCE(TRY_CONVERT(date, k.onaylanmaTarihi2), {$parsed})"
            : $parsed;

        return "(CASE WHEN d.durum = 3 THEN COALESCE(CAST({$approval} AS datetime), k.son_durum_guncelleme)"
            . " ELSE k.son_durum_guncelleme END)";
    }

    /**
     * Potansiyel rezervasyon listesi sorgusu, toplamlar ve durum sayıları.
     *
     * @param string $filter potentialFilters() villa/bölge koşulları ("\n  AND ..." biçiminde)
     * @param string $dayColumn Aralığın uygulandığı kolon (k.son_durum_guncelleme veya k.rez_tarihi)
     * @param array{start:string,end:string} $range rangeLiterals() çıktısı
     * @param int[] $statuses Boşsa tüm durumlar; aksi halde dolu.durum (silinen için 5)
     */
    private function potentialReservationRows(string $filter, string $dayColumn, array $range, array $statuses): array
    {
        $pdo = $this->db->pdo();
        $deleted = $this->deletedStatus();
        $parts = $this->reservationListSqlParts($pdo);

        $statusSql = '';
        if ($statuses) {
            // Siteye özel silinme kodu: istekte 5 gelir, tabloda $deleted aranır.
            $codes = array_map(function (int $s) use ($deleted): int {
                return $s === 5 ? $deleted : $s;
            }, $statuses);
            $statusSql = "\n  AND d.durum IN (" . implode(',', array_unique($codes)) . ')';
        }

        $limit = self::MAX_POTENTIAL_RESERVATIONS;
        $sql = "
SELECT TOP " . ($limit + 1) . "
    {$parts['select']},
    CONVERT(varchar(19), k.son_durum_guncelleme, 120) AS son_durum_tarihi,
    CONVERT(varchar(19), k.islem_tarihi, 120) AS islem_tarihi_raw
FROM dbo.kayitlar k
INNER JOIN dbo.dolu d ON d.kayitid = k.id
{$parts['joins']}
WHERE {$dayColumn} >= {$range['start']} AND {$dayColumn} < {$range['end']}{$filter}{$statusSql}
ORDER BY k.rez_tarihi ASC, k.id ASC";

        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $truncated = count($rows) > $limit;
        if ($truncated) {
            $rows = array_slice($rows, 0, $limit);
        }

        $netCommissionBase = ReservationDiscountModel::commissionBase(
            ReservationDiscountModel::config(is_array($this->app['reservation_discount'] ?? null) ? $this->app['reservation_discount'] : [])
        ) === 'net';

        $items = [];
        $sum = ['toplam_tutar' => 0.0, 'on_odeme' => 0.0, 'kalan_odeme' => 0.0, 'hesap_evsahibi' => 0.0, 'temizlik' => 0.0, 'kar' => 0.0, 'gece' => 0];
        $statusCounts = [];
        foreach ($rows as $r) {
            $item = $this->reservationListItem($r, $netCommissionBase);
            // Durum değişikliği (onay / iptal) ve kayıt tarihi: liste İşlem Tarihi modunda son_durum_tarihi'ne göre süzülür.
            $item['son_durum_tarihi'] = (string) ($r['son_durum_tarihi'] ?? '');
            $item['islem_tarihi'] = (string) ($r['islem_tarihi_raw'] ?? '');
            // Kâr ödemeler (kasa) raporuyla aynı: reservationListItem kayitlar_odeme.kazanc_tutari'ni okur
            // (liste x komisyon% - site indirimi); satır yoksa aynı kuralla yedek hesap. Hesap ev sahibi ile tutarlı.
            foreach (array_keys($sum) as $key) {
                $sum[$key] += $item[$key] ?? 0;
            }
            $statusKey = $item['durum'] === null ? 'unknown' : (string) $item['durum'];
            if (!isset($statusCounts[$statusKey])) {
                $statusCounts[$statusKey] = ['durum' => $item['durum'], 'label' => $item['durum_label'], 'count' => 0];
            }
            $statusCounts[$statusKey]['count']++;
            $items[] = $item;
        }

        $totals = ['count' => count($items), 'gece' => $sum['gece']];
        foreach (['toplam_tutar', 'on_odeme', 'kalan_odeme', 'hesap_evsahibi', 'temizlik', 'kar'] as $key) {
            $totals[$key] = round($sum[$key], 2);
            $totals[$key . '_formatted'] = number_format($sum[$key], 2, ',', '.') . ' TL';
        }
        ksort($statusCounts);

        return [
            'items' => $items,
            'totals' => $totals,
            'statusCounts' => array_values($statusCounts),
            'meta' => [
                'count' => count($items),
                'limit' => $limit,
                'truncated' => $truncated,
                'statuses' => $statuses,
            ],
        ];
    }

    /**
     * Kaçan taleplerden villanın minimum konaklama kuralına uymayanları, kaçtığı güne göre sayar.
     * Kural CalculateController::isShortStay ile aynıdır: sezonun minimum gecesi (sezonlar.gece) 1'den büyük
     * ve talep daha kısaysa kurala uymaz; günlük kiralık villa (CalendarHomes.RoomType = 1), son dakika
     * dönemi ve kisasureli3'ün izin verdiği tam ara boşluk hariç. kisasureli3 takvimin bugünkü haline bakar.
     *
     * @param array{start:string,end:string} $range rangeLiterals() çıktısı
     * @param string $dayColumn Günlere dağıtılan kolon (k.son_durum_guncelleme veya dateType=rez_tarihi için k.rez_tarihi)
     * @return array<string,int> Y-m-d => adet
     */
    private function lostShortStayCounts(string $from, string $filter, array $range, string $lost, string $dayColumn = 'k.son_durum_guncelleme'): array
    {
        $pdo = $this->db->pdo();
        $sameAcrossSites = !empty($this->app['calculate_prices_same_across_sites']);
        $priceSite = $sameAcrossSites ? '1' : 'k.site';
        $roomTypeSql = $this->objectExists('KiralamaTakvimi.CalendarHomes', 'U')
            ? '(SELECT TOP 1 CONVERT(varchar(10), ch.RoomType) FROM KiralamaTakvimi.CalendarHomes ch WHERE ch.homesId = k.evid)'
            : 'CAST(NULL AS varchar(10))';

        $sql = "
SELECT
    CONVERT(varchar(10), CAST({$dayColumn} AS date), 23) AS gun,
    k.evid,
    CONVERT(varchar(10), CAST(k.rez_tarihi AS date), 23) AS giris,
    CONVERT(varchar(10), CAST(k.gelecek_tarih AS date), 23) AS cikis,
    DATEDIFF(day, k.rez_tarihi, k.gelecek_tarih) AS gece,
    ISNULL(sz.gece, 0) AS min_gece,
    {$roomTypeSql} AS room_type,
    CASE WHEN EXISTS (
        SELECT 1
          FROM sonDakika sd
         WHERE sd.site = {$priceSite}
           AND sd.islem_id = k.evid
           AND " . \App\Support\SqlDate::any('sd.tarih1') . " <= CAST(k.rez_tarihi AS date)
           AND " . \App\Support\SqlDate::any('sd.tarih2') . " >= CAST(k.gelecek_tarih AS date)
    ) THEN 1 ELSE 0 END AS son_dakika
{$from}  
OUTER APPLY (
    SELECT TOP 1 ISNULL(s.gece, 0) AS gece
      FROM sezonlar s
     WHERE s.site = {$priceSite}
       AND s.islem_id = k.evid
       AND s.islem = 'emlak'
       AND CAST(k.rez_tarihi AS date) BETWEEN " . \App\Support\SqlDate::any('s.tarih1') . " AND " . \App\Support\SqlDate::any('s.tarih2') . "
     ORDER BY s.id DESC
) AS sz
WHERE {$dayColumn} >= {$range['start']} AND {$dayColumn} < {$range['end']}
  AND {$lost}{$filter}";

        $hasShortStayFunction = $this->objectExists('dbo.kisasureli3', 'IF') || $this->objectExists('dbo.kisasureli3', 'TF');
        $counts = [];
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $minNight = (int) $row['min_gece'];
            if ((string) $row['room_type'] === '1' || $minNight <= 1 || (int) $row['son_dakika'] === 1
                || (int) $row['gece'] >= $minNight
            ) {
                continue;
            }
            if ($hasShortStayFunction && $this->isAllowedShortStay((int) $row['evid'], (string) $row['giris'], (string) $row['cikis'])) {
                continue;
            }
            $day = (string) $row['gun'];
            $counts[$day] = ($counts[$day] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * kisasureli3: villanın bu tarihlerde kısa konaklamaya izin verdiği boşluk (CalculateController ile aynı çağrı).
     */
    private function isAllowedShortStay(int $homeId, string $start, string $end): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT *
             FROM kisasureli3(:startDate, :endDate, {$homeId}, '1,2,3,4,5,6') AS kisasureli
             WHERE tarih = :startDate2 AND tarih2 = :endDate2"
        );
        $stmt->execute([
            'startDate' => $start,
            'endDate' => $end,
            'startDate2' => $start,
            'endDate2' => $end,
        ]);

        return (bool) $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function objectExists(string $name, string $type): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT OBJECT_ID(:objectName, :objectType) AS object_id');
        $stmt->execute(['objectName' => $name, 'objectType' => $type]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row && $row['object_id'] !== null;
    }

    /**
     * En çok talep alan konaklama dönemleri ve talep zamanlaması (potansiyel rapor 2. sekme).
     * Talep = seçilen aralıkta oluşturulan (kayitlar.islem_tarihi) her rezervasyon kaydı; dönem = talep edilen giriş-çıkış.
     * Lead time = giriş tarihi - talebin geldiği gün; girişten sonra açılan kayıtlar lead time'a katılmaz.
     *
     * @Get("demand-periods")
     * @query createdStart string Talep oluşturma başlangıcı (YYYY-MM-DD veya DD.MM.YYYY), varsayılan bu yılın başı
     * @query createdEnd string Talep oluşturma bitişi, dahil (YYYY-MM-DD veya DD.MM.YYYY), varsayılan bu yılın sonu
     * @query salesChannelIds string Virgülle ayrılmış satış kanalı (satis_kanallari.id) kimlikleri; 0 = Site (potential-options salesChannels)
     * @query limit int Dönem listesi uzunluğu (varsayılan 20, en fazla 50)
     */
    public function demandPeriods(): void
    {
        $year = (new DateTime('today'))->format('Y');
        $createdStart = $this->parseDate((string) $this->request->query('createdStart', ''), $year . '-01-01');
        $createdEnd = $this->parseDate((string) $this->request->query('createdEnd', ''), $year . '-12-31');
        if ($createdEnd < $createdStart) {
            throw new HttpException('createdEnd createdStart tarihinden önce olamaz.', 'VALIDATION_ERROR', 422);
        }
        $limit = min(50, max(1, (int) $this->request->query('limit', '20')));

        $pdo = $this->db->pdo();
        $range = $this->rangeLiterals($createdStart, $createdEnd);
        $giris = 'CAST(k.rez_tarihi AS date)';
        $cikis = 'CAST(k.gelecek_tarih AS date)';
        $gece = 'DATEDIFF(day, k.rez_tarihi, k.gelecek_tarih)';
        $lead = "DATEDIFF(day, CAST(k.islem_tarihi AS date), {$giris})";
        $channelSql = $this->salesChannelSql();
        $base = "FROM kayitlar k
INNER JOIN dolu d ON d.kayitid = k.id
WHERE k.islem_tarihi >= {$range['start']} AND k.islem_tarihi < {$range['end']}
  AND k.gelecek_tarih > k.rez_tarihi" . ($channelSql !== '' ? "\n  AND " . $channelSql : '');

        // Lead time dağılımı (sabit aralıklar) ve genel ortalama
        $leadRows = $pdo->query("
SELECT
    CASE WHEN {$lead} <= 3 THEN 0 WHEN {$lead} <= 14 THEN 1 WHEN {$lead} <= 45 THEN 2 ELSE 3 END AS bucket,
    COUNT(*) AS talep,
    SUM({$lead}) AS lead_toplam,
    AVG(CAST({$gece} AS float)) AS ort_gece
{$base}
  AND {$lead} >= 0
GROUP BY CASE WHEN {$lead} <= 3 THEN 0 WHEN {$lead} <= 14 THEN 1 WHEN {$lead} <= 45 THEN 2 ELSE 3 END")->fetchAll(PDO::FETCH_ASSOC);

        $buckets = [];
        foreach (self::LEAD_TIME_BUCKETS as $index => $label) {
            $buckets[$index] = ['key' => $index, 'label' => $label, 'inquiries' => 0, 'avgStayNights' => 0.0];
        }
        $leadCount = 0;
        $leadSum = 0;
        foreach ($leadRows as $row) {
            $index = (int) $row['bucket'];
            $buckets[$index]['inquiries'] = (int) $row['talep'];
            $buckets[$index]['avgStayNights'] = round((float) $row['ort_gece'], 1);
            $leadCount += (int) $row['talep'];
            $leadSum += (int) $row['lead_toplam'];
        }

        // En çok talep edilen gece sayısı
        $nightRows = $pdo->query("
SELECT TOP 1 {$gece} AS gece, COUNT(*) AS talep, SUM(COUNT(*)) OVER () AS toplam
{$base}
GROUP BY {$gece}
ORDER BY COUNT(*) DESC, {$gece} DESC")->fetchAll(PDO::FETCH_ASSOC);
        $topNights = $nightRows ? $nightRows[0] : null;

        // En sık giriş günü (haftanın günü PHP'de hesaplanır; SQL DATEFIRST/dil ayarına bağlı kalmasın)
        $weekdayCounts = array_fill(0, 7, 0);
        $checkInRows = $pdo->query("
SELECT CONVERT(varchar(10), {$giris}, 23) AS giris, COUNT(*) AS talep
{$base}
GROUP BY {$giris}")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($checkInRows as $row) {
            $weekdayCounts[(int) (new DateTime((string) $row['giris']))->format('w')] += (int) $row['talep'];
        }
        $topWeekday = array_sum($weekdayCounts) > 0 ? array_search(max($weekdayCounts), $weekdayCounts, true) : null;

        // En çok talep alan dönemler (giriş-çıkış)
        $periodRows = $pdo->query("
SELECT TOP {$limit}
    CONVERT(varchar(10), {$giris}, 23) AS giris,
    CONVERT(varchar(10), {$cikis}, 23) AS cikis,
    COUNT(*) AS talep,
    SUM(CASE WHEN d.durum = 3 THEN 1 ELSE 0 END) AS onay
{$base}
GROUP BY {$giris}, {$cikis}
ORDER BY COUNT(*) DESC, {$giris}")->fetchAll(PDO::FETCH_ASSOC);

        $periods = [];
        foreach ($periodRows as $row) {
            $periods[] = [
                'startDate' => (string) $row['giris'],
                'endDate' => (string) $row['cikis'],
                'nights' => (int) (new DateTime((string) $row['giris']))->diff(new DateTime((string) $row['cikis']))->days,
                'inquiries' => (int) $row['talep'],
                'confirmed' => (int) $row['onay'],
                'villas' => [],
                'occupancyRate' => null,
            ];
        }
        $this->fillPeriodVillasAndOccupancy($periods, $base, $giris, $cikis);

        $this->response->success([
            'createdStart' => $createdStart,
            'createdEnd' => $createdEnd,
            'totalInquiries' => array_sum($weekdayCounts),
            'avgLeadDays' => $leadCount > 0 ? (int) round($leadSum / $leadCount) : null,
            'topNights' => $topNights ? [
                'nights' => (int) $topNights['gece'],
                'share' => (int) $topNights['toplam'] > 0 ? (int) round((int) $topNights['talep'] * 100 / (int) $topNights['toplam']) : 0,
            ] : null,
            'topCheckInDay' => $topWeekday === null ? null : self::DAY_NAMES[$topWeekday],
            'leadTimes' => array_values($buckets),
            'periods' => $periods,
        ]);
    }

    /**
     * Verilen konaklama aralıkları için portföy doluluğu (%), sitenin veritabanından.
     * Ön yüzde Google Analytics'te en çok aranan aralıkların doluluğunu göstermek için kullanılır.
     *
     * @Get("occupancy")
     * @query ranges string required Virgülle ayrılmış YYYY-MM-DD_YYYY-MM-DD aralıkları (en fazla 50)
     */
    public function occupancy(): void
    {
        $ranges = [];
        foreach (explode(',', (string) $this->request->query('ranges', '')) as $part) {
            $dates = explode('_', trim($part));
            if (count($dates) !== 2 || trim($dates[0]) === '' || trim($dates[1]) === '') {
                continue;
            }
            $start = $this->parseDate($dates[0], '');
            $end = $this->parseDate($dates[1], '');
            if ($end > $start) {
                $ranges[$start . '|' . $end] = ['startDate' => $start, 'endDate' => $end];
            }
            if (count($ranges) >= 50) {
                break;
            }
        }
        $ranges = array_values($ranges);
        if (!$ranges) {
            throw new HttpException('ranges en az bir geçerli aralık içermeli. Örnek: 2026-08-03_2026-08-08', 'VALIDATION_ERROR', 422);
        }

        $rates = $this->occupancyRates($ranges);
        $items = [];
        foreach ($ranges as $index => $range) {
            $items[] = $range + ['occupancyRate' => $rates[$index]];
        }

        $this->response->success(['items' => $items]);
    }

    /**
     * Dönemlere en çok talep alan 3 villayı ve portföy doluluğunu ekler.
     * Doluluk = dönemle çakışan onaylı (dolu.durum 3) rezervasyonu olan aktif villa / aktif villa sayısı.
     *
     * @param array<int,array<string,mixed>> $periods
     */
    private function fillPeriodVillasAndOccupancy(array &$periods, string $base, string $giris, string $cikis): void
    {
        if (!$periods) {
            return;
        }

        // Tarihler veritabanından Y-m-d olarak geldi; yine de SQL'e yazmadan önce doğrulanır.
        $pairs = [];
        foreach ($periods as $period) {
            $start = (new DateTime($period['startDate']))->format('Y-m-d');
            $end = (new DateTime($period['endDate']))->format('Y-m-d');
            $pairs[] = "({$giris} = CONVERT(date, '{$start}', 23) AND {$cikis} = CONVERT(date, '{$end}', 23))";
        }
        $pdo = $this->db->pdo();

        $villaRows = $pdo->query("
SELECT CONVERT(varchar(10), {$giris}, 23) AS giris, CONVERT(varchar(10), {$cikis}, 23) AS cikis,
       ISNULL(" . $this->homeTitleSql('h', 'h.baslik') . ", '') AS villa, COUNT(*) AS talep
" . str_replace('INNER JOIN dolu d ON d.kayitid = k.id', "INNER JOIN dolu d ON d.kayitid = k.id\nLEFT JOIN homes h ON h.id = k.evid", $base) . "
  AND (" . implode(' OR ', $pairs) . ")
GROUP BY {$giris}, {$cikis}, h.baslik, h.evkodu
ORDER BY COUNT(*) DESC")->fetchAll(PDO::FETCH_ASSOC);
        $villasByPeriod = [];
        foreach ($villaRows as $row) {
            $key = $row['giris'] . '|' . $row['cikis'];
            if ($row['villa'] !== '' && count($villasByPeriod[$key] ?? []) < 3) {
                $villasByPeriod[$key][] = (string) $row['villa'];
            }
        }

        $rates = $this->occupancyRates($periods);
        foreach ($periods as $index => &$period) {
            $period['villas'] = $villasByPeriod[$period['startDate'] . '|' . $period['endDate']] ?? [];
            $period['occupancyRate'] = $rates[$index];
        }
        unset($period);
    }

    /**
     * Portföy doluluğu (%): aralıkla en az bir gece çakışan onaylı (dolu.durum 3) rezervasyonu olan aktif villa /
     * aktif villa sayısı. Yalnızca kayitlar'da karşılığı olan dolu satırları sayılır; kapatmalar ve Kiralama
     * Takvimi'nden içe aktarılan kopyalar (kayitid -1 / 0 / NULL) dahil değildir. Aktif villa yoksa null.
     *
     * @param array<int,array{startDate:string,endDate:string}> $ranges Y-m-d giriş-çıkış
     * @return array<int,int|null> $ranges ile aynı anahtarlar
     */
    private function occupancyRates(array $ranges): array
    {
        $rates = array_fill_keys(array_keys($ranges), null);
        if (!$ranges) {
            return $rates;
        }

        $pdo = $this->db->pdo();
        $activeVillas = (int) $pdo->query('SELECT COUNT(*) FROM homes WHERE aktif = 1')->fetchColumn();
        if ($activeVillas <= 0) {
            return $rates;
        }

        // Tarihler SQL'e yazılmadan önce DateTime'dan geçirilerek doğrulanır.
        $values = [];
        foreach ($ranges as $index => $range) {
            $start = (new DateTime($range['startDate']))->format('Y-m-d');
            $end = (new DateTime($range['endDate']))->format('Y-m-d');
            $values[] = '(' . (int) $index . ", CONVERT(date, '{$start}', 23), CONVERT(date, '{$end}', 23))";
        }

        $booked = [];
        foreach ($pdo->query("
SELECT r.i, COUNT(DISTINCT d.emlak) AS dolu_villa
  FROM (VALUES " . implode(', ', $values) . ") AS r(i, giris, cikis)
 INNER JOIN dolu d ON d.durum = 3
       AND TRY_CONVERT(date, d.tarih, 104) < r.cikis
       AND TRY_CONVERT(date, d.tarih2, 104) > r.giris
 INNER JOIN kayitlar k ON k.id = d.kayitid
 INNER JOIN homes h ON h.id = d.emlak AND h.aktif = 1
 GROUP BY r.i")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $booked[(int) $row['i']] = (int) $row['dolu_villa'];
        }

        foreach ($rates as $index => $rate) {
            $rates[$index] = (int) round(($booked[$index] ?? 0) * 100 / $activeVillas);
        }

        return $rates;
    }

    /**
     * Potansiyel raporu filtreleri: villalar, bölgeler, satış kanalları ve tarih tipleri (monthlyperformance/filters ile aynı dateTypes).
     *
     * @Get("potential-options")
     */
    public function potentialOptions(): void
    {
        $pdo = $this->db->pdo();

        $villas = $pdo->query(
            "SELECT h.id, " . $this->homeTitleSql('h', 'h.baslik') . " AS baslik, ISNULL(d.baslik, '') AS bolge, ISNULL(h.url, '') AS url
               FROM homes h
               LEFT JOIN destinations d ON d.id = h.emlak_bolgesi
              ORDER BY h.baslik ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $destinations = $pdo->query(
            'SELECT id, baslik AS title, cat AS parent_id FROM destinations ORDER BY baslik ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        $titles = [];
        foreach ($destinations as $destination) {
            $titles[(int) $destination['id']] = (string) $destination['title'];
        }

        $regions = [];
        foreach ($destinations as $destination) {
            $parentId = (int) $destination['parent_id'];
            $regions[] = [
                'id' => (int) $destination['id'],
                'title' => $parentId === 0
                    ? $destination['title'] . ' / Tümü'
                    : ($titles[$parentId] ?? '') . ' / ' . $destination['title'],
                'parent_id' => $parentId,
            ];
        }

        $channelTitles = $this->salesChannelTitles();

        $this->response->success([
            'villas' => array_map(function (array $row): array {
                return [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['baslik'],
                    'region' => (string) $row['bolge'],
                    'slug' => $this->urlSlug((string) $row['url']),
                ];
            }, $villas),
            'regions' => $regions,
            'salesChannels' => array_map(function (int $id, string $title): array {
                return ['id' => $id, 'title' => $title];
            }, array_keys($channelTitles), $channelTitles),
            'dateTypes' => self::REPORT_DATE_TYPES,
        ]);
    }

    /**
     * Satış kanalı (firma) raporu: onaylı (dolu.durum 3) rezervasyonların kayitlar.satis_kanallari_id'ye göre dağılımı.
     * Tutarlar /potential'daki gerçekleşen ciro gibi rezervasyon kuru ile TL'dir. Kanalı boş olanlar "Site"dir.
     * channelId yalnızca satış listesini süzer; kanal toplamları her zaman tüm kanalları içerir.
     *
     * @Get("sales-by-channel")
     * @query startDate string Başlangıç tarihi (YYYY-MM-DD veya DD.MM.YYYY)
     * @query endDate string Bitiş tarihi, dahil (YYYY-MM-DD veya DD.MM.YYYY)
     * @query dateType string islem_tarihi (varsayılan, onay tarihi) veya rez_tarihi (giriş tarihi)
     * @query channelId int Listede gösterilecek kanal (channels[].id); verilmezse tümü
     */
    public function salesByChannel(): void
    {
        $f = $this->potentialFilters();
        $pdo = $this->db->pdo();

        $titles = $this->salesChannelTitles();
        $channel = $this->salesChannelExpr($titles);
        $gece = 'ISNULL(DATEDIFF(day, k.rez_tarihi, k.gelecek_tarih), 0)';
        $tutar = "ISNULL(TRY_CONVERT(float, dbo.fnTemizle(k.toplam_tutar)), 0) * (CASE WHEN k.doviz = 'tl' THEN 1 ELSE ISNULL(k.kur, 1) END)";
        $from = 'FROM kayitlar k
INNER JOIN dolu d ON d.kayitid = k.id';
        $where = "WHERE {$f['resultDay']} >= {$f['range']['start']} AND {$f['resultDay']} < {$f['range']['end']}
  AND d.durum = 3{$f['filter']}";

        $channels = [];
        foreach ($pdo->query("
SELECT {$channel} AS kanal, COUNT(*) AS satis, SUM({$gece}) AS gece, SUM({$tutar}) AS tutar
{$from}
{$where}
GROUP BY {$channel}
ORDER BY SUM({$tutar}) DESC")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['kanal'];
            $channels[] = [
                'id' => $id,
                'title' => $titles[$id] ?? '',
                'sales' => (int) $row['satis'],
                'nights' => (int) $row['gece'],
                'amount' => $this->money($row['tutar']),
            ];
        }

        $channelId = $this->request->query('channelId');
        $itemSql = ($channelId === null || trim((string) $channelId) === '') ? '' : "\n  AND {$channel} = " . max(0, (int) $channelId);
        $limit = self::MAX_CHANNEL_SALES;
        $rows = $pdo->query("
SELECT TOP " . ($limit + 1) . "
    k.id,
    {$channel} AS kanal,
    ISNULL(" . $this->homeTitleSql('h', 'h.baslik') . ", '') AS villa,
    k.musteri,
    CONVERT(varchar(10), CAST({$f['resultDay']} AS date), 23) AS gun,
    CONVERT(varchar(10), CAST(k.rez_tarihi AS date), 23) AS giris,
    CONVERT(varchar(10), CAST(k.gelecek_tarih AS date), 23) AS cikis,
    {$gece} AS gece,
    {$tutar} AS tutar
{$from}
LEFT JOIN homes h ON h.id = k.evid
{$where}{$itemSql}
ORDER BY {$f['resultDay']} DESC, k.id DESC")->fetchAll(PDO::FETCH_ASSOC);
        $truncated = count($rows) > $limit;

        $this->response->success([
            'startDate' => $f['startDate'],
            'endDate' => $f['endDate'],
            'dateType' => $f['dateType'],
            'channels' => $channels,
            'items' => array_map(function (array $row) use ($titles): array {
                return [
                    'id' => (int) $row['id'],
                    'channelId' => (int) $row['kanal'],
                    'channelTitle' => $titles[(int) $row['kanal']] ?? '',
                    'villa' => (string) $row['villa'],
                    'customer' => (string) $row['musteri'],
                    'date' => (string) $row['gun'],
                    'checkIn' => (string) $row['giris'],
                    'checkOut' => (string) $row['cikis'],
                    'nights' => (int) $row['gece'],
                    'amount' => $this->money($row['tutar']),
                ];
            }, array_slice($rows, 0, $limit)),
            'meta' => ['limit' => $limit, 'truncated' => $truncated],
        ]);
    }

    /**
     * salesChannelIds parametresi için kayitlar (k) koşulu; filtre yoksa boş.
     */
    private function salesChannelSql(): string
    {
        $ids = [];
        foreach (explode(',', (string) $this->request->query('salesChannelIds', '')) as $value) {
            if (preg_match('/^\d{1,9}$/', trim($value)) === 1) {
                $ids[] = (int) trim($value);
            }
        }

        return $ids ? $this->salesChannelExpr($this->salesChannelTitles()) . ' IN (' . implode(',', array_unique($ids)) . ')' : '';
    }

    /**
     * Satış kanalları (id => başlık). Kanalı boş rezervasyon "Site"dir (rezervasyon formu gibi): tabloda "Site" satırı
     * varsa o, yoksa sanal 0 kaydı eklenir.
     *
     * @return array<int,string>
     */
    private function salesChannelTitles(): array
    {
        $titles = [];
        foreach ($this->db->pdo()->query('SELECT id, baslik FROM satis_kanallari ORDER BY baslik ASC')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $titles[(int) $row['id']] = trim((string) $row['baslik']);
        }

        return $this->siteChannelId($titles) === 0 ? [0 => 'Site'] + $titles : $titles;
    }

    /** @param array<int,string> $titles */
    private function siteChannelId(array $titles): int
    {
        foreach ($titles as $id => $title) {
            if (in_array($title, ['Site', 'SİTE', 'SITE', 'site'], true)) {
                return $id;
            }
        }

        return 0;
    }

    /**
     * Rezervasyonun satış kanalı (SQL); boş / 0 ise "Site" kanalı.
     *
     * @param array<int,string> $titles salesChannelTitles() çıktısı
     */
    private function salesChannelExpr(array $titles): string
    {
        return 'ISNULL(NULLIF(k.satis_kanallari_id, 0), ' . $this->siteChannelId($titles) . ')';
    }

    /**
     * Promosyon kodları ve kullanımı: kod tanımı (değer, tutar/yüzde, stok, geçerlilik) ile rezervasyonlardaki
     * (kayitlar.promotionCode) kullanım sayısı, son duruma göre dağılımı ve onaylıların TL toplamı.
     * Tarih verilirse kullanım o aralıkta YAPILAN rezervasyonlardan (islem_tarihi) sayılır, verilmezse tüm zamanlar.
     * Tanımı silinmiş ama rezervasyonda geçen kodlar da listelenir (defined=false). Silinen rezervasyonlar sayılmaz.
     *
     * @Get("promotion-codes")
     * @query startDate string Rezervasyon tarihi başlangıcı (Y-m-d, opsiyonel)
     * @query endDate string Rezervasyon tarihi bitişi (Y-m-d, dahil, opsiyonel)
     */
    public function promotionCodes(): void
    {
        $pdo = $this->db->pdo();
        $startDate = $this->parseDate((string) $this->request->query('startDate', ''), '');
        $endDate = $this->parseDate((string) $this->request->query('endDate', ''), '');

        $where = ['ISNULL(st.durum, -1) <> ' . $this->deletedStatus()];
        $params = [];
        if ($startDate !== '') {
            $where[] = 'CONVERT(date, k.islem_tarihi, 103) >= CONVERT(date, :startDate, 23)';
            $params['startDate'] = $startDate;
        }
        if ($endDate !== '') {
            $where[] = 'CONVERT(date, k.islem_tarihi, 103) <= CONVERT(date, :endDate, 23)';
            $params['endDate'] = $endDate;
        }
        $from = "FROM kayitlar k
OUTER APPLY (SELECT TOP 1 dolu.durum FROM dolu WHERE dolu.kayitid = k.id ORDER BY dolu.id DESC) AS st
WHERE " . implode("\n  AND ", $where);
        $tutar = "ISNULL(TRY_CONVERT(float, dbo.fnTemizle(k.toplam_tutar)), 0) * (CASE WHEN k.doviz = 'tl' THEN 1 ELSE ISNULL(k.kur, 1) END)";

        $usageSql = "
SELECT k.promotionCode AS code,
       COUNT(*) AS usage_count,
       SUM(CASE WHEN st.durum = 3 THEN 1 ELSE 0 END) AS confirmed,
       SUM(CASE WHEN st.durum IN (0, 1) THEN 1 ELSE 0 END) AS pending,
       SUM(CASE WHEN st.durum = 2 THEN 1 ELSE 0 END) AS expired,
       SUM(CASE WHEN st.durum = 4 THEN 1 ELSE 0 END) AS cancelled,
       SUM(CASE WHEN st.durum = 3 THEN {$tutar} ELSE 0 END) AS confirmed_total_tl
{$from}
  AND ISNULL(k.promotionCode, '') <> ''
GROUP BY k.promotionCode";

        // promotionCodes tablosu her kurulumda olmayabilir; yoksa sadece rezervasyondaki kodlar döner
        if ($this->objectExists('dbo.promotionCodes', 'U')) {
            $sql = "
WITH promo_usage AS ({$usageSql})
SELECT COALESCE(p.code, u.code) AS code,
       CASE WHEN p.code IS NULL THEN 0 ELSE 1 END AS defined,
       CONVERT(varchar(10), p.startDate, 23) AS start_date,
       CONVERT(varchar(10), p.endDate, 23) AS end_date,
       p.stock,
       CAST(p.isPrice AS int) AS is_price,
       p.value,
       CASE WHEN GETDATE() BETWEEN p.startDate AND p.endDate AND ISNULL(p.stock, 0) > 0 THEN 1 ELSE 0 END AS is_active,
       ISNULL(u.usage_count, 0) AS usage_count, ISNULL(u.confirmed, 0) AS confirmed, ISNULL(u.pending, 0) AS pending,
       ISNULL(u.expired, 0) AS expired, ISNULL(u.cancelled, 0) AS cancelled,
       ISNULL(u.confirmed_total_tl, 0) AS confirmed_total_tl
  FROM (SELECT * FROM promotionCodes WHERE ISNULL(code, '') <> '') p
  FULL OUTER JOIN promo_usage u ON u.code = p.code
 ORDER BY ISNULL(u.usage_count, 0) DESC, COALESCE(p.code, u.code) ASC";
        } else {
            $sql = "
WITH promo_usage AS ({$usageSql})
SELECT u.code, 0 AS defined, NULL AS start_date, NULL AS end_date, NULL AS stock, NULL AS is_price, NULL AS value,
       0 AS is_active, u.usage_count, u.confirmed, u.pending, u.expired, u.cancelled, u.confirmed_total_tl
  FROM promo_usage u
 ORDER BY u.usage_count DESC, u.code ASC";
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("
SELECT COUNT(*) AS total,
       SUM(CASE WHEN ISNULL(k.promotionCode, '') <> '' THEN 1 ELSE 0 END) AS with_code
{$from}");
        $stmt->execute($params);
        $totals = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $items = array_map(function (array $row): array {
            $usage = (int) $row['usage_count'];
            $confirmed = (int) $row['confirmed'];
            return [
                'code' => (string) $row['code'],
                'defined' => (int) $row['defined'] === 1,
                'start_date' => $row['start_date'],
                'end_date' => $row['end_date'],
                'stock' => $row['stock'] === null ? null : (int) $row['stock'],
                'is_price' => $row['is_price'] === null ? null : (int) $row['is_price'] === 1,
                'value' => $row['value'] === null ? null : (float) $row['value'],
                'is_active' => (int) $row['is_active'] === 1,
                'usage_count' => $usage,
                'confirmed' => $confirmed,
                'pending' => (int) $row['pending'],
                'expired' => (int) $row['expired'],
                'cancelled' => (int) $row['cancelled'],
                'confirmed_rate' => $usage > 0 ? round($confirmed * 100 / $usage, 1) : 0,
                'confirmed_total_tl' => $this->money($row['confirmed_total_tl']),
            ];
        }, $rows);

        $total = (int) ($totals['total'] ?? 0);
        $withCode = (int) ($totals['with_code'] ?? 0);
        $this->response->success([
            'items' => $items,
            'meta' => [
                'count' => count($items),
                'start_date' => $startDate !== '' ? $startDate : null,
                'end_date' => $endDate !== '' ? $endDate : null,
                'total_reservations' => $total,
                'promo_reservations' => $withCode,
                'promo_share' => $total > 0 ? round($withCode * 100 / $total, 1) : 0,
            ],
        ]);
    }

    /**
     * Villa adresinin son parçası, küçük harf: "/kiralik-villalar/villa-swan" → "villa-swan".
     * Google Analytics'teki villa sayfası görüntülemeleri bu değerle villaya eşlenir.
     */
    private function urlSlug(string $url): string
    {
        $path = (string) parse_url(trim($url), PHP_URL_PATH);
        $parts = explode('/', trim($path, '/'));

        return mb_strtolower(rawurldecode((string) end($parts)), 'UTF-8');
    }

    /**
     * Virgülle ayrılmış pozitif tam sayı listesi (SQL'e doğrudan yazılabilir).
     *
     * @return int[]
     */
    private function idList(string $value): array
    {
        $ids = array_filter(array_map('intval', explode(',', $value)), function (int $id): bool {
            return $id > 0;
        });

        return array_values(array_unique($ids));
    }

    /**
     * Bugün onaylanan rezervasyonları listeler.
     *
     * @Get("today-completed")
     */
    public function todayCompleted(): void
    {
        $items = $this->todayReservations('d.durum = 3');
        foreach ($items as &$item) {
            $item['payment_type'] = (int) $item['odeme'] === self::PAYMENT_CREDIT_CARD ? 'credit_card' : 'transfer';
            $item['payment_label'] = (int) $item['odeme'] === self::PAYMENT_CREDIT_CARD ? 'Kredi Kartı' : 'Havale';
        }
        unset($item);

        $this->response->success(['items' => $items, 'meta' => ['count' => count($items)]]);
    }

    /**
     * Bugün iptal edilen, süresi dolan veya silinen rezervasyonları listeler.
     *
     * @Get("today-cancelled")
     */
    public function todayCancelled(): void
    {
        $items = $this->todayReservations('d.durum IN (2, 4, ' . $this->deletedStatus() . ')');
        foreach ($items as &$item) {
            $status = $this->normalizeStatus($item['durum']);
            $item['durum'] = $status;
            $item['durum_text'] = self::STATUS_LABELS[$status] ?? '';
        }
        unset($item);

        $this->response->success(['items' => $items, 'meta' => ['count' => count($items)]]);
    }

    /**
     * Şu anki durumuna bugün geçmiş rezervasyonlar (reservations_status_log'daki son kayda göre).
     *
     * @return array<int,array<string,mixed>>
     */
    private function todayReservations(string $statusWhere): array
    {
        $sql = "
SELECT
    k.adi,
    k.id,
    k.musteri,
    CONVERT(varchar(10), d.tarih, 104) AS tarih,
    CONVERT(varchar(10), d.tarih2, 104) AS tarih2,
    ISNULL(TRY_CONVERT(float, dbo.fnTemizle(k.on_odeme)), 0) AS on_odeme,
    k.odeme,
    d.durum
FROM kayitlar k
INNER JOIN dolu d ON d.kayitid = k.id
CROSS APPLY (
    SELECT TOP 1 rsl.id
      FROM reservations_status_log rsl
     WHERE rsl.current_status = d.durum
       AND rsl.kayitlarId = k.id
       AND rsl.createdOn >= CAST(GETDATE() AS date)
       AND rsl.createdOn < DATEADD(day, 1, CAST(GETDATE() AS date))
     ORDER BY rsl.id DESC
) AS rsl
WHERE {$statusWhere}
ORDER BY k.id DESC";

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'villa' => (string) $row['adi'],
                'musteri' => (string) $row['musteri'],
                'tarih' => (string) $row['tarih'],
                'tarih2' => (string) $row['tarih2'],
                'on_odeme' => $this->money($row['on_odeme']),
                'odeme' => $row['odeme'] === null ? null : (int) $row['odeme'],
                'durum' => $row['durum'] === null ? null : (int) $row['durum'],
            ];
        }

        return $items;
    }

    /**
     * Aralıkta onaylanan rezervasyonların ödeme tipine göre ön ödeme toplamı (TL).
     * Panel gibi tarih tipinden bağımsızdır: onay logu aralık içinde olanlar sayılır.
     *
     * @param array{start:string,end:string} $range rangeLiterals() çıktısı
     */
    private function paymentTotal(int $paymentType, array $range): float
    {
        $sql = "
SELECT ISNULL(SUM(k.tutar * (CASE WHEN k.doviz = 'tl' THEN 1 ELSE k.kur END)), 0) AS fiyat
FROM kayitlar k
INNER JOIN dolu d ON d.kayitid = k.id
CROSS APPLY (
    SELECT TOP 1 rsl.id
      FROM reservations_status_log rsl
     WHERE rsl.current_status = d.durum
       AND rsl.kayitlarId = k.id
       AND rsl.createdOn >= {$range['start']}
       AND rsl.createdOn < {$range['end']}
     ORDER BY rsl.id DESC
) AS rsl
WHERE k.odeme = {$paymentType}
  AND d.durum = 3";

        $row = $this->fetchOne($sql, []);

        return $this->money($row['fiyat']);
    }

    /**
     * Bitiş günü dahil olacak şekilde [başlangıç 00:00, bitiş+1 gün 00:00) aralığının SQL sabitleri.
     * Girdiler parseDate() ile doğrulanmış Y-m-d olmalı; tekrar DateTime'dan geçirilerek yazılır.
     *
     * @return array{start:string,end:string}
     */
    private function rangeLiterals(string $startDate, string $endDate): array
    {
        $start = (new DateTime($startDate))->format('Y-m-d');
        $end = (new DateTime($endDate))->modify('+1 day')->format('Y-m-d');

        return [
            'start' => "CONVERT(datetime, '{$start} 00:00:00', 120)",
            'end' => "CONVERT(datetime, '{$end} 00:00:00', 120)",
        ];
    }

    /**
     * @param array<string,string> $params
     * @return array<string,mixed>
     */
    private function fetchOne(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value);
        }
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /**
     * @param mixed $value
     */
    private function money($value): float
    {
        return round((float) $value, 2);
    }

    private function parseDate(string $value, string $default): string
    {
        $value = trim($value);
        if ($value === '') {
            return $default;
        }

        foreach (['Y-m-d', 'd.m.Y', 'd/m/Y'] as $format) {
            $date = DateTime::createFromFormat('!' . $format, $value);
            if ($date instanceof DateTime && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }

        throw new HttpException('tarih formatı geçersiz. Örnek: 2026-10-26', 'VALIDATION_ERROR', 422);
    }

    /**
     * Aylık performans raporu: kesinleşen ciro, kazanç, rezervasyon, doluluk ve grafikler.
     *
     * @Get("monthlyperformance")
     * @query site int Site kimliği (varsayılan 1)
     * @query year int Rapor yılı (varsayılan cari yıl)
     * @query months string|array Ay veya aylar listesi (1-12)
     * @query villas string|array Villa id'leri (virgülle ayrılmış veya dizi)
     * @query date_type string Tarih tipi ('islem_tarihi' | 'rez_tarihi', varsayılan 'islem_tarihi')
     * @query startDate string Özel aralık başlangıcı (YYYY-MM-DD / DD.MM.YYYY). endDate ile verilirse year/months yok sayılır
     * @query endDate string Özel aralık bitişi (dahil). Kıyas dönemi aynı aralığın bir yıl öncesi; aralık en fazla 1 yıl
     */
    public function monthlyperformance(): void
    {
        $pdo = $this->db->pdo();
        $siteId = $this->siteId();

        $year = (int) ($this->request->query('year') ?? $this->request->input('year') ?? date('Y'));
        if ($year < 2000 || $year > 2100) {
            $year = (int) date('Y');
        }

        $monthsRaw = $this->request->query('months')
            ?? $this->request->input('months')
            ?? $this->request->query('month')
            ?? $this->request->input('month')
            ?? $this->request->query('ay')
            ?? $this->request->input('ay');
        $months = $this->parseIntList($monthsRaw);

        // Özel tarih aralığı verildiyse yıl/ay filtresinin yerine geçer.
        $customRange = $this->customReportRange();
        if ($customRange !== null) {
            $year = (int) substr($customRange['start'], 0, 4);
            $months = [];
        }

        $villasRaw = $this->request->query('villas')
            ?? $this->request->input('villas')
            ?? $this->request->query('villa_ids')
            ?? $this->request->input('villa_ids')
            ?? $this->request->query('villa')
            ?? $this->request->input('villa');
        $villaIds = $this->parseIntList($villasRaw);

        $dateTypeRaw = $this->request->query('date_type')
            ?? $this->request->input('date_type')
            ?? $this->request->query('dateType')
            ?? $this->request->input('dateType')
            ?? $this->request->query('date_field')
            ?? $this->request->input('date_field')
            ?? $this->request->query('tarih_tipi')
            ?? $this->request->input('tarih_tipi');
        $isRezTarihi = $this->isRezTarihi($dateTypeRaw);
        $dateTypeStr = $isRezTarihi ? 'rez_tarihi' : 'islem_tarihi';

        $durumSql = $this->normalizedStatusSql('d.[Durum]');

        $cleanTutarSql = $this->hasFnTemizle($pdo)
            ? 'dbo.fnTemizle(k.toplam_tutar)'
            : "REPLACE(REPLACE(ISNULL(k.toplam_tutar, '0'), '.', ''), ',', '.')";
        $cleanOnOdemeSql = $this->hasFnTemizle($pdo)
            ? 'dbo.fnTemizle(k.on_odeme)'
            : "REPLACE(REPLACE(ISNULL(k.on_odeme, '0'), '.', ''), ',', '.')";
        $cleanKarSql = $this->hasFnTemizle($pdo)
            ? 'dbo.fnTemizle(k.kar)'
            : "REPLACE(REPLACE(ISNULL(k.kar, '0'), '.', ''), ',', '.')";

        $kisiJoinSql = $this->hasKisiBilgileriTable($pdo)
            ? "OUTER APPLY (
                SELECT CASE WHEN COUNT(kb.id) > 0 THEN COUNT(kb.id) ELSE 1 END AS total
                FROM dbo.kisi_bilgileri kb
                WHERE kb.siparis_kodu = k.id
            ) AS kisi"
            : "CROSS APPLY (SELECT 1 AS total) AS kisi";

        $islemDateExpr = $isRezTarihi
            ? "COALESCE(
                TRY_CONVERT(date, k.rez_tarihi, 104),
                TRY_CONVERT(date, k.rez_tarihi, 103),
                TRY_CONVERT(date, k.rez_tarihi, 120),
                TRY_CONVERT(date, k.rez_tarihi),
                TRY_CONVERT(date, d.tarih, 104),
                TRY_CONVERT(date, d.tarih, 103),
                TRY_CONVERT(date, d.tarih, 120),
                TRY_CONVERT(date, d.tarih)
            )"
            : "COALESCE(
                TRY_CONVERT(date, k.islem_tarihi, 104),
                TRY_CONVERT(date, k.islem_tarihi, 103),
                TRY_CONVERT(date, k.islem_tarihi, 120),
                TRY_CONVERT(date, k.islem_tarihi)
            )";

        $dateExpr = "COALESCE(
            TRY_CONVERT(date, d.tarih, 104),
            TRY_CONVERT(date, d.tarih, 103),
            TRY_CONVERT(date, k.rez_tarihi, 104),
            TRY_CONVERT(date, k.rez_tarihi, 103),
            {$islemDateExpr}
        )";
        $date2Expr = "COALESCE(
            TRY_CONVERT(date, d.tarih2, 104),
            TRY_CONVERT(date, d.tarih2, 103),
            TRY_CONVERT(date, k.gelecek_tarih, 104),
            TRY_CONVERT(date, k.gelecek_tarih, 103),
            DATEADD(day, 7, {$dateExpr})
        )";

        $where = [];
        $params = [];

        // Silinmişler hariç (durum 5)
        $deletedStatus = $this->deletedStatus();
        $where[] = "(ISNULL({$durumSql}, 0) <> 5)";
        if ($deletedStatus !== 5) {
            $where[] = "(ISNULL({$durumSql}, 0) <> {$deletedStatus})";
        }

        // Site filtresi
        if ($siteId > 0) {
            $where[] = '(k.site = :site OR k.site IS NULL)';
            $params[':site'] = $siteId;
        }

        // Villa filtresi: boş ise TÜM villaları getir
        if ($villaIds !== []) {
            $vPhs = [];
            foreach ($villaIds as $idx => $vid) {
                $ph = ':villa_' . $idx;
                $vPhs[] = $ph;
                $params[$ph] = $vid;
            }
            $where[] = 'k.evid IN (' . implode(',', $vPhs) . ')';
        }

        $prevYear = $year - 1;

        if ($customRange !== null) {
            // Özel aralık: seçilen aralık ve bir yıl öncesi (karşılaştırma için)
            $where[] = "(({$islemDateExpr} BETWEEN :range_start AND :range_end) OR ({$islemDateExpr} BETWEEN :prev_range_start AND :prev_range_end))";
            $params[':range_start'] = $customRange['start'];
            $params[':range_end'] = $customRange['end'];
            $params[':prev_range_start'] = $customRange['prevStart'];
            $params[':prev_range_end'] = $customRange['prevEnd'];
        } else {
            // Yıl filtresi: islem_tarihi üzerinden cari yıl ve önceki yıl (karşılaştırma için)
            $where[] = "YEAR({$islemDateExpr}) IN (:year, :prev_year)";
            $params[':year'] = $year;
            $params[':prev_year'] = $prevYear;

            // Ay filtresi: islem_tarihi üzerinden (boş ise TÜM aylar)
            if ($months !== []) {
                $mPhs = [];
                foreach ($months as $idx => $m) {
                    $ph = ':month_' . $idx;
                    $mPhs[] = $ph;
                    $params[$ph] = $m;
                }
                $where[] = "MONTH({$islemDateExpr}) IN (" . implode(',', $mPhs) . ')';
            }
        }

        $whereSql = implode(' AND ', $where);

        $sql = "
            SELECT
                k.id,
                k.site,
                k.evid,
                ISNULL(" . $this->homeTitleSql('h', 'h.baslik') . ", k.adi) AS villa_adi,
                CONVERT(varchar(10), {$dateExpr}, 23) AS giris_tarihi,
                CONVERT(varchar(10), {$date2Expr}, 23) AS cikis_tarihi,
                CONVERT(varchar(10), {$islemDateExpr}, 23) AS islem_tarihi,
                YEAR({$islemDateExpr}) AS rez_yil,
                ISNULL({$durumSql}, 0) AS durum,
                ISNULL({$durumSql}, 0) AS [Durum],
                ISNULL(TRY_CONVERT(int, k.odeme), 0) AS odeme_sekli,
                ISNULL(kisi.total, 1) AS kisi,
                tutar.toplam_tutar * tutar.kur_carpan AS toplam_tutar_tl,
                tutar.on_odeme * tutar.kur_carpan AS on_odeme_tl,
                tutar.kar * tutar.kur_carpan AS kar_tl,
                -- Başka firmanın satışında kazancımız yok: villanın oranına düşülmez
                COALESCE(NULLIF(TRY_CONVERT(float, k.kazancorani), 0), NULLIF(TRY_CONVERT(float, h.kazancorani), 0), 0) AS kazancorani
            FROM dbo.kayitlar k
            LEFT JOIN dbo.dolu d ON d.kayitid = k.id
            LEFT JOIN dbo.homes h ON h.id = k.evid
            {$kisiJoinSql}
            CROSS APPLY (
                SELECT
                    ISNULL(TRY_CONVERT(float, {$cleanTutarSql}), 0) AS toplam_tutar,
                    ISNULL(TRY_CONVERT(float, {$cleanOnOdemeSql}), 0) AS on_odeme,
                    ISNULL(TRY_CONVERT(float, {$cleanKarSql}), 0) AS kar,
                    CASE
                        WHEN k.doviz = 'tl' OR k.doviz IS NULL OR k.doviz = '' THEN 1
                        ELSE ISNULL(TRY_CONVERT(float, k.kur), 1)
                    END AS kur_carpan
            ) AS tutar
            WHERE {$whereSql}
            ORDER BY {$islemDateExpr} ASC
            ";

        // sqlx parametresi gönderildiyse ham SQL metnini dön
        if ($this->request->query('sqlx') !== null || isset($_GET['sqlx'])) {
            $executableSql = $sql;
            foreach ($params as $pKey => $pVal) {
                $valStr = is_int($pVal) || is_float($pVal) ? (string) $pVal : "'" . str_replace("'", "''", (string) $pVal) . "'";
                $executableSql = preg_replace('/' . preg_quote($pKey, '/') . '\b/', $valStr, $executableSql);
            }

            $mode = (string) ($this->request->query('sqlx') ?? $_GET['sqlx'] ?? '');
            if ($mode === 'json') {
                $this->response->success([
                    'sql' => trim($sql),
                    'executableSql' => trim($executableSql),
                    'params' => $params,
                ]);
                return;
            }

            header('Content-Type: text/plain; charset=utf-8');
            if ($mode === 'raw' || $mode === 'template') {
                echo trim($sql);
            } else {
                echo trim($executableSql);
            }
            exit;
        }

        $stmt = $pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rowsCurrent = [];
        $rowsPrevious = [];
        foreach ($rows as $r) {
            if ($customRange !== null) {
                $isPrevious = (string) ($r['islem_tarihi'] ?? '') < $customRange['start'];
            } else {
                $isPrevious = (isset($r['rez_yil']) ? (int) $r['rez_yil'] : $year) === $prevYear;
            }
            if ($isPrevious) {
                $rowsPrevious[] = $r;
            } else {
                $rowsCurrent[] = $r;
            }
        }

        // ── 9 Kart Hesabı ──────────────────────────────────────────
        $kesinlesenCiro = 0.0;
        $kesinlesenKazanc = 0.0;
        $kesinlesenRez = 0;
        $kesinlesmeyenRez = 0;
        $toplamPax = 0;
        $kkTahsilat = 0.0;
        $bankaTahsilat = 0.0;

        foreach ($rowsCurrent as $row) {
            $durum = (int) ($row['durum'] ?? $row['Durum'] ?? 0);
            $ciro = (float) $row['toplam_tutar_tl'];
            $pax = max(1, (int) $row['kisi']);
            $odeme = (int) $row['odeme_sekli'];

            $kar = (float) $row['kar_tl'];
            if ($kar <= 0 && $ciro > 0) {
                $oran = (float) $row['kazancorani'];
                $kar = ($ciro * $oran) / 100.0;
            }

            if ($durum === 3) {
                // Onaylanmış
                $kesinlesenRez++;
                $kesinlesenCiro += $ciro;
                $kesinlesenKazanc += $kar;
                $toplamPax += $pax;

                // Odeme kanalı (1: Sanal POS / Kredi Kartı, 2: Havale / EFT)
                if ($odeme === 1 || $odeme === 4) {
                    $kkTahsilat += $ciro;
                } elseif ($odeme === 2 || $odeme === 5) {
                    $bankaTahsilat += $ciro;
                }
            } else {
                // İptal / Onaylanmayan
                $kesinlesmeyenRez++;
            }
        }

        $toplamTalep = $kesinlesenRez + $kesinlesmeyenRez;
        $donusumOrani = $toplamTalep > 0 ? round(($kesinlesenRez / $toplamTalep) * 100, 1) : 0.0;
        $kacanOran = $toplamTalep > 0 ? round(($kesinlesmeyenRez / $toplamTalep) * 100, 1) : 0.0;

        // Ort. Kazanç Oranı = Kazanç ÷ Ciro * 100
        $ortKazancOrani = $kesinlesenCiro > 0 ? round(($kesinlesenKazanc / $kesinlesenCiro) * 100, 2) : 0.0;

        // Ort. Kazanç Tutarı = Kazanç ÷ Rezervasyon Sayısı
        $ortKazancTutari = $kesinlesenRez > 0 ? round($kesinlesenKazanc / $kesinlesenRez, 2) : 0.0;
        $ortSatisTutari = $kesinlesenRez > 0 ? round($kesinlesenCiro / $kesinlesenRez, 2) : 0.0;

        // Toplam Pax Ortalama
        $ortPax = $kesinlesenRez > 0 ? round($toplamPax / $kesinlesenRez, 1) : 0.0;

        // Toplam Tahsilat: Ciro - Kazanç (kullanıcı tanımı)
        $toplamTahsilat = round($kesinlesenCiro - $kesinlesenKazanc, 2);
        $toplamKanal = $kkTahsilat + $bankaTahsilat;
        $kkOran = $toplamKanal > 0 ? (int) round(($kkTahsilat / $toplamKanal) * 100) : 0;
        $bankaOran = $toplamKanal > 0 ? (int) round(($bankaTahsilat / $toplamKanal) * 100) : 0;

        // ── Günlük Grafik ve Konaklayan Verileri ────────────────────
        $isSingleMonth = count($months) === 1;
        $targetMonth = $isSingleMonth ? $months[0] : (int) date('n');
        if ($targetMonth < 1 || $targetMonth > 12) {
            $targetMonth = (int) date('n');
        }

        // Tek ay seçildiyse o ayın gün sayısı; tüm aylar (veya çoklu) seçildiyse 31 gün
        $numDays = $isSingleMonth
            ? (int) date('t', strtotime(sprintf('%04d-%02d-01', $year, $targetMonth)))
            : 31;

        // Dönemdeki toplam gün sayısı (ortalama günlük konaklayan hesabı için)
        if ($isSingleMonth) {
            $totalDaysInPeriod = $numDays;
        } elseif ($months !== []) {
            $totalDaysInPeriod = 0;
            foreach ($months as $m) {
                $totalDaysInPeriod += (int) date('t', strtotime(sprintf('%04d-%02d-01', $year, $m)));
            }
        } else {
            $totalDaysInPeriod = (int) date('z', strtotime(sprintf('%04d-12-31', $year))) + 1;
        }

        // Özel aralık: grafik aralığın her günü için (1..gün sayısı), kıyas aynı aralığın bir yıl öncesi.
        if ($customRange !== null) {
            $targetMonth = (int) substr($customRange['start'], 5, 2);
            $numDays = $customRange['days'];
            $totalDaysInPeriod = $customRange['days'];
        }
        $totalDaysInPeriod = max(1, $totalDaysInPeriod);

        $periodDays = $this->reportPeriodDays($numDays, $customRange, $year, $targetMonth);
        $periodDayTs = array_map('strtotime', $periodDays);
        $dayMapCurrent = $customRange !== null ? array_flip($periodDays) : null;
        $dayMapPrevious = $customRange !== null
            ? array_flip($this->reportPeriodDays($numDays, $customRange, $prevYear, $targetMonth, true))
            : null;

        $daily = [];
        for ($d = 1; $d <= $numDays; $d++) {
            $daily[$d] = [
                'gun' => $d,
                'day' => $d,
                'date' => $customRange !== null ? $periodDays[$d] : sprintf('%04d-%02d-%02d', $year, $targetMonth, min($d, 28)),
                'girisKisi' => 0,
                'cikisKisi' => 0,
                'konaklayanKisi' => 0,
                'konaklayanRez' => 0,
                'kesinlesen' => 0,
                'kacanTalep' => 0,
                'donusumOrani' => 0.0,
                'brutCiro' => 0.0,
                'sirketKazanci' => 0.0,
                'sanalPos' => 0.0,
                'bankaHavalesi' => 0.0,
            ];
        }

        $totalGuestNights = 0;
        $totalRezNights = 0;

        foreach ($rowsCurrent as $row) {
            $durum = (int) ($row['durum'] ?? $row['Durum'] ?? 0);
            $ciro = (float) $row['toplam_tutar_tl'];
            $pax = max(1, (int) $row['kisi']);
            $odeme = (int) $row['odeme_sekli'];

            $kar = (float) $row['kar_tl'];
            if ($kar <= 0 && $ciro > 0) {
                $oran = (float) $row['kazancorani'];
                $kar = ($ciro * $oran) / 100.0;
            }

            $girisStr = (string) ($row['giris_tarihi'] ?? '');
            $cikisStr = (string) ($row['cikis_tarihi'] ?? '');
            if ($girisStr === '') {
                continue;
            }

            $girisTs = strtotime($girisStr);
            $cikisTs = $cikisStr !== '' ? strtotime($cikisStr) : ($girisTs + 86400 * 7);

            $girisD = (int) date('j', $girisTs);
            $cikisD = (int) date('j', $cikisTs);

            $islemStr = (string) ($row['islem_tarihi'] ?? '');
            $islemTs = $islemStr !== '' ? strtotime($islemStr) : $girisTs;

            // Grafikteki gün indeksi (grafik dışındaysa 0)
            $islemIdx = $this->reportDayIndex($islemTs, $dayMapCurrent, $isSingleMonth, $targetMonth);
            $girisIdx = $this->reportDayIndex($girisTs, $dayMapCurrent, $isSingleMonth, $targetMonth);
            $cikisIdx = $this->reportDayIndex($cikisTs, $dayMapCurrent, $isSingleMonth, $targetMonth);

            $nights = max(1, (int) round(($cikisTs - $girisTs) / 86400));

            if ($durum === 3) {
                $totalGuestNights += ($pax * $nights);
                $totalRezNights += $nights;

                // İşlem günü: ciro, kazanç, kesinleşen ve tahsilat kanalları
                if (isset($daily[$islemIdx])) {
                    $daily[$islemIdx]['kesinlesen'] += 1;
                    $daily[$islemIdx]['brutCiro'] += $ciro;
                    $daily[$islemIdx]['sirketKazanci'] += $kar;

                    if ($odeme === 1 || $odeme === 4) {
                        $daily[$islemIdx]['sanalPos'] += $ciro;
                    } elseif ($odeme === 2 || $odeme === 5) {
                        $daily[$islemIdx]['bankaHavalesi'] += $ciro;
                    }
                }

                // Giriş günü (misafir doluluk grafiği)
                if (isset($daily[$girisIdx])) {
                    $daily[$girisIdx]['girisKisi'] += $pax;
                }

                // Çıkış günü (misafir doluluk grafiği)
                if (isset($daily[$cikisIdx])) {
                    $daily[$cikisIdx]['cikisKisi'] += $pax;
                }

                // Konaklayan günler (giris <= day < cikis)
                if ($isSingleMonth || $customRange !== null) {
                    foreach ($periodDayTs as $d => $currDayTs) {
                        if ($currDayTs >= $girisTs && $currDayTs < $cikisTs) {
                            $daily[$d]['konaklayanKisi'] += $pax;
                            $daily[$d]['konaklayanRez'] += 1;
                        }
                    }
                } else {
                    for ($d = 1; $d <= $numDays; $d++) {
                        if ($girisD <= $cikisD) {
                            if ($d >= $girisD && $d < $cikisD) {
                                $daily[$d]['konaklayanKisi'] += $pax;
                                $daily[$d]['konaklayanRez'] += 1;
                            }
                        } else {
                            if ($d >= $girisD || $d < $cikisD) {
                                $daily[$d]['konaklayanKisi'] += $pax;
                                $daily[$d]['konaklayanRez'] += 1;
                            }
                        }
                    }
                }
            } else {
                // Kesinleşmeyen talep (işlem günü)
                if (isset($daily[$islemIdx])) {
                    $daily[$islemIdx]['kacanTalep'] += 1;
                }
            }
        }

        $toplamKonaklayanKisi = 0;
        $toplamKonaklayanRez = 0;
        $enYuksekKisi = 0;

        foreach ($daily as &$dData) {
            $totalDailyTalep = $dData['kesinlesen'] + $dData['kacanTalep'];
            $dData['donusumOrani'] = $totalDailyTalep > 0
                ? round(($dData['kesinlesen'] / $totalDailyTalep) * 100, 1)
                : 0.0;

            $toplamKonaklayanKisi += $dData['konaklayanKisi'];
            $toplamKonaklayanRez += $dData['konaklayanRez'];
            if ($dData['konaklayanKisi'] > $enYuksekKisi) {
                $enYuksekKisi = $dData['konaklayanKisi'];
            }
        }
        unset($dData);

        // Günlük Konaklayan metrikleri (dönem geneli)
        $gunlukKonaklayan = (int) round($totalGuestNights / $totalDaysInPeriod);
        $ortRezGun = round($totalRezNights / $totalDaysInPeriod, 1);

        // ── Geçmiş Yıl Kıyaslaması ve Kümülatif Büyüme (Prev vs Curr) ──
        $prevCiro = 0.0;
        $prevKazanc = 0.0;
        $prevRez = 0;
        $prevPax = 0;
        $dailyCiroPrevious = array_fill(1, $numDays, 0.0);

        foreach ($rowsPrevious as $row) {
            $durum = (int) ($row['durum'] ?? $row['Durum'] ?? 0);
            $ciro = (float) $row['toplam_tutar_tl'];
            $pax = max(1, (int) $row['kisi']);
            $kar = (float) $row['kar_tl'];
            if ($kar <= 0 && $ciro > 0) {
                $oran = (float) $row['kazancorani'];
                $kar = ($ciro * $oran) / 100.0;
            }

            if ($durum === 3) {
                $prevRez++;
                $prevCiro += $ciro;
                $prevKazanc += $kar;
                $prevPax += $pax;

                $girisStr = (string) ($row['giris_tarihi'] ?? '');
                $girisTs = $girisStr !== '' ? strtotime($girisStr) : 0;

                $islemStr = (string) ($row['islem_tarihi'] ?? '');
                $islemTs = $islemStr !== '' ? strtotime($islemStr) : $girisTs;

                $islemIdx = $this->reportDayIndex($islemTs, $dayMapPrevious, $isSingleMonth, $targetMonth);
                if (isset($dailyCiroPrevious[$islemIdx])) {
                    $dailyCiroPrevious[$islemIdx] += $ciro;
                }
            }
        }

        // Kümülatif Ciro Eğrisi (1..numDays)
        $cumCurrent = 0.0;
        $cumPrevious = 0.0;
        $cumulativeGrowth = [];
        for ($d = 1; $d <= $numDays; $d++) {
            $cumCurrent += (float) ($daily[$d]['brutCiro'] ?? 0.0);
            $cumPrevious += (float) ($dailyCiroPrevious[$d] ?? 0.0);
            $cumulativeGrowth[] = ($customRange !== null ? ['date' => $periodDays[$d]] : []) + [
                'gun' => $d,
                'day' => $d,
                'current' => round($cumCurrent, 2),
                'previous' => round($cumPrevious, 2),
                'currentYear' => $year,
                'previousYear' => $prevYear,
                'currentYearCiro' => round($cumCurrent, 2),
                'previousYearCiro' => round($cumPrevious, 2),
                "ciro_{$year}" => round($cumCurrent, 2),
                "ciro_{$prevYear}" => round($cumPrevious, 2),
            ];
        }

        $calcDiff = function (float $curr, float $prev): array {
            if ($prev > 0) {
                $rate = round((($curr - $prev) / $prev) * 100, 1);
                $intRate = (int) round($rate);
                $sign = $rate >= 0 ? '+' : '';
                $formatted = $sign . $intRate . '%';
                $badgeFormatted = $sign . number_format($rate, 1, '.', '') . '% Geçen Yıla Göre Büyüme';
            } elseif ($curr > 0) {
                $rate = 100.0;
                $formatted = '+100%';
                $badgeFormatted = '+100% Geçen Yıla Göre Büyüme';
            } else {
                $rate = 0.0;
                $formatted = '0%';
                $badgeFormatted = '0% Geçen Yıla Göre Büyüme';
            }

            return [
                'rate' => $rate,
                'formatted' => $formatted,
                'badgeFormatted' => $badgeFormatted,
                'isPositive' => $rate >= 0,
            ];
        };

        $ciroDiff = $calcDiff($kesinlesenCiro, $prevCiro);
        $kazancDiff = $calcDiff($kesinlesenKazanc, $prevKazanc);
        $rezDiff = $calcDiff((float) $kesinlesenRez, (float) $prevRez);
        $paxDiff = $calcDiff((float) $toplamPax, (float) $prevPax);

        $monthNamesUpper = [
            1 => 'OCAK', 2 => 'ŞUBAT', 3 => 'MART', 4 => 'NİSAN', 5 => 'MAYIS', 6 => 'HAZİRAN',
            7 => 'TEMMUZ', 8 => 'AĞUSTOS', 9 => 'EYLÜL', 10 => 'EKİM', 11 => 'KASIM', 12 => 'ARALIK',
        ];
        $monthNamesTitle = [
            1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran',
            7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık',
        ];

        $periodTitle = $isSingleMonth ? ($monthNamesTitle[$targetMonth] ?? '') : 'Tüm Dönem';
        $periodUpper = $isSingleMonth ? ($monthNamesUpper[$targetMonth] ?? '') : '';
        $prevColHeader = $periodUpper !== '' ? "{$periodUpper} {$prevYear}" : (string) $prevYear;
        $currColHeader = $periodUpper !== '' ? "{$periodUpper} {$year}" : (string) $year;
        $subTitleText = $isSingleMonth
            ? "{$periodTitle} {$prevYear} ve {$periodTitle} {$year} kümülatif ciro artış eğrisi"
            : "{$prevYear} ve {$year} kümülatif ciro artış eğrisi";
        $comparisonTitle = "Geçmiş Yıl Kıyaslaması ve Kümülatif Büyüme ({$prevYear} vs {$year})";

        // Özel aralık: başlıklar tarih aralığı ile
        if ($customRange !== null) {
            $currRangeLabel = $this->formatDateRangeLabel($customRange['start'], $customRange['end']);
            $prevRangeLabel = $this->formatDateRangeLabel($customRange['prevStart'], $customRange['prevEnd']);
            $periodTitle = $currRangeLabel;
            $prevColHeader = $prevRangeLabel;
            $currColHeader = $currRangeLabel;
            $subTitleText = "{$prevRangeLabel} ve {$currRangeLabel} kümülatif ciro artış eğrisi";
            $comparisonTitle = "Geçmiş Yıl Kıyaslaması ve Kümülatif Büyüme ({$prevRangeLabel} vs {$currRangeLabel})";
        }

        $comparison = [
            'title' => $comparisonTitle,
            'subTitle' => $subTitleText,
            'growthBadge' => [
                'rate' => $ciroDiff['rate'],
                'formatted' => $ciroDiff['badgeFormatted'],
                'isPositive' => $ciroDiff['isPositive'],
            ],
            'years' => [
                'current' => $year,
                'previous' => $prevYear,
            ],
            'headers' => [
                'metric' => 'METRİK',
                'previous' => $prevColHeader,
                'current' => $currColHeader,
                'diff' => 'FARK',
            ],
            'metrics' => [
                'toplamCiro' => [
                    'key' => 'toplamCiro',
                    'label' => 'Toplam Ciro',
                    'previous' => $prevCiro,
                    'previousFormatted' => $this->formatShortNumber($prevCiro),
                    'current' => $kesinlesenCiro,
                    'currentFormatted' => $this->formatShortNumber($kesinlesenCiro),
                    'fark' => $ciroDiff['formatted'],
                    'farkRate' => $ciroDiff['rate'],
                    'isPositive' => $ciroDiff['isPositive'],
                ],
                'sirketKazanci' => [
                    'key' => 'sirketKazanci',
                    'label' => 'Şirket Kazancı',
                    'previous' => $prevKazanc,
                    'previousFormatted' => $this->formatShortNumber($prevKazanc),
                    'current' => $kesinlesenKazanc,
                    'currentFormatted' => $this->formatShortNumber($kesinlesenKazanc),
                    'fark' => $kazancDiff['formatted'],
                    'farkRate' => $kazancDiff['rate'],
                    'isPositive' => $kazancDiff['isPositive'],
                ],
                'rezervasyon' => [
                    'key' => 'rezervasyon',
                    'label' => 'Rezervasyon',
                    'previous' => $prevRez,
                    'previousFormatted' => (string) $prevRez,
                    'current' => $kesinlesenRez,
                    'currentFormatted' => (string) $kesinlesenRez,
                    'fark' => $rezDiff['formatted'],
                    'farkRate' => $rezDiff['rate'],
                    'isPositive' => $rezDiff['isPositive'],
                ],
                'konaklayanPax' => [
                    'key' => 'konaklayanPax',
                    'label' => 'Konaklayan Pax',
                    'previous' => $prevPax,
                    'previousFormatted' => (string) $prevPax,
                    'current' => $toplamPax,
                    'currentFormatted' => (string) $toplamPax,
                    'fark' => $paxDiff['formatted'],
                    'farkRate' => $paxDiff['rate'],
                    'isPositive' => $paxDiff['isPositive'],
                ],
            ],
            'table' => [
                [
                    'metric' => 'Toplam Ciro',
                    'previous' => $this->formatShortNumber($prevCiro),
                    'current' => $this->formatShortNumber($kesinlesenCiro),
                    'fark' => $ciroDiff['formatted'],
                    'isPositive' => $ciroDiff['isPositive'],
                    'previousValue' => $prevCiro,
                    'currentValue' => $kesinlesenCiro,
                ],
                [
                    'metric' => 'Şirket Kazancı',
                    'previous' => $this->formatShortNumber($prevKazanc),
                    'current' => $this->formatShortNumber($kesinlesenKazanc),
                    'fark' => $kazancDiff['formatted'],
                    'isPositive' => $kazancDiff['isPositive'],
                    'previousValue' => $prevKazanc,
                    'currentValue' => $kesinlesenKazanc,
                ],
                [
                    'metric' => 'Rezervasyon',
                    'previous' => (string) $prevRez,
                    'current' => (string) $kesinlesenRez,
                    'fark' => $rezDiff['formatted'],
                    'isPositive' => $rezDiff['isPositive'],
                    'previousValue' => $prevRez,
                    'currentValue' => $kesinlesenRez,
                ],
                [
                    'metric' => 'Konaklayan Pax',
                    'previous' => (string) $prevPax,
                    'current' => (string) $toplamPax,
                    'fark' => $paxDiff['formatted'],
                    'isPositive' => $paxDiff['isPositive'],
                    'previousValue' => $prevPax,
                    'currentValue' => $toplamPax,
                ],
            ],
            'chart' => $cumulativeGrowth,
        ];

        // Özel aralıkta grafik noktalarına gerçek tarih eklenir (x ekseni için).
        $withDate = function (array $d, array $point) use ($customRange): array {
            return $customRange !== null ? ['date' => $d['date']] + $point : $point;
        };

        // Yanıt zarfı
        $this->response->success([
            'cards' => [
                'kesinlesenCiro' => [
                    'value' => $kesinlesenCiro,
                    'formatted' => $this->formatShortNumber($kesinlesenCiro),
                    'rawFormatted' => $this->formatCurrency($kesinlesenCiro),
                    'title' => 'KESİNLEŞEN CİRO',
                ],
                'kesinlesenKazanc' => [
                    'value' => $kesinlesenKazanc,
                    'formatted' => $this->formatShortNumber($kesinlesenKazanc),
                    'rawFormatted' => $this->formatCurrency($kesinlesenKazanc),
                    'title' => 'KESİNLEŞEN KAZANÇ',
                ],
                'ortKazancOrani' => [
                    'value' => $ortKazancOrani,
                    'formatted' => '%' . number_format($ortKazancOrani, 2, '.', ''),
                    'subText' => 'Kazanç ÷ Ciro (Aylık)',
                    'title' => 'ORT. KAZANÇ ORANI',
                ],
                'ortKazancTutari' => [
                    'value' => $ortKazancTutari,
                    'formatted' => $this->formatCurrency($ortKazancTutari),
                    'ortSatis' => $ortSatisTutari,
                    'ortSatisFormatted' => $this->formatCurrency($ortSatisTutari),
                    'subText' => 'Ort. satış ' . $this->formatCurrency($ortSatisTutari),
                    'title' => 'ORT. KAZANÇ TUTARI',
                ],
                'kesinlesenRez' => [
                    'count' => $kesinlesenRez,
                    'toplamTalep' => $toplamTalep,
                    'donusumOrani' => $donusumOrani,
                    'formatted' => $kesinlesenRez . ' Rez',
                    'subText' => $toplamTalep . ' talep • Dönüşüm %' . number_format($donusumOrani, 1, '.', ''),
                    'title' => 'KESİNLEŞEN REZ.',
                ],
                'kesinlesmeyenRez' => [
                    'count' => $kesinlesmeyenRez,
                    'kacanOran' => $kacanOran,
                    'formatted' => (string) $kesinlesmeyenRez,
                    'subText' => "Talebin %" . number_format($kacanOran, 1, '.', '') . "'i kaçtı",
                    'title' => 'KESİNLEŞMEYEN REZ.',
                ],
                'toplamPax' => [
                    'count' => $toplamPax,
                    'ortPax' => $ortPax,
                    'formatted' => $toplamPax . ' Kişi',
                    'subText' => 'Ort. ' . number_format($ortPax, 1, '.', '') . ' kişi / rez',
                    'title' => 'TOPLAM PAX (KİŞİ)',
                ],
                'toplamTahsilat' => [
                    'value' => $toplamTahsilat,
                    'formatted' => $this->formatShortNumber($toplamTahsilat),
                    'rawFormatted' => $this->formatCurrency($toplamTahsilat),
                    'kkOran' => $kkOran,
                    'bankaOran' => $bankaOran,
                    'subText' => 'KK %' . $kkOran . ' • Banka %' . $bankaOran,
                    'title' => 'TOPLAM TAHSİLAT',
                ],
                'gunlukKonaklayan' => [
                    'ortKisiGun' => $gunlukKonaklayan,
                    'ortRezGun' => $ortRezGun,
                    'enYuksekKisi' => $enYuksekKisi,
                    'formatted' => $gunlukKonaklayan . ' Kişi / Gün',
                    'subText' => 'Ort. ' . number_format($ortRezGun, 1, '.', '') . ' rez/gün • En yüksek: ' . $enYuksekKisi . ' kişi',
                    'title' => 'GÜNLÜK KONAKLAYAN',
                ],
            ],

            // Kısayol alanları
            'kesinlesenCiro' => $kesinlesenCiro,
            'kesinlesenKazanc' => $kesinlesenKazanc,
            'ortKazancOrani' => $ortKazancOrani,
            'ortKazancTutari' => $ortKazancTutari,
            'ortSatisTutari' => $ortSatisTutari,
            'kesinlesenRez' => $kesinlesenRez,
            'kesinlesmeyenRez' => $kesinlesmeyenRez,
            'toplamTalep' => $toplamTalep,
            'donusumOrani' => $donusumOrani,
            'toplamPax' => $toplamPax,
            'ortPax' => $ortPax,
            'toplamTahsilat' => $toplamTahsilat,
            'gunlukKonaklayan' => $gunlukKonaklayan,
            'ortRezGun' => $ortRezGun,
            'enYuksekKisi' => $enYuksekKisi,

            // Grafikler (Image 5'teki 4 grafik)
            'charts' => [
                'doluluk' => array_map(function ($d) use ($withDate) {
                    return $withDate($d, [
                        'gun' => $d['gun'],
                        'day' => $d['day'],
                        'girisKisi' => $d['girisKisi'],
                        'cikisKisi' => $d['cikisKisi'],
                        'konaklayanKisi' => $d['konaklayanKisi'],
                        'konaklayanRez' => $d['konaklayanRez'],
                    ]);
                }, array_values($daily)),

                'donusum' => array_map(function ($d) use ($withDate) {
                    return $withDate($d, [
                        'gun' => $d['gun'],
                        'day' => $d['day'],
                        'kesinlesen' => $d['kesinlesen'],
                        'kacanTalep' => $d['kacanTalep'],
                        'donusumOrani' => $d['donusumOrani'],
                    ]);
                }, array_values($daily)),

                'ciroKazanc' => array_map(function ($d) use ($withDate) {
                    return $withDate($d, [
                        'gun' => $d['gun'],
                        'day' => $d['day'],
                        'brutCiro' => $d['brutCiro'],
                        'sirketKazanci' => $d['sirketKazanci'],
                    ]);
                }, array_values($daily)),

                'tahsilatKanallari' => array_map(function ($d) use ($withDate) {
                    return $withDate($d, [
                        'gun' => $d['gun'],
                        'day' => $d['day'],
                        'sanalPos' => $d['sanalPos'],
                        'bankaHavalesi' => $d['bankaHavalesi'],
                    ]);
                }, array_values($daily)),

                'kumulatifBuyume' => $cumulativeGrowth,
                'cumulativeGrowth' => $cumulativeGrowth,
            ],

            // Geçmiş Yıl Kıyaslaması ve Kümülatif Büyüme (Prev vs Curr)
            'comparison' => $comparison,

            // Aktif Filtre Bilgisi
            'activeFilters' => [
                'year' => $year,
                'previousYear' => $prevYear,
                'months' => $months,
                'villas' => $villaIds,
                'site' => $siteId,
                'chartMonth' => $targetMonth,
                'chartDays' => $numDays,
                'dateType' => $dateTypeStr,
                'dateField' => $dateTypeStr,
                'periodType' => $customRange !== null ? 'custom' : 'month',
                'startDate' => $customRange['start'] ?? null,
                'endDate' => $customRange['end'] ?? null,
                'previousStartDate' => $customRange['prevStart'] ?? null,
                'previousEndDate' => $customRange['prevEnd'] ?? null,
            ],
        ]);
    }

    /**
     * Misafir ve Pax Performans Raporu.
     *
     * 9 özet kart, 4 operasyonel grafik (Konaklayan Misafir, Kesinleşen Pax & Grup Büyüklüğü, Kişi Başı Ciro & Kazanç Dağılımı, Haftalık Misafir Yoğunluğu)
     * ve Geçmiş Yıl Kıyaslaması & Ay Sonu Pax Potansiyeli tablosu ile Kümülatif Pax Büyümesi eğrisini döner.
     *
     * @Get("paxperformance")
     * @query year int Raporlama yılı (varsayılan cari yıl)
     * @query months string|int Seçili ay veya aylar (1-12, 'all' veya virgülle ayrılmış)
     * @query villas string|int Seçili villa ID'leri (virgülle ayrılmış veya 'all')
     * @query site int Site kimliği (varsayılan 1)
     * @query cutoff int Projeksiyon kesme günü (varsayılan 29 veya ayın son günü)
     * @query date_type string Tarih tipi ('islem_tarihi' | 'rez_tarihi', varsayılan 'islem_tarihi')
     * @query sqlx string Ham SQL çıktısı modu ('json', 'raw', 'template')
     * @query startDate string Özel aralık başlangıcı (YYYY-MM-DD / DD.MM.YYYY). endDate ile verilirse year/months yok sayılır
     * @query endDate string Özel aralık bitişi (dahil). Kıyas dönemi aynı aralığın bir yıl öncesi; aralık en fazla 1 yıl.
     *                       cutoff bu durumda aralığın kaçıncı günü olduğunu belirtir (1..gün sayısı)
     */
    public function paxperformance(): void
    {
        $pdo = $this->db->pdo();
        $siteId = $this->siteId();

        $year = (int) ($this->request->query('year') ?? $this->request->input('year') ?? date('Y'));
        if ($year < 2000 || $year > 2100) {
            $year = (int) date('Y');
        }

        $monthsRaw = $this->request->query('months')
            ?? $this->request->input('months')
            ?? $this->request->query('month')
            ?? $this->request->input('month')
            ?? $this->request->query('ay')
            ?? $this->request->input('ay');
        $months = $this->parseIntList($monthsRaw);

        $villasRaw = $this->request->query('villas')
            ?? $this->request->input('villas')
            ?? $this->request->query('villa_ids')
            ?? $this->request->input('villa_ids')
            ?? $this->request->query('villa')
            ?? $this->request->input('villa');
        $villaIds = $this->parseIntList($villasRaw);

        $dateTypeRaw = $this->request->query('date_type')
            ?? $this->request->input('date_type')
            ?? $this->request->query('dateType')
            ?? $this->request->input('dateType')
            ?? $this->request->query('date_field')
            ?? $this->request->input('date_field')
            ?? $this->request->query('tarih_tipi')
            ?? $this->request->input('tarih_tipi');
        $isRezTarihi = $this->isRezTarihi($dateTypeRaw);
        $dateTypeStr = $isRezTarihi ? 'rez_tarihi' : 'islem_tarihi';

        $durumSql = $this->normalizedStatusSql('d.[Durum]');

        $cleanTutarSql = $this->hasFnTemizle($pdo)
            ? 'dbo.fnTemizle(k.toplam_tutar)'
            : "REPLACE(REPLACE(ISNULL(k.toplam_tutar, '0'), '.', ''), ',', '.')";
        $cleanOnOdemeSql = $this->hasFnTemizle($pdo)
            ? 'dbo.fnTemizle(k.on_odeme)'
            : "REPLACE(REPLACE(ISNULL(k.on_odeme, '0'), '.', ''), ',', '.')";
        $cleanKarSql = $this->hasFnTemizle($pdo)
            ? 'dbo.fnTemizle(k.kar)'
            : "REPLACE(REPLACE(ISNULL(k.kar, '0'), '.', ''), ',', '.')";

        $kisiJoinSql = $this->hasKisiBilgileriTable($pdo)
            ? "OUTER APPLY (
                SELECT CASE WHEN COUNT(kb.id) > 0 THEN COUNT(kb.id) ELSE 1 END AS total
                FROM dbo.kisi_bilgileri kb
                WHERE kb.siparis_kodu = k.id
            ) AS kisi"
            : "CROSS APPLY (SELECT 1 AS total) AS kisi";

        $islemDateExpr = $isRezTarihi
            ? "COALESCE(
                TRY_CONVERT(date, k.rez_tarihi, 104),
                TRY_CONVERT(date, k.rez_tarihi, 103),
                TRY_CONVERT(date, k.rez_tarihi, 120),
                TRY_CONVERT(date, k.rez_tarihi),
                TRY_CONVERT(date, d.tarih, 104),
                TRY_CONVERT(date, d.tarih, 103),
                TRY_CONVERT(date, d.tarih, 120),
                TRY_CONVERT(date, d.tarih)
            )"
            : "COALESCE(
                TRY_CONVERT(date, k.islem_tarihi, 104),
                TRY_CONVERT(date, k.islem_tarihi, 103),
                TRY_CONVERT(date, k.islem_tarihi, 120),
                TRY_CONVERT(date, k.islem_tarihi)
            )";

        $dateExpr = "COALESCE(
            TRY_CONVERT(date, d.tarih, 104),
            TRY_CONVERT(date, d.tarih, 103),
            TRY_CONVERT(date, k.rez_tarihi, 104),
            TRY_CONVERT(date, k.rez_tarihi, 103),
            {$islemDateExpr}
        )";
        $date2Expr = "COALESCE(
            TRY_CONVERT(date, d.tarih2, 104),
            TRY_CONVERT(date, d.tarih2, 103),
            TRY_CONVERT(date, k.gelecek_tarih, 104),
            TRY_CONVERT(date, k.gelecek_tarih, 103),
            DATEADD(day, 7, {$dateExpr})
        )";

        $where = [];
        $params = [];

        // Silinmişler hariç (durum 5)
        $deletedStatus = $this->deletedStatus();
        $where[] = "(ISNULL({$durumSql}, 0) <> 5)";
        if ($deletedStatus !== 5) {
            $where[] = "(ISNULL({$durumSql}, 0) <> {$deletedStatus})";
        }

        // Site filtresi
        if ($siteId > 0) {
            $where[] = '(k.site = :site OR k.site IS NULL)';
            $params[':site'] = $siteId;
        }

        // Villa filtresi: boş ise TÜM villaları getir
        if ($villaIds !== []) {
            $vPhs = [];
            foreach ($villaIds as $idx => $vid) {
                $ph = ':villa_' . $idx;
                $vPhs[] = $ph;
                $params[$ph] = $vid;
            }
            $where[] = 'k.evid IN (' . implode(',', $vPhs) . ')';
        }

        // Özel tarih aralığı verildiyse yıl/ay filtresinin yerine geçer.
        $customRange = $this->customReportRange();
        if ($customRange !== null) {
            $year = (int) substr($customRange['start'], 0, 4);
            $months = [];
        }

        $prevYear = $year - 1;

        if ($customRange !== null) {
            // Özel aralık: seçilen aralık ve bir yıl öncesi (karşılaştırma için)
            $where[] = "(({$islemDateExpr} BETWEEN :range_start AND :range_end) OR ({$islemDateExpr} BETWEEN :prev_range_start AND :prev_range_end))";
            $params[':range_start'] = $customRange['start'];
            $params[':range_end'] = $customRange['end'];
            $params[':prev_range_start'] = $customRange['prevStart'];
            $params[':prev_range_end'] = $customRange['prevEnd'];
        } else {
            // Yıl filtresi: islem_tarihi üzerinden cari yıl ve önceki yıl (karşılaştırma için)
            $where[] = "YEAR({$islemDateExpr}) IN (:year, :prev_year)";
            $params[':year'] = $year;
            $params[':prev_year'] = $prevYear;

            // Ay filtresi: islem_tarihi üzerinden (boş ise TÜM aylar)
            if ($months !== []) {
                $mPhs = [];
                foreach ($months as $idx => $m) {
                    $ph = ':month_' . $idx;
                    $mPhs[] = $ph;
                    $params[$ph] = $m;
                }
                $where[] = "MONTH({$islemDateExpr}) IN (" . implode(',', $mPhs) . ')';
            }
        }

        $whereSql = implode(' AND ', $where);

        $sql = "
            SELECT
                k.id,
                k.site,
                k.evid,
                ISNULL(" . $this->homeTitleSql('h', 'h.baslik') . ", k.adi) AS villa_adi,
                CONVERT(varchar(10), {$dateExpr}, 23) AS giris_tarihi,
                CONVERT(varchar(10), {$date2Expr}, 23) AS cikis_tarihi,
                CONVERT(varchar(10), {$islemDateExpr}, 23) AS islem_tarihi,
                YEAR({$islemDateExpr}) AS rez_yil,
                ISNULL({$durumSql}, 0) AS durum,
                ISNULL({$durumSql}, 0) AS [Durum],
                ISNULL(TRY_CONVERT(int, k.odeme), 0) AS odeme_sekli,
                ISNULL(kisi.total, 1) AS kisi,
                tutar.toplam_tutar * tutar.kur_carpan AS toplam_tutar_tl,
                tutar.on_odeme * tutar.kur_carpan AS on_odeme_tl,
                tutar.kar * tutar.kur_carpan AS kar_tl,
                -- Başka firmanın satışında kazancımız yok: villanın oranına düşülmez
                COALESCE(NULLIF(TRY_CONVERT(float, k.kazancorani), 0), NULLIF(TRY_CONVERT(float, h.kazancorani), 0), 0) AS kazancorani
            FROM dbo.kayitlar k
            LEFT JOIN dbo.dolu d ON d.kayitid = k.id
            LEFT JOIN dbo.homes h ON h.id = k.evid
            {$kisiJoinSql}
            CROSS APPLY (
                SELECT
                    ISNULL(TRY_CONVERT(float, {$cleanTutarSql}), 0) AS toplam_tutar,
                    ISNULL(TRY_CONVERT(float, {$cleanOnOdemeSql}), 0) AS on_odeme,
                    ISNULL(TRY_CONVERT(float, {$cleanKarSql}), 0) AS kar,
                    CASE
                        WHEN k.doviz = 'tl' OR k.doviz IS NULL OR k.doviz = '' THEN 1
                        ELSE ISNULL(TRY_CONVERT(float, k.kur), 1)
                    END AS kur_carpan
            ) AS tutar
            WHERE {$whereSql}
            ORDER BY {$islemDateExpr} ASC
            ";

        // sqlx parametresi gönderildiyse ham SQL metnini dön
        if ($this->request->query('sqlx') !== null || isset($_GET['sqlx'])) {
            $executableSql = $sql;
            foreach ($params as $pKey => $pVal) {
                $valStr = is_int($pVal) || is_float($pVal) ? (string) $pVal : "'" . str_replace("'", "''", (string) $pVal) . "'";
                $executableSql = preg_replace('/' . preg_quote($pKey, '/') . '\b/', $valStr, $executableSql);
            }

            $mode = (string) ($this->request->query('sqlx') ?? $_GET['sqlx'] ?? '');
            if ($mode === 'json') {
                $this->response->success([
                    'sql' => trim($sql),
                    'executableSql' => trim($executableSql),
                    'params' => $params,
                ]);
                return;
            }

            header('Content-Type: text/plain; charset=utf-8');
            if ($mode === 'raw' || $mode === 'template') {
                echo trim($sql);
            } else {
                echo trim($executableSql);
            }
            exit;
        }

        $stmt = $pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rowsCurrent = [];
        $rowsPrevious = [];
        foreach ($rows as $r) {
            if ($customRange !== null) {
                $isPrevious = (string) ($r['islem_tarihi'] ?? '') < $customRange['start'];
            } else {
                $isPrevious = (isset($r['rez_yil']) ? (int) $r['rez_yil'] : $year) === $prevYear;
            }
            if ($isPrevious) {
                $rowsPrevious[] = $r;
            } else {
                $rowsCurrent[] = $r;
            }
        }

        // Gün ve ay hesaplamaları
        $isSingleMonth = count($months) === 1;
        if ($isSingleMonth) {
            $targetMonth = $months[0];
        } elseif ($months !== []) {
            $targetMonth = (int) reset($months);
        } else {
            $targetMonth = ($year === (int) date('Y')) ? (int) date('n') : 9;
        }

        $numDays = (int) date('t', strtotime(sprintf('%04d-%02d-01', $year, $targetMonth)));

        if ($isSingleMonth) {
            $totalDaysInPeriod = $numDays;
        } elseif ($months !== []) {
            $totalDaysInPeriod = 0;
            foreach ($months as $m) {
                $totalDaysInPeriod += (int) date('t', strtotime(sprintf('%04d-%02d-01', $year, $m)));
            }
        } else {
            $totalDaysInPeriod = (int) date('z', strtotime(sprintf('%04d-12-31', $year))) + 1;
        }

        // Özel aralık: grafik aralığın her günü için (1..gün sayısı), kıyas aynı aralığın bir yıl öncesi.
        if ($customRange !== null) {
            $targetMonth = (int) substr($customRange['start'], 5, 2);
            $numDays = $customRange['days'];
            $totalDaysInPeriod = $customRange['days'];
        }
        $totalDaysInPeriod = max(1, $totalDaysInPeriod);

        $periodDays = $this->reportPeriodDays($numDays, $customRange, $year, $targetMonth);
        $periodDaysPrevious = $this->reportPeriodDays($numDays, $customRange, $prevYear, $targetMonth, true);
        $periodDayTs = array_map('strtotime', $periodDays);
        $periodDayTsPrevious = array_map('strtotime', $periodDaysPrevious);
        $dayMapCurrent = $customRange !== null ? array_flip($periodDays) : null;
        $dayMapPrevious = $customRange !== null ? array_flip($periodDaysPrevious) : null;

        // Projeksiyon Kesme Günü (Örn: 29)
        $today = date('Y-m-d');
        $cutoffRaw = $this->request->query('cutoff') ?? $this->request->input('cutoff');
        if ($cutoffRaw !== null && is_numeric($cutoffRaw) && (int) $cutoffRaw >= 1 && (int) $cutoffRaw <= $numDays) {
            $cutoffDay = (int) $cutoffRaw;
        } elseif ($customRange !== null) {
            // Özel aralık: bugün aralıktaysa bugünün indeksi; aralık geçmişteyse son gün, gelecekteyse ilk gün.
            if ($today > $customRange['end']) {
                $cutoffDay = $numDays;
            } elseif ($today < $customRange['start']) {
                $cutoffDay = 1;
            } else {
                $cutoffDay = $dayMapCurrent[$today] ?? $numDays;
            }
        } elseif ($year === (int) date('Y') && $targetMonth === (int) date('n')) {
            $cutoffDay = min((int) date('j'), $numDays);
        } else {
            $cutoffDay = min(29, $numDays);
        }
        $cutoffDay = max(1, $cutoffDay);

        // Günlük veri yapıları (Cari Yıl ve Önceki Yıl)
        $dailyCurrent = [];
        $dailyPrevious = [];
        for ($d = 1; $d <= $numDays; $d++) {
            $dailyCurrent[$d] = [
                'day' => $d,
                'gun' => $d,
                'date' => $customRange !== null ? $periodDays[$d] : sprintf('%04d-%02d-%02d', $year, $targetMonth, min($d, 28)),
                'girisKisi' => 0,
                'cikisKisi' => 0,
                'konaklayanKisi' => 0,
                'konaklayanRez' => 0,
                'kesinlesenPax' => 0,
                'kesinlesenRez' => 0,
                'ciro' => 0.0,
                'kazanc' => 0.0,
                'tahsilat' => 0.0,
            ];
            $dailyPrevious[$d] = [
                'day' => $d,
                'gun' => $d,
                'date' => $customRange !== null ? $periodDaysPrevious[$d] : sprintf('%04d-%02d-%02d', $prevYear, $targetMonth, min($d, 28)),
                'girisKisi' => 0,
                'cikisKisi' => 0,
                'konaklayanKisi' => 0,
                'konaklayanRez' => 0,
                'kesinlesenPax' => 0,
                'kesinlesenRez' => 0,
                'ciro' => 0.0,
                'kazanc' => 0.0,
                'tahsilat' => 0.0,
            ];
        }

        // Cari Yıl İstatistikleri
        $toplamPax = 0;
        $kesinlesenRez = 0;
        $kesinlesenCiro = 0.0;
        $kesinlesenKazanc = 0.0;
        $toplamTahsilat = 0.0;
        $totalGuestNights = 0;
        $totalRezNights = 0;
        $totalGirisKisi = 0;
        $totalCikisKisi = 0;

        foreach ($rowsCurrent as $row) {
            $durum = (int) ($row['durum'] ?? $row['Durum'] ?? 0);
            if ($durum !== 3) {
                continue;
            }

            $ciro = (float) $row['toplam_tutar_tl'];
            $pax = max(1, (int) $row['kisi']);
            $odeme = (int) $row['odeme_sekli'];

            $kar = (float) $row['kar_tl'];
            if ($kar <= 0 && $ciro > 0) {
                $oran = (float) $row['kazancorani'];
                $kar = ($ciro * $oran) / 100.0;
            }

            $tahsilat = ($odeme === 1 || $odeme === 4 || $odeme === 2 || $odeme === 5)
                ? $ciro
                : (float) ($row['on_odeme_tl'] ?? 0);

            $toplamPax += $pax;
            $kesinlesenRez++;
            $kesinlesenCiro += $ciro;
            $kesinlesenKazanc += $kar;
            $toplamTahsilat += $tahsilat;

            $girisStr = (string) ($row['giris_tarihi'] ?? '');
            $cikisStr = (string) ($row['cikis_tarihi'] ?? '');
            if ($girisStr === '') {
                continue;
            }

            $girisTs = strtotime($girisStr);
            $cikisTs = $cikisStr !== '' ? strtotime($cikisStr) : ($girisTs + 86400 * 7);

            $girisM = (int) date('n', $girisTs);
            $girisD = (int) date('j', $girisTs);
            $cikisM = (int) date('n', $cikisTs);
            $cikisD = (int) date('j', $cikisTs);

            $islemStr = (string) ($row['islem_tarihi'] ?? '');
            $islemTs = $islemStr !== '' ? strtotime($islemStr) : $girisTs;

            // Toplam giriş/çıkış: tek ayda o aya düşenler, diğer durumlarda (özel aralık dahil) hepsi
            $matchGiris = $isSingleMonth ? ($girisM === $targetMonth) : true;
            $matchCikis = $isSingleMonth ? ($cikisM === $targetMonth) : true;

            // Grafikteki gün indeksi (grafik dışındaysa 0)
            $islemIdx = $this->reportDayIndex($islemTs, $dayMapCurrent, $isSingleMonth, $targetMonth);
            $girisIdx = $this->reportDayIndex($girisTs, $dayMapCurrent, $isSingleMonth, $targetMonth);
            $cikisIdx = $this->reportDayIndex($cikisTs, $dayMapCurrent, $isSingleMonth, $targetMonth);

            $nights = max(1, (int) round(($cikisTs - $girisTs) / 86400));
            $totalGuestNights += ($pax * $nights);
            $totalRezNights += $nights;

            // İşlem günü: pax, rez, ciro, kazanç
            if (isset($dailyCurrent[$islemIdx])) {
                $dailyCurrent[$islemIdx]['kesinlesenPax'] += $pax;
                $dailyCurrent[$islemIdx]['kesinlesenRez'] += 1;
                $dailyCurrent[$islemIdx]['ciro'] += $ciro;
                $dailyCurrent[$islemIdx]['kazanc'] += $kar;
                $dailyCurrent[$islemIdx]['tahsilat'] += $tahsilat;
            }

            // Giriş günü
            if ($matchGiris) {
                $totalGirisKisi += $pax;
                if (isset($dailyCurrent[$girisIdx])) {
                    $dailyCurrent[$girisIdx]['girisKisi'] += $pax;
                }
            }

            // Çıkış günü
            if ($matchCikis) {
                $totalCikisKisi += $pax;
                if (isset($dailyCurrent[$cikisIdx])) {
                    $dailyCurrent[$cikisIdx]['cikisKisi'] += $pax;
                }
            }

            // Konaklayan günler (giris <= day < cikis)
            if ($isSingleMonth || $customRange !== null) {
                foreach ($periodDayTs as $d => $currDayTs) {
                    if ($currDayTs >= $girisTs && $currDayTs < $cikisTs) {
                        $dailyCurrent[$d]['konaklayanKisi'] += $pax;
                        $dailyCurrent[$d]['konaklayanRez'] += 1;
                    }
                }
            } else {
                for ($d = 1; $d <= $numDays; $d++) {
                    if ($girisD <= $cikisD) {
                        if ($d >= $girisD && $d < $cikisD) {
                            $dailyCurrent[$d]['konaklayanKisi'] += $pax;
                            $dailyCurrent[$d]['konaklayanRez'] += 1;
                        }
                    } else {
                        if ($d >= $girisD || $d < $cikisD) {
                            $dailyCurrent[$d]['konaklayanKisi'] += $pax;
                            $dailyCurrent[$d]['konaklayanRez'] += 1;
                        }
                    }
                }
            }
        }

        // Önceki Yıl İstatistikleri
        $prevPax = 0;
        $prevRez = 0;
        $prevCiro = 0.0;
        $prevKazanc = 0.0;
        $prevGuestNights = 0;
        $prevRezNights = 0;
        $prevGirisKisi = 0;
        $prevCikisKisi = 0;

        foreach ($rowsPrevious as $row) {
            $durum = (int) ($row['durum'] ?? $row['Durum'] ?? 0);
            if ($durum !== 3) {
                continue;
            }

            $ciro = (float) $row['toplam_tutar_tl'];
            $pax = max(1, (int) $row['kisi']);
            $kar = (float) $row['kar_tl'];
            if ($kar <= 0 && $ciro > 0) {
                $oran = (float) $row['kazancorani'];
                $kar = ($ciro * $oran) / 100.0;
            }

            $prevPax += $pax;
            $prevRez++;
            $prevCiro += $ciro;
            $prevKazanc += $kar;

            $girisStr = (string) ($row['giris_tarihi'] ?? '');
            $cikisStr = (string) ($row['cikis_tarihi'] ?? '');
            if ($girisStr === '') {
                continue;
            }

            $girisTs = strtotime($girisStr);
            $cikisTs = $cikisStr !== '' ? strtotime($cikisStr) : ($girisTs + 86400 * 7);

            $girisM = (int) date('n', $girisTs);
            $girisD = (int) date('j', $girisTs);
            $cikisM = (int) date('n', $cikisTs);
            $cikisD = (int) date('j', $cikisTs);

            $islemStr = (string) ($row['islem_tarihi'] ?? '');
            $islemTs = $islemStr !== '' ? strtotime($islemStr) : $girisTs;

            $matchGiris = $isSingleMonth ? ($girisM === $targetMonth) : true;
            $matchCikis = $isSingleMonth ? ($cikisM === $targetMonth) : true;

            $islemIdx = $this->reportDayIndex($islemTs, $dayMapPrevious, $isSingleMonth, $targetMonth);
            $girisIdx = $this->reportDayIndex($girisTs, $dayMapPrevious, $isSingleMonth, $targetMonth);
            $cikisIdx = $this->reportDayIndex($cikisTs, $dayMapPrevious, $isSingleMonth, $targetMonth);

            $nights = max(1, (int) round(($cikisTs - $girisTs) / 86400));
            $prevGuestNights += ($pax * $nights);
            $prevRezNights += $nights;

            if (isset($dailyPrevious[$islemIdx])) {
                $dailyPrevious[$islemIdx]['kesinlesenPax'] += $pax;
                $dailyPrevious[$islemIdx]['kesinlesenRez'] += 1;
                $dailyPrevious[$islemIdx]['ciro'] += $ciro;
                $dailyPrevious[$islemIdx]['kazanc'] += $kar;
            }

            if ($matchGiris) {
                $prevGirisKisi += $pax;
                if (isset($dailyPrevious[$girisIdx])) {
                    $dailyPrevious[$girisIdx]['girisKisi'] += $pax;
                }
            }

            if ($matchCikis) {
                $prevCikisKisi += $pax;
                if (isset($dailyPrevious[$cikisIdx])) {
                    $dailyPrevious[$cikisIdx]['cikisKisi'] += $pax;
                }
            }

            if ($isSingleMonth || $customRange !== null) {
                foreach ($periodDayTsPrevious as $d => $currDayTs) {
                    if ($currDayTs >= $girisTs && $currDayTs < $cikisTs) {
                        $dailyPrevious[$d]['konaklayanKisi'] += $pax;
                        $dailyPrevious[$d]['konaklayanRez'] += 1;
                    }
                }
            } else {
                for ($d = 1; $d <= $numDays; $d++) {
                    if ($girisD <= $cikisD) {
                        if ($d >= $girisD && $d < $cikisD) {
                            $dailyPrevious[$d]['konaklayanKisi'] += $pax;
                            $dailyPrevious[$d]['konaklayanRez'] += 1;
                        }
                    } else {
                        if ($d >= $girisD || $d < $cikisD) {
                            $dailyPrevious[$d]['konaklayanKisi'] += $pax;
                            $dailyPrevious[$d]['konaklayanRez'] += 1;
                        }
                    }
                }
            }
        }

        // Günlük konaklayan kişi Min & Max (Cari yıl)
        $maxKonaklayan = 0;
        $minKonaklayan = null;
        foreach ($dailyCurrent as $dData) {
            $k = (int) $dData['konaklayanKisi'];
            if ($k > $maxKonaklayan) {
                $maxKonaklayan = $k;
            }
            if ($minKonaklayan === null || $k < $minKonaklayan) {
                $minKonaklayan = $k;
            }
        }
        if ($minKonaklayan === null) {
            $minKonaklayan = 0;
        }

        // Metrik hesaplamaları
        $ortGunlukKonaklayan = (int) round($totalGuestNights / $totalDaysInPeriod);
        $ortRezGun = round($totalRezNights / $totalDaysInPeriod, 1);
        $ortGrup = $kesinlesenRez > 0 ? round($toplamPax / $kesinlesenRez, 1) : 0.0;
        $ortKonaklamaSuresi = $totalGirisKisi > 0 ? round($totalGuestNights / $totalGirisKisi, 1) : 0.0;
        $kisiBasiCiro = $toplamPax > 0 ? round($kesinlesenCiro / $toplamPax, 2) : 0.0;
        $kisiBasiKazanc = $toplamPax > 0 ? round($kesinlesenKazanc / $toplamPax, 2) : 0.0;
        $ortKazancOrani = $kesinlesenCiro > 0 ? round(($kesinlesenKazanc / $kesinlesenCiro) * 100) : 0;
        $kisiGeceBasiCiro = $totalGuestNights > 0 ? round($kesinlesenCiro / $totalGuestNights, 2) : 0.0;
        $kisiBasiTahsilat = $toplamPax > 0 ? round($toplamTahsilat / $toplamPax, 2) : 0.0;

        // ── 9 Özet Kart (Image 1) ──────────────────────────────────
        $cards = [
            'toplamPax' => [
                'key' => 'toplamPax',
                'title' => 'TOPLAM KESİNLEŞEN PAX',
                'value' => $toplamPax,
                'formatted' => number_format($toplamPax, 0, ',', '.') . ' kişi',
                'subText' => "{$kesinlesenRez} rezervasyon · ort. grup " . number_format($ortGrup, 1, ',', '.') . ' kişi',
                'kesinlesenRez' => $kesinlesenRez,
                'ortGrup' => $ortGrup,
                'ortGrupFormatted' => number_format($ortGrup, 1, ',', '.') . ' kişi',
            ],
            'ortGunlukKonaklayan' => [
                'key' => 'ortGunlukKonaklayan',
                'title' => 'ORT. GÜNLÜK KONAKLAYAN',
                'value' => $ortGunlukKonaklayan,
                'formatted' => number_format($ortGunlukKonaklayan, 0, ',', '.') . ' kişi',
                'subText' => "Ort. " . number_format($ortRezGun, 1, ',', '.') . " rez/gün · Max {$maxKonaklayan} · Min {$minKonaklayan}",
                'ortRezGun' => $ortRezGun,
                'maxKonaklayan' => $maxKonaklayan,
                'minKonaklayan' => $minKonaklayan,
            ],
            'toplamKisiGece' => [
                'key' => 'toplamKisiGece',
                'title' => 'TOPLAM KİŞİ-GECE',
                'value' => $totalGuestNights,
                'formatted' => number_format($totalGuestNights, 0, ',', '.'),
                'subText' => "{$totalGirisKisi} giriş (kişi) · {$totalCikisKisi} çıkış (kişi)",
                'girisKisi' => $totalGirisKisi,
                'cikisKisi' => $totalCikisKisi,
            ],
            'ortKonaklamaSuresi' => [
                'key' => 'ortKonaklamaSuresi',
                'title' => 'ORT. KONAKLAMA SÜRESİ',
                'value' => $ortKonaklamaSuresi,
                'formatted' => number_format($ortKonaklamaSuresi, 1, ',', '.') . ' gece',
                'subText' => 'Kişi-gece ÷ giriş yapan kişi sayısı',
            ],
            'kisiBasiCiro' => [
                'key' => 'kisiBasiCiro',
                'title' => 'KİŞİ BAŞI CİRO',
                'value' => $kisiBasiCiro,
                'formatted' => '₺' . number_format($kisiBasiCiro, 2, ',', '.'),
                'subText' => 'Toplam ciro: ' . $this->formatShortNumber($kesinlesenCiro),
                'toplamCiro' => $kesinlesenCiro,
                'toplamCiroFormatted' => $this->formatShortNumber($kesinlesenCiro),
            ],
            'kisiBasiKazanc' => [
                'key' => 'kisiBasiKazanc',
                'title' => 'KİŞİ BAŞI KAZANÇ',
                'value' => $kisiBasiKazanc,
                'formatted' => '₺' . number_format($kisiBasiKazanc, 2, ',', '.'),
                'subText' => 'Toplam acente kazancı: ' . $this->formatShortNumber($kesinlesenKazanc),
                'toplamKazanc' => $kesinlesenKazanc,
                'toplamKazancFormatted' => $this->formatShortNumber($kesinlesenKazanc),
            ],
            'ortKazancOrani' => [
                'key' => 'ortKazancOrani',
                'title' => 'ORT. KAZANÇ ORANI',
                'value' => $ortKazancOrani,
                'formatted' => $ortKazancOrani . '%',
                'subText' => 'Aylık kazanç ÷ brüt ciro',
            ],
            'kisiGeceBasiCiro' => [
                'key' => 'kisiGeceBasiCiro',
                'title' => 'KİŞİ-GECE BAŞI CİRO',
                'value' => $kisiGeceBasiCiro,
                'formatted' => '₺' . number_format($kisiGeceBasiCiro, 2, ',', '.'),
                'subText' => 'Ciro ÷ konaklanan kişi-gece',
            ],
            'kisiBasiTahsilat' => [
                'key' => 'kisiBasiTahsilat',
                'title' => 'KİŞİ BAŞI TAHSİLAT',
                'value' => $kisiBasiTahsilat,
                'formatted' => '₺' . number_format($kisiBasiTahsilat, 2, ',', '.'),
                'subText' => 'Toplam tahsilat: ' . $this->formatShortNumber($toplamTahsilat),
                'toplamTahsilat' => $toplamTahsilat,
                'toplamTahsilatFormatted' => $this->formatShortNumber($toplamTahsilat),
            ],
        ];

        // ── 4 Operasyonel Grafik (Image 2) ─────────────────────────
        // Grafik 1: Konaklayan Misafir Sayısı
        $chartKonaklayan = [];
        // Grafik 2: Kesinleşen Pax & Ortalama Grup Büyüklüğü
        $chartPaxGrup = [];
        // Grafik 3: Kişi Başı Ciro ve Kazanç Dağılımı
        $chartKisiBasi = [];

        for ($d = 1; $d <= $numDays; $d++) {
            $cData = $dailyCurrent[$d];

            $chartKonaklayan[] = [
                'day' => $d,
                'gun' => $d,
                'date' => $cData['date'],
                'girisKisi' => (int) $cData['girisKisi'],
                'cikisKisi' => (int) $cData['cikisKisi'],
                'konaklayanKisi' => (int) $cData['konaklayanKisi'],
                'konaklayanRez' => (int) $cData['konaklayanRez'],
            ];

            $dailyRez = (int) $cData['kesinlesenRez'];
            $dailyPax = (int) $cData['kesinlesenPax'];
            $dailyOrtGrup = $dailyRez > 0 ? round($dailyPax / $dailyRez, 1) : 0.0;

            $chartPaxGrup[] = ($customRange !== null ? ['date' => $cData['date']] : []) + [
                'day' => $d,
                'gun' => $d,
                'kesinlesenPax' => $dailyPax,
                'kesinlesenRez' => $dailyRez,
                'ortGrupBuyuklugu' => $dailyOrtGrup,
            ];

            $dailyCiro = (float) $cData['ciro'];
            $dailyKar = (float) $cData['kazanc'];
            $kbCiro = $dailyPax > 0 ? round($dailyCiro / $dailyPax, 2) : 0.0;
            $kbKazanc = $dailyPax > 0 ? round($dailyKar / $dailyPax, 2) : 0.0;

            $chartKisiBasi[] = ($customRange !== null ? ['date' => $cData['date']] : []) + [
                'day' => $d,
                'gun' => $d,
                'kesinlesenPax' => $dailyPax,
                'kisiBasiCiro' => $kbCiro,
                'kisiBasiKazanc' => $kbKazanc,
                'ciro' => round($dailyCiro, 2),
                'kazanc' => round($dailyKar, 2),
            ];
        }

        // Grafik 4: Haftalık Misafir Yoğunluğu (Kişi-Gece)
        $weekdayDefs = [
            1 => ['code' => 'Pzt', 'name' => 'Pazartesi', 'isWeekend' => false],
            2 => ['code' => 'Sal', 'name' => 'Salı', 'isWeekend' => false],
            3 => ['code' => 'Car', 'name' => 'Çarşamba', 'isWeekend' => false],
            4 => ['code' => 'Per', 'name' => 'Perşembe', 'isWeekend' => false],
            5 => ['code' => 'Cum', 'name' => 'Cuma', 'isWeekend' => false],
            6 => ['code' => 'Cmt', 'name' => 'Cumartesi', 'isWeekend' => true],
            7 => ['code' => 'Paz', 'name' => 'Pazar', 'isWeekend' => true],
        ];

        $weekdaySums = array_fill(1, 7, 0);
        $weekdayCounts = array_fill(1, 7, 0);

        for ($d = 1; $d <= $numDays; $d++) {
            $ts = $periodDayTs[$d];
            $w = (int) date('N', $ts); // 1 (Pzt) .. 7 (Paz)
            $weekdaySums[$w] += (int) $dailyCurrent[$d]['konaklayanKisi'];
            $weekdayCounts[$w]++;
        }

        $chartHaftalik = [];
        foreach ($weekdayDefs as $w => $def) {
            $cnt = max(1, $weekdayCounts[$w]);
            $avg = round($weekdaySums[$w] / $cnt, 1);
            $chartHaftalik[] = [
                'dayIndex' => $w,
                'dayCode' => $def['code'],
                'dayName' => $def['name'],
                'averageGuests' => $avg,
                'formatted' => number_format($avg, 0, ',', '.'),
                'isWeekend' => $def['isWeekend'],
            ];
        }

        // ── Geçmiş Yıl Kıyaslaması ve Ay Sonu Pax Potansiyeli (Image 3) ──
        $calcDiff = function (float $curr, float $prev): array {
            if ($prev > 0) {
                $rate = (($curr - $prev) / $prev) * 100.0;
                $sign = $rate >= 0 ? '+' : '';
                $formatted = $sign . number_format($rate, 1, '.', '') . '%';
            } elseif ($curr > 0) {
                $rate = 100.0;
                $formatted = '+100.0%';
            } else {
                $rate = 0.0;
                $formatted = '0.0%';
            }

            return [
                'rate' => round($rate, 1),
                'formatted' => $formatted,
                'isPositive' => $rate >= 0,
            ];
        };

        // 1..cutoffDay arası kümülatif toplamlar
        $currPaxCutoff = 0;
        $currRezCutoff = 0;
        $currCiroCutoff = 0.0;
        $currKazancCutoff = 0.0;
        $currNightsCutoff = 0;
        $currGirisCutoff = 0;

        $prevPaxCutoff = 0;
        $prevRezCutoff = 0;
        $prevCiroCutoff = 0.0;
        $prevKazancCutoff = 0.0;
        $prevNightsCutoff = 0;
        $prevGirisCutoff = 0;

        for ($d = 1; $d <= $cutoffDay; $d++) {
            $currPaxCutoff += (int) $dailyCurrent[$d]['kesinlesenPax'];
            $currRezCutoff += (int) $dailyCurrent[$d]['kesinlesenRez'];
            $currCiroCutoff += (float) $dailyCurrent[$d]['ciro'];
            $currKazancCutoff += (float) $dailyCurrent[$d]['kazanc'];
            $currNightsCutoff += (int) $dailyCurrent[$d]['konaklayanKisi'];
            $currGirisCutoff += (int) $dailyCurrent[$d]['girisKisi'];

            $prevPaxCutoff += (int) $dailyPrevious[$d]['kesinlesenPax'];
            $prevRezCutoff += (int) $dailyPrevious[$d]['kesinlesenRez'];
            $prevCiroCutoff += (float) $dailyPrevious[$d]['ciro'];
            $prevKazancCutoff += (float) $dailyPrevious[$d]['kazanc'];
            $prevNightsCutoff += (int) $dailyPrevious[$d]['konaklayanKisi'];
            $prevGirisCutoff += (int) $dailyPrevious[$d]['girisKisi'];
        }

        // Önceki Yıl Ay Toplamları
        $prevPaxFull = 0;
        $prevRezFull = 0;
        $prevCiroFull = 0.0;
        $prevKazancFull = 0.0;
        $prevNightsFull = 0;
        $prevGirisFull = 0;

        for ($d = 1; $d <= $numDays; $d++) {
            $prevPaxFull += (int) $dailyPrevious[$d]['kesinlesenPax'];
            $prevRezFull += (int) $dailyPrevious[$d]['kesinlesenRez'];
            $prevCiroFull += (float) $dailyPrevious[$d]['ciro'];
            $prevKazancFull += (float) $dailyPrevious[$d]['kazanc'];
            $prevNightsFull += (int) $dailyPrevious[$d]['konaklayanKisi'];
            $prevGirisFull += (int) $dailyPrevious[$d]['girisKisi'];
        }

        // Performans Çarpanı (bu yıl 1..cutoff ÷ geçen yıl 1..cutoff)
        $paxMultiplier = $prevPaxCutoff > 0 ? ($currPaxCutoff / $prevPaxCutoff) : 1.0;
        $ciroMultiplier = $prevCiroCutoff > 0 ? ($currCiroCutoff / $prevCiroCutoff) : 1.0;
        $nightsMultiplier = $prevNightsCutoff > 0 ? ($currNightsCutoff / $prevNightsCutoff) : 1.0;
        $girisMultiplier = $prevGirisCutoff > 0 ? ($currGirisCutoff / $prevGirisCutoff) : 1.0;

        // Potansiyel Projeksiyonları (1..numDays)
        $potPax = (int) round($currPaxCutoff + max(0, $prevPaxFull - $prevPaxCutoff) * $paxMultiplier);
        $potCiro = round($currCiroCutoff + max(0, $prevCiroFull - $prevCiroCutoff) * $ciroMultiplier);
        $potNights = (int) round($currNightsCutoff + max(0, $prevNightsFull - $prevNightsCutoff) * $nightsMultiplier);
        $potGiris = (int) round($currGirisCutoff + max(0, $prevGirisFull - $prevGirisCutoff) * $girisMultiplier);

        // Kıyaslama Tablosu Satırları
        // 1. Ort. Günlük Konaklayan Kişi
        $m1Curr = (int) round($currNightsCutoff / $cutoffDay);
        $m1Prev = (int) round($prevNightsCutoff / $cutoffDay);
        $m1PrevFull = (int) round($prevNightsFull / $numDays);
        $m1Pot = (int) round($potNights / $numDays);
        $d1 = $calcDiff((float) $m1Curr, (float) $m1Prev);
        $d1Pot = $calcDiff((float) $m1Pot, (float) $m1PrevFull);

        // 2. Toplam Kişi-Gece
        $m2Curr = $currNightsCutoff;
        $m2Prev = $prevNightsCutoff;
        $m2PrevFull = $prevNightsFull;
        $m2Pot = $potNights;
        $d2 = $calcDiff((float) $m2Curr, (float) $m2Prev);
        $d2Pot = $calcDiff((float) $m2Pot, (float) $m2PrevFull);

        // 3. Giriş Yapan Kişi
        $m3Curr = $currGirisCutoff;
        $m3Prev = $prevGirisCutoff;
        $m3PrevFull = $prevGirisFull;
        $m3Pot = $potGiris;
        $d3 = $calcDiff((float) $m3Curr, (float) $m3Prev);
        $d3Pot = $calcDiff((float) $m3Pot, (float) $m3PrevFull);

        // 4. Kesinleşen Pax
        $m4Curr = $currPaxCutoff;
        $m4Prev = $prevPaxCutoff;
        $m4PrevFull = $prevPaxFull;
        $m4Pot = $potPax;
        $d4 = $calcDiff((float) $m4Curr, (float) $m4Prev);
        $d4Pot = $calcDiff((float) $m4Pot, (float) $m4PrevFull);

        // 5. Ort. Grup Büyüklüğü
        $m5Curr = $currRezCutoff > 0 ? round($currPaxCutoff / $currRezCutoff, 1) : 0.0;
        $m5Prev = $prevRezCutoff > 0 ? round($prevPaxCutoff / $prevRezCutoff, 1) : 0.0;
        $m5PrevFull = $prevRezFull > 0 ? round($prevPaxFull / $prevRezFull, 1) : 0.0;
        $m5Pot = $m5Curr;
        $d5 = $calcDiff($m5Curr, $m5Prev);
        $d5Pot = $calcDiff($m5Pot, $m5PrevFull);

        // 6. Kişi Başı Ciro (ort.)
        $m6Curr = $currPaxCutoff > 0 ? round($currCiroCutoff / $currPaxCutoff) : 0.0;
        $m6Prev = $prevPaxCutoff > 0 ? round($prevCiroCutoff / $prevPaxCutoff) : 0.0;
        $m6PrevFull = $prevPaxFull > 0 ? round($prevCiroFull / $prevPaxFull) : 0.0;
        $m6Pot = $potPax > 0 ? round($potCiro / $potPax) : $m6Curr;
        $d6 = $calcDiff($m6Curr, $m6Prev);
        $d6Pot = $calcDiff($m6Pot, $m6PrevFull);

        // 7. Kişi Başı Kazanç (ort.)
        $m7Curr = $currPaxCutoff > 0 ? round($currKazancCutoff / $currPaxCutoff) : 0.0;
        $m7Prev = $prevPaxCutoff > 0 ? round($prevKazancCutoff / $prevPaxCutoff) : 0.0;
        $m7PrevFull = $prevPaxFull > 0 ? round($prevKazancFull / $prevPaxFull) : 0.0;
        $m7Pot = $m7Curr;
        $d7 = $calcDiff($m7Curr, $m7Prev);
        $d7Pot = $calcDiff($m7Pot, $m7PrevFull);

        // 8. Kesinleşen Ciro
        $m8Curr = $currCiroCutoff;
        $m8Prev = $prevCiroCutoff;
        $m8PrevFull = $prevCiroFull;
        $m8Pot = $potCiro;
        $d8 = $calcDiff($m8Curr, $m8Prev);
        $d8Pot = $calcDiff($m8Pot, $m8PrevFull);

        $comparisonTable = [
            [
                'metric' => 'Ort. Günlük Konaklayan Kişi',
                'currentCutoff' => number_format($m1Curr, 0, ',', '.') . ' kişi',
                'previousCutoff' => number_format($m1Prev, 0, ',', '.') . ' kişi',
                'fark' => $d1['formatted'],
                'isPositive' => $d1['isPositive'],
                'previousTotal' => number_format($m1PrevFull, 0, ',', '.') . ' kişi',
                'currentPotential' => number_format($m1Pot, 0, ',', '.') . ' kişi',
                'potentialDiff' => $d1Pot['formatted'],
                'isPotentialPositive' => $d1Pot['isPositive'],
            ],
            [
                'metric' => 'Toplam Kişi-Gece',
                'currentCutoff' => number_format($m2Curr, 0, ',', '.'),
                'previousCutoff' => number_format($m2Prev, 0, ',', '.'),
                'fark' => $d2['formatted'],
                'isPositive' => $d2['isPositive'],
                'previousTotal' => number_format($m2PrevFull, 0, ',', '.'),
                'currentPotential' => number_format($m2Pot, 0, ',', '.'),
                'potentialDiff' => $d2Pot['formatted'],
                'isPotentialPositive' => $d2Pot['isPositive'],
            ],
            [
                'metric' => 'Giriş Yapan Kişi',
                'currentCutoff' => number_format($m3Curr, 0, ',', '.') . ' kişi',
                'previousCutoff' => number_format($m3Prev, 0, ',', '.') . ' kişi',
                'fark' => $d3['formatted'],
                'isPositive' => $d3['isPositive'],
                'previousTotal' => number_format($m3PrevFull, 0, ',', '.') . ' kişi',
                'currentPotential' => number_format($m3Pot, 0, ',', '.') . ' kişi',
                'potentialDiff' => $d3Pot['formatted'],
                'isPotentialPositive' => $d3Pot['isPositive'],
            ],
            [
                'metric' => 'Kesinleşen Pax',
                'currentCutoff' => number_format($m4Curr, 0, ',', '.') . ' kişi',
                'previousCutoff' => number_format($m4Prev, 0, ',', '.') . ' kişi',
                'fark' => $d4['formatted'],
                'isPositive' => $d4['isPositive'],
                'previousTotal' => number_format($m4PrevFull, 0, ',', '.') . ' kişi',
                'currentPotential' => number_format($m4Pot, 0, ',', '.') . ' kişi',
                'potentialDiff' => $d4Pot['formatted'],
                'isPotentialPositive' => $d4Pot['isPositive'],
            ],
            [
                'metric' => 'Ort. Grup Büyüklüğü',
                'currentCutoff' => number_format($m5Curr, 1, ',', '.') . ' kişi',
                'previousCutoff' => number_format($m5Prev, 1, ',', '.') . ' kişi',
                'fark' => $d5['formatted'],
                'isPositive' => $d5['isPositive'],
                'previousTotal' => number_format($m5PrevFull, 1, ',', '.') . ' kişi',
                'currentPotential' => number_format($m5Pot, 1, ',', '.') . ' kişi',
                'potentialDiff' => $d5Pot['formatted'],
                'isPotentialPositive' => $d5Pot['isPositive'],
            ],
            [
                'metric' => 'Kişi Başı Ciro (ort.)',
                'currentCutoff' => '₺' . number_format($m6Curr, 0, ',', '.'),
                'previousCutoff' => '₺' . number_format($m6Prev, 0, ',', '.'),
                'fark' => $d6['formatted'],
                'isPositive' => $d6['isPositive'],
                'previousTotal' => '₺' . number_format($m6PrevFull, 0, ',', '.'),
                'currentPotential' => '₺' . number_format($m6Pot, 0, ',', '.'),
                'potentialDiff' => $d6Pot['formatted'],
                'isPotentialPositive' => $d6Pot['isPositive'],
            ],
            [
                'metric' => 'Kişi Başı Kazanç (ort.)',
                'currentCutoff' => '₺' . number_format($m7Curr, 0, ',', '.'),
                'previousCutoff' => '₺' . number_format($m7Prev, 0, ',', '.'),
                'fark' => $d7['formatted'],
                'isPositive' => $d7['isPositive'],
                'previousTotal' => '₺' . number_format($m7PrevFull, 0, ',', '.'),
                'currentPotential' => '₺' . number_format($m7Pot, 0, ',', '.'),
                'potentialDiff' => $d7Pot['formatted'],
                'isPotentialPositive' => $d7Pot['isPositive'],
            ],
            [
                'metric' => 'Kesinleşen Ciro',
                'currentCutoff' => '₺' . number_format($m8Curr, 0, ',', '.'),
                'previousCutoff' => '₺' . number_format($m8Prev, 0, ',', '.'),
                'fark' => $d8['formatted'],
                'isPositive' => $d8['isPositive'],
                'previousTotal' => '₺' . number_format($m8PrevFull, 0, ',', '.'),
                'currentPotential' => '₺' . number_format($m8Pot, 0, ',', '.'),
                'potentialDiff' => $d8Pot['formatted'],
                'isPotentialPositive' => $d8Pot['isPositive'],
            ],
        ];

        // Kümülatif Pax Büyümesi Eğrisi (Prev, Current ve Potansiyel)
        $cumPaxPrev = 0;
        $cumPaxCurr = 0;
        $cumulativePaxChart = [];

        for ($d = 1; $d <= $numDays; $d++) {
            $cumPaxPrev += (int) $dailyPrevious[$d]['kesinlesenPax'];

            if ($d <= $cutoffDay) {
                $cumPaxCurr += (int) $dailyCurrent[$d]['kesinlesenPax'];
                $potPaxDay = $cumPaxCurr;
                $realPaxVal = $cumPaxCurr;
            } else {
                $prevAddition = (int) $dailyPrevious[$d]['kesinlesenPax'];
                $potAddition = (int) round($prevAddition * $paxMultiplier);
                $potPaxDay = ($cumulativePaxChart[$d - 2]['potentialCumulative'] ?? $cumPaxCurr) + $potAddition;
                $realPaxVal = null; // Cutoff sonrası reel veri null
            }

            $cumulativePaxChart[] = ($customRange !== null ? ['date' => $periodDays[$d]] : []) + [
                'day' => $d,
                'gun' => $d,
                'previousCumulative' => $cumPaxPrev,
                'currentCumulative' => $realPaxVal,
                'potentialCumulative' => $potPaxDay,
                'previousYear' => $prevYear,
                'currentYear' => $year,
            ];
        }

        $monthNames = [
            1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran',
            7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık',
        ];
        $monthTitle = $monthNames[$targetMonth] ?? 'Ay';

        $comparisonTitle = 'Geçmiş Yıl Kıyaslaması ve Ay Sonu Pax Potansiyeli';
        $comparisonPeriod = "{$monthTitle} {$prevYear} vs {$year}";
        $comparisonSubTitle = "1-{$cutoffDay} {$monthTitle} arası reel gerçekleşme oranı baz alınarak kalan günlerin projeksiyonu hesaplanmıştır";
        $comparisonNote = "Potansiyel Projeksiyon Formülü: {$year} yılı 1–{$cutoffDay}. gün reel pax verisine, {$prevYear} yılının kalan günleri bu yılın performans çarpanı (bu yıl ÷ geçen yıl aynı dönem) uygulanarak eklenmiştir.";
        $comparisonHeaders = [
            'metric' => 'Metrik',
            'currentCutoff' => "{$year} (1-{$cutoffDay})",
            'previousCutoff' => "{$prevYear} (1-{$cutoffDay})",
            'diff' => 'Fark',
            'previousTotal' => "{$prevYear} Ay Toplamı",
            'currentPotential' => "{$year} Ay Sonu Potansiyeli",
            'potentialDiff' => 'Potansiyel Fark',
        ];

        // Özel aralık: başlıklar tarih aralığı ile, "ay" yerine "dönem"
        if ($customRange !== null) {
            $currRangeLabel = $this->formatDateRangeLabel($customRange['start'], $customRange['end']);
            $prevRangeLabel = $this->formatDateRangeLabel($customRange['prevStart'], $customRange['prevEnd']);
            $currCutoffLabel = $this->formatDateRangeLabel($customRange['start'], $periodDays[$cutoffDay]);
            $prevCutoffLabel = $this->formatDateRangeLabel($customRange['prevStart'], $periodDaysPrevious[$cutoffDay]);

            $comparisonTitle = 'Geçmiş Yıl Kıyaslaması ve Dönem Sonu Pax Potansiyeli';
            $comparisonPeriod = "{$prevRangeLabel} vs {$currRangeLabel}";
            $comparisonSubTitle = "{$currCutoffLabel} arası reel gerçekleşme oranı baz alınarak dönemin kalan günlerinin projeksiyonu hesaplanmıştır";
            $comparisonNote = "Potansiyel Projeksiyon Formülü: {$currCutoffLabel} reel pax verisine, {$prevRangeLabel} döneminin kalan günleri bu dönemin performans çarpanı (bu dönem ÷ geçen yıl aynı dönem) uygulanarak eklenmiştir.";
            $comparisonHeaders['currentCutoff'] = $currCutoffLabel;
            $comparisonHeaders['previousCutoff'] = $prevCutoffLabel;
            $comparisonHeaders['previousTotal'] = "{$prevRangeLabel} Dönem Toplamı";
            $comparisonHeaders['currentPotential'] = "{$currRangeLabel} Dönem Sonu Potansiyeli";
        }

        $this->response->success([
            // 9 Özet Kart (Image 1)
            'cards' => $cards,

            // 4 Operasyonel Grafik (Image 2)
            'charts' => [
                'konaklayanMisafir' => $chartKonaklayan,
                'paxGrupBuyuklugu' => $chartPaxGrup,
                'kisiBasiCiroKazanc' => $chartKisiBasi,
                'haftalikMisafirYogunlugu' => $chartHaftalik,
            ],

            // Geçmiş Yıl Kıyaslaması ve Ay Sonu Pax Potansiyeli (Image 3)
            'comparison' => [
                'title' => $comparisonTitle,
                'period' => $comparisonPeriod,
                'subTitle' => $comparisonSubTitle,
                'cutoffDay' => $cutoffDay,
                'cutoffDate' => $customRange !== null ? $periodDays[$cutoffDay] : null,
                'numDays' => $numDays,
                'paxMultiplier' => round($paxMultiplier, 2),
                'note' => $comparisonNote,
                'headers' => $comparisonHeaders,
                'table' => $comparisonTable,
                'cumulativePax' => $cumulativePaxChart,
            ],

            // Aktif Filtre Bilgisi
            'activeFilters' => [
                'year' => $year,
                'previousYear' => $prevYear,
                'months' => $months,
                'villas' => $villaIds,
                'site' => $siteId,
                'chartMonth' => $targetMonth,
                'chartDays' => $numDays,
                'cutoffDay' => $cutoffDay,
                'dateType' => $dateTypeStr,
                'dateField' => $dateTypeStr,
                'periodType' => $customRange !== null ? 'custom' : 'month',
                'startDate' => $customRange['start'] ?? null,
                'endDate' => $customRange['end'] ?? null,
                'previousStartDate' => $customRange['prevStart'] ?? null,
                'previousEndDate' => $customRange['prevEnd'] ?? null,
            ],
        ]);
    }

    /**
     * Takvim görünüm raporlama: günlük giriş, çıkış, konaklayan, ciro, kazanç ve tahsilat matrisi ile onaylanan rezervasyon detayları.
     *
     * @Get("calendar")
     * @query site int Site kimliği (varsayılan 1)
     * @query year int Raporlama yılı (varsayılan cari yıl)
     * @query months string|array Ay veya aylar listesi (1-12, örn. 2,3 veya 'all'. Boş ise tüm yıl / 1-12)
     * @query villas string|array Villa ID'leri (virgülle ayrılmış veya 'all')
     * @query sqlx string Ham SQL çıktısı modu ('json', 'raw', 'template')
     */
    public function calendar(): void
    {
        $pdo = $this->db->pdo();
        $siteId = $this->siteId();

        $year = (int) ($this->request->query('year')
            ?? $this->request->input('year')
            ?? $this->request->query('yil')
            ?? $this->request->input('yil')
            ?? date('Y'));
        if ($year < 2000 || $year > 2100) {
            $year = (int) date('Y');
        }

        $monthsRaw = $this->request->query('months')
            ?? $this->request->input('months')
            ?? $this->request->query('month')
            ?? $this->request->input('month')
            ?? $this->request->query('ay')
            ?? $this->request->input('ay');
        $months = $this->parseIntList($monthsRaw);
        if ($months === []) {
            $months = range(1, 12);
        }
        sort($months);

        $villasRaw = $this->request->query('villas')
            ?? $this->request->input('villas')
            ?? $this->request->query('emlak')
            ?? $this->request->input('emlak')
            ?? $this->request->query('villa_ids')
            ?? $this->request->input('villa_ids')
            ?? $this->request->query('villa')
            ?? $this->request->input('villa');
        $villaIds = $this->parseIntList($villasRaw);

        $dateTypeRaw = $this->request->query('date_type')
            ?? $this->request->input('date_type')
            ?? $this->request->query('dateType')
            ?? $this->request->input('dateType')
            ?? $this->request->query('date_field')
            ?? $this->request->input('date_field')
            ?? $this->request->query('tarih_tipi')
            ?? $this->request->input('tarih_tipi');
        $isRezTarihi = $this->isRezTarihi($dateTypeRaw);
        $dateTypeStr = $isRezTarihi ? 'rez_tarihi' : 'islem_tarihi';

        $calDateExpr = $isRezTarihi
            ? "COALESCE(TRY_CONVERT(date, k.rez_tarihi, 104), TRY_CONVERT(date, k.rez_tarihi, 103), TRY_CONVERT(date, k.rez_tarihi, 120), TRY_CONVERT(date, k.rez_tarihi))"
            : "COALESCE(TRY_CONVERT(date, k.islem_tarihi, 104), TRY_CONVERT(date, k.islem_tarihi, 103), TRY_CONVERT(date, k.islem_tarihi, 120), TRY_CONVERT(date, k.islem_tarihi))";

        $monthShortNames = [
            1 => 'OCA', 2 => 'ŞUB', 3 => 'MAR', 4 => 'NİS', 5 => 'MAY', 6 => 'HAZ',
            7 => 'TEM', 8 => 'AĞU', 9 => 'EYL', 10 => 'EKİ', 11 => 'KAS', 12 => 'ARA',
        ];
        $monthFullNames = [
            1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran',
            7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık',
        ];
        $monthUpperNames = [
            1 => 'OCAK', 2 => 'ŞUBAT', 3 => 'MART', 4 => 'NİSAN', 5 => 'MAYIS', 6 => 'HAZİRAN',
            7 => 'TEMMUZ', 8 => 'AĞUSTOS', 9 => 'EYLÜL', 10 => 'EKİM', 11 => 'KASIM', 12 => 'ARALIK',
        ];
        $weekdayNames = [
            1 => 'Pzt', 2 => 'Sal', 3 => 'Çar', 4 => 'Per', 5 => 'Cum', 6 => 'Cmt', 7 => 'Pzr',
        ];

        // Takvim günlerini oluştur
        $calendarDays = [];
        $colIndex = 1;
        $minDate = null;
        $maxDate = null;

        foreach ($months as $m) {
            $numDaysInMonth = (int) date('t', strtotime(sprintf('%04d-%02d-01', $year, $m)));
            for ($d = 1; $d <= $numDaysInMonth; $d++) {
                $dateStr = sprintf('%04d-%02d-%02d', $year, $m, $d);
                $ts = strtotime($dateStr);
                $w = (int) date('N', $ts); // 1 (Pzt) .. 7 (Pzr)

                if ($minDate === null || $dateStr < $minDate) {
                    $minDate = $dateStr;
                }
                if ($maxDate === null || $dateStr > $maxDate) {
                    $maxDate = $dateStr;
                }

                $calendarDays[$dateStr] = [
                    'index' => $colIndex++,
                    'date' => $dateStr,
                    'day' => $d,
                    'month' => $m,
                    'monthShort' => $monthShortNames[$m] ?? '',
                    'monthName' => $monthFullNames[$m] ?? '',
                    'dayOfWeek' => $weekdayNames[$w] ?? '',
                    'dayOfWeekIndex' => $w,
                    'isWeekend' => ($w >= 6),

                    // Metrikler (Görseldeki 16 satır ile birebir aynı)
                    'gunlukGirisler' => 0,
                    'gunlukCikislar' => 0,
                    'gunlukKonaklayan' => 0,
                    'toplamTalep' => 0,
                    'kesinlesenSayisi' => 0,
                    'kesinlesenPax' => 0,
                    'kesinlesenCiro' => 0.0,
                    'kesinlesenKazanc' => 0.0,
                    'ortSatisBedeli' => 0.0,
                    'ortKazancTutari' => 0.0,
                    'ortKazancOrani' => 0.0,
                    'tamamlananRezervasyon' => 0,
                    'gunlukTahsilat' => 0.0,
                    'krediKartiTahsilat' => 0.0,
                    'bankaTahsilat' => 0.0,
                    'westernTahsilat' => 0.0,

                    // Günlük onaylanan rezervasyon listesi
                    'reservations' => [],
                ];
            }
        }

        if ($minDate === null) {
            $minDate = sprintf('%04d-01-01', $year);
            $maxDate = sprintf('%04d-12-31', $year);
        }

        $monthPlaceholders = [];
        $baseParams = [':cal_year' => $year];
        foreach ($months as $idx => $m) {
            $ph = ':cal_m_' . $idx;
            $monthPlaceholders[] = $ph;
            $baseParams[$ph] = $m;
        }
        $monthInSql = implode(',', $monthPlaceholders);

        $villaWhereK = '';
        $villaWhereH = '';
        $villaParams = [];
        if ($villaIds !== []) {
            $vPhs = [];
            foreach ($villaIds as $idx => $vid) {
                $ph = ':cal_v_' . $idx;
                $vPhs[] = $ph;
                $villaParams[$ph] = $vid;
            }
            $vIn = implode(',', $vPhs);
            $villaWhereK = ' AND k.evid IN (' . $vIn . ')';
            $villaWhereH = ' AND h.id IN (' . $vIn . ')';
        }

        // 1. tableQuery (Satış, Ciro, Kazanç ve Talep metrikleri)
        $sql1 = "
            SELECT
                DAY({$calDateExpr}) AS rDateDay,
                MONTH({$calDateExpr}) AS rDateMonth,
                YEAR({$calDateExpr}) AS rDateYear,
                COUNT(k.id) AS RezAdet,
                SUM(CASE WHEN d.[Durum] = 3 THEN 1 ELSE 0 END) AS KesinRez,
                SUM(CASE WHEN d.[Durum] = 3 THEN 0 + ISNULL(TRY_CONVERT(int, k.yetiskin), 0) + ISNULL(TRY_CONVERT(int, k.cocuk), 0) ELSE 0 END) AS KesinPax,
                SUM(CASE WHEN d.[Durum] = 3 THEN ISNULL(TRY_CONVERT(float, ko.toplam_tutar), 0) * ISNULL(TRY_CONVERT(float, ko.kur), 1) ELSE 0 END) AS KesinCiro,
                SUM(CASE WHEN d.[Durum] = 3 THEN ISNULL(TRY_CONVERT(float, ko.kazanc_tutari), 0) * ISNULL(TRY_CONVERT(float, ko.kur), 1) ELSE 0 END) AS KesinKar
            FROM dbo.kayitlar k
            INNER JOIN dbo.dolu d ON d.kayitid = k.id
            INNER JOIN dbo.kayitlar_odeme ko ON ko.kayitid = k.id
            INNER JOIN dbo.homes h ON h.id = k.evid
            WHERE YEAR({$calDateExpr}) = :cal_year
              AND MONTH({$calDateExpr}) IN ({$monthInSql})
              {$villaWhereH}
            GROUP BY YEAR({$calDateExpr}), MONTH({$calDateExpr}), DAY({$calDateExpr})
            ORDER BY YEAR({$calDateExpr}) ASC, MONTH({$calDateExpr}) ASC, DAY({$calDateExpr}) ASC
        ";

        // 2. table5Rapor (Günlük Girişler: rez_tarihi)
        $sql5 = "
            SELECT
                DAY(k.rez_tarihi) AS rDateDay,
                MONTH(k.rez_tarihi) AS rDateMonth,
                YEAR(k.rez_tarihi) AS rDateYear,
                COUNT(k.id) AS rezAdet
            FROM dbo.kayitlar k
            INNER JOIN dbo.dolu d ON d.kayitid = k.id
            WHERE d.[Durum] = 3
              AND YEAR(k.rez_tarihi) = :cal_year
              AND MONTH(k.rez_tarihi) IN ({$monthInSql})
              {$villaWhereK}
            GROUP BY YEAR(k.rez_tarihi), MONTH(k.rez_tarihi), DAY(k.rez_tarihi)
        ";

        // 3. table6Rapor (Günlük Çıkışlar: gelecek_tarih)
        $sql6 = "
            SELECT
                DAY(k.gelecek_tarih) AS rDateDay,
                MONTH(k.gelecek_tarih) AS rDateMonth,
                YEAR(k.gelecek_tarih) AS rDateYear,
                COUNT(k.id) AS rezAdet
            FROM dbo.kayitlar k
            INNER JOIN dbo.dolu d ON d.kayitid = k.id
            WHERE d.[Durum] = 3
              AND YEAR(k.gelecek_tarih) = :cal_year
              AND MONTH(k.gelecek_tarih) IN ({$monthInSql})
              {$villaWhereK}
            GROUP BY YEAR(k.gelecek_tarih), MONTH(k.gelecek_tarih), DAY(k.gelecek_tarih)
        ";

        // 4. table7Rapor (Günlük Konaklayan: tarih rez_tarihi ile gelecek_tarih arasında olanlar)
        $sql7 = "
            SELECT
                k.id,
                CONVERT(varchar(10), COALESCE(TRY_CONVERT(date, k.rez_tarihi), TRY_CONVERT(date, k.rez_tarihi, 120), TRY_CONVERT(date, k.rez_tarihi, 104), TRY_CONVERT(date, k.rez_tarihi, 103)), 23) AS rez_date,
                CONVERT(varchar(10), COALESCE(TRY_CONVERT(date, k.gelecek_tarih, 103), TRY_CONVERT(date, k.gelecek_tarih, 104), TRY_CONVERT(date, k.gelecek_tarih, 120), TRY_CONVERT(date, k.gelecek_tarih)), 23) AS gelecek_date
            FROM dbo.kayitlar k
            INNER JOIN dbo.dolu d ON d.kayitid = k.id
            WHERE d.[Durum] = 3
              AND COALESCE(TRY_CONVERT(date, k.rez_tarihi), TRY_CONVERT(date, k.rez_tarihi, 120), TRY_CONVERT(date, k.rez_tarihi, 104), TRY_CONVERT(date, k.rez_tarihi, 103)) <= :cal_maxDate
              AND COALESCE(TRY_CONVERT(date, k.gelecek_tarih, 103), TRY_CONVERT(date, k.gelecek_tarih, 104), TRY_CONVERT(date, k.gelecek_tarih, 120), TRY_CONVERT(date, k.gelecek_tarih)) >= :cal_minDate
              {$villaWhereK}
        ";

        // 5. table4Rapor (Günlük Tamamlanan Rezervasyon: islem_tarihi)
        $sql4 = "
            SELECT
                DAY(k.islem_tarihi) AS rDateDay,
                MONTH(k.islem_tarihi) AS rDateMonth,
                YEAR(k.islem_tarihi) AS rDateYear,
                COUNT(k.id) AS rezAdet
            FROM dbo.kayitlar k
            INNER JOIN dbo.dolu d ON d.kayitid = k.id
            WHERE d.[Durum] = 3
              AND YEAR(k.islem_tarihi) = :cal_year
              AND MONTH(k.islem_tarihi) IN ({$monthInSql})
              {$villaWhereK}
            GROUP BY YEAR(k.islem_tarihi), MONTH(k.islem_tarihi), DAY(k.islem_tarihi)
        ";

        // 6. table2Rapor (Günlük Tahsilat, KK, Banka, Western: onaylanmaTarihi)
        $onayDateCase = "(CASE WHEN CHARINDEX('-', k.onaylanmaTarihi) > 0 THEN TRY_CONVERT(date, k.onaylanmaTarihi, 102) ELSE TRY_CONVERT(date, k.onaylanmaTarihi, 103) END)";
        $sql2 = "
            SELECT
                DAY({$onayDateCase}) AS rDateDay,
                MONTH({$onayDateCase}) AS rDateMonth,
                YEAR({$onayDateCase}) AS rDateYear,
                SUM(CASE WHEN d.[Durum] = 3 THEN ISNULL(TRY_CONVERT(float, ko.on_odeme), 0) * ISNULL(TRY_CONVERT(float, ko.kur), 1) ELSE 0 END) AS Tahsilat,
                SUM(CASE WHEN d.[Durum] = 3 AND k.odeme = 1 THEN ISNULL(TRY_CONVERT(float, ko.on_odeme), 0) * ISNULL(TRY_CONVERT(float, ko.kur), 1) ELSE 0 END) AS TahsilatKK,
                SUM(CASE WHEN d.[Durum] = 3 AND NOT k.odeme IN (1, 3) THEN ISNULL(TRY_CONVERT(float, ko.on_odeme), 0) * ISNULL(TRY_CONVERT(float, ko.kur), 1) ELSE 0 END) AS TahsilatHV,
                SUM(CASE WHEN d.[Durum] = 3 AND k.odeme = 3 THEN ISNULL(TRY_CONVERT(float, ko.on_odeme), 0) * ISNULL(TRY_CONVERT(float, ko.kur), 1) ELSE 0 END) AS TahsilatHW
            FROM dbo.kayitlar k
            INNER JOIN dbo.dolu d ON d.kayitid = k.id
            INNER JOIN dbo.kayitlar_odeme ko ON ko.kayitid = k.id
            INNER JOIN dbo.homes h ON h.id = k.evid
            WHERE d.[Durum] = 3
              AND NOT ISNULL(k.onaylanmaTarihi, '') = ''
              AND YEAR({$onayDateCase}) = :cal_year
              AND MONTH({$onayDateCase}) IN ({$monthInSql})
              {$villaWhereH}
            GROUP BY
                YEAR({$onayDateCase}),
                MONTH({$onayDateCase}),
                DAY({$onayDateCase})
        ";

        // 7. Onaylanan Rezervasyonlar Detay Listesi (Modal / drawer için)
        $sqlRes = "
            SELECT
                k.id,
                k.evid,
                ISNULL(" . $this->homeTitleSql('h', 'h.baslik') . ", k.adi) AS villa_adi,
                CONVERT(varchar(10), COALESCE(TRY_CONVERT(date, k.rez_tarihi), TRY_CONVERT(date, k.rez_tarihi, 120), TRY_CONVERT(date, k.rez_tarihi, 104), TRY_CONVERT(date, k.rez_tarihi, 103)), 23) AS giris_tarihi,
                CONVERT(varchar(10), COALESCE(TRY_CONVERT(date, k.gelecek_tarih, 103), TRY_CONVERT(date, k.gelecek_tarih, 104), TRY_CONVERT(date, k.gelecek_tarih, 120), TRY_CONVERT(date, k.gelecek_tarih)), 23) AS cikis_tarihi,
                CONVERT(varchar(10), COALESCE(TRY_CONVERT(date, k.islem_tarihi), TRY_CONVERT(date, k.islem_tarihi, 120), TRY_CONVERT(date, k.islem_tarihi, 104), TRY_CONVERT(date, k.islem_tarihi, 103)), 23) AS islem_tarihi,
                CONVERT(varchar(10), COALESCE(TRY_CONVERT(date, {$onayDateCase}), TRY_CONVERT(date, k.onaylanmaTarihi, 104), TRY_CONVERT(date, k.onaylanmaTarihi)), 23) AS onaylanma_tarihi,
                CONVERT(varchar(10), COALESCE(TRY_CONVERT(date, k.islem_tarihi), TRY_CONVERT(date, k.islem_tarihi, 120), TRY_CONVERT(date, k.islem_tarihi, 104), TRY_CONVERT(date, k.islem_tarihi, 103)), 23) AS son_guncelleme_tarihi,
                ISNULL(TRY_CONVERT(int, d.[Durum]), 0) AS kayit_durum,
                ISNULL(TRY_CONVERT(int, k.odeme), 0) AS odeme_sekli,
                ISNULL(TRY_CONVERT(int, k.yetiskin), 0) AS yetiskin,
                ISNULL(TRY_CONVERT(int, k.cocuk), 0) AS cocuk,
                ISNULL(TRY_CONVERT(float, ko.toplam_tutar), 0) * ISNULL(TRY_CONVERT(float, ko.kur), 1) AS ciro,
                ISNULL(TRY_CONVERT(float, ko.on_odeme), 0) * ISNULL(TRY_CONVERT(float, ko.kur), 1) AS on_odeme,
                ISNULL(TRY_CONVERT(float, ko.kazanc_tutari), 0) * ISNULL(TRY_CONVERT(float, ko.kur), 1) AS kazanc
            FROM dbo.kayitlar k
            INNER JOIN dbo.dolu d ON d.kayitid = k.id
            INNER JOIN dbo.kayitlar_odeme ko ON ko.kayitid = k.id
            INNER JOIN dbo.homes h ON h.id = k.evid
            WHERE d.[Durum] = 3
              AND YEAR({$calDateExpr}) = :cal_year
              AND MONTH({$calDateExpr}) IN ({$monthInSql})
              {$villaWhereH}
            ORDER BY {$calDateExpr} ASC
        ";

        // sqlx parametresi gönderildiyse ham SQL dön
        if ($this->request->query('sqlx') !== null || isset($_GET['sqlx'])) {
            $queries = [
                'tableQuery' => trim($sql1),
                'table5Rapor' => trim($sql5),
                'table6Rapor' => trim($sql6),
                'table7Rapor' => trim($sql7),
                'table4Rapor' => trim($sql4),
                'table2Rapor' => trim($sql2),
                'reservations' => trim($sqlRes),
            ];
            $this->response->success([
                'queries' => $queries,
                'params' => array_merge($baseParams, $villaParams),
            ]);
            return;
        }

        // 1. tableQuery çalıştır
        $stmt1 = $pdo->prepare($sql1);
        foreach (array_merge($baseParams, $villaParams) as $k => $v) {
            $stmt1->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt1->execute();
        $rows1 = $stmt1->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows1 as $r) {
            $dStr = sprintf('%04d-%02d-%02d', (int) $r['rDateYear'], (int) $r['rDateMonth'], (int) $r['rDateDay']);
            if (isset($calendarDays[$dStr])) {
                $calendarDays[$dStr]['toplamTalep'] = (int) $r['RezAdet'];
                $calendarDays[$dStr]['kesinlesenSayisi'] = (int) $r['KesinRez'];
                $calendarDays[$dStr]['kesinlesenPax'] = (int) $r['KesinPax'];
                $calendarDays[$dStr]['kesinlesenCiro'] = round((float) $r['KesinCiro'], 2);
                $calendarDays[$dStr]['kesinlesenKazanc'] = round((float) $r['KesinKar'], 2);
            }
        }

        // 2. table5Rapor (Girişler) çalıştır
        $stmt5 = $pdo->prepare($sql5);
        foreach (array_merge($baseParams, $villaParams) as $k => $v) {
            $stmt5->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt5->execute();
        $rows5 = $stmt5->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows5 as $r) {
            $dStr = sprintf('%04d-%02d-%02d', (int) $r['rDateYear'], (int) $r['rDateMonth'], (int) $r['rDateDay']);
            if (isset($calendarDays[$dStr])) {
                $calendarDays[$dStr]['gunlukGirisler'] = (int) $r['rezAdet'];
            }
        }

        // 3. table6Rapor (Çıkışlar) çalıştır
        $stmt6 = $pdo->prepare($sql6);
        foreach (array_merge($baseParams, $villaParams) as $k => $v) {
            $stmt6->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt6->execute();
        $rows6 = $stmt6->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows6 as $r) {
            $dStr = sprintf('%04d-%02d-%02d', (int) $r['rDateYear'], (int) $r['rDateMonth'], (int) $r['rDateDay']);
            if (isset($calendarDays[$dStr])) {
                $calendarDays[$dStr]['gunlukCikislar'] = (int) $r['rezAdet'];
            }
        }

        // 4. table7Rapor (Konaklayan) çalıştır
        $stmt7 = $pdo->prepare($sql7);
        $params7 = array_merge($villaParams, [
            ':cal_minDate' => $minDate,
            ':cal_maxDate' => $maxDate,
        ]);
        foreach ($params7 as $k => $v) {
            $stmt7->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt7->execute();
        $rows7 = $stmt7->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows7 as $r) {
            $g = (string) ($r['rez_date'] ?? '');
            $c = (string) ($r['gelecek_date'] ?? '');
            if ($g !== '' && $c !== '') {
                foreach ($calendarDays as $dStr => &$dRef) {
                    if ($dStr >= $g && $dStr <= $c) {
                        $dRef['gunlukKonaklayan'] += 1;
                    }
                }
                unset($dRef);
            }
        }

        // 5. table4Rapor (Tamamlanan) çalıştır
        $stmt4 = $pdo->prepare($sql4);
        foreach (array_merge($baseParams, $villaParams) as $k => $v) {
            $stmt4->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt4->execute();
        $rows4 = $stmt4->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows4 as $r) {
            $dStr = sprintf('%04d-%02d-%02d', (int) $r['rDateYear'], (int) $r['rDateMonth'], (int) $r['rDateDay']);
            if (isset($calendarDays[$dStr])) {
                $calendarDays[$dStr]['tamamlananRezervasyon'] = (int) $r['rezAdet'];
            }
        }

        // 6. table2Rapor (Tahsilat) çalıştır
        $stmt2 = $pdo->prepare($sql2);
        foreach (array_merge($baseParams, $villaParams) as $k => $v) {
            $stmt2->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt2->execute();
        $rows2 = $stmt2->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows2 as $r) {
            $dStr = sprintf('%04d-%02d-%02d', (int) $r['rDateYear'], (int) $r['rDateMonth'], (int) $r['rDateDay']);
            if (isset($calendarDays[$dStr])) {
                $calendarDays[$dStr]['gunlukTahsilat'] = round((float) $r['Tahsilat'], 2);
                $calendarDays[$dStr]['krediKartiTahsilat'] = round((float) $r['TahsilatKK'], 2);
                $calendarDays[$dStr]['bankaTahsilat'] = round((float) $r['TahsilatHV'], 2);
                $calendarDays[$dStr]['westernTahsilat'] = round((float) $r['TahsilatHW'], 2);
            }
        }

        // 7. Onaylanan Rezervasyonlar Detay Listesi
        $stmtRes = $pdo->prepare($sqlRes);
        foreach (array_merge($baseParams, $villaParams) as $k => $v) {
            $stmtRes->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmtRes->execute();
        $rowsRes = $stmtRes->fetchAll(PDO::FETCH_ASSOC);
        $allApprovedReservations = [];

        foreach ($rowsRes as $r) {
            $ciro = (float) $r['ciro'];
            $kar = (float) $r['kazanc'];
            $onOdeme = (float) $r['on_odeme'];
            $adults = (int) $r['yetiskin'];
            $children = (int) $r['cocuk'];
            $pax = ($adults + $children > 0) ? ($adults + $children) : 1;
            $odeme = (int) $r['odeme_sekli'];
            $odemeKanalName = ($odeme === 1 ? 'Kredi Kartı' : ($odeme === 3 ? 'Western Union' : 'Banka Havalesi'));
            $islemDate = (string) ($r['islem_tarihi'] ?? '');

            $resItem = [
                'id' => (int) $r['id'],
                'rezNo' => (string) $r['id'],
                'villaId' => (int) $r['evid'],
                'villaName' => (string) $r['villa_adi'],
                'girisTarihi' => (string) ($r['giris_tarihi'] ?? ''),
                'cikisTarihi' => (string) ($r['cikis_tarihi'] ?? ''),
                'islemTarihi' => $islemDate,
                'onaylanmaTarihi' => (string) ($r['onaylanma_tarihi'] ?? ''),
                'sonDurumGuncelleme' => (string) ($r['son_guncelleme_tarihi'] ?? ''),
                'pax' => $pax,
                'ciro' => round($ciro, 2),
                'ciroFormatted' => '₺' . number_format($ciro, 2, ',', '.'),
                'kazanc' => round($kar, 2),
                'kazancFormatted' => '₺' . number_format($kar, 2, ',', '.'),
                'kazancOrani' => $ciro > 0 ? round(($kar / $ciro) * 100, 2) : 0.0,
                'odemeSekli' => $odeme,
                'odemeKanal' => $odemeKanalName,
                'tahsilat' => round($onOdeme, 2),
                'tahsilatFormatted' => '₺' . number_format($onOdeme, 2, ',', '.'),
            ];

            $allApprovedReservations[] = $resItem;
            $calendarTargetDate = $isRezTarihi ? ($r['giris_tarihi'] ?? '') : $islemDate;
            if ($calendarTargetDate !== '' && isset($calendarDays[$calendarTargetDate])) {
                $calendarDays[$calendarTargetDate]['reservations'][] = $resItem;
            }
        }

        // Günlük ortalamaları ve toplamları hesapla (ASP formülleri)
        $totalCiro = 0.0;
        $totalKazanc = 0.0;
        $totalTahsilat = 0.0;
        $totalPax = 0;
        $totalKesinlesen = 0;
        $totalTalep = 0;
        $totalGiris = 0;
        $totalCikis = 0;
        $totalKonaklayan = 0;
        $totalTamamlanan = 0;
        $totalKrediKarti = 0.0;
        $totalBanka = 0.0;
        $totalWestern = 0.0;

        foreach ($calendarDays as &$dRef) {
            $cnt = $dRef['kesinlesenSayisi'];
            $c = $dRef['kesinlesenCiro'];
            $k = $dRef['kesinlesenKazanc'];

            if ($cnt > 0) {
                $dRef['ortSatisBedeli'] = round($c / $cnt, 2);
                $dRef['ortKazancTutari'] = round($k / $cnt, 2);
            } else {
                $dRef['ortSatisBedeli'] = 0.0;
                $dRef['ortKazancTutari'] = 0.0;
            }

            if ($c > 0) {
                $dRef['ortKazancOrani'] = round(($k / $c) * 100, 2);
            } else {
                $dRef['ortKazancOrani'] = 0.0;
            }

            $totalCiro += $c;
            $totalKazanc += $k;
            $totalTahsilat += $dRef['gunlukTahsilat'];
            $totalPax += $dRef['kesinlesenPax'];
            $totalKesinlesen += $cnt;
            $totalTalep += $dRef['toplamTalep'];
            $totalGiris += $dRef['gunlukGirisler'];
            $totalCikis += $dRef['gunlukCikislar'];
            $totalKonaklayan += $dRef['gunlukKonaklayan'];
            $totalTamamlanan += $dRef['tamamlananRezervasyon'];
            $totalKrediKarti += $dRef['krediKartiTahsilat'];
            $totalBanka += $dRef['bankaTahsilat'];
            $totalWestern += $dRef['westernTahsilat'];
        }
        unset($dRef);

        // Görseldeki 16 Matris Satırının Birebir Tanımları
        $matrixDefs = [
            [
                'key' => 'gunlukGirisler',
                'label' => 'Günlük Girişler',
                'type' => 'count',
                'total' => $totalGiris,
                'totalFormatted' => (string) $totalGiris,
            ],
            [
                'key' => 'gunlukCikislar',
                'label' => 'Günlük Çıkışlar',
                'type' => 'count',
                'total' => $totalCikis,
                'totalFormatted' => (string) $totalCikis,
            ],
            [
                'key' => 'gunlukKonaklayan',
                'label' => 'Günlük Konaklayan',
                'type' => 'count',
                'total' => $totalKonaklayan,
                'totalFormatted' => (string) $totalKonaklayan,
            ],
            [
                'key' => 'toplamTalep',
                'label' => 'Toplam Rezervasyon Talebi',
                'type' => 'count',
                'total' => $totalTalep,
                'totalFormatted' => (string) $totalTalep,
            ],
            [
                'key' => 'kesinlesenSayisi',
                'label' => 'Toplam Kesinleşen Rezervasyon Sayısı',
                'type' => 'count',
                'total' => $totalKesinlesen,
                'totalFormatted' => (string) $totalKesinlesen,
            ],
            [
                'key' => 'kesinlesenPax',
                'label' => 'Toplam Kesinleşen Rezervasyon Pax',
                'type' => 'count',
                'total' => $totalPax,
                'totalFormatted' => (string) $totalPax,
            ],
            [
                'key' => 'kesinlesenCiro',
                'label' => 'Toplam Rezervasyon Kesinleşen Ciro',
                'type' => 'currency',
                'total' => round($totalCiro, 2),
                'totalFormatted' => '₺' . number_format($totalCiro, 2, ',', '.'),
            ],
            [
                'key' => 'kesinlesenKazanc',
                'label' => 'Toplam Kesinleşen Kazanç',
                'type' => 'currency',
                'total' => round($totalKazanc, 2),
                'totalFormatted' => '₺' . number_format($totalKazanc, 2, ',', '.'),
            ],
            [
                'key' => 'ortSatisBedeli',
                'label' => 'Ortalama Rezervasyon Satış Bedeli',
                'type' => 'currency',
                'total' => $totalKesinlesen > 0 ? round($totalCiro / $totalKesinlesen, 2) : 0.0,
                'totalFormatted' => $totalKesinlesen > 0 ? ('₺' . number_format($totalCiro / $totalKesinlesen, 2, ',', '.')) : '',
            ],
            [
                'key' => 'ortKazancTutari',
                'label' => 'Ortalama Kazanç Tutarı',
                'type' => 'currency',
                'total' => $totalKesinlesen > 0 ? round($totalKazanc / $totalKesinlesen, 2) : 0.0,
                'totalFormatted' => $totalKesinlesen > 0 ? ('₺' . number_format($totalKazanc / $totalKesinlesen, 2, ',', '.')) : '',
            ],
            [
                'key' => 'ortKazancOrani',
                'label' => 'Ortalama Kazanç Oranı',
                'type' => 'percent',
                'total' => $totalCiro > 0 ? round(($totalKazanc / $totalCiro) * 100, 2) : 0.0,
                'totalFormatted' => $totalCiro > 0 ? (number_format(($totalKazanc / $totalCiro) * 100, 2, '.', '') . '%') : '',
            ],
            [
                'key' => 'tamamlananRezervasyon',
                'label' => 'Günlük Tamamlanan Rezervasyon',
                'type' => 'count',
                'total' => $totalTamamlanan,
                'totalFormatted' => (string) $totalTamamlanan,
            ],
            [
                'key' => 'gunlukTahsilat',
                'label' => 'Günlük Tahsilat',
                'type' => 'currency',
                'total' => round($totalTahsilat, 2),
                'totalFormatted' => '₺' . number_format($totalTahsilat, 2, ',', '.'),
            ],
            [
                'key' => 'krediKartiTahsilat',
                'label' => 'Günlük Kredi Kartı Tahsilat',
                'type' => 'currency',
                'total' => round($totalKrediKarti, 2),
                'totalFormatted' => '₺' . number_format($totalKrediKarti, 2, ',', '.'),
            ],
            [
                'key' => 'bankaTahsilat',
                'label' => 'Günlük Banka Tahsilatı',
                'type' => 'currency',
                'total' => round($totalBanka, 2),
                'totalFormatted' => '₺' . number_format($totalBanka, 2, ',', '.'),
            ],
            [
                'key' => 'westernTahsilat',
                'label' => 'Günlük Western Tahsilatı',
                'type' => 'currency',
                'total' => round($totalWestern, 2),
                'totalFormatted' => '₺' . number_format($totalWestern, 2, ',', '.'),
            ],
        ];

        $matrixRows = [];
        foreach ($matrixDefs as $def) {
            $rowKey = $def['key'];
            $rowType = $def['type'];
            $vals = [];
            $formattedVals = [];

            foreach ($calendarDays as $dStr => $dData) {
                $rawVal = $dData[$rowKey] ?? 0;
                $vals[$dStr] = $rawVal;

                if ($rowType === 'currency') {
                    $formattedVals[$dStr] = (abs((float) $rawVal) > 0.001) ? ('₺' . number_format((float) $rawVal, 2, ',', '.')) : '';
                } elseif ($rowType === 'percent') {
                    $formattedVals[$dStr] = (abs((float) $rawVal) > 0.001) ? (number_format((float) $rawVal, 2, '.', '') . '%') : '';
                } else {
                    $formattedVals[$dStr] = ((int) $rawVal > 0) ? (string) $rawVal : '';
                }
            }

            $matrixRows[] = [
                'key' => $rowKey,
                'label' => $def['label'],
                'type' => $rowType,
                'total' => $def['total'],
                'totalFormatted' => $def['totalFormatted'],
                'values' => $vals,
                'formattedValues' => $formattedVals,
            ];
        }

        $columns = [];
        foreach ($calendarDays as $dData) {
            $columns[] = [
                'index' => $dData['index'],
                'date' => $dData['date'],
                'day' => $dData['day'],
                'month' => $dData['month'],
                'monthShort' => $dData['monthShort'],
                'monthName' => $dData['monthName'],
                'dayOfWeek' => $dData['dayOfWeek'],
                'dayOfWeekIndex' => $dData['dayOfWeekIndex'],
                'isWeekend' => $dData['isWeekend'],
            ];
        }

        if (count($months) === 12) {
            $periodTitle = 'TÜM YIL (' . count($calendarDays) . ' GÜN) ' . $year . ' Matrisi';
        } else {
            $monthTitleParts = array_map(function ($m) use ($monthUpperNames) {
                return $monthUpperNames[$m] ?? '';
            }, $months);
            $periodTitle = implode(', ', array_filter($monthTitleParts)) . ' (' . count($calendarDays) . ' GÜN) ' . $year . ' Matrisi';
        }

        $this->response->success([
            'title' => 'Takvim Görünüm Raporlama',
            'periodTitle' => $periodTitle,
            'columns' => $columns,
            'matrix' => $matrixRows,
            'daily' => array_values($calendarDays),
            'reservations' => $allApprovedReservations,
            'summary' => [
                'totalDays' => count($calendarDays),
                'totalApprovedReservations' => count($allApprovedReservations),
                'totalCiro' => round($totalCiro, 2),
                'totalCiroFormatted' => '₺' . number_format($totalCiro, 2, ',', '.'),
                'totalKazanc' => round($totalKazanc, 2),
                'totalKazancFormatted' => '₺' . number_format($totalKazanc, 2, ',', '.'),
                'totalTahsilat' => round($totalTahsilat, 2),
                'totalTahsilatFormatted' => '₺' . number_format($totalTahsilat, 2, ',', '.'),
                'totalPax' => $totalPax,
                'avgDailyStaying' => count($calendarDays) > 0 ? round($totalKonaklayan / count($calendarDays), 1) : 0.0,
            ],
            'activeFilters' => [
                'year' => $year,
                'months' => $months,
                'villas' => $villaIds,
                'site' => $siteId,
                'minDate' => $minDate,
                'maxDate' => $maxDate,
                'totalDays' => count($calendarDays),
                'dateType' => $dateTypeStr,
                'dateField' => $dateTypeStr,
            ],
        ]);
    }

    /**
     * Aylık performans ve pax raporu filtre seçenekleri: villalar, yıllar ve aylar.
     *
     * @Get("monthlyperformance/filters")
     * @query site int Site kimliği (varsayılan 1)
     */
    public function monthlyperformancefilters(): void
    {
        $pdo = $this->db->pdo();
        $villasList = $this->fetchVillasList($pdo);
        $currentYear = (int) date('Y');

        $this->response->success([
            'villas' => $villasList,
            'years' => [$currentYear + 1, $currentYear, $currentYear - 1, $currentYear - 2],
            'months' => [
                ['id' => 1, 'name' => 'Ocak'],
                ['id' => 2, 'name' => 'Şubat'],
                ['id' => 3, 'name' => 'Mart'],
                ['id' => 4, 'name' => 'Nisan'],
                ['id' => 5, 'name' => 'Mayıs'],
                ['id' => 6, 'name' => 'Haziran'],
                ['id' => 7, 'name' => 'Temmuz'],
                ['id' => 8, 'name' => 'Ağustos'],
                ['id' => 9, 'name' => 'Eylül'],
                ['id' => 10, 'name' => 'Ekim'],
                ['id' => 11, 'name' => 'Kasım'],
                ['id' => 12, 'name' => 'Aralık'],
            ],
            'dateTypes' => self::REPORT_DATE_TYPES,
        ]);
    }

    /**
     * Verilen emlak/villa ID'lerinin URL slug listesini döner.
     *
     * @Get("slugs")
     * @Get("estate-slugs")
     * @Get("estate/slugs")
     * @Get("estates/slugs")
     * @Get("villas/slugs")
     * @query ids string|array Villa/emlak ID listesi (virgülle ayrılmış veya dizi: 101,102)
     * @query estate string|array Alternatif emlak ID parametresi
     * @query villas string|array Alternatif villa ID parametresi
     * @query raw bool 1 ise sarmalayıcısız doğrudan JSON listesi döner
     */
    public function slugs(): void
    {
        $pdo = $this->db->pdo();

        $rawIds = $this->request->query('ids')
            ?? $this->request->input('ids')
            ?? $this->request->query('estate')
            ?? $this->request->input('estate')
            ?? $this->request->query('estate_ids')
            ?? $this->request->input('estate_ids')
            ?? $this->request->query('emlak')
            ?? $this->request->input('emlak')
            ?? $this->request->query('villas')
            ?? $this->request->input('villas')
            ?? $this->request->query('villa_ids')
            ?? $this->request->input('villa_ids')
            ?? $this->request->query('id')
            ?? $this->request->input('id');

        $json = $this->request->json();
        if ($rawIds === null && is_array($json) && isset($json[0])) {
            $rawIds = $json;
        }

        $ids = $this->parseIntList($rawIds);

        $params = [];
        $where = [];

        if ($ids !== []) {
            $phs = [];
            foreach ($ids as $idx => $idVal) {
                $ph = ':estate_' . $idx;
                $phs[] = $ph;
                $params[$ph] = $idVal;
            }
            $where[] = 'h.id IN (' . implode(',', $phs) . ')';
        }

        $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $sql = "
            SELECT
                h.id,
                ISNULL(h.url, '') AS slug
            FROM dbo.homes h
            {$whereSql}
            ORDER BY h.id ASC
        ";

        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_INT);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $map = [];
        foreach ($rows as $r) {
            $slug = trim((string) ($r['slug'] ?? ''));
            if (preg_match('#^https?://[^/]+/(.*)$#i', $slug, $m)) {
                $slug = $m[1];
            }
            $slug = ltrim($slug, '/');
            if ($slug === '') {
                $slug = 'villa/' . $r['id'];
            }
            $map[(int) $r['id']] = $slug;
        }

        $result = [];
        if ($ids !== []) {
            foreach ($ids as $idVal) {
                if (isset($map[$idVal])) {
                    $result[] = [
                        'id' => $idVal,
                        'slug' => $map[$idVal],
                    ];
                }
            }
        } else {
            foreach ($rows as $r) {
                $idVal = (int) $r['id'];
                $result[] = [
                    'id' => $idVal,
                    'slug' => $map[$idVal] ?? ('villa/' . $idVal),
                ];
            }
        }

        // raw parametresi veya format=raw gönderildiyse salt dizi dön
        $raw = $this->request->query('raw') ?? $this->request->input('raw');
        $format = $this->request->query('format') ?? $this->request->input('format');
        if ($raw === '1' || $raw === 'true' || $format === 'raw' || $format === 'flat') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        $this->response->success($result);
    }

    /**
     * @return array<int,array{id:int,name:string,region:string,code:string,roomCount:int}>
     */
    private function fetchVillasList(PDO $pdo): array
    {
        try {
            $stmt = $pdo->query('
                SELECT
                    h.id,
                    ISNULL(' . $this->homeTitleSql('h', 'h.baslik') . ', \'\') AS name,
                    ISNULL(h.gavelBelgeNo, \'\') AS code,
                    ISNULL(TRY_CONVERT(int, h.yatak_odasi), 0) AS roomCount,
                    d.baslik AS dest_name,
                    p.baslik AS parent_name,
                    gp.baslik AS grand_name
                FROM dbo.homes h
                LEFT JOIN dbo.destinations d ON d.id = h.emlak_bolgesi
                LEFT JOIN dbo.destinations p ON p.id = d.cat
                LEFT JOIN dbo.destinations gp ON gp.id = p.cat
                ORDER BY h.baslik ASC
            ');
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $villas = [];
            foreach ($rows as $r) {
                $grand = trim((string) ($r['grand_name'] ?? ''));
                $parent = trim((string) ($r['parent_name'] ?? ''));
                $dest = trim((string) ($r['dest_name'] ?? ''));

                if ($grand !== '' && $parent !== '') {
                    $region = $grand . '/' . $parent;
                } elseif ($parent !== '' && $dest !== '') {
                    $region = $parent . '/' . $dest;
                } elseif ($dest !== '') {
                    $region = $dest;
                } elseif ($parent !== '') {
                    $region = $parent;
                } else {
                    $region = '';
                }

                $villas[] = [
                    'id' => (int) $r['id'],
                    'name' => trim((string) $r['name']),
                    'region' => $region,
                    'code' => trim((string) $r['code']),
                    'roomCount' => (int) $r['roomCount'],
                ];
            }
            return $villas;
        } catch (\Throwable $e) {
            try {
                $stmt = $pdo->query('SELECT h.id, ISNULL(' . $this->homeTitleSql('h', 'h.baslik') . ', \'\') AS name FROM dbo.homes h ORDER BY h.baslik ASC');
                $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                $villas = [];
                foreach ($rows as $r) {
                    $villas[] = [
                        'id' => (int) $r['id'],
                        'name' => trim((string) $r['name']),
                        'region' => '',
                        'code' => '',
                        'roomCount' => 0,
                    ];
                }
                return $villas;
            } catch (\Throwable $e2) {
                return [];
            }
        }
    }

    private function hasFnTemizle(PDO $pdo): bool
    {
        try {
            $stmt = $pdo->query("SELECT 1 FROM sys.objects WHERE object_id = OBJECT_ID(N'dbo.fnTemizle') AND type in (N'FN', N'IF', N'TF', N'FS', N'FT')");
            return $stmt && (bool) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function hasKisiBilgileriTable(PDO $pdo): bool
    {
        try {
            $stmt = $pdo->query("SELECT 1 FROM sys.objects WHERE object_id = OBJECT_ID(N'dbo.kisi_bilgileri') AND type = 'U'");
            return $stmt && (bool) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * dbo.{table} tablosunda kolon var mi (siteden siteye kolonlar farkli; orn. garantivillam'da kayitlar.odendi yok).
     */
    private function hasColumn(PDO $pdo, string $table, string $column): bool
    {
        static $cache = [];
        $key = strtolower($table);
        if (!isset($cache[$key])) {
            $cache[$key] = [];
            try {
                $stmt = $pdo->prepare('SELECT name FROM sys.columns WHERE object_id = OBJECT_ID(:table)');
                $stmt->execute([':table' => 'dbo.' . $table]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
                    $cache[$key][strtolower((string) $name)] = true;
                }
            } catch (\Throwable $e) {
                $cache[$key] = [];
            }
        }

        return isset($cache[$key][strtolower($column)]);
    }

    /**
     * kayitlar kolonu varsa "k.kolon", yoksa NULL (SELECT / WHERE icin).
     */
    private function kayitlarColumnSql(PDO $pdo, string $column): string
    {
        return $this->hasColumn($pdo, 'kayitlar', $column) ? 'k.' . $column : 'NULL';
    }

    private function hasTable(PDO $pdo, string $table): bool
    {
        try {
            $stmt = $pdo->prepare("SELECT 1 FROM sys.objects WHERE object_id = OBJECT_ID(:table) AND type = 'U'");
            $stmt->execute([':table' => 'dbo.' . $table]);
            return (bool) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }


    /**
     * Parametre 'all', 'tumu', 'tum', '0', boş ya da belirtilmemişse boş dizi döner (tümü seçili demektir).
     *
     * @param mixed $raw
     * @return int[]
     */
    private function parseIntList($raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        if (is_array($raw)) {
            $list = [];
            foreach ($raw as $val) {
                $valStr = strtolower(trim((string) $val));
                if ($valStr === 'all' || $valStr === 'tumu' || $valStr === 'tum' || $valStr === '0' || $valStr === '') {
                    return []; // 'all' seçeneği içeriyorsa tümünü getir
                }
                if (is_numeric($val) && (int) $val > 0) {
                    $list[] = (int) $val;
                }
            }
            return array_values(array_unique($list));
        }

        $rawStr = strtolower(trim((string) $raw));
        if ($rawStr === 'all' || $rawStr === 'tumu' || $rawStr === 'tum' || $rawStr === '0' || $rawStr === '') {
            return [];
        }

        $parts = explode(',', (string) $raw);
        $list = [];
        foreach ($parts as $p) {
            $p = trim($p);
            $pLower = strtolower($p);
            if ($pLower === 'all' || $pLower === 'tumu' || $pLower === 'tum' || $pLower === '0' || $pLower === '') {
                return []; // İçinde 'all' varsa tümünü getir
            }
            if (is_numeric($p) && (int) $p > 0) {
                $list[] = (int) $p;
            }
        }

        return array_values(array_unique($list));
    }

    /**
     * Aylık performans / pax raporu için özel tarih aralığı (startDate + endDate). Verilmezse null döner ve
     * rapor year/months ile çalışır. Karşılaştırma dönemi aynı aralığın bir yıl öncesidir; iki dönem çakışmasın
     * diye aralık en fazla 1 yıl olabilir.
     *
     * @return array{start:string,end:string,prevStart:string,prevEnd:string,days:int}|null
     */
    private function customReportRange(): ?array
    {
        $startRaw = trim((string) ($this->request->query('startDate') ?? $this->request->input('startDate')
            ?? $this->request->query('start_date') ?? $this->request->input('start_date') ?? ''));
        $endRaw = trim((string) ($this->request->query('endDate') ?? $this->request->input('endDate')
            ?? $this->request->query('end_date') ?? $this->request->input('end_date') ?? ''));
        if ($startRaw === '' && $endRaw === '') {
            return null;
        }
        if ($startRaw === '' || $endRaw === '') {
            throw new HttpException('Özel tarih aralığı için startDate ve endDate birlikte gönderilmeli.', 'VALIDATION_ERROR', 422);
        }

        $start = $this->parseDate($startRaw, '');
        $end = $this->parseDate($endRaw, '');
        if ($end < $start) {
            throw new HttpException('endDate startDate tarihinden önce olamaz.', 'VALIDATION_ERROR', 422);
        }

        $prevStart = (new DateTime($start))->modify('-1 year')->format('Y-m-d');
        $prevEnd = (new DateTime($end))->modify('-1 year')->format('Y-m-d');
        if ($prevEnd >= $start) {
            throw new HttpException('Tarih aralığı en fazla 1 yıl olabilir.', 'VALIDATION_ERROR', 422);
        }

        return [
            'start' => $start,
            'end' => $end,
            'prevStart' => $prevStart,
            'prevEnd' => $prevEnd,
            'days' => (int) (new DateTime($start))->diff(new DateTime($end))->days + 1,
        ];
    }

    /**
     * Rapor grafiğindeki günler: [1 => 'Y-m-d', ...]. Özel aralıkta aralığın (veya bir yıl öncesinin) günleri,
     * aksi halde $year / $targetMonth ayının günleri.
     *
     * @param array{start:string,prevStart:string}|null $customRange
     * @return array<int,string>
     */
    private function reportPeriodDays(int $numDays, ?array $customRange, int $year, int $targetMonth, bool $previous = false): array
    {
        $days = [];
        if ($customRange !== null) {
            $cursor = new DateTime($previous ? $customRange['prevStart'] : $customRange['start']);
            for ($d = 1; $d <= $numDays; $d++) {
                $days[$d] = $cursor->format('Y-m-d');
                $cursor->modify('+1 day');
            }
            return $days;
        }
        for ($d = 1; $d <= $numDays; $d++) {
            $days[$d] = sprintf('%04d-%02d-%02d', $year, $targetMonth, $d);
        }
        return $days;
    }

    /**
     * Bir tarihin rapor grafiğindeki gün indeksi (1..numDays), grafikte yoksa 0.
     * $dayMap verilirse (özel aralık: 'Y-m-d' => indeks) ona bakar; aksi halde ayın günü (tek ayda ay eşleşmeli).
     *
     * @param array<string,int>|null $dayMap
     */
    private function reportDayIndex(int $ts, ?array $dayMap, bool $isSingleMonth, int $targetMonth): int
    {
        if ($dayMap !== null) {
            return $dayMap[date('Y-m-d', $ts)] ?? 0;
        }
        if ($isSingleMonth && (int) date('n', $ts) !== $targetMonth) {
            return 0;
        }
        return (int) date('j', $ts);
    }

    private function formatDateRangeLabel(string $start, string $end): string
    {
        return date('d.m.Y', strtotime($start)) . ' - ' . date('d.m.Y', strtotime($end));
    }

    /**
     * @param mixed $raw
     */
    private function isRezTarihi($raw): bool
    {
        if ($raw === null || $raw === '') {
            return false;
        }
        $val = strtolower(trim((string) $raw));
        return in_array($val, ['rez_tarihi', 'rez', 'reztarihi', 'checkin', 'check_in', 'giris', 'giris_tarihi', '0', 'reservation'], true);
    }

    private function siteId(): int
    {
        foreach (['site', 'Site', 'site_id', 'SiteId', 'siteId'] as $key) {
            $value = $this->request->query($key) ?? $this->request->input($key);
            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return defined('PRICE_SITE') ? max(1, (int) constant('PRICE_SITE')) : 1;
    }

    private function formatShortNumber(float $num): string
    {
        $abs = abs($num);
        if ($abs >= 1000000) {
            return '₺' . number_format($num / 1000000, 2, ',', '.') . ' M';
        }
        if ($abs >= 1000) {
            return '₺' . number_format($num / 1000, 0, ',', '.') . ' B';
        }

        return '₺' . number_format($num, 0, ',', '.');
    }

    private function formatCurrency(float $num): string
    {
        return '₺' . number_format($num, 0, ',', '.');
    }

    protected function deletedStatus(): int
    {
        return (int) ($this->app['reservation_deleted_status'] ?? 5);
    }

    protected function normalizedStatusSql(string $column): string
    {
        $deleted = $this->deletedStatus();

        return $deleted === 5 ? $column : "(CASE WHEN {$column} = {$deleted} THEN 5 ELSE {$column} END)";
    }

    /**
     * Kasa / Ödeme raporu: Acenta ve Ev Sahibi cari takibi listesi ve özet kartları.
     *
     * @Get("vault")
     * @query startDate string Başlangıç tarihi (YYYY-MM-DD veya DD.MM.YYYY)
     * @query endDate string Bitiş tarihi (YYYY-MM-DD veya DD.MM.YYYY)
     * @query dateType string Tarih alanı: rez_tarihi (varsayılan), gelecek_tarih, islem_tarihi
     * @query bookingStartDate string Rezervasyonun alındığı tarih (kayitlar.islem_tarihi) başlangıcı; boş/'all' = filtre yok
     * @query bookingEndDate string Rezervasyonun alındığı tarih (kayitlar.islem_tarihi) bitişi; boş/'all' = filtre yok
     * @query villas string|array Villa ID listesi (virgülle ayrılmış veya dizi, örn: 101,102 veya 'all')
     * @query paymentType string|int Ödeme tipi: 1 (Kredi Kartı), 2 (Havale / EFT), 3 (Nakit) veya 'all'
     * @query paidStatus string|int Ödendi durumu: 1 (Ödenen), 0 (Bekleyen) veya 'all'
     * @query site int|string Site ID veya 'all'
     * @query search string Arama terimi (müşteri, villa adı, rez no)
     */
    public function vault(): void
    {
        $pdo = $this->db->pdo();
        $deleted = $this->deletedStatus();

        // 1. Tarih filtreleri
        $startDateRaw = $this->request->query('startDate');

        $endDateRaw = $this->request->query('endDate');

        $dateTypeRaw = $this->request->query('dateType')
            ?? 'rez_tarihi';

        $startDate = null;
        if ($startDateRaw !== null && trim((string) $startDateRaw) !== '') {
            $sRaw = strtolower(trim((string) $startDateRaw));
            if ($sRaw !== 'all' && $sRaw !== 'tum' && $sRaw !== 'tumu') {
                $startDate = $this->parseDate((string) $startDateRaw, '');
            }
        }

        $endDate = null;
        if ($endDateRaw !== null && trim((string) $endDateRaw) !== '') {
            $eRaw = strtolower(trim((string) $endDateRaw));
            if ($eRaw !== 'all' && $eRaw !== 'tum' && $eRaw !== 'tumu') {
                $endDate = $this->parseDate((string) $endDateRaw, '');
            }
        }

        if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
            $tmp = $startDate;
            $startDate = $endDate;
            $endDate = $tmp;
        }

        $dateTypeLower = strtolower(trim((string) $dateTypeRaw));
        if (in_array($dateTypeLower, ['gelecek_tarih', 'cikis', 'cikis_tarihi', 'checkout', 'check_out'], true)) {
            $dateCol = 'k.gelecek_tarih';
            $dateType = 'gelecek_tarih';
        } elseif (in_array($dateTypeLower, ['islem_tarihi', 'islem', 'created', 'created_at', 'kayit_tarihi'], true)) {
            $dateCol = 'k.islem_tarihi';
            $dateType = 'islem_tarihi';
        } else {
            $dateCol = 'k.rez_tarihi';
            $dateType = 'rez_tarihi';
        }
        $dateExpr = "COALESCE(TRY_CONVERT(date, {$dateCol}, 104), TRY_CONVERT(date, {$dateCol}, 103), TRY_CONVERT(date, {$dateCol}, 120), TRY_CONVERT(date, {$dateCol}))";

        // 1b. Rezervasyonun alındığı tarih aralığı (kayitlar.islem_tarihi); yukarıdaki aralıkla birlikte (VE) uygulanır.
        $bookingStartDate = $this->vaultOptionalDate($this->request->query('bookingStartDate'));
        $bookingEndDate = $this->vaultOptionalDate($this->request->query('bookingEndDate'));
        if ($bookingStartDate !== null && $bookingEndDate !== null && $bookingEndDate < $bookingStartDate) {
            [$bookingStartDate, $bookingEndDate] = [$bookingEndDate, $bookingStartDate];
        }
        $bookingDateExpr = "COALESCE(TRY_CONVERT(date, k.islem_tarihi, 104), TRY_CONVERT(date, k.islem_tarihi, 103), TRY_CONVERT(date, k.islem_tarihi, 120), TRY_CONVERT(date, k.islem_tarihi))";

        // 2. Villalar
        $villasRaw = $this->request->query('villas');
        $villaIds = $this->parseIntList($villasRaw);

        // 3. Ödeme şekli
        $paymentTypeRaw = $this->request->query('paymentType');

        $paymentTypes = [];
        if ($paymentTypeRaw !== null && $paymentTypeRaw !== '' && $paymentTypeRaw !== 'all') {
            $rawItems = is_array($paymentTypeRaw) ? $paymentTypeRaw : explode(',', (string) $paymentTypeRaw);
            // kayitlar.odeme: 1 Kart, 2 Havale, 3 Western, 4 Sanal Kart, 5 Sanal Havale, 6 Nakit.
            foreach ($rawItems as $item) {
                $itemStr = strtolower(trim((string) $item));
                if (in_array($itemStr, ['1', '4', 'credit_card', 'kredi_karti', 'card'], true)) {
                    array_push($paymentTypes, 1, 4);
                } elseif (in_array($itemStr, ['2', '5', 'transfer', 'havale', 'eft'], true)) {
                    array_push($paymentTypes, 2, 5);
                } elseif (in_array($itemStr, ['3', 'western'], true)) {
                    $paymentTypes[] = 3;
                } elseif (in_array($itemStr, ['6', 'cash', 'nakit'], true)) {
                    $paymentTypes[] = 6;
                }
            }
            $paymentTypes = array_values(array_unique($paymentTypes));
        }

        // 4. Ödenme durumu
        $paidStatusRaw = $this->request->query('paidStatus')
            ?? $this->request->input('paidStatus')
            ?? $this->request->query('paid_status')
            ?? $this->request->input('paid_status')
            ?? $this->request->query('odendi')
            ?? $this->request->input('odendi')
            ?? $this->request->query('odenenler')
            ?? $this->request->input('odenenler');

        $paidStatus = null;
        if ($paidStatusRaw !== null && $paidStatusRaw !== '' && $paidStatusRaw !== 'all' && $paidStatusRaw !== 'tumu') {
            $pStr = strtolower(trim((string) $paidStatusRaw));
            if ($pStr === '1' || $pStr === 'paid' || $pStr === 'odenen' || $pStr === 'true') {
                $paidStatus = 1;
            } elseif ($pStr === '0' || $pStr === 'pending' || $pStr === 'bekleyen' || $pStr === 'false') {
                $paidStatus = 0;
            }
        }

        // 5. Site filtresi
        $siteRaw = $this->request->query('site')
            ?? $this->request->input('site')
            ?? $this->request->query('site_id')
            ?? $this->request->input('site_id');
        $siteId = ($siteRaw !== null && $siteRaw !== '' && $siteRaw !== 'all' && is_numeric($siteRaw)) ? (int) $siteRaw : 0;

        // 6. Genel arama
        $search = trim((string) ($this->request->query('search')
            ?? $this->request->input('search')
            ?? $this->request->query('q')
            ?? $this->request->input('q')
            ?? ''));

        // 7. Rezervasyon durumu (varsayılan: 3 - Onaylandı)
        $statusRaw = $this->request->query('status') ?? $this->request->input('status');

        $where = [];
        $params = [];

        $where[] = "d.durum != {$deleted}";
        if ($statusRaw === null || $statusRaw === '') {
            $where[] = 'd.durum = 3';
        } elseif ($statusRaw !== 'all') {
            $where[] = 'd.durum = :status_val';
            $params[':status_val'] = (int) $statusRaw;
        }

        if ($startDate !== null && $startDate !== '') {
            $where[] = "{$dateExpr} >= :start_date";
            $params[':start_date'] = $startDate;
        }
        if ($endDate !== null && $endDate !== '') {
            $where[] = "{$dateExpr} <= :end_date";
            $params[':end_date'] = $endDate;
        }
        if ($bookingStartDate !== null) {
            $where[] = "{$bookingDateExpr} >= :booking_start_date";
            $params[':booking_start_date'] = $bookingStartDate;
        }
        if ($bookingEndDate !== null) {
            $where[] = "{$bookingDateExpr} <= :booking_end_date";
            $params[':booking_end_date'] = $bookingEndDate;
        }

        if ($villaIds !== []) {
            $vPhs = [];
            foreach ($villaIds as $idx => $vId) {
                $ph = ':villa_' . $idx;
                $vPhs[] = $ph;
                $params[$ph] = $vId;
            }
            $where[] = 'k.evid IN (' . implode(',', $vPhs) . ')';
        }

        if ($paymentTypes !== []) {
            $pPhs = [];
            foreach ($paymentTypes as $idx => $pVal) {
                $ph = ':pay_' . $idx;
                $pPhs[] = $ph;
                $params[$ph] = $pVal;
            }
            $where[] = 'k.odeme IN (' . implode(',', $pPhs) . ')';
        }

        if ($paidStatus !== null) {
            $odendiSql = $this->kayitlarColumnSql($pdo, 'odendi');
            if ($paidStatus === 1) {
                $where[] = "ISNULL({$odendiSql}, 0) = 1";
            } else {
                $where[] = "ISNULL({$odendiSql}, 0) = 0";
            }
        }

        if ($siteId > 0) {
            $where[] = 'k.site = :site_id';
            $params[':site_id'] = $siteId;
        }

        if ($search !== '') {
            // sqlsrv aynı isimli parametrenin tekrarını desteklemez (COUNT field incorrect); her biri ayrı.
            $where[] = '(k.musteri LIKE :search1 OR k.adi LIKE :search2 OR CAST(k.id AS varchar(20)) LIKE :search3)';
            $params[':search1'] = '%' . $search . '%';
            $params[':search2'] = '%' . $search . '%';
            $params[':search3'] = '%' . $search . '%';
        }

        $whereSql = implode(' AND ', $where);

        $parts = $this->reservationListSqlParts($pdo);
        $sql = "
            SELECT
                {$parts['select']}
            FROM dbo.kayitlar k
            INNER JOIN dbo.dolu d ON d.kayitid = k.id
            {$parts['joins']}
            WHERE {$whereSql}
            ORDER BY {$dateExpr} DESC, k.id DESC
        ";

        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $items = [];
        $sumToplamTutar = 0.0;
        $sumOnOdeme = 0.0;
        $sumHesapEvsahibi = 0.0;
        $sumKalan = 0.0;
        $sumKar = 0.0;

        $netCommissionBase = ReservationDiscountModel::commissionBase(
            ReservationDiscountModel::config(is_array($this->app['reservation_discount'] ?? null) ? $this->app['reservation_discount'] : [])
        ) === 'net';
        foreach ($rows as $r) {
            $item = $this->reservationListItem($r, $netCommissionBase);

            $sumToplamTutar += $item['toplam_tutar'];
            $sumOnOdeme += $item['on_odeme'];
            $sumHesapEvsahibi += $item['hesap_evsahibi'];
            $sumKalan += $item['kalan_odeme'];
            $sumKar += $item['kar'];

            $items[] = $item;
        }

        $cards = [
            'kayit_sayisi' => count($items),
            'kayit_sayisi_label' => count($items) . ' Rezervasyon',
            'toplam_satis_tutari' => round($sumToplamTutar, 2),
            'toplam_satis_tutari_formatted' => number_format($sumToplamTutar, 0, ',', '.') . ' TL',
            'acenta_on_odemesi' => round($sumOnOdeme, 2),
            'acenta_on_odemesi_formatted' => number_format($sumOnOdeme, 0, ',', '.') . ' TL',
            'ev_sahibine_odenen' => round($sumHesapEvsahibi, 2),
            'ev_sahibine_odenen_formatted' => number_format($sumHesapEvsahibi, 0, ',', '.') . ' TL',
            'kalan_tahsilat' => round($sumKalan, 2),
            'kalan_tahsilat_formatted' => number_format($sumKalan, 0, ',', '.') . ' TL',
            'toplam_acenta_kari' => round($sumKar, 2),
            'toplam_acenta_kari_formatted' => number_format($sumKar, 0, ',', '.') . ' TL',
        ];

        $this->response->success([
            'items' => $items,
            'cards' => $cards,
            'totals' => $cards,
            'summary' => $cards,
            'meta' => [
                'total' => count($items),
                'count' => count($items),
                'dateRange' => [
                    'startDate' => $startDate,
                    'endDate' => $endDate,
                    'dateType' => $dateType,
                ],
                'bookingDateRange' => [
                    'startDate' => $bookingStartDate,
                    'endDate' => $bookingEndDate,
                ],
                'filters' => [
                    'villas' => $villaIds,
                    'paymentTypes' => $paymentTypes,
                    'paidStatus' => $paidStatus,
                    'siteId' => $siteId,
                    'search' => $search,
                ],
            ],
        ]);
    }

    /** Kasa raporu isteğe bağlı tarih parametresi: boş, 'all', 'tum', 'tumu' => null; aksi halde Y-m-d. */
    private function vaultOptionalDate($raw): ?string
    {
        if ($raw === null || is_array($raw)) {
            return null;
        }
        $str = trim((string) $raw);
        if ($str === '' || in_array(strtolower($str), ['all', 'tum', 'tumu'], true)) {
            return null;
        }
        $parsed = $this->parseDate($str, '');

        return $parsed === '' ? null : $parsed;
    }

    /**
     * Rezervasyon listesi (kasa raporu, potansiyel raporu) için ortak SELECT kolonları ve JOIN'ler.
     * Kullanan sorgu: FROM dbo.kayitlar k INNER JOIN dbo.dolu d ON d.kayitid = k.id {joins}.
     * Satırlar reservationListItem() ile yanıt kaydına çevrilir.
     *
     * @return array{select:string,joins:string}
     */
    private function reservationListSqlParts(PDO $pdo): array
    {
        // Tablo joins: Site
        $hasSiteTable = $this->hasTable($pdo, 'site');
        $hasSitesTable = $this->hasTable($pdo, 'sites');
        $siteJoin = '';
        $siteSelect = "k.site AS site_id, '' AS site_name, '' AS site_short";
        if ($hasSiteTable || $hasSitesTable) {
            $siteTable = $hasSiteTable ? 'dbo.site' : 'dbo.sites';
            $siteIdCol = 'id';
            $siteNameCol = 'site';
            $siteKisaCol = 'kisa';

            try {
                $tableNameRaw = $hasSiteTable ? 'site' : 'sites';
                $stmtCols = $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = '{$tableNameRaw}'");
                $columns = $stmtCols ? array_map('strtolower', $stmtCols->fetchAll(PDO::FETCH_COLUMN)) : [];
                if (in_array('sites', $columns, true) && !in_array('id', $columns, true)) {
                    $siteIdCol = 'Sites';
                }
                if (in_array('site', $columns, true)) {
                    $siteNameCol = 'site';
                } elseif (in_array('siteadi', $columns, true)) {
                    $siteNameCol = 'siteadi';
                } elseif (in_array('name', $columns, true)) {
                    $siteNameCol = 'name';
                }
                if (in_array('kisa', $columns, true)) {
                    $siteKisaCol = 'kisa';
                } else {
                    $siteKisaCol = $siteNameCol;
                }
            } catch (\Throwable $e) {}

            $siteJoin = "LEFT JOIN {$siteTable} s ON s.{$siteIdCol} = k.site";
            $siteSelect = "k.site AS site_id, ISNULL(s.{$siteNameCol}, '') AS site_name, ISNULL(s.{$siteKisaCol}, '') AS site_short";
        }

        // VirtualPos join
        $hasVirtualPos = $this->hasVirtualPosTable($pdo);
        // Siteye gore olmayabilen kayitlar kolonlari (yoksa NULL): garantivillam'da odendi yok.
        $kc = [];
        foreach (['banka', 'odendi', 'oznot', 'eskifiyat', 'kar', 'kazancorani', 'indirimevsahibi', 'tur', 'temizlik', 'VirtualPosId', 'odeme_notu'] as $col) {
            $kc[$col] = $this->kayitlarColumnSql($pdo, $col);
        }
        // Kart ödemesinde POS: kayitlar.VirtualPosId -> Finance.VirtualPos; havalede hesap: kayitlar.banka -> hesaplar.id.
        $posJoin = $hasVirtualPos && $kc['VirtualPosId'] !== 'NULL'
            ? 'LEFT JOIN [Finance].[VirtualPos] vp ON vp.Id = TRY_CONVERT(int, k.VirtualPosId)' : '';
        $posSelect = $posJoin !== '' ? 'vp.Name AS pos_name' : 'NULL AS pos_name';
        $hasHesaplar = $kc['banka'] !== 'NULL' && $this->hasTable($pdo, 'hesaplar') && $this->hasColumn($pdo, 'hesaplar', 'banka');
        $hesapJoin = $hasHesaplar ? 'LEFT JOIN dbo.hesaplar bh ON bh.id = TRY_CONVERT(int, k.banka)' : '';
        $hesapSelect = $hasHesaplar ? 'bh.banka AS havale_banka_name' : 'NULL AS havale_banka_name';

        // kayitlar_odeme join
        $hasKo = $this->hasTable($pdo, 'kayitlar_odeme');
        $koJoin = $hasKo ? 'LEFT JOIN dbo.kayitlar_odeme ko ON ko.kayitid = k.id' : '';
        $koSelect = $hasKo ? "
            ko.satis_bedeli AS ko_satis_bedeli,
            ko.indirim_site AS ko_indirim_site,
            ko.indirim_evsahibi AS ko_indirim_evsahibi,
            ko.toplam_tutar AS ko_toplam_tutar,
            ko.on_odeme AS ko_on_odeme,
            ko.kalan AS ko_kalan,
            ko.kazanc_tutari AS ko_kazanc_tutari,
            ko.evsahibi_kalan AS ko_evsahibi_kalan,
            ko.doviz AS ko_doviz,
            ko.kur AS ko_kur
        " : "
            NULL AS ko_satis_bedeli,
            NULL AS ko_indirim_site,
            NULL AS ko_indirim_evsahibi,
            NULL AS ko_toplam_tutar,
            NULL AS ko_on_odeme,
            NULL AS ko_kalan,
            NULL AS ko_kazanc_tutari,
            NULL AS ko_evsahibi_kalan,
            NULL AS ko_doviz,
            NULL AS ko_kur
        ";

        // homes join
        $hasHomes = $this->hasTable($pdo, 'homes');
        $homesJoin = $hasHomes ? 'LEFT JOIN dbo.homes h ON h.id = k.evid' : '';
        $homesSelect = $hasHomes ? "ISNULL(" . $this->homeTitleSql('h', 'h.baslik') . ", '') AS home_title" : "'' AS home_title";

        // safeStatus join
        $hasSafeStatus = $this->hasTable($pdo, 'safeStatus');
        $safeStatusJoin = $hasSafeStatus ? 'LEFT JOIN dbo.safeStatus ss ON ss.kayitId = k.id' : '';
        $safeStatusSelect = $hasSafeStatus ? 'ss.status AS safe_status' : 'NULL AS safe_status';

        $select = "
                k.id,
                k.evid,
                k.adi AS kayit_adi,
                {$homesSelect},
                k.musteri,
                CONVERT(varchar(10), COALESCE(TRY_CONVERT(date, k.rez_tarihi, 104), TRY_CONVERT(date, k.rez_tarihi, 103), TRY_CONVERT(date, k.rez_tarihi, 120), TRY_CONVERT(date, k.rez_tarihi)), 104) AS giris_tarihi,
                CONVERT(varchar(10), COALESCE(TRY_CONVERT(date, k.rez_tarihi, 104), TRY_CONVERT(date, k.rez_tarihi, 103), TRY_CONVERT(date, k.rez_tarihi, 120), TRY_CONVERT(date, k.rez_tarihi)), 23) AS giris_tarihi_iso,
                CONVERT(varchar(10), COALESCE(TRY_CONVERT(date, k.gelecek_tarih, 104), TRY_CONVERT(date, k.gelecek_tarih, 103), TRY_CONVERT(date, k.gelecek_tarih, 120), TRY_CONVERT(date, k.gelecek_tarih)), 104) AS cikis_tarihi,
                CONVERT(varchar(10), COALESCE(TRY_CONVERT(date, k.gelecek_tarih, 104), TRY_CONVERT(date, k.gelecek_tarih, 103), TRY_CONVERT(date, k.gelecek_tarih, 120), TRY_CONVERT(date, k.gelecek_tarih)), 23) AS cikis_tarihi_iso,
                {$kc['banka']} AS kayit_banka,
                {$posSelect},
                {$hesapSelect},
                {$kc['odeme_notu']} AS odeme_notu,
                {$siteSelect},
                k.odeme,
                {$kc['odendi']} AS kayit_odendi,
                {$kc['oznot']} AS oznot,
                k.doviz AS k_doviz,
                k.kur AS k_kur,
                k.toplam_tutar AS k_toplam_tutar,
                k.on_odeme AS k_on_odeme,
                k.kalan AS k_kalan,
                k.tutar AS k_tutar,
                {$kc['eskifiyat']} AS k_eskifiyat,
                {$kc['kar']} AS k_kar,
                {$kc['kazancorani']} AS k_kazancorani,
                {$kc['indirimevsahibi']} AS k_indirimevsahibi,
                {$kc['tur']} AS k_tur,
                {$kc['temizlik']} AS k_temizlik,
                d.durum AS dolu_durum,
                {$safeStatusSelect},
                {$koSelect}
        ";

        return [
            'select' => $select,
            'joins' => implode("\n", array_filter([$siteJoin, $homesJoin, $posJoin, $hesapJoin, $safeStatusJoin, $koJoin])),
        ];
    }

    /**
     * reservationListSqlParts() satırını liste kaydına çevirir: TL tutarlar (rezervasyon kuru ile), indirim dağılımı,
     * kalan ödeme, kâr / hesap ev sahibi (kayitlar_odeme, yoksa aynı kuralla yedek hesap), ödeme şekli, son durum.
     */
    private function reservationListItem(array $r, bool $netCommissionBase): array
    {
        $kur = 1.0;
        if (isset($r['ko_kur']) && is_numeric($r['ko_kur']) && (float) $r['ko_kur'] > 0) {
            $kur = (float) $r['ko_kur'];
        } elseif (isset($r['k_kur']) && is_numeric($r['k_kur']) && (float) $r['k_kur'] > 0) {
            $kur = (float) $r['k_kur'];
        }

        $toplamTutarRaw = 0.0;
        if (isset($r['ko_toplam_tutar']) && is_numeric($r['ko_toplam_tutar'])) {
            $toplamTutarRaw = (float) $r['ko_toplam_tutar'];
        } elseif (isset($r['k_toplam_tutar']) && is_numeric($r['k_toplam_tutar'])) {
            $toplamTutarRaw = (float) $r['k_toplam_tutar'];
        }
        $toplamTutar = round($toplamTutarRaw * $kur, 2);

        $asilFiyatiRaw = 0.0;
        if (isset($r['ko_satis_bedeli']) && is_numeric($r['ko_satis_bedeli']) && (float) $r['ko_satis_bedeli'] > 0) {
            $asilFiyatiRaw = (float) $r['ko_satis_bedeli'];
        } elseif (isset($r['k_eskifiyat']) && is_numeric($r['k_eskifiyat']) && (float) $r['k_eskifiyat'] > 0) {
            $asilFiyatiRaw = (float) $r['k_eskifiyat'];
        } else {
            $asilFiyatiRaw = $toplamTutarRaw;
        }
        $asilFiyati = round($asilFiyatiRaw * $kur, 2);

        $indirimSite = (float) ($r['ko_indirim_site'] ?? 0);
        $indirimEvsahibi = (float) ($r['ko_indirim_evsahibi'] ?? 0);
        $indirimRaw = ($indirimSite + $indirimEvsahibi) > 0
            ? ($indirimSite + $indirimEvsahibi)
            : max(0.0, $asilFiyatiRaw - $toplamTutarRaw);
        $indirim = round($indirimRaw * $kur, 2);

        // Indirimin taraflara dagilimi (kayitlar_odeme.indirim_site / indirim_evsahibi; ikisi birden olabilir).
        // kayitlar_odeme yoksa indirimevsahibi bayragi: tamami ev sahibi ya da tamami site.
        if (($indirimSite + $indirimEvsahibi) > 0) {
            $indirimSitePay = $indirimSite;
            $indirimEvsahibiPay = $indirimEvsahibi;
        } elseif ((int) ($r['k_indirimevsahibi'] ?? 0) === 1) {
            $indirimSitePay = 0.0;
            $indirimEvsahibiPay = $indirimRaw;
        } else {
            $indirimSitePay = $indirimRaw;
            $indirimEvsahibiPay = 0.0;
        }
        // Net komisyon tabani (kayakoyvillas): S = acente indirimi, E = ev sahibi indirimi (liste fiyatindan); kayitli
        // paylar (site = ev sahibi ind. x KO% + acente) girilen tutarlara cevrilir, "firma indirimi" gibi gorunmez.
        if ($netCommissionBase && $indirimSitePay + $indirimEvsahibiPay > 0) {
            $view = ReservationDiscountModel::netView($indirimSitePay, $indirimEvsahibiPay, (float) ($r['k_kazancorani'] ?? 0));
            $indirimSitePay = $view['agency'];
            $indirimEvsahibiPay = $view['owner_list'];
        }
        $indirimKim = $indirimRaw <= 0 ? ''
            : ($indirimSitePay > 0 && $indirimEvsahibiPay > 0 ? 'S+E' : ($indirimEvsahibiPay > 0 ? 'E' : 'S'));
        $indirimYuzde = ($asilFiyati > 0 && $indirim > 0) ? (int) round(($indirim / $asilFiyati) * 100) : 0;
        $indirimFormatted = number_format($indirim, 0, ',', '.') . ' TL';
        if ($indirimYuzde > 0) {
            $indirimFormatted .= ' (%' . $indirimYuzde . ')';
        } elseif ($indirimKim !== '') {
            $indirimFormatted .= ' (' . $indirimKim . ')';
        }

        $onOdemeRaw = 0.0;
        if (isset($r['ko_on_odeme']) && is_numeric($r['ko_on_odeme'])) {
            $onOdemeRaw = (float) $r['ko_on_odeme'];
        } elseif (isset($r['k_on_odeme']) && is_numeric($r['k_on_odeme'])) {
            $onOdemeRaw = (float) $r['k_on_odeme'];
        } elseif (isset($r['k_tutar']) && is_numeric($r['k_tutar'])) {
            $onOdemeRaw = (float) $r['k_tutar'];
        }
        $onOdeme = round($onOdemeRaw * $kur, 2);

        $kalanRaw = 0.0;
        if ((string) ($r['k_tur'] ?? '') === '2') {
            $kalanRaw = 0.0;
        } elseif (isset($r['ko_kalan']) && is_numeric($r['ko_kalan'])) {
            $kalanRaw = (float) $r['ko_kalan'];
        } elseif (isset($r['k_kalan']) && is_numeric($r['k_kalan'])) {
            $kalanRaw = (float) $r['k_kalan'];
        } else {
            $kalanRaw = max(0.0, $toplamTutarRaw - $onOdemeRaw);
        }
        $kalanOdeme = round($kalanRaw * $kur, 2);

        // Kar (site kazanci) ve hesap ev sahibi (on odeme - kar) kayitlar_odeme'den okunur; hesabi tutarAktar
        // trigger'i yapar (liste x komisyon% - site indirimi, rezervasyon detayi ile ayni). Rapor yeniden hesaplamaz.
        // kayitlar_odeme satiri yoksa (tablo yok / kayit henuz aktarilmamis) ayni kuralla yedek hesap.
        $hasKoRow = isset($r['ko_kazanc_tutari']) && is_numeric($r['ko_kazanc_tutari']);
        if ($hasKoRow) {
            $karRaw = (float) $r['ko_kazanc_tutari'];
            $hesapEvsahibiRaw = isset($r['ko_evsahibi_kalan']) && is_numeric($r['ko_evsahibi_kalan'])
                ? (float) $r['ko_evsahibi_kalan']
                : $onOdemeRaw - $karRaw;
        } else {
            $kazancOrani = (float) ($r['k_kazancorani'] ?? 0);
            $indirimSiteRaw = $indirimSitePay;
            if ($kazancOrani > 0) {
                $karRaw = round($asilFiyatiRaw * $kazancOrani / 100 - $indirimSiteRaw, 2);
            } elseif (isset($r['k_kar']) && is_numeric($r['k_kar']) && (float) $r['k_kar'] > 0) {
                $karRaw = (float) $r['k_kar'];
            } else {
                $karRaw = 0.0 - $indirimSiteRaw;
            }
            $hesapEvsahibiRaw = $onOdemeRaw - $karRaw;
        }
        $kar = round($karRaw * $kur, 2);
        $hesapEvsahibi = round($hesapEvsahibiRaw * $kur, 2);

        $odemeVal = (int) ($r['odeme'] ?? 0);
        $odemeNotu = trim((string) ($r['odeme_notu'] ?? ''));
        $odemeSekli = $this->paymentChannelLabel(
            $odemeVal,
            (string) ($r['pos_name'] ?? ''),
            (string) ($r['havale_banka_name'] ?? ''),
            $odemeNotu
        );
        // Eski istemciler için: POS / banka adı tek başına.
        $odenilenBanka = $odemeVal === 1 || $odemeVal === 4
            ? $this->shortBankName((string) ($r['pos_name'] ?? ''))
            : ($odemeVal === 2 || $odemeVal === 5 ? $this->shortBankName((string) ($r['havale_banka_name'] ?? '')) : '');

        $sonDurum = '-';
        $safeStatus = (int) ($r['safe_status'] ?? 0);
        if ($safeStatus === 1) {
            $sonDurum = 'Müşteri Bekliyor';
        } elseif ($safeStatus === 2) {
            $sonDurum = 'Ev Sahibi Karşıladı';
        } elseif ($safeStatus === 3) {
            $sonDurum = 'Ödeme Kasaya';
        } elseif ($safeStatus === 4) {
            $sonDurum = 'Ödeme Ev Sahibine';
        } elseif ($safeStatus === 5) {
            $sonDurum = 'Müşteri İptal';
        } elseif ((int) ($r['kayit_odendi'] ?? 0) === 1) {
            $sonDurum = 'Ödendi';
        }

        $villaAdi = trim((string) ($r['kayit_adi'] ?? ''));
        if ($villaAdi === '') {
            $villaAdi = trim((string) ($r['home_title'] ?? ''));
        }

        $siteName = trim((string) ($r['site_name'] ?? ''));
        $siteShort = trim((string) ($r['site_short'] ?? ''));
        if ($siteShort === '' && $siteName !== '') {
            $siteShort = mb_substr($siteName, 0, 1, 'UTF-8');
        }

        $temizlikRaw = trim((string) ($r['k_temizlik'] ?? ''));
        $temizlikNumeric = preg_replace('/[^0-9,.\-]/u', '', $temizlikRaw);
        $temizlik = null;
        if ($temizlikNumeric !== '' && preg_match('/\d/', $temizlikNumeric)) {
            // Panelde "4000 TL", "₺3.500", "3500,50" gibi yazılır; binlik nokta, ondalık virgül.
            // TL / ₺ yazılıysa zaten TL; değilse rezervasyon dövizindedir, kurla çevrilir (ReservationsController gibi).
            $isTl = mb_strpos($temizlikRaw, '₺') !== false || preg_match('/\bTL\b/iu', $temizlikRaw) === 1;
            $temizlik = round((float) str_replace(['.', ','], ['', '.'], $temizlikNumeric) * ($isTl ? 1.0 : $kur), 2);
        }

        $girisIso = (string) ($r['giris_tarihi_iso'] ?? '');
        $cikisIso = (string) ($r['cikis_tarihi_iso'] ?? '');
        $gece = ($girisIso !== '' && $cikisIso !== '')
            ? max(0, (int) (new DateTime($girisIso))->diff(new DateTime($cikisIso))->format('%r%a'))
            : 0;

        // Rezervasyon durumu (dolu.durum); siteye özel silinme kodu 5 olarak döner.
        $durum = isset($r['dolu_durum']) && is_numeric($r['dolu_durum']) ? (int) $r['dolu_durum'] : null;
        if ($durum !== null && $durum === $this->deletedStatus()) {
            $durum = 5;
        }

        return [
            'id' => (int) $r['id'],
            'rez_no' => (int) $r['id'],
            'rez_no_label' => 'Rez. No ' . $r['id'],
            'site' => $siteShort ?: ($siteName ?: (string) $r['site_id']),
            'site_name' => $siteName,
            'site_short' => $siteShort,
            'site_id' => (int) $r['site_id'],
            'villa_id' => (int) $r['evid'],
            'villa_adi' => $villaAdi,
            'giris' => (string) ($r['giris_tarihi'] ?? ''),
            'giris_iso' => (string) ($r['giris_tarihi_iso'] ?? ''),
            'cikis' => (string) ($r['cikis_tarihi'] ?? ''),
            'cikis_iso' => (string) ($r['cikis_tarihi_iso'] ?? ''),
            'musteri' => trim((string) ($r['musteri'] ?? '')),
            'asil_fiyati' => $asilFiyati,
            'asil_fiyati_formatted' => number_format($asilFiyati, 0, ',', '.') . ' TL',
            'toplam_tutar' => $toplamTutar,
            'toplam_tutar_formatted' => number_format($toplamTutar, 0, ',', '.') . ' TL',
            'indirim' => $indirim,
            'indirim_formatted' => $indirimFormatted,
            'indirim_kim' => $indirimKim,
            'indirim_yuzde' => $indirimYuzde,
            'indirim_site' => round($indirimSitePay * $kur, 2),
            'indirim_evsahibi' => round($indirimEvsahibiPay * $kur, 2),
            'on_odeme' => $onOdeme,
            'on_odeme_formatted' => number_format($onOdeme, 0, ',', '.') . ' TL',
            'kalan_odeme' => $kalanOdeme,
            'kalan_odeme_formatted' => number_format($kalanOdeme, 0, ',', '.') . ' TL',
            'odeme_sekli' => $odemeSekli,
            'odeme_val' => $odemeVal,
            'odenilen_banka' => $odenilenBanka !== '' ? $odenilenBanka : '-',
            'odeme_notu' => $odemeNotu,
            'hesap_evsahibi' => $hesapEvsahibi,
            'hesap_evsahibi_formatted' => number_format($hesapEvsahibi, 0, ',', '.') . ' TL',
            'kar' => $kar,
            'kar_formatted' => number_format($kar, 0, ',', '.') . ' TL',
            'son_durum' => $sonDurum,
            'odendi' => ((int) ($r['kayit_odendi'] ?? 0) === 1),
            'paid_status' => ((int) ($r['kayit_odendi'] ?? 0) === 1),
            'not' => trim((string) ($r['oznot'] ?? '')),
            'gece' => $gece,
            'gece_label' => $gece . ' Gece',
            'temizlik' => $temizlik,
            'temizlik_raw' => $temizlikRaw,
            'temizlik_formatted' => $temizlik !== null ? number_format($temizlik, 0, ',', '.') . ' TL' : ($temizlikRaw !== '' ? $temizlikRaw : '-'),
            'durum' => $durum,
            'durum_label' => $durum !== null ? (self::RESERVATION_STATUS_LABELS[$durum] ?? (string) $durum) : '',
        ];
    }

    /**
     * Kasa / Ödeme raporu filtre seçenekleri: Villalar, ödeme yöntemleri, ödenme durumları, siteler, tarih tipleri.
     *
     * @Get("vault/filters")
     */
    public function vaultfilters(): void
    {
        $pdo = $this->db->pdo();
        $villasList = $this->fetchVillasList($pdo);
        $sitesList = $this->fetchSitesList($pdo);

        $this->response->success([
            'villas' => $villasList,
            'paymentTypes' => [
                ['id' => 'all', 'name' => 'Tüm Ödemeler', 'code' => 'all'],
                // value kayitlar.odeme ana kodu (Web.Api int bekler); 1 sanal kartı (4), 2 sanal havaleyi (5) de kapsar.
                ['id' => 1, 'name' => 'Kredi Kartı (POS)', 'code' => 'credit_card', 'value' => 1],
                ['id' => 2, 'name' => 'Havale / EFT', 'code' => 'transfer', 'value' => 2],
                ['id' => 3, 'name' => 'Western', 'code' => 'western', 'value' => 3],
                ['id' => 6, 'name' => 'Nakit', 'code' => 'cash', 'value' => 6],
            ],
            'paidStatuses' => [
                ['id' => 'all', 'name' => 'Tümü', 'value' => null],
                ['id' => 'paid', 'name' => 'Ödenen', 'value' => 1],
                ['id' => 'pending', 'name' => 'Bekleyen', 'value' => 0],
            ],
            'dateTypes' => [
                ['id' => 'rez_tarihi', 'name' => 'Giriş Tarihi (rez_tarihi)', 'value' => 'rez_tarihi'],
                ['id' => 'gelecek_tarih', 'name' => 'Çıkış Tarihi (gelecek_tarih)', 'value' => 'gelecek_tarih'],
                ['id' => 'islem_tarihi', 'name' => 'İşlem Tarihi (islem_tarihi)', 'value' => 'islem_tarihi'],
            ],
        ]);
    }

    /**
     * Ödeme raporundaki tek "Ödeme Şekli" değeri: "Vakıf Pos", "Halk Havale", "Western · Ayşe", "Nakit".
     * kayitlar.odeme: 1 Kart, 2 Havale, 3 Western, 4 Sanal Kart, 5 Sanal Havale, 6 Nakit.
     */
    private function paymentChannelLabel(int $odeme, string $posName, string $bankName, string $note): string
    {
        switch ($odeme) {
            case 1:
            case 4:
                $pos = $this->shortBankName($posName);
                $label = $pos !== '' ? $pos . ' Pos' : 'Kredi Kartı';
                break;
            case 2:
            case 5:
                $bank = $this->shortBankName($bankName);
                $label = $bank !== '' ? $bank . ' Havale' : 'Havale';
                break;
            case 3:
                $label = 'Western';
                break;
            case 6:
                $label = 'Nakit';
                break;
            default:
                $label = '-';
        }
        if ($note !== '' && $label !== '-') {
            $label .= ' · ' . $note;
        }

        return $label;
    }

    /**
     * POS / banka adını kısaltır: "T. Vakıflar Bankası Sanal POS" -> "Vakıf", "Türkiye Halk Bankası A.Ş." -> "Halk".
     * Bilinen bankalar sabit kısa ada çevrilir; bilinmeyende sadece genel ekler atılır.
     */
    private function shortBankName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '') {
            return '';
        }
        $key = mb_strtolower(strtr($name, ['I' => 'ı', 'İ' => 'i']), 'UTF-8');
        $known = [
            'vakıf' => 'Vakıf', 'vakif' => 'Vakıf', 'halk' => 'Halk', 'ziraat' => 'Ziraat', 'garanti' => 'Garanti',
            'akbank' => 'Akbank', 'yapı kredi' => 'Yapı Kredi', 'yapi kredi' => 'Yapı Kredi', 'yapıkredi' => 'Yapı Kredi',
            'iş bank' => 'İş', 'is bank' => 'İş', 'işbank' => 'İş', 'isbank' => 'İş', 'qnb' => 'QNB', 'finans' => 'QNB',
            'deniz' => 'Deniz', 'kuveyt' => 'Kuveyt Türk', 'teb' => 'TEB', 'ing' => 'ING', 'enpara' => 'Enpara',
            'albaraka' => 'Albaraka', 'şekerbank' => 'Şekerbank', 'sekerbank' => 'Şekerbank', 'odea' => 'Odea',
            'iyzico' => 'İyzico', 'iyzi' => 'İyzico', 'paytr' => 'PayTR', 'param' => 'Param', 'sipay' => 'Sipay',
            'paypal' => 'PayPal', 'stripe' => 'Stripe', 'moka' => 'Moka', 'craftgate' => 'Craftgate',
        ];
        foreach ($known as $needle => $short) {
            if (preg_match('/(^|[^\p{L}])' . preg_quote($needle, '/') . '/u', $key)) {
                return $short;
            }
        }
        $clean = preg_replace('/\b(sanal\s*pos|pos|t\.a\.ş\.?|a\.ş\.?|türkiye|t\.)\b/iu', '', $name) ?? $name;
        $clean = preg_replace('/\s*(bankası|bank)\s*$/iu', '', trim($clean)) ?? $clean;
        $clean = trim($clean, " \t-.,");

        return $clean !== '' ? $clean : $name;
    }

    private function hasVirtualPosTable(PDO $pdo): bool
    {
        try {
            $stmt = $pdo->query("SELECT 1 FROM sys.objects WHERE object_id = OBJECT_ID(N'Finance.VirtualPos') AND type = 'U'");
            return $stmt && (bool) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @return array<int,array{id:int,name:string,code:string}>
     */
    private function fetchSitesList(PDO $pdo): array
    {
        $hasSiteTable = $this->hasTable($pdo, 'site');
        $hasSitesTable = $this->hasTable($pdo, 'sites');
        if (!$hasSiteTable && !$hasSitesTable) {
            return [
                ['id' => 1, 'name' => 'Site 1', 'code' => 'S1'],
            ];
        }

        $table = $hasSiteTable ? 'dbo.site' : 'dbo.sites';
        try {
            $stmt = $pdo->query("SELECT * FROM {$table}");
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $sites = [];
            foreach ($rows as $r) {
                $id = (int) ($r['id'] ?? ($r['Sites'] ?? ($r['site_id'] ?? 0)));
                $name = trim((string) ($r['site'] ?? ($r['siteadi'] ?? ($r['name'] ?? ''))));
                $kisa = trim((string) ($r['kisa'] ?? ($r['code'] ?? $name)));
                if ($id > 0) {
                    $sites[] = [
                        'id' => $id,
                        'name' => $name !== '' ? $name : ('Site ' . $id),
                        'code' => $kisa !== '' ? $kisa : (string) $id,
                    ];
                }
            }
            return $sites;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Kasa / Ödeme raporu kayıt güncelleme: Ödendi durumu ve not güncellemesi.
     *
     * @Post("vault/update")
     * @body id int required Rezervasyon kimliği
     * @body paid_status bool|int Ödendi durumu (1/0, true/false)
     * @body odendi bool|int Alternatif ödendi alanı
     * @body not string Not metni (kayitlar.oznot)
     * @body note string Alternatif not alanı
     * @body odeme_notu string Ödeme notu (kayitlar.odeme_notu; ör. Western'i teslim alan kişi)
     */
    public function vaultUpdate(): void
    {
        $pdo = $this->db->pdo();

        $id = (int) ($this->request->input('id')
            ?? 0);

        if ($id <= 0) {
            throw new HttpException('Geçerli bir rezervasyon ID (id) belirtilmelidir.', 'VALIDATION_ERROR', 422);
        }

        $hasOdendi = $this->hasColumn($pdo, 'kayitlar', 'odendi');
        $hasOznot = $this->hasColumn($pdo, 'kayitlar', 'oznot');
        $stmt = $pdo->prepare('SELECT id, evid, site, musteri, toplam_tutar, '
            . $this->kayitlarColumnSql($pdo, 'kazancorani') . ' AS kazancorani FROM dbo.kayitlar k WHERE k.id = :id');
        $stmt->execute([':id' => $id]);
        $reservation = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$reservation) {
            throw new HttpException('Rezervasyon bulunamadı.', 'NOT_FOUND', 404);
        }

        $hasPaidStatus = false;
        $newPaid = null;
        foreach (['paid_status'] as $key) {
            $val = $this->request->input($key) ?? $this->request->query($key);
            if ($val !== null) {
                $hasPaidStatus = true;
                if (is_bool($val)) {
                    $newPaid = $val ? 1 : 0;
                } else {
                    $vStr = strtolower(trim((string) $val));
                    $newPaid = in_array($vStr, ['true'], true) ? 1 : 0;
                }
                break;
            }
        }

        $hasNote = false;
        $newNote = null;
        foreach (['oz_not'] as $key) {
            $val = $this->request->input($key) ?? $this->request->query($key);
            if ($val !== null) {
                $hasNote = true;
                $newNote = trim((string) $val);
                break;
            }
        }

        $hasPaymentNote = false;
        $newPaymentNote = null;
        $val = $this->request->input('odeme_notu') ?? $this->request->query('odeme_notu');
        if ($val !== null) {
            $hasPaymentNote = true;
            $newPaymentNote = mb_substr(trim((string) $val), 0, 100, 'UTF-8');
        }
        if ($hasPaymentNote && !$this->hasColumn($pdo, 'kayitlar', 'odeme_notu')) {
            throw new HttpException('Bu sitede ödeme notu tutulmuyor (kayitlar.odeme_notu kolonu yok).', 'NOT_SUPPORTED', 422);
        }

        if ($hasPaidStatus && !$hasOdendi) {
            throw new HttpException('Bu sitede ödendi bilgisi tutulmuyor (kayitlar.odendi kolonu yok).', 'NOT_SUPPORTED', 422);
        }
        if ($hasNote && !$hasOznot) {
            throw new HttpException('Bu sitede rezervasyon notu tutulmuyor (kayitlar.oznot kolonu yok).', 'NOT_SUPPORTED', 422);
        }

        if (!$hasPaidStatus && !$hasNote && !$hasPaymentNote) {
            throw new HttpException('paid_status (odendi), not (note) veya odeme_notu alanlarından en az biri gönderilmelidir.', 'VALIDATION_ERROR', 422);
        }

        // Ödendi durumu güncellemesi (odemeraporsayfasi.asp mantığı)
        if ($hasPaidStatus) {
            $upStmt = $pdo->prepare('UPDATE dbo.kayitlar SET odendi = :odendi WHERE id = :id');
            $upStmt->execute([':odendi' => $newPaid, ':id' => $id]);

            // safeVilla tablosu varsa cari/kasa kaydı güncelle
            if ($this->hasTable($pdo, 'safeVilla')) {
                $safeText = $id . ' - Ev Sahibi Ödemesi';
                $delSafe = $pdo->prepare('DELETE FROM dbo.safeVilla WHERE kayitId = :id AND text = :text');
                $delSafe->execute([':id' => $id, ':text' => $safeText]);

                if ($newPaid === 1) {
                    $payout = 0.0;
                    if ($this->hasTable($pdo, 'kayitlar_odeme')) {
                        $koStmt = $pdo->prepare('SELECT evsahibi_kalan, toplam_tutar, kazanc_tutari FROM dbo.kayitlar_odeme WHERE kayitid = :id');
                        $koStmt->execute([':id' => $id]);
                        $koRow = $koStmt->fetch(PDO::FETCH_ASSOC);
                        if ($koRow && isset($koRow['evsahibi_kalan']) && is_numeric($koRow['evsahibi_kalan'])) {
                            $payout = (float) $koRow['evsahibi_kalan'];
                        } elseif ($koRow && isset($koRow['toplam_tutar']) && is_numeric($koRow['toplam_tutar'])) {
                            $payout = (float) $koRow['toplam_tutar'] - (float) ($koRow['kazanc_tutari'] ?? 0);
                        }
                    }

                    if ($payout <= 0) {
                        $toplamTutar = (float) ($reservation['toplam_tutar'] ?? 0);
                        $kazancOrani = (float) ($reservation['kazancorani'] ?? 0);
                        $payout = $toplamTutar - ($toplamTutar / 100 * $kazancOrani);
                    }

                    $safePrice = '-' . number_format(abs($payout), 2, '.', '');
                    $insSafe = $pdo->prepare('
                        INSERT INTO dbo.safeVilla (price, kayitId, villaId, odeme, text, rate, currency)
                        VALUES (:price, :kayitId, :villaId, 1, :text, 1, \'tl\')
                    ');
                    $insSafe->execute([
                        ':price' => $safePrice,
                        ':kayitId' => $id,
                        ':villaId' => (int) ($reservation['evid'] ?? 0),
                        ':text' => $safeText,
                    ]);
                }
            }
        }

        // Not güncellemesi (kayitlar.oznot)
        if ($hasNote) {
            $noteStmt = $pdo->prepare('UPDATE dbo.kayitlar SET oznot = :not WHERE id = :id');
            $noteStmt->execute([
                ':not' => $newNote === '' ? null : $newNote,
                ':id' => $id,
            ]);
        }

        // Ödeme notu (kayitlar.odeme_notu)
        if ($hasPaymentNote) {
            $pnStmt = $pdo->prepare('UPDATE dbo.kayitlar SET odeme_notu = :notu WHERE id = :id');
            $pnStmt->execute([
                ':notu' => $newPaymentNote === '' ? null : $newPaymentNote,
                ':id' => $id,
            ]);
        }

        // Güncel durumu çek
        $fetchStmt = $pdo->prepare('SELECT k.id, ' . $this->kayitlarColumnSql($pdo, 'odendi') . ' AS odendi, '
            . $this->kayitlarColumnSql($pdo, 'oznot') . ' AS oznot, '
            . $this->kayitlarColumnSql($pdo, 'odeme_notu') . ' AS odeme_notu FROM dbo.kayitlar k WHERE k.id = :id');
        $fetchStmt->execute([':id' => $id]);
        $row = $fetchStmt->fetch(PDO::FETCH_ASSOC);

        $finalPaid = ((int) ($row['odendi'] ?? 0) === 1);
        $finalNote = trim((string) ($row['oznot'] ?? ''));

        $this->response->success([
            'id' => $id,
            'odendi' => $finalPaid,
            'paid_status' => $finalPaid,
            'not' => $finalNote,
            'odeme_notu' => trim((string) ($row['odeme_notu'] ?? '')),
            'message' => 'Rezervasyon bilgileri başarıyla güncellendi.',
        ]);
    }
}
