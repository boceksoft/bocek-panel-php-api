<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use PDO;

/*
 * Rezervasyon detayındaki "POS" seçimi için seçenekler ve rezervasyonun seçili POS'u. Sadece okuma.
 *   GET /backend-api/virtual-pos?id=99187
 *   GET /backend-api/virtual-pos?site=1        -> yeni rezervasyon (id yok): seçenekler + sitenin varsayılan POS'u
 *   GET /backend-api/virtual-pos?site=1&homeId=12 -> villa bazlı ödeme ayarı varsa villanın POS / taksit varsayılanı
 *
 * Yapı rezervasyona göre seçilir (panel siparis_detaylari.asp "Kiralama Ödeme Bilgileri"):
 *   - kayitlar.isNewSite = 1 (React site) -> config reservation_pos.new_site (varsayılan Finance.VirtualPos)
 *   - diğerleri                         -> config reservation_pos.legacy (her panelde farklı, app.local.php ile ayarlanır)
 * POS sadece reservation_pos.editable_statuses durumlarında değiştirilebilir; onaylı (3) ve kartlı
 * rezervasyonda kilitli gösterilir; diğer durumlarda gösterilmez (gorunur = false).
 */
final class VirtualPosController extends Controller
{
    /**
     * @Get
     * @query id int Rezervasyon kimliği (yoksa yeni rezervasyon için seçenekler döner)
     * @query site int Yeni rezervasyonun sitesi (id yokken; varsayılan 1)
     * @query homeId int Yeni rezervasyonun villası (id yokken; isteğe bağlı): villa bazlı ödeme ayarı varsayılanı ezer
     */
    public function index(): void
    {
        $id = (int) $this->request->query('id', 0);
        if ($id <= 0) {
            $this->forNewReservation();
            return;
        }

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT * FROM kayitlar WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $reservation = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$reservation) {
            throw new HttpException('Belirtilen ID ile rezervasyon bulunamadı.', 'NOT_FOUND', 404);
        }

        $stmt = $pdo->prepare('SELECT TOP 1 durum FROM dolu WHERE kayitid = :id');
        $stmt->execute([':id' => $id]);
        $doluRow = $stmt->fetch(PDO::FETCH_ASSOC);
        $status = $this->normalizeStatus($doluRow ? $doluRow['durum'] : null);

        $settings = $this->settings();
        $isNewSite = $this->truthy($reservation['isNewSite'] ?? null);
        $structure = $isNewSite ? 'new_site' : 'legacy';
        $config = $settings[$structure];

        $siteId = (int) ($reservation['site'] ?? 1);
        $selectedColumn = $this->column($config['selected_column'] ?? '');
        $selectedId = null;
        if ($selectedColumn !== '' && isset($reservation[$selectedColumn]) && is_numeric($reservation[$selectedColumn])) {
            $selectedId = (int) $reservation[$selectedColumn];
        }

        // Görünürlük/kilit (panel): 0,1,2,6 -> değiştirilebilir; 3 + kart (odeme = 1) -> kilitli; diğerleri gizli.
        $editableStatuses = array_map('intval', (array) $settings['editable_statuses']);
        $cardPayment = (int) ($reservation['odeme'] ?? 0) === 1;
        $editable = $status !== null && in_array($status, $editableStatuses, true);
        $locked = !$editable && $status === 3 && $cardPayment;

        $options = $this->filterHidden(
            $this->options($pdo, $config),
            $settings['hidden_ids_by_site'][$siteId] ?? ($settings['hidden_ids_by_site'][(string) $siteId] ?? []),
            $selectedId
        );

        // İyzico Pos (Aktif/Pasif): panelde sadece değiştirilebilir durumlarda gösterilir.
        $iyzico = null;
        $iyzicoColumn = $this->column($config['iyzico_column'] ?? '');
        if ($iyzicoColumn !== '' && array_key_exists($iyzicoColumn, $reservation) && $editable) {
            $iyzico = ['aktif' => $this->truthy($reservation[$iyzicoColumn])];
        }

        $this->response->success([
            'yapi' => $structure,
            'isNewSite' => $isNewSite,
            'durum' => $status,
            'gorunur' => $editable || $locked,
            'kilitli' => $locked,
            'seciliId' => $selectedId,
            'secenekler' => $options,
            'iyzico' => $iyzico,
            'taksit' => $this->installmentOfReservation($reservation),
        ]);
    }

    /**
     * Rezervasyonun taksit izni (kayitlar.taksit) ve taksitli POS'u (kayitlar.InstallmentVirtualPosId; 0/NULL = Otomatik).
     * Kolonlardan biri yoksa null (ekranda gösterilmez).
     *
     * maxTaksit: kayitlar.MaxInstallmentCount (tüm POS'lar; null = sınır yok). ziraatPayMaxTaksit: kayitlar.ZiraatPayMaxInstallmentCount
     * (sadece ZiraatPay). Kolon yoksa alan dönmez (ekranda gösterilmez).
     *
     * @return array{izin:bool,posId:int,maxTaksit?:?int,ziraatPayMaxTaksit?:?int}|null
     */
    private function installmentOfReservation(array $reservation): ?array
    {
        $row = array_change_key_case($reservation, CASE_LOWER);
        if (!array_key_exists('taksit', $row) || !array_key_exists('installmentvirtualposid', $row)) {
            return null;
        }

        $result = [
            'izin' => $this->truthy($row['taksit']),
            'posId' => max(0, (int) ($row['installmentvirtualposid'] ?? 0)),
        ];
        if (array_key_exists('maxinstallmentcount', $row)) {
            $result['maxTaksit'] = $this->installmentCount($row['maxinstallmentcount']);
        }
        if (array_key_exists('ziraatpaymaxinstallmentcount', $row)) {
            $result['ziraatPayMaxTaksit'] = $this->installmentCount($row['ziraatpaymaxinstallmentcount']);
        }

        return $result;
    }

    /** Taksit sayısı 1-12; boş / 0 / geçersiz = null. */
    private function installmentCount($value): ?int
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        $value = (int) $value;

        return $value >= 1 ? min(12, $value) : null;
    }

    /**
     * Yeni rezervasyon: sitenin varsayılan taksit izni / taksitli POS'u (genel; Tanımlamalar > Ödeme Ayarları).
     * kayitlar'da kolonlar yoksa null.
     *
     * @return array{izin:bool,posId:int}|null
     */
    private function installmentDefaults(PDO $pdo): ?array
    {
        $stmt = $pdo->query("SELECT CASE WHEN COL_LENGTH('dbo.kayitlar', 'taksit') IS NULL OR COL_LENGTH('dbo.kayitlar', 'InstallmentVirtualPosId') IS NULL THEN 0 ELSE 1 END");
        if ((int) $stmt->fetchColumn() !== 1) {
            return null;
        }
        $result = ['izin' => false, 'posId' => 0, 'maxTaksit' => null];
        try {
            $row = $pdo->query('SELECT TOP 1 * FROM genel')->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            return $result;
        }
        $row = array_change_key_case($row, CASE_LOWER);
        $result['izin'] = $this->truthy($row['defaultinstallment'] ?? null);
        $result['posId'] = max(0, (int) ($row['defaultinstallmentvirtualposid'] ?? 0));
        // Genel taksit sınırı yok (villa ayarı forNewReservation'da yazılır); ZiraatPay sınırı genel'den (reservations-create ile aynı).
        $result['maxTaksit'] = null;
        if (array_key_exists('ziraatpaymaxinstallmentcount', $row)) {
            $result['ziraatPayMaxTaksit'] = $this->installmentCount($row['ziraatpaymaxinstallmentcount']);
        }

        return $result;
    }

    /**
     * Yeni rezervasyon (/rezervasyonlar/yeni): durum yok, POS seçilebilir. Seçili POS, reservations-create'in
     * yazdığı varsayılandır (genel{dbtable}.DefaultVirtualPosId, yoksa genel). Yeni kayıt eski yapıyla (legacy) açılır.
     */
    private function forNewReservation(): void
    {
        $pdo = $this->db->pdo();
        $siteId = (int) $this->request->query('site', 1);
        if ($siteId <= 0) {
            $siteId = 1;
        }

        $settings = $this->settings();
        $config = $settings['legacy'];
        // Villa seçiliyse villa bazlı ödeme ayarı (Normal mod) sitenin varsayılanını ezer (reservations-create ile aynı kural).
        $homePayment = \App\Support\HomePaymentSettings::overrides($pdo, max(0, (int) $this->request->query('homeId', 0)));
        $defaultId = $homePayment['virtualPosId'] ?? $this->defaultVirtualPos($pdo, $siteId);
        $installment = $this->installmentDefaults($pdo);
        if ($installment !== null) {
            if ($homePayment['installment'] !== null) {
                $installment['izin'] = $homePayment['installment'];
            }
            if ($homePayment['installmentVirtualPosId'] !== null) {
                $installment['posId'] = $homePayment['installmentVirtualPosId'];
            }
            if ($homePayment['maxInstallmentCount'] !== null) {
                $installment['maxTaksit'] = $homePayment['maxInstallmentCount'];
            }
        }

        $options = $this->filterHidden(
            $this->options($pdo, $config),
            $settings['hidden_ids_by_site'][$siteId] ?? ($settings['hidden_ids_by_site'][(string) $siteId] ?? []),
            $defaultId
        );

        $this->response->success([
            'yapi' => 'legacy',
            'isNewSite' => false,
            'durum' => null,
            'gorunur' => true,
            'kilitli' => false,
            'seciliId' => $defaultId,
            'secenekler' => $options,
            'iyzico' => null,
            'taksit' => $installment,
        ]);
    }

    /** Sitenin varsayılan sanal POS'u (ReservationsCreateController::defaultVirtualPos ile aynı kural); yoksa null. */
    private function defaultVirtualPos(PDO $pdo, int $siteId): ?int
    {
        $suffix = '';
        try {
            $stmt = $pdo->prepare('SELECT TOP 1 dbtable FROM sites WHERE id = :id');
            $stmt->execute([':id' => $siteId]);
            $value = trim((string) ($stmt->fetchColumn() ?: ''));
            if (preg_match('/^_[A-Za-z0-9]+$/', $value) === 1) {
                $suffix = $value;
            }
        } catch (\Throwable $e) {
            $suffix = '';
        }

        foreach (array_unique([$suffix, '']) as $tableSuffix) {
            $stmt = $pdo->prepare('SELECT CASE WHEN COL_LENGTH(:table, \'DefaultVirtualPosId\') IS NULL THEN 0 ELSE 1 END');
            $stmt->execute([':table' => 'dbo.genel' . $tableSuffix]);
            if ((int) $stmt->fetchColumn() !== 1) {
                continue;
            }
            try {
                $row = $pdo->query('SELECT TOP 1 DefaultVirtualPosId AS pos FROM genel' . $tableSuffix)->fetch(PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                continue;
            }
            $pos = (int) ($row['pos'] ?? 0);

            return $pos > 0 ? $pos : null;
        }

        return null;
    }

    /** config reservation_pos: app.php varsayılanı + app.local.php (alt anahtarlar tek tek ezilir). */
    private function settings(): array
    {
        $defaults = [
            'new_site' => [
                'options' => [],
                'options_query' => 'SELECT Id AS id, Name AS name FROM Finance.VirtualPos ORDER BY Id',
                'selected_column' => 'VirtualPosId',
                'iyzico_column' => '',
            ],
            'legacy' => [
                'options' => [],
                'options_query' => 'SELECT Id AS id, Name AS name FROM Finance.VirtualPos ORDER BY Id',
                'selected_column' => 'VirtualPosId',
                'iyzico_column' => 'iyzico_odeme',
            ],
            // app.local.php reservation_pos'u bütün olarak ezer; yazılmayan alt anahtarlar app.php ile aynı kalsın.
            'hidden_ids_by_site' => [3 => [1, 2, 3]],
            'editable_statuses' => [0, 1, 2, 6],
        ];
        $custom = $this->app['reservation_pos'] ?? [];
        if (!is_array($custom)) {
            return $defaults;
        }
        foreach (['new_site', 'legacy'] as $key) {
            if (isset($custom[$key]) && is_array($custom[$key])) {
                $defaults[$key] = array_merge($defaults[$key], $custom[$key]);
            }
        }
        foreach (['hidden_ids_by_site', 'editable_statuses'] as $key) {
            if (isset($custom[$key]) && is_array($custom[$key])) {
                $defaults[$key] = $custom[$key];
            }
        }

        return $defaults;
    }

    /**
     * Seçenekler: config 'options' doluysa sabit liste ([id => ad]), değilse 'options_query'
     * (ilk iki kolon ya da id/name alias'ları). Tablo yoksa ya da sorgu hatalıysa boş liste.
     *
     * @return array<int, array{id:int, ad:string}>
     */
    private function options(PDO $pdo, array $config): array
    {
        $list = [];
        if (!empty($config['options']) && is_array($config['options'])) {
            foreach ($config['options'] as $key => $value) {
                if (is_array($value)) {
                    $list[] = ['id' => (int) ($value['id'] ?? 0), 'ad' => trim((string) ($value['ad'] ?? $value['name'] ?? ''))];
                } else {
                    $list[] = ['id' => (int) $key, 'ad' => trim((string) $value)];
                }
            }

            return $list;
        }

        $query = trim((string) ($config['options_query'] ?? ''));
        if ($query === '') {
            return [];
        }
        try {
            $rows = $pdo->query($query)->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return [];
        }
        foreach ($rows as $row) {
            $lower = array_change_key_case($row, CASE_LOWER);
            $values = array_values($row);
            $rowId = $lower['id'] ?? ($values[0] ?? 0);
            $name = $lower['name'] ?? ($lower['ad'] ?? ($values[1] ?? ''));
            $list[] = ['id' => (int) $rowId, 'ad' => trim((string) $name)];
        }

        return $list;
    }

    /** Panel: bazı sitelerde belirli POS'lar, rezervasyonda seçili değilse listelenmez (site 3: 1, 2, 3). */
    private function filterHidden(array $options, $hiddenIds, $selectedId): array
    {
        $hidden = array_map('intval', is_array($hiddenIds) ? $hiddenIds : []);
        if (!$hidden) {
            return $options;
        }

        return array_values(array_filter($options, function ($option) use ($hidden, $selectedId) {
            return !in_array($option['id'], $hidden, true) || $option['id'] === $selectedId;
        }));
    }

    /** Config'ten gelen kolon adı: sadece harf/rakam/alt çizgi. */
    private function column($name): string
    {
        $name = trim((string) $name);

        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) ? $name : '';
    }

    /** @param mixed $value */
    private function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $value = strtolower(trim((string) $value));

        return $value === '1' || $value === 'true';
    }
}
