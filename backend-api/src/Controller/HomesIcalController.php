<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use PDO;

/*
 * Ilan takvimindeki iCal baglantisi (eski panel: calendar.asp > "Ical Url" formu, calendarajax.asp urlDuzenle / urlDoldur).
 *   GET  /homes-ical/list  iCal linki kayitli villalar (arama + sayfalama)
 *   GET  /homes-ical?id=   homes.ical, homes.ical_gecelik, disa aktarma linki, Kiralama Takvimi baglantisi
 *   POST /homes-ical       homes.ical ve homes.ical_gecelik'i kaydeder
 *   POST /homes-ical/sync  sitedeki /ical/icalsync.php?id= betigini calistirir (eski panel: "Ice Aktar")
 *   POST /homes-ical/key   disa aktarma anahtari yoksa dbo.IcalKeys'e yazar (link: {site}/ics/{AccessKey}.ics)
 *   POST /homes-ical/key/regenerate  eski anahtarlari siler, yenisini yazar (eski link gecersiz olur)
 *   POST /homes-ical/key/delete      villanin tum anahtarlarini siler (link kaldirilir)
 *   POST /homes-ical/apply iCal etkinliklerini dolu tablosuna (ical = 1) fark olarak uygular (Natsisa.Worker.Ical cagirir)
 *
 * iCal'i indirip okumak Natsisa.Worker.Ical'dadir; burada yalnizca gelen etkinlikler dolu'ya uygulanir.
 * .ics disa aktarma dosyasinin uretilmesi sitede kalir.
 * Kiralama Takvimi'ne bagli villalarda (KiralamaTakvimi.CalendarHomes) iCal kullanilamaz: kaydetme ve ice aktarma reddedilir.
 */
final class HomesIcalController extends Controller
{
    /** /apply'da etkinlik sayisi siniri (bir villa takviminde makul ust sinir). */
    private const MAX_ICAL_EVENTS = 3000;

    /**
     * Villanin iCal ayarlari.
     *
     * @Get
     * @query id int required Emlak kimligi
     */
    public function index(): void
    {
        $id = $this->homeId((int) $this->request->query('id', 0));
        $pdo = $this->db->pdo();
        $this->assertHome($pdo, $id);

        $hasIcal = $this->columnExists($pdo, 'homes', 'ical');
        $hasGecelik = $this->columnExists($pdo, 'homes', 'ical_gecelik');
        $url = '';
        $gecelik = false;
        if ($hasIcal) {
            $select = 'SELECT ISNULL(CONVERT(nvarchar(max), ical), \'\') AS ical'
                . ($hasGecelik ? ', CASE WHEN ical_gecelik = 1 THEN 1 ELSE 0 END AS ical_gecelik' : ', 0 AS ical_gecelik')
                . ' FROM homes WHERE id = :id';
            $stmt = $pdo->prepare($select);
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $url = trim((string) ($row['ical'] ?? ''));
            $gecelik = ((int) ($row['ical_gecelik'] ?? 0)) === 1;
        }

        $estateId = $this->calendarEstateId($pdo, $id);
        $accessKey = $this->accessKey($pdo, $id);

        $this->response->success([
            'id' => $id,
            'supported' => $hasIcal,
            'ical_url' => $url,
            'gecelik' => $gecelik,
            'gecelik_supported' => $hasGecelik,
            // Disa aktarma: sitedeki /ics/{dbo.IcalKeys.AccessKey}.ics (site /ical/cache/... dosyasini uretip yonlendirir).
            // Villanin anahtari yoksa bos; "iCal linki olustur" (POST /homes-ical/key) ile olusturulur.
            'export_url' => $accessKey !== null ? $this->siteDomain() . '/ics/' . $accessKey . '.ics' : '',
            'export_key_supported' => $this->tableExists($pdo, 'IcalKeys'),
            'calendar_estate_id' => $estateId,
            'kiralama_takvimi' => $estateId !== null,
        ]);
    }

    /**
     * iCal linki kayitli (ice aktarilan) villalarin listesi.
     *
     * @Get("list")
     * @query search string Villa adi, ID veya iCal linki icinde arama
     * @query page int Sayfa numarasi (varsayilan: 1)
     * @query per_page int Sayfa basi kayit (varsayilan: 50, en fazla 500)
     */
    public function list(): void
    {
        $pdo = $this->db->pdo();
        $page = max(1, (int) $this->request->query('page', 1));
        $perPage = max(1, min(500, (int) $this->request->query('per_page', 50)));
        $offset = ($page - 1) * $perPage;
        $meta = ['total' => 0, 'page' => $page, 'per_page' => $perPage, 'total_pages' => 0];

        if (!$this->columnExists($pdo, 'homes', 'ical')) {
            $this->response->success(['supported' => false, 'items' => [], 'meta' => $meta]);

            return;
        }

        $hasGecelik = $this->columnExists($pdo, 'homes', 'ical_gecelik');
        $hasAktif = $this->columnExists($pdo, 'homes', 'aktif');
        $hasKt = $pdo->query("SELECT OBJECT_ID('KiralamaTakvimi.CalendarHomes', 'U')")->fetchColumn() !== null;

        $where = [
            "LTRIM(RTRIM(ISNULL(CONVERT(nvarchar(max), h.ical), ''))) <> ''",
            $this->homesNotDeletedSql($pdo, 'h'),
        ];
        $params = [];
        $search = trim((string) $this->request->query('search', ''));
        if ($search !== '') {
            $where[] = '(CONVERT(nvarchar(500), h.baslik) LIKE :s1 OR CONVERT(nvarchar(max), h.ical) LIKE :s2'
                . (ctype_digit($search) ? ' OR h.id = :sid' : '') . ')';
            $params[':s1'] = '%' . $search . '%';
            $params[':s2'] = '%' . $search . '%';
            if (ctype_digit($search)) {
                $params[':sid'] = (int) $search;
            }
        }

        $sql = 'SELECT COUNT(*) OVER() AS totalCount, h.id, '
            . $this->homeTitleSql('h', 'h.baslik') . ' AS name, '
            . "LTRIM(RTRIM(CONVERT(nvarchar(max), h.ical))) AS ical, "
            . ($hasGecelik ? 'CASE WHEN h.ical_gecelik = 1 THEN 1 ELSE 0 END' : '0') . ' AS ical_gecelik, '
            . ($hasAktif ? 'CASE WHEN h.aktif = 1 THEN 1 ELSE 0 END' : '1') . ' AS aktif, '
            . ($hasKt ? 'kt.EstateId' : 'NULL') . ' AS estate_id '
            . 'FROM homes h '
            . ($hasKt ? 'OUTER APPLY (SELECT TOP 1 EstateId FROM KiralamaTakvimi.CalendarHomes WHERE homesId = h.id) kt ' : '')
            . 'WHERE ' . implode(' AND ', $where)
            . " ORDER BY h.id DESC OFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";

        $stmt = $pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $total = 0;
        if ($rows !== []) {
            $total = (int) $rows[0]['totalCount'];
        } elseif ($page > 1) {
            // Son sayfanin otesi istendiginde toplam yine dogru donsun.
            $count = $pdo->prepare('SELECT COUNT(*) FROM homes h WHERE ' . implode(' AND ', $where));
            foreach ($params as $key => $value) {
                $count->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $count->execute();
            $total = (int) $count->fetchColumn();
        }

        $items = [];
        foreach ($rows as $row) {
            $estateId = (int) ($row['estate_id'] ?? 0);
            $items[] = [
                'id' => (int) $row['id'],
                'name' => trim((string) ($row['name'] ?? '')),
                'ical_url' => (string) ($row['ical'] ?? ''),
                'gecelik' => (int) $row['ical_gecelik'] === 1,
                'aktif' => (int) $row['aktif'] === 1,
                'calendar_estate_id' => $estateId > 0 ? $estateId : null,
                'kiralama_takvimi' => $estateId > 0,
            ];
        }

        $meta['total'] = $total;
        $meta['total_pages'] = (int) ceil($total / $perPage);
        $this->response->success(['supported' => true, 'items' => $items, 'meta' => $meta]);
    }

    /**
     * iCal linkini ve "Gecelik olarak kapat" ayarini kaydeder (eski panel: urlDuzenle).
     *
     * @Post
     * @body id int required Emlak kimligi
     * @body ical_url string iCal linki (bos: baglanti kaldirilir)
     * @body gecelik bool Gecelik olarak kapat (homes.ical_gecelik)
     */
    public function save(): void
    {
        $id = $this->homeId((int) $this->request->input('id', 0));
        $pdo = $this->db->pdo();
        $this->assertHome($pdo, $id);
        $this->assertNotKiralamaTakvimi($pdo, $id);

        if (!$this->columnExists($pdo, 'homes', 'ical')) {
            throw new HttpException('Bu sitede homes.ical kolonu yok; iCal kullanılamaz.', 'NOT_SUPPORTED', 422);
        }

        $url = trim((string) $this->request->input('ical_url', ''));
        if ($url !== '' && preg_match('#^(https?|webcal)://#i', $url) !== 1) {
            throw new HttpException('iCal linki http://, https:// veya webcal:// ile başlamalı.', 'VALIDATION', 422);
        }
        $gecelik = filter_var($this->request->input('gecelik', false), FILTER_VALIDATE_BOOLEAN);
        $hasGecelik = $this->columnExists($pdo, 'homes', 'ical_gecelik');

        $sql = 'UPDATE homes SET ical = :ical' . ($hasGecelik ? ', ical_gecelik = :gecelik' : '') . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':ical', $url, PDO::PARAM_STR);
        if ($hasGecelik) {
            $stmt->bindValue(':gecelik', $gecelik ? 1 : 0, PDO::PARAM_INT);
        }
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        $this->response->success([
            'id' => $id,
            'ical_url' => $url,
            'gecelik' => $hasGecelik ? $gecelik : false,
        ]);
    }

    /**
     * Paneldeki iCal ice aktarma betigini calistirir: {URL sabiti, /api olmadan}/ical/icalsync.php?id= (eski panel: "Ice Aktar").
     *
     * @Post("sync")
     * @body id int required Emlak kimligi
     */
    public function sync(): void
    {
        $id = $this->homeId((int) $this->request->input('id', 0));
        $pdo = $this->db->pdo();
        $this->assertHome($pdo, $id);
        $this->assertNotKiralamaTakvimi($pdo, $id);

        if ($this->columnExists($pdo, 'homes', 'ical')) {
            $stmt = $pdo->prepare("SELECT ISNULL(CONVERT(nvarchar(max), ical), '') FROM homes WHERE id = :id");
            $stmt->execute([':id' => $id]);
            if (trim((string) $stmt->fetchColumn()) === '') {
                throw new HttpException('Önce iCal linkini kaydedin.', 'VALIDATION', 422);
            }
        }

        $url = $this->syncDomain($pdo) . '/ical/icalsync.php?id=' . $id;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 90,
        ]);
        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false || $status === 0) {
            throw new HttpException(
                'Sitedeki iCal içe aktarma betiğine ulaşılamadı.' . (!empty($this->app['debug']) ? ' | ' . $url . ' | ' . $error : ''),
                'ICAL_SYNC_UNREACHABLE',
                502
            );
        }
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $raw), ENT_QUOTES, 'UTF-8')) ?? '');
        $text = function_exists('mb_substr') ? mb_substr($text, 0, 500) : substr($text, 0, 500);
        if ($status >= 400) {
            throw new HttpException(
                'iCal içe aktarma başarısız (HTTP ' . $status . '): ' . $url,
                'ICAL_SYNC_FAILED',
                502
            );
        }

        $this->response->success([
            'id' => $id,
            'status' => $status,
            'message' => $text,
        ]);
    }

    /**
     * Villa icin disa aktarma anahtari olusturur (dbo.IcalKeys); varsa mevcut anahtari doner, yenisini yazmaz.
     * Anahtar eski sistemdeki gibi 24 haneli kucuk harf hex.
     *
     * @Post("key")
     * @body id int required Emlak kimligi
     */
    public function createKey(): void
    {
        $id = $this->homeId((int) $this->request->input('id', 0));
        $pdo = $this->db->pdo();
        $this->assertHome($pdo, $id);
        $this->assertNotKiralamaTakvimi($pdo, $id);
        if (!$this->tableExists($pdo, 'IcalKeys')) {
            throw new HttpException('Bu sitede IcalKeys tablosu yok; iCal linki oluşturulamaz.', 'NOT_SUPPORTED', 422);
        }

        $created = false;
        $pdo->beginTransaction();
        try {
            $key = $this->accessKey($pdo, $id, true);
            if ($key === null) {
                $key = bin2hex(random_bytes(12));
                $insert = $pdo->prepare('INSERT INTO dbo.IcalKeys (HomeId, AccessKey) VALUES (:id, :key)');
                $insert->execute([':id' => $id, ':key' => $key]);
                $created = true;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new HttpException('iCal linki oluşturulamadı: ' . $e->getMessage(), 'DB_UPDATE_FAILED', 500);
        }

        $this->response->success([
            'id' => $id,
            'created' => $created,
            'export_url' => $this->siteDomain() . '/ics/' . $key . '.ics',
        ]);
    }

    /**
     * Disa aktarma linkini yeniler: villanin eski anahtarlari silinir, yenisi yazilir. Eski link calismaz olur.
     * Ikisi tek transaction'dadir; hata olursa eski link gecerli kalir.
     *
     * @Post("key/regenerate")
     * @body id int required Emlak kimligi
     */
    public function regenerateKey(): void
    {
        $this->replaceKeys(true);
    }

    /**
     * Disa aktarma linkini kaldirir: villanin tum anahtarlari silinir (yalnizca sonuncusu silinse eskisi devreye girerdi).
     *
     * @Post("key/delete")
     * @body id int required Emlak kimligi
     */
    public function deleteKey(): void
    {
        $this->replaceKeys(false);
    }

    private function replaceKeys(bool $createNew): void
    {
        $id = $this->homeId((int) $this->request->input('id', 0));
        $pdo = $this->db->pdo();
        $this->assertHome($pdo, $id);
        $this->assertNotKiralamaTakvimi($pdo, $id);
        if (!$this->tableExists($pdo, 'IcalKeys')) {
            throw new HttpException('Bu sitede IcalKeys tablosu yok; iCal linki kullanılamaz.', 'NOT_SUPPORTED', 422);
        }

        $newKey = null;
        $pdo->beginTransaction();
        try {
            $select = $pdo->prepare('SELECT AccessKey FROM dbo.IcalKeys WITH (UPDLOCK, HOLDLOCK) WHERE HomeId = :id');
            $select->execute([':id' => $id]);
            $oldKeys = $select->fetchAll(PDO::FETCH_COLUMN);

            $pdo->prepare('DELETE FROM dbo.IcalKeys WHERE HomeId = :id')->execute([':id' => $id]);
            if ($createNew) {
                $newKey = bin2hex(random_bytes(12));
                $pdo->prepare('INSERT INTO dbo.IcalKeys (HomeId, AccessKey) VALUES (:id, :key)')
                    ->execute([':id' => $id, ':key' => $newKey]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new HttpException(
                ($createNew ? 'iCal linki yenilenemedi: ' : 'iCal linki kaldırılamadı: ') . $e->getMessage(),
                'DB_UPDATE_FAILED',
                500
            );
        }

        $cacheCleared = $this->deleteExportCache($oldKeys);
        $this->response->success([
            'id' => $id,
            'removed' => count($oldKeys),
            'export_url' => $newKey !== null ? $this->siteDomain() . '/ics/' . $newKey . '.ics' : '',
            'warning' => $cacheCleared
                ? ''
                : 'Eski takvim dosyası sitede kalmış olabilir (/ical/cache); elle silinmesi gerekebilir.',
        ]);
    }

    /**
     * Eski anahtarlarin {site koku}/ical/cache/{anahtar}.ics dosyalarini siler; aksi halde dosya adresi acik kalir.
     * Site koku HtmlCacheCleaner ile ayni: html_cache_root, bossa backend-api'nin bir ust klasoru.
     *
     * @param array<int,mixed> $keys
     * @return bool dosyalarin kalmadigi biliniyorsa true
     */
    private function deleteExportCache(array $keys): bool
    {
        if ($keys === []) {
            return true;
        }
        $root = trim((string) ($this->app['html_cache_root'] ?? ''));
        $dir = ($root !== '' ? rtrim($root, '/\\') : dirname(__DIR__, 3)) . '/ical/cache';
        if (!is_dir($dir)) {
            return false;
        }
        $cleared = true;
        foreach ($keys as $key) {
            // Anahtar dosya adina girer: yalnizca harf / rakam (klasor disina cikilamaz).
            if (preg_match('/^[A-Za-z0-9]+$/D', trim((string) $key)) !== 1) {
                $cleared = false;
                continue;
            }
            $file = $dir . '/' . trim((string) $key) . '.ics';
            if (is_file($file) && !@unlink($file)) {
                $cleared = false;
            }
        }

        return $cleared;
    }

    /**
     * iCal etkinliklerini villanin dolu satirlarina (ical = 1, durum = 3) uygular (eski site: ical/icalSync.php).
     *
     * Eski betik her calismada tum ical satirlarini silip yeniden ekliyordu. Burada once iki hash karsilastirilir:
     * hedef (gelen etkinliklerden uretilen satirlar) ve mevcut (dolu'daki ical satirlari). Esitse hicbir sey yazilmaz;
     * degilse yalnizca fark uygulanir: olmayan tarih araliklari eklenir, kalkanlar silinir, basligi degisenler guncellenir.
     *
     * source_hash: worker'in gonderdigi etkinliklerin hash'i. Satirlar "start|end|summary" olarak gelen sirayla "\n" ile
     * birlestirilip SHA-256 alinir; gonderilen hash ile uyusmazsa istek reddedilir (iki taraf ayni veriyi hash'liyor mu).
     *
     * Tarih donusumu eski betikle aynidir: deger Europe/Istanbul yerel saati kabul edilip UTC gunune cevrilir,
     * "Gecelik olarak kapat" kapaliysa 1 gun eklenir (VALUE=DATE degerlerinde sonuc: iCal'deki gunun kendisi;
     * gecelik aciksa bir gun oncesi).
     *
     * @Post("apply")
     * @body id int required Emlak kimligi
     * @body events array required [{ start: "20250101" | "20250101T140000Z", end: ..., summary: string }]
     * @body hash string Etkinliklerin SHA-256 hash'i (gonderilirse dogrulanir)
     * @body dry_run bool true: farki hesaplar, yazmaz
     */
    public function apply(): void
    {
        $id = $this->homeId((int) $this->request->input('id', 0));
        $pdo = $this->db->pdo();
        $this->assertHome($pdo, $id);
        $this->assertNotKiralamaTakvimi($pdo, $id);

        if (!$this->columnExists($pdo, 'homes', 'ical') || !$this->columnExists($pdo, 'dolu', 'ical')) {
            throw new HttpException('Bu sitede homes.ical / dolu.ical kolonu yok; iCal kullanılamaz.', 'NOT_SUPPORTED', 422);
        }
        $hasGecelik = $this->columnExists($pdo, 'homes', 'ical_gecelik');
        $stmt = $pdo->prepare("SELECT ISNULL(CONVERT(nvarchar(max), ical), '') AS ical"
            . ($hasGecelik ? ', CASE WHEN ical_gecelik = 1 THEN 1 ELSE 0 END AS ical_gecelik' : ', 0 AS ical_gecelik')
            . ' FROM homes WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $home = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if (trim((string) ($home['ical'] ?? '')) === '') {
            throw new HttpException('Villanın iCal linki boş.', 'VALIDATION', 422);
        }
        $gecelik = (int) ($home['ical_gecelik'] ?? 0) === 1;
        $dryRun = filter_var($this->request->input('dry_run', false), FILTER_VALIDATE_BOOLEAN);

        $events = $this->request->input('events', null);
        if (!is_array($events)) {
            throw new HttpException('events dizisi gönderilmeli.', 'VALIDATION', 422);
        }
        if (count($events) > self::MAX_ICAL_EVENTS) {
            throw new HttpException('En fazla ' . self::MAX_ICAL_EVENTS . ' etkinlik gönderilebilir.', 'VALIDATION', 422);
        }

        // Gelen etkinliklerin hash'i (worker ile ayni kural).
        $sourceLines = [];
        foreach ($events as $index => $event) {
            if (!is_array($event)) {
                throw new HttpException('events[' . $index . '] nesne olmalı.', 'VALIDATION', 422);
            }
            $sourceLines[] = (string) ($event['start'] ?? '') . '|' . (string) ($event['end'] ?? '') . '|'
                . (string) ($event['summary'] ?? '');
        }
        $sourceHash = hash('sha256', implode("\n", $sourceLines));
        $sentHash = strtolower(trim((string) $this->request->input('hash', '')));
        if ($sentHash !== '' && !hash_equals($sourceHash, $sentHash)) {
            throw new HttpException('Etkinlik hash\'i uyuşmuyor.', 'HASH_MISMATCH', 422);
        }

        // Hedef satirlar: tarih|tarih2 anahtari, ayni aralik iki kez gelirse ilki kalir.
        $musteriLength = $this->doluMusteriLength($pdo);
        $target = [];
        $skipped = 0;
        foreach ($events as $event) {
            $start = $this->icalDay((string) ($event['start'] ?? ''), $gecelik);
            $end = $this->icalDay((string) ($event['end'] ?? ''), $gecelik);
            if ($start === null || $end === null || $end < $start) {
                $skipped++;
                continue;
            }
            $key = $start . '|' . $end;
            if (!isset($target[$key])) {
                $target[$key] = [
                    'tarih' => $start,
                    'tarih2' => $end,
                    'musteri' => $this->icalSummary((string) ($event['summary'] ?? ''), $musteriLength),
                ];
            }
        }

        $pdo->beginTransaction();
        try {
            // Ayni villaya ayni anda iki uygulama gelirse ikincisi birincinin bitmesini bekler.
            $stmt = $pdo->prepare(
                'SELECT id, CONVERT(char(10), tarih, 23) AS tarih, CONVERT(char(10), tarih2, 23) AS tarih2,'
                . " LTRIM(RTRIM(ISNULL(CONVERT(nvarchar(max), musteri), ''))) AS musteri"
                . ' FROM dbo.dolu WITH (UPDLOCK, HOLDLOCK) WHERE emlak = :id AND ical = 1 ORDER BY id'
            );
            $stmt->execute([':id' => $id]);
            $current = [];
            $deleteIds = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = $row['tarih'] . '|' . $row['tarih2'];
                if (isset($current[$key]) || !isset($target[$key])) {
                    $deleteIds[] = ['id' => (int) $row['id'], 'tarih' => $row['tarih'], 'tarih2' => $row['tarih2'],
                        'musteri' => (string) $row['musteri']];
                    continue;
                }
                $current[$key] = ['id' => (int) $row['id'], 'tarih' => $row['tarih'], 'tarih2' => $row['tarih2'],
                    'musteri' => (string) $row['musteri']];
            }

            $currentHash = $this->doluRowsHash(array_merge(array_values($current), $deleteIds));
            $targetHash = $this->doluRowsHash(array_values($target));

            $insert = [];
            $update = [];
            foreach ($target as $key => $row) {
                if (!isset($current[$key])) {
                    $insert[] = $row;
                } elseif ($current[$key]['musteri'] !== $row['musteri']) {
                    $update[] = ['id' => $current[$key]['id']] + $row;
                }
            }
            $changed = $currentHash !== $targetHash;

            if ($changed && !$dryRun) {
                $delete = $pdo->prepare('DELETE FROM dbo.dolu WHERE id = :id AND emlak = :emlak AND ical = 1');
                foreach ($deleteIds as $row) {
                    $delete->execute([':id' => $row['id'], ':emlak' => $id]);
                }
                $set = $pdo->prepare('UPDATE dbo.dolu SET musteri = :musteri WHERE id = :id AND emlak = :emlak AND ical = 1');
                foreach ($update as $row) {
                    $set->execute([':musteri' => $row['musteri'], ':id' => $row['id'], ':emlak' => $id]);
                }
                $hasCreatedOn = $this->columnExists($pdo, 'dolu', 'createdOn');
                $add = $pdo->prepare(
                    'INSERT INTO dbo.dolu (emlak, tarih, tarih2, musteri, durum, ical' . ($hasCreatedOn ? ', createdOn' : '')
                    . ') VALUES (:emlak, :tarih, :tarih2, :musteri, 3, 1' . ($hasCreatedOn ? ', GETDATE()' : '') . ')'
                );
                foreach ($insert as $row) {
                    $add->execute([':emlak' => $id, ':tarih' => $row['tarih'], ':tarih2' => $row['tarih2'],
                        ':musteri' => $row['musteri']]);
                }
            }
            // Eski betigin 6 saatlik zamanlayicisi bu villayi yeni guncellenmis saysin.
            if (!$dryRun && $this->columnExists($pdo, 'homes', 'ical_trigger_date')) {
                $pdo->prepare('UPDATE homes SET ical_trigger_date = GETDATE() WHERE id = :id')->execute([':id' => $id]);
            }
            $dryRun ? $pdo->rollBack() : $pdo->commit();
        } catch (HttpException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new HttpException('iCal tarihleri uygulanamadı: ' . $e->getMessage(), 'DB_UPDATE_FAILED', 500);
        }

        if ($changed && !$dryRun) {
            $this->markHtmlCacheHome($id);
        }

        $strip = function (array $rows): array {
            return array_map(function (array $row): array {
                return ['tarih' => $row['tarih'], 'tarih2' => $row['tarih2'], 'musteri' => $row['musteri']];
            }, $rows);
        };
        $this->response->success([
            'id' => $id,
            'dry_run' => $dryRun,
            'changed' => $changed,
            'gecelik' => $gecelik,
            'source_hash' => $sourceHash,
            'current_hash' => $currentHash,
            'target_hash' => $targetHash,
            'events' => count($events),
            'skipped' => $skipped,
            'inserted' => $changed ? $strip($insert) : [],
            'updated' => $changed ? $strip($update) : [],
            'deleted' => $changed ? $strip($deleteIds) : [],
        ]);
    }

    /**
     * iCal tarih degeri (YYYYMMDD veya YYYYMMDDTHHMMSS[Z]) -> dolu gunu (Y-m-d). Eski betik:
     * gmdate("Y-m-d", mktime(yerel)) + (gecelik ? 0 : 1) gun; sunucu saat dilimi Europe/Istanbul kabul edilir.
     */
    private function icalDay(string $value, bool $gecelik): ?string
    {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})Z?)?$/', trim($value), $m) !== 1) {
            return null;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] <= 1970) {
            return null;
        }
        $local = new \DateTime(
            sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4] ?? '00', $m[5] ?? '00', $m[6] ?? '00'),
            new \DateTimeZone('Europe/Istanbul')
        );
        $day = new \DateTime($local->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'), new \DateTimeZone('UTC'));
        if (!$gecelik) {
            $day->modify('+1 day');
        }

        return $day->format('Y-m-d');
    }

    /** Baslik: tek satir, bosluklar sadelesmis, dolu.musteri uzunluguna kirpilmis. */
    private function icalSummary(string $summary, int $length): string
    {
        $summary = trim(preg_replace('/\s+/u', ' ', $summary) ?? '');
        if ($length > 0) {
            $summary = function_exists('mb_substr') ? mb_substr($summary, 0, $length) : substr($summary, 0, $length);
        }

        return trim($summary);
    }

    /** dolu.musteri karakter uzunlugu; max / bilinmiyorsa 0 (kirpma yok). */
    private function doluMusteriLength(PDO $pdo): int
    {
        $stmt = $pdo->prepare(
            "SELECT CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo'"
            . " AND TABLE_NAME = 'dolu' AND COLUMN_NAME = 'musteri'"
        );
        $stmt->execute();
        $length = (int) $stmt->fetchColumn();

        return $length > 0 ? $length : 0;
    }

    /**
     * dolu satirlarinin sirasiz hash'i: "tarih|tarih2|musteri" satirlari siralanip "\n" ile birlestirilir.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    private function doluRowsHash(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = $row['tarih'] . '|' . $row['tarih2'] . '|' . $row['musteri'];
        }
        sort($lines, SORT_STRING);

        return hash('sha256', implode("\n", $lines));
    }

    /** dbo.IcalKeys'teki anahtar (birden fazlaysa en yenisi); tablo / kayit yoksa null. */
    private function accessKey(PDO $pdo, int $id, bool $lock = false): ?string
    {
        if (!$this->tableExists($pdo, 'IcalKeys')) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT TOP 1 AccessKey FROM dbo.IcalKeys' . ($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '')
            . ' WHERE HomeId = :id ORDER BY Id DESC');
        $stmt->execute([':id' => $id]);
        $key = trim((string) $stmt->fetchColumn());

        return $key !== '' ? $key : null;
    }

    private function tableExists(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = :t");
        $stmt->execute([':t' => $table]);

        return (int) $stmt->fetchColumn() > 0;
    }

    private function homeId(int $id): int
    {
        if ($id <= 0) {
            throw new HttpException('Lütfen geçerli bir emlak ID gönderin.', 'VALIDATION', 422);
        }

        return $id;
    }

    private function assertHome(PDO $pdo, int $id): void
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM homes WHERE id = :id');
        $stmt->execute([':id' => $id]);
        if ((int) $stmt->fetchColumn() === 0) {
            throw new HttpException('Emlak bulunamadı.', 'NOT_FOUND', 404);
        }
    }

    /** Eski panel: iCal formu yalnizca villa KiralamaTakvimi.CalendarHomes'ta yoksa gosterilir. */
    private function assertNotKiralamaTakvimi(PDO $pdo, int $id): void
    {
        if ($this->calendarEstateId($pdo, $id) !== null) {
            throw new HttpException(
                "Bu villa Kiralama Takvimi'ne bağlı; iCal Kiralama Takvimi üzerinden yönetilir.",
                'KIRALAMA_TAKVIMI_CONNECTED',
                409
            );
        }
    }

    private function calendarEstateId(PDO $pdo, int $id): ?int
    {
        try {
            if ($pdo->query("SELECT OBJECT_ID('KiralamaTakvimi.CalendarHomes', 'U')")->fetchColumn() === null) {
                return null;
            }
            $stmt = $pdo->prepare('SELECT TOP 1 EstateId FROM KiralamaTakvimi.CalendarHomes WHERE homesId = :id');
            $stmt->execute([':id' => $id]);
            $estateId = $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return null;
        }

        return $estateId !== false && (int) $estateId > 0 ? (int) $estateId : null;
    }

    /** Sitenin yayin adresi: Domain sabiti (ayarlar.domain), web. alt alan adi www. olarak. */
    private function siteDomain(): string
    {
        $domain = defined('Domain') ? rtrim(trim((string) constant('Domain')), '/') : '';

        return str_replace('web.', 'www.', $domain);
    }

    /**
     * Ice aktarma adresi: panelin adresi (config URL sabiti, or. https://web.ovillam.com/api) sonundaki /api atilarak.
     * URL tanimli degilse eski davranis: genel.domain, o da yoksa Domain sabiti.
     */
    private function syncDomain(PDO $pdo): string
    {
        $url = defined('URL') ? trim((string) constant('URL')) : '';
        if ($url !== '') {
            if (preg_match('#^https?://#i', $url) !== 1) {
                $url = 'https://' . $url;
            }
            $url = rtrim($url, '/');

            return preg_replace('#/api$#i', '', $url) ?? $url;
        }
        try {
            if ($this->columnExists($pdo, 'genel', 'domain')) {
                $domain = rtrim(trim((string) $pdo->query('SELECT TOP 1 domain FROM genel')->fetchColumn()), '/');
                if ($domain !== '') {
                    return preg_match('#^https?://#i', $domain) === 1 ? $domain : 'https://' . $domain;
                }
            }
        } catch (\Throwable $e) {
            // genel okunamazsa Domain sabitine dusulur
        }
        $site = $this->siteDomain();
        if ($site === '') {
            throw new HttpException('Site adresi bulunamadı (URL / genel.domain / Domain).', 'CONFIG', 500);
        }

        return $site;
    }

    private function columnExists(PDO $pdo, string $table, string $column): bool
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = :t AND COLUMN_NAME = :c"
        );
        $stmt->execute([':t' => $table, ':c' => $column]);

        return (int) $stmt->fetchColumn() > 0;
    }
}
