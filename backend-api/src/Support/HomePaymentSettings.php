<?php

declare(strict_types=1);

namespace App\Support;

use PDO;

/*
 * Villa bazli odeme ayarlari: dbo.HomePaymentSettings (setup-collums.sql). Villa basina en fazla iki satir:
 *   Mode 0 = Normal (talep / rezervasyon), Mode 1 = Hemen Kirala (CalendarHomes.BookableDirectly ile gelen rezervasyon).
 * Her alan NULL = devral. Cozum sirasi: Hemen Kirala -> villanin Normal satiri -> sitenin genel ayari (genel{dbtable}).
 * InstallmentVirtualPosId 0 = Otomatik (tum bankalar). Site API'leri ayni kurali dbo.fnHomePaymentSettings ile uygular.
 * BankAccountIds (havale hesaplari, hesaplar.id listesi) rezervasyona kopyalanmaz; bildirim gonderilirken okunur ve bildirim
 * ayarindaki hesap secimini ezer (ReservationdetailController mailBilgileri.villaBankaIds).
 * Kullanan yerler: HomePaymentSettingsController (panel ekrani), ReservationsCreateController ve VirtualPosController
 * (panelden acilan rezervasyon; Normal mod).
 */
final class HomePaymentSettings
{
    public const TABLE = 'HomePaymentSettings';

    public const MODE_NORMAL = 0;
    public const MODE_DIRECTLY = 1;

    // API alani => tablo kolonu
    public const FIELDS = [
        'virtualPosId' => 'VirtualPosId',
        'installment' => 'Installment',
        'installmentVirtualPosId' => 'InstallmentVirtualPosId',
        'maxInstallmentCount' => 'MaxInstallmentCount',
        'bankAccountIds' => 'BankAccountIds',
    ];

    public static function tableExists(PDO $pdo): bool
    {
        try {
            return (bool) $pdo->query("SELECT CASE WHEN OBJECT_ID(N'[dbo].[" . self::TABLE . "]', N'U') IS NULL THEN 0 ELSE 1 END")->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** BankAccountIds kolonu sonradan eklendi; setup calismamis kurulumda yoktur. */
    public static function bankAccountsSupported(PDO $pdo): bool
    {
        try {
            return SchemaColumns::exists($pdo, 'dbo.' . self::TABLE, 'BankAccountIds');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * "3,7" -> [3, 7]; bos / gecersiz -> null (devral).
     *
     * @return array<int,int>|null
     */
    public static function parseIds($value): ?array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $value)), static function (int $id): bool {
            return $id > 0;
        })));

        return $ids !== [] ? $ids : null;
    }

    /** Bos ayar: her alan null (devral). */
    public static function emptyValues(): array
    {
        return array_fill_keys(array_keys(self::FIELDS), null);
    }

    /**
     * Villanin ham satirlari (devralma uygulanmamis).
     *
     * @return array{normal:array<string,mixed>,directly:array<string,mixed>}
     */
    public static function rows(PDO $pdo, int $homeId): array
    {
        $result = ['normal' => self::emptyValues(), 'directly' => self::emptyValues()];
        if ($homeId <= 0 || !self::tableExists($pdo)) {
            return $result;
        }
        $stmt = $pdo->prepare('SELECT * FROM dbo.[' . self::TABLE . '] WHERE HomeId = :home');
        $stmt->execute([':home' => $homeId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (int) $row['Mode'] === self::MODE_DIRECTLY ? 'directly' : 'normal';
            $result[$key] = self::normalizeRow($row);
        }

        return $result;
    }

    /**
     * Villa katmaninda cozulmus deger (genel uygulanmaz): null alan = sitenin genel ayarini kullan.
     *
     * @return array<string,mixed>
     */
    public static function overrides(PDO $pdo, int $homeId, bool $directly = false): array
    {
        $rows = self::rows($pdo, $homeId);
        if (!$directly) {
            return $rows['normal'];
        }
        $merged = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $merged[$field] = $rows['directly'][$field] ?? $rows['normal'][$field];
        }

        return $merged;
    }

    /**
     * Sitenin genel ayari (Tanimlamalar > Odeme Ayarlari): once genel{suffix}, kolon yoksa genel.
     * installmentVirtualPosId 0 = Otomatik.
     *
     * @return array<string,mixed>
     */
    public static function siteDefaults(PDO $pdo, string $suffix = ''): array
    {
        $result = self::emptyValues();
        foreach (array_unique([$suffix, '']) as $tableSuffix) {
            if ($tableSuffix !== '' && preg_match('/^_[A-Za-z0-9]+$/', $tableSuffix) !== 1) {
                continue;
            }
            if (!SchemaColumns::exists($pdo, 'dbo.genel' . $tableSuffix, 'DefaultVirtualPosId')) {
                continue;
            }
            try {
                $row = $pdo->query('SELECT TOP 1 * FROM genel' . $tableSuffix)->fetch(PDO::FETCH_ASSOC) ?: [];
            } catch (\Throwable $e) {
                continue;
            }
            $row = array_change_key_case($row, CASE_LOWER);
            $pos = (int) ($row['defaultvirtualposid'] ?? 0);
            $result['virtualPosId'] = $pos > 0 ? $pos : null;
            $result['installment'] = array_key_exists('defaultinstallment', $row) && $row['defaultinstallment'] !== null
                ? (int) $row['defaultinstallment'] === 1
                : null;
            $result['installmentVirtualPosId'] = array_key_exists('defaultinstallmentvirtualposid', $row)
                ? max(0, (int) ($row['defaultinstallmentvirtualposid'] ?? 0))
                : null;
            // Genel taksit siniri sitede yok (ZiraatPay siniri POS'a ozel, ayrica uygulanir): villada bos = sinir yok.
            $result['maxInstallmentCount'] = null;

            return $result;
        }

        return $result;
    }

    /** @return array<string,mixed> */
    private static function normalizeRow(array $row): array
    {
        $row = array_change_key_case($row, CASE_LOWER);
        $int = static function ($value, int $min): ?int {
            if ($value === null || $value === '') return null;
            $value = (int) $value;
            return $value >= $min ? $value : null;
        };

        return [
            'virtualPosId' => $int($row['virtualposid'] ?? null, 1),
            'installment' => ($row['installment'] ?? null) === null ? null : (int) $row['installment'] === 1,
            'installmentVirtualPosId' => $int($row['installmentvirtualposid'] ?? null, 0),
            'maxInstallmentCount' => $int($row['maxinstallmentcount'] ?? null, 1),
            'bankAccountIds' => self::parseIds($row['bankaccountids'] ?? null),
        ];
    }
}
