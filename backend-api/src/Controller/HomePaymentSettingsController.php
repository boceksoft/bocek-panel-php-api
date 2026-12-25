<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\HomePaymentSettings;
use PDO;

/*
 * Villa bazli odeme ayarlari (ilan duzenle > Odeme Ayarlari). Tablo dbo.HomePaymentSettings (setup-collums.sql).
 *   Bolum sadece config home_payment_settings acikken gosterilir (varsayilan kapali; Villacınız ve Villavillam). Kapaliyken
 *   update FEATURE_DISABLED doner; kayitli ayarlar silinmez.
 *   GET  /backend-api/home-payment-settings/status               -> { enabled } (DB'ye gitmez)
 *   GET  /backend-api/home-payment-settings?homeId=12            -> { supported, homeId, bookableDirectly, normal, directly,
 *                                                                    siteDefaults, posOptions, bankSupported, bankOptions }
 *   POST /backend-api/home-payment-settings/update               { homeId, mode: normal|directly, virtualPosId, installment,
 *                                                                  installmentVirtualPosId, maxInstallmentCount, bankAccountIds }
 *   GET  /backend-api/home-payment-settings/list                 -> villa ayari olan villalar (Odeme Ayarlari ekranindaki istisnalar)
 * Alan null = devral (Hemen Kirala -> villanin Normal ayari -> sitenin genel ayari). installmentVirtualPosId 0 = Otomatik.
 * Update gonderilen modun TUM alanlarini yazar (gonderilmeyen alan null = devral); hepsi null ise villanin o mod satiri silinir.
 * bankAccountIds: villaya ozel havale hesaplari (hesaplar.id listesi); govdede hic yoksa kayitli secim korunur. Rezervasyona
 * kopyalanmaz, bildirim gonderilirken okunur (kolon yoksa bankSupported = false).
 * Diger ayarlar rezervasyon olusurken kayitlar'a kopyalanir (site SendReservation, panel reservations-create); mevcut rezervasyonlar degismez.
 */
final class HomePaymentSettingsController extends Controller
{
    /**
     * Villa bazli odeme ayarlari bu sitede acik mi (config home_payment_settings). Panel bolumu buna gore gosterir.
     *
     * @Get("status")
     */
    public function status(): void
    {
        $this->response->success(['enabled' => $this->enabled()]);
    }

    /**
     * @Get
     * @query homeId int required Villa (homes.id)
     */
    public function index(): void
    {
        $pdo = $this->db->pdo();
        $homeId = $this->homeId((int) $this->request->query('homeId', 0));
        $this->assertHomeExists($pdo, $homeId);

        $supported = HomePaymentSettings::tableExists($pdo);
        $rows = HomePaymentSettings::rows($pdo, $homeId);

        $this->response->success([
            'supported' => $supported,
            'homeId' => $homeId,
            'bookableDirectly' => $this->bookableDirectly($pdo, $homeId),
            'normal' => (object) $rows['normal'],
            'directly' => (object) $rows['directly'],
            'siteDefaults' => (object) HomePaymentSettings::siteDefaults($pdo),
            'posOptions' => $this->posOptions($pdo),
            'bankSupported' => HomePaymentSettings::bankAccountsSupported($pdo),
            'bankOptions' => $this->bankOptions($pdo),
        ]);
    }

    /**
     * @Post("update")
     * @body homeId int required Villa (homes.id)
     * @body mode string required normal | directly (Hemen Kirala)
     * @body virtualPosId int|null Varsayilan POS (Finance.VirtualPos.Id); null = devral
     * @body installment bool|null Taksite izin; null = devral
     * @body installmentVirtualPosId int|null Taksitli POS; 0 = Otomatik, null = devral
     * @body maxInstallmentCount int|null En fazla taksit (1-12); null = devral
     * @body bankAccountIds int[]|null Havale hesaplari (hesaplar.id); null / bos = devral, gonderilmezse degismez
     */
    public function update(): void
    {
        if (!$this->enabled()) {
            throw new HttpException('Villa bazlı ödeme ayarları bu sitede kapalı (Villa Kiralama > Config > home_payment_settings).', 'FEATURE_DISABLED', 403);
        }

        $pdo = $this->db->pdo();
        if (!HomePaymentSettings::tableExists($pdo)) {
            throw new HttpException('Bu kurulumda villa ödeme ayarları tablosu yok (setup-collums.sql çalıştırılmalı).', 'NOT_SUPPORTED', 422);
        }

        $body = $this->request->json();
        $homeId = $this->homeId((int) ($body['homeId'] ?? 0));
        $this->assertHomeExists($pdo, $homeId);

        $modeName = (string) ($body['mode'] ?? '');
        if ($modeName !== 'normal' && $modeName !== 'directly') {
            throw new HttpException('mode normal ya da directly olmalıdır.', 'VALIDATION', 422);
        }
        $mode = $modeName === 'directly' ? HomePaymentSettings::MODE_DIRECTLY : HomePaymentSettings::MODE_NORMAL;

        $values = $this->validatedValues($pdo, $body);
        $bankSupported = HomePaymentSettings::bankAccountsSupported($pdo);
        if (array_key_exists('bankAccountIds', $body)) {
            $values['bankAccountIds'] = $this->validatedBankIds($pdo, $body['bankAccountIds'], $bankSupported);
        } else {
            $values['bankAccountIds'] = HomePaymentSettings::rows($pdo, $homeId)[$modeName]['bankAccountIds'];
        }
        $userName = mb_substr(trim((string) $this->request->input('kullanici_adi', '')), 0, 150);

        $allNull = true;
        foreach ($values as $value) {
            if ($value !== null) {
                $allNull = false;
                break;
            }
        }

        $table = 'dbo.[' . HomePaymentSettings::TABLE . ']';
        if ($allNull) {
            $stmt = $pdo->prepare('DELETE FROM ' . $table . ' WHERE HomeId = :home AND Mode = :mode');
            $stmt->execute([':home' => $homeId, ':mode' => $mode]);
        } else {
            $params = [
                ':home' => $homeId,
                ':mode' => $mode,
                ':pos' => $values['virtualPosId'],
                ':inst' => $values['installment'] === null ? null : ($values['installment'] ? 1 : 0),
                ':instPos' => $values['installmentVirtualPosId'],
                ':max' => $values['maxInstallmentCount'],
                ':user' => $userName !== '' ? $userName : null,
            ];
            if ($bankSupported) {
                $params[':banks'] = $values['bankAccountIds'] !== null ? implode(',', $values['bankAccountIds']) : null;
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE HomeId = :home AND Mode = :mode');
            $stmt->execute([':home' => $homeId, ':mode' => $mode]);
            if ((int) $stmt->fetchColumn() > 0) {
                $sql = 'UPDATE ' . $table . ' SET VirtualPosId = :pos, Installment = :inst, InstallmentVirtualPosId = :instPos,
                        MaxInstallmentCount = :max,' . ($bankSupported ? ' BankAccountIds = :banks,' : '') . ' UpdatedAt = GETDATE(), UpdatedBy = :user WHERE HomeId = :home AND Mode = :mode';
            } else {
                $sql = 'INSERT INTO ' . $table . ' (HomeId, Mode, VirtualPosId, Installment, InstallmentVirtualPosId, MaxInstallmentCount,' . ($bankSupported ? ' BankAccountIds,' : '') . ' UpdatedAt, UpdatedBy)
                        VALUES (:home, :mode, :pos, :inst, :instPos, :max,' . ($bankSupported ? ' :banks,' : '') . ' GETDATE(), :user)';
            }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        }

        $rows = HomePaymentSettings::rows($pdo, $homeId);
        $this->response->success([
            'message' => 'Villa ödeme ayarları kaydedildi.',
            'normal' => (object) $rows['normal'],
            'directly' => (object) $rows['directly'],
        ]);
    }

    /**
     * @Get("list")
     */
    public function homes(): void
    {
        $pdo = $this->db->pdo();
        if (!HomePaymentSettings::tableExists($pdo)) {
            $this->response->success(['supported' => false, 'items' => []]);
            return;
        }

        $stmt = $pdo->query('SELECT s.*, ' . $this->homeTitleSql('h', 'h.baslik') . ' AS baslik, h.evkodu
            FROM dbo.[' . HomePaymentSettings::TABLE . '] s
            INNER JOIN homes h ON h.id = s.HomeId
            WHERE ' . $this->homesNotDeletedSql($pdo, 'h') . '
            ORDER BY h.baslik, s.Mode');
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $homeId = (int) $row['HomeId'];
            if (!isset($items[$homeId])) {
                $items[$homeId] = [
                    'homeId' => $homeId,
                    'name' => trim((string) ($row['baslik'] ?? '')),
                    'code' => trim((string) ($row['evkodu'] ?? '')),
                    'normal' => null,
                    'directly' => null,
                ];
            }
            $key = (int) $row['Mode'] === HomePaymentSettings::MODE_DIRECTLY ? 'directly' : 'normal';
            $items[$homeId][$key] = $this->rowValues($row);
        }

        $this->response->success([
            'supported' => true,
            'siteDefaults' => (object) HomePaymentSettings::siteDefaults($pdo),
            'posOptions' => $this->posOptions($pdo),
            'items' => array_values($items),
        ]);
    }

    private function enabled(): bool
    {
        return !empty($this->app['home_payment_settings']);
    }

    /** @return array<string,mixed> */
    private function rowValues(array $row): array
    {
        $row = array_change_key_case($row, CASE_LOWER);
        $pos = $row['virtualposid'] ?? null;
        $instPos = $row['installmentvirtualposid'] ?? null;
        $max = $row['maxinstallmentcount'] ?? null;

        return [
            'virtualPosId' => $pos === null ? null : (int) $pos,
            'installment' => ($row['installment'] ?? null) === null ? null : (int) $row['installment'] === 1,
            'installmentVirtualPosId' => $instPos === null ? null : (int) $instPos,
            'maxInstallmentCount' => $max === null ? null : (int) $max,
            'bankAccountIds' => HomePaymentSettings::parseIds($row['bankaccountids'] ?? null),
        ];
    }

    /** @return array<string,mixed> */
    private function validatedValues(PDO $pdo, array $body): array
    {
        $posIds = array_column($this->posOptions($pdo), 'id');
        $values = HomePaymentSettings::emptyValues();

        $pos = $this->nullableInt($body['virtualPosId'] ?? null);
        if ($pos !== null) {
            if (!in_array($pos, $posIds, true)) {
                throw new HttpException('Seçilen POS bulunamadı.', 'VALIDATION', 422);
            }
            $values['virtualPosId'] = $pos;
        }

        $installment = $body['installment'] ?? null;
        if ($installment !== null && $installment !== '') {
            $values['installment'] = filter_var($installment, FILTER_VALIDATE_BOOLEAN);
        }

        $instPos = $this->nullableInt($body['installmentVirtualPosId'] ?? null);
        if ($instPos !== null) {
            if ($instPos < 0 || ($instPos > 0 && !in_array($instPos, $posIds, true))) {
                throw new HttpException('Seçilen taksitli POS bulunamadı.', 'VALIDATION', 422);
            }
            $values['installmentVirtualPosId'] = $instPos;
        }

        $max = $this->nullableInt($body['maxInstallmentCount'] ?? null);
        if ($max !== null) {
            if ($max < 1 || $max > 12) {
                throw new HttpException('Taksit sınırı 1 ile 12 arasında olmalıdır.', 'VALIDATION', 422);
            }
            $values['maxInstallmentCount'] = $max;
        }

        return $values;
    }

    /** @return array<int,int>|null */
    private function validatedBankIds(PDO $pdo, $raw, bool $supported): ?array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }
        if (!is_array($raw)) {
            throw new HttpException('bankAccountIds liste olmalıdır.', 'VALIDATION', 422);
        }
        if (!$supported) {
            throw new HttpException('Bu kurulumda villa havale hesapları kolonu yok (setup-collums.sql çalıştırılmalı).', 'NOT_SUPPORTED', 422);
        }

        // Silinmis hesaplar secimden duser.
        $ids = array_values(array_intersect(
            HomePaymentSettings::parseIds(implode(',', array_filter($raw, 'is_scalar'))) ?? [],
            array_column($this->bankOptions($pdo), 'id')
        ));
        if ($ids === []) {
            throw new HttpException('Seçilen banka hesabı bulunamadı.', 'VALIDATION', 422);
        }
        if (strlen(implode(',', $ids)) > 500) {
            throw new HttpException('Çok fazla banka hesabı seçildi.', 'VALIDATION', 422);
        }

        return $ids;
    }

    private function nullableInt($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            throw new HttpException('Sayısal bir değer bekleniyordu.', 'VALIDATION', 422);
        }

        return (int) $value;
    }

    private function homeId(int $homeId): int
    {
        if ($homeId <= 0) {
            throw new HttpException('Geçerli bir villa (homeId) girilmelidir.', 'VALIDATION', 422);
        }

        return $homeId;
    }

    private function assertHomeExists(PDO $pdo, int $homeId): void
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM homes WHERE id = :id');
        $stmt->execute([':id' => $homeId]);
        if ((int) $stmt->fetchColumn() === 0) {
            throw new HttpException('Villa bulunamadı.', 'NOT_FOUND', 404);
        }
    }

    /** Villanin Hemen Kirala bayragi (KiralamaTakvimi.CalendarHomes.BookableDirectly); kolon / baglanti yoksa null. */
    private function bookableDirectly(PDO $pdo, int $homeId): ?bool
    {
        try {
            if (!\App\Support\SchemaColumns::exists($pdo, 'KiralamaTakvimi.CalendarHomes', 'BookableDirectly')) {
                return null;
            }
            $stmt = $pdo->prepare('SELECT TOP 1 BookableDirectly FROM KiralamaTakvimi.CalendarHomes WHERE homesId = :id');
            $stmt->execute([':id' => $homeId]);
            $value = $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return null;
        }
        if ($value === false) {
            return null;
        }

        return (int) $value === 1;
    }

    /**
     * Sitenin banka hesaplari (hesaplar, kullanici = 0). Config reservation_mail.active_bank_accounts_only aciksa bildirimdeki
     * gibi sadece aktif olanlar.
     *
     * @return array<int,array{id:int,name:string,accountName:string,iban:string}>
     */
    private function bankOptions(PDO $pdo): array
    {
        $activeOnly = !empty($this->app['reservation_mail']['active_bank_accounts_only']);
        try {
            $rows = $pdo->query('SELECT * FROM hesaplar WHERE kullanici = 0' . ($activeOnly ? ' AND aktif = 1' : '')
                . ' ORDER BY siralama ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }

        $options = [];
        foreach ($rows as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            $iban = '';
            foreach (['iban_tl', 'iban_euro', 'iban_dolar', 'iban_pound'] as $column) {
                $iban = trim((string) ($row[$column] ?? ''));
                if ($iban !== '') {
                    break;
                }
            }
            $options[] = [
                'id' => (int) $row['id'],
                'name' => trim((string) ($row['banka'] ?? '')),
                'accountName' => trim((string) ($row['hesap_adi'] ?? '')),
                'iban' => $iban,
            ];
        }

        return $options;
    }

    /** @return array<int,array{id:int,name:string}> Finance.VirtualPos (PaymentSettingsController ile ayni) */
    private function posOptions(PDO $pdo): array
    {
        try {
            $rows = $pdo->query('SELECT * FROM Finance.VirtualPos ORDER BY Id')->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }

        $options = [];
        foreach ($rows as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $options[] = ['id' => $id, 'name' => trim((string) ($row['name'] ?? ('POS ' . $id)))];
            }
        }

        return $options;
    }
}
