<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\HeatingExtra;
use App\Support\HomesDiscountTypes;
use PDO;

/*
 * Emlak fiyatlandirma iliskili kayitlari.
 * Sezonlar, ekstra ucretler ve indirimler detail update akisi disinda ayri endpoint'lerden yonetilir.
 *
 * Endpointler:
 *   POST|PUT /backend-api/homes-management-prices/sezonlar?id={emlakId}&site={siteId}
 *   POST|PUT /backend-api/homes-management-prices/ekstra-ucretler?id={emlakId}
 *   POST|PUT /backend-api/homes-management-prices/indirimler?id={emlakId}&site={siteId}
 *   POST     /backend-api/homes-management-prices/indirimler?delete=1&indirimId={indirimId}
 *   POST     /backend-api/homes-management-prices/last-minute?id={emlakId}&site={siteId}&tarih1=&tarih2=&fiyat=
 *   POST     /backend-api/homes-management-prices/range-price?id={emlakId}&tarih1=&tarih2=&fiyat= (gecelik)
 *   POST     /backend-api/homes-management-prices/haftasonu?id={emlakId}&site={siteId}  hafta sonu fiyati ekle / guncelle / sil
 */
final class HomesManagementPricesController extends Controller
{
    /**
     * Emlak sezonlarini ekler veya gunceller.
     *
     * @Post("sezonlar")
     * @Put("sezonlar")
     * @query id int required Emlak ID
     * @query site int Site ID
     * @body id int required Emlak ID
     * @body sezonlar array Sezon satirlari
     */
    public function seasons(): void
    {
        $payload = $this->payload();
        $id = $this->resolveId($payload);
        $delete = $this->boolPayloadValue($payload, ['delete']);

        if ($delete) {
            $this->deleteSeasonFromPayload($payload);

            return;
        }

        if ($id <= 0) {
            throw new HttpException('Lutfen gecerli bir emlak ID gonderin.', 'VALIDATION', 422);
        }

        $rows = $this->sezonlarPayload($payload);
        if ($rows === []) {
            throw new HttpException('Eklenecek veya guncellenecek sezon bulunamadi.', 'VALIDATION', 422);
        }

        $pdo = $this->db->pdo();
        $this->assertHomeExists($pdo, $id);

        $pdo->beginTransaction();
        try {
            $result = $this->updateSezonlar($pdo, $id, $rows, $this->siteId($payload));
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw new HttpException('Sezon bilgileri kaydedilemedi.', 'DB_UPDATE_FAILED', 500, $e);
        }

        \App\Support\HomesCompletion::refresh($pdo, $id, $this->app);

        $seasonColumns = $this->sezonlarColumns($pdo);
        $this->response->success([
            'id' => $id,
            'updated' => $result['updated'] > 0,
            'updated_related_sections' => [
                'sezonlar' => $result['updated'],
            ],
            'skipped_related_rows' => $result['skipped'],
            // Sezon temizlik alanlari (temizlikFiyat / temizlikGece) bu surumde yaziliyor mu; frontend eski API'yi ayirt eder.
            'sezon_temizlik' => isset($seasonColumns['temizlikfiyat']) || isset($seasonColumns['temizlikgece']),
            // Sezon isitma alanlari: config (homes_season_heating / _off) acik ve kolon varsa yazilir.
            'sezon_isitma' => $this->seasonHeatingEnabled($seasonColumns, 'isitmaFiyat'),
            'sezon_isitma_hizmet_disi' => $this->seasonHeatingEnabled($seasonColumns, 'isitmaHizmetDisi'),
        ]);
    }

    /**
     * Hafta sonu fiyatlari (dbo.haftasonu; config homes_weekend_prices acik ve tablo varsa, orn. garantivillam).
     * Panel karsiligi: doldur.asp villahaftasonu_ekle, ajax.asp haftasonu_duzenle, sil.asp villa_haftasonu.
     * Fiyat gecelik ve villanin para biriminde; cuma / cumartesi / pazar o gecenin fiyatinin bu satirdan alinip
     * alinmayacagini belirler (site fonksiyonu Fn_yenifiyathesapla_tablo, Natsisa'da HomesPriceTable).
     * Yanit: villanin guncel hafta sonu satirlari.
     *
     * @Post("haftasonu")
     * @query id int required Emlak ID
     * @query site int Site ID (varsayilan 1)
     * @query haftasonuId int Guncellenecek / silinecek satir (yoksa yeni satir)
     * @query delete bool Satiri sil (haftasonuId gerekli)
     * @query tarih1 string Baslangic (gg.aa.yyyy ya da yyyy-aa-gg)
     * @query tarih2 string Bitis, dahil
     * @query fiyat float Gecelik fiyat
     * @query cuma bool Cuma gecesi
     * @query cumartesi bool Cumartesi gecesi
     * @query pazar bool Pazar gecesi
     */
    public function weekendPrices(): void
    {
        $payload = $this->payload();
        $id = $this->resolveId($payload);
        if ($id <= 0) {
            throw new HttpException('Lutfen gecerli bir emlak ID gonderin.', 'VALIDATION', 422);
        }

        $pdo = $this->db->pdo();
        if (!\App\Support\HomesPriceTable::weekendEnabled($pdo, $this->app)) {
            throw new HttpException(
                'Bu sitede hafta sonu fiyatlari kullanilmiyor (config homes_weekend_prices kapali ya da haftasonu tablosu yok).',
                'NOT_SUPPORTED',
                409
            );
        }
        $this->assertHomeExists($pdo, $id);
        $siteId = $this->siteId($payload);
        $rowId = $this->numericValue($payload, ['haftasonuId', 'weekendId']);

        if ($this->boolPayloadValue($payload, ['delete'])) {
            if ($rowId <= 0) {
                throw new HttpException('Silinecek hafta sonu fiyati secilmedi.', 'VALIDATION', 422);
            }
            $stmt = $pdo->prepare('DELETE FROM dbo.haftasonu WHERE id = :id AND emlak = :home');
            $stmt->execute([':id' => $rowId, ':home' => $id]);
            $this->respondWeekendPrices($pdo, $id, $siteId);

            return;
        }

        $startDate = $this->normalizeDate($this->firstPayloadValue($payload, ['tarih1', 'startDate']));
        $endDate = $this->normalizeDate($this->firstPayloadValue($payload, ['tarih2', 'endDate']));
        if ($startDate === '' || $endDate === '' || $this->compareDates($endDate, $startDate) < 0) {
            throw new HttpException('Gecerli bir tarih araligi gonderin.', 'VALIDATION', 422);
        }
        $priceRaw = str_replace(',', '.', trim((string) $this->firstPayloadValue($payload, ['fiyat', 'price'])));
        if (!is_numeric($priceRaw) || (float) $priceRaw <= 0) {
            throw new HttpException('Lutfen gecerli bir fiyat girin.', 'VALIDATION', 422);
        }
        $friday = $this->boolPayloadValue($payload, ['cuma']) ? 1 : 0;
        $saturday = $this->boolPayloadValue($payload, ['cumartesi']) ? 1 : 0;
        $sunday = $this->boolPayloadValue($payload, ['pazar']) ? 1 : 0;
        if ($friday + $saturday + $sunday === 0) {
            throw new HttpException('En az bir gece (Cuma, Cumartesi ya da Pazar) secin.', 'VALIDATION', 422);
        }

        // Panel tarihleri yyyy-aa-gg yaziyor (doldur.asp / ajax.asp).
        $params = [
            ':tarih1' => \DateTime::createFromFormat('d.m.Y', $startDate)->format('Y-m-d'),
            ':tarih2' => \DateTime::createFromFormat('d.m.Y', $endDate)->format('Y-m-d'),
            ':fiyat' => $priceRaw,
            ':cuma' => $friday,
            ':cumartesi' => $saturday,
            ':pazar' => $sunday,
            ':home' => $id,
        ];
        if ($rowId > 0) {
            $stmt = $pdo->prepare(
                'UPDATE dbo.haftasonu
                 SET tarih1 = :tarih1, tarih2 = :tarih2, fiyat = :fiyat, cuma = :cuma, cumartesi = :cumartesi, pazar = :pazar
                 WHERE id = :id AND emlak = :home'
            );
            $params[':id'] = $rowId;
            $stmt->execute($params);
            if ($stmt->rowCount() === 0) {
                throw new HttpException('Hafta sonu fiyati bulunamadi.', 'NOT_FOUND', 404);
            }
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO dbo.haftasonu (emlak, site, tarih1, tarih2, fiyat, cuma, cumartesi, pazar)
                 VALUES (:home, :site, :tarih1, :tarih2, :fiyat, :cuma, :cumartesi, :pazar)'
            );
            $params[':site'] = $siteId;
            $stmt->execute($params);
        }

        $this->respondWeekendPrices($pdo, $id, $siteId);
    }

    /**
     * Ek ucret tipi hasar depozitosu mu (HomesExtraPaymentTypes.Code ya da HomeColumnBase "hasar").
     *
     * @param array{id:int,code:string,name:string,home_column_base:string,is_included:int} $type
     */
    private function isDamageDepositType(array $type): bool
    {
        return ($type['code'] ?? '') === 'hasar' || ($type['home_column_base'] ?? '') === 'hasar';
    }

    private function isDamageDepositTypeId(PDO $pdo, int $typeId): bool
    {
        if ($typeId <= 0) {
            return false;
        }
        $stmt = $pdo->prepare('SELECT Code, HomeColumnBase FROM dbo.HomesExtraPaymentTypes WHERE ExtraPaymentTypeId = :id');
        $stmt->execute([':id' => $typeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }

        return strtolower(trim((string) ($row['Code'] ?? ''))) === 'hasar'
            || strtolower(trim((string) ($row['HomeColumnBase'] ?? ''))) === 'hasar';
    }

    /**
     * Villanin hasar depozitosu (eski panel emlak_duzenle.asp / sezonlar.asp: homes.hasar{sites.dbtable}, sayi).
     * Kolon yoksa yazilmaz.
     */
    private function updateHomeDamageDeposit(PDO $pdo, int $homeId, float $value): void
    {
        $column = $this->homeDamageDepositColumn($pdo);
        if ($column === '') {
            return;
        }
        $formatted = abs($value - round($value)) < 0.00001 ? (string) (int) round($value) : number_format($value, 2, '.', '');
        $stmt = $pdo->prepare("UPDATE homes SET [{$column}] = :value WHERE id = :id");
        $stmt->execute([':value' => $formatted, ':id' => $homeId]);
    }

    /**
     * Ek ucret tipi dovizi homes.ekstra_doviz'den okunan tiplerden mi (temizlik, hasar).
     *
     * @param array{id:int,code:string,name:string,home_column_base:string,is_included:int} $type
     */
    private function usesHomeExtraCurrency(array $type): bool
    {
        $key = strtolower((string) (($type['home_column_base'] ?? '') !== '' ? $type['home_column_base'] : ($type['code'] ?? '')));

        return in_array($key, ['temizlik', 'hasar'], true);
    }

    /**
     * homes.ekstra_doviz{sites.dbtable} (yoksa homes.ekstra_doviz) kolonuna secilen dovizin adini (tl, pound, dolar, euro;
     * Finance.Currency.CurrencyName) yazar. Kolon ya da doviz bulunamazsa yazilmaz.
     */
    private function updateHomeExtraCurrency(PDO $pdo, int $homeId, int $currencyId): void
    {
        $column = $this->homeExtraCurrencyColumn($pdo);
        if ($column === '') {
            return;
        }

        try {
            $stmt = $pdo->prepare('SELECT TOP 1 CurrencyName FROM Finance.Currency WHERE CurrencyId = :id');
            $stmt->execute([':id' => $currencyId]);
            $name = strtolower(trim((string) ($stmt->fetchColumn() ?: '')));
        } catch (\Throwable $e) {
            $name = '';
        }
        if ($name === '') {
            return;
        }

        $pdo->prepare("UPDATE homes SET [{$column}] = :doviz WHERE id = :id")->execute([':doviz' => $name, ':id' => $homeId]);
    }

    /** Villanin temizlik / hasar dovizi (TRY, USD, EUR, GBP); kolon yoksa ya da bos ise '' (villanin dovizi gecerli). */
    private function currentHomeExtraCurrency(PDO $pdo, int $homeId): string
    {
        $column = $this->homeExtraCurrencyColumn($pdo);
        if ($column === '' || $homeId <= 0) {
            return '';
        }
        $stmt = $pdo->prepare("SELECT [{$column}] FROM homes WHERE id = :id");
        $stmt->execute([':id' => $homeId]);
        $name = strtolower(trim((string) $stmt->fetchColumn()));
        $codes = ['tl' => 'TRY', 'dolar' => 'USD', 'euro' => 'EUR', 'pound' => 'GBP'];

        return $codes[$name] ?? strtoupper($name);
    }

    /** homes.ekstra_doviz{sites.dbtable}, yoksa homes.ekstra_doviz; o da yoksa ''. */
    private function homeExtraCurrencyColumn(PDO $pdo): string
    {
        $suffix = '';
        try {
            $stmt = $pdo->prepare('SELECT TOP 1 dbtable FROM sites WHERE id = :id');
            $stmt->execute([':id' => $this->siteId($this->payload())]);
            $value = trim((string) ($stmt->fetchColumn() ?: ''));
            if (preg_match('/^_[A-Za-z0-9]+$/', $value) === 1) {
                $suffix = $value;
            }
        } catch (\Throwable $e) {
            $suffix = '';
        }
        $column = 'ekstra_doviz' . $suffix;
        if (!$this->columnExists($pdo, 'dbo', 'homes', $column)) {
            $column = 'ekstra_doviz';
            if ($suffix === '' || !$this->columnExists($pdo, 'dbo', 'homes', $column)) {
                return '';
            }
        }

        return $column;
    }

    /**
     * Hasar depozitosu fiyat satiri silindikten sonra: villanin kalan son hasar satiri homes.hasar'a yazilir, yoksa 0.
     */
    private function syncHomeDamageDepositFromPrices(PDO $pdo, int $homeId, int $typeId): void
    {
        $stmt = $pdo->prepare(
            'SELECT TOP 1 Value FROM dbo.HomesExtraPaymentPrices
             WHERE HomesId = :home AND ExtraPaymentTypeId = :type AND ISNULL(IsDeleted, 0) = 0
             ORDER BY ExtraPaymentPriceId DESC'
        );
        $stmt->execute([':home' => $homeId, ':type' => $typeId]);
        $remaining = $stmt->fetchColumn();
        $this->updateHomeDamageDeposit($pdo, $homeId, $remaining === false ? 0.0 : (float) str_replace(',', '.', (string) $remaining));
    }

    /** Villanin homes.hasar degeri (kolon yoksa ya da sayi degilse null). */
    private function currentHomeDamageDeposit(PDO $pdo, int $homeId): ?float
    {
        $column = $this->homeDamageDepositColumn($pdo);
        if ($column === '' || $homeId <= 0) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT [{$column}] FROM homes WHERE id = :id");
        $stmt->execute([':id' => $homeId]);
        $raw = str_replace(',', '.', trim((string) $stmt->fetchColumn()));

        return is_numeric($raw) ? (float) $raw : null;
    }

    /** homes.hasar kolonu, istekteki sitenin sonekiyle (sites.dbtable; site 1 / tanimsiz: "hasar"). */
    private function homeDamageDepositColumn(PDO $pdo): string
    {
        $suffix = '';
        $siteId = $this->siteId($this->payload());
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
        $column = 'hasar' . $suffix;

        return $this->columnExists($pdo, 'dbo', 'homes', $column) ? $column : '';
    }

    /**
     * Sezon isitma alani bu sitede kullaniliyor mu: config acik (isitmaFiyat: homes_season_heating,
     * isitmaHizmetDisi: homes_season_heating_off) ve sezonlar'da kolon var.
     *
     * @param array<string,mixed> $seasonColumns sezonlarColumns() (kucuk harf anahtar)
     */
    private function seasonHeatingEnabled(array $seasonColumns, string $column): bool
    {
        $setting = $column === 'isitmaHizmetDisi' ? 'homes_season_heating_off' : 'homes_season_heating';

        // Isitmasi ekstra ucretlerde tutulan sitede (HeatingExtra) sezona isitma yazilmaz
        return !HeatingExtra::enabled() && !empty($this->app[$setting]) && isset($seasonColumns[strtolower($column)]);
    }

    private function respondWeekendPrices(PDO $pdo, int $homeId, int $siteId): void
    {
        $this->response->success([
            'id' => $homeId,
            'haftasonu' => \App\Support\HomesPriceTable::weekendRowsForHome($pdo, $homeId, $siteId),
        ]);
    }

    /**
     * Emlak sezon satirini siler.
     *
     * @Delete("sezonlar")
     * @Post("sezonlar-sil")
     * @Post("sezonlar/delete")
     * @query sezonId int required Sezon ID
     * @body sezonId int required Sezon ID
     */
    public function deleteSeason(): void
    {
        $payload = $this->payload();
        $this->deleteSeasonFromPayload($payload);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function deleteSeasonFromPayload(array $payload): void
    {
        $seasonId = $this->numericValue($payload, ['sezonId', 'seasonId']);

        if ($seasonId <= 0) {
            throw new HttpException('Lutfen gecerli bir sezon ID gonderin.', 'VALIDATION', 422);
        }

        $pdo = $this->db->pdo();

        $owner = $pdo->prepare("SELECT islem_id FROM sezonlar WHERE id = :seasonId AND islem = 'emlak'");
        $owner->execute([':seasonId' => $seasonId]);
        $homeId = (int) $owner->fetchColumn();
        $this->markHtmlCacheHome($homeId);

        $stmt = $pdo->prepare('DELETE FROM sezonlar WHERE id = :seasonId');
        $stmt->execute([
            ':seasonId' => $seasonId,
        ]);

        if ($stmt->rowCount() <= 0) {
            throw new HttpException('Secilen sezon bulunamadi.', 'NOT_FOUND', 404);
        }

        \App\Support\HomesCompletion::refresh($pdo, $homeId, $this->app);

        $this->response->success([
            'id' => $seasonId,
            'deleted' => true,
            'deleted_related_sections' => [
                'sezonlar' => 1,
            ],
        ]);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function deleteExtraPaymentFromPayload(array $payload): void
    {
        $rowId = $this->numericValue($payload, ['extraId']);
        $priceId = $this->numericValue($payload, ['extraPaymentPriceId']);
        $legacyId = $this->numericValue($payload, ['extraPaymentId', 'legacyExtraPaymentId']);

        if ($rowId <= 0 && $priceId <= 0 && $legacyId <= 0) {
            throw new HttpException('Lutfen gecerli bir ekstra ucret ID gonderin.', 'VALIDATION', 422);
        }

        $pdo = $this->db->pdo();
        if (($rowId > 0 || $priceId > 0) && !$this->tableExists($pdo, 'dbo', 'HomesExtraPaymentPrices')) {
            throw new HttpException('Ekstra ucret tablolari kurulu degil.', 'SETUP_REQUIRED', 500);
        }

        $pdo->beginTransaction();
        try {
            $priceDeleted = 0;
            $legacyDeleted = 0;
            $skipped = [];

            // Silinecek fiyat satirlarinin villa / tipi (hasar depozitosu ise homes.hasar sonradan esitlenir)
            $affectedPrices = [];

            if ($rowId > 0 || $priceId > 0) {
                try {
                    $conditions = [];
                    $params = [];
                    if ($rowId > 0) {
                        if ($this->columnExists($pdo, 'dbo', 'HomesExtraPaymentPrices', 'id')) {
                            $conditions[] = '[id] = :rowId';
                            $params[':rowId'] = $rowId;
                        } elseif ($priceId <= 0) {
                            throw new HttpException('HomesExtraPaymentPrices tablosunda id kolonu bulunamadi.', 'VALIDATION', 422);
                        }
                    }
                    if ($priceId > 0) {
                        $conditions[] = 'ExtraPaymentPriceId = :priceId';
                        $params[':priceId'] = $priceId;
                    }

                    $stmt = $pdo->prepare(
                        'SELECT HomesId, ExtraPaymentTypeId FROM dbo.HomesExtraPaymentPrices
                         WHERE ' . implode(' OR ', $conditions)
                    );
                    $stmt->execute($params);
                    $affectedPrices = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($affectedPrices as $affected) {
                        $this->markHtmlCacheHome((int) ($affected['HomesId'] ?? 0));
                    }

                    $stmt = $pdo->prepare(
                        'DELETE FROM dbo.HomesExtraPaymentPrices
                         WHERE ' . implode(' OR ', $conditions)
                    );
                    $stmt->execute($params);
                    $priceDeleted = $stmt->rowCount();
                } catch (HttpException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    $skipped[] = [
                        'section' => 'ekstra_ucretler',
                        'id' => $rowId > 0 ? (string) $rowId : (string) $priceId,
                        'reason' => $e->getMessage(),
                    ];
                }
            }

            if ($legacyId > 0) {
                try {
                    $legacyDeleted += $this->deleteLegacyExtraPaymentById($pdo, $legacyId);
                } catch (\Throwable $e) {
                    $skipped[] = [
                        'section' => 'legacy_ekstra_ucretler',
                        'id' => (string) $legacyId,
                        'reason' => $e->getMessage(),
                    ];
                }
            }

            if ($priceDeleted <= 0 && $legacyDeleted <= 0 && $skipped === []) {
                throw new HttpException('Secilen ekstra ucret bulunamadi.', 'NOT_FOUND', 404);
            }

            // Hasar depozitosu silindiyse homes.hasar kalan son hasar satirina, hic kalmadiysa 0'a cekilir.
            if ($priceDeleted > 0) {
                $synced = [];
                foreach ($affectedPrices as $affected) {
                    $affectedHome = (int) ($affected['HomesId'] ?? 0);
                    $affectedType = (int) ($affected['ExtraPaymentTypeId'] ?? 0);
                    $key = $affectedHome . '-' . $affectedType;
                    if ($affectedHome <= 0 || isset($synced[$key]) || !$this->isDamageDepositTypeId($pdo, $affectedType)) {
                        continue;
                    }
                    $synced[$key] = true;
                    $this->syncHomeDamageDepositFromPrices($pdo, $affectedHome, $affectedType);
                }
            }

            $pdo->commit();
        } catch (HttpException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw new HttpException('Ekstra ucret silinemedi.', 'DB_DELETE_FAILED', 500, $e);
        }

        $this->response->success([
            'extraId' => $rowId,
            'extraPaymentPriceId' => $priceId,
            'extraPaymentId' => $legacyId,
            'legacyExtraPaymentId' => $legacyId,
            'deleted' => true,
            'deleted_related_sections' => [
                'ekstra_ucretler' => $priceDeleted,
                'legacy_ekstra_ucretler' => $legacyDeleted,
            ],
            'skipped_related_rows' => $skipped,
            'hasar_depozitosu' => $this->resolveId($payload) > 0 ? $this->currentHomeDamageDeposit($pdo, $this->resolveId($payload)) : null,
            'extra_currency' => $this->resolveId($payload) > 0 ? $this->currentHomeExtraCurrency($pdo, $this->resolveId($payload)) : null,
        ]);
    }

    /**
     * Emlak ekstra ucretlerini sezon veya tarih araligina gore ekler/gunceller.
     *
     * @Post("ekstra-ucretler")
     * @Put("ekstra-ucretler")
     * @Post("ekstraucretler")
     * @Put("ekstraucretler")
     * @query id int required Emlak ID
     * @body id int required Emlak ID
     * @body ekstraucretler array Ekstra ucret satirlari
     */
    public function extraPayments(): void
    {
        $payload = $this->payload();
        $delete = $this->boolPayloadValue($payload, ['delete']);

        if ($delete) {
            $this->deleteExtraPaymentFromPayload($payload);

            return;
        }

        $id = $this->resolveId($payload);

        if ($id <= 0) {
            throw new HttpException('Lutfen gecerli bir emlak ID gonderin.', 'VALIDATION', 422);
        }

        $rows = $this->extraPaymentsPayload($payload);
        if ($rows === []) {
            throw new HttpException('Eklenecek veya guncellenecek ekstra ucret bulunamadi.', 'VALIDATION', 422);
        }

        $pdo = $this->db->pdo();
        $this->assertHomeExists($pdo, $id);

        $pdo->beginTransaction();
        try {
            $result = $this->updateExtraPayments($pdo, $id, $rows);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw new HttpException('Ekstra ucret bilgileri kaydedilemedi.', 'DB_UPDATE_FAILED', 500, $e);
        }

        $this->response->success([
            'id' => $id,
            'updated' => $result['updated'] > 0,
            'updated_related_sections' => [
                'ekstra_ucretler' => $result['updated'],
                'legacy_ekstra_ucretler' => $result['legacy_updated'],
            ],
            'ekstra_ucretler' => $result['ekstra_ucretler'],
            'legacy_ekstra_ucretler' => $result['legacy_ekstra_ucretler'],
            'skipped_related_rows' => $result['skipped'],
            // Villanin guncel hasar depozitosu (homes.hasar); ilan formu bununla esitlenir (Kaydet eski degeri yazmasin)
            'hasar_depozitosu' => $this->currentHomeDamageDeposit($pdo, $id),
            // Temizlik / hasar ucretinin guncel ortak dovizi (homes.ekstra_doviz)
            'extra_currency' => $this->currentHomeExtraCurrency($pdo, $id),
        ]);
    }

    /**
     * Emlak ekstra ucret fiyat satirini siler.
     *
     * @Delete("ekstra-ucretler")
     * @Delete("ekstraucretler")
     * @Post("ekstra-ucretler-sil")
     * @Post("ekstra-ucretler/delete")
     * @Post("ekstraucretler-sil")
     * @Post("ekstraucretler/delete")
     * @query extraPaymentPriceId int required Ekstra ucret fiyat ID
     * @body extraPaymentPriceId int required Ekstra ucret fiyat ID
     */
    public function deleteExtraPayment(): void
    {
        $payload = $this->payload();
        $this->deleteExtraPaymentFromPayload($payload);
    }

    /**
     * Emlak indirimlerini ekler veya gunceller.
     *
     * @Post("indirimler")
     * @Put("indirimler")
     * @Post("discounts")
     * @Put("discounts")
     * @query id int required Emlak ID
     * @query site int Site ID
     * @body id int required Emlak ID
     * @body indirimler array Indirim satirlari
     */
    public function discounts(): void
    {
        $payload = $this->payload();
        $id = $this->resolveId($payload);
        $delete = $this->boolPayloadValue($payload, ['delete']);

        if ($delete) {
            $this->deleteDiscountFromPayload($payload);

            return;
        }

        if ($id <= 0) {
            throw new HttpException('Lutfen gecerli bir emlak ID gonderin.', 'VALIDATION', 422);
        }

        $rows = $this->discountsPayload($payload);
        if ($rows === []) {
            throw new HttpException('Eklenecek veya guncellenecek indirim bulunamadi.', 'VALIDATION', 422);
        }

        $pdo = $this->db->pdo();
        $this->assertHomeExists($pdo, $id);

        $pdo->beginTransaction();
        try {
            $result = $this->updateDiscounts($pdo, $id, $rows, $this->siteId($payload));
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw new HttpException('Indirim bilgileri kaydedilemedi.', 'DB_UPDATE_FAILED', 500, $e);
        }

        $this->response->success([
            'id' => $id,
            'updated' => $result['updated'] > 0,
            'updated_related_sections' => [
                'indirimler' => $result['updated'],
            ],
            'skipped_related_rows' => $result['skipped'],
        ]);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function deleteDiscountFromPayload(array $payload): void
    {
        $discountId = $this->numericValue($payload, ['indirimId', 'discountId']);
        $pdo = $this->db->pdo();

        // Ilan takviminde x: indirim numarasi yerine villa + gun gelir; o gunu kapsayan indirim silinir.
        $day = $this->normalizeDate($this->firstPayloadValue($payload, ['gun', 'day']));
        $dayHomeId = $this->resolveId($payload);
        if ($discountId <= 0 && $day !== '' && $dayHomeId > 0) {
            $stmt = $pdo->prepare(
                'SELECT TOP 1 id FROM indirimler
                 WHERE emlak = :homeId AND tarih1 <= CONVERT(date, :day, 104) AND tarih2 >= CONVERT(date, :day2, 104)
                 ORDER BY tarih1'
            );
            $stmt->execute([':homeId' => $dayHomeId, ':day' => $day, ':day2' => $day]);
            $discountId = (int) $stmt->fetchColumn();
            if ($discountId <= 0) {
                throw new HttpException('Bu gunde indirim bulunamadi.', 'NOT_FOUND', 404);
            }
        }

        if ($discountId <= 0) {
            throw new HttpException('Lutfen gecerli bir indirim ID gonderin.', 'VALIDATION', 422);
        }


        // Emlak verildiyse sadece o villanin indirimi silinir (yanlis indirim id'siyle baska villanin indirimi silinmesin).
        $homeId = $this->resolveId($payload);
        if ($homeId > 0) {
            $stmt = $pdo->prepare('DELETE FROM indirimler WHERE id = :discountId AND emlak = :homeId');
            $stmt->execute([
                ':discountId' => $discountId,
                ':homeId' => $homeId,
            ]);
        } else {
            $owner = $pdo->prepare('SELECT emlak FROM indirimler WHERE id = :discountId');
            $owner->execute([':discountId' => $discountId]);
            $this->markHtmlCacheHome((int) $owner->fetchColumn());
            $stmt = $pdo->prepare('DELETE FROM indirimler WHERE id = :discountId');
            $stmt->execute([
                ':discountId' => $discountId,
            ]);
        }

        if ($stmt->rowCount() <= 0) {
            throw new HttpException('Secilen indirim bulunamadi.', 'NOT_FOUND', 404);
        }

        $this->response->success([
            'id' => $discountId,
            'deleted' => true,
            'deleted_related_sections' => [
                'indirimler' => 1,
            ],
        ]);
    }

    /**
     * Emlaga son dakika firsati ekler (sonDakika: giris / cikis tarihi ve o aralik icin toplam fiyat).
     * Tarihler gg.aa.yyyy saklanir (fiyat hesabi ve musaitlik sorgulari once 104 bicimini okur).
     *
     * @Post("last-minute")
     * @query id int required Emlak ID
     * @query site int Site ID
     * @query tarih1 string required Giris tarihi (gg.aa.yyyy ya da yyyy-aa-gg)
     * @query tarih2 string required Cikis tarihi (gg.aa.yyyy ya da yyyy-aa-gg)
     * @query fiyat float required Aralik icin toplam fiyat (villanin para biriminde)
     */
    public function lastMinute(): void
    {
        $payload = $this->payload();
        $id = $this->resolveId($payload);
        if ($id <= 0) {
            throw new HttpException('Lutfen gecerli bir emlak ID gonderin.', 'VALIDATION', 422);
        }
        if ($this->boolPayloadValue($payload, ['delete'])) {
            $this->deleteLastMinute($id, $payload);

            return;
        }

        $startDate = $this->normalizeDate($this->firstPayloadValue($payload, ['tarih1', 'startDate']));
        $endDate = $this->normalizeDate($this->firstPayloadValue($payload, ['tarih2', 'endDate']));
        if ($startDate === '' || $endDate === '') {
            throw new HttpException('Giris ve cikis tarihi zorunlu.', 'VALIDATION', 422);
        }
        $start = \DateTime::createFromFormat('!d.m.Y', $startDate);
        $end = \DateTime::createFromFormat('!d.m.Y', $endDate);
        if (!$start || !$end || $end <= $start) {
            throw new HttpException('Cikis tarihi giris tarihinden sonra olmali.', 'VALIDATION', 422);
        }

        $priceRaw = str_replace(',', '.', trim((string) $this->firstPayloadValue($payload, ['fiyat', 'price'])));
        if (!is_numeric($priceRaw) || (float) $priceRaw <= 0) {
            throw new HttpException('Lutfen gecerli bir fiyat girin.', 'VALIDATION', 422);
        }
        // sonDakika.fiyat int: kurus yuvarlanir.
        $price = (int) round((float) $priceRaw);
        $siteId = $this->siteId($payload);

        $pdo = $this->db->pdo();
        $this->assertHomeExists($pdo, $id);

        // Ayni tarihlere birden fazla son dakika olmaz: geceleri cakisan firsat varsa eklenmez (cikis gunu sayilmaz).
        $anyTarih1 = \App\Support\SqlDate::any('tarih1');
        $anyTarih2 = \App\Support\SqlDate::any('tarih2');
        $overlapStmt = $pdo->prepare(
            "SELECT TOP 1 CONVERT(varchar(10), {$anyTarih1}, 104) AS t1, CONVERT(varchar(10), {$anyTarih2}, 104) AS t2
             FROM sonDakika
             WHERE islem_id = :homeId AND site = :site
               AND {$anyTarih1} < CONVERT(date, :endDate, 104)
               AND {$anyTarih2} > CONVERT(date, :startDate, 104)"
        );
        $overlapStmt->execute([':homeId' => $id, ':site' => $siteId, ':startDate' => $startDate, ':endDate' => $endDate]);
        $overlap = $overlapStmt->fetch(PDO::FETCH_ASSOC);
        if ($overlap) {
            throw new HttpException(
                'Bu tarihlerde zaten bir son dakika firsati var (' . trim((string) $overlap['t1']) . ' - ' . trim((string) $overlap['t2'])
                . '). Ayni tarihe birden fazla son dakika eklenemez.',
                'VALIDATION',
                422
            );
        }

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO sonDakika (site, islem_id, tarih1, tarih2, fiyat) VALUES (:site, :homeId, :tarih1, :tarih2, :fiyat)'
            );
            $stmt->execute([
                ':site' => $siteId,
                ':homeId' => $id,
                ':tarih1' => $startDate,
                ':tarih2' => $endDate,
                ':fiyat' => $price,
            ]);
        } catch (\Throwable $e) {
            throw new HttpException('Son dakika firsati kaydedilemedi.', 'DB_UPDATE_FAILED', 500, $e);
        }

        $this->response->success([
            'id' => $id,
            'site' => $siteId,
            'tarih1' => $startDate,
            'tarih2' => $endDate,
            'fiyat' => $price,
            'created' => true,
        ]);
    }

    /**
     * Secilen gecelerin fiyatini degistirir (ilan takvimi: fiyata tiklayip duzenleme / surukleyip toplu).
     * Araliga dusen sezonlar aralik sinirlarindan bolunur (sezonun disarida kalan kismi eski fiyatla kalir),
     * araliktaki sezon parcalarinin fiyati guncellenir. Fiyat musaitlik ekranindaki gibi gecelik ve varsayilan
     * para biriminde gelir; sezonlara villanin kendi para biriminde haftalik olarak yazilir.
     *
     * @Post("range-price")
     * @query id int required Emlak ID
     * @query tarih1 string required Ilk gece (gg.aa.yyyy ya da yyyy-aa-gg)
     * @query tarih2 string required Son gece, dahil (gg.aa.yyyy ya da yyyy-aa-gg)
     * @query fiyat float required Gecelik fiyat (varsayilan para biriminde)
     * @query aciklama string Sezon aciklamasi (sezonlar.sezon); bos ise mevcut aciklama kalir
     * @query gece int Sezonu olmayan gunler icin acilan yeni sezonun min. konaklamasi (varsayilan 1)
     */
    public function rangePrice(): void
    {
        $payload = $this->payload();
        $id = $this->resolveId($payload);
        if ($id <= 0) {
            throw new HttpException('Lutfen gecerli bir emlak ID gonderin.', 'VALIDATION', 422);
        }
        if ($this->boolPayloadValue($payload, ['delete'])) {
            $this->deleteRangePrice($id, $payload);

            return;
        }

        $startDate = $this->normalizeDate($this->firstPayloadValue($payload, ['tarih1', 'startDate']));
        $endDate = $this->normalizeDate($this->firstPayloadValue($payload, ['tarih2', 'endDate']));
        if ($startDate === '' || $endDate === '' || $this->compareDates($endDate, $startDate) < 0) {
            throw new HttpException('Gecerli bir tarih araligi gonderin.', 'VALIDATION', 422);
        }

        $priceRaw = str_replace(',', '.', trim((string) $this->firstPayloadValue($payload, ['fiyat', 'price'])));
        if (!is_numeric($priceRaw) || (float) $priceRaw <= 0) {
            throw new HttpException('Lutfen gecerli bir fiyat girin.', 'VALIDATION', 422);
        }
        $nightly = (float) $priceRaw;
        $description = trim((string) $this->firstPayloadValue($payload, ['aciklama', 'sezon']));
        $newSeasonMinStay = max(1, $this->numericValue($payload, ['gece', 'minKonaklama']));

        $pdo = $this->db->pdo();
        $this->assertHomeExists($pdo, $id);

        // Musaitlik ekraniyla ayni site ve kur (AvailabilityController: PRICE_SITE, DEFAULT_CURRENCY_ID, RATE_ID).
        $priceSite = defined('PRICE_SITE') ? (int) constant('PRICE_SITE') : 1;
        $buy = $this->homeToDefaultRate($pdo, $id);
        $weekly = round($nightly * 7 / $buy, 2);

        $anyTarih1 = \App\Support\SqlDate::any('tarih1');
        $anyTarih2 = \App\Support\SqlDate::any('tarih2');

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT id, tarih1, tarih2
                 FROM sezonlar
                 WHERE islem_id = :homeId
                   AND islem = 'emlak'
                   AND site = :site
                   AND {$anyTarih1} <= CONVERT(date, :endDate, 104)
                   AND {$anyTarih2} >= CONVERT(date, :startDate, 104)
                 ORDER BY {$anyTarih1} ASC, id ASC"
            );
            $stmt->execute([
                ':homeId' => $id,
                ':site' => $priceSite,
                ':startDate' => $startDate,
                ':endDate' => $endDate,
            ]);

            $seasonIds = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $season) {
                $seasonIds = array_merge($seasonIds, $this->splitSeasonForExtraPaymentRange($pdo, $season, $startDate, $endDate));
            }
            $seasonIds = array_values(array_unique(array_filter(array_map('intval', $seasonIds))));

            if ($seasonIds !== []) {
                $idList = implode(',', $seasonIds);
                if ($description !== '') {
                    $update = $pdo->prepare('UPDATE sezonlar SET fiyat = :fiyat, sezon = :sezon WHERE id IN (' . $idList . ')');
                    $update->execute([':fiyat' => $weekly, ':sezon' => $description]);
                } else {
                    $update = $pdo->prepare('UPDATE sezonlar SET fiyat = :fiyat WHERE id IN (' . $idList . ')');
                    $update->execute([':fiyat' => $weekly]);
                }
            }

            // Sezonu olmayan (bos) gunler: ardisik bosluklar icin yeni sezon acilir.
            $createdSeasons = 0;
            foreach ($this->uncoveredRanges($pdo, $seasonIds, $startDate, $endDate) as [$gapStart, $gapEnd]) {
                $this->insertSeasonRange($pdo, $id, $priceSite, $gapStart, $gapEnd, $weekly, $newSeasonMinStay, $description);
                $createdSeasons++;
            }
            $pdo->commit();
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw new HttpException('Fiyat kaydedilemedi.', 'DB_UPDATE_FAILED', 500, $e);
        }

        \App\Support\HomesCompletion::refresh($pdo, $id, $this->app);

        $this->response->success([
            'id' => $id,
            'tarih1' => $startDate,
            'tarih2' => $endDate,
            'gecelik_fiyat' => $nightly,
            'haftalik_fiyat' => $weekly,
            'aciklama' => $description,
            'updated_seasons' => count($seasonIds),
            'created_seasons' => $createdSeasons,
        ]);
    }

    /**
     * Son dakika firsatini siler (ilan takviminde x): ayni villa, site, giris ve cikis tarihli kayit.
     *
     * @param array<string,mixed> $payload
     */
    private function deleteLastMinute(int $homeId, array $payload): void
    {
        $startDate = $this->normalizeDate($this->firstPayloadValue($payload, ['tarih1', 'startDate']));
        $endDate = $this->normalizeDate($this->firstPayloadValue($payload, ['tarih2', 'endDate']));
        if ($startDate === '' || $endDate === '') {
            throw new HttpException('Giris ve cikis tarihi zorunlu.', 'VALIDATION', 422);
        }
        $siteId = $this->siteId($payload);
        $anyTarih1 = \App\Support\SqlDate::any('tarih1');
        $anyTarih2 = \App\Support\SqlDate::any('tarih2');

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            "DELETE FROM sonDakika
             WHERE islem_id = :homeId AND site = :site
               AND {$anyTarih1} = CONVERT(date, :startDate, 104)
               AND {$anyTarih2} = CONVERT(date, :endDate, 104)"
        );
        $stmt->execute([':homeId' => $homeId, ':site' => $siteId, ':startDate' => $startDate, ':endDate' => $endDate]);
        if ($stmt->rowCount() <= 0) {
            throw new HttpException('Secilen son dakika firsati bulunamadi.', 'NOT_FOUND', 404);
        }

        $this->response->success(['id' => $homeId, 'tarih1' => $startDate, 'tarih2' => $endDate, 'deleted' => $stmt->rowCount()]);
    }

    /**
     * Secilen gecelerin fiyatini kaldirir (ilan takviminde x): sezonlar aralik sinirlarindan bolunur, araliktaki
     * parcalar silinir; araligin disindaki gunler eski fiyatla kalir.
     *
     * @param array<string,mixed> $payload
     */
    private function deleteRangePrice(int $homeId, array $payload): void
    {
        $startDate = $this->normalizeDate($this->firstPayloadValue($payload, ['tarih1', 'startDate']));
        $endDate = $this->normalizeDate($this->firstPayloadValue($payload, ['tarih2', 'endDate']));
        if ($startDate === '' || $endDate === '' || $this->compareDates($endDate, $startDate) < 0) {
            throw new HttpException('Gecerli bir tarih araligi gonderin.', 'VALIDATION', 422);
        }
        $priceSite = defined('PRICE_SITE') ? (int) constant('PRICE_SITE') : 1;
        $anyTarih1 = \App\Support\SqlDate::any('tarih1');
        $anyTarih2 = \App\Support\SqlDate::any('tarih2');

        $pdo = $this->db->pdo();
        $this->assertHomeExists($pdo, $homeId);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT id, tarih1, tarih2
                 FROM sezonlar
                 WHERE islem_id = :homeId AND islem = 'emlak' AND site = :site
                   AND {$anyTarih1} <= CONVERT(date, :endDate, 104)
                   AND {$anyTarih2} >= CONVERT(date, :startDate, 104)"
            );
            $stmt->execute([':homeId' => $homeId, ':site' => $priceSite, ':startDate' => $startDate, ':endDate' => $endDate]);
            $seasonIds = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $season) {
                $seasonIds = array_merge($seasonIds, $this->splitSeasonForExtraPaymentRange($pdo, $season, $startDate, $endDate));
            }
            $seasonIds = array_values(array_unique(array_filter(array_map('intval', $seasonIds))));
            if ($seasonIds === []) {
                $pdo->rollBack();
                throw new HttpException('Secilen tarihlerde fiyat bulunamadi.', 'NOT_FOUND', 404);
            }
            $pdo->exec('DELETE FROM sezonlar WHERE id IN (' . implode(',', $seasonIds) . ')');
            $pdo->commit();
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw new HttpException('Fiyat kaldirilamadi.', 'DB_UPDATE_FAILED', 500, $e);
        }

        \App\Support\HomesCompletion::refresh($pdo, $homeId, $this->app);

        $this->response->success(['id' => $homeId, 'tarih1' => $startDate, 'tarih2' => $endDate, 'deleted_seasons' => count($seasonIds)]);
    }

    /**
     * [startDate, endDate] (gg.aa.yyyy, dahil) araliginda verilen sezonlarin kapsamadigi ardisik gun araliklari.
     *
     * @param int[] $seasonIds
     * @return array<int,array{0:string,1:string}>
     */
    private function uncoveredRanges(PDO $pdo, array $seasonIds, string $startDate, string $endDate): array
    {
        $covered = [];
        if ($seasonIds !== []) {
            $rows = $pdo->query('SELECT tarih1, tarih2 FROM sezonlar WHERE id IN (' . implode(',', array_map('intval', $seasonIds)) . ')')
                ->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $from = \DateTime::createFromFormat('!d.m.Y', $this->maxDate($this->normalizeDate($row['tarih1'] ?? ''), $startDate));
                $to = \DateTime::createFromFormat('!d.m.Y', $this->minDate($this->normalizeDate($row['tarih2'] ?? ''), $endDate));
                if (!$from || !$to) {
                    continue;
                }
                for ($day = clone $from; $day <= $to; $day->modify('+1 day')) {
                    $covered[$day->format('Y-m-d')] = true;
                }
            }
        }

        $ranges = [];
        $gapStart = null;
        $previous = null;
        $start = \DateTime::createFromFormat('!d.m.Y', $startDate);
        $end = \DateTime::createFromFormat('!d.m.Y', $endDate);
        if (!$start || !$end) {
            return [];
        }
        for ($day = clone $start; $day <= $end; $day->modify('+1 day')) {
            if (isset($covered[$day->format('Y-m-d')])) {
                if ($gapStart !== null) {
                    $ranges[] = [$gapStart, $previous];
                    $gapStart = null;
                }
            } elseif ($gapStart === null) {
                $gapStart = $day->format('d.m.Y');
            }
            $previous = $day->format('d.m.Y');
        }
        if ($gapStart !== null) {
            $ranges[] = [$gapStart, $previous];
        }

        return $ranges;
    }

    /**
     * Yeni sezon satiri (sezonlar kayitlariyla ayni bicim: gg.aa.yyyy tarih, haftalik fiyat, temizlik 0).
     */
    private function insertSeasonRange(PDO $pdo, int $homeId, int $siteId, string $startDate, string $endDate, float $weekly, int $minStay, string $title): void
    {
        $columns = $this->sezonlarColumns($pdo);
        $insertColumns = ['site', 'islem', 'islem_id', 'tarih1', 'tarih2', 'fiyat', 'gece', 'sezon'];
        $values = [':site', "'emlak'", ':homeId', ':tarih1', ':tarih2', ':fiyat', ':gece', ':sezon'];
        $params = [
            ':site' => $siteId,
            ':homeId' => $homeId,
            ':tarih1' => $startDate,
            ':tarih2' => $endDate,
            ':fiyat' => $weekly,
            ':gece' => $minStay,
            ':sezon' => $title,
        ];
        if (isset($columns['tarih1_date'])) {
            $insertColumns[] = 'tarih1_date';
            $values[] = 'CONVERT(date, :tarih1Date, 104)';
            $params[':tarih1Date'] = $startDate;
        }
        if (isset($columns['tarih2_date'])) {
            $insertColumns[] = 'tarih2_date';
            $values[] = 'CONVERT(date, :tarih2Date, 104)';
            $params[':tarih2Date'] = $endDate;
        }
        foreach (['temizlikGece', 'temizlikFiyat', 'isitmaFiyat', 'isitmaHizmetDisi'] as $column) {
            if (in_array($column, ['isitmaFiyat', 'isitmaHizmetDisi'], true) && !$this->seasonHeatingEnabled($columns, $column)) {
                continue;
            }
            if (isset($columns[strtolower($column)])) {
                $insertColumns[] = $column;
                $values[] = '0';
            }
        }

        $stmt = $pdo->prepare(
            'INSERT INTO sezonlar ([' . implode('], [', $insertColumns) . ']) VALUES (' . implode(', ', $values) . ')'
        );
        $stmt->execute($params);
    }

    /**
     * Villanin para biriminden varsayilan para birimine kur (musaitlik fiyatlari bu kurla gosterilir); bulunamazsa 1.
     */
    private function homeToDefaultRate(PDO $pdo, int $homeId): float
    {
        $defaultCurrencyId = defined('DEFAULT_CURRENCY_ID') ? (int) constant('DEFAULT_CURRENCY_ID') : 1;
        $uzanti = defined('UZANTI') ? preg_replace('/[^A-Za-z0-9_]/', '', (string) constant('UZANTI')) : '';
        $rateId = defined('RATE_ID') ? constant('RATE_ID') : (class_exists('Rate') ? \Rate::GetLastRate() : 1);

        try {
            $stmt = $pdo->prepare(
                "SELECT TOP 1 RD.Buy
                 FROM homes h
                 INNER JOIN Finance.Currency FromC ON FromC.CurrencyName = h.doviz{$uzanti}
                 INNER JOIN Finance.Currency ToC ON ToC.CurrencyId = :defaultCurrencyId
                 INNER JOIN Finance.RateDetail RD ON RD.ToCurrencyId = ToC.CurrencyId
                    AND RD.FromCurrencyId = FromC.CurrencyId AND RD.RateId = :rateId
                 WHERE h.id = :homeId"
            );
            $stmt->execute([':defaultCurrencyId' => $defaultCurrencyId, ':rateId' => $rateId, ':homeId' => $homeId]);
            $buy = (float) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            $buy = 0.0;
        }

        return $buy > 0 ? $buy : 1.0;
    }

    /**
     * Query parametreleri JSON body'nin uzerine yazar.
     *
     * @return array<string,mixed>
     */
    private function payload(): array
    {
        $payload = array_merge($this->request->json(), $_GET);
        // Bu controller'daki tum aksiyonlar yazma; istek basarili biterse villanin site HTML cache'i temizlenir.
        $this->markHtmlCacheHome($this->resolveId($payload));

        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function resolveId(array $payload): int
    {
        $id = $payload['id'] ?? $this->request->query('id', 0);

        return is_numeric($id) ? (int) $id : 0;
    }

    private function assertHomeExists(PDO $pdo, int $id): void
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM homes WHERE id = :id');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        if ((int) $stmt->fetchColumn() === 0) {
            throw new HttpException('Belirtilen ID ile emlak bulunamadi.', 'NOT_FOUND', 404);
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<int,array<string,mixed>>
     */
    private function sezonlarPayload(array $payload): array
    {
        $value = null;
        if ($this->hasPath($payload, 'sezonlar')) {
            $value = $this->getPath($payload, 'sezonlar');
        }
        if ($this->hasPath($payload, 'fiyatlandirmaVeKurallar.donemselFiyatlandirma.sezonlar')) {
            $value = $this->getPath($payload, 'fiyatlandirmaVeKurallar.donemselFiyatlandirma.sezonlar');
        }

        if (is_array($value)) {
            if ($value === []) {
                return [];
            }

            return $this->isList($value) ? array_values(array_filter($value, 'is_array')) : [$value];
        }

        $single = [];
        foreach ([
                     'sezon',
                     'aciklama',
                     'tarih1',
                     'tarih2',
                     'baslangicTarihi',
                     'bitisTarihi',
                     'fiyat',
                     'gecelik_fiyat',
                     'haftalik_fiyat',
                     'minKonaklama',
                     'mingece',
                     'gece',
                     'fiyatTipi',
                     'fiyat_tipi',
                     'sezonId',
                     'seasonId',
                     'temizlikGece',
                     'temizlik_gece',
                     'temizlikFiyat',
                     'temizlik_fiyat',
                     'isitmaFiyat',
                     'isitma_fiyat',
                     'isitmaHizmetDisi',
                     'isitma_hizmet_disi',
                 ] as $key) {
            if (array_key_exists($key, $payload)) {
                $single[$key] = $payload[$key];
            }
        }

        return $single === [] ? [] : [$single];
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<int,array<string,mixed>>
     */
    private function extraPaymentsPayload(array $payload): array
    {
        $value = null;
        if ($this->hasPath($payload, 'ekstraucretler')) {
            $value = $this->getPath($payload, 'ekstraucretler');
        }
        if ($this->hasPath($payload, 'ekstraUcretler')) {
            $value = $this->getPath($payload, 'ekstraUcretler');
        }
        if ($this->hasPath($payload, 'fiyatlandirmaVeKurallar.ekstraUcretler')) {
            $value = $this->getPath($payload, 'fiyatlandirmaVeKurallar.ekstraUcretler');
        }

        if (is_array($value)) {
            if ($value === []) {
                return [];
            }

            return $this->isList($value) ? array_values(array_filter($value, 'is_array')) : [$value];
        }

        $single = [];
        foreach ([
                     'extraPaymentTypeId',
                     'typeId',
                     'typeid',
                     'tipId',
                     'typeCode',
                     'tip',
                     'kod',
                     'seasonIds',
                     'sezonIds',
                     'seasonId',
                     'sezonId',
                     'tarih1',
                     'tarih2',
                     'startDate',
                     'endDate',
                     'start_date',
                     'end_date',
                     'baslangicTarihi',
                     'bitisTarihi',
                     'fiyat',
                     'value',
                     'amount',
                     'currencyId',
                     'currencyid',
                     'paraBirimi',
                     'currency_id',
                     'fiyatTipi',
                     'fiyattipi',
                     'fiyat_tipi',
                     'priceType',
                     'pricetype',
                     'title',
                     'baslik',
                     'description',
                     'aciklama',
                     'included',
                     'isIncluded',
                     'IsIncluded',
                     'isOptional',
                     'IsOptional',
                     'optional',
                     'durum',
                     'status',
                     'Type',
                     'type',
                     'ChargeNightLimit',
                     'chargeNightLimit',
                 ] as $key) {
            if (array_key_exists($key, $payload)) {
                $single[$key] = $payload[$key];
            }
        }

        return $single === [] ? [] : [$single];
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<int,array<string,mixed>>
     */
    private function discountsPayload(array $payload): array
    {
        $value = null;
        if ($this->hasPath($payload, 'indirimler')) {
            $value = $this->getPath($payload, 'indirimler');
        }
        if ($this->hasPath($payload, 'discounts')) {
            $value = $this->getPath($payload, 'discounts');
        }
        if ($this->hasPath($payload, 'fiyatlandirmaVeKurallar.indirimler')) {
            $value = $this->getPath($payload, 'fiyatlandirmaVeKurallar.indirimler');
        }

        if (is_array($value)) {
            if ($value === []) {
                return [];
            }

            return $this->isList($value) ? array_values(array_filter($value, 'is_array')) : [$value];
        }

        $single = [];
        foreach ([
                     'tarih1',
                     'tarih2',
                     'baslangicTarihi',
                     'bitisTarihi',
                     'startDate',
                     'endDate',
                     'showDate1',
                     'showDate2',
                     'showdate1',
                     'showdate2',
                     'etkinBaslangicTarihi',
                     'etkinBitisTarihi',
                     'discountId',
                     'indirimId',
                     'oran',
                     'sahte_oran',
                     'sahteOran',
                     'discountType',
                 ] as $key) {
            if (array_key_exists($key, $payload)) {
                $single[$key] = $payload[$key];
            }
        }

        return $single === [] ? [] : [$single];
    }

    /**
     * @param array<mixed> $value
     */
    private function isList(array $value): bool
    {
        return array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array{updated:int,skipped:array<int,array<string,string>>}
     */
    private function updateSezonlar(PDO $pdo, int $homeId, array $rows, int $siteId): array
    {
        $updated = 0;
        $skipped = [];

        foreach ($rows as $index => $row) {
            $seasonId = $this->numericValue($row, ['id', 'seasonId', 'sezonId']);
            $existingSeason = $seasonId > 0 ? $this->seasonRow($pdo, $homeId, $seasonId) : [];
            if ($seasonId > 0 && $existingSeason === []) {
                $skipped[] = [
                    'section' => 'sezonlar',
                    'index' => (string) $index,
                    'reason' => 'Secilen sezon bulunamadi: ' . $seasonId,
                ];
                continue;
            }

            $startDate = $this->normalizeDate($this->firstPayloadValue($row, ['tarih1', 'baslangicTarihi', 'startDate', 'start_date']));
            $endDate = $this->normalizeDate($this->firstPayloadValue($row, ['tarih2', 'bitisTarihi', 'endDate', 'end_date']));
            $price = $this->priceValue($row);
            $minStay = $this->numericValue($row, ['minKonaklama', 'mingece', 'min_gece', 'gece']);

            if ($existingSeason !== []) {
                $startDate = $startDate !== '' ? $startDate : $this->normalizeDate($existingSeason['tarih1'] ?? '');
                $endDate = $endDate !== '' ? $endDate : $this->normalizeDate($existingSeason['tarih2'] ?? '');
                $price = $price > 0 ? $price : (float) ($existingSeason['fiyat'] ?? 0);
                $minStay = $minStay > 0 ? $minStay : (int) ($existingSeason['gece'] ?? 0);
            }

            // Mevcut sezon fiyati 0 olabilir (bos sezonlar: fiyat sonra girilir); yeni sezonda fiyat zorunlu.
            $priceMissing = $existingSeason !== [] ? $price < 0 : $price <= 0;
            if ($startDate === '' || $endDate === '' || $priceMissing || $minStay <= 0) {
                $skipped[] = [
                    'section' => 'sezonlar',
                    'index' => (string) $index,
                    'reason' => 'tarih1, tarih2, fiyat ve minKonaklama zorunlu.',
                ];
                continue;
            }

            $seasonTitle = $this->normalizeScalar($this->firstPayloadValue($row, ['aciklama', 'sezon', 'title', 'baslik']));
            if ($existingSeason !== [] && $seasonTitle === '') {
                $seasonTitle = $this->normalizeScalar($existingSeason['sezon'] ?? '');
            }

            // Sezon temizlik ucreti / temizlik gecesi (sezonlar.temizlikFiyat, sezonlar.temizlikGece; tum panellerde).
            // Hesap: konaklama temizlikGece'den kisaysa temizlikFiyat eklenir. Gonderilmezse update'te mevcut deger kalir,
            // insert'te 0 yazilir (panel gibi).
            // Isitma: sezonlar.isitmaFiyat (fiyat) ve sezonlar.isitmaHizmetDisi (pasif, 0/1); sadece config
            // homes_season_heating / homes_season_heating_off acik ve kolon varsa (panel doldur.asp sezon_duzenle:
            // bos fiyat 0, pasif Evet=1).
            $cleaningSet = '';
            $cleaningColumns = '';
            $cleaningValues = '';
            $cleaningParams = [];
            $seasonColumns = $this->sezonlarColumns($pdo);
            foreach ([
                         'temizlikGece' => ['temizlikGece', 'temizlik_gece'],
                         'temizlikFiyat' => ['temizlikFiyat', 'temizlik_fiyat'],
                         'isitmaFiyat' => ['isitmaFiyat', 'isitma_fiyat'],
                         'isitmaHizmetDisi' => ['isitmaHizmetDisi', 'isitma_hizmet_disi'],
                     ] as $column => $keys) {
                if (!isset($seasonColumns[strtolower($column)])) {
                    continue;
                }
                if (in_array($column, ['isitmaFiyat', 'isitmaHizmetDisi'], true) && !$this->seasonHeatingEnabled($seasonColumns, $column)) {
                    continue;
                }
                $hasValue = false;
                foreach ($keys as $key) {
                    if (array_key_exists($key, $row)) {
                        $hasValue = true;
                    }
                }
                if (!$hasValue && $seasonId > 0) {
                    continue;
                }
                $rawValue = $hasValue ? $this->firstPayloadValue($row, $keys) : '0';
                if ($column === 'isitmaHizmetDisi') {
                    // bit: true / 1 / "1" / "evet" -> 1, diger her sey 0
                    $value = in_array(strtolower(trim((string) (is_bool($rawValue) ? (int) $rawValue : $rawValue))), ['1', 'true', 'evet'], true) ? '1' : '0';
                } else {
                    $raw = str_replace(',', '.', trim((string) $rawValue));
                    $value = is_numeric($raw) && (float) $raw > 0 ? $raw : '0';
                }
                $param = ':' . $column;
                $cleaningSet .= ', [' . $column . '] = ' . $param;
                $cleaningColumns .= ', [' . $column . ']';
                $cleaningValues .= ', ' . $param;
                $cleaningParams[$param] = $column === 'temizlikGece' ? (string) (int) $value : $value;
            }

            if ($seasonId > 0) {
                $stmt = $pdo->prepare(
                    "UPDATE sezonlar
                     SET tarih1 = :tarih1, tarih2 = :tarih2, fiyat = :fiyat, gece = :gece, sezon = :sezon{$cleaningSet}
                     WHERE id = :id AND islem_id = :homeId AND islem = 'emlak'"
                );
                $stmt->execute(array_merge([
                    ':tarih1' => $startDate,
                    ':tarih2' => $endDate,
                    ':fiyat' => $price,
                    ':gece' => $minStay,
                    ':sezon' => $seasonTitle,
                    ':id' => $seasonId,
                    ':homeId' => $homeId,
                ], $cleaningParams));
                $updated += max(1, $stmt->rowCount());
                // Ek Ucretler'deki temizlik / isitma araliklari sezona yazilir (tarihler degismis olabilir)
                $this->applyExtraPaymentRangesToSeason($pdo, $homeId, $seasonId, $startDate, $endDate);
                continue;
            }

            $stmt = $pdo->prepare(
                "INSERT INTO sezonlar (site, islem, islem_id, tarih1, tarih2, fiyat, gece, sezon{$cleaningColumns})
                 VALUES (:site, 'emlak', :homeId, :tarih1, :tarih2, :fiyat, :gece, :sezon{$cleaningValues})"
            );
            $stmt->execute(array_merge([
                ':site' => $siteId,
                ':homeId' => $homeId,
                ':tarih1' => $startDate,
                ':tarih2' => $endDate,
                ':fiyat' => $price,
                ':gece' => $minStay,
                ':sezon' => $seasonTitle,
            ], $cleaningParams));
            $updated++;
            // Yeni sezon: Ek Ucretler'de bu tarihleri kapsayan temizlik / isitma araligi varsa degeri sezona yazilir
            $newSeasonId = (int) $pdo->query('SELECT CAST(SCOPE_IDENTITY() AS int)')->fetchColumn();
            if ($newSeasonId <= 0) {
                $last = $pdo->prepare("SELECT TOP 1 id FROM sezonlar WHERE islem_id = :homeId AND islem = 'emlak' ORDER BY id DESC");
                $last->execute([':homeId' => $homeId]);
                $newSeasonId = (int) $last->fetchColumn();
            }
            $this->applyExtraPaymentRangesToSeason($pdo, $homeId, $newSeasonId, $startDate, $endDate);
        }

        return ['updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array{updated:int,legacy_updated:int,ekstra_ucretler:array<int,array<string,mixed>>,legacy_ekstra_ucretler:array<int,array<string,mixed>>,skipped:array<int,array<string,string>>}
     */
    private function updateExtraPayments(PDO $pdo, int $homeId, array $rows): array
    {
        if (!$this->tableExists($pdo, 'dbo', 'HomesExtraPaymentPrices')) {
            throw new HttpException('Ekstra ucret tablolari kurulu degil. Once setup/collums veya setup/extra-payments calistirin.', 'SETUP_REQUIRED', 500);
        }

        $updated = 0;
        $legacyUpdated = 0;
        $skipped = [];
        $hasLegacyTable = $this->tableExists($pdo, 'dbo', 'HomesExtraPayments');

        foreach ($rows as $index => $row) {
            $type = $this->extraPaymentType($pdo, $row);
            $value = $this->moneyPayloadValue($row, ['fiyat', 'value', 'amount', 'tutar']);
            $currencyId = $this->currencyId($row);
            $priceType = $this->extraPaymentPriceType($row);
            $seasonIds = $this->seasonIds($row);
            $startDate = $this->normalizeDate($this->firstPayloadValue($row, ['tarih1', 'baslangicTarihi', 'startDate', 'start_date']));
            $endDate = $this->normalizeDate($this->firstPayloadValue($row, ['tarih2', 'bitisTarihi', 'endDate', 'end_date']));

            if ($type === [] || $value <= 0) {
                $skipped[] = [
                    'section' => 'ekstra_ucretler',
                    'index' => (string) $index,
                    'reason' => 'tip ve fiyat zorunlu.',
                ];
                continue;
            }
            $description = $this->extraPaymentDescription($row, $type);

            // Isitmasi ekstra ucretlerde tutulan site: sezonlara dokunulmaz, Kiralama Takvimi aktarimi gibi
            // HomesExtraPayments'a (site buradan okur) ve HomesExtraPaymentPrices'a yazilir.
            if (HeatingExtra::enabled() && HeatingExtra::isType($type['code'], $type['home_column_base'])) {
                $written = $this->saveHeatingExtra($pdo, $homeId, $row, $type, $value, $currencyId, $priceType, $seasonIds, $startDate, $endDate);
                if ($written === 0) {
                    $skipped[] = [
                        'section' => 'ekstra_ucretler',
                        'index' => (string) $index,
                        'reason' => 'Havuz isitma icin tarih araligi zorunlu.',
                    ];
                }
                $updated += $written;
                $legacyUpdated += $hasLegacyTable ? $written : 0;
                continue;
            }

            if ($startDate !== '' && $endDate !== '') {
                // Ayni hizmetin tarihleri cakismaz: yeni aralik eski kayitlarin ustune binerse eskiler kirpilir
                // (orn. 1-30 Aralik 1000 varken 15 Aralik-31 Ocak 2000 eklenince eski 1-14 Aralik 1000 kalir).
                $this->trimOverlappingExtraPaymentPrices($pdo, $homeId, (int) $type['id'], $startDate, $endDate);
                $seasonIds = $this->prepareSeasonsForExtraPaymentRange($pdo, $homeId, $startDate, $endDate);
            }

            if ($seasonIds === []) {
                $skipped[] = [
                    'section' => 'ekstra_ucretler',
                    'index' => (string) $index,
                    'reason' => 'seasonIds veya tarih araligina denk gelen sezon zorunlu.',
                ];
                continue;
            }

            $rowUpdated = 0;
            $legacyStartDate = '';
            $legacyEndDate = '';
            $usesSeasonColumn = $this->extraPaymentUsesSeasonColumn($type);
            // Sezona yazilan tiplerde (temizlik / isitma vb.) girilen aralik her zaman tek satir olarak saklanir
            // (sezonu olmayan gunler dahil); sonradan eklenen sezonlar degerini bu satirdan alir.
            $seasonRangeRow = $startDate !== '' && $endDate !== '' && $usesSeasonColumn;
            $singlePriceRowForRange = $startDate !== '' && $endDate !== '' && (count($seasonIds) > 1 || $seasonRangeRow);

            if ($singlePriceRowForRange) {
                $this->updateExtraPaymentTypeIncluded($pdo, (int) $type['id'], $row);
                $this->deactivateSeasonExtraPaymentPrices($pdo, $homeId, (int) $type['id'], $startDate, $endDate);
                // Cakisanlar yukarida kirpildi: aralik satiri yeni eklenir. (Eski upsert SeasonId IS NULL olan tum
                // satirlari guncelliyordu; ayni tipin diger araliklari da ezilirdi.)
                $this->insertExtraPaymentRangeRow($pdo, $homeId, (int) $type['id'], $startDate, $endDate, $value, $currencyId, $priceType, $description, $row);
                $updated++;
            }

            foreach ($seasonIds as $seasonId) {
                $season = $this->seasonRow($pdo, $homeId, $seasonId);
                if ($season === []) {
                    $skipped[] = [
                        'section' => 'ekstra_ucretler',
                        'index' => (string) $index,
                        'reason' => 'Secilen sezon bulunamadi: ' . $seasonId,
                    ];
                    continue;
                }

                $rowStart = $startDate !== '' ? $startDate : $this->normalizeDate($season['tarih1'] ?? '');
                $rowEnd = $endDate !== '' ? $endDate : $this->normalizeDate($season['tarih2'] ?? '');
                if ($startDate !== '' && $endDate !== '') {
                    $rowStart = $this->maxDate($startDate, $this->normalizeDate($season['tarih1'] ?? ''));
                    $rowEnd = $this->minDate($endDate, $this->normalizeDate($season['tarih2'] ?? ''));
                }
                if (!$singlePriceRowForRange) {
                    $this->updateExtraPaymentTypeIncluded($pdo, (int) $type['id'], $row);
                    $this->upsertExtraPaymentPrice($pdo, $homeId, $seasonId, (int) $type['id'], $rowStart, $rowEnd, $value, $currencyId, $priceType, $description, $usesSeasonColumn);
                    $updated++;
                }

                $this->updateSeasonExtraPaymentColumn($pdo, $homeId, $seasonId, $type, $value);
                // Temizlik: istekte gece siniri geldiyse (bos = 0) sezonun temizlikGece'si de yazilir
                // (gelmeyen istekler, orn. gorselden fiyat aktarma, mevcut gece sinirina dokunmaz)
                if (array_key_exists('ChargeNightLimit', $row) || array_key_exists('chargeNightLimit', $row)) {
                    $this->updateSeasonCleaningNights(
                        $pdo,
                        $homeId,
                        $seasonId,
                        $type,
                        $this->numericValue($row, ['ChargeNightLimit', 'chargeNightLimit'])
                    );
                }

                $rowUpdated++;
                $legacyStartDate = $legacyStartDate === '' ? $rowStart : $this->minDate($legacyStartDate, $rowStart);
                $legacyEndDate = $legacyEndDate === '' ? $rowEnd : $this->maxDate($legacyEndDate, $rowEnd);
            }

            // Hasar depozitosu villa geneli bir degerdir: eski panel gibi homes.hasar{site soneki} kolonuna da yazilir
            // (site bu kolondan okur). Ek ucret tablolarina yazma aynen devam eder.
            if ($rowUpdated > 0 && $this->isDamageDepositType($type)) {
                $this->updateHomeDamageDeposit($pdo, $homeId, $value);
            }

            // Temizlik / hasar ucretinin dovizi: site (api Price.php EkstraUcretlerDoviz, on yuz) bu ucretleri
            // homes.ekstra_doviz ile okur, bos ise villanin dovizini (homes.doviz) kullanir. Eski panel (emlak_duzenle.asp /
            // sezonlar.asp) bu alani ayrica kaydediyordu; secilen doviz buraya yazilmazsa TL girilen ucret villanin
            // dovizinde (orn. pound) gorunur.
            if ($rowUpdated > 0 && $currencyId > 0 && $this->usesHomeExtraCurrency($type)) {
                $this->updateHomeExtraCurrency($pdo, $homeId, $currencyId);
            }

            if (!$usesSeasonColumn && $hasLegacyTable && $rowUpdated > 0 && $legacyStartDate !== '' && $legacyEndDate !== '') {
                $this->upsertLegacyExtraPayment($pdo, $homeId, $row, $type, $legacyStartDate, $legacyEndDate, $value, $currencyId, $priceType, $description);
                $legacyUpdated++;
            }
        }

        return [
            'updated' => $updated,
            'legacy_updated' => $legacyUpdated,
            'ekstra_ucretler' => $this->extraPaymentPriceRowsForHome($pdo, $homeId),
            'legacy_ekstra_ucretler' => $this->legacyExtraPaymentRowsForHome($pdo, $homeId),
            'skipped' => $skipped,
        ];
    }

    /**
     * Havuz isitmayi sezona dokunmadan ekstra ucretlere yazar (HeatingExtra::enabled). Tarih gelmediyse secilen
     * sezonlarin tarihleri kullanilir. Ayni gune iki isitma ucreti dusmesin diye cakisan eski isitma satirlari kirpilir.
     *
     * @param array<string,mixed> $row
     * @param array{id:int,code:string,name:string,home_column_base:string,is_included:int} $type
     * @param array<int,int> $seasonIds
     * @return int yazilan aralik sayisi
     */
    private function saveHeatingExtra(
        PDO $pdo,
        int $homeId,
        array $row,
        array $type,
        float $value,
        int $currencyId,
        string $priceType,
        array $seasonIds,
        string $startDate,
        string $endDate
    ): int {
        $ranges = [];
        if ($startDate !== '' && $endDate !== '') {
            $ranges[] = [$startDate, $endDate];
        } else {
            foreach ($seasonIds as $seasonId) {
                $season = $this->seasonRow($pdo, $homeId, $seasonId);
                $start = $this->normalizeDate($season['tarih1'] ?? '');
                $end = $this->normalizeDate($season['tarih2'] ?? '');
                if ($start !== '' && $end !== '') {
                    $ranges[] = [$start, $end];
                }
            }
        }
        if ($ranges === []) {
            return 0;
        }

        // Site sadece gecelik / konaklama boyu bilir
        if ($priceType === 'haftalik' || $priceType === 'aylik') {
            $value = round($value / ($priceType === 'haftalik' ? 7 : 30));
        }
        if ($priceType !== 'konaklama' && $priceType !== 'tekseferlik') {
            $priceType = 'gunluk';
        }

        // Ad hep tipin adi: takvimden gelen satirlarla ayni gorunur
        $name = $type['name'] !== '' ? $type['name'] : 'Havuz Isıtma';
        $row['title'] = $name;
        $hasLegacyTable = $this->tableExists($pdo, 'dbo', 'HomesExtraPayments');
        $this->updateExtraPaymentTypeIncluded($pdo, $type['id'], $row);

        foreach ($ranges as $range) {
            [$start, $end] = $range;
            foreach ($this->heatingTypeIds($pdo, $type['id']) as $typeId) {
                $this->trimOverlappingExtraPaymentPrices($pdo, $homeId, $typeId, $start, $end);
            }
            $this->insertExtraPaymentRangeRow($pdo, $homeId, $type['id'], $start, $end, $value, $currencyId, $priceType, $name, $row);

            if ($hasLegacyTable) {
                $this->trimOverlappingLegacyHeating($pdo, $homeId, $name, $start, $end);
                $legacy = $this->upsertLegacyExtraPayment($pdo, $homeId, $row, $type, $start, $end, $value, $currencyId, $priceType, $name);
                foreach (HeatingExtra::translatedTitles() as $column => $title) {
                    if ((int) ($legacy['extraPaymentId'] ?? 0) > 0 && $this->columnExists($pdo, 'dbo', 'HomesExtraPayments', $column)) {
                        $pdo->prepare("UPDATE dbo.HomesExtraPayments SET [{$column}] = :title WHERE id = :id")
                            ->execute([':title' => $title, ':id' => (int) $legacy['extraPaymentId']]);
                    }
                }
            }
        }

        return count($ranges);
    }

    /**
     * Isitma sayilan tum ek ucret tipleri (eski "Havuz Isitma Ucreti" gibi ayri acilmis tipler dahil).
     *
     * @return array<int,int>
     */
    private function heatingTypeIds(PDO $pdo, int $typeId): array
    {
        $ids = [$typeId];
        $rows = $pdo->query('SELECT ExtraPaymentTypeId AS id, Name AS name FROM dbo.HomesExtraPaymentTypes')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $typeRow) {
            if (HeatingExtra::isTitle((string) $typeRow['name'])) {
                $ids[] = (int) $typeRow['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /** HomesExtraPayments'ta aralikla cakisan isitma satirlarini kirpar (trimOverlappingExtraPaymentPrices ile ayni kural). */
    private function trimOverlappingLegacyHeating(PDO $pdo, int $homeId, string $name, string $startDate, string $endDate): void
    {
        $stmt = $pdo->prepare(
            'SELECT *, CASE WHEN start_date < CONVERT(date, :s1, 104) THEN 1 ELSE 0 END AS leftOut,
                    CASE WHEN end_date > CONVERT(date, :e1, 104) THEN 1 ELSE 0 END AS rightOut
             FROM dbo.HomesExtraPayments
             WHERE homesId = :homeId AND start_date <= CONVERT(date, :e2, 104) AND end_date >= CONVERT(date, :s2, 104)'
        );
        $stmt->execute([':homeId' => $homeId, ':s1' => $startDate, ':e1' => $endDate, ':s2' => $startDate, ':e2' => $endDate]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $old) {
            $title = trim((string) ($old['title'] ?? ''));
            if ($title !== $name && !HeatingExtra::isTitle($title)) {
                continue;
            }
            $id = (int) $old['id'];
            $leftOut = (int) $old['leftOut'] === 1;
            $rightOut = (int) $old['rightOut'] === 1;

            if (!$leftOut && !$rightOut) {
                $this->deleteLegacyExtraPaymentById($pdo, $id);
                continue;
            }
            if ($leftOut && $rightOut) {
                // Sag parca: diger tum kolonlariyla (dil basliklari, KtKaynak ...) kopyalanir
                unset($old['id'], $old['leftOut'], $old['rightOut'], $old['start_date']);
                $columns = '[' . implode('], [', array_keys($old)) . ']';
                $pdo->prepare(
                    "INSERT INTO dbo.HomesExtraPayments (start_date, {$columns})
                     SELECT DATEADD(day, 1, CONVERT(date, :endDate, 104)), {$columns} FROM dbo.HomesExtraPayments WHERE id = :id"
                )->execute([':endDate' => $endDate, ':id' => $id]);
            }
            if ($leftOut) {
                $pdo->prepare('UPDATE dbo.HomesExtraPayments SET end_date = DATEADD(day, -1, CONVERT(date, :startDate, 104)) WHERE id = :id')
                    ->execute([':startDate' => $startDate, ':id' => $id]);
            } else {
                $pdo->prepare('UPDATE dbo.HomesExtraPayments SET start_date = DATEADD(day, 1, CONVERT(date, :endDate, 104)) WHERE id = :id')
                    ->execute([':endDate' => $endDate, ':id' => $id]);
            }
        }
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function extraPaymentPriceRowsForHome(PDO $pdo, int $homeId): array
    {
        $idSelect = $this->columnExists($pdo, 'dbo', 'HomesExtraPaymentPrices', 'id')
            ? 'ep.[id] AS id'
            : 'CAST(NULL AS int) AS id';
        $legacyOptionalValue = 'CAST(CASE WHEN ept.IsIncluded = 1 THEN 0 ELSE 1 END AS bit)';
        $legacyOptionalJoin = '';
        if ($this->tableExists($pdo, 'dbo', 'HomesExtraPayments')) {
            $legacyOptionalValue = 'COALESCE(legacy_ep.IsOptional, CAST(CASE WHEN ept.IsIncluded = 1 THEN 0 ELSE 1 END AS bit))';
            $legacyOptionalJoin = "
             OUTER APPLY (
                 SELECT TOP 1 lep.IsOptional
                 FROM dbo.HomesExtraPayments lep
                 WHERE lep.homesId = ep.HomesId
                   AND lep.title = COALESCE(NULLIF(ep.Description, N''), ept.Name, ept.Code)
                   AND lep.start_date = ep.StartDate
                   AND lep.end_date = ep.EndDate
                 ORDER BY lep.id ASC
             ) legacy_ep";
        }

        $stmt = $pdo->prepare(
            "SELECT
                    {$idSelect},
                    ep.ExtraPaymentPriceId AS extraPaymentPriceId,
                    ep.HomesId AS homesId,
                    ep.SeasonId AS seasonId,
                    ep.ExtraPaymentTypeId AS extraPaymentTypeId,
                    ep.StartDate AS startDate,
                    ep.EndDate AS endDate,
                    ep.CurrencyId AS currencyId,
                    ep.PriceType AS priceType,
                    ep.Value AS value,
                    ep.Description AS description,
                    {$legacyOptionalValue} AS IsOptional
             FROM dbo.HomesExtraPaymentPrices ep
             INNER JOIN dbo.HomesExtraPaymentTypes ept ON ept.ExtraPaymentTypeId = ep.ExtraPaymentTypeId
             {$legacyOptionalJoin}
             WHERE ep.HomesId = :homeId
               AND ep.IsDeleted = 0
               AND ept.IsDeleted = 0
             ORDER BY ep.StartDate ASC, ep.EndDate ASC, ep.ExtraPaymentPriceId ASC"
        );
        $stmt->execute([':homeId' => $homeId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function legacyExtraPaymentRowsForHome(PDO $pdo, int $homeId): array
    {
        if (!$this->tableExists($pdo, 'dbo', 'HomesExtraPayments')) {
            return [];
        }

        $chargeNightLimitSelect = $this->columnExists($pdo, 'dbo', 'HomesExtraPayments', 'ChargeNightLimit')
            ? 'ChargeNightLimit AS chargeNightLimit'
            : 'CAST(NULL AS int) AS chargeNightLimit';

        $stmt = $pdo->prepare(
            "SELECT
                    id AS extraPaymentId,
                    homesId,
                    title,
                    Type AS type,
                    start_date AS startDate,
                    end_date AS endDate,
                    amount,
                    price,
                    CurrencyId AS currencyId,
                    IsOptional AS isOptional,
                    {$chargeNightLimitSelect}
             FROM dbo.HomesExtraPayments
             WHERE homesId = :homeId
             ORDER BY start_date ASC, end_date ASC, id ASC"
        );
        $stmt->execute([':homeId' => $homeId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array{updated:int,skipped:array<int,array<string,string>>}
     */
    private function updateDiscounts(PDO $pdo, int $homeId, array $rows, int $siteId): array
    {
        $updated = 0;
        $skipped = [];

        foreach ($rows as $index => $row) {
            $startDate = $this->normalizeDate($this->firstPayloadValue($row, ['tarih1', 'baslangicTarihi', 'startDate', 'start_date']));
            $endDate = $this->normalizeDate($this->firstPayloadValue($row, ['tarih2', 'bitisTarihi', 'endDate', 'end_date']));
            $showStartDate = $this->normalizeDate($this->firstPayloadValue($row, ['showDate1', 'showdate1', 'etkinBaslangicTarihi', 'show_start_date']));
            $showEndDate = $this->normalizeDate($this->firstPayloadValue($row, ['showDate2', 'showdate2', 'etkinBitisTarihi', 'show_end_date']));
            $rate = $this->numericValue($row, ['oran', 'rate', 'discountRate']);
            $fakeRate = $this->numericValue($row, ['sahte_oran', 'sahteOran', 'fakeRate']);
            // Indirim turu: degerler siteye gore (config homes_discount_types; vv 1 Acenta / 2 Ev Sahibi / 3 Genel,
            // garantivillam 1 Genel / 2 Acenta). Listede yoksa 0: eklemede varsayilan, guncellemede mevcut deger korunur.
            // Secim kapaliysa (ovillam) hep varsayilan.
            $discountType = HomesDiscountTypes::forSave(
                $this->firstPayloadValue($row, ['discountType', 'discount_type', 'indirimTuru']),
                $this->app
            ) ?? 0;

            if ($startDate === '' || $endDate === '' || $showStartDate === '' || $showEndDate === '') {
                $skipped[] = [
                    'section' => 'indirimler',
                    'index' => (string) $index,
                    'reason' => 'tarih1, tarih2, showDate1 ve showDate2 zorunlu.',
                ];
                continue;
            }

            $discountId = $this->numericValue($row, ['id', 'discountId', 'indirimId']);

            // Ayni tarihlere birden fazla indirim olmaz: konaklama tarihleri cakisan baska indirim varsa atlanir.
            $overlap = $this->overlappingDiscount($pdo, $homeId, $startDate, $endDate, $discountId);
            if ($overlap !== null) {
                $skipped[] = [
                    'section' => 'indirimler',
                    'index' => (string) $index,
                    'reason' => 'Bu tarihlerde zaten bir indirim var (' . $overlap . '). Ayni tarihe birden fazla indirim eklenemez.',
                ];
                continue;
            }

            if ($discountId > 0) {
                $stmt = $pdo->prepare(
                    "UPDATE indirimler
                     SET tarih1 = CONVERT(date, :tarih1, 104),
                         tarih2 = CONVERT(date, :tarih2, 104),
                         showDate1 = CONVERT(date, :showDate1, 104),
                         showDate2 = CONVERT(date, :showDate2, 104),
                         oran = :oran,
                         sahte_oran = :sahte_oran,
                         site = :site,
                         discountType = CASE WHEN :discountType > 0 THEN :discountType2 ELSE discountType END
                     WHERE id = :id AND emlak = :homeId"
                );
                $stmt->execute([
                    ':tarih1' => $startDate,
                    ':tarih2' => $endDate,
                    ':showDate1' => $showStartDate,
                    ':showDate2' => $showEndDate,
                    ':oran' => $rate,
                    ':sahte_oran' => $fakeRate,
                    ':site' => $siteId,
                    ':discountType' => $discountType,
                    ':discountType2' => $discountType,
                    ':id' => $discountId,
                    ':homeId' => $homeId,
                ]);
                if ($stmt->rowCount() > 0 || $this->discountExists($pdo, $homeId, $discountId)) {
                    $updated++;
                    continue;
                }

                $skipped[] = [
                    'section' => 'indirimler',
                    'index' => (string) $index,
                    'reason' => 'Secilen indirim bulunamadi: ' . $discountId,
                ];
                continue;
            }

            $stmt = $pdo->prepare(
                "INSERT INTO indirimler (emlak, tarih1, tarih2, site, showDate1, showDate2, oran, sahte_oran, discountType)
                 VALUES (:homeId, CONVERT(date, :tarih1, 104), CONVERT(date, :tarih2, 104), :site, CONVERT(date, :showDate1, 104), CONVERT(date, :showDate2, 104), :oran, :sahte_oran, :discountType)"
            );
            $stmt->execute([
                ':homeId' => $homeId,
                ':tarih1' => $startDate,
                ':tarih2' => $endDate,
                ':site' => $siteId,
                ':showDate1' => $showStartDate,
                ':showDate2' => $showEndDate,
                ':oran' => $rate,
                ':sahte_oran' => $fakeRate,
                ':discountType' => $discountType > 0 ? $discountType : HomesDiscountTypes::config($this->app)['default'],
            ]);
            $updated++;
        }

        return ['updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * Villada [startDate, endDate] (gg.aa.yyyy, dahil) konaklama tarihleriyle cakisan baska indirim:
     * "gg.aa.yyyy - gg.aa.yyyy %oran" ya da null. $exceptId: guncellenen indirimin kendisi.
     */
    private function overlappingDiscount(PDO $pdo, int $homeId, string $startDate, string $endDate, int $exceptId): ?string
    {
        $stmt = $pdo->prepare(
            "SELECT TOP 1 CONVERT(varchar(10), tarih1, 104) AS t1, CONVERT(varchar(10), tarih2, 104) AS t2, oran
             FROM indirimler
             WHERE emlak = :homeId
               AND id <> :exceptId
               AND tarih1 <= CONVERT(date, :endDate, 104)
               AND tarih2 >= CONVERT(date, :startDate, 104)
             ORDER BY tarih1"
        );
        $stmt->execute([
            ':homeId' => $homeId,
            ':exceptId' => $exceptId,
            ':startDate' => $startDate,
            ':endDate' => $endDate,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? trim((string) $row['t1']) . ' - ' . trim((string) $row['t2']) . ' %' . trim((string) $row['oran']) : null;
    }

    private function discountExists(PDO $pdo, int $homeId, int $discountId): bool
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM indirimler WHERE id = :id AND emlak = :homeId');
        $stmt->execute([
            ':id' => $discountId,
            ':homeId' => $homeId,
        ]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * @param mixed $value
     */
    private function normalizeDate($value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        foreach (['d.m.Y', 'd/m/Y', 'Y-m-d', 'Y.m.d'] as $format) {
            $date = \DateTime::createFromFormat($format, $value);
            if ($date instanceof \DateTime) {
                return $date->format('d.m.Y');
            }
        }

        try {
            return (new \DateTime($value))->format('d.m.Y');
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * @param array<string,mixed> $row
     */
    private function priceValue(array $row): float
    {
        $weekly = $this->firstPayloadValue($row, ['haftalik_fiyat', 'haftalikFiyat', 'weeklyPrice']);
        if (is_numeric($weekly) && (float) $weekly > 0) {
            return (float) $weekly;
        }

        $daily = $this->firstPayloadValue($row, ['gecelik_fiyat', 'gunluk_fiyat', 'gunlukFiyat', 'dailyPrice']);
        if (is_numeric($daily) && (float) $daily > 0) {
            return (float) $daily * 7;
        }

        $price = $this->firstPayloadValue($row, ['fiyat', 'price']);
        if (!is_numeric($price) || (float) $price <= 0) {
            return 0.0;
        }

        $priceType = strtolower(trim((string) $this->firstPayloadValue($row, ['fiyatTipi', 'fiyat_tipi', 'priceType'])));
        if (in_array($priceType, ['gunluk', 'daily', 'day', '1'], true)) {
            return (float) $price * 7;
        }

        return (float) $price;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{id:int,code:string,name:string,home_column_base:string,is_included:int}
     */
    private function extraPaymentType(PDO $pdo, array $row): array
    {
        $typeId = $this->numericValue($row, ['extraPaymentTypeId', 'typeId', 'typeid', 'tipId']);
        if ($typeId > 0) {
            $stmt = $pdo->prepare(
                'SELECT ExtraPaymentTypeId, Code, Name, HomeColumnBase, IsIncluded
                 FROM dbo.HomesExtraPaymentTypes
                 WHERE ExtraPaymentTypeId = :id AND IsDeleted = 0'
            );
            $stmt->execute([':id' => $typeId]);
        } else {
            $code = strtolower(trim((string) $this->firstPayloadValue($row, ['typeCode', 'tip', 'kod', 'code'])));
            $codeMap = [
                'hasardepozitosu' => 'hasar',
                'hasar_depozitosu' => 'hasar',
                'elektriksu' => 'elektrik',
                'elektrik-su' => 'elektrik',
                'elektrik_su' => 'elektrik',
            ];
            $code = $codeMap[$code] ?? $code;
            if ($code === '') {
                return [];
            }

            $stmt = $pdo->prepare(
                'SELECT ExtraPaymentTypeId, Code, Name, HomeColumnBase, IsIncluded
                 FROM dbo.HomesExtraPaymentTypes
                 WHERE Code = :code AND IsDeleted = 0'
            );
            $stmt->execute([':code' => $code]);
        }

        $type = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($type)) {
            return [];
        }

        return [
            'id' => (int) ($type['ExtraPaymentTypeId'] ?? 0),
            'code' => strtolower((string) ($type['Code'] ?? '')),
            'name' => (string) ($type['Name'] ?? ''),
            'home_column_base' => strtolower((string) ($type['HomeColumnBase'] ?? '')),
            'is_included' => (int) ($type['IsIncluded'] ?? 0),
        ];
    }

    /**
     * @param array<string,mixed> $row
     */
    private function updateExtraPaymentTypeIncluded(PDO $pdo, int $typeId, array $row): void
    {
        foreach (['included', 'isIncluded', 'IsIncluded'] as $key) {
            if (!array_key_exists($key, $row)) {
                continue;
            }

            $stmt = $pdo->prepare(
                'UPDATE dbo.HomesExtraPaymentTypes
                 SET IsIncluded = :isIncluded
                 WHERE ExtraPaymentTypeId = :typeId AND IsDeleted = 0'
            );
            $stmt->execute([
                ':typeId' => $typeId,
                ':isIncluded' => $this->boolPayloadValue($row, [$key]) ? 1 : 0,
            ]);

            return;
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<int,int>
     */
    private function seasonIds(array $row): array
    {
        $value = $this->firstPayloadValue($row, ['seasonIds', 'sezonIds', 'season_ids', 'sezon_ids']);
        if ($value === '') {
            $single = $this->numericValue($row, ['seasonId', 'sezonId']);
            return $single > 0 ? [$single] : [];
        }

        $ids = [];
        foreach ($this->normalizeListValue($value) as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return array<int,int>
     */
    private function prepareSeasonsForExtraPaymentRange(PDO $pdo, int $homeId, string $startDate, string $endDate): array
    {
        // sezonlar tarihleri iki bicimde olabilir (gg.aa.yyyy, yyyy-aa-gg).
        $anyTarih1 = \App\Support\SqlDate::any('tarih1');
        $anyTarih2 = \App\Support\SqlDate::any('tarih2');
        $stmt = $pdo->prepare(
            "SELECT id,
                    tarih1,
                    tarih2
             FROM sezonlar
             WHERE islem_id = :homeId
               AND islem = 'emlak'
               AND {$anyTarih1} <= CONVERT(date, :endDate, 104)
               AND {$anyTarih2} >= CONVERT(date, :startDate, 104)
             ORDER BY {$anyTarih1} ASC, id ASC"
        );
        $stmt->execute([
            ':homeId' => $homeId,
            ':startDate' => $startDate,
            ':endDate' => $endDate,
        ]);

        $seasonIds = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $season) {
            $seasonIds = array_merge($seasonIds, $this->splitSeasonForExtraPaymentRange($pdo, $season, $startDate, $endDate));
        }

        return array_values(array_unique(array_map('intval', $seasonIds)));
    }

    /**
     * @param array<string,mixed> $season
     * @return array<int,int>
     */
    private function splitSeasonForExtraPaymentRange(PDO $pdo, array $season, string $startDate, string $endDate): array
    {
        $seasonId = (int) ($season['id'] ?? 0);
        $seasonStart = $this->normalizeDate($season['tarih1'] ?? '');
        $seasonEnd = $this->normalizeDate($season['tarih2'] ?? '');
        if ($seasonId <= 0 || $seasonStart === '' || $seasonEnd === '') {
            return [];
        }

        $overlapStart = $this->maxDate($seasonStart, $startDate);
        $overlapEnd = $this->minDate($seasonEnd, $endDate);
        if ($this->compareDates($overlapStart, $overlapEnd) > 0) {
            return [];
        }

        if ($overlapStart === $seasonStart && $overlapEnd === $seasonEnd) {
            return [$seasonId];
        }

        if ($this->compareDates($seasonStart, $overlapStart) < 0) {
            $this->updateSeasonDateRange($pdo, $seasonId, $seasonStart, $this->dateAdd($overlapStart, -1));
            $targetSeasonId = $this->copySeasonWithDateRange($pdo, $seasonId, $overlapStart, $overlapEnd);
        } else {
            $this->updateSeasonDateRange($pdo, $seasonId, $overlapStart, $overlapEnd);
            $targetSeasonId = $seasonId;
        }

        if ($this->compareDates($overlapEnd, $seasonEnd) < 0) {
            $this->copySeasonWithDateRange($pdo, $seasonId, $this->dateAdd($overlapEnd, 1), $seasonEnd);
        }

        return $targetSeasonId > 0 ? [$targetSeasonId] : [];
    }

    private function updateSeasonDateRange(PDO $pdo, int $seasonId, string $startDate, string $endDate): void
    {
        $columns = $this->sezonlarColumns($pdo);
        $dateSet = '';
        if (isset($columns['tarih1_date'])) {
            $dateSet .= ', tarih1_date = CONVERT(date, :tarih1Date, 104)';
        }
        if (isset($columns['tarih2_date'])) {
            $dateSet .= ', tarih2_date = CONVERT(date, :tarih2Date, 104)';
        }

        $stmt = $pdo->prepare(
            "UPDATE sezonlar
             SET tarih1 = :tarih1,
                 tarih2 = :tarih2
                 {$dateSet}
             WHERE id = :id"
        );
        $params = [
            ':id' => $seasonId,
            ':tarih1' => $startDate,
            ':tarih2' => $endDate,
        ];
        if (isset($columns['tarih1_date'])) {
            $params[':tarih1Date'] = $startDate;
        }
        if (isset($columns['tarih2_date'])) {
            $params[':tarih2Date'] = $endDate;
        }
        $stmt->execute($params);
    }

    private function copySeasonWithDateRange(PDO $pdo, int $sourceSeasonId, string $startDate, string $endDate): int
    {
        $availableColumns = $this->sezonlarColumns($pdo);
        $copyColumns = [];
        foreach ([
                     'site',
                     'islem',
                     'islem_id',
                     'fiyat',
                     'gece',
                     'sezon',
                     'temizlikgece',
                     'temizlikFiyat',
                     'isitmaFiyat',
                     'isitmaHizmetDisi',
                 ] as $column) {
            if (isset($availableColumns[strtolower($column)])) {
                $copyColumns[] = $column;
            }
        }

        $insertColumns = ['tarih1', 'tarih2'];
        $selectColumns = [':tarih1', ':tarih2'];
        if (isset($availableColumns['tarih1_date'])) {
            $insertColumns[] = 'tarih1_date';
            $selectColumns[] = 'CONVERT(date, :tarih1Date, 104)';
        }
        if (isset($availableColumns['tarih2_date'])) {
            $insertColumns[] = 'tarih2_date';
            $selectColumns[] = 'CONVERT(date, :tarih2Date, 104)';
        }
        $insertColumns = array_merge($insertColumns, $copyColumns);
        $selectColumns = array_merge($selectColumns, array_map(function (string $column): string {
            return '[' . $column . ']';
        }, $copyColumns));

        $stmt = $pdo->prepare(
            'INSERT INTO sezonlar ([' . implode('], [', $insertColumns) . '])
             OUTPUT INSERTED.id
             SELECT ' . implode(', ', $selectColumns) . '
             FROM sezonlar
             WHERE id = :id'
        );
        $params = [
            ':id' => $sourceSeasonId,
            ':tarih1' => $startDate,
            ':tarih2' => $endDate,
        ];
        if (isset($availableColumns['tarih1_date'])) {
            $params[':tarih1Date'] = $startDate;
        }
        if (isset($availableColumns['tarih2_date'])) {
            $params[':tarih2Date'] = $endDate;
        }
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Sezonlar tablosunun yazilabilir kolonlari. Computed kolonlar (bazi firmalarda tarih1_date/tarih2_date
     * tarih1/tarih2'den hesaplanir) INSERT/UPDATE'e girmesin diye listeden cikarilir.
     *
     * @return array<string,bool>
     */
    private function sezonlarColumns(PDO $pdo): array
    {
        $stmt = $pdo->query(
            "SELECT COLUMN_NAME
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_NAME = 'sezonlar'
               AND ISNULL(COLUMNPROPERTY(OBJECT_ID(QUOTENAME(TABLE_SCHEMA) + '.' + QUOTENAME(TABLE_NAME)), COLUMN_NAME, 'IsComputed'), 0) = 0"
        );
        $columns = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $column) {
            $columns[strtolower((string) $column)] = true;
        }

        return $columns;
    }

    private function maxDate(string $left, string $right): string
    {
        if ($right === '') {
            return $left;
        }
        if ($left === '') {
            return $right;
        }

        return $this->compareDates($left, $right) >= 0 ? $left : $right;
    }

    private function minDate(string $left, string $right): string
    {
        if ($right === '') {
            return $left;
        }
        if ($left === '') {
            return $right;
        }

        return $this->compareDates($left, $right) <= 0 ? $left : $right;
    }

    private function compareDates(string $left, string $right): int
    {
        $leftDate = \DateTime::createFromFormat('d.m.Y', $left);
        $rightDate = \DateTime::createFromFormat('d.m.Y', $right);
        if (!$leftDate instanceof \DateTime || !$rightDate instanceof \DateTime) {
            return strcmp($left, $right);
        }

        return $leftDate <=> $rightDate;
    }

    private function dateAdd(string $date, int $days): string
    {
        $dateTime = \DateTime::createFromFormat('d.m.Y', $date);
        if (!$dateTime instanceof \DateTime) {
            return $date;
        }

        $dateTime->modify(($days >= 0 ? '+' : '') . $days . ' day');

        return $dateTime->format('d.m.Y');
    }

    /**
     * @return array<string,mixed>
     */
    private function seasonRow(PDO $pdo, int $homeId, int $seasonId): array
    {
        $stmt = $pdo->prepare(
            "SELECT id, tarih1, tarih2, fiyat, gece, sezon
             FROM sezonlar
             WHERE id = :id AND islem_id = :homeId AND islem = 'emlak'"
        );
        $stmt->execute([
            ':id' => $seasonId,
            ':homeId' => $homeId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    private function deleteLegacyExtraPaymentById(PDO $pdo, int $legacyId): int
    {
        if (!$this->tableExists($pdo, 'dbo', 'HomesExtraPayments')) {
            return 0;
        }

        $stmt = $pdo->prepare('DELETE FROM dbo.HomesExtraPayments WHERE id = :legacyId');
        $stmt->execute([':legacyId' => $legacyId]);

        return $stmt->rowCount();
    }

    private function upsertExtraPaymentPrice(
        PDO $pdo,
        int $homeId,
        int $seasonId,
        int $typeId,
        string $startDate,
        string $endDate,
        float $value,
        int $currencyId,
        string $priceType,
        string $description,
        bool $updateExisting
    ): array {
        $seasonIdParam = $seasonId > 0 ? $seasonId : null;
        $seasonWhere = $seasonId > 0 ? 'SeasonId = :seasonId' : 'SeasonId IS NULL';

        if ($updateExisting) {
            $stmt = $pdo->prepare(
                "UPDATE dbo.HomesExtraPaymentPrices
                 SET StartDate = CONVERT(date, :startDate, 104),
                     EndDate = CONVERT(date, :endDate, 104),
                     CurrencyId = :currencyId,
                     PriceType = :priceType,
                     Value = :value,
                     Description = :description,
                     UpdatedOn = GETDATE(),
                     IsDeleted = 0
                 WHERE HomesId = :homeId
                   AND {$seasonWhere}
                   AND ExtraPaymentTypeId = :typeId"
            );
            $params = [
                ':homeId' => $homeId,
                ':typeId' => $typeId,
                ':startDate' => $startDate,
                ':endDate' => $endDate,
                ':currencyId' => $currencyId > 0 ? $currencyId : null,
                ':priceType' => $priceType,
                ':value' => $value,
                ':description' => $description,
            ];
            if ($seasonId > 0) {
                $params[':seasonId'] = $seasonId;
            }
            $stmt->execute($params);

            if ($stmt->rowCount() > 0) {
                return $this->extraPaymentPriceRow($pdo, $homeId, $seasonId, $typeId, $startDate, $endDate, $priceType);
            }
        } elseif ($this->extraPaymentPriceExists($pdo, $homeId, $seasonId, $typeId, $startDate, $endDate, $priceType)) {
            return $this->extraPaymentPriceRow($pdo, $homeId, $seasonId, $typeId, $startDate, $endDate, $priceType);
        }

        $stmt = $pdo->prepare(
            "INSERT INTO dbo.HomesExtraPaymentPrices
                (HomesId, SeasonId, StartDate, EndDate, CurrencyId, PriceType, ExtraPaymentTypeId, Value, Description, CreatedOn, IsDeleted)
             VALUES
                (:homeId, :seasonId, CONVERT(date, :startDate, 104), CONVERT(date, :endDate, 104), :currencyId, :priceType, :typeId, :value, :description, GETDATE(), 0)"
        );
        $stmt->execute([
            ':homeId' => $homeId,
            ':seasonId' => $seasonIdParam,
            ':typeId' => $typeId,
            ':startDate' => $startDate,
            ':endDate' => $endDate,
            ':currencyId' => $currencyId > 0 ? $currencyId : null,
            ':priceType' => $priceType,
            ':value' => $value,
            ':description' => $description,
        ]);

        return $this->extraPaymentPriceRow($pdo, $homeId, $seasonId, $typeId, $startDate, $endDate, $priceType);
    }

    private function extraPaymentPriceExists(
        PDO $pdo,
        int $homeId,
        int $seasonId,
        int $typeId,
        string $startDate,
        string $endDate,
        string $priceType
    ): bool {
        $seasonWhere = $seasonId > 0 ? 'SeasonId = :seasonId' : 'SeasonId IS NULL';
        $stmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM dbo.HomesExtraPaymentPrices
             WHERE HomesId = :homeId
               AND {$seasonWhere}
               AND ExtraPaymentTypeId = :typeId
               AND StartDate = CONVERT(date, :startDate, 104)
               AND EndDate = CONVERT(date, :endDate, 104)
               AND PriceType = :priceType
               AND IsDeleted = 0"
        );
        $params = [
            ':homeId' => $homeId,
            ':typeId' => $typeId,
            ':startDate' => $startDate,
            ':endDate' => $endDate,
            ':priceType' => $priceType,
        ];
        if ($seasonId > 0) {
            $params[':seasonId'] = $seasonId;
        }
        $stmt->execute($params);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * @return array<string,mixed>
     */
    private function extraPaymentPriceRow(
        PDO $pdo,
        int $homeId,
        int $seasonId,
        int $typeId,
        string $startDate,
        string $endDate,
        string $priceType
    ): array {
        $seasonWhere = $seasonId > 0 ? 'SeasonId = :seasonId' : 'SeasonId IS NULL';
        $idSelect = $this->columnExists($pdo, 'dbo', 'HomesExtraPaymentPrices', 'id')
            ? '[id] AS id'
            : 'CAST(NULL AS int) AS id';

        $stmt = $pdo->prepare(
            "SELECT TOP 1
                    {$idSelect},
                    ExtraPaymentPriceId AS extraPaymentPriceId,
                    HomesId AS homesId,
                    SeasonId AS seasonId,
                    ExtraPaymentTypeId AS extraPaymentTypeId,
                    StartDate AS startDate,
                    EndDate AS endDate,
                    CurrencyId AS currencyId,
                    PriceType AS priceType,
                    Value AS value,
                    Description AS description
             FROM dbo.HomesExtraPaymentPrices
             WHERE HomesId = :homeId
               AND {$seasonWhere}
               AND ExtraPaymentTypeId = :typeId
               AND StartDate = CONVERT(date, :startDate, 104)
               AND EndDate = CONVERT(date, :endDate, 104)
               AND PriceType = :priceType
               AND IsDeleted = 0
             ORDER BY ExtraPaymentPriceId DESC"
        );
        $params = [
            ':homeId' => $homeId,
            ':typeId' => $typeId,
            ':startDate' => $startDate,
            ':endDate' => $endDate,
            ':priceType' => $priceType,
        ];
        if ($seasonId > 0) {
            $params[':seasonId'] = $seasonId;
        }
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /**
     * Ek ucretin girilen tarih araligini tek satir (SeasonId NULL) olarak ekler. Temizlikte gece siniri
     * (ChargeNightLimit, kolon varsa) da saklanir; sonradan eklenen sezonlar degerlerini bu satirdan alir.
     *
     * @param array<string,mixed> $row Istek satiri (ChargeNightLimit icin)
     */
    private function insertExtraPaymentRangeRow(
        PDO $pdo,
        int $homeId,
        int $typeId,
        string $startDate,
        string $endDate,
        float $value,
        int $currencyId,
        string $priceType,
        string $description,
        array $row
    ): void {
        $hasNightColumn = $this->columnExists($pdo, 'dbo', 'HomesExtraPaymentPrices', 'ChargeNightLimit');
        $hasNight = $hasNightColumn && (array_key_exists('ChargeNightLimit', $row) || array_key_exists('chargeNightLimit', $row));
        $stmt = $pdo->prepare(
            'INSERT INTO dbo.HomesExtraPaymentPrices
                (HomesId, SeasonId, StartDate, EndDate, CurrencyId, PriceType, ExtraPaymentTypeId, Value, Description, CreatedOn, IsDeleted'
            . ($hasNight ? ', ChargeNightLimit' : '') . ')
             VALUES
                (:homeId, NULL, CONVERT(date, :startDate, 104), CONVERT(date, :endDate, 104), :currencyId, :priceType, :typeId, :value, :description, GETDATE(), 0'
            . ($hasNight ? ', :nights' : '') . ')'
        );
        $params = [
            ':homeId' => $homeId,
            ':typeId' => $typeId,
            ':startDate' => $startDate,
            ':endDate' => $endDate,
            ':currencyId' => $currencyId > 0 ? $currencyId : null,
            ':priceType' => $priceType,
            ':value' => $value,
            ':description' => $description,
        ];
        if ($hasNight) {
            $params[':nights'] = max(0, $this->numericValue($row, ['ChargeNightLimit', 'chargeNightLimit']));
        }
        $stmt->execute($params);
    }

    /**
     * Sezon eklenince / tarihleri degisince: sezona yazilan ek ucret tiplerinin (temizlik -> temizlikFiyat + temizlikGece,
     * isitma -> isitmaFiyat, aktif) tarih araligi satirlarindan sezonu kapsayani bulunur ve degeri sezona yazilir.
     * Sezonun baslangicini kapsayan satir onceliklidir, yoksa sezonla kesisen en yeni satir. Satir yoksa sezona dokunulmaz.
     */
    private function applyExtraPaymentRangesToSeason(PDO $pdo, int $homeId, int $seasonId, string $startDate, string $endDate): void
    {
        if ($seasonId <= 0 || $startDate === '' || $endDate === ''
            || !$this->tableExists($pdo, 'dbo', 'HomesExtraPaymentPrices') || !$this->tableExists($pdo, 'dbo', 'HomesExtraPaymentTypes')) {
            return;
        }
        $seasonColumns = $this->sezonlarColumns($pdo);
        $nightSelect = $this->columnExists($pdo, 'dbo', 'HomesExtraPaymentPrices', 'ChargeNightLimit')
            ? 'ep.ChargeNightLimit' : 'CAST(NULL AS int)';

        foreach (['temizlik' => 'temizlikFiyat', 'isitma' => 'isitmaFiyat'] as $base => $column) {
            if (!isset($seasonColumns[strtolower($column)]) || ($base === 'isitma' && HeatingExtra::enabled())) {
                continue;
            }
            $stmt = $pdo->prepare(
                "SELECT TOP 1 ep.Value AS value, {$nightSelect} AS nights
                 FROM dbo.HomesExtraPaymentPrices ep
                 INNER JOIN dbo.HomesExtraPaymentTypes ept ON ept.ExtraPaymentTypeId = ep.ExtraPaymentTypeId
                 WHERE ep.HomesId = :homeId
                   AND ISNULL(ep.IsDeleted, 0) = 0
                   AND ISNULL(ept.IsDeleted, 0) = 0
                   AND (LOWER(ept.HomeColumnBase) = :base OR LOWER(ept.Code) = :base2)
                   AND ep.StartDate <= CONVERT(date, :endDate, 104)
                   AND ep.EndDate >= CONVERT(date, :startDate, 104)
                 ORDER BY CASE WHEN ep.StartDate <= CONVERT(date, :startDate2, 104) AND ep.EndDate >= CONVERT(date, :startDate3, 104) THEN 0 ELSE 1 END,
                          ep.ExtraPaymentPriceId DESC"
            );
            $stmt->execute([
                ':homeId' => $homeId,
                ':base' => $base,
                ':base2' => $base,
                ':startDate' => $startDate,
                ':endDate' => $endDate,
                ':startDate2' => $startDate,
                ':startDate3' => $startDate,
            ]);
            $fee = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($fee)) {
                continue;
            }
            $set = "[{$column}] = :value";
            $params = [':value' => (float) str_replace(',', '.', (string) $fee['value']), ':id' => $seasonId, ':homeId' => $homeId];
            if ($base === 'temizlik' && isset($seasonColumns['temizlikgece']) && $fee['nights'] !== null) {
                $set .= ', temizlikGece = :nights';
                $params[':nights'] = (int) $fee['nights'];
            }
            if ($base === 'isitma' && isset($seasonColumns['isitmahizmetdisi'])) {
                $set .= ', isitmaHizmetDisi = 0';
            }
            $pdo->prepare("UPDATE sezonlar SET {$set} WHERE id = :id AND islem_id = :homeId AND islem = 'emlak'")->execute($params);
        }
    }

    /**
     * Ayni villa + ek ucret tipinde [startDate, endDate] ile cakisan aktif fiyat satirlarini kirpar:
     *  - tamamen icinde kalan satir silinir (IsDeleted = 1),
     *  - soldan tasan satirin bitisi startDate - 1 olur, sagdan tasan satirin baslangici endDate + 1 olur,
     *  - yeni aralik eski satirin ortasina dusuyorsa eski satir ikiye bolunur (sol parca guncellenir, sag parca eklenir).
     * Tarihler gg.aa.yyyy.
     */
    private function trimOverlappingExtraPaymentPrices(PDO $pdo, int $homeId, int $typeId, string $startDate, string $endDate): void
    {
        if ($typeId <= 0) {
            return;
        }
        $stmt = $pdo->prepare(
            "SELECT ExtraPaymentPriceId AS id,
                    CASE WHEN StartDate < CONVERT(date, :s1, 104) THEN 1 ELSE 0 END AS leftOut,
                    CASE WHEN EndDate > CONVERT(date, :e1, 104) THEN 1 ELSE 0 END AS rightOut
             FROM dbo.HomesExtraPaymentPrices
             WHERE HomesId = :homeId
               AND ExtraPaymentTypeId = :typeId
               AND ISNULL(IsDeleted, 0) = 0
               AND StartDate <= CONVERT(date, :e2, 104)
               AND EndDate >= CONVERT(date, :s2, 104)"
        );
        $stmt->execute([
            ':homeId' => $homeId,
            ':typeId' => $typeId,
            ':s1' => $startDate,
            ':e1' => $endDate,
            ':s2' => $startDate,
            ':e2' => $endDate,
        ]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $leftOut = (int) $row['leftOut'] === 1;
            $rightOut = (int) $row['rightOut'] === 1;

            if (!$leftOut && !$rightOut) {
                $pdo->prepare('UPDATE dbo.HomesExtraPaymentPrices SET IsDeleted = 1, UpdatedOn = GETDATE() WHERE ExtraPaymentPriceId = :id')
                    ->execute([':id' => $id]);
                continue;
            }
            if ($leftOut && $rightOut) {
                // Sag parca: endDate + 1 .. eski bitis (ayni deger / tip / sezon / gece siniri)
                $night = $this->columnExists($pdo, 'dbo', 'HomesExtraPaymentPrices', 'ChargeNightLimit') ? ', ChargeNightLimit' : '';
                $pdo->prepare(
                    "INSERT INTO dbo.HomesExtraPaymentPrices
                        (HomesId, SeasonId, StartDate, EndDate, CurrencyId, PriceType, ExtraPaymentTypeId, Value, Description, CreatedOn, IsDeleted{$night})
                     SELECT HomesId, SeasonId, DATEADD(day, 1, CONVERT(date, :endDate, 104)), EndDate, CurrencyId, PriceType,
                            ExtraPaymentTypeId, Value, Description, GETDATE(), 0{$night}
                     FROM dbo.HomesExtraPaymentPrices WHERE ExtraPaymentPriceId = :id"
                )->execute([':endDate' => $endDate, ':id' => $id]);
            }
            if ($leftOut) {
                $pdo->prepare(
                    'UPDATE dbo.HomesExtraPaymentPrices
                     SET EndDate = DATEADD(day, -1, CONVERT(date, :startDate, 104)), UpdatedOn = GETDATE()
                     WHERE ExtraPaymentPriceId = :id'
                )->execute([':startDate' => $startDate, ':id' => $id]);
            } else {
                $pdo->prepare(
                    'UPDATE dbo.HomesExtraPaymentPrices
                     SET StartDate = DATEADD(day, 1, CONVERT(date, :endDate, 104)), UpdatedOn = GETDATE()
                     WHERE ExtraPaymentPriceId = :id'
                )->execute([':endDate' => $endDate, ':id' => $id]);
            }
        }
    }

    private function deactivateSeasonExtraPaymentPrices(PDO $pdo, int $homeId, int $typeId, string $startDate, string $endDate): void
    {
        $stmt = $pdo->prepare(
            "UPDATE dbo.HomesExtraPaymentPrices
             SET IsDeleted = 1,
                 UpdatedOn = GETDATE()
             WHERE HomesId = :homeId
               AND ExtraPaymentTypeId = :typeId
               AND ISNULL(SeasonId, 0) <> 0
               AND StartDate <= CONVERT(date, :endDate, 104)
               AND EndDate >= CONVERT(date, :startDate, 104)"
        );
        $stmt->execute([
            ':homeId' => $homeId,
            ':typeId' => $typeId,
            ':startDate' => $startDate,
            ':endDate' => $endDate,
        ]);
    }

    /**
     * @param array<string,mixed> $row
     * @param array{id:int,code:string,name:string,home_column_base:string,is_included:int} $type
     */
    private function extraPaymentDescription(array $row, array $type): string
    {
        $description = $this->normalizeScalar($this->firstPayloadValue($row, ['title', 'baslik', 'description', 'aciklama']));
        if ($description !== '') {
            return (string) $description;
        }

        return $type['name'] !== '' ? $type['name'] : $type['code'];
    }

    /**
     * @param array<string,mixed> $row
     * @param array{id:int,code:string,name:string,home_column_base:string,is_included:int} $type
     */
    private function upsertLegacyExtraPayment(
        PDO $pdo,
        int $homeId,
        array $row,
        array $type,
        string $startDate,
        string $endDate,
        float $value,
        int $currencyId,
        string $priceType,
        string $description
    ): array {
        $title = $this->normalizeScalar($this->firstPayloadValue($row, ['title', 'baslik', 'description', 'aciklama']));
        if ($title === '') {
            $title = $type['name'] !== '' ? $type['name'] : $type['code'];
        }

        $legacyType = $this->legacyExtraPaymentType($row, $priceType);
        $isOptional = $this->legacyExtraPaymentIsOptional($row, (int) $type['is_included']);
        $amount = (int) round($value);
        $chargeNightLimit = $this->numericValue($row, ['ChargeNightLimit', 'chargeNightLimit']);

        $stmt = $pdo->prepare(
            "UPDATE dbo.HomesExtraPayments
             SET amount = :amount,
                 price = :price,
                 CurrencyId = :currencyId,
                 IsOptional = :isOptional,
                 ChargeNightLimit = :chargeNightLimit
             WHERE homesId = :homeId
               AND title = :title
               AND Type = :type
               AND start_date = CONVERT(date, :startDate, 104)
               AND end_date = CONVERT(date, :endDate, 104)"
        );
        $stmt->execute([
            ':homeId' => $homeId,
            ':title' => $title,
            ':type' => $legacyType,
            ':startDate' => $startDate,
            ':endDate' => $endDate,
            ':amount' => $amount,
            ':price' => $amount,
            ':currencyId' => $currencyId > 0 ? $currencyId : null,
            ':isOptional' => $isOptional,
            ':chargeNightLimit' => $chargeNightLimit > 0 ? $chargeNightLimit : null,
        ]);

        if ($stmt->rowCount() > 0) {
            return $this->legacyExtraPaymentRow($pdo, $homeId, $title, $legacyType, $startDate, $endDate);
        }

        $stmt = $pdo->prepare(
            "INSERT INTO dbo.HomesExtraPayments
                (amount, start_date, end_date, price, homesId, title, CurrencyId, Type, IsOptional, ChargeNightLimit)
             VALUES
                (:amount, CONVERT(date, :startDate, 104), CONVERT(date, :endDate, 104), :price, :homeId, :title, :currencyId, :type, :isOptional, :chargeNightLimit)"
        );
        $stmt->execute([
            ':homeId' => $homeId,
            ':title' => $title,
            ':type' => $legacyType,
            ':startDate' => $startDate,
            ':endDate' => $endDate,
            ':amount' => $amount,
            ':price' => $amount,
            ':currencyId' => $currencyId > 0 ? $currencyId : null,
            ':isOptional' => $isOptional,
            ':chargeNightLimit' => $chargeNightLimit > 0 ? $chargeNightLimit : null,
        ]);

        return $this->legacyExtraPaymentRow($pdo, $homeId, $title, $legacyType, $startDate, $endDate);
    }

    /**
     * @return array<string,mixed>
     */
    private function legacyExtraPaymentRow(
        PDO $pdo,
        int $homeId,
        string $title,
        int $type,
        string $startDate,
        string $endDate
    ): array {
        $stmt = $pdo->prepare(
            "SELECT TOP 1
                    id AS extraPaymentId,
                    homesId,
                    title,
                    Type AS type,
                    start_date AS startDate,
                    end_date AS endDate,
                    amount,
                    price,
                    CurrencyId AS currencyId,
                    IsOptional AS isOptional,
                    ChargeNightLimit AS chargeNightLimit
             FROM dbo.HomesExtraPayments
             WHERE homesId = :homeId
               AND title = :title
               AND Type = :type
               AND start_date = CONVERT(date, :startDate, 104)
               AND end_date = CONVERT(date, :endDate, 104)
             ORDER BY id DESC"
        );
        $stmt->execute([
            ':homeId' => $homeId,
            ':title' => $title,
            ':type' => $type,
            ':startDate' => $startDate,
            ':endDate' => $endDate,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /**
     * @param array<string,mixed> $row
     */
    private function legacyExtraPaymentType(array $row, string $priceType): int
    {
        foreach (['Type', 'type'] as $key) {
            if (array_key_exists($key, $row) && is_numeric($row[$key])) {
                return (int) $row[$key] === 1 ? 1 : 0;
            }
        }

        return in_array(strtolower(trim($priceType)), [
            'tekseferlik',
            'tek_seferlik',
            'tek-seferlik',
            'single',
            'one_time',
            'one-time',
            'onetime',
            'konaklama',
            'stay',
        ], true) ? 1 : 0;
    }

    /**
     * @param array<string,mixed> $row
     */
    /**
     * HomesExtraPayments.IsOptional: 0 zorunlu, 1 opsiyonel (eski panel doldur.asp ve CalculateController ile ayni).
     */
    private function legacyExtraPaymentIsOptional(array $row, int $typeIsIncluded): int
    {
        foreach (['durum', 'status'] as $key) {
            if (!array_key_exists($key, $row)) {
                continue;
            }

            $value = strtolower(trim((string) $row[$key]));
            if (in_array($value, ['zorunlu', 'required', 'mandatory', '1', 'true'], true)) {
                return 0;
            }
            if (in_array($value, ['opsiyonel', 'optional', '0', 'false'], true)) {
                return 1;
            }
        }

        foreach (['included', 'isIncluded', 'IsIncluded'] as $key) {
            if (array_key_exists($key, $row)) {
                return $this->boolPayloadValue($row, [$key]) ? 0 : 1;
            }
        }

        foreach (['isOptional', 'IsOptional', 'optional'] as $key) {
            if (array_key_exists($key, $row)) {
                return $this->boolPayloadValue($row, [$key]) ? 1 : 0;
            }
        }

        return $typeIsIncluded === 1 ? 0 : 1;
    }

    /**
     * @param array{id:int,code:string,name:string,home_column_base:string,is_included:int} $type
     */
    private function extraPaymentUsesSeasonColumn(array $type): bool
    {
        return $type['home_column_base'] !== '';
    }

    /**
     * @param array{id:int,code:string,name:string,home_column_base:string,is_included:int} $type
     */
    private function updateSeasonExtraPaymentColumn(PDO $pdo, int $homeId, int $seasonId, array $type, float $value): void
    {
        $column = $this->seasonExtraPaymentColumn($pdo, $type);
        if ($column === '') {
            return;
        }

        // Havuz isitma Ek Ucretler'den eklenince sezonda hep aktif yazilir (isitmaHizmetDisi = 0; kolon varsa)
        $activeSet = strcasecmp($column, 'isitmaFiyat') === 0 && isset($this->sezonlarColumns($pdo)['isitmahizmetdisi'])
            ? ', isitmaHizmetDisi = 0'
            : '';

        $stmt = $pdo->prepare(
            "UPDATE sezonlar
             SET [{$column}] = :value{$activeSet}
             WHERE id = :seasonId AND islem_id = :homeId AND islem = 'emlak'"
        );
        $stmt->execute([
            ':value' => $value,
            ':seasonId' => $seasonId,
            ':homeId' => $homeId,
        ]);
    }

    /**
     * Temizlik tipi (HomesExtraPaymentTypes.HomeColumnBase / Code = temizlik) sezona yazilirken gece siniri
     * (sezonlar.temizlikGece) da guncellenir: konaklama bu geceden kisaysa temizlik ucreti alinir. 0 = sinir yok.
     *
     * @param array{id:int,code:string,name:string,home_column_base:string,is_included:int} $type
     */
    private function updateSeasonCleaningNights(PDO $pdo, int $homeId, int $seasonId, array $type, int $nights): void
    {
        $key = $type['home_column_base'] !== '' ? $type['home_column_base'] : $type['code'];
        if (strtolower((string) $key) !== 'temizlik' || !isset($this->sezonlarColumns($pdo)['temizlikgece'])) {
            return;
        }

        $stmt = $pdo->prepare(
            "UPDATE sezonlar
             SET temizlikGece = :nights
             WHERE id = :seasonId AND islem_id = :homeId AND islem = 'emlak'"
        );
        $stmt->execute([
            ':nights' => (string) max(0, $nights),
            ':seasonId' => $seasonId,
            ':homeId' => $homeId,
        ]);
    }

    /**
     * @param array{id:int,code:string,name:string,home_column_base:string,is_included:int} $type
     */
    private function seasonExtraPaymentColumn(PDO $pdo, array $type): string
    {
        $key = $type['home_column_base'] !== '' ? $type['home_column_base'] : $type['code'];
        // Elektrik sezonda ayri kolonda tutulmaz; sezonlar.isitmaFiyat isitma fiyatidir (eskiden elektrik buraya
        // yaziliyor, isitma fiyatinin uzerine yaziyordu). Elektrik ucreti ek ucret fiyat tablosunda kalir.
        // Havuz isitma (setup tipi isitma): sezonlar.isitmaFiyat'a yazilir (hesap gece basina kullanir).
        $map = [
            'temizlik' => 'temizlikFiyat',
            'isitma' => 'isitmaFiyat',
        ];
        $column = $map[$key] ?? '';
        if ($column === '') {
            return '';
        }

        return isset($this->sezonlarColumns($pdo)[strtolower($column)]) ? $column : '';
    }

    /**
     * @param array<string,mixed> $row
     * @param array<int,string> $keys
     */
    private function moneyPayloadValue(array $row, array $keys): float
    {
        $value = $this->firstPayloadValue($row, $keys);
        if (is_numeric($value)) {
            return (float) $value;
        }

        $normalized = str_replace(',', '.', str_replace('.', '', trim((string) $value)));

        return is_numeric($normalized) ? (float) $normalized : 0.0;
    }

    /**
     * @param array<string,mixed> $row
     */
    private function currencyId(array $row): int
    {
        $value = $this->firstPayloadValue($row, ['currencyId', 'currencyid', 'paraBirimi', 'currency_id']);

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param array<string,mixed> $row
     */
    private function extraPaymentPriceType(array $row): string
    {
        $value = strtolower(trim((string) $this->firstPayloadValue($row, ['fiyatTipi', 'fiyattipi', 'fiyat_tipi', 'priceType', 'pricetype'])));
        $map = [
            'gunluk' => 'gunluk',
            'daily' => 'gunluk',
            'day' => 'gunluk',
            'gecelik' => 'gecelik',
            'nightly' => 'gecelik',
            'night' => 'gecelik',
            'haftalik' => 'haftalik',
            'weekly' => 'haftalik',
            'week' => 'haftalik',
            'aylik' => 'aylik',
            'monthly' => 'aylik',
            'month' => 'aylik',
            'tekseferlik' => 'tekseferlik',
            'tek_seferlik' => 'tekseferlik',
            'tek-seferlik' => 'tekseferlik',
            'single' => 'tekseferlik',
            'one_time' => 'tekseferlik',
            'one-time' => 'tekseferlik',
            'onetime' => 'tekseferlik',
            'konaklama' => 'konaklama',
            'stay' => 'konaklama',
        ];

        return $map[$value] ?? ($value !== '' ? $value : 'konaklama');
    }

    private function tableExists(PDO $pdo, string $schema, string $table): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM INFORMATION_SCHEMA.TABLES
             WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table'
        );
        $stmt->execute([
            ':schema' => $schema,
            ':table' => $table,
        ]);

        return (int) $stmt->fetchColumn() > 0;
    }

    private function columnExists(PDO $pdo, string $schema, string $table, string $column): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = :schema
               AND TABLE_NAME = :table
               AND COLUMN_NAME = :column'
        );
        $stmt->execute([
            ':schema' => $schema,
            ':table' => $table,
            ':column' => $column,
        ]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<int,string> $keys
     */
    private function numericValue(array $row, array $keys): int
    {
        $value = $this->firstPayloadValue($row, $keys);

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<int,string> $keys
     */
    private function boolPayloadValue(array $row, array $keys): bool
    {
        $value = $this->firstPayloadValue($row, $keys);
        if (is_bool($value)) {
            return $value;
        }

        $value = strtolower(trim((string) $value));

        return in_array($value, ['1', 'true', 'yes', 'on', 'evet'], true);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<int,string> $keys
     * @return mixed
     */
    private function firstPayloadValue(array $row, array $keys)
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row)) {
                return $row[$key];
            }
        }

        return '';
    }

    /**
     * @param array<string,mixed> $row
     * @param array<int,string> $keys
     * @return int|float|string
     */
    private function firstNonEmptyValue(array $row, array $keys)
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $row)) {
                continue;
            }

            $value = $this->normalizeScalar($row[$key]);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param mixed $value
     * @return array<int,mixed>
     */
    private function normalizeListValue($value): array
    {
        if (is_array($value)) {
            return $value;
        }

        $value = trim((string) $value);
        if ($value === '') {
            return [];
        }

        if (strpos($value, '#') !== false) {
            return explode('#', $value);
        }

        return explode(',', $value);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function hasPath(array $payload, string $path): bool
    {
        $current = $payload;
        foreach (explode('.', $path) as $part) {
            if (!is_array($current) || !array_key_exists($part, $current)) {
                return false;
            }

            $current = $current[$part];
        }

        return true;
    }

    /**
     * @param array<string,mixed> $payload
     * @return mixed
     */
    private function getPath(array $payload, string $path)
    {
        $current = $payload;
        foreach (explode('.', $path) as $part) {
            $current = $current[$part];
        }

        return $current;
    }

    /**
     * @param mixed $value
     * @return int|float|string
     */
    private function normalizeScalar($value)
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if ($value === null || is_array($value)) {
            return '';
        }

        return trim((string) $value);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function siteId(array $payload): int
    {
        $site = $payload['site'] ?? $this->request->query('site', 1);

        return is_numeric($site) && (int) $site > 0 ? (int) $site : 1;
    }
}
