<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use PDO;

/*
 * Fiyata dahil olanlar (dbo.dahilOlanlar) / dahil olmayanlar (dbo.dahilOlmayanlar) tanimlari.
 * Ilanin secimi homes.fiyata_dahil / homes.fiyata_dahilolmayan kolonlarinda "1# 2# 3" biciminde tutulur
 * (ilan ekranindaki alanlar config homes_extra_fields ile acilir; bkz. src/Support/HomesExtraFields.php).
 *   GET  /price-includes?kind=included|excluded   liste (id, baslik, basliken, siralama, aktif)
 *   POST /price-includes                          ekle { kind, baslik, basliken? }  (aktif = 1, siralama = en sona)
 */
final class PriceIncludesController extends Controller
{
    private const TABLES = [
        'included' => 'dahilOlanlar',
        'excluded' => 'dahilOlmayanlar',
    ];

    /**
     * @Get
     */
    public function index(): void
    {
        $this->guard(function () {
            $pdo = $this->db->pdo();
            $table = $this->table($pdo);
            $rows = $pdo->query(
                "SELECT id, baslik, basliken, siralama, aktif FROM dbo.{$table} ORDER BY ISNULL(siralama, 2147483647) ASC, baslik ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $items = array_map(function (array $row): array {
                return [
                    'id' => (int) $row['id'],
                    'baslik' => (string) ($row['baslik'] ?? ''),
                    'basliken' => (string) ($row['basliken'] ?? ''),
                    'siralama' => $row['siralama'] === null ? null : (int) $row['siralama'],
                    'aktif' => $row['aktif'] === null ? true : (bool) $row['aktif'],
                ];
            }, $rows);

            $this->response->success(['items' => $items]);
        });
    }

    /**
     * @Post
     * @body kind string included (dahilOlanlar) | excluded (dahilOlmayanlar)
     * @body baslik string Turkce baslik (zorunlu)
     * @body basliken string Ingilizce baslik (istege bagli)
     */
    public function store(): void
    {
        $this->guard(function () {
            $pdo = $this->db->pdo();
            $table = $this->table($pdo);
            $baslik = trim((string) $this->request->input('baslik', ''));
            if ($baslik === '') {
                throw new HttpException('Baslik zorunludur.', 'VALIDATION', 422);
            }
            $basliken = trim((string) $this->request->input('basliken', ''));

            // Ayni baslik varsa yenisi eklenmez, mevcut kayit doner (ilan ekraninda cift kayit olmasin).
            $existing = $pdo->prepare("SELECT TOP 1 id, baslik FROM dbo.{$table} WHERE LTRIM(RTRIM(baslik)) = :baslik");
            $existing->execute([':baslik' => $baslik]);
            $row = $existing->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $this->response->success(['message' => 'Bu baslik zaten var', 'id' => (int) $row['id'], 'baslik' => (string) $row['baslik'], 'existing' => true]);
                return;
            }

            $next = (int) $pdo->query("SELECT ISNULL(MAX(siralama), 0) + 1 FROM dbo.{$table}")->fetchColumn();
            $stmt = $pdo->prepare(
                "INSERT INTO dbo.{$table} (baslik, basliken, siralama, aktif) OUTPUT INSERTED.id VALUES (:baslik, :basliken, :siralama, 1)"
            );
            $stmt->execute([':baslik' => $baslik, ':basliken' => $basliken === '' ? null : $basliken, ':siralama' => $next]);

            $this->response->success(['message' => 'Eklendi', 'id' => (int) $stmt->fetchColumn(), 'baslik' => $baslik, 'existing' => false]);
        });
    }

    // Veritabani hatasi genel "beklenmeyen hata" yerine aciklamasiyla doner (sebep panelde gorunsun).
    private function guard(callable $fn): void
    {
        try {
            $fn();
        } catch (\PDOException $e) {
            throw new HttpException('Veritabani hatasi: ' . $e->getMessage(), 'DB_ERROR', 500);
        }
    }

    private function table(PDO $pdo): string
    {
        $kind = strtolower(trim((string) $this->request->query('kind', $this->request->input('kind', ''))));
        if (!isset(self::TABLES[$kind])) {
            throw new HttpException('kind included ya da excluded olmalidir.', 'VALIDATION', 422);
        }
        $table = self::TABLES[$kind];

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = :t");
        $stmt->execute([':t' => $table]);
        if ((int) $stmt->fetchColumn() === 0) {
            throw new HttpException("dbo.{$table} tablosu bu sitede yok.", 'NOT_FOUND', 404);
        }

        return $table;
    }
}
