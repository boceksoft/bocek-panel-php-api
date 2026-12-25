<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\LegacySql;
use App\Support\Uploads;
use PDO;

/*
 * Resmi tatiller (simdilik sadece Villacınız). Tablo dbo.ResmiTatiller (bkz. villaciniz-resmi-tatiller/01-resmitatiller-kolonlar.sql).
 * Panel resmi gunleri, arifeyi ve metinleri girer; kopru plani sitede hesaplanir, burada tutulmaz.
 *   - Tarih1 / Tarih2 / Gun eski yil sayfasi (villaciniz-api Page::PublicHoliday) icin her kayitta yeniden hesaplanir:
 *     Tarih1 = arife (yoksa resmi baslangic, onceki hafta sonuyla), Tarih2 = resmi bitis + sonraki hafta sonu + 1 gun
 *     (donus gunu, haric), Gun = Tarih2 - Tarih1.
 *   - Sadece config public_holidays acikken calisir (varsayilan kapali; simdilik sadece Villacınız). Kapaliyken status ve
 *     liste enabled = false doner, diger uclar FEATURE_DISABLED verir.
 *   - Tablonun yeni kolonlari yoksa liste setupRequired = true doner, yazma uclari SETUP_REQUIRED verir.
 *   GET  /backend-api/public-holidays/status?site=1      { enabled } (panel menusu icin, DB'ye gitmez)
 *   GET  /backend-api/public-holidays?site=1&year=2027   liste (+ yillar, yil sayfalari)
 *   GET  /backend-api/public-holidays/detail?site=1&id=5
 *   POST /backend-api/public-holidays | update | delete
 *   POST /backend-api/public-holidays/copy-year { fromYear, toYear }  sabit tarihli tatilleri (Tur 1, 2) kopyalar
 *   POST /backend-api/public-holidays/image (multipart: id, image) | image/clear { id }
 */
final class PublicHolidaysController extends Controller
{
    use LegacySql;

    private const TABLE = 'ResmiTatiller';

    // 1 Yeni yil, 2 Ulusal bayram, 3 Dini bayram, 4 Okul tatili
    private const TYPES = [1, 2, 3, 4];

    // Her yil ayni gune denk gelenler (yil kopyalamada tasinir).
    private const FIXED_TYPES = [1, 2];

    private const NEW_COLUMNS = ['tur', 'resmibaslangic', 'resmibitis', 'arife', 'tamad', 'birlesengun', 'kisanot', 'slug', 'aktif', 'sira'];

    private const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /**
     * Modul bu sitede acik mi (config public_holidays). Panel menusu buna gore gosterir.
     *
     * @Get("status")
     */
    public function status(): void
    {
        $this->response->success(['enabled' => $this->enabled()]);
    }

    /**
     * Secilen yilin tatilleri, tatil olan yillar ve resmi tatil yil sayfalari.
     *
     * @Get
     * @query site int Site kimligi (varsayilan 1)
     * @query year int Yil (varsayilan icinde bulunulan yil)
     */
    public function index(): void
    {
        $year = $this->year($this->request->query('year', (int) date('Y')), 'Yil');
        if (!$this->enabled()) {
            $this->response->success(['enabled' => false, 'holidays' => [], 'years' => [], 'pages' => [], 'year' => $year,
                'setupRequired' => false, 'siteDomain' => '', 'imageBase' => '']);
            return;
        }
        $pdo = $this->db->pdo();
        if (!$this->isReady($pdo)) {
            $this->response->success(['enabled' => true, 'holidays' => [], 'years' => [], 'pages' => [], 'year' => $year, 'setupRequired' => true,
                'siteDomain' => $this->siteDomain($pdo), 'imageBase' => $this->imageBase()]);
            return;
        }
        $stmt = $pdo->prepare($this->selectSql() . ' WHERE YEAR(ISNULL(r.ResmiBaslangic, r.Tarih1)) = :year
            ORDER BY ISNULL(r.ResmiBaslangic, r.Tarih1), ISNULL(r.Sira, 0), r.id');
        $this->execute($stmt, ['year' => $year]);
        $holidays = array_map([$this, 'mapRow'], $stmt->fetchAll(PDO::FETCH_ASSOC));

        $years = array_map('intval', $pdo->query('SELECT DISTINCT YEAR(ISNULL(ResmiBaslangic, Tarih1)) AS y FROM dbo.ResmiTatiller
            WHERE ISNULL(ResmiBaslangic, Tarih1) IS NOT NULL ORDER BY y DESC')->fetchAll(PDO::FETCH_COLUMN));

        $this->response->success([
            'enabled' => true,
            'holidays' => $holidays,
            'years' => $years,
            'pages' => $this->yearPages($pdo),
            'year' => $year,
            'setupRequired' => false,
            'siteDomain' => $this->siteDomain($pdo),
            'imageBase' => $this->imageBase(),
        ]);
    }

    /**
     * @Get("detail")
     * @query site int Site kimligi (varsayilan 1)
     * @query id int Tatil kimligi
     */
    public function detail(): void
    {
        $id = $this->queryId('id');
        $pdo = $this->db->pdo();
        $this->requireReady($pdo);
        $this->response->success(['holiday' => $this->requireHoliday($pdo, $id)]);
    }

    /**
     * Tatil ekler.
     *
     * @Post
     * @body title string required Kisa ad (Baslik)
     * @body type int required 1 Yeni yil, 2 Ulusal, 3 Dini, 4 Okul tatili
     * @body officialStart string required Resmi baslangic (YYYY-MM-DD)
     * @body officialEnd string required Resmi bitis (YYYY-MM-DD, dahil)
     * @body halfDay string Arife (YYYY-MM-DD)
     */
    public function store(): void
    {
        $pdo = $this->db->pdo();
        $this->requireReady($pdo);
        $values = $this->values($this->request->json());
        $this->assertUniqueSlug($pdo, $values, 0);
        $id = $this->insertRow($pdo, self::TABLE, array_filter($values, function ($value) { return $value !== null; }));
        $this->markYearPages($pdo);
        $this->response->success(['message' => 'Tatil eklendi', 'id' => $id], 201);
    }

    /**
     * Tatili gunceller; form tum alanlari gonderir.
     *
     * @Post("update")
     * @body id int required Tatil kimligi
     */
    public function update(): void
    {
        $id = $this->bodyId('id');
        $pdo = $this->db->pdo();
        $this->requireReady($pdo);
        $this->requireHoliday($pdo, $id);
        $values = $this->values($this->request->json());
        $this->assertUniqueSlug($pdo, $values, $id);
        $this->updateRow($pdo, $id, $values);
        $this->markYearPages($pdo);
        $this->response->success(['message' => 'Tatil guncellendi']);
    }

    /**
     * Tatili siler (eski panel gibi kalici). Gorsel dosyasi uploads/ klasorunde kalir.
     *
     * @Post("delete")
     * @body id int required Tatil kimligi
     */
    public function delete(): void
    {
        $id = $this->bodyId('id');
        $pdo = $this->db->pdo();
        $this->requireReady($pdo);
        $this->requireHoliday($pdo, $id);
        $this->execute($pdo->prepare('DELETE FROM dbo.ResmiTatiller WHERE id = :id'), ['id' => $id]);
        $this->markYearPages($pdo);
        $this->response->success(['message' => 'Tatil silindi']);
    }

    /**
     * Sabit tarihli tatilleri (yeni yil, ulusal bayramlar) bir yildan digerine ayni gun/ay ile kopyalar.
     * Hedef yilda ayni slug'li kayit varsa atlanir. Dini bayramlar ve okul tatilleri kopyalanmaz.
     *
     * @Post("copy-year")
     * @body fromYear int required Kaynak yil
     * @body toYear int required Hedef yil
     */
    public function copyYear(): void
    {
        $from = $this->year($this->request->input('fromYear'), 'Kaynak yil');
        $to = $this->year($this->request->input('toYear'), 'Hedef yil');
        if ($from === $to) throw new HttpException('Kaynak ve hedef yil ayni olamaz.', 'VALIDATION', 422);
        $pdo = $this->db->pdo();
        $this->requireReady($pdo);

        $stmt = $pdo->prepare($this->selectSql() . ' WHERE YEAR(r.ResmiBaslangic) = :year AND r.Tur IN (' . implode(', ', self::FIXED_TYPES) . ')
            ORDER BY r.ResmiBaslangic, r.id');
        $this->execute($stmt, ['year' => $from]);
        $sources = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($sources === []) {
            throw new HttpException($from . ' yilinda kopyalanacak sabit tarihli tatil yok.', 'NOT_FOUND', 404);
        }

        $existing = $pdo->prepare('SELECT LOWER(Slug) FROM dbo.ResmiTatiller WHERE YEAR(ISNULL(ResmiBaslangic, Tarih1)) = :year AND Slug IS NOT NULL');
        $this->execute($existing, ['year' => $to]);
        $taken = array_flip(array_map('strval', $existing->fetchAll(PDO::FETCH_COLUMN)));

        $copied = 0;
        $skipped = 0;
        $pdo->beginTransaction();
        try {
            foreach ($sources as $row) {
                $slug = strtolower(trim((string) $row['Slug']));
                if ($slug !== '' && isset($taken[$slug])) {
                    $skipped++;
                    continue;
                }
                $values = [
                    'Baslik' => (string) $row['Baslik'],
                    'Tur' => (int) $row['Tur'],
                    'ResmiBaslangic' => $this->shiftYear((string) $row['ResmiBaslangic'], $to),
                    'ResmiBitis' => $this->shiftYear((string) $row['ResmiBitis'], $to),
                    'Arife' => $row['Arife'] !== null ? $this->shiftYear((string) $row['Arife'], $to) : null,
                    'TamAd' => $row['TamAd'],
                    'BirlesenGun' => $row['BirlesenGun'],
                    // Kisa not gun adina gore yazildigi icin (orn. "Cuma'ya denk geliyor") kopyalanmaz.
                    'KisaNot' => null,
                    'Aciklama' => $row['Aciklama'],
                    'Resim' => $row['Resim'],
                    'Slug' => $slug !== '' ? $slug : null,
                    'Aktif' => 1,
                    'Sira' => $row['Sira'] !== null ? (int) $row['Sira'] : null,
                ];
                $values += $this->window($values['ResmiBaslangic'], $values['ResmiBitis'], $values['Arife']);
                $this->insertRow($pdo, self::TABLE, array_filter($values, function ($value) { return $value !== null; }));
                if ($slug !== '') $taken[$slug] = true;
                $copied++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $this->markYearPages($pdo);
        $this->response->success(['message' => $copied . ' tatil kopyalandi', 'copied' => $copied, 'skipped' => $skipped]);
    }

    /**
     * Gorsel yukler (multipart: id, image). Eski dosya klasorde kalir.
     *
     * @Post("image")
     */
    public function uploadImage(): void
    {
        $id = $this->bodyId('id');
        $pdo = $this->db->pdo();
        $this->requireReady($pdo);
        $this->requireHoliday($pdo, $id);
        $filename = Uploads::storeImage('image', self::IMAGE_TYPES);
        try {
            $this->execute($pdo->prepare('UPDATE dbo.ResmiTatiller SET Resim = :filename WHERE id = :id'), ['filename' => $filename, 'id' => $id]);
        } catch (\Throwable $e) {
            @unlink(Uploads::dir() . DIRECTORY_SEPARATOR . $filename);
            throw $e;
        }
        $this->markYearPages($pdo);
        $this->response->success(['fileName' => $filename, 'url' => $this->imageBase() . rawurlencode($filename)], 201);
    }

    /**
     * Gorsel kolonunu bosaltir; dosya uploads/ klasorunde kalir.
     *
     * @Post("image/clear")
     */
    public function clearImage(): void
    {
        $id = $this->bodyId('id');
        $pdo = $this->db->pdo();
        $this->requireReady($pdo);
        $this->requireHoliday($pdo, $id);
        $this->execute($pdo->prepare('UPDATE dbo.ResmiTatiller SET Resim = NULL WHERE id = :id'), ['id' => $id]);
        $this->markYearPages($pdo);
        $this->response->success(['message' => 'Gorsel kaldirildi']);
    }

    // ---------------------------------------------------------------------------------------------------------------

    private function isReady(PDO $pdo): bool
    {
        $columns = $this->tableColumns($pdo, self::TABLE);
        return $columns !== [] && array_diff(self::NEW_COLUMNS, $columns) === [];
    }

    private function enabled(): bool
    {
        return !empty($this->app['public_holidays']);
    }

    private function requireReady(PDO $pdo): void
    {
        if (!$this->enabled()) {
            throw new HttpException('Resmi tatiller modulu kapali (Villa Kiralama > Config > public_holidays).', 'FEATURE_DISABLED', 403);
        }
        if (!$this->isReady($pdo)) {
            throw new HttpException('Resmi tatil tablosu guncel degil; kurulum SQL\'ini calistirin.', 'SETUP_REQUIRED', 409);
        }
    }

    private function selectSql(): string
    {
        return 'SELECT r.id, r.Baslik, r.Resim, r.Aciklama, r.Gun, r.Tur, r.TamAd, r.BirlesenGun, r.KisaNot, r.Slug, r.Aktif, r.Sira,
                CONVERT(varchar(10), r.Tarih1, 120) AS Tarih1, CONVERT(varchar(10), r.Tarih2, 120) AS Tarih2,
                CONVERT(varchar(10), r.ResmiBaslangic, 120) AS ResmiBaslangic, CONVERT(varchar(10), r.ResmiBitis, 120) AS ResmiBitis,
                CONVERT(varchar(10), r.Arife, 120) AS Arife
            FROM dbo.ResmiTatiller r';
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function mapRow(array $row): array
    {
        $image = trim((string) $row['Resim']);
        return [
            'id' => (int) $row['id'],
            'title' => trim((string) $row['Baslik']),
            'fullName' => $this->nullableText($row['TamAd']),
            'type' => $row['Tur'] !== null ? (int) $row['Tur'] : null,
            'officialStart' => $row['ResmiBaslangic'],
            'officialEnd' => $row['ResmiBitis'],
            'halfDay' => $row['Arife'],
            'mergedWith' => $this->nullableText($row['BirlesenGun']),
            'note' => $this->nullableText($row['KisaNot']),
            'description' => $this->nullableText($row['Aciklama']),
            'slug' => $this->nullableText($row['Slug']),
            'active' => $row['Aktif'] === null || (int) $row['Aktif'] === 1,
            'sort' => $row['Sira'] !== null ? (int) $row['Sira'] : null,
            'image' => $image !== '' ? $image : null,
            'imageUrl' => $image !== '' ? $this->imageBase() . rawurlencode($image) : null,
            // Eski yil sayfasinin kullandigi pencere (Tarih2 donus gunu, haric).
            'windowStart' => $row['Tarih1'],
            'windowEnd' => $row['Tarih2'],
            'days' => $row['Gun'] !== null ? (int) $row['Gun'] : null,
        ];
    }

    /** @return array<string,mixed> */
    private function requireHoliday(PDO $pdo, int $id): array
    {
        $stmt = $pdo->prepare($this->selectSql() . ' WHERE r.id = :id');
        $this->execute($stmt, ['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new HttpException('Tatil bulunamadi.', 'NOT_FOUND', 404);
        return $this->mapRow($row);
    }

    /**
     * Formdan gelen alanlar -> dbo.ResmiTatiller kolonlari (+ hesaplanan Tarih1 / Tarih2 / Gun).
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function values(array $input): array
    {
        $title = $this->text($input['title'] ?? null, 200, 'Tatil adi');
        if ($title === null) throw new HttpException('Tatil adi gereklidir.', 'VALIDATION', 422);

        $type = filter_var($input['type'] ?? null, FILTER_VALIDATE_INT);
        if (!in_array($type, self::TYPES, true)) throw new HttpException('Tatil turunu secin.', 'VALIDATION', 422);

        $start = $this->date($input['officialStart'] ?? null, 'Baslangic tarihi');
        $end = $this->date($input['officialEnd'] ?? null, 'Bitis tarihi');
        if ($start === null || $end === null) throw new HttpException('Baslangic ve bitis tarihleri gereklidir.', 'VALIDATION', 422);
        if ($end < $start) throw new HttpException('Bitis tarihi baslangictan once olamaz.', 'VALIDATION', 422);
        if ((new \DateTime($start))->diff(new \DateTime($end))->days > 60) {
            throw new HttpException('Tatil 60 gunden uzun olamaz.', 'VALIDATION', 422);
        }

        $halfDay = $this->date($input['halfDay'] ?? null, 'Arife tarihi');
        if ($halfDay !== null && $halfDay >= $start) throw new HttpException('Arife, tatilin ilk gununden once olmalidir.', 'VALIDATION', 422);
        if ($halfDay !== null && (new \DateTime($halfDay))->diff(new \DateTime($start))->days > 1) {
            throw new HttpException('Arife, tatilin bir onceki gunu olmalidir.', 'VALIDATION', 422);
        }

        $slugInput = is_string($input['slug'] ?? null) ? trim($input['slug']) : '';
        $slug = $this->slug($slugInput !== '' ? $slugInput : $title);
        if ($slug === '') throw new HttpException('Gecerli bir link (slug) girin.', 'VALIDATION', 422);

        $sort = $input['sort'] ?? null;
        if ($sort !== null && $sort !== '') {
            $sort = filter_var($sort, FILTER_VALIDATE_INT);
            if ($sort === false || $sort < 0 || $sort > 9999) throw new HttpException('Sira 0-9999 arasinda olmalidir.', 'VALIDATION', 422);
        } else {
            $sort = null;
        }

        $values = [
            'Baslik' => $title,
            'Tur' => $type,
            'ResmiBaslangic' => $start,
            'ResmiBitis' => $end,
            'Arife' => $halfDay,
            'TamAd' => $this->text($input['fullName'] ?? null, 200, 'Tam ad'),
            'BirlesenGun' => $this->text($input['mergedWith'] ?? null, 200, 'Birlesen gun'),
            'KisaNot' => $this->text($input['note'] ?? null, 300, 'Kisa not'),
            'Aciklama' => $this->text($input['description'] ?? null, 4000, 'Aciklama'),
            'Slug' => $slug,
            'Aktif' => array_key_exists('active', $input) && ($input['active'] === false || $input['active'] === 0 || $input['active'] === '0') ? 0 : 1,
            'Sira' => $sort,
        ];
        return $values + $this->window($start, $end, $halfDay);
    }

    /**
     * Eski yil sayfasinin penceresi: Tarih1 = arife (yoksa resmi baslangic, hemen onceki hafta sonu gunleriyle),
     * Tarih2 = resmi bitis + hemen sonraki hafta sonu gunleri + 1 (donus gunu), Gun = aradaki gun sayisi.
     *
     * @return array{Tarih1:string,Tarih2:string,Gun:int}
     */
    private function window(string $start, string $end, ?string $halfDay): array
    {
        $first = new \DateTime($halfDay ?? $start);
        if ($halfDay === null) {
            while (true) {
                $previous = (clone $first)->modify('-1 day');
                if ((int) $previous->format('N') < 6) break;
                $first = $previous;
            }
        }
        $last = new \DateTime($end);
        while (true) {
            $next = (clone $last)->modify('+1 day');
            if ((int) $next->format('N') < 6) break;
            $last = $next;
        }
        $return = (clone $last)->modify('+1 day');
        return ['Tarih1' => $first->format('Y-m-d'), 'Tarih2' => $return->format('Y-m-d'), 'Gun' => (int) $first->diff($return)->days];
    }

    /** @param array<string,mixed> $values */
    private function assertUniqueSlug(PDO $pdo, array $values, int $exceptId): void
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM dbo.ResmiTatiller WHERE LOWER(Slug) = LOWER(:slug)
            AND YEAR(ISNULL(ResmiBaslangic, Tarih1)) = :year AND id <> :id');
        $this->execute($stmt, ['slug' => $values['Slug'], 'year' => (int) substr((string) $values['ResmiBaslangic'], 0, 4), 'id' => $exceptId]);
        if ((int) $stmt->fetchColumn() > 0) throw new HttpException('Bu yilda ayni linke (slug) sahip bir tatil zaten var.', 'DUPLICATE_SLUG', 409);
    }

    /** @param array<string,mixed> $values kolon => deger (null yazilir) */
    private function updateRow(PDO $pdo, int $id, array $values): void
    {
        $sets = [];
        $params = ['id' => $id];
        $index = 0;
        foreach ($values as $column => $value) {
            if ($value === null) {
                $sets[] = '[' . $column . '] = NULL';
                continue;
            }
            $key = 'p' . $index++;
            $sets[] = '[' . $column . '] = :' . $key;
            $params[$key] = $value;
        }
        $this->execute($pdo->prepare('UPDATE dbo.ResmiTatiller SET ' . implode(', ', $sets) . ' WHERE id = :id'), $params);
    }

    /**
     * Sitedeki resmi tatil yil sayfalari (Routing.RoutingTypeId = 'PublicHoliday'), orn. 2027-resmi-tatilleri; url = sayfalar.url.
     *
     * @return array<int,array{id:int,title:string,url:string,active:bool}>
     */
    private function yearPages(PDO $pdo): array
    {
        try {
            // Adres CMS'teki sayfa url'si (sayfalar.url); ayni sayfanin birden fazla Routing kaydi olabilir, tek satir doner.
            $stmt = $pdo->prepare("SELECT DISTINCT s.id, s.baslik, s.url, s.aktif FROM dbo.Routing r
                INNER JOIN dbo.[" . $this->pageTable($pdo) . "] s ON s.id = r.EntityId
                WHERE r.RoutingTypeId = 'PublicHoliday' AND r.Site = :site
                ORDER BY s.url DESC");
            $this->execute($stmt, ['site' => $this->siteId()]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }
        return array_map(function (array $row) {
            return [
                'id' => (int) $row['id'],
                'title' => trim((string) $row['baslik']),
                'url' => trim((string) $row['url'], " /"),
                'active' => (int) $row['aktif'] === 1,
            ];
        }, $rows);
    }

    // Tatil degisince yil sayfalarinin Astro cache'i yenilenir (astro_cache ayari yoksa etkisiz).
    private function markYearPages(PDO $pdo): void
    {
        foreach ($this->yearPages($pdo) as $page) {
            if ($page['url'] !== '') $this->markAstroContent('page', $page['url']);
        }
    }

    private function pageTable(PDO $pdo): string
    {
        return 'sayfalar' . $this->siteSuffix($pdo);
    }

    /** @param mixed $value */
    private function year($value, string $label): int
    {
        $year = filter_var($value, FILTER_VALIDATE_INT);
        if ($year === false || $year < 2000 || $year > 2100) throw new HttpException($label . ' gecersiz.', 'VALIDATION', 422);
        return $year;
    }

    private function shiftYear(string $date, int $year): string
    {
        return sprintf('%04d', $year) . substr($date, 4, 6);
    }

    /** @param mixed $value */
    private function date($value, string $label): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) return null;
        $text = is_string($value) ? substr(trim($value), 0, 10) : '';
        foreach (['Y-m-d', 'd.m.Y'] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, $text);
            if ($date !== false && $date->format($format) === $text) return $date->format('Y-m-d');
        }
        throw new HttpException($label . ' gecersiz.', 'VALIDATION', 422);
    }

    /** @param mixed $value */
    private function text($value, int $max, string $label): ?string
    {
        if ($value === null) return null;
        if (!is_string($value)) throw new HttpException($label . ' gecersiz.', 'VALIDATION', 422);
        $value = trim($value);
        if (mb_strlen($value, 'UTF-8') > $max) throw new HttpException($label . ' en fazla ' . $max . ' karakter olabilir.', 'VALIDATION', 422);
        return $value !== '' ? $value : null;
    }

    /** @param mixed $value */
    private function nullableText($value): ?string
    {
        $value = trim((string) $value);
        return $value !== '' ? $value : null;
    }

    // CampaignsController::slug ile ayni: Turkce harfler ascii, digerleri "-".
    private function slug(string $value): string
    {
        $value = strtr($value, [
            'Ç' => 'c', 'Ğ' => 'g', 'İ' => 'i', 'I' => 'i', 'Ö' => 'o', 'Ş' => 's', 'Ü' => 'u',
            'ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u',
        ]);
        $value = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($value)), '-');
        return substr($value, 0, 100);
    }

    private function siteDomain(PDO $pdo): string
    {
        try {
            $row = $pdo->query('SELECT TOP 1 domain FROM dbo.genel')->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return '';
        }
        $domain = is_array($row) ? rtrim(trim((string) ($row['domain'] ?? '')), '/') : '';
        if ($domain !== '' && preg_match('#^https?://#i', $domain) !== 1) $domain = 'https://' . $domain;
        return $domain;
    }
}
