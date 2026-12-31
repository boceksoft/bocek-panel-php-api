<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\HomesPriceTable;
use App\Support\KtApi;
use App\Support\SchemaColumns;
use PDO;

/*
 * Villa Satışları: yöneticisi olduğumuz Kiralama Takvimi takvimlerindeki onaylı (konfirme) satışlar, komisyon ve ev
 * sahibine kalan tutarla. list: başka firmaların satışları (KT), own: kendi satışlarımız (paneldeki rezervasyonlar).
 *
 * Komisyon: kendi satışımızda rezervasyonun kazancı (kayitlar_odeme.kazanc_tutari); başka firmada ya da rezervasyonda
 * oran yoksa tutar x villanın komisyon oranı (homes.kazancorani). Ev sahibine kalan = tutar - komisyon.
 *
 * Sadece grup yöneticisi olunan takvimler listelenir ("Rez. Oluştur" butonuyla aynı kural); katılımcı olunan
 * takvimlerde başka firmaların satışı görünmemelidir.
 *
 * Kaynak Kiralama Takvimi'dir (reservation/firmsales): satışı yapan firma oradan gelir. dolu.musteri sadece firması
 * bilinmeyen (kayıtsız WhatsApp numarası) satışta yedektir: kapatan firma adını oraya yazar. Rezervasyon panele işlenince
 * müşteri adıyla değiştiği için o durumda rezervasyonun satış kanalına ("Site" değilse) bakılır.
 *
 * KT satış tutarını vermez. Tutar sırası:
 *   manual       elle girilen tutar (KiralamaTakvimi.FirmSales)
 *   reservation  "Rez. Oluştur" ile panele işlenmiş rezervasyonun toplam tutarı (dolu.ReservationId -> kayitlar)
 *   estimate     villanın o tarihlerdeki kendi fiyatı (site fiyat fonksiyonu; bugünkü fiyat ve indirimlerle)
 * Tutarlar villanın / rezervasyonun dövizindedir, çevrim yapılmaz.
 *
 * WhatsApp grubunda kayıtlı olmayan numaranın kapatmasını KT grup yöneticisi adına yazar; reservation/firmsales bu
 * kayıtlarda firma adını "Whatsapp", müşteri adını telefon numarası döner. Bunlar firması bilinmeyen satıştır.
 */
final class KtSalesController extends Controller
{
    private const MAX_RANGE_DAYS = 732;

    private const DATE_TYPES = ['checkin' => 'CheckIn', 'approved' => 'Approved'];

    /** Panel döviz adı / ISO kodu -> ISO kodu */
    private const CURRENCIES = [
        'tl' => 'TRY', 'try' => 'TRY',
        'dolar' => 'USD', 'usd' => 'USD',
        'euro' => 'EUR', 'eur' => 'EUR',
        'pound' => 'GBP', 'gbp' => 'GBP',
    ];

    /**
     * Başka firmaların onaylı satışları. Kendi satışlarımız gelmez (elle "kendi satışım" denenler isOwn=true ile gelir).
     *
     * @Get("list")
     * @query startDate string required Başlangıç (Y-m-d)
     * @query endDate string required Bitiş (Y-m-d, dahil; en fazla 2 yıl)
     * @query dateType string checkin (giriş tarihi, varsayılan) | approved (satış / onay tarihi)
     */
    public function list(): void
    {
        $start = $this->date('startDate');
        $end = $this->date('endDate');
        $days = (int) floor((strtotime($end) - strtotime($start)) / 86400);
        if ($days < 0) {
            throw new HttpException('Bitiş tarihi başlangıçtan önce olamaz.', 'VALIDATION', 422);
        }
        if ($days > self::MAX_RANGE_DAYS) {
            throw new HttpException('En fazla 2 yıllık aralık seçilebilir.', 'VALIDATION', 422);
        }
        $dateType = strtolower(trim((string) $this->request->query('dateType', 'checkin')));
        if (!isset(self::DATE_TYPES[$dateType])) {
            $dateType = 'checkin';
        }

        $pdo = $this->db->pdo();
        $kt = new KtApi($pdo, $this->app);
        $rows = $this->reservations($kt, $start, $end, self::DATE_TYPES[$dateType]);

        $ids = array_keys($rows);
        $overrides = $this->overrides($pdo, $ids);
        $panel = $this->panelReservations($pdo, $ids);
        $homes = $this->homes($pdo, array_column($rows, 'estateId'));
        $names = $this->calendarNames($pdo, array_keys(array_filter($rows, function (array $row): bool {
            return $row['firmName'] === null;
        })));

        $items = [];
        $toEstimate = [];
        foreach ($rows as $id => $row) {
            $home = $homes[$row['estateId']] ?? null;
            $override = $overrides[$id] ?? null;
            $reservation = $panel[$id] ?? null;

            $item = $row + [
                'homesId' => $home['homesId'] ?? null,
                'manualFirm' => false,
                'firmFromCalendar' => false,
                'isOwn' => $override['isOwn'] ?? false,
                'note' => $override['note'] ?? null,
                'siteReservationId' => $reservation['id'] ?? null,
                'amount' => null,
                'currency' => $home['currency'] ?? 'TRY',
                'amountSource' => 'none',
                'commissionRate' => ($reservation['rate'] ?? 0.0) ?: ($home['rate'] ?? 0.0),
            ];
            if ($home !== null && $home['name'] !== '') {
                $item['villaName'] = $home['name'];
            }
            if ($override !== null && $override['firmName'] !== null) {
                $item['firmName'] = $override['firmName'];
                $item['manualFirm'] = true;
            } elseif ($item['firmName'] === null && isset($names[$id])) {
                $item['firmName'] = $names[$id];
                $item['firmFromCalendar'] = true;
            }

            if ($override !== null && $override['amount'] !== null) {
                $item['amount'] = $override['amount'];
                $item['currency'] = $override['currency'] ?? $item['currency'];
                $item['amountSource'] = 'manual';
            } elseif ($reservation !== null && $reservation['amount'] > 0) {
                $item['amount'] = $reservation['amount'];
                $item['currency'] = $reservation['currency'];
                $item['amountSource'] = 'reservation';
            } elseif ($home !== null) {
                $toEstimate[$id] = ['homesId' => $home['homesId'], 'start' => $row['checkIn'], 'end' => $row['checkOut']];
            }
            $items[$id] = $item;
        }

        foreach ($this->estimates($pdo, $toEstimate) as $id => $amount) {
            if ($amount > 0) {
                $items[$id]['amount'] = $amount;
                $items[$id]['amountSource'] = 'estimate';
            }
        }

        $items = array_map([$this, 'withCommission'], $items);

        $this->response->success([
            // false: KiralamaTakvimi.FirmSales tablosu yok (setup-collums.sql); liste çalışır, elle giriş kapalı
            'editable' => $this->tableExists($pdo),
            'items' => array_values($items),
        ]);
    }

    /**
     * Yöneticisi olduğumuz takvimlerin villalarındaki kendi satışlarımız: paneldeki onaylı (dolu.durum 3) rezervasyonlar.
     * "Rez. Oluştur" ile işlenmiş başka firma satışları gelmez (list'te var).
     *
     * @Get("own")
     * @query startDate string required Başlangıç (Y-m-d)
     * @query endDate string required Bitiş (Y-m-d, dahil; en fazla 2 yıl)
     * @query dateType string checkin (giriş tarihi, varsayılan) | approved (onay tarihi)
     */
    public function own(): void
    {
        $start = $this->date('startDate');
        $end = $this->date('endDate');
        $days = (int) floor((strtotime($end) - strtotime($start)) / 86400);
        if ($days < 0 || $days > self::MAX_RANGE_DAYS) {
            throw new HttpException('Tarih aralığı geçersiz (en fazla 2 yıl).', 'VALIDATION', 422);
        }

        $pdo = $this->db->pdo();
        $kt = new KtApi($pdo, $this->app);
        $homes = [];
        foreach ($this->homes($pdo, $this->administeredEstates($kt), true) as $estateId => $list) {
            foreach ($list as $home) {
                $homes[$home['homesId']] = $home + ['estateId' => $estateId];
            }
        }
        $byApproval = strtolower(trim((string) $this->request->query('dateType', 'checkin'))) === 'approved';
        $rows = $this->ownReservations($pdo, array_keys($homes), $start, $end, $byApproval);

        // Takvimde başka firmanın olan satışlar: giriş tarihine göre sorulur, onay tarihi KT ile panelde farklı olabilir.
        $firmSales = [];
        $linked = array_filter($rows, function (array $row): bool {
            return (int) $row['ktId'] > 0;
        });
        if ($linked !== []) {
            $checkIns = array_column($linked, 'giris');
            sort($checkIns);
            $from = $checkIns[0];
            $last = $checkIns[count($checkIns) - 1];
            while ($from <= $last) {
                $to = min($last, date('Y-m-d', strtotime($from . ' +' . self::MAX_RANGE_DAYS . ' days')));
                $firmSales += $this->reservations($kt, $from, $to, 'CheckIn');
                $from = date('Y-m-d', strtotime($to . ' +1 day'));
            }
        }
        $overrides = $this->overrides($pdo, array_keys($firmSales));

        $items = [];
        foreach ($rows as $row) {
            $ktId = (int) $row['ktId'];
            if (isset($firmSales[$ktId]) && !($overrides[$ktId]['isOwn'] ?? false)) {
                continue;
            }
            $home = $homes[(int) $row['evid']];
            $amount = round((float) $row['tutar'], 2);
            $rate = (float) $row['oran'];
            $item = [
                // KT satışı değil: negatif panel id'si (elle tutar girişi yok, rezervasyondan düzeltilir)
                'reservationId' => -(int) $row['id'],
                'estateId' => $home['estateId'],
                'villaName' => $home['name'],
                'checkIn' => $row['giris'],
                'checkOut' => $row['cikis'],
                'nights' => max(0, (int) round((strtotime((string) $row['cikis']) - strtotime((string) $row['giris'])) / 86400)),
                'approvedOn' => $this->nullableDay($row['onay']),
                'firmId' => null,
                'firmName' => null,
                'whatsappPhone' => null,
                'homesId' => $home['homesId'],
                'manualFirm' => false,
                'firmFromCalendar' => false,
                'isOwn' => true,
                'note' => null,
                'siteReservationId' => (int) $row['id'],
                'amount' => $amount > 0 ? $amount : null,
                'currency' => $this->currency($row['doviz']),
                'amountSource' => $amount > 0 ? 'reservation' : 'none',
                'commissionRate' => $rate > 0 ? $rate : $home['rate'],
            ];
            // Site indirimi komisyondan düşer; oranla çarpmak yerine kayıtlı kazanç kullanılır.
            $saved = $row['kazanc'] !== null && ($rate > 0 || (float) $row['kazanc'] > 0) ? (float) $row['kazanc'] : null;
            $items[] = $this->withCommission($item, $saved);
        }

        $this->response->success([
            'items' => $items,
            // Villa seçici: satışı olmasa da yöneticisi olduğumuz takvimlere bağlı bütün villalar
            'villas' => array_values(array_map(function (array $home): array {
                return ['homesId' => $home['homesId'], 'name' => $home['name']];
            }, $homes)),
        ]);
    }

    /**
     * commission ve ownerNet (ev sahibine kalan); tutar ya da oran yoksa null.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private function withCommission(array $item, ?float $saved = null): array
    {
        $amount = $item['amount'];
        $commission = null;
        if ($amount !== null) {
            $commission = $saved !== null
                ? round($saved, 2)
                : ($item['commissionRate'] > 0 ? round($amount * $item['commissionRate'] / 100, 2) : null);
        }
        $item['commission'] = $commission;
        $item['ownerNet'] = $commission !== null ? round($amount - $commission, 2) : null;

        return $item;
    }

    /**
     * Bir satışın elle girilen tutarı, firması ve "kendi satışım" işareti. Hepsi boşsa elle girilen kayıt silinir.
     *
     * @Post("save")
     * @body reservationId int required Kiralama Takvimi ReservationId
     * @body amount float Gerçek satış tutarı; boşsa tahmini / rezervasyon tutarı kullanılır
     * @body currency string TRY|USD|EUR|GBP (amount doluysa zorunlu)
     * @body firmName string Satışı yapan firma; boşsa Kiralama Takvimi'ndeki
     * @body isOwn bool true: başka firmanın değil, kendi satışımız
     * @body note string Not
     */
    public function save(): void
    {
        $reservationId = (int) $this->request->input('reservationId', 0);
        if ($reservationId <= 0) {
            throw new HttpException('reservationId gerekli.', 'MISSING_PARAMS', 400);
        }

        $rawAmount = $this->request->input('amount');
        $amount = null;
        $currency = null;
        if ($rawAmount !== null && $rawAmount !== '') {
            if (!is_numeric($rawAmount) || (float) $rawAmount <= 0 || (float) $rawAmount > 9999999999) {
                throw new HttpException('Tutar 0\'dan büyük bir sayı olmalı.', 'VALIDATION', 422);
            }
            $amount = round((float) $rawAmount, 2);
            $currency = self::CURRENCIES[strtolower(trim((string) $this->request->input('currency', '')))] ?? null;
            if ($currency === null) {
                throw new HttpException('Para birimi geçersiz.', 'VALIDATION', 422);
            }
        }
        $firmName = $this->shortText($this->request->input('firmName'), 200);
        $note = $this->shortText($this->request->input('note'), 500);
        $isOwn = filter_var($this->request->input('isOwn', false), FILTER_VALIDATE_BOOLEAN);

        $pdo = $this->db->pdo();
        if (!$this->tableExists($pdo)) {
            throw new HttpException('Elle giriş için önce kurulum çalıştırılmalı (KiralamaTakvimi.FirmSales tablosu yok).', 'SETUP_REQUIRED', 409);
        }

        if ($amount === null && $firmName === null && $note === null && !$isOwn) {
            $pdo->prepare('DELETE FROM KiralamaTakvimi.FirmSales WHERE ReservationId = ?')->execute([$reservationId]);
        } else {
            $values = [$amount === null ? null : number_format($amount, 2, '.', ''), $currency, $firmName, $isOwn ? 1 : 0, $note];
            $update = $pdo->prepare(
                'UPDATE KiralamaTakvimi.FirmSales
                 SET Amount = ?, CurrencyCode = ?, FirmName = ?, IsOwn = ?, Note = ?, UpdatedOn = GETDATE()
                 WHERE ReservationId = ?'
            );
            $update->execute(array_merge($values, [$reservationId]));
            if ($update->rowCount() === 0) {
                $pdo->prepare(
                    'INSERT INTO KiralamaTakvimi.FirmSales (Amount, CurrencyCode, FirmName, IsOwn, Note, ReservationId)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute(array_merge($values, [$reservationId]));
            }
        }

        $this->response->success(['reservationId' => $reservationId]);
    }

    // ---------------------------------------------------------------- Kiralama Takvimi

    /**
     * Başka firmaların (ve firması bilinmeyen numaraların) onaylı rezervasyonları, ReservationId anahtarıyla.
     * reservation/list yedek olarak kullanılmaz: orada takvim yöneticisi dönmediği için yetki burada doğrulanamaz.
     *
     * @return array<int,array<string,mixed>>
     */
    private function reservations(KtApi $kt, string $start, string $end, string $dateType): array
    {
        try {
            $response = $kt->request('GET', 'reservation/firmsales', [
                'startDate' => $start,
                'endDate' => $end,
                'dateType' => $dateType,
            ], null, 60);
        } catch (HttpException $e) {
            if (strpos($e->getMessage(), 'HTTP 404') !== false) {
                throw new HttpException(
                    'Kiralama Takvimi bu raporu henüz desteklemiyor (Reservation/FirmSales yayında değil).',
                    'KT_REQUEST_FAILED',
                    502
                );
            }
            throw $e;
        }

        $data = $this->value($response, 'Data');
        $ownId = (int) $kt->establishmentId();
        $rows = [];
        foreach (is_array($data) ? $data : [] as $raw) {
            $row = $this->reservationRow((array) $raw, $ownId);
            if ($row !== null) {
                $rows[$row['reservationId']] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>|null Takvimin yöneticisi değilsek ya da kendi satışımızsa null
     */
    private function reservationRow(array $raw, int $ownId): ?array
    {
        $id = (int) $this->value($raw, 'ReservationId');
        $checkIn = substr((string) $this->value($raw, 'CheckInDate'), 0, 10);
        $checkOut = substr((string) $this->value($raw, 'CheckOutDate'), 0, 10);
        if ($id <= 0 || !$this->isDate($checkIn) || !$this->isDate($checkOut)) {
            return null;
        }

        // KT zaten süzer; yönetici bilgisi gelmez ya da farklıysa satır gösterilmez.
        if ($ownId <= 0 || (int) $this->value($raw, 'EstateAdministratorId') !== $ownId) {
            return null;
        }

        $firmId = (int) $this->value($raw, 'EstablishmentId');
        $firmName = $this->shortText($this->value($raw, 'EstablishmentName'), 200);
        $unknownPhone = null;
        if ($firmName === 'Whatsapp') {
            // Kayıtsız WhatsApp numarası; EstablishmentId grup yöneticisini gösterir, satan firma değildir.
            $unknownPhone = $this->shortText($this->value($raw, 'CustomerFullName'), 50);
            $firmId = 0;
            $firmName = null;
        } elseif ($firmId === $ownId || (int) $this->value($raw, 'SecondEstablishmentId') === $ownId) {
            return null;
        }

        return [
            'reservationId' => $id,
            'estateId' => (int) $this->value($raw, 'EstateId'),
            'villaName' => (string) $this->value($raw, 'EstateTitle'),
            'checkIn' => $checkIn,
            'checkOut' => $checkOut,
            'nights' => max(0, (int) round((strtotime($checkOut) - strtotime($checkIn)) / 86400)),
            'approvedOn' => $this->nullableDay($this->value($raw, 'ApprovedOn')),
            'firmId' => $firmId > 0 ? $firmId : null,
            // null: firması bilinmiyor
            'firmName' => $firmName,
            'whatsappPhone' => $unknownPhone,
        ];
    }

    /**
     * Yöneticisi olduğumuz takvimlerin EstateId'leri.
     *
     * @return int[]
     */
    private function administeredEstates(KtApi $kt): array
    {
        $ownId = (int) $kt->establishmentId();
        $ids = [];
        $size = 200;
        for ($page = 1; $page <= 50; $page++) {
            $response = $kt->request('GET', 'estate/list', ['estateJoinType' => 'Created', 'orderByDesc' => 'true', 'page' => $page, 'itemCount' => $size], null, 60);
            $data = $this->value($response, 'Data');
            $data = is_array($data) ? $data : [];
            foreach ($data as $raw) {
                if ($ownId > 0 && (int) $this->value((array) $raw, 'EstablishmentId') === $ownId) {
                    $ids[] = (int) $this->value((array) $raw, 'EstateId');
                }
            }
            if (count($data) < $size) {
                break;
            }
        }

        return array_values(array_unique($ids));
    }

    // ---------------------------------------------------------------- site veritabanı

    /**
     * Villaların aralıktaki onaylı rezervasyonları.
     *
     * @param int[] $homeIds
     * @return array<int,array<string,mixed>>
     */
    private function ownReservations(PDO $pdo, array $homeIds, string $start, string $end, bool $byApproval): array
    {
        $approval = 'CAST(k.son_durum_guncelleme AS date)';
        if (SchemaColumns::exists($pdo, 'dbo.kayitlar', 'onaylanmaTarihi')) {
            // Raporlardaki onay tarihi kuralı (ReportsController::potentialResultDaySql)
            $second = SchemaColumns::exists($pdo, 'dbo.kayitlar', 'onaylanmaTarihi2') ? 'TRY_CONVERT(date, k.onaylanmaTarihi2), ' : '';
            $approval = "COALESCE({$second}CASE WHEN CHARINDEX('-', k.onaylanmaTarihi) > 0 THEN TRY_CONVERT(date, k.onaylanmaTarihi, 102)
                ELSE TRY_CONVERT(date, k.onaylanmaTarihi, 103) END, {$approval})";
        }
        $day = $byApproval ? $approval : 'CAST(k.rez_tarihi AS date)';
        $ktId = SchemaColumns::exists($pdo, 'dbo.dolu', 'ReservationId') ? 'ISNULL(d.ReservationId, 0)' : '0';

        $rows = [];
        foreach (array_chunk($homeIds, 1000) as $chunk) {
            // Tarihler isDate ile doğrulandı, id'ler int.
            $sql = "SELECT k.id, k.evid, k.doviz, {$ktId} AS ktId,
                        CONVERT(varchar(10), k.rez_tarihi, 23) AS giris, CONVERT(varchar(10), k.gelecek_tarih, 23) AS cikis,
                        CONVERT(varchar(10), {$approval}, 23) AS onay,
                        TRY_CONVERT(float, dbo.fnTemizle(k.toplam_tutar)) AS tutar,
                        ISNULL(TRY_CONVERT(float, k.kazancorani), 0) AS oran, ko.kazanc_tutari AS kazanc
                    FROM kayitlar k
                    INNER JOIN dolu d ON d.kayitid = k.id
                    LEFT JOIN kayitlar_odeme ko ON ko.kayitid = k.id
                    WHERE d.durum = 3 AND k.evid IN (" . $this->intList($chunk) . ")
                      AND {$day} >= CONVERT(date, '{$start}', 23) AND {$day} <= CONVERT(date, '{$end}', 23)
                    ORDER BY k.id";
            foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rows[(int) $row['id']] = $row;
            }
        }

        return $rows;
    }

    /** Villanın komisyon oranı (SQL): önce site sonekli kolon, boşsa ana kolon. */
    private function villaRateSql(PDO $pdo): string
    {
        $config = is_array($this->app['reservation_discount'] ?? null) ? $this->app['reservation_discount'] : [];
        $column = (string) ($config['villa_commission_column'] ?? 'kazancorani');
        $site = defined('PRICE_SITE') ? max(1, (int) constant('PRICE_SITE')) : 1;
        $suffixes = is_array($this->app['site_column_suffixes'] ?? null) ? $this->app['site_column_suffixes'] : [1 => '', 2 => '_s2', 3 => '_s3'];
        $parts = [];
        foreach (array_unique([$column . ($suffixes[$site] ?? ''), $column]) as $name) {
            if (preg_match('/^[A-Za-z0-9_]+$/', $name) === 1 && SchemaColumns::exists($pdo, 'dbo.homes', $name)) {
                $parts[] = "NULLIF(TRY_CONVERT(float, h.[{$name}]), 0)";
            }
        }

        return 'COALESCE(' . implode(', ', array_merge($parts, ['0', '0'])) . ')';
    }

    /**
     * @param int[] $ids
     * @return array<int,array{amount:?float,currency:?string,firmName:?string,isOwn:bool,note:?string}>
     */
    private function overrides(PDO $pdo, array $ids): array
    {
        if ($ids === [] || !$this->tableExists($pdo)) {
            return [];
        }
        $map = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $sql = 'SELECT ReservationId, Amount, CurrencyCode, FirmName, IsOwn, Note
                    FROM KiralamaTakvimi.FirmSales WHERE ReservationId IN (' . $this->intList($chunk) . ')';
            foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $map[(int) $row['ReservationId']] = [
                    'amount' => $row['Amount'] !== null ? (float) $row['Amount'] : null,
                    'currency' => $row['CurrencyCode'] !== null ? (string) $row['CurrencyCode'] : null,
                    'firmName' => $this->shortText($row['FirmName'], 200),
                    'isOwn' => (int) $row['IsOwn'] === 1,
                    'note' => $this->shortText($row['Note'], 500),
                ];
            }
        }

        return $map;
    }

    /**
     * "Rez. Oluştur" ile panele işlenmiş olanlar: KT ReservationId => panel rezervasyonu.
     *
     * @param int[] $ids
     * @return array<int,array{id:int,amount:float,currency:string,rate:float}>
     */
    private function panelReservations(PDO $pdo, array $ids): array
    {
        if ($ids === [] || !SchemaColumns::exists($pdo, 'dbo.dolu', 'ReservationId')) {
            return [];
        }
        $map = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $sql = 'SELECT d.ReservationId, k.id, k.doviz, TRY_CONVERT(float, dbo.fnTemizle(k.toplam_tutar)) AS tutar,
                        ISNULL(TRY_CONVERT(float, k.kazancorani), 0) AS oran
                    FROM dolu d INNER JOIN kayitlar k ON k.id = d.kayitid
                    WHERE d.kayitid > 0 AND d.ReservationId IN (' . $this->intList($chunk) . ')
                    ORDER BY d.id';
            foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $map[(int) $row['ReservationId']] = [
                    'id' => (int) $row['id'],
                    'amount' => round((float) $row['tutar'], 2),
                    'currency' => $this->currency($row['doviz']),
                    'rate' => (float) $row['oran'],
                ];
            }
        }

        return $map;
    }

    /**
     * Firması bilinmeyen satışlarda takvimdeki (dolu) ad: KT ReservationId => ad. Telefon numarası ve maskeli ad alınmaz.
     *
     * @param int[] $ids
     * @return array<int,string>
     */
    private function calendarNames(PDO $pdo, array $ids): array
    {
        if ($ids === [] || !SchemaColumns::exists($pdo, 'dbo.dolu', 'ReservationId')) {
            return [];
        }
        $map = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $sql = "SELECT d.ReservationId, CASE WHEN k.id IS NULL THEN d.musteri WHEN LTRIM(RTRIM(sk.baslik)) NOT IN (N'Site', N'SİTE') THEN sk.baslik END AS ad
                    FROM dolu d
                    LEFT JOIN kayitlar k ON k.id = d.kayitid AND d.kayitid > 0
                    LEFT JOIN satis_kanallari sk ON sk.id = k.satis_kanallari_id
                    WHERE d.ReservationId IN (" . $this->intList($chunk) . ')
                    ORDER BY d.id';
            foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $name = html_entity_decode((string) $row['ad'], ENT_QUOTES, 'UTF-8');
                $name = $this->shortText(preg_replace('/\s+/u', ' ', $name), 200);
                if ($name !== null && preg_match('/\p{L}{2}/u', $name) === 1 && strpos($name, '*') === false
                    && stripos($name, 'whatsapp') === false
                ) {
                    $map[(int) $row['ReservationId']] = $name;
                }
            }
        }

        return $map;
    }

    /**
     * EstateId => sitedeki villa (ilk bağlı villa); $all ise takvime bağlı bütün villalar (liste).
     *
     * @param int[] $estateIds
     * @return array<int,array<string,mixed>> homesId, name, currency, rate (komisyon %)
     */
    private function homes(PDO $pdo, array $estateIds, bool $all = false): array
    {
        $estateIds = array_values(array_unique(array_filter(array_map('intval', $estateIds))));
        if ($estateIds === [] || !SchemaColumns::exists($pdo, 'KiralamaTakvimi.CalendarHomes', 'EstateId')) {
            return [];
        }
        $title = $this->homeTitleSql('h', 'h.baslik');
        $rate = $this->villaRateSql($pdo);
        $map = [];
        foreach (array_chunk($estateIds, 1000) as $chunk) {
            $sql = "SELECT ch.EstateId, h.id, h.doviz, {$title} AS VillaName, {$rate} AS oran
                    FROM KiralamaTakvimi.CalendarHomes ch INNER JOIN homes h ON h.id = ch.homesId
                    WHERE ch.EstateId IN (" . $this->intList($chunk) . ')
                    ORDER BY ch.homesId';
            foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $estateId = (int) $row['EstateId'];
                $home = [
                    'homesId' => (int) $row['id'],
                    'name' => trim((string) $row['VillaName']),
                    'currency' => $this->currency($row['doviz']),
                    'rate' => (float) $row['oran'],
                ];
                if ($all) {
                    $map[$estateId][] = $home;
                } elseif (!isset($map[$estateId])) {
                    $map[$estateId] = $home;
                }
            }
        }

        return $map;
    }

    /**
     * Villanın kendi fiyatıyla konaklama tutarı (villanın dövizinde). Fiyatı olmayan tarih 0 döner.
     * Fiyatlar toplu sorguyla fonksiyondan alınır; tarihi farklı biçimli ya da hafta sonu fiyatlı villalar
     * CalculateController ile aynı kuralla PHP'de hesaplanır.
     *
     * @param array<int,array{homesId:int,start:string,end:string}> $stays
     * @return array<int,float>
     */
    private function estimates(PDO $pdo, array $stays): array
    {
        $stays = array_filter($stays, function (array $s): bool {
            return $s['end'] > $s['start'];
        });
        if ($stays === []) {
            return [];
        }
        $site = !empty($this->app['calculate_prices_same_across_sites'])
            ? 1
            : (defined('PRICE_SITE') ? max(1, (int) constant('PRICE_SITE')) : 1);
        $weekend = HomesPriceTable::weekendEnabled($pdo, $this->app);

        $phpHomes = $this->nonStandardDateHomes($pdo, array_column($stays, 'homesId'), $site);

        $result = [];
        $batch = [];
        foreach ($stays as $id => $s) {
            if (isset($phpHomes[$s['homesId']])
                || ($weekend && HomesPriceTable::hasWeekendPrices($pdo, $s['homesId'], $site, $s['start'], $s['end']))
            ) {
                $total = HomesPriceTable::calculate($pdo, $s['start'], $s['end'], $s['homesId'], $site, $weekend);
                $result[$id] = round((float) $total['ToplamTutar']);
            } else {
                // Tarihler isDate ile doğrulandı, sayılar int: sorguya doğrudan yazılabilir.
                $batch[] = sprintf("(%d, CONVERT(date, '%s', 23), CONVERT(date, '%s', 23), %d)", $id, $s['start'], $s['end'], $s['homesId']);
            }
        }
        foreach (array_chunk($batch, 500) as $chunk) {
            $sql = 'SELECT v.rid, f.ToplamTutar
                    FROM (VALUES ' . implode(', ', $chunk) . ') v (rid, t1, t2, homeId)
                    CROSS APPLY dbo.Natsisa_Fn_yenifiyathesapla_tablo(v.t1, v.t2, v.homeId, ' . $site . ') f';
            foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $result[(int) $row['rid']] = round((float) $row['ToplamTutar']);
            }
        }

        return $result;
    }

    /**
     * HomesPriceTable::hasNonStandardDates kuralının toplu hali (villa başına sorgu atılmaz).
     *
     * @param int[] $homeIds
     * @return array<int,bool> Fiyat fonksiyonunun hata vereceği villalar
     */
    private function nonStandardDateHomes(PDO $pdo, array $homeIds, int $site): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $homeIds))), 1000) as $chunk) {
            $in = $this->intList($chunk);
            $sql = "SELECT islem_id FROM sezonlar
                    WHERE site = {$site} AND islem = 'emlak' AND islem_id IN ({$in}) AND LEN(tarih1) >= 8
                      AND (TRY_CONVERT(date, tarih1, 104) IS NULL OR TRY_CONVERT(date, tarih2, 104) IS NULL)
                    UNION
                    SELECT islem_id FROM sonDakika
                    WHERE site = {$site} AND islem_id IN ({$in})
                      AND (TRY_CONVERT(date, tarih1, 104) IS NULL OR TRY_CONVERT(date, tarih2, 104) IS NULL)";
            foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $homeId) {
                $result[(int) $homeId] = true;
            }
        }

        return $result;
    }

    // ---------------------------------------------------------------- yardımcılar

    private function tableExists(PDO $pdo): bool
    {
        return SchemaColumns::exists($pdo, 'KiralamaTakvimi.FirmSales', 'ReservationId');
    }

    private function date(string $key): string
    {
        $value = trim((string) $this->request->query($key, ''));
        if (!$this->isDate($value)) {
            throw new HttpException($key . ' gerekli (Y-m-d).', 'VALIDATION', 422);
        }

        return $value;
    }

    private function isDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @param mixed $value */
    private function nullableDay($value): ?string
    {
        $day = substr((string) $value, 0, 10);

        return $this->isDate($day) && $day > '1900-01-01' ? $day : null;
    }

    /** @param mixed $value */
    private function currency($value): string
    {
        return self::CURRENCIES[strtolower(trim((string) $value))] ?? 'TRY';
    }

    /** @param mixed $value */
    private function shortText($value, int $max): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value !== '' ? mb_substr($value, 0, $max) : null;
    }

    /** @param int[] $ids */
    private function intList(array $ids): string
    {
        return implode(',', array_map('intval', $ids));
    }

    /**
     * Büyük / küçük harf duyarsız anahtar okuma (KT PascalCase döner).
     *
     * @return mixed
     */
    private function value(array $row, string $key)
    {
        if (array_key_exists($key, $row)) {
            return $row[$key];
        }
        foreach ($row as $name => $value) {
            if (strcasecmp((string) $name, $key) === 0) {
                return $value;
            }
        }

        return null;
    }
}
