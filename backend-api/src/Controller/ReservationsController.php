<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use PDO;
use App\Support\Uploads;

/*
 * Rezervasyon (kayıtlar) kaynağı + ciro özeti.
 *   GET|POST /backend-api/reservations?page=1&per_page=20&durum=3&...
 * ASP json-ajax/ajax.asp?islem=kayitlar mantığının taşınmış hâlidir.
 * (Eski get-reservations.php taşınmış hâli.)
 */
final class ReservationsController extends Controller
{
    /** 
     * @Get
     * @Post
     * @query page int Sayfa numarası
     * @query per_page int Sayfa başına kayıt (0 veya "tumu" => tümü)
     * @query durum int Rezervasyon durumu (çoklu olabilir)
     * durum=7: Ayar aciksa, logda 3 -> 4 gecisi bulunan halen iptal rezervasyonlar.
     * @query musteri string Müşteri adı/kelime araması
     * @query girisTarih1 string Giriş başlangıcı (gg.aa.yyyy). Hiç gönderilmezse bugün, boş gönderilirse filtre yok.
     * @query hizliArama int 1 ise sadece arama sonucu döner (üst bar araması): no, müşteri, villa, tarih, durum.
     * @query sadeceToplam int 1 ise ayni filtrelerle sadece {total} doner (menu rozetleri).
     * @query telefonAra string Telefon numarasına göre (son 10 hane; telefon ve varsa 2. telefon) rezervasyonlar: önce
     *        devam eden / yaklaşanlar, sonra geçmiş. Gelen arama kartı için; silinenler gelmez.
     */
    public function index(): void
    {
        // Ölçüm: hazırlık, ana sorgu ve ek sorgular (Server-Timing başlığında görünür)
        $requestStartedAt = microtime(true);
        $pdo = $this->db->pdo();

        if ($this->p('hizliArama') === '1') {
            $this->quickSearch($pdo);
            return;
        }
        if ($this->p('telefonAra') !== '') {
            $this->phoneSearch($pdo);
            return;
        }
        $useAcentaUsers = !empty($this->app['reservation_filters_use_acenta_users']);
        $useMaliyetColumn = $this->columnExists($pdo, 'dbo', 'kayitlar', 'maliyet');
        $hasMigrationStatusColumn = $this->columnExists($pdo, 'dbo', 'kayitlar', 'MigrationStatus');
        // WhatsApp grup adi: sitenin config'indeki WhatsappColumnName; tanimli degilse whatsapp_grup, bossa rez_takip_yeri_adi.
        $whatsappParts = [];
        foreach ($this->whatsappColumnCandidates() as $candidate) {
            if ($this->columnExists($pdo, 'dbo', 'homes', $candidate)) {
                $whatsappParts[] = "NULLIF(LTRIM(RTRIM(homes.[{$candidate}])), N'')";
            }
        }
        // Villa kodu (homes.evkodu): kolon yoksa bos.
        $villaCodeSql = $this->columnExists($pdo, 'dbo', 'homes', 'evkodu')
            ? "ISNULL(CONVERT(nvarchar(255), homes.evkodu), N'')"
            : "N''";
        // Gercek villa adi: config homes_code (kod basliga yaziliyorsa homes.villaadi).
        $villaRealNameSql = $this->homeRealNameSql($pdo, 'homes', 'homes.baslik');
        $whatsappSql = $whatsappParts ? 'ISNULL(' . (count($whatsappParts) > 1 ? 'COALESCE(' . implode(', ', $whatsappParts) . ')' : $whatsappParts[0]) . ", N'')" : "N''";

        // Sayfalama
        $page       = max(1, $this->pInt('page', $this->pInt('s', 1)));
        $perPageRaw = $this->p('per_page', '20');
        $allRows    = ($perPageRaw === '0' || strtolower($perPageRaw) === 'tumu' || $this->p('tumu') === 'tumu');
        $perPage    = $allRows ? 0 : max(1, (int) $perPageRaw);
        $offset     = $allRows ? 0 : (($page - 1) * $perPage);

        // Filtreler
        $promosyon  = $this->p('promosyon');
        // Coklu villa secimi "12,34" gelir: herhangi biri eslesen rezervasyonlar listelenir (IN).
        $villaId  = $this->safeIntList($this->p('villa'));
        $musteriAra = $this->p('musteri') !== '' ? $this->p('musteri') : $this->p('kelime');

        $rezTarih1   = $this->parseTrDate($this->p('rezTarih1'));
        $rezTarih2   = $this->parseTrDate($this->p('rezTarih2'));

        // Operasyon (Natsisa) rezTarih1/rezTarih2 gonderir; eski surum startDate/endDate gonderebilir.
        // startDate/endDate islem tarihine (rezTarih) uygulanir, endDate haric: 1-30 secimi startDate=1, endDate=31.
        $operationStartDate = $this->p('rezTarih1') === '' ? $this->guestStyleDate(['startDate', 'start_date']) : null;
        if ($operationStartDate !== null) {
            $rezTarih1 = $operationStartDate->format('d.m.Y');
            if ($this->p('rezTarih2') === '') {
                $operationEndDate = $this->guestStyleDate(['endDate', 'end_date']);
                $rangeEnd = $operationEndDate !== null && $operationEndDate > $operationStartDate
                    ? (clone $operationEndDate)->modify('-1 day')
                    : $operationStartDate;
                $rezTarih2 = $rangeEnd->format('d.m.Y');
            }
        }
        // Islem tarihi araligi verildiyse giris tarihine varsayilan "bugun ve sonrasi" uygulanmaz
        // (yoksa gecmis aylarin rezervasyonlari gelmez). 21.10.2026 merge'unde kaybolmustu, geri eklendi.
        $hasRezTarihFilter = $rezTarih1 || $rezTarih2;
        $cikisTarih1 = $this->parseTrDate($this->p('cikisTarih1'));
        $cikisTarih2 = $this->parseTrDate($this->p('cikisTarih2'));

        $rezDurumuRaw     = $this->p('rezDurumu');
        $durumRaw         = $this->p('durum');
        $rezDurumu        = $this->safeIntList($rezDurumuRaw);
        $durum            = $this->safeIntList($durumRaw);
        $combinedDurumRaw = trim($durumRaw . ',' . $rezDurumuRaw, ',');
        $hasDurum6        = strpos(',' . str_replace(' ', '', $combinedDurumRaw) . ',', ',6,') !== false;

        // girisTarih1 hiç gelmezse varsayılan bugün; boş gelirse (girisTarih1=) panel gibi tarih filtresi yok.
        $girisTarih1P = $this->p('girisTarih1');
        if (!$hasDurum6 && !$hasRezTarihFilter && $girisTarih1P === '' && $this->requestValues('girisTarih1') === []) {
            $girisTarih1P = date('d.m.Y');
        }
        $girisTarih1 = $this->parseTrDate($girisTarih1P);
        $girisTarih2 = $this->parseTrDate($this->p('girisTarih2'));

        // 'emlak' = ASP form adı, 'evkodu' = alternatif
        $evkodu        = $this->safeIntList($this->p('emlak') !== '' ? $this->p('emlak') : $this->p('evkodu'));
        $odemesekli    = $this->safeIntList($this->p('odemesekli'));
        $odemeturu     = $this->safeIntList($this->p('odemeturu'));
        $acentaRaw     = $this->p('acenta');
        $acentaFilter  = $this->parseAcentaFilter($acentaRaw);
        $acenta        = $acentaFilter[0];
        $acentaSites   = $acentaFilter[1];
        $altacenta     = $useAcentaUsers ? $this->p('altacenta') : ''; // acenta_users.id
        $altacentaInt  = $useAcentaUsers && preg_match('/^\d+$/', trim($altacenta)) ? (int) trim($altacenta) : 0;
        $acentaid      = $useAcentaUsers ? $this->safeIntList($this->p('acentaid')) : '';
        $rqsite        = $this->safeIntList($this->p('rqsite'));
        $site          = $this->safeIntList($this->p('site'));

        $kisibilgileri = $this->p('kisibilgileri');
        if ($kisibilgileri === '1') {
            $kisibilgileri = '>';
        }
        if ($kisibilgileri === '2') {
            $kisibilgileri = '=';
        }

        $gavelkurali = $this->p('gavelkurali');

        // WHERE koşulları
        $where  = [];
        $params = [];

        $where[] = 'kayitlar.id NOT IN (45285,32729,29108)';

        if ($rqsite !== '') {
            $where[] = "kayitlar.site IN ($rqsite)";
        } elseif ($acentaSites !== '') {
            $where[] = "kayitlar.site IN ($acentaSites)";
        } elseif ($site !== '') {
            $where[] = "kayitlar.site IN ($site)";
        }

        if ($evkodu !== '') {
            $where[] = "kayitlar.evid IN ($evkodu)";
        }

        if ($rezTarih1) {
            $where[] = 'CONVERT(date, kayitlar.islem_tarihi, 103) >= CONVERT(date, :rezTarih1, 104)';
            $params[':rezTarih1'] = $rezTarih1;
        }
        if ($rezTarih2) {
            $where[] = 'CONVERT(date, kayitlar.islem_tarihi, 103) <= CONVERT(date, :rezTarih2, 104)';
            $params[':rezTarih2'] = $rezTarih2;
        }

        if ($girisTarih1) {
            $where[] = 'CONVERT(date, dolu.tarih, 103) >= CONVERT(date, :girisTarih1, 104)';
            $params[':girisTarih1'] = $girisTarih1;
        }
        if ($girisTarih2) {
            $where[] = 'CONVERT(date, dolu.tarih, 103) <= CONVERT(date, :girisTarih2, 104)';
            $params[':girisTarih2'] = $girisTarih2;
        }
        if ($cikisTarih1) {
            $where[] = 'CONVERT(date, dolu.tarih2, 103) >= CONVERT(date, :cikisTarih1, 104)';
            $params[':cikisTarih1'] = $cikisTarih1;
        }
        if ($cikisTarih2) {
            $where[] = 'CONVERT(date, dolu.tarih2, 103) <= CONVERT(date, :cikisTarih2, 104)';
            $params[':cikisTarih2'] = $cikisTarih2;
        }

        if ($musteriAra !== '') {
            // Ad soyad kelime kelime: "Nazik Ömer" ya da cift bosluklu kayit da bulunur.
            [$musteriKelimeSql, $musteriKelimeParams] = $this->musteriWordsLike($musteriAra, 'musteriK');
            // Telefon: metin numaraya benziyorsa telefon (ve varsa 2. telefon) kolonlarinda da aranir.
            [$musteriTelSql, $musteriTelParams] = $this->musteriPhoneLike($pdo, $musteriAra);
            $where[] = '(kayitlar.musteri LIKE :musteriAdi' . $musteriKelimeSql . $musteriTelSql . ' OR CONVERT(nvarchar, kayitlar.id) = :musteriExact OR homes.baslik LIKE :musteriVilla OR kayitlar.ip = :musteriIp)';
            $params += $musteriKelimeParams + $musteriTelParams;
            $params[':musteriAdi']   = '%' . $musteriAra . '%';
            $params[':musteriExact'] = $musteriAra;
            $params[':musteriVilla'] = '%' . $musteriAra . '%';
            $params[':musteriIp']    = $musteriAra;
        }

        if ($villaId !== '') {
            $where[] = "homes.id IN ($villaId)";
        }
        if ($acenta !== '') {
            $where[] = "kayitlar.satis_kanallari_id IN ($acenta)";
        }
        if ($useAcentaUsers && $acentaid !== '') {
            $where[] = "au.id IN ($acentaid)";
        }
        // altacenta — acenta_users tablosundaki alt acenta kullanıcısı
        if ($useAcentaUsers && $altacentaInt > 0) {
            $where[] = 'au.id = :altacenta';
            $params[':altacenta'] = $altacentaInt;
        }
        // Filtrede 5 (Silindi) siteye özel silinme koduna çevrilir (örn. -1);
        // 7 sanal filtredir (onaydan sonra iptal edilenler).
        // Durum filtreleri ayri tutulur: onayli / onaydan iptal toplamlari durum filtresinden bagimsiz sayilir.
        $statusWhere = [];
        if ($rezDurumu !== '') {
            $statusWhere[] = $this->statusFilterSql($rezDurumu);
        }
        if ($durum !== '') {
            $statusWhere[] = $this->statusFilterSql($durum);
        }
        if ($promosyon !== '') {
            $where[] = 'kayitlar.promotionCode = :promosyon';
            $params[':promosyon'] = $promosyon;
        }
        if ($odemesekli !== '') {
            $where[] = "kayitlar.odeme IN ($odemesekli)";
        }
        if ($odemeturu !== '') {
            $where[] = "kayitlar.tur IN ($odemeturu)";
        }
        if ($kisibilgileri === '>' || $kisibilgileri === '=') {
            $where[] = "kisi.total {$kisibilgileri} 0";
        }
        if ($gavelkurali === '1') {
            $where[] = 'kanun7464.belgeSuresitipi = 2';
        } elseif ($gavelkurali === '2') {
            $where[] = 'kanun7464.belgeSuresitipi = 1';
        } elseif ($gavelkurali === '3') {
            $where[] = 'ISNULL(kanun7464.gavel, 0) = 1';
        }

        $whereNoStatusSql = $where ? ('WHERE 1=1 AND ' . implode(' AND ', $where)) : 'WHERE 1=1';
        $where = array_merge($where, $statusWhere);
        $whereSql = $where ? ('WHERE 1=1 AND ' . implode(' AND ', $where)) : 'WHERE 1=1';

        // sadeceIdler=1: ayni filtrelerle sadece rezervasyon id'leri (listede "Tumunu Sec"); tum satirlar cekilmez,
        // binlerce rezervasyonda da bellek sinirina takilmaz.
        if ($this->p('sadeceIdler') === '1') {
            $countSql = $this->buildCountSql($whereSql, $useAcentaUsers, $kisibilgileri === '>' || $kisibilgileri === '=');
            $stmt = $pdo->prepare(str_replace('SELECT COUNT(*) AS total', 'SELECT DISTINCT kayitlar.id', $countSql) . ' ORDER BY kayitlar.id DESC');
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value);
            }
            $stmt->execute();
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $this->response->success(['ids' => $ids, 'total' => count($ids)]);
            return;
        }

        // sadeceToplam=1: ayni filtrelerle sadece kayit sayisi (menu rozetleri); satir ve ciro hesaplanmaz.
        if ($this->p('sadeceToplam') === '1') {
            $stmt = $pdo->prepare($this->buildCountSql($whereSql, $useAcentaUsers, $kisibilgileri === '>' || $kisibilgileri === '='));
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value);
            }
            $stmt->execute();
            $this->response->success(['total' => (int) $stmt->fetchColumn()]);
            return;
        }

        $orderSql = 'ORDER BY kayitlar.id DESC';

        $sql = $this->buildSql(
            $whereSql,
            $orderSql,
            $allRows,
            $useAcentaUsers,
            $useMaliyetColumn,
            $this->columnExists($pdo, 'dbo', 'homes', 'bakimciad'),
            $whatsappSql,
            $villaCodeSql,
            $villaRealNameSql,
            // Hemen Kirala'dan gelen rezervasyon (kayitlar.bookabledirectly = 1); kolon yoksa 0
            $this->columnExists($pdo, 'dbo', 'kayitlar', 'bookabledirectly')
                ? 'CASE WHEN ISNULL(TRY_CONVERT(int, kayitlar.bookabledirectly), 0) = 1 THEN 1 ELSE 0 END'
                : '0',
            // Villa adresi: Turizm belgesindeki adres (kanun7464.gavelAdres); kolon yoksa bos
            $this->columnExists($pdo, 'dbo', 'kanun7464', 'gavelAdres')
                ? "ISNULL(LTRIM(RTRIM(CONVERT(nvarchar(1000), kanun7464.gavelAdres))), N'')"
                : "N''",
            $this->financeSql($pdo)
        ); 

        // Çalıştır
        \App\Support\ServerTiming::add('prep', $requestStartedAt);
        $sqlStartedAt = microtime(true);
        $stmt = $pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        if (!$allRows) {
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->bindValue(':perPage', $perPage, PDO::PARAM_INT);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        \App\Support\ServerTiming::add('sql', $sqlStartedAt);
        $extraStartedAt = microtime(true);

        // Ciro toplamları (window fonksiyonlarından ilk satırda gelir)
        $totalCount     = 0;
        $toplamTutar    = 0.0;
        $toplamOnOdeme  = 0.0;
        $toplamKalan    = 0.0;
        $toplamKar      = 0.0;
        $toplamMaliyet  = 0.0;
        $toplamTemizlik = 0.0;
        $yeniRezervasyon = $hasMigrationStatusColumn ? $this->hasNewReservation($pdo) : false;

        if (count($rows) > 0) {
            $totalCount     = (int)   $rows[0]['totalCount'];
            $toplamTutar    = (float) $rows[0]['sumTutar'];
            $toplamOnOdeme  = (float) $rows[0]['sumOnOdeme'];
            $toplamKalan    = (float) $rows[0]['sumKalan'];
            $toplamKar      = (float) $rows[0]['sumKar'];
            $toplamMaliyet  = (float) $rows[0]['sumMaliyet'];
            $toplamTemizlik = (float) $rows[0]['sumTemizlik'];
        }

        // Ayar (reservation_filters_use_status_log) aciksa data.total_onayli, data.total_onaydan_iptal ve data.total_tumu doner:
        // secili durum filtresi haric diger tum filtrelerle (tarih, site, acenta...) sayilir. Operasyon bunlari kullanir.
        // Not: 21.10.2026 Tolga merge'unde kaybolmustu, geri eklendi.
        $statusTotals = [];
        if ($this->configBool('reservation_filters_use_status_log', false)) {
            $statusTotalsStmt = $pdo->prepare($this->buildStatusTotalsSql(
                $whereNoStatusSql,
                $useAcentaUsers,
                $kisibilgileri === '>' || $kisibilgileri === '='
            ));
            foreach ($params as $key => $value) {
                $statusTotalsStmt->bindValue($key, $value);
            }
            $statusTotalsStmt->execute();
            $statusTotalsRow = $statusTotalsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $toplamOnayli       = (int) ($statusTotalsRow['countOnayli'] ?? 0);
            $toplamOnaydanIptal = (int) ($statusTotalsRow['countOnaydanIptal'] ?? 0);
            $statusTotals = [
                'total_onayli'        => $toplamOnayli,
                'total_onaydan_iptal' => $toplamOnaydanIptal,
                // Onayli + onaydan iptal toplami (operasyonda "tumu").
                'total_tumu'          => $toplamOnayli + $toplamOnaydanIptal,
            ];
        }

        $rows = $this->normalizeRows($rows);

        // kiralama_takvimi: villa Kiralama Takvimi'ne bagli mi (KiralamaTakvimi.CalendarHomes); Rozetler kolonunda kullanilir.
        if ($rows) {
            $calendarHomes = $this->calendarHomeIds($pdo, array_map('intval', array_column($rows, 'home_id')));
            foreach ($rows as &$row) {
                $row['kiralama_takvimi'] = isset($calendarHomes[(int) ($row['home_id'] ?? 0)]);
            }
            unset($row);
        }

        \App\Support\ServerTiming::add('extra', $extraStartedAt);
        $this->response->success([
            'status'      => 'success',
            'total'       => $totalCount,
        ] + $statusTotals + [
            'page'        => $allRows ? 1 : $page,
            'per_page'    => $allRows ? $totalCount : $perPage,
            'total_pages' => $allRows ? 1 : (int) ceil($totalCount / max(1, $perPage)),
            'yenireservasyon' => $yeniRezervasyon,
            'count'       => count($rows),

            'ciro_bilgileri' => [
                'toplamTutar'    => round($toplamTutar,    2),
                'toplamOnOdeme'  => round($toplamOnOdeme,  2),
                'toplamKalan'    => round($toplamKalan,    2),
                'toplamKar'      => round($toplamKar,      2),
                'toplamMaliyet'  => round($toplamMaliyet,  2),
                'toplamTemizlik' => round($toplamTemizlik, 2),
            ],

            'ciro_bilgileri_formatted' => [
                'toplamTutar'    => $this->trMoney($toplamTutar),
                'toplamOnOdeme'  => $this->trMoney($toplamOnOdeme),
                'toplamKalan'    => $this->trMoney($toplamKalan),
                'toplamKar'      => $this->trMoney($toplamKar),
                'toplamMaliyet'  => $this->trMoney($toplamMaliyet),
                'toplamTemizlik' => $this->trMoney($toplamTemizlik),
            ],

            'data' => $rows,
        ]);
    }

    /**
     * Satis Yonetimi menu rozetleri tek istekte: durum basina rezervasyon sayisi + yeni teklif sayisi.
     * Her sayi, listenin sadeceToplam=1 ile verdigi sayiyla aynidir: durum filtresi + giris tarihi bugunden itibaren
     * (6 Acik Rezervasyon'da tarih filtresi yok). Tek sorguda SUM(CASE ...) ile sayilir.
     *
     * @Get("menu-counts")
     * @query site int Yeni teklif sayisinin sitesi (varsayilan 1)
     */
    public function menuCounts(): void
    {
        $pdo = $this->db->pdo();
        $useAcentaUsers = !empty($this->app['reservation_filters_use_acenta_users']);
        $statuses = ['pending' => 0, 'paymentPending' => 1, 'expired' => 2, 'confirmed' => 3, 'cancelled' => 4, 'open' => 6];

        // sqlsrv ayni isimli parametreyi tekrar kullanamaz: her durum kendi :todayN parametresini alir.
        $sums = [];
        $params = [];
        foreach ($statuses as $key => $status) {
            $condition = $this->statusFilterSql((string) $status);
            if ($status !== 6) {
                $param = ':today' . $status;
                $condition .= " AND CONVERT(date, dolu.tarih, 103) >= CONVERT(date, {$param}, 104)";
                $params[$param] = date('d.m.Y');
            }
            $sums[] = "SUM(CASE WHEN {$condition} THEN 1 ELSE 0 END) AS [{$key}]";
        }

        // Ayni FROM/JOIN (sadeceToplam ile ayni satirlar); sadece secilen sutunlar farkli.
        $countSql = $this->buildCountSql('WHERE kayitlar.id NOT IN (45285,32729,29108)', $useAcentaUsers, false);
        $sql = str_replace('SELECT COUNT(*) AS total', 'SELECT ' . implode(",\n       ", $sums), $countSql);

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $counts = [];
        foreach (array_keys($statuses) as $key) {
            $counts[$key] = (int) ($row[$key] ?? 0);
        }
        $siteId = max(1, $this->pInt('site', 1));
        $counts['newOffers'] = OffersController::newOfferCount($pdo, $siteId);

        $this->response->success($counts);
    }

    /**
     * Üst bar araması: müşteri adı, villa adı ya da rezervasyon no ile son rezervasyonlar.
     * Liste sorgusundaki ciro/opsiyon hesapları yapılmaz; tarih filtresi yoktur (eski kayıtlar da gelir).
     */
    private function quickSearch(\PDO $pdo): void
    {
        $term = $this->p('musteri') !== '' ? $this->p('musteri') : $this->p('kelime');
        $limit = min(20, max(1, $this->pInt('per_page', 6)));
        if ($term === '') {
            $this->response->success(['items' => [], 'total' => 0]);
            return;
        }

        $durumSql = $this->normalizedStatusSql('d.durum');
        [$musteriKelimeSql, $musteriKelimeParams] = $this->musteriWordsLike($term, 'musteriK');
        $where = ['kayitlar.musteri LIKE :musteriAdi', 'homes.baslik LIKE :musteriVilla'];
        $params = [':musteriAdi' => '%' . $term . '%', ':musteriVilla' => '%' . $term . '%'] + $musteriKelimeParams;
        if ($musteriKelimeSql !== '') {
            $where[] = ltrim(substr($musteriKelimeSql, 4));
        }
        if (preg_match('/^\d{1,10}$/', $term) === 1) {
            $where[] = 'kayitlar.id = :rezId';
            $params[':rezId'] = (int) $term;
        }

        $sql = "SELECT TOP {$limit}
                kayitlar.id,
                kayitlar.musteri AS musteri_adi,
                homes.id AS home_id,
                " . $this->homeTitleSql('homes', 'homes.baslik') . " AS villa_adi,
                ISNULL(homes.resim, '') AS villa_resim,
                kayitlar.adi AS silinen_emlak_adi,
                CONVERT(varchar(10), kayitlar.rez_tarihi, 104) AS giris_tarihi,
                CONVERT(varchar(10), kayitlar.gelecek_tarih, 104) AS cikis_tarihi,
                {$durumSql} AS durum,
                CASE {$durumSql} WHEN 0 THEN N'Onay Bekliyor' WHEN 1 THEN N'Ödeme Bekliyor' WHEN 2 THEN N'Süre Doldu' WHEN 3 THEN N'Onaylandı' WHEN 4 THEN N'İptal Edildi' WHEN 5 THEN N'Silindi' WHEN 6 THEN N'Açık Rezervasyon' ELSE N'-' END AS durum_text
            FROM kayitlar
            LEFT JOIN homes ON homes.id = kayitlar.evid
            OUTER APPLY (SELECT TOP 1 dolu.durum FROM dolu WHERE dolu.kayitid = kayitlar.id ORDER BY dolu.id DESC) AS d
            WHERE (" . implode(' OR ', $where) . ")
            ORDER BY kayitlar.id DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        // Villanin ilk resmi, ilanlar listesindeki gibi kucuk boyut CDN adresiyle.
        $cdnBase = (defined('Cdn') ? (string) constant('Cdn') : '') . '/uploads/small/';
        foreach ($rows as &$row) {
            $images = array_values(array_filter(array_map('trim', explode(',', (string) $row['villa_resim']))));
            // Yeni CDN yapisi: /property/small/{villaId}/
            $row['villa_resim'] = $images ? Uploads::homeImageBase($cdnBase, (int) ($row['home_id'] ?? 0), $this->app) . $images[0] : '';
        }
        unset($row);

        // 'data' yerine 'items': .NET getreservations yanitindaki data listesini rezervasyon senkron kuyruguna atar;
        // bu eksik alanli arama satirlari oraya girmesin.
        $this->response->success(['items' => $rows, 'total' => count($rows)]);
    }

    /**
     * Telefon numarasıyla rezervasyonlar (gelen arama kartı). Numara son 10 haneyle karşılaştırılır; kolondaki
     * boşluk, +, -, ( ) karakterleri yok sayılır. Önce çıkışı bugün ya da sonra olanlar (girişe göre), sonra geçmiş.
     */
    private function phoneSearch(\PDO $pdo): void
    {
        $digits = preg_replace('/\D/', '', $this->p('telefonAra'));
        $limit = min(10, max(1, $this->pInt('per_page', 5)));
        if (strlen($digits) < 10) {
            $this->response->success(['items' => [], 'total' => 0]);
            return;
        }
        $last10 = substr($digits, -10);

        $clean = static function (string $col): string {
            return "RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(ISNULL({$col}, ''), ' ', ''), '+', ''), '-', ''), '(', ''), ')', ''), 10)";
        };
        $phoneWhere = [$clean('kayitlar.telefon') . ' = :tel1'];
        $params = [':tel1' => $last10];
        foreach (['phone2', 'telefon2'] as $col) {
            if ($this->columnExists($pdo, 'dbo', 'kayitlar', $col)) {
                $phoneWhere[] = $clean('kayitlar.' . $col) . ' = :tel2';
                $params[':tel2'] = $last10;
                break;
            }
        }

        $durumSql = $this->normalizedStatusSql('d.durum');
        $sql = "SELECT TOP {$limit}
                kayitlar.id,
                kayitlar.musteri AS musteri_adi,
                homes.id AS home_id,
                " . $this->homeTitleSql('homes', 'homes.baslik') . " AS villa_adi,
                kayitlar.adi AS silinen_emlak_adi,
                CONVERT(varchar(10), kayitlar.rez_tarihi, 104) AS giris_tarihi,
                CONVERT(varchar(10), kayitlar.gelecek_tarih, 104) AS cikis_tarihi,
                {$durumSql} AS durum,
                CASE {$durumSql} WHEN 0 THEN N'Onay Bekliyor' WHEN 1 THEN N'Ödeme Bekliyor' WHEN 2 THEN N'Süre Doldu' WHEN 3 THEN N'Onaylandı' WHEN 4 THEN N'İptal Edildi' WHEN 5 THEN N'Silindi' WHEN 6 THEN N'Açık Rezervasyon' ELSE N'-' END AS durum_text,
                CASE WHEN kayitlar.gelecek_tarih >= CAST(GETDATE() AS date) THEN 1 ELSE 0 END AS guncel
            FROM kayitlar
            LEFT JOIN homes ON homes.id = kayitlar.evid
            OUTER APPLY (SELECT TOP 1 dolu.durum FROM dolu WHERE dolu.kayitid = kayitlar.id ORDER BY dolu.id DESC) AS d
            WHERE (" . implode(' OR ', $phoneWhere) . ")
              AND ISNULL({$durumSql}, -1) <> 5
            ORDER BY CASE WHEN kayitlar.gelecek_tarih >= CAST(GETDATE() AS date) THEN 0 ELSE 1 END,
                     CASE WHEN kayitlar.gelecek_tarih >= CAST(GETDATE() AS date) THEN kayitlar.rez_tarihi END ASC,
                     kayitlar.id DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['durum'] = $row['durum'] !== null ? (int) $row['durum'] : null;
            $row['guncel'] = (int) $row['guncel'] === 1;
        }
        unset($row);

        // 'items': getreservations yanıtındaki 'data' listesi senkron kuyruğuna gider; bu kısa satırlar gitmesin.
        $this->response->success(['items' => $rows, 'total' => count($rows)]);
    }

    private function buildSql(
        string $whereSql,
        string $orderSql,
        bool $allRows,
        bool $useAcentaUsers,
        bool $useMaliyetColumn,
        bool $hasHomeCaretaker = false,
        string $whatsappSql = "N''",
        string $villaCodeSql = "N''",
        string $villaRealNameSql = 'homes.baslik',
        string $bookableDirectlySql = '0',
        string $villaAddressSql = "N''",
        array $financeSql = ['select' => '', 'join' => '']
    ): string
    {
        // dolu.durum API koduna çevrilir (siteye özel silinme kodu -> 5).
        $durumSql = $this->normalizedStatusSql('dolu.durum');

        // Görevli: ayar açıksa villanın ev sahibi (ad soyad), kapalıysa villanın bakımcısı (homes.bakimciad,
        // ilan formunun yazdığı kolon; sitede yoksa atlanır). İkisi de boşsa kayitlar.gorevli.
        $fallbackSql = "ISNULL(kayitlar.gorevli, '')";
        $gorevliSql = $this->configBool('reservations_assignee_is_owner', false)
            ? "ISNULL(NULLIF(LTRIM(RTRIM(CONCAT(ISNULL(es.ad, ''), ' ', ISNULL(es.soyad, '')))), ''), {$fallbackSql})"
            : ($hasHomeCaretaker
                ? "ISNULL(NULLIF(LTRIM(RTRIM(ISNULL(homes.bakimciad, ''))), ''), {$fallbackSql})"
                : $fallbackSql);

        $maliyetValueSql = $useMaliyetColumn
            ? 'ISNULL(TRY_CONVERT(float, dbo.fnTemizle(kayitlar.maliyet)), 0)'
            : '0';

        $acentaSelectSql = $useAcentaUsers
            ? "
    a.kayitId AS acenta_rez_no,
    kayitlar.adi AS acenta_villa_adi,
    CONVERT(varchar(10), a.islem_tarihi, 104) AS acenta_rez_tarihi,
    tutar.toplam_tutar AS acenta_rez_toplam_tutar,
    tutar.on_odeme AS acenta_rez_komisyon,
    {$durumSql} AS acenta_rez_durum,
    au.id AS acenta_user_id,
    au.agencyName AS acenta_user_name,"
            : "
    CAST(NULL AS int) AS acenta_rez_no,
    CAST(NULL AS nvarchar(255)) AS acenta_villa_adi,
    CAST(NULL AS varchar(10)) AS acenta_rez_tarihi,
    CAST(NULL AS float) AS acenta_rez_toplam_tutar,
    CAST(NULL AS float) AS acenta_rez_komisyon,
    CAST(NULL AS int) AS acenta_rez_durum,
    CAST(NULL AS int) AS acenta_user_id,
    CAST(NULL AS nvarchar(255)) AS acenta_user_name,";

        $acentaJoinSql = $useAcentaUsers
            ? "
LEFT  JOIN acenta_kayitlar a ON kayitlar.id = a.kayitId
LEFT  JOIN acenta_users au ON au.id = a.acentaId"
            : '';

        $sql = " 
SELECT
    COUNT(*) OVER() AS totalCount,
    ISNULL(sk.baslik, sites.natsisa_color) as natsisa_color,
    SUM(tutar.toplam_tutar * tutar.kur_carpan) OVER() AS sumTutar,
    SUM((CASE WHEN kayitlar.tur = 2 THEN tutar.toplam_tutar ELSE tutar.on_odeme END) * tutar.kur_carpan) OVER() AS sumOnOdeme,
    SUM((CASE WHEN kayitlar.tur = 2 THEN 0 ELSE tutar.kalan END) * tutar.kur_carpan) OVER() AS sumKalan,
    SUM(
        CASE
            WHEN tutar.kar = 0 THEN
                (tutar.toplam_tutar * tutar.kur_carpan) / 100 * ISNULL(TRY_CONVERT(float, kayitlar.kazancorani), 0)
            ELSE
                tutar.kar * tutar.kur_carpan
        END
    ) OVER() AS sumKar,
    SUM(tutar.maliyet * tutar.kur_carpan) OVER() AS sumMaliyet,
    SUM(tutar.temizlik * tutar.kur_carpan) OVER() AS sumTemizlik,
    kayitlar.id, kayitlar.site, kayitlar.evid,
    homes.id AS home_id, " . $this->homeTitleSql('homes', 'homes.baslik') . " AS villa_adi, " . $this->homeTitleSql('homes', 'homes.baslik_s3') . " AS villa_adi_s3, homes.url AS villa_url,
    homes.kazancorani AS kazancorani_homes, homes.depozito AS ev_depozito,
    kayitlar.musteri AS musteri_adi,
    kayitlar.email AS email,
    ISNULL(kayitlar.ulkekodu, '') AS ulke_kodu,
    REPLACE(ISNULL(kayitlar.telefon, ''), ' ', '') AS telefon,
    LTRIM(RTRIM(CONCAT(ISNULL('+' + kayitlar.ulkekodu, ''), ' ', ISNULL(kayitlar.telefon, '')))) AS telefon_full,
    kayitlar.adi AS silinen_emlak_adi,
    {$gorevliSql} AS gorevli,
    CONVERT(varchar(10), kayitlar.rez_tarihi, 104) AS giris_tarihi,
    CONVERT(varchar(10), kayitlar.gelecek_tarih, 104) AS cikis_tarihi,
    CONVERT(varchar(10), dolu.tarih, 104) AS dolu_giris_tarihi,
    CONVERT(varchar(10), dolu.tarih2, 104) AS dolu_cikis_tarihi,
    CONVERT(varchar(10), kayitlar.islem_tarihi, 104) + ' ' + CONVERT(varchar(8), kayitlar.islem_tarihi, 108) AS islem_tarihi,
    DATEDIFF(day, kayitlar.rez_tarihi, kayitlar.gelecek_tarih) AS gece,
    tutar.toplam_tutar AS toplam_tutar,
    tutar.on_odeme AS on_odeme,
    tutar.kalan AS kalan,
    tutar.maliyet AS maliyet,
    tutar.temizlik AS temizlik,
    CASE WHEN kayitlar.tur = 1 THEN tutar.on_odeme WHEN kayitlar.tur = 2 THEN tutar.toplam_tutar ELSE 0 END AS odeme_tutari,
    CASE WHEN kayitlar.tur = 1 THEN tutar.kalan WHEN kayitlar.tur = 2 THEN 0 ELSE 0 END AS kalan_tutar,
    tutar.toplam_tutar * tutar.kur_carpan AS toplam_tutar_tl,
    (CASE WHEN kayitlar.tur = 2 THEN tutar.toplam_tutar ELSE tutar.on_odeme END) * tutar.kur_carpan AS odeme_tutari_tl,
    (CASE WHEN kayitlar.tur = 2 THEN 0 ELSE tutar.kalan END) * tutar.kur_carpan AS kalan_tutar_tl,
    CASE 
        WHEN tutar.kar = 0 THEN
            (tutar.toplam_tutar * tutar.kur_carpan) / 100 * ISNULL(TRY_CONVERT(float, kayitlar.kazancorani), 0)
        ELSE
            tutar.kar * tutar.kur_carpan
    END AS kar_tl,
    tutar.maliyet * tutar.kur_carpan AS maliyet_tl,
    tutar.temizlik * tutar.kur_carpan AS temizlik_tl,
    kayitlar.odeme AS odeme_sekli,
    CASE kayitlar.odeme WHEN 1 THEN N'Kredi Kartı' WHEN 2 THEN N'Havale' WHEN 3 THEN N'Western Union' WHEN 4 THEN N'Sanal Kart' WHEN 5 THEN N'Sanal Havale' WHEN 6 THEN N'Nakit' ELSE N'-' END AS odeme_sekli_text,
    kayitlar.tur AS odeme_turu,
    CASE kayitlar.tur WHEN 1 THEN N'Ön Ödeme' WHEN 2 THEN N'Tamamı' ELSE N'-' END AS odeme_turu_text,
    {$durumSql} AS durum,
    CASE {$durumSql} WHEN 0 THEN N'Onay Bekliyor' WHEN 1 THEN N'Ödeme Bekliyor' WHEN 2 THEN N'Süre Doldu' WHEN 3 THEN N'Onaylandı' WHEN 4 THEN N'İptal Edildi' WHEN 5 THEN N'Silindi' WHEN 6 THEN N'Açık Rezervasyon' ELSE N'-' END AS durum_text,
    kayitlar.doviz, kayitlar.kur, kayitlar.kazancorani,
    kayitlar.promotionCode AS promosyon,
    kayitlar.satis_kanallari_id AS acenta,
    ISNULL(sk.baslik, N'') AS satiskanali,
$acentaSelectSql
    REPLACE(ISNULL(es.tel, ''), ' ', '') AS evsahibitel,
    {$whatsappSql} AS whatsapp,
    {$villaCodeSql} AS villa_kodu,
    -- Villa adi kolonu config'e gore kod gosterebilir (homes_title_use_code); gercek ad ayri
    -- (config homes_code: kod basliga yaziliyorsa homes.villaadi).
    ISNULL({$villaRealNameSql}, kayitlar.adi) AS villa_baslik,
    kayitlar.oznot AS oz_not,
    kisi.total AS kisi_bilgileri_count,
    opsiyonvarmi.total AS opsiyon_count,
    CASE WHEN opsiyonvarmi.total > 0 THEN 1 ELSE 0 END AS has_opsiyon,
    dolu_fake.bizdekitarih AS dolu_fake_count,
    CASE WHEN dolu_fake.bizdekitarih > 0 THEN 1 ELSE 0 END AS has_bizdeki_tarih,
    ISNULL(kayitlar.arandi, 0) AS arandi,
    ISNULL(kayitlar.sozlesme, 0) AS sozlesme,
    ISNULL(kayitlar.gonderildi, 0) AS gonderildi,
    ISNULL(kanun7464.belgeSuresiTipi, 0) AS belgeSuresiTipi,
    ISNULL(kanun7464.gavel, 0) AS gavel,
    CASE WHEN ISNULL(kanun7464.belgeSuresiTipi, 1) = 2 AND ISNULL(kanun7464.gavel, 0) = 0 THEN 1 ELSE 0 END AS ozelden_al,
    {$bookableDirectlySql} AS bookable_directly,
    {$villaAddressSql} AS villa_adres{$financeSql['select']}
FROM kayitlar
CROSS APPLY (
    SELECT
        ISNULL(TRY_CONVERT(float, dbo.fnTemizle(kayitlar.toplam_tutar)), 0) AS toplam_tutar,
        ISNULL(TRY_CONVERT(float, dbo.fnTemizle(kayitlar.on_odeme)), 0) AS on_odeme,
        ISNULL(TRY_CONVERT(float, dbo.fnTemizle(kayitlar.kalan)), 0) AS kalan,
        {$maliyetValueSql} AS maliyet,
        ISNULL(TRY_CONVERT(float, dbo.fnTemizle(kayitlar.temizlik)), 0) AS temizlik,
        ISNULL(TRY_CONVERT(float, dbo.fnTemizle(kayitlar.kar)), 0) AS kar,
        CASE WHEN kayitlar.doviz = 'tl' THEN 1 ELSE ISNULL(TRY_CONVERT(float, kayitlar.kur), 1) END AS kur_carpan
) AS tutar
CROSS APPLY (  
    SELECT COUNT(kb.id) AS total FROM kisi_bilgileri kb WHERE kb.siparis_kodu = kayitlar.id
) AS kisi
CROSS APPLY (
    SELECT COUNT(ddop.id) AS total FROM dolu ddop
    WHERE ddop.durum IN (0, 1) AND ddop.emlak = kayitlar.evid AND ISNULL(ddop.kayitid, 0) <> kayitlar.id
      AND ((kayitlar.rez_tarihi BETWEEN ddop.tarih AND ddop.tarih2)
        OR (kayitlar.gelecek_tarih BETWEEN ddop.tarih AND ddop.tarih2)
        OR (ddop.tarih BETWEEN kayitlar.rez_tarihi AND kayitlar.gelecek_tarih)
        OR (ddop.tarih2 BETWEEN kayitlar.rez_tarihi AND kayitlar.gelecek_tarih))
) AS opsiyonvarmi 
OUTER APPLY (
    SELECT COUNT(df.id) AS bizdekitarih  
    FROM dolu_fake df
    WHERE df.emlak = kayitlar.evid
      AND (
            (CONVERT(date, df.tarih, 103) >= CONVERT(date, kayitlar.rez_tarihi, 103)
             AND CONVERT(date, kayitlar.gelecek_tarih, 103) >= CONVERT(date, df.tarih2, 103))
         OR (CONVERT(date, df.tarih, 103) BETWEEN CONVERT(date, kayitlar.gelecek_tarih, 103) AND CONVERT(date, kayitlar.rez_tarihi, 103)
             OR CONVERT(date, df.tarih2, 103) BETWEEN CONVERT(date, kayitlar.gelecek_tarih, 103) AND CONVERT(date, kayitlar.rez_tarihi, 103)
             OR CONVERT(date, kayitlar.rez_tarihi, 103) BETWEEN CONVERT(date, df.tarih, 103) AND CONVERT(date, df.tarih2, 103)
             OR CONVERT(date, kayitlar.gelecek_tarih, 103) BETWEEN CONVERT(date, df.tarih, 103) AND CONVERT(date, df.tarih2, 103))
      )
      AND df.tarih <> kayitlar.gelecek_tarih
      AND df.tarih2 <> kayitlar.rez_tarihi
) AS dolu_fake
INNER JOIN rate ON rate.CurrencyName = ISNULL(kayitlar.doviz, 'tl')
LEFT  JOIN homes ON kayitlar.evid = homes.id
INNER JOIN sites ON sites.id = ISNULL(kayitlar.site, 1)
LEFT  JOIN kullanici es ON es.id = homes.evsahibi
LEFT  JOIN kanun7464 ON kanun7464.homeId = homes.id
INNER JOIN dolu ON dolu.kayitid = kayitlar.id
LEFT  JOIN satis_kanallari sk ON sk.id = kayitlar.satis_kanallari_id
$acentaJoinSql
{$financeSql['join']}
$whereSql
$orderSql
";

        if (!$allRows) {
            $sql .= ' OFFSET :offset ROWS FETCH NEXT :perPage ROWS ONLY ';
        }

        return $sql;
    }

    /**
     * Onayli (durum 3) ve onaydan iptal (durum 4 + status_log 3->4) sayilari.
     * Liste sorgusundaki satiri eleyen join'ler (rate, sites, dolu) ve filtrelerin kullandigi tablolar ayni tutulur.
     */
    private function buildStatusTotalsSql(string $whereSql, bool $useAcentaUsers, bool $needKisi): string
    {
        $kisiSql = $needKisi
            ? 'CROSS APPLY (SELECT COUNT(kb.id) AS total FROM kisi_bilgileri kb WHERE kb.siparis_kodu = kayitlar.id) AS kisi'
            : '';
        $acentaJoinSql = $useAcentaUsers
            ? 'LEFT JOIN acenta_kayitlar a ON kayitlar.id = a.kayitId LEFT JOIN acenta_users au ON au.id = a.acentaId'
            : '';

        return "
SELECT
    SUM(CASE WHEN dolu.durum = 3 THEN 1 ELSE 0 END) AS countOnayli,
    SUM(CASE WHEN dolu.durum = 4 AND onaydan_iptal.found = 1 THEN 1 ELSE 0 END) AS countOnaydanIptal
FROM kayitlar
{$kisiSql}
OUTER APPLY (
    SELECT TOP 1 1 AS found FROM dbo.reservations_status_log AS status_log
    WHERE status_log.kayitlarId = kayitlar.id
      AND status_log.old_status = 3
      AND status_log.current_status = 4
) AS onaydan_iptal
INNER JOIN rate ON rate.CurrencyName = ISNULL(kayitlar.doviz, 'tl')
LEFT  JOIN homes ON kayitlar.evid = homes.id
INNER JOIN sites ON sites.id = ISNULL(kayitlar.site, 1)
LEFT  JOIN kanun7464 ON kanun7464.homeId = homes.id
INNER JOIN dolu ON dolu.kayitid = kayitlar.id
{$acentaJoinSql}
{$whereSql}";
    }

    /**
     * Liste sorgusuyla ayni satirlari sayar (sadeceToplam). Satir sayisini etkileyen join'ler
     * (rate, sites, dolu INNER JOIN) ve WHERE'de kullanilan tablolar ayni kalir; ciro/alt sorgular yok.
     */
    private function buildCountSql(string $whereSql, bool $useAcentaUsers, bool $needKisi): string
    {
        $kisiSql = $needKisi
            ? 'CROSS APPLY (SELECT COUNT(kb.id) AS total FROM kisi_bilgileri kb WHERE kb.siparis_kodu = kayitlar.id) AS kisi'
            : '';
        $acentaJoinSql = $useAcentaUsers
            ? 'LEFT JOIN acenta_kayitlar a ON kayitlar.id = a.kayitId LEFT JOIN acenta_users au ON au.id = a.acentaId'
            : '';

        return "
SELECT COUNT(*) AS total
FROM kayitlar
{$kisiSql}
INNER JOIN rate ON rate.CurrencyName = ISNULL(kayitlar.doviz, 'tl')
LEFT  JOIN homes ON kayitlar.evid = homes.id
INNER JOIN sites ON sites.id = ISNULL(kayitlar.site, 1)
LEFT  JOIN kanun7464 ON kanun7464.homeId = homes.id
INNER JOIN dolu ON dolu.kayitid = kayitlar.id
{$acentaJoinSql}
{$whereSql}";
    }

    /**
     * Ciro/toplam kolonlarını temizler, para ve int alanlarını normalize eder.
     *
     * @param array<int,array> $rows
     * @return array<int,array>
     */
    /**
     * Kiralama Takvimi'ne bagli villalar (id => true). Tablo olmayan kurulumda bos.
     * HomesController::calendarHomeIds ile ayni.
     *
     * @param array<int,int> $homeIds
     * @return array<int,bool>
     */
    private function calendarHomeIds(PDO $pdo, array $homeIds): array
    {
        $homeIds = array_values(array_unique(array_filter($homeIds)));
        if ($homeIds === [] || $pdo->query("SELECT OBJECT_ID('KiralamaTakvimi.CalendarHomes', 'U')")->fetchColumn() === null) {
            return [];
        }
        $idList = implode(',', array_map('intval', $homeIds));
        $ids = $pdo->query('SELECT DISTINCT homesId FROM KiralamaTakvimi.CalendarHomes WHERE homesId IN (' . $idList . ')')->fetchAll(PDO::FETCH_COLUMN);

        return array_fill_keys(array_map('intval', $ids), true);
    }

    private function normalizeRows(array $rows): array
    {
        $moneyFields = [
            'toplam_tutar', 'on_odeme', 'kalan', 'odeme_tutari', 'kalan_tutar',
            'maliyet', 'temizlik',
            'toplam_tutar_tl', 'odeme_tutari_tl', 'kalan_tutar_tl', 'kar_tl',
            'kar_hesap_tl', 'indirim_tutari_tl', 'evsahibi_odeme_tl',
            'maliyet_tl', 'temizlik_tl', 'ev_depozito',
            'acenta_rez_toplam_tutar', 'acenta_rez_komisyon',
        ];
        $intFields = [
            'id', 'site', 'evid', 'home_id', 'gece', 'odeme_sekli', 'odeme_turu', 'durum',
            'acenta', 'kisi_bilgileri_count', 'opsiyon_count', 'has_opsiyon',
            'dolu_fake_count', 'has_bizdeki_tarih', 'arandi', 'sozlesme', 'gonderildi',
            'belgeSuresiTipi', 'gavel', 'ozelden_al', 'bookable_directly',
            'acenta_rez_no', 'acenta_rez_durum', 'acenta_user_id',
        ];

        foreach ($rows as &$row) {
            unset(
                $row['totalCount'], $row['sumTutar'], $row['sumOnOdeme'],
                $row['sumKalan'],   $row['sumKar'],
                $row['sumMaliyet'], $row['sumTemizlik']
            );

            foreach ($moneyFields as $f) {
                if (array_key_exists($f, $row) && $row[$f] !== null && $row[$f] !== '') {
                    $row[$f] = round((float) $row[$f], 2);
                }
            }
            foreach ($intFields as $f) {
                if (array_key_exists($f, $row) && $row[$f] !== null && $row[$f] !== '') {
                    $row[$f] = (int) $row[$f];
                }
            }
            // Villanin sitedeki tam adresi (homes.url + ana site alan adi); rezervasyon listesinde villa adina tiklayinca acilir
            if (array_key_exists('villa_url', $row)) {
                $row['villa_link'] = $this->villaLink((string) ($row['villa_url'] ?? ''));
            }
            $this->addTableColumnAliases($row);
        }
        unset($row);

        return $rows;
    }

    /** homes.url -> https://alan-adi/url (zaten tam adresse dokunulmaz; alan adi yoksa bos). */
    private function villaLink(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }
        $domain = rtrim(trim(defined('Domain') ? (string) constant('Domain') : ''), '/');
        if ($domain === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $domain) !== 1) {
            $domain = 'https://' . $domain;
        }

        return $domain . '/' . ltrim($url, '/');
    }

    /**
     * Filtre endpointindeki table_colons id'leriyle satır alanlarını eşler.
     *
     * @param array<string,mixed> $row
     */
    private function addTableColumnAliases(array &$row): void
    {
        $aliases = [
            'rezNo' => 'id',
            'evadi' => 'villa_adi',
            'musteri' => 'musteri_adi',
            'islemTarihi' => 'islem_tarihi',
            'girisTarihi' => 'giris_tarihi',
            'cikisTarihi' => 'cikis_tarihi',
            'toplamTutar' => 'toplam_tutar',
            'onOdeme' => 'on_odeme',
            'odemeSekli' => 'odeme_sekli_text',
            'acentaRezNo' => 'acenta_rez_no',
            'acentaVillaAdi' => 'acenta_villa_adi',
            'acentaRezTarihi' => 'acenta_rez_tarihi',
            'acentaRezToplamTutar' => 'acenta_rez_toplam_tutar',
            'acentaRezKomisyon' => 'acenta_rez_komisyon',
            'acentaRezDurum' => 'acenta_rez_durum',
            'satis' => 'toplam_tutar_tl',
            'alis' => 'maliyet_tl',
            'kar' => 'kar_tl',
            'odenen' => 'odeme_tutari_tl',
            'doviz' => 'doviz',
            'kur' => 'kur',
        ];

        foreach ($aliases as $alias => $source) {
            if (array_key_exists($source, $row) && !array_key_exists($alias, $row)) {
                $row[$alias] = $row[$source];
            }
        }

        if (!array_key_exists('odenenOran', $row)) {
            $toplam = isset($row['toplam_tutar_tl']) ? (float) $row['toplam_tutar_tl'] : 0.0;
            $odenen = isset($row['odeme_tutari_tl']) ? (float) $row['odeme_tutari_tl'] : 0.0;
            $row['odenenOran'] = $toplam > 0 ? round(($odenen / $toplam) * 100, 2) : 0.0;
        }

        if (!array_key_exists('odemeTarihi', $row)) {
            $row['odemeTarihi'] = null;
        }
    }

    // ── İstek yardımcıları (jQuery serialize / çoklu değer desteği) ──────────────

    /**
     * durum=1&durum=3 gibi çoklu parametreleri okur (PHP $_GET son değeri alır).
     *
     * @return string[]
     */
    /**
     * Arama metni birden cok kelimeyse " OR (musteri LIKE k1 AND musteri LIKE k2 ...)" parcasini ve parametrelerini dondurur.
     * Tek kelimede bos doner (mevcut tam metin LIKE yeterli).
     */
    private function musteriWordsLike(string $term, string $prefix): array
    {
        $words = preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_slice($words, 0, 6);
        if (count($words) < 2) {
            return ['', []];
        }
        $parts = [];
        $params = [];
        foreach ($words as $i => $w) {
            $name = ':' . $prefix . $i;
            $parts[] = 'kayitlar.musteri LIKE ' . $name;
            $params[$name] = '%' . $w . '%';
        }
        return [' OR (' . implode(' AND ', $parts) . ')', $params];
    }

    /**
     * Arama metni telefon numarasina benziyorsa (yalniz rakam, bosluk, + - ( ) ve en az 7 rakam)
     * " OR <temiz telefon> LIKE %rakamlar%" parcasini dondurur. Bastaki 0 ve 90 ulke kodu atilir, en fazla son 10 hane
     * aranir; kolondaki bosluk, +, -, ( ) yok sayilir. Numaraya benzemiyorsa bos doner.
     */
    private function musteriPhoneLike(\PDO $pdo, string $term): array
    {
        if (preg_match('/^[\d\s+\-().]+$/', $term) !== 1) {
            return ['', []];
        }
        $digits = preg_replace('/\D/', '', $term);
        if (strlen($digits) > 10) {
            $digits = substr($digits, -10);
        } else {
            $digits = ltrim($digits, '0');
        }
        if (strlen($digits) < 3) {
            return ['', []];
        }
        $clean = static function (string $col): string {
            return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(ISNULL({$col}, ''), ' ', ''), '+', ''), '-', ''), '(', ''), ')', '')";
        };
        $parts = [$clean('kayitlar.telefon') . ' LIKE :musteriTel'];
        foreach (['phone2', 'telefon2'] as $col) {
            if ($this->columnExists($pdo, 'dbo', 'kayitlar', $col)) {
                $parts[] = $clean('kayitlar.' . $col) . ' LIKE :musteriTel2';
                break;
            }
        }
        $params = [':musteriTel' => '%' . $digits . '%'];
        if (count($parts) > 1) {
            $params[':musteriTel2'] = '%' . $digits . '%';
        }
        return [' OR ' . implode(' OR ', $parts), $params];
    }

    private function requestValues(string $key): array
    {
        $values = [];

        $scan = function ($query) use ($key, &$values) {
            if (!$query) {
                return;
            }
            foreach (explode('&', $query) as $part) {
                if ($part === '') {
                    continue;
                }
                $pair = explode('=', $part, 2);
                // urldecode: form kodlamasinda bosluk "+" olarak gelir (URLSearchParams). rawurldecode "+"yi
                // oldugu gibi birakiyordu, "Ömer+Nazik" araniyor ve tam ad hic bulunmuyordu. Gercek "+" zaten %2B gelir.
                $name = urldecode($pair[0] ?? '');
                $val  = urldecode($pair[1] ?? '');
                if ($name === $key || $name === $key . '[]') {
                    $values[] = $val;
                }
            }
        };

        $scan($_SERVER['QUERY_STRING'] ?? '');

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $ct = $_SERVER['CONTENT_TYPE'] ?? '';
            if (stripos($ct, 'application/x-www-form-urlencoded') !== false) {
                $scan(file_get_contents('php://input'));
            }
        }

        if (!$values) {
            foreach ([$_GET, $_POST] as $src) {
                if (isset($src[$key])) {
                    $values = is_array($src[$key]) ? array_map('strval', $src[$key]) : [(string) $src[$key]];
                    break;
                }
            }
        }
        return $values;
    }

    private function p(string $key, string $default = ''): string
    {
        $values = $this->requestValues($key);
        if (!$values) {
            return $default;
        }
        $values = array_filter(array_map('trim', $values), function ($v) {
            return $v !== '';
        });

        return $values ? implode(',', $values) : $default;
    }

    private function pInt(string $key, int $default = 0): int
    {
        $v = $this->p($key);

        return preg_match('/^-?\d+$/', $v) ? (int) $v : $default;
    }

    /**
     * Virgüllü durum listesindeki 5'i (Silindi) siteye özel silinme koduna çevirir.
     */
    private function statusFilterList(string $list): string
    {
        $deleted = $this->deletedStatus();
        $codes = [];
        foreach (explode(',', $list) as $code) {
            $code = (int) $code;
            $codes[] = $code === 5 ? $deleted : $code;
        }

        return implode(',', array_values(array_unique($codes)));
    }

    private function safeIntList(string $s): string
    {
        if (trim($s) === '') {
            return '';
        }
        $valid = [];
        foreach (explode(',', $s) as $part) {
            $part = trim($part);
            if ($part !== '' && preg_match('/^\d+$/', $part)) {
                $valid[] = (int) $part;
            }
        }

        return $valid ? implode(',', array_values(array_unique($valid))) : '';
    }

    /**
     * ASP formunda acenta hem satis kanali id'si hem de site_N seklinde gelebiliyor.
     *
     * @return array{0:string,1:string}
     */
    private function parseAcentaFilter(string $s): array
    {
        if (trim($s) === '') {
            return ['', ''];
        }

        $channels = [];
        $sites = [];
        foreach (explode(',', $s) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^site_(\d+)$/', $part, $m)) {
                $sites[] = (int) $m[1];
            } elseif (preg_match('/^\d+$/', $part)) {
                $channels[] = (int) $part;
            }
        }

        $channels = array_values(array_unique($channels));
        $sites = array_values(array_unique($sites));

        return [
            $channels ? implode(',', $channels) : '',
            $sites ? implode(',', $sites) : '',
        ];
    }

    /**
     * @return string|null
     */
    /**
     * YYYY-MM-DD, DD.MM.YYYY, DD/MM/YYYY ve Natsisa'nin saatli bicimi (YYYY-MM-DDTHH:MM:SS, saat yok sayilir).
     * Gecersiz veya bossa null.
     *
     * @param string[] $keys
     */
    private function guestStyleDate(array $keys): ?\DateTime
    {
        foreach ($keys as $key) {
            $value = trim($this->p($key));
            if ($value === '') {
                continue;
            }
            if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ]\d{2}:\d{2}(:\d{2})?/', $value, $match) === 1) {
                $value = $match[1];
            }
            foreach (['Y-m-d', 'd.m.Y', 'd/m/Y'] as $format) {
                $date = \DateTime::createFromFormat('!' . $format, $value);
                if ($date instanceof \DateTime && $date->format($format) === $value) {
                    return $date;
                }
            }
        }

        return null;
    }

    private function parseTrDate(string $s)
    {
        $s = trim($s);
        if ($s === '') {
            return null;
        }
        foreach (['d.m.Y', 'j.n.Y', 'Y-m-d', 'Y.m.d'] as $fmt) {
            $d = \DateTime::createFromFormat($fmt, $s);
            if ($d instanceof \DateTime) {
                return $d->format('d.m.Y');
            }
        }

        return null;
    }

    private function trMoney(float $n): string
    {
        return number_format($n, 2, ',', '.');
    }

    /**
     * 7 sanal filtre degeridir; veritabanindaki rezervasyon durumu degildir.
     * Diger degerlerde 5 (Silindi) statusFilterList ile siteye ozel koda cevrilir.
     * EXISTS birden fazla gecis kaydinin satirlari ve ciroyu cogaltmasini onler.
     */
    private function statusFilterSql(string $statuses): string
    {
        $values = array_map('intval', explode(',', $statuses));
        $hasCancelledAfterApproval = in_array(7, $values, true);
        $regular = array_values(array_filter($values, function (int $value): bool {
            return $value !== 7;
        }));
        $conditions = [];
        if ($regular) {
            // 5 (Silindi) siteye özel silinme koduna çevrilir.
            $conditions[] = 'dolu.durum IN (' . $this->statusFilterList(implode(',', $regular)) . ')';
        }
        if ($hasCancelledAfterApproval && $this->configBool('reservation_filters_use_status_log', false)) {
            $conditions[] = '(dolu.durum = 4 AND EXISTS (
                SELECT 1 FROM dbo.reservations_status_log AS status_log
                WHERE status_log.kayitlarId = kayitlar.id
                  AND status_log.old_status = 3
                  AND status_log.current_status = 4
            ))';
        }

        return $conditions ? '(' . implode(' OR ', $conditions) . ')' : '1 = 0';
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

        if (is_int($value)) {
            return $value !== 0;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed === null ? $default : $parsed;
    }

    /**
     * Liste kolonlari Kar / Indirim Tutari / Ev Sahibine Odenecek: sadece kayitlar_odeme'deki kayitli degerler, hesap
     * yapilmaz (tutarAktar trigger'i doldurur; Raporlar rezervasyon listesi de bunlari okur).
     *   kar: kazanc_tutari
     *   indirim: indirim_site + indirim_evsahibi
     *   ev sahibine odenecek: evsahibi_kalan
     * TL'ye kayitlar_odeme'nin kendi doviz / kur'u ile cevrilir. Satir ya da tablo yoksa alanlar null (listede "-").
     *
     * @return array{select:string,join:string}
     */
    private function financeSql(PDO $pdo): array
    {
        $hasKo = (bool) $pdo->query("SELECT CASE WHEN OBJECT_ID('dbo.kayitlar_odeme', 'U') IS NULL THEN 0 ELSE 1 END")->fetchColumn();
        if (!$hasKo) {
            return [
                'select' => ",
    CAST(NULL AS float) AS kar_hesap_tl,
    CAST(NULL AS float) AS indirim_tutari_tl,
    CAST(NULL AS float) AS evsahibi_odeme_tl",
                'join' => '',
            ];
        }
        $kur = "CASE WHEN ISNULL(ko.doviz, N'tl') = N'tl' THEN 1 ELSE ISNULL(NULLIF(TRY_CONVERT(float, ko.kur), 0), 1) END";

        return [
            'select' => ",
    TRY_CONVERT(float, ko.kazanc_tutari) * {$kur} AS kar_hesap_tl,
    (ISNULL(TRY_CONVERT(float, ko.indirim_site), 0) + ISNULL(TRY_CONVERT(float, ko.indirim_evsahibi), 0))
        * (CASE WHEN ko.kayitid IS NULL THEN NULL ELSE 1 END) * {$kur} AS indirim_tutari_tl,
    TRY_CONVERT(float, ko.evsahibi_kalan) * {$kur} AS evsahibi_odeme_tl",
            'join' => 'LEFT  JOIN dbo.kayitlar_odeme ko ON ko.kayitid = kayitlar.id',
        ];
    }

    private function columnExists(PDO $pdo, string $schema, string $table, string $column): bool
    {
        return \App\Support\SchemaColumns::exists($pdo, $schema . '.' . $table, $column);
    }

    private function hasNewReservation(PDO $pdo): bool
    {
        $stmt = $pdo->query(
            'SELECT TOP 1 1
             FROM kayitlar
             WHERE ISNULL(MigrationStatus, 0) = 0'
        );
        if ($stmt === false) {
            return false;
        }

        return $stmt->fetchColumn() !== false;
    }

}
