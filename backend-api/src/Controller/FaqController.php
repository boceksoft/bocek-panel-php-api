<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\LegacySql;
use PDO;

/*
 * Sikca Sorulan Sorular (SSS) yonetimi: dbo.faq (id, baslik, icerik, siralama, favori, cat, site, islm).
 * Her soru bir ogeye baglidir: islm ogenin turu, cat ogenin id'si, site sitenin id'si.
 *   islm = 'sayfa'    -> sayfalar{dbtable}.id (eski panelin kayitlari)
 *   islm = 'tip'      -> tip.id (emlak kategorisi; panel 'kategori' gonderir, DB'ye 'tip' yazilir/okunur)
 *   islm = 'bolge'    -> destinations.id
 * Sadece config faq_management acikken calisir (varsayilan kapali). Kapaliyken liste enabled=false ile bos doner,
 * yazma istekleri FEATURE_DISABLED hatasi verir.
 *   GET  /backend-api/faq?site=1&islm=sayfa&cat=37
 *   POST /backend-api/faq?site=1          { islm, cat, baslik, icerik, favori? }
 *   POST /backend-api/faq/update?site=1   { id, baslik?, icerik?, favori?, siralama? }
 *   POST /backend-api/faq/delete?site=1   { id }
 *   POST /backend-api/faq/sort?site=1     { islm, cat, order: [id...] }
 */
final class FaqController extends Controller
{
    use LegacySql;

    private const TABLE = 'faq';

    // Panelden gelen tur => DB'deki islm degeri. Emlak kategorileri eski panelde islm='tip' ile kayitli.
    private const ISLM_VALUES = ['sayfa' => 'sayfa', 'kategori' => 'tip', 'tip' => 'tip', 'bolge' => 'bolge'];

    private const MAX_TITLE_LENGTH = 500;

    /**
     * @Get
     * @query site int Site kimligi (varsayilan 1)
     * @query islm string sayfa | kategori | bolge
     * @query cat int Oge kimligi
     */
    public function index(): void
    {
        $islm = $this->islm($this->request->query('islm'));
        $cat = $this->queryId('cat');
        $site = $this->siteId();

        if (!$this->enabled()) {
            $this->response->success(['enabled' => false, 'faqs' => []]);
            return;
        }

        $pdo = $this->db->pdo();
        if (!$this->tableExists($pdo)) {
            $this->response->success(['enabled' => true, 'tableMissing' => true, 'faqs' => []]);
            return;
        }

        $stmt = $pdo->prepare('SELECT id, baslik, icerik, siralama, favori FROM dbo.faq
            WHERE islm = :islm AND cat = :cat AND site = :site ORDER BY ISNULL(siralama, 0), id');
        $this->execute($stmt, ['islm' => $islm, 'cat' => $cat, 'site' => $site]);

        $faqs = array_map(function (array $row) {
            return $this->format($row);
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));

        $this->response->success(['enabled' => true, 'faqs' => $faqs]);
    }

    /**
     * Yeni soru ogenin listesinin sonuna eklenir.
     *
     * @Post
     * @query site int Site kimligi (varsayilan 1)
     * @body islm string sayfa | kategori | bolge
     * @body cat int Oge kimligi
     * @body baslik string Soru
     * @body icerik string Cevap (HTML)
     * @body favori bool Favori (istege bagli)
     */
    public function store(): void
    {
        $this->assertEnabled();
        $input = $this->request->json();
        $islm = $this->islm($input['islm'] ?? null);
        $cat = $this->validId($input['cat'] ?? null);
        $site = $this->siteId();
        $title = $this->title($input['baslik'] ?? null);
        $content = $this->content($input['icerik'] ?? '');
        $favorite = $this->bit($input['favori'] ?? false);

        $pdo = $this->db->pdo();
        $this->assertTable($pdo);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT ISNULL(MAX(siralama), 0) FROM dbo.faq WITH (UPDLOCK, HOLDLOCK)
                WHERE islm = :islm AND cat = :cat AND site = :site');
            $this->execute($stmt, ['islm' => $islm, 'cat' => $cat, 'site' => $site]);
            $order = (int) $stmt->fetchColumn() + 1;

            $values = [
                'baslik' => $title, 'icerik' => $content, 'siralama' => $order, 'favori' => $favorite,
                'cat' => $cat, 'site' => $site, 'islm' => $islm,
            ];
            $id = $this->insertFaq($pdo, $values);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $this->response->success(['message' => 'Soru eklendi', 'id' => $id], 201);
    }

    /**
     * Sadece gonderilen alanlari gunceller.
     *
     * @Post("update")
     * @query site int Site kimligi (varsayilan 1)
     */
    public function update(): void
    {
        $this->assertEnabled();
        $id = $this->bodyId('id');
        $input = $this->request->json();

        $values = [];
        if (array_key_exists('baslik', $input)) $values['baslik'] = $this->title($input['baslik']);
        if (array_key_exists('icerik', $input)) $values['icerik'] = $this->content($input['icerik']);
        if (array_key_exists('favori', $input)) $values['favori'] = $this->bit($input['favori']);
        if (array_key_exists('siralama', $input)) {
            $order = filter_var($input['siralama'], FILTER_VALIDATE_INT);
            if ($order === false || $order < 0) throw new HttpException('Gecersiz siralama.', 'VALIDATION', 422);
            $values['siralama'] = $order;
        }
        if ($values === []) throw new HttpException('Guncellenecek alan gereklidir.', 'VALIDATION', 422);

        $pdo = $this->db->pdo();
        $this->assertTable($pdo);
        $this->requireFaq($pdo, $id);
        $sets = array_map(function ($field) { return '[' . $field . '] = :' . $field; }, array_keys($values));
        $this->execute($pdo->prepare('UPDATE dbo.faq SET ' . implode(', ', $sets) . ' WHERE id = :id AND site = :site'),
            $values + ['id' => $id, 'site' => $this->siteId()]);

        $this->response->success(['message' => 'Soru guncellendi']);
    }

    /**
     * @Post("delete")
     * @query site int Site kimligi (varsayilan 1)
     */
    public function delete(): void
    {
        $this->assertEnabled();
        $id = $this->bodyId('id');
        $pdo = $this->db->pdo();
        $this->assertTable($pdo);
        $stmt = $pdo->prepare('DELETE FROM dbo.faq WHERE id = :id AND site = :site');
        $this->execute($stmt, ['id' => $id, 'site' => $this->siteId()]);
        if ($stmt->rowCount() === 0) throw new HttpException('Soru bulunamadi.', 'NOT_FOUND', 404);
        $this->response->success(['message' => 'Soru silindi']);
    }

    /**
     * Ogenin sorularini verilen sirayla 1, 2, 3... olarak numaralar. Listede olmayan sorulara dokunulmaz.
     *
     * @Post("sort")
     * @query site int Site kimligi (varsayilan 1)
     * @body islm string sayfa | kategori | bolge
     * @body cat int Oge kimligi
     * @body order array Soru kimlikleri (yeni sirayla)
     */
    public function sort(): void
    {
        $this->assertEnabled();
        $input = $this->request->json();
        $islm = $this->islm($input['islm'] ?? null);
        $cat = $this->validId($input['cat'] ?? null);
        $site = $this->siteId();
        $order = $input['order'] ?? null;
        if (!is_array($order) || $order === []) throw new HttpException('Siralama listesi gereklidir.', 'VALIDATION', 422);
        if (count($order) > 1000) throw new HttpException('Siralama listesi cok uzun.', 'VALIDATION', 422);

        $pdo = $this->db->pdo();
        $this->assertTable($pdo);
        $stmt = $pdo->prepare('UPDATE dbo.faq SET siralama = :siralama WHERE id = :id AND islm = :islm AND cat = :cat AND site = :site');
        $pdo->beginTransaction();
        try {
            foreach (array_values($order) as $index => $raw) {
                $this->execute($stmt, ['siralama' => $index + 1, 'id' => $this->validId($raw), 'islm' => $islm, 'cat' => $cat, 'site' => $site]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $this->response->success(['message' => 'Siralama kaydedildi']);
    }

    private function enabled(): bool
    {
        return !empty($this->app['faq_management']);
    }

    private function assertEnabled(): void
    {
        if (!$this->enabled()) {
            throw new HttpException('SSS yonetimi kapali (Villa Kiralama > Config > faq_management).', 'FEATURE_DISABLED', 403);
        }
    }

    private function tableExists(PDO $pdo): bool
    {
        return $this->tableColumns($pdo, self::TABLE) !== [];
    }

    private function assertTable(PDO $pdo): void
    {
        if (!$this->tableExists($pdo)) throw new HttpException('Bu kurulumda faq tablosu yok.', 'TABLE_NOT_FOUND', 404);
    }

    /**
     * id kolonu identity ise SCOPE_IDENTITY ile, degilse (eski kurulumlar) islem icinde MAX(id) + 1 ile eklenir.
     *
     * @param array<string,mixed> $values
     */
    private function insertFaq(PDO $pdo, array $values): int
    {
        $identity = (int) $pdo->query("SELECT ISNULL(COLUMNPROPERTY(OBJECT_ID('dbo.faq'), 'id', 'IsIdentity'), 0)")->fetchColumn() === 1;
        if ($identity) return $this->insertRow($pdo, self::TABLE, $values);

        $id = (int) $pdo->query('SELECT ISNULL(MAX(id), 0) + 1 FROM dbo.faq WITH (UPDLOCK, HOLDLOCK)')->fetchColumn();
        $values = ['id' => $id] + $values;
        $names = array_keys($values);
        $placeholders = array_map(function ($name) { return ':' . $name; }, $names);
        $this->execute($pdo->prepare('INSERT INTO dbo.faq ([' . implode('], [', $names) . ']) VALUES (' . implode(', ', $placeholders) . ')'), $values);
        return $id;
    }

    private function requireFaq(PDO $pdo, int $id): void
    {
        $stmt = $pdo->prepare('SELECT id FROM dbo.faq WHERE id = :id AND site = :site');
        $this->execute($stmt, ['id' => $id, 'site' => $this->siteId()]);
        if ($stmt->fetchColumn() === false) throw new HttpException('Soru bulunamadi.', 'NOT_FOUND', 404);
    }

    /** @param mixed $value */
    private function islm($value): string
    {
        $islm = is_string($value) ? strtolower(trim($value)) : '';
        if (!isset(self::ISLM_VALUES[$islm])) throw new HttpException('Gecersiz SSS turu (islm).', 'VALIDATION', 422);
        return self::ISLM_VALUES[$islm];
    }

    /** @param mixed $value */
    private function title($value): string
    {
        if (!is_string($value)) throw new HttpException('Soru gereklidir.', 'VALIDATION', 422);
        $title = trim($value);
        if ($title === '') throw new HttpException('Soru gereklidir.', 'VALIDATION', 422);
        if (mb_strlen($title, 'UTF-8') > self::MAX_TITLE_LENGTH) {
            throw new HttpException('Soru en fazla ' . self::MAX_TITLE_LENGTH . ' karakter olabilir.', 'VALIDATION', 422);
        }
        return $title;
    }

    /** @param mixed $value */
    private function content($value): string
    {
        if ($value === null) return '';
        if (!is_string($value)) throw new HttpException('Gecersiz cevap.', 'VALIDATION', 422);
        return trim($value);
    }

    /** @param mixed $value */
    private function bit($value): int
    {
        return ($value === true || $value === 1 || $value === '1' || $value === 'true') ? 1 : 0;
    }

    /** @param array<string,mixed> $row */
    private function format(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'baslik' => trim((string) ($row['baslik'] ?? '')),
            'icerik' => (string) ($row['icerik'] ?? ''),
            'siralama' => (int) ($row['siralama'] ?? 0),
            'favori' => !empty($row['favori']),
        ];
    }
}
