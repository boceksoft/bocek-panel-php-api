<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\CustomListFilter;
use App\Support\LegacySql;
use App\Support\SchemaColumns;
use App\Support\Uploads;
use PDO;

/*
 * Ozel listeler (eski panel CustomList.asp / CustomListHomes.asp karsiligi).
 * CustomList: Id, Name, PageId, Site (TypeId, Sort sitede kullanilir; panel yazmaz).
 * CustomListHomes: ListId, HomeId, Sequence (listedeki villa sirasi).
 * Her listenin sitede bir sayfasi vardir (sayfalar{dbtable}, cat = custom_list_page_category).
 *   GET  /backend-api/custom-lists?site=1
 *   POST /backend-api/custom-lists?site=1                { name, mode?, filter? }  -> sayfa + liste olusturur
 *   POST /backend-api/custom-lists/update?site=1         { id, name, pageId, mode?, filter? }
 *   POST /backend-api/custom-lists/delete?site=1         { id }    -> liste ve villa baglantilari silinir, sayfa kalir
 *   GET  /backend-api/custom-lists/homes?site=1&listId=  -> listedeki villalar (villa arama: estate gethomes)
 *   POST /backend-api/custom-lists/homes/add?site=1      { listId, homeIds[] }  (en fazla 1000)
 *   POST /backend-api/custom-lists/homes/remove?site=1   { listId, homeIds[] }  (en fazla 1000)
 *   POST /backend-api/custom-lists/homes/sort?site=1     { listId, homeIds[] }  -> verilen sira Sequence 1..n
 *
 * Filtreli liste (CustomList.FilterJson, bkz. Support/CustomListFilter): mode = 'filter' + filter {...} ile kaydedilir,
 * mode = 'manual' FilterJson'u NULL yapar; mode gonderilmezse liste tipi degismez. Filtreli listede sitede villalar
 * filtreyle gelir, elle ekleme kapalidir; CustomListHomes satirlari silinmez, manuele donulunce yine kullanilir.
 * Ozellik config custom_list_filter_sites ile site bazinda acilir (true: tum siteler) ve FilterJson kolonu gerekir.
 * homes ucu filtreli listede filtreye uyan villalari doner (filterMode: true, sadece okunur).
 *   POST /backend-api/custom-lists/homes/preview?site=1  { listId, filter }  -> kaydetmeden filtreye uyan villalar (panel "Ara")
 */
final class CustomListsController extends Controller
{
    use LegacySql;

    private const MAX_NAME_LENGTH = 250;

    /** @Get */
    public function index(): void
    {
        $pdo = $this->db->pdo();
        $siteId = $this->siteId();
        $pageTable = $this->pageTable($pdo);

        $stmt = $pdo->prepare('SELECT c.Id, c.Name, c.PageId, s.baslik AS PageTitle, s.url AS PageUrl,
                (SELECT COUNT(*) FROM dbo.CustomListHomes h WHERE h.ListId = c.Id) AS HomeCount,
                ' . ($this->hasFilterColumn($pdo) ? 'c.FilterJson' : 'NULL AS FilterJson') . '
            FROM dbo.CustomList c
            LEFT JOIN dbo.[' . $pageTable . '] s ON s.id = c.PageId
            WHERE c.Site = :site
            ORDER BY c.Id DESC');
        $this->execute($stmt, ['site' => $siteId]);

        $domain = $this->siteDomain($pdo);
        $lists = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $filter = CustomListFilter::fromJson($row['FilterJson'] ?? null);
            $pageUrl = trim((string) ($row['PageUrl'] ?? ''));
            $lists[] = [
                'id' => (int) $row['Id'],
                'name' => trim((string) ($row['Name'] ?? '')),
                'pageId' => (int) ($row['PageId'] ?? 0),
                'pageTitle' => trim((string) ($row['PageTitle'] ?? '')),
                'pageUrl' => $pageUrl,
                // Panelde "Sitede aç": liste sayfasinin sitedeki tam adresi (domain bulunamazsa bos)
                'siteUrl' => $domain !== '' && $pageUrl !== '' ? $domain . '/' . ltrim($pageUrl, '/') : '',
                // Filtreli listede sayi filtreye su an uyan villalardir.
                'homeCount' => $filter !== null ? $this->filterHomeCount($pdo, $filter) : (int) ($row['HomeCount'] ?? 0),
                'filter' => $filter,
            ];
        }

        $this->response->success([
            'lists' => $lists,
            'pages' => $this->pageOptions($pdo, $pageTable),
            'filterEnabled' => $this->filterEnabled($pdo),
        ]);
    }

    /**
     * Panel CustomListAdd: once listenin sayfasi acilir (tum metin alanlari baslik), sonra liste o sayfaya baglanir.
     *
     * @Post
     */
    public function store(): void
    {
        $name = $this->name($this->request->input('name'));
        $pdo = $this->db->pdo();
        $siteId = $this->siteId();
        $pageTable = $this->pageTable($pdo);
        $columns = $this->tableColumns($pdo, $pageTable);
        $filterJson = $this->requestedFilterJson($pdo);

        // Panel kisa_icerik'e de basligi yazardi; icerik alanlari bos birakilir, Sayfalar'dan doldurulur.
        $page = [
            'baslik' => $name, 'kisa_baslik' => $name, 'title' => $name, 'description' => $name, 'keywords' => $name,
            'cat' => $this->pageCategory(), 'siralama' => 0, 'blog' => 0, 'yonlendirme' => 0, 'ShowTopSearchBar' => 1,
        ];
        $page = array_filter($page, function ($column) use ($columns) {
            return in_array(strtolower($column), $columns, true);
        }, ARRAY_FILTER_USE_KEY);
        $raw = in_array('tarih', $columns, true) ? ['tarih' => 'CAST(GETDATE() AS date)'] : [];

        $pdo->beginTransaction();
        try {
            if (in_array('url', $columns, true)) $page['url'] = $this->uniqueUrl($pdo, $pageTable, $this->slug($name));
            $pageId = $this->insertRow($pdo, $pageTable, $page, $raw);
            $list = ['Name' => $name, 'PageId' => $pageId, 'Site' => $siteId];
            if (is_string($filterJson)) $list['FilterJson'] = $filterJson;
            $id = $this->insertRow($pdo, 'CustomList', $list);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $this->response->success(['message' => 'Ozel liste eklendi', 'id' => $id, 'pageId' => $pageId], 201);
    }

    /** @Post("update") */
    public function update(): void
    {
        $id = $this->bodyId('id');
        $name = $this->name($this->request->input('name'));
        $pageId = $this->bodyId('pageId');
        $pdo = $this->db->pdo();
        $pageTable = $this->pageTable($pdo);

        $allowed = array_column($this->pageOptions($pdo, $pageTable), 'id');
        if (!in_array($pageId, $allowed, true)) {
            throw new HttpException('Secilen sayfa ozel liste sayfalari arasinda yok.', 'VALIDATION', 422);
        }
        // false: liste tipi degismez, null: elle eklenen liste, string: filtreli liste
        $filterJson = $this->requestedFilterJson($pdo);

        $pdo->beginTransaction();
        try {
            $this->requireList($pdo, $id);
            $this->execute($pdo->prepare('UPDATE dbo.CustomList SET Name = :name, PageId = :pageId WHERE Id = :id'), [
                'name' => $name, 'pageId' => $pageId, 'id' => $id,
            ]);
            if ($filterJson !== false) {
                $stmt = $pdo->prepare('UPDATE dbo.CustomList SET FilterJson = :filter WHERE Id = :id');
                $stmt->bindValue(':filter', $filterJson, $filterJson === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $stmt->bindValue(':id', $id, PDO::PARAM_INT);
                $stmt->execute();
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $this->response->success(['message' => 'Ozel liste guncellendi']);
    }

    // Listenin sayfasi silinmez (sitede baska yerden baglanmis olabilir); Sayfalar'dan ayrica silinebilir.
    /** @Post("delete") */
    public function delete(): void
    {
        $id = $this->bodyId('id');
        $pdo = $this->db->pdo();

        $pdo->beginTransaction();
        try {
            $this->requireList($pdo, $id);
            $this->execute($pdo->prepare('DELETE FROM dbo.CustomListHomes WHERE ListId = :id'), ['id' => $id]);
            $this->execute($pdo->prepare('DELETE FROM dbo.CustomList WHERE Id = :id'), ['id' => $id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $this->response->success(['message' => 'Ozel liste silindi']);
    }

    /** @Get("homes") */
    public function homes(): void
    {
        $listId = $this->queryId('listId');
        $pdo = $this->db->pdo();
        $this->requireList($pdo, $listId);

        $filter = $this->listFilter($pdo, $listId);
        if ($filter !== null) {
            $this->response->success(['homes' => $this->filterHomes($pdo, $filter), 'filterMode' => true]);
            return;
        }

        $stmt = $pdo->prepare('SELECT l.HomeId, ' . $this->homeTitleSql('h', 'h.baslik') . ' AS baslik, h.evkodu
            FROM dbo.CustomListHomes l
            LEFT JOIN dbo.homes h ON h.id = l.HomeId
            WHERE l.ListId = ?
            ORDER BY ISNULL(l.Sequence, 0), l.HomeId');
        $stmt->execute([$listId]);

        $homes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $homes[] = [
                'homeId' => (int) $row['HomeId'],
                'title' => trim((string) ($row['baslik'] ?? '')),
                'code' => trim((string) ($row['evkodu'] ?? '')),
                // Villa silinmis ama baglantisi kalmis olabilir; listede gosterilip cikarilabilsin.
                'missing' => $row['baslik'] === null && $row['evkodu'] === null,
            ];
        }

        $this->response->success(['homes' => $homes, 'filterMode' => false]);
    }

    /**
     * Panelde "Ara": filtre kaydedilmeden, sitede yayinlaninca gelecek villalar (homes ucuyla ayni kurallar).
     *
     * @Post("homes/preview")
     */
    public function previewHomes(): void
    {
        $listId = $this->bodyId('listId');
        $pdo = $this->db->pdo();
        $this->requireList($pdo, $listId);
        if (!$this->filterEnabled($pdo)) {
            throw new HttpException('Filtreli ozel liste bu sitede acik degil.', 'FILTER_DISABLED', 422);
        }
        $filter = CustomListFilter::normalize($this->request->input('filter', []));
        $this->response->success(['homes' => $this->filterHomes($pdo, $filter), 'filterMode' => true]);
    }

    /**
     * Toplu ekleme tek INSERT ... SELECT ile: olmayan villa ve listede zaten olan villa atlanir,
     * yeniler gelen sirayla listenin sonuna eklenir.
     *
     * @Post("homes/add")
     */
    public function addHomes(): void
    {
        $listId = $this->bodyId('listId');
        $homeIds = $this->homeIds();
        $pdo = $this->db->pdo();

        $pdo->beginTransaction();
        try {
            $this->requireList($pdo, $listId);
            if ($this->listFilter($pdo, $listId) !== null) {
                throw new HttpException('Bu liste kayitli filtreyle doluyor; elle villa eklenemez.', 'FILTER_LIST', 422);
            }
            [$valuesSql, $valuesParams] = $this->orderedIds($homeIds);
            $stmt = $pdo->prepare('INSERT INTO dbo.CustomListHomes (ListId, HomeId, Sequence)
                SELECT ?, v.HomeId, ISNULL(m.MaxSequence, 0) + ROW_NUMBER() OVER (ORDER BY v.Ord)
                FROM ' . $valuesSql . '
                INNER JOIN dbo.homes h ON h.id = v.HomeId
                CROSS JOIN (SELECT MAX(Sequence) AS MaxSequence FROM dbo.CustomListHomes WITH (UPDLOCK, HOLDLOCK) WHERE ListId = ?) m
                WHERE NOT EXISTS (SELECT 1 FROM dbo.CustomListHomes x WITH (UPDLOCK, HOLDLOCK) WHERE x.ListId = ? AND x.HomeId = v.HomeId)');
            $stmt->execute(array_merge([$listId], $valuesParams, [$listId, $listId]));
            $added = $stmt->rowCount();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $skipped = count($homeIds) - $added;
        $this->response->success([
            'message' => $added . ' villa listeye eklendi' . ($skipped > 0 ? ', ' . $skipped . ' villa zaten listedeydi' : ''),
            'added' => $added,
            'skipped' => $skipped,
        ]);
    }

    /** @Post("homes/remove") */
    public function removeHomes(): void
    {
        $listId = $this->bodyId('listId');
        $homeIds = $this->homeIds();
        $pdo = $this->db->pdo();

        $pdo->beginTransaction();
        try {
            $this->requireList($pdo, $listId);
            $placeholders = implode(', ', array_fill(0, count($homeIds), '?'));
            $stmt = $pdo->prepare('DELETE FROM dbo.CustomListHomes WHERE ListId = ? AND HomeId IN (' . $placeholders . ')');
            $stmt->execute(array_merge([$listId], $homeIds));
            $removed = $stmt->rowCount();
            $this->renumber($pdo, $listId);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $this->response->success(['message' => $removed . ' villa listeden cikarildi', 'removed' => $removed]);
    }

    // Gelen sira listedeki villalarin tamami olmali; eksik/fazla villa varsa (baska ekranda degismis) siralama yapilmaz.
    /** @Post("homes/sort") */
    public function sortHomes(): void
    {
        $listId = $this->bodyId('listId');
        $homeIds = $this->homeIds();
        $pdo = $this->db->pdo();

        $pdo->beginTransaction();
        try {
            $this->requireList($pdo, $listId);
            $stmt = $pdo->prepare('SELECT DISTINCT HomeId FROM dbo.CustomListHomes WITH (UPDLOCK, HOLDLOCK) WHERE ListId = ?');
            $stmt->execute([$listId]);
            $current = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $given = $homeIds;
            sort($current);
            sort($given);
            if ($current !== $given) {
                throw new HttpException('Liste degismis; sayfayi yenileyip tekrar siralayin.', 'LIST_CHANGED', 409);
            }

            [$valuesSql, $valuesParams] = $this->orderedIds($homeIds);
            $stmt = $pdo->prepare('UPDATE l SET Sequence = v.Ord FROM dbo.CustomListHomes l INNER JOIN ' . $valuesSql . ' ON v.HomeId = l.HomeId WHERE l.ListId = ?');
            $stmt->execute(array_merge($valuesParams, [$listId]));
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $this->response->success(['message' => 'Siralama kaydedildi']);
    }

    /**
     * Villa id'lerini sirasiyla tablo ifadesine cevirir: (VALUES (?, ?), ...) AS v(HomeId, Ord), Ord 1'den baslar.
     *
     * @param array<int,int> $homeIds
     * @return array{0:string,1:array<int,int>}
     */
    private function orderedIds(array $homeIds): array
    {
        $params = [];
        foreach ($homeIds as $index => $homeId) {
            $params[] = $homeId;
            $params[] = $index + 1;
        }
        return ['(VALUES ' . implode(', ', array_fill(0, count($homeIds), '(?, ?)')) . ') AS v(HomeId, Ord)', $params];
    }

    // Cikarmadan sonra sira bosluksuz 1..n olur.
    private function renumber(PDO $pdo, int $listId): void
    {
        $stmt = $pdo->prepare('WITH o AS (
                SELECT Sequence, ROW_NUMBER() OVER (ORDER BY ISNULL(Sequence, 0), HomeId) AS n FROM dbo.CustomListHomes WHERE ListId = ?
            ) UPDATE o SET Sequence = n');
        $stmt->execute([$listId]);
    }

    /**
     * Sitenin adresi: genel{dbtable}.domain, yoksa genel.domain, o da yoksa Domain sabiti. https:// eklenir, sondaki / atilir.
     */
    private function siteDomain(PDO $pdo): string
    {
        $suffix = $this->siteSuffix($pdo);
        $domain = '';
        foreach (array_unique(['genel' . $suffix, 'genel']) as $table) {
            try {
                $row = $pdo->query('SELECT TOP 1 domain FROM dbo.[' . $table . ']')->fetch(PDO::FETCH_ASSOC);
            } catch (\PDOException $e) {
                continue;
            }
            $domain = is_array($row) ? trim((string) ($row['domain'] ?? '')) : '';
            if ($domain !== '') break;
        }
        if ($domain === '' && defined('Domain')) $domain = trim((string) constant('Domain'));
        $domain = rtrim($domain, '/');
        if ($domain !== '' && preg_match('#^https?://#i', $domain) !== 1) $domain = 'https://' . $domain;
        return $domain;
    }

    private function hasFilterColumn(PDO $pdo): bool
    {
        return SchemaColumns::exists($pdo, 'dbo.CustomList', 'FilterJson');
    }

    // config custom_list_filter_sites: true (tum siteler) ya da site id listesi; FilterJson kolonu da olmali.
    private function filterEnabled(PDO $pdo): bool
    {
        $sites = $this->app['custom_list_filter_sites'] ?? [];
        $enabled = $sites === true || (is_array($sites) && in_array($this->siteId(), array_map('intval', $sites), true));
        return $enabled && $this->hasFilterColumn($pdo);
    }

    /**
     * Istekteki liste tipi. mode yoksa false (degismez), 'manual' ise null, 'filter' ise dogrulanmis filtre JSON'u.
     *
     * @return string|null|false
     */
    private function requestedFilterJson(PDO $pdo)
    {
        $mode = $this->request->input('mode');
        if ($mode === null || $mode === '') return false;
        if ($mode === 'manual') return $this->hasFilterColumn($pdo) ? null : false;
        if ($mode !== 'filter') throw new HttpException('Liste tipi gecersiz.', 'VALIDATION', 422);
        if (!$this->filterEnabled($pdo)) {
            throw new HttpException('Filtreli ozel liste bu sitede acik degil.', 'FILTER_DISABLED', 422);
        }
        return CustomListFilter::toJson(CustomListFilter::normalize($this->request->input('filter', [])));
    }

    private function listFilter(PDO $pdo, int $listId): ?array
    {
        if (!$this->hasFilterColumn($pdo)) return null;
        $stmt = $pdo->prepare('SELECT FilterJson FROM dbo.CustomList WHERE Id = ?');
        $stmt->execute([$listId]);
        return CustomListFilter::fromJson($stmt->fetchColumn());
    }

    /**
     * Sitede filtreli listede gosterilen villalarin panel karsiligi: aktif villa, aktif tip ve bolgeler, gavel ile
     * gizlenmeyen, bitmemis sezon fiyati olan villalar + kayitli filtre. Fiyat kurali sitedeki vitrin sorgusundaki gibidir.
     */
    private function filterFromSql(PDO $pdo, array $filter): string
    {
        $dbt = $this->siteSuffix($pdo);
        return 'FROM dbo.homes h
            INNER JOIN dbo.tip t ON t.id = h.emlak_tipi
            INNER JOIN dbo.destinations d0 ON d0.id = h.emlak_bolgesi
            INNER JOIN dbo.destinations d1 ON d1.id = d0.cat
            LEFT JOIN dbo.destinations d2 ON d2.id = d1.cat
            LEFT JOIN dbo.destinations d3 ON d3.id = d2.cat
            LEFT JOIN dbo.kanun7464 kanun ON kanun.homeId = h.id
            WHERE h.aktif' . $dbt . ' = 1 AND t.aktif = 1 AND d0.aktif = 1 AND d1.aktif = 1 AND ISNULL(kanun.gavel, 0) = 0
              AND EXISTS (SELECT 1 FROM dbo.sezonlar z WHERE z.islem = \'emlak\' AND z.islem_id = h.id AND z.fiyat <> 0
                  AND TRY_CONVERT(date, z.tarih2, 104) >= CAST(GETDATE() AS date))'
            . CustomListFilter::whereSql($filter, ['d0', 'd1', 'd2', 'd3']);
    }

    private function filterHomeCount(PDO $pdo, array $filter): int
    {
        return (int) $pdo->query('SELECT COUNT(*) ' . $this->filterFromSql($pdo, $filter))->fetchColumn();
    }

    /** @return array<int,array<string,mixed>> panel listesinde gosterilen villa bilgileri (resim, bolge, kapasite) */
    private function filterHomes(PDO $pdo, array $filter): array
    {
        $stmt = $pdo->query('SELECT TOP 2000 h.id, ' . $this->homeTitleSql('h', 'h.baslik') . ' AS baslik, h.evkodu,
                h.resim, h.kisi, h.yatak_odasi, d1.baslik + \' / \' + d0.baslik AS bolge '
            . $this->filterFromSql($pdo, $filter) . ' ORDER BY h.siralama, h.id');
        $base = $this->imageBase();
        $app = $this->app;
        return array_map(static function (array $row) use ($base, $app): array {
            $id = (int) $row['id'];
            $images = array_values(array_filter(array_map('trim', explode(',', (string) ($row['resim'] ?? '')))));
            return [
                'homeId' => $id,
                'title' => trim((string) ($row['baslik'] ?? '')),
                'code' => trim((string) ($row['evkodu'] ?? '')),
                'missing' => false,
                'image' => $images ? Uploads::homeImageBase($base, $id, $app) . $images[0] : null,
                'region' => trim((string) ($row['bolge'] ?? '')),
                'kisi' => (int) ($row['kisi'] ?? 0),
                'yatakOdasi' => (int) ($row['yatak_odasi'] ?? 0),
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function pageTable(PDO $pdo): string
    {
        return 'sayfalar' . $this->siteSuffix($pdo);
    }

    private function pageCategory(): int
    {
        $bySite = $this->app['custom_list_page_categories'] ?? [];
        $siteId = $this->siteId();
        if (is_array($bySite) && isset($bySite[$siteId])) return (int) $bySite[$siteId];
        return (int) ($this->app['custom_list_page_category'] ?? 391);
    }

    /** @return array<int,array{id:int,title:string}> panel duzenle formundaki "Sayfa" secenekleri */
    private function pageOptions(PDO $pdo, string $pageTable): array
    {
        $stmt = $pdo->prepare('SELECT id, baslik FROM dbo.[' . $pageTable . '] WHERE cat = :cat ORDER BY baslik ASC');
        $this->execute($stmt, ['cat' => $this->pageCategory()]);
        return array_map(function ($row) {
            return ['id' => (int) $row['id'], 'title' => trim((string) ($row['baslik'] ?? ''))];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // Liste baska sitenin ise bulunamadi sayilir.
    private function requireList(PDO $pdo, int $id): void
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM dbo.CustomList WITH (UPDLOCK, HOLDLOCK) WHERE Id = :id AND Site = :site');
        $this->execute($stmt, ['id' => $id, 'site' => $this->siteId()]);
        if ((int) $stmt->fetchColumn() === 0) throw new HttpException('Ozel liste bulunamadi.', 'NOT_FOUND', 404);
    }

    /** @return array<int,int> tekrarsiz villa id'leri, gelen sirayla */
    private function homeIds(): array
    {
        $raw = $this->request->input('homeIds');
        if (!is_array($raw) || $raw === []) throw new HttpException('En az bir villa secilmelidir.', 'VALIDATION', 422);
        if (count($raw) > 1000) throw new HttpException('Tek seferde en fazla 1000 villa gonderilebilir.', 'VALIDATION', 422);
        $ids = [];
        foreach ($raw as $value) $ids[] = $this->validId($value);
        return array_values(array_unique($ids));
    }

    /** @param mixed $value */
    private function name($value): string
    {
        if (!is_string($value)) throw new HttpException('Baslik gereklidir.', 'VALIDATION', 422);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        if ($value === '') throw new HttpException('Baslik gereklidir.', 'VALIDATION', 422);
        if (mb_strlen($value, 'UTF-8') > self::MAX_NAME_LENGTH) {
            throw new HttpException('Baslik en fazla ' . self::MAX_NAME_LENGTH . ' karakter olabilir.', 'VALIDATION', 422);
        }
        return $value;
    }

    // Panel ayni url'yi ikinci kez acabiliyordu; doluysa -2, -3 ... eklenir.
    private function uniqueUrl(PDO $pdo, string $pageTable, string $slug): string
    {
        $stmt = $pdo->prepare('SELECT LOWER(url) FROM dbo.[' . $pageTable . '] WITH (UPDLOCK, HOLDLOCK) WHERE url = ? OR url LIKE ?');
        $stmt->execute([$slug, $slug . '-%']);
        $taken = array_flip(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        // Sayfanin Routing satirini DB trigger'i url'den acar. Slug Routing'de (baska sayfa, tip, kategori ya da
        // silinmis sayfadan kalan satir) zaten varsa ayni Slug'a ikinci satir acilir ve site yanlis kaydi cozer.
        foreach ($this->routingSlugs($pdo, $slug) as $routingSlug) $taken[$routingSlug] = true;
        $url = $slug;
        for ($n = 2; isset($taken[$url]); $n++) $url = $slug . '-' . $n;
        return $url;
    }

    /** @return array<int,string> bu sitede Routing'de $slug ya da $slug-N olarak kullanilan slug'lar (kucuk harf) */
    private function routingSlugs(PDO $pdo, string $slug): array
    {
        $exists = $pdo->query("SELECT CASE WHEN OBJECT_ID('dbo.Routing', 'U') IS NULL THEN 0 ELSE 1 END")->fetchColumn();
        if ((int) $exists === 0) return [];
        $stmt = $pdo->prepare('SELECT Slug FROM dbo.Routing WHERE Site = :site AND (Slug = :slug OR Slug LIKE :like)');
        $this->execute($stmt, ['site' => $this->siteId(), 'slug' => $slug, 'like' => $slug . '-%']);
        // Kucultme PHP'de: Turkish collation'li DB'de LOWER('I') 'ı' olur.
        return array_map(static function ($value): string {
            return strtr(trim((string) $value, " /"), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
        }, $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    // Panel Lcase(Cevir(baslik)) karsiligi: Turkce harfler ascii, digerleri "-".
    private function slug(string $value): string
    {
        $value = strtr($value, [
            'Ç' => 'c', 'Ğ' => 'g', 'İ' => 'i', 'I' => 'i', 'Ö' => 'o', 'Ş' => 's', 'Ü' => 'u',
            'ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u',
        ]);
        $value = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($value)), '-');
        return $value !== '' ? $value : 'ozel-liste';
    }
}
