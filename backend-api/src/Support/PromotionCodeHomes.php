<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\HttpException;
use PDO;

/*
 * Villa bazli promosyon kodu (config promotion_code_homes, varsayilan kapali; her panelde yok).
 * Tablo dbo.promotionCodeHomes (promotionCodeId, homeId): koda bagli satir yoksa kod tum villalarda gecerlidir,
 * satir varsa sadece o villalarda. Tablo setup-collums.sql ile olusur.
 * Config kapaliyken tablo hic okunmaz: kodlar eskisi gibi tum villalarda gecerli, panelde villa secimi yok.
 * Kullanan yerler: PromotionCodesController (liste / kayit), CalculateController::promotionCode (fiyat hesabi).
 */
final class PromotionCodeHomes
{
    public const TABLE = 'promotionCodeHomes';

    // Tek kodda secilebilecek en fazla villa (IN listesi ve istek boyutu icin).
    public const MAX_HOMES = 5000;

    /** @param array<string,mixed> $app */
    public static function enabled(array $app): bool
    {
        return !empty($app['promotion_code_homes']);
    }

    public static function tableExists(PDO $pdo): bool
    {
        return (bool) $pdo->query("SELECT CASE WHEN OBJECT_ID(N'[dbo].[" . self::TABLE . "]', N'U') IS NULL THEN 0 ELSE 1 END")->fetchColumn();
    }

    /** Config acik ve tablo var: villa kisiti uygulanir. */
    public static function active(PDO $pdo, array $app): bool
    {
        return self::enabled($app) && self::tableExists($pdo);
    }

    /**
     * Kod bu villada kullanilabilir mi: kodun villa satiri yoksa (tum villalar) ya da villa listedeyse.
     * Ozellik kapaliysa her zaman true.
     *
     * @param array<string,mixed> $app
     */
    public static function allows(PDO $pdo, array $app, int $promotionCodeId, int $homeId): bool
    {
        if (!self::active($pdo, $app)) return true;
        $stmt = $pdo->prepare('SELECT COUNT(*) AS total, SUM(CASE WHEN homeId = :home THEN 1 ELSE 0 END) AS matched
            FROM dbo.' . self::TABLE . ' WHERE promotionCodeId = :code');
        $stmt->execute(['home' => $homeId, 'code' => $promotionCodeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return (int) ($row['total'] ?? 0) === 0 || (int) ($row['matched'] ?? 0) > 0;
    }

    /** @return array<int,int[]> promotionCodeId => homeId listesi */
    public static function all(PDO $pdo): array
    {
        $map = [];
        foreach ($pdo->query('SELECT promotionCodeId, homeId FROM dbo.' . self::TABLE . ' ORDER BY homeId')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['promotionCodeId']][] = (int) $row['homeId'];
        }
        return $map;
    }

    /**
     * Istekteki homeIds'i dogrular: tam sayi dizisi, tekrarsiz, homes'ta var.
     *
     * @param mixed $raw
     * @return int[]
     */
    public static function normalize(PDO $pdo, $raw): array
    {
        if (!is_array($raw)) throw new HttpException('homeIds bir dizi olmalidir.', 'VALIDATION', 422);
        $ids = [];
        foreach ($raw as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT);
            if ($id === false || $id <= 0) throw new HttpException('Gecersiz villa ID.', 'VALIDATION', 422);
            $ids[$id] = $id;
        }
        $ids = array_values($ids);
        if (count($ids) > self::MAX_HOMES) {
            throw new HttpException('Bir koda en fazla ' . self::MAX_HOMES . ' villa secilebilir.', 'VALIDATION', 422);
        }
        if ($ids === []) return [];

        $found = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = $pdo->query('SELECT id FROM dbo.homes WHERE id IN (' . implode(',', $chunk) . ')')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $id) $found[(int) $id] = true;
        }
        $missing = array_values(array_filter($ids, function (int $id) use ($found): bool { return !isset($found[$id]); }));
        if ($missing !== []) {
            throw new HttpException('Villa bulunamadi: ' . implode(', ', array_slice($missing, 0, 10)), 'VALIDATION', 422);
        }
        return $ids;
    }

    /**
     * Kodun villalarini verilen liste ile degistirir (bos liste = tum villalar). Cagiranin transaction'i icinde calisir.
     *
     * @param int[] $homeIds
     */
    public static function replace(PDO $pdo, int $promotionCodeId, array $homeIds): void
    {
        $pdo->prepare('DELETE FROM dbo.' . self::TABLE . ' WHERE promotionCodeId = :id')->execute(['id' => $promotionCodeId]);
        if ($homeIds === []) return;
        $insert = $pdo->prepare('INSERT INTO dbo.' . self::TABLE . ' (promotionCodeId, homeId) VALUES (:code, :home)');
        foreach ($homeIds as $homeId) {
            $insert->execute(['code' => $promotionCodeId, 'home' => $homeId]);
        }
    }

    /** Kod silinince villa satirlari da silinir (ozellik kapali olsa da, tablo varsa). */
    public static function deleteForCode(PDO $pdo, int $promotionCodeId): void
    {
        if (!self::tableExists($pdo)) return;
        $pdo->prepare('DELETE FROM dbo.' . self::TABLE . ' WHERE promotionCodeId = :id')->execute(['id' => $promotionCodeId]);
    }
}
