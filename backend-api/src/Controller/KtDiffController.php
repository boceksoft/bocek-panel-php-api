<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use PDO;

/*
 * Aktarılamayan Tarihler: sitedeki dolu tarihler ile Kiralama Takvimi rezervasyonlarının farkı.
 * Panel karşılığı: kiralamatakvimi.asp "Aktarılamayan Tarihler" sekmesi + api/app/classes/Reservation.php
 * (RefreshDiffForHome, RefreshDiffStart / Status / Worker, GetDifferance(Reverse)List, ImportDifferanceItem).
 *
 * Farkı panel hesaplar ve sitenin DB'sindeki önbellek tablolarına yazar:
 *   KiralamaTakvimi.ReservationDiff      Direction 1 = Kiralama Takvimi'nde var, sitede yok; 2 = sitede var, KT'de yok
 *   KiralamaTakvimi.ReservationDiffState villa başına son kontrol zamanı / hata
 *   KiralamaTakvimi.ReservationDiffJob   arka plan güncelleme işi (Status 0 çalışıyor, 1 bitti)
 * Bu controller listeleri ve iş durumunu doğrudan tablodan okur; güncellemeyi başlatmak ve içe aktarmak için
 * panelin /api'sine (Reservation/RefreshDiffStart, Reservation/ImportDifferanceItem) istek atar; böylece
 * hesap ve dolu kaydı panelle birebir aynı kalır.
 *
 * Ayarlar (config/app.local.php): kiralamatakvimi_panel_api_url, kiralamatakvimi_panel_api_headers.
 */
final class KtDiffController extends Controller
{
    /**
     * İki yöndeki fark listesi, son kontrol zamanı ve son güncelleme işi. Tablolar sitede yoksa (panel bu
     * özelliği henüz almamışsa) available=false döner.
     *
     * @Get("list")
     */
    public function list(): void
    {
        $pdo = $this->db->pdo();
        if (!$this->tablesExist($pdo)) {
            $this->response->success([
                'available' => false,
                'toSite' => [],
                'toCalendar' => [],
                'checkedOn' => null,
                'job' => null,
            ]);
            return;
        }

        $title = $this->homeTitleSql('h', 'h.baslik');
        $stmt = $pdo->prepare(
            "SELECT d.Direction, d.HomesId, d.EstateId, d.ReservationId, d.DoluId,
                    CONVERT(varchar(10), d.CheckInDate, 23) AS CheckIn, CONVERT(varchar(10), d.CheckOutDate, 23) AS CheckOut,
                    d.Payload, {$title} AS VillaName
             FROM KiralamaTakvimi.ReservationDiff d
             INNER JOIN KiralamaTakvimi.CalendarHomes ch ON ch.homesId = d.HomesId
             LEFT JOIN homes h ON h.id = d.HomesId
             WHERE d.CheckOutDate >= CONVERT(date, GETDATE())
             ORDER BY VillaName, d.CheckInDate"
        );
        $stmt->execute();

        $toSite = [];
        $toCalendar = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $payload = json_decode((string) ($row['Payload'] ?? ''), true);
            $payload = is_array($payload) ? $payload : [];
            $direction = (int) $row['Direction'];

            $item = [
                'homesId' => (int) $row['HomesId'],
                'estateId' => (int) ($row['EstateId'] ?? 0),
                'villaName' => $row['VillaName'] !== null ? (string) $row['VillaName'] : null,
                'checkIn' => (string) $row['CheckIn'],
                'checkOut' => (string) $row['CheckOut'],
                'reservationId' => $row['ReservationId'] !== null ? (int) $row['ReservationId'] : null,
            ];

            if ($direction === 1) {
                // Kiralama Takvimi rezervasyonu: kaydı giren firma
                $item['establishmentName'] = $this->text($payload, 'EstablishmentName');
                $item['customerName'] = $this->text($payload, 'CustomerFullName');
                $toSite[] = $item;
            } elseif ($direction === 2) {
                // Sitedeki dolu kaydı: müşteri adı ve bağlı rezervasyon (kayitlar.id; dolu.kayitid kolonu)
                $kayitId = (int) ($this->value($payload, 'kayitid') ?? 0);
                $item['doluId'] = $row['DoluId'] !== null ? (int) $row['DoluId'] : null;
                $item['customerName'] = $this->text($payload, 'musteri');
                $item['siteReservationId'] = $kayitId > 0 ? $kayitId : null;
                $item['isExternal'] = (bool) ($this->value($payload, 'IsExternal') ?? false);
                $item['conflicts'] = [];
                $toCalendar[] = $item;
            }
        }

        // Sitede var / KT'de yok satırlarından, sitedeki KT'den gelmiş (ReservationId'li) bir kayıtla çakışanlar:
        // çoğunlukla KT kaydı aktarıldıktan sonra silinmemiş eski kapatmalar. KT'ye aktarılmaz, sitede silinmeleri gerekir.
        $conflicts = $this->conflicts($pdo);
        foreach ($toCalendar as $i => $item) {
            if ($item['doluId'] !== null && isset($conflicts[$item['doluId']])) {
                $toCalendar[$i]['conflicts'] = $conflicts[$item['doluId']];
            }
        }

        $checked = $pdo->query(
            'SELECT CONVERT(varchar(19), MIN(CheckedOn), 120) AS oldest, CONVERT(varchar(19), MAX(CheckedOn), 120) AS newest,
                    SUM(CASE WHEN Error IS NOT NULL THEN 1 ELSE 0 END) AS errors
             FROM KiralamaTakvimi.ReservationDiffState'
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        $this->response->success([
            'available' => true,
            'toSite' => $toSite,
            'toCalendar' => $toCalendar,
            'checkedOn' => !empty($checked['newest']) ? [
                'oldest' => (string) $checked['oldest'],
                'newest' => (string) $checked['newest'],
                'errors' => (int) ($checked['errors'] ?? 0),
            ] : null,
            'job' => $this->job($pdo),
        ]);
    }

    /**
     * Arka plan güncelleme işinin durumu (ilerleme için yoklanır).
     *
     * @Get("status")
     * @query jobId int Belirli iş; boşsa son iş
     */
    public function status(): void
    {
        $pdo = $this->db->pdo();
        if (!$this->tablesExist($pdo)) {
            throw new HttpException('Bu sitede Aktarılamayan Tarihler tabloları yok (panel güncel değil).', 'DIFF_UNAVAILABLE', 400);
        }

        $this->response->success(['job' => $this->job($pdo, (int) $this->request->query('jobId', 0))]);
    }

    /**
     * Fark listesini arka planda yeniden hesaplatır (panel Reservation/RefreshDiffStart). Çalışan iş varsa
     * yenisi açılmaz, o döner; takılmış iş kaldığı yerden devam eder. İşi panel yürütür; sayfa kapansa da sürer.
     *
     * @Post("refresh")
     */
    public function refresh(): void
    {
        $pdo = $this->db->pdo();
        if (!$this->tablesExist($pdo)) {
            throw new HttpException('Bu sitede Aktarılamayan Tarihler tabloları yok (panel güncel değil).', 'DIFF_UNAVAILABLE', 400);
        }

        $response = $this->panelJson('GET', 'Reservation/RefreshDiffStart');
        if (isset($response['error'])) {
            throw new HttpException('Güncelleme başlatılamadı: ' . (string) $response['error'], 'PANEL_ERROR', 502);
        }

        $jobId = (int) ($response['job']['Id'] ?? 0);
        $this->response->success(['job' => $this->job($pdo, $jobId)]);
    }

    /**
     * Kiralama Takvimi'ndeki rezervasyonu sitenin takvimine dolu olarak ekler (panel Reservation/ImportDifferanceItem).
     * Gövde istemciden alınmaz: fark tablosundaki kayıt (Payload) panelin beklediği biçimde gönderilir.
     *
     * @Post("import")
     * @body reservationId int required Kiralama Takvimi ReservationId
     */
    public function import(): void
    {
        $reservationId = (int) $this->request->input('reservationId', 0);
        if ($reservationId <= 0) {
            throw new HttpException('reservationId gerekli.', 'MISSING_PARAMS', 400);
        }

        $pdo = $this->db->pdo();
        if (!$this->tablesExist($pdo)) {
            throw new HttpException('Bu sitede Aktarılamayan Tarihler tabloları yok (panel güncel değil).', 'DIFF_UNAVAILABLE', 400);
        }

        $stmt = $pdo->prepare(
            'SELECT TOP 1 HomesId, Payload FROM KiralamaTakvimi.ReservationDiff WHERE Direction = 1 AND ReservationId = ?'
        );
        $stmt->execute([$reservationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new HttpException('Bu kayıt listede yok; liste güncellenmiş olabilir. Sayfayı yenileyin.', 'NOT_FOUND', 404);
        }

        // Aynı tarih aralığı sitede zaten doluysa (liste eskiyse) çift kayıt açma.
        $payload = json_decode((string) $row['Payload'], true);
        $payload = is_array($payload) ? $payload : [];
        $checkIn = substr((string) ($this->value($payload, 'CheckInDate') ?? ''), 0, 10);
        $checkOut = substr((string) ($this->value($payload, 'CheckOutDate') ?? ''), 0, 10);
        if ($checkIn === '' || $checkOut === '') {
            throw new HttpException('Kayıtta giriş / çıkış tarihi yok.', 'VALIDATION', 422);
        }
        $dup = $pdo->prepare(
            'SELECT COUNT(*) FROM dolu WHERE emlak = ? AND Durum = 3 AND tarih = CONVERT(date, ?, 23) AND tarih2 = CONVERT(date, ?, 23)'
        );
        $dup->execute([(int) $row['HomesId'], $checkIn, $checkOut]);
        if ((int) $dup->fetchColumn() > 0) {
            $pdo->prepare('DELETE FROM KiralamaTakvimi.ReservationDiff WHERE Direction = 1 AND ReservationId = ?')->execute([$reservationId]);
            $this->response->success(['reservationId' => $reservationId, 'imported' => false, 'alreadyExists' => true]);
            return;
        }

        $payload['villa'] = ['homesId' => (int) $row['HomesId']];
        $response = $this->panelJson('POST', 'Reservation/ImportDifferanceItem', $payload);
        if (empty($response['status'])) {
            $message = isset($response['error']) ? (string) $response['error'] : 'Tarih sitenin takvimine eklenemedi.';
            throw new HttpException($message, 'IMPORT_FAILED', 400);
        }

        $this->response->success(['reservationId' => $reservationId, 'imported' => true, 'alreadyExists' => false]);
    }

    // ---------------------------------------------------------------- yardımcılar

    /**
     * Son (ya da verilen) güncelleme işi. stalled: iş çalışıyor görünüyor ama 2 dakikadır ilerlemiyor
     * (panelin worker zinciri kopmuş); Yenile işi kaldığı yerden devam ettirir.
     *
     * @return array<string,mixed>|null
     */
    private function job(PDO $pdo, int $jobId = 0): ?array
    {
        $sql = 'SELECT TOP 1 Id, Status, Total, Processed, Errors,
                       CONVERT(varchar(19), StartedOn, 120) AS StartedOn,
                       CONVERT(varchar(19), FinishedOn, 120) AS FinishedOn,
                       DATEDIFF(second, HeartbeatOn, GETDATE()) AS IdleSeconds
                FROM KiralamaTakvimi.ReservationDiffJob ' . ($jobId > 0 ? 'WHERE Id = ? ' : '') . 'ORDER BY Id DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($jobId > 0 ? [$jobId] : []);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) {
            return null;
        }

        $running = (int) $job['Status'] === 0;

        return [
            'id' => (int) $job['Id'],
            'running' => $running,
            'stalled' => $running && (int) ($job['IdleSeconds'] ?? 0) > 120,
            'total' => (int) $job['Total'],
            'processed' => (int) $job['Processed'],
            'errors' => (int) $job['Errors'],
            'startedOn' => $job['StartedOn'] !== null ? (string) $job['StartedOn'] : null,
            'finishedOn' => $job['FinishedOn'] !== null ? (string) $job['FinishedOn'] : null,
        ];
    }

    /**
     * Fark listesindeki (Direction 2) her dolu kaydı için, aynı villada tarihleri çakışan ve KT'ye bağlı
     * (ReservationId dolu) site kayıtları. Kendisi de fark listesinde olan kayıtlar sayılmaz.
     *
     * @return array<int,list<array<string,mixed>>> DoluId => çakışan kayıtlar
     */
    private function conflicts(PDO $pdo): array
    {
        try {
            $rows = $pdo->query(
                "SELECT d.DoluId, o.id AS OtherId, CONVERT(varchar(10), o.tarih, 23) AS CheckIn,
                        CONVERT(varchar(10), o.tarih2, 23) AS CheckOut, o.ReservationId, o.musteri
                 FROM KiralamaTakvimi.ReservationDiff d
                 INNER JOIN dolu o ON o.emlak = d.HomesId AND o.Durum = 3 AND o.id <> d.DoluId
                     AND o.ReservationId IS NOT NULL AND o.ReservationId > 0
                     AND o.tarih < d.CheckOutDate AND o.tarih2 > d.CheckInDate
                 WHERE d.Direction = 2 AND d.DoluId IS NOT NULL AND d.CheckOutDate >= CONVERT(date, GETDATE())
                   AND NOT EXISTS (SELECT 1 FROM KiralamaTakvimi.ReservationDiff x WHERE x.Direction = 2 AND x.DoluId = o.id)
                 ORDER BY d.DoluId, o.tarih"
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            // dolu.ReservationId kolonu olmayan eski sitelerde işaret gösterilmez; liste yine döner.
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $musteri = trim(html_entity_decode((string) ($row['musteri'] ?? ''), ENT_QUOTES, 'UTF-8'));
            $out[(int) $row['DoluId']][] = [
                'doluId' => (int) $row['OtherId'],
                'checkIn' => (string) $row['CheckIn'],
                'checkOut' => (string) $row['CheckOut'],
                'reservationId' => (int) $row['ReservationId'],
                'customerName' => $musteri !== '' ? $musteri : null,
            ];
        }

        return $out;
    }

    private function tablesExist(PDO $pdo): bool
    {
        $row = $pdo->query(
            "SELECT OBJECT_ID('KiralamaTakvimi.ReservationDiff', 'U') AS d, OBJECT_ID('KiralamaTakvimi.ReservationDiffJob', 'U') AS j,
                    OBJECT_ID('KiralamaTakvimi.ReservationDiffState', 'U') AS s, OBJECT_ID('KiralamaTakvimi.CalendarHomes', 'U') AS c"
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        return ($row['d'] ?? null) !== null && ($row['j'] ?? null) !== null
            && ($row['s'] ?? null) !== null && ($row['c'] ?? null) !== null;
    }

    /**
     * Panelin /api'sine istek atar, JSON yanıtı dizi olarak döner (KtPriceSettingsController::apiJson ile aynı kural).
     * Panel hatada da JSON ({"error": ...}) döndürdüğü için 500 gövdesi de okunur.
     *
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function panelJson(string $method, string $path, ?array $body = null): array
    {
        $url = $this->panelUrl() . '/' . $path;
        $headers = array_merge(['Accept: application/json'], array_values((array) ($this->app['kiralamatakvimi_panel_api_headers'] ?? [])));
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
        ];
        if ($method !== 'GET') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body === null ? '{}' : (string) json_encode($body, JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
        }
        $options[CURLOPT_HTTPHEADER] = $headers;

        $curl = curl_init($url);
        curl_setopt_array($curl, $options);
        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false || $status === 0) {
            throw new HttpException(
                'Panel API\'sine ulaşılamadı.' . (!empty($this->app['debug']) ? ' | ' . $url . ' | ' . $error : ''),
                'PANEL_UNREACHABLE',
                502
            );
        }
        $decoded = json_decode(trim((string) $raw), true);
        if (!is_array($decoded)) {
            throw new HttpException(
                'Panel API\'si beklenmeyen bir yanıt döndü (HTTP ' . $status . ').'
                    . (!empty($this->app['debug']) ? ' | ' . $path . ' | ' . mb_substr((string) $raw, 0, 300) : ''),
                'PANEL_BAD_RESPONSE',
                502
            );
        }

        return $decoded;
    }

    // KiralamatakvimiController::panelUrl ile aynı kural (config kiralamatakvimi_panel_api_url, yoksa URL sabiti).
    private function panelUrl(): string
    {
        $url = trim((string) ($this->app['kiralamatakvimi_panel_api_url'] ?? ''));
        if ($url === '') {
            $url = defined('URL') ? trim((string) constant('URL')) : '';
            if ($url === '') {
                throw new HttpException('Panel API adresi tanımlı değil (config URL sabiti yok).', 'PANEL_UNREACHABLE', 500);
            }
            if (preg_match('#^https?://#i', $url) !== 1) {
                $url = 'https://' . $url;
            }
        }

        return rtrim($url, '/');
    }

    private function text(array $row, string $key): ?string
    {
        $value = $this->value($row, $key);
        $value = is_scalar($value) ? trim(html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8')) : '';

        return $value !== '' ? $value : null;
    }

    /**
     * Büyük / küçük harf duyarsız anahtar okuma (KT PascalCase, dolu kolonları sitede farklı yazılabiliyor).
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
