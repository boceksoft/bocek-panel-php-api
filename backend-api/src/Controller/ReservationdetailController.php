<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use PDO;
use App\Support\HomesCode;
use App\Support\ReservationDiscountModel;
use App\Support\ReservationPoolColumns;
use App\Support\Uploads;

/*
 * Rezervasyon detay kaynaÄŸÄ±.
 * ASP siparis_detaylari.asp  ekranÄ±nÄ±n okuduÄŸu verileri JSON olarak dÃ¶ner.
 */
final class ReservationdetailController extends Controller
{
    /** reservation_extras varsayılanları (config/app.php ile aynı; villavillam / boceksoft-vv paneli). */
    private const EXTRAS_DEFAULTS = [
        'cleaning' => ['enabled' => 'auto', 'amount_column' => 'temizlik'],
        'electricity' => ['enabled' => 'auto', 'amount_column' => 'elektrik'],
        'pool' => ['enabled' => 'auto', 'flag_column' => 'isitmaliHavuzBool', 'amount_column' => 'isitmaliHavuz'],
        'extra_payments' => [
            'enabled' => 'auto',
            'sources' => ['Reservation.vw_ReservationExtraPayments', 'Reservation.ReservationExtraPayments'],
            'reservation_column' => 'ReservationId',
            'columns' => [
                'id' => 'PaymentId', 'title' => 'Title', 'type' => 'Type', 'night' => 'Night',
                'amount' => 'Amount', 'total' => 'TotalAmount', 'symbol' => 'Symbol', 'currency' => 'CurrencyCode',
            ],
        ],
        // Eski sistem: kayitlar.ekucretler = "başlık;/tutar&&başlık;/tutar" (salt okunur gösterilir).
        'legacy' => ['enabled' => 'auto', 'column' => 'ekucretler', 'item_separator' => '&&', 'field_separator' => ';/'],
    ];

    /**
     * Rezervasyon detaylarÄ±nÄ± dÃ¶ner.
     *
     * @Get
     * @query id int required Rezervasyon kimliÄŸi
     */
    public function index(): void
    {
        if ($this->request->query('btrans_ajax') === 'ibansec') {
            $this->ibansec();
            return;
        }

        $id = (int) $this->request->query('id', 0);
        if ($id <= 0) {
            throw new HttpException('LÃ¼tfen geÃ§erli bir rezervasyon ID gÃ¶nderin.', 'VALIDATION', 422);
        }

        $pdo = $this->db->pdo();

        $reservation = $this->fetchReservation($pdo, $id);
        if (!$reservation) {
            throw new HttpException('Belirtilen ID ile rezervasyon bulunamadÄ±.', 'NOT_FOUND', 404);
        }

        $homeId = isset($reservation['evid']) ? (int) $reservation['evid'] : 0;
        $dolu = $this->fetchOne($pdo, 'SELECT * FROM dolu WHERE kayitid = :id', [':id' => $id]);
        $villa = $homeId > 0
            ? $this->fetchOne(
                $pdo,
                "SELECT *,
                        ISNULL(evsahibi, '0') AS evsahibi,
                        ISNULL((SELECT baslik FROM tip WHERE id = homes.emlak_tipi), '') AS emlak_tipi_baslik,
                        ISNULL((SELECT baslik FROM destinations WHERE id = homes.emlak_bolgesi), '') AS emlak_bolgesi_baslik
                 FROM homes
                 WHERE id = :id",
                [':id' => $homeId]
            )
            : null;

        $owner = null;
        if ($villa && isset($villa['evsahibi']) && (int) $villa['evsahibi'] > 0) {
            $owner = $this->fetchOne($pdo, 'SELECT * FROM kullanici WHERE id = :id', [':id' => (int) $villa['evsahibi']]);
        }

        $calendarResponse = $this->fetchOne(
            $pdo,
            'SELECT * FROM KiralamaTakvimi.Response WHERE kayitlarId = :id',
            [':id' => $id]
        );
        $calendarHome = $homeId > 0
            ? $this->fetchOne($pdo, 'SELECT * FROM KiralamaTakvimi.CalendarHomes WHERE homesId = :id', [':id' => $homeId])
            : null;

        $personInfoList = $this->fetchPersonInfoList($pdo, $id);
        $personInfo = $personInfoList !== [] ? $personInfoList[0] : false;
        $partialPayments = $this->fetchAll(
            $pdo,
            "SELECT *,
                    CASE
                        WHEN odendi = 1 THEN '<span class=''btn btn-xs btn-success''>Ödendi</span>'
                        ELSE '<span class=''btn btn-xs btn-danger''>Ödenmedi</span>'
                    END AS durum,
                    CONVERT(varchar, tarih, 104) AS tarih
             FROM parcaliOdeme
             WHERE kayitlarId = :id",
            [':id' => $id]
        );

        $documentLogs = $this->configBool('reservation_detail_use_islem_kaydi', true)
            ? $this->fetchDocumentLogs($pdo, $id)
            : [];
        $documentState = $this->fetchOne($pdo, 'SELECT * FROM belge_kayitlari WHERE musteriid = :id', [':id' => $id]);

        $latestLog = $this->fetchOne(
            $pdo,
            "SELECT TOP 1 *,
                    (SELECT TOP 1 ad + ' ' + soyad FROM kullanici WHERE kullanici.id = kullanici_log_kaydi.kullanici_id) AS u
             FROM kullanici_log_kaydi
             WHERE islm = 'rezervasyon' AND islm_id = :id
             ORDER BY id DESC",
            [':id' => $id]
        );

        $activityLogs = $this->fetchActivityLogs($pdo, $id);

        $nextReservation = $this->fetchOne(
            $pdo,
            'SELECT id, site FROM kayitlar WHERE AcikRezervasyonId = :id',
            [':id' => $id]
        );

        $accounts = [
            'site' => $this->fetchAll($pdo, 'SELECT * FROM hesaplar WHERE kullanici = 0 ORDER BY banka ASC'),
            'site_ordered' => $this->fetchAll($pdo, 'SELECT * FROM hesaplar WHERE kullanici = 0 ORDER BY siralama ASC'),
            'owner' => [],
        ];
        if ($villa && isset($villa['evsahibi'])) {
            $accounts['owner'] = $this->fetchAll(
                $pdo,
                'SELECT * FROM hesaplar WHERE kullanici = :ownerId ORDER BY siralama ASC',
                [':ownerId' => (int) $villa['evsahibi']]
            );
        }

        // IP engeli (dbo.blockList, eski panel). Tablo olmayan sitede boş; ilk engellemede oluşturulur (reservation-operations/ip-block).
        $blockInfo = [];
        $reservationIp = is_array($reservation) ? $this->reservationIpFromRow($reservation) : '';
        if (is_array($reservation) && $reservationIp !== '' && trim((string) ($reservation['ip'] ?? '')) === '') {
            $reservation['ip'] = $reservationIp;
        }
        $blockListExists = $this->tableColumns($pdo, 'dbo', 'blockList') !== [];
        if ($reservationIp !== '' && $blockListExists) {
            $blockInfo = $this->fetchAll(
                $pdo,
                "SELECT DATEADD(MINUTE, [minute], modifiedDate) AS blockEndDate,
                        CONVERT(varchar(19), DATEADD(MINUTE, ISNULL([minute], 0), modifiedDate), 120) AS natsisaBitis,
                        CASE WHEN ISNULL([minute], 0) > 0 AND DATEADD(MINUTE, [minute], modifiedDate) >= GETDATE()
                             THEN 1 ELSE 0 END AS natsisaAktif,
                        *
                 FROM blockList
                 WHERE ip = :ip",
                [':ip' => $reservationIp]
            );
        }

        // Yeni sistem misafir/fatura tabloları (siparis_detaylari.asp "Kişi Bilgileri" / "Fatura Bilgileri").
        // Tablo olmayan sitede boş döner; tablolar POST /setup/reservation-guests (veya /setup/collums) ile kurulur.
        // Bazı sitelerde tablo var ama kolon eksik olabilir: okuma sadece mevcut kolonlarla yapılır.
        $passengerColumns = $this->tableColumns($pdo, 'Reservation', 'passengerInformation');
        $invoiceColumns = $this->tableColumns($pdo, 'Reservation', 'InvoiceData');
        $missingGuestColumns = $this->missingGuestColumns($passengerColumns, $invoiceColumns);
        $guestTablesReady = $missingGuestColumns === [];
        $passengers = $this->fetchPassengerInformation($pdo, $id, $passengerColumns);
        $invoice = $this->fetchInvoiceData($pdo, $id, $invoiceColumns);

        $personCountInfo = $this->personCountInfo($reservation, $personInfo ?: []);
        $detailSections = $this->detailSections(
            $reservation,
            $dolu ?: [],
            $villa ?: [],
            $personCountInfo,
            $documentLogs,
            $documentState ?: [],
            $personInfoList
        );
        $detailSections['yolcuBilgileri'] = $passengers;
        $detailSections['faturaBilgileri'] = $invoice;
        $detailSections['misafirTablolariHazir'] = $guestTablesReady;
        // Eksik tablo/kolonlar (örn. "Reservation.passengerInformation" veya "Reservation.InvoiceData.mesaj").
        $detailSections['misafirTablolariEksik'] = $missingGuestColumns;
        // Eski sistem (kisi_bilgileri) kaydı var mı: varsa "misafirler" eski kayıttır, salt okunur gösterilir.
        $detailSections['eskiKisiBilgileriVar'] = $personInfoList !== [];
        // Operasyon: arandı, görevli (Natsisa kullanıcısı; eski panel metni salt okunur). Yazma: reservation-operations.
        $detailSections['operasyon'] = $this->operationInfo($reservation);
        // Notlar: panelin tek notu (kayitlar.OzNot) + Reservation.ReservationNotes (birden fazla, silinmemişler).
        $detailSections['notlar'] = $this->reservationNotes($pdo, $id, $reservation);
        // IP engeli: müşterinin talep IP'si (kayitlar.ip) ve blockList durumu. Yazma: reservation-operations/ip-block.
        $detailSections['ipEngel'] = $this->ipBlockInfo($reservationIp, $blockListExists, $blockInfo);
        // Oluşturulma: tarih (kayitlar.islem_tarihi) ve oluşturan (Natsisa'dan açıldıysa log'daki kullanıcı).
        $detailSections['olusturma'] = $this->creationInfo($pdo, $id);
        // Rezervasyonu getiren reklam (UTM / gclid); tablo ya da kayıt yoksa null.
        $detailSections['olusturma']['reklam'] = \App\Support\ReservationAttribution::forReservation($pdo, $id);

        $this->response->success([
            'detay' => $detailSections,
            'rs' => $reservation,
            'dolutable' => $dolu,
            'villa' => $villa,
            'evsahibesi' => $owner,
            'KiralamaTakvimiResponse' => $calendarResponse,
            'CalendarHomes' => $calendarHome,
            'kisi_bilgileri' => $personInfo,
            'belge_kayitlari' => $documentState,
            'islem_kaydi' => $documentLogs,
            'logend' => $latestLog,
            // İşlem geçmişi: kullanici_log_kaydi (islm = rezervasyon), yeniden eskiye, en fazla 100 kayıt.
            'islemGecmisi' => $activityLogs,
            'sonrakiRzKontrol' => $nextReservation,
            'hesaplar_kullanici_0_banka' => $accounts['site'],
            'hesaplar_kullanici_0_siralama' => $accounts['site_ordered'],
            'hesaplar_evsahibi_siralama' => $accounts['owner'],
            'blockList' => $blockInfo,
            'parcaliOdeme' => $partialPayments,
            // Bildirim şablonları için ödeme linkleri (kart: parametreli, havale: parametresiz).
            'odemeLinkleri' => $this->paymentLinks($pdo, $reservation),
            // Müşteri e-posta şablonları için (Natsisa): sitenin sabitleri, sitenin dilinde villa bilgileri,
            // ödeme türü, panelin ürettiği ödeme satırları ve banka hesapları HTML'i (aktif_pasif.asp siparis_1).
            'mailBilgileri' => $this->mailInfo($pdo, $reservation),
            // Rezervasyonun ek ücretleri (temizlik, ısıtmalı havuz, elektrik, ekstra ödemeler). Kolon/tablo adları
            // panelden panele farklı: config reservation_extras ile eşlenir; panelde olmayan özellik kapalı döner.
            'ekUcretler' => $this->extraFees($pdo, $reservation),
            // İndirim (eski panel): eskifiyat = indirimsiz, toplam_tutar = indirimli, promotionCode, indirimevsahibi
            // (indirimi kim karşılar). Kolon adları config reservation_discount ile eşlenir.
            'indirim' => $this->discountInfo($pdo, $reservation, $villa ?: []),
        ]);
    }

    /**
     * Rezervasyonun oluşturulma bilgisi. Eski panel ve site oluşturmayı loglamaz; oluşturan sadece Natsisa'dan
     * (reservations-create, log islem = rezervasyon-olustur) açılan rezervasyonlarda bilinir.
     *
     * @return array{tarih:?string,olusturan:?string,kaynak:string}
     */
    private function creationInfo(PDO $pdo, int $id): array
    {
        $row = $this->fetchOne(
            $pdo,
            'SELECT CONVERT(varchar(19), islem_tarihi, 120) AS tarih FROM kayitlar WHERE id = :id',
            [':id' => $id]
        ) ?: [];
        $date = trim((string) ($row['tarih'] ?? ''));
        $info = ['tarih' => $date !== '' ? $date : null, 'olusturan' => null, 'kaynak' => 'site-panel'];

        if (!$this->columnExists($pdo, 'dbo.kullanici_log_kaydi', 'degisiklikler')) {
            return $info;
        }
        $log = $this->fetchOne(
            $pdo,
            "SELECT TOP 1 CONVERT(varchar(19), tarih, 120) AS tarih, degisiklikler
             FROM kullanici_log_kaydi
             WHERE islm = 'rezervasyon' AND islm_id = :id AND degisiklikler LIKE :pattern
             ORDER BY id ASC",
            [':id' => (string) $id, ':pattern' => '%"islem":"rezervasyon-olustur"%']
        );
        if ($log) {
            $details = json_decode((string) $log['degisiklikler'], true);
            $name = is_array($details) ? trim((string) ($details['kullaniciAdi'] ?? '')) : '';
            $info['kaynak'] = 'natsisa';
            $info['olusturan'] = $name !== '' ? $name : null;
            if ($info['tarih'] === null && !empty($log['tarih'])) {
                $info['tarih'] = (string) $log['tarih'];
            }
        }

        return $info;
    }

    /**
     * IP engel özeti. engelli: bitiş (DATEADD(MINUTE, minute, modifiedDate)) GETDATE()'ten sonra ve minute > 0.
     *
     * @param array<int,array<string,mixed>> $rows blockList satırları
     * @return array{ip:string,tabloVar:bool,engelli:bool,bitis:?string,dakika:int}
     */
    private function ipBlockInfo(string $ip, bool $tableExists, array $rows): array
    {
        $info = ['ip' => $ip, 'tabloVar' => $tableExists, 'engelli' => false, 'bitis' => null, 'dakika' => 0];
        foreach ($rows as $row) {
            // Aktiflik DB saatiyle (GETDATE) hesaplanır; sitenin ön yüzü de öyle bakar.
            $end = (string) ($row['natsisaBitis'] ?? '');
            if ((int) ($row['natsisaAktif'] ?? 0) === 1 && ($info['bitis'] === null || strcmp($end, $info['bitis']) > 0)) {
                $info['engelli'] = true;
                $info['bitis'] = $end;
                $info['dakika'] = (int) ($row['minute'] ?? 0);
            }
        }

        return $info;
    }

    /** reservation_discount varsayılanları (villavillam / boceksoft-vv paneli). */
    private const DISCOUNT_DEFAULTS = [
        'old_price_column' => 'eskifiyat',
        'total_column' => 'toplam_tutar',
        'promo_column' => 'promotionCode',
        'owner_column' => 'indirimevsahibi',
        'commission_column' => 'kazancorani',
        'villa_commission_column' => 'kazancorani', // homes; site soneki (_s2…) varsa önce o denenir
        'villa_down_payment_column' => 'depozito',  // homes; ön ödeme oranı (site_field_suffixes.depozito geçerli)
        'promo_table' => 'promotionCodes',
        'promo_columns' => [
            'code' => 'code', 'value' => 'value', 'is_price' => 'isPrice',
            'stock' => 'stock', 'start' => 'startDate', 'end' => 'endDate',
        ],
    ];

    /**
     * Rezervasyon indirimi, panelden bağımsız tek tip yapı. Komisyon indirimsiz fiyat üzerinden alınır; indirimi site
     * sahibi karşılıyorsa indirim tutarı ev sahibine eklenir (eski panel rezListesi evsahibikalan formülü).
     *
     * @param array<string,mixed> $reservation kayitlar satırı
     * @param array<string,mixed> $villa homes satırı (komisyon yedeği)
     * @return array<string,mixed>
     */
    private function discountInfo(PDO $pdo, array $reservation, array $villa = []): array
    {
        $local = is_array($this->app['reservation_discount'] ?? null) ? $this->app['reservation_discount'] : [];
        $cfg = ReservationDiscountModel::config(array_replace_recursive(self::DISCOUNT_DEFAULTS, $local));
        $col = function (string $key) use ($cfg, $reservation): string {
            $name = (string) ($cfg[$key] ?? '');

            return $name !== '' && array_key_exists($name, $reservation) ? $name : '';
        };

        $totalCol = $col('total_column');
        $oldCol = $col('old_price_column');
        $promoCol = $col('promo_column');
        $ownerCol = $col('owner_column');
        $commissionCol = $col('commission_column');

        $total = $totalCol !== '' ? $this->feeNumber($reservation[$totalCol]) : 0.0;
        $old = $oldCol !== '' ? $this->feeNumber($reservation[$oldCol]) : 0.0;
        // Indirim turu (ortak model): ayrik tutarlar (split) > discountType > indirimevsahibi.
        $number = function ($value): float {
            return $this->feeNumber($value);
        };
        $discountType = ReservationDiscountModel::typeFromRow($reservation, $cfg, $number);
        $hasColumn = function (string $name) use ($reservation): bool {
            foreach (array_keys($reservation) as $key) {
                if ($name !== '' && strcasecmp((string) $key, $name) === 0) {
                    return true;
                }
            }

            return false;
        };
        $supportsGeneral = ReservationDiscountModel::supportsAmounts($cfg, $hasColumn);
        $promoCode = $promoCol !== '' ? trim((string) $reservation[$promoCol]) : '';

        $result = [
            'ozellikler' => [
                'eskiFiyat' => $oldCol !== '',
                'promosyon' => $promoCol !== '',
                'karsilayan' => $ownerCol !== '' || $supportsGeneral,
                // "Genel" secenegi ve elle tutar: kayitlar'da tutar kolonlari (sitesahibi_indirimi / evsahibi_indirimi) varsa
                'genel' => $supportsGeneral,
                'tutarlar' => $supportsGeneral,
                // Yeni indirimin baslangic bolusumu: villa indirim turu kapaliysa (homes_discount_type = false, ovillam)
                // site gibi orantili (genel), degilse tamami firma.
                'varsayilanKarsilayan' => $supportsGeneral && !($this->app['homes_discount_type'] ?? true) ? 'genel' : 'site',
                // net: kutular ev sahibi / acente indirimi, komisyon ev sahibi indirimi sonrasi (tutar kolonlari gerekir).
                'komisyonTabani' => $supportsGeneral ? ReservationDiscountModel::commissionBase($cfg) : 'gross',
            ],
            'toplamTutar' => $total,
            // eskifiyat boş/0 ise indirim yok sayılır (panel: boşsa toplam_tutar yazılır).
            'eskiFiyat' => $old > 0 ? $old : $total,
            'indirimTutari' => $old > $total ? round($old - $total, 2) : 0.0,
            'promosyonKodu' => $promoCode,
            'promosyon' => null,
            'indirimiKarsilayan' => ReservationDiscountModel::key($discountType),
            'indirimTuru' => $discountType, // 1 site, 2 ev sahibi, 3 genel (tutarlardan)
            'kazancOrani' => 0.0,
            // rezervasyon: kayitlar'daki oran; villa: rezervasyonda yok/0, villanın (site sonekli) oranı; yok: hiçbiri.
            'kazancOraniKaynak' => 'yok',
        ];

        // Komisyon: rezervasyonda kayıtlı oran; yoksa / 0 ise villanın oranı (eski panel villa_rapor:
        // isnull(k.kazancOrani, h.kazancorani)). kayitlar SQL'i ISNULL(kazancorani, 0) ile geldiği için 0 = yok sayılır.
        $reservationRate = $commissionCol !== '' ? $this->feeNumber($reservation[$commissionCol]) : 0.0;
        if ($reservationRate > 0) {
            $result['kazancOrani'] = $reservationRate;
            $result['kazancOraniKaynak'] = 'rezervasyon';
        } elseif ($villa) {
            $suffix = $this->columnSuffix((int) ($reservation['site'] ?? 0));
            $villaCol = (string) ($cfg['villa_commission_column'] ?? 'kazancorani');
            $rate = $this->villaRate($villa, $villaCol, $suffix);
            if ($rate > 0) {
                $result['kazancOrani'] = $rate;
                $result['kazancOraniKaynak'] = 'villa';
            }
            if ($result['kazancOraniKaynak'] === 'yok' && !empty($this->app['debug'])) {
                // Teşhis: villa satırındaki komisyon benzeri kolonlar (ad => değer).
                $result['kazancOraniKolonlari'] = array_filter(
                    $villa,
                    function ($key) {
                        return stripos((string) $key, 'kazanc') !== false || stripos((string) $key, 'komisyon') !== false;
                    },
                    ARRAY_FILTER_USE_KEY
                );
                $result['kazancOraniSonek'] = $suffix;
            }
        }

        // Ön ödeme (depozito) oranı: önce rezervasyonun kendi oranı (kayitlar.onOdemeOrani, Natsisa'da elle değişince
        // yazılır; kolon setup/collums ile eklenir), boşsa villanın oranı (homes.depozito + site soneki; calculate ile
        // aynı kural). Panelde ön ödemeyi site alır; oran yoksa frontend komisyon oranını kullanır.
        $result['onOdemeOrani'] = 0.0;
        $result['onOdemeOraniKaynak'] = 'yok';
        $savedDownRate = $reservation['onOdemeOrani'] ?? null;
        if ($savedDownRate !== null && $savedDownRate !== '' && is_numeric($savedDownRate)) {
            $result['onOdemeOrani'] = (float) $savedDownRate;
            $result['onOdemeOraniKaynak'] = 'rezervasyon';
        } elseif ($this->panelDownRate($reservation) > 0) {
            // Panelin rezervasyona yazdığı oran (kayitlar.depozito_orani; ovillam, evinikirala). Panel de 0/boşsa
            // villanın oranına düşer: case when isnull(k.depozito_orani,0)=0 then h.depozito else k.depozito_orani end.
            $result['onOdemeOrani'] = $this->panelDownRate($reservation);
            $result['onOdemeOraniKaynak'] = 'rezervasyon';
        } elseif ($villa) {
            $siteId = (int) ($reservation['site'] ?? 0);
            $depositCol = (string) ($cfg['villa_down_payment_column'] ?? 'depozito');
            $depositRate = $this->villaRate($villa, $depositCol, $this->columnSuffix($siteId, 'depozito'));
            if ($depositRate > 0) {
                $result['onOdemeOrani'] = $depositRate;
                $result['onOdemeOraniKaynak'] = 'villa';
            }
        }

        // Indirimi olmayan rezervasyonda secim varsayilandan baslar (sonradan indirim eklenirse o bolusumle dolar).
        if ((float) $result['indirimTutari'] <= 0) {
            $result['indirimiKarsilayan'] = $result['ozellikler']['varsayilanKarsilayan'];
        }

        // Indirimin taraflara dagilimi (raporlarla ayni: kayitlar_odeme.indirim_site / indirim_evsahibi).
        $split = ReservationDiscountModel::splitAmounts($reservation, $cfg, $number);
        $shares = $split !== null && ($split['site'] + $split['owner']) > 0
            ? $split
            : ReservationDiscountModel::shares((float) $result['indirimTutari'], (float) $result['kazancOrani'], $discountType);
        $result['indirimSite'] = $shares['site'];
        $result['indirimEvsahibi'] = $shares['owner'];

        $table = (string) ($cfg['promo_table'] ?? '');
        $pc = is_array($cfg['promo_columns'] ?? null) ? $cfg['promo_columns'] : [];
        if ($promoCode !== '' && $table !== '' && preg_match('/^[A-Za-z0-9_.\[\]]+$/', $table) === 1
            && preg_match('/^[A-Za-z0-9_]+$/', (string) ($pc['code'] ?? '')) === 1 && $this->objectId($pdo, $table)
        ) {
            try {
                $row = $this->fetchOne($pdo, "SELECT TOP 1 * FROM {$table} WHERE [" . $pc['code'] . '] = :code', [':code' => $promoCode]);
            } catch (\PDOException $e) {
                $row = null;
            }
            if ($row) {
                $get = function (string $key) use ($row, $pc) {
                    $name = (string) ($pc[$key] ?? '');

                    return $name !== '' && array_key_exists($name, $row) ? $row[$name] : null;
                };
                $isPrice = $get('is_price');
                $result['promosyon'] = [
                    'kod' => $promoCode,
                    'deger' => $this->feeNumber($get('value')),
                    'tutarMi' => $isPrice === true || $isPrice === 1 || $isPrice === '1',
                    'stok' => $get('stock') !== null ? (int) $get('stock') : null,
                    'baslangic' => $get('start') !== null ? substr((string) $get('start'), 0, 10) : null,
                    'bitis' => $get('end') !== null ? substr((string) $get('end'), 0, 10) : null,
                ];
            }
        }

        return $result;
    }

    /**
     * Ek ücretler, panelden bağımsız tek tip yapı. ozellikler.X = false ise o özellik bu panelde yok (gösterilmez).
     * Ayar: config reservation_extras (enabled: 'auto' | true | false). 'auto': kayitlar kolonu / tablo var mı bakılır.
     *
     * @param array<string,mixed> $reservation kayitlar satırı (SELECT *)
     * @return array<string,mixed>
     */
    private function extraFees(PDO $pdo, array $reservation): array
    {
        // app.local.php sığ birleştiği için (bootstrap array_merge) varsayılanlarla burada derin birleştirilir:
        // farklı panelde sadece değişen anahtar yazılır, örn. ['pool' => ['amount_column' => 'havuzUcreti']].
        $local = is_array($this->app['reservation_extras'] ?? null) ? $this->app['reservation_extras'] : [];
        $cfg = array_replace_recursive(self::EXTRAS_DEFAULTS, $local);
        // Liste sıra numarasıyla birleşmesin: yerelde sources verildiyse aynen kullanılır.
        if (isset($local['extra_payments']['sources'])) {
            $cfg['extra_payments']['sources'] = (array) $local['extra_payments']['sources'];
        }
        $result = [
            'ozellikler' => ['temizlik' => false, 'havuz' => false, 'elektrik' => false, 'ekstraOdemeler' => false, 'eskiEkUcretler' => false],
            'temizlik' => null,
            'havuz' => null,
            'elektrik' => null,
            'ekstraOdemeler' => [],
            'eskiEkUcretler' => [],
        ];

        // kayitlar kolonları: SELECT * ile geldiği için satırda anahtar var mı bakmak yeterli.
        $column = function (string $name) use ($reservation): bool {
            return $name !== '' && array_key_exists($name, $reservation);
        };
        $cfg = ReservationPoolColumns::resolve($cfg, $local, $this->rowHas($reservation));
        $enabled = function (array $item, bool $detected): bool {
            $flag = $item['enabled'] ?? 'auto';
            if ($flag === 'auto' || $flag === null) {
                return $detected;
            }

            return (bool) $flag && $detected;
        };
        $amount = function (string $name) use ($reservation) {
            $raw = $reservation[$name] ?? null;

            return ['ham' => $raw === null ? '' : trim((string) $raw), 'tutar' => $this->feeNumber($raw)];
        };

        foreach (['temizlik' => 'cleaning', 'elektrik' => 'electricity'] as $key => $cfgKey) {
            $item = is_array($cfg[$cfgKey] ?? null) ? $cfg[$cfgKey] : [];
            $col = (string) ($item['amount_column'] ?? '');
            if ($enabled($item, $column($col))) {
                $result['ozellikler'][$key] = true;
                $result[$key] = $amount($col);
            }
        }

        $pool = is_array($cfg['pool'] ?? null) ? $cfg['pool'] : [];
        $flagCol = (string) ($pool['flag_column'] ?? '');
        $poolAmountCol = (string) ($pool['amount_column'] ?? '');
        if ($enabled($pool, $column($poolAmountCol))) {
            $poolAmount = $amount($poolAmountCol);
            // Seçim kolonu yoksa (garantivillam: sadece kayitlar.isitma) tutar 0'dan büyükse isteniyor sayılır.
            $requested = $column($flagCol)
                ? in_array($reservation[$flagCol], [true, 1, '1'], true)
                : $poolAmount['tutar'] > 0;
            $result['ozellikler']['havuz'] = true;
            $result['havuz'] = array_merge(['istiyor' => $requested], $poolAmount);
        }

        $extra = is_array($cfg['extra_payments'] ?? null) ? $cfg['extra_payments'] : [];
        $flagExtra = $extra['enabled'] ?? 'auto';
        $source = '';
        if ($flagExtra === 'auto' || $flagExtra === null || $flagExtra) {
            foreach ((array) ($extra['sources'] ?? []) as $candidate) {
                if (is_string($candidate) && $candidate !== '' && $this->objectId($pdo, $candidate)) {
                    $source = $candidate;
                    break;
                }
            }
        }
        if ($source !== '' && (int) ($reservation['id'] ?? 0) > 0) {
            $map = array_merge(
                ['id' => 'PaymentId', 'title' => 'Title', 'type' => 'Type', 'night' => 'Night', 'amount' => 'Amount', 'total' => 'TotalAmount', 'symbol' => 'Symbol'],
                is_array($extra['columns'] ?? null) ? $extra['columns'] : []
            );
            $fk = (string) ($extra['reservation_column'] ?? 'ReservationId');
            if (preg_match('/^[A-Za-z0-9_.\[\]]+$/', $source) === 1 && preg_match('/^[A-Za-z0-9_]+$/', $fk) === 1) {
                try {
                    $rows = $this->fetchAll($pdo, "SELECT * FROM {$source} WHERE [{$fk}] = :id", [':id' => (int) $reservation['id']]);
                    $result['ozellikler']['ekstraOdemeler'] = true;
                    foreach ($rows as $row) {
                        $get = function (string $key) use ($row, $map) {
                            $col = (string) ($map[$key] ?? '');

                            return $col !== '' && array_key_exists($col, $row) ? $row[$col] : null;
                        };
                        $result['ekstraOdemeler'][] = [
                            'id' => $get('id') !== null ? (int) $get('id') : null,
                            'baslik' => trim((string) $get('title')),
                            // 0: gecelik, 1: konaklama boyu (eski panel ReservationExtraPayments.Type)
                            'tur' => $get('type') !== null ? (int) $get('type') : null,
                            'gece' => $get('night') !== null ? (int) $get('night') : null,
                            'tutar' => $this->feeNumber($get('amount')),
                            'toplam' => $this->feeNumber($get('total')),
                            'sembol' => trim((string) $get('symbol')),
                            'paraBirimi' => strtoupper(trim((string) $get('currency'))),
                        ];
                    }
                } catch (\PDOException $e) {
                    $result['ozellikler']['ekstraOdemeler'] = false;
                    $result['ekstraOdemeler'] = [];
                }
            }
        }

        $legacy = is_array($cfg['legacy'] ?? null) ? $cfg['legacy'] : [];
        $legacyCol = (string) ($legacy['column'] ?? '');
        if ($enabled($legacy, $column($legacyCol))) {
            $result['ozellikler']['eskiEkUcretler'] = true;
            $itemSep = (string) ($legacy['item_separator'] ?? '&&');
            $fieldSep = (string) ($legacy['field_separator'] ?? ';/');
            $raw = trim((string) ($reservation[$legacyCol] ?? ''));
            if ($raw !== '' && $itemSep !== '' && $fieldSep !== '') {
                foreach (explode($itemSep, $raw) as $piece) {
                    $parts = explode($fieldSep, $piece, 2);
                    $title = trim((string) ($parts[0] ?? ''));
                    $value = trim((string) ($parts[1] ?? ''));
                    if ($title === '' && $value === '') {
                        continue;
                    }
                    $result['eskiEkUcretler'][] = ['baslik' => $title, 'ham' => $value, 'tutar' => $this->feeNumber($value)];
                }
            }
        }

        return $result;
    }

    /**
     * Ek ücret tutarı: "7.500", "7.500,50", "4500 TL", "€ 120", 7500 -> sayı. Tek nokta + 3 hane binlik sayılır
     * (moneyValue "7.500"ü 7,5 okur; bu alanlar panelde TR biçiminde tutulduğu için ayrı).
     *
     * @param mixed $value
     */
    private function feeNumber($value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $v = preg_replace('/[^\d,.-]/', '', trim((string) $value));
        if ($v === null || $v === '' || $v === '-') {
            return 0.0;
        }
        if (strpos($v, ',') !== false) {
            $v = str_replace(',', '.', str_replace('.', '', $v));
        } elseif (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $v) === 1) {
            $v = str_replace('.', '', $v);
        }

        return is_numeric($v) ? (float) $v : 0.0;
    }

    /** Tablo/view var mı (OBJECT_ID). */
    private function objectId(PDO $pdo, string $name): bool
    {
        try {
            $stmt = $pdo->prepare('SELECT OBJECT_ID(:name) AS id');
            $stmt->execute([':name' => $name]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return false;
        }

        return $row && $row['id'] !== null;
    }

    /**
     * Panel (aktif_pasif.asp siparis_1) ile aynı ödeme linkleri. Sayfa yolları sayfalar{dbtable}'dan okunur.
     *
     * @param array<string,mixed> $reservation
     * @return array<string,string>
     */
    private function paymentLinks(PDO $pdo, array $reservation): array
    {
        $links = ['kartIleOde' => '', 'kartIleOdeParametre' => '', 'havale' => '', 'havaleParametreli' => ''];

        $id = (int) ($reservation['id'] ?? 0);
        if ($id <= 0) {
            return $links;
        }

        $siteId = (int) ($reservation['site'] ?? 1);
        $suffix = $this->siteTableSuffix($pdo, $siteId);
        $domain = $this->paymentDomain();
        if ($domain === '') {
            return $links;
        }

        $email = (string) ($reservation['email'] ?? '');
        // reservation_mail.link_params: 'auth_key' (varsayılan, ?_=idHash(id)&authKey=idHash(id_email))
        // | 'rez_email' (eski ASP ön yüz, örn. evinikirala htmlsablon: ?rez={id}&email={email}).
        $params = $this->mailSettings()['link_params'] === 'rez_email'
            ? 'rez=' . $id . '&email=' . rawurlencode($email)
            : '_=' . $this->idHash((string) $id) . '&authKey=' . $this->idHash($id . '_' . $email);

        // Sayfa yolu: sayfalar{dbtable}.id ayarı; 0 ya da bulunamazsa genel{dbtable} alanı (ovillam: qsql("kartileodeUrl")).
        $cardPath = $this->pagePath($pdo, $suffix, $this->pageIdSetting('reservation_payment_card_page_id', $siteId, $suffix));
        if ($cardPath === '') {
            $cardPath = $this->genelPath($pdo, $suffix, 'kartileodeUrl');
        }
        if ($cardPath !== '') {
            $links['kartIleOde'] = $domain . '/' . $cardPath . (strpos($cardPath, '?') === false ? '?' : '&') . $params;
            $links['kartIleOdeParametre'] = $params;
        }

        $transferPath = $this->pagePath($pdo, $suffix, $this->pageIdSetting('reservation_payment_transfer_page_id', $siteId, $suffix));
        if ($transferPath === '') {
            $transferPath = $this->genelPath($pdo, $suffix, 'havaleUrl');
        }
        if ($transferPath !== '') {
            $links['havale'] = $domain . '/' . $transferPath;
            // Ovillam "Havale Bildirim Formu": havaleUrl?_=idHash(id)&authKey=idHash(id_email)
            $links['havaleParametreli'] = $domain . '/' . $transferPath
                . (strpos($transferPath, '?') === false ? '?' : '&') . $params;
        }

        return $links;
    }

    /**
     * E-posta şablonu bilgileri. Panel: inc/Functions.asp mail_sablon_html + aktif_pasif.asp siparis_1.
     * Site sabitleri rezervasyonun sitesinin genel tablosundan (genel, genel_s2...), metinler sitenin dilinden okunur.
     *
     * @param array<string,mixed> $reservation
     * @return array<string,mixed>
     */
    private function mailInfo(PDO $pdo, array $reservation): array
    {
        $siteId = (int) ($reservation['site'] ?? 1);
        $suffix = $this->siteTableSuffix($pdo, $siteId);
        $english = $siteId === 2;
        $doviz = strtolower(trim((string) ($reservation['doviz'] ?? '')));

        // Site sabitleri
        $genel = [];
        try {
            $row = $pdo->query('SELECT TOP 1 * FROM genel' . $suffix)->fetch(PDO::FETCH_ASSOC);
            // Kolon adları harf duyarsız (panel ASP: qsql("iptalUrl")).
            $genel = is_array($row) ? array_change_key_case($row, CASE_LOWER) : [];
        } catch (\PDOException $e) {
            $genel = [];
        }
        $g = function (string $key) use ($genel): string {
            $key = strtolower($key);
            return isset($genel[$key]) ? trim((string) $genel[$key]) : '';
        };
        $mailSettings = $this->mailSettings();
        $domain = rtrim($g('domain'), '/');
        $siteName = $g('siteadi');

        // Linkler: "web." -> "www." (panel). CDN: alan adının başı www./web. ise cdn. olur, değilse başına cdn. eklenir
        // (panel sadece www. -> cdn. yapıyordu; domain web. ile kayıtlıysa CDN yerine web. adresine gidiyordu).
        $site = [
            'id' => $siteId,
            'adi' => $siteName,
            'domain' => str_replace('web.', 'www.', $domain),
            'cdn' => $this->siteCdnConstant() ?: $this->cdnFromDomain($domain),
            'telefon' => $g('telefon'),
            'gsm' => $g('gsm'),
            // Rezervasyon hattı (genel.rez_tel; garantivillam sözleşmesi "Tel. : telefon - rez_tel").
            'rezTel' => $g('rez_tel'),
            'whatsapp' => $g('whatsapp'),
            'mail' => $g('sitemail'),
            'instagram' => $g('instagram'),
            'facebook' => $g('facebook'),
            'youtube' => $g('youtube'),
            'twitter' => $g('twitter'),
            'adres' => $g('adres'),
            'unvan' => $g('unvan'),
            // TÜRSAB acenta adı (genel.tursabAcentaAdi; villakilavuzu sözleşmesi "Acenta Ünvanı").
            'acentaAdi' => $g('tursabAcentaAdi'),
            // Sözleşme maddeleri (panel belgeler/sozlesme.asp: genel.sozlesmeIcerik{dbtable}, HTML; &nbsp; boşluk olur).
            'sozlesmeIcerik' => str_replace('&nbsp;', ' ', $g('sozlesmeIcerik' . $suffix) !== '' ? $g('sozlesmeIcerik' . $suffix) : $g('sozlesmeIcerik')),
        ];
        // Belgelerdeki imza resmi (reservation_mail.signature_url; CDN'e göre yol ya da tam adres).
        $site['imza'] = $this->signatureUrl($mailSettings['signature_url'], $site['cdn']);
        // Belge sayfaları (HTML, &nbsp; boşluk olur). Kayaköy paneli belgeler/iptal.asp = sayfalar 24, kiralama.asp = 25;
        // sozlesme.asp sözleşme metnini url'si "kiralama-sozlesmesi" / "rental-agreement" olan sayfadan okur.
        // İptal: reservation_cancellation_page_id (iptal linkiyle aynı sayfa). Kiralama: reservation_rental_agreement_page_id,
        // 0 ise url ile aranır. Natsisa {{site_iptal_sartlari}} / {{site_kiralama_sozlesmesi}}.
        $site['iptalSartlari'] = $this->pageContent($pdo, $suffix, $this->pageIdSetting('reservation_cancellation_page_id', $siteId, $suffix));
        $site['kiralamaSozlesmesi'] = $this->pageContent($pdo, $suffix, $this->pageIdSetting('reservation_rental_agreement_page_id', $siteId, $suffix), [
            '%kiralama-sozlesmesi%',
            '%rental-agreement%',
        ]);

        // Mail alt metinleri (panel: ms_fn(id) -> mailsablon.icerik{suffix}): ödeme bekliyor 6, onaylandı 3.
        // {saat} Natsisa'da opsiyon süresiyle doldurulur.
        // Panel UrlDuzenle: metindeki "../../../../../" -> relative_url_base (boşsa sitenin adresi).
        $urlBase = $mailSettings['relative_url_base'] !== ''
            ? rtrim($mailSettings['relative_url_base'], '/') . '/'
            : ($domain !== '' ? $domain . '/' : '');
        $paymentPendingText = $this->mailText($pdo, 6, $suffix, $siteName, $urlBase);
        $approvedText = $this->mailText($pdo, 3, $suffix, $siteName, $urlBase);
        // İptal (ovillam paneli bngmail/default.txt dalı: ms_fn("16")).
        $cancelledText = $this->mailText($pdo, 16, $suffix, $siteName, $urlBase);
        // Yeni talep (sitenin talep maili: MailSablon id=1). Natsisa "Yeni Talep" bildiriminde mail_alt_metni olur.
        $newRequestText = $this->mailText($pdo, 1, $suffix, $siteName, $urlBase);

        // Rezervasyonlarım linki (panel siparis_3: domain/rezervasyonlarimUrl?authKey=idHash(id_email)).
        // Sayfa yolu ödeme linkleri gibi sayfalar{suffix} tablosundan (ayar: reservation_my_reservations_page_id,
        // varsayılan 3 = /rezervasyonlarim); bulunamazsa genel tablosundaki rezervasyonlarimUrl alanı denenir.
        $myReservationsPath = $this->pagePath(
            $pdo,
            $suffix,
            $this->pageIdSetting('reservation_my_reservations_page_id', $siteId, $suffix)
        );
        // Menü yer tutucusu ("#", "javascript:...") sayfa yolu değildir (kiralikvilladatatil: sayfalar id 3 = "#"
        // → link https://site/#?authKey=... oluyordu, giriş yapılmıyordu).
        $isPagePath = function (string $path): bool {
            return $path !== '' && strpos($path, '#') === false && stripos($path, 'javascript:') !== 0;
        };
        if (!$isPagePath($myReservationsPath)) {
            $myReservationsPath = trim($g('rezervasyonlarimUrl'), '/');
        }
        if (!$isPagePath($myReservationsPath)) {
            // Sabit yol yazılmaz: sayfa config'ten (reservation_my_reservations_page_id, ör. kiralikvilladatatil 694)
            // ya da genel.rezervasyonlarimUrl'den gelmeli. Yoksa link boş kalır (WA butonu gönderilmez, hata görünür).
            $myReservationsPath = '';
        }
        $linkDomain = $site['domain'] !== '' ? rtrim($site['domain'], '/') : $this->paymentDomain();
        $myReservationsLink = '';
        if ($linkDomain !== '' && $myReservationsPath !== '') {
            // link_params 'rez_email': eski ASP ön yüz ?rez={id}&email={email} (evinikirala rez_tamamla sayfası bu
            // parametrelerle giriş yapar; parametre okumayan Rezervasyonlarım sayfası yok sayar).
            $myReservationsLink = $mailSettings['link_params'] === 'rez_email'
                ? $linkDomain . '/' . $myReservationsPath . '?rez=' . (int) ($reservation['id'] ?? 0)
                    . '&email=' . rawurlencode((string) ($reservation['email'] ?? ''))
                : $linkDomain . '/' . $myReservationsPath . '?authKey='
                    . $this->idHash((int) ($reservation['id'] ?? 0) . '_' . (string) ($reservation['email'] ?? ''));
        }

        // Villa: sitenin dilinde ad ve bölge ("Üst bölge / Bölge"), ilk resim (panel: /uploads/400x320/<resim>)
        $villa = ['adi' => '', 'bolge' => '', 'resim' => '', 'resimUrl' => '', 'no' => '', 'url' => '', 'konumUrl' => ''];
        $homeId = (int) ($reservation['evid'] ?? 0);
        if ($homeId > 0) {
            try {
                $row = $this->fetchOne(
                    $pdo,
                    "SELECT h.*, " . $this->homeTitleSql('h', "h.baslik{$suffix}") . " AS adi,
                            CONCAT(d2.baslik{$suffix}, ' / ', d3.baslik{$suffix}) AS bolge
                     FROM homes h
                     LEFT JOIN destinations d3 ON d3.id = h.emlak_bolgesi
                     LEFT JOIN destinations d2 ON d2.id = d3.cat
                     WHERE h.id = :id",
                    [':id' => $homeId]
                );
            } catch (\PDOException $e) {
                $row = false;
            }
            if (is_array($row)) {
                $images = array_values(array_filter(array_map('trim', explode(',', (string) ($row['resim'] ?? '')))));
                // Panel /uploads/400x320/<resim>; yeni CDN yapisi /property/400x320/{villaId}/<resim>
                $image = $images !== []
                    ? (!empty($this->app['homes_image_property_urls']) ? '/property/400x320/' . $homeId . '/' : '/uploads/400x320/') . $images[0]
                    : '';
                $villa = [
                    'adi' => trim((string) ($row['adi'] ?? '')),
                    'bolge' => trim((string) ($row['bolge'] ?? ''), " /"),
                    'resim' => $image,
                    'resimUrl' => $image !== '' && $site['cdn'] !== '' ? rtrim($site['cdn'], '/') . $image : '',
                    // Panel {-urun-no-} ("İlan No") = homes.id
                    'no' => (string) $homeId,
                    // Panel {-urun-url-} ("Evi İncele"): domain / [ust_url{dbtable} /] url (garantivillam: domain/url).
                    'url' => $this->villaPageUrl($row, $suffix, $linkDomain),
                    // Panel "Konumu Gör": Google Haritalar yol tarifi (homes.enlem / boylam).
                    'konumUrl' => $this->villaMapUrl($row),
                ];
            }
        }

        // Ödeme türü (kayitlar.odeme): 2 = havale, diğerleri kart. Ön ödemeli (kayitlar.tur = 1).
        $transfer = (string) ($reservation['odeme'] ?? '') === '2';
        $partial = (string) ($reservation['tur'] ?? '') === '1';

        $amountDueNow = $partial
            ? $this->mailMoney($reservation['on_odeme'] ?? '', $doviz)
            : $this->mailMoney($reservation['toplam_tutar'] ?? '', $doviz);

        // İptal şartları linki (panel: qsql("domain") & "/" & qsql("iptalUrl")). Panelde iptalUrl genel tablosunda kolon
        // değil, bağlantı sorgusunda "(Select url from sayfalar{dbtable} where id=24) as iptalurl" alias'ı; bu yüzden
        // önce reservation_cancellation_page_id ile sayfalar{suffix}'ten okunur, yoksa genel.iptalUrl kolonu denenir.
        $cancellationPath = $this->pagePath($pdo, $suffix, $this->pageIdSetting('reservation_cancellation_page_id', $siteId, $suffix));
        if ($cancellationPath === '') {
            $cancellationPath = trim($g('iptalUrl'), '/');
        }
        $cancellationLink = $linkDomain !== '' && $cancellationPath !== '' ? $linkDomain . '/' . $cancellationPath : '';

        $classic = $this->mailClassicPayment($pdo, $reservation, $doviz, $partial);

        return [
            'site' => $site,
            'iptalSartlariLinki' => $cancellationLink,
            // Panel {-konaklama-tutari-}: kayitlar.toplam_tutar olduğu gibi.
            'konaklamaTutari' => trim((string) ($reservation['toplam_tutar'] ?? '')),
            // Panel {-TotalPayments-}: konaklama + temizlik + elektrik + (varsa) ısıtmalı havuz + ekstra ödemeler.
            // Hasar depozitosu dahil değil.
            'genelToplam' => $classic['genelToplam'],
            // Panel {-toplam-tutar-}: konaklama tutarı doviz_cevir biçiminde ("₺ 45.000").
            'konaklamaTutariBicimli' => $classic['konaklamaTutari'],
            // Ovillam şablonu (mail_sablon_html) satırları. Opsiyon: {-on-odeme-html-}{-giriste-odenecek-html-} ve
            // {-temizlik-ucreti-html-}{-elektrik-ucreti-html-}{-ReservationExtraPaymentsHtml-}.
            // Onay: {-temizlik-ucreti-html-new-}{-ReservationExtraPaymentsHtml-}{-TotalPaymentsHtml-}{-odenen-html-}{-KalanHtml-}.
            'klasikOdemeSatirlari' => [
                'onOdemeHtml' => $classic['onOdemeHtml'],
                'ekstraHtml' => $classic['ekstraHtml'],
                'onayHtml' => $classic['onayHtml'],
            ],
            'odemeBekliyorMetni' => $paymentPendingText,
            'onaylandiMetni' => $approvedText,
            'iptalMetni' => $cancelledText,
            'yeniTalepMetni' => $newRequestText,
            'rezervasyonlarimLinki' => $myReservationsLink,
            'villa' => $villa,
            'odemeTuru' => $transfer ? 'havale' : 'kart',
            'onOdemeli' => $partial,
            'simdiOdenecek' => $amountDueNow,
            'hasarDepozitosu' => trim((string) ($reservation['hasar_dep'] ?? '')),
            'odemeSatirlariHtml' => $this->mailPaymentRowsHtml($pdo, $reservation, $siteId, $english, $doviz, $partial),
            // Sitenin tüm banka hesapları, her biri panelin mail kutusu (HTML) ile. Hangilerinin maile gireceği
            // Natsisa bildirim ayarında seçilir (seçim yoksa hepsi).
            'bankaHesaplari' => $this->mailBankAccounts($pdo, $english, $site['cdn'], $mailSettings, $siteId),
            // Villaya özel havale hesapları (ilan > Ödeme Ayarları; Hemen Kirala -> villanın Normal ayarı). Doluysa Natsisa
            // bildirim ayarındaki seçim yerine bunlar kullanılır; boş = villada seçim yok.
            'villaBankaIds' => \App\Support\HomePaymentSettings::overrides(
                $pdo,
                $homeId,
                (int) (array_change_key_case($reservation, CASE_LOWER)['bookabledirectly'] ?? 0) === 1
            )['bankAccountIds'] ?? [],
            // Panelde rezervasyona seçilmiş banka hesabı (kayitlar.banka; 0 = seçilmemiş).
            'seciliBankaId' => (int) ($reservation['banka'] ?? 0),
        ];
    }

    /**
     * config reservation_mail (varsayılanlarla birleştirilmiş).
     *
     * @return array{bank_html_style:string,active_bank_accounts_only:bool,relative_url_base:string,signature_url:string,payment_row_badges:bool,cleaning_label:string,remaining_label:string,entry_total_label:string,heated_pool:array{label:string,format:bool}}
     */
    private function mailSettings(): array
    {
        $config = isset($this->app['reservation_mail']) && is_array($this->app['reservation_mail'])
            ? $this->app['reservation_mail']
            : [];
        $heated = isset($config['heated_pool']) && is_array($config['heated_pool']) ? $config['heated_pool'] : [];

        return [
            'bank_html_style' => strtolower(trim((string) ($config['bank_html_style'] ?? 'modern'))) === 'classic' ? 'classic' : 'modern',
            'active_bank_accounts_only' => !empty($config['active_bank_accounts_only']),
            'relative_url_base' => trim((string) ($config['relative_url_base'] ?? '')),
            'signature_url' => trim((string) ($config['signature_url'] ?? '')),
            // Ödeme / Rezervasyonlarım link parametreleri: 'auth_key' (varsayılan) | 'rez_email' (eski ASP ön yüz).
            'link_params' => strtolower(trim((string) ($config['link_params'] ?? 'auth_key'))) === 'rez_email'
                ? 'rez_email'
                : 'auth_key',
            // Klasik ödeme satırları (ovillam varsayılanları; garantivillam app.local.php ile değiştirir).
            'payment_row_badges' => !array_key_exists('payment_row_badges', $config) || !empty($config['payment_row_badges']),
            'cleaning_label' => trim((string) ($config['cleaning_label'] ?? '')) !== ''
                ? trim((string) $config['cleaning_label'])
                : 'Kısa Süreli K. Ödemesi',
            // Boşsa panel etiketleri ("Villaya Girişte Ödenecek Tutar" / "Kalan Tutar") ve satırları aynen kalır.
            'remaining_label' => trim((string) ($config['remaining_label'] ?? '')),
            'entry_total_label' => trim((string) ($config['entry_total_label'] ?? '')),
            // Kolonlar reservation_extras.pool'dan (rezervasyon güncelleme ile aynı kaynak); burada sadece görünüm.
            'heated_pool' => [
                'label' => trim((string) ($heated['label'] ?? '')) !== '' ? trim((string) $heated['label']) : 'Isıtmalı Havuz Ücreti',
                'format' => !empty($heated['format']),
            ],
        ];
    }

    /** İmza resmi: http(s) ile başlıyorsa olduğu gibi, değilse CDN adresine eklenir. Ayar boşsa boş. */
    private function signatureUrl(string $value, string $cdn): string
    {
        if ($value === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $value) === 1) {
            return $value;
        }

        return $cdn !== '' ? rtrim($cdn, '/') . '/' . ltrim($value, '/') : '';
    }

    /**
     * Ovillam paneli (inc/Functions.asp mail_sablon_html) ödeme satırları ve tutarları. Satırlardaki ücretler panelde
     * olduğu gibi ham, toplamlar doviz_cevir biçiminde ("₺ 47.500") yazılır; etiketler panelle aynı.
     *
     * @param array<string,mixed> $reservation
     * @return array{onOdemeHtml:string,ekstraHtml:string,onayHtml:string,genelToplam:string,konaklamaTutari:string}
     */
    private function mailClassicPayment(PDO $pdo, array $reservation, string $doviz, bool $partial): array
    {
        $settings = $this->mailSettings();
        $badge = function (string $text) use ($settings): string {
            if (!$settings['payment_row_badges']) {
                return '';
            }
            return " <span style='display:inline-block; margin-left:6px; font-size:11px; color:#555; background:#fff;"
                . " border:1px solid #ddd; padding:2px 7px; border-radius:10px;'>" . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span>';
        };
        $value = function ($v): string {
            return trim((string) $v);
        };

        $prepaid = '';
        if ($partial) {
            $prepaid .= $this->mailClassicRow('Ön Ödeme Tutarı' . $badge('Kredi Kartı - Havale'), $value($reservation['on_odeme'] ?? ''));
            $remainingLabel = $settings['remaining_label'] !== ''
                ? htmlspecialchars($settings['remaining_label'], ENT_QUOTES, 'UTF-8')
                : 'Villaya Girişte Ödenecek Tutar';
            $prepaid .= $this->mailClassicRow($remainingLabel . $badge('Nakit - Havale'), $value($reservation['kalan'] ?? ''));
        }

        $stay = $this->feeNumber($reservation['toplam_tutar'] ?? '');
        $extraTotal = 0.0;
        $cleaningRow = '';
        $electricityRow = '';
        $heatedRow = '';
        $extraPaymentRows = '';

        $cleaning = $value($reservation['temizlik'] ?? '');
        if ($cleaning !== '' && $cleaning !== '0' && $this->feeNumber($cleaning) > 0) {
            $extraTotal += $this->feeNumber($cleaning);
            $cleaningRow = $this->mailClassicRow(htmlspecialchars($settings['cleaning_label'], ENT_QUOTES, 'UTF-8'), $cleaning);
        }

        $electricity = $value($reservation['elektrik'] ?? '');
        if ($electricity !== '' && $electricity !== '0' && $this->feeNumber($electricity) > 0) {
            $extraTotal += $this->feeNumber($electricity);
            $electricityRow = $this->mailClassicRow('Elektrik Ücreti', $electricity);
        }

        // Isıtmalı havuz. Kolonlar reservation_extras.pool'dan (rezervasyon güncellemenin yazdığı yer). Ovillam:
        // isitmaliHavuzBool seçiliyse isitmaliHavuz. Garantivillam: flag_column '' ve amount_column 'isitma'; tutar boş/0
        // değilse yazılır. Etiket ve biçim reservation_mail.heated_pool'dan (format = true: "1.500 TL").
        $pool = $settings['heated_pool'];
        $localExtras = is_array($this->app['reservation_extras'] ?? null) ? $this->app['reservation_extras'] : [];
        $poolCfg = ReservationPoolColumns::resolve(
            array_replace_recursive(self::EXTRAS_DEFAULTS, $localExtras),
            $localExtras,
            $this->rowHas($reservation)
        )['pool'] ?? [];
        $row = array_change_key_case($reservation, CASE_LOWER);
        $amountColumn = strtolower(trim((string) ($poolCfg['amount_column'] ?? '')));
        $flagColumn = strtolower(trim((string) ($poolCfg['flag_column'] ?? '')));
        $poolEnabled = $poolCfg['enabled'] ?? 'auto';
        $poolAmount = $poolEnabled !== false && $amountColumn !== '' ? $value($row[$amountColumn] ?? '') : '';
        if ($flagColumn !== '' && array_key_exists($flagColumn, $row)) {
            $poolFlag = $row[$flagColumn];
            $poolSelected = $poolFlag === true || $poolFlag === 1 || $poolFlag === '1';
        } else {
            $poolSelected = $poolAmount !== '' && $poolAmount !== '0' && $this->feeNumber($poolAmount) > 0;
        }
        if ($poolSelected) {
            $extraTotal += $this->feeNumber($poolAmount);
            $heatedRow = $this->mailClassicRow(
                htmlspecialchars($pool['label'], ENT_QUOTES, 'UTF-8'),
                $pool['format'] ? $this->mailPanelFormat($poolAmount, $doviz) : $poolAmount
            );
        }

        try {
            $extras = $this->fetchAll(
                $pdo,
                'SELECT * FROM Reservation.vw_ReservationExtraPayments WHERE ReservationId = :id',
                [':id' => (int) ($reservation['id'] ?? 0)]
            );
        } catch (\PDOException $e) {
            $extras = [];
        }
        foreach ($extras as $row) {
            $extraTotal += $this->feeNumber($row['TotalAmount'] ?? '');
            $extraPaymentRows .= $this->mailClassicRow(
                htmlspecialchars((string) ($row['Title'] ?? ''), ENT_QUOTES, 'UTF-8'),
                ($row['Symbol'] ?? '') . ($row['TotalAmount'] ?? '')
            );
        }

        // Panel {-TotalPayments-} / {-odenen-html-} / {-KalanHtml-}: genel toplam = konaklama + ek ücretler (hasar hariç);
        // ödenen = ön ödemeliyse ön ödeme, değilse konaklama tutarı; kalan = genel toplam - ödenen.
        $total = $stay + $extraTotal;
        $paid = $partial ? $this->feeNumber($reservation['on_odeme'] ?? '') : $stay;

        $entryTotalLabel = htmlspecialchars($settings['entry_total_label'], ENT_QUOTES, 'UTF-8');

        // Onay maili: panel şablonunda elektrik satırı yoktu ama tutarı genel toplama giriyordu; burada satır da gösterilir.
        $approved = $cleaningRow . $electricityRow . $heatedRow . $extraPaymentRows
            . $this->mailClassicRow('Genel Toplam', $this->mailClassicMoney($total, $doviz))
            . $this->mailClassicRow('Ödenen', $this->mailClassicMoney($paid, $doviz))
            . $this->mailClassicRow($entryTotalLabel !== '' ? $entryTotalLabel : 'Kalan Tutar', $this->mailClassicMoney($total - $paid, $doviz));

        // entry_total_label verilmişse opsiyon mailinin ek ücret satırlarının altına "Girişte Ödenecek Toplam" gelir
        // (genel toplam - ödenen; onay mailindeki son satırla aynı tutar, hasar depozitosu hariç).
        $entryTotalRow = $entryTotalLabel !== '' && $total - $paid > 0
            ? $this->mailClassicRow('<b>' . $entryTotalLabel . '</b>', $this->mailClassicMoney($total - $paid, $doviz))
            : '';

        return [
            'onOdemeHtml' => $prepaid,
            'ekstraHtml' => $cleaningRow . $electricityRow . $heatedRow . $extraPaymentRows . $entryTotalRow,
            'onayHtml' => $approved,
            'genelToplam' => $this->mailClassicMoney($total, $doviz),
            'konaklamaTutari' => $this->mailClassicMoney($stay, $doviz),
        ];
    }

    /** Panel doviz_cevir_format(tutar, doviz): "1.500 TL" / "€ 1.200" / "1.500,50 TL" (sayı değilse olduğu gibi). */
    private function mailPanelFormat(string $raw, string $doviz): string
    {
        $number = $this->moneyValue($raw);
        if ($number === null) {
            return $raw;
        }
        $number = (float) $number;
        $decimals = abs($number - round($number)) > 0.000001 ? 2 : 0;
        $text = number_format($number, $decimals, ',', '.');
        $prefix = ['pound' => '£ ', 'gbp' => '£ ', 'dolar' => '$ ', 'usd' => '$ ', 'euro' => '€ ', 'eur' => '€ '];
        if ($doviz === 'tl' || $doviz === 'try' || $doviz === '') {
            return $text . ' TL';
        }

        return ($prefix[$doviz] ?? '') . $text;
    }

    /** Panel doviz_cevir(tutar, d, d, true, "0"): "₺ 45.000" / "€ 1.200" (kuruşsuz, binlik "."). */
    private function mailClassicMoney(float $amount, string $doviz): string
    {
        $symbols = ['tl' => '₺ ', 'try' => '₺ ', 'euro' => '€ ', 'eur' => '€ ', 'dolar' => '$ ', 'usd' => '$ ', 'pound' => '£ ', 'gbp' => '£ '];
        $text = number_format(round($amount), 0, ',', '.');

        return ($symbols[$doviz] ?? '') . $text;
    }

    /** Ovillam panel htmlSablonItem. Başlık HTML olarak (etiket içerebilir), değer kaçışlı yazılır. */
    private function mailClassicRow(string $titleHtml, string $value): string
    {
        return '<tr>'
            . "<td width='217'><font style='font-size: 14px' size='2'>" . $titleHtml . '</font></td>'
            . "<td width='63'><font style='font-size: 14px' size='2'>" . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '</font></td>'
            . '</tr>';
    }

    /**
     * Villanın sitedeki sayfası. Ovillam paneli üst url'yi (ust_url{dbtable}) başa ekler; kolon yoksa sadece url.
     *
     * @param array<string,mixed> $home
     */
    private function villaPageUrl(array $home, string $suffix, string $domain): string
    {
        $home = array_change_key_case($home, CASE_LOWER);
        $path = trim(trim((string) ($home['url'] ?? '')), '/');
        if ($path === '' || $domain === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $path) === 1) {
            return $path;
        }
        $parent = trim(trim((string) ($home['ust_url' . strtolower($suffix)] ?? '')), '/');

        return rtrim($domain, '/') . '/' . ($parent !== '' ? $parent . '/' : '') . $path;
    }

    /**
     * Google Haritalar yol tarifi (panel: google.com/maps/dir//{enlem},{boylam}/@{enlem},{boylam},17z). Konum yoksa boş.
     *
     * @param array<string,mixed> $home
     */
    private function villaMapUrl(array $home): string
    {
        $home = array_change_key_case($home, CASE_LOWER);
        $lat = str_replace(',', '.', trim((string) ($home['enlem'] ?? '')));
        $lng = str_replace(',', '.', trim((string) ($home['boylam'] ?? '')));
        if (!is_numeric($lat) || !is_numeric($lng) || ((float) $lat == 0.0 && (float) $lng == 0.0)) {
            return '';
        }

        return 'https://www.google.com/maps/dir//' . $lat . ',' . $lng . '/@' . $lat . ',' . $lng . ',17z';
    }

    /** genel{suffix} tablosundaki sayfa yolu alanı (panel qsql("kartileodeUrl") vb.); kolon yoksa boş. */
    private function genelPath(PDO $pdo, string $suffix, string $column): string
    {
        try {
            $row = $pdo->query('SELECT TOP 1 * FROM genel' . $suffix)->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return '';
        }
        if (!is_array($row)) {
            return '';
        }
        $row = array_change_key_case($row, CASE_LOWER);

        return trim(trim((string) ($row[strtolower($column)] ?? '')), '/');
    }

    /**
     * kayitlar satırında (SELECT *) kolon var mı; büyük/küçük harf duyarsız.
     *
     * @param array<string,mixed> $reservation
     * @return callable(string):bool
     */
    private function rowHas(array $reservation): callable
    {
        $keys = array_change_key_case($reservation, CASE_LOWER);

        return function (string $name) use ($keys): bool {
            return $name !== '' && array_key_exists(strtolower($name), $keys);
        };
    }

    /**
     * Panel mail_sablon_html ödeme satırları: ön ödeme, villaya girişte ödenecek (ön ödemeli), temizlik, ısıtmalı havuz,
     * elektrik, ekstra ödemeler ve (ekstra varsa) girişte ödenecek toplam. Değerler panelde olduğu gibi ham yazılır.
     *
     * @param array<string,mixed> $reservation
     */
    private function mailPaymentRowsHtml(PDO $pdo, array $reservation, int $siteId, bool $english, string $doviz, bool $partial): string
    {
        $labels = $english
            ? ['on' => 'Advance Payment Amount', 'kalan' => 'Amount to be Paid on Villa Entry', 'temizlik' => 'Cleaning Fee',
                'elektrik' => 'Electricity Fee', 'isitma' => 'Heated Fee', 'toplam' => 'Total Amount to be Paid on Entry']
            : ['on' => 'Ön Ödeme Tutarı', 'kalan' => 'Villaya Girişte Ödenecek Tutar', 'temizlik' => 'Temizlik Ücreti',
                'elektrik' => 'Elektrik Ücreti', 'isitma' => 'Isıtmalı Havuz Ücreti', 'toplam' => 'Girişte Ödenecek Toplam Tutar'];
        if (!$english) {
            $settings = $this->mailSettings();
            $labels['kalan'] = $settings['remaining_label'] !== '' ? $settings['remaining_label'] : $labels['kalan'];
            $labels['toplam'] = $settings['entry_total_label'] !== '' ? $settings['entry_total_label'] : $labels['toplam'];
        }

        $html = '';
        $remaining = 0.0;
        $extra = 0.0;
        $value = function ($v): string {
            return trim((string) $v);
        };

        if ($partial) {
            $remaining = $this->mailNumber($reservation['kalan'] ?? '');
            $html .= $this->mailRow($labels['on'], $value($reservation['on_odeme'] ?? ''));
            $html .= $this->mailRow($labels['kalan'], $value($reservation['kalan'] ?? ''));
        }

        $cleaning = $value($reservation['temizlik'] ?? '');
        if ($cleaning !== '' && $cleaning !== '0') {
            $extra += $this->mailNumber($cleaning);
            $html .= $this->mailRow($labels['temizlik'], $cleaning);
        }

        // Isıtmalı havuz: kolonlar reservation_extras.pool'dan (varsayılan isitmaliHavuzBool + isitmaliHavuz;
        // garantivillam / kiralikvillakalkanda: seçim kolonu yok, kayitlar.isitma tutarı 0'dan büyükse seçilmiş).
        $poolExtras = is_array($this->app['reservation_extras'] ?? null) ? $this->app['reservation_extras'] : [];
        $poolCfg = ReservationPoolColumns::resolve(
            array_replace_recursive(self::EXTRAS_DEFAULTS, $poolExtras),
            $poolExtras,
            $this->rowHas($reservation)
        )['pool'] ?? [];
        $poolRow = array_change_key_case($reservation, CASE_LOWER);
        $poolAmountKey = strtolower(trim((string) ($poolCfg['amount_column'] ?? '')));
        $poolFlagKey = strtolower(trim((string) ($poolCfg['flag_column'] ?? '')));
        $poolValue = ($poolCfg['enabled'] ?? 'auto') !== false && $poolAmountKey !== '' ? $value($poolRow[$poolAmountKey] ?? '') : '';
        if ($poolFlagKey !== '' && array_key_exists($poolFlagKey, $poolRow)) {
            $heated = $poolRow[$poolFlagKey];
            $heatedSelected = $heated === true || $heated === 1 || $heated === '1';
        } else {
            $heatedSelected = $poolValue !== '' && $poolValue !== '0' && $this->mailNumber($poolValue) > 0;
        }
        if ($heatedSelected) {
            $extra += $this->mailNumber($poolValue);
            $html .= $this->mailRow($labels['isitma'], $poolValue);
        }

        try {
            $extras = $this->fetchAll(
                $pdo,
                'SELECT * FROM Reservation.vw_ReservationExtraPayments WHERE ReservationId = :id',
                [':id' => (int) ($reservation['id'] ?? 0)]
            );
        } catch (\PDOException $e) {
            $extras = [];
        }
        foreach ($extras as $row) {
            $extra += $this->mailNumber($row['TotalAmount'] ?? '');
            $html .= $this->mailRow((string) ($row['Title'] ?? ''), ($row['Symbol'] ?? '') . ($row['TotalAmount'] ?? ''));
        }

        $electricity = $value($reservation['elektrik'] ?? '');
        if ($electricity !== '' && $electricity !== '0') {
            $extra += $this->mailNumber($electricity);
            $html .= $this->mailRow($labels['elektrik'], $electricity);
        }

        if ($extra != 0.0) {
            $color = $siteId === 3 ? '#d84d64' : '#ed7823';
            $html .= '<tr>'
                . "<td style='padding: 5px 12px;'><strong style='padding-inline-end: 8px; font-size: 14px; color:" . $color . ";font-weight:700'>"
                . htmlspecialchars($labels['toplam'], ENT_QUOTES, 'UTF-8') . '</strong></td>'
                . "<td style='float: right; padding: 5px 12px; text-align: end; font-size: 14px; font-weight: 600; color: #4A4B54;'><strong>"
                . htmlspecialchars($this->mailMoney((string) ($remaining + $extra), $doviz), ENT_QUOTES, 'UTF-8') . '</strong></td>'
                . '</tr>';
        }

        return $html;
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

    /** "https://web.site.com" / "https://www.site.com" / "https://site.com" -> "https://cdn.site.com/". */
    private function cdnFromDomain(string $domain): string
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

    /** Panel ms_fn + UrlDuzenle: mailsablon.icerik{suffix} ({siteadi}, "../../../../../" doldurulur). Tablo/kayıt yoksa boş. */
    private function mailText(PDO $pdo, int $id, string $suffix, string $siteName, string $urlBase = ''): string
    {
        try {
            $row = $this->fetchOne($pdo, 'SELECT * FROM mailsablon WHERE id = :id', [':id' => $id]);
        } catch (\PDOException $e) {
            return '';
        }
        if (!is_array($row)) {
            return '';
        }

        $text = (string) ($row['icerik' . $suffix] ?? $row['icerik'] ?? '');
        if ($urlBase !== '') {
            $text = str_ireplace('../../../../../', $urlBase, $text);
        }

        return str_replace('{siteadi}', $siteName, $text);
    }

    /** Panel htmlSablonItem: başlık / değer satırı. */
    private function mailRow(string $title, string $value): string
    {
        return '<tr>'
            . "<td style='padding: 5px 12px;'><strong style='padding-inline-end: 8px; font-size: 14px; font-weight: 600; color: #4a4b5499;'>"
            . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</strong></td>'
            . "<td style='float: right; padding: 5px 12px; text-align: end; font-size: 14px; font-weight: 600; color: #4A4B54;'><strong>"
            . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '</strong></td>'
            . '</tr>';
    }

    /**
     * Panel siparis_1 banka hesapları (hesaplar, kullanici = 0: sitenin hesapları, siralama sırasıyla).
     * Her hesap için panelin mail kutusu (HTML) üretilir; seçim Natsisa'da yapılır.
     * reservation_mail.bank_html_style = classic: ovillam (odemeBekliyorMailSablonGetir) satırları.
     *
     * @param array{bank_html_style:string,active_bank_accounts_only:bool,relative_url_base:string,signature_url:string}|null $settings
     * @return array<int,array<string,mixed>> id, banka, hesapAdi, html, subeKodu, hesapNo, ibanTl, ibanEuro, ibanDolar, ibanPound
     */
    private function mailBankAccounts(PDO $pdo, bool $english, string $cdn, ?array $settings = null, int $siteId = 0): array
    {
        $settings = $settings ?? $this->mailSettings();
        $sql = 'SELECT * FROM hesaplar WHERE kullanici = 0'
            . ($settings['active_bank_accounts_only'] ? ' AND aktif = 1' : '')
            . ' ORDER BY siralama ASC';
        try {
            $accounts = $this->fetchAll($pdo, $sql);
        } catch (\PDOException $e) {
            return [];
        }
        // hesaplar.site (varsa): rezervasyonun sitesine ait hesaplar. O siteye atanmış hesap yoksa (site kolonu hep 1 olan
        // kurulumlar) liste süzülmez; böylece tek siteli panellerin davranışı değişmez.
        if ($siteId > 0 && $accounts !== [] && array_key_exists('site', array_change_key_case($accounts[0], CASE_LOWER))) {
            $forSite = array_values(array_filter($accounts, function ($a) use ($siteId) {
                $a = array_change_key_case($a, CASE_LOWER);
                return (int) ($a['site'] ?? 0) === $siteId;
            }));
            if ($forSite !== []) {
                $accounts = $forSite;
            }
        }
        if ($settings['bank_html_style'] === 'classic') {
            return $this->mailBankAccountsClassic($accounts, $english, $cdn);
        }

        $t = $english
            ? ['alici' => 'Recipient', 'sube' => 'Branch code', 'hesap' => 'Account number']
            : ['alici' => 'Alıcı', 'sube' => 'Şube Kodu', 'hesap' => 'Hesap No'];
        $e = function ($v): string {
            return htmlspecialchars(trim((string) $v), ENT_QUOTES, 'UTF-8');
        };
        $line = function (string $label, $value) use ($e): string {
            return "<tr style='display: block; height: 25%; font-size: 14px; color: #4A4B54;'><td>"
                . '<span>' . $e($label) . ' :</span> <span>' . $e($value) . '</span></td></tr>';
        };

        $result = [];
        foreach ($accounts as $a) {
            $image = rtrim($cdn, '/') . '/uploads/' . trim((string) ($a['resim'] ?? '')) . '?l=0';
            $rows = $line($t['alici'], $a['hesap_adi'] ?? '');
            foreach ([
                         [$t['sube'], 'sube_kod'],
                         [$t['hesap'], 'hesap_no'],
                         ['TL IBAN', 'iban_tl'],
                         ['GBP IBAN', 'iban_pound'],
                         ['EUR IBAN', 'iban_euro'],
                         ['USD IBAN', 'iban_dolar'],
                     ] as [$label, $column]) {
                if (trim((string) ($a[$column] ?? '')) !== '') {
                    $rows .= $line($label, $a[$column]);
                }
            }

            $html = "<tr style='margin-bottom: 36px; display: block;'><td class='sm-ml-0' style='margin-left: 20px; display: block'>"
                . "<table style='width: 100%;' cellpadding='0' cellspacing='0' role='presentation'><tbody><tr>"
                . "<td class='sm-float-left sm-w-full' style='float: none; width: 154px'>"
                . "<div class='sm-w-full sm-mx-0 sm-mb-4' style='margin-left: auto; margin-right: auto; height: 83px; width: 154px; overflow: hidden; border-radius: 4px; border: 1px solid #d1d5db; text-align: center'>"
                . "<img src='" . $e($image) . "' alt='Resim' width='114' height='78' style='max-width: 100%; vertical-align: middle; line-height: 1; border: 0; object-fit: contain;'>"
                . '</div></td>'
                . "<td class='sm-ml-0' style='margin-left: 36px; display: block'>"
                . "<table style='height: 85px;' cellpadding='0' cellspacing='0' role='presentation'><tbody>" . $rows . '</tbody></table>'
                . '</td></tr></tbody></table></td></tr>';

            $result[] = [
                'id' => (int) ($a['id'] ?? 0),
                'banka' => trim((string) ($a['banka'] ?? '')),
                'hesapAdi' => trim((string) ($a['hesap_adi'] ?? '')),
                // Düz alanlar (WhatsApp / SMS değişkenleri: banka, alıcı, para birimine göre IBAN).
                'subeKodu' => trim((string) ($a['sube_kod'] ?? '')),
                'hesapNo' => trim((string) ($a['hesap_no'] ?? '')),
                'ibanTl' => trim((string) ($a['iban_tl'] ?? '')),
                'ibanEuro' => trim((string) ($a['iban_euro'] ?? '')),
                'ibanDolar' => trim((string) ($a['iban_dolar'] ?? '')),
                'ibanPound' => trim((string) ($a['iban_pound'] ?? '')),
                'html' => $html,
            ];
        }

        return $result;
    }

    /**
     * Ovillam paneli banka satırları (inc/Functions.asp odemeBekliyorMailSablonGetir). Her hesap: logo + Alıcı,
     * TL / EURO / GBP / USD IBAN, Şube Kodu, Hesap No. Şablonda dış tablo ve "Banka Hesap Bilgilerimiz" başlığı olur.
     *
     * @param array<int,array<string,mixed>> $accounts
     * @return array<int,array<string,mixed>> id, banka, hesapAdi, html, subeKodu, hesapNo, ibanTl, ibanEuro, ibanDolar, ibanPound
     */
    private function mailBankAccountsClassic(array $accounts, bool $english, string $cdn): array
    {
        $t = $english
            ? ['alici' => 'Recipient', 'sube' => 'Branch Code', 'hesap' => 'Account No']
            : ['alici' => 'Alıcı', 'sube' => 'Şube Kodu', 'hesap' => 'Hesap No'];
        $e = function ($v): string {
            return htmlspecialchars(trim((string) $v), ENT_QUOTES, 'UTF-8');
        };
        $cell = 'font-family: sans-serif; font-size: 14px; vertical-align: top;';
        $line = function (string $label, $value) use ($e, $cell): string {
            return '<tr>'
                . '<td style="' . $cell . '"><span style="font-size: 10px; color: #4e4e4e; font-weight: 500; font-style: normal;">' . $e($label) . '</span></td>'
                . '<td style="' . $cell . '"><span style="font-size: 10px; color: #4e4e4e; font-weight: 700; font-style: normal;">:</span></td>'
                . '<td style="' . $cell . ' width: 17px;">&nbsp;</td>'
                . '<td style="' . $cell . '"><span style="font-size: 10px; color: #4e4e4e; font-weight: 700; font-style: normal;">' . $e($value) . '</span></td>'
                . '</tr>';
        };

        $result = [];
        foreach ($accounts as $a) {
            $image = rtrim($cdn, '/') . '/uploads/' . trim((string) ($a['resim'] ?? '')) . '?l=0';
            $rows = $line($t['alici'], $a['hesap_adi'] ?? '');
            foreach ([
                         ['TL IBAN', 'iban_tl'],
                         ['EURO IBAN', 'iban_euro'],
                         ['GBP IBAN', 'iban_pound'],
                         ['USD IBAN', 'iban_dolar'],
                         [$t['sube'], 'sube_kod'],
                         [$t['hesap'], 'hesap_no'],
                     ] as [$label, $column]) {
                if (trim((string) ($a[$column] ?? '')) !== '') {
                    $rows .= $line($label, $a[$column]);
                }
            }

            $html = '<tr><td style="font-family: sans-serif; font-size: 14px; vertical-align: middle;">'
                . '<div style="margin-top: 12px; width: max-content; border-radius: 12px; background-color: #fff; padding: 9px; border: 2px solid #b9b9b9; margin-right: 10px;">'
                . '<img src="' . $e($image) . '" width="138" height="40" alt="" style="vertical-align: middle; line-height: 1; border: none; -ms-interpolation-mode: bicubic; max-width: 100%; object-fit: contain;">'
                . '</div></td>'
                . '<td style="font-family: sans-serif; font-size: 14px; vertical-align: middle;">'
                . '<table style="border-collapse: separate; mso-table-lspace: 0pt; mso-table-rspace: 0pt;" cellpadding="0" cellspacing="0" role="none">'
                . $rows . '</table></td></tr>'
                . '<tr style="height: 20px;"><td colspan="2"></td></tr>';

            $result[] = [
                'id' => (int) ($a['id'] ?? 0),
                'banka' => trim((string) ($a['banka'] ?? '')),
                'hesapAdi' => trim((string) ($a['hesap_adi'] ?? '')),
                // Düz alanlar (WhatsApp / SMS değişkenleri: banka, alıcı, para birimine göre IBAN).
                'subeKodu' => trim((string) ($a['sube_kod'] ?? '')),
                'hesapNo' => trim((string) ($a['hesap_no'] ?? '')),
                'ibanTl' => trim((string) ($a['iban_tl'] ?? '')),
                'ibanEuro' => trim((string) ($a['iban_euro'] ?? '')),
                'ibanDolar' => trim((string) ($a['iban_dolar'] ?? '')),
                'ibanPound' => trim((string) ($a['iban_pound'] ?? '')),
                'html' => $html,
            ];
        }

        return $result;
    }

    /** Panel DovizTemizle: para birimi yazılarını ve ayırıcıları temizleyip sayı döner. */
    private function mailNumber($value): float
    {
        $number = $this->moneyValue($value);

        return $number === null ? 0.0 : (float) $number;
    }

    /** Panel doviz_cevir_format: binlik ".", kuruş ","; tl -> "x TL", euro/dolar/pound -> "€ x" / "$ x" / "£ x". */
    private function mailMoney($value, string $doviz): string
    {
        $number = $this->moneyValue($value);
        if ($number === null) {
            return trim((string) $value);
        }
        $decimals = abs($number - floor($number)) > 0.0001 ? 2 : 0;
        $text = number_format($number, $decimals, ',', '.');

        switch ($doviz) {
            case 'tl':
            case 'try':
                return $text . ' TL';
            case 'pound':
                return '£ ' . $text;
            case 'dolar':
                return '$ ' . $text;
            case 'euro':
                return '€ ' . $text;
            default:
                return $text;
        }
    }

    /**
     * kayitlar.depozito_orani (panelin rezervasyona yazdığı ön ödeme oranı, 0-100). Kolon yoksa ya da sayı değilse 0.
     *
     * @param array<string,mixed> $reservation
     */
    private function panelDownRate(array $reservation): float
    {
        foreach ($reservation as $key => $value) {
            if (strtolower((string) $key) === 'depozito_orani') {
                $rate = is_numeric($value) ? (float) $value : 0.0;
                return $rate > 0 && $rate <= 100 ? $rate : 0.0;
            }
        }

        return 0.0;
    }

    /** Panel inc/Functions.asp idHash: Base64("{burasiidkismi_}" + veri). */
    private function idHash(string $data): string
    {
        return base64_encode('{burasiidkismi_}' . $data);
    }

    /** Panel: replace(qsql("domain"), "web.", "www."). Domain sabiti config.php'den gelir. */
    private function paymentDomain(): string
    {
        $domain = defined('Domain') ? trim((string) constant('Domain')) : '';
        if ($domain === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $domain) !== 1) {
            $domain = 'https://' . $domain;
        }

        return rtrim(str_replace('web.', 'www.', $domain), '/');
    }

    /** Ayar tek sayı ya da [siteId|dbtable => id] olabilir (homes_management_cancellation_policy_page_id gibi). */
    private function pageIdSetting(string $key, int $siteId, string $suffix): int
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
     * Site kolon soneki — CalculateController::fieldSuffix ile aynı kural: site_column_suffixes
     * (vars. [1 => '', 2 => '_s2', 3 => '_s3']), alan bazında site_field_suffixes[site][alan].
     */
    private function columnSuffix(int $site, string $field = ''): string
    {
        $suffixes = isset($this->app['site_column_suffixes']) && is_array($this->app['site_column_suffixes'])
            ? $this->app['site_column_suffixes']
            : [1 => '', 2 => '_s2', 3 => '_s3'];
        $suffix = isset($suffixes[$site]) ? (string) $suffixes[$site] : '';
        if ($field !== '' && isset($this->app['site_field_suffixes'][$site][$field])) {
            $suffix = (string) $this->app['site_field_suffixes'][$site][$field];
        }

        return $suffix === '' || preg_match('/^_[A-Za-z0-9]+$/', $suffix) === 1 ? $suffix : '';
    }

    /**
     * Villa satırından oran (önce sonekli, sonra soneksiz kolon). SELECT * kolon adını DB yazımıyla döner
     * (kazancOrani / Depozito…): harf duyarsız eşlenir.
     *
     * @param array<string,mixed> $villa
     */
    private function villaRate(array $villa, string $column, string $suffix): float
    {
        if ($column === '') {
            return 0.0;
        }
        $lower = array_change_key_case($villa, CASE_LOWER);
        foreach (array_unique([strtolower($column . $suffix), strtolower($column)]) as $name) {
            $rate = array_key_exists($name, $lower) ? $this->feeNumber($lower[$name]) : 0.0;
            if ($rate > 0) {
                return $rate;
            }
        }

        return 0.0;
    }

    private function siteTableSuffix(PDO $pdo, int $siteId): string
    {
        if ($siteId <= 0) {
            return '';
        }
        try {
            $row = $this->fetchOne($pdo, 'SELECT dbtable FROM sites WHERE id = :id', [':id' => $siteId]);
        } catch (\PDOException $e) {
            return '';
        }
        $suffix = is_array($row) ? trim((string) ($row['dbtable'] ?? '')) : '';

        return $suffix === '' || preg_match('/^_[A-Za-z0-9]+$/', $suffix) === 1 ? $suffix : '';
    }

    /**
     * Sayfanın içeriği (sayfalar{suffix}.icerik, HTML; &nbsp; boşluk olur). Sayfa id'si yoksa url kalıplarıyla aranır
     * (LIKE, ilk eşleşen). Bulunamazsa ya da tablo / kolon yoksa boş.
     *
     * @param array<int,string> $urlPatterns
     */
    private function pageContent(PDO $pdo, string $suffix, int $pageId, array $urlPatterns = []): string
    {
        try {
            $row = false;
            if ($pageId > 0) {
                $row = $this->fetchOne($pdo, "SELECT icerik FROM sayfalar{$suffix} WHERE id = :id", [':id' => $pageId]);
            } elseif ($urlPatterns !== []) {
                $where = [];
                $params = [];
                foreach (array_values($urlPatterns) as $i => $pattern) {
                    $where[] = 'url LIKE :u' . $i;
                    $params[':u' . $i] = $pattern;
                }
                $row = $this->fetchOne(
                    $pdo,
                    "SELECT TOP 1 icerik FROM sayfalar{$suffix} WHERE " . implode(' OR ', $where) . ' ORDER BY id',
                    $params
                );
            }
        } catch (\PDOException $e) {
            return '';
        }

        return is_array($row) ? trim(str_replace('&nbsp;', ' ', (string) ($row['icerik'] ?? ''))) : '';
    }

    private function pagePath(PDO $pdo, string $suffix, int $pageId): string
    {
        if ($pageId <= 0) {
            return '';
        }
        try {
            $row = $this->fetchOne($pdo, "SELECT url FROM sayfalar{$suffix} WHERE id = :id", [':id' => $pageId]);
        } catch (\PDOException $e) {
            return '';
        }

        return is_array($row) ? trim(trim((string) ($row['url'] ?? '')), '/') : '';
    }

    private function ibansec(): void
    {
        $ibanId = (int) $this->request->query('iban_id', 0);
        if ($ibanId <= 0) {
            throw new HttpException('Lütfen geçerli bir iban_id gönderin.', 'VALIDATION', 422);
        }

        $rows = $this->fetchAll(
            $this->db->pdo(),
            'SELECT * FROM hesaplar WHERE id = :id',
            [':id' => $ibanId]
        );

        $this->response->success([
            'ibansec' => $rows,
        ]);
    }

    /**
     * @return array<string,mixed>|false
     */
    private function fetchReservation(PDO $pdo, int $id)
    {
        $sql = "SELECT *,
                    (SELECT site FROM sites WHERE id = kayitlar.site) AS siteadi,
                    CASE
                        WHEN doviz = 'euro' THEN 'EUR'
                        WHEN doviz = 'dolar' THEN 'USD'
                        WHEN doviz = 'pound' THEN 'GBP'
                        ELSE 'TRY'
                    END AS btrans_para_birimi,
                    ISNULL(btrans_iban, '00') AS btrans_iban,
                    ISNULL(btrans_odeme_bilgisi, 0) AS btrans_odeme_bilgisi,
                    ISNULL(btrans_odeme_yontemi, 4) AS btrans_odeme_yontemi,
                    ISNULL(iyzico_odeme, 1) AS iyzico_odeme,
                    ISNULL(kazancorani, 0) AS kazancorani,
                    ISNULL(
                        onaylanmaTarihi2,
                        (
                            CASE
                                WHEN CHARINDEX('-', onaylanmaTarihi) > 0
                                    THEN CONVERT(date, CONVERT(date, onaylanmaTarihi, 102), 103)
                                ELSE CONVERT(date, onaylanmaTarihi, 103)
                            END
                        )
                    ) AS onaytarihi,
                    ISNULL(eskifiyat, '') AS eskifiyat,
                    ISNULL(promotionCode, '') AS promotionCode,
                    CONVERT(varchar, kayitlar.rez_tarihi, 104) AS rez_tarihix,
                    CONVERT(varchar, kayitlar.gelecek_tarih, 104) AS gelecek_tarihx,
                    ISNULL((SELECT baslik FROM satis_kanallari WHERE id = kayitlar.satis_kanallari_id), '') AS satiskanali,
                    ISNULL(arandi, 0) AS arandi
                FROM kayitlar
                WHERE id = :id";

        return $this->fetchOne($pdo, $sql, [':id' => $id]);
    }

    /**
     * @param array<string,mixed> $reservation
     * @param array<string,mixed> $personInfo
     * @return array{yetiskin:int,cocuk:int,bebek:int,toplam:int}
     */
    private function personCountInfo(array $reservation, array $personInfo): array
    {
        $sources = [$reservation, $personInfo];

        $adult = $this->firstIntFrom($sources, ['yetiskin', 'yetiskin_sayisi', 'adult', 'adults'], -1);
        if ($adult < 0) {
            $adult = $this->firstIntFrom([$reservation], ['kisi'], 0);
        }
        $child = $this->firstIntFrom($sources, ['cocuk', 'cocuk_sayisi', 'child', 'children'], 0);
        $baby = $this->firstIntFrom($sources, ['bebek', 'bebek_sayisi', 'infant', 'baby'], 0);

        return [
            'yetiskin' => $adult,
            'cocuk' => $child,
            'bebek' => $baby,
            'toplam' => $adult + $child + $baby,
        ];
    }

    /**
     * @param array<string,mixed> $reservation
     * @param array<string,mixed> $dolu
     * @param array<string,mixed> $villa
     * @param array{yetiskin:int,cocuk:int,bebek:int,toplam:int} $personCountInfo
     * @param array<string,array<int,array<string,mixed>>> $documentLogs
     * @param array<string,mixed> $documentState
     * @param array<int,array<string,mixed>> $personInfoList
     * @return array<string,array<string,mixed>>
     */
    private function detailSections(
        array $reservation,
        array $dolu,
        array $villa,
        array $personCountInfo,
        array $documentLogs,
        array $documentState,
        array $personInfoList
    ): array
    {
        return [
            'rezervasyonBilgileri' => [
                'rezervasyonNo' => $this->intValue($this->firstValueFrom([$reservation], ['id'])),
                'emlakIsmi' => $this->firstValueFrom([$villa, $reservation], ['baslik', 'villa_adi', 'adi', 'emlak_adi']),
                // Villa kodu: config homes_code.target baslik ise kod basliktadir, degilse homes.evkodu.
                'evKodu' => $this->homeCode($villa),
                'emlak_tipi' => $this->firstValueFrom([$villa], ['emlak_tipi_baslik']),
                'emlak_bolgesi' => $this->firstValueFrom([$villa], ['emlak_bolgesi_baslik']),
                // Villanın giriş / çıkış saati (homes.giris_saat / cikis_saat; garantivillam sözleşmesi).
                'girisSaati' => trim((string) $this->firstValueFrom([$villa], ['giris_saat'])),
                'cikisSaati' => trim((string) $this->firstValueFrom([$villa], ['cikis_saat'])),
                'resim_liste' => $this->homeImages($villa),
                'kapak_resmi' => $this->homeCoverImage($villa),
                'satisKanali' => $this->firstValueFrom([$reservation], ['satiskanali', 'satis_kanali', 'satisKanali']) ?: 'site',
                'siteDil' => $this->firstValueFrom([$reservation], ['site_dil', 'siteDil', 'dil', 'lang', 'language']) ?: 'tr',
                'durum' => [
                    // Siteye özel silinme kodu (örn. -1) 5 / Silindi olarak döner.
                    'id' => (int) $this->normalizeStatus($this->intValue($this->firstValueFrom([$dolu, $reservation], ['durum', 'Durum']))),
                    'text' => $this->reservationStatusText((int) $this->normalizeStatus($this->intValue($this->firstValueFrom([$dolu, $reservation], ['durum', 'Durum'])))),
                    // Opsiyon süresi (saat), dolu.saat2. Bitiş kayitlar.saat; başlangıç = bitiş - süre.
                    'opsiyonSuresiSaat' => $this->optionHours($dolu),
                ],
            ],
            'rezervasyonDetaylari' => [
                'girisTarihi' => $this->firstValueFrom([$reservation, $dolu], ['rez_tarihix', 'giris_tarihi', 'rez_tarihi', 'tarih']),
                'cikisTarihi' => $this->firstValueFrom([$reservation, $dolu], ['gelecek_tarihx', 'cikis_tarihi', 'gelecek_tarih', 'tarih2']),
                'geceSayisi' => $this->nightCount($reservation),
                'yetiskin' => $personCountInfo['yetiskin'],
                'cocuk' => $personCountInfo['cocuk'],
                'bebek' => $personCountInfo['bebek'],
                // Müşterinin girdiği not (kayitlar.not). Panelin özel notu (OzNot) ayrı: detay.notlar.ozNot.
                'musteriNotu' => $this->firstValueFrom([$reservation], ['not', 'musteri_notu']),
            ],
            'misafirler' => $this->guestInfo($personInfoList, $reservation, $personCountInfo),
            'odemeBilgileri' => [
                'odemeTuru' => [
                    'id' => $this->intValue($this->firstValueFrom([$reservation], ['tur', 'odeme_turu'])),
                    'text' => $this->paymentTypeText($this->intValue($this->firstValueFrom([$reservation], ['tur', 'odeme_turu']))),
                ],
                'odemeSekli' => [
                    'id' => $this->intValue($this->firstValueFrom([$reservation], ['odeme', 'odeme_sekli'])),
                    'text' => $this->paymentMethodText($this->intValue($this->firstValueFrom([$reservation], ['odeme', 'odeme_sekli']))),
                ],
                // Rezervasyona seçilmiş banka hesabı (kayitlar.banka = hesaplar.id; 0 = seçilmemiş).
                'bankaId' => (int) ($reservation['banka'] ?? 0),
                // Rapor notu (kayitlar.raporNot; ödeme raporundaki not, Western'de teslim alan kişi). Kolon yoksa null.
                'raporNot' => (function () use ($reservation): ?string {
                    foreach ($reservation as $key => $value) {
                        if (strtolower((string) $key) === 'rapornot') {
                            return trim((string) ($value ?? ''));
                        }
                    }
                    return null;
                })(),
                'paraBirimi' => $this->firstValueFrom([$reservation], ['btrans_para_birimi', 'doviz']),
                'toplamUcret' => $this->moneyValue($this->firstValueFrom([$reservation], ['toplam_tutar'])),
                'onOdeme' => $this->moneyValue($this->firstValueFrom([$reservation], ['on_odeme'])),
                'kalanOdeme' => $this->moneyValue($this->firstValueFrom([$reservation], ['kalan'])),
                'kazancOran' => $this->moneyValue($this->firstValueFrom([$reservation], ['kazancorani'])),
                'depozitoOrani' => $this->moneyValue($this->firstValueFrom([$reservation, $villa], ['depozito_orani', 'depozitoOrani', 'depozitoorani'])),
                'temizlikUcreti' => $this->moneyValue($this->firstValueFrom([$reservation, $villa], ['temizlik', 'temizlik_ucreti', 'temizlikUcreti'])),
                'depozitoUcretiGiriste' => $this->moneyValue($this->firstValueFrom([$reservation, $villa], ['depozito_ucreti', 'depozitoUcreti', 'depozito'])),
            ],
            'sozlesmeler' => [
                'belgeKayitlari' => $documentState,
                'sozlesme' => $this->documentLogsOrNotSent($documentLogs, ['Sözleşme', 'SÃ¶zleÅŸme']),
                'odemeBelgesi' => $this->documentLogsOrNotSent($documentLogs, ['Ödeme Belgesi', 'Ã–deme Belgesi']),
                'iptalSartlari' => $this->documentLogsOrNotSent($documentLogs, ['İptal Şartları', 'Ä°ptal ÅžartlarÄ±']),
                'kiralamaSozlesmesi' => $this->documentLogsOrNotSent($documentLogs, ['Kiralama Sözleşmesi', 'Kiralama SÃ¶zleÅŸmesi']),
                'islemKaydi' => $documentLogs,
            ],
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $personInfoList
     * @return array<int,array<string,mixed>>
     */
    private function guestInfo(array $personInfoList, array $reservation, array $personCountInfo): array
    {
        $guests = [];

        foreach ($personInfoList as $personInfo) {
            $parsedGuests = $this->guestsFromPeopleColumn($personInfo);
            if ($parsedGuests !== []) {
                foreach ($parsedGuests as $guest) {
                    $guests[] = $this->withoutEmptyValues($guest);
                }
                continue;
            }

            $guests[] = $this->withoutEmptyValues([
                'id' => $this->nullableIntValue($this->firstValueFrom([$personInfo], ['id'])),
                'siparisKodu' => $this->nullableIntValue($this->firstValueFrom([$personInfo], ['siparis_kodu'])),
                'tip' => null,
                'isim' => $this->firstValueFrom([$personInfo], ['isim']),
                'tc' => $this->firstValueFrom([$personInfo], ['tc']),
                'eposta' => $this->firstValueFrom([$personInfo], ['eposta']),
                'adres' => $this->firstValueFrom([$personInfo], ['adres']),
                'onay' => $this->boolValue($this->firstValueFrom([$personInfo], ['onay'])),
                'telefon' => $this->firstValueFrom([$personInfo], ['telefon']),
                'faturatipi' => $this->nullableIntValue($this->firstValueFrom([$personInfo], ['faturatipi'])),
                'vergidairesi' => $this->firstValueFrom([$personInfo], ['vergidairesi']),
            ]);
        }

        if ($guests === []) {
            $fallbackGuest = $this->withoutEmptyValues([
                'siparisKodu' => $this->nullableIntValue($this->firstValueFrom([$reservation], ['id'])),
                'tip' => 'Ana Misafir',
                'isim' => $this->firstValueFrom([$reservation], ['musteri', 'musteri_adi', 'adsoyad', 'ad_soyad']),
                'telefon' => $this->firstValueFrom([$reservation], ['telefon', 'musteri_teli', 'tel', 'gsm']),
                'eposta' => $this->firstValueFrom([$reservation], ['eposta', 'email', 'mail']),
                'yetiskin' => $personCountInfo['yetiskin'],
                'cocuk' => $personCountInfo['cocuk'],
                'bebek' => $personCountInfo['bebek'],
                'toplam' => $personCountInfo['toplam'],
            ]);

            if ($fallbackGuest !== []) {
                $guests[] = $fallbackGuest;
            }
        }

        return $guests;
    }

    /**
     * @param array<string,mixed> $reservation kayitlar satırı
     * @return array<string,mixed>
     */
    private function operationInfo(array $reservation): array
    {
        $userId = $reservation['gorevliKullaniciId'] ?? null;

        return [
            'arandi' => $this->boolValue($reservation['arandi'] ?? null) === true,
            'gorevliKullaniciId' => $userId === null || $userId === '' ? null : (int) $userId,
            'gorevliKullaniciAdi' => trim((string) ($reservation['gorevliKullaniciAdi'] ?? '')),
            // Eski panelde serbest metin görevli (kayitlar.gorevli); salt okunur.
            'eskiGorevli' => trim((string) ($reservation['gorevli'] ?? '')),
            // Yeni kolonlar (setup/collums) bu sitede var mı.
            'gorevliKolonlariVar' => array_key_exists('gorevliKullaniciId', $reservation),
            // Onay tarihi (ISNULL(onaylanmaTarihi2, onaylanmaTarihi)) YYYY-MM-DD; yazma: reservation-operations/onay-tarihi.
            'onayTarihi' => $this->approvalDateValue($reservation['onaytarihi'] ?? null),
        ];
    }

    /** fetchReservation onaytarihi (date) -> 'YYYY-MM-DD' ya da null. */
    private function approvalDateValue($value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $text = trim((string) ($value ?? ''));
        if ($text === '' || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $text, $m) || $m[1] === '1900') {
            return null;
        }

        return $m[1] . '-' . $m[2] . '-' . $m[3];
    }

    /**
     * @param array<string,mixed> $reservation kayitlar satırı
     * @return array<string,mixed>
     */
    private function reservationNotes(PDO $pdo, int $id, array $reservation): array
    {
        $columns = $this->tableColumns($pdo, 'Reservation', 'ReservationNotes');
        $required = ['noteid', 'reservationid', 'note', 'createdbyname', 'createdat', 'updatedbyname', 'updatedat', 'isdeleted'];
        $ready = $columns !== [] && count(array_intersect($required, array_keys($columns))) === count($required);

        $list = [];
        if ($ready) {
            $rows = $this->fetchAll(
                $pdo,
                'SELECT NoteId, Note, CreatedByName, CONVERT(varchar(19), CreatedAt, 120) AS CreatedAt,
                        UpdatedByName, CONVERT(varchar(19), UpdatedAt, 120) AS UpdatedAt
                 FROM Reservation.ReservationNotes
                 WHERE ReservationId = :id AND ISNULL(IsDeleted, 0) = 0
                 ORDER BY NoteId DESC',
                [':id' => $id]
            );
            foreach ($rows as $row) {
                $list[] = [
                    'id' => (int) $row['NoteId'],
                    'not' => (string) ($row['Note'] ?? ''),
                    'olusturan' => trim((string) ($row['CreatedByName'] ?? '')),
                    'olusturmaTarihi' => $row['CreatedAt'],
                    'guncelleyen' => trim((string) ($row['UpdatedByName'] ?? '')),
                    'guncellemeTarihi' => $row['UpdatedAt'],
                ];
            }
        }

        return [
            'ozNot' => (string) ($reservation['OzNot'] ?? ''),
            'liste' => $list,
            'tabloHazir' => $ready,
        ];
    }

    /** Reservation.passengerInformation beklenen kolonları (mevcut sitelerdeki yapı). */
    private const PASSENGER_COLUMNS = ['id', 'kayitlarId', 'birthDate', 'gender', 'isTurkish', 'name', 'tc', 'birthPlace'];

    /** Reservation.InvoiceData beklenen kolonları (mevcut sitelerdeki yapı). */
    private const INVOICE_COLUMNS = ['id', 'kayitlarId', 'faturatipi', 'isim', 'tcno', 'email', 'telefon', 'mesaj', 'vergidairesi'];

    /**
     * Yeni sistem misafirleri: Reservation.passengerInformation (kayitlarId = kayitlar.id), her misafir bir satır.
     * gender: 1 Erkek, 0 Kadın. isTurkish: 1 Türk vatandaşı (ASP formundaki "Türk Vatandaşı Değil" tersidir).
     * Sadece tabloda bulunan kolonlar okunur; eksik kolon boş döner.
     *
     * @param array<string,string> $columns tableColumns() sonucu
     * @return array<int,array<string,mixed>>
     */
    private function fetchPassengerInformation(PDO $pdo, int $id, array $columns): array
    {
        if (!isset($columns['kayitlarid'])) {
            return [];
        }

        $select = [];
        foreach (self::PASSENGER_COLUMNS as $column) {
            if (isset($columns[strtolower($column)])) {
                $select[] = '[' . $columns[strtolower($column)] . '] AS [' . $column . ']';
            }
        }
        if (isset($columns['birthdate'])) {
            $select[] = 'CONVERT(varchar(10), [' . $columns['birthdate'] . '], 104) AS formattedBirthDate';
            $select[] = 'CONVERT(varchar(10), [' . $columns['birthdate'] . '], 23) AS isoBirthDate';
        }
        $orderBy = isset($columns['id']) ? ' ORDER BY [' . $columns['id'] . '] ASC' : '';

        $rows = $this->fetchAll(
            $pdo,
            'SELECT ' . implode(', ', $select) . '
             FROM Reservation.passengerInformation
             WHERE [' . $columns['kayitlarid'] . '] = :id' . $orderBy,
            [':id' => $id]
        );

        $result = [];
        foreach ($rows as $row) {
            $gender = $this->firstValueFrom([$row], ['gender']);
            $isTurkish = $this->firstValueFrom([$row], ['isTurkish']);
            $result[] = [
                'id' => $this->intValue($this->firstValueFrom([$row], ['id'])),
                'adSoyad' => (string) ($this->firstValueFrom([$row], ['name']) ?? ''),
                'tc' => (string) ($this->firstValueFrom([$row], ['tc']) ?? ''),
                'cinsiyet' => $gender === null ? null : (int) $gender,
                'dogumTarihi' => (string) ($this->firstValueFrom([$row], ['formattedBirthDate']) ?? ''),
                'dogumTarihiIso' => (string) ($this->firstValueFrom([$row], ['isoBirthDate']) ?? ''),
                'dogumYeri' => (string) ($this->firstValueFrom([$row], ['birthPlace']) ?? ''),
                'turkVatandasi' => $isTurkish === null ? true : $this->boolValue($isTurkish) === true,
            ];
        }

        return $result;
    }

    /**
     * Yeni sistem fatura bilgisi: Reservation.InvoiceData, rezervasyonun son kaydı (ASP: order by id desc).
     * faturaTipi: 1 Bireysel, 2 Kurumsal. Sadece tabloda bulunan kolonlar okunur.
     *
     * @param array<string,string> $columns tableColumns() sonucu
     * @return array<string,mixed>|null
     */
    private function fetchInvoiceData(PDO $pdo, int $id, array $columns): ?array
    {
        if (!isset($columns['kayitlarid'])) {
            return null;
        }

        $select = [];
        foreach (self::INVOICE_COLUMNS as $column) {
            if (isset($columns[strtolower($column)])) {
                $select[] = '[' . $columns[strtolower($column)] . '] AS [' . $column . ']';
            }
        }
        // Site fatura formu adresi Reservation.InvoiceData.adress kolonuna yazar (PassengerInformation.php); mesaj boş kalır.
        // Kolon her sitede yok, bu yüzden INVOICE_COLUMNS'a (eksik kolon uyarısı) eklenmedi.
        foreach (['adress', 'adres'] as $addressColumn) {
            if (isset($columns[$addressColumn])) {
                $select[] = '[' . $columns[$addressColumn] . '] AS [adres]';
                break;
            }
        }
        $orderBy = isset($columns['id']) ? ' ORDER BY [' . $columns['id'] . '] DESC' : '';

        $row = $this->fetchOne(
            $pdo,
            'SELECT TOP 1 ' . implode(', ', $select) . '
             FROM Reservation.InvoiceData
             WHERE [' . $columns['kayitlarid'] . '] = :id' . $orderBy,
            [':id' => $id]
        );
        if (!$row) {
            return null;
        }

        $message = trim((string) ($this->firstValueFrom([$row], ['mesaj']) ?? ''));
        $address = trim((string) ($this->firstValueFrom([$row], ['adres']) ?? ''));

        return [
            'id' => $this->intValue($this->firstValueFrom([$row], ['id'])),
            'faturaTipi' => $this->intValue($this->firstValueFrom([$row], ['faturatipi'])) ?: 1,
            'isim' => (string) ($this->firstValueFrom([$row], ['isim']) ?? ''),
            'tcNo' => (string) ($this->firstValueFrom([$row], ['tcno']) ?? ''),
            'email' => (string) ($this->firstValueFrom([$row], ['email']) ?? ''),
            'telefon' => (string) ($this->firstValueFrom([$row], ['telefon']) ?? ''),
            'vergiDairesi' => (string) ($this->firstValueFrom([$row], ['vergidairesi']) ?? ''),
            'mesaj' => $message !== '' ? $message : $address,
            'adres' => $address,
        ];
    }

    /**
     * Eksik tablo ya da kolonları listeler. Boşsa yeni sistem tabloları eksiksizdir.
     *
     * @param array<string,string> $passengerColumns
     * @param array<string,string> $invoiceColumns
     * @return array<int,string>
     */
    private function missingGuestColumns(array $passengerColumns, array $invoiceColumns): array
    {
        $missing = [];
        $tables = [
            'Reservation.passengerInformation' => [$passengerColumns, self::PASSENGER_COLUMNS],
            'Reservation.InvoiceData' => [$invoiceColumns, self::INVOICE_COLUMNS],
        ];
        foreach ($tables as $table => [$existing, $expected]) {
            if ($existing === []) {
                $missing[] = $table;
                continue;
            }
            foreach ($expected as $column) {
                if (!isset($existing[strtolower($column)])) {
                    $missing[] = $table . '.' . $column;
                }
            }
        }

        return $missing;
    }

    /**
     * Rezervasyonun IP adresi: kayitlar.ip, bos ise kayitlar.ipAddress (ovillam vb. sitelerde IP bu kolonda).
     * Virgullu liste gelirse (proxy zinciri) ilk adres alinir.
     *
     * @param array<string,mixed> $row
     */
    private function reservationIpFromRow(array $row): string
    {
        $values = [];
        foreach ($row as $key => $value) {
            $values[strtolower((string) $key)] = $value;
        }
        foreach (['ip', 'ipaddress'] as $key) {
            $ip = trim(explode(',', (string) ($values[$key] ?? ''))[0]);
            if ($ip !== '') {
                return $ip;
            }
        }

        return '';
    }

    /**
     * Tablonun kolonları: küçük harf ad => gerçek ad. Tablo yoksa boş dizi.
     *
     * @return array<string,string>
     */
    private function tableColumns(PDO $pdo, string $schema, string $table): array
    {
        $rows = $this->fetchAll(
            $pdo,
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table',
            [':schema' => $schema, ':table' => $table]
        );

        $columns = [];
        foreach ($rows as $row) {
            $name = (string) $row['COLUMN_NAME'];
            $columns[strtolower($name)] = $name;
        }

        return $columns;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function fetchPersonInfoList(PDO $pdo, int $id): array
    {
        $candidateColumns = [
            'siparis_kodu',
            'siparisKodu',
            'kayitlarId',
            'kayit_id',
            'rezervasyon_id',
            'rezid',
        ];

        $whereParts = [];
        foreach ($candidateColumns as $column) {
            if ($this->columnExists($pdo, 'dbo.kisi_bilgileri', $column)) {
                $whereParts[] = '[' . $column . '] = :id';
            }
        }

        if ($whereParts === []) {
            return [];
        }

        $orderBy = $this->columnExists($pdo, 'dbo.kisi_bilgileri', 'id') ? ' ORDER BY id ASC' : '';

        return $this->fetchAll(
            $pdo,
            'SELECT * FROM kisi_bilgileri WHERE ' . implode(' OR ', $whereParts) . $orderBy,
            [':id' => $id]
        );
    }

    /**
     * @param array<string,mixed> $personInfo
     * @return array<int,array<string,mixed>>
     */
    private function guestsFromPeopleColumn(array $personInfo): array
    {
        $raw = $this->firstValueFrom([$personInfo], ['kisiler']);
        if ($raw === null || trim((string) $raw) === '') {
            return [];
        }

        $parts = explode('##', (string) $raw);
        if (count($parts) < 2) {
            return [];
        }

        $types = $this->splitPeoplePart($parts[0]);
        $names = $this->splitPeoplePart($parts[1]);
        $identityNumbers = $this->splitPeoplePart($parts[2] ?? '');
        $max = max(count($types), count($names), count($identityNumbers));
        if ($max === 0) {
            return [];
        }

        $guests = [];
        for ($i = 0; $i < $max; $i++) {
            $guests[] = $this->withoutEmptyValues([
                'id' => $this->nullableIntValue($this->firstValueFrom([$personInfo], ['id'])),
                'siparisKodu' => $this->nullableIntValue($this->firstValueFrom([$personInfo], ['siparis_kodu'])),
                'tip' => $types[$i] ?? null,
                'isim' => $names[$i] ?? null,
                'tc' => $identityNumbers[$i] ?? null,
            ]);
        }

        return $guests;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function withoutEmptyValues(array $row): array
    {
        return array_filter($row, function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /**
     * @return string[]
     */
    private function splitPeoplePart(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), function ($item) {
            return $item !== '';
        }));
    }

    /**
     * @param array<string,mixed> $villa
     * @return string[]
     */
    private function homeImages(array $villa): array
    {
        $resimStr = isset($villa['resim']) ? (string) $villa['resim'] : '';
        if ($resimStr === '') {
            return [];
        }

        // Villa fotograflari yeni CDN yapisinda (/property/small/{villaId}/)
        $cdnBase = Uploads::homeImageBase((defined('Cdn') ? (string) constant('Cdn') : '') . '/uploads/small/', (int) ($villa['id'] ?? 0), $this->app);
        $images = array_values(array_filter(array_map('trim', explode(',', $resimStr))));

        return array_map(function ($image) use ($cdnBase) {
            return $cdnBase . $image;
        }, $images);
    }

    /**
     * Villa kodu (HomesCode config'ine gore: target baslik -> homes.baslik, degilse homes.evkodu).
     * Kolon bossa ve mod auto ise config formatindan uretilir (orn. KVK 'KVK-{id+10000}';
     * eski panelden gelen ilanlarda evkodu bos, kod sadece url / basliktadir).
     */
    private function homeCode(array $villa): string
    {
        $config = HomesCode::config($this->app);
        $column = HomesCode::writesTitle($this->app) ? 'baslik' : 'evkodu';
        $code = trim((string) ($villa[$column] ?? ''));
        $homeId = (int) ($villa['id'] ?? 0);
        if ($code === '' && $config['mode'] === 'auto' && $homeId > 0) {
            try {
                $code = trim((string) HomesCode::generate($this->db->pdo(), $config['format'], $homeId));
            } catch (\Throwable $e) {
                $code = '';
            }
        }

        return $code;
    }

    /**
     * @param array<string,mixed> $villa
     */
    private function homeCoverImage(array $villa): ?string
    {
        $images = $this->homeImages($villa);

        return $images !== [] ? $images[0] : null;
    }

    /**
     * @param array<string,array<int,array<string,mixed>>> $logs
     * @param string[] $keys
     * @return array<int,array<string,mixed>>
     */
    private function documentLogs(array $logs, array $keys): array
    {
        foreach ($keys as $key) {
            if (isset($logs[$key])) {
                return $logs[$key];
            }
        }

        return [];
    }

    /**
     * @param array<string,array<int,array<string,mixed>>> $logs
     * @param string[] $keys
     * @return array<int,array<string,mixed>>|string
     */
    private function documentLogsOrNotSent(array $logs, array $keys)
    {
        $items = $this->documentLogs($logs, $keys);

        return $items === [] ? 'Gönderilmedi' : $items;
    }

    /**
     * @param array<int,array<string,mixed>> $sources
     * @param string[] $keys
     */
    private function firstIntFrom(array $sources, array $keys, int $default): int
    {
        foreach ($sources as $source) {
            foreach ($keys as $key) {
                if (isset($source[$key]) && $source[$key] !== '') {
                    return (int) $source[$key];
                }
            }
        }

        return $default;
    }

    /**
     * @param array<int,array<string,mixed>> $sources
     * @param string[] $keys
     * @return mixed|null
     */
    private function firstValueFrom(array $sources, array $keys)
    {
        foreach ($sources as $source) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $source) && $source[$key] !== '') {
                    return $source[$key];
                }
            }
        }

        return null;
    }

    /**
     * @param mixed $value
     */
    private function intValue($value): int
    {
        return $value === null || $value === '' ? 0 : (int) $value;
    }

    /**
     * @param mixed $value
     */
    private function nullableIntValue($value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    /**
     * @param mixed $value
     */
    private function boolValue($value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (bool) $value;
    }

    /**
     * @param mixed $value
     * @return float|int|null
     */
    private function moneyValue($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = trim((string) $value);
        $normalized = preg_replace('/[^\d,.-]/', '', $normalized);
        if ($normalized === null || $normalized === '' || $normalized === '-' || $normalized === ',') {
            return null;
        }

        if (strpos($normalized, ',') !== false) {
            $normalized = str_replace('.', '', $normalized);
            $normalized = str_replace(',', '.', $normalized);
        }

        return round((float) $normalized, 2);
    }

    /**
     * @param array<string,mixed> $reservation
     */
    private function nightCount(array $reservation): int
    {
        $gece = $this->firstValueFrom([$reservation], ['gece', 'gece_sayisi']);
        if ($gece !== null && $gece !== '') {
            return (int) $gece;
        }

        if (empty($reservation['rez_tarihi']) || empty($reservation['gelecek_tarih'])) {
            return 0;
        }

        try {
            $start = new \DateTime((string) $reservation['rez_tarihi']);
            $end = new \DateTime((string) $reservation['gelecek_tarih']);
            return max(0, (int) $start->diff($end)->format('%a'));
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * dolu.saat2: opsiyon süresi (saat). Kiralama Takvimi callback'i (OptionReservation) ve
     * reservation-status (yerel opsiyon) yazar. Sayı değilse null.
     *
     * @param array<string,mixed>|false|null $dolu
     * @return float|null
     */
    private function optionHours($dolu)
    {
        if (!is_array($dolu)) {
            return null;
        }
        $raw = $dolu['saat2'] ?? null;
        if ($raw === null || !is_numeric(trim((string) $raw))) {
            return null;
        }
        $hours = (float) trim((string) $raw);

        return $hours > 0 ? $hours : null;
    }

    private function reservationStatusText(int $status): string
    {
        switch ($status) {
            case 0:
                return 'Onay Bekliyor';
            case 1:
                return 'Ödeme Bekliyor';
            case 2:
                return 'Süre Doldu';
            case 3:
                return 'Onaylandı';
            case 4:
                return 'İptal Edildi';
            case 5:
                return 'Silindi';
            case 6:
                return 'Açık Rezervasyon';
            default:
                return '-';
        }
    }

    private function paymentTypeText(int $type): string
    {
        switch ($type) {
            case 1:
                return 'Ön Ödeme';
            case 2:
                return 'Tamamı';
            default:
                return '-';
        }
    }

    private function paymentMethodText(int $method): string
    {
        switch ($method) {
            case 1:
                return 'Kredi Kartı';
            case 2:
                return 'Havale';
            case 3:
                return 'Western Union';
            case 4:
                return 'Sanal Kart';
            case 5:
                return 'Sanal Havale';
            case 6:
                return 'Nakit';
            default:
                return '-';
        }
    }

    /**
     * @return array<string,array<int,array<string,mixed>>>
     */
    private function fetchDocumentLogs(PDO $pdo, int $id): array
    {
        $logs = [];
        foreach (['Sözleşme', 'Ödeme Belgesi', 'İptal Şartları', 'Kiralama Sözleşmesi'] as $name) {
            $logs[$name] = $this->fetchAll(
                $pdo,
                'SELECT userName, description, createdDate
                 FROM islem_kaydi
                 WHERE cat = 1 AND d_id = :id AND name = :name
                 ORDER BY createdDate ASC',
                [
                    ':id' => $id,
                    ':name' => $name,
                ]
            );
        }

        return $logs;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>|false
     */
    private function fetchOne(PDO $pdo, string $sql, array $params = [])
    {
        $stmt = $pdo->prepare($sql);
        $this->bindParams($stmt, $params);
        $stmt->execute();

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string,mixed> $params
     * @return array<int,array<string,mixed>>
     */
    private function fetchAll(PDO $pdo, string $sql, array $params = []): array
    {
        $stmt = $pdo->prepare($sql);
        $this->bindParams($stmt, $params);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Rezervasyonun işlem geçmişi (kullanici_log_kaydi, islm = 'rezervasyon'). Panel ve Natsisa kayıtları birlikte.
     * Natsisa kayıtlarında kullanici_id 0'dır; kişi adı degisiklikler JSON'undan (kullaniciAdi) alınır ve açıklamanın
     * sonuna eklenen "(Ad)" kısmı ayrı gösterildiği için açıklamadan çıkarılır.
     *
     * @return array<int,array<string,mixed>>
     */
    private function fetchActivityLogs(PDO $pdo, int $id): array
    {
        $hasDetails = $this->columnExists($pdo, 'dbo.kullanici_log_kaydi', 'degisiklikler');

        $rows = $this->fetchAll(
            $pdo,
            "SELECT TOP 100
                    l.id,
                    CONVERT(varchar(19), l.tarih, 120) AS tarih,
                    l.aciklama,
                    l.kullanici_id,
                    (SELECT TOP 1 k.ad + ' ' + k.soyad FROM kullanici k WHERE k.id = l.kullanici_id) AS kullanici_adi"
            . ($hasDetails ? ', l.degisiklikler' : ', NULL AS degisiklikler') . "
             FROM kullanici_log_kaydi l
             WHERE l.islm = 'rezervasyon' AND l.islm_id = :id
             ORDER BY l.id DESC",
            [':id' => $id]
        );

        $result = [];
        foreach ($rows as $row) {
            $details = null;
            $raw = isset($row['degisiklikler']) ? trim((string) $row['degisiklikler']) : '';
            if ($raw !== '' && $raw[0] === '{') {
                $decoded = json_decode($raw, true);
                // Sadece bizim yazdığımız ayrıntılar (kaynak alanı olan) döner; panelin kendi formatı dönmez.
                if (is_array($decoded) && isset($decoded['kaynak'])) {
                    $details = $decoded;
                }
            }

            $message = (string) ($row['aciklama'] ?? '');
            $userName = trim((string) ($row['kullanici_adi'] ?? ''));
            $source = 'panel';

            if ($details !== null) {
                $source = (string) $details['kaynak'];
                $detailUser = trim((string) ($details['kullaniciAdi'] ?? ''));
                if ($detailUser !== '') {
                    $suffix = ' (' . $detailUser . ')';
                    if (mb_substr($message, -mb_strlen($suffix)) === $suffix) {
                        $message = mb_substr($message, 0, mb_strlen($message) - mb_strlen($suffix));
                    }
                    if ($userName === '') {
                        $userName = $detailUser;
                    }
                }
            }

            $result[] = [
                'id' => (int) $row['id'],
                'tarih' => $row['tarih'],
                'aciklama' => $message,
                'kullanici' => $userName !== '' ? $userName : 'Sistem',
                'kaynak' => $source,
                'ayrinti' => $details,
            ];
        }

        return $result;
    }

    private function columnExists(PDO $pdo, string $table, string $column): bool
    {
        $stmt = $pdo->prepare('SELECT CASE WHEN COL_LENGTH(:table, :column) IS NULL THEN 0 ELSE 1 END');
        $stmt->bindValue(':table', $table);
        $stmt->bindValue(':column', $column);
        $stmt->execute();

        return (int) $stmt->fetchColumn() === 1;
    }

    /**
     * @param array<string,mixed> $params
     */
    private function bindParams(\PDOStatement $stmt, array $params): void
    {
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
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

        $filtered = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $filtered === null ? $default : $filtered;
    }
}
