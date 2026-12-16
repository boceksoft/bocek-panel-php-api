<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\LegacySql;
use App\Support\PromotionCodeHomes;
use App\Support\Uploads;
use PDO;

/*
 * Kampanyalar (simdilik sadece Villacınız). Tablo dbo.campaigns (bkz. villaciniz-kampanya/01-campaigns-tablosu.sql).
 * Kampanya = promosyon kodu + kosullar + CMS sayfasi + bannerlar. Kampanyaya kod girmeden katilinmaz:
 *   - Kod, indirim (value / isPrice), gecerlilik tarihi ve stok dbo.promotionCodes satirinda durur; kampanya kaydi bu
 *     satiri olusturur / gunceller. Villa secimi dbo.promotionCodeHomes (bos = tum villalar).
 *   - Konaklama tarihi, gece ve fiyat araligi, indirimi karsilayan (1 Acenta, 3 Villa sahibi), durum, yayin zamani,
 *     bannerlar ve metinler dbo.campaigns'te. Site (villaciniz-api PromotionCode::Find) bunlari fiyat hesabinda uygular.
 *   - Kampanya sayfasi sayfalar{dbtable} satiridir (ust sayfa varsayilan genel.kampanyalarID); url = kampanyaya ozel link.
 *   GET  /backend-api/campaigns?site=1              liste
 *   GET  /backend-api/campaigns/options?site=1      villa (bolge, kategori), bolge, kategori ve ust sayfa secenekleri
 *   GET  /backend-api/campaigns/detail?site=1&id=5
 *   POST /backend-api/campaigns | update | delete
 *   POST /backend-api/campaigns/banner (multipart: id, field, image) | banner/clear { id, field }
 * Silme: kampanya isDeleted = 1, kodun stogu 0 (kod artik kullanilamaz, rezervasyon gecmisi korunur), sayfa pasif.
 */
final class CampaignsController extends Controller
{
    use LegacySql;

    private const TABLE = 'campaigns';

    // Panel promosyon kodu ekraniyla ayni sinir; kod sitede elle yazilir.
    private const MAX_CODE_LENGTH = 20;

    private const BANNER_FIELDS = ['campaignBanner', 'listBanner', 'detailBanner'];

    private const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const STATUS_DRAFT = 0;
    private const STATUS_PASSIVE = 1;
    private const STATUS_LIVE = 2;

    // Kampanya sayfasinda yazilabilen sayfalar{dbtable} kolonlari (sadece tabloda olanlar yazilir).
    private const PAGE_FIELDS = [
        'baslik' => 'string', 'kisa_baslik' => 'string', 'cat' => 'int', 'siralama' => 'int', 'kisa_icerik' => 'string',
        'icerik' => 'string', 'title' => 'string', 'description' => 'string', 'keywords' => 'string',
    ];

    /**
     * Kampanya listesi (silinmisler haric).
     *
     * @Get
     * @query site int Site kimligi (varsayilan 1)
     */
    public function index(): void
    {
        $pdo = $this->db->pdo();
        if (!$this->tableExists($pdo)) {
            $this->response->success(['campaigns' => [], 'setupRequired' => true]);
            return;
        }
        $pageTable = $this->pageTable($pdo);
        $rows = $pdo->query("SELECT c.id, c.name, c.status, c.discountPayer, c.slug, c.pageId,
                CONVERT(varchar(16), c.publishAt, 120) AS publishAt,
                CONVERT(varchar(10), c.stayStartDate, 120) AS stayStartDate, CONVERT(varchar(10), c.stayEndDate, 120) AS stayEndDate,
                p.id AS promotionCodeId, p.code, p.value, p.isPrice, p.stock,
                CONVERT(varchar(10), p.startDate, 120) AS startDate, CONVERT(varchar(10), p.endDate, 120) AS endDate,
                CASE WHEN c.status = 2 AND (c.publishAt IS NULL OR c.publishAt <= GETDATE()) THEN 1 ELSE 0 END AS isLive,
                CASE WHEN GETDATE() BETWEEN p.startDate AND p.endDate THEN 1 ELSE 0 END AS inValidity,
                ISNULL(u.usedCount, 0) AS usedCount,
                (SELECT COUNT(*) FROM dbo." . PromotionCodeHomes::TABLE . " ph WHERE ph.promotionCodeId = p.id) AS homeCount,
                pg.url AS pageUrl
            FROM dbo.campaigns c
            INNER JOIN dbo.promotionCodes p ON p.id = c.promotionCodeId
            LEFT JOIN dbo.[" . $pageTable . "] pg ON pg.id = c.pageId
            OUTER APPLY (SELECT SUM(CASE WHEN k.kayit_durum = 3 THEN 1 ELSE 0 END) AS usedCount
                         FROM dbo.kayitlar k WHERE k.promotionCode = p.code) u
            WHERE c.isDeleted = 0
            ORDER BY c.id DESC")->fetchAll(PDO::FETCH_ASSOC);

        $campaigns = array_map(function (array $row) {
            return [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'status' => (int) $row['status'],
                'isLive' => (int) $row['isLive'] === 1,
                'inValidity' => (int) $row['inValidity'] === 1,
                'publishAt' => $row['publishAt'],
                'discountPayer' => (int) $row['discountPayer'],
                'code' => trim((string) $row['code']),
                'value' => (float) $row['value'],
                'isPrice' => !empty($row['isPrice']),
                'startDate' => (string) $row['startDate'],
                'endDate' => (string) $row['endDate'],
                'stayStartDate' => $row['stayStartDate'],
                'stayEndDate' => $row['stayEndDate'],
                'stock' => (int) $row['stock'],
                'usedCount' => (int) $row['usedCount'],
                'homeCount' => (int) $row['homeCount'],
                'slug' => $row['slug'],
                'pageId' => $row['pageId'] !== null ? (int) $row['pageId'] : null,
                'pageUrl' => $row['pageUrl'] !== null ? trim((string) $row['pageUrl']) : null,
            ];
        }, $rows);

        $this->response->success(['campaigns' => $campaigns, 'siteDomain' => $this->siteDomain($pdo), 'setupRequired' => false]);
    }

    /**
     * Form secenekleri: villalar (bolge zinciri ve kategorileriyle), bolgeler, kategoriler, ust sayfa secenekleri.
     *
     * @Get("options")
     * @query site int Site kimligi (varsayilan 1)
     */
    public function options(): void
    {
        $pdo = $this->db->pdo();
        $suffix = $this->siteSuffix($pdo);
        $homeColumns = $this->tableColumns($pdo, 'homes');
        $active = in_array('aktif' . strtolower($suffix), $homeColumns, true) ? 'h.aktif' . $suffix : (in_array('aktif', $homeColumns, true) ? 'h.aktif' : '1');
        $kategori = in_array('kategori', $homeColumns, true) ? 'h.kategori' : "''";
        $code = in_array('evkodu', $homeColumns, true) ? 'h.evkodu' : "''";
        $rows = $pdo->query('SELECT h.id, ' . $this->homeTitleSql('h', 'h.baslik') . ' AS title, ' . $code . ' AS code, '
            . $active . ' AS active, h.emlak_tipi, ' . $kategori . ' AS kategori,
                d0.id AS d0, d0.baslik AS d0Name, d1.id AS d1, d1.baslik AS d1Name, d2.id AS d2, d3.id AS d3
            FROM dbo.homes h
            LEFT JOIN dbo.destinations d0 ON d0.id = h.emlak_bolgesi
            LEFT JOIN dbo.destinations d1 ON d1.id = d0.cat
            LEFT JOIN dbo.destinations d2 ON d2.id = d1.cat
            LEFT JOIN dbo.destinations d3 ON d3.id = d2.cat
            WHERE ' . $this->homesNotDeletedSql($pdo, 'h') . '
            ORDER BY ' . (in_array('evkodu', $homeColumns, true) ? 'h.evkodu, ' : '') . 'h.id')->fetchAll(PDO::FETCH_ASSOC);

        $regions = [];
        $homes = [];
        foreach ($rows as $row) {
            $regionIds = [];
            foreach (['d0', 'd1', 'd2', 'd3'] as $level) {
                if (!empty($row[$level])) $regionIds[] = (int) $row[$level];
            }
            // Bolge secenekleri: villanin bagli oldugu ust bolge (d1, orn. Kas) ve kendi bolgesi (d0, orn. Kalkan).
            foreach (['d1', 'd0'] as $level) {
                if (!empty($row[$level]) && !isset($regions[(int) $row[$level]])) {
                    $regions[(int) $row[$level]] = ['id' => (int) $row[$level], 'name' => trim((string) $row[$level . 'Name']), 'level' => $level === 'd1' ? 1 : 0];
                }
            }
            $categoryIds = [];
            if (!empty($row['emlak_tipi'])) $categoryIds[] = (int) $row['emlak_tipi'];
            foreach (explode(',', (string) $row['kategori']) as $categoryId) {
                $categoryId = (int) trim($categoryId);
                if ($categoryId > 0) $categoryIds[] = $categoryId;
            }
            $homes[] = [
                'id' => (int) $row['id'],
                'title' => trim((string) $row['title']),
                'code' => trim((string) $row['code']),
                'active' => (int) $row['active'] === 1,
                'region' => trim(implode(' / ', array_filter([trim((string) $row['d1Name']), trim((string) $row['d0Name'])]))),
                'regionIds' => $regionIds,
                'categoryIds' => array_values(array_unique($categoryIds)),
            ];
        }
        $regions = array_values($regions);
        usort($regions, function (array $a, array $b) {
            return [$b['level'], $a['name']] <=> [$a['level'], $b['name']];
        });

        $titleColumn = in_array('baslik' . strtolower($suffix), $this->tableColumns($pdo, 'tip'), true) ? 'baslik' . $suffix : 'baslik';
        $categories = array_map(function (array $row) {
            return ['id' => (int) $row['id'], 'name' => trim((string) $row['name'])];
        }, $pdo->query('SELECT id, [' . $titleColumn . '] AS name FROM dbo.tip WHERE ISNULL(aktif, 0) = 1 ORDER BY siralama, id')->fetchAll(PDO::FETCH_ASSOC));

        $pageTable = $this->pageTable($pdo);
        $pagePresent = $this->tableColumns($pdo, $pageTable);
        $pages = array_map(function (array $row) {
            return ['id' => (int) $row['id'], 'baslik' => trim((string) $row['baslik']), 'cat' => (int) $row['cat']];
        }, $pdo->query('SELECT id, baslik, cat FROM dbo.[' . $pageTable . '] WHERE ' . $this->pageScope($pagePresent) . ' ORDER BY siralama, id')->fetchAll(PDO::FETCH_ASSOC));

        $this->response->success([
            'homes' => $homes,
            'regions' => $regions,
            'categories' => $categories,
            'pages' => $pages,
            'kampanyalarId' => $this->kampanyalarId($pdo),
            'siteDomain' => $this->siteDomain($pdo),
            'imageBase' => $this->imageBase(),
        ]);
    }

    /**
     * @Get("detail")
     * @query site int Site kimligi (varsayilan 1)
     * @query id int Kampanya kimligi
     */
    public function detail(): void
    {
        $id = $this->queryId('id');
        $pdo = $this->db->pdo();
        $this->requireTable($pdo);
        $campaign = $this->requireCampaign($pdo, $id);
        $pageTable = $this->pageTable($pdo);
        $page = null;
        if ($campaign['pageId'] !== null) {
            $columns = array_values(array_intersect(array_keys(self::PAGE_FIELDS), $this->tableColumns($pdo, $pageTable)));
            $stmt = $pdo->prepare('SELECT id, url, aktif, [' . implode('], [', $columns) . '] FROM dbo.[' . $pageTable . '] WHERE id = :id');
            $this->execute($stmt, ['id' => $campaign['pageId']]);
            $page = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $homeIds = PromotionCodeHomes::tableExists($pdo) ? (PromotionCodeHomes::all($pdo)[$campaign['promotionCodeId']] ?? []) : [];
        $base = $this->imageBase();
        $banners = [];
        foreach (self::BANNER_FIELDS as $field) {
            $banners[$field] = $campaign[$field] !== null && $campaign[$field] !== '' ? $base . rawurlencode((string) $campaign[$field]) : null;
        }
        $this->response->success(['campaign' => $campaign, 'homeIds' => $homeIds, 'page' => $page, 'bannerUrls' => $banners]);
    }

    /**
     * Kampanyayi kodu, villa listesi ve sayfasiyla birlikte ekler.
     *
     * @Post
     * @body name string required Kampanya ismi
     * @body code string required Promosyon kodu
     */
    public function store(): void
    {
        $input = $this->request->json();
        $pdo = $this->db->pdo();
        $this->requireTable($pdo);
        $values = $this->campaignValues($input, null);
        $code = $this->codeValues($pdo, $input, null);
        $homeIds = $this->homeIds($pdo, $input);
        $pageTable = $this->pageTable($pdo);

        $pdo->beginTransaction();
        try {
            $this->assertUniqueCode($pdo, $code['code'], 0);
            $codeId = $this->insertRow($pdo, 'promotionCodes', $code);
            PromotionCodeHomes::replace($pdo, $codeId, $homeIds);
            $values['promotionCodeId'] = $codeId;
            $pageId = $this->savePage($pdo, $pageTable, null, $input, $values, $code['code']);
            if ($pageId !== null) $values['pageId'] = $pageId;
            $id = $this->insertRow($pdo, self::TABLE, array_filter($values, function ($value) { return $value !== null; }));
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        if (isset($pageId) && $pageId !== null) $this->markAstroContentById($pdo, 'page', 'dbo.[' . $pageTable . ']', $pageId);
        $this->response->success(['message' => 'Kampanya eklendi', 'id' => $id], 201);
    }

    /**
     * Kampanyayi gunceller; form tum alanlari gonderir (homeIds gonderilmezse villalara dokunulmaz).
     *
     * @Post("update")
     * @body id int required Kampanya kimligi
     */
    public function update(): void
    {
        $id = $this->bodyId('id');
        $input = $this->request->json();
        $pdo = $this->db->pdo();
        $this->requireTable($pdo);
        $pageTable = $this->pageTable($pdo);

        $pdo->beginTransaction();
        try {
            $current = $this->requireCampaign($pdo, $id, true);
            $values = $this->campaignValues($input, $current);
            $code = $this->codeValues($pdo, $input, $current);
            if ($code['code'] !== $current['code']) {
                if ($this->usedCount($pdo, $current['code']) > 0) {
                    throw new HttpException('Bu kod rezervasyonlarda kullanildigi icin degistirilemez.', 'CODE_IN_USE', 409);
                }
                $this->assertUniqueCode($pdo, $code['code'], $current['promotionCodeId']);
            }
            $this->updateRow($pdo, 'promotionCodes', $current['promotionCodeId'], $code);
            if (array_key_exists('homeIds', $input) && $input['homeIds'] !== null) {
                PromotionCodeHomes::replace($pdo, $current['promotionCodeId'], $this->homeIds($pdo, $input));
            }
            $pageId = $this->savePage($pdo, $pageTable, $current['pageId'], $input, $values, $code['code']);
            $values['pageId'] = $pageId;
            $this->updateRow($pdo, self::TABLE, $id, $values, ['updatedAt' => 'GETDATE()']);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        if ($pageId !== null) $this->markAstroContentById($pdo, 'page', 'dbo.[' . $pageTable . ']', $pageId);
        $this->response->success(['message' => 'Kampanya guncellendi']);
    }

    /**
     * Kampanyayi kaldirir: isDeleted = 1, kodun stogu 0, sayfa pasif. Rezervasyonlardaki kod ve kampanya kimligi korunur.
     *
     * @Post("delete")
     * @body id int required Kampanya kimligi
     */
    public function delete(): void
    {
        $id = $this->bodyId('id');
        $pdo = $this->db->pdo();
        $this->requireTable($pdo);
        $pageTable = $this->pageTable($pdo);
        $pdo->beginTransaction();
        try {
            $current = $this->requireCampaign($pdo, $id, true);
            $this->execute($pdo->prepare('UPDATE dbo.campaigns SET isDeleted = 1, updatedAt = GETDATE() WHERE id = :id'), ['id' => $id]);
            $this->execute($pdo->prepare('UPDATE dbo.promotionCodes SET stock = 0 WHERE id = :id'), ['id' => $current['promotionCodeId']]);
            if ($current['pageId'] !== null) {
                $this->execute($pdo->prepare('UPDATE dbo.[' . $pageTable . '] SET aktif = 0 WHERE id = :id'), ['id' => $current['pageId']]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        if ($current['pageId'] !== null) $this->markAstroContentById($pdo, 'page', 'dbo.[' . $pageTable . ']', $current['pageId']);
        $this->response->success(['message' => 'Kampanya kaldirildi']);
    }

    /**
     * Banner yukler (multipart: id, field = campaignBanner | listBanner | detailBanner, image). Eski dosya klasorde kalir.
     *
     * @Post("banner")
     */
    public function uploadBanner(): void
    {
        $id = $this->bodyId('id');
        $field = $this->bannerField($this->request->input('field', ''));
        $pdo = $this->db->pdo();
        $this->requireTable($pdo);
        $this->requireCampaign($pdo, $id);
        $filename = Uploads::storeImage('image', self::IMAGE_TYPES);
        try {
            $this->execute($pdo->prepare('UPDATE dbo.campaigns SET [' . $field . '] = :filename, updatedAt = GETDATE() WHERE id = :id'),
                ['filename' => $filename, 'id' => $id]);
        } catch (\Throwable $e) {
            @unlink(Uploads::dir() . DIRECTORY_SEPARATOR . $filename);
            throw $e;
        }
        $this->response->success(['field' => $field, 'fileName' => $filename, 'url' => $this->imageBase() . rawurlencode($filename)], 201);
    }

    /**
     * Banner kolonunu bosaltir; dosya uploads/ klasorunde kalir.
     *
     * @Post("banner/clear")
     */
    public function clearBanner(): void
    {
        $id = $this->bodyId('id');
        $field = $this->bannerField($this->request->input('field', ''));
        $pdo = $this->db->pdo();
        $this->requireTable($pdo);
        $this->requireCampaign($pdo, $id);
        $this->execute($pdo->prepare('UPDATE dbo.campaigns SET [' . $field . '] = NULL, updatedAt = GETDATE() WHERE id = :id'), ['id' => $id]);
        $this->response->success(['message' => 'Banner kaldirildi']);
    }

    // ---------------------------------------------------------------------------------------------------------------

    private function tableExists(PDO $pdo): bool
    {
        return (bool) $pdo->query("SELECT CASE WHEN OBJECT_ID(N'[dbo].[campaigns]', N'U') IS NULL THEN 0 ELSE 1 END")->fetchColumn();
    }

    private function requireTable(PDO $pdo): void
    {
        if (!$this->tableExists($pdo)) {
            throw new HttpException('Kampanya tablosu (dbo.campaigns) yok; kurulum SQL\'ini calistirin.', 'SETUP_REQUIRED', 409);
        }
        if (!PromotionCodeHomes::tableExists($pdo)) {
            throw new HttpException('promotionCodeHomes tablosu yok; kurulum SQL\'ini calistirin.', 'SETUP_REQUIRED', 409);
        }
    }

    /** @return array<string,mixed> */
    private function requireCampaign(PDO $pdo, int $id, bool $lock = false): array
    {
        $stmt = $pdo->prepare('SELECT c.id, c.name, c.promotionCodeId, c.discountPayer, c.status, c.pageId, c.slug,
                CONVERT(varchar(10), c.stayStartDate, 120) AS stayStartDate, CONVERT(varchar(10), c.stayEndDate, 120) AS stayEndDate,
                c.minNights, c.maxNights, c.minPrice, c.maxPrice, CONVERT(varchar(16), c.publishAt, 120) AS publishAt,
                c.campaignBanner, c.listBanner, c.listBadgeText, c.detailBanner, c.detailBannerText,
                p.code, p.value, p.isPrice, p.stock,
                CONVERT(varchar(10), p.startDate, 120) AS startDate, CONVERT(varchar(10), p.endDate, 120) AS endDate
            FROM dbo.campaigns c' . ($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '') . '
            INNER JOIN dbo.promotionCodes p ON p.id = c.promotionCodeId
            WHERE c.id = :id AND c.isDeleted = 0');
        $this->execute($stmt, ['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new HttpException('Kampanya bulunamadi.', 'NOT_FOUND', 404);
        foreach (['id', 'promotionCodeId', 'discountPayer', 'status', 'stock'] as $key) $row[$key] = (int) $row[$key];
        foreach (['pageId', 'minNights', 'maxNights'] as $key) $row[$key] = $row[$key] !== null ? (int) $row[$key] : null;
        foreach (['minPrice', 'maxPrice'] as $key) $row[$key] = $row[$key] !== null ? (float) $row[$key] : null;
        $row['value'] = (float) $row['value'];
        $row['isPrice'] = !empty($row['isPrice']);
        $row['code'] = trim((string) $row['code']);
        return $row;
    }

    /**
     * dbo.campaigns kolonlari. Bos / null kosul = sinir yok.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $current
     * @return array<string,mixed>
     */
    private function campaignValues(array $input, ?array $current): array
    {
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        if ($name === '') throw new HttpException('Kampanya ismi gereklidir.', 'VALIDATION', 422);
        if (mb_strlen($name, 'UTF-8') > 200) throw new HttpException('Kampanya ismi en fazla 200 karakter olabilir.', 'VALIDATION', 422);

        $payer = filter_var($input['discountPayer'] ?? null, FILTER_VALIDATE_INT);
        if (!in_array($payer, [1, 3], true)) throw new HttpException('Indirimi kimin karsilayacagini secin.', 'VALIDATION', 422);

        $status = filter_var($input['status'] ?? self::STATUS_DRAFT, FILTER_VALIDATE_INT);
        if (!in_array($status, [self::STATUS_DRAFT, self::STATUS_PASSIVE, self::STATUS_LIVE], true)) {
            throw new HttpException('Gecersiz durum.', 'VALIDATION', 422);
        }

        $stayStart = $this->optionalDate($input['stayStartDate'] ?? null, 'Konaklama baslangic tarihi');
        $stayEnd = $this->optionalDate($input['stayEndDate'] ?? null, 'Konaklama bitis tarihi');
        if ($stayStart !== null && $stayEnd !== null && $stayEnd < $stayStart) {
            throw new HttpException('Konaklama bitis tarihi baslangictan once olamaz.', 'VALIDATION', 422);
        }
        $minNights = $this->optionalInt($input['minNights'] ?? null, 'Minimum gece');
        $maxNights = $this->optionalInt($input['maxNights'] ?? null, 'Maksimum gece');
        if ($minNights !== null && $maxNights !== null && $maxNights < $minNights) {
            throw new HttpException('Maksimum gece minimumdan kucuk olamaz.', 'VALIDATION', 422);
        }
        $minPrice = $this->optionalPrice($input['minPrice'] ?? null, 'Minimum fiyat');
        $maxPrice = $this->optionalPrice($input['maxPrice'] ?? null, 'Maksimum fiyat');
        if ($minPrice !== null && $maxPrice !== null && $maxPrice < $minPrice) {
            throw new HttpException('Maksimum fiyat minimumdan kucuk olamaz.', 'VALIDATION', 422);
        }

        $publishAt = null;
        $rawPublish = $input['publishAt'] ?? null;
        if (is_string($rawPublish) && trim($rawPublish) !== '') {
            $text = str_replace('T', ' ', trim($rawPublish));
            foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $format) {
                $date = \DateTime::createFromFormat('!' . $format, $text);
                if ($date !== false) {
                    $publishAt = $date->format('Y-m-d\TH:i:s');
                    break;
                }
            }
            if ($publishAt === null) throw new HttpException('Yayin tarihi gecersiz.', 'VALIDATION', 422);
        }

        $slug = is_string($input['slug'] ?? null) ? $this->slug($input['slug']) : '';

        return [
            'name' => $name,
            'discountPayer' => $payer,
            'status' => $status,
            'stayStartDate' => $stayStart,
            'stayEndDate' => $stayEnd,
            'minNights' => $minNights,
            'maxNights' => $maxNights,
            'minPrice' => $minPrice,
            'maxPrice' => $maxPrice,
            'publishAt' => $publishAt,
            'slug' => $slug !== '' ? $slug : null,
            'listBadgeText' => $this->optionalText($input['listBadgeText'] ?? null, 100, 'Liste badge aciklamasi'),
            'detailBannerText' => $this->optionalText($input['detailBannerText'] ?? null, 1000, 'Villa detay banner aciklamasi'),
        ];
    }

    /**
     * promotionCodes kolonlari (kod, gecerlilik, indirim, stok); PromotionCodesController ile ayni kurallar.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $current
     * @return array<string,mixed>
     */
    private function codeValues(PDO $pdo, array $input, ?array $current): array
    {
        $code = is_string($input['code'] ?? null) ? trim($input['code']) : '';
        if ($code === '') throw new HttpException('Promosyon kodu gereklidir.', 'VALIDATION', 422);
        if (preg_match('/^[A-Za-z0-9._-]+$/', $code) !== 1) {
            throw new HttpException('Kod sadece harf, rakam, nokta, tire ve alt cizgi icerebilir.', 'VALIDATION', 422);
        }
        if (strlen($code) > self::MAX_CODE_LENGTH) {
            throw new HttpException('Kod en fazla ' . self::MAX_CODE_LENGTH . ' karakter olabilir.', 'VALIDATION', 422);
        }
        $start = $this->optionalDate($input['startDate'] ?? null, 'Gecerlilik baslangic tarihi');
        $end = $this->optionalDate($input['endDate'] ?? null, 'Gecerlilik bitis tarihi');
        if ($start === null || $end === null) throw new HttpException('Gecerlilik tarihleri gereklidir.', 'VALIDATION', 422);
        if ($end < $start) throw new HttpException('Gecerlilik bitis tarihi baslangictan once olamaz.', 'VALIDATION', 422);

        $isPrice = !empty($input['isPrice']) && $input['isPrice'] !== '0' ? 1 : 0;
        $value = filter_var($input['value'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($value === false || $value <= 0) throw new HttpException('Indirim 0\'dan buyuk olmalidir.', 'VALIDATION', 422);
        if (!$isPrice && $value > 100) throw new HttpException('Yuzde indirim 100\'u gecemez.', 'VALIDATION', 422);

        $stock = filter_var($input['stock'] ?? null, FILTER_VALIDATE_INT);
        if ($stock === false || $stock <= 0 || $stock > 2147483647) {
            throw new HttpException('Kampanya stogu 1 veya daha buyuk bir tam sayi olmalidir.', 'VALIDATION', 422);
        }

        return [
            'code' => $code,
            'startDate' => $start . 'T00:00:00',
            'endDate' => $end . ($this->endDateHasTime($pdo) ? 'T23:59:59' : 'T00:00:00'),
            'value' => $value,
            'isPrice' => $isPrice,
            'stock' => $stock,
        ];
    }

    /** @return int[] bos dizi = tum villalar */
    private function homeIds(PDO $pdo, array $input): array
    {
        $raw = $input['homeIds'] ?? [];
        return $raw === null ? [] : PromotionCodeHomes::normalize($pdo, $raw);
    }

    /**
     * Kampanya sayfasini ekler / gunceller. input.page yoksa (ya da baslik bossa) sayfa yoksa olusturulmaz, varsa
     * sadece durum / url / kod esitlenir. url = kampanyaya ozel link (bossa basliktan); aktif = kampanya yayinda.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $campaign campaignValues sonucu
     */
    private function savePage(PDO $pdo, string $table, ?int $pageId, array $input, array $campaign, string $code): ?int
    {
        $present = $this->tableColumns($pdo, $table);
        $page = is_array($input['page'] ?? null) ? $input['page'] : [];
        $values = [];
        foreach (self::PAGE_FIELDS as $field => $type) {
            if (!array_key_exists($field, $page) || !in_array($field, $present, true)) continue;
            if ($type === 'int') {
                $number = filter_var($page[$field], FILTER_VALIDATE_INT);
                if ($number === false || $number < 0) throw new HttpException('Gecersiz sayfa alani.', 'VALIDATION', 422);
                $values[$field] = $number;
            } else {
                if ($page[$field] !== null && !is_string($page[$field])) throw new HttpException('Gecersiz sayfa alani.', 'VALIDATION', 422);
                $values[$field] = trim((string) $page[$field]);
            }
        }
        $title = $values['baslik'] ?? '';
        if ($pageId === null && $title === '') return null;
        if (array_key_exists('baslik', $values) && $title === '') throw new HttpException('Sayfa basligi gereklidir.', 'VALIDATION', 422);

        // Kampanya sayfasi sadece kampanya yayindaysa aktif; yayin zamani sitede ayrica kontrol edilir.
        if (in_array('aktif', $present, true)) $values['aktif'] = $campaign['status'] === self::STATUS_LIVE ? 1 : 0;
        if (in_array('kampanyakodu', $present, true)) $values['kampanyakodu'] = $code;

        $slug = $campaign['slug'] ?? null;
        if ($slug === null && $pageId === null) $slug = $this->slug($title);
        if ($slug !== null) $values['url'] = $this->uniqueUrl($pdo, $table, $slug, $pageId ?? 0);

        if ($pageId === null) {
            if (!isset($values['cat'])) $values['cat'] = $this->kampanyalarId($pdo);
            $values += ['favori' => 0, 'menu' => 0, 'menu2' => 0, 'haber' => 0, 'blog' => 0, 'static' => 0];
            $values = array_intersect_key($values, array_flip($present));
            return $this->insertRow($pdo, $table, $values);
        }
        $values = array_intersect_key($values, array_flip($present));
        if ($values !== []) $this->updateRow($pdo, $table, $pageId, $values);
        return $pageId;
    }

    /**
     * @param array<string,mixed> $values kolon => deger (null yazilir)
     * @param array<string,string> $raw kolon => SQL ifadesi
     */
    private function updateRow(PDO $pdo, string $table, int $id, array $values, array $raw = []): void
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
        foreach ($raw as $column => $sql) $sets[] = '[' . $column . '] = ' . $sql;
        if ($sets === []) return;
        $this->execute($pdo->prepare('UPDATE dbo.[' . $table . '] SET ' . implode(', ', $sets) . ' WHERE id = :id'), $params);
    }

    private function usedCount(PDO $pdo, string $code): int
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM dbo.kayitlar WHERE promotionCode = :code');
        $this->execute($stmt, ['code' => $code]);
        return (int) $stmt->fetchColumn();
    }

    private function assertUniqueCode(PDO $pdo, string $code, int $exceptId): void
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM dbo.promotionCodes WITH (UPDLOCK, HOLDLOCK) WHERE LOWER(LTRIM(RTRIM(code))) = LOWER(:code) AND id <> :id');
        $this->execute($stmt, ['code' => $code, 'id' => $exceptId]);
        if ((int) $stmt->fetchColumn() > 0) throw new HttpException('Bu promosyon kodu zaten var.', 'DUPLICATE_CODE', 409);
    }

    private function endDateHasTime(PDO $pdo): bool
    {
        $stmt = $pdo->query("SELECT LOWER(DATA_TYPE) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'promotionCodes' AND COLUMN_NAME = 'endDate'");
        return in_array((string) $stmt->fetchColumn(), ['datetime', 'datetime2', 'smalldatetime', 'datetimeoffset'], true);
    }

    /** @param mixed $value */
    private function bannerField($value): string
    {
        if (!is_string($value) || !in_array($value, self::BANNER_FIELDS, true)) throw new HttpException('Gecersiz banner alani.', 'VALIDATION', 422);
        return $value;
    }

    /** @param mixed $value */
    private function optionalDate($value, string $label): ?string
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
    private function optionalInt($value, string $label): ?int
    {
        if ($value === null || $value === '') return null;
        $number = filter_var($value, FILTER_VALIDATE_INT);
        if ($number === false || $number < 1 || $number > 365) throw new HttpException($label . ' 1-365 arasinda olmalidir.', 'VALIDATION', 422);
        return $number;
    }

    /** @param mixed $value */
    private function optionalPrice($value, string $label): ?float
    {
        if ($value === null || $value === '') return null;
        $number = filter_var($value, FILTER_VALIDATE_FLOAT);
        if ($number === false || $number < 0 || $number > 999999999) throw new HttpException($label . ' gecersiz.', 'VALIDATION', 422);
        return $number;
    }

    /** @param mixed $value */
    private function optionalText($value, int $max, string $label): ?string
    {
        if ($value === null) return null;
        if (!is_string($value)) throw new HttpException($label . ' gecersiz.', 'VALIDATION', 422);
        $value = trim($value);
        if (mb_strlen($value, 'UTF-8') > $max) throw new HttpException($label . ' en fazla ' . $max . ' karakter olabilir.', 'VALIDATION', 422);
        return $value !== '' ? $value : null;
    }

    private function pageTable(PDO $pdo): string
    {
        return 'sayfalar' . $this->siteSuffix($pdo);
    }

    /** @param string[] $present */
    private function pageScope(array $present): string
    {
        $where = ['1 = 1'];
        if (in_array('haber', $present, true)) $where[] = 'ISNULL(haber, 0) = 0';
        if (in_array('blog', $present, true)) $where[] = 'ISNULL(blog, 0) = 0';
        if (in_array('disabled', $present, true)) $where[] = 'disabled IS NULL';
        return implode(' AND ', $where);
    }

    // CmsPagesController::kampanyalarId ile ayni (genel.kampanyalarID); yoksa 0 (ana sayfa).
    private function kampanyalarId(PDO $pdo): int
    {
        $table = $this->siteId() === 2 ? 'genel_s2' : 'genel';
        try {
            $row = $pdo->query("SELECT TOP 1 kampanyalarID FROM {$table}")->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return 0;
        }
        return is_array($row) ? (int) ($row['kampanyalarID'] ?? reset($row)) : 0;
    }

    // CustomListsController::uniqueUrl karsiligi; kendi sayfasi haric dolu url'lere -2, -3 ... eklenir.
    private function uniqueUrl(PDO $pdo, string $pageTable, string $slug, int $exceptPageId): string
    {
        $stmt = $pdo->prepare('SELECT LOWER(url) FROM dbo.[' . $pageTable . '] WITH (UPDLOCK, HOLDLOCK) WHERE (url = ? OR url LIKE ?) AND id <> ?');
        $stmt->execute([$slug, $slug . '-%', $exceptPageId]);
        $taken = array_flip(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        $exists = $pdo->query("SELECT CASE WHEN OBJECT_ID('dbo.Routing', 'U') IS NULL THEN 0 ELSE 1 END")->fetchColumn();
        if ((int) $exists === 1) {
            $own = '';
            if ($exceptPageId > 0) {
                $ownStmt = $pdo->prepare('SELECT url FROM dbo.[' . $pageTable . '] WHERE id = ?');
                $ownStmt->execute([$exceptPageId]);
                $own = strtolower(trim((string) $ownStmt->fetchColumn(), ' /'));
            }
            $routing = $pdo->prepare('SELECT Slug FROM dbo.Routing WHERE Site = :site AND (Slug = :slug OR Slug LIKE :like)');
            $this->execute($routing, ['site' => $this->siteId(), 'slug' => $slug, 'like' => $slug . '-%']);
            foreach ($routing->fetchAll(PDO::FETCH_COLUMN) as $value) {
                $value = strtr(trim((string) $value, ' /'), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
                if ($value !== $own) $taken[$value] = true;
            }
        }
        $url = $slug;
        for ($n = 2; isset($taken[$url]); $n++) $url = $slug . '-' . $n;
        return $url;
    }

    // Panel Lcase(Cevir(baslik)) karsiligi: Turkce harfler ascii, digerleri "-".
    private function slug(string $value): string
    {
        $value = strtr($value, [
            'Ç' => 'c', 'Ğ' => 'g', 'İ' => 'i', 'I' => 'i', 'Ö' => 'o', 'Ş' => 's', 'Ü' => 'u',
            'ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u',
        ]);
        $value = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($value)), '-');
        return substr($value, 0, 150);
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
